<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Fixtures\V2\TestCancelledSignalReawaitWorkflow;
use Tests\Fixtures\V2\TestCooperativeActivityCleanupWorkflow;
use Tests\Fixtures\V2\TestCooperativeChildCleanupWorkflow;
use Tests\Fixtures\V2\TestCooperativeNormalCleanupWorkflow;
use Tests\Fixtures\V2\TestCooperativeParallelCleanupWorkflow;
use Tests\Fixtures\V2\TestCooperativeRetryCleanupWorkflow;
use Tests\Fixtures\V2\TestCooperativeSelectionCleanupWorkflow;
use Tests\Fixtures\V2\TestCooperativeWaitCleanupWorkflow;
use Tests\Fixtures\V2\TestFinallyCleanupWorkflow;
use Tests\Fixtures\V2\TestGreetingActivity;
use Tests\Support\ProcessFork;
use Tests\TestCase;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\WorkflowCancellationRequestedException;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityCall;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\RunDetailView;
use Workflow\V2\Support\WorkflowFiberRunner;
use Workflow\V2\TaskWatchdog;
use Workflow\V2\WorkflowStub;

final class V2FinallyCleanupTest extends TestCase
{
    public function testQueuedFinallyCleanupSurvivesTaskDisposalAndColdReplay(): void
    {
        foreach ([false, true] as $fail) {
            $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
            $workflow->start($fail);
            $this->waitForWorkflow(
                $workflow,
                static fn (WorkflowStub $workflow): bool => $workflow->refresh()
                    ->completed(),
                'completed'
            );

            $this->assertSame($fail ? 'handled' : 'success', $workflow->output());
            $this->assertSame([
                'cleanup' => 'Hello, cleanup!',
            ], $workflow->memo());
            $events = WorkflowHistoryEvent::query()->where('workflow_run_id', $workflow->runId())
                ->orderBy('sequence')
                ->get();
            $types = $events->map(static fn (WorkflowHistoryEvent $event): string => $event->event_type->value)
                ->all();
            $this->assertSame([
                'StartAccepted',
                'WorkflowStarted',
                'ActivityScheduled',
                'ActivityStarted',
                $fail ? 'ActivityFailed' : 'ActivityCompleted',
                ...($fail ? ['FailureHandled'] : []),
                'ActivityScheduled',
                'ActivityStarted',
                'ActivityCompleted',
                'TimerScheduled',
                'TimerFired',
                'MemoUpserted',
                'WorkflowCompleted',
            ], $types);

            $database = config('database.connections.' . config('database.default'));
            $this->assertIsArray($database);
            $replay = new Process([PHP_BINARY, __DIR__ . '/../../Fixtures/V2/finally_cold_replay.php'], env: [
                'FINALLY_DB_CONFIG' => json_encode($database, JSON_THROW_ON_ERROR),
                'FINALLY_RUN_ID' => $workflow->runId(),
                'FINALLY_FAIL' => $fail ? '1' : '0',
            ]);
            $replay->mustRun();

            $this->assertSame([
                'completed' => true,
                'result' => $workflow->output(),
                'history_events' => count($types),
            ], json_decode($replay->getOutput(), true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame(count($types), WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $workflow->runId())
                ->count());
        }
    }

    public function testRunCancellationAndTerminationDoNotExecuteFinallyCleanup(): void
    {
        foreach (['cancel', 'terminate'] as $command) {
            $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
            $workflow->start(false, 3600);
            $this->waitForWorkflow(
                $workflow,
                static fn (WorkflowStub $workflow): bool => $workflow->refresh()
                    ->summary()?->wait_kind === 'timer',
                'waiting on timer'
            );

            $this->assertTrue($workflow->{$command}()->accepted());
            $this->assertSame($command === 'cancel' ? 'cancelled' : 'terminated', $workflow->refresh()->status());
            $this->assertSame([], $workflow->memo());
            $this->assertDatabaseMissing('workflow_history_events', [
                'workflow_run_id' => $workflow->runId(),
                'event_type' => 'ActivityScheduled',
            ]);
            $this->assertDatabaseMissing('workflow_history_events', [
                'workflow_run_id' => $workflow->runId(),
                'event_type' => 'MemoUpserted',
            ]);
        }
    }

    public function testCooperativeCancellationRequestIsDurableAndIdempotent(): void
    {
        $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
        $workflow->start(false, 3600);
        $this->waitForWorkflow(
            $workflow,
            static fn (WorkflowStub $workflow): bool => $workflow->refresh()
                ->summary()?->wait_kind === 'timer',
            'waiting on timer'
        );

        $first = $workflow->requestCancellation('maintenance', 60);
        $second = $workflow->requestCancellation('ignored duplicate', 120);

        $this->assertTrue($first->accepted());
        $this->assertSame($first->commandId(), $second->commandId());
        $this->assertSame(CommandType::RequestCancellation->value, $first->type());
        $this->assertSame(CommandOutcome::CancellationRequested->value, $first->outcome());
        $this->assertNotSame('cancelled', $workflow->refresh()->status());
        $this->assertSame(1, WorkflowCommand::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('command_type', CommandType::RequestCancellation->value)
            ->count());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('event_type', HistoryEventType::CooperativeCancellationRequested->value)
            ->count());

        $command = WorkflowCommand::query()->findOrFail($first->commandId());
        $this->assertSame($command->id, $workflow->run()?->cancellation_request_command_id);
        $this->assertEquals(60, $workflow->run()?->cancellation_requested_at
            ?->diffInSeconds($workflow->run()?->cancellation_deadline_at));
    }

