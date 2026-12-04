<?php

declare(strict_types=1);

namespace Workflow\V2;

use Workflow\V2\Jobs\RunActivityTask;

final readonly class ActivityCancellationObservation
{
    private function __construct(
        public bool $cancelRequested,
        public bool $canContinue,
        public ?string $reason,
    ) {
    }

    /**
     * Read the stop state of the current queued embedded activity attempt.
     */
    public static function current(Activity $activity): self
    {
        $state = RunActivityTask::observeCancellation($activity);
        if ($state === null) {
            return new self(false, false, 'unavailable');
        }

        if ($state['cancel_requested']) {
            return new self(true, false, 'cancelled');
        }

        return $state['can_continue'] ? new self(false, true, null) : new self(false, false, 'lease_lost');
    }
}
