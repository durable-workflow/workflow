<?php

declare(strict_types=1);

namespace Workflow\V2\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;
use WeakMap;
use Workflow\V2\Activity;
use Workflow\V2\ActivityEffectCapability;
use Workflow\V2\ActivityEffectResult;
use Workflow\V2\Interceptors\ActivityInterceptorContext;
use Workflow\V2\Interceptors\ActivityInterceptorContexts;
use Workflow\V2\Interceptors\WorkerInterceptors;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityEffectAdmission;
use Workflow\V2\Support\ActivityEffectAttempt;
use Workflow\V2\Support\ActivityEntryArguments;
use Workflow\V2\Support\ActivityOutcomeRecorder;
use Workflow\V2\Support\ActivityRetryPolicy;
use Workflow\V2\Support\ActivityTaskClaim;
use Workflow\V2\Support\ActivityTaskClaimer;
use Workflow\V2\Support\DefaultActivityTaskBridge;
use Workflow\V2\Support\EmbeddedActivityLease;
use Workflow\V2\Support\EntityReferenceArguments;
use Workflow\V2\Support\EntryMethod;
use Workflow\V2\Support\ExecutionTracing;
use Workflow\V2\Support\RuntimeObjectFactory;
use Workflow\V2\Support\TaskDispatcher;
use Workflow\V2\Support\TaskTraceTimings;
use Workflow\V2\Support\TraceCarrier;
use Workflow\V2\Support\TypeRegistry;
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

    /**
     * @var WeakMap<Activity, array{
     *     claim: ActivityTaskClaim,
     *     effect: array{handle: ActivityEffectCapability, attempt: ActivityEffectAttempt}|null,
     * }>|null
     */
    private static ?WeakMap $activityHandlers = null;

    public function __construct(
        public readonly string $taskId,
    ) {
        $this->afterCommit();
    }

    public function handle(): void
    {
        if (ActivityTaskClaimer::runQueued($this) === null) {
            return;
        }

        // An early wakeup is not a failed execution or a transport retry.
        $task = WorkflowTask::query()->find($this->taskId);
        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }
    }

    /**
     * @internal Accept only the exact in-process handoff from the queued claim path.
     */
    public function executeCommittedClaim(ActivityTaskClaim $claim): void
    {
        $handoff = ActivityTaskClaimer::takeQueuedClaim($this, $claim);
        if ($handoff === null) {
            return;
        }
        $effect = $handoff['effect'];

        if (! ExecutionTracing::enabled()) {
            $this->executeClaim($claim, $effect);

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
            fn () => $this->executeClaim($claim, $effect),
            $allowlist,
            true,
            $this->dispatchObservabilityContext,
        );
    }

    /**
     * @internal Look up authority for the actual object, outside its serializable properties.
     */
    public static function effectCapability(Activity $activity): ?ActivityEffectCapability
    {
        return self::$activityHandlers[$activity]['effect']['handle'] ?? null;
    }

    /**
     * @internal Observe only the claim bound to this activity's running handler.
     * @return array{can_continue: bool, cancel_requested: bool}|null
     */
    public static function observeCancellation(Activity $activity): ?array
    {
        $claim = self::$activityHandlers[$activity]['claim'] ?? null;

        return $claim === null ? null : app(DefaultActivityTaskBridge::class)->observeEmbeddedClaim($claim);
    }

    /**
     * @internal The handle must still belong to the activity's current handler.
     */
    public static function admitEffect(
        Activity $activity,
        ActivityEffectCapability $handle,
        string $effectKey,
        mixed $intent,
    ): ActivityEffectResult {
        $context = self::$activityHandlers[$activity]['effect'] ?? null;
        if ($context === null || $context['handle'] !== $handle) {
            return new ActivityEffectResult('unavailable');
        }

        return ActivityEffectAdmission::admit($context['attempt'], $effectKey, $intent);
    }

    private function executeClaim(ActivityTaskClaim $claim, ?ActivityEffectAttempt $effect): void
    {
        $maintenance = EmbeddedActivityLease::start($claim);
        try {
            $this->executeMaintainedClaim($claim, $maintenance, $effect);
        } finally {
            $maintenance?->stop();
        }
    }

    private function executeMaintainedClaim(
        ActivityTaskClaim $claim,
        ?EmbeddedActivityLease $maintenance,
        ?ActivityEffectAttempt $effect,
    ): void {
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
                    static fn (array $arguments): mixed => self::invokeHandler(
                        $activity,
                        $entryMethod->getName(),
                        $arguments,
                        $claim,
                        $effect,
                    ),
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

    private static function invokeHandler(
        Activity $activity,
        string $method,
        array $arguments,
        ActivityTaskClaim $claim,
        ?ActivityEffectAttempt $effect,
    ): mixed {
        self::$activityHandlers ??= new WeakMap();
        self::$activityHandlers[$activity] = [
            'claim' => $claim,
            'effect' => $effect === null ? null : [
                'handle' => new ActivityEffectCapability($activity),
                'attempt' => $effect,
            ],
        ];
        try {
            return $activity->{$method}(...$arguments);
        } finally {
            unset(self::$activityHandlers[$activity]);
        }
    }
}
