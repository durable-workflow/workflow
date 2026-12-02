<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Workflow;

final class TestRecordedConditionResolutionClockWorkflow extends Workflow
{
    public function handle(bool $withPriorCondition = false): array
    {
        if ($withPriorCondition) {
            Workflow::await(static fn (): bool => false);
        }

        $satisfied = Workflow::await(static fn (): bool => false);

        return [
            'satisfied' => $satisfied,
            'portable' => WorkflowFiberContext::replayClockV1()?->toJSON(),
            'legacy' => Workflow::now()->toJSON(),
        ];
    }
}
