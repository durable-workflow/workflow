<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowUpdate;

final class WorkflowTaskPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function forUpdate(WorkflowUpdate $update): array
    {
        return array_filter([
            'workflow_wait_kind' => 'update',
            'open_wait_id' => sprintf('update:%s', $update->id),
            'resume_source_kind' => 'workflow_update',
            'resume_source_id' => $update->id,
            'workflow_update_id' => $update->id,
            'workflow_command_id' => $update->workflow_command_id,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forSignal(WorkflowSignal $signal, ?CarbonInterface $taskCreatedAt = null): array
    {
        return array_filter([
            'workflow_wait_kind' => 'signal',
            'open_wait_id' => sprintf('signal-application:%s', $signal->id),
            'resume_source_kind' => 'workflow_signal',
            'resume_source_id' => $signal->id,
            'workflow_signal_id' => $signal->id,
            'signal_name' => $signal->signal_name,
            'signal_wait_id' => $signal->signal_wait_id,
            'workflow_command_id' => $signal->workflow_command_id,
            ConditionWaitResolutionClock::CLOCK_FIELD => $taskCreatedAt === null
                ? null
                : ConditionWaitResolutionClock::at($taskCreatedAt),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forChildResolution(WorkflowHistoryEvent $event): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $sequence = self::intValue($payload['sequence'] ?? null);
        $childCallId = self::nonEmptyString($payload['child_call_id'] ?? null)
            ?? self::nonEmptyString($payload['workflow_link_id'] ?? null);
        $childRunId = self::nonEmptyString($payload['child_workflow_run_id'] ?? null);
        $openWaitId = $childCallId === null
            ? ($sequence === null ? null : sprintf('child:%d', $sequence))
            : sprintf('child:%s', $childCallId);

        return array_filter([
            'workflow_wait_kind' => 'child',
            'open_wait_id' => $openWaitId,
            'resume_source_kind' => 'child_workflow_run',
            'resume_source_id' => $childRunId,
            'workflow_history_event_id' => $event->id,
            'child_call_id' => $childCallId,
            'child_workflow_run_id' => $childRunId,
            'workflow_sequence' => $sequence,
            'workflow_event_type' => $event->event_type?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Use the initial run in ChildRunStarted, including after a child retries
     * or continues as new. A start turn never represents a resolved wait.
     *
     * @return array<string, mixed>
     */
    public static function forChildStart(WorkflowHistoryEvent $event): array
    {
        $payload = $event->payload;

        return [
            'workflow_wait_kind' => 'child_started',
            'child_call_id' => $payload['child_call_id'],
            'child_workflow_run_id' => $payload['child_workflow_run_id'],
            'resume_source_kind' => 'child_workflow_run',
            'resume_source_id' => $payload['child_workflow_run_id'],
            'workflow_sequence' => $payload['sequence'],
            'workflow_event_type' => HistoryEventType::ChildRunStarted->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function forActivityResolution(WorkflowHistoryEvent $event): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $sequence = self::intValue($payload['sequence'] ?? null);
        $activityExecutionId = self::nonEmptyString($payload['activity_execution_id'] ?? null);
        $activityAttemptId = self::nonEmptyString($payload['activity_attempt_id'] ?? null);
        $activityType = self::nonEmptyString($payload['activity_type'] ?? null)
            ?? self::nonEmptyString($payload['activity_class'] ?? null);
        $openWaitId = $activityExecutionId === null
            ? ($sequence === null ? null : sprintf('activity:%d', $sequence))
            : sprintf('activity:%s', $activityExecutionId);

        return array_filter([
            'workflow_wait_kind' => 'activity',
            'open_wait_id' => $openWaitId,
            'resume_source_kind' => 'activity_execution',
            'resume_source_id' => $activityExecutionId,
            'activity_execution_id' => $activityExecutionId,
            'activity_attempt_id' => $activityAttemptId,
            'activity_type' => $activityType,
            'workflow_sequence' => $sequence,
            'workflow_event_type' => $event->event_type?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The sender's turn after a durable signal-external outcome (.github#223).
     *
     * @return array<string, mixed>
     */
    public static function forExternalSignal(WorkflowHistoryEvent $event): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $sequence = self::intValue($payload['sequence'] ?? null);

        return array_filter([
            'workflow_wait_kind' => 'external_signal',
            'open_wait_id' => $sequence === null ? null : sprintf('external-signal:%d', $sequence),
            'resume_source_kind' => 'external_signal',
            'workflow_sequence' => $sequence,
            'workflow_event_type' => $event->event_type?->value,
            'signal_name' => self::nonEmptyString($payload['signal_name'] ?? null),
            'target_workflow_instance_id' => self::nonEmptyString($payload['target_workflow_instance_id'] ?? null),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The one delayed task that re-attempts a pending durable signal-external
     * delivery. Its attempt and failure counts survive each re-attempt.
     *
     * @return array<string, mixed>
     */
    public static function forExternalSignalDelivery(WorkflowHistoryEvent $request): array
    {
        return [
            ...self::forExternalSignal($request),
            'external_signal_delivery' => true,
            'external_signal_delivery_attempt' => 0,
            'external_signal_delivery_failures' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function forConditionResolution(WorkflowHistoryEvent $event): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $waitId = self::nonEmptyString($payload['condition_wait_id'] ?? null);

        return array_filter([
            'workflow_wait_kind' => 'condition',
            'open_wait_id' => $waitId,
            'resume_source_kind' => 'condition_resolution',
            'resume_source_id' => $event->id,
            'condition_wait_id' => $waitId,
            'condition_wait_occurrence_id' => self::nonEmptyString($payload['condition_wait_occurrence_id'] ?? null),
            'workflow_sequence' => self::intValue($payload['sequence'] ?? null),
            'workflow_event_type' => $event->event_type?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forTimerResolution(WorkflowHistoryEvent $event): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];
        $sequence = self::intValue($payload['sequence'] ?? null);
        $timerId = self::nonEmptyString($payload['timer_id'] ?? null);
        $timerKind = self::nonEmptyString($payload['timer_kind'] ?? null);
        $conditionWaitId = self::nonEmptyString($payload['condition_wait_id'] ?? null);
        $conditionWaitOccurrenceId = self::nonEmptyString($payload['condition_wait_occurrence_id'] ?? null);
        $signalWaitId = self::nonEmptyString($payload['signal_wait_id'] ?? null);
        $workflowWaitKind = match ($timerKind) {
            'condition_timeout' => 'condition',
            'signal_timeout' => 'signal',
            default => 'timer',
        };
        $openWaitId = match ($workflowWaitKind) {
            'condition' => $conditionWaitId,
            'signal' => $signalWaitId,
            default => $timerId === null
                ? ($sequence === null ? null : sprintf('timer:%d', $sequence))
                : sprintf('timer:%s', $timerId),
        };

        return array_filter([
            'workflow_wait_kind' => $workflowWaitKind,
            'open_wait_id' => $openWaitId,
            'resume_source_kind' => $timerId === null ? null : 'timer',
            'resume_source_id' => $timerId,
            'timer_id' => $timerId,
            'timer_kind' => $timerKind,
            'condition_wait_id' => $conditionWaitId,
            'condition_wait_occurrence_id' => $conditionWaitOccurrenceId,
            'condition_key' => self::nonEmptyString($payload['condition_key'] ?? null),
            'condition_definition_fingerprint' => self::nonEmptyString(
                $payload['condition_definition_fingerprint'] ?? null
            ),
            'signal_wait_id' => $signalWaitId,
            'signal_name' => self::nonEmptyString($payload['signal_name'] ?? null),
            'workflow_sequence' => $sequence,
            'workflow_event_type' => $event->event_type?->value,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function forMissingWorkflowTask(WorkflowRunSummary $summary): array
    {
        if ($summary->wait_kind === 'update') {
            return self::forMissingUpdateTask($summary);
        }

        if ($summary->wait_kind === 'signal') {
            return self::forMissingSignalTask($summary);
        }

        if ($summary->wait_kind === 'child') {
            return self::forMissingChildTask($summary);
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function forMissingUpdateTask(WorkflowRunSummary $summary): array
    {
        $resumeSourceId = self::nonEmptyString($summary->resume_source_id);
        $update = $summary->resume_source_kind === 'workflow_update' && $resumeSourceId !== null
            ? WorkflowUpdate::query()->find($resumeSourceId)
            : null;

        if ($update instanceof WorkflowUpdate) {
            return self::forUpdate($update);
        }

        return array_filter([
            'workflow_wait_kind' => 'update',
            'open_wait_id' => self::nonEmptyString($summary->open_wait_id),
            'resume_source_kind' => self::nonEmptyString($summary->resume_source_kind),
            'resume_source_id' => $resumeSourceId,
            'workflow_update_id' => $summary->resume_source_kind === 'workflow_update' ? $resumeSourceId : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function forMissingSignalTask(WorkflowRunSummary $summary): array
    {
        $resumeSourceId = self::nonEmptyString($summary->resume_source_id);
        $signal = $summary->resume_source_kind === 'workflow_signal' && $resumeSourceId !== null
            ? WorkflowSignal::query()->find($resumeSourceId)
            : null;

        if ($signal instanceof WorkflowSignal) {
            return self::forSignal($signal);
        }

        return array_filter([
            'workflow_wait_kind' => 'signal',
            'open_wait_id' => self::nonEmptyString($summary->open_wait_id),
            'resume_source_kind' => self::nonEmptyString($summary->resume_source_kind),
            'resume_source_id' => $resumeSourceId,
            'workflow_signal_id' => $summary->resume_source_kind === 'workflow_signal' ? $resumeSourceId : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function forMissingChildTask(WorkflowRunSummary $summary): array
    {
        $resumeSourceId = self::nonEmptyString($summary->resume_source_id);
        $openWaitId = self::nonEmptyString($summary->open_wait_id);
        $childCallId = $openWaitId !== null && str_starts_with($openWaitId, 'child:')
            ? substr($openWaitId, 6)
            : null;

        return array_filter([
            'workflow_wait_kind' => 'child',
            'open_wait_id' => $openWaitId,
            'resume_source_kind' => 'child_workflow_run',
            'resume_source_id' => $resumeSourceId,
            'child_call_id' => self::nonEmptyString($childCallId),
            'child_workflow_run_id' => $resumeSourceId,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value)
            ? (int) $value
            : null;
    }
}
