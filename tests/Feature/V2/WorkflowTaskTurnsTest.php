<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Facades\Queue;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Fixtures\V2\TestCooperativeWaitCleanupWorkflow;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\Fixtures\V2\TestImmediateFailureWorkflow;
use Tests\Fixtures\V2\TestQueryContinueAsNewWorkflow;
use Tests\Fixtures\V2\TestSignalThenUpdateWorkflow;
use Tests\TestCase;
use Workflow\V2\Contracts\WorkflowTaskBridge;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\BundleIntegrityVerifier;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\WorkflowRunRetentionCleanup;
use Workflow\V2\Support\WorkflowTaskTurns;
use Workflow\V2\WorkflowStub;

final class WorkflowTaskTurnsTest extends TestCase
{
    public function testApplicationAndItsAssociationRollBackTogetherAcrossAWritingTaskReplacement(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make(TestSignalThenUpdateWorkflow::class);
        $workflow->start();
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $task = $run->tasks()
            ->sole();
        $connection = $run->getConnection();

        $replacement = $connection->transaction(static function () use ($run, $task): WorkflowTask {
            $lockedTask = WorkflowTask::query()->lockForUpdate()->findOrFail($task->id);
            $lockedRun = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
            self::assertNotNull(WorkflowTaskTurns::claim($lockedRun, $lockedTask));
            $replacement = $lockedTask->replicate();
            $replacement->save();
            WorkflowTaskTurns::replace($lockedRun, $lockedTask, $replacement);

            return $replacement;
        });

        try {
            WorkflowHistoryEvent::record($run, HistoryEventType::SignalApplied, [], $task);
            self::fail('Expected the former writer to be refused.');
        } catch (LogicException $exception) {
            self::assertSame(
                'Only the writer of the open workflow task turn can apply a tracked input.',
                $exception->getMessage(),
            );
        }

        try {
            $connection->transaction(static function () use ($run, $replacement): void {
                $lockedTask = WorkflowTask::query()->lockForUpdate()->findOrFail($replacement->id);
                $lockedRun = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
                WorkflowHistoryEvent::record($lockedRun, HistoryEventType::SignalApplied, [], $lockedTask);

                throw new RuntimeException('application rolled back');
            });
            self::fail('Expected the checkpoint to roll back.');
        } catch (RuntimeException $exception) {
            self::assertSame('application rolled back', $exception->getMessage());
        }

        $this->assertDatabaseMissing(WorkflowTaskTurns::INPUTS_TABLE, [
            'workflow_run_id' => $run->id,
        ]);
        self::assertFalse($run->historyEvents()->where('event_type', HistoryEventType::SignalApplied->value)->exists());

        $applied = $connection->transaction(static function () use ($run, $replacement): WorkflowHistoryEvent {
            $lockedTask = WorkflowTask::query()->lockForUpdate()->findOrFail($replacement->id);
            $lockedRun = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);

            return WorkflowHistoryEvent::record($lockedRun, HistoryEventType::SignalApplied, [], $lockedTask);
        });
        $this->assertDatabaseHas(WorkflowTaskTurns::INPUTS_TABLE, [
            'workflow_run_id' => $run->id,
            'history_sequence' => $applied->sequence,
            'turn_sequence' => 1,
        ]);
        $this->assertDatabaseHas(WorkflowTaskTurns::TABLE, [
            'workflow_run_id' => $run->id,
            'turn_sequence' => 1,
            'history_end_sequence' => null,
        ]);

