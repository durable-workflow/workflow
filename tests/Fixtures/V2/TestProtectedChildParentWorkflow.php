<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\QueryMethod;
use function Workflow\V2\all;
use function Workflow\V2\child;
use function Workflow\V2\startChild;
use Workflow\V2\Workflow;

final class TestProtectedChildParentWorkflow extends Workflow
{
    private array $result = [];

    public function handle(string $input, int $number, string $mode = 'retry'): array
    {
        $this->result = match ($mode) {
            'start' => startChild(TestProtectedChildWorkflow::class, $input, $number)->await(),
            'parallel' => all([
                static fn () => child(TestProtectedChildWorkflow::class, $input, $number),
                static fn () => child(TestProtectedChildWorkflow::class, $input . ' 2', $number),
            ]),
            default => child(TestProtectedChildWorkflow::class, $input, $number, true),
        };

        return $this->result;
    }

    #[QueryMethod]
    public function result(): array
    {
        return $this->result;
    }
}
