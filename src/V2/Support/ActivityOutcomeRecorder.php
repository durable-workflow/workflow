<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Support\Facades\DB;
use Throwable;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\Serializer;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\FailureCategory;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\RestoredWorkflowException;
use Workflow\V2\Exceptions\StructuralLimitExceededException;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\StandaloneActivity\StandaloneActivityHostType;

final class ActivityOutcomeRecorder
{
    /**
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    public static function record(
        string $taskId,
        string $attemptId,
        int $attemptCount,
        mixed $result,
        ?Throwable $throwable,
        int $maxAttempts,
        int $backoffSeconds,
        ?string $codec = null,
        ?int $admissionDeadline = null,
        bool $embeddedProtection = false,
        bool $claimBound = false,
        ?string $claimToken = null,
    ): array {
        // A remote settlement must prove the claim before any refusal path can
        // append audit history or change task, attempt, or run state.
        if ($claimBound && ! ActivityAttemptClaimToken::matches($attemptId, $claimToken)) {
            return self::ignored('claim_mismatch');
        }

        $sqlite = (new ActivityAttempt())->getConnection()
            ->getDriverName() === 'sqlite';
        $attemptedOutcome = $throwable === null ? 'completed' : 'failed';
        $preparedProtectedResult = null;
        if (! $sqlite) {
            $refused = self::refusedExpiredAttempt(
                $taskId,
                $attemptId,
                $attemptCount,
                $attemptedOutcome,
                $admissionDeadline,
            );
            if ($refused !== null) {
                return $refused;
            }
        }

        return SqliteTransaction::forTask($taskId, static function () use (
            $taskId,
            $attemptId,
            $attemptCount,
            $result,
            $throwable,
            $maxAttempts,
            $backoffSeconds,
            $codec,
            $sqlite,
            $attemptedOutcome,
            $admissionDeadline,
            $embeddedProtection,
            $claimBound,
            $claimToken,
            &$preparedProtectedResult,
        ): array {
            // Even an unlocked SQLite read can wait behind an exclusive writer.
            // Keep the refusal metadata behind the original bounded admission.
            if ($sqlite) {
                $refused = self::refusedExpiredAttempt(
                    $taskId,
                    $attemptId,
                    $attemptCount,
                    $attemptedOutcome,
                    $admissionDeadline,
                );
                if ($refused !== null) {
                    return $refused;
                }
            }

            /** @var WorkflowTask|null $task */
            $task = WorkflowTask::query()
                ->lockForUpdate()
                ->find($taskId);

            if (! $task instanceof WorkflowTask) {
                return self::ignored('task_not_found');
            }

            $activityExecutionId = $task->payload['activity_execution_id'] ?? null;

            if (! is_string($activityExecutionId) || $activityExecutionId === '') {
                return self::ignored('activity_execution_missing');
            }

            /** @var ActivityExecution $lockedExecution */
            $lockedExecution = ActivityExecution::query()
                ->lockForUpdate()
                ->findOrFail($activityExecutionId);

            if ($task->workflow_run_id !== $lockedExecution->workflow_run_id) {
                return self::ignored('stale_task');
            }

            if (! ActivityAttempt::query()
                ->whereKey($attemptId)
                ->where('workflow_run_id', $lockedExecution->workflow_run_id)
                ->where('activity_execution_id', $lockedExecution->id)
                ->where('workflow_task_id', $task->id)
                ->exists()) {
                return self::ignored('stale_attempt');
            }

            // Re-prove the claim while the task and execution rows are locked,
            // before the run is locked or any outcome state is written.
            if ($claimBound && ! ActivityAttemptClaimToken::matches($attemptId, $claimToken)) {
                return self::ignored('claim_mismatch');
            }

            /** @var WorkflowRun $run */
            $run = WorkflowRun::query()
                ->lockForUpdate()
                ->findOrFail($lockedExecution->workflow_run_id);

            $protectionVersion = RunPayloadProtection::version($run);
            if ($protectionVersion !== null && ! $embeddedProtection) {
                return self::ignored('payload_envelope_unsupported');
            }

