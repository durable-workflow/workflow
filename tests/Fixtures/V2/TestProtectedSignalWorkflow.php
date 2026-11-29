<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Attributes\Signal;
use function Workflow\V2\signal;
use function Workflow\V2\timer;
use Workflow\V2\Workflow;

#[Signal('wake', [
    [
        'name' => 'message',
        'type' => 'string',
        'allows_null' => false,
    ],
    [
        'name' => 'quantity',
        'type' => 'int',
        'allows_null' => false,
    ],
    [
        'name' => 'note',
        'type' => 'string',
        'default' => null,
    ],
])]
final class TestProtectedSignalWorkflow extends Workflow
{
    public function handle(bool $pause = true, ?string $startValue = null): array
    {
        $arguments = signal('wake');
        if ($pause) {
            timer(1);
        }

        return $startValue === null ? $arguments : [...$arguments, $startValue];
    }
}
