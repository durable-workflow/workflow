<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Throwable;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\FailureCategory;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\ActivityLeaseExpiredException;
use Workflow\V2\Exceptions\ActivityTimeoutException;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\StandaloneActivity\StandaloneActivityHostType;

/**
 * Sweeps activity executions whose schedule-to-start or start-to-close
 * deadline has passed and fails them with a deterministic timeout record.
 *
 * @api Stable class surface consumed by the standalone workflow-server.
 *      The public static method signatures on this class are covered by
 *      the workflow package's semver guarantee. See docs/api-stability.md.
 */
final class ActivityTimeoutEnforcer
{
    /**
     * Find activity executions that have exceeded their schedule-to-start
     * or start-to-close deadline. Returns execution IDs.
     *
     * @return list<string>
     */
    public static function expiredExecutionIds(
        int $limit = 100,
        ?string $connection = null,
        ?string $queue = null,
        ?NamespaceScope $namespaces = null,
    ): array {
        return self::expiredExecutionQuery(now(), $connection, $queue, $namespaces)
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /**
     * Activity executions with a deadline at or before `$now`.
     *
     * @internal Also samples the timeouts other namespaces leave waiting.
     */
    public static function expiredExecutionQuery(
        CarbonInterface $now,
        ?string $connection = null,
        ?string $queue = null,
        ?NamespaceScope $namespaces = null,
    ) {
        $deadlineBoundary = self::deadlineBoundary($now);

        $query = ActivityExecution::query();
        $openStatuses = [ActivityStatus::Pending->value, ActivityStatus::Running->value];
        if ($query->getQuery()->getConnection()->getDriverName() === 'sqlite') {
            // SQLite's per-index averages can hide a small open set among many closed rows.
            $query->whereRaw('unlikely(status in (?, ?))', $openStatuses);
        } else {
            $query->whereIn('status', $openStatuses);
        }

        $query->where(static function ($query) use ($deadlineBoundary): void {
            $query->where(static function ($schedule) use ($deadlineBoundary): void {
                $schedule->where('status', ActivityStatus::Pending->value)
                    ->whereNotNull('schedule_deadline_at')
                    ->where('schedule_deadline_at', '<=', $deadlineBoundary);
            })->orWhere(static function ($close) use ($deadlineBoundary): void {
                $close->where('status', ActivityStatus::Running->value)
                    ->whereNotNull('close_deadline_at')
                    ->where('close_deadline_at', '<=', $deadlineBoundary);
            })->orWhere(static function ($scheduleToClose) use ($deadlineBoundary): void {
                $scheduleToClose->whereNotNull('schedule_to_close_deadline_at')
                    ->where('schedule_to_close_deadline_at', '<=', $deadlineBoundary);
            })->orWhere(static function ($heartbeat) use ($deadlineBoundary): void {
                $heartbeat->where('status', ActivityStatus::Running->value)
                    ->whereNotNull('heartbeat_deadline_at')
                    ->where('heartbeat_deadline_at', '<=', $deadlineBoundary);
            });
        });

        // Executions carry no namespace column; their run owns it.
        RequestedTaskScope::applyThroughRun($query, $connection, $queue, $namespaces);

        return $query;
    }

    /**
     * Enforce the timeout for a single activity execution. If the activity
     * has exhausted retries, records a terminal ActivityTimedOut event and
     * wakes the parent workflow. Otherwise, schedules a retry.
     *
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    public static function enforce(string $executionId): array
    {
        return self::enforceExpiredAttempt($executionId);
    }

    /**
     * Settle an expired original lease without claiming that its callback stopped.
     *
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    public static function enforceLeaseExpiry(string $taskId): array
    {
        $task = WorkflowTask::query()->find($taskId);
        $executionId = $task?->payload['activity_execution_id'] ?? null;

        return is_string($executionId)
            ? self::enforceExpiredAttempt($executionId, $taskId)
            : self::skipped('activity_execution_missing');
    }

    /**
     * Settle an original lease relinquished by its authenticated worker.
     *
     * The caller must retain the registration-incarnation fence until commit.
     * The original grant remains in history; this is explicit revocation, not
     * evidence that its natural deadline elapsed or that a callback stopped.
     *
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    public static function revokeWorkerLease(string $taskId, string $namespace, string $leaseOwner): array
    {
        $task = WorkflowTask::query()->find($taskId);
        $executionId = $task?->payload['activity_execution_id'] ?? null;

        return is_string($executionId)
            ? self::enforceExpiredAttempt($executionId, $taskId, [
                'namespace' => $namespace,
                'lease_owner' => $leaseOwner,
            ])
            : self::skipped('activity_execution_missing');
    }

    /**
     * @internal Shared with task claiming so a new attempt cannot erase an elapsed deadline.
     */
    public static function hasExpiredDeadline(ActivityExecution $execution, CarbonInterface $now): bool
    {
        return self::expiredDeadlineKind($execution, $now) !== null;
    }

    public static function expiredDeadlineKind(ActivityExecution $execution, CarbonInterface $now): ?string
    {
        return in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)
            ? self::resolveTimeoutKind($execution, $now)
            : null;
    }

