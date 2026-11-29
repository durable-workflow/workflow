<?php

declare(strict_types=1);

namespace Workflow\V2;

use Carbon\CarbonInterval;
use Illuminate\Container\Container;
use Throwable;
use Workflow\Traits\ResolvesMethodDependencies;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\WorkflowReplayState;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Support\ChildWorkflowHandles;
use Workflow\V2\Support\HistoryBudget;
use Workflow\V2\Support\MessageReplayLedger;
use Workflow\V2\Support\MessageService;
use Workflow\V2\Support\RunPayloadProtection;
use Workflow\V2\Support\ScheduleOrigin;
use Workflow\V2\Support\ServiceOperationOptions;
use Workflow\V2\Support\SignalExternalWorkflowCall;
use Workflow\V2\Support\UpdateMessageReceives;
use Workflow\V2\Support\WorkerSession;
use Workflow\V2\Support\WorkerSessionOptions;
use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Support\WorkflowLogger;

/**
 * Base class for v2 workflows.
 *
 * Application workflows extend this class and implement a `handle` entry
 * method. The class also exposes the v2 authoring API as a static facade so
 * workflow code can read like:
 *
 *     use Workflow\V2\Workflow;
 *
 *     class MyWorkflow extends Workflow
 *     {
 *         public function handle(): mixed
 *         {
 *             $result = Workflow::activity(MyActivity::class, 'arg');
 *             Workflow::timer('5 seconds');
 *             Workflow::upsertMemo(['stage' => 'finalizing']);
 *
 *             return $result;
 *         }
 *     }
 *
 * Each static method is a thin delegate to the equivalent namespaced
 * helper under `Workflow\V2\*` — authors can pick either style.
 *
 * @api Stable v2 authoring API. Adding new static methods is an additive
 *      (non-breaking) change; removing or renaming a documented method
 *      requires a major version bump. See docs/api-stability.md.
 */
abstract class Workflow
{
    use ResolvesMethodDependencies;

    public ?string $connection = null;

    public ?string $queue = null;

    public WorkflowRun $run;

    private Container $container;

    private int $visibleSequence = 1;

    private bool $commandDispatchEnabled = true;

    /**
     * The last step committed history records, set by the engine for each
     * workflow task. Null when no engine tracks this instance's replay.
     */
    private ?int $replayBoundary = null;

    /**
     * True for an instance rebuilt only to answer a query or validator.
     */
    private bool $replayOnly = false;

    /**
     * Log writes this workflow task deferred until its transaction commits.
     *
     * @var list<\stdClass>
     */
    private array $pendingLogWrites = [];

    private ?MessageReplayLedger $messageReplayLedger = null;

    private bool $runningLiveUpdate = false;

    private ?ScheduleOrigin $scheduleOrigin = null;

    private bool $scheduleOriginRead = false;

    private ?UpdateMessageReceives $updateMessageReceives = null;

    /**
     * @var list<callable>
     */
    private array $compensations = [];

    private bool $parallelCompensation = false;

    private bool $continueWithError = false;

    /**
     * Attach the engine-owned context after Laravel constructs the workflow.
     *
     * Application workflow constructors remain available for ordinary
     * container injection. Runtime code must create instances through
     * RuntimeObjectFactory so each replay receives a fresh object.
     *
     * @internal
     */
    final public function bindRuntime(WorkflowRun $run): void
    {
        if (isset($this->run)) {
            throw new \LogicException(sprintf(
                'Workflow runtime context is already bound for [%s]. Configure workflow classes as transient Laravel services.',
                static::class,
            ));
        }

        $this->run = $run;
        $this->container = Container::getInstance();
    }

    /**
     * Stable logical workflow identifier for app-owned projections.
     *
     * @api Stable v2 workflow authoring identity API.
     */
    public function workflowId(): string
    {
        return $this->run->workflow_instance_id;
    }

    /**
     * Stable run identifier for this execution generation.
     *
     * @api Stable v2 workflow authoring identity API.
     */
    public function runId(): string
    {
        return $this->run->id;
    }

