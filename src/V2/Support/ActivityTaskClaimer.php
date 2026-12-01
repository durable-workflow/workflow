<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use WeakMap;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\WorkflowStub;

final class ActivityTaskClaimer
{
    /**
     * @var WeakMap<ActivityTaskClaim, array{job: RunActivityTask, effect: ActivityEffectAttempt|null}>|null
     */
    private static ?WeakMap $queuedClaims = null;

    /**
     * @internal The persisted queue entry point runs the claim without returning a proof or accepting a callback.
     */
    public static function runQueued(RunActivityTask $job): ?int
    {
        if (! NamespaceScope::admitsQueuedTask($job->taskId, RunActivityTask::class)) {
            return null;
        }

        WorkerCompatibilityFleet::heartbeat(
            is_string($job->connection ?? null) ? $job->connection : null,
            is_string($job->queue ?? null) ? $job->queue : null,
        );

        $consumer = ActivityEffectWriter::consumer();
        $writer = $consumer === null || WorkflowStub::faked() ? null : ActivityEffectWriter::root();
        if ($writer !== null && ! ActivityEffectWriter::hasSchema($writer)) {
            $writer = null;
        }
        $result = self::claimOnStorage($job->taskId, $job->taskId, true, true, $writer, $consumer);
        $claim = $result['claim'];
        if ($claim === null) {
            return $result['retry_after_seconds'];
        }

        $effect = $result['effect'] ?? null;
        self::$queuedClaims ??= new WeakMap();
        self::$queuedClaims[$claim] = [
            'job' => $job,
            'effect' => $effect,
        ];
        try {
            $job->executeCommittedClaim($claim);
        } finally {
            unset(self::$queuedClaims[$claim]);
            $effect?->forget();
        }

        return null;
    }

    /**
     * @internal A newly constructed claim has no entry. Transfer once to the exact queued job.
     * @return array{effect: ActivityEffectAttempt|null}|null
     */
    public static function takeQueuedClaim(RunActivityTask $job, ActivityTaskClaim $claim): ?array
    {
        $committed = self::$queuedClaims[$claim] ?? null;
        if ($committed === null || $committed['job'] !== $job) {
            return null;
        }

        unset(self::$queuedClaims[$claim]);
        return [
            'effect' => $committed['effect'],
        ];
    }

    /**
     * @return array{0: ActivityTaskClaim|null, 1: int|null}
     */
    public static function claim(
        string $taskId,
        ?string $leaseOwner = null,
        bool $releaseFutureTasks = false,
        bool $embeddedProtection = false,
    ): array {
        $result = self::claimDetailed($taskId, $leaseOwner, $releaseFutureTasks, $embeddedProtection);

        return [$result['claim'], $result['retry_after_seconds']];
    }

    /**
     * @return array{
     *     claim: ActivityTaskClaim|null,
     *     retry_after_seconds: int|null,
     *     reason: string|null,
     *     backend_error: string|null,
     *     compatibility_reason: string|null
     * }
     */
    public static function claimDetailed(
        string $taskId,
        ?string $leaseOwner = null,
        bool $releaseFutureTasks = false,
        bool $embeddedProtection = false,
    ): array {
        $result = self::claimOnStorage($taskId, $leaseOwner, $releaseFutureTasks, $embeddedProtection);
        unset($result['effect']);

        return $result;
    }

