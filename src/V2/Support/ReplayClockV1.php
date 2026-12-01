<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Workflow\V2\Models\WorkflowHistoryEvent;

/** @internal Reads portable time from qualified consumed history boundaries. */
final class ReplayClockV1
{
    public static function recordedTime(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || preg_match(
            '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/',
            $value,
        ) !== 1) {
            return null;
        }

        $format = str_contains($value, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
        $time = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        return $time instanceof DateTimeImmutable && $errors === false ? CarbonImmutable::instance($time) : null;
    }

    /**
     * @param iterable<WorkflowHistoryEvent|array<string, mixed>> $history
     * @param array<string, mixed> $winner Validated selection evidence.
     */
    public static function selectionDecisionTime(iterable $history, array $winner): ?CarbonInterface
    {
        $decision = null;
        $resolutionSeen = false;
        $starts = [];
        $redriven = false;

        foreach ($history as $event) {
            $type = $event instanceof WorkflowHistoryEvent
                ? $event->event_type->value
                : ($event['event_type'] ?? $event['type'] ?? null);
            if ($type === $winner['resolution_event_type']
                && ($event instanceof WorkflowHistoryEvent ? $event->id : ($event['id'] ?? null))
                    === $winner['resolution_event_id']) {
                if ($resolutionSeen) {
                    return null;
                }
                $resolutionSeen = true;
            }
            if (! in_array($type, ['WorkflowStarted', 'StartAccepted', 'SelectionResolved'], true)) {
                continue;
            }
            $payload = $event instanceof WorkflowHistoryEvent ? $event->payload : ($event['payload'] ?? null);
            $payload = is_array($payload) ? $payload : [];
            if ($type === 'WorkflowStarted') {
                $starts[] = $payload;
                $redriven = $redriven || ($payload['recovery_kind'] ?? null) === 'redrive'
                    || isset($payload['replayed_started_at']) || isset($payload['resume_step_sequence']);
            } elseif ($type === 'StartAccepted' && ($payload['outcome'] ?? null) === 'redriven') {
                $redriven = true;
            }

            if ($type === 'SelectionResolved'
                && ($payload['selection_group_id'] ?? null) === $winner['selection_group_id']) {
                if ($decision !== null || ! $resolutionSeen
                    || array_key_exists('reused_recorded_at', $payload)
                    || array_key_exists('reused_from_run_id', $payload)) {
                    return null;
                }
                $decision = $event;
            }
        }

        if ($decision === null || ($redriven && ! self::freshSelection(
            $starts,
            $winner['selection_group_base_sequence']
        ))) {
            return null;
        }

        if ($decision instanceof WorkflowHistoryEvent) {
            // The legacy SQL timestamp has no offset. Only its companion UTC
            // value can supply an unambiguous portable clock.
            $utc = $decision->getAttributes()['recorded_at_utc'] ?? null;

            return self::recordedTime(is_string($utc) ? str_replace(' ', 'T', $utc) . 'Z' : null);
        }

        return self::recordedTime(array_key_exists('timestamp', $decision)
            ? $decision['timestamp']
            : ($decision['recorded_at'] ?? null));
    }

    /**
     * @param array<int, CarbonInterface|null> $members Indexed by authored member offset.
     */
    public static function latestGroupMember(array $members): ?CarbonInterface
    {
        ksort($members, SORT_NUMERIC);
        $selected = null;
        $latest = null;
        foreach ($members as $recordedAt) {
            $millisecond = self::milliseconds($recordedAt);
            if ($millisecond === null) {
                return null;
            }
            if ($latest === null || $millisecond > $latest) {
                $latest = $millisecond;
                $selected = $recordedAt;
            }
        }

        return $selected;
    }

    /**
     * @param list<array<string, mixed>> $starts
     */
    private static function freshSelection(array $starts, mixed $baseSequence): bool
    {
        $resume = $starts[0]['resume_step_sequence'] ?? null;

        return count($starts) === 1
            && ($starts[0]['recovery_kind'] ?? null) === 'redrive'
            && self::recordedTime($starts[0]['replayed_started_at'] ?? null) !== null
            && is_int($resume) && $resume > 0
            && is_int($baseSequence) && $baseSequence >= $resume;
    }

    private static function milliseconds(?CarbonInterface $time): ?int
    {
        if ($time === null) {
            return null;
        }

        $seconds = filter_var($time->format('U'), FILTER_VALIDATE_INT);
        $micros = (int) $time->format('u');
        $firstSecond = intdiv(PHP_INT_MIN, 1_000_000) - 1;
        $lastSecond = intdiv(PHP_INT_MAX, 1_000_000);
        if ($seconds === false || $seconds < $firstSecond || $seconds > $lastSecond
            || ($seconds === $firstSecond && $micros < 1_000_000 + (PHP_INT_MIN % 1_000_000))
            || ($seconds === $lastSecond && $micros > PHP_INT_MAX % 1_000_000)) {
            return null;
        }

        // A timestamp's seconds are floored and its fractional microseconds
        // are nonnegative, even before 1970. Halfway instants round away from zero.
        $fraction = $micros % 1_000;
        $roundUp = $fraction > 500 || ($fraction === 500 && $seconds >= 0);

        return $seconds * 1_000 + intdiv($micros, 1_000) + (int) $roundUp;
    }
}
