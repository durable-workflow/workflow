<?php

declare(strict_types=1);

namespace App\ReleaseReplay;

use RuntimeException;
use Workflow\V2\Attributes\Type;
use Workflow\V2\Workflow;

#[Type('cross-release-replay-failed-child')]
final class ReplayFailedChildWorkflow extends Workflow
{
    public function handle(): never
    {
        throw new RuntimeException('Synthetic child failure');
    }
}
