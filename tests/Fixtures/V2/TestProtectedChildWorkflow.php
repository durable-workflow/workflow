<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use RuntimeException;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\V2\Workflow;

final class TestProtectedChildWorkflow extends Workflow
{
    public function handle(string $input, int $number, bool $failFirst = false): array
    {
        if ($failFirst && $this->run->run_number === 1) {
            throw new RuntimeException('Retry the first child attempt.');
        }

        return [$input, $number, AvroBinaryValue::fromBytes("\x00\xff"), null];
    }
}
