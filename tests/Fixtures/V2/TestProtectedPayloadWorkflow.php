<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\Serializers\AvroBinaryValue;
use function Workflow\V2\activity;
use function Workflow\V2\all;
use function Workflow\V2\sideEffect;
use Workflow\V2\Support\ActivityOptions;
use function Workflow\V2\timer;
use Workflow\V2\Workflow;

final class TestProtectedPayloadWorkflow extends Workflow
{
    public static int $sideEffects = 0;

    public function handle(string $input, bool $withActivity = false, bool $parallel = false): array
    {
        if ($parallel) {
            return all([
                static fn () => activity(TestGreetingActivity::class, $input),
                static fn () => activity(TestGreetingActivity::class, 'other'),
            ]);
        }

        if ($withActivity) {
            return activity(
                TestProtectedPayloadActivity::class,
                new ActivityOptions(maxAttempts: 2, backoff: 1),
                $input,
                AvroBinaryValue::fromBytes("\x00\xff"),
            );
        }

        $recorded = sideEffect(static function (): AvroBinaryValue {
            ++self::$sideEffects;

            return AvroBinaryValue::fromBytes("\x00\xff");
        });

        timer(1);

        return [$input, $recorded, PHP_INT_MIN, null];
    }
}
