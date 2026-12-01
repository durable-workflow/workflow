<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use InvalidArgumentException;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\AvroMapValue;

/** @internal Closed, bounded form of CommandIntent for an activity effect. */
final class ActivityEffectIntent
{
    private const MAX_DEPTH = 16;

    private const MAX_VALUES = 1_024;

    private const MAX_BYTES = 128 * 1024;

    public static function digest(mixed $intent): string
    {
        $values = 0;
        $bytes = 0;
        self::validate($intent, 1, $values, $bytes);

        $canonical = CommandIntent::canonical($intent);
        if (strlen($canonical) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Activity effect intent exceeds the canonical byte limit.');
        }

        return hash('sha256', $canonical);
    }

    private static function validate(mixed $value, int $depth, int &$values, int &$bytes): void
    {
        if ($depth > self::MAX_DEPTH || ++$values > self::MAX_VALUES) {
            throw new InvalidArgumentException('Activity effect intent exceeds the depth or value limit.');
        }
        if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return;
        }
        if (is_string($value)) {
            self::addBytes($value, $bytes);
            self::assertUtf8($value);
            return;
        }
        if ($value instanceof AvroBinaryValue) {
            self::addBytes($value->bytes, $bytes);
            return;
        }
        if (is_array($value) && count($value) <= self::MAX_VALUES && array_is_list($value)) {
            foreach ($value as $member) {
                self::validate($member, $depth + 1, $values, $bytes);
            }
            return;
        }
        if ($value instanceof AvroMapValue && count($value->pairs) <= self::MAX_VALUES) {
            $keys = [];
            foreach ($value->pairs as [$key, $member]) {
                self::addBytes($key, $bytes);
                self::assertUtf8($key);
                if ($key === CommandIntent::PROTECTED_INTENT_KEY || isset($keys['k' . $key])) {
                    throw new InvalidArgumentException('Activity effect intent has a reserved or duplicate map key.');
                }
                $keys['k' . $key] = true;
                self::validate($member, $depth + 1, $values, $bytes);
            }
            return;
        }

        throw new InvalidArgumentException('Activity effect intent contains an unsupported value.');
    }

    private static function addBytes(string $value, int &$bytes): void
    {
        $bytes += strlen($value);
        if ($bytes > self::MAX_BYTES) {
            throw new InvalidArgumentException('Activity effect intent exceeds the canonical byte limit.');
        }
    }

    private static function assertUtf8(string $value): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Activity effect intent strings and map keys must be UTF-8.');
        }
    }
}
