<?php

declare(strict_types=1);

namespace Workflow\V2\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;
use Workflow\V2\Interceptors\ActivityInterceptorContext;
use Workflow\V2\Interceptors\ActivityInterceptorContexts;
use Workflow\V2\Interceptors\WorkerInterceptors;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityEntryArguments;
use Workflow\V2\Support\ActivityOutcomeRecorder;
use Workflow\V2\Support\ActivityRetryPolicy;
use Workflow\V2\Support\ActivityTaskClaim;
use Workflow\V2\Support\ActivityTaskClaimer;
use Workflow\V2\Support\EmbeddedActivityLease;
use Workflow\V2\Support\EntityReferenceArguments;
use Workflow\V2\Support\EntryMethod;
use Workflow\V2\Support\ExecutionTracing;
use Workflow\V2\Support\NamespaceScope;
use Workflow\V2\Support\RuntimeObjectFactory;
use Workflow\V2\Support\TaskDispatcher;
use Workflow\V2\Support\TaskTraceTimings;
use Workflow\V2\Support\TraceCarrier;
use Workflow\V2\Support\TypeRegistry;
use Workflow\V2\Support\WorkerCompatibilityFleet;
use Workflow\V2\Testing\ActivityFakeContext;
use Workflow\V2\WorkflowStub;

final class RunActivityTask implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    // Mixed so malformed telemetry cannot prevent an older job from loading.
    public mixed $dispatchObservabilityContext = null;

    public function __construct(
        public readonly string $taskId,
    ) {
        $this->afterCommit();
    }

    public function handle(): void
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

        [$claim, $releaseIn] = $this->claimTask();

        if ($releaseIn !== null) {
            // An early wakeup is not a failed execution or a transport retry.
            $task = WorkflowTask::query()->find($this->taskId);

            if ($task instanceof WorkflowTask) {
                TaskDispatcher::dispatch($task);
            }

            return;
        }

        if ($claim === null) {
            return;
        }

        if (! ExecutionTracing::enabled()) {
            $this->executeClaim($claim);

            return;
        }

        $allowlist = ExecutionTracing::baggageAllowlist();
        $storedContext = TraceCarrier::fromRun($claim->run, $diagnostic);
        ExecutionTracing::activity(
            [
                'workflow_instance_id' => $claim->run->workflow_instance_id,
                'workflow_run_id' => $claim->run->id,
                'workflow_type' => $claim->run->workflow_type,
                'namespace' => $claim->run->namespace,
                'task_id' => $claim->task->id,
                'activity_id' => $claim->execution->id,
                'activity_type' => $claim->execution->activity_type,
                'activity_attempt_id' => $claim->attemptId(),
                'activity_attempt_number' => $claim->attemptNumber(),
                'durable.trace_context.disposition' => $diagnostic,
                ...TaskTraceTimings::forTask($claim->task),
            ],
            $storedContext,
            fn () => $this->executeClaim($claim),
            $allowlist,
            true,
            $this->dispatchObservabilityContext,
        );
    }

    private function executeClaim(ActivityTaskClaim $claim): void
    {
        $maintenance = EmbeddedActivityLease::start($claim);
        try {
            $this->executeMaintainedClaim($claim, $maintenance);
        } finally {
            $maintenance?->stop();
        }
    }

    private function executeMaintainedClaim(ActivityTaskClaim $claim, ?EmbeddedActivityLease $maintenance): void
    {
        $attemptId = $claim->attemptId();
        $attemptCount = $claim->attemptNumber();

        /** @var ActivityExecution $execution */
        $execution = $claim->execution;
        $execution->setRelation('run', $claim->run);

        $activityClass = TypeRegistry::resolveActivityClass($execution->activity_class, $execution->activity_type);
        $activity = RuntimeObjectFactory::activity($activityClass, $execution, $claim->run, $this->taskId, $claim);
        $entryMethod = EntryMethod::forActivity($activity);
        $activityArguments = $claim->activityArguments();

        $result = null;
        $throwable = null;
        try {
            $activityArguments = EntityReferenceArguments::resolve($activity, $activityArguments, $entryMethod);
            $arguments = ActivityEntryArguments::resolve($activity, $activityArguments, $entryMethod);
        } catch (Throwable $error) {
            $arguments = [];
            $throwable = $error;
        }

        if (WorkflowStub::faked()) {
            WorkflowStub::recordDispatched($execution->activity_class, $activityArguments);
        }

        if ($throwable === null && WorkflowStub::hasMock($execution->activity_class)) {
            $mocked = WorkflowStub::mockedResult(
                $execution->activity_class,
                new ActivityFakeContext(
                    run: $execution->run,
                    execution: $execution,
                    taskId: $this->taskId,
                    sequence: (int) $execution->sequence,
                    activity: $execution->activity_class,
                ),
                $activityArguments,
            );

            $result = $mocked['result'];
            $throwable = $mocked['throwable'];
        } elseif ($throwable === null) {
            try {
                $result = WorkerInterceptors::activity(
                    static fn (): ActivityInterceptorContext => ActivityInterceptorContexts::forClaim(
                        $claim,
                        $activity,
                        $arguments,
                    ),
                    $arguments,
                    static fn (array $arguments): mixed => $activity->{$entryMethod->getName()}(...$arguments),
                );
            } catch (Throwable $error) {
                $throwable = $error;
            }
        }

        $maxAttempts = ActivityRetryPolicy::maxAttempts($execution, $activity);
        if ($throwable !== null && ExecutionTracing::enabled()) {
            ExecutionTracing::recordFailure($throwable);
        }
        $backoffSeconds = ActivityRetryPolicy::backoffSeconds($execution, $activity, $attemptCount);

        $maintenance?->confirm();

        $outcome = ActivityOutcomeRecorder::record(
            $this->taskId,
            $attemptId,
            $attemptCount,
            $result,
            $throwable,
            $maxAttempts,
            $backoffSeconds,
            admissionDeadline: $claim->outcomeAdmissionDeadline(),
            embeddedProtection: true,
        );

        $nextTask = $outcome['next_task'];

        if ($nextTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch($nextTask, boundedWorkflowTaskProjection: true);
        }
    }

    /**
     * @return array{0: ActivityTaskClaim|null, 1: int|null}
     */
    private function claimTask(): array
    {
        return ActivityTaskClaimer::claim(
            $this->taskId,
            $this->taskId,
            releaseFutureTasks: true,
            embeddedProtection: true,
        );
    }
}
