<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\QueryMethod;
use function Workflow\V2\activity;
use Workflow\V2\Attributes\Type;
use Workflow\V2\Support\ParallelOutcome;
use Workflow\V2\Workflow;

#[Type('test-parallel-settlement-workflow')]
final class TestParallelSettlementWorkflow extends Workflow
{
    private array $outcomes = [];

    public function handle(bool $withCondition = false): array
    {
        $calls = [
            static fn () => activity(TestNullResultActivity::class),
            static fn () => activity(TestNamedFailingActivity::class, 'parallel failure'),
            static fn () => activity(TestGreetingActivity::class, 'Taylor'),
        ];
        if ($withCondition) {
            $calls[] = static fn () => self::await(static fn (): bool => false, 5, 'never-ready');
        }

        /** @var list<ParallelOutcome> $outcomes */
        $outcomes = self::parallel($calls, failurePolicy: 'settle');

        $this->outcomes = array_map(static fn (ParallelOutcome $outcome): array => [
            'succeeded' => $outcome->succeeded(),
            'value' => $outcome->value,
            'failure' => $outcome->failure?->getMessage(),
        ], $outcomes);

        return $this->outcomes;
    }

    #[QueryMethod]
    public function outcomes(): array
    {
        return $this->outcomes;
    }
}
