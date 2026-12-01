<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\AvroMapValue;
use Workflow\V2\Support\ActivityEffectIntent;

final class ActivityEffectIntentTest extends TestCase
{
    public function testCanonicalIntentKeepsMapOrderIndependentAndTypesDistinct(): void
    {
        $map = AvroMapValue::fromPairs([['b', 1], ['a', 2]]);
        $reordered = AvroMapValue::fromPairs([['a', 2], ['b', 1]]);
        self::assertSame(ActivityEffectIntent::digest($map), ActivityEffectIntent::digest($reordered));
        foreach ([[[1, 2], [2, 1]],
            [AvroBinaryValue::fromBytes('x'), 'x'],
            [true, 1],
            [1, 1.0],
            [0.0, -0.0]] as [$left, $right]) {
            self::assertNotSame(ActivityEffectIntent::digest($left), ActivityEffectIntent::digest($right));
        }
    }

    public static function invalidIntents(): iterable
    {
        $deep = null;
        for ($level = 0; $level < 16; $level++) {
            $deep = [$deep];
        }

        yield 'implicit map' => [[
            'key' => 1,
        ]];
        yield 'reserved map key' => [AvroMapValue::fromPairs([['__dw_intent', 'value']])];
        yield 'invalid UTF-8' => ["\xff"];
        yield 'nonfinite float' => [INF];
        yield 'canonical bytes' => [str_repeat('x', 128 * 1024)];
        yield 'value count' => [array_fill(0, 1_024, true)];
        yield 'depth' => [$deep];
    }

    #[DataProvider('invalidIntents')]
    public function testInvalidIntentIsRefused(mixed $intent): void
    {
        $this->expectException(InvalidArgumentException::class);
        ActivityEffectIntent::digest($intent);
    }
}