        $bundle = HistoryExport::forRun($run, schemaVersion: HistoryExport::TRACKED_SCHEMA_VERSION);
        self::assertSame($replacement->id, $bundle['workflow_task_open_turn']['workflow_task_id']);
        self::assertSame(1, $bundle['workflow_task_open_turn']['turn_sequence']);
        self::assertSame(
            '{}',
            json_encode($bundle['workflow_task_open_turn']['staged_patch_states'], JSON_THROW_ON_ERROR)
        );
        self::assertSame([[
            'history_sequence' => (int) $applied->sequence,
            'turn_sequence' => 1,
        ]], $bundle['workflow_task_turn_inputs']);
        self::assertFalse($bundle['history_complete']);
        $encoded = json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        self::assertTrue(BundleIntegrityVerifier::verifyJson($encoded)['integrity']['checksum_matches']);
    }

    public function testQueuedWorkflowClaimsAndClosesTwoTrackedTurns(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class);
        $workflow->start('Taylor');
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $initialCut = (int) $run->last_history_sequence;
        $first = $run->tasks()
            ->sole();

        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $this->assertSame(
            'workflow_task_turn_tracking_requires_embedded_queue',
            $bridge->claimStatus($first->id)['reason']
        );
        $this->assertSame(TaskStatus::Ready, $first->fresh()->status);
        $this->app->call([new RunWorkflowTask($first->id), 'handle']);

        $activity = $run->tasks()
            ->where('task_type', TaskType::Activity->value)->sole();
        $this->app->call([new RunActivityTask($activity->id), 'handle']);
        $second = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)->sole();
        $run->refresh();
        $successorCut = (int) $run->last_history_sequence;
        $this->app->call([new RunWorkflowTask($second->id), 'handle']);

        $rows = $run->getConnection()
            ->table(WorkflowTaskTurns::TABLE)->where('workflow_run_id', $run->id)
            ->orderBy('turn_sequence')
            ->get();
        $this->assertCount(2, $rows);
        $this->assertSame(RunStatus::Completed, $run->fresh()->status);
        $this->assertSame($initialCut, (int) $rows[0]->history_start_sequence);
        $this->assertLessThan($successorCut, (int) $rows[0]->history_end_sequence);
        $this->assertSame($successorCut, (int) $rows[1]->history_start_sequence);
        $this->assertSame((int) $run->fresh()->last_history_sequence, (int) $rows[1]->history_end_sequence);

        WorkflowRunRetentionCleanup::pruneRun($run);
        $this->assertDatabaseMissing(WorkflowTaskTurns::TABLE, [
            'workflow_run_id' => $run->id,
        ]);
        $this->assertTrue(WorkflowTaskTurns::tracking($run->fresh()));
    }

    public function testContinueAsNewStartsItsOwnTrackedOrdinal(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make(TestQueryContinueAsNewWorkflow::class);
        $workflow->start(0, 1);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $this->app->call([new RunWorkflowTask($run->tasks()->sole()->id), 'handle']);

        $workflow->refresh();
        $continued = WorkflowRun::query()->findOrFail($workflow->currentRunId());
        $this->assertNotSame($run->id, $continued->id);
        $this->assertTrue(WorkflowTaskTurns::tracking($continued));
        $this->app->call([new RunWorkflowTask($continued->tasks()->sole()->id), 'handle']);

        $rows = $run->getConnection()
            ->table(WorkflowTaskTurns::TABLE)->whereIn('workflow_run_id', [$run->id, $continued->id])
            ->get()
            ->keyBy('workflow_run_id');
        $this->assertCount(2, $rows);
        $this->assertSame(1, (int) $rows[$run->id]->turn_sequence);
        $this->assertSame(1, (int) $rows[$continued->id]->turn_sequence);
        $this->assertSame((int) $run->fresh()->last_history_sequence, (int) $rows[$run->id]->history_end_sequence);
        $this->assertSame(
            (int) $continued->fresh()
->last_history_sequence,
            (int) $rows[$continued->id]->history_end_sequence
        );
    }

    /**
     * @return iterable<array{bool}>
     */
    public static function failureBoundaries(): iterable
    {
        yield 'workflow failure closes its turn' => [false];
        yield 'lease exhaustion leaves its turn open' => [true];
    }

    #[DataProvider('failureBoundaries')]
    public function testWorkflowFailureAndLeaseExhaustionHaveDifferentBoundaries(bool $leaseExhausted): void
    {
        config([
            'queue.default' => 'database',
            'workflows.v2.workflow_task_lost_leases.fail_run' => true,
            'workflows.v2.workflow_task_lost_leases.attention_threshold' => 3,
        ]);
        Queue::fake();
        $workflow = WorkflowStub::make(TestImmediateFailureWorkflow::class);
        $workflow->start();
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $task = $run->tasks()
            ->sole();
        if ($leaseExhausted) {
            $task->forceFill([
                'lost_lease_count' => 3,
            ])->save();
        }
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);

        $run->refresh();
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertDatabaseHas(WorkflowTaskTurns::TABLE, [
            'workflow_run_id' => $run->id,
            'turn_sequence' => 1,
            'history_end_sequence' => $leaseExhausted ? null : $run->last_history_sequence,
        ]);
    }

    public function testCompletedCancellationCleanupClosesItsTurn(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make(TestCooperativeWaitCleanupWorkflow::class);
        $workflow->start('signal');
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $initial = $run->tasks()
            ->sole();
        $this->app->call([new RunWorkflowTask($initial->id), 'handle']);
        $this->assertTrue($workflow->requestCancellation('finish cleanup', 30)->accepted());

        $delivery = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($delivery->id), 'handle']);
        $activity = $run->tasks()
            ->where('task_type', TaskType::Activity->value)->sole();
        $this->app->call([new RunActivityTask($activity->id), 'handle']);
        $cleanup = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($cleanup->id), 'handle']);

        $run->refresh();
        $this->assertSame(RunStatus::Cancelled, $run->status);
        $this->assertDatabaseHas(WorkflowTaskTurns::TABLE, [
            'workflow_run_id' => $run->id,
            'turn_sequence' => 3,
            'history_end_sequence' => $run->last_history_sequence,
        ]);
    }

    public function testAnOpenTurnKeepsItsCutThroughCheckpointAndReplacement(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class);
        $workflow->start('Taylor');
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $task = $run->tasks()
            ->sole();
        $initialCut = (int) $run->last_history_sequence;

        $run->getConnection()
            ->transaction(static function () use ($run, $task, $initialCut): void {
                $task = WorkflowTask::query()->lockForUpdate()->findOrFail($task->id);
                $run = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
                $turn = [
                    'turn_sequence' => 1,
                    'history_start_sequence' => $initialCut,
                    'history_end_sequence' => null,
                ];
                self::assertSame($turn, WorkflowTaskTurns::claim($run, $task));

                WorkflowHistoryEvent::record($run, HistoryEventType::RepairRequested, [], $task);
                self::assertGreaterThan($initialCut, (int) $run->last_history_sequence);
                self::assertSame($turn, WorkflowTaskTurns::claim($run, $task));

                $replacement = $task->replicate();
                $replacement->save();
                self::assertNull(WorkflowTaskTurns::claim($run, $replacement));
                $task->forceFill([
                    'status' => TaskStatus::Completed,
                ])->save();
                WorkflowTaskTurns::replace($run, $task, $replacement);
                self::assertNull(WorkflowTaskTurns::claim($run, $task));
                self::assertSame($turn, WorkflowTaskTurns::claim($run, $replacement));

                WorkflowTaskTurns::advance($run, $replacement);
                $successor = $task->replicate();
                $successor->forceFill([
                    'status' => TaskStatus::Ready,
                ])->save();
                self::assertSame([
                    'turn_sequence' => 2,
                    'history_start_sequence' => (int) $run->last_history_sequence,
                    'history_end_sequence' => null,
                ], WorkflowTaskTurns::claim($run, $successor));
            });

        $rows = $run->getConnection()
            ->table(WorkflowTaskTurns::TABLE)->where('workflow_run_id', $run->id)
            ->orderBy('turn_sequence')
            ->get();
        self::assertCount(2, $rows);
        self::assertSame((int) $rows[0]->history_end_sequence, (int) $rows[1]->history_start_sequence);
        self::assertNull($rows[1]->history_end_sequence);
    }

    public function testAnUncommittedAdvanceAllowsTheOriginalTurnToBeClaimedAgain(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class);
        $workflow->start('Taylor');
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $task = $run->tasks()
            ->sole();
        $connection = $run->getConnection();
        $expected = $connection->transaction(static function () use ($run, $task): ?array {
            $lockedTask = WorkflowTask::query()->lockForUpdate()->findOrFail($task->id);
            $lockedRun = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);

            return WorkflowTaskTurns::claim($lockedRun, $lockedTask);
        });
        self::assertIsArray($expected);

        try {
            $connection->transaction(static function () use ($run, $task): void {
                $lockedTask = WorkflowTask::query()->lockForUpdate()->findOrFail($task->id);
                $lockedRun = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
                WorkflowTaskTurns::advance($lockedRun, $lockedTask);

                throw new RuntimeException('completion rolled back');
            });
            self::fail('Expected the completion to roll back.');
        } catch (RuntimeException $exception) {
            self::assertSame('completion rolled back', $exception->getMessage());
        }

        $actual = $connection->transaction(static function () use ($run, $task): ?array {
            $lockedTask = WorkflowTask::query()->lockForUpdate()->findOrFail($task->id);
            $lockedRun = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);

            return WorkflowTaskTurns::claim($lockedRun, $lockedTask);
        });
        self::assertSame($expected, $actual);
    }
}
