<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use RuntimeException;
use Workflow\V2\Workflow;

final class TestStagedEarlyFailureChild extends Workflow
{
    public function handle(int $index): int
    {
        if ($index === 0) {
            throw new RuntimeException('Deliberately fail the first child.');
        }

        return $index;
    }
}
