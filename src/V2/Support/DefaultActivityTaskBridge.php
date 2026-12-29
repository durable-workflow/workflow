<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use RuntimeException;
use Throwable;
use Workflow\Serializers\CodecRegistry;
use Workflow\V2\Contracts\ActivityLeaseRenewal;
use Workflow\V2\Contracts\ActivityTaskBridge;
use Workflow\V2\Contracts\ClaimBoundActivityTaskBridge;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

final class DefaultActivityTaskBridge implements ActivityTaskBridge, ClaimBoundActivityTaskBridge, ActivityLeaseRenewal
{
    /**
     * Relations the history-projection role consumes for an activity-bridge
     * projection. Hydrated by {@see self::projectRun()} before the role is
     * invoked so the role implementation always sees an up-to-date graph,
     * regardless of which call path queued the projection.
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS = ['instance', 'tasks', 'activityExecutions', 'failures'];

    public function poll(
        ?string $connection,
        ?string $queue,
        int $limit = 1,
        ?string $compatibility = null,
        ?string $namespace = null,
        array $activityTypes = []
    ): array {
        $query = ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->where('task_type', TaskType::Activity->value)
            ->where('status', TaskStatus::Ready->value)
            ->where(static function ($q): void {
                // The availability ceiling is a deliberate cross-backend tolerance so
                // tasks created in the same request tick are reliably surfaced on
                // backends with sub-second timestamp drift (notably SQLite).
                $availabilityCutoff = now()
                    ->addSeconds(DefaultWorkflowTaskBridge::AVAILABILITY_CEILING_SECONDS);
                $q->whereNull('available_at')
                    ->orWhere('available_at', '<=', $availabilityCutoff);
            })
            // Dispatch order is (priority asc, available_at asc, id) so urgent
            // tasks lead and FIFO order is preserved within a tier. Fairness
            // across workload classes (fairness_key) is a separate reorder pass
            // applied to the candidate batch by the caller.
            ->orderBy('priority')
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit(max(1, min($limit, DefaultWorkflowTaskBridge::POLL_BATCH_CAP)));

        if ($connection !== null) {
            $query->where('connection', $connection);
        }

        if ($queue !== null) {
            $query->where('queue', $queue);
        }

        if ($compatibility !== null) {
            // Rolling-deploy starts can be unpinned while multiple builds are
            // active. They remain eligible for either build without widening
            // the queue, namespace or activity-type predicates.
            $query->where(static function ($builder) use ($compatibility): void {
                $builder->whereNull('compatibility')
                    ->orWhere('compatibility', '')
                    ->orWhere('compatibility', $compatibility);
            });
        }

        if ($namespace !== null) {
            // Legacy imports can disagree with their canonical owner. Exclude
            // those rows before LIMIT so they cannot hide this owner's work.
            NamespaceScope::of([$namespace])->applyToOwnedTasks($query);
        }

        if ($activityTypes !== []) {
            $query->where(static function ($builder) use ($activityTypes): void {
                $builder->whereNull('payload->activity_execution_id')
                    ->orWhere('payload->activity_execution_id', '')
                    ->orWhereIn(
                        'payload->activity_execution_id',
                        ConfiguredV2Models::query('activity_execution_model', ActivityExecution::class)
                            ->select('id')
                            ->whereIn('activity_type', $activityTypes),
                    );
            });
        }

        $tasks = $query->get();

        return $tasks->map(static function (WorkflowTask $task) {
            /** @var WorkflowRun|null $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->find($task->workflow_run_id);

            $executionId = $task->payload['activity_execution_id'] ?? null;

            /** @var ActivityExecution|null $execution */
            $execution = is_string($executionId)
                ? ConfiguredV2Models::query('activity_execution_model', ActivityExecution::class)->find($executionId)
                : null;
            if ($execution instanceof ActivityExecution && $execution->workflow_run_id !== $task->workflow_run_id) {
                $execution = null;
            }

