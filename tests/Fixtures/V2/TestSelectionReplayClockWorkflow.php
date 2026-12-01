<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Workflow;

final class TestSelectionReplayClockWorkflow extends Workflow
{
    public function handle(): array
    {
        $selection = Workflow::select([
            'first' => static fn () => Workflow::activity('golden.activity-one'),
            'second' => static fn () => Workflow::activity('golden.activity-two'),
        ]);
        $time = WorkflowFiberContext::replayClockV1()?->utc()->format('Y-m-d\\TH:i:s.u\\Z');

        return [
            'winner' => $selection->key,
            'legacy' => Workflow::now()->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
            'portable' => $time,
            'unchanged_prefix' => $time === WorkflowFiberContext::replayClockV1()?->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
        ];
    }
}
