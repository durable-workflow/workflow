<?php

declare(strict_types=1);

namespace Tests\Performance;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\V2\TestFanOutPayloadLeafWorkflow;
use Tests\TestCase;
use function Workflow\V2\all;
use function Workflow\V2\child;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\RunSummaryProjector;
use Workflow\V2\Support\RunTimelineProjector;

use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

final class BoundedChildTransportTest extends TestCase
{
    public function testBoundedParentTasksAndChildJobsCompleteThroughRedis(): void
    {
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'bounded-redis-transport');
        $workflow->start(257, 128);
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $transport = Queue::connection('redis');
        $childQueue = null;
        foreach ([256, 257] as $turn => $expected) {
            $job = $transport->pop('bounded-parent');
            $this->assertNotNull($job);
            $job->fire();
            $this->assertTrue($job->isDeleted());
            $this->assertSame($expected, (clone $links)->count());
            if ($turn === 0) {
                $firstChild = (clone $links)->orderBy('sequence')
                    ->firstOrFail();
                $childTask = WorkflowTask::query()->where(
                    'workflow_run_id',
                    $firstChild->child_workflow_run_id
                )->sole();
                $childQueue = $childTask->queue;
                $this->assertNotSame('bounded-parent', $childQueue);
                $job = $transport->pop($childQueue);
                $this->assertNotNull($job);
                $job->fire();
                $this->assertTrue($job->isDeleted());
                $this->assertSame(
                    RunStatus::Completed,
                    WorkflowRun::query()->findOrFail($firstChild->child_workflow_run_id)->status
                );
                $this->assertSame(RunStatus::Waiting, $parent->refresh()->status);
            }
        }
        $this->assertSame(RunStatus::Waiting, $parent->refresh()->status);

