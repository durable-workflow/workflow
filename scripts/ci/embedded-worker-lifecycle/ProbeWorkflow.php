<?php

declare(strict_types=1);

namespace App\EmbeddedLifecycle;

use function Workflow\V2\activity;
use Workflow\V2\Support\ActivityOptions;
use Workflow\V2\Workflow;

final class ProbeWorkflow extends Workflow
{
    public function handle(string $case): string
    {
        return activity(
            ProbeActivity::class,
            new ActivityOptions(maxAttempts: 2, backoff: 0, nonRetryableErrorTypes: []),
            $case,
        );
    }
}
