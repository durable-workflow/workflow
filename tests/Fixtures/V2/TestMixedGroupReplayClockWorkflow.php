<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Workflow;

final class TestMixedGroupReplayClockWorkflow extends Workflow
{
    public function handle(string $activity = 'demo.all', int $delay = 10): array
    {
        $members = Workflow::all([
            static fn () => Workflow::activity($activity),
            static fn () => Workflow::timer($delay),
        ]);

        return [
            'members' => $members,
            'legacy' => Workflow::now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'portable' => WorkflowFiberContext::replayClockV1()?->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
