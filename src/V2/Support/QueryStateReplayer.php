<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\CancellationContext;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Exceptions\DurableOperationCancelledException;
use Workflow\V2\Exceptions\HistoryEventShapeMismatchException;
use Workflow\V2\Exceptions\UnsupportedWorkflowYieldException;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Workflow;

final class QueryStateReplayer
{
    private const DELIVERED_CALL_KINDS = ['activity', 'timer', 'signal', 'condition'];

    public function query(WorkflowRun $run, string $method, array $arguments = []): mixed
    {
        $workflow = $this->replay($run);
        $workflow->setCommandDispatchEnabled(false);
        $parameters = $workflow->resolveMethodDependencies($arguments, new ReflectionMethod($workflow, $method));

        return $workflow->{$method}(...$parameters);
    }

    public function replay(WorkflowRun $run): \Workflow\V2\Workflow
    {
        return $this->replayState($run)
->workflow;
    }

    public function replayState(WorkflowRun $run): ReplayState
    {
        $this->loadReplayRelations($run);

        $workflowClass = WorkflowDefinitionFingerprint::resolveClassForRun($run);
        $workflow = RuntimeObjectFactory::workflow($workflowClass, $run);
        $workflow->markReplayOnly();
        $this->syncWorkflowCursor($workflow, 1);
        $entryMethod = EntryMethod::forWorkflow($workflow);
        $arguments = WorkflowEntryArguments::resolve($workflow, $run->workflowArguments(), $entryMethod);
        $versionDecisions = new VersionDecisions($run);
        $workflowExecution = WorkflowExecution::start(
            $workflow,
            $arguments,
            RedriveReplayClock::startedAt($run),
            WorkflowDefinitionFingerprint::versionForRun($run),
            allowContinueAsNewTarget: EmbeddedWorkflowHeartbeat::enabled()
                || ContinueAsNewBuildTransition::recorded($run) !== null,
        );
        $historySequencesByPosition = $this->historySequencesByReplayPosition($run);
        $deliveredCancellations = $this->indexDeliveredCancellations($run);

        if (! $workflowExecution->valid()) {
            $this->syncWorkflowCursor($workflow, 0);
            return new ReplayState($workflow, 0, null);
        }

        $current = $workflowExecution->current();
        $sequence = 1;

        $comparingCall = false;
        try {
            while (true) {
                $comparingCall = false;
                while (($duplicate = $versionDecisions->duplicateAt(
                    $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence),
                    $current instanceof VersionCall ? $current : null,
                )) !== null) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);
                    $versionDecisions->assertDuplicate($run, $duplicate, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::VERSION_MARKER, [
                        'change_id' => $duplicate->payload['change_id'],
                    ]);
                    ++$sequence;
                    $this->syncWorkflowCursor($workflow, $sequence);
                }

                if (! $workflowExecution->valid()) {
                    $this->syncWorkflowCursor($workflow, $sequence);
                    return new ReplayState($workflow, $sequence, null);
                }

                $comparingCall = true;
                ActivityReplayIdentity::assertCall(
                    $run,
                    $current,
                    $sequence,
                    fn (int $position): int => $this->historySequenceForReplayPosition(
                        $historySequencesByPosition,
                        $position
                    ),
                );

