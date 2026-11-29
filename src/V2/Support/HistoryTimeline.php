<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;

final class HistoryTimeline
{
    private const MAX_SUMMARY_BYTES = 65_535;

    private const SUMMARY_TRUNCATION_MARKER = ' [truncated]';

    /**
     * @return list<array<string, mixed>>
     */
    public static function forRun(WorkflowRun $run): array
    {
        return RunTimelineProjector::snapshotForRun($run)['timeline'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function fromHistory(WorkflowRun $run): array
    {
        return iterator_to_array(self::iterateFromHistory($run), false);
    }

    /**
     * Map each event when the consumer is ready for it. Full projection can
     * then persist one page at a time without retaining a second array of the
     * run's entire mapped history. An activity scope maps points that can
     * depend on that execution or one of its tasks.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public static function iterateFromHistory(WorkflowRun $run, ?string $activityExecutionId = null): \Generator
    {
        $events = $activityExecutionId === null
            ? null
            : WorkflowHistoryEvent::indexedForActivity($run, $activityExecutionId);

        if ($events !== null && $activityExecutionId !== null) {
            $commandIds = [];
            $taskIds = [];
            $timerIds = [];
            $needsFailures = false;

            foreach ($events as $event) {
                $commandId = self::stringValue($event->workflow_command_id)
                    ?? self::stringValue($event->payload['workflow_command_id'] ?? null);
                if ($commandId !== null) {
                    $commandIds[$commandId] = $commandId;
                }
                if (is_string($event->workflow_task_id)) {
                    $taskIds[$event->workflow_task_id] = $event->workflow_task_id;
                }
                $timerId = self::stringValue($event->payload['timer_id'] ?? null);
                if ($timerId !== null) {
                    $timerIds[$timerId] = $timerId;
                }
                $needsFailures = $needsFailures || self::stringValue($event->payload['failure_id'] ?? null) !== null;
            }

            $commands = self::relatedById($run->commands(), $commandIds);
            $tasks = self::relatedById($run->tasks(), $taskIds);
            $activities = self::relatedById($run->activityExecutions(), [$activityExecutionId]);
            $timers = self::relatedById($run->timers(), $timerIds);
        } else {
            $run->loadMissing(['historyEvents', 'commands', 'tasks', 'activityExecutions', 'timers']);
            $events = $run->historyEvents->sortBy('sequence');
            $commands = $run->commands->keyBy('id');
            $tasks = $run->tasks->keyBy('id');
            $activities = $run->activityExecutions->keyBy('id');
            $timers = $run->timers->keyBy('id');
            $needsFailures = true;
        }

        $failures = $needsFailures ? collect(FailureSnapshots::keyedForRun($run)) : collect();
        $protectionVersion = RunPayloadProtection::version($run);

        foreach ($events as $event) {
            if ($activityExecutionId !== null) {
                $task = $tasks->get((string) $event->workflow_task_id);
                $taskActivityId = $task instanceof WorkflowTask
                    ? ($task->payload['activity_execution_id'] ?? null)
                    : null;

                // A sibling's stored payload that never names this activity
                // cannot match it, so skip decoding it (#1231).
                if (
                    $taskActivityId !== $activityExecutionId
                    && ! StoredHistoryPayload::mayContain($event, $activityExecutionId)
                ) {
                    continue;
                }

                $payload = is_array($event->payload) ? $event->payload : [];
                $activitySnapshot = is_array($payload['activity'] ?? null) ? $payload['activity'] : [];
                $eventActivityId = $payload['activity_execution_id'] ?? $activitySnapshot['id'] ?? null;

                // Older points can use current execution or task metadata as
                // a fallback. Refresh those points along with the new outcome.
                if ($eventActivityId !== $activityExecutionId && $taskActivityId !== $activityExecutionId) {
                    continue;
                }
            }

            yield self::mapEvent($event, $commands, $tasks, $activities, $timers, $failures, $protectionVersion);
        }
    }

    /**
     * Map one self-describing history event without hydrating its run's
     * history or other growing relations. Child-resolution events snapshot
     * the metadata needed by the timeline into their payload, which lets a
     * claim repair the newly appended point entry with constant memory.
     *
     * @return array<string, mixed>
     */
    public static function fromChildResolutionEvent(WorkflowHistoryEvent $event): array
    {
        if (! in_array($event->event_type, ChildRunHistory::resolutionEventTypes(), true)) {
            throw new \LogicException('Incremental child timeline projection requires a child-resolution event.');
        }

        $failure = FailureSnapshots::forSelfDescribingEvent($event);
        $failures = is_string($failure['id'] ?? null)
            ? collect([
                $failure['id'] => $failure,
            ])
            : collect();

        return self::mapEvent($event, collect(), collect(), collect(), collect(), $failures);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromSignalReceivedEvent(WorkflowHistoryEvent $event, ?int $protectionVersion = null): array
    {
        if ($event->event_type !== HistoryEventType::SignalReceived) {
            throw new \LogicException('Incremental signal timeline projection requires a SignalReceived event.');
        }

        return self::mapEvent($event, collect(), collect(), collect(), collect(), collect(), $protectionVersion);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromWorkerTerminalEvent(WorkflowHistoryEvent $event, ?int $protectionVersion = null): array
    {
        if (! in_array($event->event_type, [
            HistoryEventType::WorkflowCompleted,
            HistoryEventType::WorkflowFailed,
        ], true)) {
            throw new \LogicException('Incremental terminal timeline projection requires a completed or failed event.');
        }

        $failure = FailureSnapshots::forSelfDescribingEvent($event);
        $failures = is_string($failure['id'] ?? null)
            ? collect([
                $failure['id'] => $failure,
            ])
            : collect();

        return self::mapEvent($event, collect(), collect(), collect(), collect(), $failures, $protectionVersion);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromActivityOutcomeRejection(WorkflowHistoryEvent $event): array
    {
        if ($event->event_type !== HistoryEventType::ActivityOutcomeRejected) {
            throw new \LogicException('Rejection timeline requires an ActivityOutcomeRejected event.');
        }
        $payload = is_array($event->payload) ? $event->payload : [];
        $activityId = self::stringValue($payload['activity_execution_id'] ?? null);
        $attemptId = self::stringValue($payload['activity_attempt_id'] ?? null);
        $attemptNumber = self::intValue($payload['attempt_number'] ?? null);

        return [
            'id' => $event->id,
            'sequence' => $event->sequence,
            'type' => $event->event_type->value,
            'kind' => 'activity',
            'entry_kind' => 'point',
            'source_kind' => 'activity_execution',
            'source_id' => $activityId,
            'summary' => self::boundedSummary(sprintf(
                'Rejected %s outcome from activity attempt %s: %s.',
                self::stringValue($payload['outcome'] ?? null) ?? 'unknown',
                $attemptNumber ?? 'unknown',
                self::stringValue($payload['reason'] ?? null) ?? 'unknown',
            ), ''),
            'recorded_at' => self::timestamp($event->recorded_at),
            'command_id' => null,
            'command_sequence' => null,
            'task_id' => $event->workflow_task_id,
            'activity_execution_id' => $activityId,
            'timer_id' => null,
            'failure_id' => null,
            'activity' => [
                'id' => $activityId,
                'attempt_id' => $attemptId,
                'attempt_count' => $attemptNumber,
            ],
        ];
    }

    /**
     * @template TRelated of Model
     * @param HasMany<TRelated, WorkflowRun> $relation
     * @param array<array-key, string> $ids
     * @return Collection<string, TRelated>
     */
    private static function relatedById(HasMany $relation, array $ids): Collection
    {
        $models = collect();

        // A single execution may have more attempts than one query can bind.
        foreach (array_chunk($ids, 250) as $batch) {
            foreach ((clone $relation)->whereKey($batch)->get() as $model) {
                $models->put((string) $model->getKey(), $model);
            }
        }

        return $models;
    }

    private static function mapEvent(
        WorkflowHistoryEvent $event,
        Collection $commands,
        Collection $tasks,
        Collection $activities,
        Collection $timers,
        Collection $failures,
        ?int $protectionVersion = null,
    ): array {
        if ($event->event_type === HistoryEventType::ActivityOutcomeRejected) {
            return self::fromActivityOutcomeRejection($event);
        }
        /** @var array<string, mixed> $payload */
        $payload = is_array($event->payload) ? $event->payload : [];
        $commandId = self::stringValue($event->workflow_command_id)
            ?? self::stringValue($payload['workflow_command_id'] ?? null);
        $taskId = self::stringValue($event->workflow_task_id);
        $activityId = self::stringValue($payload['activity_execution_id'] ?? null);
        $timerId = self::stringValue($payload['timer_id'] ?? null);
        $failureId = self::stringValue($payload['failure_id'] ?? null);

        /** @var WorkflowCommand|null $command */
        $command = $commandId === null ? null : $commands->get($commandId);
        /** @var WorkflowTask|null $task */
        $task = $taskId === null ? null : $tasks->get($taskId);
        /** @var ActivityExecution|null $activity */
        $activity = $activityId === null ? null : $activities->get($activityId);
        /** @var WorkflowTimer|null $timer */
        $timer = $timerId === null ? null : $timers->get($timerId);
        /** @var array<string, mixed>|null $failure */
        $failure = $failureId === null ? null : $failures->get($failureId);
        $commandMetadata = self::commandMetadata($event, $command, $payload, $commandId, $protectionVersion);
        $taskMetadata = self::taskMetadata($event, $task, $payload, $taskId);
        $activityMetadata = self::activityMetadata($event, $activity, $payload, $activityId, $failure);
        $timerMetadata = self::timerMetadata($event, $timer, $payload, $timerId);
        $childMetadata = self::childMetadata($event, $payload);
        $failureMetadata = self::failureMetadata($event, $failure, $payload, $failureId);
        $parallelMetadata = ParallelChildGroup::metadataFromPayload($payload);
        $parallelMetadataPath = ParallelChildGroup::metadataPathFromPayload($payload);

        return [
            'id' => $event->id,
            'sequence' => $event->sequence,
            'type' => $event->event_type->value,
            'kind' => self::kindFor($event->event_type),
            'entry_kind' => 'point',
            'source_kind' => self::sourceKindFor($event),
            'source_id' => self::sourceIdFor(
                $event,
                $commandMetadata,
                $taskMetadata,
                $activityMetadata,
                $timerMetadata,
                $childMetadata,
                $failureMetadata,
            ),
            'summary' => self::summaryFor(
                $event,
                $payload,
                $commandMetadata,
                $taskMetadata,
                $activityMetadata,
                $timerMetadata,
                $childMetadata,
                $failureMetadata,
            ),
            'recorded_at' => self::timestamp($event->recorded_at),
            'command_id' => $commandId,
            'command_sequence' => $commandMetadata['sequence'] ?? null,
            'requested_run_id' => $commandMetadata['requested_run_id'] ?? null,
            'resolved_run_id' => $commandMetadata['resolved_run_id'] ?? null,
            'task_id' => $taskId,
            'command_type' => $commandMetadata['type'] ?? null,
            'command_status' => $commandMetadata['status'] ?? null,
            'command_outcome' => $commandMetadata['outcome'] ?? null,
            'command_rejection_reason' => $commandMetadata['rejection_reason'] ?? null,
            'workflow_sequence' => self::intValue($payload['sequence'] ?? null),
            ...($event->event_type === HistoryEventType::CancellationScopeOpened ? [
                'cancellation_scope' => [
                    'schema' => self::stringValue($payload['schema'] ?? null),
                    'scope_id' => self::stringValue($payload['scope_id'] ?? null),
                    'parent_scope_id' => self::stringValue($payload['parent_scope_id'] ?? null),
                    'shield_parent' => is_bool($payload['shield_parent'] ?? null) ? $payload['shield_parent'] : null,
                ],
            ] : []),
            ...(in_array(
                $event->event_type,
                [HistoryEventType::CancellationScopeRequested, HistoryEventType::CancellationScopeDeliveryPrepared,
                    HistoryEventType::CancellationScopeDelivered,
                    HistoryEventType::CancellationScopeRequestConflicted],
                true
            ) ? [
                'cancellation_scope' => array_intersect_key($payload, array_flip([
                    'schema', 'scope_id', 'parent_scope_id', 'request_id', 'cancellation',
                    'reason', 'accepted_cancellation', 'incoming_cancellation',
                    'sequence', 'call_kind', 'sequence_span', 'operation_sequence', 'operation_sequence_span',
                    'authority_deadline_at', 'activity_members', 'timer_members', 'wait_members', 'child_members', 'preparation_history_event_id',
                ])),
            ] : []),
            'service_call_id' => self::stringValue($payload['service_call_id'] ?? null),
            ...(in_array(
                $event->event_type,
                [HistoryEventType::SignalWaitCancelled, HistoryEventType::ConditionWaitCancelled],
                true
            )
                ? [
                    'cancellation_scope' => $payload['cancellation_scope'] ?? null,
                ] : []),
            'signal_id' => self::stringValue($payload['signal_id'] ?? null),
            'signal_wait_id' => self::stringValue($payload['signal_wait_id'] ?? null),
            'condition_wait_id' => self::stringValue($payload['condition_wait_id'] ?? null),
            'condition_key' => self::stringValue($payload['condition_key'] ?? null),
            'condition_definition_fingerprint' => self::stringValue(
                $payload['condition_definition_fingerprint'] ?? null
            ),
            'signal_name' => $commandMetadata['target_name'] ?? self::stringValue($payload['signal_name'] ?? null),
            'update_name' => $commandMetadata['target_name'] ?? self::stringValue($payload['update_name'] ?? null),
            'version_change_id' => self::stringValue($payload['change_id'] ?? null),
            'version' => self::intValue($payload['version'] ?? null),
            'version_min_supported' => self::intValue($payload['min_supported'] ?? null),
            'version_max_supported' => self::intValue($payload['max_supported'] ?? null),
            'activity_execution_id' => $activityMetadata['id'] ?? null,
            'activity_type' => $activityMetadata['type'] ?? null,
            'activity_class' => $activityMetadata['class'] ?? null,
            'activity_status' => $activityMetadata['status'] ?? null,
            'retry_task_id' => self::stringValue($payload['retry_task_id'] ?? null),
            'retry_available_at' => self::timestamp($payload['retry_available_at'] ?? null),
            'retry_backoff_seconds' => self::intValue($payload['retry_backoff_seconds'] ?? null),
            'retry_max_attempts' => self::intValue($payload['max_attempts'] ?? null),
            'retry_policy' => is_array($payload['retry_policy'] ?? null) ? $payload['retry_policy'] : null,
            'retry_after_attempt_id' => self::stringValue($payload['retry_after_attempt_id'] ?? null),
            'retry_after_attempt' => self::intValue($payload['retry_after_attempt'] ?? null),
            'timer_id' => $timerMetadata['id'] ?? null,
            'delay_seconds' => self::intValue(
                $payload['timeout_seconds'] ?? null
            ) ?? $timerMetadata['delay_seconds'] ?? null,
            'child_call_id' => $childMetadata['child_call_id'] ?? null,
            'child_workflow_instance_id' => $childMetadata['instance_id'] ?? null,
            'child_workflow_run_id' => $childMetadata['run_id'] ?? null,
            'child_workflow_type' => $childMetadata['type'] ?? null,
            'child_workflow_class' => $childMetadata['class'] ?? null,
            'child_status' => $childMetadata['status'] ?? null,
            'parallel_group_kind' => $parallelMetadata['parallel_group_kind'] ?? null,
            'parallel_group_id' => $parallelMetadata['parallel_group_id'] ?? null,
            'parallel_group_base_sequence' => $parallelMetadata['parallel_group_base_sequence'] ?? null,
            'parallel_group_size' => $parallelMetadata['parallel_group_size'] ?? null,
            'parallel_group_index' => $parallelMetadata['parallel_group_index'] ?? null,
            'parallel_group_path' => $parallelMetadataPath,
            'failure_id' => $failureMetadata['id'] ?? null,
            'exception_type' => $failureMetadata['exception_type'] ?? null,
            'exception_class' => $failureMetadata['exception_class'] ?? null,
            'exception_resolved_class' => $failureMetadata['exception_resolved_class'] ?? null,
            'exception_resolution_source' => $failureMetadata['exception_resolution_source'] ?? null,
            'exception_resolution_error' => $failureMetadata['exception_resolution_error'] ?? null,
            'message' => $failureMetadata['message'] ?? null,
            'closed_reason' => $payload['closed_reason'] ?? null,
            'command' => $commandMetadata,
            'task' => $taskMetadata,
            'activity' => $activityMetadata,
            'timer' => $timerMetadata,
            'child' => $childMetadata,
            ...(is_array($payload['local_recovery'] ?? null) ? [
                'local_recovery' => [
                    'original_workflow_task_id' => self::stringValue(
                        $payload['local_recovery']['original_workflow_task_id'] ?? null
                    ),
                    'original_workflow_task_attempt' => self::intValue(
                        $payload['local_recovery']['original_workflow_task_attempt'] ?? null
                    ),
                    'original_lease_owner' => self::stringValue(
                        $payload['local_recovery']['original_lease_owner'] ?? null
                    ),
                    'original_lease_expires_at' => self::timestamp(
                        $payload['local_recovery']['original_lease_expires_at'] ?? null
                    ),
                    'workflow_task_id' => self::stringValue($payload['local_recovery']['workflow_task_id'] ?? null),
                    'workflow_task_attempt' => self::intValue(
                        $payload['local_recovery']['workflow_task_attempt'] ?? null
                    ),
                    'lease_owner' => self::stringValue($payload['local_recovery']['lease_owner'] ?? null),
                    'callback_stop_state' => self::stringValue(
                        $payload['local_recovery']['callback_stop_state'] ?? null
                    ),
                ],
            ] : []),
            ...($event->event_type === HistoryEventType::ActivityCancellationAcknowledged ? [
                'cancellation_acknowledgement' => [
                    'activity_attempt_id' => self::stringValue($payload['activity_attempt_id'] ?? null),
                    'cancellation_history_event_id' => self::stringValue(
                        $payload['cancellation_history_event_id'] ?? null
                    ),
                    'request_id' => self::stringValue($payload['request_id'] ?? null),
                    'root_request_id' => self::stringValue($payload['root_request_id'] ?? null),
                    'cleanup_deadline_at' => self::timestamp($payload['cleanup_deadline_at'] ?? null),
                    'callback_state' => self::stringValue($payload['callback_state'] ?? null),
                    'evidence_source' => self::stringValue($payload['evidence_source'] ?? null),
                    'acknowledged_at' => self::timestamp($payload['acknowledged_at'] ?? null),
                    'received_after_deadline' => $payload['received_after_deadline'] ?? null,
                ],
            ] : []),
            ...(in_array($event->event_type, [
                HistoryEventType::ParentCloseCancellationRequested,
                HistoryEventType::ParentClosePolicyApplied,
                HistoryEventType::ParentClosePolicyFailed,
            ], true) ? [
                'parent_close' => [
                    'policy' => self::stringValue($payload['policy'] ?? null),
                    'child_instance_id' => self::stringValue($payload['child_instance_id'] ?? null),
                    'child_run_id' => self::stringValue($payload['child_run_id'] ?? null),
                    'request_id' => self::stringValue($payload['request_id'] ?? null),
                    'cancellation' => $payload['cancellation'] ?? null,
                    'error' => self::stringValue($payload['error'] ?? null),
                    'request_diagnostics' => $payload['request_diagnostics'] ?? null,
                    'parent_terminal_history_event_id' => self::stringValue(
                        $payload['parent_terminal_history_event_id'] ?? null,
                    ),
                ],
            ] : []),
            ...($event->event_type === HistoryEventType::WorkflowCancelled
                && is_array($payload['cancellation_cleanup'] ?? null) ? [
                    'cancellation_cleanup' => $payload['cancellation_cleanup'],
                ] : []),
            'failure' => $failureMetadata,
        ];
    }

    private static function kindFor(HistoryEventType $eventType): string
    {
        return match ($eventType) {
            HistoryEventType::StartAccepted,
            HistoryEventType::StartRejected,
            HistoryEventType::SignalReceived,
            HistoryEventType::UpdateAccepted,
            HistoryEventType::UpdateRejected,
            HistoryEventType::RepairRequested,
            HistoryEventType::CancelRequested,
            HistoryEventType::CooperativeCancellationRequested,
            HistoryEventType::TerminateRequested,
            HistoryEventType::ArchiveRequested => 'command',
            HistoryEventType::SignalWaitOpened,
            HistoryEventType::SignalWaitCancelled,
            HistoryEventType::SignalRejected,
            HistoryEventType::SignalApplied,
            HistoryEventType::ExternalSignalRequested,
            HistoryEventType::ExternalSignalDelivered,
            HistoryEventType::ExternalSignalFailed => 'signal',
            HistoryEventType::UpdateApplied,
            HistoryEventType::UpdateCompleted => 'update',
            HistoryEventType::ChildWorkflowScheduled,
            HistoryEventType::ChildWorkflowAwaited,
            HistoryEventType::ChildRunStarted,
            HistoryEventType::ChildRunCompleted,
            HistoryEventType::ChildRunFailed,
            HistoryEventType::ChildRunCancelled,
            HistoryEventType::ChildCancellationRequested,
            HistoryEventType::ChildCancellationResolved,
            HistoryEventType::ChildRunTerminated => 'child',
            HistoryEventType::ServiceOperationScheduled,
            HistoryEventType::ServiceCallStarted,
            HistoryEventType::ServiceCallCompleted,
            HistoryEventType::ServiceCallFailed,
            HistoryEventType::ServiceCallCancelled => 'service_call',
            HistoryEventType::ConditionWaitOpened,
            HistoryEventType::ConditionWaitSatisfied,
            HistoryEventType::ConditionWaitTimedOut,
            HistoryEventType::ConditionWaitCancelled => 'condition',
            HistoryEventType::ActivityScheduled,
            HistoryEventType::ActivityStarted,
            HistoryEventType::ActivityHeartbeatRecorded,
            HistoryEventType::ActivityRetryScheduled,
            HistoryEventType::ActivityCompleted,
            HistoryEventType::ActivityFailed,
            HistoryEventType::ActivityCancelled,
            HistoryEventType::ActivityCancellationAcknowledged,
            HistoryEventType::ActivityTimedOut => 'activity',
            HistoryEventType::FailureHandled => 'failure',
            HistoryEventType::SideEffectRecorded => 'side_effect',
            HistoryEventType::VersionMarkerRecorded => 'version',
            HistoryEventType::SelectionResolved => 'selection',
            HistoryEventType::SelectionOperationCancelled => 'selection',
            HistoryEventType::CancellationScopeOpened,
            HistoryEventType::CancellationScopeRequested,
            HistoryEventType::CancellationScopeDeliveryPrepared,
            HistoryEventType::CancellationScopeDelivered,
            HistoryEventType::CancellationScopeRequestConflicted => 'cancellation_scope',
            HistoryEventType::TimerScheduled,
            HistoryEventType::TimerFired,
            HistoryEventType::TimerCancelled => 'timer',
            default => 'workflow',
        };
    }

    private static function summaryFor(
        WorkflowHistoryEvent $event,
        array $payload,
        ?array $command,
        ?array $task,
        ?array $activity,
        ?array $timer,
        ?array $child,
        ?array $failure,
    ): string {
        $activityLabel = self::displayLabel($activity['type'] ?? $activity['class'] ?? 'activity');
        $delaySeconds = $timer['delay_seconds'] ?? null;
        $message = $failure['message'] ?? null;
        $outcome = $command['outcome'] ?? null;
        $rejectionReason = $command['rejection_reason'] ?? null;
        $signalName = $command['target_name'] ?? self::stringValue($payload['signal_name'] ?? null);
        $updateName = $command['target_name'] ?? self::stringValue($payload['update_name'] ?? null);
        $changeId = self::stringValue($payload['change_id'] ?? null);
        $version = self::intValue($payload['version'] ?? null);
        $timerKind = self::stringValue($payload['timer_kind'] ?? null);
        $childLabel = self::displayLabel($child['type'] ?? $child['class'] ?? $child['run_id'] ?? 'child workflow');

        $summary = match ($event->event_type) {
            HistoryEventType::StartAccepted => $outcome === null
                ? 'Start accepted.'
                : sprintf('Start accepted as %s.', $outcome),
            HistoryEventType::StartRejected => $rejectionReason === null
                ? 'Start rejected.'
                : sprintf('Start rejected: %s.', $rejectionReason),
            HistoryEventType::WorkflowStarted => 'Workflow run started.',
            HistoryEventType::CancellationScopeRequested => 'Cooperative operation scope cancellation requested.',
            HistoryEventType::CancellationScopeDeliveryPrepared => 'Operation scope cancellation preparation retained.',
            HistoryEventType::CancellationScopeDelivered => 'Operation scope cancellation delivery boundary recorded.',
            HistoryEventType::CancellationScopeRequestConflicted => 'Operation scope cancellation root conflicts with its accepted request.',
            HistoryEventType::CancellationScopeOpened => sprintf(
                'Cancellation scope %s opened under %s%s.',
                self::stringValue($payload['scope_id'] ?? null) ?? 'unknown',
                self::stringValue($payload['parent_scope_id'] ?? null) ?? 'unknown',
                ($payload['shield_parent'] ?? null) === true ? ' with parent shielding' : '',
            ),
            HistoryEventType::SignalWaitCancelled => 'Signal wait cancelled by its operation scope.',
            HistoryEventType::ConditionWaitCancelled => 'Condition wait cancelled by its operation scope.',
            HistoryEventType::WorkflowContinuedAsNew => sprintf(
                'Continued as new on run %s.',
                self::stringValue($payload['continued_to_run_id'] ?? null) ?? 'unknown'
            ),
            HistoryEventType::SelectionResolved => sprintf(
                'Selected %s member %s.',
                self::stringValue($payload['operation_kind'] ?? null) ?? 'durable operation',
                self::stringValue($payload['member_key'] ?? null)
                    ?? (string) (self::intValue($payload['member_index'] ?? null) ?? 0),
            ),
            HistoryEventType::SelectionOperationCancelled => sprintf(
                'Cancelled selected-group %s member %s.',
                self::stringValue($payload['operation_kind'] ?? null) ?? 'durable operation',
                self::stringValue($payload['member_key'] ?? null)
                    ?? (string) (self::intValue($payload['member_index'] ?? null) ?? 0),
            ),
            HistoryEventType::ChildWorkflowScheduled => sprintf('Scheduled child workflow %s.', $childLabel),
            HistoryEventType::ChildWorkflowAwaited => match ($payload['selection_handle']['status'] ?? null) {
                'waiting' => 'Waiting for a child through a selection handle.',
                'resumed' => 'Child selection wait ended.',
                default => sprintf('Awaited admitted child workflow %s.', $childLabel),
            },
            HistoryEventType::ChildRunStarted => sprintf('Child workflow %s started.', $childLabel),
            HistoryEventType::ChildRunCompleted => sprintf('Child workflow %s completed.', $childLabel),
            HistoryEventType::ChildRunFailed => $message === null
                ? sprintf('Child workflow %s failed.', $childLabel)
                : sprintf('Child workflow %s failed: %s.', $childLabel, $message),
            HistoryEventType::ChildRunCancelled => sprintf('Child workflow %s cancelled.', $childLabel),
            HistoryEventType::ChildRunTerminated => sprintf('Child workflow %s terminated.', $childLabel),
            HistoryEventType::ServiceOperationScheduled => sprintf(
                'Service operation %s scheduled.',
                self::stringValue($payload['operation_name'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ServiceCallStarted => sprintf(
                'Service operation %s started.',
                self::stringValue($payload['operation_name'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ServiceCallCompleted => sprintf(
                'Service operation %s completed.',
                self::stringValue($payload['operation_name'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ServiceCallFailed => sprintf(
                'Service operation %s failed.',
                self::stringValue($payload['operation_name'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ServiceCallCancelled => sprintf(
                'Service operation %s cancelled.',
                self::stringValue($payload['operation_name'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ConditionWaitOpened => ($payload['timeout_seconds'] ?? null) === null
                ? sprintf('Waiting for condition%s.', self::conditionLabel($payload))
                : sprintf(
                    'Waiting for condition%s or timeout after %s.',
                    self::conditionLabel($payload),
                    self::durationLabel(self::intValue($payload['timeout_seconds'] ?? null) ?? 0),
                ),
            HistoryEventType::ConditionWaitSatisfied => 'Condition satisfied.',
            HistoryEventType::ConditionWaitTimedOut => sprintf(
                'Condition timed out after %s.',
                self::durationLabel(self::intValue($payload['timeout_seconds'] ?? null) ?? $delaySeconds ?? 0),
            ),
            HistoryEventType::SignalWaitOpened => $signalName === null
                ? 'Waiting for signal.'
                : (($payload['timeout_seconds'] ?? null) === null
                    ? sprintf('Waiting for signal %s.', $signalName)
                    : sprintf(
                        'Waiting for signal %s or timeout after %s.',
                        $signalName,
                        self::durationLabel(self::intValue($payload['timeout_seconds'] ?? null) ?? 0),
                    )),
            HistoryEventType::SignalReceived => $signalName === null
                ? 'Signal received.'
                : sprintf('Signal %s received.', $signalName),
            HistoryEventType::SignalApplied => $signalName === null
                ? 'Signal applied.'
                : sprintf('Applied signal %s.', $signalName),
            HistoryEventType::SignalRejected => $signalName === null
                ? 'Signal closed without application.'
                : sprintf('Signal %s closed without application: %s.', $signalName, $rejectionReason ?? 'run closed'),
            HistoryEventType::UpdateAccepted => $updateName === null
                ? 'Update accepted.'
                : sprintf('Accepted update %s.', $updateName),
            HistoryEventType::UpdateRejected => match (true) {
                $updateName !== null && $rejectionReason !== null => sprintf(
                    'Rejected update %s: %s.',
                    $updateName,
                    $rejectionReason,
                ),
                $updateName !== null => sprintf('Rejected update %s.', $updateName),
                $rejectionReason !== null => sprintf('Update rejected: %s.', $rejectionReason),
                default => 'Update rejected.',
            },
            HistoryEventType::UpdateApplied => $updateName === null
                ? 'Update applied.'
                : sprintf('Applied update %s.', $updateName),
            HistoryEventType::UpdateCompleted => $message === null
                ? ($updateName === null ? 'Update completed.' : sprintf('Completed update %s.', $updateName))
                : ($updateName === null
                    ? sprintf('Update failed: %s.', $message)
                    : sprintf('Update %s failed: %s.', $updateName, $message)),
            HistoryEventType::RepairRequested => match ($outcome) {
                'repair_dispatched' => sprintf(
                    'Repair recreated %s task.',
                    self::displayLabel($task['type'] ?? 'workflow'),
                ),
                'repair_not_needed' => 'Repair accepted; the run already had a durable resume source.',
                default => 'Repair accepted.',
            },
            HistoryEventType::CancelRequested => 'Cancel requested.',
            HistoryEventType::CooperativeCancellationRequested => 'Cooperative cancellation requested.',
            HistoryEventType::WorkflowTimeoutCleanupStarted => sprintf(
                'Work deadline passed; timeout cleanup runs until %s.',
                self::stringValue($payload['cleanup_deadline_at'] ?? null) ?? 'the hard deadline',
            ),
            HistoryEventType::CooperativeCancellationDelivered => 'Cancellation delivered to workflow code.',
            HistoryEventType::WorkflowCancelled => match ($payload['cancellation_cleanup']['outcome'] ?? null) {
                'completed' => 'Workflow cancelled after cleanup completed.',
                'deadline_expired' => 'Workflow cancelled at the cleanup deadline.',
                'not_delivered' => 'Workflow cancelled without cancellation delivery to workflow code.',
                'unavailable' => 'Workflow cancelled. Cleanup delivery evidence is unavailable.',
                default => 'Workflow cancelled.',
            },
            HistoryEventType::TerminateRequested => 'Terminate requested.',
            HistoryEventType::WorkflowTerminated => 'Workflow terminated.',
            HistoryEventType::ArchiveRequested => match ($outcome) {
                'archive_not_needed' => 'Archive accepted; the run was already archived.',
                'archived' => 'Archive requested.',
                default => 'Archive accepted.',
            },
            HistoryEventType::WorkflowArchived => 'Workflow archived.',
            HistoryEventType::ActivityScheduled => sprintf('Scheduled %s.', $activityLabel),
            HistoryEventType::ActivityStarted => sprintf('Started %s.', $activityLabel),
            HistoryEventType::ActivityHeartbeatRecorded => sprintf('Recorded heartbeat for %s.', $activityLabel),
            HistoryEventType::ActivityRetryScheduled => sprintf(
                'Scheduled retry %d for %s.',
                (self::intValue($payload['retry_after_attempt'] ?? null) ?? 0) + 1,
                $activityLabel,
            ),
            HistoryEventType::ActivityCompleted => sprintf('Completed %s.', $activityLabel),
            HistoryEventType::ActivityFailed => $message === null
                ? sprintf('Failed %s.', $activityLabel)
                : sprintf('Failed %s: %s.', $activityLabel, $message),
            HistoryEventType::ActivityCancelled => sprintf('Cancelled %s.', $activityLabel),
            HistoryEventType::ActivityCancellationAcknowledged => sprintf(
                'Worker reported stopped callback for %s%s.',
                $activityLabel,
                ($payload['received_after_deadline'] ?? false) === true ? ' after the cleanup deadline' : '',
            ),
            HistoryEventType::ActivityTimedOut => $message === null
                ? sprintf('Timed out %s.', $activityLabel)
                : sprintf('Timed out %s: %s.', $activityLabel, $message),
            HistoryEventType::FailureHandled => $message === null
                ? 'Failure handled.'
                : sprintf('Handled failure: %s.', $message),
            HistoryEventType::SideEffectRecorded => 'Recorded side effect.',
            HistoryEventType::ExternalSignalRequested => sprintf(
                'Requested signal %s to workflow %s.',
                $signalName ?? 'signal',
                self::stringValue($payload['target_workflow_instance_id'] ?? null) ?? 'workflow',
            ),
            HistoryEventType::ExternalSignalDelivered => sprintf(
                'Delivered signal %s to workflow %s.',
                $signalName ?? 'signal',
                self::stringValue($payload['target_workflow_instance_id'] ?? null) ?? 'workflow',
            ),
            HistoryEventType::ExternalSignalFailed => sprintf(
                'Signal %s to workflow %s was not delivered: %s.',
                $signalName ?? 'signal',
                self::stringValue($payload['target_workflow_instance_id'] ?? null) ?? 'workflow',
                self::stringValue($payload['reason'] ?? null) ?? 'failed',
            ),
            HistoryEventType::SearchAttributesUpserted => 'Search attributes upserted.',
            HistoryEventType::MemoUpserted => 'Memo upserted.',
            HistoryEventType::VersionMarkerRecorded => match (true) {
                $changeId !== null && $version !== null => sprintf(
                    'Recorded version marker %s = %d.',
                    $changeId,
                    $version
                ),
                $changeId !== null => sprintf('Recorded version marker %s.', $changeId),
                $version !== null => sprintf('Recorded version marker %d.', $version),
                default => 'Recorded version marker.',
            },
            HistoryEventType::TimerScheduled => match ($timerKind) {
                'condition_timeout' => $delaySeconds === null
                    ? 'Scheduled condition timeout.'
                    : sprintf('Scheduled condition timeout for %s.', self::durationLabel($delaySeconds)),
                'signal_timeout' => $delaySeconds === null
                    ? 'Scheduled signal timeout.'
                    : sprintf('Scheduled signal timeout for %s.', self::durationLabel($delaySeconds)),
                default => $delaySeconds === null
                    ? 'Scheduled timer.'
                    : sprintf('Scheduled timer for %s.', self::durationLabel($delaySeconds)),
            },
            HistoryEventType::TimerFired => match ($timerKind) {
                'condition_timeout' => $delaySeconds === null
                    ? 'Condition timeout fired.'
                    : sprintf('Condition timeout fired after %s.', self::durationLabel($delaySeconds)),
                'signal_timeout' => $delaySeconds === null
                    ? 'Signal timeout fired.'
                    : sprintf('Signal timeout fired after %s.', self::durationLabel($delaySeconds)),
                default => $delaySeconds === null
                    ? 'Timer fired.'
                    : sprintf('Timer fired after %s.', self::durationLabel($delaySeconds)),
            },
            HistoryEventType::TimerCancelled => match ($timerKind) {
                'condition_timeout' => 'Condition timeout cancelled.',
                'signal_timeout' => 'Signal timeout cancelled.',
                default => 'Timer cancelled.',
            },
            HistoryEventType::ChildCancellationRequested => sprintf(
                'Child cancellation %s under policy %s%s.',
                self::stringValue($payload['request_outcome'] ?? null) ?? 'requested',
                self::stringValue($payload['policy'] ?? null) ?? 'unknown',
                self::stringValue($payload['rejection_reason'] ?? null) !== null
                    ? ': ' . $payload['rejection_reason'] : '',
            ),
            HistoryEventType::ChildCancellationResolved => sprintf(
                'Child cancellation resolved with durable outcome %s.',
                self::stringValue($payload['child_status'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ParentCloseCancellationRequested => sprintf(
                'Parent-close policy requested cooperative child cleanup, deadline %s.',
                self::stringValue($payload['cancellation']['cleanup_deadline_at'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ParentClosePolicyApplied => sprintf(
                'Applied parent-close policy %s to child %s.',
                self::stringValue($payload['policy'] ?? null) ?? 'unknown',
                self::stringValue($payload['child_instance_id'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ParentClosePolicyFailed => sprintf(
                'Failed to apply parent-close policy %s to child %s: %s',
                self::stringValue($payload['policy'] ?? null) ?? 'unknown',
                self::stringValue($payload['child_instance_id'] ?? null) ?? 'unknown',
                self::stringValue($payload['error'] ?? null) ?? 'unknown error',
            ),
            HistoryEventType::MessageCursorAdvanced => sprintf(
                'Message cursor advanced to %d.',
                self::intValue($payload['new_position'] ?? null) ?? 0,
            ),
            HistoryEventType::WorkflowCompleted => 'Workflow completed.',
            HistoryEventType::WorkflowTimedOut => trim(match ($payload['timeout_kind'] ?? null) {
                'execution_timeout' => 'Workflow execution deadline expired.',
                'run_timeout' => 'Workflow run deadline expired.',
                default => $message === null
                    ? 'Workflow timed out.'
                    : sprintf('Workflow timed out: %s.', $message),
            } . ' ' . (TimeoutCleanup::summary($payload[TimeoutCleanup::STARTED_KEY] ?? null) ?? '')),
            HistoryEventType::WorkflowFailed => $message === null
                ? 'Workflow failed.'
                : sprintf('Workflow failed: %s.', $message),
            HistoryEventType::ScheduleCreated => sprintf(
                'Schedule %s created.',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::SchedulePaused => sprintf(
                'Schedule %s paused.',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ScheduleResumed => sprintf(
                'Schedule %s resumed.',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ScheduleUpdated => sprintf(
                'Schedule %s updated.',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ScheduleTriggered => sprintf(
                'Triggered by schedule %s (trigger #%d).',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
                self::intValue($payload['trigger_number'] ?? null) ?? 0,
            ),
            HistoryEventType::ScheduleDeleted => sprintf(
                'Schedule %s deleted.',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
            ),
            HistoryEventType::ScheduleTriggerSkipped => sprintf(
                'Schedule %s trigger skipped: %s.',
                self::stringValue($payload['schedule_id'] ?? null) ?? 'unknown',
                self::stringValue($payload['reason'] ?? null) ?? 'unknown reason',
            ),
        };

        $recoveryNotice = ($payload['local_recovery']['callback_stop_state'] ?? null) === 'unknown'
            ? ' The previous attempt lost authority. Callback stop is unknown.'
            : '';

        return self::boundedSummary($summary, $recoveryNotice);
    }

    private static function boundedSummary(string $summary, string $recoveryNotice): string
    {
        if (strlen($summary) + strlen($recoveryNotice) <= self::MAX_SUMMARY_BYTES) {
            return $summary . $recoveryNotice;
        }

        // MySQL TEXT counts bytes. Bound only this derived display value,
        // preserving full failure evidence and the callback-authority notice.
        $prefixBytes = self::MAX_SUMMARY_BYTES
            - strlen(self::SUMMARY_TRUNCATION_MARKER)
            - strlen($recoveryNotice);

        return mb_strcut($summary, 0, $prefixBytes, 'UTF-8')
            . self::SUMMARY_TRUNCATION_MARKER . $recoveryNotice;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private static function childMetadata(WorkflowHistoryEvent $event, array $payload): ?array
    {
        if (
            ! array_key_exists('child_call_id', $payload)
            && ! array_key_exists('child_workflow_instance_id', $payload)
            && ! array_key_exists('child_workflow_run_id', $payload)
            && ! array_key_exists('child_workflow_type', $payload)
            && ! array_key_exists('child_workflow_class', $payload)
            && ! in_array($event->event_type, [
                HistoryEventType::ChildWorkflowScheduled,
                HistoryEventType::ChildRunStarted,
                HistoryEventType::ChildRunCompleted,
                HistoryEventType::ChildRunFailed,
                HistoryEventType::ChildRunCancelled,
                HistoryEventType::ChildRunTerminated,
            ], true)
        ) {
            return null;
        }

        return [
            'child_call_id' => self::stringValue($payload['child_call_id'] ?? null)
                ?? self::legacyChildCallId($event, $payload),
            'instance_id' => self::stringValue($payload['child_workflow_instance_id'] ?? null),
            'run_id' => self::stringValue($payload['child_workflow_run_id'] ?? null),
            'type' => self::stringValue($payload['child_workflow_type'] ?? null),
            'class' => self::stringValue($payload['child_workflow_class'] ?? null),
            'status' => self::stringValue($payload['child_status'] ?? null)
                ?? match ($event->event_type) {
                    HistoryEventType::ChildRunCompleted => 'completed',
                    HistoryEventType::ChildRunFailed => 'failed',
                    HistoryEventType::ChildRunCancelled => 'cancelled',
                    HistoryEventType::ChildRunTerminated => 'terminated',
                    default => null,
                },
            'run_number' => self::intValue($payload['child_run_number'] ?? null),
            'parallel_group_path' => ParallelChildGroup::metadataPathFromPayload($payload),
            ...(in_array($event->event_type, [
                HistoryEventType::ChildCancellationRequested,
                HistoryEventType::ChildCancellationResolved,
            ], true) ? [
                'cancellation' => [
                    'policy' => self::stringValue($payload['policy'] ?? null),
                    'parent_request_id' => self::stringValue($payload['parent_request_id'] ?? null),
                    'root_request_id' => self::stringValue($payload['root_request_id'] ?? null),
                    'cleanup_deadline_at' => self::timestamp($payload['cleanup_deadline_at'] ?? null),
                    'child_request_id' => self::stringValue($payload['child_request_id'] ?? null),
                    'child_root_request_id' => self::stringValue($payload['child_root_request_id'] ?? null),
                    'child_cleanup_deadline_at' => self::timestamp($payload['child_cleanup_deadline_at'] ?? null),
                    'request_outcome' => self::stringValue($payload['request_outcome'] ?? null),
                    'rejection_reason' => self::stringValue($payload['rejection_reason'] ?? null),
                    'terminal_history_event_id' => self::stringValue(
                        $payload['child_terminal_history_event_id'] ?? null
                    ),
                    'terminal_event_type' => self::stringValue($payload['child_terminal_event_type'] ?? null),
                ],
            ] : []),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function legacyChildCallId(WorkflowHistoryEvent $event, array $payload): ?string
    {
        if (! in_array($event->event_type, [
            HistoryEventType::ChildWorkflowScheduled,
            HistoryEventType::ChildRunStarted,
        ], true)) {
            return null;
        }

        return self::stringValue($payload['workflow_link_id'] ?? null);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private static function commandMetadata(
        WorkflowHistoryEvent $event,
        ?WorkflowCommand $command,
        array $payload,
        ?string $commandId,
        ?int $protectionVersion,
    ): ?array {
        $snapshot = self::arrayValue($payload['command'] ?? null);
        $publicContext = $command?->publicContext() ?? [];
        $resolvedCommandId = $command?->id
            ?? $commandId
            ?? self::stringValue($snapshot['id'] ?? null);

        if (
            $command === null
            && $resolvedCommandId === null
            && $snapshot === null
            && ! array_key_exists('outcome', $payload)
            && ! array_key_exists('rejection_reason', $payload)
            && ! array_key_exists('command_type', $payload)
        ) {
            return null;
        }

        $payloadCodec = self::stringValue($snapshot['payload_codec'] ?? null)
            ?? (is_string($command?->payload_codec ?? null) ? $command->payload_codec : null);
        $snapshotPayloadEnvelope = self::externalStorageEnvelope($snapshot['payload'] ?? null);
        $payloadBlob = self::stringValue($snapshot['payload'] ?? null)
            ?? (is_string($command?->payload ?? null) ? $command->payload : null);
        $payloadStoredExternally = $snapshotPayloadEnvelope !== null
            || ($payloadBlob !== null && ExternalPayloads::isStoredReference($payloadBlob));
        $commandType = self::stringValue($snapshot['type'] ?? null)
            ?? $command?->command_type?->value
            ?? self::stringValue($payload['command_type'] ?? null);

        return [
            'id' => $resolvedCommandId,
            'sequence' => self::intValue($snapshot['sequence'] ?? null) ?? $command?->command_sequence,
            'type' => $commandType,
            'target_scope' => self::stringValue($snapshot['target_scope'] ?? null)
                ?? $command?->target_scope,
            'requested_run_id' => self::stringValue($snapshot['requested_run_id'] ?? null)
                ?? $command?->requestedRunId(),
            'resolved_run_id' => self::stringValue($snapshot['resolved_run_id'] ?? null)
                ?? $command?->resolvedRunId(),
            'target_name' => self::stringValue($snapshot['target_name'] ?? null)
                ?? ($payloadStoredExternally ? null : $command?->targetName())
                ?? self::stringValue($payload['signal_name'] ?? null)
                ?? self::stringValue($payload['update_name'] ?? null),
            'payload_codec' => $payloadCodec,
            'payload_available' => $snapshotPayloadEnvelope !== null || CommandPayloadPreview::available($payloadBlob),
            'payload' => RunPayloadProtection::operatorPreview(
                RunPayloadProtection::commandInputVersion($protectionVersion, $commandType),
                $snapshotPayloadEnvelope ?? $payloadBlob,
            ) ?? $snapshotPayloadEnvelope ?? CommandPayloadPreview::previewWithCodec($payloadBlob, $payloadCodec),
            'source' => self::stringValue($snapshot['source'] ?? null) ?? $command?->source,
            'context' => self::arrayValue(
                $snapshot['context'] ?? null
            ) ?? ($publicContext === [] ? null : $publicContext),
            'caller_label' => self::stringValue($snapshot['caller_label'] ?? null) ?? $command?->callerLabel(),
            'principal_type' => self::stringValue($snapshot['principal_type'] ?? null) ?? $command?->principalType(),
            'principal_id' => self::stringValue($snapshot['principal_id'] ?? null) ?? $command?->principalId(),
            'principal_label' => self::stringValue($snapshot['principal_label'] ?? null) ?? $command?->principalLabel(),
            'auth_status' => self::stringValue($snapshot['auth_status'] ?? null) ?? $command?->authStatus(),
            'auth_method' => self::stringValue($snapshot['auth_method'] ?? null) ?? $command?->authMethod(),
            'request_method' => self::stringValue($snapshot['request_method'] ?? null) ?? $command?->requestMethod(),
            'request_path' => self::stringValue($snapshot['request_path'] ?? null) ?? $command?->requestPath(),
            'request_route_name' => self::stringValue($snapshot['request_route_name'] ?? null)
                ?? $command?->requestRouteName(),
            'request_fingerprint' => self::stringValue($snapshot['request_fingerprint'] ?? null)
                ?? $command?->requestFingerprint(),
            'status' => self::historicalCommandStatus($event, $command),
            'outcome' => self::historicalCommandOutcome($event, $command, $payload),
            'rejection_reason' => self::stringValue($snapshot['rejection_reason'] ?? null)
                ?? $command?->rejection_reason
                ?? self::stringValue($payload['rejection_reason'] ?? null),
            'accepted_at' => self::timestamp($snapshot['accepted_at'] ?? null) ?? self::timestamp(
                $command?->accepted_at
            ),
            'applied_at' => self::timestamp($snapshot['applied_at'] ?? null) ?? self::timestamp($command?->applied_at),
            'rejected_at' => self::timestamp($snapshot['rejected_at'] ?? null) ?? self::timestamp(
                $command?->rejected_at
            ),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function externalStorageEnvelope(mixed $payload): ?array
    {
        if (! is_array($payload) || ! isset($payload['external_storage']) || ! is_array($payload['external_storage'])) {
            return null;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function taskMetadata(
        WorkflowHistoryEvent $event,
        ?WorkflowTask $task,
        array $payload,
        ?string $taskId,
    ): ?array {
        $snapshot = self::arrayValue($payload['task'] ?? null);
        $resolvedTaskId = $task?->id
            ?? $taskId
            ?? self::stringValue($snapshot['id'] ?? null);

        if ($task === null && $resolvedTaskId === null && $snapshot === null) {
            return null;
        }

        if ($event->event_type === HistoryEventType::RepairRequested) {
            return [
                'id' => $resolvedTaskId,
                'type' => self::stringValue($payload['task_type'] ?? null)
                    ?? self::stringValue($snapshot['type'] ?? null)
                    ?? $task?->task_type?->value,
                'status' => $resolvedTaskId === null ? null : TaskStatus::Ready->value,
                'available_at' => self::timestamp($snapshot['available_at'] ?? null) ?? self::timestamp(
                    $task?->available_at
                ),
                'leased_at' => self::timestamp($snapshot['leased_at'] ?? null) ?? self::timestamp($task?->leased_at),
                'lease_expires_at' => self::timestamp($snapshot['lease_expires_at'] ?? null)
                    ?? self::timestamp($task?->lease_expires_at),
                'attempt_count' => null,
            ];
        }

        $historicalType = self::historicalTaskType($event, $resolvedTaskId);
        $historicalStatus = self::historicalTaskStatus($event, $resolvedTaskId);

        return [
            'id' => $resolvedTaskId,
            'type' => $historicalType
                ?? self::stringValue($snapshot['type'] ?? null)
                ?? $task?->task_type?->value,
            'status' => $historicalStatus
                ?? self::stringValue($snapshot['status'] ?? null)
                ?? $task?->status?->value,
            'available_at' => self::timestamp($snapshot['available_at'] ?? null) ?? self::timestamp(
                $task?->available_at
            ),
            'leased_at' => self::timestamp($snapshot['leased_at'] ?? null) ?? self::timestamp($task?->leased_at),
            'lease_expires_at' => self::timestamp($snapshot['lease_expires_at'] ?? null)
                ?? self::timestamp($task?->lease_expires_at),
            'attempt_count' => array_key_exists('attempt_count', $snapshot ?? [])
                ? self::intValue($snapshot['attempt_count'])
                : $task?->attempt_count,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private static function activityMetadata(
        WorkflowHistoryEvent $event,
        ?ActivityExecution $activity,
        array $payload,
        ?string $activityId,
        ?array $failure,
    ): ?array {
        $snapshot = ActivitySnapshot::fromEvent($event);

        if (
            $snapshot === null
            && $activity === null
            && $activityId === null
            && ! array_key_exists('activity_type', $payload)
            && ! array_key_exists('activity_class', $payload)
        ) {
            return null;
        }

        $resolvedActivityId = $activity?->id
            ?? $activityId
            ?? (
                self::stringValue($failure['source_kind'] ?? null) === 'activity_execution'
                    ? self::stringValue($failure['source_id'] ?? null)
                    : null
            );

        return [
            'id' => self::stringValue($snapshot['id'] ?? null)
                ?? $resolvedActivityId,
            'idempotency_key' => self::stringValue($snapshot['idempotency_key'] ?? null)
                ?? $resolvedActivityId,
            'sequence' => self::intValue($snapshot['sequence'] ?? null)
                ?? $activity?->sequence
                ?? self::intValue($payload['sequence'] ?? null),
            'type' => self::stringValue($snapshot['type'] ?? null)
                ?? $activity?->activity_type
                ?? self::stringValue($payload['activity_type'] ?? null),
            'class' => self::stringValue($snapshot['class'] ?? null)
                ?? $activity?->activity_class
                ?? self::stringValue($payload['activity_class'] ?? null),
            'parallel_group_path' => ParallelChildGroup::metadataPathFromPayload($payload),
            'attempt_id' => self::stringValue($snapshot['attempt_id'] ?? null)
                ?? ($event->event_type === HistoryEventType::ActivityCancellationAcknowledged
                    ? self::stringValue($payload['activity_attempt_id'] ?? null) : null)
                ?? ($event->event_type === HistoryEventType::ActivityScheduled
                    ? null
                    : self::stringValue($activity?->current_attempt_id)),
            'status' => self::stringValue($snapshot['status'] ?? null)
                ?? match ($event->event_type) {
                    HistoryEventType::ActivityScheduled => 'pending',
                    HistoryEventType::ActivityStarted => 'running',
                    HistoryEventType::ActivityHeartbeatRecorded => 'running',
                    HistoryEventType::ActivityRetryScheduled => 'pending',
                    HistoryEventType::ActivityCompleted => 'completed',
                    HistoryEventType::ActivityFailed => 'failed',
                    HistoryEventType::ActivityTimedOut => 'failed',
                    HistoryEventType::ActivityCancelled,
                    HistoryEventType::ActivityCancellationAcknowledged => 'cancelled',
                    default => $activity?->status?->value,
                },
            'attempt_count' => self::intValue($snapshot['attempt_count'] ?? null)
                ?? ($event->event_type === HistoryEventType::ActivityScheduled
                    ? (($activity?->status?->value === 'pending' && $activity?->started_at === null)
                        ? 0
                        : ($activity?->attempt_count ?? 1))
                    : $activity?->attempt_count),
            'retry_policy' => is_array($snapshot['retry_policy'] ?? null)
                ? $snapshot['retry_policy']
                : ($activity?->retry_policy ?? null),
            'connection' => self::stringValue($snapshot['connection'] ?? null)
                ?? $activity?->connection,
            'queue' => self::stringValue($snapshot['queue'] ?? null)
                ?? $activity?->queue,
            'started_at' => $event->event_type === HistoryEventType::ActivityScheduled
                ? null
                : self::timestamp(
                    self::stringValue($snapshot['started_at'] ?? null)
                    ?? $activity?->started_at
                    ?? ($event->event_type === HistoryEventType::ActivityStarted ? $event->recorded_at : null)
                ),
            'closed_at' => in_array($event->event_type, [
                HistoryEventType::ActivityCompleted,
                HistoryEventType::ActivityFailed,
                HistoryEventType::ActivityTimedOut,
                HistoryEventType::ActivityCancelled,
            ], true)
                ? self::timestamp(self::stringValue($snapshot['closed_at'] ?? null) ?? $activity?->closed_at)
                : null,
            'last_heartbeat_at' => self::timestamp(self::stringValue($snapshot['last_heartbeat_at'] ?? null))
                ?? self::timestamp($activity?->last_heartbeat_at),
            'last_heartbeat_progress' => HeartbeatProgress::fromStored(
                $snapshot['last_heartbeat_progress'] ?? ($payload['progress'] ?? null),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private static function timerMetadata(
        WorkflowHistoryEvent $event,
        ?WorkflowTimer $timer,
        array $payload,
        ?string $timerId,
    ): ?array {
        if (
            $timer === null
            && $timerId === null
            && ! array_key_exists('delay_seconds', $payload)
            && ! array_key_exists('fire_at', $payload)
            && ! array_key_exists('fired_at', $payload)
            && ! array_key_exists('cancelled_at', $payload)
        ) {
            return null;
        }

        return [
            'id' => $timerId ?? $timer?->id,
            'sequence' => self::intValue($payload['sequence'] ?? null) ?? $timer?->sequence,
            'status' => match ($event->event_type) {
                HistoryEventType::TimerScheduled => 'pending',
                HistoryEventType::TimerFired => 'fired',
                HistoryEventType::TimerCancelled => 'cancelled',
                default => $timer?->status?->value,
            },
            'delay_seconds' => self::intValue($payload['delay_seconds'] ?? null) ?? $timer?->delay_seconds,
            'fire_at' => self::timestamp(self::stringValue($payload['fire_at'] ?? null) ?? $timer?->fire_at),
            'fired_at' => $event->event_type === HistoryEventType::TimerScheduled
                ? null
                : self::timestamp(self::stringValue($payload['fired_at'] ?? null) ?? $timer?->fired_at),
            'cancelled_at' => $event->event_type === HistoryEventType::TimerCancelled
                ? self::timestamp(self::stringValue($payload['cancelled_at'] ?? null) ?? $timer?->cancelled_at)
                : null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private static function failureMetadata(
        WorkflowHistoryEvent $event,
        ?array $failure,
        array $payload,
        ?string $failureId,
    ): ?array {
        if (
            $failure === null
            && $failureId === null
            && ! array_key_exists('message', $payload)
            && ! array_key_exists('exception_class', $payload)
            && ! array_key_exists('source_kind', $payload)
            && ! array_key_exists('source_id', $payload)
        ) {
            return null;
        }

        return [
            'id' => self::stringValue($failure['id'] ?? null) ?? $failureId,
            'source_kind' => self::stringValue($payload['source_kind'] ?? null)
                ?? self::stringValue($failure['source_kind'] ?? null),
            'source_id' => self::stringValue($payload['source_id'] ?? null)
                ?? self::stringValue($failure['source_id'] ?? null),
            'propagation_kind' => match ($event->event_type) {
                HistoryEventType::ActivityFailed => 'activity',
                HistoryEventType::ActivityTimedOut => 'timeout',
                HistoryEventType::ChildRunFailed => 'child',
                HistoryEventType::ChildRunCancelled,
                HistoryEventType::WorkflowCancelled => 'cancelled',
                HistoryEventType::ChildRunTerminated,
                HistoryEventType::WorkflowTerminated => 'terminated',
                HistoryEventType::WorkflowTimedOut => 'timeout',
                HistoryEventType::WorkflowFailed => 'terminal',
                HistoryEventType::FailureHandled => self::stringValue($payload['propagation_kind'] ?? null)
                    ?? self::stringValue($failure['propagation_kind'] ?? null),
                HistoryEventType::UpdateCompleted => (self::stringValue($failure['id'] ?? null) ?? $failureId) === null
                    ? null
                    : 'update',
                default => self::stringValue($failure['propagation_kind'] ?? null),
            },
            'failure_category' => self::stringValue($payload['failure_category'] ?? null)
                ?? self::stringValue($failure['failure_category'] ?? null)
                ?? match ($event->event_type) {
                    HistoryEventType::ActivityFailed => 'activity',
                    HistoryEventType::ActivityTimedOut => 'timeout',
                    HistoryEventType::ChildRunFailed => 'child_workflow',
                    HistoryEventType::ChildRunCancelled,
                    HistoryEventType::WorkflowCancelled => 'cancelled',
                    HistoryEventType::ChildRunTerminated,
                    HistoryEventType::WorkflowTerminated => 'terminated',
                    HistoryEventType::WorkflowTimedOut => 'timeout',
                    HistoryEventType::WorkflowFailed => 'application',
                    HistoryEventType::UpdateCompleted => (self::stringValue(
                        $failure['id'] ?? null
                    ) ?? $failureId) === null
                        ? null
                        : 'application',
                    default => null,
                },
            'non_retryable' => (bool) ($payload['non_retryable'] ?? $failure['non_retryable'] ?? false),
            'handled' => match ($event->event_type) {
                HistoryEventType::FailureHandled => true,
                HistoryEventType::ActivityFailed,
                HistoryEventType::ActivityTimedOut,
                HistoryEventType::WorkflowTimedOut,
                HistoryEventType::WorkflowFailed => false,
                HistoryEventType::UpdateCompleted => (self::stringValue($failure['id'] ?? null) ?? $failureId) === null
                    ? null
                    : false,
                default => is_bool($failure['handled'] ?? null) ? $failure['handled'] : null,
            },
            'exception_type' => self::stringValue($payload['exception_type'] ?? null)
                ?? self::stringValue($failure['exception_type'] ?? null),
            'exception_class' => self::stringValue($payload['exception_class'] ?? null)
                ?? self::stringValue($failure['exception_class'] ?? null),
            'exception_resolved_class' => self::stringValue($failure['exception_resolved_class'] ?? null),
            'exception_resolution_source' => self::stringValue($failure['exception_resolution_source'] ?? null),
            'exception_resolution_error' => self::stringValue($failure['exception_resolution_error'] ?? null),
            'exception_replay_blocked' => (bool) ($failure['exception_replay_blocked'] ?? false),
            'message' => self::stringValue($payload['message'] ?? null)
                ?? self::stringValue($failure['message'] ?? null),
            'file' => self::stringValue($failure['file'] ?? null),
            'line' => self::intValue($failure['line'] ?? null),
        ];
    }

    private static function sourceKindFor(WorkflowHistoryEvent $event): string
    {
        return match ($event->event_type) {
            HistoryEventType::StartAccepted,
            HistoryEventType::StartRejected,
            HistoryEventType::SignalReceived,
            HistoryEventType::SignalRejected,
            HistoryEventType::UpdateAccepted,
            HistoryEventType::UpdateRejected,
            HistoryEventType::UpdateApplied,
            HistoryEventType::UpdateCompleted,
            HistoryEventType::RepairRequested,
            HistoryEventType::CancelRequested,
            HistoryEventType::CooperativeCancellationRequested,
            HistoryEventType::TerminateRequested,
            HistoryEventType::ArchiveRequested => 'workflow_command',
            HistoryEventType::SignalWaitOpened,
            HistoryEventType::SignalApplied => 'signal_wait',
            HistoryEventType::ChildWorkflowScheduled,
            HistoryEventType::ChildWorkflowAwaited,
            HistoryEventType::ChildRunStarted,
            HistoryEventType::ChildRunCompleted,
            HistoryEventType::ChildRunFailed,
            HistoryEventType::ChildRunCancelled,
            HistoryEventType::ChildRunTerminated => 'child_workflow_run',
            HistoryEventType::ServiceOperationScheduled,
            HistoryEventType::ServiceCallStarted,
            HistoryEventType::ServiceCallCompleted,
            HistoryEventType::ServiceCallFailed,
            HistoryEventType::ServiceCallCancelled => 'workflow_service_call',
            HistoryEventType::ConditionWaitOpened,
            HistoryEventType::ConditionWaitSatisfied,
            HistoryEventType::ConditionWaitTimedOut => 'condition_wait',
            HistoryEventType::ActivityScheduled,
            HistoryEventType::ActivityStarted,
            HistoryEventType::ActivityHeartbeatRecorded,
            HistoryEventType::ActivityRetryScheduled,
            HistoryEventType::ActivityCompleted,
            HistoryEventType::ActivityFailed,
            HistoryEventType::ActivityCancelled,
            HistoryEventType::ActivityCancellationAcknowledged,
            HistoryEventType::ActivityTimedOut => 'activity_execution',
            HistoryEventType::FailureHandled => 'workflow_failure',
            HistoryEventType::VersionMarkerRecorded => 'version_marker',
            HistoryEventType::TimerScheduled,
            HistoryEventType::TimerFired,
            HistoryEventType::TimerCancelled => 'timer',
            default => 'workflow_run',
        };
    }

    /**
     * @param array<string, mixed>|null $command
     * @param array<string, mixed>|null $task
     * @param array<string, mixed>|null $activity
     * @param array<string, mixed>|null $timer
     * @param array<string, mixed>|null $child
     * @param array<string, mixed>|null $failure
     */
    private static function sourceIdFor(
        WorkflowHistoryEvent $event,
        ?array $command,
        ?array $task,
        ?array $activity,
        ?array $timer,
        ?array $child,
        ?array $failure,
    ): ?string {
        return match (self::sourceKindFor($event)) {
            'workflow_command' => self::stringValue($command['id'] ?? null),
            'workflow_service_call' => self::stringValue($event->payload['service_call_id'] ?? null),
            'signal_wait' => self::stringValue($event->payload['signal_wait_id'] ?? null),
            'condition_wait' => self::stringValue($event->payload['condition_wait_id'] ?? null),
            'version_marker' => self::stringValue($event->payload['change_id'] ?? null),
            'child_workflow_run' => self::stringValue($child['run_id'] ?? null)
                ?? self::stringValue($child['instance_id'] ?? null),
            'activity_execution' => self::stringValue($activity['id'] ?? null)
                ?? (
                    self::stringValue($failure['source_kind'] ?? null) === 'activity_execution'
                        ? self::stringValue($failure['source_id'] ?? null)
                        : null
                ),
            'workflow_failure' => self::stringValue($failure['id'] ?? null)
                ?? self::stringValue($event->payload['failure_id'] ?? null),
            'timer' => self::stringValue($timer['id'] ?? null),
            'workflow_run' => self::stringValue($event->workflow_run_id),
            default => self::stringValue($task['id'] ?? null),
        };
    }

    private static function historicalCommandStatus(
        WorkflowHistoryEvent $event,
        ?WorkflowCommand $command,
    ): ?string {
        return match ($event->event_type) {
            HistoryEventType::StartRejected => 'rejected',
            HistoryEventType::UpdateRejected => 'rejected',
            HistoryEventType::StartAccepted,
            HistoryEventType::SignalReceived,
            HistoryEventType::UpdateAccepted,
            HistoryEventType::UpdateApplied,
            HistoryEventType::UpdateCompleted,
            HistoryEventType::RepairRequested,
            HistoryEventType::CancelRequested,
            HistoryEventType::CooperativeCancellationRequested,
            HistoryEventType::TerminateRequested,
            HistoryEventType::ArchiveRequested => 'accepted',
            default => $command?->status?->value,
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function historicalCommandOutcome(
        WorkflowHistoryEvent $event,
        ?WorkflowCommand $command,
        array $payload,
    ): ?string {
        $payloadOutcome = self::stringValue($payload['outcome'] ?? null);

        if ($payloadOutcome !== null) {
            return $payloadOutcome;
        }

        return match ($event->event_type) {
            HistoryEventType::SignalReceived => 'signal_received',
            HistoryEventType::UpdateAccepted,
            HistoryEventType::UpdateApplied => null,
            HistoryEventType::UpdateCompleted => array_key_exists('failure_id', $payload)
                ? 'update_failed'
                : 'update_completed',
            HistoryEventType::CancelRequested => 'cancelled',
            HistoryEventType::CooperativeCancellationRequested => 'cancellation_requested',
            HistoryEventType::WorkflowTimeoutCleanupStarted => 'cancellation_requested',
            HistoryEventType::TerminateRequested => 'terminated',
            HistoryEventType::ArchiveRequested => 'archived',
            default => $command?->outcome?->value,
        };
    }

    private static function historicalTaskType(WorkflowHistoryEvent $event, ?string $taskId): ?string
    {
        if ($taskId === null) {
            return null;
        }
        if (($event->payload['local_activity'] ?? null) === true
            || ($event->payload['execution_mode'] ?? null) === LocalActivityRuntime::EXECUTION_MODE) {
            return 'workflow';
        }

        return match ($event->event_type) {
            HistoryEventType::ActivityStarted,
            HistoryEventType::ActivityHeartbeatRecorded,
            HistoryEventType::ActivityRetryScheduled,
            HistoryEventType::ActivityCompleted,
            HistoryEventType::ActivityFailed,
            HistoryEventType::ActivityCancelled,
            HistoryEventType::ActivityCancellationAcknowledged,
            HistoryEventType::ActivityTimedOut => 'activity',
            HistoryEventType::TimerFired => 'timer',
            default => 'workflow',
        };
    }

    private static function historicalTaskStatus(WorkflowHistoryEvent $event, ?string $taskId): ?string
    {
        if ($taskId === null) {
            return null;
        }
        if (($event->payload['local_activity'] ?? null) === true
            || ($event->payload['execution_mode'] ?? null) === LocalActivityRuntime::EXECUTION_MODE) {
            return self::stringValue($event->payload['task']['status'] ?? null);
        }

        return match ($event->event_type) {
            HistoryEventType::ActivityStarted,
            HistoryEventType::ActivityHeartbeatRecorded => 'leased',
            HistoryEventType::ActivityCancelled,
            HistoryEventType::ActivityCancellationAcknowledged => 'cancelled',
            HistoryEventType::WorkflowFailed => 'failed',
            HistoryEventType::WorkflowTimedOut => 'completed',
            default => 'completed',
        };
    }

    private static function displayLabel(string $value): string
    {
        return str_contains($value, '\\')
            ? class_basename($value)
            : $value;
    }

    private static function durationLabel(int $seconds): string
    {
        return $seconds === 1
            ? '1 second'
            : sprintf('%d seconds', $seconds);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function conditionLabel(array $payload): string
    {
        $conditionKey = self::stringValue($payload['condition_key'] ?? null);

        return $conditionKey === null
            ? ''
            : sprintf(' %s', $conditionKey);
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function arrayValue(mixed $value): ?array
    {
        return is_array($value)
            ? $value
            : null;
    }

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private static function timestamp(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toJSON();
        }

        return self::stringValue($value);
    }
}
