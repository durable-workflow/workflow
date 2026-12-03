<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Enums\ChildCallStatus;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\ParentClosePolicy;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Models\WorkflowChildCall;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;

final class ChildRunHistory
{
    public const HISTORY_AUTHORITY_TYPED = 'typed_history';

    public const HISTORY_AUTHORITY_MUTABLE_OPEN_FALLBACK = 'mutable_open_fallback';

    public const HISTORY_AUTHORITY_UNSUPPORTED_TERMINAL = 'unsupported_terminal_without_history';

    public const UNSUPPORTED_TERMINAL_REASON = 'terminal_child_link_without_typed_parent_history';

    /**
     * Child-call rows are an operator projection, not the orchestration source of
     * truth. Keep the child workflow path moving if the projection is unavailable.
     *
     * @param array<string, mixed> $attributes
     */
    public static function recordChildCallStarted(array $attributes): void
    {
        self::afterAuthoritativeCommit(static function () use ($attributes): void {
            WorkflowChildCall::query()->create($attributes);
        });
    }

    public static function markChildCallResolved(WorkflowRun $parentRun, int $sequence, WorkflowRun $childRun): void
    {
        self::afterAuthoritativeCommit(static function () use ($parentRun, $sequence, $childRun): void {
            $childCall = self::openChildCallForSequence($parentRun, $sequence);

            if (! $childCall instanceof WorkflowChildCall || $childCall->isTerminal()) {
                return;
            }

            if ($childCall->resolved_child_run_id !== $childRun->id) {
                $childCall->forceFill([
                    'resolved_child_instance_id' => $childRun->workflow_instance_id,
                    'resolved_child_run_id' => $childRun->id,
                ])->save();
            }

            match (self::resolvedStatus(null, $childRun)) {
                RunStatus::Completed => $childCall->markCompleted(),
                RunStatus::Cancelled => $childCall->markCancelled(),
                RunStatus::Terminated => $childCall->markTerminated(),
                default => $childCall->markFailed(self::failureReferenceForRun($childRun)),
            };
        });
    }

    public static function markChildCallContinued(
        WorkflowRun $parentRun,
        int $sequence,
        WorkflowRun $continuedRun,
        WorkflowRun $continuedFromRun,
        ?string $childCallId = null,
    ): void {
        self::afterAuthoritativeCommit(static function () use (
            $parentRun,
            $sequence,
            $continuedRun,
            $continuedFromRun,
            $childCallId,
        ): void {
            $childCall = self::openChildCallForSequence($parentRun, $sequence);

            if (! $childCall instanceof WorkflowChildCall || $childCall->isTerminal()) {
                return;
            }

            $metadata = is_array($childCall->metadata) ? $childCall->metadata : [];
            $continuationCount = (int) ($metadata['continuation_count'] ?? 0);

            $childCall->forceFill([
                'resolved_child_instance_id' => $continuedRun->workflow_instance_id,
                'resolved_child_run_id' => $continuedRun->id,
                'status' => ChildCallStatus::Started,
                'started_at' => now(),
                'metadata' => array_merge($metadata, array_filter([
                    'child_call_id' => $childCallId ?? self::stringValue($metadata['child_call_id'] ?? null),
                    'continuation_count' => $continuationCount + 1,
                    'last_continued_from_child_workflow_run_id' => $continuedFromRun->id,
                ], static fn (mixed $value): bool => $value !== null)),
            ])->save();
        });
    }

    /**
     * Record a child retry's start: the retry run's WorkflowStarted and, unless
     * the parent handed the child over, the parent's ChildRunStarted. A
     * handed-over parent's history is final, so the child's supervision rows
     * move to the retry run instead.
     *
     * @param array<string, mixed>|null $retryPolicy
     * @param array<string, mixed>|null $timeoutPolicy
     * @param array<string, mixed> $parallelMetadata
     */
    public static function recordRetryStarted(
        WorkflowRun $parentRun,
        int $sequence,
        WorkflowRun $retryRun,
        WorkflowLink $retryLink,
        WorkflowRun $failedChildRun,
        string $childCallId,
        string $parentClosePolicy,
        int $attemptCount,
        int $backoffSeconds,
        ?array $retryPolicy,
        ?array $timeoutPolicy,
        ?int $executionTimeoutSeconds,
        ?int $runTimeoutSeconds,
        ?CarbonInterface $executionDeadlineAt,
        ?CarbonInterface $runDeadlineAt,
        array $parallelMetadata,
        bool $handedOver,
    ): void {
        $policies = [
            'retry_policy' => $retryPolicy,
            'timeout_policy' => $timeoutPolicy,
            'execution_timeout_seconds' => $executionTimeoutSeconds,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt?->toIso8601String(),
            'run_deadline_at' => $runDeadlineAt?->toIso8601String(),
        ];

        if ($handedOver) {
            ChildSupervision::followRetry($parentRun, $sequence, $retryRun);
        } else {
            WorkflowHistoryEvent::record($parentRun, HistoryEventType::ChildRunStarted, array_filter(array_merge([
                'sequence' => $sequence,
                'workflow_link_id' => $retryLink->id,
                'child_call_id' => $childCallId,
                'child_workflow_instance_id' => $retryRun->workflow_instance_id,
                'child_workflow_run_id' => $retryRun->id,
                'child_workflow_class' => $retryRun->workflow_class,
                'child_workflow_type' => $retryRun->workflow_type,
                'child_run_number' => $retryRun->run_number,
                'parent_close_policy' => $parentClosePolicy,
                'retry_attempt' => $attemptCount + 1,
                'retry_of_child_workflow_run_id' => $failedChildRun->id,
                'retry_backoff_seconds' => $backoffSeconds,
            ], $policies, $parallelMetadata), static fn (mixed $value): bool => $value !== null));
        }

        // A retry remains on its admitted definition. Looking up current code
        // here would turn registration drift or legacy absence into new authority.
        $fingerprint = WorkflowDefinitionFingerprint::recordedForRun($failedChildRun);
        WorkflowHistoryEvent::record($retryRun, HistoryEventType::WorkflowStarted, array_merge([
            'workflow_class' => $retryRun->workflow_class,
            'workflow_type' => $retryRun->workflow_type,
            ...($fingerprint === null ? [] : [
                'workflow_definition_fingerprint' => $fingerprint,
            ]),
            'workflow_instance_id' => $retryRun->workflow_instance_id,
            'workflow_run_id' => $retryRun->id,
            'parent_workflow_instance_id' => $parentRun->workflow_instance_id,
            'parent_workflow_run_id' => $parentRun->id,
            'parent_sequence' => $sequence,
            'workflow_link_id' => $retryLink->id,
            'child_call_id' => $childCallId,
            'retry_attempt' => $attemptCount + 1,
            'retry_of_child_workflow_run_id' => $failedChildRun->id,
        ], $policies));
    }