                $delivery = $this->deliveredCancellation(
                    $deliveredCancellations,
                    $current,
                    $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence),
                );
                if ($delivery !== null) {
                    // The executor delivered cancellation to this call before it opened any wait or command.
                    $this->applyRecordedUpdates(
                        $run,
                        $workflow,
                        $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence),
                    );
                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->throw(
                        \Workflow\V2\Exceptions\WorkflowCancellationRequestedException::forContext(
                            $delivery['context']
                        ),
                        $delivery['recorded_at'],
                    );
                    ++$sequence;

                    continue;
                }

                if ($current instanceof CancelDurableOperationCall) {
                    $cancelled = $this->selectionOperationCancelledEvent($run, $current->handle);
                    if (! $cancelled instanceof WorkflowHistoryEvent && ! $this->unmarkedCancellationWasCommitted(
                        $run,
                        $current->handle,
                        $sequence,
                        $historySequencesByPosition,
                    )) {
                        $this->syncWorkflowCursor($workflow, $sequence);

                        return new ReplayState($workflow, $sequence, $current);
                    }
                    $this->syncWorkflowCursor($workflow, $sequence);
                    $current = $workflowExecution->send(
                        null,
                        $cancelled instanceof WorkflowHistoryEvent ? $cancelled->recorded_at : null,
                    );

                    continue;
                }

                if ($current instanceof DurableOperationHandle) {
                    $resolution = $this->durableOperationResolution($run, $current);
                    if (! $resolution['resolved']) {
                        $this->syncWorkflowCursor($workflow, $sequence);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $this->syncWorkflowCursor($workflow, $sequence);
                    $current = $resolution['failure'] instanceof Throwable
                        ? $workflowExecution->throw($resolution['failure'], $resolution['recorded_at'])
                        : $workflowExecution->send($resolution['value'], $resolution['recorded_at']);

                    continue;
                }

                if ($current instanceof LocalActivityCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::LOCAL_ACTIVITY, [
                        'activity_type' => $current->activity,
                    ]);

                    $activityCompletion = $this->activityCompletionEvent($run, $historySequence);

                    if ($activityCompletion !== null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        if ($activityCompletion->event_type === HistoryEventType::ActivityCompleted) {
                            $current = $workflowExecution->send(
                                $this->activityResult($activityCompletion, $run),
                                RedriveReplayClock::activityCompletedAt($activityCompletion),
                            );
                        } else {
                            $current = $workflowExecution->throw(
                                $this->activityException($activityCompletion, null, $run),
                                $activityCompletion->recorded_at,
                            );
                        }

                        ++$sequence;

                        continue;
                    }

                    if ($this->activityOpenEvent($run, $historySequence) !== null) {
                        $this->applyRecordedUpdates($run, $workflow, $historySequence);
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    $this->syncWorkflowCursor($workflow, $sequence + 1);

                    return new ReplayState($workflow, $sequence, $current);
                }

                if ($current instanceof ActivityCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::ACTIVITY, [
                        'activity_type' => $current->activity,
                    ]);

                    $activityCompletion = $this->activityCompletionEvent($run, $historySequence);

                    if ($activityCompletion !== null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        if ($activityCompletion->event_type === HistoryEventType::ActivityCompleted) {
                            $current = $workflowExecution->send(
                                $this->activityResult($activityCompletion, $run),
                                RedriveReplayClock::activityCompletedAt($activityCompletion),
                            );
                        } else {
                            $current = $workflowExecution->throw(
                                $this->activityException($activityCompletion, null, $run),
                                $activityCompletion->recorded_at,
                            );
                        }

                        ++$sequence;

                        continue;
                    }

                    if ($this->activityOpenEvent($run, $historySequence) !== null) {
                        $this->applyRecordedUpdates($run, $workflow, $historySequence);
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    /** @var ActivityExecution|null $execution */
                    $execution = $run->activityExecutions->firstWhere('sequence', $historySequence);

                    if ($execution === null || in_array(
                        $execution->status,
                        [ActivityStatus::Pending, ActivityStatus::Running],
                        true
                    )) {
                        if ($execution !== null) {
                            WorkflowStepHistory::assertTypedHistoryRecorded(
                                $run,
                                $historySequence,
                                WorkflowStepHistory::ACTIVITY
                            );
                        }

                        $this->applyRecordedUpdates($run, $workflow, $historySequence);
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    WorkflowStepHistory::assertTypedHistoryRecorded(
                        $run,
                        $historySequence,
                        WorkflowStepHistory::ACTIVITY
                    );

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    if ($execution->status === ActivityStatus::Completed) {
                        $current = $workflowExecution->send($execution->activityResult(), $execution->closed_at);
                    } else {
                        $current = $workflowExecution->throw(
                            $this->activityException(null, $execution, $run),
                            $execution->closed_at,
                        );
                    }

                    ++$sequence;

                    continue;
                }

                if ($current instanceof AwaitCall || $current instanceof AwaitWithTimeoutCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    ConditionWaits::assertReplayCompatible($run, $historySequence, $current);

                    $resolutionEvent = $this->conditionWaitResolutionEvent($run, $historySequence);

                    if ($resolutionEvent === null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send(
                        $resolutionEvent->event_type === HistoryEventType::ConditionWaitSatisfied,
                        $resolutionEvent->recorded_at,
                    );

                    ++$sequence;

                    continue;
                }

                if ($current instanceof TimerCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::TIMER);

                    $timerFired = $this->timerFiredEvent($run, $historySequence);

                    if ($timerFired !== null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        $current = $workflowExecution->send(true, RedriveReplayClock::recordedAt($timerFired));

                        ++$sequence;

                        continue;
                    }

                    if ($this->timerScheduledEvent($run, $historySequence) !== null) {
                        $this->applyRecordedUpdates($run, $workflow, $historySequence);
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $timer = $run->timers->firstWhere('sequence', $historySequence);

                    if ($timer === null || $timer->status === TimerStatus::Pending) {
                        if ($timer !== null) {
                            WorkflowStepHistory::assertTypedHistoryRecorded(
                                $run,
                                $historySequence,
                                WorkflowStepHistory::TIMER
                            );
                        }

                        $this->applyRecordedUpdates($run, $workflow, $historySequence);
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    WorkflowStepHistory::assertTypedHistoryRecorded($run, $historySequence, WorkflowStepHistory::TIMER);

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send(true, $timer->fired_at);

                    ++$sequence;

                    continue;
                }

                if ($current instanceof SideEffectCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::SIDE_EFFECT);

                    $sideEffectEvent = $this->sideEffectEvent($run, $historySequence);

                    if ($sideEffectEvent === null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send(
                        $this->sideEffectResult($sideEffectEvent, $run),
                        RedriveReplayClock::recordedAt($sideEffectEvent),
                    );

                    ++$sequence;

                    continue;
                }

                if ($current instanceof VersionCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    $versionEvent = $versionDecisions->markerAt($historySequence);
                    $resolution = $versionDecisions->resolve($run, $current, $historySequence);
                    if (! $resolution->advancesSequence) {
                        $versionEvent = null;
                    }

                    // A legacy default occupies no history slot. The next durable
                    // step can already be recorded at this position.
                    if ($resolution->advancesSequence) {
                        WorkflowStepHistory::assertCompatible(
                            $run,
                            $historySequence,
                            WorkflowStepHistory::VERSION_MARKER,
                            [
                                'change_id' => $current->changeId,
                            ],
                        );
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + ($resolution->advancesSequence ? 1 : 0));
                    $current = $workflowExecution->send(
                        $current->resolveValue($resolution->version),
                        RedriveReplayClock::recordedAt($versionEvent)
                    );

                    if ($resolution->advancesSequence) {
                        ++$sequence;
                    }

                    continue;
                }

                if ($current instanceof UpsertSearchAttributesCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible(
                        $run,
                        $historySequence,
                        WorkflowStepHistory::SEARCH_ATTRIBUTES_UPSERT
                    );

                    $upsertEvent = $this->searchAttributesUpsertedEvent($run, $historySequence);

                    if ($upsertEvent === null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    SearchAttributeReplayIdentity::assertCompatible(
                        $historySequence,
                        $upsertEvent->payload,
                        $current,
                    );

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send(null, RedriveReplayClock::recordedAt($upsertEvent));

                    ++$sequence;

                    continue;
                }

                if ($current instanceof SignalExternalWorkflowCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::EXTERNAL_SIGNAL);

                    // Query replay reads a recorded outcome and never delivers;
                    // a pending request stops replay like a pending activity.
                    $result = ExternalSignalHistory::recordedResult($run, $historySequence, $current);

                    if ($result === null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send($result, RedriveReplayClock::recordedAt(
                        ExternalSignalHistory::resolutionEvent($run, $historySequence),
                    ));

                    ++$sequence;

                    continue;
                }

                if ($current instanceof UpsertMemoCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::MEMO_UPSERT);

                    $upsertEvent = $this->memoUpsertedEvent($run, $historySequence);

                    if ($upsertEvent === null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    MemoReplayIdentity::assertCompatible(
                        $historySequence,
                        $upsertEvent->payload['entries'] ?? null,
                        $current->entries,
                    );

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send(null, RedriveReplayClock::recordedAt($upsertEvent));

                    ++$sequence;

                    continue;
                }

                if ($current instanceof SignalCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::SIGNAL_WAIT, [
                        'signal_name' => $current->name,
                    ]);

                    $signalEvent = $this->signalResolutionEvent($run, $historySequence, $current);

                    if ($signalEvent !== null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        $current = $workflowExecution->send(
                            $this->signalValue($signalEvent, $run),
                            RedriveReplayClock::recordedAt($signalEvent),
                        );

                        ++$sequence;

                        continue;
                    }

                    $signalTimeoutFired = $current->timeoutSeconds !== null
                        ? $this->signalTimeoutFiredEvent($run, $historySequence, $current->name)
                        : null;

                    if ($signalTimeoutFired !== null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        $current = $workflowExecution->send(null, $signalTimeoutFired->recorded_at);

                        ++$sequence;

                        continue;
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    return new ReplayState($workflow, $sequence, $current);
                }

                if ($current instanceof ServiceOperationCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible(
                        $run,
                        $historySequence,
                        WorkflowStepHistory::SERVICE_OPERATION,
                        [
                            'operation_name' => $current->operationName,
                        ],
                    );

                    $serviceEvent = $this->serviceOperationEvent($run, $historySequence);

                    if ($serviceEvent === null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    if (
                        in_array($serviceEvent->event_type, [
                            HistoryEventType::ServiceOperationScheduled,
                            HistoryEventType::ServiceCallStarted,
                        ], true)
                        && ! self::serviceOperationStartedEventIsVisible($serviceEvent, $current)
                    ) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);

                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    if (in_array($serviceEvent->event_type, [
                        HistoryEventType::ServiceCallFailed,
                        HistoryEventType::ServiceCallCancelled,
                    ], true)) {
                        $current = $workflowExecution->throw(
                            $this->serviceOperationException($serviceEvent),
                            $serviceEvent->recorded_at,
                        );
                    } else {
                        $current = $workflowExecution->send(
                            $this->serviceOperationResult($serviceEvent, $run),
                            $serviceEvent->recorded_at,
                        );
                    }

                    ++$sequence;

                    continue;
                }

                if ($current instanceof StartChildWorkflowCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);
                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::CHILD_WORKFLOW, [
                        'child_workflow_type' => $current->child->workflow,
                        'child_completion_mode' => 'started',
                    ]);
                    $receipt = ChildStartHistory::receipt($run, $historySequence);
                    if ($receipt === null) {
                        $this->syncWorkflowCursor($workflow, $sequence);
                        return new ReplayState($workflow, $sequence, $current);
                    }
                    \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertRecordedCommand(
                        ChildRunHistory::scheduledEventForSequence(
                            $run,
                            $historySequence
                        )?->payload['child_reservation'] ?? null,
                        $current->child->reservation,
                    );
                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $workflowExecution->send($receipt, RedriveReplayClock::recordedAt(
                        ChildRunHistory::scheduledEventForSequence($run, $historySequence)
                    ));
                    ++$sequence;
                    continue;
                }

                if ($current instanceof AwaitStartedChildWorkflowCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);
                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible(
                        $run,
                        $historySequence,
                        WorkflowStepHistory::CHILD_WORKFLOW_AWAIT
                    );
                    $child = $current->child;
                    ChildStartHistory::assertReceipt($run, $child, $historySequence);
                    $awaited = ChildStartHistory::awaitedEvent($run, $child, $historySequence);
                    $cancelled = ChildStartHistory::cancellationDelivery($run, $child, $historySequence);
                    if ($cancelled !== null) {
                        $context = CooperativeCancellationDelivery::context($run);
                        if ($context === null) {
                            throw new \LogicException('The child-await cancellation has no canonical context.');
                        }
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        $current = $workflowExecution->throw(
                            \Workflow\V2\Exceptions\WorkflowCancellationRequestedException::forContext($context),
                            $cancelled->recorded_at
                        );
                        ++$sequence;
                        continue;
                    }
                    $resolution = ChildRunHistory::resolutionEventForSequence($run, $child->startSequence);
                    $target = ChildStartHistory::target($run, $child, $resolution, $historySequence);
                    // Live terminal rows do not authorize query replay before the
                    // parent's typed resolution commits.
                    if ($awaited === null || $resolution === null) {
                        $this->syncWorkflowCursor($workflow, $sequence);
                        return new ReplayState($workflow, $sequence, $current);
                    }
                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    $current = $resolution->event_type === HistoryEventType::ChildRunCompleted
                        ? $workflowExecution->send(
                            ChildRunHistory::outputForResolution($resolution, $target, $run),
                            RedriveReplayClock::recordedAt($resolution)
                        )
                        : $workflowExecution->throw(
                            ChildRunHistory::exceptionForResolution($resolution, $target),
                            RedriveReplayClock::recordedAt($resolution)
                        );
                    ++$sequence;
                    continue;
                }

                if ($current instanceof ChildWorkflowCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);
                    WorkflowStepHistory::assertCompatible($run, $historySequence, WorkflowStepHistory::CHILD_WORKFLOW, [
                        'child_workflow_type' => $current->workflow,
                        'child_completion_mode' => 'result',
                    ]);

                    $resolutionEvent = ChildRunHistory::resolutionEventForSequence($run, $historySequence);
                    $childRun = ChildRunHistory::childRunForSequence($run, $historySequence);

                    if ($resolutionEvent !== null) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        if ($resolutionEvent->event_type === HistoryEventType::ChildRunCompleted) {
                            $current = $workflowExecution->send(
                                ChildRunHistory::outputForResolution($resolutionEvent, $childRun, $run),
                                RedriveReplayClock::recordedAt($resolutionEvent),
                            );
                        } else {
                            $current = $workflowExecution->throw(
                                ChildRunHistory::exceptionForResolution($resolutionEvent, $childRun),
                                RedriveReplayClock::recordedAt($resolutionEvent),
                            );
                        }

                        ++$sequence;

                        continue;
                    }

                    // History is authoritative: if the parent run has already
                    // committed a ChildWorkflowScheduled/ChildRunStarted event for
                    // this sequence but no resolution event yet, the workflow
                    // must stay suspended at the child call even if the child's
                    // DB row was updated to a terminal status (by a racing child
                    // worker, by a cross-run repair, or by a test that manipulates
                    // the child directly). Falling back to child DB state here
                    // would leak non-history state into query replay.
                    if (ChildRunHistory::parentHistoryBlocksResolutionWithoutEvent($run, $historySequence)) {
                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $childStatus = $childRun instanceof WorkflowRun
                        ? ChildRunHistory::resolvedStatus(null, $childRun)
                        : null;

                    if ($childRun instanceof WorkflowRun && $childStatus instanceof RunStatus && ! in_array(
                        $childStatus,
                        [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
                        true
                    )) {
                        WorkflowStepHistory::assertTypedHistoryRecorded(
                            $run,
                            $historySequence,
                            WorkflowStepHistory::CHILD_WORKFLOW
                        );

                        $this->syncWorkflowCursor($workflow, $sequence + 1);
                        if ($childStatus === RunStatus::Completed) {
                            $current = $workflowExecution->send(
                                ChildRunHistory::outputForChildRun($childRun, $run),
                                $childRun->closed_at,
                            );
                        } else {
                            $current = $workflowExecution->throw(
                                ChildRunHistory::exceptionForChildRun($childRun),
                                $childRun->closed_at,
                            );
                        }

                        ++$sequence;

                        continue;
                    }

                    if ($childRun instanceof WorkflowRun) {
                        WorkflowStepHistory::assertTypedHistoryRecorded(
                            $run,
                            $historySequence,
                            WorkflowStepHistory::CHILD_WORKFLOW
                        );
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + 1);
                    return new ReplayState($workflow, $sequence, $current);
                }

                if ($current instanceof AllCall) {
                    $historySequence = $this->historySequenceForReplayPosition($historySequencesByPosition, $sequence);

                    $this->applyRecordedUpdates($run, $workflow, $historySequence);

                    $leafDescriptors = $current->leafDescriptors($historySequence);
                    $groupSize = count($leafDescriptors);

                    if ($groupSize === 0) {
                        $this->syncWorkflowCursor($workflow, $sequence);
                        $current = $workflowExecution->send($current->nestedResults([]));

                        continue;
                    }

                    $pending = false;
                    $results = [];
                    $failure = null;
                    $failures = [];
                    $usesRecordedOutcomes = $current->failurePolicy !== null;

                    WorkflowStepHistory::assertParallelGroupCompatible($run, $historySequence, $leafDescriptors);

                    foreach ($leafDescriptors as $descriptor) {
                        $call = $descriptor['call'];
                        $offset = $descriptor['offset'];
                        $itemPosition = $sequence + $offset;
                        $itemSequence = $this->historySequenceForReplayPosition(
                            $historySequencesByPosition,
                            $itemPosition,
                        );
                        WorkflowStepHistory::assertCompatible(
                            $run,
                            $itemSequence,
                            match (true) {
                                $call instanceof ActivityCall => WorkflowStepHistory::ACTIVITY,
                                $call instanceof TimerCall => WorkflowStepHistory::TIMER,
                                $call instanceof SignalCall => WorkflowStepHistory::SIGNAL_WAIT,
                                $call instanceof AwaitCall,
                                $call instanceof AwaitWithTimeoutCall => WorkflowStepHistory::CONDITION_WAIT,
                                default => WorkflowStepHistory::CHILD_WORKFLOW,
                            },
                            $call instanceof ActivityCall
                                ? [
                                    'activity_type' => $call->activity,
                                ] : ($call instanceof ChildWorkflowCall ? [
                                    'child_workflow_type' => $call->workflow,
                                    'child_completion_mode' => 'result',
                                ] : []),
                        );

                        if ($call instanceof ActivityCall) {
                            $activityCompletion = $this->activityCompletionEvent($run, $itemSequence);

                            if ($activityCompletion !== null) {
                                if ($activityCompletion->event_type === HistoryEventType::ActivityCompleted) {
                                    $results[$offset] = $this->activityResult($activityCompletion, $run);

                                    continue;
                                }

                                if ($usesRecordedOutcomes && ClosingRunOpenWork::settledAtClose($activityCompletion)) {
                                    $pending = true;

                                    continue;
                                }

                                $failure = ParallelFailureSelector::selectRecorded(
                                    $failure,
                                    $offset,
                                    $this->activityException($activityCompletion, null, $run),
                                    $activityCompletion,
                                    $usesRecordedOutcomes,
                                );
                                $failures[$offset] = $this->activityException($activityCompletion, null, $run);

                                continue;
                            }

                            if ($this->activityOpenEvent($run, $itemSequence) !== null) {
                                $pending = true;

                                continue;
                            }

                            /** @var ActivityExecution|null $execution */
                            $execution = $run->activityExecutions->firstWhere('sequence', $itemSequence);

                            if (! $execution instanceof ActivityExecution) {
                                $pending = true;

                                continue;
                            }

                            if (in_array($execution->status, [
                                ActivityStatus::Pending,
                                ActivityStatus::Running,
                            ], true)) {
                                WorkflowStepHistory::assertTypedHistoryRecorded(
                                    $run,
                                    $itemSequence,
                                    WorkflowStepHistory::ACTIVITY,
                                );

                                $pending = true;

                                continue;
                            }

                            WorkflowStepHistory::assertTypedHistoryRecorded(
                                $run,
                                $itemSequence,
                                WorkflowStepHistory::ACTIVITY,
                            );

                            if ($execution->status === ActivityStatus::Completed) {
                                $results[$offset] = $execution->activityResult();

                                continue;
                            }
                            if ($usesRecordedOutcomes) {
                                $pending = true;

                                continue;
                            }

                            $failure = ParallelFailureSelector::select(
                                $failure,
                                $offset,
                                $this->activityException(null, $execution, $run),
                                $execution->closed_at?->getTimestampMs() ?? PHP_INT_MAX,
                            );
                            $failures[$offset] = $this->activityException(null, $execution, $run);

                            continue;
                        }

                        if ($call instanceof TimerCall) {
                            $timerFired = $this->timerFiredEvent($run, $itemSequence);
                            $timer = $run->timers->firstWhere('sequence', $itemSequence);

                            if ($timerFired !== null || $timer?->status === TimerStatus::Fired) {
                                $results[$offset] = true;

                                continue;
                            }

                            $pending = true;

                            continue;
                        }

                        if ($call instanceof SignalCall) {
                            $signalEvent = $this->signalResolutionEvent($run, $itemSequence, $call);
                            if ($signalEvent !== null) {
                                $results[$offset] = $this->signalValue($signalEvent, $run);

                                continue;
                            }

                            $timeoutFired = $call->timeoutSeconds !== null
                                ? $this->signalTimeoutFiredEvent($run, $itemSequence, $call->name)
                                : null;
                            if ($timeoutFired !== null) {
                                $results[$offset] = null;

                                continue;
                            }

                            $pending = true;

                            continue;
                        }

                        if ($call instanceof AwaitCall || $call instanceof AwaitWithTimeoutCall) {
                            ConditionWaits::assertReplayCompatible($run, $itemSequence, $call);
                            $conditionEvent = $this->conditionWaitResolutionEvent($run, $itemSequence);
                            if ($conditionEvent !== null) {
                                $results[$offset] = $conditionEvent->event_type
                                    === HistoryEventType::ConditionWaitSatisfied;

                                continue;
                            }

                            $pending = true;

                            continue;
                        }

                        $resolutionEvent = ChildRunHistory::resolutionEventForSequence($run, $itemSequence);
                        $childRun = ChildRunHistory::childRunForSequence($run, $itemSequence);

                        if ($resolutionEvent !== null) {
                            if ($resolutionEvent->event_type === HistoryEventType::ChildRunCompleted) {
                                $results[$offset] = ChildRunHistory::outputForResolution(
                                    $resolutionEvent,
                                    $childRun,
                                    $run
                                );

                                continue;
                            }

                            if ($usesRecordedOutcomes && ClosingRunOpenWork::settledAtClose($resolutionEvent)) {
                                $pending = true;

                                continue;
                            }

                            $failure = ParallelFailureSelector::selectRecorded(
                                $failure,
                                $offset,
                                ChildRunHistory::exceptionForResolution($resolutionEvent, $childRun),
                                $resolutionEvent,
                                $usesRecordedOutcomes,
                            );
                            $failures[$offset] = ChildRunHistory::exceptionForResolution($resolutionEvent, $childRun);

                            continue;
                        }

                        if (ChildRunHistory::parentHistoryBlocksResolutionWithoutEvent($run, $itemSequence)) {
                            $pending = true;

                            continue;
                        }

                        $childStatus = $childRun instanceof WorkflowRun
                            ? ChildRunHistory::resolvedStatus(null, $childRun)
                            : null;

                        if ($childRun instanceof WorkflowRun && $childStatus instanceof RunStatus && ! in_array(
                            $childStatus,
                            [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
                            true
                        )) {
                            WorkflowStepHistory::assertTypedHistoryRecorded(
                                $run,
                                $itemSequence,
                                WorkflowStepHistory::CHILD_WORKFLOW,
                            );

                            if ($childStatus === RunStatus::Completed) {
                                $results[$offset] = ChildRunHistory::outputForChildRun($childRun, $run);

                                continue;
                            }
                            if ($usesRecordedOutcomes) {
                                $pending = true;

                                continue;
                            }

                            $failure = ParallelFailureSelector::select(
                                $failure,
                                $offset,
                                ChildRunHistory::exceptionForChildRun($childRun),
                                $childRun->closed_at?->getTimestampMs() ?? PHP_INT_MAX,
                            );
                            $failures[$offset] = ChildRunHistory::exceptionForChildRun($childRun);

                            continue;
                        }

                        if ($childRun instanceof WorkflowRun) {
                            WorkflowStepHistory::assertTypedHistoryRecorded(
                                $run,
                                $itemSequence,
                                WorkflowStepHistory::CHILD_WORKFLOW,
                            );
                        }

                        $pending = true;
                    }

                    if ($current instanceof SelectCall) {
                        $groupId = $leafDescriptors[0]['group_path'][0]['parallel_group_id'];
                        $selection = ParallelChildGroup::selectionResolution($run, $groupId);

                        if ($selection instanceof WorkflowHistoryEvent) {
                            $winner = ParallelChildGroup::validatedSelectionResolution(
                                $run,
                                $current,
                                $historySequence,
                                $selection,
                            );
                            $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
                            $current = $workflowExecution->send(
                                $current->resolved(
                                    $historySequence,
                                    $winner,
                                    $results,
                                    $failures,
                                    ParallelChildGroup::durableOperationIdentities($run),
                                ),
                                $selection->recorded_at,
                                replayClockV1: ReplayClockV1::selectionDecisionTime($run->historyEvents, $winner),
                            );
                            $sequence += $groupSize;

                            continue;
                        }
                    } elseif ($failure !== null && $current->failurePolicy !== AllCall::SETTLE) {
                        $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
                        if ($pending && ParallelChildGroup::schedulingContinues(
                            $run,
                            $current,
                            $historySequence,
                            $leafDescriptors,
                        )) {
                            return new ReplayState($workflow, $sequence, $current);
                        }

                        $failureTime = isset($failure['recorded_at']) && is_int(
                            $failure['recorded_at']
                        ) && $failure['recorded_at'] !== PHP_INT_MAX
                            ? \Carbon\Carbon::createFromTimestampMs($failure['recorded_at'])
                            : null;
                        $current = $workflowExecution->throw($failure['exception'], $failureTime);
                        $sequence += $groupSize;

                        continue;
                    }

                    if ($pending) {
                        $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
                        return new ReplayState($workflow, $sequence, $current);
                    }

                    $settlement = $current->failurePolicy === AllCall::SETTLE
                        ? ParallelChildGroup::settlementEvent($run, $historySequence, $groupSize)
                        : null;
                    if ($current->failurePolicy === AllCall::SETTLE && ! $settlement instanceof WorkflowHistoryEvent) {
                        throw new HistoryEventShapeMismatchException(
                            $historySequence,
                            'a committed parallel group settlement',
                            []
                        );
                    }

                    $this->syncWorkflowCursor($workflow, $sequence + $groupSize);
                    $current = $workflowExecution->send(
                        $current->resolvedResults($results, $failures),
                        $settlement?->recorded_at,
                    );
                    $sequence += $groupSize;

                    continue;
                }

                if ($current instanceof ContinueAsNewCall) {
                    WorkflowStepHistory::assertCompatible($run, $sequence, WorkflowStepHistory::CONTINUE_AS_NEW);
                    $recordedTransition = ContinueAsNewBuildTransition::recorded($run, $sequence);
                    if ($recordedTransition !== null) {
                        ContinueAsNewBuildTransition::assertReplay($recordedTransition, $current, $sequence);
                    }

                    $this->syncWorkflowCursor($workflow, $sequence);
                    return new ReplayState($workflow, $sequence, $current);
                }

                $this->syncWorkflowCursor($workflow, $sequence);
                throw new UnsupportedWorkflowYieldException(sprintf(
                    'Workflow %s yielded %s. v2 currently supports activity(), child(), async(), all(), parallel(), await(), signal(), timer(), sideEffect(), continueAsNew(), getVersion(), patched(), deprecatePatch(), upsertMemo(), and upsertSearchAttributes() only.',
                    $run->workflow_class,
                    get_debug_type($current),
                ));
            }
        } catch (HistoryEventShapeMismatchException $mismatch) {
            if ($comparingCall) {
                $workflowExecution->recordMismatchSource($mismatch);
            }

            throw $mismatch;
        }
    }

    /**
     * @return array{resolved: bool, value: mixed, failure: Throwable|null, recorded_at: \Carbon\CarbonInterface|null}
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
            if ($resolution['failure'] instanceof Throwable || ! $resolution['resolved']) {
                return $resolution;
            }

            $results[$descriptor['offset']] = $resolution['value'];
            $candidate = $resolution['recorded_at'];
            if ($candidate !== null && ($latest === null || $candidate->greaterThan($latest))) {
                $latest = $candidate;
            }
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
     * @return array{resolved: bool, value: mixed, failure: Throwable|null, recorded_at: \Carbon\CarbonInterface|null}|null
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
     * @return array{resolved: bool, value: mixed, failure: Throwable|null, recorded_at: \Carbon\CarbonInterface|null}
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
            $execution = $run->activityExecutions->firstWhere('sequence', $sequence);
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
                    'recorded_at' => RedriveReplayClock::recordedAt($event),
                ];
            }
            $timer = $run->timers->firstWhere('sequence', $sequence);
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
            $event = $this->signalResolutionEvent($run, $sequence, $call);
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

    private function selectionOperationCancelledEvent(
        WorkflowRun $run,
        DurableOperationHandle $handle,
    ): ?WorkflowHistoryEvent {
        return ParallelChildGroup::cancellationForHandle($run, $handle);
    }

    /**
     * A missing cancellation marker means either that completion won before
     * cancellation or that the workflow task has not committed the no-op yet.
     * Only durable successor, terminal-run, or completed-task evidence may
     * advance query replay past that boundary.
     *
     * @param array<int, int> $historySequencesByPosition
     */
    private function unmarkedCancellationWasCommitted(
        WorkflowRun $run,
        DurableOperationHandle $handle,
        int $sequence,
        array $historySequencesByPosition,
    ): bool {
        if (! ParallelChildGroup::selectionMemberIsTerminal(
            $run,
            $handle->baseSequence,
            $handle->size,
            $handle->kind,
        )) {
            return false;
        }

        if (isset($historySequencesByPosition[$sequence]) || $run->status->isTerminal()) {
            return true;
        }

        $selection = ParallelChildGroup::selectionResolution($run, $handle->selectionGroupId);
        if (! $selection instanceof WorkflowHistoryEvent || $selection->recorded_at === null) {
            return false;
        }

        /** @var WorkflowTask|null $committingTask */
        $committingTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->orderBy('created_at')
            ->get()
            ->first(static fn (WorkflowTask $task): bool => $task->created_at !== null
                && $task->created_at->greaterThanOrEqualTo($selection->recorded_at));

        return $committingTask?->status === TaskStatus::Completed;
    }

    private function loadReplayRelations(WorkflowRun $run): void
    {
        if ($this->hasReplayRelationsLoaded($run)) {
            return;
        }

        $run->loadMissing([
            'instance',
            'activityExecutions',
            'timers',
            'failures',
            'commands',
            'signals',
            'historyEvents',
            'childLinks.childRun.instance.currentRun',
            'childLinks.childRun.failures',
            'childLinks.childRun.historyEvents',
        ]);
    }

    private function hasReplayRelationsLoaded(WorkflowRun $run): bool
    {
        foreach ([
            'instance',
            'activityExecutions',
            'timers',
            'failures',
            'commands',
            'signals',
            'historyEvents',
        ] as $relation) {
            if (! $run->relationLoaded($relation)) {
                return false;
            }
        }

        if (! $run->relationLoaded('childLinks')) {
            return false;
        }

        $childLinks = $run->getRelation('childLinks');

        if (! is_iterable($childLinks)) {
            return false;
        }

        foreach ($childLinks as $childLink) {
            if (! $childLink instanceof Model || ! $childLink->relationLoaded('childRun')) {
                return false;
            }

            $childRun = $childLink->getRelation('childRun');

            if (! $childRun instanceof WorkflowRun) {
                return false;
            }

            foreach (['instance', 'failures', 'historyEvents'] as $relation) {
                if (! $childRun->relationLoaded($relation)) {
                    return false;
                }
            }

            $instance = $childRun->getRelation('instance');

            if (! $instance instanceof Model || ! $instance->relationLoaded('currentRun')) {
                return false;
            }
        }

        return true;
    }

    private function signalResolutionEvent(
        WorkflowRun $run,
        int $sequence,
        SignalCall $signalCall,
    ): ?WorkflowHistoryEvent {
        $applied = $this->appliedSignalEvent($run, $sequence, $signalCall);
        $received = $this->receivedSignalEvent($run, $sequence, $signalCall);

        if ($applied !== null && $this->signalEventCarriesPayload($applied, $run)) {
            return $applied;
        }

        if ($received !== null && $this->receivedSignalIsCommitted($received, $applied, $run, $sequence)) {
            return $received;
        }

        return $applied;
    }

    private function receivedSignalIsCommitted(
        WorkflowHistoryEvent $received,
        ?WorkflowHistoryEvent $applied,
        WorkflowRun $run,
        int $sequence,
    ): bool {
        // A received event can be visible while its workflow task is still in
        // flight. Only use it as a legacy payload mirror after durable history
        // or the signal projection proves that application was committed.
        if ($applied !== null || $this->intValue($received->payload['workflow_sequence'] ?? null) === $sequence) {
            return true;
        }

        $signal = $this->signalRecordForEvent($received, $run);
        $status = $signal?->status;
        $status = $status instanceof \BackedEnum
            ? $status->value
            : $status;

        return $status === 'applied';
    }

    private function appliedSignalEvent(
        WorkflowRun $run,
        int $sequence,
        SignalCall $signalCall,
    ): ?WorkflowHistoryEvent {
        $waitIds = $this->signalWaitIdsForSequence($run, $sequence, $signalCall->name);

        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static function (WorkflowHistoryEvent $event) use ($sequence, $signalCall, $waitIds): bool {
                if (
                    $event->event_type !== HistoryEventType::SignalApplied
                    || ($event->payload['sequence'] ?? null) !== $sequence
                    || ($event->payload['signal_name'] ?? null) !== $signalCall->name
                ) {
                    return false;
                }

                if ($waitIds === []) {
                    return true;
                }

                $signalWaitId = $event->payload['signal_wait_id'] ?? null;

                return is_string($signalWaitId) && isset($waitIds[$signalWaitId]);
            }
        );

        return $event;
    }

    private function receivedSignalEvent(
        WorkflowRun $run,
        int $sequence,
        SignalCall $signalCall,
    ): ?WorkflowHistoryEvent {
        $waitIds = $this->signalWaitIdsForSequence($run, $sequence, $signalCall->name);
        $waitSequences = $this->signalWaitSequences($run, $signalCall->name);

        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static function (WorkflowHistoryEvent $event) use (
                $sequence,
                $signalCall,
                $waitIds,
                $waitSequences,
            ): bool {
                if (
                    $event->event_type !== HistoryEventType::SignalReceived
                    || ($event->payload['signal_name'] ?? null) !== $signalCall->name
                ) {
                    return false;
                }

                $signalWaitId = $event->payload['signal_wait_id'] ?? null;

                if (is_string($signalWaitId) && $signalWaitId !== '') {
                    // A durable wait id is the correlation authority. Do not
                    // apply the same received row again at a conflicting
                    // mutable workflow_sequence from a later projection.
                    if (isset($waitSequences[$signalWaitId])) {
                        return $waitSequences[$signalWaitId] === $sequence;
                    }

                    if (isset($waitIds[$signalWaitId])) {
                        return true;
                    }
                }

                return $waitIds === [] && ($event->payload['workflow_sequence'] ?? null) === $sequence;
            }
        );

        return $event;
    }

    /**
     * @return array<string, int>
     */
    private function signalWaitSequences(WorkflowRun $run, string $signalName): array
    {
        $sequences = [];

        foreach ($run->historyEvents as $event) {
            if (
                $event->event_type !== HistoryEventType::SignalWaitOpened
                || ($event->payload['signal_name'] ?? null) !== $signalName
            ) {
                continue;
            }

            $signalWaitId = $this->stringValue($event->payload['signal_wait_id'] ?? null);
            $sequence = $this->intValue($event->payload['sequence'] ?? null);

            if ($signalWaitId !== null && $sequence !== null) {
                $sequences[$signalWaitId] = $sequence;
            }
        }

        return $sequences;
    }

    private function signalEventCarriesPayload(WorkflowHistoryEvent $event, ?WorkflowRun $run): bool
    {
        $payload = is_array($event->payload) ? $event->payload : [];

        return array_key_exists('value', $payload)
            || array_key_exists('arguments', $payload)
            || $this->signalRecordForEvent($event, $run) instanceof WorkflowSignal;
    }

    /**
     * @return array<string, true>
     */
    private function signalWaitIdsForSequence(WorkflowRun $run, int $sequence, string $signalName): array
    {
        $waitIds = [];

        foreach ($run->historyEvents as $event) {
            if (
                $event->event_type !== HistoryEventType::SignalWaitOpened
                || ($event->payload['sequence'] ?? null) !== $sequence
                || ($event->payload['signal_name'] ?? null) !== $signalName
            ) {
                continue;
            }

            $signalWaitId = $this->stringValue($event->payload['signal_wait_id'] ?? null);

            if ($signalWaitId !== null) {
                $waitIds[$signalWaitId] = true;
            }
        }

        return $waitIds;
    }

    private function signalValue(WorkflowHistoryEvent $event, ?WorkflowRun $run): mixed
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $version = RunPayloadProtection::version($run);
        if ($version !== null) {
            return RunPayloadProtection::signalValue(
                $version,
                $run->namespace,
                $this->stringValue($payload['payload_codec'] ?? null) ?? $run->payload_codec ?? 'avro',
                $payload['arguments'] ?? null,
            );
        }

        $serialized = $payload['value'] ?? null;

        if (is_string($serialized)) {
            return WorkflowPayloadDecoder::unserializeWithRun($serialized, $run, [
                'workflow_id' => $run?->workflow_instance_id,
                'run_id' => $run?->id,
                'event_id' => $event->id,
                'signal_name' => $this->stringValue($payload['signal_name'] ?? null),
            ]);
        }

        if (array_key_exists('value', $payload)) {
            $decoded = $this->payloadValue(
                $payload['value'],
                $this->stringValue($payload['payload_codec'] ?? null),
                $run,
            );

            if ($decoded['available']) {
                return $decoded['value'];
            }
        }

        $arguments = $payload['arguments'] ?? null;

        if ($arguments !== null) {
            return $this->signalValueFromArguments(
                $arguments,
                $this->stringValue($payload['payload_codec'] ?? null),
                $run,
            );
        }

        $signal = $this->signalRecordForEvent($event, $run);

        if (! $signal instanceof WorkflowSignal) {
            return null;
        }

        return $this->signalValueFromArguments(
            $signal->arguments,
            $this->stringValue($signal->payload_codec ?? null),
            $run,
        );
    }

    /**
     * @return array{available: bool, value: mixed}
     */
    private function payloadValue(mixed $payload, ?string $payloadCodec, ?WorkflowRun $run): array
    {
        $codec = $payloadCodec
            ?? $this->stringValue(is_array($payload) ? ($payload['codec'] ?? null) : null)
            ?? $this->stringValue($run?->payload_codec ?? null);
        $serialized = ExternalPayloads::payloadBlob(
            $payload,
            $codec,
            is_string($run?->namespace) ? $run->namespace : null,
        );

        if ($serialized === null) {
            return [
                'available' => false,
                'value' => null,
            ];
        }

        return [
            'available' => true,
            'value' => $codec !== null
                ? Serializer::unserializeWithCodec($codec, $serialized)
                : Serializer::unserializeWithCodec('avro', $serialized),
        ];
    }

    private function signalRecordForEvent(WorkflowHistoryEvent $event, ?WorkflowRun $run): ?WorkflowSignal
    {
        $signals = $run?->signals ?? collect();
        $signalId = $this->stringValue($event->payload['signal_id'] ?? null);

        if ($signalId !== null) {
            /** @var WorkflowSignal|null $signal */
            $signal = $signals->firstWhere('id', $signalId);

            if ($signal instanceof WorkflowSignal) {
                return $signal;
            }
        }

        $commandId = $this->stringValue($event->payload['workflow_command_id'] ?? null)
            ?? $this->stringValue($event->workflow_command_id ?? null);

        if ($commandId !== null) {
            /** @var WorkflowSignal|null $signal */
            $signal = $signals->firstWhere('workflow_command_id', $commandId);

            if ($signal instanceof WorkflowSignal) {
                return $signal;
            }
        }

        $signalName = $this->stringValue($event->payload['signal_name'] ?? null);
        $signalWaitId = $this->stringValue($event->payload['signal_wait_id'] ?? null);

        if ($signalName === null || $signalWaitId === null) {
            return null;
        }

        /** @var WorkflowSignal|null $signal */
        $signal = $signals->first(static fn (mixed $candidate): bool => $candidate instanceof WorkflowSignal
            && $candidate->signal_name === $signalName
            && $candidate->signal_wait_id === $signalWaitId);

        return $signal instanceof WorkflowSignal ? $signal : null;
    }

    private function signalValueFromArguments(mixed $payload, ?string $payloadCodec, ?WorkflowRun $run): mixed
    {
        $codec = $payloadCodec ?? $this->stringValue($run?->payload_codec ?? null);
        $serialized = ExternalPayloads::payloadBlob(
            $payload,
            $codec,
            is_string($run?->namespace) ? $run->namespace : null,
        );

        if ($serialized === null) {
            return true;
        }

        $arguments = $codec !== null
            ? Serializer::unserializeWithCodec($codec, $serialized)
            : $this->unserializeWithRun($serialized, $run);

        if (! is_array($arguments)) {
            return $arguments;
        }

        $arguments = array_values($arguments);

        if ($arguments === []) {
            return true;
        }

        return count($arguments) === 1 ? $arguments[0] : $arguments;
    }

    private function activityResult(WorkflowHistoryEvent $event, ?WorkflowRun $run): mixed
    {
        $codec = $this->stringValue($event->payload['payload_codec'] ?? null);
        $serialized = ExternalPayloads::payloadBlob(
            $event->payload['result'] ?? null,
            $codec ?? $this->stringValue($run?->payload_codec ?? null),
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

        if ($codec !== null) {
            return Serializer::unserializeWithCodec($codec, $serialized);
        }

        return $this->unserializeWithRun($serialized, $run);
    }

    private function sideEffectResult(WorkflowHistoryEvent $event, ?WorkflowRun $run): mixed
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
            return RunPayloadProtection::open(
                $version,
                $run->namespace,
                $this->stringValue($event->payload['payload_codec'] ?? null) ?? $run->payload_codec ?? 'avro',
                'side_effect_result',
                $serialized ?? throw new PayloadProtectionException('payload_protection_required'),
            );
        }

        if ($serialized === null) {
            return null;
        }

        return $this->unserializeWithRun($serialized, $run);
    }

    private function unserializeWithRun(string $serialized, ?WorkflowRun $run): mixed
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

    private function activityCompletionEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => in_array(
                $event->event_type,
                [
                    HistoryEventType::ActivityCompleted,
                    HistoryEventType::ActivityFailed,
                    HistoryEventType::ActivityCancelled,
                    HistoryEventType::ActivityTimedOut,
                ],
                true,
            ) && ($event->payload['sequence'] ?? null) === $sequence
                // The run's own close recorded this; the workflow never saw it (#1117).
                && ! ClosingRunOpenWork::settledAtClose($event)
        );

        return $event;
    }

    private function activityOpenEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => in_array(
                $event->event_type,
                [
                    HistoryEventType::ActivityScheduled,
                    HistoryEventType::ActivityStarted,
                    HistoryEventType::ActivityHeartbeatRecorded,
                    HistoryEventType::ActivityRetryScheduled,
                ],
                true,
            ) && ($event->payload['sequence'] ?? null) === $sequence
        );

        return $event;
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

    private function searchAttributesUpsertedEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SearchAttributesUpserted
                && ($event->payload['sequence'] ?? null) === $sequence
        );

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
                || ($call->options?->shouldResumeOnAdmission() ?? false)
                || self::nonEmptyString($event->payload['operation_mode'] ?? null) === 'async'
                || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async';
        }

        return ($call->options?->shouldResumeOnAdmission() ?? false)
            || self::nonEmptyString($event->payload['wait_for'] ?? null) === 'accepted'
            || self::nonEmptyString($event->payload['operation_mode'] ?? null) === 'async'
            || self::nonEmptyString($surface['wait_for'] ?? null) === 'accepted'
            || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async';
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
        } catch (\Workflow\V2\Exceptions\UnresolvedWorkflowFailureException) {
            return FailureFactory::restoreExternalWorkerFailure($payload, $exceptionClass, $message, $code);
        }
    }

    private function timerFiredEvent(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerFired
                && ! self::isInternalTimeoutTimerKind($event->payload['timer_kind'] ?? null)
                && ($event->payload['sequence'] ?? null) === $sequence
        );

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

    /**
     * @param array<int, int> $historySequencesByPosition
     */
    private function historySequenceForReplayPosition(array $historySequencesByPosition, int $sequence): int
    {
        return $historySequencesByPosition[$sequence] ?? $sequence;
    }

    /**
     * Worker-protocol history can contain control-plane events before workflow
     * commands, so replay position 1 may be persisted as a later durable
     * sequence. Query replay needs the persisted command sequence when reading
     * command outcomes from history.
     *
     * @return array<int, int>
     */
    private function historySequencesByReplayPosition(WorkflowRun $run): array
    {
        $positions = [];
        $seen = [];
        $seenStepIdentities = [];

        foreach ($run->historyEvents->sortBy('sequence') as $event) {
            if (! $event instanceof WorkflowHistoryEvent) {
                continue;
            }

            $eventType = $event->event_type instanceof HistoryEventType
                ? $event->event_type->value
                : $this->stringValue($event->event_type);

            if (! $this->hasWorkflowCommandSequence($eventType)
                && ! ($eventType === HistoryEventType::CooperativeCancellationDelivered->value
                    && in_array($event->payload['call_kind'] ?? null, self::DELIVERED_CALL_KINDS, true))) {
                continue;
            }

            $sequence = $this->eventSequence($event);
            $stepIdentity = $this->replayStepIdentity($eventType, $event);

            // Signal wait/open and applied events describe one workflow step.
            // Their numeric sequences can differ in server-routed snapshots,
            // while the wait id remains the stable correlation authority.
            if (
                $sequence === null
                || isset($seen[$sequence])
                || ($stepIdentity !== null && isset($seenStepIdentities[$stepIdentity]))
            ) {
                continue;
            }

            $seen[$sequence] = true;
            if ($stepIdentity !== null) {
                $seenStepIdentities[$stepIdentity] = true;
            }
            $positions[count($positions) + 1] = $sequence;
        }

        return $positions;
    }

    private function replayStepIdentity(?string $eventType, WorkflowHistoryEvent $event): ?string
    {
        if (! in_array($eventType, [
            HistoryEventType::SignalWaitOpened->value,
            HistoryEventType::SignalApplied->value,
        ], true)) {
            return null;
        }

        $signalWaitId = $this->stringValue($event->payload['signal_wait_id'] ?? null);

        if ($signalWaitId !== null) {
            return 'signal-wait:' . $signalWaitId;
        }

        if ($eventType !== HistoryEventType::SignalApplied->value) {
            return null;
        }

        $signalId = $this->stringValue($event->payload['signal_id'] ?? null);

        return $signalId === null ? null : 'signal:' . $signalId;
    }

    /**
     * Mirrors WorkflowFiberRunner: a recorded cooperative cancellation delivery consumes the interrupted
     * activity, timer, signal or condition call at its history position, even when that call never opened.
     *
     * @return array{context: CancellationContext|null, recorded_at: \Carbon\CarbonInterface|null}|null
     */
    private function deliveredCancellation(array $deliveries, mixed $current, int $historySequence): ?array
    {
        if ($deliveries === [] || ! isset($deliveries[$historySequence])) {
            return null;
        }
        $callKind = match (true) {
            $current instanceof ActivityCall => 'activity',
            $current instanceof TimerCall => 'timer',
            $current instanceof SignalCall => 'signal',
            $current instanceof AwaitCall, $current instanceof AwaitWithTimeoutCall => 'condition',
            default => null,
        };
        if ($callKind === null) {
            return null;
        }
        $delivery = $deliveries[$historySequence];
        if ($delivery['call_kind'] !== $callKind) {
            throw new RuntimeException('Cooperative cancellation delivery does not match the replayed wait.');
        }

        return $delivery;
    }

    /**
     * One pass over history, as WorkflowFiberRunner indexes it; replay then looks deliveries up by sequence.
     *
     * @return array<int, array{call_kind: string, context: CancellationContext|null, recorded_at: \Carbon\CarbonInterface|null}>
     */
    private function indexDeliveredCancellations(WorkflowRun $run): array
    {
        $contexts = [];
        $delivered = [];
        foreach ($run->historyEvents as $event) {
            if (! $event instanceof WorkflowHistoryEvent) {
                continue;
            }
            $commandId = $event->payload['workflow_command_id'] ?? $event->workflow_command_id;
            $sequence = $this->intValue($event->payload['sequence'] ?? null);
            if ($event->event_type === HistoryEventType::CooperativeCancellationRequested
                && is_array($event->payload['cancellation'] ?? null)) {
                $contexts[$commandId] = CancellationContext::fromArray($event->payload['cancellation']);
            } elseif ($event->event_type === HistoryEventType::CooperativeCancellationDelivered
                && in_array($event->payload['call_kind'] ?? null, self::DELIVERED_CALL_KINDS, true)
                && $sequence !== null) {
                $delivered[$sequence] = [$event, $commandId];
            }
        }
        $deliveries = [];
        foreach ($delivered as $sequence => [$event, $commandId]) {
            // Legacy requests carry no context; the executor then delivers a context-free cancellation too.
            $deliveries[$sequence] = [
                'call_kind' => $event->payload['call_kind'],
                'context' => $contexts[$commandId] ?? null,
                'recorded_at' => RedriveReplayClock::recordedAt($event),
            ];
        }

        return $deliveries;
    }

    private function hasWorkflowCommandSequence(?string $type): bool
    {
        return in_array($type, [
            HistoryEventType::ActivityScheduled->value,
            HistoryEventType::ActivityStarted->value,
            HistoryEventType::ActivityHeartbeatRecorded->value,
            HistoryEventType::ActivityRetryScheduled->value,
            HistoryEventType::ActivityCompleted->value,
            HistoryEventType::ActivityFailed->value,
            HistoryEventType::ActivityCancelled->value,
            HistoryEventType::ActivityTimedOut->value,
            HistoryEventType::TimerScheduled->value,
            HistoryEventType::TimerCancelled->value,
            HistoryEventType::TimerFired->value,
            HistoryEventType::ConditionWaitOpened->value,
            HistoryEventType::ConditionWaitSatisfied->value,
            HistoryEventType::ConditionWaitTimedOut->value,
            HistoryEventType::SignalWaitOpened->value,
            HistoryEventType::SignalApplied->value,
            HistoryEventType::ChildWorkflowScheduled->value,
            HistoryEventType::ChildWorkflowAwaited->value,
            HistoryEventType::ChildRunStarted->value,
            HistoryEventType::ChildRunCompleted->value,
            HistoryEventType::ChildRunFailed->value,
            HistoryEventType::ChildRunCancelled->value,
            HistoryEventType::ChildRunTerminated->value,
            HistoryEventType::SideEffectRecorded->value,
            HistoryEventType::ExternalSignalRequested->value,
            HistoryEventType::ExternalSignalDelivered->value,
            HistoryEventType::ExternalSignalFailed->value,
            HistoryEventType::VersionMarkerRecorded->value,
            HistoryEventType::MemoUpserted->value,
            HistoryEventType::SearchAttributesUpserted->value,
        ], true);
    }

    private function eventSequence(WorkflowHistoryEvent $event): ?int
    {
        return $this->intValue($event->payload['sequence'] ?? null)
            ?? $this->intValue($event->payload['workflow_sequence'] ?? null)
            ?? $this->intValue($event->sequence);
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value)
            ? (int) $value
            : null;
    }

    private static function isInternalTimeoutTimerKind(mixed $value): bool
    {
        return in_array($value, ['condition_timeout', 'signal_timeout'], true);
    }

    private function activityException(
        ?WorkflowHistoryEvent $event = null,
        ?ActivityExecution $execution = null,
        ?WorkflowRun $run = null,
    ): Throwable {
        $payload = is_array($event?->payload['exception'] ?? null)
            ? $event->payload['exception']
            : (is_string($execution?->exception)
                ? $this->unserializeExceptionWithRun($execution->exception, $run)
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
                default => 'Activity failed',
            };
        $fallbackCode = is_int($event?->payload['code'] ?? null)
            ? $event->payload['code']
            : 0;

        return FailureFactory::restoreForReplay($payload, $fallbackClass, $fallbackMessage, $fallbackCode);
    }

    private function unserializeExceptionWithRun(string $serialized, ?WorkflowRun $run): mixed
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

    private function applyRecordedUpdates(
        WorkflowRun $run,
        \Workflow\V2\Workflow $workflow,
        int $sequence,
    ): void {
        $events = $run->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::UpdateApplied
                    && ($event->payload['sequence'] ?? null) === $sequence
            )
            ->sortBy('sequence');

        foreach ($events as $event) {
            if (! $event instanceof WorkflowHistoryEvent) {
                continue;
            }

            /** @var WorkflowCommand|null $command */
            $command = $event->workflow_command_id === null
                ? null
                : $run->commands->firstWhere('id', $event->workflow_command_id);

            $method = $this->updateMethodName($workflow, $event, $command);

            if ($method === null) {
                throw new LogicException(sprintf(
                    'Workflow update event [%s] is missing an update method name.',
                    $event->id,
                ));
            }

            $arguments = $this->updateArguments($event, $command, $run);
            $parameters = $workflow->resolveMethodDependencies(
                $arguments,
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
        }
    }

    private function updateMethodName(
        \Workflow\V2\Workflow $workflow,
        WorkflowHistoryEvent $event,
        ?WorkflowCommand $command,
    ): ?string {
        $target = $event->payload['update_name'] ?? ($command === null
            ? null
            : WorkflowPayloadDecoder::commandTargetName($command, [
                'event_id' => $event->id,
                'update_name' => $this->stringValue($event->payload['update_name'] ?? null),
            ]));

        if (! is_string($target) || $target === '') {
            return null;
        }

        return WorkflowDefinition::resolveUpdateTarget($workflow::class, $target)['method'] ?? $target;
    }

    /**
     * @return array<int, mixed>
     */
    private function updateArguments(
        WorkflowHistoryEvent $event,
        ?WorkflowCommand $command,
        ?WorkflowRun $run,
    ): array {
        $serialized = $event->payload['arguments'] ?? null;
        $version = RunPayloadProtection::version($run);
        if ($version !== null) {
            return RunPayloadProtection::inputArguments(
                $version,
                $run->namespace,
                $run->payload_codec ?? 'avro',
                'update_input',
                $serialized,
            );
        }

        if (is_string($serialized)) {
            $arguments = WorkflowPayloadDecoder::unserializeWithRun($serialized, $run, [
                'workflow_id' => $run?->workflow_instance_id,
                'run_id' => $run?->id,
                'event_id' => $event->id,
                'update_name' => $this->stringValue($event->payload['update_name'] ?? null),
                'workflow_command_id' => $command?->id,
            ]);

            return is_array($arguments)
                ? array_values($arguments)
                : [];
        }

        return $command === null
            ? []
            : WorkflowPayloadDecoder::commandArguments($command, [
                'workflow_id' => $run?->workflow_instance_id,
                'run_id' => $run?->id,
                'event_id' => $event->id,
                'update_name' => $this->stringValue($event->payload['update_name'] ?? null),
            ]);
    }

    private function syncWorkflowCursor(Workflow $workflow, int $visibleSequence): void
    {
        $workflow->syncExecutionCursor($visibleSequence);
        $workflow->setCommandDispatchEnabled(false);
    }
}
