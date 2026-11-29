<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use LogicException;
use Workflow\V2\CancellationContext;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\CancellationPolicy;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\WorkflowStub;

/** @internal Plan sibling cancellation from the locked parent history. */
final class ParallelGroupCancellation
{
    public const SCHEMA = 'durable-workflow.parallel-group-cancellation/v1';

    public static function recordBeforeWake(WorkflowRun $run, WorkflowHistoryEvent $failure): void
    {
        if (($failure->payload['parallel_group_path'][0]['parallel_group_policy'] ?? null)
            !== AllCall::CANCEL_REMAINING || ! self::isInitiatingFailure($failure) || $run->status->isTerminal()) {
            return;
        }
        if ($run->getConnection()->transactionLevel() < 1) {
            throw new LogicException('parallel_group_cancellation_requires_transaction');
        }

        $run->setRelation('historyEvents', ParallelChildGroup::lockedParentHistory($run));
        $plan = self::plan($run, $failure);
        if ($plan === null) {
            return;
        }
        foreach ($plan['siblings'] as $opening) {
            match ($opening->event_type) {
                HistoryEventType::ActivityScheduled => self::cancelActivity($run, $opening, $plan['cause']),
                HistoryEventType::TimerScheduled => self::cancelTimer($run, $opening, $plan['cause']),
                HistoryEventType::ConditionWaitOpened, HistoryEventType::SignalWaitOpened => self::cancelWait(
                    $run,
                    $opening,
                    $plan['cause'],
                ),
                HistoryEventType::ChildWorkflowScheduled => self::requestChildCancellation(
                    $run,
                    $opening,
                    $failure,
                    $plan['cause'],
                ),
                default => throw new LogicException('parallel_group_cancellation_history_incomplete'),
            };
        }
    }

    public static function childOrigin(
        WorkflowRun $parent,
        WorkflowRun $child,
        string $failureId,
        string $openingId,
    ): ?CancellationContext {
        if ($parent->namespace !== $child->namespace || $parent->id === $child->id) {
            return null;
        }
        $parent->setRelation('historyEvents', ParallelChildGroup::lockedParentHistory($parent));
        /** @var WorkflowHistoryEvent|null $failure */
        $failure = $parent->historyEvents->firstWhere('id', $failureId);
        if (! $failure instanceof WorkflowHistoryEvent || $failure->recorded_at === null) {
            return null;
        }
        $plan = self::plan($parent, $failure);
        foreach ($plan['siblings'] ?? [] as $opening) {
            if ($opening->id !== $openingId || $opening->event_type !== HistoryEventType::ChildWorkflowScheduled
                || self::childForOpening($parent, $opening)?->id !== $child->id) {
                continue;
            }
            $requestedAt = $failure->recorded_at->toImmutable();

            return CancellationContext::fromArray([
                'schema' => 'durable-workflow.cancellation-context/v1',
                'request_id' => $failure->id,
                'root_request_id' => $failure->id,
                'root_workflow_instance_id' => $parent->workflow_instance_id,
                'root_workflow_run_id' => $parent->id,
                'parent_request_id' => null,
                'reason' => 'A parallel group member failed.',
                'requester' => [
                    'type' => 'workflow',
                    'id' => $parent->workflow_instance_id,
                    'label' => 'Parallel group failure',
                ],
                'source' => 'parallel_group_failure',
                'requested_at' => $requestedAt->toISOString(),
                'cleanup_deadline_at' => $requestedAt->addSeconds(600)
                    ->toISOString(),
                'lineage' => [[
                    'request_id' => $failure->id,
                    'workflow_instance_id' => $parent->workflow_instance_id,
                    'workflow_run_id' => $parent->id,
                ]],
            ]);
        }

        return null;
    }

    public static function firstFailure(WorkflowRun $run, string $groupId): ?WorkflowHistoryEvent
    {
        return $run->historyEvents->sortBy('sequence')
            ->first(
                static fn (WorkflowHistoryEvent $event): bool =>
                    ($event->payload['parallel_group_path'][0]['parallel_group_id'] ?? null) === $groupId
                    && ($event->payload['parallel_group_path'][0]['parallel_group_policy'] ?? null)
                        === AllCall::CANCEL_REMAINING
                    && self::isInitiatingFailure($event),
            );
    }