    /**
     * The schedule fire that started this run, or null if no schedule did.
     *
     * It comes from the run's recorded ScheduleTriggered history event, which
     * is committed with the run's start, so it is available on the first
     * workflow task and identical on replay. A continue-as-new successor keeps
     * its predecessor's origin.
     *
     * @api Stable v2 workflow authoring API.
     */
    public function scheduleOrigin(): ?ScheduleOrigin
    {
        if ($this->scheduleOriginRead) {
            return $this->scheduleOrigin;
        }

        $event = $this->run->relationLoaded('historyEvents')
            ? $this->run->historyEvents
                ->filter(static fn ($event): bool => $event->event_type === HistoryEventType::ScheduleTriggered)
                ->sortBy('sequence')
                ->first()
            : $this->run->historyEvents()
                ->where('event_type', HistoryEventType::ScheduleTriggered->value)
                ->orderBy('sequence')
                ->first();

        $this->scheduleOrigin = $event === null ? null : ScheduleOrigin::fromPayload($event->payload);
        $this->scheduleOriginRead = true;

        return $this->scheduleOrigin;
    }

    /**
     * The handle for the most recently spawned child workflow, or null if
     * this workflow has not spawned any children yet.
     *
     * Renamed from `child()` in v2 so the `Workflow::child(...)` static
     * facade can spawn child workflows. Use `lastChild()` for the handle
     * lookup and `Workflow::child(...)` / `Workflow::executeChildWorkflow(...)`
     * to spawn a new child.
     */
    public function lastChild(): ?ChildWorkflowHandle
    {
        $children = $this->children();

        if ($children === []) {
            return null;
        }

        return $children[array_key_last($children)];
    }

    /**
     * @return list<ChildWorkflowHandle>
     */
    public function children(): array
    {
        return ChildWorkflowHandles::forRun($this->run, $this->visibleSequence, $this->commandDispatchEnabled);
    }

    /**
     * The history budget as of the current workflow step: the same value on every replay (#859).
     *
     * Use this, not historyLength()/shouldContinueAsNew(), when workflow code checks the budget
     * more than once in a run, for example inside a loop. Those older methods read the run's whole
     * current history, so on replay an earlier iteration can see a later total and take a different
     * branch than it did originally. They are kept unchanged so runs that already decided with them
     * still replay.
     *
     * @return array{
     *     history_event_count: int,
     *     history_size_bytes: int,
     *     history_fan_out: int,
     *     continue_as_new_recommended: bool,
     *     pressure: string,
     *     pressure_dimensions: list<string>,
     *     observation: string
     * }
     */
    public function historyBudgetAtStep(): array
    {
        return HistoryBudget::forRunAtStep($this->run, $this->visibleSequence);
    }

    /**
     * Whether continue-as-new is recommended as of the current workflow step, the same on every replay (#859).
     */
    public function shouldContinueAsNewAtStep(): bool
    {
        return $this->historyBudgetAtStep()['continue_as_new_recommended'];
    }

    /**
     * Whole current history length. Not replay-stable when read more than once per run: prefer
     * {@see historyBudgetAtStep()}.
     */
    public function historyLength(): int
    {
        return HistoryBudget::forRun($this->run)['history_event_count'];
    }

    public function historySize(): int
    {
        return HistoryBudget::forRun($this->run)['history_size_bytes'];
    }

    /**
     * Maximum parallel-group breadth recorded in this run's history. Useful
     * for workflows that fan out work and want to decide whether to continue
     * as new before the next batch grows the active set.
     */
    public function historyFanOut(): int
    {
        return HistoryBudget::forRun($this->run)['history_fan_out'];
    }

    /**
     * Reads the run's whole current history. Inside a loop this is not replay-stable: prefer
     * {@see shouldContinueAsNewAtStep()}.
     */
    public function shouldContinueAsNew(): bool
    {
        return HistoryBudget::forRun($this->run)['continue_as_new_recommended'];
    }

    /**
     * Three-state pressure indicator derived from history budgets:
     * `ok` (under all soft thresholds), `approaching` (at/above any soft
     * threshold), or `continue_as_new_recommended` (at/above any hard
     * threshold). Workflow code can branch on this directly to compact or
     * continue-as-new without re-implementing the threshold ladder.
     */
    public function historyBudgetPressure(): string
    {
        return HistoryBudget::forRun($this->run)['pressure'];
    }

