<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\UpdateMethod;
use Workflow\V2\Attributes\Signal;
use Workflow\V2\Workflow;

#[Signal('finish')]
final class TestEmbeddedConditionClockWorkflow extends Workflow
{
    private bool $approved = false;

    public function handle(): bool
    {
        self::await(fn (): bool => $this->approved);

        return self::awaitSignal('finish') === true;
    }

    #[UpdateMethod]
    public function approve(): bool
    {
        return $this->approved = true;
    }
}