        $childIds = (clone $links)->pluck('child_workflow_run_id');
        $childTasks = WorkflowTask::query()->whereIn('workflow_run_id', $childIds)
            ->where('status', TaskStatus::Ready->value)->get();
        $this->assertCount(256, $childTasks);
        for ($index = 0; $index < 256; ++$index) {
            $job = $transport->pop($childQueue);
            $this->assertNotNull($job);
            $job->fire();
            $this->assertTrue($job->isDeleted());
        }

        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertTrue($job->isDeleted());
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame([
            'members' => 257,
            'total_bytes' => 257 * 128,
        ], $workflow->output());
        $this->assertFalse(WorkflowTask::query()->whereIn('workflow_run_id', $childIds->push($parent->id))
            ->where('status', TaskStatus::Ready->value)->exists());
    }

    public function testWholeGroupIsRefusedBeforeAnyChildIsCreated(): void
    {
        config([
            'workflows.v2.structural_limits.pending_child_count' => 256,
        ]);
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'bounded-refused-group');
        $workflow->start(257, 128);
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $transport = Queue::connection('redis');
        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertTrue($job->isDeleted());
        $this->assertSame(RunStatus::Failed, $parent->refresh()->status);
        $this->assertSame(0, WorkflowLink::query()->where('parent_workflow_run_id', $parent->id)->count());
        $this->assertSame(0, $transport->size('bounded-parent'));
        $this->assertSame(0, $transport->size('default'));
    }

    public function testTheWorkflowLogCommitsOnceAcrossSchedulingPasses(): void
    {
        Log::spy();
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'bounded-workflow-log');
        $workflow->start(257, 128);
        $transport = Queue::connection('redis');
        for ($index = 0; $index < 2; ++$index) {
            $job = $transport->pop('bounded-parent');
            $this->assertNotNull($job);
            $job->fire();
            $this->assertTrue($job->isDeleted());
        }
        Log::shouldHaveReceived('log')
            ->withArgs(
                static fn (string $level, string $message, array $context): bool => $level === 'info' && $message === 'bounded child group start'
            )
            ->once();
    }

    public function testTheWorkflowLogCommitsForAnOrdinaryGroup(): void
    {
        Log::spy();
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'unbounded-workflow-log');
        $workflow->start(2, 128);
        $job = Queue::connection('redis')->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        Log::shouldHaveReceived('log')
            ->withArgs(
                static fn (string $level, string $message, array $context): bool => $level === 'info' && $message === 'bounded child group start'
            )
            ->once();
    }

    public function testDeadlineBetweenSchedulingPassesStopsBeforeAnotherChildStarts(): void
    {
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'bounded-deadline');
        $workflow->start(257, 128);
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $transport = Queue::connection('redis');
        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertSame(256, (clone $links)->count());

        $parent->forceFill([
            'run_deadline_at' => now()
                ->subSecond(),
        ])->save();
        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertTrue($parent->refresh()->status->isTerminal());
        $this->assertSame(256, (clone $links)->count());
        $events = WorkflowHistoryEvent::query()->where('workflow_run_id', $parent->id);
        $this->assertSame(1, (clone $events)->where('event_type', HistoryEventType::WorkflowTimedOut->value)->count());
        $this->assertSame(256, (clone $events)->where('event_type', HistoryEventType::ChildRunStarted->value)->count());
        $this->assertSame(0, $transport->size('bounded-parent'));
    }

    public function testCooperativeCancellationBetweenPassesDoesNotStartTheRestOfTheGroup(): void
    {
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'bounded-cancellation');
        $workflow->start(257, 128);
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $transport = Queue::connection('redis');
        $first = $transport->pop('bounded-parent');
        $this->assertNotNull($first);
        $first->fire();
        $this->assertTrue($first->isDeleted());
        $this->assertSame(256, (clone $links)->count());

        $request = $workflow->requestCancellation('Stop before scheduling the remaining child', 30);
        $this->assertTrue($request->accepted());
        $next = $transport->pop('bounded-parent');
        $this->assertNotNull($next);
        $next->fire();
        $this->assertTrue($next->isDeleted());

        $this->assertSame(RunStatus::Cancelled, $parent->refresh()->status);
        $this->assertNotNull($parent->cancellation_delivered_at);
        $this->assertSame($request->commandId(), $parent->cancellation_request_command_id);
        $this->assertSame(256, (clone $links)->count());
        $this->assertSame(256, $transport->size('default'));
        $this->assertSame(0, $parent->tasks()->where('status', TaskStatus::Ready->value)->count());
    }

    public function testIntermediateProjectionMatchesFullReplay(): void
    {
        $workflow = WorkflowStub::make(BoundedChildTransportParent::class, 'bounded-child-projection');
        $workflow->start(257, 128);
        $runId = $workflow->runId();
        $transport = Queue::connection('redis');
        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $fields = [
            'status', 'status_bucket', 'liveness_state', 'liveness_reason', 'next_task_id',
            'next_task_status', 'wait_kind', 'wait_reason', 'open_wait_id', 'resume_source_kind',
            'resume_source_id', 'repair_blocked_reason', 'repair_attention', 'task_problem',
            'history_event_count', 'history_size_bytes', 'history_fan_out',
        ];
        $previous = WorkflowRunSummary::query()->findOrFail($runId)->only($fields);
        $run = WorkflowRun::query()->findOrFail($runId);
        $drift = RunTimelineProjector::driftStatusForRun($run);
        $this->assertFalse($drift['missing']);
        $this->assertFalse($drift['stale']);
        $full = RunSummaryProjector::project($run->fresh())->only($fields);
        $this->assertSame($full, $previous);
    }

    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }
}

final class BoundedChildTransportParent extends Workflow
{
    public ?string $connection = 'redis';

    public ?string $queue = 'bounded-parent';

    public function handle(int $count, int $bytes): array
    {
        $this->logger()
            ->info('bounded child group start');
        $calls = array_map(
            static fn (int $member): \Closure => static fn () => child(
                TestFanOutPayloadLeafWorkflow::class,
                $member,
                str_repeat('a', $bytes)
            ),
            range(0, $count - 1)
        );
        $results = all($calls);

        return [
            'members' => count($results),
            'total_bytes' => array_sum($results),
        ];
    }
}
