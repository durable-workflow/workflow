<?php

declare(strict_types=1);

namespace Workflow\V2\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;
use Throwable;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\PromotedBuildUnavailableException;
use Workflow\V2\Exceptions\RecordedPayloadDecodeException;
use Workflow\V2\Interceptors\WorkerInterceptors;
use Workflow\V2\Interceptors\WorkflowTaskInterceptorFailed;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ConditionWaitResolutionClock;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\ContinueAsNewTaskRefusal;
use Workflow\V2\Support\DeferredEntityReferenceResolution;
use Workflow\V2\Support\EmbeddedLocalActivityScope;
use Workflow\V2\Support\ExecutionTracing;
use Workflow\V2\Support\LocalActivityExecutor;
use Workflow\V2\Support\NamespaceScope;
use Workflow\V2\Support\ServiceCallWorkflowDelivery;
use Workflow\V2\Support\SqliteTransaction;
use Workflow\V2\Support\StickyExecution;
use Workflow\V2\Support\TaskBackendCapabilities;
use Workflow\V2\Support\TaskCompatibility;
use Workflow\V2\Support\TaskDispatcher;
use Workflow\V2\Support\TaskOutcomeCarrier;
use Workflow\V2\Support\TaskRepairPolicy;
use Workflow\V2\Support\TaskScopeMemo;
use Workflow\V2\Support\TaskTraceTimings;
use Workflow\V2\Support\TraceCarrier;
use Workflow\V2\Support\WorkerCompatibilityFleet;
use Workflow\V2\Support\WorkflowContinuationCache;
use Workflow\V2\Support\WorkflowExecutor;
use Workflow\V2\Support\WorkflowSignalReadScope;
use Workflow\V2\Support\WorkflowTaskJobTimeout;
use Workflow\V2\Support\WorkflowTaskLease;
use Workflow\V2\Support\WorkflowTaskLeaseLoss;
use Workflow\V2\Support\WorkflowTaskTurns;