    /**
     * Open the durable message stream for this run.
     */
    public function messages(?string $streamKey = null, ?MessageService $messages = null): MessageStream
    {
        RunPayloadProtection::refuseUnsupported($this->run);
        $this->messageReplayLedger ??= new MessageReplayLedger();

        return MessageStream::forWorkflowCode(
            $this->run,
            $streamKey,
            $messages,
            $this->visibleSequence,
            $this->messageReplayLedger,
            readOnly: fn (): bool => ! $this->commandDispatchEnabled,
            currentStep: fn (): int => $this->visibleSequence,
            runningLiveUpdate: fn (): bool => $this->runningLiveUpdate,
            updateMessageReceives: fn (): ?UpdateMessageReceives => $this->updateMessageReceives,
        );
    }

    /**
     * Alias for {@see messages()} when workflow code is reading inbound messages.
     */
    public function inbox(?string $streamKey = null, ?MessageService $messages = null): MessageStream
    {
        return $this->messages($streamKey, $messages);
    }

    /**
     * Alias for {@see messages()} when workflow code is sending outbound messages.
     */
    public function outbox(?string $streamKey = null, ?MessageService $messages = null): MessageStream
    {
        return $this->messages($streamKey, $messages);
    }

    public function addCompensation(callable $compensation): static
    {
        $this->compensations[] = $compensation;

        return $this;
    }

    public function setParallelCompensation(bool $parallel): static
    {
        $this->parallelCompensation = $parallel;

        return $this;
    }

    public function setContinueWithError(bool $continueWithError): static
    {
        $this->continueWithError = $continueWithError;

        return $this;
    }

    /**
     * Run registered compensations in reverse order. They run under a
     * cancellation shield, as SDK sagas do, so a cooperative cancellation
     * request that arrives during compensation does not skip the remaining
     * compensations. The cleanup deadline, termination and run timeouts
     * still apply.
     */
    public function compensate(): void
    {
        if (WorkflowFiberContext::active()) {
            WorkflowFiberContext::cancellationShield(fn () => WorkflowFiberContext::withoutForwardBudgets(
                fn () => $this->runCompensations()
            ));

            return;
        }

        $this->runCompensations();
    }

    /**
     * Where this code runs relative to the run's committed history.
     *
     * Use it for logging and diagnostics only. Never branch durable workflow
     * commands on it.
     */
    public function replayState(): WorkflowReplayState
    {
        if ($this->replayOnly) {
            return WorkflowReplayState::Replaying;
        }

        if ($this->runningLiveUpdate) {
            return WorkflowReplayState::Executing;
        }

        if ($this->replayBoundary === null) {
            return WorkflowReplayState::Unavailable;
        }

        // Update handlers re-applied from history run with commands disabled.
        if (! $this->commandDispatchEnabled) {
            return WorkflowReplayState::Replaying;
        }

        return $this->visibleSequence <= $this->replayBoundary
            ? WorkflowReplayState::Replaying
            : WorkflowReplayState::Executing;
    }

    /**
     * True while this code is being replayed rather than run for the first time.
     */
    public function isReplaying(): bool
    {
        return $this->replayState() === WorkflowReplayState::Replaying;
    }

    /**
     * A PSR-3 logger that writes through the Laravel logger only when this
     * code runs for the first time, adding the run's identity to each line.
     *
     * Ordinary `Log::info()` calls in workflow code repeat on every wake-up,
     * because the engine replays the workflow from its history.
     */
    public function logger(?string $channel = null): WorkflowLogger
    {
        return new WorkflowLogger($this, $channel);
    }

    /**
     * Write a workflow log line once the workflow task's transaction commits.
     *
     * A rolled-back task writes nothing. When the code parks without recording
     * a step, the engine cancels the lines from that step on, so the task that
     * moves past it writes them.
     *
     * @internal
     */
    public function deferWorkflowLog(\Closure $write): void
    {
        $pending = new \stdClass();
        $pending->cancelled = false;
        // The step this code reaches next; an update handler's lines commit with its UpdateApplied.
        $pending->sequence = $this->visibleSequence;
        $pending->live = $this->runningLiveUpdate;
        $this->pendingLogWrites[] = $pending;

        $connection = \Workflow\V2\Support\ConfiguredV2Models::connection();

        // Embedded workflow tasks run inside a transaction; outside one there
        // is nothing to wait for, so the line is written at once.
        if ($connection->transactionLevel() === 0) {
            $write();

            return;
        }

        $connection->afterCommit(static function () use ($pending, $write): void {
            if (! $pending->cancelled) {
                $write();
            }
        });
    }