    /**
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function enforceExpiredAttempt(
        string $executionId,
        ?string $expiredTaskId = null,
        ?array $revocation = null,
    ): array {
        try {
            return ConfiguredV2Models::connection()->transaction(static function () use (
                $executionId,
                $expiredTaskId,
                $revocation
            ): array {
                // Repair can already retain the run/task. Refuse contested
                // attempt rows rather than wait against a worker needing that run.
                $lockedRows = ActivityRowLockOrder::lockForExecution(
                    $executionId,
                    waitForLocks: $expiredTaskId === null
                );
                $attempt = $lockedRows['attempt'];
                $execution = $lockedRows['execution'];
                $snapshotAttemptId = $lockedRows['snapshot_attempt_id'];

                $executionReason = self::executionAvailabilityReason($execution);
                if ($executionReason !== null) {
                    return self::skipped($executionReason);
                }

                /** @var ActivityExecution $execution */
                $now = now();
                $timeoutKind = self::resolveTimeoutKind($execution, $now);
                $reason = self::timeoutSelectionRefusal($timeoutKind, $expiredTaskId, $revocation !== null)
                    ?? self::currentAttemptStateReason($execution, $attempt, $snapshotAttemptId);
                if ($reason !== null) {
                    return self::skipped($reason);
                }

