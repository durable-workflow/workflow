<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\Serializers\AvroBinaryValue;
use function Workflow\V2\sideEffect;
use function Workflow\V2\timer;
use Workflow\V2\Workflow;

final class TestProtectedPayloadWorkflow extends Workflow
{
    public static int $sideEffects = 0;

    public function handle(string $input): array
    {
        $recorded = sideEffect(static function (): AvroBinaryValue {
            ++self::$sideEffects;

            return AvroBinaryValue::fromBytes("\x00\xff");
        });

        timer(1);

        return [$input, $recorded, PHP_INT_MIN, null];
    }
}
