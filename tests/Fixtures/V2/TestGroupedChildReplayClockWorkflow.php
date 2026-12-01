<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Workflow;

final class TestGroupedChildReplayClockWorkflow extends Workflow
{
    public function handle(): array
    {
        $observations = [];
        foreach ([[0, 1], [2, 3]] as [$first, $second]) {
            Workflow::all([
                static fn () => Workflow::child('conformance.child', $first),
                static fn () => Workflow::child('conformance.child', $second),
            ]);
            $observations[] = [
                'legacy' => Workflow::now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
                // The immutable-base replay has no v1 context. It should
                // still run the same workflow and disagree on the result.
                'portable' => method_exists(WorkflowFiberContext::class, 'replayClockV1')
                    ? WorkflowFiberContext::replayClockV1()?->utc()->format('Y-m-d\TH:i:s.u\Z')
                    : null,
            ];
        }

        return $observations;
    }
}