    public static function markChildCallRetryStarted(
        WorkflowRun $parentRun,
        int $sequence,
        WorkflowRun $retryRun,
        string $childCallId,
        int $attemptCount,
        int $backoffSeconds,
        WorkflowRun $failedChildRun,
    ): void {
        self::afterAuthoritativeCommit(static function () use (
            $parentRun,
            $sequence,
            $retryRun,
            $childCallId,
            $attemptCount,
            $backoffSeconds,
            $failedChildRun,
        ): void {
            $childCall = self::openChildCallForSequence($parentRun, $sequence);

            if (! $childCall instanceof WorkflowChildCall) {
                return;
            }

            $childCall->forceFill([
                'resolved_child_instance_id' => $retryRun->workflow_instance_id,
                'resolved_child_run_id' => $retryRun->id,
                'status' => ChildCallStatus::Started,
                'started_at' => now(),
                'metadata' => array_merge(is_array($childCall->metadata) ? $childCall->metadata : [], [
                    'child_call_id' => $childCallId,
                    'attempt_count' => $attemptCount + 1,
                    'last_retry_of_child_workflow_run_id' => $failedChildRun->id,
                    'last_retry_backoff_seconds' => $backoffSeconds,
                ]),
            ])->save();
        });
    }

    public static function markChildCallClosedByParentPolicy(
        WorkflowRun $parentRun,
        int $sequence,
        ParentClosePolicy $policy,
    ): void {
        self::afterAuthoritativeCommit(static function () use ($parentRun, $sequence, $policy): void {
            $childCall = self::openChildCallForSequence($parentRun, $sequence);

            if (! $childCall instanceof WorkflowChildCall || $childCall->isTerminal()) {
                return;
            }

            match ($policy) {
                ParentClosePolicy::RequestCancel => $childCall->markCancelled(),
                ParentClosePolicy::Terminate => $childCall->markTerminated(),
                ParentClosePolicy::Abandon, ParentClosePolicy::RequestCancellation => null,
            };
        });
    }

    /**
     * @return list<int>
     */
    public static function knownSequences(WorkflowRun $run): array
    {
        $run->loadMissing(['historyEvents', 'childLinks']);

        $sequences = array_merge(
            $run->historyEvents
                ->filter(
                    static fn (WorkflowHistoryEvent $event): bool => in_array(
                        $event->event_type,
                        array_merge(
                            [HistoryEventType::ChildWorkflowScheduled, HistoryEventType::ChildRunStarted],
                            self::resolutionEventTypes(),
                        ),
                        true,
                    ) && is_int($event->payload['sequence'] ?? null)
                )
                ->map(static fn (WorkflowHistoryEvent $event): int => $event->payload['sequence'])
                ->all(),
            $run->childLinks
                ->filter(
                    static fn (WorkflowLink $link): bool => $link->link_type === 'child_workflow'
                        && $link->sequence !== null
                )
                ->map(static fn (WorkflowLink $link): int => (int) $link->sequence)
                ->all(),
        );

        $sequences = array_values(array_unique($sequences));
        sort($sequences);

        return $sequences;
    }

    /**
     * @return list<HistoryEventType>
     */
    public static function resolutionEventTypes(): array
    {
        return [
            HistoryEventType::ChildRunCompleted,
            HistoryEventType::ChildRunFailed,
            HistoryEventType::ChildRunCancelled,
            HistoryEventType::ChildRunTerminated,
        ];
    }

    public static function scheduledEventForSequence(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = self::firstChildEventForSequence($run, 'scheduled', $sequence);

        return $event;
    }

    public static function startedEventForSequence(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        return self::startedEventsBySequence($run)[$sequence] ?? null;
    }

    public static function resolutionEventForSequence(WorkflowRun $run, int $sequence): ?WorkflowHistoryEvent
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = self::firstChildEventForSequence($run, 'resolution', $sequence);

