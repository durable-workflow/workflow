<?php

declare(strict_types=1);

namespace App\ReleaseReplay;

use Throwable;
use Workflow\UpdateMethod;
use function Workflow\V2\activity;
use Workflow\V2\Attributes\Signal;
use Workflow\V2\Attributes\Type;
use function Workflow\V2\await;
use function Workflow\V2\child;
use function Workflow\V2\getVersion;
use function Workflow\V2\signal;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

#[Type('cross-release-replay')]
#[Signal('choose')]
#[Signal('resume')]
final class ReleaseReplayWorkflow extends Workflow
{
    private bool $approved = false;

    private array $outcome = [];

    public function handle(string $family): array
    {
        $decision = match ($family) {
            'activity' => $this->activityDecision(),
            'signal-update' => $this->signalAndUpdate(),
            'wait-condition' => $this->waitCondition(),
            'version-marker' => $this->versionMarker(),
            'saga-compensation' => $this->sagaCompensation(),
            default => throw new \LogicException('Unknown embedded replay fixture family.'),
        };

        return $this->outcome = [
            'family' => $family,
            'decision' => $decision,
            'resume' => signal('resume'),
        ];
    }

    public function outcome(): array
    {
        return $this->outcome;
    }

    #[UpdateMethod]
    public function approve(): bool
    {
        return $this->approved = true;
    }

    private function activityDecision(): array
    {
        $first = activity(ReplayActivity::class, 'ada');
        $second = activity(ReplaySecondActivity::class, 'grace');

        return [$first, $second, $first === 'recorded:ada' ? 'greeting' : 'fallback'];
    }

    private function signalAndUpdate(): array
    {
        $choice = signal('choose');
        await(fn (): bool => $this->approved, conditionKey: 'release.signal-approved');

        return [$choice, $this->approved];
    }

    private function waitCondition(): bool
    {
        await(fn (): bool => $this->approved, conditionKey: 'release.approved');

        return $this->approved;
    }

    private function versionMarker(): array
    {
        $version = getVersion('release-replay-branch', WorkflowStub::DEFAULT_VERSION, 2);

        return [$version, $version >= 2 ? 'new' : 'old'];
    }

    private function sagaCompensation(): array
    {
        $reservation = activity(ReplayActivity::class, 'reserve');
        $this->addCompensation(static fn (): mixed => activity(ReplayActivity::class, 'release'));

        try {
            child(ReplayFailedChildWorkflow::class);
        } catch (Throwable) {
            $this->compensate();

            return [$reservation, 'compensated'];
        }

        return [$reservation, 'child unexpectedly completed'];
    }
}
