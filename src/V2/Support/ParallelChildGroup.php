<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Exceptions\HistoryEventShapeMismatchException;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

final class ParallelChildGroup
{
    public const SCHEDULING_CONTINUATION = 'parallel_child_scheduling_continuation';

    /**
     * History events that carry a parallel member's group metadata.
     */
    private const PARALLEL_MEMBER_EVENT_TYPES = [
        HistoryEventType::ActivityScheduled,
        HistoryEventType::ActivityStarted,
        HistoryEventType::ActivityRetryScheduled,
        HistoryEventType::ActivityCompleted,
        HistoryEventType::ActivityFailed,
        HistoryEventType::ActivityCancelled,
        HistoryEventType::ActivityTimedOut,
        HistoryEventType::TimerScheduled,
        HistoryEventType::TimerFired,
        HistoryEventType::TimerCancelled,
        HistoryEventType::ConditionWaitOpened,
        HistoryEventType::ConditionWaitSatisfied,
        HistoryEventType::ConditionWaitTimedOut,
        HistoryEventType::SignalWaitOpened,
        HistoryEventType::SignalApplied,
        HistoryEventType::ChildWorkflowScheduled,
        HistoryEventType::ChildRunStarted,
        HistoryEventType::ChildRunCompleted,
        HistoryEventType::ChildRunFailed,
        HistoryEventType::ChildRunCancelled,
        HistoryEventType::ChildRunTerminated,
    ];

    /**
     * A committed non-final batch marks its final child in a contiguous prefix.
     * @param list<array{call: mixed, offset: int}> $descriptors
     */
    public static function schedulingContinues(
        WorkflowRun $run,
        AllCall $group,
        int $baseSequence,
        array $descriptors,
    ): bool {
        if (! self::supportsBatchedChildScheduling($group, $descriptors)) {
            return false;
        }

        $firstMissing = null;
        foreach ($descriptors as $descriptor) {
            $sequence = $baseSequence + $descriptor['offset'];
            if (self::metadataPathForSequence($run, $sequence) === []) {
                $firstMissing ??= $sequence;
            } elseif ($firstMissing !== null) {
                return false;
            }
        }

        if ($firstMissing === null || $firstMissing === $baseSequence) {
            return false;
        }

        $boundary = ChildRunHistory::scheduledEventForSequence($run, $firstMissing - 1);

        return ($boundary?->payload[self::SCHEDULING_CONTINUATION] ?? null) === true;
    }

