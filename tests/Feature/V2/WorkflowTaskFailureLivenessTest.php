<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\V2\TestAuthoredRetryReplayWorkflow;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\TestCase;
use Workflow\V2\Contracts\WorkflowControlPlane;
use Workflow\V2\Contracts\WorkflowTaskBridge;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityOptions;
use Workflow\V2\Support\HealthCheck;
use Workflow\V2\Support\TaskRepair;
use Workflow\V2\Support\WorkflowTaskProblem;
use Workflow\V2\WorkflowStub;

final class WorkflowTaskFailureLivenessTest extends TestCase
{
    protected function tearDown(): void
    {
        TestAuthoredRetryReplayWorkflow::$overrides = null;
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testServiceWorkerFailuresAndRepairKeepHistoricalAndActiveProblemsDistinct(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        Carbon::setTestNow('2026-11-05T03:00:00Z');
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'workflow-task-failure-classification');
        $workflow->start('Taylor');
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $this->assertSame([
            'open' => true,
            'liveness' => 'workflow_task_ready',
            'task_problem' => false,
            'badge' => null,
            'repair_needed' => 0,
            'resume_health' => 'ok',
        ], $this->classificationFor($runId));

        for ($failure = 1; $failure <= 2; ++$failure) {
            $task = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)->sole();
            $this->assertNotNull($bridge->claim($task->id, 'source-classification-worker'));
            Carbon::setTestNow(now()->addSecond());
            $result = $bridge->fail($task->id, 'Synthetic service replay failure');
            $this->assertTrue($result['recorded']);
            $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
            $this->assertFalse((bool) ($task->fresh()->payload['replay_blocked'] ?? false));
            $this->assertSame([
                'open' => true,
                'liveness' => 'repair_needed',
                'task_problem' => true,
                'badge' => 'active',
                'repair_needed' => 1,
                'resume_health' => 'warning',
            ], $this->classificationFor($runId));

            Carbon::setTestNow(now()->addSecond());
            $this->assertTrue($workflow->repair()->accepted());
            $this->assertSame([
                'open' => true,
                'liveness' => 'workflow_task_ready',
                'task_problem' => true,
                'badge' => 'history',
                'repair_needed' => 0,
                'resume_health' => 'ok',
            ], $this->classificationFor($runId));
        }