    /**
     * The caller holds the parent run lock and supplies the history through
     * the newly recorded failure. Include only siblings open at that event.
     *
     * @return array{
     *     cause: array{schema: string, policy: string, failure_event_sequence: int, failed_member_index: int},
     *     siblings: list<WorkflowHistoryEvent>
     * }|null
     */
    public static function plan(WorkflowRun $run, WorkflowHistoryEvent $failure): ?array
    {
        if (! self::isInitiatingFailure($failure)) {
            return null;
        }
        $frame = ParallelChildGroup::metadataPathFromPayload($failure->payload)[0] ?? [];
        if (($frame['parallel_group_policy'] ?? null) !== AllCall::CANCEL_REMAINING) {
            return null;
        }
        if ($failure->workflow_run_id !== $run->id) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }

        $groupId = $frame['parallel_group_id'];
        $failedIndex = $frame['parallel_group_index'];
        $openings = [];
        $terminal = [];
        foreach ($run->historyEvents->sortBy('sequence') as $event) {
            if ($event->sequence >= $failure->sequence) {
                break;
            }
            if (($event->payload['parallel_group_path'][0]['parallel_group_id'] ?? null) !== $groupId
                || ClosingRunOpenWork::settledAtClose($event)) {
                continue;
            }
            $member = ParallelChildGroup::metadataPathFromPayload($event->payload)[0] ?? [];
            $index = $member['parallel_group_index'] ?? null;
            if (! is_int($index) || $index < 0 || $index >= $frame['parallel_group_size']
                || ($member['parallel_group_base_sequence'] ?? null) !== $frame['parallel_group_base_sequence']
                || ($member['parallel_group_size'] ?? null) !== $frame['parallel_group_size']
                || ($member['parallel_group_policy'] ?? null) !== AllCall::CANCEL_REMAINING) {
                throw new LogicException('parallel_group_cancellation_history_incomplete');
            }
            if (self::isInitiatingFailure($event)) {
                return null;
            }
            if (self::opensMember($event)) {
                if (isset($openings[$index]) && ! (
                    $event->event_type === HistoryEventType::ConditionWaitOpened
                    && $openings[$index]->event_type === HistoryEventType::ConditionWaitOpened
                    && ($terminal[$index] ?? null) === HistoryEventType::ConditionWaitSatisfied
                    && is_string($event->payload['condition_wait_occurrence_id'] ?? null)
                    && $event->payload['condition_wait_occurrence_id']
                        === ($openings[$index]->payload['condition_wait_occurrence_id'] ?? null)
                )) {
                    throw new LogicException('parallel_group_cancellation_history_incomplete');
                }
                $openings[$index] = $event;
                unset($terminal[$index]);
            } elseif (self::closesMember($event)) {
                if (! isset($openings[$index])) {
                    throw new LogicException('parallel_group_cancellation_history_incomplete');
                }
                $terminal[$index] = $event->event_type;
            }
        }
        if (count($openings) !== $frame['parallel_group_size'] || ! isset($openings[$failedIndex])
            || isset($terminal[$failedIndex])) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        ksort($openings);
        $siblings = [];
        foreach ($openings as $index => $opening) {
            if ($index !== $failedIndex && ! isset($terminal[$index]) && self::cancellable($opening)) {
                $siblings[] = $opening;
            }
        }