            $abandoned = ActivityAbandonment::allows($run, $lockedExecution);
            if (in_array($run->status, [RunStatus::Completed, RunStatus::Failed], true) && ! $abandoned) {
                // The run's own code closed it without this activity (#1117).
                // Nothing is appended after its terminal event: an activity
                // left running under the abandon policy closes with its own
                // outcome, any other is cancelled, and the worker is told
                // run_closed.
                $keptRunning = ClosingRunOpenWork::abandonedAtClose($run, $lockedExecution);
                $closedStatus = ! $keptRunning
                    ? ActivityStatus::Cancelled
                    : ($throwable === null ? ActivityStatus::Completed : ActivityStatus::Failed);

                if (in_array($lockedExecution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
                    $lockedExecution->forceFill([
                        'status' => $closedStatus,
                        'closed_at' => $lockedExecution->closed_at ?? now(),
                    ])->save();
                }

                self::closeAttempt($attemptId, match ($closedStatus) {
                    ActivityStatus::Completed => ActivityAttemptStatus::Completed,
                    ActivityStatus::Failed => ActivityAttemptStatus::Failed,
                    default => ActivityAttemptStatus::Cancelled,
                });

                if (in_array($task->status, [TaskStatus::Ready, TaskStatus::Leased], true)) {
                    $task->forceFill([
                        'status' => $keptRunning ? TaskStatus::Completed : TaskStatus::Cancelled,
                        'lease_expires_at' => null,
                    ])->save();
                }

                self::projectRun($run);

                return self::ignored('run_closed');
            }

            if (in_array($run->status, [RunStatus::Cancelled, RunStatus::Terminated], true) && ! $abandoned) {
                $reason = $run->status === RunStatus::Terminated
                    ? 'run_terminated'
                    : 'run_cancelled';

                $lockedExecution->forceFill([
                    'status' => ActivityStatus::Cancelled,
                    'closed_at' => $lockedExecution->closed_at ?? now(),
                ])->save();

                self::closeAttempt($attemptId, ActivityAttemptStatus::Cancelled);

                $task->forceFill([
                    'status' => TaskStatus::Cancelled,
                    'lease_expires_at' => null,
                ])->save();

                ActivityCancellation::record($run, $lockedExecution, $task);

                self::projectRun($run);

                return self::ignored($reason);
            }

            // Ignore late activity outcomes once the lease has been reclaimed or a newer
            // attempt has already been claimed for this execution.
            if (
                $task->status !== TaskStatus::Leased
                || $task->attempt_count !== $attemptCount
                || $lockedExecution->attempt_count !== $attemptCount
                || $lockedExecution->current_attempt_id !== $attemptId
            ) {
                self::closeAttemptIfStale($run, $attemptId);
                ActivityOutcomeRejection::record(
                    $run,
                    $lockedExecution,
                    $task,
                    $attemptId,
                    $attemptCount,
                    $attemptedOutcome,
                    'stale_attempt',
                );

                return self::ignored('stale_attempt');
            }

            if ($abandoned && ActivityTimeoutEnforcer::hasExpiredDeadline($lockedExecution, now())) {
                return self::ignored('activity_deadline_elapsed');
            }

            $refusal = self::expiredOutcome(
                $run,
                $lockedExecution,
                $task,
                $attemptId,
                $attemptCount,
                $attemptedOutcome
            );
            if ($refusal !== null) {
                return $refusal;
            }

            $runCodec = is_string($run->payload_codec) && $run->payload_codec !== ''
                ? $run->payload_codec
                : null;
            $encodedSuccessfulResult = null;

            if ($throwable === null) {
                $namespace = is_string($run->namespace) ? $run->namespace : null;
                if ($protectionVersion === null) {
                    $encodedSuccessfulResult = self::serializeWithCodec(
                        $result,
                        $codec,
                        self::preferredPayloadCodec($lockedExecution, $runCodec),
                    );
                    $encodedSuccessfulResult['blob'] = ExternalPayloads::externalizeForNamespace(
                        $encodedSuccessfulResult['blob'],
                        $encodedSuccessfulResult['codec'],
                        $namespace,
                    );
                } else {
                    // A storage transaction retry republishes the same encrypted
                    // result and external reference for this attempt.
                    $payloadCodec = self::preferredPayloadCodec($lockedExecution, $runCodec)
                        ?? CodecRegistry::defaultCodec();
                    $preparedProtectedResult ??= ExternalPayloads::externalizeForNamespace(
                        RunPayloadProtection::seal(
                            $protectionVersion,
                            $namespace,
                            $payloadCodec,
                            'activity_result',
                            $result
                        ),
                        $payloadCodec,
                        $namespace,
                    );
                    $encodedSuccessfulResult = [
                        'codec' => $payloadCodec,
                        'blob' => $preparedProtectedResult,
                    ];
                }

                StructuralLimits::logWarning(
                    StructuralLimits::warnApproachingPayloadSize($encodedSuccessfulResult['blob']),
                    [
                        'workflow_run_id' => $run->id,
                        'workflow_type' => $run->workflow_type,
                        'payload_site' => 'activity_output',
                        'activity_class' => $lockedExecution->activity_class,
                        'activity_type' => $lockedExecution->activity_type,
                        'activity_execution_id' => $lockedExecution->id,
                    ],
                );

                try {
                    StructuralLimits::guardPayloadSize($encodedSuccessfulResult['blob']);
                } catch (StructuralLimitExceededException $limitExceeded) {
                    $throwable = $limitExceeded;
                    $encodedSuccessfulResult = null;
                }
            }

            $exceptionPayload = null;
            $encodedException = null;
            if ($throwable !== null) {
                $exceptionPayload = self::failurePayload($throwable, $codec, $protectionVersion === null);
                $encodedException = self::serializeWithCodec($exceptionPayload, null, $runCodec);
            }

            // Payload preparation can outlive a claim even while its rows stay locked.
            $refusal = self::expiredOutcome(
                $run,
                $lockedExecution,
                $task,
                $attemptId,
                $attemptCount,
                $attemptedOutcome
            );
            if ($refusal !== null) {
                return $refusal;
            }

            if (in_array($run->status, [RunStatus::Completed, RunStatus::Failed], true)) {
                $lockedExecution->forceFill([
                    'status' => $throwable === null ? ActivityStatus::Completed : ActivityStatus::Failed,
                    'result' => $throwable === null
                        ? $encodedSuccessfulResult['blob']
                        : $lockedExecution->result,
                    'payload_codec' => $throwable === null
                        ? $encodedSuccessfulResult['codec']
                        : $lockedExecution->payload_codec,
                    'exception' => $throwable === null
                        ? $lockedExecution->exception
                        : $encodedException['blob'],
                    'closed_at' => $lockedExecution->closed_at ?? now(),
                ])->save();

                self::closeAttempt(
                    $attemptId,
                    $throwable === null ? ActivityAttemptStatus::Completed : ActivityAttemptStatus::Failed,
                );

                $task->forceFill([
                    'status' => TaskStatus::Completed,
                    'lease_expires_at' => null,
                ])->save();

                self::projectRun($run);

                return self::recorded(null);
            }

            $parallelMetadataPath = ParallelChildGroup::metadataPathForActivity($run, $lockedExecution);
            $parallelMetadata = ParallelChildGroup::payloadForPath($parallelMetadataPath);
            $resolutionEvent = null;

            $refusal = self::expiredOutcome(
                $run,
                $lockedExecution,
                $task,
                $attemptId,
                $attemptCount,
                $attemptedOutcome
            );
            if ($refusal !== null) {
                return $refusal;
            }

            ActivityHeartbeatHistory::recordPendingBeforeClose(
                $run,
                $lockedExecution,
                ActivityAttempt::query()->find($attemptId),
                $task,
            );

            if ($throwable === null) {
                $lockedExecution->forceFill([
                    'status' => ActivityStatus::Completed,
                    'result' => $encodedSuccessfulResult['blob'],
                    'payload_codec' => $encodedSuccessfulResult['codec'],
                    'exception' => null,
                    'closed_at' => now(),
                ])->save();

                $resolutionEvent = WorkflowHistoryEvent::record($run, HistoryEventType::ActivityCompleted, array_merge([
                    'activity_execution_id' => $lockedExecution->id,
                    'activity_attempt_id' => $attemptId,
                    'activity_class' => $lockedExecution->activity_class,
                    'activity_type' => $lockedExecution->activity_type,
                    'sequence' => $lockedExecution->sequence,
                    'attempt_number' => $attemptCount,
                    'result' => ExternalPayloads::historyValue(
                        $lockedExecution->result,
                        $encodedSuccessfulResult['codec'],
                        is_string($run->namespace) ? $run->namespace : null,
                    ),
                    'payload_codec' => $encodedSuccessfulResult['codec'],
                    'activity' => ActivitySnapshot::fromExecution($lockedExecution),
                ], $parallelMetadata ?? []), $task);

                LifecycleEventDispatcher::activityCompleted(
                    $run,
                    (string) $lockedExecution->id,
                    (string) ($lockedExecution->activity_type ?? $lockedExecution->activity_class),
                    (string) $lockedExecution->activity_class,
                    (int) $lockedExecution->sequence,
                    $attemptCount,
                );

                self::closeAttempt($attemptId, ActivityAttemptStatus::Completed);
            } elseif (self::shouldRetry($lockedExecution, $throwable, $attemptCount, $maxAttempts)) {
                $historyExceptionPayload = self::publicFailurePayload($throwable, $exceptionPayload);
                $retryAvailableAt = now()
                    ->addSeconds($backoffSeconds);

                self::closeAttempt($attemptId, ActivityAttemptStatus::Failed);

                // Preserve the callback owner's completed failure as a history
                // fact. A timeout-created retry has no such stop evidence.
                $closedAttempt = ActivityAttempt::query()->findOrFail($attemptId);

                $lockedExecution->forceFill([
                    'status' => ActivityStatus::Pending,
                    'exception' => $encodedException['blob'],
                    'last_heartbeat_at' => null,
                ])->save();

                $task->forceFill([
                    'status' => TaskStatus::Completed,
                    'lease_expires_at' => null,
                ])->save();

                /** @var WorkflowTask $retryTask */
                $retryTask = WorkflowTask::query()->create([
                    'workflow_run_id' => $run->id,
                    'namespace' => $run->namespace,
                    'task_type' => TaskType::Activity->value,
                    'status' => TaskStatus::Ready->value,
                    'available_at' => $retryAvailableAt,
                    'payload' => [
                        'activity_execution_id' => $lockedExecution->id,
                        'retry_of_task_id' => $task->id,
                        'retry_after_attempt_id' => $attemptId,
                        'retry_after_attempt' => $attemptCount,
                        'retry_backoff_seconds' => $backoffSeconds,
                        'max_attempts' => $maxAttempts === PHP_INT_MAX ? null : $maxAttempts,
                        'retry_policy' => $lockedExecution->retry_policy,
                    ],
                    'connection' => $lockedExecution->connection,
                    'queue' => $lockedExecution->queue,
                    'compatibility' => $run->compatibility,
                    'attempt_count' => $attemptCount,
                ]);

                $retryEvent = WorkflowHistoryEvent::record($run, HistoryEventType::ActivityRetryScheduled, array_merge([
                    'activity_execution_id' => $lockedExecution->id,
                    'activity_attempt_id' => $attemptId,
                    'activity_class' => $lockedExecution->activity_class,
                    'activity_type' => $lockedExecution->activity_type,
                    'sequence' => $lockedExecution->sequence,
                    'retry_task_id' => $retryTask->id,
                    'retry_of_task_id' => $task->id,
                    'retry_available_at' => $retryAvailableAt->toJSON(),
                    'retry_backoff_seconds' => $backoffSeconds,
                    'retry_after_attempt_id' => $attemptId,
                    'retry_after_attempt' => $attemptCount,
                    'max_attempts' => $maxAttempts === PHP_INT_MAX ? null : $maxAttempts,
                    'retry_policy' => $lockedExecution->retry_policy,
                    'exception_type' => $exceptionPayload['type'] ?? null,
                    'activity_attempt' => [
                        'id' => $closedAttempt->id,
                        'activity_execution_id' => $closedAttempt->activity_execution_id,
                        'task_id' => $closedAttempt->workflow_task_id,
                        'status' => $closedAttempt->status->value,
                        'lease_owner' => $closedAttempt->lease_owner,
                        'closed_at' => $closedAttempt->closed_at?->toJSON(),
                    ],
                    'exception_class' => $exceptionPayload['class'] ?? get_class($throwable),
                    'message' => $exceptionPayload['message'] ?? $throwable->getMessage(),
                    'code' => $throwable->getCode(),
                    'exception' => $historyExceptionPayload,
                    'activity' => self::publicActivitySnapshot(
                        $throwable,
                        $lockedExecution,
                        $historyExceptionPayload,
                    ),
                ], $parallelMetadata ?? []), $task);

                self::projectRun($run, $retryEvent);

                return self::recorded($retryTask);
            } else {
                $activityFailureCategory = $throwable instanceof StructuralLimitExceededException
                    ? FailureCategory::StructuralLimit
                    : FailureFactory::classify('activity', 'activity_execution', $throwable);
                $activityNonRetryable = ActivityRetryPolicy::isNonRetryableFailure($lockedExecution, $throwable);

                /** @var WorkflowFailure $failure */
                $failure = WorkflowFailure::query()->create(array_merge(
                    FailureFactory::make($throwable, includeDetails: $protectionVersion === null),
                    [
                        'workflow_run_id' => $run->id,
                        'source_kind' => 'activity_execution',
                        'source_id' => $lockedExecution->id,
                        'propagation_kind' => 'activity',
                        'failure_category' => $activityFailureCategory->value,
                        'non_retryable' => $activityNonRetryable,
                        'handled' => false,
                    ],
                ));

                $lockedExecution->forceFill([
                    'status' => ActivityStatus::Failed,
                    'exception' => $encodedException['blob'],
                    'closed_at' => now(),
                ])->save();
                $historyExceptionPayload = self::publicFailurePayload($throwable, $exceptionPayload);
                $historyActivitySnapshot = self::publicActivitySnapshot(
                    $throwable,
                    $lockedExecution,
                    $historyExceptionPayload,
                );

                $resolutionEvent = WorkflowHistoryEvent::record($run, HistoryEventType::ActivityFailed, array_merge([
                    'activity_execution_id' => $lockedExecution->id,
                    'activity_attempt_id' => $attemptId,
                    'activity_class' => $lockedExecution->activity_class,
                    'activity_type' => $lockedExecution->activity_type,
                    'sequence' => $lockedExecution->sequence,
                    'attempt_number' => $attemptCount,
                    'failure_id' => $failure->id,
                    'failure_category' => $activityFailureCategory->value,
                    'non_retryable' => $activityNonRetryable,
                    'exception_type' => $exceptionPayload['type'] ?? null,
                    'exception_class' => $failure->exception_class,
                    'message' => $failure->message,
                    'code' => $throwable->getCode(),
                    'exception' => $historyExceptionPayload,
                    'activity' => $historyActivitySnapshot,
                ], self::structuralLimitPayload($throwable), $parallelMetadata ?? []), $task);

                LifecycleEventDispatcher::activityFailed(
                    $run,
                    (string) $lockedExecution->id,
                    (string) ($lockedExecution->activity_type ?? $lockedExecution->activity_class),
                    (string) $lockedExecution->activity_class,
                    (int) $lockedExecution->sequence,
                    $attemptCount,
                    $failure->exception_class,
                    $failure->message,
                );
                LifecycleEventDispatcher::failureRecorded(
                    $run,
                    (string) $failure->id,
                    'activity_execution',
                    (string) $lockedExecution->id,
                    $failure->exception_class,
                    $failure->message,
                );

                self::closeAttempt($attemptId, ActivityAttemptStatus::Failed);
            }

            $task->forceFill([
                'status' => TaskStatus::Completed,
                'lease_expires_at' => null,
            ])->save();

            $closedStatus = $throwable === null
                ? ActivityStatus::Completed
                : ActivityStatus::Failed;

            if ($resolutionEvent instanceof WorkflowHistoryEvent) {
                ParallelGroupCancellation::recordBeforeWake($run, $resolutionEvent);
            }
            if (
                $parallelMetadataPath !== []
                && ! ParallelChildGroup::shouldWakeParentOnActivityClosure(
                    $run,
                    $parallelMetadataPath,
                    $closedStatus,
                    lockHistoryForUpdate: true,
                )
            ) {
                self::projectRun($run, $resolutionEvent);

                return self::recorded(null);
            }

            if ($abandoned && $run->status->isTerminal()) {
                self::projectRun($run);
                return self::recorded(null);
            }

            // A standalone-activity host run has no workflow code to resume:
            // the activity execution IS the work, so close the host run with
            // the activity's outcome instead of scheduling a workflow-task
            // resume row.
            if (StandaloneActivityHostType::isHostRun($run)) {
                self::closeStandaloneHostRun($run, $lockedExecution, $throwable, $resolutionEvent);

                self::projectRun($run);

                return self::recorded(null);
            }

            /** @var WorkflowTask $resumeTask */
            $resumeTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => $resolutionEvent instanceof WorkflowHistoryEvent
                    ? WorkflowTaskPayload::forActivityResolution($resolutionEvent)
                    : [],
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);