    public function testCooperativeCancellationRunsDurableFinallyCleanupAfterTimerWait(): void
    {
        $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
        $workflow->start(false, 3600);
        $this->waitForWorkflow(
            $workflow,
            static fn (WorkflowStub $workflow): bool => $workflow->refresh()
                ->summary()?->wait_kind === 'timer',
            'waiting on timer'
        );

        self::stopWorkers();
        $request = $workflow->requestCancellation('stop', 60);
        $this->assertTrue($request->accepted());
        self::restartQueueWorkers();
        $this->waitForWorkflow(
            $workflow,
            static fn (WorkflowStub $workflow): bool => $workflow->refresh()
                ->cancelled(),
            'cancelled after cleanup'
        );

        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $types = WorkflowHistoryEvent::query()->where('workflow_run_id', $workflow->runId())
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): string => $event->event_type->value)
            ->all();
        $this->assertContains(HistoryEventType::CooperativeCancellationRequested->value, $types);
        $this->assertContains(HistoryEventType::CooperativeCancellationDelivered->value, $types);
        $this->assertContains(HistoryEventType::TimerCancelled->value, $types);
        $this->assertContains(HistoryEventType::MemoUpserted->value, $types);
        $this->assertContains(HistoryEventType::WorkflowCancelled->value, $types);
        $this->assertSame(0, WorkflowCommand::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('command_type', CommandType::Cancel->value)
            ->count());
        $terminalEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->firstOrFail();
        $this->assertSame($request->commandId(), $terminalEvent->workflow_command_id);
    }

    public function testCooperativeCancellationInterruptsActivityWaitAndCompletesCleanup(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeActivityCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);

        $pendingRun = WorkflowRun::query()->findOrFail($runId);
        $this->assertFalse($pendingRun->status->isTerminal());
        $detail = RunDetailView::forRun($pendingRun);
        $this->assertContains(CommandType::RequestCancellation->value, array_column($detail['commands'], 'type'));
        $export = HistoryExport::forRun($pendingRun);
        $this->assertContains(CommandType::RequestCancellation->value, array_column($export['commands'], 'type'));
        $this->assertContains(
            HistoryEventType::CooperativeCancellationDelivered->value,
            array_column($export['history_events'], 'type'),
        );

        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::ActivityCancelled->value)
            ->count());
        $this->assertSame(1, WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Activity->value)
            ->where('status', TaskStatus::Cancelled->value)
            ->count());

        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());

        $database = config('database.connections.' . config('database.default'));
        $this->assertIsArray($database);
        $replay = new Process([PHP_BINARY, __DIR__ . '/../../Fixtures/V2/cooperative_cold_replay.php'], env: [
            'COOPERATIVE_DB_CONFIG' => json_encode($database, JSON_THROW_ON_ERROR),
            'COOPERATIVE_RUN_ID' => $runId,
        ]);
        $replay->mustRun();
        $replayed = json_decode($replay->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(WorkflowCancellationRequestedException::class, $replayed['terminal_exception']);
        $this->assertSame(WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->count(), $replayed['history_events']);
    }

    public function testCooperativeCancellationInterruptsSignalAndConditionWaits(): void
    {
        Queue::fake();

        foreach (['signal', 'condition'] as $waitKind) {
            $workflow = WorkflowStub::make(TestCooperativeWaitCleanupWorkflow::class);
            $workflow->start($waitKind);
            $runId = $workflow->runId();
            $this->assertIsString($runId);
            $this->runReadyTask($runId, TaskType::Workflow);

            $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
            $this->runReadyTask($runId, TaskType::Workflow);
            $this->runReadyTask($runId, TaskType::Activity);
            $this->runReadyTask($runId, TaskType::Workflow);

            $this->assertTrue($workflow->refresh()->cancelled());
            $this->assertSame([
                'cleanup' => 'Hello, cleanup!',
            ], $workflow->memo());
            $this->assertSame(1, WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
                ->count());
        }
    }

    /**
     * #1315: the derived signal-wait view treats a wait interrupted by
     * cancellation delivery as ended, but the executor's step cursor keeps
     * reading it as it always has. Workflow code here catches the delivery
     * at a signal wait and waits for the same signal again. An update applied
     * while the first wait was open records its handler's step cursor; every
     * later replay re-applies it at that wait, and must see the same cursor.
     */
    public function testReplayKeepsTheStepCursorAtASignalWaitInterruptedByDelivery(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCancelledSignalReawaitWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);

        $mark = $workflow->submitUpdate('mark');
        $this->assertTrue($mark->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->assertSame(2, $workflow->inspectUpdate($mark->updateId())->result());

        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->orderBy('sequence')
            ->get();
        $this->assertSame(
            [1, 2],
            $opened->map(static fn (WorkflowHistoryEvent $event): int => $event->payload['sequence'])
                ->all()
        );
        $delivered = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
            ->sole();
        $this->assertSame('signal', $delivered->payload['call_kind']);
        $this->assertSame(1, $delivered->payload['sequence']);

        // The second wait is a new occurrence, so a signal now resolves it
        // and not the interrupted wait.
        $this->assertNotSame($opened[0]->payload['signal_wait_id'], $opened[1]->payload['signal_wait_id']);
        $signal = $workflow->refresh()
            ->attemptSignal('approve', 'yes');
        $this->assertTrue($signal->accepted());
        $this->assertSame(
            $opened[1]->payload['signal_wait_id'],
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::SignalReceived->value)
                ->sole()
                ->payload['signal_wait_id'],
        );
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);

        // Neither wait is open or has a pending signal when this task
        // replays the interrupted one, so only the replay view keeps the
        // cursor the update saw when it was applied.
        $this->runReadyTask($runId, TaskType::Workflow);

        $memo = $workflow->refresh()
            ->memo();
        $this->assertSame([
            'marked_at' => 2,
        ], $memo);
        $this->assertSame([
            'StartAccepted',
            'WorkflowStarted',
            'SignalWaitOpened',
            'UpdateAccepted',
            'UpdateApplied',
            'UpdateCompleted',
            'MessageCursorAdvanced',
            'CooperativeCancellationRequested',
            'CooperativeCancellationDelivered',
            'SignalWaitOpened',
            'SignalReceived',
            'MessageCursorAdvanced',
            'SignalApplied',
            'ActivityScheduled',
            'ActivityStarted',
            'ActivityCompleted',
            'MemoUpserted',
        ], array_slice(WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->orderBy('sequence')
            ->pluck('event_type')
            ->map(static fn (mixed $type): string => $type instanceof HistoryEventType ? $type->value : (string) $type)
            ->all(), 0, 17));
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('status', TaskStatus::Failed->value)
            ->count());
    }

    public function testCooperativeCancellationInterruptsChildWaitAndAppliesParentClosePolicy(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeChildCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);

        $link = WorkflowLink::query()->where('parent_workflow_run_id', $runId)->firstOrFail();
        $child = WorkflowStub::load($link->child_workflow_instance_id);
        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $this->assertTrue($child->refresh()->cancelled());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
            ->count());
    }

    public function testCooperativeCancellationInterruptsParallelWaitWithoutRepeatingCompletedActivity(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeParallelCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::TimerCancelled->value)
            ->count());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
            ->count());
    }

    public function testCancellationBeforeParallelSchedulingOnlySchedulesCleanup(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeParallelCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->count());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->count());

        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
    }

    public function testCompletedParallelGroupBeforeRequestStillRunsShieldedCleanup(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeParallelCleanupWorkflow::class);
        $workflow->start(false);
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Activity);

        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
            ->count());
    }

    public function testCancellationRequestedDuringNormalFinallyWaitsForShieldedCleanup(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeNormalCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
            ->count());
    }

    public function testCompletedActivityBeforeRequestStillRunsShieldedFinally(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeNormalCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);

        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $this->assertSame(2, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::ActivityCompleted->value)
            ->count());
    }

    public function testCooperativeCancellationInterruptsSelectedHandleWait(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeSelectionCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);

        $history = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => [
                'id' => $event->id,
                'sequence' => $event->sequence,
                'event_type' => $event->event_type->value,
                'payload' => $event->payload,
                'recorded_at' => $event->recorded_at?->toIso8601String(),
            ])->all();
        $replayed = WorkflowFiberRunner::forClass(
            TestCooperativeSelectionCleanupWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            'avro',
            $history,
        )->step();
        $this->assertSame([], $replayed->commands);
        $this->assertInstanceOf(ActivityCall::class, $replayed->yielded);
        $this->assertSame(TestGreetingActivity::class, $replayed->yielded->activity);

        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)
            ->where('payload->call_kind', 'selection_handle')
            ->count());
    }

    public function testCooperativeCleanupActivityRetriesBeforeTerminalCancellation(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeRetryCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->assertTrue($workflow->requestCancellation('stop', 60)->accepted());
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->runReadyTask($runId, TaskType::Activity);
        $this->assertFalse($workflow->refresh()->cancelled());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::ActivityRetryScheduled->value)
            ->count());

        try {
            Carbon::setTestNow(now()->addSeconds(6));
            $this->runReadyTask($runId, TaskType::Activity);
            $this->runReadyTask($runId, TaskType::Workflow);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
    }

    public function testTerminationDuringCooperativeCleanupRemainsImmediate(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeActivityCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $workflow->requestCancellation('stop', 60);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($workflow->terminate('force stop')->accepted());
        $this->assertSame('terminated', $workflow->refresh()->status());
        $this->assertSame([], $workflow->memo());
        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $runId,
            'event_type' => HistoryEventType::MemoUpserted->value,
        ]);
    }

    public function testConcurrentCancellationRequestAndTerminationSerializeAtTheInstance(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('MySQL row locks and process control are required.');
        }

        Queue::fake();

        foreach ([true, false] as $requestFirst) {
            $workflow = WorkflowStub::make(TestCooperativeActivityCleanupWorkflow::class);
            $workflow->start();
            $runId = $workflow->runId();
            $this->assertIsString($runId);
            $this->runReadyTask($runId, TaskType::Workflow);

            $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $this->assertIsArray($sockets);
            DB::purge();
            $pid = ProcessFork::fork();
            $this->assertNotSame(-1, $pid);

            if ($pid === 0) {
                fclose($sockets[0]);
                try {
                    DB::reconnect();
                    if (fgets($sockets[1]) !== "go\n") {
                        throw new \RuntimeException('Missing race start signal.');
                    }

                    fwrite($sockets[1], "attempt\n");
                    $childWorkflow = WorkflowStub::load($workflow->id());
                    $result = $requestFirst
                        ? $childWorkflow->attemptTerminate('forced')
                        : $childWorkflow->attemptRequestCancellation('stop', 60);
                    fwrite($sockets[1], json_encode([
                        'accepted' => $result->accepted(),
                        'rejection_reason' => $result->rejectionReason(),
                    ], JSON_THROW_ON_ERROR) . "\n");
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
                DB::reconnect();
                DB::transaction(function () use ($workflow, $requestFirst, $sockets): void {
                    WorkflowInstance::query()->lockForUpdate()->findOrFail($workflow->id());
                    fwrite($sockets[0], "go\n");
                    $this->assertSame("attempt\n", fgets($sockets[0]));

                    $result = $requestFirst
                        ? $workflow->attemptRequestCancellation('stop', 60)
                        : $workflow->attemptTerminate('forced');
                    $this->assertTrue($result->accepted());

                    $read = [$sockets[0]];
                    $write = null;
                    $except = null;
                    $this->assertSame(0, stream_select($read, $write, $except, 0, 200_000));
                });

                $childResult = json_decode((string) fgets($sockets[0]), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($requestFirst, $childResult['accepted']);
                $this->assertSame($requestFirst ? null : 'run_not_active', $childResult['rejection_reason']);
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

            $this->assertSame('terminated', $workflow->refresh()->status());
            $this->assertSame($requestFirst ? 1 : 0, WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::CooperativeCancellationRequested->value)
                ->count());
            $this->assertSame(1, WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::WorkflowTerminated->value)
                ->count());
            $this->assertSame([], $workflow->memo());
        }
    }

    public function testCleanupCompletionDoesNotAcquireInstanceLockWhileHoldingRunLock(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('MySQL row locks and process control are required.');
        }

        Queue::fake();
        $workflow = WorkflowStub::make(TestCooperativeActivityCleanupWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $workflow->requestCancellation('stop', 60);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        DB::purge();
        $pid = ProcessFork::fork();
        $this->assertNotSame(-1, $pid);

        if ($pid === 0) {
            fclose($sockets[0]);
            try {
                DB::reconnect();
                if (fgets($sockets[1]) !== "go\n") {
                    throw new \RuntimeException('Missing lock-race start signal.');
                }

                DB::transaction(static function () use ($workflow, $runId, $sockets): void {
                    WorkflowInstance::query()->lockForUpdate()->findOrFail($workflow->id());
                    fwrite($sockets[1], "instance_locked\n");
                    WorkflowRun::query()->lockForUpdate()->findOrFail($runId);
                });
                fwrite($sockets[1], "done\n");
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
            DB::reconnect();
            DB::transaction(function () use ($workflow, $runId, $sockets): void {
                WorkflowRun::query()->lockForUpdate()->findOrFail($runId);
                fwrite($sockets[0], "go\n");
                $this->assertSame("instance_locked\n", fgets($sockets[0]));
                $this->runReadyTask($runId, TaskType::Workflow);
                $this->assertTrue($workflow->refresh()->cancelled());
            });

            $this->assertSame("done\n", fgets($sockets[0]));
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

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([
            'cleanup' => 'Hello, cleanup!',
        ], $workflow->memo());
    }

    public function testFailedCooperativeCleanupIsVisibleAsRunFailure(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestCooperativeRetryCleanupWorkflow::class);
        $workflow->start(true);
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $workflow->requestCancellation('stop', 60);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertSame('failed', $workflow->refresh()->status());
        $this->assertSame([], $workflow->memo());
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::WorkflowFailed->value)
            ->count());
    }

    public function testExpiredCleanupDeadlineFallsBackToTerminalCancellation(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
        $workflow->start(false, 3600);
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $request = $workflow->requestCancellation('stop', 1);

        try {
            Carbon::setTestNow($workflow->run()?->cancellation_deadline_at?->copy()->addSecond());
            $this->runReadyTask($runId, TaskType::Workflow);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([], $workflow->memo());
        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $runId,
            'event_type' => HistoryEventType::CooperativeCancellationDelivered->value,
        ]);
        $terminalEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->firstOrFail();
        $this->assertSame($request->commandId(), $terminalEvent->workflow_command_id);
    }

    public function testWatchdogEnforcesDeadlineWhileCleanupTimerIsPending(): void
    {
        Queue::fake();

        $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
        $workflow->start(false, 3600);
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $workflow->requestCancellation('stop', 60);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        try {
            Carbon::setTestNow($workflow->run()?->cancellation_deadline_at?->copy()->addSecond());
            $report = TaskWatchdog::runPass(respectThrottle: false, runIds: [$runId]);
            $this->assertSame(1, $report['deadline_expired_candidates']);
            $this->assertSame(0, $report['deadline_expired_tasks_created']);
            $this->assertSame(1, $report['cancellation_deadlines_enforced']);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertTrue($workflow->refresh()->cancelled());
        $this->assertSame([], $workflow->memo());
    }

    public function testWatchdogClosesExpiredCleanupWithoutACompatibleWorker(): void
    {
        Queue::fake();

        foreach ([TaskStatus::Ready, TaskStatus::Leased] as $status) {
            $workflow = WorkflowStub::make(TestFinallyCleanupWorkflow::class);
            $workflow->start(false, 3600);
            $runId = $workflow->runId();
            $this->assertIsString($runId);
            $this->runReadyTask($runId, TaskType::Workflow);
            $request = $workflow->requestCancellation('stop unavailable worker', 60);
            $run = WorkflowRun::query()->findOrFail($runId);
            $run->forceFill([
                'compatibility' => 'foreign-sdk-cleanup',
            ])->save();
            $task = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)->sole();
            $task->forceFill([
                'status' => $status,
                'compatibility' => 'foreign-sdk-cleanup',
                'lease_owner' => $status === TaskStatus::Leased ? 'departed-sdk-worker' : null,
                'lease_expires_at' => $status === TaskStatus::Leased
                    ? $run->cancellation_deadline_at->copy()
                        ->addMinutes(5) : null,
            ])->save();

            $before = TaskWatchdog::runPass(respectThrottle: false, runIds: [$runId]);
            $this->assertSame(0, $before['cancellation_deadlines_enforced']);
            $this->assertFalse($workflow->refresh()->cancelled());

            try {
                Carbon::setTestNow($run->cancellation_deadline_at->copy()->addSecond());
                $report = TaskWatchdog::runPass(respectThrottle: false, runIds: [$runId]);
                $this->assertSame(1, $report['cancellation_deadlines_enforced']);
                $this->assertSame([], $report['deadline_expired_failures']);
                $this->assertTrue($workflow->refresh()->cancelled());
                $this->assertSame(TaskStatus::Cancelled, $task->fresh()->status);
                $this->assertNull($task->fresh()->lease_expires_at);
                $terminal = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                    ->where('event_type', HistoryEventType::WorkflowCancelled->value)->sole();
                $this->assertSame($request->commandId(), $terminal->workflow_command_id);
                $this->assertSame('Cooperative cancellation cleanup deadline expired.', $terminal->payload['reason']);
                $this->assertSame([], $workflow->memo());
                $again = TaskWatchdog::runPass(respectThrottle: false, runIds: [$runId]);
                $this->assertSame(0, $again['cancellation_deadlines_enforced']);
                $this->assertSame(1, WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                    ->where('event_type', HistoryEventType::WorkflowCancelled->value)->count());
            } finally {
                Carbon::setTestNow();
            }
        }
    }

    private function runReadyTask(string $runId, TaskType $type): void
    {
        /** @var WorkflowTask|null $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', $type->value)
            ->where('status', TaskStatus::Ready->value)
            ->orderBy('created_at')
            ->first();

        if (! $task instanceof WorkflowTask) {
            $this->fail(sprintf('Expected ready %s task for run %s.', $type->value, $runId));
        }

        $job = match ($type) {
            TaskType::Workflow => new RunWorkflowTask($task->id),
            TaskType::Activity => new RunActivityTask($task->id),
            default => throw new \LogicException('Unexpected test task type.'),
        };
        $this->app->call([$job, 'handle']);
    }
}
