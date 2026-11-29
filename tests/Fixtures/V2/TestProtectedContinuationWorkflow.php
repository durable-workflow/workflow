<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\UpdateMethod;
use Workflow\V2\Attributes\Signal;
use function Workflow\V2\continueAsNew;
use function Workflow\V2\signal;
use Workflow\V2\Workflow;

#[Signal('wake', [[
    'name' => 'message',
    'type' => 'string',
]])]
final class TestProtectedContinuationWorkflow extends Workflow
{
    private ?string $updated = null;

    public function handle(string $message, int $number, int $generation = 0): mixed
    {
        if ($generation === 0) {
            return continueAsNew($message, $number, 1);
        }

        $signal = signal('wake');

        return [
            'input' => $message,
            'number' => $number,
            'generation' => $generation,
            'signal' => $signal,
            'update' => $this->updated,
            'optional' => null,
        ];
    }

    #[UpdateMethod('record')]
    public function record(string $value): string
    {
        $this->updated = $value;

        return $value;
    }
}
