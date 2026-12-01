<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Workflow\V2\ActivityEffectReceipt;
use Workflow\V2\ActivityEffectResult;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

/** @internal */
final class ActivityEffectAdmission
{
    public static function admit(ActivityEffectAttempt $claim, string $effectKey, mixed $intent): ActivityEffectResult
    {
        if ($effectKey === '' || strlen($effectKey) > 256) {
            throw new InvalidArgumentException('Activity effect key must contain between 1 and 256 bytes.');
        }
        if (ActivityEffectWriter::consumer() !== $claim->consumer) {
            return new ActivityEffectResult('unavailable');
        }
        $intentDigest = ActivityEffectIntent::digest($intent);
        $scopeDigest = self::scopeDigest($claim, $effectKey);
        $writer = ActivityEffectWriter::root();
        if ($writer === null || ! ActivityEffectWriter::hasSchema($writer)) {
            return new ActivityEffectResult('unavailable');
        }

        // Only an internal decision crosses the database callback. If this
        // commit is uncertain, a subsequent claim must resolve the same key.
        // A workflow task that closes the run cancels the running activity
        // after the run, against this attempt-first order. Retry the deadlock
        // victim like workflow tasks do; the retry sees the committed close.
        $decision = SqliteTransaction::forTask(
            $claim->taskId,
            static function (Connection $transaction) use ($writer, $claim, $scopeDigest, $intentDigest): array {
                if ($transaction !== $writer || $transaction->transactionLevel() !== 1) {
                    return ['unavailable'];
                }
                $run = self::lockAuthority($claim);
                if ($run === null) {
                    return ['unavailable'];
                }

                return self::reserve($transaction, $claim, $run, $scopeDigest, $intentDigest);
            },
            attempts: $writer->getDriverName() === 'sqlite' ? null : 3,
        );

        $receipt = isset($decision[1], $decision[2]) ? new ActivityEffectReceipt(
            $claim->namespace,
            $claim->instanceId,
            $claim->consumer,
            $claim->runId,
            $claim->executionId,
            $decision[1],
            $decision[2],
            $intentDigest,
        ) : null;

        return new ActivityEffectResult($decision[0], $receipt, $decision[3] ?? null);
    }

    private static function lockAuthority(ActivityEffectAttempt $claim): ?WorkflowRun
    {
        ['attempt' => $attempt, 'execution' => $execution] = ActivityRowLockOrder::lockForAttempt($claim->attemptId);
        if (! $attempt instanceof ActivityAttempt || ! $execution instanceof ActivityExecution
            || $attempt->status !== ActivityAttemptStatus::Running || $attempt->closed_at !== null
            || $attempt->activity_execution_id !== $claim->executionId || $execution->id !== $claim->executionId
            || $attempt->workflow_run_id !== $claim->runId || $execution->workflow_run_id !== $claim->runId
            || $attempt->workflow_task_id !== $claim->taskId || $attempt->lease_owner !== $claim->owner
            || $attempt->attempt_number !== $claim->attemptNumber || $execution->attempt_count !== $claim->attemptNumber
            || $execution->current_attempt_id !== $claim->attemptId || $execution->status !== ActivityStatus::Running) {
            return null;
        }

        // Canonical order: attempt, execution, run, then physical task, as in
        // heartbeat and outcome recording. The instance is read, not locked:
        // continue-as-new locks run then instance, and control-plane commands
        // lock instance then run, so an instance lock here would join a cycle.
        // Every run replacement closes this run under its row lock, so a run
        // still running under our lock is still the instance's current run.
        /** @var WorkflowRun|null $run */
        $run = WorkflowRun::query()->lockForUpdate()->find($claim->runId);
        /** @var WorkflowTask|null $task */
        $task = WorkflowTask::query()->lockForUpdate()->find($claim->taskId);
        $instance = ConfiguredV2Models::query('instance_model', WorkflowInstance::class)->find($claim->instanceId);
        if (! $instance instanceof WorkflowInstance || $instance->current_run_id !== $claim->runId
            || NamespaceScope::canonical($instance->namespace) !== $claim->namespace
            || ! $run instanceof WorkflowRun || $run->workflow_instance_id !== $claim->instanceId
            || NamespaceScope::canonical($run->namespace) !== $claim->namespace
            || ! NamespaceScope::configured()->allows($run->namespace)
            || ! in_array($run->status, [RunStatus::Running, RunStatus::Waiting], true)
            || $run->cancellation_requested_at !== null || $run->details_pruned_at !== null
            || ! $task instanceof WorkflowTask || $task->status !== TaskStatus::Leased || $task->task_type !== TaskType::Activity
            || $task->workflow_run_id !== $claim->runId || $task->attempt_count !== $claim->attemptNumber
            || $task->lease_owner !== $claim->owner
            || ($task->payload['activity_execution_id'] ?? null) !== $claim->executionId) {
            return null;
        }

        $now = now();
        if ($attempt->lease_expires_at === null || $now->gte($attempt->lease_expires_at)
            || ActivityAttemptAuthority::expiredReason($task, $execution, $now, $run) !== null
            || ! $claim->matchesVerifier($attempt, $now->getTimestamp())) {
            return null;
        }

        return $run;
    }

