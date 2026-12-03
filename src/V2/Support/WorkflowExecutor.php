<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use WeakMap;
use Workflow\Serializers\AvroValueJsonProjection;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\CommandContext;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Contracts\ServiceControlPlane;
use Workflow\V2\Contracts\WorkflowControlPlane;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\CancellationPolicy;
use Workflow\V2\Enums\ChildCallStatus;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\CommandStatus;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\FailureCategory;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\ParentClosePolicy;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\SignalStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Enums\UpdateStatus;
use Workflow\V2\Exceptions\ActivityRetryPolicyMismatchException;
use Workflow\V2\Exceptions\ConditionWaitDefinitionMismatchException;
use Workflow\V2\Exceptions\DurableOperationCancelledException;
use Workflow\V2\Exceptions\ExternalSignalRefusedException;
use Workflow\V2\Exceptions\HistoryEventShapeMismatchException;
use Workflow\V2\Exceptions\StructuralLimitExceededException;
use Workflow\V2\Exceptions\UnresolvedWorkflowFailureException;
use Workflow\V2\Exceptions\UnsupportedWorkflowYieldException;
use Workflow\V2\Exceptions\VersionRangeMismatchException;
use Workflow\V2\Exceptions\WorkflowCancellationRequestedException;
use Workflow\V2\Exceptions\WorkflowEntryArgumentsMismatchException;
use Workflow\V2\Exceptions\WorkflowTimeoutException;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowMemo;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\StartedChildWorkflow;
use Workflow\V2\StateMachine\Binding\ChildReservationStore;
use Workflow\V2\Workflow;
use Workflow\WorkflowMetadata;

final class WorkflowExecutor
{
    public const DEADLINE_NOT_EXPIRED = 'not_expired';

    public const DEADLINE_CLOSED = 'closed';

    /**
     * An oversized ordinary deadline close cancelled one bounded batch of
     * open work; the run is still open and its close continues (#1116).
     */
    public const DEADLINE_CLOSING = 'closing';

    private const PARALLEL_CHILD_SCHEDULING_BATCH = 256;

    /**
     * The workflow object running the current task. When workflow code fails
     * without an activity step, its cursor is the step where it failed.
     */
    private ?Workflow $taskWorkflow = null;

    /**
     * @var WeakMap<WorkflowTask, WorkflowExecution>|null
     */
    private ?WeakMap $dispatchedExecutions = null;

    /**
     * Whether the run dispatching a parallel group has memos or search
     * attributes for its new children to inherit. Null outside a dispatch.
     *
     * @var array{run: string, models: array<class-string, bool>}|null
     */
    private ?array $groupParentRows = null;

    /**
     * The step a warm continuation reached before this task fell back to a
     * cold replay of the same task. The cold rerun replays that code, so the
     * workflow logger must not observe it as new (#227).
     */
    private ?int $replayFloor = null;

    public function run(
        WorkflowRun $run,
        WorkflowTask $task,
        ?WorkflowContinuationSession $continuation = null,
    ): ?WorkflowTask {
        $sample = WorkflowExecutionProfile::begin('executor');
        try {
            return $this->runTask($run, $task, $continuation);
        } finally {
            $this->replayFloor = null;
            WorkflowExecutionProfile::finish($sample);
        }
    }

    /**
     * Fail a run whose claimed workflow task kept losing its lease, when
     * workflows.v2.workflow_task_lost_leases.fail_run is enabled (#1231).
     * Called under the task and run locks, before any workflow code runs.
     */
    public function failAfterLostLeases(WorkflowRun $run, WorkflowTask $task): void
    {
        $this->failRun(
            $run,
            $task,
            WorkflowTaskLeaseLoss::exceptionFor($task),
            'workflow_run',
            $run->id,
            advanceTurn: false,
        );
    }

    /**
     * Close a run whose server-enforced execution or run deadline elapsed.
     *
     * External worker bridges call this while holding the task and run locks,
     * immediately before accepting commands. This makes the deadline the
     * authority at the workflow-task commit boundary, even when the watchdog
     * cannot repair a run because its task remains leased.
     */
    public function timeoutIfDeadlineExpired(WorkflowRun $run, WorkflowTask $task): bool
    {
        return $this->closeExpiredDeadline($run, $task) !== self::DEADLINE_NOT_EXPIRED;
    }

    /**
     * The bounded deadline close (#1116). An ordinary run whose open work
     * fits one close transaction is timed out at once, as before. A larger
     * one has the first bounded batch of its open work cancelled, in the
     * order and with the history the single close writes, and stays open
     * and expired with its workflow task released to Ready, so the watchdog
     * continues the close without a worker. Every pass shrinks the open
     * work, so a close always finishes. Opted-in timeout cleanup keeps its
     * own close.
     *
     * @return self::DEADLINE_*
     */
    public function closeExpiredDeadline(WorkflowRun $run, WorkflowTask $task): string
    {
        $childRelations = [
            'childLinks.childRun.instance.currentRun',
            'childLinks.childRun.failures',
            'childLinks.childRun.historyEvents',
        ];
        $schedulingChildren = ($task->payload['resume_reason'] ?? null) === WorkflowTask::PARALLEL_CHILD_SCHEDULING
            && ! $this->deadlineExpired($run);
        $sample = WorkflowExecutionProfile::begin('initial_history_load');
        try {
            $run->load([
                'instance',
                'activityExecutions',
                'timers',
                'failures',
                'tasks',
                'commands',
                'updates',
                'historyEvents',
                ...($schedulingChildren ? ['childLinks'] : $childRelations),
            ]);
        } finally {
            WorkflowExecutionProfile::finish($sample);
        }

        if (! $this->deadlineExpired($run)) {
            return self::DEADLINE_NOT_EXPIRED;
        }

        if ($schedulingChildren) {
            $run->loadMissing($childRelations);
        }
        $cascadeBudget = null;
        if ($this->cancelOpenWorkBatchBeforeDeadlineClose($run, $task, $cascadeBudget)) {
            return self::DEADLINE_CLOSING;
        }

        $this->timeoutRun($run, $task, cascadeBudget: $cascadeBudget);

        return self::DEADLINE_CLOSED;
    }

    /**
     * Finish portable cleanup with the original cancellation outcome.
     * The caller holds the task and run locks before accepting a terminal command.
     */
    public function finishPortableCooperativeCancellation(WorkflowRun $run, WorkflowTask $task): bool
    {
        if (! is_string($run->cancellation_request_command_id)) {
            return false;
        }
        $run->load([
            'instance', 'activityExecutions', 'timers', 'failures', 'tasks', 'commands',
            'updates', 'historyEvents', 'childLinks.childRun.instance.currentRun',
            'childLinks.childRun.failures', 'childLinks.childRun.historyEvents',
        ]);
        $this->finishCooperativeCancellation($run, $task, 'Cooperative cancellation completed.');

        return true;
    }

    public function cancelIfCleanupDeadlineExpired(WorkflowRun $run, WorkflowTask $task): bool
    {
        if (
            $run->status->isTerminal()
            || ! is_string($run->cancellation_request_command_id)
            || $run->cancellation_deadline_at === null
            || now()
                ->lt($run->cancellation_deadline_at)
        ) {
            return false;
        }

        $run->load([
            'instance',
            'activityExecutions',
            'timers',
            'failures',
            'tasks',
            'commands',
            'updates',
            'historyEvents',
            'childLinks.childRun.instance.currentRun',
            'childLinks.childRun.failures',
            'childLinks.childRun.historyEvents',
        ]);
        if ($this->deadlineExpired($run)) {
            $this->timeoutRun($run, $task);

            return true;
        }
        $this->finishCooperativeCancellation($run, $task, 'Cooperative cancellation cleanup deadline expired.');

        return true;
    }