    /**
     * Drop the log lines from code at or past this step: the code parked
     * without recording a step there, so it runs again in a later task.
     *
     * @internal
     */
    public function cancelPendingWorkflowLogs(int $fromSequence): void
    {
        // Lines at an earlier step have a recorded step after them and stand.
        foreach ($this->pendingLogWrites as $pending) {
            if (! $pending->live && $pending->sequence >= $fromSequence) {
                $pending->cancelled = true;
            }
        }
    }

    /**
     * Start a workflow task whose committed history ends at this step.
     *
     * @internal
     */
    public function beginReplayRegion(int $committedSequence): void
    {
        $this->pendingLogWrites = [];
        $this->replayBoundary = max(0, $committedSequence);
    }

    /**
     * Mark an instance rebuilt only to answer a query or validator.
     *
     * @internal
     */
    public function markReplayOnly(): void
    {
        $this->replayOnly = true;
    }

    public function syncExecutionCursor(int $visibleSequence): void
    {
        $this->visibleSequence = max(1, $visibleSequence);
    }

    /**
     * The step position workflow code reaches next.
     *
     * @internal Read by the engine to record where workflow code failed.
     */
    public function executionCursor(): int
    {
        return $this->visibleSequence;
    }

    /**
     * Run a newly applied update handler. Its code runs for the first time,
     * at the step the update is recorded at, which history may already have
     * passed, so its receives may consume.
     *
     * @internal
     */
    public function runLiveUpdateHandler(callable $handler): mixed
    {
        $previous = $this->runningLiveUpdate;
        $this->runningLiveUpdate = true;

        try {
            return $handler();
        } finally {
            $this->runningLiveUpdate = $previous;
        }
    }

    /**
     * Run an update handler while its stream receives are recorded or, for a
     * replay, answered from what the live handler recorded.
     *
     * @internal
     */
    public function withUpdateMessageReceives(UpdateMessageReceives $receives, callable $handler): mixed
    {
        $previous = $this->updateMessageReceives;
        $this->updateMessageReceives = $receives;

        try {
            return $handler();
        } finally {
            $this->updateMessageReceives = $previous;
        }
    }

    public function setCommandDispatchEnabled(bool $enabled): void
    {
        $this->commandDispatchEnabled = $enabled;
    }

    // ── Static authoring facade ─────────────────────────────────────────────
    //
    // The static methods below delegate to the namespaced helpers under
    // `Workflow\V2\*` (see src/V2/functions.php). They exist so workflow
    // authors can use the more conventional `Workflow::timer(...)` form
    // without an extra import. See the class docblock for example usage.
    //
    // These are pure delegates. Behaviour, determinism guarantees, and
    // operand/return types come from the underlying helper functions.

    /**
     * Read the deterministic workflow time.
     *
     * Inside a workflow fiber, returns the timestamp of the last history
     * event the executor replayed. Outside a workflow, returns wall-clock.
     *
     * @see \Workflow\V2\now()
     */
    public static function now(): \Carbon\CarbonInterface
    {
        return now();
    }

    /**
     * Invoke an activity and wait for its result.
     *
     * @see activity()
     */
    public static function activity(string $activity, mixed ...$arguments): mixed
    {
        return activity($activity, ...$arguments);
    }

    /**
     * Alias for {@see activity()} matching Temporal's `executeActivity` name.
     */
    public static function executeActivity(string $activity, mixed ...$arguments): mixed
    {
        return activity($activity, ...$arguments);
    }

    /**
     * Start a durable Nexus service operation and wait according to its
     * operation mode.
     *
     * Returns a {@see \Workflow\V2\Support\ServiceOperationResult} containing
     * the durable service-call id and the latest call surface. Terminal service
     * failures are thrown as typed restored workflow exceptions.
     *
     * @api Stable v2 workflow authoring API.
     *
     * @see serviceOperation()
     */
    public static function serviceOperation(
        string $endpointName,
        string $serviceName,
        string $operationName,
        mixed $requestPayload = null,
        ?ServiceOperationOptions $options = null,
    ): mixed {
        return serviceOperation($endpointName, $serviceName, $operationName, $requestPayload, $options);
    }

    public static function workerSession(string $sessionId, ?WorkerSessionOptions $options = null): WorkerSession
    {
        return workerSession($sessionId, $options);
    }