    /**
     * @return array{0: 'granted'|'reconcile'|'recorded'|'conflict'|'unavailable', 1?: string, 2?: string, 3?: string|null}
     */
    private static function reserve(
        Connection $writer,
        ActivityEffectAttempt $claim,
        WorkflowRun $run,
        string $scopeDigest,
        string $intentDigest,
    ): array {
        $previous = $writer->table(ActivityEffectWriter::TABLE)->where('scope_digest', $scopeDigest)
            ->lockForUpdate()
            ->first();
        if ($previous !== null) {
            return self::recover($previous, $claim, $intentDigest);
        }

        // An imported history does not prove that an absent receipt was never
        // committed in the original store. Existing receipts are recoverable.
        if ($run->import_id !== null) {
            return ['unavailable'];
        }

        $receipt = (string) Str::ulid();
        $operation = bin2hex(random_bytes(32));
        $writer->table(ActivityEffectWriter::TABLE)->insert([
            'scope_digest' => $scopeDigest,
            'schema_version' => ActivityEffectWriter::SCHEMA_VERSION,
            'namespace' => $claim->namespace,
            'workflow_instance_id' => $claim->instanceId,
            'consumer_registration' => $claim->consumer,
            'workflow_run_id' => $claim->runId,
            'activity_execution_id' => $claim->executionId,
            'purpose' => ActivityEffectAttempt::PURPOSE,
            'workflow_task_id' => $claim->taskId,
            'activity_attempt_id' => $claim->attemptId,
            'attempt_number' => $claim->attemptNumber,
            'lease_owner' => $claim->owner,
            'proof_expires_at' => $claim->expiresAt,
            'intent_digest' => $intentDigest,
            'intent_version' => CommandIntent::VERSION,
            'receipt_id' => $receipt,
            'provider_operation_id' => $operation,
            'state' => 'reserved',
        ]);

        return ['granted', $receipt, $operation];
    }

    /**
     * @return array{0: 'reconcile'|'recorded'|'conflict'|'unavailable', 1?: string, 2?: string, 3?: string|null}
     */
    private static function recover(stdClass $row, ActivityEffectAttempt $claim, string $intentDigest): array
    {
        if ((string) $row->schema_version !== (string) ActivityEffectWriter::SCHEMA_VERSION
            || $row->namespace !== $claim->namespace || $row->workflow_instance_id !== $claim->instanceId
            || $row->consumer_registration !== $claim->consumer || $row->workflow_run_id !== $claim->runId
            || $row->activity_execution_id !== $claim->executionId || $row->purpose !== ActivityEffectAttempt::PURPOSE
            || $row->intent_version !== CommandIntent::VERSION
            || ! is_string($row->receipt_id) || strlen($row->receipt_id) !== 26
            || ! self::isDigest($row->provider_operation_id) || ! self::isDigest($row->intent_digest)) {
            return ['unavailable'];
        }
        $outcome = $row->outcome_digest;
        if (! (($row->state === 'recorded' && self::isDigest($outcome))
            || (in_array($row->state, ['reserved', 'indeterminate'], true) && $outcome === null))) {
            return ['unavailable'];
        }
        if (! hash_equals($row->intent_digest, $intentDigest)) {
            return ['conflict'];
        }

        return [
            $row->state === 'recorded' ? 'recorded' : 'reconcile',
            $row->receipt_id,
            $row->provider_operation_id,
            $outcome,
        ];
    }

    private static function scopeDigest(ActivityEffectAttempt $claim, string $effectKey): string
    {
        $context = hash_init('sha256');
        foreach ([
            'activity_effect_scope_v1',
            $claim->namespace,
            $claim->instanceId,
            $claim->consumer,
            $claim->runId,
            $claim->executionId,
            ActivityEffectAttempt::PURPOSE,
            $effectKey,
        ] as $field) {
            hash_update($context, pack('N', strlen($field)) . $field);
        }

        return hash_final($context);
    }

    private static function isDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
    }
}
