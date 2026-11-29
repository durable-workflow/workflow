<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Throwable;
use Workflow\QueryMethod;
use function Workflow\V2\activity;
use function Workflow\V2\all;
use Workflow\V2\Attributes\Type;
use function Workflow\V2\now;
use Workflow\V2\Workflow;

#[Type('test-parallel-multiple-activity-failure-workflow')]
final class TestParallelMultipleActivityFailureWorkflow extends Workflow
{
    private string $stage = 'booting';

    private string $message = '';

    private ?string $failureTime = null;

    public function handle(?string $failurePolicy = null, bool $captureFailureTime = false): array
    {
        $this->stage = 'waiting-for-activities';

        try {
            all([
                static fn () => activity(TestNamedFailingActivity::class, 'first failure'),
                static fn () => activity(TestNamedFailingActivity::class, 'second failure'),
            ], failurePolicy: $failurePolicy);

            $this->stage = 'unexpected-success';
        } catch (Throwable $throwable) {
            $this->stage = 'caught-activity-failure';
            $this->message = $throwable->getMessage();
            if ($captureFailureTime) {
                $this->failureTime = now()
                    ->format('Y-m-d\TH:i:s.uP');
            }
        }

        return $this->currentState();
    }

    /**
     * @return array{stage: string, message: string, failure_time?: string}
     */
    #[QueryMethod]
    public function currentState(): array
    {
        return [
            'stage' => $this->stage,
            'message' => $this->message,
            ...($this->failureTime === null ? [] : [
                'failure_time' => $this->failureTime,
            ]),
        ];
    }
}