            return [
                'task_id' => $task->id,
                'workflow_run_id' => $task->workflow_run_id,
                'workflow_instance_id' => $run?->workflow_instance_id ?? '',
                'activity_execution_id' => $execution?->id,
                'activity_type' => self::nonEmptyString($execution?->activity_type),
                'activity_class' => self::nonEmptyString($execution?->activity_class),
                'connection' => self::nonEmptyString($task->connection),
                'queue' => self::nonEmptyString($task->queue),
                'compatibility' => self::nonEmptyString($task->compatibility),
                'available_at' => $task->available_at?->toJSON(),
                'priority' => is_int($task->priority) ? $task->priority : TaskPriority::DEFAULT,
                'fairness_key' => self::nonEmptyString($task->fairness_key),
                'fairness_weight' => is_int($task->fairness_weight) ? $task->fairness_weight : 1,
            ];
        })->values()
            ->all();
    }

    public function claimStatus(string $taskId, ?string $leaseOwner = null): array
    {
        $result = ActivityTaskClaimer::claimDetailed($taskId, $leaseOwner, true);
        $claim = $result['claim'];

        if (! $claim instanceof ActivityTaskClaim) {
            $reason = ActivityWorkerBridgeReason::claim($result['reason']);

            return [
                'claimed' => false,
                'task_id' => $taskId,
                'workflow_instance_id' => null,
                'workflow_run_id' => null,
                'activity_execution_id' => null,
                'activity_attempt_id' => null,
                'attempt_number' => null,
                'activity_type' => null,
                'activity_class' => null,
                'idempotency_key' => null,
                'payload_codec' => null,
                'arguments' => null,
                'arguments_envelope' => null,
                'retry_policy' => null,
                'connection' => null,
                'queue' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'reason' => $reason,
                'reason_detail' => ActivityWorkerBridgeReason::claimDetail($result['reason']),
                'retry_after_seconds' => $result['retry_after_seconds'],
                'backend_error' => $result['backend_error'],
                'compatibility_reason' => $result['compatibility_reason'],
            ];
        }

        $task = $claim->task;
        $run = $claim->run;
        $execution = $claim->execution;
        $payloadCodec = $execution->payload_codec ?? $run->payload_codec ?? CodecRegistry::defaultCodec();

        return [
            'claimed' => true,
            'task_id' => $task->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'activity_execution_id' => $execution->id,
            'activity_attempt_id' => $claim->attemptId(),
            'attempt_number' => $claim->attemptNumber(),
            'activity_type' => self::nonEmptyString($execution->activity_type),
            'activity_class' => self::nonEmptyString($execution->activity_class),
            'idempotency_key' => $execution->id,
            'payload_codec' => $payloadCodec,
            'arguments' => self::nonEmptyString($execution->arguments),
            'arguments_envelope' => ExternalPayloads::wireEnvelope(
                self::nonEmptyString($execution->arguments),
                $payloadCodec,
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'retry_policy' => is_array($execution->retry_policy) ? $execution->retry_policy : null,
            'connection' => self::nonEmptyString($execution->connection),
            'queue' => self::nonEmptyString($execution->queue),
            'lease_owner' => self::nonEmptyString($task->lease_owner),
            'lease_expires_at' => $task->lease_expires_at?->toJSON(),
            'reason' => null,
            'reason_detail' => null,
            'retry_after_seconds' => null,
            'backend_error' => null,
            'compatibility_reason' => null,
        ];
    }

    public function claim(string $taskId, ?string $leaseOwner = null): ?array
    {
        $claim = $this->claimStatus($taskId, $leaseOwner);

        if ($claim['claimed'] !== true) {
            return null;
        }

        return [
            'task_id' => $claim['task_id'],
            'workflow_instance_id' => $claim['workflow_instance_id'],
            'workflow_run_id' => $claim['workflow_run_id'],
            'activity_execution_id' => $claim['activity_execution_id'],
            'activity_attempt_id' => $claim['activity_attempt_id'],
            'attempt_number' => $claim['attempt_number'],
            'activity_type' => $claim['activity_type'],
            'activity_class' => $claim['activity_class'],
            'idempotency_key' => $claim['idempotency_key'],
            'payload_codec' => $claim['payload_codec'],
            'arguments' => $claim['arguments'],
            'arguments_envelope' => $claim['arguments_envelope'],
            'retry_policy' => $claim['retry_policy'],
            'connection' => $claim['connection'],
            'queue' => $claim['queue'],
            'lease_owner' => $claim['lease_owner'],
            'lease_expires_at' => $claim['lease_expires_at'],
        ];
    }

    public function complete(string $attemptId, mixed $result, ?string $codec = null): array
    {
        $outcome = $this->dispatchingOutcome(
            ActivityOutcomeRecorder::recordForAttempt($attemptId, $result, null, $codec)
        );

        return [
            'recorded' => $outcome['recorded'],
            'task_id' => $attemptId,
            'reason' => $outcome['reason'],
            'next_task_id' => $outcome['next_task_id'],
        ];
    }

    public function fail(string $attemptId, Throwable|array|string $failure, ?string $codec = null): array
    {
        $outcome = $this->dispatchingOutcome(
            ActivityOutcomeRecorder::recordForAttempt($attemptId, null, self::throwable($failure), $codec)
        );

        return [
            'recorded' => $outcome['recorded'],
            'task_id' => $attemptId,
            'reason' => $outcome['reason'],
            'next_task_id' => $outcome['next_task_id'],
        ];
    }

    public function completeForClaim(string $attemptId, string $claimToken, mixed $result, ?string $codec = null): array
    {
        $outcome = $this->dispatchingOutcome(
            ActivityOutcomeRecorder::recordForAttempt($attemptId, $result, null, $codec, true, $claimToken)
        );

        return [
            'recorded' => $outcome['recorded'],
            'task_id' => $attemptId,
            'reason' => $outcome['reason'],
            'next_task_id' => $outcome['next_task_id'],
        ];
    }

    public function failForClaim(
        string $attemptId,
        string $claimToken,
        Throwable|array|string $failure,
        ?string $codec = null,
    ): array {
        $outcome = $this->dispatchingOutcome(
            ActivityOutcomeRecorder::recordForAttempt(
                $attemptId,
                null,
                self::throwable($failure),
                $codec,
                true,
                $claimToken,
            )
        );

        return [
            'recorded' => $outcome['recorded'],
            'task_id' => $attemptId,
            'reason' => $outcome['reason'],
            'next_task_id' => $outcome['next_task_id'],
        ];
    }

    public function heartbeatForClaim(string $attemptId, string $claimToken, array $progress = []): array
    {
        if (! ActivityAttemptClaimToken::matches($attemptId, $claimToken)) {
            return self::claimMismatchStatus($attemptId);
        }

        return $this->observeAttempt(
            $attemptId,
            true,
            HeartbeatProgress::normalizeForWrite($progress),
            null,
            $claimToken,
        );
    }

    public function status(string $attemptId): array
    {
        return $this->observeAttempt($attemptId, false);
    }

    /**
     * @internal Read canonical stop state against the original embedded claim.
     * @return array{can_continue: bool, cancel_requested: bool}
     */
    public function observeEmbeddedClaim(ActivityTaskClaim $claim): array
    {
        return ConfiguredV2Models::connection()->transaction(static function () use ($claim): array {
            $rows = self::lockedObservationRows($claim->attemptId());
            $attempt = $rows['attempt'];
            $execution = $rows['execution'];
            $run = $rows['run'];
            $task = $rows['task'];

            $currentIdentity = [
                'workflow_task_id' => $task?->id,
                'workflow_run_id' => $run?->id,
                'activity_execution_id' => $execution?->id,
                'activity_attempt_id' => $execution?->current_attempt_id,
                'attempt_number' => $execution?->attempt_count,
                'lease_owner' => $task?->lease_owner,
            ];
            if ($attempt === null || $task === null
                || $currentIdentity !== $claim->identity()
                || self::nonEmptyString($task->lease_owner) === null
                || $attempt->lease_owner !== $task->lease_owner
                || $attempt->workflow_run_id !== $run?->id
                || $attempt->attempt_number !== $task->attempt_count
                || $task->task_type !== TaskType::Activity
                || ($task->payload['activity_execution_id'] ?? null) !== $execution?->id) {
                return [
                    'can_continue' => false,
                    'cancel_requested' => false,
                ];
            }

            [$canContinue, $cancelRequested] = self::attemptContinuationState($attempt, $execution, $run, $task);

            return [
                'can_continue' => $canContinue,
                'cancel_requested' => $cancelRequested,
            ];
        });
    }

    public function heartbeat(string $attemptId, array $progress = []): array
    {
        return $this->observeAttempt($attemptId, true, HeartbeatProgress::normalizeForWrite($progress));
    }

    public function renewLease(string $attemptId, string $leaseOwner): array
    {
        $status = $this->observeAttempt($attemptId, true, null, $leaseOwner);

        return array_merge($status, [
            'lease_renewed' => $status['can_continue'],
            'server_time' => now()
                ->toJSON(),
        ]);
    }

    /**
     * @return array{
     *     can_continue: bool,
     *     cancel_requested: bool,
     *     reason: string|null,
     *     heartbeat_recorded: bool,
     *     workflow_instance_id: string|null,
     *     workflow_run_id: string|null,
     *     workflow_task_id: string|null,
     *     activity_execution_id: string|null,
     *     activity_attempt_id: string,
     *     attempt_number: int|null,
     *     run_status: string|null,
     *     run_closed_reason: string|null,
     *     run_closed_at: string|null,
     *     activity_status: string|null,
     *     attempt_status: string|null,
     *     task_status: string|null,
     *     lease_owner: string|null,
     *     lease_expires_at: string|null,
     *     last_heartbeat_at: string|null,
     * }
     */
    private function observeAttempt(
        string $attemptId,
        bool $renewLease,
        ?array $progress = null,
        ?string $leaseOwner = null,
        ?string $claimToken = null,
    ): array {
        return ConfiguredV2Models::connection()->transaction(static function () use (
            $attemptId,
            $renewLease,
            $progress,
            $leaseOwner,
            $claimToken
        ): array {
            $lockedRows = self::lockedObservationRows($attemptId);

            // A claim-bound heartbeat re-proves the claim while the attempt,
            // execution, run, and task rows are locked, before any renewal,
            // progress write, or cancellation close.
            if ($claimToken !== null && ! ActivityAttemptClaimToken::matches($attemptId, $claimToken)) {
                return self::claimMismatchStatus($attemptId);
            }

            $attempt = $lockedRows['attempt'];

            if (! $attempt instanceof ActivityAttempt) {
                return self::attemptStatus(
                    $attemptId,
                    null,
                    null,
                    null,
                    null,
                    false,
                    false,
                    'attempt_not_found',
                    false,
                );
            }

            $execution = $lockedRows['execution'];

            $run = $lockedRows['run'];
            $task = $lockedRows['task'];
            [$canContinue, $cancelRequested, $reason] = self::observationContinuationState(
                $attempt,
                $execution,
                $run,
                $task,
                $leaseOwner,
            );

            if (
                ! $canContinue
                && $cancelRequested
                && $renewLease
                && $leaseOwner === null
                && $run instanceof WorkflowRun
                && $execution instanceof ActivityExecution
            ) {
                self::closeCancelledAttempt($attempt, $execution, $run, $task);

                $attempt = $attempt->fresh();
                $execution = $execution->fresh();
                $task = $task?->fresh();
            }

            if ($canContinue && $renewLease && $progress !== null && RunPayloadProtection::version($run) !== null) {
                return self::attemptStatus(
                    $attemptId,
                    $attempt,
                    $execution,
                    $run,
                    $task,
                    false,
                    false,
                    'payload_envelope_unsupported',
                    false,
                );
            }

            if ($canContinue && $renewLease) {
                /** @var ActivityAttempt $attempt */
                /** @var ActivityExecution $execution */
                /** @var WorkflowRun $run */
                /** @var WorkflowTask $task */
                return self::renewObservedAttempt(
                    $attemptId,
                    $attempt,
                    $execution,
                    $run,
                    $task,
                    $leaseOwner,
                    $progress
                );
            }

            return self::attemptStatus(
                $attemptId,
                $attempt,
                $execution,
                $run,
                $task,
                $canContinue,
                $cancelRequested,
                $reason,
                false,
            );
        });
    }

    /**
     * Preserve the attempt/execution/run/task lock order within the owning transaction.
     *
     * @return array{attempt: ActivityAttempt|null, execution: ActivityExecution|null, run: WorkflowRun|null, task: WorkflowTask|null}
     */
    private static function lockedObservationRows(string $attemptId): array
    {
        $rows = ActivityRowLockOrder::lockForAttempt($attemptId);
        $attempt = $rows['attempt'];
        $execution = $rows['execution'];
        /** @var WorkflowRun|null $run */
        $run = $execution instanceof ActivityExecution
            ? WorkflowRun::query()->lockForUpdate()->find($execution->workflow_run_id)
            : null;
        /** @var WorkflowTask|null $task */
        $task = $attempt instanceof ActivityAttempt && is_string(
            $attempt->workflow_task_id
        ) && $attempt->workflow_task_id !== ''
            ? WorkflowTask::query()
                ->where('workflow_run_id', $attempt->workflow_run_id)
                ->lockForUpdate()
                ->find($attempt->workflow_task_id)
            : null;

        return [
            'attempt' => $attempt,
            'execution' => $execution,
            'run' => $run,
            'task' => $task,
        ];
    }

    /**
     * @return array{0: bool, 1: bool, 2: string|null}
     */
    private static function observationContinuationState(
        ActivityAttempt $attempt,
        ?ActivityExecution $execution,
        ?WorkflowRun $run,
        ?WorkflowTask $task,
        ?string $leaseOwner,
    ): array {
        if ($leaseOwner !== null && (self::nonEmptyString($leaseOwner) === null
            || $attempt->lease_owner !== $leaseOwner || $task?->lease_owner !== $leaseOwner)) {
            return [false, false, 'lease_owner_mismatch'];
        }

        return self::attemptContinuationState($attempt, $execution, $run, $task);
    }

    /**
     * @param array<string, mixed>|null $progress
     * @return array{
     *     can_continue: bool, cancel_requested: bool, reason: string|null, heartbeat_recorded: bool,
     *     workflow_instance_id: string|null, workflow_run_id: string|null, workflow_task_id: string|null,
     *     activity_execution_id: string|null, activity_attempt_id: string, attempt_number: int|null,
     *     run_status: string|null, run_closed_reason: string|null, run_closed_at: string|null,
     *     activity_status: string|null, attempt_status: string|null, task_status: string|null,
     *     lease_owner: string|null, lease_expires_at: string|null, last_heartbeat_at: string|null,
     * }
     */
    private static function renewObservedAttempt(
        string $attemptId,
        ActivityAttempt $attempt,
        ActivityExecution $execution,
        WorkflowRun $run,
        WorkflowTask $task,
        ?string $leaseOwner,
        ?array $progress,
    ): array {
        $heartbeatAt = now();
        $leaseExpiresAt = ActivityLease::expiresAt();
        if ($task->lease_expires_at !== null && $task->lease_expires_at->gt($leaseExpiresAt)) {
            $leaseExpiresAt = $task->lease_expires_at->copy();
        }

        if ($leaseOwner !== null) {
            // Runtime presence never acknowledges user heartbeat progress,
            // extends its deadline, or creates a durable history event.
            $attempt->forceFill([
                'lease_expires_at' => $leaseExpiresAt,
            ])->save();
            $task->forceFill([
                'lease_expires_at' => $leaseExpiresAt,
            ])->save();

            return self::attemptStatus($attemptId, $attempt, $execution, $run, $task, true, false, null, false);
        }
        $retryPolicy = is_array($execution->retry_policy) ? $execution->retry_policy : [];
        $heartbeatTimeout = is_int($retryPolicy['heartbeat_timeout'] ?? null)
            && $retryPolicy['heartbeat_timeout'] > 0
                ? $retryPolicy['heartbeat_timeout']
                : null;
        $heartbeatDeadlineAt = $heartbeatTimeout !== null
            ? $heartbeatAt->copy()
                ->addSeconds($heartbeatTimeout)
            : null;

        $execution->forceFill([
            'last_heartbeat_at' => $heartbeatAt,
            'heartbeat_deadline_at' => $heartbeatDeadlineAt,
        ])->save();

        $attempt->forceFill([
            'last_heartbeat_at' => $heartbeatAt,
            'lease_expires_at' => $leaseExpiresAt,
        ])->save();

        $task->forceFill([
            'lease_expires_at' => $leaseExpiresAt,
        ])->save();

        // The attempt row keeps the latest progress; history records it only
        // when it changed and the record interval has passed (#870).
        if (ActivityHeartbeatHistory::observe($attempt, $execution, $progress, $heartbeatAt)) {
            self::recordObservedHeartbeat($run, $execution, $attempt, $task, $heartbeatAt, $leaseExpiresAt);
        }

        self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

        return self::attemptStatus($attemptId, $attempt, $execution, $run, $task, true, false, null, true);
    }

    private static function recordObservedHeartbeat(
        WorkflowRun $run,
        ActivityExecution $execution,
        ActivityAttempt $attempt,
        WorkflowTask $task,
        CarbonInterface $heartbeatAt,
        CarbonInterface $leaseExpiresAt,
    ): void {
        if (ClosingRunOpenWork::abandonedAtClose($run, $execution)) {
            // Its run closed and left it running; nothing is appended after
            // the run's terminal event (#1117).
            return;
        }

        $payload = [
            'activity_execution_id' => $execution->id,
            'activity_attempt_id' => $attempt->id,
            'activity_class' => $execution->activity_class,
            'activity_type' => $execution->activity_type,
            'sequence' => $execution->sequence,
            'attempt_number' => $attempt->attempt_number,
            'heartbeat_at' => $heartbeatAt->toJSON(),
            'lease_expires_at' => $leaseExpiresAt->toJSON(),
            'activity' => ActivitySnapshot::fromExecution($execution),
            'activity_attempt' => [
                'id' => $attempt->id,
                'attempt_number' => $attempt->attempt_number,
                'status' => $attempt->status->value,
                'task_id' => $attempt->workflow_task_id,
                'lease_owner' => $attempt->lease_owner,
                'last_heartbeat_at' => $heartbeatAt->toJSON(),
                'lease_expires_at' => $leaseExpiresAt->toJSON(),
                'started_at' => $attempt->started_at?->toJSON(),
            ],
        ];

        if (is_array($attempt->last_heartbeat_progress)) {
            $payload['progress'] = $attempt->last_heartbeat_progress;
        }

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityHeartbeatRecorded, $payload, $task);
    }

    /**
     * @return array{0: bool, 1: bool, 2: string|null}
     */
    private static function attemptContinuationState(
        ActivityAttempt $attempt,
        ?ActivityExecution $execution,
        ?WorkflowRun $run,
        ?WorkflowTask $task,
    ): array {
        $abandoned = $run instanceof WorkflowRun && $execution instanceof ActivityExecution
            && (ActivityAbandonment::allows($run, $execution) || ClosingRunOpenWork::abandonedAtClose(
                $run,
                $execution
            ));
        if ($attempt->status !== ActivityAttemptStatus::Running) {
            if ($run instanceof WorkflowRun && $run->status === RunStatus::Cancelled && ! $abandoned) {
                return [false, true, 'run_cancelled'];
            }

            if ($run instanceof WorkflowRun && $run->status === RunStatus::Terminated) {
                return [false, true, 'run_terminated'];
            }

            return [false, $attempt->status === ActivityAttemptStatus::Cancelled, 'attempt_closed'];
        }

        if (! $execution instanceof ActivityExecution) {
            return [false, false, 'activity_execution_missing'];
        }

        if (! $run instanceof WorkflowRun) {
            return [false, false, 'workflow_run_missing'];
        }

        if ($run->status === RunStatus::Cancelled && ! $abandoned) {
            return [false, true, 'run_cancelled'];
        }

        if ($run->status === RunStatus::Terminated) {
            return [false, true, 'run_terminated'];
        }

        if ($execution->status === ActivityStatus::Cancelled) {
            return [false, true, 'activity_cancelled'];
        }

        if ($task instanceof WorkflowTask && $task->status === TaskStatus::Cancelled) {
            return [false, true, 'task_cancelled'];
        }

        if ($run->status->isTerminal() && ! $abandoned) {
            return [false, false, 'run_closed'];
        }

        if ($abandoned && ActivityTimeoutEnforcer::hasExpiredDeadline($execution, now())) {
            return [false, false, 'activity_deadline_elapsed'];
        }

        if ($execution->status !== ActivityStatus::Running) {
            return [false, false, 'activity_not_running'];
        }

        if (
            $execution->current_attempt_id !== $attempt->id
            || $execution->attempt_count !== $attempt->attempt_number
        ) {
            return [false, false, 'stale_attempt'];
        }

        if (! $task instanceof WorkflowTask) {
            return [false, false, 'task_not_found'];
        }

        if (
            $task->workflow_run_id !== $execution->workflow_run_id
            || ($task->payload['activity_execution_id'] ?? null) !== $execution->id
            || $task->attempt_count !== $attempt->attempt_number
        ) {
            return [false, false, 'stale_task'];
        }

        if ($task->status !== TaskStatus::Leased) {
            return [false, false, 'task_not_leased'];
        }

        $expiredReason = ActivityAttemptAuthority::expiredReason($task, $execution, now(), $run);
        if ($expiredReason !== null) {
            return [false, false, $expiredReason];
        }

        return [true, false, null];
    }

    private static function closeCancelledAttempt(
        ActivityAttempt $attempt,
        ActivityExecution $execution,
        WorkflowRun $run,
        ?WorkflowTask $task,
    ): void {
        $closedAt = now();

        if (in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
            $execution->forceFill([
                'status' => ActivityStatus::Cancelled,
                'closed_at' => $execution->closed_at ?? $closedAt,
            ])->save();
        }

        if ($attempt->status === ActivityAttemptStatus::Running) {
            $attempt->forceFill([
                'status' => ActivityAttemptStatus::Cancelled,
                'lease_expires_at' => null,
                'closed_at' => $attempt->closed_at ?? $closedAt,
            ])->save();
        }

        if ($task instanceof WorkflowTask && $task->status === TaskStatus::Leased) {
            $task->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
            ])->save();
        }

        ActivityCancellation::record($run, $execution, $task);

        self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
    }

    /**
     * @return array{
     *     can_continue: bool,
     *     cancel_requested: bool,
     *     reason: string|null,
     *     heartbeat_recorded: bool,
     *     workflow_instance_id: string|null,
     *     workflow_run_id: string|null,
     *     workflow_task_id: string|null,
     *     activity_execution_id: string|null,
     *     activity_attempt_id: string,
     *     attempt_number: int|null,
     *     run_status: string|null,
     *     activity_status: string|null,
     *     attempt_status: string|null,
     *     task_status: string|null,
     *     lease_owner: string|null,
     *     lease_expires_at: string|null,
     *     last_heartbeat_at: string|null,
     * }
     */
    /**
     * Refusal for a heartbeat without the claim's token. It carries no attempt,
     * task, run, or owner detail, whether or not the attempt exists.
     *
     * @return array<string, mixed>
     */
    private static function claimMismatchStatus(string $attemptId): array
    {
        return self::attemptStatus($attemptId, null, null, null, null, false, false, 'claim_mismatch', false);
    }

    private static function attemptStatus(
        string $attemptId,
        ?ActivityAttempt $attempt,
        ?ActivityExecution $execution,
        ?WorkflowRun $run,
        ?WorkflowTask $task,
        bool $canContinue,
        bool $cancelRequested,
        ?string $reason,
        bool $heartbeatRecorded,
    ): array {
        return [
            'can_continue' => $canContinue,
            'cancel_requested' => $cancelRequested,
            'reason' => $reason,
            'heartbeat_recorded' => $heartbeatRecorded,
            'workflow_instance_id' => self::nonEmptyString($run?->workflow_instance_id),
            'workflow_run_id' => self::nonEmptyString(
                $run?->id ?? $execution?->workflow_run_id ?? $attempt?->workflow_run_id
            ),
            'workflow_task_id' => self::nonEmptyString($task?->id ?? $attempt?->workflow_task_id),
            'activity_execution_id' => self::nonEmptyString($execution?->id ?? $attempt?->activity_execution_id),
            'activity_attempt_id' => $attemptId,
            'attempt_number' => is_int($attempt?->attempt_number) ? $attempt->attempt_number : null,
            'run_status' => $run?->status?->value,
            'run_closed_reason' => $run?->closed_reason,
            'run_closed_at' => $run?->closed_at?->toJSON(),
            'activity_status' => $execution?->status?->value,
            'attempt_status' => $attempt?->status?->value,
            'task_status' => $task?->status?->value,
            'lease_owner' => self::nonEmptyString($attempt?->lease_owner ?? $task?->lease_owner),
            'lease_expires_at' => $attempt?->lease_expires_at?->toJSON() ?? $task?->lease_expires_at?->toJSON(),
            'last_heartbeat_at' => $attempt?->last_heartbeat_at?->toJSON() ?? $execution?->last_heartbeat_at?->toJSON(),
            'heartbeat_deadline_at' => $execution?->heartbeat_deadline_at?->toJSON(),
        ];
    }

    /**
     * @param array{recorded: bool, reason: string|null, next_task: WorkflowTask|null} $outcome
     * @return array{recorded: bool, reason: string|null, next_task_id: string|null}
     */
    private static function dispatchingOutcome(array $outcome): array
    {
        $nextTask = $outcome['next_task'];

        if ($nextTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch($nextTask, boundedWorkflowTaskProjection: true);
        }

        return [
            'recorded' => $outcome['recorded'],
            'reason' => $outcome['reason'],
            'next_task_id' => $nextTask?->id,
        ];
    }

    /**
     * @param Throwable|array<string, mixed>|string $failure
     */
    private static function throwable(Throwable|array|string $failure): Throwable
    {
        if ($failure instanceof Throwable) {
            return $failure;
        }

        if (is_string($failure)) {
            return FailureFactory::restoreExternalWorkerFailure(
                [
                    'message' => $failure,
                ],
                RuntimeException::class,
                $failure,
                0,
            );
        }

        $message = is_string($failure['message'] ?? null)
            ? $failure['message']
            : 'External activity failed';
        $code = is_int($failure['code'] ?? null) ? $failure['code'] : 0;
        $class = is_string($failure['class'] ?? null) ? $failure['class'] : RuntimeException::class;

        return FailureFactory::restoreExternalWorkerFailure($failure, $class, $message, $code);
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    /**
     * Hydrate the relations the projection needs and dispatch into the
     * {@see HistoryProjectionRole} contract. Every projection emitted by the
     * activity bridge flows through this helper so the role contract is the
     * single entry point — no call site reaches into `RunSummaryProjector`
     * directly, and the relation-hydration shape lives in one place rather
     * than at each call site.
     *
     * @param list<string> $with
     */
    private static function projectRun(WorkflowRun $run, array $with = []): void
    {
        if ($with !== []) {
            $run = $run->fresh($with) ?? $run;
        }

        self::historyProjectionRole()->projectRun($run);
    }

    private static function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }
}
