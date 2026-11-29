<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;

final class TimerCancellation
{
    /**
     * @param array<string, mixed>|null $cancellationScope
     * @param array<string, mixed>|null $parallelGroupCancellation
     * @param list<array<string, mixed>>|null $parallelGroupPath
     */
    public static function record(
        WorkflowRun $run,
        WorkflowTimer $timer,
        WorkflowTask|string|null $task = null,
        WorkflowCommand|string|null $command = null,
        ?CarbonInterface $cancelledAt = null,
        ?array $cancellationScope = null,
        ?TerminalCancellationHistory $terminalHistory = null,
        ?array $parallelGroupCancellation = null,
        ?array $parallelGroupPath = null,
    ): WorkflowHistoryEvent {
        $terminalHistory?->assertRun($run);
        if ($terminalHistory === null) {
            $run->loadMissing('historyEvents');
        }

        $existing = $terminalHistory !== null ? $terminalHistory->cancelledTimer($timer->id) : $run->historyEvents
            ->first(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerCancelled
                && ($event->payload['timer_id'] ?? null) === $timer->id
            );

        if ($existing instanceof WorkflowHistoryEvent) {
            return $existing;
        }

        $scheduledPayload = $terminalHistory !== null
            ? $terminalHistory->scheduledTimer($timer->id)
            : self::scheduledPayload($run, $timer->id);
        $cancelledAt ??= now();

        $event = WorkflowHistoryEvent::recordCancellation($run, HistoryEventType::TimerCancelled, array_filter([
            'timer_id' => $timer->id,
            'sequence' => self::intValue($scheduledPayload['sequence'] ?? null) ?? $timer->sequence,
            'delay_seconds' => self::intValue($scheduledPayload['delay_seconds'] ?? null) ?? $timer->delay_seconds,
            'fire_at' => self::stringValue($scheduledPayload['fire_at'] ?? null) ?? $timer->fire_at?->toJSON(),
            'timer_kind' => self::stringValue($scheduledPayload['timer_kind'] ?? null),
            'condition_wait_id' => self::stringValue($scheduledPayload['condition_wait_id'] ?? null),
            'condition_wait_occurrence_id' => self::stringValue(
                $scheduledPayload['condition_wait_occurrence_id'] ?? null
            ),
            'condition_key' => self::stringValue($scheduledPayload['condition_key'] ?? null),
            'condition_definition_fingerprint' => self::stringValue(
                $scheduledPayload['condition_definition_fingerprint'] ?? null
            ),
            'signal_wait_id' => self::stringValue($scheduledPayload['signal_wait_id'] ?? null),
            'signal_name' => self::stringValue($scheduledPayload['signal_name'] ?? null),
            'cancelled_at' => $cancelledAt->toJSON(),
            'cancellation_scope' => $cancellationScope,
            'parallel_group_cancellation' => $parallelGroupCancellation,
            ...ParallelChildGroup::payloadForPath(
                $parallelGroupPath ?? ParallelChildGroup::metadataPathFromPayload($scheduledPayload),
            ),
        ], static fn (mixed $value): bool => $value !== null), $task, $command, $terminalHistory);

        if ($run->relationLoaded('historyEvents')) {
            $run->historyEvents->push($event);
        }
        $terminalHistory?->rememberTimer($timer->id, $event);

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    private static function scheduledPayload(WorkflowRun $run, string $timerId): array
    {
        /** @var WorkflowHistoryEvent|null $event */
        $event = $run->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::TimerScheduled
                && ($event->payload['timer_id'] ?? null) === $timerId
            )
            ->sortByDesc('sequence')
            ->first();

        return is_array($event?->payload) ? $event->payload : [];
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

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }
}