        return $event;
    }

    public static function latestLinkForSequence(WorkflowRun $run, int $sequence): ?WorkflowLink
    {
        $linksBySequence = HistoryEventIndex::remember(
            $run->childLinks,
            'child-workflow-links-by-sequence',
            static function (Collection $links): array {
                $index = [];

                foreach ($links as $link) {
                    if ($link instanceof WorkflowLink && $link->link_type === 'child_workflow' && is_int(
                        $link->sequence
                    )) {
                        $index[$link->sequence][] = $link;
                    }
                }

                return $index;
            },
        );

        $candidates = $linksBySequence[$sequence] ?? [];

        if (count($candidates) > 1) {
            usort($candidates, static function (WorkflowLink $left, WorkflowLink $right): int {
                $leftRunNumber = $left->childRun?->run_number ?? 0;
                $rightRunNumber = $right->childRun?->run_number ?? 0;

                if ($leftRunNumber !== $rightRunNumber) {
                    return $rightRunNumber <=> $leftRunNumber;
                }

                $leftCreatedAt = $left->created_at?->getTimestampMs() ?? 0;
                $rightCreatedAt = $right->created_at?->getTimestampMs() ?? 0;

                if ($leftCreatedAt !== $rightCreatedAt) {
                    return $rightCreatedAt <=> $leftCreatedAt;
                }

                return $right->id <=> $left->id;
            });
        }

        return $candidates[0] ?? null;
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
    public static function parallelGroupPathForSequence(WorkflowRun $run, int $sequence): array
    {
        return ParallelChildGroup::metadataPathForSequence($run, $sequence);
    }

    public static function childRunForSequence(WorkflowRun $run, int $sequence): ?WorkflowRun
    {
        $resolutionEvent = self::resolutionEventForSequence($run, $sequence);
        $startedEvent = self::startedEventForSequence($run, $sequence);
        $scheduledEvent = self::scheduledEventForSequence($run, $sequence);
        $link = self::latestLinkForSequence($run, $sequence);

        $childRunId = self::stringValue($resolutionEvent?->payload['child_workflow_run_id'] ?? null)
            ?? self::stringValue($startedEvent?->payload['child_workflow_run_id'] ?? null)
            ?? self::stringValue($scheduledEvent?->payload['child_workflow_run_id'] ?? null)
            ?? $link?->child_workflow_run_id;
        $childInstanceId = self::stringValue($resolutionEvent?->payload['child_workflow_instance_id'] ?? null)
            ?? self::stringValue($startedEvent?->payload['child_workflow_instance_id'] ?? null)
            ?? self::stringValue($scheduledEvent?->payload['child_workflow_instance_id'] ?? null)
            ?? $link?->child_workflow_instance_id;

        $childRun = $childRunId === null
            ? $link?->childRun
            : self::loadRun($childRunId, $run);

        if ($childRun instanceof WorkflowRun && ! ImportedLineageReferences::allows($run, $childRun)) {
            $childRun = null;
        }

        if ($childRun instanceof WorkflowRun && ($startedEvent !== null || $resolutionEvent !== null)) {
            return $childRun;
        }

        if (! $childRun instanceof WorkflowRun && $childInstanceId !== null) {
            $childRun = self::loadCurrentRunForInstance($childInstanceId, $run);
        }

        return self::followContinuedRun($childRun);
    }

    public static function parentHistoryBlocksResolutionWithoutEvent(WorkflowRun $run, int $sequence): bool
    {
        return self::resolutionEventForSequence($run, $sequence) === null
            && (
                self::scheduledEventForSequence($run, $sequence) !== null
                || self::startedEventForSequence($run, $sequence) !== null
            );
    }

    /**
     * @return array{
     *     sequence: int,
     *     scheduled_event: ?WorkflowHistoryEvent,
     *     started_event: ?WorkflowHistoryEvent,
     *     resolution_event: ?WorkflowHistoryEvent,
     *     link: ?WorkflowLink,
     *     child_run: ?WorkflowRun,
     *     child_call_id: ?string,
     *     label: string,
     *     target_name: ?string,
     *     resume_source_id: ?string,
     *     opened_at: ?\Carbon\CarbonInterface,
     *     resolved_at: ?\Carbon\CarbonInterface,
     *     status: string,
     *     source_status: ?string,
     *     history_authority: string,
     *     history_unsupported_reason: ?string,
     *     parallel_group_path: list<array<string, mixed>>
     * }|null
     */
    public static function waitSnapshotForSequence(WorkflowRun $run, int $sequence): ?array
    {
        $scheduledEvent = self::scheduledEventForSequence($run, $sequence);
        $startedEvent = self::startedEventForSequence($run, $sequence);
        $resolutionEvent = self::resolutionEventForSequence($run, $sequence);
        $link = self::latestLinkForSequence($run, $sequence);
        $childRun = self::childRunForSequence($run, $sequence);

        if (
            ! $scheduledEvent instanceof WorkflowHistoryEvent
            && ! $startedEvent instanceof WorkflowHistoryEvent
            && ! $resolutionEvent instanceof WorkflowHistoryEvent
            && ! $link instanceof WorkflowLink
            && ! $childRun instanceof WorkflowRun
        ) {
            return null;
        }

        $childCallId = self::childCallIdForSequence($run, $sequence);
        $hasParentHistory = $scheduledEvent !== null || $startedEvent !== null || $resolutionEvent !== null;
        // An open call with parent history is reported from that history alone,
        // so its child's terminal event is read only when it can decide the status.
        $resolvedStatus = $resolutionEvent !== null || ! $hasParentHistory
            ? self::resolvedStatus($resolutionEvent, $childRun)
            : null;
        $isTerminalChildWithoutParentHistory = ! $hasParentHistory && in_array($resolvedStatus, [
            RunStatus::Completed,
            RunStatus::Failed,
            RunStatus::Cancelled,
            RunStatus::Terminated,
        ], true);
        $label = self::stringValue($resolutionEvent?->payload['child_workflow_type'] ?? null)
            ?? self::stringValue($startedEvent?->payload['child_workflow_type'] ?? null)
            ?? self::stringValue($scheduledEvent?->payload['child_workflow_type'] ?? null)
            ?? $childRun?->workflow_type
            ?? self::stringValue($resolutionEvent?->payload['child_workflow_class'] ?? null)
            ?? self::stringValue($startedEvent?->payload['child_workflow_class'] ?? null)
            ?? self::stringValue($scheduledEvent?->payload['child_workflow_class'] ?? null)
            ?? $childRun?->workflow_class
            ?? 'child workflow';
        $sourceStatus = match (true) {
            $resolutionEvent !== null => $resolvedStatus?->value ?? $childRun?->status?->value,
            $hasParentHistory => RunStatus::Waiting->value,
            default => $childRun?->status?->value,
        };
        $status = match (true) {
            $isTerminalChildWithoutParentHistory => 'unsupported',
            $resolutionEvent !== null => in_array(
                $resolvedStatus,
                [RunStatus::Cancelled, RunStatus::Terminated],
                true,
            )
                ? 'cancelled'
                : 'resolved',
            $hasParentHistory => 'open',
            in_array(
                $childRun?->status,
                [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
                true,
            ) => 'open',
            in_array($childRun?->status, [RunStatus::Cancelled, RunStatus::Terminated], true) => 'cancelled',
            default => 'resolved',
        };

        return [
            'sequence' => $sequence,
            'scheduled_event' => $scheduledEvent,
            'started_event' => $startedEvent,
            'resolution_event' => $resolutionEvent,
            'link' => $link,
            'child_run' => $childRun,
            'child_call_id' => $childCallId,
            'label' => $label,
            'target_name' => $childRun?->workflow_instance_id
                ?? self::stringValue($resolutionEvent?->payload['child_workflow_instance_id'] ?? null)
                ?? self::stringValue($startedEvent?->payload['child_workflow_instance_id'] ?? null)
                ?? self::stringValue($scheduledEvent?->payload['child_workflow_instance_id'] ?? null)
                ?? $link?->child_workflow_instance_id,
            'resume_source_id' => $childRun?->id
                ?? self::stringValue($resolutionEvent?->payload['child_workflow_run_id'] ?? null)
                ?? self::stringValue($startedEvent?->payload['child_workflow_run_id'] ?? null)
                ?? self::stringValue($scheduledEvent?->payload['child_workflow_run_id'] ?? null)
                ?? $link?->child_workflow_run_id,
            'opened_at' => $scheduledEvent?->recorded_at
                ?? $scheduledEvent?->created_at
                ?? $startedEvent?->recorded_at
                ?? $startedEvent?->created_at
                ?? $link?->created_at,
            'resolved_at' => $resolutionEvent?->recorded_at
                ?? $resolutionEvent?->created_at
                ?? ($hasParentHistory ? null : $childRun?->closed_at),
            'status' => $status,
            'source_status' => $sourceStatus,
            'history_authority' => $hasParentHistory
                ? self::HISTORY_AUTHORITY_TYPED
                : ($isTerminalChildWithoutParentHistory ? self::HISTORY_AUTHORITY_UNSUPPORTED_TERMINAL : self::HISTORY_AUTHORITY_MUTABLE_OPEN_FALLBACK),
            'history_unsupported_reason' => $isTerminalChildWithoutParentHistory
                ? self::UNSUPPORTED_TERMINAL_REASON
                : null,
            'parallel_group_path' => self::parallelGroupPathForSequence($run, $sequence),
        ];
    }

    public static function childCallIdForSequence(WorkflowRun $run, int $sequence): ?string
    {
        $resolutionEvent = self::resolutionEventForSequence($run, $sequence);
        $startedEvent = self::startedEventForSequence($run, $sequence);
        $scheduledEvent = self::scheduledEventForSequence($run, $sequence);
        $link = self::latestLinkForSequence($run, $sequence);

        return self::childCallIdFromPayload(
            is_array($resolutionEvent?->payload) ? $resolutionEvent->payload : null
        ) ?? self::childCallIdFromPayload(
            is_array($startedEvent?->payload) ? $startedEvent->payload : null
        ) ?? self::childCallIdFromPayload(
            is_array($scheduledEvent?->payload) ? $scheduledEvent->payload : null
        ) ?? self::legacyChildCallIdFromParentEventPayload(
            is_array($scheduledEvent?->payload) ? $scheduledEvent->payload : null
        ) ?? self::legacyChildCallIdFromParentEventPayload(
            is_array($startedEvent?->payload) ? $startedEvent->payload : null
        ) ?? $link?->id;
    }

    public static function childCallIdForRun(WorkflowRun $run): ?string
    {
        $startedEvent = self::workflowStartedEvent($run);
        $payload = $startedEvent?->payload;

        return self::childCallIdFromStartedPayload(is_array($payload) ? $payload : null, $run);
    }

    /**
     * @return array{
     *     parent_workflow_instance_id: string,
     *     parent_workflow_run_id: string,
     *     parent_sequence: int|null,
     *     child_call_id: string|null
     * }|null
     */
    public static function parentReferenceForRun(WorkflowRun $run): ?array
    {
        $startedEvent = self::workflowStartedEvent($run);
        $payload = $startedEvent?->payload;
        $payload = is_array($payload) ? $payload : null;
        $parentRunId = self::stringValue($payload['parent_workflow_run_id'] ?? null);

        if ($parentRunId === null) {
            return null;
        }

        return [
            'parent_workflow_instance_id' => self::stringValue(
                $payload['parent_workflow_instance_id'] ?? null
            ) ?? $run->workflow_instance_id,
            'parent_workflow_run_id' => $parentRunId,
            'parent_sequence' => self::intValue($payload['parent_sequence'] ?? null),
            'child_call_id' => self::childCallIdFromStartedPayload($payload, $run),
        ];
    }

    public static function continuedFromRunId(WorkflowRun $run): ?string
    {
        $payload = self::workflowStartedEvent($run)?->payload;

        if (! is_array($payload) || ($payload['recovery_kind'] ?? null) === 'redrive') {
            return null;
        }

        return self::stringValue($payload['continued_from_run_id'] ?? null);
    }

    public static function resolvedStatus(
        ?WorkflowHistoryEvent $resolutionEvent,
        ?WorkflowRun $childRun = null,
    ): ?RunStatus {
        $status = is_string($resolutionEvent?->payload['child_status'] ?? null)
            ? RunStatus::tryFrom($resolutionEvent->payload['child_status'])
            : null;

        if ($status instanceof RunStatus) {
            return $status;
        }

        $status = match ($resolutionEvent?->event_type) {
            HistoryEventType::ChildRunCompleted => RunStatus::Completed,
            HistoryEventType::ChildRunFailed => RunStatus::Failed,
            HistoryEventType::ChildRunCancelled => RunStatus::Cancelled,
            HistoryEventType::ChildRunTerminated => RunStatus::Terminated,
            default => null,
        };

        if ($status instanceof RunStatus) {
            return $status;
        }

        return match (self::terminalEventForRun($childRun)?->event_type) {
            HistoryEventType::WorkflowCompleted => RunStatus::Completed,
            HistoryEventType::WorkflowFailed => RunStatus::Failed,
            HistoryEventType::WorkflowCancelled => RunStatus::Cancelled,
            HistoryEventType::WorkflowTerminated => RunStatus::Terminated,
            default => $childRun?->status,
        };
    }

    public static function terminalFailureForRun(WorkflowRun $childRun): ?WorkflowFailure
    {
        if (self::resolvedStatus(null, $childRun) === RunStatus::Completed) {
            return null;
        }

        $failureId = self::terminalEventForRun($childRun)?->payload['failure_id'] ?? null;

        return $childRun->failures->first(
            static fn (WorkflowFailure $failure): bool => ! $failure->handled
                && ($failureId === null || $failure->id === $failureId)
        );
    }

    public static function outputForResolution(
        WorkflowHistoryEvent $resolutionEvent,
        ?WorkflowRun $childRun = null,
        ?WorkflowRun $parentRun = null,
    ): mixed {
        $parentRun ??= $resolutionEvent->run;
        $relatedId = self::stringValue($resolutionEvent->payload['child_workflow_run_id'] ?? null);
        if ($childRun === null && $relatedId !== null) {
            $childRun = self::loadRun($relatedId, $parentRun);
        }
        ExecutionTracing::linkChildOutcome($resolutionEvent, $childRun);
        $payload = $resolutionEvent->payload['output'] ?? null;

        if ($payload === null && $childRun !== null
            && RunPayloadProtection::version($parentRun) === null && RunPayloadProtection::version(
                $childRun
            ) === null) {
            $payload = self::outputPayloadForChildRun($childRun);
        }

        return RecordedPayload::read(
            $resolutionEvent,
            static fn (): mixed => self::unserializeOutputPayload(
                $payload,
                $childRun,
                self::stringValue($resolutionEvent->payload['payload_codec'] ?? null),
                $parentRun,
            ),
            $parentRun,
        );
    }

    public static function outputForChildRun(?WorkflowRun $childRun, ?WorkflowRun $parentRun = null): mixed
    {
        $terminalEvent = self::terminalEventForRun($childRun);

        return self::unserializeOutputPayload(
            self::outputPayloadForChildRun($childRun),
            $childRun,
            self::stringValue($terminalEvent?->payload['payload_codec'] ?? null),
            $parentRun,
        );
    }

    /**
     * @internal The child inherits the parent's protected namespace and wire version.
     */
    public static function assertProtectionMatchesParent(WorkflowRun $parentRun, WorkflowRun $childRun): void
    {
        $parentVersion = RunPayloadProtection::version($parentRun);
        $childVersion = RunPayloadProtection::version($childRun);
        if ($parentVersion === null && $childVersion === null) {
            return;
        }
        if ($parentVersion !== $childVersion || $parentRun->namespace !== $childRun->namespace) {
            throw new PayloadProtectionException('payload_protection_required');
        }
    }

    public static function exceptionForResolution(
        WorkflowHistoryEvent $resolutionEvent,
        ?WorkflowRun $childRun = null,
    ): Throwable {
        ExecutionTracing::linkChildOutcome($resolutionEvent, $childRun);
        $payload = self::exceptionPayload(
            is_array($resolutionEvent->payload['exception'] ?? null) ? $resolutionEvent->payload['exception'] : null,
            $childRun,
        );

        $parentMessage = self::parentPerspectiveMessage($resolutionEvent, $childRun);

        if ($parentMessage !== null) {
            $payload = is_array($payload) ? $payload : [];
            $payload['message'] = $parentMessage;
        }

        $fallbackClass = self::stringValue($resolutionEvent->payload['exception_class'] ?? null)
            ?? self::stringValue(self::terminalEventForRun($childRun)?->payload['exception_class'] ?? null)
            ?? self::failureRow($childRun)?->exception_class
            ?? RuntimeException::class;
        $fallbackMessage = $parentMessage
            ?? self::stringValue($resolutionEvent->payload['message'] ?? null)
            ?? self::stringValue(self::terminalEventForRun($childRun)?->payload['message'] ?? null)
            ?? self::failureRow($childRun)?->message
            ?? sprintf(
                'Child workflow %s closed as %s.',
                $childRun?->id ?? 'unknown',
                self::resolvedStatus($resolutionEvent, $childRun)?->value ?? 'unknown',
            );
        $fallbackCode = self::intValue($resolutionEvent->payload['code'] ?? null)
            ?? self::intValue(self::terminalEventForRun($childRun)?->payload['code'] ?? null)
            ?? 0;

        return FailureFactory::restoreForReplay($payload ?? [], $fallbackClass, $fallbackMessage, $fallbackCode);
    }

    public static function exceptionForChildRun(?WorkflowRun $childRun): Throwable
    {
        $terminalEvent = self::terminalEventForRun($childRun);

        if ($terminalEvent instanceof WorkflowHistoryEvent && in_array($terminalEvent->event_type, [
            HistoryEventType::WorkflowFailed,
            HistoryEventType::WorkflowCancelled,
            HistoryEventType::WorkflowTerminated,
        ], true)) {
            return self::exceptionForResolution($terminalEvent, $childRun);
        }

        return FailureFactory::restoreForReplay(
            [],
            self::failureRow($childRun)?->exception_class ?? RuntimeException::class,
            self::failureRow($childRun)?->message ?? sprintf(
                'Child workflow %s closed as %s.',
                $childRun?->id ?? 'unknown',
                $childRun?->status?->value ?? 'unknown',
            ),
            0,
        );
    }

    public static function terminalEventForRun(?WorkflowRun $childRun): ?WorkflowHistoryEvent
    {
        if (! $childRun instanceof WorkflowRun) {
            return null;
        }

        $terminalTypes = [
            HistoryEventType::WorkflowCompleted,
            HistoryEventType::WorkflowFailed,
            HistoryEventType::WorkflowCancelled,
            HistoryEventType::WorkflowTerminated,
        ];

        if (! $childRun->relationLoaded('historyEvents')) {
            // A related run's outcome is one terminal event; reading its whole
            // history here would make every parent pass cost each child's history.
            /** @var WorkflowHistoryEvent|null $event */
            $event = $childRun->historyEvents()
                ->whereIn('event_type', array_map(
                    static fn (HistoryEventType $type): string => $type->value,
                    $terminalTypes,
                ))
                ->reorder()
                ->orderByDesc('sequence')
                ->first();

            return $event;
        }

        /** @var WorkflowHistoryEvent|null $event */
        $event = $childRun->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, $terminalTypes, true)
            )
            ->sortByDesc('sequence')
            ->first();

        return $event;
    }

    private static function afterAuthoritativeCommit(callable $projection): void
    {
        if (ConfiguredV2Models::connection()->transactionLevel() > 0) {
            // The projection writes one child-call row after commit, outside
            // the completion's meter: charge it now, before any write (#1116).
            HistoryTransactionMeter::current()?->chargeCompletionRows(1);
            TaskDispatcher::afterCommitWrite(ConfiguredV2Models::connection(), static fn () => $projection());

            return;
        }

        try {
            $projection();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * For cancelled/terminated child runs, the child-side message is just
     * "Workflow cancelled." or "Workflow cancelled: <reason>" — boring or
     * missing context from the parent's point of view. Build a parent-
     * perspective message that names the child run and preserves any reason
     * the canceller supplied. Failed children still surface the user-thrown
     * exception message verbatim, so we leave that path alone.
     */
    private static function parentPerspectiveMessage(
        WorkflowHistoryEvent $resolutionEvent,
        ?WorkflowRun $childRun,
    ): ?string {
        $resolvedStatus = self::resolvedStatus($resolutionEvent, $childRun);

        if ($resolvedStatus !== RunStatus::Cancelled && $resolvedStatus !== RunStatus::Terminated) {
            return null;
        }

        $childIdentity = self::stringValue($resolutionEvent->payload['child_workflow_run_id'] ?? null)
            ?? $childRun?->id
            ?? 'unknown';
        $statusLabel = $resolvedStatus->value;
        $reason = self::stringValue(self::terminalEventForRun($childRun)?->payload['reason'] ?? null);

        if ($reason !== null) {
            return sprintf('Child workflow %s closed as %s: %s', $childIdentity, $statusLabel, $reason);
        }

        return sprintf('Child workflow %s closed as %s.', $childIdentity, $statusLabel);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function childCallIdFromStartedPayload(?array $payload, WorkflowRun $origin): ?string
    {
        $callId = self::childCallIdFromPayload($payload)
            ?? self::legacyChildCallIdFromStartedWorkflowPayload($payload);
        if ($callId !== null) {
            return $callId;
        }

        $parentRunId = self::stringValue($payload['parent_workflow_run_id'] ?? null);
        $parentSequence = self::intValue($payload['parent_sequence'] ?? null);
        if ($parentRunId === null || $parentSequence === null) {
            return null;
        }

        $parentRun = self::loadRun($parentRunId, $origin);

        return $parentRun instanceof WorkflowRun ? self::childCallIdForSequence($parentRun, $parentSequence) : null;
    }

    private static function workflowStartedEvent(WorkflowRun $run): ?WorkflowHistoryEvent
    {
        if (! $run->relationLoaded('historyEvents')
            && $run->historyEvents()
                ->getRelated()::class === WorkflowHistoryEvent::class) {
            // Parent lookup needs the start event, not another hydrated copy of
            // an entire completed history. Loaded/custom models keep their hooks.
            /** @var WorkflowHistoryEvent|null $event */
            $event = $run->historyEvents()
                ->where('event_type', HistoryEventType::WorkflowStarted)->first();

            return $event;
        }
        $run->loadMissing('historyEvents');

        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::WorkflowStarted
        );

        return $event;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function childCallIdFromPayload(?array $payload): ?string
    {
        return self::stringValue($payload['child_call_id'] ?? null);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function legacyChildCallIdFromParentEventPayload(?array $payload): ?string
    {
        return self::stringValue($payload['workflow_link_id'] ?? null);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function legacyChildCallIdFromStartedWorkflowPayload(?array $payload): ?string
    {
        if (! is_array($payload)) {
            return null;
        }

        if (! is_string($payload['parent_workflow_run_id'] ?? null) || is_string(
            $payload['continued_from_run_id'] ?? null
        )) {
            return null;
        }

        return self::stringValue($payload['workflow_link_id'] ?? null);
    }

    private static function outputPayloadForChildRun(?WorkflowRun $childRun): mixed
    {
        if (! $childRun instanceof WorkflowRun) {
            return null;
        }

        $terminalOutput = self::terminalEventForRun($childRun)?->payload['output'] ?? null;

        return $terminalOutput ?? self::stringValue($childRun->output);
    }

    private static function unserializeOutputPayload(
        mixed $payload,
        ?WorkflowRun $childRun,
        ?string $payloadCodec = null,
        ?WorkflowRun $parentRun = null,
    ): mixed {
        if ($parentRun !== null && $childRun !== null) {
            self::assertProtectionMatchesParent($parentRun, $childRun);
        }
        $version = RunPayloadProtection::version($childRun) ?? RunPayloadProtection::version($parentRun);
        if ($version !== null) {
            $namespace = $childRun?->namespace ?? $parentRun?->namespace;
            $codec = $childRun?->payload_codec ?? $parentRun?->payload_codec ?? 'avro';
            if ($payloadCodec !== null && $payloadCodec !== $codec) {
                throw new PayloadProtectionException('payload_envelope_unsupported');
            }

            return RunPayloadProtection::open(
                $version,
                $namespace,
                $codec,
                'workflow_result',
                ExternalPayloads::payloadBlob($payload, $codec, $namespace)
                    ?? throw new PayloadProtectionException('payload_protection_required'),
            );
        }
        if ($payload === null) {
            return null;
        }

        $codec = self::outputPayloadCodec($payload, $childRun, $payloadCodec);
        $serialized = ExternalPayloads::payloadBlob(
            $payload,
            $codec,
            is_string($childRun?->namespace) ? $childRun->namespace : null,
        );

        if ($serialized === null) {
            return null;
        }

        return $codec !== null
            ? Serializer::unserializeWithCodec($codec, $serialized)
            : Serializer::unserializeWithCodec('avro', $serialized);
    }

    private static function outputPayloadCodec(
        mixed $payload,
        ?WorkflowRun $childRun,
        ?string $payloadCodec = null,
    ): ?string {
        if ($payloadCodec !== null && $payloadCodec !== '') {
            return $payloadCodec;
        }

        if (is_array($payload) && is_string($payload['codec'] ?? null) && $payload['codec'] !== '') {
            return $payload['codec'];
        }

        if (is_string($payload) && ExternalPayloads::isStoredReference($payload)) {
            $envelope = ExternalPayloads::storedEnvelope($payload);

            return self::stringValue($envelope['codec'] ?? null);
        }

        return $childRun?->outputPayloadCodec();
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>|null
     */
    private static function exceptionPayload(?array $payload, ?WorkflowRun $childRun): ?array
    {
        if ($payload !== null) {
            return $payload;
        }

        $terminalEvent = self::terminalEventForRun($childRun);

        if (is_array($terminalEvent?->payload['exception'] ?? null)) {
            return $terminalEvent->payload['exception'];
        }

        $failure = self::failureRow($childRun);

        if (! $failure instanceof WorkflowFailure) {
            return null;
        }

        return [
            'class' => $failure->exception_class,
            'message' => $failure->message,
        ];
    }

    private static function failureRow(?WorkflowRun $childRun): ?WorkflowFailure
    {
        if (! $childRun instanceof WorkflowRun) {
            return null;
        }

        $childRun->loadMissing('failures');

        /** @var WorkflowFailure|null $failure */
        $failure = $childRun->failures->first();

        return $failure;
    }

    private static function failureReferenceForRun(WorkflowRun $run): ?string
    {
        $failure = self::failureRow($run);

        return $failure instanceof WorkflowFailure ? (string) $failure->id : null;
    }

    private static function openChildCallForSequence(WorkflowRun $parentRun, int $sequence): ?WorkflowChildCall
    {
        /** @var WorkflowChildCall|null $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('sequence', $sequence)
            ->whereIn('status', [ChildCallStatus::Scheduled->value, ChildCallStatus::Started->value])
            ->first();

        return $childCall;
    }

    private static function loadRun(?string $runId, ?WorkflowRun $origin): ?WorkflowRun
    {
        if ($runId === null || $origin === null) {
            return null;
        }

        $loaded = self::eagerLoadedChildRun($origin, $runId);

        if ($loaded instanceof WorkflowRun) {
            return ImportedLineageReferences::allows($origin, $loaded) ? $loaded : null;
        }

        return ImportedLineageReferences::resolve($origin, $runId, ['summary', 'instance', 'failures']);
    }

    /**
     * A child run the caller eager-loaded with the origin's child links, so a
     * projection over a wide fan-out reads each sibling once instead of once
     * per lookup (#892). Only a run loaded together with its summary counts:
     * that marks a batch load taken for this read, not a lazily cached model.
     */
    private static function eagerLoadedChildRun(WorkflowRun $origin, string $runId): ?WorkflowRun
    {
        if (! $origin->relationLoaded('childLinks')) {
            return null;
        }

        $linksByRunId = HistoryEventIndex::remember(
            $origin->childLinks,
            'child-workflow-links-by-run',
            static function (Collection $links): array {
                $indexed = [];
                foreach ($links as $link) {
                    if ($link instanceof WorkflowLink) {
                        $indexed[$link->child_workflow_run_id][] = $link;
                    }
                }

                return $indexed;
            },
        );
        foreach ($linksByRunId[$runId] ?? [] as $link) {
            if ($link->child_workflow_run_id !== $runId || ! $link->relationLoaded('childRun')) {
                continue;
            }

            $childRun = $link->childRun;

            if (! $childRun instanceof WorkflowRun
                || $childRun->id !== $runId
                || ! $childRun->relationLoaded('summary')) {
                continue;
            }

            $childRun->loadMissing(['instance', 'failures']);

            return $childRun;
        }

        return null;
    }

    private static function loadCurrentRunForInstance(string $instanceId, WorkflowRun $origin): ?WorkflowRun
    {
        /** @var \Workflow\V2\Models\WorkflowInstance|null $instance */
        $instance = ConfiguredV2Models::query('instance_model', \Workflow\V2\Models\WorkflowInstance::class)
            ->where('namespace', $origin->namespace)
            ->find($instanceId);

        if ($instance === null) {
            return null;
        }

        $run = CurrentRunResolver::forInstance($instance, ['summary', 'failures']);

        return $run instanceof WorkflowRun && ImportedLineageReferences::allows($origin, $run) ? $run : null;
    }

    private static function followContinuedRun(?WorkflowRun $childRun): ?WorkflowRun
    {
        $visited = [];

        while ($childRun instanceof WorkflowRun) {
            $childRun->loadMissing('instance');

            if ($childRun->closed_reason !== 'continued') {
                return $childRun;
            }

            $currentRun = CurrentRunResolver::forRun($childRun, ['summary', 'failures']);

            if (! $currentRun instanceof WorkflowRun || $currentRun->id === $childRun->id || isset($visited[$childRun->id])) {
                return $childRun;
            }
            if ($currentRun->namespace !== $childRun->namespace
                || $currentRun->workflow_instance_id !== $childRun->workflow_instance_id) {
                return $childRun;
            }

            $visited[$childRun->id] = true;
            $childRun = $currentRun;
        }

        return $childRun;
    }

    /**
     * The first scheduled or resolution event for one child-call sequence in
     * history order. A child projection looks up every fan-out member, so the
     * loaded history is indexed as far as each lookup needs instead of
     * scanned per member (#1203, #1231).
     *
     * @param 'scheduled'|'resolution' $kind
     */
    private static function firstChildEventForSequence(WorkflowRun $run, string $kind, int $sequence): mixed
    {
        $types = $kind === 'scheduled'
            ? [HistoryEventType::ChildWorkflowScheduled]
            : self::resolutionEventTypes();

        return HistoryEventIndex::find(
            $run->historyEvents,
            "child-run-{$kind}-event-by-sequence",
            $sequence,
            static function (mixed $event) use ($types): array {
                if (! $event instanceof WorkflowHistoryEvent || ! in_array($event->event_type, $types, true)) {
                    return [];
                }

                $eventSequence = $event->payload['sequence'] ?? null;

                return is_int($eventSequence) ? [
                    $eventSequence => $event,
                ] : [];
            },
        );
    }

    /**
     * The started event with the highest history sequence per child-call
     * sequence, indexed once per loaded history (#1203, #1231).
     *
     * @return array<int, WorkflowHistoryEvent>
     */
    private static function startedEventsBySequence(WorkflowRun $run): array
    {
        return HistoryEventIndex::remember(
            $run->historyEvents,
            'child-run-started-event-by-sequence',
            static function (Collection $events): array {
                $index = [];

                foreach ($events as $event) {
                    if (! $event instanceof WorkflowHistoryEvent
                        || $event->event_type !== HistoryEventType::ChildRunStarted) {
                        continue;
                    }

                    $sequence = $event->payload['sequence'] ?? null;

                    if (! is_int($sequence)) {
                        continue;
                    }

                    $existing = $index[$sequence] ?? null;

                    if ($existing === null || $event->sequence > $existing->sequence) {
                        $index[$sequence] = $event;
                    }
                }

                return $index;
            },
        );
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
}