        $this->assertTrue($workflow->terminate('Source classification closure')->accepted());
        $this->assertSame([
            'open' => false,
            'liveness' => 'closed',
            'task_problem' => true,
            'badge' => 'history',
            'repair_needed' => 0,
            'resume_health' => 'ok',
        ], $this->classificationFor($runId));
    }

    public function testEmbeddedReplayBlockClearsOnCompatibleRepairAndCompletion(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        Carbon::setTestNow('2026-11-05T03:00:00Z');
        $workflow = WorkflowStub::make(TestAuthoredRetryReplayWorkflow::class, 'embedded-replay-block-classification');
        $workflow->start(120, 'direct');
        $runId = $workflow->runId();
        $this->assertIsString($runId);
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->runReadyTask($runId, TaskType::Activity);

        TestAuthoredRetryReplayWorkflow::$overrides = new ActivityOptions(
            startToCloseTimeout: 120,
            scheduleToCloseTimeout: 600,
            maxAttempts: 1,
            backoff: [1, 2, 5, 10, 15, 30, 60, 121],
        );
        $blocked = $this->runReadyTask($runId, TaskType::Workflow);
        $this->assertSame(TaskStatus::Failed, $blocked->fresh()->status);
        $this->assertTrue($blocked->fresh()->payload['replay_blocked']);
        $this->assertSame([
            'open' => true,
            'liveness' => 'workflow_replay_blocked',
            'task_problem' => true,
            'badge' => 'replay_blocked',
            'repair_needed' => 0,
            'resume_health' => 'ok',
        ], $this->classificationFor($runId));
        $this->assertSame([1, 'warning'], $this->replayBlockedMetrics());

        TestAuthoredRetryReplayWorkflow::$overrides = null;
        $this->assertTrue($workflow->attemptRepair()->accepted());
        $this->assertSame([0, 'ok'], $this->replayBlockedMetrics());
        $this->assertSame([
            'open' => true,
            'liveness' => 'workflow_task_ready',
            'task_problem' => true,
            'badge' => 'history',
            'repair_needed' => 0,
            'resume_health' => 'ok',
        ], $this->classificationFor($runId));
        $this->runReadyTask($runId, TaskType::Workflow);
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame([
            'open' => false,
            'liveness' => 'closed',
            'task_problem' => true,
            'badge' => 'history',
            'repair_needed' => 0,
            'resume_health' => 'ok',
        ], $this->classificationFor($runId));
    }

    public function testTargetedFaultBackoffRepairReplaysItsReceiptWithoutAdvancingAnotherRetry(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        Carbon::setTestNow('2026-11-05T03:00:00Z');

        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'targeted-fault-repair');
        $workflow->start('Taylor');
        $task = WorkflowTask::query()->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)->sole();
        $available = now()
            ->addSeconds(30);
        $task->forceFill([
            'available_at' => $available,
            'payload' => [
                ...$task->payload,
                TaskRepair::CONSECUTIVE_WORKFLOW_TASK_FAULTS => 1,
            ],
        ])->save();

        $control = $this->app->make(WorkflowControlPlane::class);
        $options = [
            'retry_task_id' => $task->id,
            'request_id' => 'deploy-1',
        ];
        $dispatches = Queue::pushed(RunWorkflowTask::class)->count();
        $repaired = $control->repair($workflow->id(), $options);
        $this->assertTrue($repaired['accepted']);
        $this->assertSame(CommandOutcome::RepairDispatched->value, $repaired['outcome']);
        $this->assertSame('deploy-1', $repaired['request_id']);
        $this->assertTrue($task->fresh()->available_at->equalTo(now()));
        Queue::assertPushedTimes(RunWorkflowTask::class, $dispatches + 1);

        $next = $task->replicate();
        $task->forceFill([
            'status' => TaskStatus::Failed,
        ])->save();
        $next->forceFill([
            'available_at' => $available,
            'payload' => [
                ...$task->payload,
                TaskRepair::CONSECUTIVE_WORKFLOW_TASK_FAULTS => 2,
            ],
        ])->save();

        $freshControl = $this->app->make(WorkflowControlPlane::class);
        $retained = $freshControl->repair($workflow->id(), $options);
        $this->assertTrue($retained['retained']);
        $this->assertSame($repaired['command_id'], $retained['command_id']);
        $conflict = $freshControl->repair($workflow->id(), array_replace($options, [
            'retry_task_id' => $next->id,
        ]));
        $this->assertSame(409, $conflict['status']);
        $this->assertSame($repaired['command_id'], $conflict['retained_command_id']);
        $this->assertTrue($next->fresh()->available_at->equalTo($available));
        Queue::assertPushedTimes(RunWorkflowTask::class, $dispatches + 1);
    }

    public static function targetedRepairContendedRows(): iterable
    {
        yield 'claimed task' => [false];
        yield 'continue-as-new run' => [true];
    }

    #[DataProvider('targetedRepairContendedRows')]
    public function testTargetedFaultBackoffRepairCanRetryTheSameRequestAfterContention(bool $lockRun): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two actual row-locking database connections are required.');
        }

        self::stopWorkers();
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        Carbon::setTestNow('2026-11-05T03:00:00Z');
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'targeted-fault-repair-contended');
        $workflow->start('Taylor');
        $task = WorkflowTask::query()->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)->sole();
        $available = now()
            ->addSeconds(30);
        $task->forceFill([
            'available_at' => $available,
            'payload' => [
                ...$task->payload,
                TaskRepair::CONSECUTIVE_WORKFLOW_TASK_FAULTS => 1,
            ],
        ])->save();

        $dispatches = Queue::pushed(RunWorkflowTask::class)->count();
        $commands = WorkflowCommand::query()->where('workflow_instance_id', $workflow->id());
        $before = $commands->count();
        $options = [
            'retry_task_id' => $task->id,
            'request_id' => 'contended-repair',
        ];
        $control = $this->app->make(WorkflowControlPlane::class);

        config([
            'database.connections.retry_blocker' => DB::connection()->getConfig(),
        ]);
        $blocker = DB::connection('retry_blocker');
        $locked = $lockRun ? WorkflowRun::query()->findOrFail($task->workflow_run_id) : $task;
        $blocker->beginTransaction();
        try {
            $blocker->table($locked->getTable())
                ->where('id', $locked->id)
                ->lockForUpdate()
                ->sole();
            if ($driver === 'pgsql') {
                DB::selectOne("select set_config('lock_timeout', '5s', false)");
            } else {
                DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
            }

            $started = hrtime(true);
            $busy = $control->repair($workflow->id(), $options);
            $this->assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
            $this->assertSame(409, $busy['status']);
            $this->assertSame('retry_task_busy', $busy['reason']);
            $this->assertNull($busy['workflow_command_id']);
            $this->assertSame($before, $commands->count());
            $this->assertTrue($task->fresh()->available_at->equalTo($available));
            Queue::assertPushedTimes(RunWorkflowTask::class, $dispatches);
        } finally {
            $blocker->rollBack();
            DB::purge('retry_blocker');
            if ($driver === 'pgsql') {
                DB::selectOne("select set_config('lock_timeout', '0', false)");
            } else {
                DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
            }
        }

        $repaired = $control->repair($workflow->id(), $options);
        $this->assertSame(CommandOutcome::RepairDispatched->value, $repaired['outcome']);
        $this->assertTrue($task->fresh()->available_at->equalTo(now()));
        $retained = $control->repair($workflow->id(), $options);
        $this->assertTrue($retained['retained']);
        $this->assertSame($repaired['workflow_command_id'], $retained['workflow_command_id']);
        $this->assertSame($before + 1, $commands->count());
        Queue::assertPushedTimes(RunWorkflowTask::class, $dispatches + 1);
    }

    public function testTargetedFaultBackoffRepairLeavesGenericLeasedAndReplayBlockedTasksAlone(): void
    {
        config()->set('queue.default', 'database');
        Queue::fake();
        Carbon::setTestNow('2026-11-05T03:00:00Z');
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'targeted-fault-repair-ineligible');
        $workflow->start('Taylor');

        $task = WorkflowTask::query()->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)->sole();
        $available = now()
            ->addSeconds(30);
        $cases = [
            'generic' => [TaskStatus::Ready, []],
            'leased' => [
                TaskStatus::Leased, [
                    TaskRepair::CONSECUTIVE_WORKFLOW_TASK_FAULTS => 1,
                ]],
            'replay-held' => [
                TaskStatus::Failed, [
                    'replay_blocked' => true,
                    TaskRepair::CONSECUTIVE_WORKFLOW_TASK_FAULTS => 1,
                ]],
        ];

        foreach ($cases as $key => [$status, $payload]) {
            $task->forceFill([
                'status' => $status,
                'available_at' => $available,
                'payload' => $payload,
            ])->save();
            $result = $workflow->attemptFaultBackoffRepair($task->id, $key);
            $this->assertTrue($result->accepted());
            $this->assertSame(CommandOutcome::RepairNotNeeded->value, $result->outcome());
            $this->assertTrue($task->fresh()->available_at->equalTo($available));
            $this->assertSame($status, $task->fresh()->status);
            $this->assertSame($result->commandId(), $workflow->attemptFaultBackoffRepair($task->id, $key)->commandId());
        }
    }

    private function runReadyTask(string $runId, TaskType $type): WorkflowTask
    {
        $task = WorkflowTask::query()->where('workflow_run_id', $runId)
            ->where('task_type', $type->value)
            ->where('status', TaskStatus::Ready->value)->sole();
        $job = $type === TaskType::Activity ? new RunActivityTask($task->id) : new RunWorkflowTask($task->id);
        $this->app->call([$job, 'handle']);

        return $task;
    }

    /**
     * @return array{open: bool, liveness: string|null, task_problem: bool, badge: string|null, repair_needed: int, resume_health: string}
     */
    /**
     * @return array{int, string}
     */
    private function replayBlockedMetrics(): array
    {
        $health = HealthCheck::snapshot();
        $checks = array_column($health['checks'], 'status', 'name');

        return [$health['operator_metrics']['runs']['replay_blocked'], $checks['replay_blocked_runs']];
    }

    private function classificationFor(string $runId): array
    {
        $run = WorkflowRun::query()->findOrFail($runId);
        $summary = WorkflowRunSummary::query()->findOrFail($runId);
        $health = HealthCheck::snapshot();
        $checks = array_column($health['checks'], 'status', 'name');
        $problem = WorkflowTaskProblem::metadata($summary->task_problem, $summary->liveness_state, $summary->wait_kind);

        return [
            'open' => ! $run->status->isTerminal(),
            'liveness' => $summary->liveness_state,
            'task_problem' => $summary->task_problem,
            'badge' => $problem['code'] ?? null,
            'repair_needed' => $health['operator_metrics']['runs']['repair_needed'],
            'resume_health' => $checks['durable_resume_paths'],
        ];
    }
}