    /**
     * @return array{
     *     claim: ActivityTaskClaim|null,
     *     retry_after_seconds: int|null,
     *     reason: string|null,
     *     backend_error: string|null,
     *     compatibility_reason: string|null,
     *     effect?: ActivityEffectAttempt
     * }
     */
    private static function claimOnStorage(
        string $taskId,
        ?string $leaseOwner,
        bool $releaseFutureTasks,
        bool $embeddedProtection,
        ?Connection $effectWriter = null,
        ?string $effectConsumer = null,
    ): array {
        return SqliteTransaction::forTask($taskId, static function () use (
            $taskId,
            $leaseOwner,
            $releaseFutureTasks,
            $embeddedProtection,
            $effectWriter,
            $effectConsumer,
        ): array {
            /** @var WorkflowTask|null $task */
            $task = WorkflowTask::query()
                ->lockForUpdate()
                ->find($taskId);

            if ($task === null) {
                return self::claimFailure('task_not_found');
            }

            if ($task->task_type !== TaskType::Activity) {
                return self::claimFailure('task_not_activity');
            }

            if ($task->status !== TaskStatus::Ready) {
                return self::claimFailure('task_not_ready');
            }

            if ($task->available_at !== null && $task->available_at->isFuture()) {
                return self::claimFailure(
                    'task_not_due',
                    $releaseFutureTasks ? self::releaseDelaySeconds($task) : null,
                );
            }

            $activityExecutionId = $task->payload['activity_execution_id'] ?? null;

            if (! is_string($activityExecutionId) || $activityExecutionId === '') {
                return self::claimFailure('activity_execution_missing');
            }

            /** @var ActivityExecution|null $execution */
            $execution = ActivityExecution::query()
                ->lockForUpdate()
                ->find($activityExecutionId);

            if (! $execution instanceof ActivityExecution) {
                return self::claimFailure('activity_execution_not_found');
            }

            if ($task->workflow_run_id !== $execution->workflow_run_id) {
                return self::claimFailure('activity_execution_mismatch');
            }

            /** @var WorkflowRun|null $run */
            $run = WorkflowRun::query()
                ->lockForUpdate()
                ->find($execution->workflow_run_id);

            if (! $run instanceof WorkflowRun) {
                return self::claimFailure('workflow_run_missing');
            }

            $abandonedAtClose = ClosingRunOpenWork::abandonedAtClose($run, $execution);
            if ($run->status->isTerminal() && ! $abandonedAtClose
                && ! ActivityAbandonment::allows($run, $execution)) {
                // The run closed without this activity (#1117): no attempt
                // starts and nothing is appended after the terminal event.
                $task->forceFill([
                    'status' => TaskStatus::Cancelled,
                    'lease_expires_at' => null,
                ])->save();

                if (in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
                    $execution->forceFill([
                        'status' => ActivityStatus::Cancelled,
                        'closed_at' => $execution->closed_at ?? now(),
                    ])->save();
                }

                return self::claimFailure('run_closed');
            }

            TaskCompatibility::sync($task, $run);

            $backendError = TaskBackendCapabilities::recordClaimFailureIfUnsupported($task);

            if ($backendError !== null) {
                self::historyProjectionRole()->projectRun(self::projectionRun($run));

                return self::claimFailure('backend_unsupported', null, $backendError);
            }

            if (! TaskCompatibility::supported($task, $run)) {
                self::historyProjectionRole()->projectRun(self::projectionRun($run));

                return self::claimFailure(
                    'compatibility_unsupported',
                    null,
                    null,
                    TaskCompatibility::mismatchReason($task, $run),
                );
            }

            $now = now();
            if (ActivityTimeoutEnforcer::hasExpiredDeadline($execution, $now)) {
                // The normal timeout sweep owns retry/failure recording. Do not
                // replace the expired deadline while waiting for that sweep.
                return self::claimFailure('task_not_claimable');
            }

            $protectedArguments = null;
            if (RunPayloadProtection::version($run) !== null) {
                if (! $embeddedProtection) {
                    return self::claimFailure('payload_envelope_unsupported');
                }

                try {
                    RunPayloadProtection::assertWritable($run);
                    $execution->setRelation('run', $run);
                    $protectedArguments = $execution->activityArguments();
                } catch (PayloadProtectionException $refusal) {
                    $task->repair_count = (int) $task->repair_count + 1;
                    $task->forceFill([
                        'last_claim_failed_at' => now(),
                        'last_claim_error' => $refusal->getMessage(),
                        'available_at' => TaskRepairPolicy::repairAvailableAtAfterFailure($task, now()),
                    ])->save();

                    return self::claimFailure(
                        $refusal->getMessage(),
                        $releaseFutureTasks ? self::releaseDelaySeconds($task) : null,
                    );
                }

                // Protected input can require an external read. Preserve the
                // original schedule deadlines while that read is in flight.
                $now = now();
                if (ActivityTimeoutEnforcer::hasExpiredDeadline($execution, $now)
                    || ($run->execution_deadline_at !== null && $now->gte($run->execution_deadline_at))
                    || ($run->run_deadline_at !== null && $now->gte($run->run_deadline_at))) {
                    return self::claimFailure('task_not_claimable');
                }
            }

            $attemptId = (string) Str::ulid();
            $attemptCount = ((int) $task->attempt_count) + 1;

            $task->forceFill([
                'status' => TaskStatus::Leased,
                'leased_at' => $now,
                'lease_owner' => self::nonEmptyString($leaseOwner) ?? $taskId,
                'lease_expires_at' => ActivityLease::expiresAt(),
                'attempt_count' => $attemptCount,
                'last_claim_failed_at' => null,
                'last_claim_error' => null,
            ])->save();

            $retryPolicy = is_array($execution->retry_policy) ? $execution->retry_policy : [];
            $startToCloseTimeout = is_int($retryPolicy['start_to_close_timeout'] ?? null)
                ? $retryPolicy['start_to_close_timeout']
                : null;
            $closeDeadlineAt = $startToCloseTimeout !== null
                ? $now->copy()
                    ->addSeconds($startToCloseTimeout)
                : null;

            $heartbeatTimeout = is_int($retryPolicy['heartbeat_timeout'] ?? null)
                ? $retryPolicy['heartbeat_timeout']
                : null;
            $heartbeatDeadlineAt = $heartbeatTimeout !== null
                ? $now->copy()
                    ->addSeconds($heartbeatTimeout)
                : null;

            $execution->forceFill([
                'status' => ActivityStatus::Running,
                'attempt_count' => $attemptCount,
                'current_attempt_id' => $attemptId,
                'started_at' => $now,
                'last_heartbeat_at' => null,
                'close_deadline_at' => $closeDeadlineAt,
                'heartbeat_deadline_at' => $heartbeatDeadlineAt,
            ])->save();

            $effect = null;
            if ($effectWriter !== null && $effectConsumer !== null && $effectWriter->transactionLevel() === 1
                && $task->getConnection() === $effectWriter && ! $run->status->isTerminal()
                && is_string($task->lease_owner) && $task->lease_expires_at !== null) {
                $effect = ActivityEffectAttempt::issue(
                    $run,
                    $execution,
                    $task,
                    $attemptId,
                    $attemptCount,
                    $task->lease_owner,
                    $task->lease_expires_at->getTimestamp(),
                    $effectConsumer,
                );
            }

            /** @var ActivityAttempt $attempt */
            $attempt = ActivityAttempt::query()->create([
                'id' => $attemptId,
                'workflow_run_id' => $run->id,
                'activity_execution_id' => $execution->id,
                'workflow_task_id' => $task->id,
                'attempt_number' => $attemptCount,
                'status' => ActivityAttemptStatus::Running->value,
                'lease_owner' => $task->lease_owner,
                'started_at' => $execution->started_at ?? $now,
                'lease_expires_at' => $task->lease_expires_at,
                ...($effect?->verifierFields() ?? []),
            ]);

            if ($abandonedAtClose) {
                // Kept running past its run's close: the attempt runs, but its
                // start is not appended to the closed run's history.
                self::historyProjectionRole()->projectRun(self::projectionRun($run));
            } else {
                self::historyProjectionRole()->recordActivityStarted($run, $execution, $attempt, $task);
            }

            $result = self::claimSuccess(new ActivityTaskClaim($task, $run, $execution, $attempt, $protectedArguments));
            if ($effect !== null) {
                $result['effect'] = $effect;
            }

            return $result;
        });
    }

