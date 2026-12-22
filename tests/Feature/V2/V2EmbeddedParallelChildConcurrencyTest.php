<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\V2\TestFanOutPayloadChildWorkflow;
use Tests\Fixtures\V2\TestParallelChildWorkflow;
use Tests\Fixtures\V2\TestParallelGreetingChildrenWorkflow;
use Tests\Fixtures\V2\TestWatchdogNoopChildWorkflow;
use Tests\Support\ProcessFork;
use Tests\TestCase;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunLineageEntry;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimelineEntry;
use Workflow\V2\Support\RunLineageProjector;
use Workflow\V2\Support\RunSummaryProjector;
use Workflow\V2\Support\RunTimelineProjector;
use Workflow\V2\Support\RunWaitProjector;
use Workflow\V2\Support\TaskRepairCandidates;
use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\TaskWatchdog;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

final class V2EmbeddedParallelChildConcurrencyTest extends TestCase
{
    public function testSuccessfulGroupRetainsThePortableAndLegacyClocks(): void
    {
        self::stopWorkers();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-01T00:00:00.000000Z'));
        $workflow = WorkflowStub::make(EmbeddedChildGroupClockWorkflow::class, 'child-group-clock');
        $workflow->start();
        $parentId = $workflow->runId();
        $this->runWorkflowTask($parentId);
        $children = WorkflowLink::query()->where('parent_workflow_run_id', $parentId)
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id')
            ->all();

        $this->assertCount(2, $children);
        $this->travelTo(CarbonImmutable::parse('2026-11-01T00:00:06.123400Z'));
        $this->runWorkflowTask($children[1]);
        $this->travelTo(CarbonImmutable::parse('2026-11-01T00:00:06.123100Z'));
        $this->runWorkflowTask($children[0]);
        $this->travelTo(CarbonImmutable::parse('2026-11-01T00:00:07.000000Z'));
        $this->runWorkflowTask($parentId);
        $workflow->refresh();

        $this->assertSame([['child:first', 'child:second'], '123100', '123100'], $workflow->output());
    }