            self::projectRun($run, $parallelMetadataPath === [] ? $resolutionEvent : null);

            return self::recorded($resumeTask);
        }, admissionDeadline: $admissionDeadline, attempts: $sqlite ? null : 3);
    }

    /**
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    public static function recordForAttempt(
        string $attemptId,
        mixed $result,
        ?Throwable $throwable,
        ?string $codec = null,
        bool $claimBound = false,
        ?string $claimToken = null,
    ): array {
        // Prove the claim first, so an unclaimed caller learns nothing about
        // whether the attempt exists and reaches no refusal path that writes.
        if ($claimBound && ! ActivityAttemptClaimToken::matches($attemptId, $claimToken)) {
            return self::ignored('claim_mismatch');
        }

        /** @var ActivityAttempt|null $attempt */
        $attempt = ActivityAttempt::query()
            ->with('execution')
            ->find($attemptId);

        if (! $attempt instanceof ActivityAttempt) {
            return self::ignored('attempt_not_found');
        }

        if (! is_string($attempt->workflow_task_id) || $attempt->workflow_task_id === '') {
            return self::ignored('task_not_found');
        }

        $execution = $attempt->execution;

        if (! $execution instanceof ActivityExecution) {
            return self::ignored('activity_execution_missing');
        }

        $attemptNumber = max(1, (int) $attempt->attempt_number);

        return self::record(
            $attempt->workflow_task_id,
            $attempt->id,
            $attemptNumber,
            $result,
            $throwable,
            ActivityRetryPolicy::maxAttemptsFromSnapshot($execution),
            ActivityRetryPolicy::backoffSecondsFromSnapshot($execution, $attemptNumber),
            $codec,
            claimBound: $claimBound,
            claimToken: $claimToken,
        );
    }

    /**
     * Fence an already lost outcome without taking task/execution locks in the
     * reverse order to retention. A normal live outcome keeps its existing path.
     *
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}|null
     */
    private static function refusedExpiredAttempt(
        string $taskId,
        string $attemptId,
        int $attemptNumber,
        string $attemptedOutcome,
        ?int $admissionDeadline,
    ): ?array {
        $original = ActivityAttempt::query()->find($attemptId);
        if (! $original instanceof ActivityAttempt || $original->id !== $attemptId
            || $original->workflow_task_id !== $taskId || $original->attempt_number !== $attemptNumber) {
            return null;
        }
        if ($original->status === ActivityAttemptStatus::Running
            && $original->lease_expires_at !== null && now()
                ->lt($original->lease_expires_at)) {
            return null;
        }

        $connection = $original->getConnection();
        $runId = (string) $original->workflow_run_id;

        return SqliteTransaction::run(static function () use ($original, $attemptedOutcome): ?array {
            return self::refusedExpiredAttemptUnderRunLock($original, $attemptedOutcome);
        }, admission: static function () use ($connection, $runId): void {
            WorkflowRun::on($connection->getName())->whereKey($runId)->toBase()->update([
                'id' => $runId,
            ]);
        }, admissionDeadline: $admissionDeadline, connection: $connection);
    }

    /**
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}|null
     */
    private static function refusedExpiredAttemptUnderRunLock(
        ActivityAttempt $original,
        string $attemptedOutcome,
    ): ?array {
        $connection = $original->getConnectionName();
        $run = WorkflowRun::on($connection)->whereKey($original->workflow_run_id)->lockForUpdate()->first();
        if (! $run instanceof WorkflowRun || $run->details_pruned_at !== null) {
            return self::ignored('stale_attempt');
        }
        $attempt = ActivityAttempt::on($connection)->find($original->id);
        $task = WorkflowTask::on($connection)->find($original->workflow_task_id);
        $execution = ActivityExecution::on($connection)->find($original->activity_execution_id);
        if (! $attempt instanceof ActivityAttempt || ! $task instanceof WorkflowTask
            || ! $execution instanceof ActivityExecution
            || $attempt->id !== $original->id || $attempt->attempt_number !== $original->attempt_number
            || $attempt->workflow_task_id !== $task->id || $attempt->activity_execution_id !== $execution->id
            || $attempt->workflow_run_id !== $run->id || $execution->workflow_run_id !== $run->id
            || $task->workflow_run_id !== $run->id || $task->namespace !== $run->namespace
            || ($task->payload['activity_execution_id'] ?? null) !== $execution->id) {
            return self::ignored('stale_attempt');
        }

        $reason = self::expiredAttemptReason($run, $execution, $task, $attempt);
        if ($reason === null) {
            return null;
        }

        // The audit append reads the attempt without a lock, so it adds no lock
        // after this run lock (renewal locks the attempt before the run).
        ActivityOutcomeRejection::record(
            $run,
            $execution,
            $task,
            $attempt->id,
            $attempt->attempt_number,
            $attemptedOutcome,
            $reason,
        );

        return self::ignored($reason);
    }

    private static function expiredAttemptReason(
        WorkflowRun $run,
        ActivityExecution $execution,
        WorkflowTask $task,
        ActivityAttempt $attempt,
    ): ?string {
        if (in_array($run->status, [RunStatus::Cancelled, RunStatus::Terminated], true)
            && ! ActivityAbandonment::allows($run, $execution)) {
            return $run->status === RunStatus::Terminated ? 'run_terminated' : 'run_cancelled';
        }
        if ($attempt->status !== ActivityAttemptStatus::Running || $task->status !== TaskStatus::Leased
            || $task->attempt_count !== $attempt->attempt_number
            || $execution->attempt_count !== $attempt->attempt_number
            || $execution->current_attempt_id !== $attempt->id) {
            return 'stale_attempt';
        }
        if (ActivityTimeoutEnforcer::hasExpiredDeadline($execution, now())
            && ActivityAbandonment::allows($run, $execution)) {
            return 'activity_deadline_elapsed';
        }

        // Renewals that committed before the run lock must keep their authority.
        return ActivityAttemptAuthority::expiredReason($task, $execution, now(), $run);
    }

    /**
     * Close a standalone-activity host run with the activity's terminal
     * outcome. On success the run is marked Completed and the run output
     * is set to the activity's serialized result (so a "show" surface can
     * deliver the result without spelunking history). On failure the run
     * is marked Failed.
     *
     * Workflow-internal activity behaviour is unchanged: this path is only
     * reached when the host run is a standalone-activity host as identified
     * by {@see StandaloneActivityHostType::isHostRun()}.
     */
    private static function closeStandaloneHostRun(
        WorkflowRun $run,
        ActivityExecution $execution,
        ?Throwable $throwable,
        ?WorkflowHistoryEvent $resolutionEvent,
    ): void {
        $now = now();

        if ($throwable === null) {
            $outputCodec = is_string($execution->payload_codec) && $execution->payload_codec !== ''
                ? $execution->payload_codec
                : (is_string($run->payload_codec) && $run->payload_codec !== ''
                    ? $run->payload_codec
                    : CodecRegistry::defaultCodec());
            $run->forceFill([
                'status' => RunStatus::Completed,
                'closed_reason' => 'completed',
                'output' => $execution->result,
                'output_payload_codec' => $outputCodec,
                'closed_at' => $now,
                'last_progress_at' => $now,
            ])->save();

            WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowCompleted, [
                'output' => $execution->result,
                'payload_codec' => $outputCodec,
            ]);

            LifecycleEventDispatcher::workflowCompleted($run);

            return;
        }

        $run->forceFill([
            'status' => RunStatus::Failed,
            'closed_reason' => 'failed',
            'closed_at' => $now,
            'last_progress_at' => $now,
        ])->save();

        $exceptionClass = get_class($throwable);
        $message = $throwable->getMessage();
        $eventPayload = $resolutionEvent instanceof WorkflowHistoryEvent
            && is_array($resolutionEvent->payload)
                ? $resolutionEvent->payload
                : [];

        if (is_string($eventPayload['exception_class'] ?? null)) {
            $exceptionClass = (string) $eventPayload['exception_class'];
        }

        if (is_string($eventPayload['message'] ?? null)) {
            $message = (string) $eventPayload['message'];
        }

        $payload = array_filter([
            'failure_id' => $eventPayload['failure_id'] ?? null,
            'source_kind' => 'activity_execution',
            'source_id' => $execution->id,
            'failure_category' => $eventPayload['failure_category'] ?? null,
            'non_retryable' => $eventPayload['non_retryable'] ?? null,
            'exception_type' => $eventPayload['exception_type'] ?? null,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'exception' => $eventPayload['exception'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowFailed, $payload);

        LifecycleEventDispatcher::workflowFailed($run, $exceptionClass, $message);
    }

    /**
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function recorded(?WorkflowTask $nextTask): array
    {
        return [
            'recorded' => true,
            'reason' => null,
            'next_task' => $nextTask,
        ];
    }

    /**
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}
     */
    private static function ignored(string $reason): array
    {
        return [
            'recorded' => false,
            'reason' => $reason,
            'next_task' => null,
        ];
    }

    /**
     * @return array{recorded: bool, reason: string|null, next_task: WorkflowTask|null}|null
     */
    private static function expiredOutcome(
        WorkflowRun $run,
        ActivityExecution $execution,
        WorkflowTask $task,
        string $attemptId,
        int $attemptCount,
        string $attemptedOutcome,
    ): ?array {
        $reason = ActivityAttemptAuthority::expiredReason($task, $execution, now(), $run);
        if ($reason === null) {
            return null;
        }

        ActivityOutcomeRejection::record(
            $run,
            $execution,
            $task,
            $attemptId,
            $attemptCount,
            $attemptedOutcome,
            $reason
        );

        return self::ignored($reason);
    }

    /**
     * @return array<string, mixed>
     */
    private static function structuralLimitPayload(Throwable $throwable): array
    {
        if (! $throwable instanceof StructuralLimitExceededException) {
            return [];
        }

        try {
            return [
                'structural_limit_kind' => $throwable->limitKind->value,
                'structural_limit_value' => $throwable->currentValue,
                'structural_limit_configured' => $throwable->configuredLimit,
            ];
        } catch (\Error) {
            return [];
        }
    }

    /**
     * Close a still-running attempt with one guarded conditional update (#1000).
     *
     * Lease renewal locks the attempt before the execution, run and task. An outcome already holds
     * the task, execution and run here, so taking the attempt's row lock now would reverse that
     * order and let a concurrent renewal deadlock with it. The status guard keeps the close
     * idempotent, and an attempt that is no longer running is left untouched.
     */
    private static function closeAttempt(string $attemptId, ActivityAttemptStatus $status): void
    {
        $query = ActivityAttempt::query();
        $closedAt = $query->getQuery()
            ->getGrammar()
            ->quoteString(now() ->format((new ActivityAttempt())->getDateFormat()));

        $query->whereKey($attemptId)
            ->where('status', ActivityAttemptStatus::Running->value)
            ->update([
                'status' => $status->value,
                'lease_expires_at' => null,
                'closed_at' => DB::raw('COALESCE(closed_at, ' . $closedAt . ')'),
            ]);
    }

    private static function closeAttemptIfStale(WorkflowRun $run, string $attemptId): void
    {
        $status = in_array($run->status, [RunStatus::Cancelled, RunStatus::Terminated], true)
            ? ActivityAttemptStatus::Cancelled
            : ActivityAttemptStatus::Expired;

        self::closeAttempt($attemptId, $status);
    }

    private static function shouldRetry(
        ActivityExecution $execution,
        Throwable $throwable,
        int $attemptCount,
        int $maxAttempts
    ): bool {
        return ! ActivityRetryPolicy::isNonRetryableFailure($execution, $throwable)
            && $attemptCount < $maxAttempts;
    }

    /**
     * Serialize an activity payload, preferring the worker-supplied codec
     * (treats $value as already-serialized bytes), then the parent run's
     * codec, then the parent run's codec, then the package default. Every
     * selectable v2 codec resolves to Avro.
     *
     * @return array{blob: string, codec: string}
     */
    private static function serializeWithCodec(mixed $value, ?string $workerCodec, ?string $preferredCodec): array
    {
        if (is_string($workerCodec) && $workerCodec !== '' && is_string($value)) {
            return [
                'blob' => $value,
                'codec' => CodecRegistry::canonicalize($workerCodec),
            ];
        }

        if (is_string($preferredCodec) && $preferredCodec !== '') {
            $chosenCodec = Serializer::chooseCodecForData($preferredCodec, $value);

            return [
                'blob' => Serializer::serializeWithCodec($chosenCodec, $value),
                'codec' => $chosenCodec,
            ];
        }

        $chosenCodec = Serializer::chooseCodecForData(CodecRegistry::defaultCodec(), $value);

        return [
            'blob' => Serializer::serializeWithCodec($chosenCodec, $value),
            'codec' => $chosenCodec,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function failurePayload(
        Throwable $throwable,
        ?string $workerCodec,
        bool $includeDetails,
    ): array {
        $payload = FailureFactory::payload($throwable, $includeDetails);

        if (
            is_string($workerCodec)
            && $workerCodec !== ''
            && array_key_exists('details', $payload)
            && ! is_string($payload['details_payload_codec'] ?? null)
        ) {
            $payload['details_payload_codec'] = $workerCodec;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function publicFailurePayload(Throwable $throwable, array $payload): array
    {
        if (! $throwable instanceof RestoredWorkflowException) {
            return $payload;
        }

        unset(
            $payload['class'],
            $payload['file'],
            $payload['line'],
            $payload['trace'],
            $payload['properties'],
        );

        return $payload;
    }

    /**
     * @param array<string, mixed> $exceptionPayload
     * @return array<string, mixed>
     */
    private static function publicActivitySnapshot(
        Throwable $throwable,
        ActivityExecution $execution,
        array $exceptionPayload,
    ): array {
        $snapshot = ActivitySnapshot::fromExecution($execution);

        if ($throwable instanceof RestoredWorkflowException) {
            $snapshot['exception'] = $exceptionPayload;
        }

        return $snapshot;
    }

    private static function preferredPayloadCodec(ActivityExecution $execution, ?string $runCodec): ?string
    {
        if (is_string($execution->payload_codec) && $execution->payload_codec !== '') {
            return $execution->payload_codec;
        }

        if (is_string($runCodec) && $runCodec !== '') {
            return $runCodec;
        }

        return CodecRegistry::defaultCodec();
    }

    private static function projectRun(WorkflowRun $run, ?WorkflowHistoryEvent $activityResolution = null): void
    {
        $role = self::historyProjectionRole();
        $relations = $role instanceof DefaultHistoryProjectionRole
            ? ['instance']
            : ['instance', 'tasks', 'activityExecutions', 'failures'];
        $run = $run->fresh($relations) ?? throw new \LogicException('The activity run disappeared before projection.');
        if (! $activityResolution instanceof WorkflowHistoryEvent) {
            $role->projectRun($run);

            return;
        }

        ActivityOutcomeProjectionContext::run(
            $run,
            $activityResolution,
            static fn (): WorkflowRunSummary => $role->projectRun($run)
        );
    }

    private static function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }
}
