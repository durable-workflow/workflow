<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\UpdateMethod;
use function Workflow\V2\all;
use Workflow\V2\Attributes\Type;
use function Workflow\V2\await;
use Workflow\V2\Workflow;

#[Type('test-embedded-concurrent-conditions-workflow')]
final class TestEmbeddedConcurrentConditionsWorkflow extends Workflow
{
    private bool $first = false;

    private bool $second = false;

    public function handle(): array
    {
        return all([
            fn () => await(fn (): bool => $this->first, timeout: 60, conditionKey: 'first'),
            fn () => await(fn (): bool => $this->second, timeout: 60, conditionKey: 'second'),
        ]);
    }

    #[UpdateMethod]
    public function releaseFirst(): bool
    {
        return $this->first = true;
    }

    #[UpdateMethod]
    public function releaseSecond(): bool
    {
        return $this->second = true;
    }
}