    public function testParallelChildClosureProjectionsMatchFullProjectionAfterEveryMember(): void
    {
        self::stopWorkers();
        Queue::fake();
        $this->freezeTime();
        $workflow = WorkflowStub::make(TestFanOutPayloadChildWorkflow::class, 'parallel-child-projection');
        $workflow->start(5, 8);
        $parentId = $workflow->runId();
        $this->runWorkflowTask($parentId);
        $childIds = WorkflowLink::query()->where('parent_workflow_run_id', $parentId)
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id')
            ->all();
        $this->assertCount(5, $childIds);

        foreach ([2, 0, 1, 3, 4] as $closed => $index) {
            $this->travel(1)
                ->seconds();
            if ($closed === 2) {
                $this->assertSame(1, WorkflowRunLineageEntry::query()
                    ->where('workflow_run_id', $parentId)
                    ->where('direction', 'child')
                    ->where('related_workflow_run_id', $childIds[$index])
                    ->delete());
            } elseif ($closed === 3) {
                $parent = WorkflowRun::query()->findOrFail($parentId);
                $historyHead = $parent->last_history_sequence;
                $parent->forceFill([
                    'step_history_index_through' => $historyHead - 1,
                ])->save();
                $this->assertSame(1, WorkflowTimelineEntry::query()
                    ->where('workflow_run_id', $parentId)
                    ->where('sequence', $historyHead)
                    ->delete());
            }
            DB::enableQueryLog();
            try {
                $this->runWorkflowTask($childIds[$index]);
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $indexedParentReads = collect($queries)
                ->filter(static fn (array $query): bool =>
                                str_starts_with(strtolower($query['query']), 'select')
                                && str_contains($query['query'], 'indexed_step_sequence')
                                && in_array($parentId, $query['bindings'], true));
            $this->assertCount($closed < 3 ? 2 : 0, $indexedParentReads);
            if ($closed < 2) {
                $readWholeParentHistory = collect($queries)
                    ->contains(static fn (array $query): bool =>
                                        str_starts_with(strtolower($query['query']), 'select *')
                                        && str_contains($query['query'], 'workflow_history_events')
                                        && ! str_contains($query['query'], 'indexed_step_sequence')
                                        && ! str_contains($query['query'], 'event_type')
                                        && in_array($parentId, $query['bindings'], true));
                $this->assertFalse($readWholeParentHistory);
            }

            $selectedProjectedWait = collect($queries)
                ->contains(static fn (array $query): bool =>
                                str_starts_with(strtolower($query['query']), 'select')
                                && str_contains($query['query'], 'workflow_run_waits')
                                && str_contains($query['query'], 'wait_id')
                                && in_array($parentId, $query['bindings'], true)
                                && in_array('open', $query['bindings'], true));
            $this->assertSame($closed < 3, $selectedProjectedWait);
            $readsParentLineage = collect($queries)
                ->contains(static fn (array $query): bool =>
                    str_starts_with(strtolower($query['query']), 'select')
                    && str_contains($query['query'], 'workflow_run_lineage_entries')
                    && ! str_contains(strtolower($query['query']), ' limit ')
                    && in_array($parentId, $query['bindings'], true));
            $this->assertSame($closed >= 2, $readsParentLineage);
            foreach (['workflow_run_timeline_entries', 'workflow_run_waits'] as $table) {
                $readsParentRows = collect($queries)
                    ->contains(static fn (array $query): bool =>
                                        str_starts_with(strtolower($query['query']), 'select')
                                        && str_contains($query['query'], $table)
                                        && str_contains($query['query'], ' in (')
                                        && in_array($parentId, $query['bindings'], true));
                $this->assertSame($closed >= 3, $readsParentRows, $table);
            }
            $this->assertSame($closed === 4 ? 1 : 0, $this->openTasks($parentId)->count());
            $parent = WorkflowRun::query()->findOrFail($parentId);

            foreach ([RunWaitProjector::class, RunTimelineProjector::class, RunLineageProjector::class] as $projector) {
                $drift = $projector::driftStatusForRun($parent->fresh());
                $this->assertTrue($drift['has_projection'], $projector);
                $this->assertFalse($drift['stale'], $projector);
            }

            $stored = WorkflowRunSummary::query()->findOrFail($parentId)->getAttributes();
            $connection = $parent->getConnection();
            $connection->beginTransaction();
            try {
                $rebuilt = RunSummaryProjector::project($parent->fresh())->refresh()->getAttributes();
                $this->assertEquals($stored, $rebuilt);
            } finally {
                // The next child must see the stored projection from the real transition.
                $connection->rollBack();
            }
        }

        $this->runWorkflowTask($parentId);
        $workflow->refresh();
        $this->assertSame([
            'members' => 5,
            'total_bytes' => 40,
        ], $workflow->output());
    }

    public function testThreeFourChildParentsCompleteWithConcurrentQueueWorkers(): void
    {
        $this->enableAutomaticTaskRepair();
        $workflows = [];
        for ($index = 0; $index < 3; $index++) {
            $workflow = WorkflowStub::make(TestParallelGreetingChildrenWorkflow::class, 'parallel-parent-' . $index);
            $workflow->start(4);
            $workflows[] = $workflow;
        }
        foreach ($workflows as $workflow) {
            $this->waitForWorkflow($workflow, static fn (WorkflowStub $run): bool => ! $run->refresh()->running());
            $this->assertTrue($workflow->refresh()->completed());
            $this->assertSame(
                ['Hello, 0!', 'Hello, 1!', 'Hello, 2!', 'Hello, 3!'],
                array_column($workflow->output(), 'greeting')
            );
            $childIds = WorkflowLink::query()->where('parent_workflow_run_id', $workflow->runId())
                ->pluck('child_workflow_run_id')
                ->all();
            $this->assertCount(4, $childIds);
            $this->assertSame(4, ActivityExecution::query()->whereIn('workflow_run_id', $childIds)
                ->where('attempt_count', 1)
                ->where('status', 'completed')
                ->count());
            $this->assertSame(4, WorkflowHistoryEvent::query()->where('workflow_run_id', $workflow->runId())
                ->where('event_type', HistoryEventType::ChildRunCompleted->value)->count());
        }
    }

    public function testIncompleteChildGroupIsNotARepairCandidateAndDoesNotWake(): void
    {
        [$workflow] = $this->strandedParent(closedChildren: 1);
        $parentId = $workflow->runId();
        $this->assertSame([], TaskRepairCandidates::runIds(runIds: [$parentId]));
        $this->assertSame('repair_not_needed', WorkflowStub::loadRun($parentId)->attemptRepair()->outcome());
        $this->assertSame(0, $this->openTasks($parentId)->count());
        $this->assertSame('waiting_for_child', $workflow->refresh()->summary()->liveness_state);
    }

    public function testMutableClosedRowsWithoutTerminalHistoryCannotAuthorizeRecovery(): void
    {
        [$workflow, $childIds] = $this->strandedParent();
        WorkflowHistoryEvent::query()->where('workflow_run_id', $childIds[0])
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)->delete();
        $parentId = $workflow->runId();
        $this->assertSame(0, TaskWatchdog::runPass(runIds: [$parentId])['repaired_missing_tasks']);
        $this->assertSame(0, $this->openTasks($parentId)->count());
        $this->assertSame(1, WorkflowHistoryEvent::query()->where('workflow_run_id', $parentId)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)->count());
    }

    public function testExplicitRepairRecoversStrandedParentWithoutDuplicateEventsOrTasks(): void
    {
        [$workflow, $childIds] = $this->strandedParent();
        $parentId = $workflow->runId();
        $this->assertSame('repair_dispatched', WorkflowStub::loadRun($parentId)->attemptRepair()->outcome());
        $this->assertSame('repair_not_needed', WorkflowStub::loadRun($parentId)->attemptRepair()->outcome());
        $this->assertSame(1, $this->openTasks($parentId)->count());
        $this->assertSame(2, WorkflowHistoryEvent::query()->where('workflow_run_id', $parentId)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)->count());
        $this->runWorkflowTask($parentId);
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame($childIds, array_column($workflow->output()['children'], 'run_id'));
    }

    public function testRepairPassRecoversAlreadyClosedChildrenWithoutParentResolutions(): void
    {
        [$workflow, $childIds] = $this->strandedParent();
        $parentId = $workflow->runId();
        DB::purge();
        DB::reconnect();
        $this->assertSame([$parentId], TaskRepairCandidates::runIds(runIds: [$parentId]));
        $report = TaskWatchdog::runPass(runIds: [$parentId]);
        $this->assertSame(1, $report['repaired_missing_tasks']);
        $this->assertSame([], $report['missing_run_failures']);
        $this->assertSame(1, $this->openTasks($parentId)->count());
        $this->assertSame(2, WorkflowHistoryEvent::query()->where('workflow_run_id', $parentId)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)->count());
        $this->assertSame(0, TaskWatchdog::runPass(runIds: [$parentId])['repaired_missing_tasks']);
        $this->assertSame(1, $this->openTasks($parentId)->count());
        $this->runWorkflowTask($parentId);
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame($childIds, array_column($workflow->output()['children'], 'run_id'));
    }

    public function testOlderCompletionSnapshotStillObservesCommittedSiblingAndWakesParent(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('MySQL repeatable-read and process control are required.');
        }

        self::stopWorkers();
        Queue::fake();
        $workflow = WorkflowStub::make(TestParallelChildWorkflow::class, 'embedded-parallel-snapshot');
        $workflow->start(0, 0);
        $parentId = $workflow->runId();
        $this->runWorkflowTask($parentId);
        $childIds = WorkflowLink::query()->where('parent_workflow_run_id', $parentId)
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id')
            ->all();
        $this->assertCount(2, $childIds);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        DB::purge();
        $pid = ProcessFork::fork();
        $this->assertNotSame(-1, $pid);

        if ($pid === 0) {
            fclose($sockets[0]);
            try {
                DB::reconnect();
                DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                DB::transaction(function () use ($childIds, $sockets): void {
                    // Both child rows are visible before the sibling commits.
                    WorkflowRun::query()->whereIn('id', $childIds)->get();
                    fwrite($sockets[1], "snapshot\n");
                    if (fgets($sockets[1]) !== "complete\n") {
                        throw new \RuntimeException('Missing completion release.');
                    }
                    $this->runWorkflowTask($childIds[1]);
                });
                fwrite($sockets[1], "completed\n");
                fclose($sockets[1]);
                exit(0);
            } catch (\Throwable $error) {
                fwrite($sockets[1], $error::class . ': ' . $error->getMessage() . "\n");
                fclose($sockets[1]);
                exit(1);
            }
        }

        fclose($sockets[1]);
        stream_set_timeout($sockets[0], 20);
        try {
            $this->assertSame("snapshot\n", fgets($sockets[0]));
            DB::reconnect();
            $this->runWorkflowTask($childIds[0]);
            $this->assertSame(0, $this->openTasks($parentId)->count());
            fwrite($sockets[0], "complete\n");
            $this->assertSame("completed\n", fgets($sockets[0]));
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
            $pid = 0;
        } finally {
            fclose($sockets[0]);
            if ($pid > 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            DB::purge();
            DB::reconnect();
        }

        $this->assertSame(2, WorkflowRun::query()->whereIn('id', $childIds)
            ->where('status', RunStatus::Completed->value)->count());
        $this->assertSame(1, $this->openTasks($parentId)->count());
        $this->assertSame(2, WorkflowHistoryEvent::query()->where('workflow_run_id', $parentId)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)->count());
        $this->runWorkflowTask($parentId);
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame($childIds, array_column($workflow->output()['children'], 'run_id'));
    }

    /**
     * @return array{WorkflowStub, list<string>}
     */
    private function strandedParent(int $closedChildren = 2): array
    {
        self::stopWorkers();
        Queue::fake();
        $workflow = WorkflowStub::make(TestParallelChildWorkflow::class, 'stranded-parallel-parent');
        $workflow->start(0, 0);
        $parentId = $workflow->runId();
        $this->runWorkflowTask($parentId);
        $childIds = WorkflowLink::query()->where('parent_workflow_run_id', $parentId)
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id')
            ->all();
        foreach (array_slice($childIds, 0, $closedChildren) as $childId) {
            $this->runWorkflowTask($childId);
        }

        // Reconstruct the 2.0.7 lost-wake state, preserving each child's durable result.
        $this->openTasks($parentId)
            ->delete();
        WorkflowHistoryEvent::query()->where('workflow_run_id', $parentId)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)->delete();
        $run = WorkflowRun::query()->findOrFail($parentId);
        $run->forceFill([
            'last_history_sequence' => $run->historyEvents()
                ->max('sequence'),
        ])->save();
        RunSummaryProjector::project($run->fresh());
        $this->assertSame('waiting_for_child', WorkflowRunSummary::query()->findOrFail($parentId)->liveness_state);

        return [$workflow, $childIds];
    }

    private function openTasks(string $runId): \Illuminate\Database\Eloquent\Builder
    {
        return WorkflowTask::query()->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value]);
    }

    private function runWorkflowTask(string $runId): void
    {
        $task = $this->openTasks($runId)
            ->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
    }
}

final class EmbeddedChildGroupClockWorkflow extends Workflow
{
    public function handle(): array
    {
        $children = Workflow::all([
            static fn () => Workflow::child(TestWatchdogNoopChildWorkflow::class, 'first'),
            static fn () => Workflow::child(TestWatchdogNoopChildWorkflow::class, 'second'),
        ]);

        return [$children, Workflow::now()->format('u'), WorkflowFiberContext::replayClockV1()?->format('u')];
    }
}
