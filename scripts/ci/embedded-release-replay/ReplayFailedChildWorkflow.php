<?php

declare(strict_types=1);

namespace App\ReleaseReplay;

use RuntimeException;
use Workflow\V2\Attributes\Type;
use Workflow\V2\Support\FailureFactory;
use Workflow\V2\Workflow;

#[Type('cross-release-replay-failed-child')]
final class ReplayFailedChildWorkflow extends Workflow
{
    public function handle(): never
    {
        // Give the recorded failure a stable location in the shared corpus.
        throw FailureFactory::restore([
            'class' => RuntimeException::class,
            'message' => 'Synthetic child failure',
            'file' => 'ReplayFailedChildWorkflow.php',
            'line' => 1,
        ]);
    }
}
