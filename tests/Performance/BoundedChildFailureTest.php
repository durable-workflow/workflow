<?php

declare(strict_types=1);

namespace Tests\Performance;

use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;
use function Workflow\V2\all;
use function Workflow\V2\child;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\AllCall;
use Workflow\V2\Support\QueryStateReplayer;
use Workflow\V2\Support\WorkflowFiberRunner;

use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

final class BoundedChildFailureTest extends TestCase
{
    public function testAnEarlyChildFailureResolvesAfterEveryChildWasStarted(): void
    {
        Queue::fake();
        $workflow = WorkflowStub::make(BoundedChildFailureParent::class, 'early-child-failure');
        $workflow->start();
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $this->runReadyTask($parent->id);
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $this->assertSame(256, (clone $links)->count());
        $firstChild = (clone $links)->orderBy('sequence')
            ->firstOrFail();
        $this->runReadyTask($firstChild->child_workflow_run_id);
        $this->assertSame(
            RunStatus::Failed,
            WorkflowRun::query()->findOrFail($firstChild->child_workflow_run_id)->status
        );
        $this->assertFalse($parent->refresh()->status->isTerminal());
        $childFailures = $parent->historyEvents()
            ->where('event_type', HistoryEventType::ChildRunFailed->value);
        $this->assertSame(1, $childFailures->count());
        $replay = (new QueryStateReplayer())->replayState($parent);
        $this->assertInstanceOf(AllCall::class, $replay->current);
        $snapshot = WorkflowFiberRunner::forClass(
            BoundedChildFailureParent::class,
            $parent->workflow_instance_id,
            $parent->id,
            [],
            historyEvents: $parent->historyEvents()
                ->orderBy('sequence')
                ->get()
                ->toArray(),
        )->step();
        $this->assertFalse($snapshot->completed);
        $this->assertSame([], $snapshot->commands);

        $this->runReadyTask($parent->id);
        $this->assertSame(257, (clone $links)->count());
        $this->assertFalse($parent->refresh()->status->isTerminal());
        $this->runReadyTask($parent->id);
        $this->assertSame(RunStatus::Failed, $parent->refresh()->status);

        $events = WorkflowHistoryEvent::query()->where('workflow_run_id', $parent->id);
        $this->assertSame(257, (clone $events)->where('event_type', HistoryEventType::ChildRunStarted->value)->count());
        $this->assertSame(1, (clone $events)->where('event_type', HistoryEventType::ChildRunFailed->value)->count());
        $parentFailure = (clone $events)->where('event_type', HistoryEventType::WorkflowFailed->value)->sole();
        $this->assertGreaterThan(
            (int) (clone $events)->where('event_type', HistoryEventType::ChildRunStarted->value)->max('sequence'),
            (int) $parentFailure->sequence
        );
    }

    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }

    private function runReadyTask(string $runId): void
    {
        $task = WorkflowTask::query()->where('workflow_run_id', $runId)->where(
            'status',
            TaskStatus::Ready->value
        )->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
    }
}

final class BoundedChildFailureParent extends Workflow
{
    public function handle(): mixed
    {
        return all(array_map(
            static fn (int $index): \Closure => static fn () => child(BoundedChildFailureLeaf::class, $index),
            range(0, 256),
        ));
    }
}

final class BoundedChildFailureLeaf extends Workflow
{
    public function handle(int $index): int
    {
        if ($index === 0) {
            throw new RuntimeException('deliberate early sibling failure');
        }

        return $index;
    }
}