    /**
     * Invoke an activity in the current workflow worker process.
     *
     * The call records normal activity history with `execution_mode=local`
     * and bypasses ordinary activity-task queueing.
     *
     * @see localActivity()
     */
    public static function localActivity(string $activity, mixed ...$arguments): mixed
    {
        return localActivity($activity, ...$arguments);
    }

    /**
     * Alias for {@see localActivity()} matching Temporal's naming.
     */
    public static function executeLocalActivity(string $activity, mixed ...$arguments): mixed
    {
        return localActivity($activity, ...$arguments);
    }

    /**
     * Invoke a child workflow and wait for its result.
     *
     * Pass a {@see \Workflow\V2\Support\ChildWorkflowOptions} as the first
     * argument to override the parent-close policy or routing for this
     * call. The default parent-close policy is
     * {@see \Workflow\V2\Enums\ParentClosePolicy::Abandon}, which leaves
     * the child running independently when the parent closes.
     *
     * @see child()
     */
    public static function child(string $workflow, mixed ...$arguments): mixed
    {
        return child($workflow, ...$arguments);
    }

    /**
     * Alias for {@see child()} matching Temporal's `executeChildWorkflow` name.
     *
     * Inherits the same {@see \Workflow\V2\Support\ChildWorkflowOptions}
     * contract: the default parent-close policy is
     * {@see \Workflow\V2\Enums\ParentClosePolicy::Abandon}.
     */
    public static function executeChildWorkflow(string $workflow, mixed ...$arguments): mixed
    {
        return child($workflow, ...$arguments);
    }

    /**
     * Durably signal another workflow in this workflow's namespace.
     *
     * @param array<int|string, mixed> $arguments
     *
     * @see signalExternalWorkflow()
     *
     * @experimental Durable signal-external may change in a minor release.
     * See docs/api-stability.md#durable-signal-external.
     */
    public static function signalExternalWorkflow(
        string $workflowId,
        string $signalName,
        array $arguments = [],
        ?string $runId = null,
    ): ExternalSignalResult|SignalExternalWorkflowCall {
        return signalExternalWorkflow($workflowId, $signalName, $arguments, $runId);
    }

    /**
     * Confirm native child admission, then await its result separately if needed.
     *
     * This milestone is available in embedded execution. A queued request is
     * insufficient: the returned receipt identifies the durable child run.
     *
     * @experimental Native child start may change in a minor release.
     * See docs/api-stability.md#state-machines.
     */
    public static function startChild(string $workflow, mixed ...$arguments): StartedChildWorkflow
    {
        return startChild($workflow, ...$arguments);
    }

    /**
     * Run a callable as an auto-generated child workflow.
     *
     * @see async()
     */
    public static function async(callable $callback): mixed
    {
        return async($callback);
    }

    /**
     * Await a list of concurrent calls and return their resolved results in
     * iteration order.
     *
     * @see all()
     */
    public static function all(iterable $calls, ?string $failurePolicy = null): mixed
    {
        return all($calls, $failurePolicy);
    }

    /**
     * Alias for {@see all()} matching the "run these in parallel" intent.
     */
    public static function parallel(iterable $calls, ?string $failurePolicy = null): mixed
    {
        return parallel($calls, $failurePolicy);
    }

    /**
     * Start independent durable calls and resume when one selected member
     * commits its terminal outcome. Losing handles remain available on the
     * returned selection result.
     *
     * @param iterable<int|string, mixed> $calls
     */
    public static function select(iterable $calls): Support\SelectionResult|Support\SelectCall
    {
        return select($calls);
    }

    /**
     * Wait for a condition closure to become truthy, for a signal by name,
     * or for either plus a timeout.
     *
     * @see await()
     */
    public static function await(
        callable|string $condition,
        int|string|CarbonInterval|null $timeout = null,
        ?string $conditionKey = null,
    ): mixed {
        return await($condition, $timeout, $conditionKey);
    }

    /**
     * Wait for a condition or signal with an explicit timeout, failing the
     * await when the timeout elapses.
     */
    public static function awaitWithTimeout(
        int|string|CarbonInterval $timeout,
        callable|string $condition,
        ?string $conditionKey = null,
    ): mixed {
        return await($condition, $timeout, $conditionKey);
    }

    /**
     * Wait for a named signal. Equivalent to `await(<signal name>)`.
     */
    public static function awaitSignal(string $name): mixed
    {
        return await($name);
    }

