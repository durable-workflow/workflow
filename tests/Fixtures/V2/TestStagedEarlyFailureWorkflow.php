<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Enums\ParentClosePolicy;
use Workflow\V2\Support\ChildWorkflowOptions;
use Workflow\V2\Workflow;

use function Workflow\V2\all;
use function Workflow\V2\child;

final class TestStagedEarlyFailureWorkflow extends Workflow
{
    public function handle(bool $terminate = false): mixed
    {
        return all(array_map(
            static fn (int $index) => static fn () => child(
                TestStagedEarlyFailureChild::class,
                new ChildWorkflowOptions(parentClosePolicy: $terminate ? ParentClosePolicy::Terminate : ParentClosePolicy::Abandon),
                $index
            ),
            range(0, 256)
        ));
    }
}