final class RunWorkflowTask implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    /**
     * The job's own queue timeout, set at dispatch only when
     * workflows.v2.workflow_task_job_timeout_seconds is configured
     * ({@see WorkflowTaskJobTimeout}); null leaves the worker's --timeout in
     * force. Workers of earlier releases ignore the serialized value.
     */
    public ?int $timeout = null;

    // Mixed so malformed telemetry cannot prevent an older job from loading.
    public mixed $dispatchObservabilityContext = null;

    public function __construct(
        public readonly string $taskId,
    ) {
        $this->afterCommit();
    }

    public function failed(?Throwable $failure): void
    {
        if (! $failure instanceof TimeoutExceededException) {
            return;
        }

        try {
            Log::warning('Workflow task queue job reached its execution timeout.', [
                'workflow_task_id' => $this->taskId,
                'queue_connection' => $this->connection,
                'queue' => $this->queue,
                'timeout_source' => $this->timeout === null ? 'worker' : 'job',
                'job_timeout_seconds' => $this->timeout,
            ]);
        } catch (Throwable) {
            // A logging failure must leave the queue worker's timeout handling in control.
        }
    }

    public function handle(WorkflowExecutor $executor): void
    {
        // A fan-out publishes one task per member after commit. Refresh each
        // affected run summary once for the whole task, and repeat a member's
        // immutable lookups at most once per task (#1203, #1231).
        TaskScopeMemo::scope(
            fn () => TaskDispatcher::coalescingRunSummaries(fn () => $this->handleTask($executor)),
        );
    }

    private function handleTask(WorkflowExecutor $executor): void
    {
        // Apps sharing a database and queue names can receive each other's
        // jobs. Refuse a task outside this app's namespaces before any effect.
        if (! NamespaceScope::admitsQueuedTask($this->taskId, self::class)) {
            return;
        }

        WorkerCompatibilityFleet::heartbeat(
            is_string($this->connection ?? null) ? $this->connection : null,
            is_string($this->queue ?? null) ? $this->queue : null,
        );

        [$task, $deferredTask, $claimedAttempt] = $this->claimTask();

        if ($deferredTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch($deferredTask);

            return;
        }

        if ($task === null) {
            return;
        }

        if (! ExecutionTracing::enabled()) {
            $this->executeClaim($executor, $claimedAttempt);

            return;
        }

        /** @var WorkflowRun $run */
        $run = $task->getRelation('run');
        $allowlist = ExecutionTracing::baggageAllowlist();
        $storedContext = TraceCarrier::fromRun($run, $diagnostic);
        // Activate and end the segment outside the execution transaction.
        ExecutionTracing::workflow(
            [
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'workflow_type' => $run->workflow_type,
                'namespace' => $run->namespace,
                'task_id' => $task->id,
                'durable.trace_context.disposition' => $diagnostic,
                ...TaskTraceTimings::forTask($task),
            ],
            $storedContext,
            fn () => $this->executeClaim($executor, $claimedAttempt),
            $allowlist,
            true,
            $this->dispatchObservabilityContext,
            static fn (): array => TaskOutcomeCarrier::forRun($run, $task),
        );
    }

    private function executeClaim(WorkflowExecutor $executor, int $claimedAttempt): void
    {
        EmbeddedLocalActivityScope::forClaim($this->taskId, $claimedAttempt, function () use (
            $executor,
            $claimedAttempt
        ): void {
            do {
                $deferred = $this->executeClaimPhase($executor, $claimedAttempt);
            } while ($deferred instanceof DeferredEntityReferenceResolution
                && app(LocalActivityExecutor::class)->resolveDeferredEntityReferences($deferred));
        });
    }

    private function executeClaimPhase(
        WorkflowExecutor $executor,
        int $claimedAttempt
    ): ?DeferredEntityReferenceResolution {
        $nextTask = null;
        $deferred = null;
        $continuation = config('workflows.v2.live_execution.workflows', []) === []
            ? null : app(WorkflowContinuationCache::class)->session($this->job, $claimedAttempt);
        $attempted = false;

        try {
            $nextTask = SqliteTransaction::forTask($this->taskId, function () use (
                $executor,
                &$continuation,
                &$deferred,
                &$attempted,
            ): ?WorkflowTask {
                if ($attempted) {
                    // A database deadlock can roll back the history after the
                    // fiber advanced. Rebuild from durable history on retry.
                    $continuation?->disable('transaction_retry');
                    $continuation = null;
                    $deferred = null;
                }
                $attempted = true;

                /** @var WorkflowTask $task */
                $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                    ->lockForUpdate()
                    ->findOrFail($this->taskId);

                /** @var WorkflowRun $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->lockForUpdate()
                    ->findOrFail($task->workflow_run_id);

                if (in_array($run->status->value, ['completed', 'failed', 'cancelled', 'terminated'], true)) {
                    $this->settleTerminalTask($task, $run);

                    return null;
                }

                if (WorkflowTaskLeaseLoss::failsRunAt($task)) {
                    // Opt-in: a task that keeps losing its lease fails its
                    // run with a typed task failure instead of retrying (#1231).
                    $continuation?->disable('workflow_task_lease_lost');
                    $executor->failAfterLostLeases($run, $task);

                    return null;
                }

                if ($continuation !== null && ! $continuation->hasAuthority($run, $task)) {
                    $continuation->disable('lost_task_authority');
                    return null;
                }

                if (EmbeddedLocalActivityScope::contains($task->id) && ! EmbeddedLocalActivityScope::owns($task)) {
                    return null;
                }

                try {
                    $nextTask = WorkflowSignalReadScope::forLockedRun(
                        $run,
                        static fn (): ?WorkflowTask => WorkerInterceptors::workflowTask(
                            $run,
                            $task,
                            static fn (): ?WorkflowTask => $executor->run($run, $task, $continuation),
                        ),
                    );
                } catch (DeferredEntityReferenceResolution $resolution) {
                    $continuation?->disable('entity_reference_resolution');
                    $deferred = $resolution;
                    return null;
                }
                $continuation?->offer($task);

                return $nextTask;
            }, attempts: ConfiguredV2Models::connection()->getDriverName() === 'sqlite' ? null : 3);
        } catch (PromotedBuildUnavailableException $refusal) {
            $continuation?->disable(PromotedBuildUnavailableException::REASON);
            $nextTask = $this->recordPromotedBuildRefusal($refusal);
        } catch (WorkflowTaskInterceptorFailed $failure) {
            $continuation?->disable('workflow_task_interceptor_failed');
            $nextTask = WorkerInterceptors::releaseFailedTask($this->taskId, $failure);
        } catch (RecordedPayloadDecodeException $failure) {
            $continuation?->disable(RecordedPayloadDecodeException::REASON);
            $this->recordPayloadReplayHold($failure);

            return null;
        } catch (Throwable $throwable) {
            $continuation?->disable('transaction_failure');
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                $this->releaseProtectionRefusal($throwable);
                return null;
            }
            SqliteTransaction::forTask($this->taskId, function () use ($throwable): void {
                /** @var WorkflowTask|null $task */
                $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                    ->lockForUpdate()
                    ->find($this->taskId);

                if ($task === null) {
                    return;
                }

                $task->forceFill([
                    'status' => TaskStatus::Failed,
                    'last_error' => $throwable->getMessage(),
                    'lease_expires_at' => null,
                ])->save();

                /** @var WorkflowRun $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)->findOrFail($task->workflow_run_id);
                $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));
            });

            throw $throwable;
        }

        $continuation?->committed();

        if ($nextTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch(
                $nextTask,
                boundedWorkflowTaskProjection: ($nextTask->payload['resume_reason'] ?? null) === WorkflowTask::PARALLEL_CHILD_SCHEDULING,
            );
        }
        return $deferred;
    }

    private function releaseProtectionRefusal(PayloadProtectionException $refusal): void
    {
        $task = WorkerInterceptors::releaseFailedTask($this->taskId, $refusal);
        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }
    }

    private function recordPromotedBuildRefusal(PromotedBuildUnavailableException $refusal): ?WorkflowTask
    {
        return SqliteTransaction::forTask($this->taskId, function () use ($refusal): ?WorkflowTask {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($this->taskId);
            if ($task === null || ! EmbeddedLocalActivityScope::owns($task)) {
                return null;
            }

            /** @var WorkflowRun $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->lockForUpdate()
                ->findOrFail($task->workflow_run_id);
            if ($run->status->isTerminal()) {
                return null;
            }

            $now = now();
            $task->forceFill([
                'status' => TaskStatus::Ready,
                'leased_at' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'last_error' => $refusal->getMessage(),
                'repair_count' => (int) $task->repair_count + 1,
                'available_at' => TaskRepairPolicy::repairAvailableAtAfterFailure($task, $now),
                'payload' => [
                    ...($task->payload ?? []),
                    ContinueAsNewTaskRefusal::KEY => [
                        'reason' => PromotedBuildUnavailableException::REASON,
                        'workflow_task_attempt' => (int) $task->attempt_count,
                        'recorded_at' => $now->toIso8601String(),
                    ],
                ],
            ])->save();
            $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

            return $task;
        });
    }

    private function recordPayloadReplayHold(RecordedPayloadDecodeException $failure): void
    {
        // The execution transaction rolled back any work attempted before the
        // recorded decode failed. Fence the hold against a replacement claim.
        SqliteTransaction::forTask($this->taskId, function () use ($failure): void {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($this->taskId);
            if ($task === null || ! EmbeddedLocalActivityScope::owns($task)) {
                return;
            }

            /** @var WorkflowRun $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->lockForUpdate()
                ->findOrFail($task->workflow_run_id);
            if ($run->status->isTerminal()) {
                return;
            }

            $task->forceFill([
                'status' => TaskStatus::Failed,
                'leased_at' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'last_error' => $failure->getMessage(),
                'payload' => [
                    ...($task->payload ?? []),
                    'replay_blocked' => true,
                    'replay_blocked_reason' => RecordedPayloadDecodeException::REASON,
                    'replay_blocked_failure' => $failure->failure(),
                ],
            ])->save();
            $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));
        });
    }

    private function settleTerminalTask(WorkflowTask $task, WorkflowRun $run): void
    {
        $task->forceFill([
            'status' => $task->status === TaskStatus::Cancelled ? TaskStatus::Cancelled : (
                $run->status->value === 'failed' ? TaskStatus::Failed : TaskStatus::Completed
            ),
            'lease_expires_at' => null,
        ])->save();

        $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures']));
    }

    /**
     * @return array{0: WorkflowTask|null, 1: WorkflowTask|null, 2: int}
     */
    private function claimTask(): array
    {
        return SqliteTransaction::forTask($this->taskId, function (): array {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($this->taskId);

            if ($task === null || $task->task_type !== TaskType::Workflow || $task->status !== TaskStatus::Ready) {
                return [null, null, 0];
            }

            if ($task->available_at !== null && $task->available_at->isFuture()) {
                return [null, $task, 0];
            }

            /** @var WorkflowRun $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)->findOrFail($task->workflow_run_id);

            if (ConditionWaitResolutionClock::requiredForRun($run)) {
                $task->forceFill([
                    'last_claim_failed_at' => now(),
                    'last_claim_error' => 'condition_wait_resolution_clock_required',
                ])->save();
                $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

                return [null, null, 0];
            }

            TaskCompatibility::sync($task, $run);

            if (TaskBackendCapabilities::recordClaimFailureIfUnsupported($task) !== null) {
                $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

                return [null, null, 0];
            }

            if (! TaskCompatibility::supported($task, $run)) {
                $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

                return [null, null, 0];
            }

            if (WorkflowTaskTurns::tracking($run)) {
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->lockForUpdate()
                    ->findOrFail($task->workflow_run_id);
                if (! $run->status->isTerminal() && WorkflowTaskTurns::claim($run, $task) === null) {
                    return [null, null, 0];
                }
            }

            // The logical task ID is reused as owner; the attempt fences this claim.
            $claimedAttempt = (int) $task->attempt_count + 1;
            $claimReset = [];
            $payload = $task->last_error !== null ? ($task->payload ?? []) : [];
            if (array_key_exists(ContinueAsNewTaskRefusal::KEY, $payload)) {
                unset($payload[ContinueAsNewTaskRefusal::KEY]);
                $claimReset = [
                    'payload' => $payload,
                    'last_error' => null,
                ];
            }
            $task->forceFill([
                'status' => TaskStatus::Leased,
                'leased_at' => now(),
                'lease_owner' => $this->taskId,
                'lease_expires_at' => WorkflowTaskLease::expiresAt(),
                'attempt_count' => $claimedAttempt,
                'sticky_replay_mode' => StickyExecution::claimReplayMode($task, $this->taskId),
                'sticky_claimed_at' => now(),
                'last_claim_failed_at' => null,
                'last_claim_error' => null,
                ...$claimReset,
            ])->save();

            ServiceCallWorkflowDelivery::recordForClaim($task, $run);
            $this->projectRun($run->fresh(['instance', 'tasks', 'activityExecutions', 'failures']));

            // A retry after lost leases records its typed diagnostic (#1231).
            $leaseLoss = WorkflowTaskLeaseLoss::claimDiagnostic($task);
            if ($leaseLoss !== null) {
                WorkflowTaskLeaseLoss::reportClaim($leaseLoss);
            }

            return [$task->setRelation('run', $run), null, $claimedAttempt];
        });
    }

    private function projectRun(WorkflowRun $run): void
    {
        $this->historyProjectionRole()
            ->projectRun($run);
    }

    private function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }
}