    /**
     * Suspend until a timer fires.
     *
     * @see timer()
     */
    public static function timer(int|string|CarbonInterval $duration): mixed
    {
        return timer($duration);
    }

    /**
     * Defer a cooperative cancellation request while durable cleanup runs.
     * Terminal cancel, terminate, and the cleanup deadline still take effect.
     */
    public static function cancellationShield(callable $callback): mixed
    {
        return cancellationShield($callback);
    }

    /**
     * Capture the result of a side-effect closure in history so replay
     * returns the same value on subsequent attempts.
     *
     * @see sideEffect()
     */
    public static function sideEffect(callable $callback): mixed
    {
        return sideEffect($callback);
    }

    /**
     * Generate a replay-stable UUIDv4.
     *
     * @see uuid4()
     */
    public static function uuid4(): mixed
    {
        return uuid4();
    }

    /**
     * Generate a replay-stable, time-sortable UUIDv7.
     *
     * @see uuid7()
     */
    public static function uuid7(): mixed
    {
        return uuid7();
    }

    /**
     * Terminate the current run by starting a new one with the provided
     * arguments, preserving workflow instance identity.
     *
     * @see continueAsNew()
     */
    public static function continueAsNew(mixed ...$arguments): mixed
    {
        return continueAsNew(...$arguments);
    }

    /**
     * @see continueAsNewWithTarget()
     */
    public static function continueAsNewWithTarget(mixed $target, mixed ...$arguments): mixed
    {
        return continueAsNewWithTarget($target, ...$arguments);
    }

    /**
     * Declare a workflow-code versioning change and receive the negotiated
     * version for the current run.
     *
     * @see getVersion()
     */
    public static function getVersion(
        string $changeId,
        int $minSupported = WorkflowStub::DEFAULT_VERSION,
        int $maxSupported = 1,
    ): mixed {
        return getVersion($changeId, $minSupported, $maxSupported);
    }

    /**
     * Return whether this workflow run has crossed a replay-safe code patch.
     *
     * @see patched()
     */
    public static function patched(string $changeId): mixed
    {
        return patched($changeId);
    }

    /**
     * Keep a patch marker alive after the old workflow branch is removed.
     *
     * @see deprecatePatch()
     */
    public static function deprecatePatch(string $changeId): mixed
    {
        return deprecatePatch($changeId);
    }

    /**
     * Upsert non-indexed memo metadata on the current workflow run.
     *
     * @param array<string, mixed> $entries
     *
     * @see upsertMemo()
     */
    public static function upsertMemo(array $entries): void
    {
        upsertMemo($entries);
    }

    /**
     * Upsert indexed search attributes on the current workflow run.
     *
     * @param array<string, scalar|list<string>|null> $attributes
     *
     * @see upsertSearchAttributes()
     */
    public static function upsertSearchAttributes(array $attributes): void
    {
        upsertSearchAttributes($attributes);
    }

    // Timer sugar --------------------------------------------------------

    public static function seconds(int $seconds): mixed
    {
        return seconds($seconds);
    }

    public static function minutes(int $minutes): mixed
    {
        return minutes($minutes);
    }

    public static function hours(int $hours): mixed
    {
        return hours($hours);
    }

    public static function days(int $days): mixed
    {
        return days($days);
    }

    public static function weeks(int $weeks): mixed
    {
        return weeks($weeks);
    }

    public static function months(int $months): mixed
    {
        return months($months);
    }

    public static function years(int $years): mixed
    {
        return years($years);
    }

    private function runCompensations(): void
    {
        $reversed = array_reverse($this->compensations);

        if ($this->parallelCompensation) {
            // Pass each compensation closure directly to all(): it uses
            // whileInactive() to capture the ActivityCall/ChildWorkflowCall the
            // closure produces without executing it serially in-fiber. Calling
            // $compensation() here would resolve the activity synchronously and
            // hand all() plain string results, which it rejects (AllCall only
            // accepts the call objects).
            if ($this->continueWithError) {
                try {
                    all($reversed);
                } catch (Throwable) {
                    // continueWithError applies uniformly: swallow parallel compensation failures
                }
            } else {
                all($reversed);
            }
        } else {
            foreach ($reversed as $compensation) {
                try {
                    $compensation();
                } catch (Throwable $e) {
                    if (! $this->continueWithError) {
                        throw $e;
                    }
                }
            }
        }
    }
}