    /**
     * @return array{
     *     claim: ActivityTaskClaim|null,
     *     retry_after_seconds: int|null,
     *     reason: string|null,
     *     backend_error: string|null,
     *     compatibility_reason: string|null
     * }
     */
    private static function claimSuccess(ActivityTaskClaim $claim): array
    {
        return [
            'claim' => $claim,
            'retry_after_seconds' => null,
            'reason' => null,
            'backend_error' => null,
            'compatibility_reason' => null,
        ];
    }

    /**
     * @return array{
     *     claim: ActivityTaskClaim|null,
     *     retry_after_seconds: int|null,
     *     reason: string|null,
     *     backend_error: string|null,
     *     compatibility_reason: string|null
     * }
     */
    private static function claimFailure(
        string $reason,
        ?int $retryAfterSeconds = null,
        ?string $backendError = null,
        ?string $compatibilityReason = null,
    ): array {
        return [
            'claim' => null,
            'retry_after_seconds' => $retryAfterSeconds,
            'reason' => $reason,
            'backend_error' => $backendError,
            'compatibility_reason' => $compatibilityReason,
        ];
    }

    private static function releaseDelaySeconds(WorkflowTask $task): int
    {
        $remainingMilliseconds = max(1, $task->available_at->getTimestampMs() - now()->getTimestampMs());

        return (int) ceil($remainingMilliseconds / 1000);
    }

    private static function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }

    private static function projectionRun(WorkflowRun $run): WorkflowRun
    {
        return $run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']) ?? $run;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }
}