    /**
     * The caller holds the parent run lock; child terminal history, not row status, authorizes recovery.
     */
    public function recoverClosedChildResolutions(WorkflowRun $parentRun): void
    {
        if ($parentRun->status->isTerminal() || $parentRun->tasks()
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->lockForUpdate()
            ->exists()) {
            return;
        }

        $parentRun->setRelation('historyEvents', $parentRun->historyEvents()->lockForUpdate()->get());
        foreach (ChildRunHistory::knownSequences($parentRun) as $sequence) {
            if (ChildRunHistory::resolutionEventForSequence($parentRun, $sequence) !== null) {
                continue;
            }
            try {
                WorkflowStepHistory::assertCompatible($parentRun, $sequence, WorkflowStepHistory::CHILD_WORKFLOW);
                WorkflowStepHistory::assertTypedHistoryRecorded(
                    $parentRun,
                    $sequence,
                    WorkflowStepHistory::CHILD_WORKFLOW
                );
            } catch (HistoryEventShapeMismatchException) {
                continue;
            }

            $childRun = ChildRunHistory::childRunForSequence($parentRun, $sequence);
            if (! $childRun instanceof WorkflowRun || ! $childRun->historyEvents->contains(
                static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, [
                    HistoryEventType::WorkflowCompleted,
                    HistoryEventType::WorkflowFailed,
                    HistoryEventType::WorkflowCancelled,
                    HistoryEventType::WorkflowTerminated,
                ], true)
            )) {
                continue;
            }
            if ($this->startChildRetryIfAvailable($parentRun, $sequence, $childRun) === null) {
                $this->recordChildResolution($parentRun, null, $sequence, $childRun);
            }
            $parentRun->unsetRelation('childLinks');
            $parentRun->setRelation('historyEvents', $parentRun->historyEvents()->lockForUpdate()->get());
        }
    }

    public function deliverPortableCancellation(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $callKind,
        int $sequenceSpan = 1,
        ?int $operationSequence = null,
        int $operationSequenceSpan = 1,
    ): ?WorkflowHistoryEvent {
        $existing = CooperativeCancellationDelivery::recorded($run);
        if ($existing instanceof WorkflowHistoryEvent) {
            return $existing;
        }
        $run->loadMissing(['tasks', 'timers', 'activityExecutions']);
        $targetSequence = $operationSequence ?? $sequence;
        $targetSpan = $operationSequence === null ? $sequenceSpan : $operationSequenceSpan;
        $waiting = false;
        for ($offset = 0; $offset < $targetSpan; ++$offset) {
            $targetKind = in_array($callKind, ['parallel', 'selection_handle'], true)
                ? CooperativeCancellationDelivery::callKindAt($run, $targetSequence + $offset)
                : $callKind;
            if ($targetKind !== null) {
                $waiting = $this->cancelOpenWaitAtSequence(
                    $run,
                    $task,
                    $targetSequence + $offset,
                    $targetKind
                ) || $waiting;
            }
        }
        if ($waiting) {
            ActivityCancellationWait::bindBoundary(
                $task,
                $sequence,
                $callKind,
                $sequenceSpan,
                $operationSequence,
                $operationSequenceSpan
            );
            $this->waitForNextResumeSource($run, $task);

            return null;
        }

        return CooperativeCancellationDelivery::record(
            $run,
            $task,
            $sequence,
            $callKind,
            $sequenceSpan,
            $operationSequence,
            $operationSequenceSpan,
        );
    }

    /**
     * Cancel one bounded batch of an oversized ordinary run's open work, as
     * {@see self::timeoutRun()} would: open activities with their tasks and
     * cancellation history, then pending timers with theirs, then other open
     * tasks. Returns false, writing nothing, when the open work and the close
     * fit one transaction's budget, which then holds what is left for the
     * terminal cascade, or when the run's close belongs to opted-in timeout
     * cleanup.
     */
    private function cancelOpenWorkBatchBeforeDeadlineClose(
        WorkflowRun $run,
        WorkflowTask $task,
        ?DeadlineCloseBudget &$cascadeBudget = null,
    ): bool {
        $cascadeBudget = null;
        if (CooperativeCancellationDelivery::context($run)?->isTimeout() === true
            || ($run->timeout_cleanup_work_deadline_at !== null && $run->cancellation_request_command_id === null)) {
            return false;
        }
        $budget = DeadlineCloseBudget::forTransaction();
        if ($budget === null) {
            return false;
        }

        $openTasks = $run->tasks
            ->filter(static fn (WorkflowTask $t): bool => in_array(
                $t->status,
                [TaskStatus::Ready, TaskStatus::Leased],
                true
            ) && $t->id !== $task->id)
            ->values();
        $openActivities = $run->activityExecutions
            ->filter(static fn (ActivityExecution $e): bool => in_array($e->status, [
                ActivityStatus::Pending,
                ActivityStatus::Running,
            ], true))
            ->values();
        $openTimers = $run->timers
            ->filter(static fn (WorkflowTimer $t): bool => $t->status === TimerStatus::Pending)
            ->values();
        $activityIds = $openActivities->pluck('id')
            ->all();
        $tasksByActivity = $openTasks
            ->filter(static fn (WorkflowTask $t): bool => in_array(
                $t->payload['activity_execution_id'] ?? null,
                $activityIds,
                true
            ))
            ->groupBy(static fn (WorkflowTask $t): string => $t->payload['activity_execution_id']);
        $otherTasks = $openTasks
            ->reject(static fn (WorkflowTask $t): bool => in_array(
                $t->payload['activity_execution_id'] ?? null,
                $activityIds,
                true
            ))
            ->values();
        // An activity's cost includes one task; any further task is charged
        // as another open task.
        $activityCost = static fn (ActivityExecution $execution): array => DeadlineCloseBudget::plus(
            DeadlineCloseBudget::ACTIVITY,
            DeadlineCloseBudget::TASK,
            max(0, $tasksByActivity->get($execution->id, collect())->count() - 1),
        );

        $openWork = DeadlineCloseBudget::CLOSE;
        foreach ($openActivities as $execution) {
            $openWork = DeadlineCloseBudget::plus($openWork, $activityCost($execution));
        }
        $openWork = DeadlineCloseBudget::plus($openWork, DeadlineCloseBudget::TIMER, $openTimers->count());
        $openWork = DeadlineCloseBudget::plus($openWork, DeadlineCloseBudget::TASK, $otherTasks->count());
        if ($budget->fits($openWork)
            || ($openActivities->isEmpty() && $openTimers->isEmpty() && $otherTasks->isEmpty())) {
            // The terminal cascade (accepted updates, then children) gets
            // what is left of this transaction's budget. With no open work
            // left, the run closes even under a budget smaller than the close.
            $budget->reserve($openWork);
            $cascadeBudget = $budget;

            return false;
        }

        $now = now();
        $cancelTask = static function (WorkflowTask $openTask): void {
            $openTask->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
        };

        // Every batch takes at least one item, so the close always finishes.
        $budget->progressing()
            ->reserve(DeadlineCloseBudget::PASS);
        $full = false;
        foreach ($openActivities as $execution) {
            if (! $budget->take($activityCost($execution))) {
                $full = true;

                break;
            }
            $activityTasks = $tasksByActivity->get($execution->id, collect());
            $activityTasks->each($cancelTask);
            $execution->forceFill([
                'status' => ActivityStatus::Cancelled,
                'closed_at' => $execution->closed_at ?? $now,
            ])->save();
            ActivityCancellation::record($run, $execution, $activityTasks->last());
        }
        foreach ($full ? [] : $openTimers as $timer) {
            if (! $budget->take(DeadlineCloseBudget::TIMER)) {
                $full = true;

                break;
            }
            $timer->forceFill([
                'status' => TimerStatus::Cancelled,
            ])->save();
            TimerCancellation::record($run, $timer);
        }
        foreach ($full ? [] : $otherTasks as $openTask) {
            if (! $budget->take(DeadlineCloseBudget::TASK)) {
                break;
            }
            $cancelTask($openTask);
        }

        // The run stays open and expired. Its task goes back to Ready, so the
        // watchdog, not a worker, continues the close on its next pass.
        if ($task->status === TaskStatus::Leased) {
            $task->forceFill([
                'status' => TaskStatus::Ready,
                'available_at' => $now,
                'leased_at' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
        }
        $run->forceFill([
            'last_progress_at' => $now,
        ])->save();
        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );

        return true;
    }

    private function runTask(
        WorkflowRun $run,
        WorkflowTask $task,
        ?WorkflowContinuationSession $continuation,
    ): ?WorkflowTask {
        $deadlineClose = $this->closeExpiredDeadline($run, $task);
        if ($deadlineClose === self::DEADLINE_CLOSING) {
            // The released task carries the bounded close's next batch (#1116).
            return $task;
        }
        if ($deadlineClose === self::DEADLINE_CLOSED || $this->cancelIfCleanupDeadlineExpired($run, $task)) {
            return null;
        }

        RunPayloadProtection::assertWritable($run);

        // At the work deadline an opted-in run enters timeout cleanup once and
        // this task runs workflow code with the interruption (#863).
        if (TimeoutCleanup::enter($run, now())) {
            $run->load('historyEvents');
        }

        $sample = WorkflowExecutionProfile::begin('initialization');
        try {
            $state = $this->prepareExecution($run, $task, $continuation);
        } finally {
            WorkflowExecutionProfile::finish($sample);
        }
        if ($state === null) {
            return null;
        }

        return $this->advanceExecution($state, $continuation);
    }

    private function prepareExecution(
        WorkflowRun $run,
        WorkflowTask $task,
        ?WorkflowContinuationSession $continuation,
    ): ?WorkflowTaskExecution {
        $workflowClass = WorkflowDefinitionFingerprint::resolveClassForRun($run);
        $frame = $continuation?->begin($run, $task, $workflowClass);
        $workflow = $frame?->workflow ?? RuntimeObjectFactory::workflow($workflowClass, $run);
        $this->taskWorkflow = $workflow;
        $run = $workflow->run;
        $workflow->beginReplayRegion(max(
            WorkflowReplayBoundary::committedSequence($run),
            $frame === null ? ($this->replayFloor ?? 0) : 0,
        ));
        $this->replayFloor = null;
        $arguments = [];
        if ($frame === null) {
            $entryMethod = EntryMethod::forWorkflow($workflow);
            try {
                $arguments = WorkflowEntryArguments::resolve($workflow, $run->workflowArguments(), $entryMethod);
            } catch (WorkflowEntryArgumentsMismatchException $exception) {
                $continuation?->disable('entry_arguments_mismatch');
                $this->blockReplayUntilCompatibleEntryArguments($run, $task, $exception);

                return null;
            }
        }

        try {
            $versionDecisions = new VersionDecisions($run);
            if ($frame === null) {
                $continuation?->recordColdEntry();
                $execution = WorkflowExecution::start(
                    $workflow,
                    $arguments,
                    RedriveReplayClock::startedAt($run),
                    WorkflowDefinitionFingerprint::versionForRun($run),
                    allowContinueAsNewTarget: EmbeddedWorkflowHeartbeat::enabled(),
                );
                $frame = new WorkflowContinuation($workflow, $execution, $execution->current());
            }
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }

        if (! $frame->execution->valid()) {
            try {
                $this->completeRun($run, $task, $frame->execution->getReturn());
            } catch (Throwable $throwable) {
                $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            }
            return null;
        }

        $continuation?->track($frame);
        $this->syncWorkflowCursor($workflow, $frame->sequence);

        return new WorkflowTaskExecution(
            $run,
            $task,
            $frame,
            $versionDecisions,
            $workflowClass,
            EmbeddedLocalActivityScope::historySequenceAtTaskStart($task, (int) ($run->last_history_sequence ?? 0)),
        );
    }

    private function advanceExecution(
        WorkflowTaskExecution $state,
        ?WorkflowContinuationSession $continuation,
    ): ?WorkflowTask {
        while (true) {
            $result = $this->executeStep($state, $continuation);
            if ($result !== WorkflowTaskStep::ContinueExecution) {
                return $result;
            }
        }
    }

    private function executeStep(
        WorkflowTaskExecution $state,
        ?WorkflowContinuationSession &$continuation,
    ): WorkflowTask|WorkflowTaskStep|null {
        $frame = $state->frame;
        if ($continuation !== null && $frame->execution->valid() && ! $continuation->accepts($frame->current)) {
            $resumed = $continuation->resumed();
            $continuation->disable('cold_unsupported_operation');
            if ($resumed) {
                $continuation->recordColdEntry();
            }
            $continuation = null;
            if ($resumed) {
                // The warm frame ran the code before its current call; the cold
                // rerun owns the code at that call, so drop the warm lines there.
                $frame->workflow->cancelPendingWorkflowLogs($frame->sequence);
                $this->replayFloor = $frame->sequence - 1;

                return $this->run($state->run, $state->task);
            }
        }

        $sample = WorkflowExecutionProfile::begin('step_validation');
        try {
            if (! $this->validateCurrentStep($state) || ! $this->guardHistoryTransaction($state)) {
                return null;
            }
        } finally {
            WorkflowExecutionProfile::finish($sample);
        }

        $sample = WorkflowExecutionProfile::begin('durable_call_dispatch');
        $executions = $this->dispatchedExecutions ??= new WeakMap();
        $executions[$state->task] = $frame->execution;
        try {
            return $this->executeCurrentCall($state);
        } finally {
            unset($executions[$state->task]);
            WorkflowExecutionProfile::finish($sample);
        }
    }

    private function validateCurrentStep(WorkflowTaskExecution $state): bool
    {
        $run = $state->run;
        $frame = $state->frame;
        $comparingCall = false;
        try {
            while (($duplicate = $state->versionDecisions->duplicateAt(
                $frame->sequence,
                $frame->current instanceof VersionCall ? $frame->current : null,
            )) !== null) {
                $state->versionDecisions->assertDuplicate($run, $duplicate, $frame->sequence);
                WorkflowStepHistory::assertCompatible($run, $frame->sequence, WorkflowStepHistory::VERSION_MARKER, [
                    'change_id' => $duplicate->payload['change_id'],
                ]);
                ++$frame->sequence;
                $this->syncWorkflowCursor($frame->workflow, $frame->sequence);
            }
            $comparingCall = true;
            ActivityReplayIdentity::assertCall($run, $frame->current, $frame->sequence);
        } catch (Throwable $throwable) {
            if ($comparingCall && $throwable instanceof HistoryEventShapeMismatchException) {
                $frame->execution->recordMismatchSource($throwable);
            }
            $this->failRun($run, $state->task, $throwable, 'workflow_run', $run->id);
            return false;
        }

        return true;
    }

    private function guardHistoryTransaction(WorkflowTaskExecution $state): bool
    {
        $run = $state->run;
        $eventsInTransaction = ($run->last_history_sequence ?? 0) - $state->historySequenceAtTaskStart;
        if ($eventsInTransaction <= 0) {
            return true;
        }
        try {
            StructuralLimits::guardHistoryTransactionSize($eventsInTransaction);
            $this->logApproachingLimit(StructuralLimits::warnApproachingHistoryTransaction($eventsInTransaction), $run);
        } catch (StructuralLimitExceededException $limitExceeded) {
            $this->failRun($run, $state->task, $limitExceeded, 'workflow_run', $run->id);
            return false;
        }

        return true;
    }

    private function executeCurrentCall(WorkflowTaskExecution $state): WorkflowTask|WorkflowTaskStep|null
    {
        if (! $state->frame->execution->valid()) {
            $this->finishExecution($state);
            return null;
        }
        $current = $state->frame->current;
        if (RunPayloadProtection::version($state->run) !== null
            && ! $current instanceof AwaitCall
            && ! $current instanceof AwaitWithTimeoutCall
            && ! $current instanceof ActivityCall
            && ! $current instanceof AllCall
            && ! ($current instanceof ChildWorkflowCall && $current->reservation === null)
            && ! ($current instanceof StartChildWorkflowCall && $current->child->reservation === null)
            && ! $current instanceof AwaitStartedChildWorkflowCall
            && ! $current instanceof ContinueAsNewCall
            && ! $current instanceof SignalCall
            && ! $current instanceof SideEffectCall
            && ! $current instanceof VersionCall
            && ! $current instanceof UpsertSearchAttributesCall
            && ! $current instanceof UpsertMemoCall
            && ! $current instanceof TimerCall) {
            $this->failRun(
                $state->run,
                $state->task,
                new PayloadProtectionException('payload_envelope_unsupported'),
                'workflow_run',
                $state->run->id,
            );

            return null;
        }

        return match (true) {
            $current instanceof CancelDurableOperationCall => $this->executeCancelDurableOperation(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof DurableOperationHandle => $this->executeDurableOperation(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof LocalActivityCall => $this->executeLocalActivity(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof ActivityCall => $this->executeActivity($state->run, $state->task, $state->frame),
            $current instanceof AwaitCall || $current instanceof AwaitWithTimeoutCall => $this->executeConditionWait(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof SideEffectCall => $this->executeSideEffect($state->run, $state->task, $state->frame),
            $current instanceof VersionCall => $this->executeVersion(
                $state->run,
                $state->task,
                $state->frame,
                $state->versionDecisions
            ),
            $current instanceof UpsertSearchAttributesCall => $this->executeSearchAttributes(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof UpsertMemoCall => $this->executeMemo($state->run, $state->task, $state->frame),
            $current instanceof SignalExternalWorkflowCall => $this->executeExternalSignal(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof TimerCall => $this->executeTimer($state->run, $state->task, $state->frame),
            $current instanceof SignalCall => $this->executeSignal($state->run, $state->task, $state->frame),
            $current instanceof ServiceOperationCall => $this->executeServiceOperation(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof StartChildWorkflowCall => $this->executeChildStart(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof AwaitStartedChildWorkflowCall => $this->executeStartedChildAwait(
                $state->run,
                $state->task,
                $state->frame
            ),
            $current instanceof ChildWorkflowCall => $this->executeChild($state->run, $state->task, $state->frame),
            $current instanceof AllCall => $this->executeAll($state->run, $state->task, $state->frame),
            $current instanceof ContinueAsNewCall => $this->executeContinueAsNew(
                $state->run,
                $state->task,
                $state->frame,
                $state->workflowClass
            ),
            default => $this->unsupportedCall($state),
        };
    }

    private function finishExecution(WorkflowTaskExecution $state): void
    {
        $run = $state->run;
        try {
            $this->syncWorkflowCursor($state->frame->workflow, $state->frame->sequence);
            $this->completeRun($run, $state->task, $state->frame->execution->getReturn());
        } catch (Throwable $throwable) {
            $this->failRun($run, $state->task, $throwable, 'workflow_run', $run->id);
        }
    }

    private function unsupportedCall(WorkflowTaskExecution $state): ?WorkflowTask
    {
        $this->failRun(
            $state->run,
            $state->task,
            new UnsupportedWorkflowYieldException(sprintf(
                'Workflow %s yielded %s. v2 currently supports activity(), child(), async(), all(), parallel(), await(), signal(), timer(), sideEffect(), continueAsNew(), getVersion(), patched(), deprecatePatch(), upsertMemo(), and upsertSearchAttributes() only.',
                $state->run->workflow_class,
                get_debug_type($state->frame->current),
            )),
            'workflow_run',
            $state->run->id,
        );

        return null;
    }

    private function executeCancelDurableOperation(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var CancelDurableOperationCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        try {
            $this->cancelDurableOperation($run, $task, $current->handle);
            $this->syncWorkflowCursor($workflow, $sequence);
            $current = $workflowExecution->send(null);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeDurableOperation(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var DurableOperationHandle $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $resolution = $this->durableOperationResolution($run, $current);
        $handleResolution = $this->selectionOperationCancelledEvent($run, $current);
        if (! $handleResolution instanceof WorkflowHistoryEvent) {
            $handleResolution = $current->call instanceof AllCall ? $this->parallelResolutionEvent(
                $run,
                $current->call,
                $current->baseSequence,
                $current->call->leafDescriptors($current->baseSequence)
            ) : $this->waitResolutionEvent($run, $current->call, $current->baseSequence);
        }
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'selection_handle',
            $handleResolution,
            $workflowExecution,
            null,
            $current->baseSequence,
            $current->size
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            SelectionChildAwaitHistory::park($run, $task, $current, $sequence);
            // Parked without a recorded step: this code runs again (#227).
            $workflow->cancelPendingWorkflowLogs($sequence);
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            SelectionChildAwaitHistory::resume($run, $task, $current, $sequence);
            return $this->resumeCancellation($run, $task, $frame);
        }
        if (! $resolution['resolved']) {
            SelectionChildAwaitHistory::park($run, $task, $current, $sequence);
            // Parked without a recorded step: this code runs again (#227).
            $workflow->cancelPendingWorkflowLogs($sequence);
            $this->syncWorkflowCursor($workflow, $sequence);
            return $this->waitForNextResumeSource($run, $task, true);
        }
        SelectionChildAwaitHistory::resume($run, $task, $current, $sequence);
        try {
            $this->syncWorkflowCursor($workflow, $sequence);
            $current = $resolution['failure'] instanceof Throwable ? $workflowExecution->throw(
                $resolution['failure'],
                $resolution['recorded_at']
            ) : $workflowExecution->send($resolution['value'], $resolution['recorded_at']);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeLocalActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var LocalActivityCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::LOCAL_ACTIVITY, [
            'activity_type' => $current->activity,
        ])) {
            return null;
        }
        if ($this->activityHistoryEvent($run, $sequence) === null) {
            try {
                ActivityOptions::assertMaxAttempts($current->options?->maxAttempts);
            } catch (InvalidArgumentException $exception) {
                $this->failRun($run, $task, $exception, 'workflow_run', $run->id);

                return null;
            }
        }
        $localOutcome = (new LocalActivityExecutor())->execute($run, $task, $sequence, $current);
        if ($localOutcome['status'] === 'waiting') {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $this->waitForNextResumeSource($run, $task);
            return $localOutcome['next_task'];
        }
        $activityCompletion = $localOutcome['event'];
        if (! $activityCompletion instanceof WorkflowHistoryEvent) {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            if ($activityCompletion->event_type === HistoryEventType::ActivityCompleted) {
                $current = $workflowExecution->send(
                    $this->activityResult($activityCompletion, $run),
                    $activityCompletion->recorded_at
                );
            } else {
                $failureId = $activityCompletion->payload['failure_id'] ?? null;
                $current = $workflowExecution->throw(
                    $this->activityException($activityCompletion, null, $run),
                    $activityCompletion->recorded_at
                );
                $this->recordFailureHandled(
                    $run,
                    $task,
                    is_string($failureId) ? $failureId : null,
                    $sequence,
                    $activityCompletion->payload
                );
            }
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        $run->load(
            [
                'instance',
                'activityExecutions',
                'timers',
                'failures',
                'tasks',
                'commands',
                'updates',
                'historyEvents',
                'childLinks.childRun.instance.currentRun',
                'childLinks.childRun.failures',
                'childLinks.childRun.historyEvents',
            ]
        );
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var ActivityCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::ACTIVITY, [
            'activity_type' => $current->activity,
        ])) {
            return null;
        }
        $activityCompletion = $this->activityCompletionEvent($run, $sequence);
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'activity',
            $activityCompletion,
            $workflowExecution
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            return $this->resumeCancellation($run, $task, $frame);
        }
        if ($activityCompletion !== null) {
            return $this->resumeRecordedActivity($run, $task, $frame, $activityCompletion);
        }
        if ($this->activityOpenEvent($run, $sequence) !== null) {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        /** @var ActivityExecution|null $execution */
        $execution = $run->activityExecutions->firstWhere('sequence', $sequence);
        if ($execution === null) {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->scheduleActivityOrFailRun($run, $task, $sequence, $current);
        }
        if (in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
            if (! $this->ensureTypedStepHistoryRecorded($run, $task, $sequence, WorkflowStepHistory::ACTIVITY)) {
                return null;
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        if (! $this->ensureTypedStepHistoryRecorded($run, $task, $sequence, WorkflowStepHistory::ACTIVITY)) {
            return null;
        }
        return $this->resumeActivityExecution($run, $task, $frame, $execution);
    }

    private function resumeRecordedActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        WorkflowHistoryEvent $activityCompletion,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        $propagatedActivityFailure = null;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            if ($activityCompletion->event_type === HistoryEventType::ActivityCompleted) {
                $current = $workflowExecution->send(
                    $this->activityResult($activityCompletion, $run),
                    RedriveReplayClock::activityCompletedAt($activityCompletion)
                );
            } else {
                $failureId = $activityCompletion->payload['failure_id'] ?? null;
                $propagatedActivityFailure = $this->activityException($activityCompletion, null, $run);
                $current = $workflowExecution->throw($propagatedActivityFailure, $activityCompletion->recorded_at);
                $this->recordFailureHandled(
                    $run,
                    $task,
                    is_string($failureId) ? $failureId : null,
                    $sequence,
                    $activityCompletion->payload
                );
            }
        } catch (Throwable $throwable) {
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                throw $throwable;
            }
            $this->failRun(
                $run,
                $task,
                $throwable,
                'workflow_run',
                $run->id,
                $activityCompletion->event_type === HistoryEventType::ActivityFailed && $throwable === $propagatedActivityFailure ? $sequence : null
            );
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function resumeActivityExecution(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        ActivityExecution $execution,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        $propagatedActivityFailure = null;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            if ($execution->status === ActivityStatus::Completed) {
                $execution->setRelation('run', $run);
                $current = $workflowExecution->send($execution->activityResult(), $execution->closed_at);
            } else {
                $failure = $run->failures->firstWhere('source_id', $execution->id);
                $propagatedActivityFailure = $this->activityException(null, $execution, $run);
                $current = $workflowExecution->throw($propagatedActivityFailure, $execution->closed_at);
                $this->recordFailureHandled(
                    $run,
                    $task,
                    $failure instanceof WorkflowFailure ? $failure->id : null,
                    $sequence,
                    [
                        'source_kind' => 'activity_execution',
                        'source_id' => $execution->id,
                        'exception_class' => $failure?->exception_class,
                        'message' => $failure?->message,
                    ]
                );
            }
        } catch (Throwable $throwable) {
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                throw $throwable;
            }
            $this->failRun(
                $run,
                $task,
                $throwable,
                'workflow_run',
                $run->id,
                $execution->status === ActivityStatus::Failed && $throwable === $propagatedActivityFailure ? $sequence : null
            );
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeConditionWait(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var AwaitCall|AwaitWithTimeoutCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        $resolutionEvent = $this->conditionWaitResolutionEvent($run, $sequence);
        // A recorded outcome replays as recorded. Only an unresolved wait is
        // decided from the durable order of its input (#230).
        $inputOrder = null;
        if ($resolutionEvent === null) {
            $inputOrder = new ConditionWaitInputOrder();
            $inputOrder->track(
                $sequence,
                $current->condition,
                $current instanceof AwaitWithTimeoutCall
                    ? $this->conditionTimeoutFiredEvent($run, $sequence)?->sequence
                    : null,
            );
        }
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task, $inputOrder)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        try {
            ConditionWaits::assertReplayCompatible($run, $sequence, $current);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'condition',
            $resolutionEvent,
            $workflowExecution
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            return $this->resumeCancellation($run, $task, $frame);
        }
        if ($resolutionEvent !== null) {
            return $this->resumeConditionResolution($run, $task, $frame, $resolutionEvent);
        }
        return $this->waitForCondition($run, $task, $frame, $inputOrder);
    }

    private function resumeConditionResolution(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        WorkflowHistoryEvent $resolutionEvent
    ): ?WorkflowTaskStep {
        try {
            $this->syncWorkflowCursor($frame->workflow, $frame->sequence + 1);
            $frame->current = $frame->execution->send(
                $resolutionEvent->event_type === HistoryEventType::ConditionWaitSatisfied,
                $resolutionEvent->recorded_at
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$frame->sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function resumeTimedOutCondition(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        string $waitId,
        ?WorkflowTimer $timeoutTimer,
        ?WorkflowHistoryEvent $timeoutFiredEvent
    ): ?WorkflowTaskStep {
        $this->recordConditionWaitTimedOut(
            $run,
            $task,
            $frame->sequence,
            $waitId,
            $timeoutTimer,
            self::intValue($timeoutFiredEvent?->payload['delay_seconds'] ?? null) ?? $frame->current->seconds,
            $frame->current->conditionKey,
            $frame->current->conditionDefinitionFingerprint,
            $this->stringValue($timeoutFiredEvent?->payload['timer_id'] ?? null)
        );
        try {
            $this->syncWorkflowCursor($frame->workflow, $frame->sequence + 1);
            $frame->current = $frame->execution->send(
                false,
                $timeoutFiredEvent?->recorded_at ?? $timeoutTimer?->fired_at
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$frame->sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function resumeSatisfiedCondition(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        string $waitId,
        ?WorkflowTimer $timeoutTimer
    ): ?WorkflowTaskStep {
        if ($timeoutTimer !== null) {
            $this->cancelConditionTimeout($run, $task, $timeoutTimer);
        }
        $satisfiedEvent = $this->recordConditionWaitSatisfied(
            $run,
            $task,
            $frame->sequence,
            $waitId,
            $timeoutTimer,
            $frame->current
        );
        try {
            $this->syncWorkflowCursor($frame->workflow, $frame->sequence + 1);
            $frame->current = $frame->execution->send(true, $satisfiedEvent->recorded_at);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$frame->sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function resumeImmediateConditionTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        string $waitId
    ): ?WorkflowTaskStep {
        $timeoutTimer = $this->fireImmediateConditionTimeout($run, $task, $frame->sequence, $waitId, $frame->current);
        $timedOutEvent = $this->recordConditionWaitTimedOut(
            $run,
            $task,
            $frame->sequence,
            $waitId,
            $timeoutTimer,
            $frame->current->seconds,
            $frame->current->conditionKey,
            $frame->current->conditionDefinitionFingerprint
        );
        try {
            $this->syncWorkflowCursor($frame->workflow, $frame->sequence + 1);
            $frame->current = $frame->execution->send(false, $timedOutEvent->recorded_at);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$frame->sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function waitForCondition(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        ?ConditionWaitInputOrder $inputOrder = null,
    ): WorkflowTask|WorkflowTaskStep|null {
        $waitId = $this->conditionWaitId($run, $frame->sequence) ?? (string) Str::ulid();
        $this->recordConditionWaitOpened(
            $run,
            $task,
            $frame->sequence,
            $waitId,
            $frame->current instanceof AwaitWithTimeoutCall ? $frame->current->seconds : null,
            $frame->current->conditionKey,
            $frame->current->conditionDefinitionFingerprint
        );
        /** @var WorkflowTimer|null $timeoutTimer */
        $timeoutTimer = $frame->current instanceof AwaitWithTimeoutCall ? $run->timers->firstWhere(
            'sequence',
            $frame->sequence
        ) : null;
        $timeoutScheduledEvent = $frame->current instanceof AwaitWithTimeoutCall ? $this->conditionTimeoutScheduledEvent(
            $run,
            $frame->sequence
        ) : null;
        $timeoutFiredEvent = $frame->current instanceof AwaitWithTimeoutCall ? $this->conditionTimeoutFiredEvent(
            $run,
            $frame->sequence
        ) : null;
        // Input ordered before the condition-timeout TimerFired decides the race;
        // the workflow task running after the deadline does not.
        // A fired timer row without TimerScheduled/TimerFired history has no
        // durable boundary to order input against and still times out.
        $conditionSatisfied = $inputOrder?->satisfied($frame->sequence) ?? false;
        if ($frame->current instanceof AwaitWithTimeoutCall && (($timeoutFiredEvent !== null && ! $conditionSatisfied) || $timeoutFiredEvent === null && $timeoutScheduledEvent === null && $timeoutTimer?->status === TimerStatus::Fired)) {
            return $this->resumeTimedOutCondition($run, $task, $frame, $waitId, $timeoutTimer, $timeoutFiredEvent);
        }
        if (! $conditionSatisfied) {
            try {
                $conditionSatisfied = ($frame->current->condition)() === true;
            } catch (Throwable $throwable) {
                $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
                return null;
            }
        }
        if ($conditionSatisfied) {
            return $this->resumeSatisfiedCondition($run, $task, $frame, $waitId, $timeoutTimer);
        }
        if ($frame->current instanceof AwaitWithTimeoutCall) {
            if ($frame->current->seconds === 0) {
                return $this->resumeImmediateConditionTimeout($run, $task, $frame, $waitId);
            }
            if ($timeoutTimer === null) {
                $this->syncWorkflowCursor($frame->workflow, $frame->sequence + 1);
                return $this->scheduleConditionTimeout($run, $task, $frame->sequence, $waitId, $frame->current);
            }
        }
        $this->syncWorkflowCursor($frame->workflow, $frame->sequence + 1);
        return $this->waitForNextResumeSource($run, $task, true);
    }

    private function executeSideEffect(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var SideEffectCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::SIDE_EFFECT)) {
            return null;
        }
        $sideEffectEvent = $this->sideEffectEvent($run, $sequence);
        try {
            if ($sideEffectEvent === null) {
                $sideEffectEvent = $this->recordSideEffect($run, $task, $sequence, $current);
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $current = $workflowExecution->send(
                $this->sideEffectResult($sideEffectEvent, $run),
                RedriveReplayClock::recordedAt($sideEffectEvent),
                advanceCancellationTime: false
            );
        } catch (PayloadProtectionException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeVersion(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        VersionDecisions $versionDecisions,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var VersionCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        $versionMarkerEvent = $versionDecisions->markerAt($sequence);
        try {
            $resolution = $versionDecisions->resolve($run, $current, $sequence);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        // Only assert VERSION_MARKER history shape on paths that will
        // occupy a history slot at this sequence (recorded / fresh).
        // The legacy-default path records nothing and does not advance
        // the workflow sequence — the next yield (activity, timer…)
        // legitimately shares this slot, so checking for
        // VERSION_MARKER-compatibility here would spuriously reject
        // legacy replays that have since produced ACTIVITY/TIMER
        // events at the same sequence.
        if ($resolution->advancesSequence && ! $this->ensureStepHistoryCompatible(
            $run,
            $task,
            $sequence,
            WorkflowStepHistory::VERSION_MARKER,
            [
                'change_id' => $current->changeId,
            ]
        )) {
            return null;
        }
        $version = $resolution->version;
        if (! $resolution->advancesSequence) {
            $versionMarkerEvent = null;
        }
        try {
            if ($resolution->shouldRecordMarker) {
                $versionMarkerEvent = $this->recordVersionMarker($run, $task, $sequence, $current, $version);
            }
            $this->syncWorkflowCursor($workflow, $sequence + ($resolution->advancesSequence ? 1 : 0));
            $current = $workflowExecution->send(
                $current->resolveValue($version),
                RedriveReplayClock::recordedAt($versionMarkerEvent),
                advanceCancellationTime: false
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        if ($resolution->advancesSequence) {
            ++$sequence;
        }
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeSearchAttributes(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var UpsertSearchAttributesCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible(
            $run,
            $task,
            $sequence,
            WorkflowStepHistory::SEARCH_ATTRIBUTES_UPSERT
        )) {
            return null;
        }
        $upsertEvent = $this->searchAttributesUpsertedEvent($run, $sequence);
        try {
            if ($upsertEvent === null) {
                $upsertEvent = $this->recordSearchAttributesUpserted($run, $task, $sequence, $current);
            } else {
                SearchAttributeReplayIdentity::assertCompatible($sequence, $upsertEvent->payload, $current);
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $current = $workflowExecution->send(
                null,
                RedriveReplayClock::recordedAt($upsertEvent),
                advanceCancellationTime: false,
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeMemo(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var UpsertMemoCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::MEMO_UPSERT)) {
            return null;
        }
        $memoEvent = $this->memoUpsertedEvent($run, $sequence);
        try {
            if ($memoEvent === null) {
                $memoEvent = $this->recordMemoUpserted($run, $task, $sequence, $current);
            } else {
                MemoReplayIdentity::assertCompatible(
                    $sequence,
                    $memoEvent->payload['entries'] ?? null,
                    $current->entries
                );
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $current = $workflowExecution->send(
                null,
                RedriveReplayClock::recordedAt($memoEvent),
                advanceCancellationTime: false,
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    /**
     * Durable signal-external (.github#223), as an outbox. This task records
     * `ExternalSignalRequested` and commits, locking only this run. Delivery
     * runs after the commit in its own transactions
     * ({@see ExternalSignalDelivery}), appends the outcome and wakes this run.
     * Workflow code waits for the outcome as it waits for an activity result;
     * replay reads the recorded outcome and never sends again. A failed
     * delivery is a value for workflow code, not a task failure.
     */
    private function executeExternalSignal(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var SignalExternalWorkflowCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::EXTERNAL_SIGNAL)) {
            return null;
        }
        try {
            $recorded = ExternalSignalHistory::lookup($run, $sequence, $current);
            if ($recorded['status'] === ExternalSignalHistory::RESOLVED) {
                $this->syncWorkflowCursor($workflow, $sequence + 1);
                $current = $workflowExecution->send(
                    $recorded['result'],
                    RedriveReplayClock::recordedAt(ExternalSignalHistory::resolutionEvent($run, $sequence)),
                    advanceCancellationTime: false,
                );
                ++$sequence;

                return WorkflowTaskStep::ContinueExecution;
            }

            if ($recorded['status'] === ExternalSignalHistory::NONE) {
                // As on the Server, cleanup after a cancellation request may
                // only schedule activities, timers and side effects.
                if (is_string($run->cancellation_request_command_id)) {
                    $this->syncWorkflowCursor($workflow, $sequence);
                    $current = $workflowExecution->throw(ExternalSignalRefusedException::duringCancellationCleanup());

                    return WorkflowTaskStep::ContinueExecution;
                }

                $this->recordExternalSignalRequest($run, $task, $sequence, $current);
            }
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }

        // Pending: deliver after this task commits, and keep a delayed turn
        // that re-attempts the delivery if this process never finishes it.
        ExternalSignalDelivery::afterCommit($run, $sequence);
        $this->syncWorkflowCursor($workflow, $sequence + 1);
        $this->waitForNextResumeSource($run, $task);
        $this->scheduleExternalSignalDeliveryRetry($run, $task, $sequence);

        return null;
    }

    private function recordExternalSignalRequest(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        SignalExternalWorkflowCall $call,
    ): void {
        $arguments = ExternalSignalHistory::argumentsEnvelope(
            $call,
            is_string($run->payload_codec) && $run->payload_codec !== '' ? $run->payload_codec : null,
        );
        $requested = WorkflowHistoryEvent::record(
            $run,
            HistoryEventType::ExternalSignalRequested,
            [
                'sequence' => $sequence,
                'target_workflow_instance_id' => $call->workflowId,
                'target_workflow_run_id' => $call->runId,
                'signal_name' => $call->signalName,
                'arguments' => $arguments,
                'payload_codec' => $arguments['codec'],
                'request_id' => ExternalSignalHistory::requestId($run->id, $sequence),
            ],
            $task,
        );
        $run->historyEvents->push($requested);
    }

    /**
     * The recovery path for a request whose delivery did not finish: one
     * delayed workflow task per pending request that replays to it and
     * delivers again (delivery is idempotent). The same row is reused for
     * every re-attempt, keeping its attempt and failure counts; its delay
     * doubles per failed attempt up to a minute. An outcome makes it due now.
     */
    private function scheduleExternalSignalDeliveryRetry(WorkflowRun $run, WorkflowTask $task, int $sequence): void
    {
        if (ExternalSignalDelivery::deliveryTask($run, $sequence) instanceof WorkflowTask) {
            return;
        }

        if (ExternalSignalDelivery::isDeliveryTask($task, $sequence)) {
            $attempts = (int) ($task->payload['external_signal_delivery_attempt'] ?? 0);
            $task->forceFill([
                'status' => TaskStatus::Ready,
                'available_at' => now()
                    ->addSeconds(ExternalSignalDelivery::retryDelaySeconds($attempts)),
                'leased_at' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
            $retry = $task;
        } else {
            $request = ExternalSignalHistory::pendingRequests($run)[$sequence] ?? null;
            if (! $request instanceof WorkflowHistoryEvent) {
                return;
            }

            $retry = ExternalSignalDelivery::createDeliveryTask(
                $run,
                $request,
                now()
                    ->addSeconds(ExternalSignalDelivery::retryDelaySeconds(0)),
            );
        }

        TaskDispatcher::dispatch($retry);
        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function executeTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var TimerCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::TIMER)) {
            return null;
        }
        $timerFired = $this->timerFiredEvent($run, $sequence);
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'timer',
            $timerFired,
            $workflowExecution
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            return $this->resumeCancellation($run, $task, $frame);
        }
        if ($timerFired !== null) {
            return $this->resumeTimer($run, $task, $frame, $timerFired);
        }
        if ($this->timerScheduledEvent($run, $sequence) !== null) {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        /** @var WorkflowTimer|null $timer */
        $timer = $run->timers->firstWhere('sequence', $sequence);
        if ($timer === null) {
            if ($current->seconds === 0) {
                $fired = $this->fireImmediateTimer($run, $task, $sequence, $current);
                return $this->resumeTimer($run, $task, $frame, $fired);
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->scheduleTimer($run, $task, $sequence, $current);
        }
        if ($timer->status === TimerStatus::Pending) {
            if (! $this->ensureTypedStepHistoryRecorded($run, $task, $sequence, WorkflowStepHistory::TIMER)) {
                return null;
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        if (! $this->ensureTypedStepHistoryRecorded($run, $task, $sequence, WorkflowStepHistory::TIMER)) {
            return null;
        }
        return $this->resumeTimer($run, $task, $frame, $timer);
    }

    private function resumeTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        WorkflowHistoryEvent|WorkflowTimer $timer,
    ): ?WorkflowTaskStep {
        if (WorkflowTaskTurns::tracking($run)) {
            if (! $timer instanceof WorkflowHistoryEvent) {
                throw new LogicException('A tracked workflow timer requires its recorded outcome.');
            }
            WorkflowTaskTurns::recordOutcomeApplication($run, $task, $timer);
        }

        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $current = $workflowExecution->send(
                true,
                $timer instanceof WorkflowHistoryEvent ? RedriveReplayClock::recordedAt($timer) : $timer->fired_at,
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeSignal(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var SignalCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::SIGNAL_WAIT, [
            'signal_name' => $current->name,
        ])) {
            return null;
        }
        $signalEvent = $this->appliedSignalEvent($run, $sequence, $current);
        // A recorded timeout resolves this wait just as a signal does. Later cancellation must not
        // replace that completed boundary while replay is rebuilding the original forward path.
        $completionEvent = $signalEvent ?? ($current->timeoutSeconds !== null
            ? $this->signalTimeoutFiredEvent($run, $sequence, $current->name) : null);
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'signal',
            $completionEvent,
            $workflowExecution
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            return $this->resumeCancellation($run, $task, $frame);
        }
        if ($signalEvent !== null) {
            return $this->resumeSignal($run, $task, $frame, $signalEvent);
        }
        /** @var WorkflowTimer|null $timeoutTimer */
        $timeoutTimer = $current->timeoutSeconds !== null ? $run->timers->firstWhere('sequence', $sequence) : null;
        $timeoutScheduledEvent = $current->timeoutSeconds !== null ? $this->signalTimeoutScheduledEvent(
            $run,
            $sequence,
            $current->name
        ) : null;
        $timeoutFiredEvent = $current->timeoutSeconds !== null ? $this->signalTimeoutFiredEvent(
            $run,
            $sequence,
            $current->name
        ) : null;
        $signalWaitId = $this->signalWaitId($run, $sequence, $current) ?? (string) Str::ulid();
        $signalCommand = $this->pendingSignalCommand($run, $current);
        $timeoutHasWon = $this->signalTimeoutHasWon(
            $run,
            $current->timeoutSeconds !== null,
            $timeoutTimer,
            $timeoutScheduledEvent,
            $timeoutFiredEvent,
            $signalCommand,
        );
        if ($timeoutHasWon) {
            $this->recordSignalWait($run, $task, $sequence, $current, $signalWaitId);
            return $this->resumeSignalTimeout($run, $task, $frame, $timeoutFiredEvent, $timeoutTimer);
        }
        if ($signalCommand !== null) {
            $signalWaitId = $this->signalWaitIdForCommand($run, $signalCommand, $current->name);
            $this->recordSignalWait($run, $task, $sequence, $current, $signalWaitId);
            if ($timeoutTimer !== null) {
                $this->cancelSignalTimeout($run, $task, $timeoutTimer);
            }
            $signalEvent = $this->applySignal($run, $task, $sequence, $current, $signalCommand, $signalWaitId);
            return $this->resumeSignal($run, $task, $frame, $signalEvent);
        }
        return $this->waitForSignal($run, $task, $frame, $signalWaitId, $timeoutTimer);
    }

    private function waitForSignal(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        string $signalWaitId,
        ?WorkflowTimer $timeoutTimer,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        /** @var SignalCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        $this->recordSignalWait($run, $task, $sequence, $current, $signalWaitId);
        if ($current->timeoutSeconds !== null) {
            if ($current->timeoutSeconds === 0) {
                $firedTimer = $this->fireImmediateSignalTimeout($run, $task, $sequence, $signalWaitId, $current);
                return $this->resumeSignalTimeout($run, $task, $frame, null, $firedTimer);
            }
            if ($timeoutTimer === null) {
                $this->syncWorkflowCursor($workflow, $sequence + 1);
                return $this->scheduleSignalTimeout($run, $task, $sequence, $signalWaitId, $current);
            }
        }
        $this->syncWorkflowCursor($workflow, $sequence + 1);
        return $this->waitForNextResumeSource($run, $task, true);
    }

    private function signalTimeoutHasWon(
        WorkflowRun $run,
        bool $hasTimeout,
        ?WorkflowTimer $timeoutTimer,
        ?WorkflowHistoryEvent $timeoutScheduledEvent,
        ?WorkflowHistoryEvent $timeoutFiredEvent,
        ?WorkflowCommand $signalCommand,
    ): bool {
        $timeoutHasWon = $hasTimeout && ($timeoutFiredEvent !== null || $timeoutScheduledEvent === null && $timeoutTimer?->status === TimerStatus::Fired);
        if ($timeoutHasWon && $signalCommand !== null && $timeoutFiredEvent !== null) {
            $signalReceivedEvent = $this->signalReceivedEventForCommand($run, $signalCommand);
            if ($signalReceivedEvent !== null && $signalReceivedEvent->sequence < $timeoutFiredEvent->sequence) {
                $timeoutHasWon = false;
            }
        }
        return $timeoutHasWon;
    }

    private function resumeSignal(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        WorkflowHistoryEvent $signalEvent,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $current = $workflowExecution->send(
                $this->signalValue($signalEvent, $run),
                RedriveReplayClock::recordedAt($signalEvent),
            );
        } catch (Throwable $throwable) {
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                throw $throwable;
            }
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function resumeSignalTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        ?WorkflowHistoryEvent $timeoutFiredEvent,
        ?WorkflowTimer $timeoutTimer,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            $current = $workflowExecution->send(null, $timeoutFiredEvent?->recorded_at ?? $timeoutTimer?->fired_at);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeServiceOperation(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var ServiceOperationCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::SERVICE_OPERATION, [
            'operation_name' => $current->operationName,
        ])) {
            return null;
        }
        $serviceEvent = $this->serviceOperationEvent($run, $sequence);
        if (! self::serviceOperationResumesOnAdmission($current)) {
            $cancellationDelivery = $this->deliverCancellationAtCall(
                $run,
                $task,
                $sequence,
                'service_operation',
                in_array($serviceEvent?->event_type, [
                    HistoryEventType::ServiceOperationScheduled,
                    HistoryEventType::ServiceCallStarted,
                ], true) ? null : $serviceEvent,
                $workflowExecution
            );
            if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
                return $this->waitForNextResumeSource($run, $task);
            }
            if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
                return $this->resumeCancellation($run, $task, $frame);
            }
        }
        if ($serviceEvent === null) {
            try {
                $serviceEvent = $this->recordServiceOperationEvent($run, $task, $sequence, $current);
            } catch (Throwable $throwable) {
                $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
                return null;
            }
        }
        if (in_array($serviceEvent->event_type, [
            HistoryEventType::ServiceOperationScheduled,
            HistoryEventType::ServiceCallStarted,
        ], true) && ! self::serviceOperationStartedEventIsVisible($serviceEvent, $current)) {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        return $this->resumeServiceOperation($run, $task, $frame, $serviceEvent);
    }

    private function resumeServiceOperation(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        WorkflowHistoryEvent $serviceEvent,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            if (in_array(
                $serviceEvent->event_type,
                [HistoryEventType::ServiceCallFailed, HistoryEventType::ServiceCallCancelled],
                true
            )) {
                $current = $workflowExecution->throw(
                    $this->serviceOperationException($serviceEvent),
                    $serviceEvent->recorded_at
                );
                $this->recordFailureHandled($run, $task, null, $sequence, $serviceEvent->payload);
            } else {
                $current = $workflowExecution->send(
                    $this->serviceOperationResult($serviceEvent, $run),
                    $serviceEvent->recorded_at
                );
            }
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeChildStart(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        /** @var StartChildWorkflowCall $call */
        $call = $frame->current;
        $sequence = $frame->sequence;
        $this->syncWorkflowCursorForCurrent($frame->workflow, $run, $call, $sequence);
        if (! $this->applyRecordedUpdates($run, $frame->workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::CHILD_WORKFLOW, [
            'child_workflow_type' => $call->child->workflow,
            'child_completion_mode' => 'started',
        ])) {
            return null;
        }
        try {
            $receipt = ChildStartHistory::receipt($run, $sequence);
            $admitted = ChildRunHistory::scheduledEventForSequence($run, $sequence);
            if ($admitted !== null) {
                ChildReservationStore::assertRecordedCommand(
                    $admitted->payload['child_reservation'] ?? null,
                    $call->child->reservation,
                );
            }
            $delivery = $this->deliverCancellationAtCall($run, $task, $sequence, 'child', $admitted, $frame->execution);
            if ($delivery === CancellationDeliveryState::Waiting) {
                return $this->waitForNextResumeSource($run, $task);
            }
            if ($delivery === CancellationDeliveryState::Delivered) {
                return $this->resumeCancellation($run, $task, $frame);
            }
            if ($receipt === null) {
                $childTask = $this->scheduleChildWorkflowOrFailRun(
                    $run,
                    $task,
                    $sequence,
                    $call->child,
                    parkRun: false,
                    startMilestone: true
                );
                if ($childTask === null) {
                    return null;
                }
                $run->load('historyEvents');
                $receipt = ChildStartHistory::receipt($run, $sequence);
                if ($receipt === null) {
                    throw new LogicException('Native child creation produced no confirmed admission.');
                }
                TaskDispatcher::dispatch($childTask);
            }
            $this->syncWorkflowCursor($frame->workflow, $sequence + 1);
            $frame->current = $frame->execution->send($receipt, RedriveReplayClock::recordedAt(
                ChildRunHistory::scheduledEventForSequence($run, $sequence)
            ));
            ++$frame->sequence;
            return WorkflowTaskStep::ContinueExecution;
        } catch (Throwable $error) {
            if ($error instanceof PayloadProtectionException && $error->isRetryable()) {
                throw $error;
            }
            $this->failRun($run, $task, $error, 'workflow_run', $run->id);
            return null;
        }
    }

    private function executeStartedChildAwait(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        /** @var AwaitStartedChildWorkflowCall $call */
        $call = $frame->current;
        $sequence = $frame->sequence;
        $child = $call->child;
        $this->syncWorkflowCursorForCurrent($frame->workflow, $run, $call, $sequence);
        if (! $this->applyRecordedUpdates($run, $frame->workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::CHILD_WORKFLOW_AWAIT)) {
            return null;
        }
        try {
            ChildStartHistory::assertReceipt($run, $child, $sequence);
            $awaited = ChildStartHistory::awaitedEvent($run, $child, $sequence);
            if (ChildStartHistory::cancellationDelivery($run, $child, $sequence) !== null) {
                return $this->resumeCancellation($run, $task, $frame);
            }
            $resolution = ChildRunHistory::resolutionEventForSequence($run, $child->startSequence);
            $target = ChildStartHistory::target($run, $child, $resolution, $sequence);
            if ($awaited === null) {
                WorkflowHistoryEvent::record(
                    $run,
                    HistoryEventType::ChildWorkflowAwaited,
                    ChildStartHistory::awaitPayload($child, $sequence),
                    $task
                );
                $run->load('historyEvents');
            }
            $delivery = $this->deliverCancellationAtCall(
                $run,
                $task,
                $sequence,
                'started_child_await',
                $resolution,
                $frame->execution,
                operationSequence: $child->startSequence
            );
            if ($delivery === CancellationDeliveryState::Waiting) {
                return $this->waitForNextResumeSource($run, $task);
            }
            if ($delivery === CancellationDeliveryState::Delivered) {
                return $this->resumeCancellation($run, $task, $frame);
            }
            if ($resolution === null && $target !== null) {
                $status = ChildRunHistory::resolvedStatus(null, $target);
                if ($status !== null && $status->isTerminal()) {
                    $resolution = $this->recordChildResolution($run, $task, $child->startSequence, $target);
                }
            }
            if ($resolution !== null) {
                return $this->resumeChildResolution($run, $task, $frame, $resolution, $target);
            }
            $this->syncWorkflowCursor($frame->workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        } catch (Throwable $error) {
            if ($error instanceof PayloadProtectionException && $error->isRetryable()) {
                throw $error;
            }
            $this->failRun($run, $task, $error, 'workflow_run', $run->id);
            return null;
        }
    }

    private function executeChild(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var ChildWorkflowCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::CHILD_WORKFLOW, [
            'child_workflow_type' => $current->workflow,
            'child_completion_mode' => 'result',
        ])) {
            return null;
        }
        $resolutionEvent = ChildRunHistory::resolutionEventForSequence($run, $sequence);
        $childRun = ChildRunHistory::childRunForSequence($run, $sequence);
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'child',
            $resolutionEvent,
            $workflowExecution
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            return $this->resumeCancellation($run, $task, $frame);
        }
        if ($resolutionEvent !== null) {
            return $this->resumeChildResolution($run, $task, $frame, $resolutionEvent, $childRun);
        }
        if ($childRun === null) {
            if (ChildRunHistory::scheduledEventForSequence(
                $run,
                $sequence
            ) !== null || ChildRunHistory::startedEventForSequence($run, $sequence) !== null) {
                $this->syncWorkflowCursor($workflow, $sequence + 1);
                return $this->waitForNextResumeSource($run, $task);
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->scheduleChildWorkflowOrFailRun($run, $task, $sequence, $current);
        }
        $childStatus = ChildRunHistory::resolvedStatus(null, $childRun);
        if (in_array($childStatus, [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting], true)) {
            if (! $this->ensureTypedStepHistoryRecorded($run, $task, $sequence, WorkflowStepHistory::CHILD_WORKFLOW)) {
                return null;
            }
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            return $this->waitForNextResumeSource($run, $task);
        }
        if (! $this->ensureTypedStepHistoryRecorded($run, $task, $sequence, WorkflowStepHistory::CHILD_WORKFLOW)) {
            return null;
        }
        $resolutionEvent = $this->recordChildResolution($run, $task, $sequence, $childRun);
        return $this->resumeChildResolution($run, $task, $frame, $resolutionEvent, $childRun);
    }

    private function resumeChildResolution(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        WorkflowHistoryEvent $resolutionEvent,
        ?WorkflowRun $childRun,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + 1);
            // A child call that redrive reused keeps the time it first closed.
            if ($resolutionEvent->event_type === HistoryEventType::ChildRunCompleted) {
                $current = $workflowExecution->send(
                    ChildRunHistory::outputForResolution($resolutionEvent, $childRun, $run),
                    RedriveReplayClock::recordedAt($resolutionEvent)
                );
            } else {
                $failureId = $resolutionEvent->payload['failure_id'] ?? null;
                $current = $workflowExecution->throw(
                    ChildRunHistory::exceptionForResolution($resolutionEvent, $childRun),
                    RedriveReplayClock::recordedAt($resolutionEvent)
                );
                $this->recordFailureHandled(
                    $run,
                    $task,
                    is_string($failureId) ? $failureId : null,
                    $sequence,
                    $this->childFailureHandledPayload($resolutionEvent)
                );
            }
        } catch (Throwable $throwable) {
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                throw $throwable;
            }
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        ++$sequence;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeAll(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
    ): WorkflowTask|WorkflowTaskStep|null {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var AllCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        $this->syncWorkflowCursorForCurrent($workflow, $run, $current, $sequence);
        $leafDescriptors = $current->leafDescriptors($sequence);
        if (RunPayloadProtection::version($run) !== null) {
            foreach ($leafDescriptors as $descriptor) {
                $member = $descriptor['call'];
                if (! $member instanceof ActivityCall
                    && ! ($member instanceof ChildWorkflowCall && $member->reservation === null)
                    && ! $member instanceof SignalCall
                    && ! $member instanceof TimerCall
                    && ! $member instanceof AwaitCall
                    && ! $member instanceof AwaitWithTimeoutCall) {
                    $this->failRun(
                        $run,
                        $task,
                        new PayloadProtectionException('payload_envelope_unsupported'),
                        'workflow_run',
                        $run->id,
                    );

                    return null;
                }
            }
        }
        $conditionInputOrder = $this->parallelConditionInputOrder($run, $sequence, $leafDescriptors);
        if (! $this->applyRecordedUpdates($run, $workflow, $sequence, $task, $conditionInputOrder)) {
            return $this->restartAfterPendingUpdateFailure($run, $task);
        }
        $groupSize = count($leafDescriptors);
        try {
            StructuralLimits::guardCommandBatchSize($groupSize);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        if ($groupSize === 0) {
            try {
                $this->syncWorkflowCursor($workflow, $sequence);
                $current = $workflowExecution->send($current->nestedResults([]));
            } catch (Throwable $throwable) {
                $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
                return null;
            }
            return WorkflowTaskStep::ContinueExecution;
        }
        foreach ($leafDescriptors as $descriptor) {
            $call = $descriptor['call'];
            $itemSequence = $sequence + $descriptor['offset'];
            if (! $this->ensureStepHistoryCompatible($run, $task, $itemSequence, match (true) {
                $call instanceof ActivityCall => WorkflowStepHistory::ACTIVITY,
                $call instanceof TimerCall => WorkflowStepHistory::TIMER,
                $call instanceof SignalCall => WorkflowStepHistory::SIGNAL_WAIT,
                $call instanceof AwaitCall, $call instanceof AwaitWithTimeoutCall => WorkflowStepHistory::CONDITION_WAIT,
                default => WorkflowStepHistory::CHILD_WORKFLOW,
            }, $this->parallelMemberIdentity($call))) {
                return null;
            }
        }
        if (! $this->ensureParallelGroupHistoryCompatible($run, $task, $sequence, $leafDescriptors)) {
            return null;
        }
        $groupResolution = $this->parallelResolutionEvent($run, $current, $sequence, $leafDescriptors);
        $cancellationDelivery = $this->deliverCancellationAtCall(
            $run,
            $task,
            $sequence,
            'parallel',
            $groupResolution,
            $workflowExecution,
            $current
        );
        if ($cancellationDelivery === CancellationDeliveryState::Waiting) {
            return $this->waitForNextResumeSource($run, $task);
        }
        if ($cancellationDelivery === CancellationDeliveryState::Delivered) {
            return $this->resumeCancellation($run, $task, $frame, $groupSize);
        }
        try {
            $dispatchDescriptors = $this->parallelReplayDescriptors(
                $run,
                $current,
                $sequence,
                $leafDescriptors,
                $groupResolution
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        // A structural limit any member would hit refuses the group before
        // its first member is written (#1232).
        try {
            $preparedInputs = $this->admitParallelGroup($run, $sequence, $dispatchDescriptors);
        } catch (Throwable $throwable) {
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                throw $throwable;
            }
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        $dispatchDescriptors = array_map(static function (array $descriptor) use ($sequence, $preparedInputs): array {
            $memberSequence = $sequence + $descriptor['offset'];
            $descriptor['prepared_activity_input'] = $preparedInputs['activities'][$memberSequence] ?? null;
            $descriptor['prepared_child_input'] = $preparedInputs['children'][$memberSequence] ?? null;

            return $descriptor;
        }, $dispatchDescriptors);
        $group = new WorkflowParallelDispatch($sequence, $current->failurePolicy !== null);
        $group->conditionInputOrder = $conditionInputOrder;
        $this->groupParentRows = [
            'run' => $run->id,
            'models' => [],
        ];
        try {
            $missing = $this->boundedChildSchedulingMembers($run, $current, $sequence, $dispatchDescriptors);
            if ($missing !== []) {
                $batch = array_slice($missing, 0, self::PARALLEL_CHILD_SCHEDULING_BATCH);
                $continuesScheduling = count($missing) > count($batch);
                foreach ($batch as $index => $descriptor) {
                    if (! $this->dispatchMissingParallelChild(
                        $run,
                        $task,
                        $descriptor,
                        $group,
                        $sequence + $descriptor['offset'],
                        ParallelChildGroup::payloadForPath($descriptor['group_path']),
                        continuesScheduling: $continuesScheduling && $index === array_key_last($batch),
                    )) {
                        return null;
                    }
                }

                // If an earlier child failed, replay it only after the last
                // batch commits, with every scheduled child visible to close policy.
                if (count($missing) === count($group->scheduledTasks)
                    && ! $this->hasUnconsumedParallelChildFailure($run, $sequence, $dispatchDescriptors)) {
                    return $this->finishParallelDispatch($run, $task, $frame, $leafDescriptors, $group);
                }
                $next = $this->requeueWorkflowStep($run, $task, WorkflowTask::PARALLEL_CHILD_SCHEDULING);
                foreach ($group->scheduledTasks as $scheduledTask) {
                    TaskDispatcher::dispatch($scheduledTask);
                }

                return $next;
            }

            foreach ($dispatchDescriptors as $descriptor) {
                if (! $this->dispatchParallelMember($run, $task, $descriptor, $group)) {
                    return null;
                }
            }
        } finally {
            $this->groupParentRows = null;
        }
        return $this->finishParallelDispatch($run, $task, $frame, $leafDescriptors, $group);
    }

    /**
     * Ordinary child-only all() groups revisit the same positions on each
     * task. The existing start history and link are the admission cursor.
     */
    private function boundedChildSchedulingMembers(
        WorkflowRun $run,
        AllCall $call,
        int $sequence,
        array $descriptors,
    ): array {
        if (count($descriptors) <= self::PARALLEL_CHILD_SCHEDULING_BATCH
            || ! ParallelChildGroup::supportsBatchedChildScheduling($call, $descriptors)) {
            return [];
        }

        $missing = [];
        foreach ($descriptors as $descriptor) {
            $itemSequence = $sequence + $descriptor['offset'];
            if (ChildRunHistory::startedEventForSequence($run, $itemSequence) === null
                && ChildRunHistory::scheduledEventForSequence($run, $itemSequence) === null
                && ChildRunHistory::latestLinkForSequence($run, $itemSequence) === null) {
                $missing[] = $descriptor;
            }
        }

        return $missing;
    }

    /**
     * @param list<array{offset: int}> $descriptors
     */
    private function hasUnconsumedParallelChildFailure(WorkflowRun $run, int $sequence, array $descriptors): bool
    {
        foreach ($descriptors as $descriptor) {
            $resolution = ChildRunHistory::resolutionEventForSequence($run, $sequence + $descriptor['offset']);
            if ($resolution !== null && $resolution->event_type !== HistoryEventType::ChildRunCompleted) {
                return true;
            }
        }

        $last = $sequence + count($descriptors) - 1;

        return $run->childLinks()
            ->where('link_type', 'child_workflow')
            ->whereBetween('sequence', [$sequence, $last])
            ->whereHas('childRun', static fn ($query) => $query->where(static fn ($outcome) => $outcome
                ->whereIn('status', [
                    RunStatus::Failed->value,
                    RunStatus::Cancelled->value,
                    RunStatus::Terminated->value,
                ])
                ->orWhereHas('historyEvents', static fn ($history) => $history->whereIn('event_type', [
                    HistoryEventType::WorkflowFailed->value,
                    HistoryEventType::WorkflowCancelled->value,
                    HistoryEventType::WorkflowTerminated->value,
                ]))))
            ->exists();
    }

    /**
     * Runs {@see ParallelGroupAdmission} over the members this task would
     * newly schedule, in dispatch order. A member with any recorded event or
     * row at its sequence is left to its own dispatch, so admission never
     * checks a member the dispatch would not schedule. A reserved child is
     * refused by its own dispatch, so admission stops there. Admission also
     * stops at a timer the pending-timer limit may refuse, so that refusal
     * escapes the task and rolls it back, as a sequential timer's does.
     *
     * @return array{activities: array<int, array{list<int>, string, string}>, children: array<int, array{string, string}>}
     */
    private function admitParallelGroup(WorkflowRun $run, int $sequence, array $descriptors): array
    {
        $recorded = [];
        $prepared = [
            'activities' => [],
            'children' => [],
        ];
        $protected = RunPayloadProtection::version($run) !== null;
        foreach ($run->historyEvents as $event) {
            $eventSequence = is_array($event->payload) ? ($event->payload['sequence'] ?? null) : null;
            if (is_int($eventSequence)) {
                $recorded[$eventSequence] = true;
            }
        }
        $rowSequences = static fn (Collection $rows): array => $rows->pluck('sequence')
            ->filter(static fn (mixed $value): bool => is_numeric($value))
            ->map(static fn (mixed $value): int => (int) $value)
            ->flip()
            ->all();
        $activityRows = $rowSequences($run->activityExecutions);
        $timerRows = $rowSequences($run->timers);

        $admission = new ParallelGroupAdmission($run);
        foreach ($descriptors as $descriptor) {
            $call = $descriptor['call'];
            $itemSequence = $sequence + $descriptor['offset'];
            $isNew = ! isset($recorded[$itemSequence]);
            if ($call instanceof ActivityCall) {
                if ($isNew && ! isset($activityRows[$itemSequence])) {
                    $input = $admission->admitActivity($call);
                    if ($protected) {
                        $prepared['activities'][$itemSequence] = $input;
                    }
                }
            } elseif ($call instanceof TimerCall) {
                if ($isNew && $call->seconds !== 0 && ! isset($timerRows[$itemSequence])) {
                    if ($admission->timerMayBeRefused()) {
                        return $prepared;
                    }
                    $admission->timerOpened();
                }
            } elseif ($call instanceof AwaitWithTimeoutCall || $call instanceof SignalCall) {
                $timeout = $call instanceof SignalCall ? $call->timeoutSeconds : $call->seconds;
                if ($isNew && $timeout !== null && $timeout > 0 && ! isset($timerRows[$itemSequence])) {
                    $admission->timerOpened();
                }
            } elseif ($call instanceof ChildWorkflowCall) {
                if ($call->reservation !== null) {
                    return $prepared;
                }
                if ($isNew && ChildRunHistory::childRunForSequence($run, $itemSequence) === null) {
                    $input = $admission->admitChild($call);
                    if ($protected) {
                        $prepared['children'][$itemSequence] = $input;
                    }
                }
            }
        }
        return $prepared;
    }

    /**
     * Track the group's unresolved condition members so the input applied at
     * the group's step decides them in durable order (#230).
     */
    private function parallelConditionInputOrder(
        WorkflowRun $run,
        int $sequence,
        array $leafDescriptors,
    ): ?ConditionWaitInputOrder {
        $inputOrder = new ConditionWaitInputOrder();
        foreach ($leafDescriptors as $descriptor) {
            $call = $descriptor['call'];
            if (! $call instanceof AwaitCall && ! $call instanceof AwaitWithTimeoutCall) {
                continue;
            }
            $itemSequence = $sequence + $descriptor['offset'];
            if ($this->conditionWaitResolutionEvent($run, $itemSequence) !== null) {
                continue;
            }
            $inputOrder->track(
                $itemSequence,
                $call->condition,
                $call instanceof AwaitWithTimeoutCall
                    ? $this->conditionTimeoutFiredEvent($run, $itemSequence)?->sequence
                    : null,
            );
        }

        return $inputOrder->isEmpty() ? null : $inputOrder;
    }

    private function parallelReplayDescriptors(
        WorkflowRun $run,
        AllCall $current,
        int $sequence,
        array $descriptors,
        ?WorkflowHistoryEvent $resolution,
    ): array {
        if (! $current instanceof SelectCall || ! $resolution instanceof WorkflowHistoryEvent) {
            return $descriptors;
        }
        $winner = ParallelChildGroup::validatedSelectionResolution($run, $current, $sequence, $resolution);
        // Rebuild the recorded winner without advancing an old losing wait. A new signal
        // belongs to its current occurrence, including after the old handle was cancelled.
        return array_filter($descriptors, static function (array $descriptor) use ($sequence, $winner): bool {
            $member = $sequence + $descriptor['offset'];
            return $member >= $winner['member_base_sequence']
                && $member < $winner['member_base_sequence'] + $winner['member_size'];
        });
    }

    private function parallelMemberIdentity(mixed $call): array
    {
        return match (true) {
            $call instanceof ActivityCall => [
                'activity_type' => $call->activity,
            ],
            $call instanceof ChildWorkflowCall => [
                'child_workflow_type' => $call->workflow,
                'child_completion_mode' => 'result',
            ],
            default => [],
        };
    }

    private function finishParallelDispatch(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        array $leafDescriptors,
        WorkflowParallelDispatch $group
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var AllCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        $groupSize = count($leafDescriptors);
        if ($group->scheduledTasks !== []) {
            $this->logApproachingLimit(StructuralLimits::warnApproachingCommandBatch($groupSize), $run);
        }
        if ($current instanceof SelectCall) {
            $groupId = ParallelChildGroup::payloadForPath(
                $leafDescriptors[0]['group_path']
            )['parallel_group_path'][0]['parallel_group_id'];
            $selection = ParallelChildGroup::selectionResolution($run, $groupId);
            if ($selection instanceof WorkflowHistoryEvent) {
                return $this->resumeParallelSelection($run, $task, $frame, $groupSize, $group, $selection);
            }
        } elseif ($group->failure !== null && $current->failurePolicy !== AllCall::SETTLE) {
            return $this->resumeParallelFailure($run, $task, $frame, $groupSize, $group);
        }
        if (! $group->pending) {
            try {
                $time = $group->successTime;
                if ($current->failurePolicy === AllCall::SETTLE) {
                    $settlement = ParallelChildGroup::settlementEvent($run, $sequence, $groupSize);
                    if (! $settlement instanceof WorkflowHistoryEvent) {
                        throw new HistoryEventShapeMismatchException(
                            $sequence,
                            'a committed parallel group settlement',
                            []
                        );
                    }

                    $time = $settlement->recorded_at;
                }
                $replayClockV1 = $current->mode === 'all' && $current->failurePolicy === null
                    && count($group->childCompletionTimes) === $groupSize
                    ? ReplayClockV1::latestGroupMember($group->childCompletionTimes)
                    : null;
                $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
                $current = $workflowExecution->send(
                    $current->resolvedResults($group->results, $group->failures),
                    $time,
                    replayClockV1: $replayClockV1,
                );
            } catch (Throwable $throwable) {
                $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
                return null;
            }
            $sequence += $groupSize;
            return WorkflowTaskStep::ContinueExecution;
        }
        $this->markRunWaiting($run, $task);
        foreach ($group->scheduledTasks as $scheduledTask) {
            TaskDispatcher::dispatch($scheduledTask);
        }
        $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
        return null;
    }

    private function resumeParallelSelection(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        int $groupSize,
        WorkflowParallelDispatch $group,
        WorkflowHistoryEvent $selection,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        /** @var SelectCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $winner = ParallelChildGroup::validatedSelectionResolution($run, $current, $sequence, $selection);
            $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
            $current = $workflowExecution->send(
                $current->resolved(
                    $sequence,
                    $winner,
                    $group->results,
                    $group->failures,
                    ParallelChildGroup::durableOperationIdentities($run)
                ),
                $selection->recorded_at,
                replayClockV1: ReplayClockV1::selectionDecisionTime($run->historyEvents, $winner),
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        $sequence += $groupSize;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function resumeParallelFailure(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        int $groupSize,
        WorkflowParallelDispatch $group,
    ): ?WorkflowTaskStep {
        $workflow = $frame->workflow;
        $workflowExecution = $frame->execution;
        $current = &$frame->current;
        $sequence = &$frame->sequence;
        try {
            $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
            $failureTime = isset($group->failure['recorded_at']) && is_int(
                $group->failure['recorded_at']
            ) && $group->failure['recorded_at'] !== PHP_INT_MAX ? \Carbon\Carbon::createFromTimestampMs(
                $group->failure['recorded_at']
            ) : null;
            $current = $workflowExecution->throw($group->failure['exception'], $failureTime);
            $this->recordFailureHandled(
                $run,
                $task,
                is_string($group->failure['failure_id'] ?? null) ? $group->failure['failure_id'] : null,
                $sequence + (int) $group->failure['index'],
                is_array($group->failure['failure_payload'] ?? null) ? $group->failure['failure_payload'] : []
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        $sequence += $groupSize;
        return WorkflowTaskStep::ContinueExecution;
    }

    private function dispatchParallelMember(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group,
    ): bool {
        return match (true) {
            $descriptor['call'] instanceof ActivityCall => $this->dispatchParallelActivity(
                $run,
                $task,
                $descriptor,
                $group
            ),
            $descriptor['call'] instanceof TimerCall => $this->dispatchParallelTimer($run, $task, $descriptor, $group),
            $descriptor['call'] instanceof AwaitCall || $descriptor['call'] instanceof AwaitWithTimeoutCall => $this->dispatchParallelCondition(
                $run,
                $task,
                $descriptor,
                $group
            ),
            $descriptor['call'] instanceof SignalCall => $this->dispatchParallelSignal(
                $run,
                $task,
                $descriptor,
                $group
            ),
            default => $this->dispatchParallelChild($run, $task, $descriptor, $group),
        };
    }

    private function dispatchParallelActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group
    ): bool {
        $call = $descriptor['call'];
        $offset = $descriptor['offset'];
        $itemSequence = $group->baseSequence + $offset;
        $parallelMetadata = ParallelChildGroup::payloadForPath($descriptor['group_path']);
        $activityCompletion = $this->activityCompletionEvent($run, $itemSequence);
        if ($activityCompletion !== null) {
            if ($activityCompletion->event_type === HistoryEventType::ActivityCompleted) {
                $group->results[$offset] = $this->activityResult($activityCompletion, $run);
                $group->successTime = $this->latestReplayTime(
                    $group->successTime,
                    $activityCompletion->recorded_at ?? $activityCompletion->created_at
                );
                return true;
            }
            if ($group->usesRecordedOutcomes && ClosingRunOpenWork::settledAtClose($activityCompletion)) {
                $group->pending = true;
                return true;
            }
            $group->failure = ParallelFailureSelector::selectRecorded(
                $group->failure,
                $offset,
                $this->activityException($activityCompletion, null, $run),
                $activityCompletion,
                $group->usesRecordedOutcomes,
                is_string(
                    $activityCompletion->payload['failure_id'] ?? null
                ) ? $activityCompletion->payload['failure_id'] : null,
                $activityCompletion->payload,
            );
            $group->failures[$offset] = $this->activityException($activityCompletion, null, $run);
            return true;
        }
        if ($this->activityOpenEvent($run, $itemSequence) !== null) {
            $group->pending = true;
            return true;
        }
        /** @var ActivityExecution|null $execution */
        $execution = $run->activityExecutions->firstWhere('sequence', $itemSequence);
        if (! $execution instanceof ActivityExecution) {
            $activityTask = $this->scheduleActivityOrFailRun(
                $run,
                $task,
                $itemSequence,
                $call,
                $parallelMetadata,
                false,
                $descriptor['prepared_activity_input'] ?? null,
            );
            if (! $activityTask instanceof WorkflowTask) {
                return false;
            }
            $group->scheduledTasks[] = $activityTask;
            $group->pending = true;
            return true;
        }
        if (in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
            if (! $this->ensureTypedStepHistoryRecorded($run, $task, $itemSequence, WorkflowStepHistory::ACTIVITY)) {
                return false;
            }
            $group->pending = true;
            return true;
        }
        if (! $this->ensureTypedStepHistoryRecorded($run, $task, $itemSequence, WorkflowStepHistory::ACTIVITY)) {
            return false;
        }
        if ($execution->status === ActivityStatus::Completed) {
            $execution->setRelation('run', $run);
            $group->results[$offset] = $execution->activityResult();
            $group->successTime = $this->latestReplayTime(
                $group->successTime,
                $execution->closed_at ?? $execution->updated_at ?? $execution->created_at
            );
            return true;
        }
        if ($group->usesRecordedOutcomes) {
            $group->pending = true;
            return true;
        }
        /** @var WorkflowFailure|null $activityFailure */
        $activityFailure = $run->failures->firstWhere('source_id', $execution->id);
        $group->failure = ParallelFailureSelector::select(
            $group->failure,
            $offset,
            $this->activityException(null, $execution, $run),
            $execution->closed_at?->getTimestampMs() ?? PHP_INT_MAX,
            $activityFailure?->id,
            [
                'source_kind' => 'activity_execution',
                'source_id' => $execution->id,
                'exception_class' => $activityFailure?->exception_class,
                'message' => $activityFailure?->message,

            ]
        );
        $group->failures[$offset] = $this->activityException(null, $execution, $run);
        return true;
    }

    private function dispatchParallelTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group
    ): bool {
        $call = $descriptor['call'];
        $offset = $descriptor['offset'];
        $itemSequence = $group->baseSequence + $offset;
        $parallelMetadata = ParallelChildGroup::payloadForPath($descriptor['group_path']);
        $timerFired = $this->timerFiredEvent($run, $itemSequence);
        if ($timerFired !== null) {
            $group->results[$offset] = true;
            $group->successTime = $this->latestReplayTime(
                $group->successTime,
                $timerFired->recorded_at ?? $timerFired->created_at
            );
            return true;
        }
        if ($this->timerScheduledEvent($run, $itemSequence) !== null) {
            $group->pending = true;
            return true;
        }
        /** @var WorkflowTimer|null $timer */
        $timer = $run->timers->firstWhere('sequence', $itemSequence);
        if ($timer instanceof WorkflowTimer) {
            if ($timer->status === TimerStatus::Fired) {
                $group->results[$offset] = true;
                $group->successTime = $this->latestReplayTime(
                    $group->successTime,
                    $timer->fired_at ?? $timer->updated_at ?? $timer->created_at
                );
            } else {
                $group->pending = true;
            }
            return true;
        }
        if ($call->seconds === 0) {
            $fired = $this->fireImmediateTimer($run, $task, $itemSequence, $call, $parallelMetadata);
            $group->results[$offset] = true;
            $group->successTime = $this->latestReplayTime($group->successTime, $fired->recorded_at);
            ParallelChildGroup::shouldWakeParentOnTimerClosure($run, $descriptor['group_path'], TimerStatus::Fired);
            return true;
        }
        $timerTask = $this->scheduleTimer($run, $task, $itemSequence, $call, $parallelMetadata, false);
        $group->scheduledTasks[] = $timerTask;
        $group->pending = true;
        return true;
    }

    private function dispatchParallelCondition(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group
    ): bool {
        $call = $descriptor['call'];
        $offset = $descriptor['offset'];
        $itemSequence = $group->baseSequence + $offset;
        $parallelMetadata = ParallelChildGroup::payloadForPath($descriptor['group_path']);
        try {
            ConditionWaits::assertReplayCompatible($run, $itemSequence, $call);
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return false;
        }
        $resolutionEvent = $this->conditionWaitResolutionEvent($run, $itemSequence);
        if ($resolutionEvent !== null) {
            $group->results[$offset] = $resolutionEvent->event_type === HistoryEventType::ConditionWaitSatisfied;
            $group->successTime = $this->latestReplayTime($group->successTime, $resolutionEvent->recorded_at);
            ParallelChildGroup::claimSelectionWinner($run, $descriptor['group_path'], 'condition', $resolutionEvent);
            return true;
        }
        $waitId = $this->conditionWaitId($run, $itemSequence) ?? (string) Str::ulid();
        $this->recordConditionWaitOpened(
            $run,
            $task,
            $itemSequence,
            $waitId,
            $call instanceof AwaitWithTimeoutCall ? $call->seconds : null,
            $call->conditionKey,
            $call->conditionDefinitionFingerprint,
            $parallelMetadata
        );
        /** @var WorkflowTimer|null $timeoutTimer */
        $timeoutTimer = $call instanceof AwaitWithTimeoutCall ? $run->timers->firstWhere(
            'sequence',
            $itemSequence
        ) : null;
        $timeoutFired = $call instanceof AwaitWithTimeoutCall ? $this->conditionTimeoutFiredEvent(
            $run,
            $itemSequence
        ) : null;
        // Once the member's TimerFired is recorded, only input ordered before it
        // can satisfy the member; later state is not evaluated (#230).
        $conditionSatisfied = $group->conditionInputOrder?->satisfied($itemSequence) ?? false;
        if (! $conditionSatisfied && $timeoutFired === null) {
            $conditionSatisfied = ($call->condition)() === true;
        }
        if ($conditionSatisfied) {
            if ($timeoutTimer instanceof WorkflowTimer) {
                $this->cancelConditionTimeout($run, $task, $timeoutTimer);
            }
            $resolutionEvent = $this->recordConditionWaitSatisfied(
                $run,
                $task,
                $itemSequence,
                $waitId,
                $timeoutTimer,
                $call,
                $parallelMetadata
            );
            $group->results[$offset] = true;
            $group->successTime = $this->latestReplayTime($group->successTime, $resolutionEvent->recorded_at);
            ParallelChildGroup::claimSelectionWinner($run, $descriptor['group_path'], 'condition', $resolutionEvent);
            return true;
        }
        if ($call instanceof AwaitWithTimeoutCall && ($timeoutFired !== null || $timeoutTimer?->status === TimerStatus::Fired)) {
            $resolutionEvent = $this->recordConditionWaitTimedOut(
                $run,
                $task,
                $itemSequence,
                $waitId,
                $timeoutTimer,
                $call->seconds,
                $call->conditionKey,
                $call->conditionDefinitionFingerprint,
                $this->stringValue($timeoutFired?->payload['timer_id'] ?? null),
                $parallelMetadata
            );
            $group->results[$offset] = false;
            $group->successTime = $this->latestReplayTime($group->successTime, $resolutionEvent->recorded_at);
            ParallelChildGroup::claimSelectionWinner($run, $descriptor['group_path'], 'condition', $resolutionEvent);
            return true;
        }
        if ($call instanceof AwaitWithTimeoutCall && $timeoutTimer === null) {
            if ($call->seconds === 0) {
                $timeoutTimer = $this->fireImmediateConditionTimeout(
                    $run,
                    $task,
                    $itemSequence,
                    $waitId,
                    $call,
                    $parallelMetadata
                );
                $resolutionEvent = $this->recordConditionWaitTimedOut(
                    $run,
                    $task,
                    $itemSequence,
                    $waitId,
                    $timeoutTimer,
                    $call->seconds,
                    $call->conditionKey,
                    $call->conditionDefinitionFingerprint,
                    $timeoutTimer->id,
                    $parallelMetadata
                );
                $group->results[$offset] = false;
                $group->successTime = $this->latestReplayTime($group->successTime, $resolutionEvent->recorded_at);
                ParallelChildGroup::claimSelectionWinner(
                    $run,
                    $descriptor['group_path'],
                    'condition',
                    $resolutionEvent
                );
                return true;
            }
            $group->scheduledTasks[] = $this->scheduleConditionTimeout(
                $run,
                $task,
                $itemSequence,
                $waitId,
                $call,
                false,
                ($descriptor['group_path'][0]['parallel_group_policy'] ?? null) === AllCall::CANCEL_REMAINING
                    ? $parallelMetadata : [],
            );
        }
        $group->pending = true;
        return true;
    }

    private function dispatchParallelSignal(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group
    ): bool {
        $call = $descriptor['call'];
        $offset = $descriptor['offset'];
        $itemSequence = $group->baseSequence + $offset;
        $parallelMetadata = ParallelChildGroup::payloadForPath($descriptor['group_path']);
        $signalEvent = $this->appliedSignalEvent($run, $itemSequence, $call);
        if ($signalEvent !== null) {
            $group->results[$offset] = $this->signalValue($signalEvent, $run);
            $group->successTime = $this->latestReplayTime($group->successTime, $signalEvent->recorded_at);
            ParallelChildGroup::claimSelectionWinner($run, $descriptor['group_path'], 'signal', $signalEvent);
            return true;
        }
        /** @var WorkflowTimer|null $timeoutTimer */
        $timeoutTimer = $call->timeoutSeconds !== null ? $run->timers->firstWhere('sequence', $itemSequence) : null;
        $timeoutScheduled = $call->timeoutSeconds !== null ? $this->signalTimeoutScheduledEvent(
            $run,
            $itemSequence,
            $call->name
        ) : null;
        $timeoutFired = $call->timeoutSeconds !== null ? $this->signalTimeoutFiredEvent(
            $run,
            $itemSequence,
            $call->name
        ) : null;
        $signalWaitId = $this->signalWaitId($run, $itemSequence, $call) ?? (string) Str::ulid();
        $signalCommand = $this->pendingSignalCommand($run, $call);
        $timeoutHasWon = $this->signalTimeoutHasWon(
            $run,
            $call->timeoutSeconds !== null,
            $timeoutTimer,
            $timeoutScheduled,
            $timeoutFired,
            $signalCommand,
        );
        if ($timeoutHasWon) {
            $this->recordSignalWait($run, $task, $itemSequence, $call, $signalWaitId, $parallelMetadata);
            $resolutionEvent = $timeoutFired ?? $this->signalTimeoutFiredEvent($run, $itemSequence, $call->name);
            if ($resolutionEvent instanceof WorkflowHistoryEvent) {
                $group->results[$offset] = null;
                $group->successTime = $this->latestReplayTime($group->successTime, $resolutionEvent->recorded_at);
                ParallelChildGroup::claimSelectionWinner($run, $descriptor['group_path'], 'signal', $resolutionEvent);
                return true;
            }
        }
        if ($signalCommand !== null) {
            $signalWaitId = $this->signalWaitIdForCommand($run, $signalCommand, $call->name);
            $this->recordSignalWait($run, $task, $itemSequence, $call, $signalWaitId, $parallelMetadata);
            if ($timeoutTimer instanceof WorkflowTimer) {
                $this->cancelSignalTimeout($run, $task, $timeoutTimer);
            }
            $signalEvent = $this->applySignal(
                $run,
                $task,
                $itemSequence,
                $call,
                $signalCommand,
                $signalWaitId,
                $parallelMetadata
            );
            $group->results[$offset] = $this->signalValue($signalEvent, $run);
            $group->successTime = $this->latestReplayTime($group->successTime, $signalEvent->recorded_at);
            ParallelChildGroup::claimSelectionWinner($run, $descriptor['group_path'], 'signal', $signalEvent);
            return true;
        }
        return $this->dispatchParallelSignalTimeout(
            $run,
            $task,
            $descriptor,
            $group,
            $signalWaitId,
            $timeoutTimer,
            $parallelMetadata
        );
    }

    private function dispatchParallelSignalTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group,
        string $signalWaitId,
        ?WorkflowTimer $timeoutTimer,
        array $parallelMetadata,
    ): bool {
        $call = $descriptor['call'];
        $offset = $descriptor['offset'];
        $itemSequence = $group->baseSequence + $offset;
        $this->recordSignalWait($run, $task, $itemSequence, $call, $signalWaitId, $parallelMetadata);
        if ($call->timeoutSeconds !== null && $timeoutTimer === null) {
            if ($call->timeoutSeconds === 0) {
                $this->fireImmediateSignalTimeout($run, $task, $itemSequence, $signalWaitId, $call, $parallelMetadata);
                $run->unsetRelation('historyEvents');
                $run->load('historyEvents');
                $resolutionEvent = $this->signalTimeoutFiredEvent($run, $itemSequence, $call->name);
                if ($resolutionEvent instanceof WorkflowHistoryEvent) {
                    $group->results[$offset] = null;
                    $group->successTime = $this->latestReplayTime($group->successTime, $resolutionEvent->recorded_at);
                    ParallelChildGroup::claimSelectionWinner(
                        $run,
                        $descriptor['group_path'],
                        'signal',
                        $resolutionEvent
                    );
                    return true;
                }
            } else {
                $group->scheduledTasks[] = $this->scheduleSignalTimeout(
                    $run,
                    $task,
                    $itemSequence,
                    $signalWaitId,
                    $call,
                    false,
                    ($descriptor['group_path'][0]['parallel_group_policy'] ?? null) === AllCall::CANCEL_REMAINING
                        ? $parallelMetadata : [],
                );
            }
        }
        $group->pending = true;
        return true;
    }

    private function dispatchParallelChild(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group
    ): bool {
        $offset = $descriptor['offset'];
        $itemSequence = $group->baseSequence + $offset;
        $parallelMetadata = ParallelChildGroup::payloadForPath($descriptor['group_path']);
        $resolutionEvent = ChildRunHistory::resolutionEventForSequence($run, $itemSequence);
        $childRun = ChildRunHistory::childRunForSequence($run, $itemSequence);
        if ($resolutionEvent === null && $childRun instanceof WorkflowRun) {
            $childStatus = ChildRunHistory::resolvedStatus(null, $childRun);
            if ($childStatus instanceof RunStatus && ! in_array(
                $childStatus,
                [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
                true
            )) {
                if (! $this->ensureTypedStepHistoryRecorded(
                    $run,
                    $task,
                    $itemSequence,
                    WorkflowStepHistory::CHILD_WORKFLOW
                )) {
                    return false;
                }
                $resolutionEvent = $this->recordChildResolution($run, $task, $itemSequence, $childRun);
            }
        }
        if ($resolutionEvent !== null) {
            return $this->resolveParallelChildFromEvent($run, $childRun, $resolutionEvent, $offset, $group);
        }
        if (! $childRun instanceof WorkflowRun) {
            return $this->dispatchMissingParallelChild(
                $run,
                $task,
                $descriptor,
                $group,
                $itemSequence,
                $parallelMetadata
            );
        }
        $childStatus = ChildRunHistory::resolvedStatus(null, $childRun);
        if (! $childStatus instanceof RunStatus || in_array(
            $childStatus,
            [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
            true
        )) {
            if (! $this->ensureTypedStepHistoryRecorded(
                $run,
                $task,
                $itemSequence,
                WorkflowStepHistory::CHILD_WORKFLOW
            )) {
                return false;
            }
            $group->pending = true;
            return true;
        }
        if (! $this->ensureTypedStepHistoryRecorded($run, $task, $itemSequence, WorkflowStepHistory::CHILD_WORKFLOW)) {
            return false;
        }
        return $this->resolveParallelChildRun($run, $childRun, $childStatus, $offset, $group);
    }

    private function resolveParallelChildRun(
        WorkflowRun $run,
        WorkflowRun $childRun,
        RunStatus $childStatus,
        int $offset,
        WorkflowParallelDispatch $group,
    ): bool {
        if ($childStatus === RunStatus::Completed) {
            $group->results[$offset] = ChildRunHistory::outputForChildRun($childRun, $run);
            $group->successTime = $this->latestReplayTime(
                $group->successTime,
                $childRun->closed_at ?? $childRun->updated_at ?? $childRun->created_at
            );
            return true;
        }
        if ($group->usesRecordedOutcomes) {
            $group->pending = true;
            return true;
        }
        $group->failure = ParallelFailureSelector::select(
            $group->failure,
            $offset,
            ChildRunHistory::exceptionForChildRun($childRun),
            $childRun->closed_at?->getTimestampMs() ?? PHP_INT_MAX
        );
        $group->failures[$offset] = ChildRunHistory::exceptionForChildRun($childRun);
        return true;
    }

    private function resolveParallelChildFromEvent(
        WorkflowRun $run,
        ?WorkflowRun $childRun,
        WorkflowHistoryEvent $resolutionEvent,
        int $offset,
        WorkflowParallelDispatch $group,
    ): bool {
        if ($resolutionEvent->event_type === HistoryEventType::ChildRunCompleted) {
            $group->results[$offset] = ChildRunHistory::outputForResolution($resolutionEvent, $childRun, $run);
            $recordedAt = $resolutionEvent->recorded_at;
            $reusedAt = $resolutionEvent->payload['reused_recorded_at'] ?? null;
            $group->childCompletionTimes[$offset] = $reusedAt === null
                ? $recordedAt
                : ReplayClockV1::recordedTime($reusedAt);
            $group->successTime = $this->latestReplayTime(
                $group->successTime,
                $recordedAt ?? $resolutionEvent->created_at
            );
            return true;
        }
        if ($group->usesRecordedOutcomes && ClosingRunOpenWork::settledAtClose($resolutionEvent)) {
            $group->pending = true;
            return true;
        }
        $group->failure = ParallelFailureSelector::selectRecorded(
            $group->failure,
            $offset,
            ChildRunHistory::exceptionForResolution($resolutionEvent, $childRun),
            $resolutionEvent,
            $group->usesRecordedOutcomes,
            is_string($resolutionEvent->payload['failure_id'] ?? null) ? $resolutionEvent->payload['failure_id'] : null,
            $this->childFailureHandledPayload($resolutionEvent),
        );
        $group->failures[$offset] = ChildRunHistory::exceptionForResolution($resolutionEvent, $childRun);
        return true;
    }

    private function dispatchMissingParallelChild(
        WorkflowRun $run,
        WorkflowTask $task,
        array $descriptor,
        WorkflowParallelDispatch $group,
        int $itemSequence,
        array $parallelMetadata,
        bool $continuesScheduling = false,
    ): bool {
        if (ChildRunHistory::scheduledEventForSequence(
            $run,
            $itemSequence
        ) !== null || ChildRunHistory::startedEventForSequence($run, $itemSequence) !== null) {
            $group->pending = true;
            return true;
        }
        $childTask = $this->scheduleChildWorkflowOrFailRun(
            $run,
            $task,
            $itemSequence,
            $descriptor['call'],
            $parallelMetadata,
            parkRun: false,
            continuesScheduling: $continuesScheduling,
            preparedArguments: $descriptor['prepared_child_input'] ?? null,
        );
        if (! $childTask instanceof WorkflowTask) {
            return false;
        }
        $group->scheduledTasks[] = $childTask;
        $group->pending = true;
        return true;
    }

    private function resumeCancellation(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        int $size = 1,
    ): ?WorkflowTaskStep {
        try {
            $this->syncWorkflowCursor($frame->workflow, $frame->sequence + $size);
            $frame->current = $frame->execution->throw(
                WorkflowCancellationRequestedException::forContext(CooperativeCancellationDelivery::context($run)),
                $run->cancellation_delivered_at,
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);
            return null;
        }
        $frame->sequence += $size;

        return WorkflowTaskStep::ContinueExecution;
    }

    private function executeContinueAsNew(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowContinuation $frame,
        string $workflowClass,
    ): WorkflowTask|WorkflowTaskStep|null {
        /** @var ContinueAsNewCall $current */
        $current = &$frame->current;
        $sequence = &$frame->sequence;

        if (! $this->ensureStepHistoryCompatible($run, $task, $sequence, WorkflowStepHistory::CONTINUE_AS_NEW)) {
            return null;
        }
        try {
            $recorded = ContinueAsNewBuildTransition::recorded($run, $sequence);
            if ($recorded !== null) {
                ContinueAsNewBuildTransition::assertReplay($recorded, $current, $sequence);
                return null;
            }
            return $this->continueAsNew($run, $task, $sequence, $current, $workflowClass);
        } catch (HistoryEventShapeMismatchException $mismatch) {
            $this->failRun($run, $task, $mismatch, 'workflow_run', $run->id);
            return null;
        } catch (StructuralLimitExceededException $limitExceeded) {
            $this->failRun($run, $task, $limitExceeded, 'workflow_run', $run->id);
            return null;
        }
    }

    private function scheduleActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        ActivityCall $activityCall,
        ?array $parallelMetadata = null,
        bool $parkRun = true,
        ?array $preparedArguments = null,
    ): WorkflowTask {
        StructuralLimits::guardPendingActivities($run);
        $this->logApproachingLimit(StructuralLimits::warnApproachingPendingActivities($run), $run);

        EntryMethod::describeActivity($activityCall->activity);

        $options = $activityCall->options;
        ActivityOptions::assertMaxAttempts($options?->maxAttempts);

        $scheduleDeadlineAt = $options?->scheduleToStartTimeout !== null
            ? now()
                ->addSeconds($options->scheduleToStartTimeout)
            : null;

        $scheduleToCloseDeadlineAt = $options?->scheduleToCloseTimeout !== null
            ? now()
                ->addSeconds($options->scheduleToCloseTimeout)
            : null;

        [$referencePositions, $argumentsCodec, $serializedArguments] = $preparedArguments ?? ParallelGroupAdmission::activityArguments(
            $run,
            $activityCall
        );
        $this->logApproachingLimit(
            StructuralLimits::warnApproachingPayloadSize($serializedArguments),
            $run,
            [
                'payload_site' => 'activity_input',
                'activity_class' => $activityCall->activity,
            ],
        );
        $storedArguments = ExternalPayloads::externalizeForNamespace(
            $serializedArguments,
            $argumentsCodec,
            is_string($run->namespace) ? $run->namespace : null,
        );
        StructuralLimits::guardPayloadSize($storedArguments);

        /** @var ActivityExecution $execution */
        $execution = ActivityExecution::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'activity_class' => $activityCall->activity,
            'activity_type' => TypeRegistry::for($activityCall->activity),
            'status' => ActivityStatus::Pending->value,
            'attempt_count' => 0,
            'payload_codec' => $argumentsCodec,
            'arguments' => $storedArguments,
            'connection' => RoutingResolver::activityConnection($activityCall->activity, $run, $options),
            'queue' => RoutingResolver::activityQueue($activityCall->activity, $run, $options),
            'parallel_group_path' => self::parallelGroupPath($parallelMetadata),
            'activity_options' => $referencePositions === [] ? $options?->toSnapshot() : array_merge(
                $options?->toSnapshot() ?? [],
                [
                    EntityReferenceArguments::POSITIONS => $referencePositions,
                ],
            ),
            'schedule_deadline_at' => $scheduleDeadlineAt,
            'schedule_to_close_deadline_at' => $scheduleToCloseDeadlineAt,
        ]);
        $activityClass = TypeRegistry::resolveActivityClass($execution->activity_class, $execution->activity_type);
        $activity = RuntimeObjectFactory::activity($activityClass, $execution, $run, $task->id);

        $execution->forceFill([
            'retry_policy' => ActivityRetryPolicy::snapshot($activity, $options),
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, array_merge([
            'activity_execution_id' => $execution->id,
            'activity_class' => $execution->activity_class,
            'activity_type' => $execution->activity_type,
            'sequence' => $sequence,
            'activity' => ActivitySnapshot::fromExecution($execution),
        ], $parallelMetadata ?? []), $task);

        /** @var WorkflowTask $activityTask */
        $activityTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now(),
            'payload' => [
                'activity_execution_id' => $execution->id,
            ],
            'connection' => $execution->connection,
            'queue' => $execution->queue,
            'compatibility' => $run->compatibility,
            ...TaskSchedulingFields::forActivity($run, $execution),
        ]);

        if ($parkRun) {
            $this->markRunWaiting($run, $task);
        }

        return $activityTask;
    }

    private function scheduleActivityOrFailRun(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        ActivityCall $activityCall,
        ?array $parallelMetadata = null,
        bool $parkRun = true,
        ?array $preparedArguments = null,
    ): ?WorkflowTask {
        try {
            return $this->scheduleActivity(
                $run,
                $task,
                $sequence,
                $activityCall,
                $parallelMetadata,
                $parkRun,
                $preparedArguments,
            );
        } catch (Throwable $throwable) {
            if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                throw $throwable;
            }
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);

            return null;
        }
    }

    private function scheduleConditionTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        AwaitWithTimeoutCall $awaitWithTimeout,
        bool $parkRun = true,
        array $parallelMetadata = [],
    ): WorkflowTask {
        $fireAt = now()
            ->addSeconds($awaitWithTimeout->seconds);

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Pending->value,
            'delay_seconds' => $awaitWithTimeout->seconds,
            'fire_at' => $fireAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
            'timer_kind' => 'condition_timeout',
            'condition_wait_id' => $waitId,
            'condition_key' => $awaitWithTimeout->conditionKey,
            'condition_definition_fingerprint' => $awaitWithTimeout->conditionDefinitionFingerprint,
            ...$parallelMetadata,
        ], $task);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Timer->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $fireAt,
            'payload' => array_filter([
                'timer_id' => $timer->id,
                'condition_wait_id' => $waitId,
                'condition_key' => $awaitWithTimeout->conditionKey,
                'condition_definition_fingerprint' => $awaitWithTimeout->conditionDefinitionFingerprint,
                ...$parallelMetadata,
            ], static fn (mixed $value): bool => $value !== null),
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        if ($parkRun) {
            $this->markRunWaiting($run, $task, true);
        }

        return $timerTask;
    }

    private function scheduleSignalTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        SignalCall $signalCall,
        bool $parkRun = true,
        array $parallelMetadata = [],
    ): WorkflowTask {
        $timeoutSeconds = $signalCall->timeoutSeconds ?? 0;
        $fireAt = now()
            ->addSeconds($timeoutSeconds);

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Pending->value,
            'delay_seconds' => $timeoutSeconds,
            'fire_at' => $fireAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
            'timer_kind' => 'signal_timeout',
            'signal_wait_id' => $waitId,
            'signal_name' => $signalCall->name,
            ...$parallelMetadata,
        ], $task);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Timer->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $fireAt,
            'payload' => [
                'timer_id' => $timer->id,
                'signal_wait_id' => $waitId,
                'signal_name' => $signalCall->name,
                ...$parallelMetadata,
            ],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        if ($parkRun) {
            $this->markRunWaiting($run, $task, true);
        }

        return $timerTask;
    }

    private function scheduleChildWorkflow(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        ChildWorkflowCall $childWorkflowCall,
        ?array $parallelMetadata = null,
        bool $parkRun = true,
        bool $startMilestone = false,
        bool $continuesScheduling = false,
        ?array $preparedArguments = null,
    ): WorkflowTask {
        $protectionVersion = RunPayloadProtection::version($run);
        if ($protectionVersion !== null && $childWorkflowCall->reservation !== null) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }
        $reservedChild = $childWorkflowCall->reservation === null ? null
            : ChildReservationStore::lockForAdmission($run, $childWorkflowCall);
        StructuralLimits::guardPendingChildren($run);
        $this->logApproachingLimit(StructuralLimits::warnApproachingPendingChildren($run), $run);

        $metadata = WorkflowMetadata::fromStartArguments($childWorkflowCall->arguments);
        $workflowType = TypeRegistry::for($childWorkflowCall->workflow);
        $commandContract = RunCommandContract::snapshot($childWorkflowCall->workflow);
        $now = now();

        // Inherit the parent's run codec for the child so the encoded
        // arguments match the codec stamped on the child run. Falling back
        // to the package default when the parent has none keeps pre-pinned
        // parents working. PHP-only objects must be adapted before they
        // reach this public v2 boundary; child payloads never fall back to a
        // legacy serializer.
        [$childCodec, $serializedChildArguments] = $preparedArguments ?? ParallelGroupAdmission::childArguments(
            $run,
            $metadata
        );
        $this->logApproachingLimit(
            StructuralLimits::warnApproachingPayloadSize($serializedChildArguments),
            $run,
            [
                'payload_site' => 'child_workflow_input',
                'child_workflow_class' => $childWorkflowCall->workflow,
            ],
        );
        $storedChildArguments = ExternalPayloads::externalizeForNamespace(
            $serializedChildArguments,
            $childCodec,
            is_string($run->namespace) ? $run->namespace : null,
        );
        StructuralLimits::guardPayloadSize($storedChildArguments);

        // Choosing the run's id first lets the instance's one write name its
        // current run (#1286).
        $childRunId = (new WorkflowRun())->newUniqueId();

        /** @var WorkflowInstance $childInstance */
        $childInstance = $reservedChild ?? WorkflowInstance::query()->create([
            'workflow_class' => $childWorkflowCall->workflow,
            'workflow_type' => $workflowType,
            'namespace' => $run->namespace,
            'reserved_at' => $now,
            'started_at' => $now,
            'run_count' => 1,
            'current_run_id' => $childRunId,
        ]);
        if ($reservedChild !== null) {
            $childInstance->forceFill([
                'started_at' => $now,
                'run_count' => 1,
                'current_run_id' => $childRunId,
            ])->save();
        }

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->create([
            'id' => $childRunId,
            'workflow_instance_id' => $childInstance->id,
            'run_number' => 1,
            'observability_context' => TraceCarrier::fromRun($run),
            'workflow_class' => $childWorkflowCall->workflow,
            'workflow_type' => $workflowType,
            'namespace' => $run->namespace,
            'business_key' => null,
            'visibility_labels' => null,
            'status' => RunStatus::Pending->value,
            'compatibility' => $run->compatibility ?? WorkerCompatibility::current(),
            'payload_codec' => $childCodec,
            ...($protectionVersion === null ? [] : [
                'payload_protection_version' => $protectionVersion,
            ]),
            'arguments' => $storedChildArguments,
            'connection' => ($reservedChild !== null ? $childWorkflowCall->options?->connection : null)
                ?? RoutingResolver::workflowConnection($childWorkflowCall->workflow, $metadata),
            'queue' => ($reservedChild !== null ? $childWorkflowCall->options?->queue : null)
                ?? RoutingResolver::workflowQueue($childWorkflowCall->workflow, $metadata),
            'started_at' => $now,
            'last_progress_at' => $now,
            'last_history_sequence' => 0,
            // The start command below is this new run's first command.
            'last_command_sequence' => 1,
        ]);

        $this->inheritTypedVisibilityMetadata($run, $childRun);

        $childCallId = (string) Str::ulid();

        $startCommand = $this->recordWorkflowStartCommand(
            $run,
            $sequence,
            $childInstance,
            $childRun,
            $metadata->arguments,
            $now,
            $childCallId,
            commandSequence: 1,
        );

        $parentClosePolicy = $childWorkflowCall->options?->parentClosePolicy
            ?? ParentClosePolicy::Abandon;
        $cancellationPolicy = $childWorkflowCall->options?->cancellationPolicy ?? CancellationPolicy::Abandon;

        ChildRunHistory::recordChildCallStarted([
            'parent_workflow_run_id' => $run->id,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'sequence' => $sequence,
            'child_workflow_type' => $workflowType,
            'child_workflow_class' => $childWorkflowCall->workflow,
            'parent_close_policy' => $parentClosePolicy->value,
            'connection' => $childRun->connection,
            'queue' => $childRun->queue,
            'compatibility' => $childRun->compatibility,
            'cancellation_propagation' => $cancellationPolicy !== CancellationPolicy::Abandon,
            'status' => ChildCallStatus::Started,
            'scheduled_at' => $now,
            'started_at' => $now,
            'arguments' => [
                'payload' => $storedChildArguments,
                'payload_codec' => $childCodec,
            ],
            'metadata' => [
                'child_call_id' => $childCallId,
                'attempt_count' => 1,
                'cancellation_policy' => $cancellationPolicy->value,
            ],
            'resolved_child_instance_id' => $childInstance->id,
            'resolved_child_run_id' => $childRun->id,
        ]);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()->create([
            'id' => $childCallId,
            'link_type' => 'child_workflow',
            'sequence' => $sequence,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'parent_workflow_run_id' => $run->id,
            'child_workflow_instance_id' => $childInstance->id,
            'child_workflow_run_id' => $childRun->id,
            'is_primary_parent' => true,
            'parent_close_policy' => $parentClosePolicy->value,
            'parallel_group_path' => self::parallelGroupPath($parallelMetadata),
        ]);

        WorkflowHistoryEvent::recordChildStart($run, [[HistoryEventType::ChildWorkflowScheduled, array_merge([
            'sequence' => $sequence,
            ...($childWorkflowCall->reservation === null ? [] : [
                'child_reservation' => $childWorkflowCall->reservation->toArray(),
            ]),
            ...($startMilestone ? [
                'child_completion_mode' => 'started',
            ] : []),
            ...($continuesScheduling ? [
                ParallelChildGroup::SCHEDULING_CONTINUATION => true,
            ] : []),
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'child_workflow_instance_id' => $childInstance->id,
            'child_workflow_run_id' => $childRun->id,
            'child_workflow_class' => $childRun->workflow_class,
            'child_workflow_type' => $childRun->workflow_type,
            'parent_close_policy' => $parentClosePolicy->value,
            'cancellation_policy' => $cancellationPolicy->value,
        ], $parallelMetadata ?? [])], [HistoryEventType::ChildRunStarted, array_merge([
            'sequence' => $sequence,
            ...($childWorkflowCall->reservation === null ? [] : [
                'child_reservation' => $childWorkflowCall->reservation->toArray(),
            ]),
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'child_workflow_instance_id' => $childInstance->id,
            'child_workflow_run_id' => $childRun->id,
            'child_workflow_class' => $childRun->workflow_class,
            'child_workflow_type' => $childRun->workflow_type,
            'child_run_number' => $childRun->run_number,
            'parent_close_policy' => $parentClosePolicy->value,
            'cancellation_policy' => $cancellationPolicy->value,
        ], $parallelMetadata ?? [])]], $task);

        WorkflowHistoryEvent::recordChildRunStartWhileRunLocked($childRun, [[HistoryEventType::StartAccepted, [
            'workflow_command_id' => $startCommand->id,
            'workflow_instance_id' => $childRun->workflow_instance_id,
            'workflow_run_id' => $childRun->id,
            'workflow_class' => $childRun->workflow_class,
            'workflow_type' => $childRun->workflow_type,
            'outcome' => $startCommand->outcome?->value,
        ]], [HistoryEventType::WorkflowStarted, [
            'workflow_class' => $childRun->workflow_class,
            'workflow_type' => $childRun->workflow_type,
            'workflow_instance_id' => $childRun->workflow_instance_id,
            'workflow_run_id' => $childRun->id,
            'workflow_command_id' => $startCommand->id,
            'workflow_definition_fingerprint' => WorkflowDefinition::fingerprint($childRun->workflow_class),
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'parent_workflow_run_id' => $run->id,
            'parent_sequence' => $sequence,
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'declared_queries' => $commandContract['queries'],
            'declared_query_contracts' => $commandContract['query_contracts'],
            'declared_signals' => $commandContract['signals'],
            'declared_signal_contracts' => $commandContract['signal_contracts'],
            'declared_updates' => $commandContract['updates'],
            'declared_update_contracts' => $commandContract['update_contracts'],
            'declared_entry_method' => $commandContract['entry_method'],
            'declared_entry_mode' => $commandContract['entry_mode'],
            'declared_entry_declaring_class' => $commandContract['entry_declaring_class'],
        ]]], $startCommand);

        $role = $this->historyProjectionRole();
        // The child's stored row is final before its task exists: one read
        // serves the task's run inheritance and the child's projection.
        $storedChildRun = $role instanceof DefaultHistoryProjectionRole ? $childRun->fresh() : null;

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()->newModelInstance([
            'workflow_run_id' => $childRun->id,
            'namespace' => $childRun->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $now,
            'payload' => [],
            'connection' => $childRun->connection,
            'queue' => $childRun->queue,
            'compatibility' => $childRun->compatibility,
        ]);
        if ($storedChildRun instanceof WorkflowRun) {
            $childTask->setRelation('run', $storedChildRun);
        }
        $childTask->save();
        $childTask->unsetRelation('run');

        if ($parkRun) {
            $this->markRunWaiting($run, $task);
        }

        $relations = $role instanceof DefaultHistoryProjectionRole ? [] : [
            'instance',
            'tasks',
            'activityExecutions',
            'timers',
            'failures',
            'historyEvents',
            'childLinks.childRun.instance.currentRun',
            'childLinks.childRun.failures',
        ];
        $role->projectRun($storedChildRun ?? $childRun->fresh($relations));

        if ($childWorkflowCall->reservation !== null) {
            ChildReservationStore::recordAdmission(
                $childInstance,
                $childWorkflowCall->reservation,
                new StartedChildWorkflow(
                    (string) $run->namespace,
                    $run->workflow_instance_id,
                    $run->id,
                    $sequence,
                    $childInstance->id,
                    $childRun->id,
                    $childCallId,
                    $workflowType,
                )
            );
        }
        return $childTask;
    }

    private function scheduleChildWorkflowOrFailRun(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        ChildWorkflowCall $childWorkflowCall,
        ?array $parallelMetadata = null,
        bool $parkRun = true,
        bool $startMilestone = false,
        bool $continuesScheduling = false,
        ?array $preparedArguments = null,
    ): ?WorkflowTask {
        try {
            if ($childWorkflowCall->reservation !== null) {
                if (! $startMilestone || $run->getConnection()->transactionLevel() === 0) {
                    throw new LogicException('Reserved children require the native start milestone transaction.');
                }
                // Roll back every child write on refusal before failing the parent.
                return $run->getConnection()
                    ->transaction(fn (): WorkflowTask => $this->scheduleChildWorkflow(
                        $run,
                        $task,
                        $sequence,
                        $childWorkflowCall,
                        $parallelMetadata,
                        $parkRun,
                        $startMilestone,
                    ));
            }
            return $this->scheduleChildWorkflow(
                $run,
                $task,
                $sequence,
                $childWorkflowCall,
                $parallelMetadata,
                $parkRun,
                $startMilestone,
                $continuesScheduling,
                $preparedArguments,
            );
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);

            return null;
        }
    }

    private function scheduleTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        TimerCall $timerCall,
        ?array $parallelMetadata = null,
        bool $parkRun = true,
    ): WorkflowTask {
        StructuralLimits::guardPendingTimers($run);
        $this->logApproachingLimit(StructuralLimits::warnApproachingPendingTimers($run), $run);

        $fireAt = now()
            ->addSeconds($timerCall->seconds);

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Pending->value,
            'delay_seconds' => $timerCall->seconds,
            'fire_at' => $fireAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, array_merge([
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
        ], $parallelMetadata ?? []), $task);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Timer->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $fireAt,
            'payload' => [
                'timer_id' => $timer->id,
                ...($parallelMetadata ?? []),
            ],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        if ($parkRun) {
            $this->markRunWaiting($run, $task);
        }

        return $timerTask;
    }

    private function fireImmediateTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        TimerCall $timerCall,
        ?array $parallelMetadata = null,
    ): WorkflowHistoryEvent {
        $recordedAt = now();

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Fired->value,
            'delay_seconds' => $timerCall->seconds,
            'fire_at' => $recordedAt,
            'fired_at' => $recordedAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, array_merge([
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
        ], $parallelMetadata ?? []), $task);

        return WorkflowHistoryEvent::record($run, HistoryEventType::TimerFired, array_merge([
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fired_at' => $timer->fired_at?->toJSON(),
        ], $parallelMetadata ?? []), $task);
    }

    private function fireImmediateConditionTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        AwaitWithTimeoutCall $awaitWithTimeout,
        ?array $parallelMetadata = null,
    ): WorkflowTimer {
        $recordedAt = now();

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Fired->value,
            'delay_seconds' => $awaitWithTimeout->seconds,
            'fire_at' => $recordedAt,
            'fired_at' => $recordedAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
            'timer_kind' => 'condition_timeout',
            'condition_wait_id' => $waitId,
            'condition_key' => $awaitWithTimeout->conditionKey,
            'condition_definition_fingerprint' => $awaitWithTimeout->conditionDefinitionFingerprint,
            ...($parallelMetadata ?? []),
        ], $task);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerFired, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fired_at' => $timer->fired_at?->toJSON(),
            'timer_kind' => 'condition_timeout',
            'condition_wait_id' => $waitId,
            'condition_key' => $awaitWithTimeout->conditionKey,
            'condition_definition_fingerprint' => $awaitWithTimeout->conditionDefinitionFingerprint,
            ...($parallelMetadata ?? []),
        ], $task);

        return $timer;
    }

    private function fireImmediateSignalTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        SignalCall $signalCall,
        ?array $parallelMetadata = null,
    ): WorkflowTimer {
        $recordedAt = now();
        $timeoutSeconds = $signalCall->timeoutSeconds ?? 0;

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Fired->value,
            'delay_seconds' => $timeoutSeconds,
            'fire_at' => $recordedAt,
            'fired_at' => $recordedAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
            'timer_kind' => 'signal_timeout',
            'signal_wait_id' => $waitId,
            'signal_name' => $signalCall->name,
            ...($parallelMetadata ?? []),
        ], $task);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerFired, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fired_at' => $timer->fired_at?->toJSON(),
            'timer_kind' => 'signal_timeout',
            'signal_wait_id' => $waitId,
            'signal_name' => $signalCall->name,
            ...($parallelMetadata ?? []),
        ], $task);

        return $timer;
    }

    private function appliedSignalEvent(
        WorkflowRun $run,
        int $sequence,
        SignalCall $signalCall,
    ): ?WorkflowHistoryEvent {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SignalApplied
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['signal_name'] ?? null) === $signalCall->name
        );

        return $event;
    }

    private function pendingSignalCommand(WorkflowRun $run, SignalCall $signalCall): ?WorkflowCommand
    {
        /** @var WorkflowCommand|null $command */
        $command = $run->commands
            ->filter(
                static fn (WorkflowCommand $command): bool => $command->command_type === CommandType::Signal
                    && $command->status === CommandStatus::Accepted
                    && $command->applied_at === null
                    && WorkflowPayloadDecoder::commandTargetName($command, [
                        'workflow_id' => $run->workflow_instance_id,
                        'run_id' => $run->id,
                        'signal_name' => $signalCall->name,
                    ]) === $signalCall->name
            )
            ->sort(static function (WorkflowCommand $left, WorkflowCommand $right): int {
                $leftSequence = $left->command_sequence ?? PHP_INT_MAX;
                $rightSequence = $right->command_sequence ?? PHP_INT_MAX;

                if ($leftSequence !== $rightSequence) {
                    return $leftSequence <=> $rightSequence;
                }

                $leftCreatedAt = $left->created_at?->getTimestampMs() ?? PHP_INT_MAX;
                $rightCreatedAt = $right->created_at?->getTimestampMs() ?? PHP_INT_MAX;

                if ($leftCreatedAt !== $rightCreatedAt) {
                    return $leftCreatedAt <=> $rightCreatedAt;
                }

                return $left->id <=> $right->id;
            })
            ->first();

        return $command;
    }

    private function signalReceivedEventForCommand(WorkflowRun $run, WorkflowCommand $command): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SignalReceived
                && $event->workflow_command_id === $command->id
        );

        return $event;
    }

    private function applySignal(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        SignalCall $signalCall,
        WorkflowCommand $command,
        string $signalWaitId,
        ?array $parallelMetadata = null,
    ): WorkflowHistoryEvent {
        $version = RunPayloadProtection::version($run);
        if ($version === null) {
            $value = $this->signalPayloadValue($run, $command, $signalCall->name);
        } else {
            if (($command->protectedSignal()['version'] ?? null) !== $version) {
                throw new PayloadProtectionException('payload_protection_required');
            }
            RunPayloadProtection::signalValue(
                $version,
                $run->namespace,
                $command->payload_codec ?? 'avro',
                $command->payload,
            );
        }
        $signal = WorkflowSignal::query()
            ->where('workflow_command_id', $command->id)
            ->first();

        $command->forceFill([
            'applied_at' => now(),
        ])->save();

        if ($signal instanceof WorkflowSignal) {
            $signal->forceFill([
                'signal_wait_id' => $signalWaitId,
                'status' => SignalStatus::Applied->value,
                'workflow_sequence' => $sequence,
                'applied_at' => $command->applied_at,
                'closed_at' => $command->applied_at,
            ])->save();
        }

        if ($command->message_sequence !== null) {
            MessageStreamCursor::advanceCursor($run, (int) $command->message_sequence, $task);
        }

        if ($version === null) {
            $storedValue = ExternalPayloads::externalizeForNamespace(
                Serializer::serializeWithCodec($run->payload_codec, $value),
                $run->payload_codec,
                is_string($run->namespace) ? $run->namespace : null,
            );
            $resolution = [
                'value' => ExternalPayloads::historyValue($storedValue, $run->payload_codec, $run->namespace),
            ];
        } else {
            $resolution = [
                'arguments' => ExternalPayloads::historyValue(
                    $command->payload,
                    $command->payload_codec,
                    $run->namespace
                ),
                'payload_codec' => $command->payload_codec,
            ];
        }

        $event = WorkflowHistoryEvent::record($run, HistoryEventType::SignalApplied, array_filter([
            'workflow_command_id' => $command->id,
            'signal_id' => $signal?->id,
            'signal_name' => $signalCall->name,
            'signal_wait_id' => $signalWaitId,
            'sequence' => $sequence,
            ...$resolution,
            ...($parallelMetadata ?? []),
        ], static fn (mixed $payloadValue): bool => $payloadValue !== null), $task, $command);
        if (ExecutionTracing::enabled()) {
            ExecutionTracing::linkSignal($run, $command);
        }

        return $event;
    }

    private function recordSignalWait(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        SignalCall $signalCall,
        ?string $signalWaitId = null,
        ?array $parallelMetadata = null,
    ): void {
        $alreadyRecorded = $run->historyEvents->contains(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SignalWaitOpened
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['signal_name'] ?? null) === $signalCall->name
        );

        if ($alreadyRecorded) {
            return;
        }

        WorkflowHistoryEvent::record($run, HistoryEventType::SignalWaitOpened, array_filter([
            'signal_name' => $signalCall->name,
            'signal_wait_id' => $signalWaitId ?? (string) Str::ulid(),
            'sequence' => $sequence,
            'timeout_seconds' => $signalCall->timeoutSeconds,
            ...($parallelMetadata ?? []),
        ], static fn (mixed $value): bool => $value !== null), $task);
    }

    private function signalWaitIdForCommand(WorkflowRun $run, WorkflowCommand $command, string $signalName): string
    {
        $receivedEvent = $this->signalReceivedEventForCommand($run, $command);

        $signalWaitId = $receivedEvent === null
            ? null
            : $this->stringValue($receivedEvent->payload['signal_wait_id'] ?? null);

        return $signalWaitId
            ?? SignalWaits::openWaitIdForName($run, $signalName)
            ?? SignalWaits::bufferedWaitIdForCommandId($command->id);
    }

    private function signalWaitId(WorkflowRun $run, int $sequence, SignalCall $signalCall): ?string
    {
        /** @var WorkflowHistoryEvent|null $openedEvent */
        $openedEvent = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SignalWaitOpened
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['signal_name'] ?? null) === $signalCall->name
        );

        /** @var WorkflowHistoryEvent|null $timeoutEvent */
        $timeoutEvent = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => in_array(
                $event->event_type,
                [HistoryEventType::TimerScheduled, HistoryEventType::TimerFired, HistoryEventType::TimerCancelled],
                true,
            )
                && ($event->payload['timer_kind'] ?? null) === 'signal_timeout'
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['signal_name'] ?? null) === $signalCall->name
        );

        return $this->stringValue($openedEvent?->payload['signal_wait_id'] ?? null)
            ?? $this->stringValue($timeoutEvent?->payload['signal_wait_id'] ?? null)
            ?? SignalWaits::openWaitIdForName($run, $signalCall->name);
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function isInternalTimeoutTimerKind(mixed $value): bool
    {
        return in_array($value, ['condition_timeout', 'signal_timeout'], true);
    }

    private function signalValue(WorkflowHistoryEvent $event, ?WorkflowRun $run = null): mixed
    {
        $version = RunPayloadProtection::version($run);
        if ($version !== null) {
            return RunPayloadProtection::signalValue(
                $version,
                $run->namespace,
                $this->stringValue($event->payload['payload_codec'] ?? null) ?? $run->payload_codec ?? 'avro',
                $event->payload['arguments'] ?? null,
            );
        }

        $serialized = ExternalPayloads::payloadBlob(
            $event->payload['value'] ?? null,
            $run?->payload_codec,
            $run?->namespace,
        );

        if (! is_string($serialized)) {
            return null;
        }

        return WorkflowPayloadDecoder::unserializeWithRun($serialized, $run, [
            'workflow_id' => $run?->workflow_instance_id,
            'run_id' => $run?->id,
            'event_id' => $event->id,
            'signal_name' => $this->stringValue($event->payload['signal_name'] ?? null),
        ]);
    }

    private function signalPayloadValue(WorkflowRun $run, WorkflowCommand $command, string $signalName): mixed
    {
        if (is_string($command->payload) && ExternalPayloads::isStoredReference($command->payload)) {
            $blob = ExternalPayloads::resolveStoredPayload(
                $command->payload,
                $command->payload_codec,
                $run->namespace,
            );
            $decoded = Serializer::unserializeWithCodec($command->payload_codec ?? $run->payload_codec, $blob);
            $arguments = is_array($decoded)
                ? RunCommandContract::acceptedSignalArguments($run, $signalName, $decoded)
                : [];
        } else {
            $arguments = WorkflowPayloadDecoder::commandArguments($command, [
                'workflow_id' => $command->workflow_instance_id,
                'run_id' => $command->workflow_run_id,
                'signal_name' => $signalName,
            ]);
        }

        if ($arguments === []) {
            return true;
        }

        if (count($arguments) === 1) {
            return $arguments[0];
        }

        return $arguments;
    }

    private function recordChildResolution(
        WorkflowRun $run,
        ?WorkflowTask $task,
        int $sequence,
        WorkflowRun $childRun,
    ): WorkflowHistoryEvent {
        ChildRunHistory::assertProtectionMatchesParent($run, $childRun);
        $link = ChildRunHistory::latestLinkForSequence($run, $sequence);
        $eventType = match (ChildRunHistory::resolvedStatus(null, $childRun)) {
            RunStatus::Completed => HistoryEventType::ChildRunCompleted,
            RunStatus::Cancelled => HistoryEventType::ChildRunCancelled,
            RunStatus::Terminated => HistoryEventType::ChildRunTerminated,
            default => HistoryEventType::ChildRunFailed,
        };

        ChildRunHistory::markChildCallResolved($run, $sequence, $childRun);

        $alreadyRecorded = $run->historyEvents->contains(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === $eventType
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['child_workflow_run_id'] ?? null) === $childRun->id
        );

        if ($alreadyRecorded) {
            /** @var WorkflowHistoryEvent $event */
            $event = $run->historyEvents->first(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === $eventType
                    && ($event->payload['sequence'] ?? null) === $sequence
                    && ($event->payload['child_workflow_run_id'] ?? null) === $childRun->id
            );

            return $event;
        }

        $childTerminalEvent = $childRun->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, [
                    HistoryEventType::WorkflowCompleted,
                    HistoryEventType::WorkflowFailed,
                    HistoryEventType::WorkflowCancelled,
                    HistoryEventType::WorkflowTerminated,
                ], true)
            )
            ->sortByDesc('sequence')
            ->first();
        $failure = ChildRunHistory::terminalFailureForRun($childRun);
        $parallelMetadataPath = ChildRunHistory::parallelGroupPathForSequence($run, $sequence);
        $parallelMetadata = ParallelChildGroup::payloadForPath($parallelMetadataPath);
        $childOutput = $childTerminalEvent?->event_type === HistoryEventType::WorkflowCompleted
            ? $childTerminalEvent->payload['output'] ?? $childRun->output
            : null;
        $childOutputCodec = $childOutput !== null
            ? self::nonEmptyString($childTerminalEvent?->payload['payload_codec'] ?? null)
                ?? $childRun->outputPayloadCodec()
            : null;

        $resolution = WorkflowHistoryEvent::record($run, $eventType, array_filter([
            'sequence' => $sequence,
            'workflow_link_id' => $link?->id,
            'child_call_id' => ChildRunHistory::childCallIdForSequence($run, $sequence),
            'child_workflow_instance_id' => $childRun->workflow_instance_id,
            'child_workflow_run_id' => $childRun->id,
            'child_workflow_class' => $childRun->workflow_class,
            'child_workflow_type' => $childRun->workflow_type,
            'child_run_number' => $childRun->run_number,
            'child_status' => $childRun->status->value,
            'closed_reason' => $childRun->closed_reason,
            'closed_at' => $childRun->closed_at?->toJSON(),
            'output' => $childOutput,
            'result' => $childOutput,
            'payload_codec' => $childOutputCodec,
            'failure_id' => $failure?->id,
            'failure_category' => match ($eventType) {
                HistoryEventType::ChildRunFailed => $failure?->failure_category ?? FailureCategory::ChildWorkflow->value,
                HistoryEventType::ChildRunCancelled => $failure?->failure_category ?? FailureCategory::Cancelled->value,
                HistoryEventType::ChildRunTerminated => $failure?->failure_category ?? FailureCategory::Terminated->value,
                default => null,
            },
            'exception' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['exception'] ?? null
                : null,
            'exception_type' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['exception_type'] ?? null
                : null,
            'exception_class' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['exception_class'] ?? $failure?->exception_class
                : $failure?->exception_class,
            'message' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['message'] ?? $failure?->message
                : $failure?->message,
            'code' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['code'] ?? null
                : null,
            ...($parallelMetadata ?? []),
        ], static fn ($value): bool => $value !== null), $task);
        ParallelGroupCancellation::recordBeforeWake($run, $resolution);

        return $resolution;
    }

    private function waitForNextResumeSource(
        WorkflowRun $run,
        WorkflowTask $task,
        bool $signalsCanAdvance = false,
    ): ?WorkflowTask {
        $this->markRunWaiting($run, $task, $signalsCanAdvance);

        return null;
    }

    private function markRunWaiting(WorkflowRun $run, WorkflowTask $task, bool $signalsCanAdvance = false): void
    {
        $run->forceFill([
            'status' => RunStatus::Waiting,
        ])->save();

        WorkflowTaskTurns::advance($run, $task);

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        $signalTask = PendingMessageTask::createForRun(
            $run,
            self::workflowSignalIdForTask($task),
            includeReceivedProjectedSignalWait: false,
        );

        if ($signalTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch($signalTask);
        }

        $projectionRun = $run->fresh(
            ['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents']
        );
        $projection = $this->historyProjectionRole();

        if ($projection instanceof DefaultHistoryProjectionRole) {
            RunSummaryProjector::project($projectionRun, disposableRun: true);
        } else {
            $projection->projectRun($projectionRun);
        }
    }

    private function createPendingSignalResumeTask(
        WorkflowRun $run,
        ?string $alreadyAttemptedSignalId = null,
    ): ?WorkflowTask {
        if (self::hasOpenWorkflowTask($run->id)) {
            return null;
        }

        /** @var \Illuminate\Support\Collection<int, WorkflowSignal> $signals */
        $signals = WorkflowSignal::query()
            ->where('workflow_run_id', $run->id)
            ->where('status', SignalStatus::Received->value)
            ->whereNull('closed_at')
            ->orderByRaw('CASE WHEN command_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('command_sequence')
            ->orderBy('received_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $freshRun = $run->fresh(['historyEvents']) ?? $run;
        $hasAdvanceableConditionWait = self::hasAdvanceableConditionWait($freshRun);
        $openSignalWaitsById = self::openSignalWaitsById($freshRun);

        $eligibleSignals = $signals
            ->filter(
                static fn (WorkflowSignal $candidate): bool => self::signalCanAdvanceOpenWait(
                    $candidate,
                    $hasAdvanceableConditionWait,
                    $openSignalWaitsById,
                )
            )
            ->values();

        /** @var WorkflowSignal|null $signal */
        $signal = null;
        $afterAttemptedSignal = $alreadyAttemptedSignalId === null;

        foreach ($eligibleSignals as $candidate) {
            if ($afterAttemptedSignal) {
                $signal = $candidate;
                break;
            }

            if ($candidate->id === $alreadyAttemptedSignalId) {
                $afterAttemptedSignal = true;
            }
        }

        if (! $afterAttemptedSignal) {
            $signal = $eligibleSignals->first();
        }

        if (! $signal instanceof WorkflowSignal) {
            return null;
        }

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now(),
            'payload' => WorkflowTaskPayload::forSignal($signal),
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        return $signalTask;
    }

    /**
     * @param array<string, string> $openSignalWaitsById
     */
    private static function signalCanAdvanceOpenWait(
        WorkflowSignal $signal,
        bool $hasAdvanceableConditionWait,
        array $openSignalWaitsById,
    ): bool {
        if ($hasAdvanceableConditionWait) {
            return true;
        }

        $signalWaitId = self::nonEmptyString($signal->signal_wait_id);

        return $signalWaitId !== null
            && ($openSignalWaitsById[$signalWaitId] ?? null) === $signal->signal_name;
    }

    private static function hasAdvanceableConditionWait(WorkflowRun $run): bool
    {
        foreach (ConditionWaits::forRun($run) as $wait) {
            if (($wait['status'] ?? null) === 'open' && ($wait['source_status'] ?? null) !== 'timeout_fired') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private static function openSignalWaitsById(WorkflowRun $run): array
    {
        $waits = [];

        foreach (SignalWaits::forRun($run) as $wait) {
            if (($wait['status'] ?? null) !== 'open') {
                continue;
            }

            $signalWaitId = self::nonEmptyString($wait['signal_wait_id'] ?? null);
            $signalName = self::nonEmptyString($wait['signal_name'] ?? null);

            if ($signalWaitId !== null && $signalName !== null) {
                $waits[$signalWaitId] = $signalName;
            }
        }

        return $waits;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function workflowSignalIdForTask(WorkflowTask $task): ?string
    {
        $payload = is_array($task->payload) ? $task->payload : [];
        $signalId = $payload['workflow_signal_id'] ?? $payload['resume_source_id'] ?? null;

        return is_string($signalId) && $signalId !== ''
            ? $signalId
            : null;
    }

    private static function hasOpenWorkflowTask(string $runId): bool
    {
        return WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->exists();
    }

    private function continueAsNew(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        ContinueAsNewCall $continueAsNew,
        string $workflowClass,
    ): WorkflowTask {
        $now = now();
        $target = $continueAsNew->target ?? \Workflow\V2\Enums\ContinueAsNewTarget::Inherited;
        $promoted = $target === \Workflow\V2\Enums\ContinueAsNewTarget::Promoted
            ? EmbeddedWorkflowHeartbeat::promotedDefinition($run)
                ?? throw new \Workflow\V2\Exceptions\PromotedBuildUnavailableException()
            : null;
        $workflowClass = $promoted['workflow_class'] ?? $workflowClass;
        $compatibility = $promoted['build'] ?? $run->compatibility;
        $commandContract = $promoted['command_contract'] ?? RunCommandContract::snapshot($workflowClass);
        $fingerprint = $promoted['fingerprint'] ?? WorkflowDefinition::fingerprint($workflowClass);
        $buildTransition = EmbeddedWorkflowHeartbeat::enabled()
            ? ContinueAsNewBuildTransition::payload($run->compatibility, $compatibility, $target)
            : null;
        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()
            ->lockForUpdate()
            ->findOrFail($run->workflow_instance_id);

        ChildReservationStore::assertOrdinaryStartAllowed($instance);

        $runTimeoutSeconds = $run->run_timeout_seconds;
        $executionDeadlineAt = $run->execution_deadline_at;
        $runDeadlineAt = $runTimeoutSeconds !== null
            ? $now->copy()
                ->addSeconds((int) $runTimeoutSeconds)
            : null;

        $protectionVersion = RunPayloadProtection::version($run);
        $payloadCodec = $run->payload_codec ?? CodecRegistry::defaultCodec();
        $continueAsNewArguments = RunPayloadProtection::seal(
            $protectionVersion,
            $run->namespace,
            $payloadCodec,
            'workflow_input',
            $continueAsNew->arguments,
        );
        $this->logApproachingLimit(
            StructuralLimits::warnApproachingPayloadSize($continueAsNewArguments),
            $run,
            [
                'payload_site' => 'continue_as_new_input',
                'target_workflow_class' => $workflowClass,
            ],
        );
        if ($protectionVersion !== null) {
            StructuralLimits::guardPayloadSize($continueAsNewArguments);
        }
        $storedContinueAsNewArguments = ExternalPayloads::externalizeForNamespace(
            $continueAsNewArguments,
            $payloadCodec,
            $run->namespace,
        );
        StructuralLimits::guardPayloadSize($storedContinueAsNewArguments);

        // The instance changes only once the continuation is admitted (#1232).
        if ($instance->workflow_class !== $workflowClass) {
            $instance->forceFill([
                'workflow_class' => $workflowClass,
            ])->save();
        }

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->create([
            'workflow_instance_id' => $run->workflow_instance_id,
            'run_number' => $run->run_number + 1,
            'observability_context' => TraceCarrier::fromRun($run),
            'workflow_class' => $workflowClass,
            'workflow_type' => $run->workflow_type,
            'namespace' => $run->namespace,
            'business_key' => $run->business_key,
            'visibility_labels' => $run->visibility_labels,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt,
            'run_deadline_at' => $runDeadlineAt,
            // Only an opted-in run writes the column, so custom run tables without
            // it keep working until they migrate (#863).
            ...(($timeoutCleanupWorkDeadline = TimeoutCleanup::workDeadline(
                $timeoutCleanupAllowance = TimeoutCleanup::allowanceForRun($run),
                $executionDeadlineAt,
                $runDeadlineAt,
            )) === null ? [] : [
                'timeout_cleanup_work_deadline_at' => $timeoutCleanupWorkDeadline,
            ]),
            'status' => RunStatus::Pending->value,
            'compatibility' => $compatibility,
            'payload_codec' => $run->payload_codec,
            ...($protectionVersion === null ? [] : [
                'payload_protection_version' => $protectionVersion,
            ]),
            'arguments' => $storedContinueAsNewArguments,
            'connection' => $run->connection,
            'queue' => $run->queue,
            ...TaskSchedulingFields::nonDefault(TaskSchedulingFields::forRun($run)),
            ...(WorkflowTaskTurns::tracking($run) ? [
                WorkflowTaskTurns::TRACKING_COLUMN => true,
            ] : []),
            'started_at' => $now,
            'last_progress_at' => $now,
            'last_history_sequence' => 0,
        ]);

        $this->inheritTypedVisibilityMetadata($run, $continuedRun);

        $instance->forceFill([
            'current_run_id' => $continuedRun->id,
            'run_count' => $continuedRun->run_number,
        ])->save();

        // Pending stream messages move with the cursor, so the continued run
        // receives what this run had not consumed yet (#1018).
        (new MessageService())->transferMessagesToContinuedRun($run, $continuedRun);

        // Open children stay with their links, calls and policies; the
        // continued run applies those policies when the chain closes (#868).
        ChildSupervision::transferToContinuedRun($run, $continuedRun);

        $childCallId = ChildRunHistory::childCallIdForRun($run);

        $startCommand = $this->recordWorkflowStartCommand(
            $run,
            $sequence,
            $instance,
            $continuedRun,
            $continueAsNew->arguments,
            $now,
            $childCallId,
        );

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()->create([
            'link_type' => 'continue_as_new',
            'sequence' => $sequence,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'parent_workflow_run_id' => $run->id,
            'child_workflow_instance_id' => $continuedRun->workflow_instance_id,
            'child_workflow_run_id' => $continuedRun->id,
            'is_primary_parent' => true,
        ]);

        $parentChildLinks = WorkflowLink::query()
            ->where('child_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->lockForUpdate()
            ->get();

        $parentRunsToProject = [];
        $trustedParentReference = null;

        foreach ($parentChildLinks as $parentChildLink) {
            /** @var WorkflowRun|null $parentRun */
            $parentRun = is_string($parentChildLink->parent_workflow_run_id)
                && $parentChildLink->parent_workflow_run_id !== ''
                ? WorkflowRun::query()
                    ->lockForUpdate()
                    ->find($parentChildLink->parent_workflow_run_id)
                : null;
            $requiresImportedEdge = ImportedLineageReferences::imported($run)
                || ($parentRun instanceof WorkflowRun && ImportedLineageReferences::imported($parentRun));
            if ($requiresImportedEdge && (! $parentRun instanceof WorkflowRun
                || ! is_int($parentChildLink->sequence)
                || ! ImportedLineageReferences::allowsChild(
                    $parentRun,
                    $run,
                    $parentChildLink->sequence,
                    $childCallId,
                    true,
                ))) {
                continue;
            }

            $continuedChildLink = WorkflowLink::query()->create([
                'link_type' => 'child_workflow',
                'sequence' => $parentChildLink->sequence,
                'parent_workflow_instance_id' => $parentChildLink->parent_workflow_instance_id,
                'parent_workflow_run_id' => $parentChildLink->parent_workflow_run_id,
                'child_workflow_instance_id' => $continuedRun->workflow_instance_id,
                'child_workflow_run_id' => $continuedRun->id,
                'is_primary_parent' => $parentChildLink->is_primary_parent,
                'parallel_group_path' => $parentChildLink->parallel_group_path,
                'parent_close_policy' => $parentChildLink->parent_close_policy,
            ]);

            if (ImportedLineageReferences::imported($run) && $parentRun instanceof WorkflowRun
                && is_int($parentChildLink->sequence) && $trustedParentReference === null) {
                $trustedParentReference = [
                    'parent_workflow_instance_id' => $parentRun->workflow_instance_id,
                    'parent_workflow_run_id' => $parentRun->id,
                    'parent_sequence' => $parentChildLink->sequence,
                ];
            }

            if (
                ! $parentRun instanceof WorkflowRun
                || ! is_int($parentChildLink->sequence)
                || in_array($parentRun->status, [
                    RunStatus::Completed,
                    RunStatus::Failed,
                    RunStatus::Cancelled,
                    RunStatus::Terminated,
                ], true)
            ) {
                continue;
            }

            $parentRunsToProject[$parentRun->id] = true;
            $parentRun->loadMissing('historyEvents');
            ChildRunHistory::markChildCallContinued(
                $parentRun,
                (int) $parentChildLink->sequence,
                $continuedRun,
                $run,
                $childCallId,
            );

            $alreadyRecorded = $parentRun->historyEvents->contains(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::ChildRunStarted
                    && ($event->payload['sequence'] ?? null) === $parentChildLink->sequence
                    && ($event->payload['child_workflow_run_id'] ?? null) === $continuedRun->id
            );

            if ($alreadyRecorded) {
                continue;
            }

            $parallelMetadata = is_int($parentChildLink->sequence)
                ? ParallelChildGroup::payloadForPath(
                    ChildRunHistory::parallelGroupPathForSequence($parentRun, $parentChildLink->sequence)
                )
                : [];

            WorkflowHistoryEvent::record($parentRun, HistoryEventType::ChildRunStarted, array_filter(array_merge([
                'sequence' => $parentChildLink->sequence,
                'workflow_link_id' => $continuedChildLink->id,
                'child_call_id' => $childCallId,
                'child_workflow_instance_id' => $continuedRun->workflow_instance_id,
                'child_workflow_run_id' => $continuedRun->id,
                'child_workflow_class' => $continuedRun->workflow_class,
                'child_workflow_type' => $continuedRun->workflow_type,
                'child_run_number' => $continuedRun->run_number,
                'parent_close_policy' => $continuedChildLink->parent_close_policy,
            ], $parallelMetadata), static fn ($value): bool => $value !== null));
        }

        $parentReference = ImportedLineageReferences::imported($run)
            ? $trustedParentReference
            : ChildRunHistory::parentReferenceForRun($run);

        $continuedMemo = AvroValueJsonProjection::project($continuedRun->typedMemos());
        $continuedSearchAttributes = $continuedRun->typedSearchAttributes();

        WorkflowHistoryEvent::record($continuedRun, HistoryEventType::StartAccepted, [
            'workflow_command_id' => $startCommand->id,
            'workflow_instance_id' => $continuedRun->workflow_instance_id,
            'workflow_run_id' => $continuedRun->id,
            'workflow_class' => $continuedRun->workflow_class,
            'workflow_type' => $continuedRun->workflow_type,
            'business_key' => $continuedRun->business_key,
            'visibility_labels' => $continuedRun->visibility_labels,
            'memo' => $continuedMemo,
            'search_attributes' => $continuedSearchAttributes,
            'outcome' => $startCommand->outcome?->value,
        ], null, $startCommand);

        WorkflowHistoryEvent::record($continuedRun, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $continuedRun->workflow_class,
            'workflow_type' => $continuedRun->workflow_type,
            'workflow_instance_id' => $continuedRun->workflow_instance_id,
            'workflow_run_id' => $continuedRun->id,
            'workflow_command_id' => $startCommand->id,
            'business_key' => $continuedRun->business_key,
            'visibility_labels' => $continuedRun->visibility_labels,
            'memo' => $continuedMemo,
            'search_attributes' => $continuedSearchAttributes,
            'workflow_definition_fingerprint' => $fingerprint,
            ...(($timeoutCleanup = TimeoutCleanup::startedPayload(
                $timeoutCleanupAllowance,
                $executionDeadlineAt,
                $runDeadlineAt,
            )) === null ? [] : [
                TimeoutCleanup::STARTED_KEY => $timeoutCleanup,
            ]),
            'continued_from_run_id' => $run->id,
            ...($buildTransition === null ? [] : [
                ContinueAsNewBuildTransition::KEY => $buildTransition,
            ]),
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'declared_queries' => $commandContract['queries'],
            'declared_query_contracts' => $commandContract['query_contracts'],
            'declared_signals' => $commandContract['signals'],
            'declared_signal_contracts' => $commandContract['signal_contracts'],
            'declared_updates' => $commandContract['updates'],
            'declared_update_contracts' => $commandContract['update_contracts'],
            'declared_entry_method' => $commandContract['entry_method'],
            'declared_entry_mode' => $commandContract['entry_mode'],
            'declared_entry_declaring_class' => $commandContract['entry_declaring_class'],
            'parent_workflow_instance_id' => $parentReference['parent_workflow_instance_id'] ?? null,
            'parent_workflow_run_id' => $parentReference['parent_workflow_run_id'] ?? null,
            'parent_sequence' => $parentReference['parent_sequence'] ?? null,
        ], null, $startCommand);

        // .github#243: a scheduled run's continuation is the same scheduled
        // execution, so it keeps the schedule origin. The successor records the
        // predecessor's ScheduleTriggered unchanged right after its start, as
        // native Server does (server#1143).
        $scheduleOrigin = $run->historyEvents()
            ->where('event_type', HistoryEventType::ScheduleTriggered->value)
            ->orderBy('sequence')
            ->first();

        if ($scheduleOrigin !== null && is_array($scheduleOrigin->payload)) {
            WorkflowHistoryEvent::record($continuedRun, HistoryEventType::ScheduleTriggered, $scheduleOrigin->payload);
        }

        ContinuedRunMessageHandoff::closePredecessor(
            $run,
            $continuedRun,
            $task,
            $sequence,
            $link->id,
            $now,
            $buildTransition
        );

        WorkflowTaskTurns::advance($run, $task);

        /** @var WorkflowTask $continuedTask */
        $continuedTask = WorkflowTask::query()->create([
            'workflow_run_id' => $continuedRun->id,
            'namespace' => $continuedRun->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $now,
            'payload' => $promoted === null ? [] : [
                TaskCompatibility::REQUIRE_CURRENT_BUILD => true,
            ],
            'connection' => $continuedRun->connection,
            'queue' => $continuedRun->queue,
            'compatibility' => $continuedRun->compatibility,
        ]);

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        LifecycleEventDispatcher::workflowStarted($continuedRun);

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
        foreach (array_keys($parentRunsToProject) as $parentRunId) {
            /** @var WorkflowRun|null $parentRun */
            $parentRun = WorkflowRun::query()->find($parentRunId);

            if (! $parentRun instanceof WorkflowRun) {
                continue;
            }

            $this->projectRun(
                $parentRun->fresh([
                    'instance',
                    'tasks',
                    'activityExecutions',
                    'timers',
                    'failures',
                    'historyEvents',
                    'childLinks.childRun.instance.currentRun',
                    'childLinks.childRun.failures',
                    'childLinks.childRun.historyEvents',
                ])
            );
        }
        $this->projectRun(
            $continuedRun->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );

        return $continuedTask;
    }

    private function finishCooperativeCancellation(
        WorkflowRun $run,
        WorkflowTask $task,
        string $reason,
        bool $advanceTurn = false,
    ): void {
        $commandId = $run->cancellation_request_command_id;
        if (! is_string($commandId)) {
            throw new LogicException('Cooperative cancellation has no request command.');
        }

        // Deadline-triggered cleanup (#863) always ends timed out; the cleanup
        // outcome is reported beside it.
        if (CooperativeCancellationDelivery::context($run)?->isTimeout() === true) {
            $expired = $run->cancellation_deadline_at !== null && now()
                ->gte($run->cancellation_deadline_at);
            $this->timeoutRun($run, $task, TimeoutCleanup::outcome($run, $expired ? 'expired' : 'completed'));
            if ($advanceTurn) {
                WorkflowTaskTurns::advance($run, $task);
            }

            return;
        }

        // The caller holds the run lock; acquiring the instance lock here would invert command lock order.
        $preservedActivityIds = $run->activityExecutions
            ->filter(static fn (ActivityExecution $execution): bool => in_array(
                $execution->status,
                [ActivityStatus::Pending, ActivityStatus::Running],
                true
            ) && ActivityAbandonment::allows($run, $execution))
            ->pluck('id')
            ->all();
        $openTasks = $run->tasks
            ->filter(static fn (WorkflowTask $candidate): bool => in_array(
                $candidate->status,
                [TaskStatus::Ready, TaskStatus::Leased],
                true,
            ) && ! ($candidate->task_type === TaskType::Activity
                && in_array($candidate->payload['activity_execution_id'] ?? null, $preservedActivityIds, true)));
        $tasksByActivityExecutionId = $openTasks
            ->filter(static fn (WorkflowTask $candidate): bool => is_string(
                $candidate->payload['activity_execution_id'] ?? null
            ))
            ->keyBy(static fn (WorkflowTask $candidate): string => $candidate->payload['activity_execution_id']);

        foreach ($openTasks as $openTask) {
            $openTask->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
        }

        foreach ($run->activityExecutions as $execution) {
            if (in_array($execution->id, $preservedActivityIds, true)
                || ! in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
                continue;
            }

            /** @var WorkflowTask|null $activityTask */
            $activityTask = $tasksByActivityExecutionId->get($execution->id);
            ActivityCancellation::record($run, $execution, $activityTask, $commandId);
        }

        foreach ($run->timers as $timer) {
            if ($timer->status !== TimerStatus::Pending) {
                continue;
            }

            $timer->forceFill([
                'status' => TimerStatus::Cancelled,
            ])->save();
            TimerCancellation::record($run, $timer, $task, $commandId);
        }

        $closedAt = now();
        $delivery = CooperativeCancellationDelivery::recorded($run);
        $deadlineExpired = $run->cancellation_deadline_at !== null
            && $closedAt->gte($run->cancellation_deadline_at);
        if ($deadlineExpired) {
            $reason = 'Cooperative cancellation cleanup deadline expired.';
        }
        $deliveryMatches = $delivery !== null
            && $delivery->workflow_command_id === $commandId
            && ($delivery->payload['workflow_command_id'] ?? null) === $commandId
            && is_int($delivery->payload['sequence'] ?? null)
            && $run->cancellation_delivery_sequence === $delivery->payload['sequence'];
        $cleanupOutcome = $deadlineExpired ? 'deadline_expired'
            : ($deliveryMatches ? 'completed'
                : ($delivery === null && $run->cancellation_delivery_sequence === null ? 'not_delivered' : 'unavailable'));
        $message = sprintf('Workflow cancelled: %s', $reason);
        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->create([
            'workflow_run_id' => $run->id,
            'source_kind' => 'workflow_run',
            'source_id' => $run->id,
            'propagation_kind' => 'cancelled',
            'failure_category' => FailureCategory::Cancelled->value,
            'handled' => false,
            'exception_class' => 'Workflow\\V2\\Exceptions\\WorkflowCancelledException',
            'message' => $message,
            'file' => '',
            'line' => 0,
            'trace_preview' => '',
        ]);

        $run->forceFill([
            'status' => RunStatus::Cancelled,
            'closed_reason' => 'cancelled',
            'closed_at' => $closedAt,
            'last_progress_at' => $closedAt,
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowCancelled, [
            'workflow_command_id' => $commandId,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'failure_id' => $failure->id,
            'failure_category' => FailureCategory::Cancelled->value,
            'closed_reason' => 'cancelled',
            'exception_class' => $failure->exception_class,
            'message' => $message,
            'reason' => $reason,
            'cancellation_cleanup' => [
                'request_id' => $commandId,
                'outcome' => $cleanupOutcome,
                'cleanup_deadline_at' => $run->cancellation_deadline_at?->toISOString(),
                'delivery_history_event_id' => $deliveryMatches ? $delivery->id : null,
                'delivery_sequence' => $deliveryMatches ? $delivery->payload['sequence'] : null,
                'finished_at' => $closedAt->toISOString(),
            ],
        ], $task, $commandId);

        PendingUpdateCloser::closeForTerminalRun($run, $task);
        if ($advanceTurn) {
            WorkflowTaskTurns::advance($run, $task);
        }

        ParentClosePolicyEnforcer::enforce($run);
        $this->dispatchParentResumeTasks($run);
        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
        LifecycleEventDispatcher::workflowCancelled($run, CooperativeCancellationDelivery::context($run)?->reason);
    }

    private function completeRun(WorkflowRun $run, WorkflowTask $task, mixed $result): void
    {
        if (is_string($run->cancellation_request_command_id)) {
            $this->finishCooperativeCancellation($run, $task, 'Cooperative cancellation completed.', advanceTurn: true);

            return;
        }

        // An update accepted while this task ran gets a delivery turn before
        // the run closes, instead of being failed by the close (#890). The
        // next task replays the run and applies it. Updates accepted before
        // that task's lease, including its own, do not defer it again.
        if (PendingMessageTask::hasUpdateAcceptedDuringTask($run, $task)) {
            $this->markRunWaiting($run, $task);

            return;
        }

        $outputCodec = is_string($run->payload_codec) && $run->payload_codec !== ''
            ? $run->payload_codec
            : CodecRegistry::defaultCodec();
        $serializedOutput = RunPayloadProtection::seal(
            RunPayloadProtection::version($run),
            $run->namespace,
            $outputCodec,
            'workflow_result',
            $result,
        );
        $this->logApproachingLimit(
            StructuralLimits::warnApproachingPayloadSize($serializedOutput),
            $run,
            [
                'payload_site' => 'workflow_output',
            ],
        );
        $storedOutput = ExternalPayloads::externalizeForNamespace(
            $serializedOutput,
            $outputCodec,
            is_string($run->namespace) ? $run->namespace : null,
        );
        StructuralLimits::guardPayloadSize($storedOutput);

        $abandonedActivities = ClosingRunOpenWork::settle($run, $task);

        $run->forceFill([
            'status' => RunStatus::Completed,
            'closed_reason' => 'completed',
            'output' => $storedOutput,
            'output_payload_codec' => $outputCodec,
            'closed_at' => now(),
            'last_progress_at' => now(),
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowCompleted, [
            'output' => ExternalPayloads::historyValue(
                $run->output,
                $outputCodec,
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'payload_codec' => $outputCodec,
            ...($abandonedActivities === [] ? [] : [
                ClosingRunOpenWork::ABANDONED_ACTIVITIES => $abandonedActivities,
            ]),
        ], $task);

        PendingUpdateCloser::closeForTerminalRun($run, $task);

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        WorkflowTaskTurns::advance($run, $task);

        LifecycleEventDispatcher::workflowCompleted($run);

        ParentClosePolicyEnforcer::enforce($run);

        $this->dispatchParentResumeTasks($run);

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function recordWorkflowStartCommand(
        WorkflowRun $sourceRun,
        int $sourceSequence,
        WorkflowInstance $targetInstance,
        WorkflowRun $targetRun,
        array $arguments,
        mixed $recordedAt,
        ?string $childCallId = null,
        ?int $commandSequence = null,
    ): WorkflowCommand {
        $context = CommandContext::workflow(
            $sourceRun->workflow_instance_id,
            $sourceRun->id,
            $sourceSequence,
            $childCallId,
        );
        $protectionVersion = RunPayloadProtection::version($targetRun);
        if ($protectionVersion !== null) {
            $startCommandCodec = $targetRun->payload_codec ?? 'avro';
            $startCommandPayload = $targetRun->arguments
                ?? throw new PayloadProtectionException('payload_protection_required');
            $context = $context->with([
                'payload_protection_version' => $protectionVersion,
            ]);
        } else {
            $startCommandCodec = Serializer::chooseCodecForData(
                $sourceRun->payload_codec ?? CodecRegistry::defaultCodec(),
                $arguments,
            );
            $startCommandPayload = ExternalPayloads::externalizeForNamespace(
                Serializer::serializeWithCodec($startCommandCodec, $arguments),
                $startCommandCodec,
                is_string($targetRun->namespace) ? $targetRun->namespace : null,
            );
        }

        /** @var WorkflowCommand $command */
        $command = WorkflowCommand::record(
            $targetInstance,
            $targetRun,
            array_merge(
                $context->attributes(),
                [
                    'command_type' => CommandType::Start->value,
                    'target_scope' => 'instance',
                    'status' => CommandStatus::Accepted->value,
                    'outcome' => CommandOutcome::StartedNew->value,
                    'payload_codec' => $startCommandCodec,
                    'payload' => $startCommandPayload,
                    'accepted_at' => $recordedAt,
                    'applied_at' => $recordedAt,
                    'created_at' => $recordedAt,
                    'updated_at' => $recordedAt,
                ],
                $commandSequence === null ? [] : [
                    'command_sequence' => $commandSequence,
                ],
            ),
        );

        return $command;
    }

    private function deadlineExpired(WorkflowRun $run): bool
    {
        $now = now();

        if ($run->execution_deadline_at !== null && $now->gte($run->execution_deadline_at)) {
            return true;
        }

        if ($run->run_deadline_at !== null && $now->gte($run->run_deadline_at)) {
            return true;
        }

        return false;
    }

    /**
     * @param array<string, mixed>|null $timeoutCleanup The cleanup outcome when
     *        deadline-triggered cleanup (#863) ran first; its timeout kind wins.
     */
    private function timeoutRun(
        WorkflowRun $run,
        WorkflowTask $task,
        ?array $timeoutCleanup = null,
        ?DeadlineCloseBudget $cascadeBudget = null,
    ): void {
        $now = now();

        // Every deadline boundary, including task completion, preserves the
        // cleanup outcome. The watchdog is only one way to notice expiry.
        if ($timeoutCleanup === null && (CooperativeCancellationDelivery::context($run)?->isTimeout() === true
            || ($run->timeout_cleanup_work_deadline_at !== null && $run->cancellation_request_command_id === null))) {
            $timeoutCleanup = TimeoutCleanup::outcome($run, 'expired');
        }

        $cleanupKind = $timeoutCleanup['timeout_kind'] ?? null;
        $executionTimedOut = $cleanupKind !== null
            ? $cleanupKind === 'execution'
            : ($run->execution_deadline_at !== null && $now->gte($run->execution_deadline_at));
        $exception = $executionTimedOut
            ? WorkflowTimeoutException::executionTimeout($run->execution_deadline_at->toIso8601String())
            : WorkflowTimeoutException::runTimeout($run->run_deadline_at->toIso8601String());

        $timeoutKind = $exception->timeoutKind;
        $message = $exception->getMessage();
        $cleanupSummary = TimeoutCleanup::summary($timeoutCleanup);
        if ($cleanupSummary !== null) {
            // The failure row's message is what describe, the export and the
            // failure list show (#863).
            $message .= ' ' . $cleanupSummary;
        }
        $exceptionClass = WorkflowTimeoutException::class;

        $abandonedActivities = $timeoutCleanup !== null ? ClosingRunOpenWork::settle($run, $task) : [];
        $preservedActivityIds = array_column($abandonedActivities, 'activity_execution_id');
        if ($timeoutCleanup !== null) {
            $run->load(['tasks', 'activityExecutions', 'timers']);
        }

        // Cancel all open tasks except the current one.
        $openTasks = $run->tasks
            ->filter(
                static fn (WorkflowTask $t): bool => in_array($t->status, [TaskStatus::Ready, TaskStatus::Leased], true)
                && $t->id !== $task->id
                && ! ($t->task_type === TaskType::Activity
                    && in_array($t->payload['activity_execution_id'] ?? null, $preservedActivityIds, true))
            );

        foreach ($openTasks as $openTask) {
            $openTask->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
        }

        // Cancel open activity executions with history events.
        $tasksByActivityExecutionId = $openTasks
            ->filter(static fn (WorkflowTask $t): bool => is_string($t->payload['activity_execution_id'] ?? null))
            ->keyBy(static fn (WorkflowTask $t): string => $t->payload['activity_execution_id']);

        $openActivityExecutions = $run->activityExecutions
            ->filter(
                static fn (ActivityExecution $e): bool => in_array($e->status, [
                    ActivityStatus::Pending,
                    ActivityStatus::Running,
                ], true) && ! in_array($e->id, $preservedActivityIds, true)
            );

        foreach ($openActivityExecutions as $execution) {
            $execution->forceFill([
                'status' => ActivityStatus::Cancelled,
                'closed_at' => $execution->closed_at ?? $now,
            ])->save();

            /** @var WorkflowTask|null $activityTask */
            $activityTask = $tasksByActivityExecutionId->get($execution->id);

            ActivityCancellation::record($run, $execution, $activityTask);
        }

        // Cancel open timers with history events.
        $openTimers = $run->timers
            ->filter(static fn (WorkflowTimer $t): bool => $t->status === TimerStatus::Pending);

        foreach ($openTimers as $timer) {
            $timer->forceFill([
                'status' => TimerStatus::Cancelled,
            ])->save();

            TimerCancellation::record($run, $timer);
        }

        // Record failure row.
        $failureCategory = FailureCategory::Timeout;

        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->create([
            'workflow_run_id' => $run->id,
            'source_kind' => 'workflow_run',
            'source_id' => $run->id,
            'propagation_kind' => 'timeout',
            'failure_category' => $failureCategory->value,
            'handled' => false,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'file' => '',
            'line' => 0,
            'trace_preview' => '',
        ]);

        // Close the run.
        $run->forceFill([
            'status' => RunStatus::Failed,
            'closed_reason' => 'timed_out',
            'closed_at' => $now,
            'last_progress_at' => $now,
        ])->save();

        // Record terminal history event.
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowTimedOut, [
            'failure_id' => $failure->id,
            'timeout_kind' => $timeoutKind,
            'failure_category' => $failureCategory->value,
            'message' => $message,
            'exception_class' => $exceptionClass,
            'execution_deadline_at' => $run->execution_deadline_at?->toIso8601String(),
            'run_deadline_at' => $run->run_deadline_at?->toIso8601String(),
            ...($timeoutCleanup === null ? [] : [
                TimeoutCleanup::STARTED_KEY => $timeoutCleanup,
            ]),
            ...($abandonedActivities === [] ? [] : [
                ClosingRunOpenWork::ABANDONED_ACTIVITIES => $abandonedActivities,
            ]),
            ...($timeoutCleanup === null && is_string($run->cancellation_request_command_id) ? [
                'cancellation_cleanup' => [
                    'request_id' => $run->cancellation_request_command_id,
                    'outcome' => 'preempted',
                    'cleanup_deadline_at' => $run->cancellation_deadline_at?->toISOString(),
                    'finished_at' => $now->toISOString(),
                ],
            ] : []),
        ], $task);

        // A bounded close (#1116) fails the accepted updates that fit what is
        // left of its budget and acts on children only once none is left.
        $updatesClosed = PendingUpdateCloser::closeForTerminalRun(
            $run,
            $task,
            $cascadeBudget?->room(DeadlineCloseBudget::UPDATE),
        );
        $cascadeBudget?->charge(DeadlineCloseBudget::UPDATE, $updatesClosed);
        $updatesLeft = $cascadeBudget !== null && PendingUpdateCloser::hasAccepted($run);

        // Mark current task completed.
        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        // Dispatch lifecycle events.
        LifecycleEventDispatcher::workflowFailed($run, $exceptionClass, $message);
        LifecycleEventDispatcher::failureRecorded(
            $run,
            (string) $failure->id,
            'workflow_run',
            $run->id,
            $exceptionClass,
            $message,
        );

        // Apply parent-close policy to open children.
        $childrenSettled = true;
        if (! $updatesLeft) {
            ParentClosePolicyEnforcer::enforce($run, $cascadeBudget, $childrenSettled);
        }
        if ($updatesLeft || ! $childrenSettled) {
            // The run reads Failed; the watchdog continues the cascade from
            // the held closing task.
            DeadlineCloseSettlement::hold($task);
        }

        // Notify parent workflows and project summary.
        $this->dispatchParentResumeTasks($run);

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function failRun(
        WorkflowRun $run,
        WorkflowTask $task,
        Throwable $throwable,
        string $sourceKind,
        string $sourceId,
        ?int $failedStepSequence = null,
        bool $advanceTurn = true,
    ): void {
        if ($throwable instanceof WorkflowCancellationRequestedException
            && is_string($run->cancellation_request_command_id)) {
            $this->finishCooperativeCancellation($run, $task, 'Cooperative cancellation completed.', $advanceTurn);

            return;
        }

        if ($run->status === RunStatus::Completed && $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)->exists()) {
            // Completion side effects failed, not workflow code. Roll back this task attempt.
            throw $throwable;
        }

        $includeFailureDetails = RunPayloadProtection::version($run) === null;
        if (ExecutionTracing::enabled()) {
            ExecutionTracing::recordFailure($throwable);
        }

        if ($throwable instanceof UnresolvedWorkflowFailureException) {
            $this->blockReplayUntilFailureCanBeRestored($run, $task, $throwable);

            return;
        }

        if ($throwable instanceof ActivityRetryPolicyMismatchException) {
            $this->blockReplayUntilCompatibleActivityRetryPolicy($run, $task, $throwable);

            return;
        }

        if ($throwable instanceof ConditionWaitDefinitionMismatchException) {
            $this->blockReplayUntilCompatibleConditionWaitDefinition($run, $task, $throwable);

            return;
        }

        if ($throwable instanceof HistoryEventShapeMismatchException) {
            ($this->dispatchedExecutions[$task] ?? null)?->recordMismatchSource($throwable);
            $this->blockReplayUntilCompatibleHistoryShape($run, $task, $throwable);

            return;
        }

        if ($throwable instanceof VersionRangeMismatchException) {
            $this->blockReplayUntilCompatibleVersionRange($run, $task, $throwable);

            return;
        }

        if (is_string($run->cancellation_request_command_id)
            && ! $throwable instanceof WorkflowCancellationRequestedException
            && CooperativeCancellationDelivery::context($run)?->isTimeout() === true) {
            // Timeout cleanup threw: the run is still timed out; the cleanup
            // failure is recorded and linked (#863).
            /** @var WorkflowFailure $cleanupFailure */
            $cleanupFailure = WorkflowFailure::query()->create(array_merge(
                FailureFactory::make($throwable, $includeFailureDetails),
                [
                    'workflow_run_id' => $run->id,
                    'source_kind' => $sourceKind,
                    'source_id' => $sourceId,
                    'propagation_kind' => 'timeout_cleanup',
                    'failure_category' => FailureFactory::classify('terminal', $sourceKind, $throwable)->value,
                    'non_retryable' => true,
                    'handled' => false,
                ],
            ));
            $this->timeoutRun($run, $task, TimeoutCleanup::outcome($run, 'failed', (string) $cleanupFailure->id));
            if ($advanceTurn) {
                WorkflowTaskTurns::advance($run, $task);
            }

            return;
        }

        $failureCategory = FailureFactory::classify('terminal', $sourceKind, $throwable);
        $nonRetryable = FailureFactory::isNonRetryable($throwable);

        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->create(array_merge(
            FailureFactory::make($throwable, $includeFailureDetails),
            [
                'workflow_run_id' => $run->id,
                'source_kind' => $sourceKind,
                'source_id' => $sourceId,
                'propagation_kind' => 'terminal',
                'failure_category' => $failureCategory->value,
                'non_retryable' => $nonRetryable,
                'handled' => false,
            ],
        ));

        $abandonedActivities = ClosingRunOpenWork::settle($run, $task);

        $run->forceFill([
            'status' => RunStatus::Failed,
            'closed_reason' => 'failed',
            'closed_at' => now(),
            'last_progress_at' => now(),
        ])->save();

        $exceptionPayload = FailureFactory::payload($throwable, $includeFailureDetails);

        $failedEventPayload = [
            'failure_id' => $failure->id,
            'source_kind' => $sourceKind,
            'source_id' => $sourceId,
            'failure_category' => $failureCategory->value,
            'non_retryable' => $nonRetryable,
            'exception_type' => $exceptionPayload['type'] ?? null,
            'exception_class' => $failure->exception_class,
            'message' => $failure->message,
            'exception' => $exceptionPayload,
        ];

        if ($failedStepSequence !== null) {
            $failedEventPayload['failed_step_sequence'] = $failedStepSequence;
            $failedEventPayload['failed_step_kind'] = 'activity';
        } elseif (
            $sourceKind === 'workflow_run'
            && $this->taskWorkflow instanceof Workflow
            && $this->taskWorkflow->run->id === $run->id
        ) {
            // Workflow code threw, or a structural limit stopped it, before its
            // next step. Redrive validates the earlier steps before resuming here.
            $failedEventPayload['failed_step_sequence'] = $this->taskWorkflow->executionCursor();
            $failedEventPayload['failed_step_kind'] = $throwable instanceof StructuralLimitExceededException
                ? 'structural_limit'
                : 'workflow_code';
        }

        if ($throwable instanceof StructuralLimitExceededException) {
            try {
                $failedEventPayload['structural_limit_kind'] = $throwable->limitKind->value;
                $failedEventPayload['structural_limit_value'] = $throwable->currentValue;
                $failedEventPayload['structural_limit_configured'] = $throwable->configuredLimit;
                if ($throwable->limitName !== null) {
                    $failedEventPayload['structural_limit_name'] = $throwable->limitName;
                }
            } catch (\Error) {
                // Restored structural-limit exceptions from older history can
                // be catchable without their readonly metadata initialized.
            }
        }

        if ($abandonedActivities !== []) {
            $failedEventPayload[ClosingRunOpenWork::ABANDONED_ACTIVITIES] = $abandonedActivities;
        }

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowFailed, $failedEventPayload, $task);

        PendingUpdateCloser::closeForTerminalRun($run, $task);

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'lease_expires_at' => null,
        ])->save();

        if ($advanceTurn) {
            WorkflowTaskTurns::advance($run, $task);
        }

        LifecycleEventDispatcher::workflowFailed($run, $failure->exception_class, $failure->message);
        LifecycleEventDispatcher::failureRecorded(
            $run,
            (string) $failure->id,
            $sourceKind,
            $sourceId,
            $failure->exception_class,
            $failure->message,
        );

        ParentClosePolicyEnforcer::enforce($run);

        $this->dispatchParentResumeTasks($run);

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function ensureStepHistoryCompatible(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $expectedShape,
        array $expectedDetails = [],
    ): bool {
        try {
            WorkflowStepHistory::assertCompatible($run, $sequence, $expectedShape, $expectedDetails);

            return true;
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);

            return false;
        }
    }

    /**
     * @param list<array<string, mixed>> $leafDescriptors
     */
    private function ensureParallelGroupHistoryCompatible(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        array $leafDescriptors,
    ): bool {
        try {
            WorkflowStepHistory::assertParallelGroupCompatible($run, $sequence, $leafDescriptors);

            return true;
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);

            return false;
        }
    }

    private function ensureTypedStepHistoryRecorded(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $expectedShape,
    ): bool {
        try {
            WorkflowStepHistory::assertTypedHistoryRecorded($run, $sequence, $expectedShape);

            return true;
        } catch (Throwable $throwable) {
            $this->failRun($run, $task, $throwable, 'workflow_run', $run->id);

            return false;
        }
    }

    private function blockReplayUntilCompatibleActivityRetryPolicy(
        WorkflowRun $run,
        WorkflowTask $task,
        ActivityRetryPolicyMismatchException $throwable,
    ): void {
        $payload = is_array($task->payload) ? $task->payload : [];
        $payload['replay_blocked'] = true;
        $payload['replay_blocked_reason'] = 'activity_retry_policy_mismatch';
        $payload['replay_blocked_workflow_sequence'] = $throwable->workflowSequence;
        $payload['replay_blocked_policy_field'] = $throwable->policyField;
        $task->forceFill([
            'status' => TaskStatus::Failed,
            'payload' => $payload,
            'last_error' => $throwable->getMessage(),
            'lease_expires_at' => null,
        ])->save();
        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function blockReplayUntilCompatibleVersionRange(
        WorkflowRun $run,
        WorkflowTask $task,
        VersionRangeMismatchException $throwable,
    ): void {
        $payload = is_array($task->payload) ? $task->payload : [];
        $payload['replay_blocked'] = true;
        $payload['replay_blocked_reason'] = 'version_marker_incompatible_range';
        $payload['replay_blocked_workflow_sequence'] = $throwable->workflowSequence;
        $payload['replay_blocked_change_id'] = $throwable->changeId;
        $payload['replay_blocked_recorded_version'] = $throwable->recordedVersion;
        $payload['replay_blocked_min_supported'] = $throwable->minSupported;
        $payload['replay_blocked_max_supported'] = $throwable->maxSupported;

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'payload' => $payload,
            'last_error' => $throwable->getMessage(),
            'lease_expires_at' => null,
        ])->save();

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function blockReplayUntilFailureCanBeRestored(
        WorkflowRun $run,
        WorkflowTask $task,
        UnresolvedWorkflowFailureException $throwable,
    ): void {
        $payload = is_array($task->payload) ? $task->payload : [];
        $payload['replay_blocked'] = true;
        $payload['replay_blocked_reason'] = 'failure_resolution';
        $payload['replay_blocked_exception_class'] = $throwable->originalExceptionClass();
        $payload['replay_blocked_exception_type'] = $throwable->exceptionType();
        $payload['replay_blocked_resolution_source'] = $throwable->resolutionSource();
        $payload['replay_blocked_resolution_error'] = $throwable->resolutionError();

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'payload' => $payload,
            'last_error' => $throwable->getMessage(),
            'lease_expires_at' => null,
        ])->save();

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function blockReplayUntilCompatibleConditionWaitDefinition(
        WorkflowRun $run,
        WorkflowTask $task,
        ConditionWaitDefinitionMismatchException $throwable,
    ): void {
        $payload = is_array($task->payload) ? $task->payload : [];
        $payload['replay_blocked'] = true;
        $payload['replay_blocked_reason'] = 'condition_wait_definition_mismatch';
        $payload['replay_blocked_workflow_sequence'] = $throwable->workflowSequence;
        $payload['replay_blocked_condition_wait_id'] = ConditionWaits::waitIdForSequence(
            $run,
            $throwable->workflowSequence,
        );
        $payload['replay_blocked_recorded_condition_key'] = $throwable->recordedConditionKey;
        $payload['replay_blocked_current_condition_key'] = $throwable->currentConditionKey;
        $payload['replay_blocked_recorded_condition_definition_fingerprint'] = $throwable->recordedConditionDefinitionFingerprint;
        $payload['replay_blocked_current_condition_definition_fingerprint'] = $throwable->currentConditionDefinitionFingerprint;

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'payload' => $payload,
            'last_error' => $throwable->getMessage(),
            'lease_expires_at' => null,
        ])->save();

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function blockReplayUntilCompatibleEntryArguments(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowEntryArgumentsMismatchException $exception,
    ): void {
        $payload = is_array($task->payload) ? $task->payload : [];
        $payload['replay_blocked'] = true;
        $payload['replay_blocked_reason'] = 'workflow_entry_arguments_mismatch';
        $payload['replay_blocked_workflow_type'] = $exception->workflowType;
        $payload['replay_blocked_entry_method'] = $exception->entryMethod;
        $payload['replay_blocked_binding_reason'] = $exception->bindingReason;
        $payload['replay_blocked_parameter_name'] = $exception->parameterName;
        $payload['replay_blocked_expected_type'] = $exception->expectedType;
        $payload['replay_blocked_actual_type'] = $exception->actualType;
        $task->forceFill([
            'status' => TaskStatus::Failed,
            'payload' => $payload,
            'last_error' => $exception->getMessage(),
            'lease_expires_at' => null,
        ])->save();
        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    private function blockReplayUntilCompatibleHistoryShape(
        WorkflowRun $run,
        WorkflowTask $task,
        HistoryEventShapeMismatchException $throwable,
    ): void {
        $payload = is_array($task->payload) ? $task->payload : [];
        $payload['replay_blocked'] = true;
        $payload['replay_blocked_reason'] = 'history_shape_mismatch';
        $payload['replay_blocked_workflow_sequence'] = $throwable->workflowSequence;
        $payload['replay_blocked_expected_history_shape'] = $throwable->expectedHistoryShape;
        $payload['replay_blocked_recorded_event_types'] = $throwable->recordedEventTypes;
        $workflowSource = $throwable->workflowSource();
        if ($workflowSource !== null) {
            $payload['replay_blocked_workflow_source'] = $workflowSource;
        } else {
            unset($payload['replay_blocked_workflow_source']);
        }

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'payload' => $payload,
            'last_error' => $throwable->getMessage(),
            'lease_expires_at' => null,
        ])->save();

        $this->projectRun(
            $run->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function childFailureHandledPayload(WorkflowHistoryEvent $event): array
    {
        $payload = is_array($event->payload)
            ? $event->payload
            : [];

        $payload['source_kind'] = 'child_workflow_run';
        $payload['source_id'] = is_string($payload['child_workflow_run_id'] ?? null)
            ? $payload['child_workflow_run_id']
            : null;
        $payload['propagation_kind'] = 'child';

        return array_filter($payload, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $failurePayload
     */
    private function recordFailureHandled(
        WorkflowRun $run,
        WorkflowTask $task,
        ?string $failureId,
        int $workflowSequence,
        array $failurePayload = [],
    ): void {
        if ($failureId === null || $failureId === '') {
            return;
        }

        /** @var WorkflowFailure|null $failure */
        $failure = WorkflowFailure::query()
            ->whereKey($failureId)
            ->where('workflow_run_id', $run->id)
            ->first();

        if ($failure !== null && ! $failure->handled) {
            $failure->forceFill([
                'handled' => true,
            ])->save();
        }

        $alreadyRecorded = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::FailureHandled->value)
            ->get(['payload'])
            ->contains(static function (WorkflowHistoryEvent $event) use ($failureId): bool {
                return is_array($event->payload)
                    && ($event->payload['failure_id'] ?? null) === $failureId;
            });

        if ($alreadyRecorded) {
            return;
        }

        $exceptionPayload = is_array($failurePayload['exception'] ?? null)
            ? $failurePayload['exception']
            : [];
        $exceptionType = is_string($failurePayload['exception_type'] ?? null)
            ? $failurePayload['exception_type']
            : (is_string($exceptionPayload['type'] ?? null) ? $exceptionPayload['type'] : null);
        $failureCategory = self::resolveFailureHandledCategory($failure, $failurePayload);

        WorkflowHistoryEvent::record($run, HistoryEventType::FailureHandled, array_filter([
            'failure_id' => $failureId,
            'sequence' => $workflowSequence,
            'failure_category' => $failureCategory,
            'source_kind' => $failure?->source_kind
                ?? (is_string($failurePayload['source_kind'] ?? null) ? $failurePayload['source_kind'] : null),
            'source_id' => $failure?->source_id
                ?? (is_string($failurePayload['source_id'] ?? null) ? $failurePayload['source_id'] : null),
            'propagation_kind' => $failure?->propagation_kind
                ?? (is_string(
                    $failurePayload['propagation_kind'] ?? null
                ) ? $failurePayload['propagation_kind'] : null),
            'exception_class' => $failure?->exception_class
                ?? (is_string($failurePayload['exception_class'] ?? null) ? $failurePayload['exception_class'] : null),
            'exception_type' => $exceptionType,
            'message' => $failure?->message
                ?? (is_string($failurePayload['message'] ?? null) ? $failurePayload['message'] : null),
            'handled' => true,
        ], static fn (mixed $value): bool => $value !== null), $task);
    }

    /**
     * Resolve a canonical FailureCategory value for a FailureHandled event.
     *
     * The DB row is authoritative when available (it carries an enum-cast
     * value); fall back to the failurePayload (which carries the same string
     * for child propagation), then to the catch-all Application category so
     * downstream consumers can rely on the field being present and a member
     * of the FailureCategory enum.
     *
     * @param array<string, mixed> $failurePayload
     */
    private static function resolveFailureHandledCategory(
        ?WorkflowFailure $failure,
        array $failurePayload,
    ): string {
        $modelCategory = $failure?->failure_category;
        if ($modelCategory instanceof FailureCategory) {
            return $modelCategory->value;
        }

        $payloadCategory = $failurePayload['failure_category'] ?? null;
        if (is_string($payloadCategory) && FailureCategory::tryFrom($payloadCategory) !== null) {
            return $payloadCategory;
        }

        return FailureCategory::Application->value;
    }

    private function startChildRetryIfAvailable(
        WorkflowRun $parentRun,
        int $sequence,
        WorkflowRun $failedChildRun,
        bool $handedOver = false,
    ): ?WorkflowTask {
        return ChildRetryStart::start(
            $parentRun,
            $sequence,
            $failedChildRun,
            $handedOver,
            fn (WorkflowRun $retryRun) => $this->projectRun(
                $retryRun->fresh(['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents'])
            ),
        );
    }

    private function dispatchParentResumeTasks(WorkflowRun $childRun): void
    {
        $childRun->unsetRelation('historyEvents');
        $childRun->unsetRelation('failures');
        $childRun->load(['historyEvents', 'failures']);

        $parentLinks = WorkflowLink::query()
            ->where('child_workflow_run_id', $childRun->id)
            ->where('link_type', 'child_workflow')
            ->lockForUpdate()
            ->get();

        /** @var array<string, array{parent_workflow_instance_id: string, parent_workflow_run_id: string, parent_sequence: int|null, child_call_id?: string|null}> $parentReferences */
        $parentReferences = [];

        foreach ($parentLinks as $parentLink) {
            if (! is_string($parentLink->parent_workflow_run_id) || $parentLink->parent_workflow_run_id === '') {
                continue;
            }

            $parentSequence = self::intValue($parentLink->sequence);

            $parentReferences[$parentLink->parent_workflow_run_id] = [
                'parent_workflow_instance_id' => $parentLink->parent_workflow_instance_id,
                'parent_workflow_run_id' => $parentLink->parent_workflow_run_id,
                'parent_sequence' => $parentSequence
                    ?? ($parentReferences[$parentLink->parent_workflow_run_id]['parent_sequence'] ?? null),
            ];
        }

        if ($parentReferences === [] && ! ImportedLineageReferences::imported($childRun)) {
            $parentReference = ChildRunHistory::parentReferenceForRun($childRun);

            if ($parentReference !== null) {
                $parentReferences[$parentReference['parent_workflow_run_id']] = $parentReference;
            }
        }

        foreach ($parentReferences as $parentReference) {
            /** @var WorkflowRun|null $parentRun */
            $parentRun = WorkflowRun::query()
                ->where('namespace', $childRun->namespace)
                ->lockForUpdate()
                ->find($parentReference['parent_workflow_run_id']);

            if ($parentRun !== null
                && $parentRun->workflow_instance_id === $parentReference['parent_workflow_instance_id']
                && $parentRun->status->isTerminal()) {
                $handedOverSequence = $parentReference['parent_sequence'];
                if (is_int($handedOverSequence)
                    && ChildSupervision::prepareHandedOverRetry($parentRun, $handedOverSequence, $childRun)) {
                    $this->startChildRetryIfAvailable($parentRun, $handedOverSequence, $childRun, true);
                }

                continue;
            }

            if ($parentRun === null || $parentRun->workflow_instance_id !== $parentReference['parent_workflow_instance_id']
                || ! ImportedLineageReferences::allowsChild(
                    $parentRun,
                    $childRun,
                    $parentReference['parent_sequence'],
                    $parentReference['child_call_id'] ?? null,
                    true
                )
                || in_array($parentRun->status, [
                    RunStatus::Completed,
                    RunStatus::Failed,
                    RunStatus::Cancelled,
                    RunStatus::Terminated,
                ], true)) {
                continue;
            }

            $parentTaskPayload = [];

            if (is_int($parentReference['parent_sequence'])) {
                $sequence = $parentReference['parent_sequence'];

                if ($this->startChildRetryIfAvailable($parentRun, $sequence, $childRun) !== null) {
                    $this->projectParentAfterChildClosure($parentRun);

                    continue;
                }

                try {
                    [$resolutionEvent, $parallelMetadataPath] = ChildClosureParentState::recordResolution(
                        $parentRun,
                        $sequence,
                        $childRun,
                        $this->historyProjectionRole() instanceof DefaultHistoryProjectionRole,
                        fn (): WorkflowHistoryEvent => $this->recordChildResolution(
                            $parentRun,
                            null,
                            $sequence,
                            $childRun
                        ),
                    );
                } catch (HistoryEventShapeMismatchException) {
                    $this->projectParentAfterChildClosure($parentRun);

                    continue;
                }

                $parentTaskPayload = WorkflowTaskPayload::forChildResolution($resolutionEvent);
                $childStatus = ChildRunHistory::resolvedStatus($resolutionEvent, $childRun);

                if (
                    $parallelMetadataPath !== []
                    && $childStatus instanceof RunStatus
                    && ! ParallelChildGroup::shouldWakeParentOnChildClosure(
                        $parentRun,
                        $parallelMetadataPath,
                        $childStatus,
                        lockHistoryForUpdate: true,
                    )
                ) {
                    ChildResolutionProjectionContext::run(
                        $parentRun,
                        null,
                        $resolutionEvent,
                        fn () => $this->projectParentAfterChildClosure($parentRun, intermediateClosure: true),
                    );

                    continue;
                }

                if (
                    $parallelMetadataPath !== []
                    && ! $this->recordClosedParallelChildResolutions($parentRun, $parallelMetadataPath, $sequence)
                ) {
                    $this->projectParentAfterChildClosure($parentRun);

                    continue;
                }
            }

            $hasOpenWorkflowTask = WorkflowTask::query()
                ->where('workflow_run_id', $parentRun->id)
                ->where('task_type', TaskType::Workflow->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->exists();

            if ($hasOpenWorkflowTask) {
                continue;
            }

            /** @var WorkflowTask $parentTask */
            $parentTask = WorkflowTask::query()->create([
                'workflow_run_id' => $parentRun->id,
                'namespace' => $parentRun->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => $parentTaskPayload,
                'connection' => $parentRun->connection,
                'queue' => $parentRun->queue,
                'compatibility' => $parentRun->compatibility,
            ]);

            TaskDispatcher::dispatch($parentTask);

            $this->projectParentAfterChildClosure($parentRun);
        }
    }

    private function projectParentAfterChildClosure(
        WorkflowRun $parentRun,
        bool $intermediateClosure = false,
    ): void {
        $role = $this->historyProjectionRole();
        $relations = $intermediateClosure && $role instanceof DefaultHistoryProjectionRole
            ? [] : ChildClosureParentState::PROJECTION_RELATIONS;

        $role->projectRun($parentRun->fresh($relations) ?? $parentRun);
    }

    /**
     * @param list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }> $parallelMetadataPath
     */
    private function recordClosedParallelChildResolutions(
        WorkflowRun $parentRun,
        array $parallelMetadataPath,
        int $closingSequence,
    ): bool {
        foreach ($parallelMetadataPath as $metadata) {
            foreach (ParallelChildGroup::sequences($metadata) as $sequence) {
                if ($sequence === $closingSequence) {
                    continue;
                }

                if (ChildRunHistory::resolutionEventForSequence($parentRun, $sequence) !== null) {
                    continue;
                }

                $childRun = ChildRunHistory::childRunForSequence($parentRun, $sequence);

                if (! $childRun instanceof WorkflowRun) {
                    continue;
                }

                $childStatus = ChildRunHistory::resolvedStatus(null, $childRun);

                if (! $childStatus instanceof RunStatus || in_array($childStatus, [
                    RunStatus::Pending,
                    RunStatus::Running,
                    RunStatus::Waiting,
                ], true)) {
                    continue;
                }

                try {
                    WorkflowStepHistory::assertCompatible(
                        $parentRun,
                        $sequence,
                        WorkflowStepHistory::CHILD_WORKFLOW,
                    );
                    WorkflowStepHistory::assertTypedHistoryRecorded(
                        $parentRun,
                        $sequence,
                        WorkflowStepHistory::CHILD_WORKFLOW,
                    );
                } catch (HistoryEventShapeMismatchException) {
                    return false;
                }

                $this->recordChildResolution($parentRun, null, $sequence, $childRun);
                $parentRun->unsetRelation('historyEvents');
                $parentRun->load('historyEvents');
            }
        }

        return true;
    }

    private function activityResult(WorkflowHistoryEvent $event, ?WorkflowRun $run = null): mixed
    {
        ExecutionTracing::linkOutcome($run, $event);
        $serialized = ExternalPayloads::payloadBlob(
            $event->payload['result'] ?? null,
            $this->stringValue($event->payload['payload_codec'] ?? null) ?? $this->stringValue(
                $run?->payload_codec ?? null
            ),
            is_string($run?->namespace) ? $run->namespace : null,
        );

        $version = RunPayloadProtection::version($run);
        if ($version !== null) {
            return RunPayloadProtection::open(
                $version,
                $run->namespace,
                $this->stringValue($event->payload['payload_codec'] ?? null) ?? $run->payload_codec ?? 'avro',
                'activity_result',
                $serialized ?? throw new PayloadProtectionException('payload_protection_required'),
            );
        }

        if ($serialized === null) {
            return null;
        }

        $codec = $this->stringValue($event->payload['payload_codec'] ?? null);

        if ($codec !== null) {
            return Serializer::unserializeWithCodec($codec, $serialized);
        }

        return $this->unserializePayloadWithRun($serialized, $run);
    }

    private function sideEffectResult(WorkflowHistoryEvent $event, ?WorkflowRun $run = null): mixed
    {
        $serialized = ExternalPayloads::payloadBlob(
            $event->payload['result'] ?? null,
            $this->stringValue($event->payload['payload_codec'] ?? null) ?? $this->stringValue(
                $run?->payload_codec ?? null
            ),
            is_string($run?->namespace) ? $run->namespace : null,
        );

        $version = RunPayloadProtection::version($run);
        if ($version !== null) {
            if ($serialized === null) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            return RunPayloadProtection::open(
                $version,
                $run->namespace,
                $this->stringValue($event->payload['payload_codec'] ?? null) ?? $run->payload_codec ?? 'avro',
                'side_effect_result',
                $serialized,
            );
        }
        if ($serialized === null) {
            return null;
        }

        return $this->unserializePayloadWithRun($serialized, $run);
    }

    /**
     * Decode payload bytes using the run's pinned codec, treating an omitted
     * codec as Avro without inspecting the payload bytes.
     */
    private function unserializePayloadWithRun(string $serialized, ?WorkflowRun $run): mixed
    {
        $serialized = ExternalPayloads::resolveStoredPayload(
            $serialized,
            is_string($run?->payload_codec) ? $run->payload_codec : null,
            is_string($run?->namespace) ? $run->namespace : null,
        );

        if ($run !== null && is_string($run->payload_codec) && $run->payload_codec !== '') {
            return Serializer::unserializeWithCodec($run->payload_codec, $serialized);
        }

        return Serializer::unserializeWithCodec('avro', $serialized);
    }

    private function activityCompletionEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $this->firstActivityEventForSequence($run, 'completion', $sequence);

        ExecutionTracing::linkOutcome($run, $event);

        return $event;
    }

    private function activityOpenEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $this->firstActivityEventForSequence($run, 'open', $sequence);

        return $event;
    }

    /**
     * The first activity resolution or open event for one durable sequence,
     * in history order. Replaying a fan-out reads every member's events, so
     * the loaded history is indexed as far as each lookup needs instead of
     * scanned per member (#1231).
     *
     * @param 'completion'|'open' $kind
     */
    private function firstActivityEventForSequence(WorkflowRun $run, string $kind, int $sequence): mixed
    {
        $types = $kind === 'completion'
            ? [
                HistoryEventType::ActivityCompleted,
                HistoryEventType::ActivityFailed,
                HistoryEventType::ActivityCancelled,
                HistoryEventType::ActivityTimedOut,
            ]
            : [
                HistoryEventType::ActivityScheduled,
                HistoryEventType::ActivityStarted,
                HistoryEventType::ActivityHeartbeatRecorded,
                HistoryEventType::ActivityRetryScheduled,
            ];

        return HistoryEventIndex::find(
            $run->historyEvents,
            "activity-{$kind}-event-by-sequence",
            $sequence,
            static function (mixed $event) use ($kind, $types): array {
                if (! $event instanceof WorkflowHistoryEvent || ! in_array($event->event_type, $types, true)) {
                    return [];
                }

                $eventSequence = $event->payload['sequence'] ?? null;

                // The run's own close recorded this; the workflow never saw it (#1117).
                if (! is_int($eventSequence)
                    || ($kind === 'completion' && ClosingRunOpenWork::settledAtClose($event))) {
                    return [];
                }

                return [
                    $eventSequence => $event,
                ];
            },
        );
    }

    private function activityHistoryEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        return $this->activityCompletionEvent($run, $sequence)
            ?? $this->activityOpenEvent($run, $sequence);
    }

    private function sideEffectEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SideEffectRecorded
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function versionMarkerEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::VersionMarkerRecorded
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function recordSideEffect(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        SideEffectCall $sideEffectCall,
    ): WorkflowHistoryEvent {
        $result = ($sideEffectCall->callback)();
        $payloadCodec = is_string($run->payload_codec) && $run->payload_codec !== ''
            ? $run->payload_codec
            : CodecRegistry::defaultCodec();
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $storedResult = ExternalPayloads::externalizeForNamespace(
            RunPayloadProtection::seal(
                RunPayloadProtection::version($run),
                $namespace,
                $payloadCodec,
                'side_effect_result',
                $result,
            ),
            $payloadCodec,
            $namespace,
        );

        $event = WorkflowHistoryEvent::record(
            $run,
            HistoryEventType::SideEffectRecorded,
            [
                'sequence' => $sequence,
                'result' => ExternalPayloads::historyValue($storedResult, $payloadCodec, $namespace),
            ],
            $task,
        );

        $run->historyEvents->push($event);

        return $event;
    }

    private static function payloadCodecForUpdate(WorkflowUpdate $update, WorkflowRun $run): string
    {
        if (is_string($update->payload_codec) && $update->payload_codec !== '') {
            return $update->payload_codec;
        }

        if (is_string($run->payload_codec) && $run->payload_codec !== '') {
            return $run->payload_codec;
        }

        return CodecRegistry::defaultCodec();
    }

    private function recordVersionMarker(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        VersionCall $versionCall,
        int $version,
    ): WorkflowHistoryEvent {
        $event = WorkflowHistoryEvent::record(
            $run,
            HistoryEventType::VersionMarkerRecorded,
            [
                'sequence' => $sequence,
                'change_id' => $versionCall->changeId,
                'version' => $version,
                'min_supported' => $versionCall->minSupported,
                'max_supported' => $versionCall->maxSupported,
            ],
            $task,
        );

        $run->historyEvents->push($event);

        return $event;
    }

    private function searchAttributesUpsertedEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SearchAttributesUpserted
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function recordSearchAttributesUpserted(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        UpsertSearchAttributesCall $call,
    ): WorkflowHistoryEvent {
        $existing = $run->typedSearchAttributes();
        $merged = $existing;

        foreach ($call->attributes as $key => $value) {
            if ($value === null) {
                unset($merged[$key]);
            } else {
                $merged[$key] = $value;
            }
        }

        ksort($merged);
        $serializedSearchAttributes = json_encode($merged, JSON_THROW_ON_ERROR);
        $this->logApproachingLimit(
            StructuralLimits::warnApproachingSearchAttributeSize($serializedSearchAttributes),
            $run,
            [
                'payload_site' => 'search_attributes',
            ],
        );
        StructuralLimits::guardSearchAttributeMap($merged);

        $searchAttributeService = app(SearchAttributeUpsertService::class);
        $attributeTypes = SearchAttributeUpsertService::canonicalTypes($call);
        $searchAttributeService->upsert($run, $call, $sequence);
        $run->unsetRelation('searchAttributes');

        $event = WorkflowHistoryEvent::record(
            $run,
            HistoryEventType::SearchAttributesUpserted,
            [
                'sequence' => $sequence,
                'attributes' => $call->attributes,
                'attribute_types' => $attributeTypes,
                'merged' => $merged,
            ],
            $task,
        );

        $run->historyEvents->push($event);

        return $event;
    }

    private function memoUpsertedEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::MemoUpserted
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function recordMemoUpserted(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        UpsertMemoCall $call,
    ): WorkflowHistoryEvent {
        $existing = $run->typedMemos();

        $merged = $existing;

        foreach ($call->entries as $key => $value) {
            if ($value === null) {
                unset($merged[$key]);
            } else {
                $merged[$key] = $value;
            }
        }

        ksort($merged);

        $serializedMemo = MemoPayload::encodedMapBytes($merged);
        $this->logApproachingLimit(
            StructuralLimits::warnApproachingMemoSize($serializedMemo),
            $run,
            [
                'payload_site' => 'memo',
            ],
        );
        StructuralLimits::guardMemoMap($merged);

        $memoService = app(MemoUpsertService::class);
        $memoService->upsert($run, new UpsertMemosCall($call->entries), $sequence);
        $run->unsetRelation('memos');

        $event = WorkflowHistoryEvent::record(
            $run,
            HistoryEventType::MemoUpserted,
            [
                'sequence' => $sequence,
                'entries' => MemoPayload::mapEnvelope($call->entries),
                'merged' => MemoPayload::mapEnvelope($merged),
            ],
            $task,
        );

        $run->historyEvents->push($event);

        return $event;
    }

    /**
     * @param list<array{call: ActivityCall|ChildWorkflowCall|TimerCall|SignalCall|AwaitCall|AwaitWithTimeoutCall, offset: int, result_path: list<int>, group_path: list<array<string, int|string>>}> $leafDescriptors
     */
    private function parallelResolutionEvent(
        WorkflowRun $run,
        AllCall $group,
        int $baseSequence,
        array $leafDescriptors,
    ): ?WorkflowHistoryEvent {
        if ($group instanceof SelectCall) {
            $groupId = ParallelChildGroup::payloadForPath($leafDescriptors[0]['group_path'])[
                'parallel_group_path'
            ][0]['parallel_group_id'];

            return ParallelChildGroup::selectionResolution($run, $groupId);
        }

        if ($group->failurePolicy === AllCall::SETTLE) {
            return ParallelChildGroup::settlementEvent($run, $baseSequence, count($leafDescriptors));
        }

        $latest = null;
        $earliestFailure = null;
        $allResolved = true;

        foreach ($leafDescriptors as $descriptor) {
            $call = $descriptor['call'];
            $itemSequence = $baseSequence + $descriptor['offset'];
            $event = $this->waitResolutionEvent($run, $call, $itemSequence);

            if (! $event instanceof WorkflowHistoryEvent
                || ($group->failurePolicy !== null && ClosingRunOpenWork::settledAtClose($event))) {
                $allResolved = false;

                continue;
            }

            if ($latest === null || $event->sequence > $latest->sequence) {
                $latest = $event;
            }

            if (in_array($event->event_type, [
                HistoryEventType::ActivityFailed,
                HistoryEventType::ActivityCancelled,
                HistoryEventType::ActivityTimedOut,
                HistoryEventType::ChildRunFailed,
                HistoryEventType::ChildRunCancelled,
                HistoryEventType::ChildRunTerminated,
            ], true) && ($earliestFailure === null || $event->sequence < $earliestFailure->sequence)) {
                $earliestFailure = $event;
            }
        }

        return $earliestFailure ?? ($allResolved ? $latest : null);
    }

    private function waitResolutionEvent(
        WorkflowRun $run,
        ActivityCall|ChildWorkflowCall|TimerCall|SignalCall|AwaitCall|AwaitWithTimeoutCall $call,
        int $sequence,
    ): ?WorkflowHistoryEvent {
        return match (true) {
            $call instanceof ActivityCall => $this->activityCompletionEvent($run, $sequence),
            $call instanceof TimerCall => $this->timerFiredEvent($run, $sequence),
            $call instanceof AwaitCall, $call instanceof AwaitWithTimeoutCall => $this->conditionWaitResolutionEvent(
                $run,
                $sequence
            ),
            $call instanceof SignalCall => $this->appliedSignalEvent($run, $sequence, $call)
                ?? $this->signalTimeoutFiredEvent($run, $sequence, $call->name),
            default => ChildRunHistory::resolutionEventForSequence($run, $sequence),
        };
    }

    private function deliverCancellationAtCall(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $callKind,
        ?WorkflowHistoryEvent $completionEvent,
        WorkflowExecution $workflowExecution,
        ?AllCall $parallelCall = null,
        ?int $operationSequence = null,
        int $operationSequenceSpan = 1,
    ): CancellationDeliveryState {
        if (! is_string($run->cancellation_request_command_id)) {
            return CancellationDeliveryState::None;
        }

        if ($run->cancellation_delivery_sequence !== null) {
            return $run->cancellation_delivery_sequence === $sequence
                ? CancellationDeliveryState::Delivered : CancellationDeliveryState::None;
        }

        if (WorkflowFiberContext::cancellationShielded($workflowExecution->fiber())) {
            return CancellationDeliveryState::None;
        }

        /** @var WorkflowHistoryEvent|null $requested */
        $requested = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type
                === HistoryEventType::CooperativeCancellationRequested
                && $event->workflow_command_id === $run->cancellation_request_command_id,
        );

        if (! $requested instanceof WorkflowHistoryEvent) {
            throw new LogicException('Cooperative cancellation request has no matching history event.');
        }

        if ($completionEvent instanceof WorkflowHistoryEvent && $completionEvent->sequence < $requested->sequence) {
            return CancellationDeliveryState::None;
        }

        $waitingBoundary = ServiceOperationCancellation::validateBoundary($run, $sequence, $callKind)
            ?? ActivityCancellationWait::validateBoundary(
                $run,
                $sequence,
                $callKind,
                $parallelCall instanceof AllCall ? count($parallelCall->leafDescriptors($sequence)) : 1,
                $operationSequence,
                $operationSequenceSpan,
            );
        if ($waitingBoundary !== null) {
            throw new LogicException($waitingBoundary);
        }

        $waiting = false;
        if ($parallelCall instanceof AllCall) {
            foreach ($parallelCall->leafDescriptors($sequence) as $descriptor) {
                $call = $descriptor['call'];
                $waiting = $this->cancelOpenWaitAtSequence(
                    $run,
                    $task,
                    $sequence + $descriptor['offset'],
                    $call instanceof ActivityCall ? 'activity' : (
                        $call instanceof ChildWorkflowCall ? 'child' : 'timer'
                    ),
                ) || $waiting;
            }
        } elseif ($operationSequence !== null) {
            for ($offset = 0; $offset < $operationSequenceSpan; ++$offset) {
                $kind = CooperativeCancellationDelivery::callKindAt($run, $operationSequence + $offset);
                if ($kind !== null) {
                    $waiting = $this->cancelOpenWaitAtSequence(
                        $run,
                        $task,
                        $operationSequence + $offset,
                        $kind
                    ) || $waiting;
                }
            }
        } else {
            $waiting = $this->cancelOpenWaitAtSequence($run, $task, $sequence, $callKind);
        }
        if ($waiting) {
            ActivityCancellationWait::bindBoundary(
                $task,
                $sequence,
                $callKind,
                $parallelCall instanceof AllCall ? count($parallelCall->leafDescriptors($sequence)) : 1,
                $operationSequence,
                $operationSequenceSpan,
            );
            return CancellationDeliveryState::Waiting;
        }

        CooperativeCancellationDelivery::record(
            $run,
            $task,
            $sequence,
            $callKind,
            $parallelCall instanceof AllCall ? count($parallelCall->leafDescriptors($sequence)) : 1,
            $operationSequence,
            $operationSequenceSpan,
        );
        if (ExecutionTracing::enabled()) {
            ExecutionTracing::linkCancellation($run);
        }

        return CancellationDeliveryState::Delivered;
    }

    private function cancelOpenWaitAtSequence(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $callKind,
    ): bool {
        if ($callKind === 'child') {
            return ChildCancellation::prepare($run, $task, $sequence);
        }
        if ($callKind === 'service_operation') {
            return ServiceOperationCancellation::prepare($run, $task, $sequence);
        }
        if (in_array($callKind, ['timer', 'condition', 'signal'], true)) {
            /** @var WorkflowTimer|null $timer */
            $timer = $run->timers->firstWhere('sequence', $sequence);

            if ($timer instanceof WorkflowTimer && $timer->status === TimerStatus::Pending) {
                $timer->forceFill([
                    'status' => TimerStatus::Cancelled,
                ])->save();
                TimerCancellation::record($run, $timer, $task, $run->cancellation_request_command_id);
                foreach ($run->tasks as $timerTask) {
                    if ($timerTask->task_type === TaskType::Timer
                        && ($timerTask->payload['timer_id'] ?? null) === $timer->id
                        && in_array($timerTask->status, [TaskStatus::Ready, TaskStatus::Leased], true)) {
                        $timerTask->forceFill([
                            'status' => TaskStatus::Cancelled,
                            'lease_expires_at' => null,
                        ])->save();
                    }
                }
            }
        } elseif (in_array($callKind, ['activity', 'local_activity'], true)) {
            /** @var ActivityExecution|null $execution */
            $execution = $run->activityExecutions->firstWhere('sequence', $sequence);

            if ($execution instanceof ActivityExecution
                && ActivityCancellationWait::policy($run, $sequence) === CancellationPolicy::Abandon) {
                ActivityAbandonment::prepare($run, $execution);
                return false;
            }

            if ($execution instanceof ActivityExecution
                && ActivityCancellationWait::policy(
                    $run,
                    $sequence
                ) === CancellationPolicy::WaitCancellationCompleted) {
                return ActivityCancellationWait::prepare($run, $task, $execution);
            }

            if ($execution instanceof ActivityExecution && in_array(
                $execution->status,
                [ActivityStatus::Pending, ActivityStatus::Running],
                true,
            )) {
                /** @var WorkflowTask|null $activityTask */
                $activityTask = $run->tasks->first(
                    static fn (WorkflowTask $candidate): bool => $candidate->task_type === TaskType::Activity
                        && ($candidate->payload['activity_execution_id'] ?? null) === $execution->id
                        && in_array($candidate->status, [TaskStatus::Ready, TaskStatus::Leased], true),
                );
                ActivityCancellation::record(
                    $run,
                    $execution,
                    $activityTask,
                    $run->cancellation_request_command_id,
                );
            }
        }

        return false;
    }

    private function timerFiredEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerFired
                && ! self::isInternalTimeoutTimerKind($event->payload['timer_kind'] ?? null)
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        ExecutionTracing::linkOutcome($run, $event);

        return $event;
    }

    private function timerScheduledEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerScheduled
                && ! self::isInternalTimeoutTimerKind($event->payload['timer_kind'] ?? null)
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function conditionTimeoutFiredEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerFired
                && ($event->payload['timer_kind'] ?? null) === 'condition_timeout'
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function conditionTimeoutScheduledEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerScheduled
                && ($event->payload['timer_kind'] ?? null) === 'condition_timeout'
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function signalTimeoutFiredEvent(WorkflowRun $run, int $sequence, string $signalName): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerFired
                && ($event->payload['timer_kind'] ?? null) === 'signal_timeout'
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['signal_name'] ?? null) === $signalName
        );

        return $event;
    }

    private function signalTimeoutScheduledEvent(
        WorkflowRun $run,
        int $sequence,
        string $signalName
    ): ?WorkflowHistoryEvent {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerScheduled
                && ($event->payload['timer_kind'] ?? null) === 'signal_timeout'
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['signal_name'] ?? null) === $signalName
        );

        return $event;
    }

    private function serviceOperationEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        $events = $run->historyEvents->filter(
            static fn (WorkflowHistoryEvent $event): bool => in_array(
                $event->event_type,
                [
                    HistoryEventType::ServiceOperationScheduled,
                    HistoryEventType::ServiceCallStarted,
                    HistoryEventType::ServiceCallCompleted,
                    HistoryEventType::ServiceCallFailed,
                    HistoryEventType::ServiceCallCancelled,
                ],
                true,
            ) && ($event->payload['sequence'] ?? null) === $sequence
        );

        /** @var WorkflowHistoryEvent|null $terminal */
        $terminal = $events->first(static fn (WorkflowHistoryEvent $event): bool => in_array(
            $event->event_type,
            [
                HistoryEventType::ServiceCallCompleted,
                HistoryEventType::ServiceCallFailed,
                HistoryEventType::ServiceCallCancelled,
            ],
            true,
        ));

        /** @var WorkflowHistoryEvent|null $started */
        $started = $events->first();

        return $terminal ?? $started;
    }

    private function recordServiceOperationEvent(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        ServiceOperationCall $call,
    ): WorkflowHistoryEvent {
        $payloadCodec = $call->options?->payloadCodec
            ?? (is_string($run->payload_codec) && $run->payload_codec !== ''
                ? $run->payload_codec
                : CodecRegistry::defaultCodec());
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $serializedRequest = Serializer::serializeWithCodec($payloadCodec, $call->requestPayload);
        $options = $this->serviceOperationControlPlaneOptions(
            $run,
            $sequence,
            $call,
            $payloadCodec,
            $serializedRequest
        );
        $storedRequest = ExternalPayloads::externalizeForNamespace($serializedRequest, $payloadCodec, $namespace);
        $surface = $this->serviceControlPlane()
            ->execute($call->endpointName, $call->serviceName, $call->operationName, $options);
        $eventType = self::serviceOperationEventTypeForSurface($surface);

        $event = WorkflowHistoryEvent::record(
            $run,
            $eventType,
            $this->serviceOperationEventPayload(
                $run,
                $sequence,
                $call,
                $surface,
                $eventType,
                $storedRequest,
                $payloadCodec,
            ),
            $task,
        );
        $run->historyEvents->push($event);

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceOperationControlPlaneOptions(
        WorkflowRun $run,
        int $sequence,
        ServiceOperationCall $call,
        string $payloadCodec,
        string $serializedRequest,
    ): array {
        $options = $call->options?->toCommandOptions() ?? [];
        if (! isset($options['service_call_id'])) {
            $options['idempotency_key'] ??= $this->defaultServiceOperationIdempotencyKey($run, $sequence);
        }
        $metadata = is_array($options['metadata'] ?? null) ? $options['metadata'] : [];
        $metadata = [
            'caller_sdk_language' => 'workflow-php',
            'caller_workflow_instance_id' => $run->workflow_instance_id,
            'caller_workflow_run_id' => $run->id,
            'workflow_sequence' => $sequence,
        ] + $metadata;

        $options = WorkflowServiceOperationAuthority::options($run, $options + [
            'endpoint_name' => $call->endpointName,
            'service_name' => $call->serviceName,
            'operation_name' => $call->operationName,
        ]) + array_filter([
            'arguments' => $call->requestPayload,
            'payload_blob' => $serializedRequest,
            'payload_codec' => $payloadCodec,
            'service_call_id' => self::nonEmptyString($options['service_call_id'] ?? null),
            'idempotency_key' => self::nonEmptyString($options['idempotency_key'] ?? null),
            'mode_override' => self::nonEmptyString($options['mode_override'] ?? null),
            'wait_for' => self::nonEmptyString($options['wait_for'] ?? null),
            'wait_timeout_seconds' => is_int($options['wait_timeout_seconds'] ?? null)
                ? $options['wait_timeout_seconds']
                : null,
            'caller_workflow_instance_id' => $run->workflow_instance_id,
            'caller_workflow_run_id' => $run->id,
            'target_workflow_instance_id' => self::nonEmptyString($options['target_workflow_instance_id'] ?? null),
            'target_workflow_run_id' => self::nonEmptyString($options['target_workflow_run_id'] ?? null),
            'connection' => self::nonEmptyString($options['connection'] ?? null),
            'queue' => self::nonEmptyString($options['queue'] ?? null),
            'business_key' => self::nonEmptyString($options['business_key'] ?? null),
            'labels' => is_array($options['labels'] ?? null) ? $options['labels'] : null,
            'memo' => is_array($options['memo'] ?? null) ? $options['memo'] : null,
            'search_attributes' => is_array($options['search_attributes'] ?? null)
                ? $options['search_attributes']
                : null,
            'duplicate_start_policy' => self::nonEmptyString($options['duplicate_start_policy'] ?? null),
            'metadata' => $metadata,
            'request_payload_reference' => self::nonEmptyString($options['request_payload_reference'] ?? null),
        ], static fn (mixed $value): bool => $value !== null);

        return WorkerProtocolVersion::supportsDurableServiceOperationScheduler(WorkerProtocolVersion::VERSION)
            ? ServiceCallScheduler::withAfterCommitAuthority($options)
            : $options;
    }

    private function defaultServiceOperationIdempotencyKey(WorkflowRun $run, int $sequence): string
    {
        return implode(':', [
            'workflow-service-operation',
            $run->workflow_instance_id,
            $run->id,
            (string) $sequence,
        ]);
    }

    /**
     * @param array<string, mixed> $surface
     */
    private static function serviceOperationEventTypeForSurface(array $surface): HistoryEventType
    {
        if (($surface['retry_scheduled'] ?? false) === true) {
            return HistoryEventType::ServiceOperationScheduled;
        }

        $status = self::nonEmptyString($surface['status'] ?? null);

        return match ($status) {
            'completed' => HistoryEventType::ServiceCallCompleted,
            'failed' => HistoryEventType::ServiceCallFailed,
            'cancelled' => HistoryEventType::ServiceCallCancelled,
            default => ($surface['accepted'] ?? null) === false
                ? HistoryEventType::ServiceCallFailed
                : HistoryEventType::ServiceCallStarted,
        };
    }

    private static function serviceOperationStartedEventIsVisible(
        WorkflowHistoryEvent $event,
        ServiceOperationCall $call,
    ): bool {
        if (! in_array($event->event_type, [
            HistoryEventType::ServiceOperationScheduled,
            HistoryEventType::ServiceCallStarted,
        ], true)) {
            return true;
        }

        $surface = is_array($event->payload['service_call'] ?? null)
            ? $event->payload['service_call']
            : [];

        if ($event->event_type === HistoryEventType::ServiceOperationScheduled) {
            return ($event->payload['workflow_resume_on_admission'] ?? null) === true
                || self::serviceOperationResumesOnAdmission($call)
                || self::nonEmptyString($event->payload['operation_mode'] ?? null) === 'async'
                || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async';
        }

        return self::serviceOperationResumesOnAdmission($call)
            || self::nonEmptyString($event->payload['wait_for'] ?? null) === 'accepted'
            || self::nonEmptyString($event->payload['operation_mode'] ?? null) === 'async'
            || self::nonEmptyString($surface['wait_for'] ?? null) === 'accepted'
            || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async';
    }

    private static function serviceOperationResumesOnAdmission(ServiceOperationCall $call): bool
    {
        return $call->options?->shouldResumeOnAdmission() ?? false;
    }

    /**
     * @param array<string, mixed> $surface
     * @return array<string, mixed>
     */
    private function serviceOperationEventPayload(
        WorkflowRun $run,
        int $sequence,
        ServiceOperationCall $call,
        array $surface,
        HistoryEventType $eventType,
        ?string $storedRequest,
        string $payloadCodec,
    ): array {
        $metadata = $call->options?->metadata ?? [];
        $responsePayload = $surface['response_payload'] ?? $surface['result_envelope'] ?? $surface['result'] ?? null;
        $payload = [
            'sequence' => $sequence,
            'service_call_id' => self::nonEmptyString($surface['service_call_id'] ?? null)
                ?? self::nonEmptyString($surface['id'] ?? null),
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'caller_workflow_instance_id' => $run->workflow_instance_id,
            'caller_workflow_run_id' => $run->id,
            'caller_sdk_language' => 'workflow-php',
            'endpoint_name' => $call->endpointName,
            'service_name' => $call->serviceName,
            'operation_name' => $call->operationName,
            'service_sdk_language' => self::metadataString($surface, 'service_sdk_language')
                ?? self::metadataString($metadata, 'service_sdk_language'),
            'request_payload' => ExternalPayloads::historyValue(
                $storedRequest,
                $payloadCodec,
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'response_payload' => $responsePayload,
            'payload_codec' => $payloadCodec,
            'operation_mode' => self::nonEmptyString($surface['operation_mode'] ?? null)
                ?? $call->options?->modeOverride,
            'wait_for' => self::nonEmptyString($surface['wait_for'] ?? null)
                ?? $call->options?->waitFor,
            'workflow_resume_on_admission' => $eventType === HistoryEventType::ServiceOperationScheduled
                ? (self::serviceOperationResumesOnAdmission($call)
                    || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async')
                : null,
            'status' => self::nonEmptyString($surface['status'] ?? null),
            'outcome' => self::nonEmptyString($surface['outcome'] ?? null),
            'resolved_binding_kind' => self::nonEmptyString($surface['resolved_binding_kind'] ?? null),
            'resolved_target_reference' => self::nonEmptyString($surface['resolved_target_reference'] ?? null),
            'linked_workflow_instance_id' => self::nonEmptyString($surface['linked_workflow_instance_id'] ?? null),
            'linked_workflow_run_id' => self::nonEmptyString($surface['linked_workflow_run_id'] ?? null),
            'linked_workflow_update_id' => self::nonEmptyString($surface['linked_workflow_update_id'] ?? null),
            'service_call' => $surface,
            'response_or_failure_surface' => $surface,
        ];

        if (($surface['accepted'] ?? null) === false || ($payload['status'] ?? null) === 'failed') {
            $failure = self::serviceOperationFailurePayload($surface);
            $payload += [
                'exception_type' => $failure['type'] ?? null,
                'exception_class' => $failure['class'] ?? RuntimeException::class,
                'message' => $failure['message'] ?? 'Service operation failed.',
                'code' => $failure['code'] ?? 0,
                'exception' => $failure,
            ];
        }

        if (($payload['status'] ?? null) === 'cancelled') {
            $message = self::nonEmptyString($surface['failure_message'] ?? null) ?? 'Service operation cancelled.';
            $payload += [
                'exception_type' => 'service_call_cancelled',
                'exception_class' => RuntimeException::class,
                'message' => $message,
                'code' => 0,
                'exception' => [
                    'class' => RuntimeException::class,
                    'type' => 'service_call_cancelled',
                    'message' => $message,
                    'code' => 0,
                ],
            ];
        }

        return array_filter($payload, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $surface
     * @return array<string, mixed>
     */
    private static function serviceOperationFailurePayload(array $surface): array
    {
        $type = self::metadataString($surface, 'caller_observed_error_type')
            ?? self::metadataString($surface, 'service_error_type')
            ?? self::metadataString($surface['outcome_metadata'] ?? null, 'caller_observed_error_type')
            ?? self::metadataString($surface['outcome_metadata'] ?? null, 'service_error_type')
            ?? self::nonEmptyString($surface['failure_type'] ?? null)
            ?? self::nonEmptyString($surface['error_type'] ?? null)
            ?? self::nonEmptyString($surface['outcome_reason'] ?? null)
            ?? self::nonEmptyString($surface['reason'] ?? null)
            ?? 'service_operation_failed';
        $message = self::metadataString($surface, 'typed_error_message')
            ?? self::metadataString($surface['outcome_metadata'] ?? null, 'typed_error_message')
            ?? self::nonEmptyString($surface['outcome_message'] ?? null)
            ?? self::nonEmptyString($surface['failure_message'] ?? null)
            ?? self::nonEmptyString($surface['message'] ?? null)
            ?? self::nonEmptyString($surface['reason'] ?? null)
            ?? 'Service operation failed.';

        return [
            'class' => RuntimeException::class,
            'type' => $type,
            'message' => $message,
            'code' => 0,
        ];
    }

    private function serviceOperationResult(WorkflowHistoryEvent $event, WorkflowRun $run): ServiceOperationResult
    {
        $surface = is_array($event->payload['service_call'] ?? null)
            ? $event->payload['service_call']
            : [];
        $surface += array_filter([
            'service_call_id' => self::nonEmptyString($event->payload['service_call_id'] ?? null),
            'status' => self::nonEmptyString($event->payload['status'] ?? null),
            'outcome' => self::nonEmptyString($event->payload['outcome'] ?? null),
            'endpoint_name' => self::nonEmptyString($event->payload['endpoint_name'] ?? null),
            'service_name' => self::nonEmptyString($event->payload['service_name'] ?? null),
            'operation_name' => self::nonEmptyString($event->payload['operation_name'] ?? null),
            'operation_mode' => self::nonEmptyString($event->payload['operation_mode'] ?? null),
            'wait_for' => self::nonEmptyString($event->payload['wait_for'] ?? null),
        ], static fn (mixed $value): bool => $value !== null);

        return ServiceOperationResult::fromSurface(
            $surface,
            $this->serviceOperationResponsePayload($event, $run),
        );
    }

    private function serviceOperationResponsePayload(WorkflowHistoryEvent $event, WorkflowRun $run): mixed
    {
        if (! array_key_exists('response_payload', $event->payload)) {
            return null;
        }

        $payload = $event->payload['response_payload'];
        $fallbackCodec = is_string($run->payload_codec) && $run->payload_codec !== ''
            ? $run->payload_codec
            : CodecRegistry::defaultCodec();

        return ServiceResponsePayload::decode(
            $payload,
            $fallbackCodec,
            self::nonEmptyString($event->payload['payload_codec'] ?? null),
            is_string($run->namespace) ? $run->namespace : null,
        );
    }

    private function serviceOperationException(WorkflowHistoryEvent $event): Throwable
    {
        $payload = is_array($event->payload['exception'] ?? null) ? $event->payload['exception'] : [];
        $exceptionClass = self::nonEmptyString($event->payload['exception_class'] ?? null) ?? RuntimeException::class;
        $message = self::nonEmptyString($event->payload['message'] ?? null) ?? 'Service operation failed.';
        $code = self::intValue($event->payload['code'] ?? null) ?? 0;

        if (! is_string($payload['type'] ?? null) && is_string($event->payload['exception_type'] ?? null)) {
            $payload['type'] = $event->payload['exception_type'];
        }

        if (! is_string($payload['class'] ?? null)) {
            $payload['class'] = $exceptionClass;
        }

        if (! is_string($payload['message'] ?? null)) {
            $payload['message'] = $message;
        }

        if (! is_int($payload['code'] ?? null)) {
            $payload['code'] = $code;
        }

        try {
            return FailureFactory::restoreForReplay($payload, $exceptionClass, $message, $code);
        } catch (UnresolvedWorkflowFailureException) {
            return FailureFactory::restoreExternalWorkerFailure($payload, $exceptionClass, $message, $code);
        }
    }

    private function serviceControlPlane(): ServiceControlPlane
    {
        /** @var ServiceControlPlane $controlPlane */
        $controlPlane = app(ServiceControlPlane::class);

        return $controlPlane;
    }

    private static function metadataString(mixed $container, string $key): ?string
    {
        if (! is_array($container)) {
            return null;
        }

        $value = $container[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function activityException(
        ?WorkflowHistoryEvent $event = null,
        ?ActivityExecution $execution = null,
        ?WorkflowRun $run = null,
    ): Throwable {
        $payload = is_array($event?->payload['exception'] ?? null)
            ? $event->payload['exception']
            : (is_string($execution?->exception)
                ? $this->unserializePayloadWithRun($execution->exception, $run)
                : []);

        if (! is_array($payload) && $event !== null && $run !== null) {
            /** @var WorkflowFailure|null $failure */
            $failure = ($event->payload['failure_id'] ?? null) === null
                ? null
                : $run->failures->firstWhere('id', $event->payload['failure_id']);

            $payload = $failure === null
                ? []
                : [
                    'class' => $failure->exception_class,
                    'message' => $failure->message,
                ];
        }

        if (is_array($payload) && ! is_string($payload['type'] ?? null) && is_string(
            $event?->payload['exception_type'] ?? null
        )) {
            $payload['type'] = $event->payload['exception_type'];
        }

        $fallbackClass = is_string($event?->payload['exception_class'] ?? null)
            ? $event->payload['exception_class']
            : RuntimeException::class;
        $fallbackMessage = is_string($event?->payload['message'] ?? null)
            ? $event->payload['message']
            : match ($event?->event_type) {
                HistoryEventType::ActivityCancelled => 'Activity cancelled',
                HistoryEventType::ActivityTimedOut => 'Activity timed out',
                default => 'Activity failed',
            };
        $fallbackCode = is_int($event?->payload['code'] ?? null)
            ? $event->payload['code']
            : 0;

        return FailureFactory::restoreForReplay($payload, $fallbackClass, $fallbackMessage, $fallbackCode);
    }

    private function applyRecordedUpdates(
        WorkflowRun $run,
        \Workflow\V2\Workflow $workflow,
        int $sequence,
        ?WorkflowTask $task = null,
        ?ConditionWaitInputOrder $inputOrder = null,
    ): bool {
        $inputOrder?->observeEntry();

        $events = $run->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::UpdateApplied
                    && ($event->payload['sequence'] ?? null) === $sequence
            )
            ->sortBy('sequence');

        $workflow->setCommandDispatchEnabled(false);

        try {
            foreach ($events as $event) {
                if (! $event instanceof WorkflowHistoryEvent) {
                    continue;
                }

                /** @var WorkflowCommand|null $command */
                $command = $event->workflow_command_id === null
                    ? null
                    : $run->commands->firstWhere('id', $event->workflow_command_id);

                $target = $event->payload['update_name'] ?? ($command === null
                    ? null
                    : WorkflowPayloadDecoder::commandTargetName($command, [
                        'workflow_id' => $run->workflow_instance_id,
                        'run_id' => $run->id,
                        'event_id' => $event->id,
                    ]));

                if (! is_string($target) || $target === '') {
                    throw new LogicException(sprintf(
                        'Workflow update event [%s] is missing an update method name.',
                        $event->id,
                    ));
                }

                $method = WorkflowDefinition::resolveUpdateTarget($workflow::class, $target)['method'] ?? $target;

                $serializedArguments = $event->payload['arguments'] ?? null;
                $version = RunPayloadProtection::version($run);
                if ($version !== null) {
                    $arguments = RunPayloadProtection::inputArguments(
                        $version,
                        $run->namespace,
                        $run->payload_codec ?? CodecRegistry::defaultCodec(),
                        'update_input',
                        $serializedArguments,
                    );
                } else {
                    $arguments = is_string($serializedArguments)
                        ? WorkflowPayloadDecoder::unserializeWithRun($serializedArguments, $run, [
                            'workflow_id' => $run->workflow_instance_id,
                            'run_id' => $run->id,
                            'event_id' => $event->id,
                            'update_name' => $target,
                            'workflow_command_id' => $command?->id,
                        ])
                        : ($command === null
                            ? null
                            : WorkflowPayloadDecoder::commandArguments($command, [
                                'workflow_id' => $run->workflow_instance_id,
                                'run_id' => $run->id,
                                'event_id' => $event->id,
                                'update_name' => $target,
                            ]));
                }

                $parameters = $workflow->resolveMethodDependencies(
                    is_array($arguments) ? array_values($arguments) : [],
                    new ReflectionMethod($workflow, $method),
                );

                $receives = UpdateMessageReceives::fromPayload(is_array($event->payload) ? $event->payload : []);

                if ($receives instanceof UpdateMessageReceives) {
                    $workflow->withUpdateMessageReceives(
                        $receives,
                        static fn (): mixed => $workflow->{$method}(...$parameters),
                    );
                } else {
                    $workflow->{$method}(...$parameters);
                }

                $inputOrder?->observeInput(ConditionWaitInputOrder::appliedUpdateAcceptedSequence($run, $event));
            }
        } finally {
            $workflow->setCommandDispatchEnabled(true);
        }

        if ($task instanceof WorkflowTask && ! $this->applyPendingUpdates(
            $run,
            $task,
            $workflow,
            $sequence,
            $inputOrder,
        )) {
            return false;
        }

        return true;
    }

    private function applyPendingUpdates(
        WorkflowRun $run,
        WorkflowTask $task,
        \Workflow\V2\Workflow $workflow,
        int $sequence,
        ?ConditionWaitInputOrder $inputOrder = null,
    ): bool {
        $run->loadMissing(['updates', 'commands']);

        $updates = $run->updates
            ->filter(
                static fn (WorkflowUpdate $update): bool => $update->status === UpdateStatus::Accepted
                    && ($update->workflow_sequence === null || (int) $update->workflow_sequence === $sequence)
            )
            ->sort(static function (WorkflowUpdate $left, WorkflowUpdate $right): int {
                $leftSequence = $left->command_sequence ?? PHP_INT_MAX;
                $rightSequence = $right->command_sequence ?? PHP_INT_MAX;

                if ($leftSequence !== $rightSequence) {
                    return $leftSequence <=> $rightSequence;
                }

                $leftAcceptedAt = $left->accepted_at?->getTimestampMs() ?? PHP_INT_MAX;
                $rightAcceptedAt = $right->accepted_at?->getTimestampMs() ?? PHP_INT_MAX;

                if ($leftAcceptedAt !== $rightAcceptedAt) {
                    return $leftAcceptedAt <=> $rightAcceptedAt;
                }

                return $left->id <=> $right->id;
            });

        $version = RunPayloadProtection::version($run);
        foreach ($updates as $update) {
            if (! $update instanceof WorkflowUpdate) {
                continue;
            }

            if (UpdateCommandGate::blockingSignal($run, $update->command_sequence) instanceof WorkflowCommand) {
                continue;
            }

            /** @var WorkflowCommand|null $command */
            $command = $update->workflow_command_id === null
                ? null
                : $run->commands->firstWhere('id', $update->workflow_command_id);

            $updateCodec = self::payloadCodecForUpdate($update, $run);
            $namespace = is_string($run->namespace) ? $run->namespace : null;
            // A protected receipt must authenticate before application code can run.
            $protectedArguments = $version === null ? null : RunPayloadProtection::inputArguments(
                $version,
                $namespace,
                $updateCodec,
                'update_input',
                $update->arguments,
            );

            try {
                $target = $update->update_name;
                $resolvedTarget = WorkflowDefinition::resolveUpdateTarget($workflow::class, $target);

                if ($resolvedTarget === null) {
                    throw new LogicException(sprintf(
                        'Workflow update [%s] is not declared on workflow [%s].',
                        $target,
                        $workflow::class,
                    ));
                }

                $parameters = $workflow->resolveMethodDependencies(
                    $protectedArguments ?? WorkflowPayloadDecoder::updateArguments($update, [
                        'workflow_id' => $run->workflow_instance_id,
                        'run_id' => $run->id,
                        'update_name' => $target,
                    ]),
                    new ReflectionMethod($workflow, $resolvedTarget['method']),
                );
                if ($command instanceof WorkflowCommand && ExecutionTracing::enabled()) {
                    ExecutionTracing::linkUpdate($run, $command);
                }
                $receives = UpdateMessageReceives::recording();
                $result = $workflow->runLiveUpdateHandler(
                    static fn (): mixed => $workflow->withUpdateMessageReceives(
                        $receives,
                        static fn (): mixed => $workflow->{$resolvedTarget['method']}(...$parameters),
                    ),
                );

                // Encode and size protected results before recording application.
                // A refused result must never leave a successful replay event.
                $storedResult = $version === null ? null : $this->storeUpdateResult(
                    $version,
                    $namespace,
                    $updateCodec,
                    $result,
                );

                $appliedPayload = [
                    'workflow_command_id' => $command?->id,
                    'update_id' => $update->id,
                    'workflow_instance_id' => $run->workflow_instance_id,
                    'workflow_run_id' => $run->id,
                    'update_name' => $target,
                    'arguments' => ExternalPayloads::historyValue($update->arguments, $updateCodec, $namespace),
                    'sequence' => $sequence,
                ];

                if ($receives->all() !== []) {
                    $appliedPayload[UpdateMessageReceives::PAYLOAD_KEY] = $receives->all();
                }

                $appliedEvent = WorkflowHistoryEvent::record(
                    $run,
                    HistoryEventType::UpdateApplied,
                    $appliedPayload,
                    $task,
                    $command,
                );
                $run->historyEvents->push($appliedEvent);

                $storedResult ??= $this->storeUpdateResult(null, $namespace, $updateCodec, $result);
                $completedEvent = WorkflowHistoryEvent::record($run, HistoryEventType::UpdateCompleted, [
                    'workflow_command_id' => $command?->id,
                    'update_id' => $update->id,
                    'workflow_instance_id' => $run->workflow_instance_id,
                    'workflow_run_id' => $run->id,
                    'update_name' => $target,
                    'sequence' => $sequence,
                    'result' => ExternalPayloads::historyValue($storedResult, $updateCodec, $namespace),
                ], $task, $command);
                $run->historyEvents->push($completedEvent);

                $inputOrder?->observeInput(ConditionWaitInputOrder::updateAcceptedSequence(
                    $run,
                    $update->id,
                    $command?->id,
                ));

                $update->forceFill([
                    'workflow_sequence' => $sequence,
                    'status' => UpdateStatus::Completed->value,
                    'outcome' => CommandOutcome::UpdateCompleted->value,
                    'result' => $storedResult,
                    'applied_at' => now(),
                    'closed_at' => now(),
                ])->save();

                if ($command instanceof WorkflowCommand) {
                    $command->forceFill([
                        'outcome' => CommandOutcome::UpdateCompleted->value,
                        'applied_at' => $update->applied_at,
                    ])->save();

                    if ($command->message_sequence !== null) {
                        MessageStreamCursor::advanceCursor($run, (int) $command->message_sequence, $task);
                    }
                }
            } catch (Throwable $throwable) {
                if ($throwable instanceof PayloadProtectionException && $throwable->isRetryable()) {
                    throw $throwable;
                }
                $exceptionPayload = FailureFactory::payload($throwable, includeDetails: $version === null);
                $updateFailureCategory = FailureFactory::classify('update', 'workflow_command', $throwable);
                $updateNonRetryable = FailureFactory::isNonRetryable($throwable);

                /** @var WorkflowFailure $failure */
                $failure = WorkflowFailure::query()->create(array_merge(
                    FailureFactory::make($throwable, includeDetails: $version === null),
                    [
                        'workflow_run_id' => $run->id,
                        'source_kind' => 'workflow_command',
                        'source_id' => $command?->id ?? $update->id,
                        'propagation_kind' => 'update',
                        'failure_category' => $updateFailureCategory->value,
                        'non_retryable' => $updateNonRetryable,
                        'handled' => false,
                    ],
                ));

                $completedEvent = WorkflowHistoryEvent::record($run, HistoryEventType::UpdateCompleted, [
                    'workflow_command_id' => $command?->id,
                    'update_id' => $update->id,
                    'workflow_instance_id' => $run->workflow_instance_id,
                    'workflow_run_id' => $run->id,
                    'update_name' => $update->update_name,
                    'sequence' => $sequence,
                    'failure_id' => $failure->id,
                    'failure_category' => $updateFailureCategory->value,
                    'non_retryable' => $updateNonRetryable,
                    'exception_type' => $exceptionPayload['type'] ?? null,
                    'exception_class' => $failure->exception_class,
                    'message' => $failure->message,
                    'code' => $throwable->getCode(),
                    'exception' => $exceptionPayload,
                ], $task, $command);
                $run->historyEvents->push($completedEvent);

                $update->forceFill([
                    'workflow_sequence' => $sequence,
                    'status' => UpdateStatus::Failed->value,
                    'outcome' => CommandOutcome::UpdateFailed->value,
                    'failure_id' => $failure->id,
                    'failure_message' => $failure->message,
                    'applied_at' => now(),
                    'closed_at' => now(),
                ])->save();

                if ($command instanceof WorkflowCommand) {
                    $command->forceFill([
                        'outcome' => CommandOutcome::UpdateFailed->value,
                        'applied_at' => $update->applied_at,
                    ])->save();

                    if ($command->message_sequence !== null) {
                        MessageStreamCursor::advanceCursor($run, (int) $command->message_sequence, $task);
                    }
                }

                return false;
            }
        }

        return true;
    }

    private function storeUpdateResult(?int $version, ?string $namespace, string $codec, mixed $result): string
    {
        $stored = ExternalPayloads::externalizeForNamespace(
            RunPayloadProtection::seal($version, $namespace, $codec, 'update_result', $result),
            $codec,
            $namespace,
        );
        if ($version !== null) {
            StructuralLimits::guardPayloadSize($stored);
        }

        return $stored;
    }

    private function restartAfterPendingUpdateFailure(WorkflowRun $run, WorkflowTask $task): WorkflowTask
    {
        // The next task re-runs the code this one reached without a new step.
        if ($this->taskWorkflow !== null) {
            $this->taskWorkflow->cancelPendingWorkflowLogs($this->taskWorkflow->executionCursor());
        }

        return $this->requeueWorkflowStep($run, $task, 'pending_update_failed');
    }

    private function requeueWorkflowStep(WorkflowRun $run, WorkflowTask $task, string $reason): WorkflowTask
    {
        $run->forceFill([
            'status' => RunStatus::Waiting,
            'last_progress_at' => now(),
        ])->save();

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        /** @var WorkflowTask $nextTask */
        $nextTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now(),
            'payload' => [
                'resume_reason' => $reason,
            ],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        WorkflowTaskTurns::replace($run, $task, $nextTask);

        $sample = WorkflowExecutionProfile::begin('scheduling_continuation_projection');
        try {
            $projectionRun = $run->fresh(
                ['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents']
            );
            $projection = $this->historyProjectionRole();
            if ($reason === WorkflowTask::PARALLEL_CHILD_SCHEDULING && $projection instanceof DefaultHistoryProjectionRole) {
                RunSummaryProjector::project($projectionRun, disposableRun: true);
            } else {
                $projection->projectRun($projectionRun);
            }
        } finally {
            WorkflowExecutionProfile::finish($sample);
        }

        return $nextTask;
    }

    private function conditionWaitResolutionEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => in_array(
                $event->event_type,
                [HistoryEventType::ConditionWaitSatisfied, HistoryEventType::ConditionWaitTimedOut],
                true,
            ) && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function conditionWaitOpenedEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::ConditionWaitOpened
                && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
    }

    private function conditionWaitId(WorkflowRun $run, int $sequence): ?string
    {
        $openedEvent = $this->conditionWaitOpenedEvent($run, $sequence);
        $resolutionEvent = $this->conditionWaitResolutionEvent($run, $sequence);

        return $this->stringValue($openedEvent?->payload['condition_wait_id'] ?? null)
            ?? $this->stringValue($resolutionEvent?->payload['condition_wait_id'] ?? null)
            ?? ConditionWaits::waitIdForSequence($run, $sequence);
    }

    private function recordConditionWaitOpened(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        ?int $timeoutSeconds,
        ?string $conditionKey,
        ?string $conditionDefinitionFingerprint,
        ?array $parallelMetadata = null,
    ): WorkflowHistoryEvent {
        $existingEvent = $this->conditionWaitOpenedEvent($run, $sequence);

        if ($existingEvent !== null) {
            return $existingEvent;
        }

        return WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitOpened, array_filter([
            'condition_wait_id' => $waitId,
            'condition_key' => $conditionKey,
            'condition_definition_fingerprint' => $conditionDefinitionFingerprint,
            'sequence' => $sequence,
            'timeout_seconds' => $timeoutSeconds,
            ...($parallelMetadata ?? []),
        ], static fn (mixed $value): bool => $value !== null), $task);
    }

    private function recordConditionWaitSatisfied(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        ?WorkflowTimer $timer,
        AwaitCall|AwaitWithTimeoutCall $current,
        ?array $parallelMetadata = null,
    ): WorkflowHistoryEvent {
        $existingEvent = $this->conditionWaitResolutionEvent($run, $sequence);

        if ($existingEvent !== null) {
            return $existingEvent;
        }

        $payload = array_filter([
            'condition_wait_id' => $waitId,
            'condition_key' => $current->conditionKey,
            'condition_definition_fingerprint' => $current->conditionDefinitionFingerprint,
            'sequence' => $sequence,
            'timer_id' => $timer?->id,
            'timeout_seconds' => $current instanceof AwaitWithTimeoutCall ? $current->seconds : null,
            ...($parallelMetadata ?? []),
        ], static fn (mixed $value): bool => $value !== null);

        $opening = $this->conditionWaitOpenedEvent($run, $sequence);
        $resumed = $opening?->workflow_task_id !== null && $opening->workflow_task_id !== $task->id;

        return $parallelMetadata === null && $resumed
            ? WorkflowHistoryEvent::recordEmbeddedConditionWaitSatisfied($run, $payload, $task)
            : WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitSatisfied, $payload, $task);
    }

    private function recordConditionWaitTimedOut(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        ?WorkflowTimer $timer,
        ?int $timeoutSeconds,
        ?string $conditionKey,
        ?string $conditionDefinitionFingerprint,
        ?string $timerId = null,
        ?array $parallelMetadata = null,
    ): WorkflowHistoryEvent {
        $existingEvent = $this->conditionWaitResolutionEvent($run, $sequence);

        if ($existingEvent !== null) {
            return $existingEvent;
        }

        return WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitTimedOut, array_filter([
            'condition_wait_id' => $waitId,
            'condition_key' => $conditionKey,
            'condition_definition_fingerprint' => $conditionDefinitionFingerprint,
            'sequence' => $sequence,
            'timer_id' => $timer?->id ?? $timerId,
            'timeout_seconds' => $timeoutSeconds,
            ...($parallelMetadata ?? []),
        ], static fn (mixed $value): bool => $value !== null), $task);
    }

    private function cancelConditionTimeout(WorkflowRun $run, WorkflowTask $task, WorkflowTimer $timer): void
    {
        if ($timer->status !== TimerStatus::Pending) {
            return;
        }

        $timer->forceFill([
            'status' => TimerStatus::Cancelled,
        ])->save();

        TimerCancellation::record($run, $timer, $task);

        foreach ($run->tasks as $runTask) {
            if (
                ($runTask->payload['timer_id'] ?? null) !== $timer->id
                || ! in_array($runTask->status, [TaskStatus::Ready, TaskStatus::Leased], true)
            ) {
                continue;
            }

            $runTask->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
                'last_error' => null,
            ])->save();
        }
    }

    private function cancelSignalTimeout(WorkflowRun $run, WorkflowTask $task, WorkflowTimer $timer): void
    {
        $this->cancelConditionTimeout($run, $task, $timer);
    }

    private function latestReplayTime(?CarbonInterface $current, mixed $candidate): ?CarbonInterface
    {
        if (! $candidate instanceof CarbonInterface) {
            return $current;
        }

        if ($current === null || $candidate->getTimestampMs() > $current->getTimestampMs()) {
            return $candidate;
        }

        return $current;
    }

    private function syncWorkflowCursor(Workflow $workflow, int $visibleSequence): void
    {
        $workflow->syncExecutionCursor($visibleSequence);
        $workflow->setCommandDispatchEnabled(true);
    }

    /**
     * @return array{resolved: bool, value: mixed, failure: Throwable|null, recorded_at: CarbonInterface|null}
     */
    private function durableOperationResolution(WorkflowRun $run, DurableOperationHandle $handle): array
    {
        $cancelled = $this->selectionOperationCancelledEvent($run, $handle);
        if ($cancelled instanceof WorkflowHistoryEvent) {
            return [
                'resolved' => true,
                'value' => null,
                'failure' => DurableOperationCancelledException::forHandle($handle),
                'recorded_at' => $cancelled->recorded_at,
            ];
        }

        if (! $handle->call instanceof AllCall) {
            return $this->durableLeafResolution($run, $handle->call, $handle->baseSequence, $handle->identity);
        }

        $failure = $this->durableGroupFailureResolution($run, $handle);
        if ($failure !== null) {
            return $failure;
        }

        $results = [];
        $latest = null;
        foreach ($handle->call->leafDescriptors($handle->baseSequence) as $descriptor) {
            $resolution = $this->durableLeafResolution(
                $run,
                $descriptor['call'],
                $handle->baseSequence + $descriptor['offset'],
                $handle->identity,
            );
            if ($resolution['failure'] instanceof Throwable) {
                return $resolution;
            }
            if (! $resolution['resolved']) {
                return $resolution;
            }

            $results[$descriptor['offset']] = $resolution['value'];
            $latest = $this->latestReplayTime($latest, $resolution['recorded_at']);
        }

        ksort($results);

        return [
            'resolved' => true,
            'value' => $handle->call->nestedResults(array_values($results)),
            'failure' => null,
            'recorded_at' => $latest,
        ];
    }

    /**
     * @return array{resolved: bool, value: mixed, failure: Throwable|null, recorded_at: CarbonInterface|null}|null
     */
    private function durableGroupFailureResolution(WorkflowRun $run, DurableOperationHandle $handle): ?array
    {
        $event = ParallelChildGroup::memberFailureResolution($run, $handle->baseSequence, $handle->size);
        if (! $event instanceof WorkflowHistoryEvent) {
            return null;
        }

        $failureSequence = $event->payload['sequence'] ?? null;
        foreach ($handle->call->leafDescriptors($handle->baseSequence) as $descriptor) {
            $sequence = $handle->baseSequence + $descriptor['offset'];
            if ($failureSequence !== $sequence) {
                continue;
            }

            $resolution = $this->durableLeafResolution($run, $descriptor['call'], $sequence, $handle->identity);
            if ($resolution['failure'] instanceof Throwable) {
                return $resolution;
            }

            break;
        }

        throw new HistoryEventShapeMismatchException(
            $handle->baseSequence,
            'the first durable failure for the authored selection member',
            [$event->event_type->value],
            'The terminal failure event does not match a failed durable leaf in the authored member.',
        );
    }

    /**
     * @return array{resolved: bool, value: mixed, failure: Throwable|null, recorded_at: CarbonInterface|null}
     */
    private function durableLeafResolution(
        WorkflowRun $run,
        ActivityCall|ChildWorkflowCall|TimerCall|SignalCall|AwaitCall|AwaitWithTimeoutCall $call,
        int $sequence,
        string $identity,
    ): array {
        if ($call instanceof ActivityCall) {
            $event = $this->activityCompletionEvent($run, $sequence);
            if ($event instanceof WorkflowHistoryEvent) {
                return $event->event_type === HistoryEventType::ActivityCompleted
                    ? [
                        'resolved' => true,
                        'value' => $this->activityResult($event, $run),
                        'failure' => null,
                        'recorded_at' => $event->recorded_at,
                    ]
                    : [
                        'resolved' => true,
                        'value' => null,
                        'failure' => $this->activityException($event, null, $run),
                        'recorded_at' => $event->recorded_at,
                    ];
            }

            /** @var ActivityExecution|null $execution */
            $execution = ActivityExecution::query()
                ->where('workflow_run_id', $run->id)
                ->where('sequence', $sequence)
                ->first();
            if ($execution instanceof ActivityExecution && ! in_array($execution->status, [
                ActivityStatus::Pending,
                ActivityStatus::Running,
            ], true)) {
                return $execution->status === ActivityStatus::Completed
                    ? [
                        'resolved' => true,
                        'value' => $execution->activityResult(),
                        'failure' => null,
                        'recorded_at' => $execution->closed_at,
                    ]
                    : [
                        'resolved' => true,
                        'value' => null,
                        'failure' => $this->activityException(null, $execution, $run),
                        'recorded_at' => $execution->closed_at,
                    ];
            }
        } elseif ($call instanceof TimerCall) {
            $event = $this->timerFiredEvent($run, $sequence);
            if ($event instanceof WorkflowHistoryEvent) {
                return [
                    'resolved' => true,
                    'value' => true,
                    'failure' => null,
                    'recorded_at' => $event->recorded_at,
                ];
            }

            /** @var WorkflowTimer|null $timer */
            $timer = WorkflowTimer::query()
                ->where('workflow_run_id', $run->id)
                ->where('sequence', $sequence)
                ->first();
            if ($timer?->status === TimerStatus::Fired) {
                return [
                    'resolved' => true,
                    'value' => true,
                    'failure' => null,
                    'recorded_at' => $timer->fired_at,
                ];
            }
            if ($timer?->status === TimerStatus::Cancelled) {
                return [
                    'resolved' => true,
                    'value' => null,
                    'failure' => DurableOperationCancelledException::forOperation('timer', $identity),
                    'recorded_at' => $timer->updated_at,
                ];
            }
        } elseif ($call instanceof SignalCall) {
            $event = $this->appliedSignalEvent($run, $sequence, $call);
            if ($event instanceof WorkflowHistoryEvent) {
                return [
                    'resolved' => true,
                    'value' => $this->signalValue($event, $run),
                    'failure' => null,
                    'recorded_at' => $event->recorded_at,
                ];
            }

            $timeout = $call->timeoutSeconds !== null
                ? $this->signalTimeoutFiredEvent($run, $sequence, $call->name)
                : null;
            if ($timeout instanceof WorkflowHistoryEvent) {
                return [
                    'resolved' => true,
                    'value' => null,
                    'failure' => null,
                    'recorded_at' => $timeout->recorded_at,
                ];
            }
        } elseif ($call instanceof AwaitCall || $call instanceof AwaitWithTimeoutCall) {
            $event = $this->conditionWaitResolutionEvent($run, $sequence);
            if ($event instanceof WorkflowHistoryEvent) {
                return [
                    'resolved' => true,
                    'value' => $event->event_type === HistoryEventType::ConditionWaitSatisfied,
                    'failure' => null,
                    'recorded_at' => $event->recorded_at,
                ];
            }
        } else {
            $event = ChildRunHistory::resolutionEventForSequence($run, $sequence);
            $childRun = ChildRunHistory::childRunForSequence($run, $sequence);
            if ($event instanceof WorkflowHistoryEvent) {
                return $event->event_type === HistoryEventType::ChildRunCompleted
                    ? [
                        'resolved' => true,
                        'value' => ChildRunHistory::outputForResolution($event, $childRun, $run),
                        'failure' => null,
                        'recorded_at' => $event->recorded_at,
                    ]
                    : [
                        'resolved' => true,
                        'value' => null,
                        'failure' => ChildRunHistory::exceptionForResolution($event, $childRun),
                        'recorded_at' => $event->recorded_at,
                    ];
            }
        }

        return [
            'resolved' => false,
            'value' => null,
            'failure' => null,
            'recorded_at' => null,
        ];
    }

    private function cancelDurableOperation(
        WorkflowRun $run,
        WorkflowTask $workflowTask,
        DurableOperationHandle $handle,
    ): void {
        if ($this->selectionOperationCancelledEvent($run, $handle) instanceof WorkflowHistoryEvent) {
            return;
        }

        if (ParallelChildGroup::selectionMemberIsTerminal(
            $run,
            $handle->baseSequence,
            $handle->size,
            $handle->kind,
        )) {
            return;
        }

        $cancelled = false;
        if ($handle->call instanceof AllCall) {
            foreach ($handle->call->leafDescriptors($handle->baseSequence) as $descriptor) {
                $cancelled = $this->cancelDurableLeaf(
                    $run,
                    $workflowTask,
                    $descriptor['call'],
                    $handle->baseSequence + $descriptor['offset'],
                ) || $cancelled;
            }
        } else {
            $cancelled = $this->cancelDurableLeaf($run, $workflowTask, $handle->call, $handle->baseSequence);
        }

        if (! $cancelled) {
            return;
        }

        $event = WorkflowHistoryEvent::record($run, HistoryEventType::SelectionOperationCancelled, [
            'selection_group_id' => $handle->selectionGroupId,
            'member_key' => $handle->key,
            'member_index' => $handle->index,
            'member_base_sequence' => $handle->baseSequence,
            'member_size' => $handle->size,
            'operation_kind' => $handle->kind,
            'operation_identity' => $handle->identity,
            'cancelled_at' => now()
                ->toJSON(),
        ], $workflowTask);
        if ($run->relationLoaded('historyEvents')) {
            $run->historyEvents->push($event);
        }
    }

    private function cancelDurableLeaf(
        WorkflowRun $run,
        WorkflowTask $workflowTask,
        ActivityCall|ChildWorkflowCall|TimerCall|SignalCall|AwaitCall|AwaitWithTimeoutCall $call,
        int $sequence,
    ): bool {
        if ($call instanceof ActivityCall) {
            /** @var ActivityExecution|null $execution */
            $execution = ActivityExecution::query()
                ->where('workflow_run_id', $run->id)
                ->where('sequence', $sequence)
                ->first();
            if (! $execution instanceof ActivityExecution || ! in_array($execution->status, [
                ActivityStatus::Pending,
                ActivityStatus::Running,
            ], true)) {
                return false;
            }

            /** @var WorkflowTask|null $activityTask */
            $activityTask = WorkflowTask::query()
                ->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Activity->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->get()
                ->first(static fn (WorkflowTask $task): bool => ($task->payload['activity_execution_id'] ?? null)
                    === $execution->id);
            ActivityCancellation::record($run, $execution, $activityTask);

            return true;
        }

        if ($call instanceof TimerCall) {
            /** @var WorkflowTimer|null $timer */
            $timer = WorkflowTimer::query()
                ->where('workflow_run_id', $run->id)
                ->where('sequence', $sequence)
                ->where('status', TimerStatus::Pending->value)
                ->first();
            if ($timer instanceof WorkflowTimer) {
                $timer->forceFill([
                    'status' => TimerStatus::Cancelled,
                ])->save();
                TimerCancellation::record($run, $timer, $workflowTask);
                WorkflowTask::query()
                    ->where('workflow_run_id', $run->id)
                    ->where('task_type', TaskType::Timer->value)
                    ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                    ->get()
                    ->filter(
                        static fn (WorkflowTask $task): bool => ($task->payload['timer_id'] ?? null) === $timer->id
                    )
                    ->each(static fn (WorkflowTask $task) => $task->forceFill([
                        'status' => TaskStatus::Cancelled,
                        'lease_expires_at' => null,
                    ])->save());

                return true;
            }

            return false;
        }

        if ($call instanceof SignalCall) {
            $run->unsetRelation('historyEvents');
            $open = collect(SignalWaits::forRun($run, replayCompatible: true))
                ->contains(static fn (array $wait): bool => ($wait['sequence'] ?? null) === $sequence
                    && ($wait['status'] ?? null) === 'open');

            return $open && $this->cancelDurableWaitTimer($run, $workflowTask, $sequence);
        }

        if ($call instanceof AwaitCall || $call instanceof AwaitWithTimeoutCall) {
            $run->unsetRelation('historyEvents');
            $open = collect(ConditionWaits::forRun($run))
                ->contains(static fn (array $wait): bool => ($wait['sequence'] ?? null) === $sequence
                    && ($wait['status'] ?? null) === 'open');

            return $open && $this->cancelDurableWaitTimer($run, $workflowTask, $sequence);
        }

        $childRun = ChildRunHistory::childRunForSequence($run, $sequence);
        if (! $childRun instanceof WorkflowRun || ! in_array($childRun->status, [
            RunStatus::Pending,
            RunStatus::Running,
            RunStatus::Waiting,
        ], true)) {
            return false;
        }

        $result = app(WorkflowControlPlane::class)->cancel($childRun->workflow_instance_id, [
            'reason' => 'Cancelled by durable selection handle.',
        ]);

        return ($result['accepted'] ?? false) === true;
    }

    private function cancelDurableWaitTimer(WorkflowRun $run, WorkflowTask $workflowTask, int $sequence): bool
    {
        /** @var WorkflowTimer|null $timer */
        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $sequence)
            ->where('status', TimerStatus::Pending->value)
            ->first();
        if (! $timer instanceof WorkflowTimer) {
            return true;
        }

        $timer->forceFill([
            'status' => TimerStatus::Cancelled,
        ])->save();
        TimerCancellation::record($run, $timer, $workflowTask);
        WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->get()
            ->filter(static fn (WorkflowTask $task): bool => ($task->payload['timer_id'] ?? null) === $timer->id)
            ->each(static fn (WorkflowTask $task) => $task->forceFill([
                'status' => TaskStatus::Cancelled,
                'lease_expires_at' => null,
            ])->save());

        return true;
    }

    private function selectionOperationCancelledEvent(
        WorkflowRun $run,
        DurableOperationHandle $handle,
    ): ?WorkflowHistoryEvent {
        return ParallelChildGroup::cancellationForHandle($run, $handle);
    }

    private function syncWorkflowCursorForCurrent(
        Workflow $workflow,
        WorkflowRun $run,
        mixed $current,
        int $sequence,
    ): void {
        $this->syncWorkflowCursor($workflow, $this->visibleSequenceForCurrent($run, $current, $sequence));
    }

    private function visibleSequenceForCurrent(WorkflowRun $run, mixed $current, int $sequence): int
    {
        return match (true) {
            $current instanceof LocalActivityCall => (
                $this->activityHistoryEvent($run, $sequence) !== null
            ) ? $sequence + 1 : $sequence,
            $current instanceof ActivityCall => (
                $this->activityHistoryEvent($run, $sequence) !== null
            ) ? $sequence + 1 : $sequence,
            $current instanceof AwaitCall => (
                $this->conditionWaitOpenedEvent($run, $sequence) !== null
                || $this->conditionWaitResolutionEvent($run, $sequence) !== null
            ) ? $sequence + 1 : $sequence,
            $current instanceof AwaitWithTimeoutCall => (
                $this->conditionWaitOpenedEvent($run, $sequence) !== null
                || $this->conditionWaitResolutionEvent($run, $sequence) !== null
                || $run->timers->firstWhere('sequence', $sequence) instanceof WorkflowTimer
            ) ? $sequence + 1 : $sequence,
            $current instanceof TimerCall => (
                $this->timerScheduledEvent($run, $sequence) !== null
                || $this->timerFiredEvent($run, $sequence) !== null
            ) ? $sequence + 1 : $sequence,
            $current instanceof SignalCall => (
                $this->appliedSignalEvent($run, $sequence, $current) !== null
                || $this->pendingSignalCommand($run, $current) !== null
                || SignalWaits::openWaitIdForName($run, $current->name, replayCompatible: true) !== null
            ) ? $sequence + 1 : $sequence,
            $current instanceof ChildWorkflowCall => (
                ChildRunHistory::scheduledEventForSequence($run, $sequence) !== null
                || ChildRunHistory::startedEventForSequence($run, $sequence) !== null
                || ChildRunHistory::resolutionEventForSequence($run, $sequence) !== null
            ) ? $sequence + 1 : $sequence,
            $current instanceof AllCall => $this->visibleSequenceForAllCall($run, $current, $sequence),
            default => $sequence,
        };
    }

    private function visibleSequenceForAllCall(WorkflowRun $run, AllCall $current, int $sequence): int
    {
        $groupSize = $current->leafCount();

        if ($groupSize === 0) {
            return $sequence;
        }

        foreach ($current->leafDescriptors($sequence) as $descriptor) {
            $call = $descriptor['call'];
            $itemSequence = $sequence + $descriptor['offset'];

            if ($call instanceof ActivityCall) {
                if (
                    $this->activityHistoryEvent($run, $itemSequence) !== null
                ) {
                    return $sequence + $groupSize;
                }

                continue;
            }

            if (
                ChildRunHistory::scheduledEventForSequence($run, $itemSequence) !== null
                || ChildRunHistory::startedEventForSequence($run, $itemSequence) !== null
                || ChildRunHistory::resolutionEventForSequence($run, $itemSequence) !== null
            ) {
                return $sequence + $groupSize;
            }
        }

        return $sequence;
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

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $parallelMetadata
     * @return list<array<string, mixed>>|null
     */
    private static function parallelGroupPath(?array $parallelMetadata): ?array
    {
        if ($parallelMetadata === null) {
            return null;
        }

        $path = ParallelChildGroup::metadataPathFromPayload($parallelMetadata);

        return $path === [] ? null : $path;
    }

    /**
     * Log a structured warning when a count- or size-based resource is
     * approaching its hard structural limit. Callers pass the result of
     * one of the `StructuralLimits::warnApproaching*()` helpers — null
     * means "safe, no warning needed."
     *
     * @param array{limit_kind: string, current: int, limit: int, threshold_percent: int, utilization_percent: int}|null $warning
     * @param array<string, mixed> $extraContext
     */
    private function logApproachingLimit(?array $warning, WorkflowRun $run, array $extraContext = []): void
    {
        StructuralLimits::logWarning($warning, array_merge([
            'workflow_run_id' => $run->id,
            'workflow_type' => $run->workflow_type,
        ], $extraContext));
    }

    private function inheritTypedVisibilityMetadata(WorkflowRun $sourceRun, WorkflowRun $targetRun): void
    {
        $memos = app(MemoUpsertService::class);
        // A replacement service may inherit more than the parent's rows.
        if ($memos::class !== MemoUpsertService::class || $this->groupParentHas($sourceRun, WorkflowMemo::class)) {
            $memos->inheritFromParent($sourceRun, $targetRun, 1);
        }
        if ($this->groupParentHas($sourceRun, WorkflowSearchAttribute::class)) {
            app(SearchAttributeUpsertService::class)->inheritFromParent($sourceRun, $targetRun, 1);
        }

        $targetRun->unsetRelation('memos');
        $targetRun->unsetRelation('searchAttributes');
    }

    /**
     * Whether $run may have $model rows for a new child to inherit. Members of
     * a parallel group run no workflow code between their dispatches, so the
     * parent's rows cannot change: one read per group replaces one per child
     * (#1286). Outside a group dispatch the inheriting service reads them.
     *
     * @param class-string<WorkflowMemo|WorkflowSearchAttribute> $model
     */
    private function groupParentHas(WorkflowRun $run, string $model): bool
    {
        if ($this->groupParentRows === null || $this->groupParentRows['run'] !== $run->id) {
            return true;
        }

        return $this->groupParentRows['models'][$model] ??= $model::query()
            ->where('workflow_run_id', $run->id)
            ->exists();
    }
}