        return [
            'cause' => [
                'schema' => self::SCHEMA,
                'policy' => AllCall::CANCEL_REMAINING,
                'failure_event_sequence' => $failure->sequence,
                'failed_member_index' => $failedIndex,
            ],
            'siblings' => $siblings,
        ];
    }

    private static function isInitiatingFailure(WorkflowHistoryEvent $event): bool
    {
        return ! ClosingRunOpenWork::settledAtClose($event) && in_array($event->event_type, [
            HistoryEventType::ActivityFailed,
            HistoryEventType::ActivityTimedOut,
            HistoryEventType::ChildRunFailed,
            HistoryEventType::ChildRunCancelled,
            HistoryEventType::ChildRunTerminated,
        ], true);
    }

    private static function opensMember(WorkflowHistoryEvent $event): bool
    {
        return match ($event->event_type) {
            HistoryEventType::ActivityScheduled, HistoryEventType::ChildWorkflowScheduled,
            HistoryEventType::SignalWaitOpened, HistoryEventType::ConditionWaitOpened => true,
            HistoryEventType::TimerScheduled => ! self::isWaitTimer($event),
            default => false,
        };
    }

    private static function closesMember(WorkflowHistoryEvent $event): bool
    {
        return match ($event->event_type) {
            HistoryEventType::ActivityCompleted, HistoryEventType::ActivityCancelled,
            HistoryEventType::ChildRunCompleted, HistoryEventType::SignalApplied,
            HistoryEventType::SignalWaitCancelled, HistoryEventType::ConditionWaitSatisfied,
            HistoryEventType::ConditionWaitTimedOut, HistoryEventType::ConditionWaitCancelled => true,
            HistoryEventType::TimerFired => ! self::isWaitTimer($event)
                || ($event->payload['timer_kind'] ?? null) === 'signal_timeout',
            HistoryEventType::TimerCancelled => ! self::isWaitTimer($event),
            default => false,
        };
    }

    private static function isWaitTimer(WorkflowHistoryEvent $event): bool
    {
        return in_array($event->payload['timer_kind'] ?? null, ['condition_timeout', 'signal_timeout'], true);
    }

    private static function cancellable(WorkflowHistoryEvent $opening): bool
    {
        $policy = match ($opening->event_type) {
            HistoryEventType::ActivityScheduled => $opening->payload['activity']['cancellation_policy']
                ?? CancellationPolicy::TryCancel->value,
            HistoryEventType::ChildWorkflowScheduled => $opening->payload['cancellation_policy']
                ?? CancellationPolicy::Abandon->value,
            default => CancellationPolicy::TryCancel->value,
        };

        return match ($policy) {
            CancellationPolicy::TryCancel->value => true,
            CancellationPolicy::Abandon->value => false,
            default => throw new LogicException('parallel_group_wait_cancellation_unqualified'),
        };
    }

    /**
     * @param array<string, mixed> $cause
     */
    private static function cancelActivity(WorkflowRun $run, WorkflowHistoryEvent $opening, array $cause): void
    {
        $id = self::identity($opening, 'activity_execution_id');
        $execution = ActivityRowLockOrder::lockForExecution($id, includeClosedAttempt: true)['execution'];
        if (! $execution instanceof ActivityExecution
            || $execution->workflow_run_id !== $run->id
            || ! in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        $tasks = $run->tasks()
            ->where('task_type', TaskType::Activity->value)
            ->where('payload->activity_execution_id', $id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        /** @var WorkflowTask|null $task */
        $task = $tasks->last();
        $event = ActivityCancellation::record($run, $execution, $task, parallelGroupCancellation: $cause);
        if (! $event instanceof WorkflowHistoryEvent) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        foreach ($tasks as $other) {
            if ($other->id !== $task?->id) {
                self::closeTask($other);
            }
        }
        $run->historyEvents->push($event);
    }

    /**
     * @param array<string, mixed> $cause
     */
    private static function cancelTimer(
        WorkflowRun $run,
        WorkflowHistoryEvent $opening,
        array $cause,
        ?WorkflowHistoryEvent $wait = null,
    ): void {
        $id = self::identity($opening, 'timer_id');
        /** @var WorkflowTimer|null $timer */
        $timer = $run->timers()
            ->whereKey($id)
            ->lockForUpdate()
            ->first();
        if (! $timer instanceof WorkflowTimer) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        if ($timer->status === TimerStatus::Fired && self::isWaitTimer($opening)) {
            return;
        }
        if ($timer->status !== TimerStatus::Pending) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        $timer->forceFill([
            'status' => TimerStatus::Cancelled,
        ])->save();
        $tasks = $run->tasks()
            ->where('task_type', TaskType::Timer->value)
            ->where('payload->timer_id', $id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($tasks as $task) {
            self::closeTask($task);
        }
        TimerCancellation::record(
            $run,
            $timer,
            parallelGroupCancellation: $cause,
            parallelGroupPath: ParallelChildGroup::metadataPathFromPayload(($wait ?? $opening)->payload),
        );
    }

    /**
     * @param array<string, mixed> $cause
     */
    private static function cancelWait(WorkflowRun $run, WorkflowHistoryEvent $opening, array $cause): void
    {
        $signal = $opening->event_type === HistoryEventType::SignalWaitOpened;
        $key = $signal ? 'signal_wait_id' : 'condition_wait_id';
        $id = self::identity($opening, $key);
        /** @var WorkflowHistoryEvent|null $timer */
        $timer = $run->historyEvents->first(static fn (WorkflowHistoryEvent $event): bool =>
            $event->event_type === HistoryEventType::TimerScheduled && ($event->payload[$key] ?? null) === $id);
        $event = WorkflowHistoryEvent::record(
            $run,
            $signal ? HistoryEventType::SignalWaitCancelled : HistoryEventType::ConditionWaitCancelled,
            [
                ...array_intersect_key($opening->payload, array_flip([
                    'sequence', 'signal_name', 'signal_wait_id', 'condition_wait_id', 'condition_wait_occurrence_id',
                    'condition_key', 'condition_definition_fingerprint', 'timeout_seconds',
                ])),
                ...ParallelChildGroup::payloadForPath(ParallelChildGroup::metadataPathFromPayload($opening->payload)),
                ...($timer !== null ? [
                    'timer_id' => self::identity($timer, 'timer_id'),
                ] : []),
                'cancelled_at' => now()
                    ->toISOString(),
                'parallel_group_cancellation' => $cause,
            ],
        );
        $run->historyEvents->push($event);
        if ($timer !== null) {
            self::cancelTimer($run, $timer, $cause, $opening);
        }
    }

    /**
     * @param array<string, mixed> $cause
     */
    private static function requestChildCancellation(
        WorkflowRun $run,
        WorkflowHistoryEvent $opening,
        WorkflowHistoryEvent $failure,
        array $cause,
    ): void {
        $child = self::childForOpening($run, $opening);
        if (! $child instanceof WorkflowRun) {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        $request = WorkflowStub::loadRun($child->id)->attemptRequestCancellationFromParallelGroup(
            $run->id,
            $failure->id,
            $opening->id,
        );
        if ($request->rejectionReason() === 'cancellation_parallel_group_target_mismatch') {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }
        $context = $request->accepted() ? $request->cancellationContext() : null;
        $event = WorkflowHistoryEvent::record($run, HistoryEventType::ChildCancellationRequested, [
            ...array_intersect_key($opening->payload, array_flip([
                'sequence', 'child_call_id', 'child_workflow_instance_id',
            ])),
            ...ParallelChildGroup::payloadForPath(ParallelChildGroup::metadataPathFromPayload($opening->payload)),
            'child_workflow_run_id' => $child->id,
            'policy' => CancellationPolicy::TryCancel->value,
            'parent_request_id' => $failure->id,
            'root_request_id' => $failure->id,
            'child_request_id' => $context?->requestId,
            'child_root_request_id' => $context?->rootRequestId,
            'request_outcome' => $request->accepted() ? 'accepted' : 'rejected',
            'rejection_reason' => $request->rejectionReason(),
            'parallel_group_cancellation' => $cause,
        ]);
        $run->historyEvents->push($event);
    }

    private static function childForOpening(WorkflowRun $parent, WorkflowHistoryEvent $opening): ?WorkflowRun
    {
        $sequence = $opening->payload['sequence'] ?? null;
        $instanceId = self::identity($opening, 'child_workflow_instance_id');
        $callId = self::identity($opening, 'child_call_id');
        $initialRunId = self::identity($opening, 'child_workflow_run_id');
        if (! is_int($sequence) || ! $parent->childLinks()
            ->whereKey($callId)
            ->where('link_type', 'child_workflow')
            ->where('sequence', $sequence)
            ->where('child_workflow_instance_id', $instanceId)
            ->where('child_workflow_run_id', $initialRunId)
            ->exists()) {
            return null;
        }
        $child = ChildSupervision::currentChildRun(
            ChildRunHistory::childRunForSequence($parent, $sequence),
            $instanceId
        );

        return $child instanceof WorkflowRun && ImportedLineageReferences::allows($parent, $child) ? $child : null;
    }

    private static function closeTask(WorkflowTask $task): void
    {
        $task->forceFill([
            'status' => TaskStatus::Cancelled,
            'lease_expires_at' => null,
            'last_error' => null,
        ])->save();
    }

    private static function identity(WorkflowHistoryEvent $event, string $field): string
    {
        $id = $event->payload[$field] ?? null;
        if (! is_string($id) || $id === '') {
            throw new LogicException('parallel_group_cancellation_history_incomplete');
        }

        return $id;
    }
}
