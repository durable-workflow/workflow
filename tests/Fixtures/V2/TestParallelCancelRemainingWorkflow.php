<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Throwable;
use Workflow\QueryMethod;
use function Workflow\V2\activity;
use Workflow\V2\Attributes\Type;
use Workflow\V2\Enums\CancellationPolicy;
use Workflow\V2\Support\ActivityCall;
use Workflow\V2\Support\ActivityOptions;
use Workflow\V2\Support\ChildWorkflowCall;
use Workflow\V2\Support\ChildWorkflowOptions;
use Workflow\V2\Workflow;

#[Type('test-parallel-cancel-remaining-workflow')]
final class TestParallelCancelRemainingWorkflow extends Workflow
{
    private ?string $failure = null;

    public function handle(bool $childFails = false, bool $activityTimesOut = false): ?string
    {
        try {
            self::all([
                $childFails
                    ? static fn () => self::child(TestFailingWorkflow::class)
                    : static fn () => new ActivityCall(
                        TestNamedFailingActivity::class,
                        ['parallel failure'],
                        $activityTimesOut ? new ActivityOptions(maxAttempts: 1, scheduleToStartTimeout: 10) : null,
                    ),
                static fn () => activity(TestGreetingActivity::class, 'Finished'),
                static fn () => activity(TestGreetingActivity::class, 'Unfinished'),
                static fn () => self::timer(600),
                static fn () => self::await(static fn (): bool => false, 600, 'awaiting-approval'),
                static fn () => new ChildWorkflowCall(
                    TestTimerWorkflow::class,
                    [600],
                    new ChildWorkflowOptions(cancellationPolicy: CancellationPolicy::TryCancel),
                ),
                static fn () => self::child(TestWatchdogNoopChildWorkflow::class, 'Independent child'),
                ...($activityTimesOut ? [
                    static fn () => self::await('short-signal', 1),
                ] : []),
            ], failurePolicy: 'cancel_remaining');
        } catch (Throwable $error) {
            $this->failure = $error->getMessage();
        }

        self::awaitSignal('finish');

        return $this->failure;
    }

    #[QueryMethod]
    public function caughtFailure(): ?string
    {
        return $this->failure;
    }
}
