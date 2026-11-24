<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\ParentClosePolicy;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;

final class RunLineageView
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function parentsForRun(WorkflowRun $run): array
    {
        $run->loadMissing(['historyEvents', 'parentLinks']);

        $entries = [];
        $seen = [];

        foreach ([
            self::continuedParentEntry($run),
            self::redriveParentEntry($run),
            self::childParentEntry($run),
        ] as $entry) {
            if ($entry !== null) {
                $entries[] = $entry;
                $seen[self::key((string) $entry['link_type'], (string) $entry['workflow_run_id'])] = true;
            }
        }

        foreach ($run->parentLinks as $link) {
            if (! $link instanceof WorkflowLink) {
                continue;
            }

            $key = self::key($link->link_type, $link->parent_workflow_run_id);

            if (isset($seen[$key])) {
                continue;
            }
            $related = self::resolveRun(
                $run,
                $link->parent_workflow_run_id,
                instanceId: $link->parent_workflow_instance_id
            );
            if (($related === null && ImportedLineageReferences::imported($run))
                || ($related !== null && $related->workflow_instance_id !== $link->parent_workflow_instance_id)
                || $link->child_workflow_instance_id !== $run->workflow_instance_id) {
                continue;
            }

            $entries[] = self::entry(
                id: $link->link_type === 'child_workflow'
                    ? (ChildRunHistory::childCallIdForRun($run) ?? $link->id)
                    : $link->id,
                linkType: $link->link_type,
                sequence: $link->sequence,
                isPrimaryParent: $link->is_primary_parent,
                relatedRun: $related,
                instanceId: $link->parent_workflow_instance_id,
                runId: $link->parent_workflow_run_id,
                relationPrefix: 'parent',
                childCallId: $link->link_type === 'child_workflow'
                    ? ChildRunHistory::childCallIdForRun($run)
                    : null,
                createdAt: $link->created_at,
                historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_MUTABLE_OPEN_FALLBACK,
                diagnosticOnly: true,
            );

            $seen[$key] = true;
        }

        return array_values($entries);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function continuedWorkflowsForRun(WorkflowRun $run): array
    {
        $run->loadMissing([
            'historyEvents',
            'childLinks.childRun.summary',
            'childLinks.childRun.instance',
            'childLinks.childRun.failures',
        ]);

        $entries = [];
        $seen = [];

        $continuedEvent = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::WorkflowContinuedAsNew
        );

        if ($continuedEvent instanceof WorkflowHistoryEvent) {
            $continuedRunId = self::stringValue($continuedEvent->payload['continued_to_run_id'] ?? null);
            $continuedRun = $continuedRunId === null ? null : self::resolveRun($run, $continuedRunId);

            if ($continuedRunId !== null && (! ImportedLineageReferences::imported($run) || $continuedRun !== null)) {
                $entries[] = self::entry(
                    id: self::stringValue($continuedEvent->payload['workflow_link_id'] ?? null)
                        ?? sprintf('continue_as_new:%s', $continuedRunId),
                    linkType: 'continue_as_new',
                    sequence: self::intValue($continuedEvent->payload['sequence'] ?? null),
                    isPrimaryParent: true,
                    relatedRun: $continuedRun,
                    instanceId: $run->workflow_instance_id,
                    runId: $continuedRunId,
                    relationPrefix: 'child',
                    createdAt: $continuedEvent->recorded_at ?? $continuedEvent->created_at,
                    metadata: [
                        'workflow_type' => $run->workflow_type,
                        'workflow_class' => $run->workflow_class,
                        'run_number' => self::intValue($continuedEvent->payload['continued_to_run_number'] ?? null),
                        ContinueAsNewBuildTransition::KEY => $continuedEvent->payload[ContinueAsNewBuildTransition::KEY] ?? null,
                    ],
                    historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_TYPED,
                );

                $seen[self::key('continue_as_new', $continuedRunId)] = true;
            }
        }

        foreach (self::redriveSuccessorEntries($run) as $entry) {
            $entries[] = $entry;
            $seen[self::key('redrive', (string) $entry['workflow_run_id'])] = true;
        }

        foreach (self::childSequences($run) as $sequence) {
            $childRun = ChildRunHistory::childRunForSequence($run, $sequence);
            if ($childRun === null && ImportedLineageReferences::imported($run)) {
                continue;
            }
            $link = ChildRunHistory::latestLinkForSequence($run, $sequence);
            $startedEvent = ChildRunHistory::startedEventForSequence($run, $sequence);
            $scheduledEvent = ChildRunHistory::scheduledEventForSequence($run, $sequence);
            $resolutionEvent = ChildRunHistory::resolutionEventForSequence($run, $sequence);
            $childRunId = $childRun?->id
                ?? self::stringValue($resolutionEvent?->payload['child_workflow_run_id'] ?? null)
                ?? self::stringValue($startedEvent?->payload['child_workflow_run_id'] ?? null)
                ?? self::stringValue($scheduledEvent?->payload['child_workflow_run_id'] ?? null)
                ?? $link?->child_workflow_run_id;

            if ($childRunId === null) {
                continue;
            }

            $childInstanceId = $childRun?->workflow_instance_id
                ?? self::stringValue($resolutionEvent?->payload['child_workflow_instance_id'] ?? null)
                ?? self::stringValue($startedEvent?->payload['child_workflow_instance_id'] ?? null)
                ?? self::stringValue($scheduledEvent?->payload['child_workflow_instance_id'] ?? null)
                ?? $link?->child_workflow_instance_id;
            $childCallId = ChildRunHistory::childCallIdForSequence($run, $sequence);

            $key = self::childIdentityKey($childCallId, $sequence, $childInstanceId, $childRunId);

            if (isset($seen[$key])) {
                continue;
            }

            if ($childInstanceId === null) {
                continue;
            }

            $hasTypedHistory = $scheduledEvent !== null
                || $startedEvent !== null
                || $resolutionEvent !== null;

            $entries[] = self::entry(
                id: $childCallId ?? sprintf('child_workflow:%s:%s', $sequence, $childRunId),
                linkType: 'child_workflow',
                sequence: $sequence,
                isPrimaryParent: $link?->is_primary_parent ?? true,
                relatedRun: $resolutionEvent === null
                    ? ($childRun ?? self::resolveRun($run, $childRunId, instanceId: $childInstanceId))
                    : null,
                instanceId: $childInstanceId,
                runId: $childRunId,
                relationPrefix: 'child',
                childCallId: $childCallId,
                createdAt: $scheduledEvent?->recorded_at
                    ?? $scheduledEvent?->created_at
                    ?? $startedEvent?->recorded_at
                    ?? $startedEvent?->created_at
                    ?? $link?->created_at,
                metadata: self::childMetadata($childRun, $scheduledEvent, $startedEvent, $resolutionEvent),
                historyAuthority: $hasTypedHistory
                    ? ChildRunHistory::HISTORY_AUTHORITY_TYPED
                    : ChildRunHistory::HISTORY_AUTHORITY_MUTABLE_OPEN_FALLBACK,
                diagnosticOnly: ! $hasTypedHistory,
                parentClosePolicy: self::parentClosePolicyForChild($run, $childRunId, $link),
            );

            $seen[$key] = true;
        }

        foreach ($run->childLinks as $link) {
            if (! $link instanceof WorkflowLink) {
                continue;
            }
            $related = self::resolveRun($run, $link->child_workflow_run_id, $link, $link->child_workflow_instance_id);
            if (($related === null && ImportedLineageReferences::imported($run))
                || ($related !== null && $related->workflow_instance_id !== $link->child_workflow_instance_id)
                || $link->parent_workflow_instance_id !== $run->workflow_instance_id) {
                continue;
            }

            $childCallId = $link->link_type === 'child_workflow' && $link->sequence !== null
                ? ChildRunHistory::childCallIdForSequence($run, (int) $link->sequence)
                : null;
            $key = $link->link_type === 'child_workflow'
                ? self::childIdentityKey(
                    $childCallId,
                    $link->sequence,
                    $link->child_workflow_instance_id,
                    $link->child_workflow_run_id,
                )
                : self::key($link->link_type, $link->child_workflow_run_id);

            if (isset($seen[$key])) {
                continue;
            }

            $entries[] = self::entry(
                id: $link->link_type === 'child_workflow'
                    ? (
                        $childCallId
                        ?? $link->id
                    )
                    : $link->id,
                linkType: $link->link_type,
                sequence: $link->sequence,
                isPrimaryParent: $link->is_primary_parent,
                relatedRun: $related,
                instanceId: $link->child_workflow_instance_id,
                runId: $link->child_workflow_run_id,
                relationPrefix: 'child',
                childCallId: $childCallId,
                createdAt: $link->created_at,
                historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_MUTABLE_OPEN_FALLBACK,
                diagnosticOnly: true,
                parentClosePolicy: $link->link_type === 'child_workflow'
                    ? self::parentClosePolicyForChild($run, $link->child_workflow_run_id, $link)
                    : null,
            );

            $seen[$key] = true;
        }

        usort($entries, static function (array $left, array $right): int {
            $leftSequence = $left['sequence'] ?? PHP_INT_MAX;
            $rightSequence = $right['sequence'] ?? PHP_INT_MAX;

            if ($leftSequence !== $rightSequence) {
                return $leftSequence <=> $rightSequence;
            }

            return ($left['run_number'] ?? PHP_INT_MAX) <=> ($right['run_number'] ?? PHP_INT_MAX);
        });

        return array_values($entries);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function continuedParentEntry(WorkflowRun $run): ?array
    {
        $continuedFromRunId = ChildRunHistory::continuedFromRunId($run);

        $continuedFrom = $continuedFromRunId === null ? null : self::resolveRun($run, $continuedFromRunId);
        if ($continuedFromRunId !== null && (! ImportedLineageReferences::imported($run) || $continuedFrom !== null)) {
            return self::entry(
                id: self::stringValue(self::workflowStartedEvent($run)?->payload['workflow_link_id'] ?? null)
                    ?? sprintf('continue_as_new:%s', $continuedFromRunId),
                linkType: 'continue_as_new',
                sequence: self::intValue(self::workflowStartedEvent($run)?->payload['sequence'] ?? null),
                isPrimaryParent: true,
                relatedRun: $continuedFrom,
                instanceId: $run->workflow_instance_id,
                runId: $continuedFromRunId,
                createdAt: self::workflowStartedEvent($run)?->recorded_at
                    ?? self::workflowStartedEvent($run)?->created_at,
                metadata: [
                    ContinueAsNewBuildTransition::KEY =>
                        self::workflowStartedEvent($run)?->payload[ContinueAsNewBuildTransition::KEY] ?? null,
                ],
                historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_TYPED,
            );
        }

        return null;
    }

    /**
     * A redrive successor names the failed run it continues in its own
     * WorkflowStarted, so the link is typed history, not a fallback.
     *
     * @return array<string, mixed>|null
     */
    private static function redriveParentEntry(WorkflowRun $run): ?array
    {
        $start = self::redriveStart($run);

        if ($start === null) {
            return null;
        }

        // The source is an earlier run of this instance, and exactly one
        // redrive link joins it to this run under the recorded link id.
        $source = self::resolveRun($run, $start['source_run_id']);

        if (
            $source === null
            || $source->workflow_instance_id !== $run->workflow_instance_id
            || (int) $source->run_number >= (int) $run->run_number
        ) {
            return null;
        }

        $links = $run->parentLinks->filter(
            static fn (mixed $link): bool => $link instanceof WorkflowLink
                && $link->link_type === 'redrive'
                && $link->id === $start['link_id']
                && $link->parent_workflow_run_id === $source->id
                && $link->parent_workflow_instance_id === $run->workflow_instance_id
                && $link->child_workflow_run_id === $run->id
                && $link->child_workflow_instance_id === $run->workflow_instance_id
        );

        if ($links->count() !== 1) {
            return null;
        }

        return self::entry(
            id: $start['link_id'],
            linkType: 'redrive',
            sequence: $start['resume_step_sequence'],
            isPrimaryParent: true,
            relatedRun: $source,
            instanceId: $run->workflow_instance_id,
            runId: $start['source_run_id'],
            createdAt: $start['created_at'],
            historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_TYPED,
        );
    }

    /**
     * The failed run's history is closed, so its redrive successor is typed
     * only when the successor's WorkflowStarted names this run and this link.
     * The entry takes its step and time from that event, not the link row.
     *
     * @return list<array<string, mixed>>
     */
    private static function redriveSuccessorEntries(WorkflowRun $run): array
    {
        $entries = [];

        foreach ($run->childLinks as $link) {
            if (
                ! $link instanceof WorkflowLink
                || $link->link_type !== 'redrive'
                || $link->parent_workflow_run_id !== $run->id
                || $link->parent_workflow_instance_id !== $run->workflow_instance_id
                || $link->child_workflow_instance_id !== $run->workflow_instance_id
            ) {
                continue;
            }

            $successor = self::resolveRun($run, $link->child_workflow_run_id);
            $start = $successor === null ? null : self::redriveStart($successor);

            if (
                $successor === null
                || $start === null
                || $successor->id !== $link->child_workflow_run_id
                || $successor->workflow_instance_id !== $run->workflow_instance_id
                || (int) $successor->run_number <= (int) $run->run_number
                || $start['source_run_id'] !== $run->id
                || $start['link_id'] !== $link->id
            ) {
                continue;
            }

            $entries[] = self::entry(
                id: $link->id,
                linkType: 'redrive',
                sequence: $start['resume_step_sequence'],
                isPrimaryParent: true,
                relatedRun: $successor,
                instanceId: $run->workflow_instance_id,
                runId: $successor->id,
                relationPrefix: 'child',
                createdAt: $start['created_at'],
                historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_TYPED,
            );
        }

        return $entries;
    }

    /**
     * The typed redrive identity a run's WorkflowStarted records: it names
     * this exact run and instance, the failed source, the redrive link and the
     * step the run resumes at. Anything less is not typed lineage.
     *
     * @return array{source_run_id: string, link_id: string, resume_step_sequence: int, created_at: CarbonInterface|null}|null
     */
    private static function redriveStart(WorkflowRun $run): ?array
    {
        $started = self::workflowStartedEvent($run);
        $payload = $started?->payload;

        if (! is_array($payload) || ($payload['recovery_kind'] ?? null) !== 'redrive') {
            return null;
        }

        $sourceRunId = self::nonBlank($payload['continued_from_run_id'] ?? null);
        $linkId = self::nonBlank($payload['workflow_link_id'] ?? null);
        $resume = $payload['resume_step_sequence'] ?? null;

        if (
            ($payload['workflow_run_id'] ?? null) !== $run->id
            || ($payload['workflow_instance_id'] ?? null) !== $run->workflow_instance_id
            || $sourceRunId === null
            || $sourceRunId === $run->id
            || $linkId === null
            || ! is_int($resume)
            || $resume < 1
        ) {
            return null;
        }

        return [
            'source_run_id' => $sourceRunId,
            'link_id' => $linkId,
            'resume_step_sequence' => $resume,
            'created_at' => $started->recorded_at ?? $started->created_at,
        ];
    }

    private static function nonBlank(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== ''
            ? $value
            : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function childParentEntry(WorkflowRun $run): ?array
    {
        $parentReference = ChildRunHistory::parentReferenceForRun($run);
        $parentRun = $parentReference === null ? null : self::resolveRun(
            $run,
            $parentReference['parent_workflow_run_id'],
            instanceId: $parentReference['parent_workflow_instance_id'],
        );

        if ($parentReference !== null && (! ImportedLineageReferences::imported($run) || $parentRun !== null)) {
            return self::entry(
                id: $parentReference['child_call_id']
                    ?? sprintf('child_workflow:%s:%s', $parentReference['parent_workflow_run_id'], $run->id),
                linkType: 'child_workflow',
                sequence: $parentReference['parent_sequence'],
                isPrimaryParent: true,
                relatedRun: $parentRun,
                instanceId: $parentReference['parent_workflow_instance_id'],
                runId: $parentReference['parent_workflow_run_id'],
                relationPrefix: 'parent',
                childCallId: $parentReference['child_call_id'],
                createdAt: self::workflowStartedEvent($run)?->recorded_at
                    ?? self::workflowStartedEvent($run)?->created_at,
                historyAuthority: ChildRunHistory::HISTORY_AUTHORITY_TYPED,
            );
        }

        return null;
    }

    private static function workflowStartedEvent(WorkflowRun $run): ?WorkflowHistoryEvent
    {
        $run->loadMissing('historyEvents');

        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::WorkflowStarted
        );

        return $event;
    }

    /**
     * @return list<int>
     */
    private static function childSequences(WorkflowRun $run): array
    {
        $scheduled = $run->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, [
                    HistoryEventType::ChildWorkflowScheduled,
                    HistoryEventType::ChildRunStarted,
                    HistoryEventType::ChildRunCompleted,
                    HistoryEventType::ChildRunFailed,
                    HistoryEventType::ChildRunCancelled,
                    HistoryEventType::ChildRunTerminated,
                ], true) && is_int($event->payload['sequence'] ?? null)
            )
            ->map(static fn (WorkflowHistoryEvent $event): int => $event->payload['sequence'])
            ->all();
        $linked = $run->childLinks
            ->filter(
                static fn (WorkflowLink $link): bool => $link->link_type === 'child_workflow' && $link->sequence !== null
            )
            ->map(static fn (WorkflowLink $link): int => (int) $link->sequence)
            ->all();

        $sequences = array_values(array_unique(array_merge($scheduled, $linked)));
        sort($sequences);

        return $sequences;
    }

    private static function resolveRun(
        WorkflowRun $selectedRun,
        string $runId,
        ?WorkflowLink $link = null,
        ?string $instanceId = null,
    ): ?WorkflowRun {
        if ($selectedRun->id === $runId) {
            return $selectedRun;
        }

        // A child run eager-loaded with its link and summary for this read is
        // the same row resolve() would fetch; reuse it so a wide fan-out does
        // not query each child again (#892).
        $linkedRun = $link?->relationLoaded('childRun') ? $link->childRun : null;

        if ($linkedRun instanceof WorkflowRun && $linkedRun->id === $runId && $linkedRun->relationLoaded('summary')) {
            return ImportedLineageReferences::allows($selectedRun, $linkedRun) ? $linkedRun : null;
        }

        // Continue-as-new and redrive can reuse the instance's run set.
        // A child edge with an explicit different instance can look up its
        // one endpoint without hydrating all runs of the selected instance.
        if ($instanceId === null || $instanceId === $selectedRun->workflow_instance_id) {
            $selectedRun->loadMissing('instance.runs.summary');
        }
        $instance = $selectedRun->relationLoaded('instance') ? $selectedRun->instance : null;
        $sameInstanceRun = $instance?->relationLoaded('runs') ? $instance->runs->firstWhere('id', $runId) : null;

        if ($sameInstanceRun instanceof WorkflowRun && ImportedLineageReferences::allows(
            $selectedRun,
            $sameInstanceRun
        )) {
            $sameInstanceRun->loadMissing('summary');

            return $sameInstanceRun;
        }

        return ImportedLineageReferences::resolve($selectedRun, $runId, ['summary']);
    }

    /**
     * @param array{
     *     parent_close_policy: ?string,
     *     parent_close_policy_outcome: ?string,
     *     parent_close_policy_reason: ?string,
     *     parent_close_policy_error: ?string,
     *     parent_close_cancellation: ?array<string, mixed>,
     *     parent_close_request_diagnostics: ?array<string, mixed>
     * }|null $parentClosePolicy
     * @return array<string, mixed>
     */
    private static function entry(
        string $id,
        string $linkType,
        ?int $sequence,
        bool $isPrimaryParent,
        ?WorkflowRun $relatedRun,
        string $instanceId,
        string $runId,
        string $relationPrefix = 'parent',
        ?string $childCallId = null,
        mixed $createdAt = null,
        array $metadata = [],
        string $historyAuthority = ChildRunHistory::HISTORY_AUTHORITY_TYPED,
        bool $diagnosticOnly = false,
        ?array $parentClosePolicy = null,
    ): array {
        $summary = $relatedRun?->summary;
        $status = self::stringValue($metadata['status'] ?? null)
            ?? $relatedRun?->status?->value;
        $statusBucket = self::stringValue($metadata['status_bucket'] ?? null)
            ?? $summary?->status_bucket
            ?? self::statusBucketFromValue($status);
        $closedReason = self::stringValue($metadata['closed_reason'] ?? null)
            ?? $summary?->closed_reason
            ?? $relatedRun?->closed_reason;
        $buildTransition = $linkType === 'continue_as_new'
            ? ContinueAsNewBuildTransition::read($metadata[ContinueAsNewBuildTransition::KEY] ?? null)
            : null;

        return [
            'id' => $id,
            'link_type' => $linkType,
            'child_call_id' => $childCallId,
            'sequence' => $sequence,
            'is_primary_parent' => $isPrimaryParent,
            $relationPrefix . '_workflow_id' => $instanceId,
            $relationPrefix . '_workflow_run_id' => $runId,
            'workflow_instance_id' => $instanceId,
            'workflow_run_id' => $runId,
            'run_number' => self::intValue($metadata['run_number'] ?? null)
                ?? $relatedRun?->run_number,
            'workflow_type' => self::stringValue($metadata['workflow_type'] ?? null)
                ?? $relatedRun?->workflow_type,
            'class' => self::stringValue($metadata['workflow_class'] ?? null)
                ?? $relatedRun?->workflow_class,
            'status' => $status,
            'status_bucket' => $statusBucket,
            'closed_reason' => $closedReason,
            'created_at' => self::timestamp($createdAt),
            'history_authority' => $historyAuthority,
            'diagnostic_only' => $diagnosticOnly,
            ...($buildTransition === null ? [] : [
                ContinueAsNewBuildTransition::KEY => $buildTransition,
            ]),
            'parent_close_policy' => $parentClosePolicy['parent_close_policy'] ?? null,
            'parent_close_policy_outcome' => $parentClosePolicy['parent_close_policy_outcome'] ?? null,
            'parent_close_policy_reason' => $parentClosePolicy['parent_close_policy_reason'] ?? null,
            'parent_close_policy_error' => $parentClosePolicy['parent_close_policy_error'] ?? null,
            ...(isset($parentClosePolicy['parent_close_cancellation'])
                || isset($parentClosePolicy['parent_close_request_diagnostics']) ? [
                    'parent_close_cancellation' => $parentClosePolicy['parent_close_cancellation'] ?? null,
                    'parent_close_request_diagnostics' => $parentClosePolicy['parent_close_request_diagnostics'] ?? null,
                ] : []),
        ];
    }

    /**
     * Derive parent-close-policy disposition for a child of the given parent run.
     *
     * Reads the snapshotted policy from the link row and the parent's history
     * for any ParentClosePolicyApplied/Failed event addressed to this child run,
     * so operator surfaces can distinguish "closed by parent-close policy"
     * from "closed independently" or "open under abandon".
     *
     * @return array{
     *     parent_close_policy: ?string,
     *     parent_close_policy_outcome: ?string,
     *     parent_close_policy_reason: ?string,
     *     parent_close_policy_error: ?string,
     *     parent_close_cancellation: ?array<string, mixed>,
     *     parent_close_request_diagnostics: ?array<string, mixed>
     * }|null
     */
    private static function parentClosePolicyForChild(
        WorkflowRun $parentRun,
        ?string $childRunId,
        ?WorkflowLink $link,
    ): ?array {
        $policy = self::normalizePolicy($link?->parent_close_policy);
        $event = $childRunId === null
            ? null
            : self::latestParentClosePolicyEventForChild($parentRun, $childRunId);

        if ($policy === null && $event === null) {
            return null;
        }

        $eventPayload = is_array($event?->payload) ? $event->payload : [];
        $outcome = match ($event?->event_type) {
            HistoryEventType::ParentClosePolicyApplied => 'applied',
            HistoryEventType::ParentClosePolicyFailed => 'failed',
            default => null,
        };
        $eventPolicy = self::normalizePolicy(self::stringValue($eventPayload['policy'] ?? null));
        $reason = self::stringValue($eventPayload['reason'] ?? null);
        $error = self::stringValue($eventPayload['error'] ?? null);

        return [
            'parent_close_policy' => $eventPolicy ?? $policy,
            'parent_close_policy_outcome' => $outcome,
            'parent_close_policy_reason' => $reason,
            'parent_close_policy_error' => $error,
            'parent_close_cancellation' => is_array($eventPayload['cancellation'] ?? null)
                ? $eventPayload['cancellation'] : null,
            'parent_close_request_diagnostics' => is_array($eventPayload['request_diagnostics'] ?? null)
                ? $eventPayload['request_diagnostics'] : null,
        ];
    }

    private static function latestParentClosePolicyEventForChild(
        WorkflowRun $parentRun,
        string $childRunId,
    ): ?WorkflowHistoryEvent {
        $parentRun->loadMissing('historyEvents');

        // Lineage lists every child of a fan-out. Index the latest policy
        // outcome per child once per loaded history (#1203, #1231): the
        // highest history sequence wins, and a tie keeps the later event.
        $latestByChild = HistoryEventIndex::remember(
            $parentRun->historyEvents,
            'parent-close-policy-event-by-child-run',
            static function (Collection $events): array {
                $index = [];

                foreach ($events as $event) {
                    if (! $event instanceof WorkflowHistoryEvent || ! in_array(
                        $event->event_type,
                        [HistoryEventType::ParentClosePolicyApplied, HistoryEventType::ParentClosePolicyFailed],
                        true,
                    )) {
                        continue;
                    }

                    $eventChildRunId = self::stringValue(
                        is_array($event->payload) ? ($event->payload['child_run_id'] ?? null) : null
                    );

                    if ($eventChildRunId === null) {
                        continue;
                    }

                    $order = $event->sequence ?? PHP_INT_MAX;

                    if (! isset($index[$eventChildRunId]) || $order >= $index[$eventChildRunId]['order']) {
                        $index[$eventChildRunId] = [
                            'order' => $order,
                            'event' => $event,
                        ];
                    }
                }

                return $index;
            },
        );

        return $latestByChild[$childRunId]['event'] ?? null;
    }

    private static function normalizePolicy(mixed $value): ?string
    {
        $string = self::stringValue($value);

        if ($string === null) {
            return null;
        }

        return ParentClosePolicy::tryFrom($string)?->value;
    }

    /**
     * @return array{
     *     workflow_type: ?string,
     *     workflow_class: ?string,
     *     run_number: ?int,
     *     status: ?string,
     *     status_bucket: ?string,
     *     closed_reason: ?string
     * }
     */
    private static function childMetadata(
        ?WorkflowRun $childRun,
        ?WorkflowHistoryEvent $scheduledEvent,
        ?WorkflowHistoryEvent $startedEvent,
        ?WorkflowHistoryEvent $resolutionEvent,
    ): array {
        $status = self::stringValue($resolutionEvent?->payload['child_status'] ?? null)
            ?? self::stringValue($startedEvent?->payload['child_status'] ?? null)
            ?? match ($resolutionEvent?->event_type) {
                HistoryEventType::ChildRunCompleted => RunStatus::Completed->value,
                HistoryEventType::ChildRunFailed => RunStatus::Failed->value,
                HistoryEventType::ChildRunCancelled => RunStatus::Cancelled->value,
                HistoryEventType::ChildRunTerminated => RunStatus::Terminated->value,
                default => (
                    $startedEvent instanceof WorkflowHistoryEvent || $scheduledEvent instanceof WorkflowHistoryEvent
                        ? RunStatus::Waiting->value
                        : $childRun?->status?->value
                ),
            };
        $statusBucket = self::statusBucketFromValue($status);
        $closedReason = self::stringValue($resolutionEvent?->payload['closed_reason'] ?? null);

        if ($closedReason === null && $resolutionEvent instanceof WorkflowHistoryEvent) {
            $closedReason = $status;
        }

        return [
            'workflow_type' => self::stringValue($resolutionEvent?->payload['child_workflow_type'] ?? null)
                ?? self::stringValue($startedEvent?->payload['child_workflow_type'] ?? null)
                ?? self::stringValue($scheduledEvent?->payload['child_workflow_type'] ?? null)
                ?? $childRun?->workflow_type,
            'workflow_class' => self::stringValue($resolutionEvent?->payload['child_workflow_class'] ?? null)
                ?? self::stringValue($startedEvent?->payload['child_workflow_class'] ?? null)
                ?? self::stringValue($scheduledEvent?->payload['child_workflow_class'] ?? null)
                ?? $childRun?->workflow_class,
            'run_number' => self::intValue($resolutionEvent?->payload['child_run_number'] ?? null)
                ?? self::intValue($startedEvent?->payload['child_run_number'] ?? null)
                ?? self::intValue($scheduledEvent?->payload['child_run_number'] ?? null)
                ?? $childRun?->run_number,
            'status' => $status,
            'status_bucket' => $statusBucket,
            'closed_reason' => $closedReason ?? $childRun?->closed_reason,
        ];
    }

    private static function key(string $linkType, string $runId): string
    {
        return sprintf('%s:%s', $linkType, $runId);
    }

    private static function childIdentityKey(
        ?string $childCallId,
        ?int $sequence,
        ?string $instanceId,
        ?string $runId,
    ): string {
        if ($childCallId !== null) {
            return sprintf('child_call:%s', $childCallId);
        }

        if ($sequence !== null && $instanceId !== null) {
            return sprintf('child_sequence:%d:%s', $sequence, $instanceId);
        }

        if ($sequence !== null) {
            return sprintf('child_sequence:%d', $sequence);
        }

        if ($instanceId !== null) {
            return sprintf('child_instance:%s', $instanceId);
        }

        return self::key('child_workflow', $runId ?? 'missing-run');
    }

    private static function statusBucket(?RunStatus $status): ?string
    {
        return $status?->statusBucket()
->value;
    }

    private static function statusBucketFromValue(?string $status): ?string
    {
        return $status === null
            ? null
            : self::statusBucket(RunStatus::tryFrom($status));
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function intValue(mixed $value): ?int
    {
        return is_int($value)
            ? $value
            : null;
    }

    private static function timestamp(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toJSON();
        }

        return is_string($value) && $value !== ''
            ? $value
            : null;
    }
}
