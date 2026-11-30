<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Workflow\V2\Activity;
use function Workflow\V2\activity;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityOptions;
use Workflow\V2\Support\ActivityTaskClaimer;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

final class V2ActivityEffectAdmissionContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config()
            ->set('workflows.v2.task_dispatch_mode', 'poll');
    }

    public function testQueuedRetryChangesThePhysicalTaskAndKeepsTheExecution(): void
    {
        $original = $this->scheduleActivity();
        $this->app->call([new RunActivityTask($original->id), 'handle']);

        $retry = $this->readyTask($original->workflow_run_id, TaskType::Activity);
        self::assertNotSame($original->id, $retry->id);
        $executionId = $original->payload['activity_execution_id'];
        self::assertSame($executionId, $retry->payload['activity_execution_id']);

        $this->travel(2)
            ->seconds();
        $this->app->call([new RunActivityTask($retry->id), 'handle']);

        $attempts = ActivityAttempt::query()->where('activity_execution_id', $executionId)
            ->orderBy('attempt_number')
            ->get();
        self::assertCount(2, $attempts);
        self::assertSame([1, 2], $attempts->pluck('attempt_number')->all());
        self::assertSame([$original->id, $retry->id], $attempts->pluck('workflow_task_id')->all());
        self::assertSame(
            [ActivityAttemptStatus::Failed, ActivityAttemptStatus::Completed],
            $attempts->pluck('status')
                ->all()
        );
        self::assertNotSame($attempts[0]->id, $attempts[1]->id);
    }

    public function testPublicMetadataBindingCanMatchRealClaimSelectors(): void
    {
        $task = $this->scheduleActivity();
        [$claim] = ActivityTaskClaimer::claim($task->id);
        self::assertNotNull($claim);

        $constructed = new TestEffectAdmissionRetryActivity();
        $constructed->bindRuntime(clone $claim->execution, clone $claim->run, $task->id);

        self::assertSame($claim->run->workflow_instance_id, $constructed->workflowId());
        self::assertSame($claim->run->id, $constructed->runId());
        self::assertSame($claim->execution->id, $constructed->activityId());
        self::assertSame($claim->attempt->id, $constructed->attemptId());
        self::assertArrayNotHasKey('effect_capability_verifier', $claim->attempt->toArray());
        self::assertSame([
            'workflow_task_id' => $task->id,
            'workflow_run_id' => $claim->run->id,
            'activity_execution_id' => $claim->execution->id,
            'activity_attempt_id' => $claim->attempt->id,
            'attempt_number' => 1,
            'lease_owner' => $task->id,
        ], $claim->identity());
    }

    public function testAPublicClaimCanReturnBeforeItsOwningTransactionCommits(): void
    {
        $task = $this->scheduleActivity();
        $database = $task->getConnection();
        self::assertSame(0, $database->transactionLevel());
        $database->beginTransaction();

        try {
            [$claim] = ActivityTaskClaimer::claim($task->id);
            self::assertNotNull($claim);
            self::assertSame($database, $claim->attempt->getConnection());
            self::assertSame(1, $database->transactionLevel());
            self::assertTrue($database->getPdo()->inTransaction());
            self::assertTrue(ActivityAttempt::query()->whereKey($claim->attempt->id)->exists());
            self::assertSame(TaskStatus::Leased, $task->refresh()->status);
        } finally {
            $database->rollBack();
        }

        self::assertSame(TaskStatus::Ready, $task->refresh()->status);
        self::assertFalse(ActivityAttempt::query()->where('workflow_task_id', $task->id)->exists());
    }

    public static function claimProcessLoss(): iterable
    {
        yield 'before root commit' => [false];
        yield 'after root commit' => [true];
    }

    #[DataProvider('claimProcessLoss')]
    public function testColdWorkerSeesOnlyCommittedClaimAfterProcessLoss(bool $commit): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Separate processes and signals are required.');
        }

        $task = $this->scheduleActivity();
        $database = $task->getConnection();
        if ($database->getDriverName() === 'sqlite' && $database->getDatabaseName() === ':memory:') {
            $this->markTestSkipped('Separate connections require a file-backed SQLite database.');
        }

        self::assertSame(0, $database->transactionLevel());
        $connectionName = $database->getName();
        DB::purge($connectionName);
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid, 'Could not start the claim worker.');

        if ($pid === 0) {
            $writer = DB::connection($connectionName);
            $writer->beginTransaction();
            [$claim] = ActivityTaskClaimer::claim($task->id, 'first-worker');
            if ($claim === null || $writer->transactionLevel() !== 1) {
                exit(1);
            }
            if ($commit) {
                $writer->commit();
            }

            posix_kill(getmypid(), SIGKILL);
            exit(2);
        }

        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $finished = pcntl_waitpid($pid, $status, WNOHANG);
            if ($finished === 0) {
                usleep(10_000);
            }
        } while ($finished === 0 && hrtime(true) < $deadline);

        if ($finished === 0) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            self::fail('Claim worker did not reach the process-loss cut.');
        }

        self::assertSame($pid, $finished);
        self::assertTrue(pcntl_wifsignaled($status));
        self::assertSame(SIGKILL, pcntl_wtermsig($status));
        self::assertSame($commit ? TaskStatus::Leased : TaskStatus::Ready, $task->refresh()->status);
        self::assertSame($commit ? 1 : 0, ActivityAttempt::query()->where('workflow_task_id', $task->id)->count());

        $cold = ActivityTaskClaimer::claimDetailed($task->id, 'cold-worker');
        if ($commit) {
            self::assertNull($cold['claim']);
            self::assertSame('task_not_ready', $cold['reason']);
            self::assertSame('first-worker', $task->refresh()->lease_owner);
        } else {
            self::assertNotNull($cold['claim']);
            self::assertSame(1, $cold['claim']->attempt->attempt_number);
            self::assertSame('cold-worker', $task->refresh()->lease_owner);
        }
    }

    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }

    private function scheduleActivity(): WorkflowTask
    {
        $workflow = WorkflowStub::make(TestEffectAdmissionRetryWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $workflowTask = $this->readyTask($runId, TaskType::Workflow);
        $this->app->call([new RunWorkflowTask($workflowTask->id), 'handle']);

        return $this->readyTask($runId, TaskType::Activity);
    }

    private function readyTask(string $runId, TaskType $type): WorkflowTask
    {
        return WorkflowTask::query()->where('workflow_run_id', $runId)
            ->where('task_type', $type->value)
            ->where('status', TaskStatus::Ready->value)->sole();
    }
}

final class TestEffectAdmissionRetryWorkflow extends Workflow
{
    public function handle(): string
    {
        return activity(TestEffectAdmissionRetryActivity::class, new ActivityOptions(maxAttempts: 2, backoff: [1]));
    }
}

final class TestEffectAdmissionRetryActivity extends Activity
{
    public function handle(): string
    {
        if ($this->attemptCount() === 1) {
            throw new RuntimeException('Retry the contract fixture.');
        }

        return 'completed';
    }
}