    /**
     * @param list<array{call: mixed}> $descriptors
     */
    public static function supportsBatchedChildScheduling(AllCall $call, array $descriptors): bool
    {
        if ($call::class !== AllCall::class || $call->mode !== 'all'
            || $call->failurePolicy === AllCall::CANCEL_REMAINING) {
            return false;
        }

        foreach ($descriptors as $descriptor) {
            $child = $descriptor['call'];
            if (! $child instanceof ChildWorkflowCall || $child->reservation !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }
     */
    public static function groupEntry(
        int $baseSequence,
        int $size,
        int $index,
        string $kind = 'child',
        string $mode = 'all',
        int|string|null $selectionMemberKey = null,
        ?int $selectionMemberIndex = null,
        ?int $selectionMemberBaseSequence = null,
        ?int $selectionMemberSize = null,
        ?string $selectionMemberKind = null,
        ?string $failurePolicy = null,
    ): array {
        return array_filter([
            'parallel_group_id' => self::groupId($kind, $baseSequence, $size, $mode),
            'parallel_group_kind' => $kind,
            'parallel_group_mode' => $mode === 'select' ? $mode : null,
            'parallel_group_policy' => $failurePolicy,
            'parallel_group_base_sequence' => $baseSequence,
            'parallel_group_size' => $size,
            'parallel_group_index' => $index,
            'selection_member_key' => $selectionMemberKey,
            'selection_member_index' => $selectionMemberIndex,
            'selection_member_base_sequence' => $selectionMemberBaseSequence,
            'selection_member_size' => $selectionMemberSize,
            'selection_member_kind' => $selectionMemberKind,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int,
     *     parallel_group_path: list<array{
     *         parallel_group_id: string,
     *         parallel_group_kind: string,
     *         parallel_group_base_sequence: int,
     *         parallel_group_size: int,
     *         parallel_group_index: int
     *     }>
     * }
     */
    public static function itemMetadata(int $baseSequence, int $size, int $index, string $kind = 'child'): array
    {
        return self::payloadForPath([self::groupEntry($baseSequence, $size, $index, $kind)]);
    }

    /**
     * @return array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }|null
     */
    public static function metadataForSequence(WorkflowRun $run, int $sequence): ?array
    {
        $path = self::metadataPathForSequence($run, $sequence);

        if ($path === []) {
            return null;
        }

        return $path[array_key_last($path)];
    }

    /**
     * @return list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }>
     */
    public static function metadataPathForSequence(WorkflowRun $run, int $sequence): array
    {
        // Each fan-out member looks up its own path. Index the loaded history
        // as far as each lookup needs instead of scanning it per member (#1231).
        /** @var WorkflowHistoryEvent|null $event */
        $event = HistoryEventIndex::find(
            $run->historyEvents,
            'parallel-metadata-event-by-sequence',
            $sequence,
            static function (mixed $event): array {
                if (! $event instanceof WorkflowHistoryEvent || ! in_array(
                    $event->event_type,
                    self::PARALLEL_MEMBER_EVENT_TYPES,
                    true,
                )) {
                    return [];
                }

                $eventSequence = $event->payload['sequence'] ?? null;

                return is_int($eventSequence) && (
                    is_string($event->payload['parallel_group_id'] ?? null)
                    || is_array($event->payload['parallel_group_path'] ?? null)
                ) ? [
                    $eventSequence => $event,
                ] : [];
            },
        );

        if (! $event instanceof WorkflowHistoryEvent || ! is_array($event->payload)) {
            return [];
        }

        return self::metadataPathFromPayload($event->payload);
    }

    /**
     * @return list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }>
     */
    public static function metadataPathForActivity(WorkflowRun $run, ActivityExecution $execution): array
    {
        if (! $run->relationLoaded('historyEvents') && $execution->workflow_run_id === $run->id) {
            $events = WorkflowHistoryEvent::indexedForActivity($run, $execution->id);
            $first = $events?->first();
            if ($first instanceof WorkflowHistoryEvent && $first->event_type === HistoryEventType::ActivityScheduled
                && ($first->payload['activity_execution_id'] ?? null) === $execution->id
                && ($first->payload['sequence'] ?? null) === (int) $execution->sequence) {
                $path = self::metadataPathFromPayload($first->payload);
                if ($path !== []) {
                    return $path;
                }
            }
        }

        return self::metadataPathForSequence($run, (int) $execution->sequence);
    }

    /**
     * @param list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }> $path
     * @return array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int,
     *     parallel_group_path: list<array{
     *         parallel_group_id: string,
     *         parallel_group_kind: string,
     *         parallel_group_base_sequence: int,
     *         parallel_group_size: int,
     *         parallel_group_index: int
     *     }>
     * }
     */
    public static function payloadForPath(array $path): array
    {
        $path = self::normalizedPath($path);
        $innermost = $path === []
            ? null
            : $path[array_key_last($path)];

        if ($innermost === null) {
            return [];
        }

        return [
            ...$innermost,
            'parallel_group_path' => $path,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }|null
     */
    public static function metadataFromPayload(array $payload): ?array
    {
        $path = self::metadataPathFromPayload($payload);

        if ($path === []) {
            return null;
        }

        return $path[array_key_last($path)];
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }>
     */
    public static function metadataPathFromPayload(array $payload): array
    {
        $path = [];

        foreach (self::arrayValue($payload['parallel_group_path'] ?? null) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $metadata = self::singleMetadataFromPayload($entry);

            if ($metadata !== null) {
                $path[] = $metadata;
            }
        }

        if ($path !== []) {
            $recordedPolicy = $path[array_key_last($path)]['parallel_group_policy'] ?? null;
            $flattenedPolicy = array_key_exists('parallel_group_policy', $payload)
                ? ($payload['parallel_group_policy'] ?? false)
                : null;
            if (array_key_exists('parallel_group_id', $payload) && $flattenedPolicy !== $recordedPolicy) {
                throw new \InvalidArgumentException('Parallel group failure policy must match its innermost frame.');
            }

            return $path;
        }
        if (array_key_exists('parallel_group_policy', $payload)) {
            throw new \InvalidArgumentException('Parallel group failure policy requires a recorded group path.');
        }

        $metadata = self::singleMetadataFromPayload($payload);

        return $metadata === null ? [] : [$metadata];
    }

    /**
     * @param array{
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int
     * } $metadata
     * @return list<int>
     */
    public static function sequences(array $metadata): array
    {
        return range(
            $metadata['parallel_group_base_sequence'],
            $metadata['parallel_group_base_sequence'] + $metadata['parallel_group_size'] - 1,
        );
    }

    public static function shouldWakeParentOnChildClosure(
        WorkflowRun $parentRun,
        array $metadata,
        RunStatus $closedChildStatus,
        bool $lockHistoryForUpdate = false,
    ): bool {
        return self::shouldWakeParentOnClosure(
            $parentRun,
            self::normalizedPath($metadata),
            'child',
            $closedChildStatus,
            $lockHistoryForUpdate,
        );
    }

    public static function shouldWakeParentOnActivityClosure(
        WorkflowRun $parentRun,
        array $metadata,
        ActivityStatus $closedActivityStatus,
        bool $lockHistoryForUpdate = false,
    ): bool {
        return self::shouldWakeParentOnClosure(
            $parentRun,
            self::normalizedPath($metadata),
            'activity',
            $closedActivityStatus,
            $lockHistoryForUpdate,
        );
    }

    public static function shouldWakeParentOnTimerClosure(
        WorkflowRun $parentRun,
        array $metadata,
        TimerStatus $closedTimerStatus,
        string $operationKind = 'timer',
    ): bool {
        return self::shouldWakeParentOnClosure(
            $parentRun,
            self::normalizedPath($metadata),
            'timer',
            $closedTimerStatus,
            false,
            $operationKind,
        );
    }

    public static function selectionResolution(WorkflowRun $run, string $groupId): ?WorkflowHistoryEvent
    {
        self::refreshPersistedHistory($run);

        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SelectionResolved
                && ($event->payload['selection_group_id'] ?? null) === $groupId
        );

        return $event;
    }

    public static function cancellationForHandle(
        WorkflowRun $run,
        DurableOperationHandle $handle,
    ): ?WorkflowHistoryEvent {
        if ($run->exists) {
            /** @var WorkflowHistoryEvent|null $event */
            $event = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::SelectionOperationCancelled->value)
                ->get()
                ->first(static fn (WorkflowHistoryEvent $candidate): bool =>
                    ($candidate->payload['selection_group_id'] ?? null) === $handle->selectionGroupId
                    && ($candidate->payload['member_base_sequence'] ?? null) === $handle->baseSequence);
        } else {
            /** @var WorkflowHistoryEvent|null $event */
            $event = $run->historyEvents->first(static fn (WorkflowHistoryEvent $candidate): bool =>
                $candidate->event_type === HistoryEventType::SelectionOperationCancelled
                && ($candidate->payload['selection_group_id'] ?? null) === $handle->selectionGroupId
                && ($candidate->payload['member_base_sequence'] ?? null) === $handle->baseSequence);
        }

        if (! $event instanceof WorkflowHistoryEvent) {
            return null;
        }

        $expected = [
            'selection_group_id' => $handle->selectionGroupId,
            'member_key' => $handle->key,
            'member_index' => $handle->index,
            'member_base_sequence' => $handle->baseSequence,
            'member_size' => $handle->size,
            'operation_kind' => $handle->kind,
            'operation_identity' => $handle->identity,
        ];

        foreach ($expected as $field => $value) {
            if (($event->payload[$field] ?? null) === $value) {
                continue;
            }

            throw new HistoryEventShapeMismatchException(
                $handle->baseSequence,
                'SelectionOperationCancelled matching the authored selection member',
                [HistoryEventType::SelectionOperationCancelled->value],
                sprintf('Cancellation field [%s] does not match the durable member identity.', $field),
            );
        }

        return $event;
    }

    /**
     * @return array<int, string>
     */
    public static function durableOperationIdentities(WorkflowRun $run): array
    {
        $identities = [];
        $priorities = [];

        foreach ($run->historyEvents as $event) {
            $sequence = $event->payload['sequence'] ?? null;
            if (! is_int($sequence)) {
                continue;
            }

            $descriptor = match ($event->event_type) {
                HistoryEventType::ActivityScheduled => ['activity_execution_id', 10],
                HistoryEventType::ChildWorkflowScheduled => ['child_workflow_run_id', 10],
                HistoryEventType::TimerScheduled => ['timer_id', 1],
                HistoryEventType::SignalWaitOpened => ['signal_wait_id', 20],
                HistoryEventType::ConditionWaitOpened => ['condition_wait_id', 20],
                default => null,
            };
            if ($descriptor === null) {
                continue;
            }

            [$field, $priority] = $descriptor;
            $identity = self::stringValue($event->payload[$field] ?? null);
            if ($identity !== null && $priority > ($priorities[$sequence] ?? -1)) {
                $identities[$sequence] = $identity;
                $priorities[$sequence] = $priority;
            }
        }

        return $identities;
    }

    /**
     * @return array<string, mixed>
     */
    public static function validatedSelectionResolution(
        WorkflowRun $run,
        SelectCall $call,
        int $baseSequence,
        WorkflowHistoryEvent $marker,
    ): array {
        $payload = is_array($marker->payload) ? $marker->payload : [];
        $groupSize = $call->leafCount();
        $expectedGroupId = sprintf('select-calls:%d:%d', $baseSequence, $groupSize);

        foreach ([
            'selection_group_id' => $expectedGroupId,
            'selection_group_base_sequence' => $baseSequence,
            'selection_group_size' => $groupSize,
        ] as $field => $expected) {
            if (($payload[$field] ?? null) !== $expected) {
                self::throwSelectionMismatch($baseSequence, sprintf(
                    'Winner field [%s] does not match the authored selection group.',
                    $field,
                ));
            }
        }

        $memberIndex = self::intValue($payload['member_index'] ?? null);
        if ($memberIndex === null || ! array_key_exists($memberIndex, $call->calls)) {
            self::throwSelectionMismatch($baseSequence, 'Winner member_index does not name an authored member.');
        }

        $cursor = 0;
        foreach ($call->calls as $index => $memberCall) {
            $memberSize = $memberCall instanceof AllCall ? $memberCall->leafCount() : 1;
            if ($index !== $memberIndex) {
                $cursor += $memberSize;

                continue;
            }

            $memberBase = $baseSequence + $cursor;
            $memberKind = match (true) {
                $memberCall instanceof AllCall => 'group',
                $memberCall instanceof ActivityCall => 'activity',
                $memberCall instanceof ChildWorkflowCall => 'child',
                $memberCall instanceof TimerCall => 'timer',
                $memberCall instanceof SignalCall => 'signal',
                default => 'condition',
            };
            $identity = self::operationIdentityForMember($run, $memberKind, $memberBase, $memberSize, null);
            foreach ([
                'member_key' => $call->keys[$index],
                'member_base_sequence' => $memberBase,
                'member_size' => $memberSize,
                'operation_kind' => $memberKind,
                'operation_identity' => $identity,
            ] as $field => $expected) {
                if (($payload[$field] ?? null) !== $expected) {
                    self::throwSelectionMismatch($memberBase, sprintf(
                        'Winner field [%s] does not match the authored durable member.',
                        $field,
                    ));
                }
            }

            $outcome = self::stringValue($payload['outcome'] ?? null);
            if (! in_array($outcome, ['completed', 'failed'], true)) {
                self::throwSelectionMismatch($memberBase, 'Winner outcome must be completed or failed.');
            }

            $resolutionId = self::stringValue($payload['resolution_event_id'] ?? null);
            $resolutionType = self::stringValue($payload['resolution_event_type'] ?? null);
            /** @var WorkflowHistoryEvent|null $resolution */
            $resolution = $run->historyEvents->first(static fn (WorkflowHistoryEvent $event): bool =>
                $event->id === $resolutionId);
            if (! $resolution instanceof WorkflowHistoryEvent
                || $resolution->event_type->value !== $resolutionType
                || ! is_int($resolution->payload['sequence'] ?? null)) {
                self::throwSelectionMismatch(
                    $memberBase,
                    'Winner resolution_event_id/type does not identify a terminal event for the authored member.',
                );
            }

            $expectedResolution = self::resolutionEventForMember($run, $memberBase, $memberSize, $outcome);
            if (! $expectedResolution instanceof WorkflowHistoryEvent || (
                $expectedResolution->id !== $resolution->id
                && ! ($memberKind === 'condition' && self::conditionOutcomeFollowsItsFiredTimeout(
                    $run,
                    $memberBase,
                    $expectedResolution,
                    $resolution,
                ))
            )) {
                self::throwSelectionMismatch(
                    $memberBase,
                    'Winner outcome is not bound to the event that made the authored member terminal.',
                );
            }

            if ($outcome === 'completed' && $memberCall instanceof AllCall && ! self::groupCompleted(
                $run,
                [
                    'parallel_group_base_sequence' => $memberBase,
                    'parallel_group_size' => $memberSize,
                ],
                false,
            )) {
                self::throwSelectionMismatch(
                    $memberBase,
                    'Completed nested selection winner does not have a fully completed durable barrier.',
                );
            }

            return [
                ...$payload,
                '_resolution_sequence' => $resolution->payload['sequence'],
            ];
        }

        self::throwSelectionMismatch($baseSequence, 'Winner member is outside the authored selection group.');
    }

    /**
     * Commit a selectable signal or condition resolution observed while the
     * parent workflow task holds the run lock.
     *
     * @param list<array<string, mixed>> $metadataPath
     */
    public static function claimSelectionWinner(
        WorkflowRun $run,
        array $metadataPath,
        string $operationKind,
        WorkflowHistoryEvent $resolutionEvent,
        string $outcome = 'completed',
    ): bool {
        $eligible = true;
        $nestedMember = false;

        foreach (array_reverse(self::normalizedPath($metadataPath)) as $metadata) {
            if (self::groupMode($metadata) === 'select') {
                if (! $eligible) {
                    return false;
                }

                $memberBase = self::intValue($metadata['selection_member_base_sequence'] ?? null)
                    ?? ($metadata['parallel_group_base_sequence'] + $metadata['parallel_group_index']);
                $memberSize = self::intValue($metadata['selection_member_size'] ?? null) ?? 1;
                $memberKind = self::validatedSelectionMemberKind(
                    $metadata,
                    $memberBase,
                    $nestedMember ? 'group' : $operationKind,
                );
                $canonicalResolution = $memberKind === 'group'
                    ? self::resolutionEventForMember($run, $memberBase, $memberSize, $outcome)
                    : $resolutionEvent;

                return self::persistSelectionWinner(
                    $run,
                    $metadata,
                    $memberKind,
                    $canonicalResolution,
                    $outcome,
                    false,
                );
            }

            if ($outcome === 'completed'
                && ! self::groupCompleted($run, $metadata, false)) {
                $eligible = false;
            }
            $nestedMember = true;
        }

        return false;
    }

    public static function selectionMemberIsTerminal(
        WorkflowRun $run,
        int $baseSequence,
        int $size,
        string $kind,
    ): bool {
        self::refreshPersistedHistory($run);

        if (self::resolutionEventForMember($run, $baseSequence, $size, 'failed') instanceof WorkflowHistoryEvent) {
            return true;
        }

        if ($kind !== 'group') {
            return self::resolutionEventForMember(
                $run,
                $baseSequence,
                $size,
                'completed',
            ) instanceof WorkflowHistoryEvent;
        }

        return self::groupCompleted($run, [
            'parallel_group_base_sequence' => $baseSequence,
            'parallel_group_size' => $size,
        ], false);
    }

    public static function memberFailureResolution(
        WorkflowRun $run,
        int $baseSequence,
        int $size,
    ): ?WorkflowHistoryEvent {
        if (! $run->relationLoaded('historyEvents')) {
            $run->load('historyEvents');
        }

        return self::resolutionEventForMember($run, $baseSequence, $size, 'failed');
    }

    public static function settlementEvent(WorkflowRun $run, int $baseSequence, int $size): ?WorkflowHistoryEvent
    {
        return self::resolutionEventForMember($run, $baseSequence, $size, 'settled');
    }

    /**
     * @internal
     * @return Collection<int, WorkflowHistoryEvent>
     */
    public static function lockedParentHistory(WorkflowRun $parentRun): Collection
    {
        $events = $parentRun->historyEvents();
        $model = $events->getRelated();
        $connection = $model->getConnection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // A table scan can lock an uncommitted sibling event while that
            // sibling waits for our parent-run lock. Use the migration's
            // per-run index, including Laravel's configured table/index prefix.
            $connection->getSchemaBuilder();
            $index = (new Blueprint($connection, $model->getTable()))
                ->unique(['workflow_run_id', 'sequence'])->index;
            $events->forceIndex($index);
        }
        return $events->lockForUpdate()
            ->get();
    }

    private static function refreshPersistedHistory(WorkflowRun $run): void
    {
        if (! $run->exists) {
            return;
        }

        $run->unsetRelation('historyEvents');
        $run->load('historyEvents');
    }

    /**
     * @param list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }> $metadataPath
     */
    private static function shouldWakeParentOnClosure(
        WorkflowRun $parentRun,
        array $metadataPath,
        string $closedKind,
        ActivityStatus|RunStatus|TimerStatus $closedStatus,
        bool $lockHistoryForUpdate = false,
        ?string $closedOperationKind = null,
    ): bool {
        if (($metadataPath[0]['parallel_group_policy'] ?? null) === AllCall::SETTLE) {
            return self::groupCompleted($parentRun, $metadataPath[0], $lockHistoryForUpdate, acceptFailures: true);
        }
        if (($metadataPath[0]['parallel_group_policy'] ?? null) === AllCall::CANCEL_REMAINING) {
            if ($lockHistoryForUpdate) {
                $parentRun->setRelation('historyEvents', self::lockedParentHistory($parentRun));
            } else {
                self::refreshPersistedHistory($parentRun);
            }
            $failure = ParallelGroupCancellation::firstFailure($parentRun, $metadataPath[0]['parallel_group_id']);
            if ($failure instanceof WorkflowHistoryEvent) {
                return ($failure->payload['parallel_group_path'][0]['parallel_group_index'] ?? null)
                    === $metadataPath[0]['parallel_group_index'];
            }
        }

        $successful = ! (
            ($closedKind === 'activity' && $closedStatus !== ActivityStatus::Completed)
            || ($closedKind === 'child' && $closedStatus !== RunStatus::Completed)
            || ($closedKind === 'timer' && $closedStatus !== TimerStatus::Fired)
        );

        if ($successful && $lockHistoryForUpdate && $closedKind === 'activity' && count($metadataPath) === 1
            && self::groupMode($metadataPath[0]) === 'all'
            && str_starts_with($metadataPath[0]['parallel_group_id'], 'parallel-activities:')
            && WorkflowHistoryEvent::activityIndexCovers($parentRun)
            && self::hasOpenActivityMember($parentRun, $metadataPath[0])) {
            return false;
        }

        if ($successful && $lockHistoryForUpdate && $closedKind === 'child' && count($metadataPath) === 1
            && self::groupMode($metadataPath[0]) === 'all'
            && str_starts_with($metadataPath[0]['parallel_group_id'], 'parallel-children:')
            && WorkflowHistoryEvent::stepIndexCovers($parentRun)
            && self::hasOpenChildMember($parentRun, $metadataPath[0])) {
            return false;
        }

        $eligible = true;
        $nestedMember = false;

        foreach (array_reverse($metadataPath) as $metadata) {
            if (self::groupMode($metadata) === 'select') {
                if (! $eligible) {
                    return false;
                }

                return self::selectionWinnerIs(
                    $parentRun,
                    $metadata,
                    $closedKind,
                    $closedStatus,
                    $nestedMember ? 'group' : ($closedOperationKind ?? $closedKind),
                    $lockHistoryForUpdate,
                );
            }

            if ($successful && ! self::groupCompleted($parentRun, $metadata, $lockHistoryForUpdate)) {
                $eligible = false;
            }
            $nestedMember = true;
        }

        return $eligible || ! $successful;
    }

    /**
     * @param array{parallel_group_id: string, parallel_group_base_sequence: int, parallel_group_size: int} $group
     */
    private static function hasOpenActivityMember(WorkflowRun $run, array $group): bool
    {
        $start = $group['parallel_group_base_sequence'];
        $end = $start + $group['parallel_group_size'] - 1;
        // Mutable rows locate a candidate only. The current typed history must
        // prove it remains open after taking the parent lock.
        foreach ([ActivityStatus::Pending, ActivityStatus::Running] as $status) {
            $candidate = $run->activityExecutions()
                ->whereBetween('sequence', [$start, $end])
                ->where('status', $status->value)
                ->first(['id', 'sequence']);
            if ($candidate === null) {
                continue;
            }
            $state = RunActivityView::indexedState($run, (string) $candidate->id, lockForUpdate: true);
            if (($state['sequence'] ?? null) === $candidate->sequence
                && ($state['parallel_group_id'] ?? null) === $group['parallel_group_id']
                && in_array(
                    $state['status'] ?? null,
                    [ActivityStatus::Pending->value, ActivityStatus::Running->value],
                    true
                )) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{parallel_group_id: string, parallel_group_base_sequence: int,
     *     parallel_group_size: int, parallel_group_index: int} $group
     */
    private static function hasOpenChildMember(WorkflowRun $run, array $group): bool
    {
        $first = $group['parallel_group_base_sequence'];
        $wait = RunWaitProjector::openSiblingChildWait(
            $run,
            $group['parallel_group_id'],
            $first,
            $first + $group['parallel_group_size'] - 1,
            $first + $group['parallel_group_index'],
        );
        if ($wait === null || $wait->sequence === null || ! is_string($wait->resume_source_id)) {
            return false;
        }

        // The wait locates one candidate. The current history and child run
        // decide whether it still keeps the group open.
        $events = WorkflowHistoryEvent::lockedForStep($run, $wait->sequence);
        $childEventTypes = [
            HistoryEventType::ChildWorkflowScheduled,
            HistoryEventType::ChildRunStarted,
            ...ChildRunHistory::resolutionEventTypes(),
        ];
        if ($events === null || $events->contains(static fn (WorkflowHistoryEvent $event): bool =>
            in_array($event->event_type, self::PARALLEL_MEMBER_EVENT_TYPES, true)
            && ! in_array($event->event_type, $childEventTypes, true))) {
            return false;
        }

        $member = clone $run;
        $member->setRelation('historyEvents', $events);
        $scheduled = ChildRunHistory::scheduledEventForSequence($member, $wait->sequence);
        $started = ChildRunHistory::startedEventForSequence($member, $wait->sequence);
        $path = self::metadataPathFromPayload($scheduled?->payload ?? []);
        if (count($path) !== 1 || $path[0]['parallel_group_id'] !== $group['parallel_group_id']
            || ! $started instanceof WorkflowHistoryEvent
            || ($started->payload['child_workflow_run_id'] ?? null) !== $wait->resume_source_id
            || ChildRunHistory::resolutionEventForSequence($member, $wait->sequence) !== null) {
            return false;
        }

        $child = ImportedLineageReferences::resolve($run, $wait->resume_source_id);
        $status = ChildRunHistory::resolvedStatus(null, $child);

        return $child !== null && $child->workflow_instance_id === ($started->payload['child_workflow_instance_id'] ?? null)
            && $status instanceof RunStatus && ! $status->isTerminal();
    }

    /**
     * Atomically persist the first eligible member of a selection group.
     * Callers already hold the parent-run lock; the history recorder takes
     * the same lock so every completion path observes one committed winner.
     *
     * @param array<string, mixed> $metadata
     */
    private static function selectionWinnerIs(
        WorkflowRun $parentRun,
        array $metadata,
        string $closedKind,
        ActivityStatus|RunStatus|TimerStatus $closedStatus,
        string $expectedMemberKind,
        bool $lockHistoryForUpdate,
    ): bool {
        $memberBase = self::intValue($metadata['selection_member_base_sequence'] ?? null)
            ?? ($metadata['parallel_group_base_sequence'] + $metadata['parallel_group_index']);
        $memberSize = self::intValue($metadata['selection_member_size'] ?? null) ?? 1;
        $outcome = self::successfulStatus($closedKind, $closedStatus) ? 'completed' : 'failed';
        $memberKind = self::validatedSelectionMemberKind($metadata, $memberBase, $expectedMemberKind);
        $resolutionEvent = self::resolutionEventForMember($parentRun, $memberBase, $memberSize, $outcome);

        $winner = self::persistSelectionWinner(
            $parentRun,
            $metadata,
            $memberKind,
            $resolutionEvent,
            $outcome,
            $lockHistoryForUpdate,
        );

        if ($winner) {
            return true;
        }

        return $parentRun->status === RunStatus::Waiting
            && ! WorkflowTask::query()
                ->where('workflow_run_id', $parentRun->id)
                ->where('task_type', TaskType::Workflow->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->exists();
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function persistSelectionWinner(
        WorkflowRun $parentRun,
        array $metadata,
        string $operationKind,
        ?WorkflowHistoryEvent $resolutionEvent,
        string $outcome,
        bool $lockHistoryForUpdate,
    ): bool {
        $parentRun->unsetRelation('historyEvents');
        $events = $parentRun->historyEvents();

        if ($lockHistoryForUpdate) {
            $parentRun->setRelation('historyEvents', self::lockedParentHistory($parentRun));
        } else {
            $parentRun->setRelation('historyEvents', $events->get());
        }
        $groupId = $metadata['parallel_group_id'];
        $memberBase = self::intValue($metadata['selection_member_base_sequence'] ?? null)
            ?? ($metadata['parallel_group_base_sequence'] + $metadata['parallel_group_index']);
        $memberSize = self::intValue($metadata['selection_member_size'] ?? null) ?? 1;
        $resolutionEvent ??= self::resolutionEventForMember($parentRun, $memberBase, $memberSize, $outcome);
        $existing = $parentRun->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::SelectionResolved
                && ($event->payload['selection_group_id'] ?? null) === $groupId
        );

        if ($existing instanceof WorkflowHistoryEvent) {
            return false;
        }

        $identity = self::operationIdentityForMember(
            $parentRun,
            $operationKind,
            $memberBase,
            $memberSize,
            $resolutionEvent,
        );
        $event = WorkflowHistoryEvent::record($parentRun, HistoryEventType::SelectionResolved, array_filter([
            'selection_group_id' => $groupId,
            'selection_group_base_sequence' => $metadata['parallel_group_base_sequence'],
            'selection_group_size' => $metadata['parallel_group_size'],
            'member_key' => $metadata['selection_member_key'] ?? $metadata['parallel_group_index'],
            'member_index' => $metadata['selection_member_index'] ?? $metadata['parallel_group_index'],
            'member_base_sequence' => $memberBase,
            'member_size' => $memberSize,
            'operation_kind' => $operationKind,
            'operation_identity' => $identity,
            'outcome' => $outcome,
            'resolution_event_id' => $resolutionEvent?->id,
            'resolution_event_type' => $resolutionEvent?->event_type->value,
        ], static fn (mixed $value): bool => $value !== null));

        $parentRun->historyEvents->push($event);

        return true;
    }

    /**
     * @param array{
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int
     * } $metadata
     */
    private static function groupCompleted(
        WorkflowRun $parentRun,
        array $metadata,
        bool $lockHistoryForUpdate,
        bool $acceptFailures = false,
    ): bool {
        if ($metadata['parallel_group_size'] < 1) {
            return true;
        }

        $parentRun->unsetRelation('historyEvents');
        $parentRun->unsetRelation('activityExecutions');
        $parentRun->unsetRelation('childLinks');
        $parentRun->unsetRelation('timers');

        if ($lockHistoryForUpdate) {
            // Observe the resolution event committed by the previous holder of
            // the parent lock even when this transaction has an older snapshot.
            $parentRun->setRelation('historyEvents', self::lockedParentHistory($parentRun));
        }

        $activitiesBySequence = collect(RunActivityView::activitiesForRun($parentRun, decodePayloads: false))
            ->filter(static fn (array $activity): bool => is_int($activity['sequence'] ?? null))
            ->keyBy(static fn (array $activity): string => (string) $activity['sequence']);
        $timersBySequence = collect(RunTimerView::timersForRun($parentRun))
            ->filter(static fn (array $timer): bool => is_int($timer['sequence'] ?? null))
            ->keyBy(static fn (array $timer): string => (string) $timer['sequence']);
        $acceptedActivityStatuses = $acceptFailures ? [
            ActivityStatus::Completed->value,
            ActivityStatus::Cancelled->value,
            ActivityStatus::Failed->value,
        ] : [ActivityStatus::Completed->value];

        foreach (self::sequences($metadata) as $sequence) {
            $activity = $activitiesBySequence->get((string) $sequence);

            if (is_array($activity)) {
                if (! in_array($activity['status'] ?? null, $acceptedActivityStatuses, true)) {
                    return false;
                }

                continue;
            }

            $waitKind = self::waitKindForSequence($parentRun, $sequence);

            if ($waitKind !== null) {
                if (! self::waitCompletedSuccessfully($parentRun, $sequence, $waitKind)) {
                    return false;
                }

                continue;
            }

            $timer = $timersBySequence->get((string) $sequence);

            if (is_array($timer)) {
                if (($timer['status'] ?? null) !== TimerStatus::Fired->value) {
                    return false;
                }

                continue;
            }

            // A recorded resolution is the member's authoritative status; only an
            // unresolved member needs its child run.
            $resolutionEvent = ChildRunHistory::resolutionEventForSequence($parentRun, $sequence);
            $childStatus = ChildRunHistory::resolvedStatus(
                $resolutionEvent,
                $resolutionEvent === null ? ChildRunHistory::childRunForSequence($parentRun, $sequence) : null,
            );

            if (! $childStatus instanceof RunStatus || ! $childStatus->isTerminal()) {
                return false;
            }

            if ($childStatus !== RunStatus::Completed && ! $acceptFailures) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }|null
     */
    private static function singleMetadataFromPayload(array $payload): ?array
    {
        $groupId = is_string($payload['parallel_group_id'] ?? null)
            ? $payload['parallel_group_id']
            : null;
        $kind = is_string($payload['parallel_group_kind'] ?? null)
            ? $payload['parallel_group_kind']
            : self::kindFromGroupId($groupId);
        $mode = self::stringValue($payload['parallel_group_mode'] ?? null)
            ?? self::modeFromGroupId($groupId)
            ?? 'all';
        $baseSequence = is_int($payload['parallel_group_base_sequence'] ?? null)
            ? $payload['parallel_group_base_sequence']
            : null;
        $size = is_int($payload['parallel_group_size'] ?? null)
            ? $payload['parallel_group_size']
            : null;
        $index = is_int($payload['parallel_group_index'] ?? null)
            ? $payload['parallel_group_index']
            : null;
        $selectionMemberKey = $payload['selection_member_key'] ?? null;

        if ($groupId === null || $kind === null || $baseSequence === null || $size === null || $index === null || $size < 1) {
            return null;
        }

        if ($mode === 'select' && ! self::validSelectionKey($selectionMemberKey)) {
            return null;
        }
        if (array_key_exists('parallel_group_policy', $payload)
            && ($mode !== 'all' || ! AllCall::supportsFailurePolicy($payload['parallel_group_policy']))) {
            throw new \InvalidArgumentException('Unsupported parallel group failure policy in history.');
        }

        return array_filter([
            'parallel_group_id' => $groupId,
            'parallel_group_kind' => $kind,
            'parallel_group_mode' => $mode === 'select' ? $mode : null,
            'parallel_group_policy' => $payload['parallel_group_policy'] ?? null,
            'parallel_group_base_sequence' => $baseSequence,
            'parallel_group_size' => $size,
            'parallel_group_index' => $index,
            'selection_member_key' => $mode === 'select' ? $selectionMemberKey : null,
            'selection_member_index' => self::intValue($payload['selection_member_index'] ?? null),
            'selection_member_base_sequence' => self::intValue($payload['selection_member_base_sequence'] ?? null),
            'selection_member_size' => self::intValue($payload['selection_member_size'] ?? null),
            'selection_member_kind' => self::stringValue($payload['selection_member_kind'] ?? null),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return list<mixed>
     */
    private static function arrayValue(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param array{
     *     parallel_group_id?: string,
     *     parallel_group_kind?: string,
     *     parallel_group_base_sequence?: int,
     *     parallel_group_size?: int,
     *     parallel_group_index?: int
     * }|list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }> $metadata
     * @return list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }>
     */
    private static function normalizedPath(array $metadata): array
    {
        if ($metadata === []) {
            return [];
        }

        $first = $metadata[array_key_first($metadata)] ?? null;

        if (! is_array($first)) {
            $single = self::singleMetadataFromPayload($metadata);

            return $single === null ? [] : [$single];
        }

        $path = [];

        foreach ($metadata as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $single = self::singleMetadataFromPayload($entry);

            if ($single !== null) {
                $path[] = $single;
            }
        }

        return $path;
    }

    private static function groupId(string $kind, int $baseSequence, int $size, string $mode = 'all'): string
    {
        if ($mode === 'select') {
            return sprintf('select-calls:%d:%d', $baseSequence, $size);
        }

        $prefix = match ($kind) {
            'activity' => 'parallel-activities',
            'mixed' => 'parallel-calls',
            'timer' => 'parallel-timers',
            default => 'parallel-children',
        };

        return sprintf('%s:%d:%d', $prefix, $baseSequence, $size);
    }

    private static function kindFromGroupId(?string $groupId): ?string
    {
        return match (true) {
            $groupId === null => null,
            str_starts_with($groupId, 'parallel-activities:') => 'activity',
            str_starts_with($groupId, 'parallel-calls:') => 'mixed',
            str_starts_with($groupId, 'parallel-timers:') => 'timer',
            str_starts_with($groupId, 'parallel-children:') => 'child',
            str_starts_with($groupId, 'select-calls:') => 'mixed',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function groupMode(array $metadata): string
    {
        return self::stringValue($metadata['parallel_group_mode'] ?? null)
            ?? self::modeFromGroupId(self::stringValue($metadata['parallel_group_id'] ?? null))
            ?? 'all';
    }

    private static function modeFromGroupId(?string $groupId): ?string
    {
        return $groupId !== null && str_starts_with($groupId, 'select-calls:') ? 'select' : null;
    }

    private static function successfulStatus(string $kind, ActivityStatus|RunStatus|TimerStatus $status): bool
    {
        return ($kind === 'activity' && $status === ActivityStatus::Completed)
            || ($kind === 'child' && $status === RunStatus::Completed)
            || ($kind === 'timer' && $status === TimerStatus::Fired);
    }

    private static function resolutionEventForMember(
        WorkflowRun $run,
        int $baseSequence,
        int $size,
        string $outcome,
    ): ?WorkflowHistoryEvent {
        $failed = [
            HistoryEventType::ActivityFailed,
            HistoryEventType::ActivityCancelled,
            HistoryEventType::ActivityTimedOut,
            HistoryEventType::ChildRunFailed,
            HistoryEventType::ChildRunCancelled,
            HistoryEventType::ChildRunTerminated,
        ];
        $completed = [
            HistoryEventType::ActivityCompleted,
            HistoryEventType::ChildRunCompleted,
            HistoryEventType::TimerFired,
            HistoryEventType::SignalApplied,
            HistoryEventType::ConditionWaitSatisfied,
            HistoryEventType::ConditionWaitTimedOut,
        ];
        $types = match ($outcome) {
            'failed' => $failed,
            'settled' => [...$failed, ...$completed],
            default => $completed,
        };

        $memberSequences = [];
        $conditionResolutions = [];
        for ($sequence = $baseSequence; $sequence < $baseSequence + $size; ++$sequence) {
            $opening = self::conditionOpeningForAuthoredSequence($run, $sequence);
            $physicalSequence = $opening?->payload['sequence'] ?? $sequence;
            $memberSequences[$physicalSequence] = $opening;
            if ($opening instanceof WorkflowHistoryEvent) {
                $conditionResolutions[$physicalSequence] = $run->historyEvents->sortBy('sequence')->first(
                    static fn (WorkflowHistoryEvent $event): bool =>
                        ($outcome !== 'settled' || $event->event_type !== HistoryEventType::TimerFired)
                        && self::conditionResolutionMatchesOpening($event, $opening)
                );
            }
        }

        $events = $run->historyEvents
            ->filter(static function (WorkflowHistoryEvent $event) use (
                $types,
                $memberSequences,
                $conditionResolutions
            ): bool {
                if (! in_array($event->event_type, $types, true)
                    || ClosingRunOpenWork::settledAtClose($event)) {
                    return false;
                }

                $sequence = $event->payload['sequence'] ?? null;
                if (! is_int($sequence)
                    || ! array_key_exists($sequence, $memberSequences)) {
                    return false;
                }

                $opening = $memberSequences[$sequence];

                return ! $opening instanceof WorkflowHistoryEvent
                    || ($conditionResolutions[$sequence]?->id ?? null) === $event->id;
            })
            ->sortBy(static fn (WorkflowHistoryEvent $event): int => $event->sequence);

        if ($outcome === 'settled' && $events->pluck('payload.sequence')->unique()->count() !== $size) {
            return null;
        }

        return $outcome === 'failed' ? $events->first() : $events->last();
    }

    private static function operationIdentityForMember(
        WorkflowRun $run,
        string $kind,
        int $baseSequence,
        int $size,
        ?WorkflowHistoryEvent $event,
    ): string {
        if ($kind === 'group') {
            return sprintf('group:%d:%d', $baseSequence, $size);
        }

        $field = match ($kind) {
            'activity' => 'activity_execution_id',
            'child' => 'child_workflow_run_id',
            'signal' => 'signal_wait_id',
            'condition' => 'condition_wait_id',
            default => 'timer_id',
        };

        /** @var WorkflowHistoryEvent|null $opening */
        $opening = $run->historyEvents
            ->filter(static fn (WorkflowHistoryEvent $candidate): bool =>
                ($candidate->payload['sequence'] ?? null) === $baseSequence)
            ->sortByDesc(static fn (WorkflowHistoryEvent $candidate): int => match ($candidate->event_type) {
                HistoryEventType::SignalWaitOpened, HistoryEventType::ConditionWaitOpened => 20,
                HistoryEventType::ActivityScheduled, HistoryEventType::ChildWorkflowScheduled => 10,
                HistoryEventType::TimerScheduled => 1,
                default => 0,
            })
            ->first(static fn (WorkflowHistoryEvent $candidate): bool => in_array(
                $candidate->event_type,
                [
                    HistoryEventType::ActivityScheduled,
                    HistoryEventType::ChildWorkflowScheduled,
                    HistoryEventType::TimerScheduled,
                    HistoryEventType::SignalWaitOpened,
                    HistoryEventType::ConditionWaitOpened,
                ],
                true,
            ));

        $identity = self::stringValue($opening?->payload[$field] ?? null)
            ?? self::stringValue($event?->payload[$field] ?? null);
        if ($identity === null) {
            self::throwSelectionMismatch(
                $baseSequence,
                sprintf('The selected %s member has no durable scheduled or open operation identity.', $kind),
            );
        }

        return $identity;
    }

    private static function waitKindForSequence(WorkflowRun $run, int $sequence): ?string
    {
        // Every member of a completed group is checked; index the first wait
        // opening per sequence as far as each lookup needs (#1203, #1231).
        return HistoryEventIndex::find(
            $run->historyEvents,
            'parallel-wait-kind-by-sequence',
            $sequence,
            static function (mixed $event): array {
                $kind = match ($event->event_type) {
                    HistoryEventType::SignalWaitOpened => 'signal',
                    HistoryEventType::ConditionWaitOpened => 'condition',
                    default => null,
                };
                $eventSequence = $kind === null ? null : ($event->payload['sequence'] ?? null);

                return is_int($eventSequence) ? [
                    $eventSequence => $kind,
                ] : [];
            },
        );
    }

    private static function waitCompletedSuccessfully(WorkflowRun $run, int $sequence, string $kind): bool
    {
        $terminalTypes = $kind === 'signal'
            ? [HistoryEventType::SignalApplied, HistoryEventType::TimerFired]
            : [
                HistoryEventType::ConditionWaitSatisfied,
                HistoryEventType::ConditionWaitTimedOut,
                HistoryEventType::TimerFired,
            ];

        $opening = $kind === 'condition' ? self::conditionOpeningForAuthoredSequence($run, $sequence) : null;
        $sequence = $opening?->payload['sequence'] ?? $sequence;

        return $run->historyEvents->contains(static fn (WorkflowHistoryEvent $event): bool =>
            ($event->payload['sequence'] ?? null) === $sequence
            && in_array($event->event_type, $terminalTypes, true)
            && (! $opening instanceof WorkflowHistoryEvent || self::conditionResolutionMatchesOpening(
                $event,
                $opening
            )));
    }

    private static function conditionOpeningForAuthoredSequence(
        WorkflowRun $run,
        int $sequence,
    ): ?WorkflowHistoryEvent {
        $events = $run->historyEvents->sortBy('sequence');
        /** @var WorkflowHistoryEvent|null $original */
        $original = $events->first(static fn (WorkflowHistoryEvent $event): bool =>
            $event->event_type === HistoryEventType::ConditionWaitOpened
            && ($event->payload['sequence'] ?? null) === $sequence);
        $occurrence = self::stringValue($original?->payload['condition_wait_occurrence_id'] ?? null);
        $path = self::metadataPathFromPayload($original?->payload ?? []);
        if (! $original instanceof WorkflowHistoryEvent || $occurrence === null || $path === []) {
            return $original;
        }

        $latest = $original;
        $satisfied = false;
        $timedOut = false;
        foreach ($events as $event) {
            if (self::conditionResolutionMatchesOpening($event, $latest)) {
                // A fired timeout followed by ConditionWaitSatisfied is a
                // satisfied occurrence: input ordered before the timer won (#230).
                if ($event->event_type === HistoryEventType::ConditionWaitSatisfied) {
                    $satisfied = true;
                } elseif ($event->event_type === HistoryEventType::ConditionWaitTimedOut || $satisfied) {
                    $timedOut = true;
                }
            }
            if ($event->event_type !== HistoryEventType::ConditionWaitOpened
                || $event->sequence <= $original->sequence
                || ($event->payload['condition_wait_occurrence_id'] ?? null) !== $occurrence) {
                continue;
            }

            $matches = is_int($event->payload['sequence'] ?? null)
                && $event->payload['sequence'] > $latest->payload['sequence']
                && self::metadataPathFromPayload($event->payload) === $path;
            foreach (['condition_key', 'condition_definition_fingerprint', 'timeout_seconds'] as $field) {
                $matches = $matches && ($event->payload[$field] ?? null) === ($original->payload[$field] ?? null);
            }
            if (! $matches || ! $satisfied || $timedOut) {
                self::throwSelectionMismatch(
                    $sequence,
                    'Reopened condition does not match its satisfied authored predecessor.'
                );
            }
            $latest = $event;
            $satisfied = false;
            $timedOut = false;
        }

        return $latest;
    }

    /**
     * A condition member's condition-timeout TimerFired precedes the outcome
     * the engine records for it: ConditionWaitTimedOut, or ConditionWaitSatisfied
     * when input ordered before the timer satisfied it (.github#230). The
     * winner names that first recorded outcome.
     */
    private static function conditionOutcomeFollowsItsFiredTimeout(
        WorkflowRun $run,
        int $memberBase,
        WorkflowHistoryEvent $firedTimeout,
        WorkflowHistoryEvent $outcome,
    ): bool {
        if ($firedTimeout->event_type !== HistoryEventType::TimerFired
            || ($firedTimeout->payload['timer_kind'] ?? null) !== 'condition_timeout'
            || ! in_array($outcome->event_type, [
                HistoryEventType::ConditionWaitSatisfied,
                HistoryEventType::ConditionWaitTimedOut,
            ], true)
            || $outcome->sequence <= $firedTimeout->sequence) {
            return false;
        }

        $opening = self::conditionOpeningForAuthoredSequence($run, $memberBase);
        if (! $opening instanceof WorkflowHistoryEvent || ! self::conditionResolutionMatchesOpening(
            $firedTimeout,
            $opening
        )) {
            return false;
        }

        /** @var WorkflowHistoryEvent|null $firstOutcome */
        $firstOutcome = $run->historyEvents->sortBy('sequence')
            ->first(
                static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, [
                    HistoryEventType::ConditionWaitSatisfied,
                    HistoryEventType::ConditionWaitTimedOut,
                ], true) && self::conditionResolutionMatchesOpening($event, $opening)
            );

        return $firstOutcome?->id === $outcome->id;
    }

    private static function conditionResolutionMatchesOpening(
        WorkflowHistoryEvent $resolution,
        WorkflowHistoryEvent $opening,
    ): bool {
        $terminal = in_array($resolution->event_type, [
            HistoryEventType::ConditionWaitSatisfied,
            HistoryEventType::ConditionWaitTimedOut,
        ], true) || ($resolution->event_type === HistoryEventType::TimerFired
            && ($resolution->payload['timer_kind'] ?? null) === 'condition_timeout');

        return $terminal
            && $resolution->sequence > $opening->sequence
            && ($resolution->payload['sequence'] ?? null) === ($opening->payload['sequence'] ?? null)
            && ($resolution->payload['condition_wait_id'] ?? null) === ($opening->payload['condition_wait_id'] ?? null)
            && ($resolution->payload['condition_wait_occurrence_id'] ?? null)
                === ($opening->payload['condition_wait_occurrence_id'] ?? null);
    }

    private static function intValue(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function validSelectionKey(mixed $value): bool
    {
        return (is_string($value) && $value !== '') || (is_int($value) && $value >= 0);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function validatedSelectionMemberKind(
        array $metadata,
        int $memberBase,
        string $expectedKind,
    ): string {
        $memberKind = self::stringValue($metadata['selection_member_kind'] ?? null);
        if ($memberKind !== $expectedKind) {
            self::throwSelectionMismatch(
                $memberBase,
                'Selection path field [selection_member_kind] is missing or does not match the authored member.',
            );
        }

        return $memberKind;
    }

    private static function throwSelectionMismatch(int $sequence, string $detail): never
    {
        throw new HistoryEventShapeMismatchException(
            $sequence,
            'SelectionResolved matching the authored durable member and terminal event',
            [HistoryEventType::SelectionResolved->value],
            $detail,
        );
    }
}
