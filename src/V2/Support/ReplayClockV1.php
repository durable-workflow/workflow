<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;

/** @internal Selects a portable clock from the recorded members of a consumed group. */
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