                return self::enforceLockedTimeout(
                    $execution,
                    $attempt,
                    $timeoutKind,
                    $expiredTaskId,
                    $now,
                    $revocation
                );
            }, $expiredTaskId === null ? 3 : 1);
        } catch (Throwable $throwable) {
            if ($expiredTaskId !== null) {
                // The repair caller records its own candidate failure. Preserve
                // the storage error instead of reporting successful recovery.
                throw $throwable;
            }

            report($throwable);

            return [
                'enforced' => false,
                'reason' => $throwable->getMessage(),
                'next_task' => null,
            ];
        }
    }

    private static function executionAvailabilityReason(?ActivityExecution $execution): ?string
    {
        if ($execution === null) {
            return 'execution_not_found';
        }

        if (! in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
            return 'execution_already_terminal';
        }

        return null;
    }

    private static function timeoutSelectionRefusal(
        ?string $timeoutKind,
        ?string $expiredTaskId,
        bool $workerDeparted,
    ): ?string {
        if ($expiredTaskId !== null && $timeoutKind !== null && ! $workerDeparted) {
            // The timeout sweep owns declared business deadlines and its
            // diagnostics. Lease recovery must not consume that outcome.
            return 'activity_deadline_expired';
        }

        if ($timeoutKind === null && $expiredTaskId === null) {
            return 'no_deadline_expired';
        }

        return null;
    }

    /**
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function enforceLockedTimeout(
        ActivityExecution $execution,
        ?ActivityAttempt $attempt,
        ?string $timeoutKind,
        ?string $expiredTaskId,
        CarbonInterface $now,
        ?array $revocation,
    ): array {
        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->lock($revocation === null ? true : 'for update nowait')
            ->findOrFail($execution->workflow_run_id);

        if ($run->status->isTerminal() && ! ActivityAbandonment::allows($run, $execution)) {
            // A closed run takes no further history (#1117). The deadline sweep
            // closes an expired row of such a run so it stops selecting it on
            // every pass: an activity the close left running under the abandon
            // policy fails at its own schedule-to-close deadline, and any other
            // open row of a closed run, such as one left by a close before
            // upgrading, is cancelled. Lease expiry and worker revocation never
            // close a row here, because their ownership fences run below and
            // this path would bypass them.
            if (self::closesExpiredRowOfClosedRun($run, $execution, $timeoutKind, $expiredTaskId, $revocation)) {
                self::closeTimedOutAttempt(
                    $attempt,
                    self::openActivityTask($execution, null, true),
                    (string) $timeoutKind,
                    $now,
                    null,
                );
                $execution->forceFill([
                    'status' => ClosingRunOpenWork::abandonedAtClose($run, $execution)
                        ? ActivityStatus::Failed
                        : ActivityStatus::Cancelled,
                    'closed_at' => $execution->closed_at ?? $now,
                ])->save();
            }

            return self::skipped('run_already_terminal');
        }

        $existingTask = self::openActivityTask($execution, $expiredTaskId, $revocation === null);
        $leaseMetadata = $timeoutKind === null || $revocation !== null
            ? self::leaseLossMetadata($existingTask, $attempt, $run, $now, $revocation)
            : [];
        if ($leaseMetadata === null) {
            return self::skipped($revocation === null ? 'original_lease_not_expired' : 'lease_owner_mismatch');
        }
        if ($timeoutKind === null) {
            $timeoutKind = 'lease';
        } elseif ($timeoutKind !== 'lease') {
            $leaseMetadata = [];
        }

        self::closeTimedOutAttempt(
            $attempt,
            $existingTask,
            $timeoutKind,
            $now,
            $leaseMetadata['failure_reason'] ?? null
        );

        return self::settleTimeout($run, $execution, $existingTask, $attempt, $timeoutKind, $leaseMetadata);
    }

    /**
     * @param array<string, mixed>|null $revocation
     */
    private static function closesExpiredRowOfClosedRun(
        WorkflowRun $run,
        ActivityExecution $execution,
        ?string $timeoutKind,
        ?string $expiredTaskId,
        ?array $revocation,
    ): bool {
        // Only the declared-deadline sweep; lease paths keep their fences.
        if ($timeoutKind === null || $timeoutKind === 'lease' || $expiredTaskId !== null || $revocation !== null) {
            return false;
        }

        // A kept-running activity owns its lifetime until schedule-to-close.
        return ! ClosingRunOpenWork::abandonedAtClose($run, $execution) || $timeoutKind === 'schedule_to_close';
    }

    private static function originalLeaseMatches(?WorkflowTask $task, ?ActivityAttempt $attempt): bool
    {
        return $task instanceof WorkflowTask
            && $attempt instanceof ActivityAttempt
            && $task->id === $attempt->workflow_task_id
            && $task->status === TaskStatus::Leased
            && $task->attempt_count === $attempt->attempt_number
            && $task->lease_owner === $attempt->lease_owner
            && $task->lease_expires_at !== null;
    }

    private static function leaseLossMetadata(
        ?WorkflowTask $task,
        ?ActivityAttempt $attempt,
        WorkflowRun $run,
        CarbonInterface $now,
        ?array $revocation,
    ): ?array {
        if (! self::originalLeaseMatches($task, $attempt)) {
            return null;
        }
        /** @var WorkflowTask $task */
        /** @var ActivityAttempt $attempt */
        $authorized = $revocation === null
            ? $now->gte($task->lease_expires_at)
            : $run->namespace === $revocation['namespace']
                && $task->namespace === $revocation['namespace']
                && $task->lease_owner === $revocation['lease_owner']
                && $attempt->status === ActivityAttemptStatus::Running;
        if (! $authorized) {
            return null;
        }

        $revoked = $revocation !== null && $now->lt($task->lease_expires_at);

        return array_merge([
            'failure_reason' => $revoked ? 'worker_deregistered' : 'lease_expired',
            'lease_expires_at' => $task->lease_expires_at->toJSON(),
            'lease_owner' => $task->lease_owner,
        ], ! $revoked ? [] : [
            'lease_revoked_at' => $now->toJSON(),
        ]);
    }

    private static function closeTimedOutAttempt(
        ?ActivityAttempt $attempt,
        ?WorkflowTask $task,
        string $timeoutKind,
        CarbonInterface $now,
        ?string $leaseReason,
    ): void {
        if ($attempt instanceof ActivityAttempt && $attempt->status === ActivityAttemptStatus::Running) {
            $attempt->forceFill([
                'status' => $timeoutKind === 'lease' ? ActivityAttemptStatus::Expired : ActivityAttemptStatus::Failed,
                'lease_expires_at' => null,
                'closed_at' => $attempt->closed_at ?? $now,
            ])->save();
        }

        if ($task instanceof WorkflowTask) {
            $task->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
                'last_error' => $timeoutKind === 'lease' ? ($leaseReason ?? 'lease_expired') : null,
            ])->save();
        }
    }

    /**
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function settleTimeout(
        WorkflowRun $run,
        ActivityExecution $execution,
        ?WorkflowTask $task,
        ?ActivityAttempt $attempt,
        string $timeoutKind,
        array $leaseMetadata,
    ): array {
        ActivityHeartbeatHistory::recordPendingBeforeClose($run, $execution, $attempt, $task);

        $attemptCount = max(1, (int) $execution->attempt_count);
        $canRetry = $attemptCount < ActivityRetryPolicy::maxAttemptsFromSnapshot($execution);
        if ($timeoutKind === 'lease') {
            $canRetry = $canRetry && ! ActivityRetryPolicy::isNonRetryableFailure(
                $execution,
                new ActivityLeaseExpiredException(self::timeoutMessage($execution, $timeoutKind)),
            );
        }

        // Schedule-to-close covers the entire lifecycle across all retries.
        if ($canRetry && $timeoutKind !== 'schedule_to_close') {
            return self::scheduleRetry($run, $execution, $task, $attempt, $timeoutKind, $attemptCount, $leaseMetadata);
        }

        return self::recordTerminalTimeout(
            $run,
            $execution,
            $task,
            $attempt,
            $timeoutKind,
            $attemptCount,
            $leaseMetadata
        );
    }

    private static function deadlineBoundary(CarbonInterface $deadline): string
    {
        return $deadline->format((new ActivityExecution())->getDateFormat());
    }

    private static function resolveTimeoutKind(ActivityExecution $execution, $now): ?string
    {
        // Schedule-to-close applies to both Pending and Running — it covers the
        // entire lifetime from scheduling through completion across all retries.
        if (
            $execution->schedule_to_close_deadline_at !== null
            && $now->gte($execution->schedule_to_close_deadline_at)
        ) {
            return 'schedule_to_close';
        }

        if (
            $execution->status === ActivityStatus::Pending
            && $execution->schedule_deadline_at !== null
            && $now->gte($execution->schedule_deadline_at)
        ) {
            return 'schedule_to_start';
        }

        if (
            $execution->status === ActivityStatus::Running
            && $execution->heartbeat_deadline_at !== null
            && $now->gte($execution->heartbeat_deadline_at)
        ) {
            return 'heartbeat';
        }

        if (
            $execution->status === ActivityStatus::Running
            && $execution->close_deadline_at !== null
            && $now->gte($execution->close_deadline_at)
        ) {
            return 'start_to_close';
        }

        return null;
    }

    /**
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function scheduleRetry(
        WorkflowRun $run,
        ActivityExecution $execution,
        ?WorkflowTask $existingTask,
        ?ActivityAttempt $attempt,
        string $timeoutKind,
        int $attemptCount,
        array $leaseMetadata = [],
    ): array {
        $now = now();
        $maxAttempts = ActivityRetryPolicy::maxAttemptsFromSnapshot($execution);
        $message = self::timeoutMessage($execution, $timeoutKind);
        $backoffSeconds = ActivityRetryPolicy::backoffSecondsFromSnapshot($execution, $attemptCount);
        $retryAvailableAt = $now->copy()
            ->addSeconds($backoffSeconds);

        $scheduleToStartTimeout = self::scheduleToStartTimeoutFromPolicy($execution);
        $newScheduleDeadline = $scheduleToStartTimeout !== null
            ? $retryAvailableAt->copy()
                ->addSeconds($scheduleToStartTimeout)
            : null;
        $isLocalActivity = LocalActivityRuntime::isExecution($execution);

        $execution->forceFill([
            'status' => ActivityStatus::Pending,
            'last_heartbeat_at' => null,
            'close_deadline_at' => null,
            'heartbeat_deadline_at' => null,
            'schedule_deadline_at' => $newScheduleDeadline,
        ])->save();

        /** @var WorkflowTask $retryTask */
        $retryTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => $isLocalActivity ? TaskType::Workflow->value : TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $retryAvailableAt,
            'payload' => $isLocalActivity ? LocalActivityRuntime::workflowTaskPayload($execution, [
                'retry_after_attempt_id' => $attempt?->id ?? $execution->current_attempt_id,
                'retry_after_attempt' => $attemptCount,
                'retry_backoff_seconds' => $backoffSeconds,
                'retry_reason' => LocalActivityRuntime::RETRY_REASON_TIMEOUT,
                'timeout_kind' => $timeoutKind,
            ]) : [
                'activity_execution_id' => $execution->id,
                'retry_of_task_id' => $existingTask?->id,
                'retry_after_attempt_id' => $attempt?->id ?? $execution->current_attempt_id,
                'retry_after_attempt' => $attemptCount,
                'retry_backoff_seconds' => $backoffSeconds,
                'max_attempts' => $maxAttempts === PHP_INT_MAX ? null : $maxAttempts,
                'retry_policy' => $execution->retry_policy,
                'timeout_kind' => $timeoutKind,
            ],
            'connection' => $isLocalActivity ? $run->connection : $execution->connection,
            'queue' => $isLocalActivity ? $run->queue : $execution->queue,
            'compatibility' => $run->compatibility,
            'attempt_count' => $attemptCount,
        ]);

        $payload = [
            'activity_execution_id' => $execution->id,
            'activity_attempt_id' => $attempt?->id ?? $execution->current_attempt_id,
            'activity_class' => $execution->activity_class,
            'activity_type' => $execution->activity_type,
            'sequence' => $execution->sequence,
            'retry_task_id' => $retryTask->id,
            'retry_of_task_id' => $existingTask?->id,
            'retry_available_at' => $retryAvailableAt->toJSON(),
            'retry_backoff_seconds' => $backoffSeconds,
            'retry_after_attempt_id' => $attempt?->id ?? $execution->current_attempt_id,
            'retry_after_attempt' => $attemptCount,
            'retry_reason' => $isLocalActivity
                ? LocalActivityRuntime::RETRY_REASON_TIMEOUT
                : null,
            'max_attempts' => $maxAttempts === PHP_INT_MAX ? null : $maxAttempts,
            'retry_policy' => $execution->retry_policy,
            'timeout_kind' => $timeoutKind,
            'message' => $message,
            'activity' => ActivitySnapshot::fromExecution($execution),
        ];

        if ($timeoutKind === 'lease') {
            unset($payload['timeout_kind']);
            $payload = array_merge($payload, $leaseMetadata, [
                'retry_reason' => $leaseMetadata['failure_reason'] ?? 'lease_expired',
            ]);
            $retryPayload = $retryTask->payload;
            unset($retryPayload['timeout_kind']);
            $retryTask->forceFill([
                'payload' => array_merge($retryPayload, $leaseMetadata, [
                    'retry_reason' => $leaseMetadata['failure_reason'] ?? 'lease_expired',
                ]),
            ])->save();
        }

        if ($isLocalActivity) {
            $payload = LocalActivityRuntime::eventPayload($payload);
        }

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityRetryScheduled, array_filter(
            $payload,
            static fn (mixed $value): bool => $value !== null
        ), $existingTask);

        self::projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

        return [
            'enforced' => true,
            'reason' => null,
            'next_task' => $retryTask,
        ];
    }

    /**
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function recordTerminalTimeout(
        WorkflowRun $run,
        ActivityExecution $execution,
        ?WorkflowTask $existingTask,
        ?ActivityAttempt $attempt,
        string $timeoutKind,
        int $attemptCount,
        array $leaseMetadata = [],
    ): array {
        $now = now();
        $message = self::timeoutMessage($execution, $timeoutKind);
        $exceptionClass = $timeoutKind === 'lease' ? ActivityLeaseExpiredException::class : ActivityTimeoutException::class;
        $failureCategory = $timeoutKind === 'lease' ? FailureCategory::Internal : FailureCategory::Timeout;

        $execution->forceFill([
            'status' => ActivityStatus::Failed,
            'closed_at' => $now,
        ])->save();

        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->create([
            'workflow_run_id' => $run->id,
            'source_kind' => 'activity_execution',
            'source_id' => $execution->id,
            'propagation_kind' => $timeoutKind === 'lease' ? 'activity' : 'timeout',
            'failure_category' => $failureCategory->value,
            'non_retryable' => $timeoutKind === 'lease'
                && ActivityRetryPolicy::isNonRetryableFailure($execution, new ActivityLeaseExpiredException($message)),
            'handled' => false,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'file' => '',
            'line' => 0,
            'trace_preview' => '',
        ]);

        $parallelMetadataPath = ParallelChildGroup::metadataPathForSequence($run, (int) $execution->sequence);
        $parallelMetadata = ParallelChildGroup::payloadForPath($parallelMetadataPath);

        $payload = [
            'activity_execution_id' => $execution->id,
            'activity_attempt_id' => $attempt?->id ?? $execution->current_attempt_id,
            'activity_class' => $execution->activity_class,
            'activity_type' => $execution->activity_type,
            'sequence' => $execution->sequence,
            'attempt_number' => $attemptCount,
            'failure_id' => $failure->id,
            'failure_category' => $failureCategory->value,
            'timeout_kind' => $timeoutKind,
            'message' => $message,
            'exception_class' => $exceptionClass,
            'schedule_deadline_at' => $execution->schedule_deadline_at?->toIso8601String(),
            'close_deadline_at' => $execution->close_deadline_at?->toIso8601String(),
            'schedule_to_close_deadline_at' => $execution->schedule_to_close_deadline_at?->toIso8601String(),
            'heartbeat_deadline_at' => $execution->heartbeat_deadline_at?->toIso8601String(),
            'activity' => ActivitySnapshot::fromExecution($execution),
        ];

        if ($timeoutKind === 'lease') {
            unset($payload['timeout_kind']);
            unset($payload['schedule_deadline_at'], $payload['close_deadline_at'], $payload['schedule_to_close_deadline_at'], $payload['heartbeat_deadline_at']);
            $payload = array_merge($payload, $leaseMetadata, [
                'non_retryable' => (bool) $failure->non_retryable,
            ]);
        }

        if (LocalActivityRuntime::isExecution($execution)) {
            $payload = LocalActivityRuntime::eventPayload($payload);
        }

        $resolutionEvent = WorkflowHistoryEvent::record(
            $run,
            $timeoutKind === 'lease' ? HistoryEventType::ActivityFailed : HistoryEventType::ActivityTimedOut,
            array_merge($payload, $parallelMetadata ?? []),
            $existingTask
        );
        ParallelGroupCancellation::recordBeforeWake($run, $resolutionEvent);

        LifecycleEventDispatcher::activityFailed(
            $run,
            (string) $execution->id,
            (string) ($execution->activity_type ?? $execution->activity_class),
            (string) $execution->activity_class,
            (int) $execution->sequence,
            $attemptCount,
            $exceptionClass,
            $message,
        );
        LifecycleEventDispatcher::failureRecorded(
            $run,
            (string) $failure->id,
            'activity_execution',
            (string) $execution->id,
            $exceptionClass,
            $message,
        );

        if ($run->status->isTerminal() && ActivityAbandonment::allows($run, $execution)) {
            self::projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));
            return [
                'enforced' => true,
                'reason' => null,
                'next_task' => null,
            ];
        }

        // A standalone-activity host run has no workflow code to resume:
        // close the host run as Failed instead of scheduling a workflow-task
        // resume row that no worker will be able to drive.
        if (StandaloneActivityHostType::isHostRun($run)) {
            self::closeStandaloneHostRunAfterTimeout(
                $run,
                $execution,
                $failure,
                $exceptionClass,
                $message,
                $now,
                $timeoutKind === 'lease' ? 'failed' : 'timed_out'
            );

            self::projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

            return [
                'enforced' => true,
                'reason' => null,
                'next_task' => null,
            ];
        }

        // Check if parallel group needs to wake the workflow.
        if (
            $parallelMetadataPath !== []
            && ! ParallelChildGroup::shouldWakeParentOnActivityClosure(
                $run,
                $parallelMetadataPath,
                ActivityStatus::Failed,
                lockHistoryForUpdate: true,
            )
        ) {
            self::projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

            return [
                'enforced' => true,
                'reason' => null,
                'next_task' => null,
            ];
        }

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $now,
            'payload' => LocalActivityRuntime::isExecution($execution)
                ? LocalActivityRuntime::workflowTaskPayload($execution, [
                    'workflow_event_type' => HistoryEventType::ActivityTimedOut->value,
                    'timeout_kind' => $timeoutKind,
                ])
                : [],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        self::projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

        return [
            'enforced' => true,
            'reason' => null,
            'next_task' => $resumeTask,
        ];
    }

    private static function closeStandaloneHostRunAfterTimeout(
        WorkflowRun $run,
        ActivityExecution $execution,
        WorkflowFailure $failure,
        string $exceptionClass,
        string $message,
        CarbonInterface $now,
        string $closedReason,
    ): void {
        $run->forceFill([
            'status' => RunStatus::Failed,
            'closed_reason' => $closedReason,
            'closed_at' => $now,
            'last_progress_at' => $now,
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowFailed, [
            'failure_id' => $failure->id,
            'source_kind' => 'activity_execution',
            'source_id' => $execution->id,
            'failure_category' => $failure->failure_category->value,
            'non_retryable' => (bool) $failure->non_retryable,
            'exception_type' => null,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'exception' => [
                'class' => $exceptionClass,
                'message' => $message,
                'code' => 0,
                'file' => '',
                'line' => 0,
                'trace' => [],
                'properties' => [],
            ],
        ]);

        LifecycleEventDispatcher::workflowFailed($run, $exceptionClass, $message);
    }

    private static function timeoutMessage(ActivityExecution $execution, string $timeoutKind): string
    {
        $label = $execution->activity_type ?? $execution->activity_class;

        return match ($timeoutKind) {
            'lease' => sprintf('Activity %s lost its original task lease before the attempt settled.', $label),
            'schedule_to_start' => sprintf(
                'Activity %s schedule-to-start deadline expired at %s.',
                $label,
                $execution->schedule_deadline_at->toIso8601String(),
            ),
            'schedule_to_close' => sprintf(
                'Activity %s schedule-to-close deadline expired at %s.',
                $label,
                $execution->schedule_to_close_deadline_at->toIso8601String(),
            ),
            'heartbeat' => sprintf(
                'Activity %s heartbeat deadline expired at %s (last heartbeat: %s).',
                $label,
                $execution->heartbeat_deadline_at->toIso8601String(),
                $execution->last_heartbeat_at?->toIso8601String() ?? 'never',
            ),
            default => sprintf(
                'Activity %s start-to-close deadline expired at %s.',
                $label,
                $execution->close_deadline_at->toIso8601String(),
            ),
        };
    }

    private static function currentAttemptStateReason(
        ActivityExecution $execution,
        ?ActivityAttempt $attempt,
        ?string $snapshotAttemptId,
    ): ?string {
        if ($execution->status !== ActivityStatus::Running) {
            return null;
        }

        if (
            $snapshotAttemptId === null
            || $execution->current_attempt_id !== $snapshotAttemptId
        ) {
            return 'current_attempt_changed';
        }

        if (! $attempt instanceof ActivityAttempt) {
            return 'current_attempt_not_found';
        }

        if (
            $attempt->activity_execution_id !== $execution->id
            || $attempt->attempt_number !== (int) $execution->attempt_count
        ) {
            return 'current_attempt_changed';
        }

        // Lease repair closes the current attempt before the timeout sweep.
        // It does not cancel the execution's deadlines or change its identity.
        if (! in_array($attempt->status, [ActivityAttemptStatus::Running, ActivityAttemptStatus::Expired], true)) {
            return 'current_attempt_not_running';
        }

        return null;
    }

    private static function openActivityTask(
        ActivityExecution $execution,
        ?string $taskId = null,
        bool $waitForLocks = true,
    ): ?WorkflowTask {
        return WorkflowTask::query()
            ->where('workflow_run_id', $execution->workflow_run_id)
            ->where('task_type', TaskType::Activity->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->where('payload->activity_execution_id', $execution->id)
            ->when($taskId !== null, static fn ($query) => $query->whereKey($taskId))
            ->lock($waitForLocks ? true : 'for update nowait')
            ->first();
    }

    private static function scheduleToStartTimeoutFromPolicy(ActivityExecution $execution): ?int
    {
        $policy = is_array($execution->retry_policy) ? $execution->retry_policy : [];
        $value = $policy['schedule_to_start_timeout'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * @return array{enforced: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function skipped(string $reason): array
    {
        return [
            'enforced' => false,
            'reason' => $reason,
            'next_task' => null,
        ];
    }

    private static function projectRun(WorkflowRun $run): void
    {
        self::historyProjectionRole()->projectRun($run);
    }

    private static function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }
}
