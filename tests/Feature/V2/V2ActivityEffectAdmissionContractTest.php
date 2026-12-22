<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\ProcessFork;
use Tests\TestCase;
use Throwable;
use Workflow\V2\Activity;
use function Workflow\V2\activity;
use Workflow\V2\ActivityEffectCapability;
use Workflow\V2\ActivityEffectOutcomes;
use Workflow\V2\ActivityEffectReceipt;
use Workflow\V2\ActivityEffectResult;
use Workflow\V2\Attributes\Signal;
use function Workflow\V2\await;
use function Workflow\V2\continueAsNew;
use Workflow\V2\Contracts\ActivityEffectOutcomeAuthorizer;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use function Workflow\V2\select;
use Workflow\V2\Support\ActivityEffectWriter;
use Workflow\V2\Support\ActivityOptions;
use Workflow\V2\Support\ActivityTaskClaimer;
use Workflow\V2\Support\WorkflowRunRetentionCleanup;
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

    protected function tearDown(): void
    {
        TestEffectAdmissionRetryActivity::$duringHandler = null;
        TestEffectAdmissionRaceActivity::$duringHandler = null;
        parent::tearDown();
    }

    public function testQueuedEffectReservationSurvivesRetryAndExpiresWithTheHandler(): void
    {
        config()->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        $first = $this->scheduleActivity();
        $results = [];
        $escaped = null;
        TestEffectAdmissionRetryActivity::$duringHandler = static function (
            TestEffectAdmissionRetryActivity $activity
        ) use (&$results, &$escaped): void {
            $capability = $activity->effectCapability();
            self::assertInstanceOf(ActivityEffectCapability::class, $capability);
            self::assertNull((clone $activity)->effectCapability());
            try {
                serialize($capability);
                self::fail('An activity effect handle must not serialize.');
            } catch (LogicException $failure) {
                self::assertStringContainsString('cannot be serialized', $failure->getMessage());
            }
            self::assertSame(0, DB::connection()->transactionLevel());
            self::assertSame('unavailable', DB::transaction(
                static fn (): ActivityEffectResult => $capability->admit('nested', null)
            )->status);

            $results[] = $capability->admit('send', ['reservation', 1]);
            self::assertSame('reconcile', $capability->admit('send', ['reservation', 1])->status);
            self::assertSame('conflict', $capability->admit('send', ['reservation', 2])->status);
            $escaped = $capability;
        };
        $this->app->call([new RunActivityTask($first->id), 'handle']);
        self::assertInstanceOf(ActivityEffectCapability::class, $escaped);
        self::assertSame('unavailable', $escaped->admit('outside-handler', null)->status);

        $retry = $this->readyTask($first->workflow_run_id, TaskType::Activity);
        self::assertNotSame($first->id, $retry->id);
        $this->travel(2)
            ->seconds();
        $this->app->call([new RunActivityTask($retry->id), 'handle']);

        self::assertSame(['granted', 'reconcile'], array_column($results, 'status'));
        self::assertEquals($results[0]->receipt, $results[1]->receipt);
        self::assertSame(1, DB::table(ActivityEffectWriter::TABLE)->count());
        $row = DB::table(ActivityEffectWriter::TABLE)->first();
        self::assertSame($first->id, $row->workflow_task_id);
        self::assertSame($results[0]->receipt?->providerOperationId, $row->provider_operation_id);

        $attempt = ActivityAttempt::query()->where('workflow_task_id', $first->id)->sole();
        self::assertMatchesRegularExpression(
            '/^[a-f0-9]{64}$/D',
            $attempt->getRawOriginal('effect_capability_verifier')
        );
        self::assertArrayNotHasKey('effect_capability_verifier', $attempt->toArray());
        self::assertArrayNotHasKey('effect_capability_expires_at', $attempt->toArray());
    }

    public function testReceiptDecisionIsUnavailableUntilCommitIsAcknowledged(): void
    {
        config()->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        $task = $this->scheduleActivity();
        $beforeCommit = false;
        $afterCommit = false;
        $decisions = [];
        DB::listen(static function (QueryExecuted $query) use (&$beforeCommit): void {
            if ($beforeCommit && str_starts_with(strtolower($query->sql), 'insert into')
                && str_contains($query->sql, ActivityEffectWriter::TABLE)) {
                $beforeCommit = false;
                throw new RuntimeException('Fixture lost the transaction before commit.');
            }
        });
        DB::connection()->getEventDispatcher()?->listen(
            TransactionCommitted::class,
            static function () use (&$afterCommit): void {
                if ($afterCommit) {
                    $afterCommit = false;
                    throw new RuntimeException('Fixture lost the acknowledgement after commit.');
                }
            },
        );
        TestEffectAdmissionRetryActivity::$duringHandler = static function (
            TestEffectAdmissionRetryActivity $activity
        ) use (&$beforeCommit, &$afterCommit, &$decisions): void {
            $capability = $activity->effectCapability();
            self::assertInstanceOf(ActivityEffectCapability::class, $capability);
            $beforeCommit = true;
            try {
                $capability->admit('rolled-back', null);
                self::fail('The rollback must not return an admission.');
            } catch (RuntimeException $failure) {
                self::assertSame('Fixture lost the transaction before commit.', $failure->getMessage());
            }
            self::assertSame(0, DB::table(ActivityEffectWriter::TABLE)->count());
            $decisions[] = $capability->admit('rolled-back', null)->status;

            $afterCommit = true;
            try {
                $capability->admit('lost-acknowledgement', null);
                self::fail('A lost commit acknowledgement must not return a first grant.');
            } catch (RuntimeException $failure) {
                self::assertSame('Fixture lost the acknowledgement after commit.', $failure->getMessage());
            }
            self::assertSame(2, DB::table(ActivityEffectWriter::TABLE)->count());
            $decisions[] = $capability->admit('lost-acknowledgement', null)->status;
        };

        $this->app->call([new RunActivityTask($task->id), 'handle']);
        self::assertSame(['granted', 'reconcile'], $decisions);
    }

    public function testCurrentRunAndRestoredReceiptBindingAreRequired(): void
    {
        config()->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        $task = $this->scheduleActivity();
        $decisions = [];
        TestEffectAdmissionRetryActivity::$duringHandler = static function (
            TestEffectAdmissionRetryActivity $activity
        ) use (&$decisions): void {
            $capability = $activity->effectCapability();
            self::assertInstanceOf(ActivityEffectCapability::class, $capability);
            $run = DB::table('workflow_runs')->where('id', $activity->runId());
            $instance = DB::table('workflow_instances')->where('id', $activity->workflowId());

            $instance->update([
                'current_run_id' => null,
            ]);
            $decisions[] = $capability->admit('wrong-current-run', null)->status;
            $instance->update([
                'current_run_id' => $activity->runId(),
            ]);

            $run->update([
                'cancellation_requested_at' => now(),
            ]);
            $decisions[] = $capability->admit('cancelled-run', null)->status;
            $run->update([
                'cancellation_requested_at' => null,
            ]);

            $decisions[] = $capability->admit('retained-receipt', null)->status;
            $run->update([
                'import_id' => (string) Str::ulid(),
            ]);
            $decisions[] = $capability->admit('retained-receipt', null)->status;
            $decisions[] = $capability->admit('missing-imported-receipt', null)->status;
        };

        $this->app->call([new RunActivityTask($task->id), 'handle']);
        self::assertSame(['unavailable', 'unavailable', 'granted', 'reconcile', 'unavailable'], $decisions);
        self::assertSame(1, DB::table(ActivityEffectWriter::TABLE)->count());
    }

    public function testAuthenticatedOutcomeAndUnresolvedReceiptRetention(): void
    {
        config()->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        $task = $this->scheduleActivity();
        $receipts = [];
        TestEffectAdmissionRetryActivity::$duringHandler = static function (
            TestEffectAdmissionRetryActivity $activity
        ) use (&$receipts): void {
            $capability = $activity->effectCapability();
            self::assertInstanceOf(ActivityEffectCapability::class, $capability);
            $receipts = [
                $capability->admit('settled', 'first')
->receipt,
                $capability->admit('unresolved', 'second')
->receipt,
            ];
        };
        $this->app->call([new RunActivityTask($task->id), 'handle']);
        [$settled, $unresolved] = $receipts;
        self::assertInstanceOf(ActivityEffectReceipt::class, $settled);
        self::assertInstanceOf(ActivityEffectReceipt::class, $unresolved);
        $accepted = hash('sha256', 'provider-accepted');
        self::assertSame('unavailable', ActivityEffectOutcomes::acknowledge($settled, $accepted)->status);
        $this->app->instance(
            ActivityEffectOutcomeAuthorizer::class,
            new class() implements ActivityEffectOutcomeAuthorizer {
                public function allows(ActivityEffectReceipt $receipt, string $operation): bool
                {
                    return $receipt->consumer === 'fixture-booking';
                }
            }
        );
        self::assertSame('reconcile', ActivityEffectOutcomes::lookup($settled)->status);
        $different = new ActivityEffectReceipt(
            $settled->namespace,
            $settled->instanceId,
            $settled->consumer,
            $settled->runId,
            $settled->executionId,
            $settled->receiptId,
            str_repeat('a', 64),
            $settled->intentDigest,
        );
        self::assertSame('unavailable', ActivityEffectOutcomes::acknowledge($different, $accepted)->status);
        self::assertSame('recorded', ActivityEffectOutcomes::acknowledge($settled, $accepted)->status);
        self::assertSame($accepted, ActivityEffectOutcomes::acknowledge($settled, $accepted)->outcomeDigest);
        self::assertSame(
            'conflict',
            ActivityEffectOutcomes::acknowledge($settled, hash('sha256', 'different'))->status
        );

        $this->travel(2)
            ->seconds();
        $retry = $this->readyTask($task->workflow_run_id, TaskType::Activity);
        $this->app->call([new RunActivityTask($retry->id), 'handle']);
        $workflowTask = $this->readyTask($task->workflow_run_id, TaskType::Workflow);
        $this->app->call([new RunWorkflowTask($workflowTask->id), 'handle']);
        WorkflowRunRetentionCleanup::pruneRun($task->workflow_run_id);

        self::assertSame('unavailable', ActivityEffectOutcomes::lookup($settled)->status);
        self::assertSame('reconcile', ActivityEffectOutcomes::lookup($unresolved)->status);
        self::assertSame(1, DB::table(ActivityEffectWriter::TABLE)
            ->where('workflow_run_id', $task->workflow_run_id)
            ->where('state', 'unavailable')
            ->whereNull('intent_digest')
            ->whereNull('receipt_id')
            ->count());
    }

    public function testHeartbeatDoesNotExtendTheOriginalProofExpiry(): void
    {
        config()->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        config()
            ->set('workflows.v2.activity_task_lease_seconds', 10);
        $task = $this->scheduleActivity();
        $decisions = [];
        TestEffectAdmissionRetryActivity::$duringHandler = function (
            TestEffectAdmissionRetryActivity $activity
        ) use (&$decisions, $task): void {
            $capability = $activity->effectCapability();
            self::assertInstanceOf(ActivityEffectCapability::class, $capability);
            $attempt = ActivityAttempt::query()->where('workflow_task_id', $task->id)->sole();
            $expiresAt = $attempt->effect_capability_expires_at;
            self::assertIsInt($expiresAt);
            $this->travelTo(now()->setTimestamp($expiresAt - 2));
            $activity->heartbeat();
            self::assertGreaterThan($expiresAt, $task->refresh()->lease_expires_at?->getTimestamp());
            self::assertSame($expiresAt, $attempt->refresh()->effect_capability_expires_at);
            $decisions[] = $capability->admit('before-original-expiry', null)->status;
            $this->travelTo(now()->setTimestamp($expiresAt));
            $decisions[] = $capability->admit('at-original-expiry', null)->status;
        };

        $this->app->call([new RunActivityTask($task->id), 'handle']);
        self::assertSame(['granted', 'unavailable'], $decisions);
        self::assertSame(1, DB::table(ActivityEffectWriter::TABLE)->count());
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
        config()->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        $task = $this->scheduleActivity();
        [$claim] = ActivityTaskClaimer::claim($task->id);
        self::assertNotNull($claim);

        $constructed = new TestEffectAdmissionRetryActivity();
        $constructed->bindRuntime(clone $claim->execution, clone $claim->run, $task->id);

        self::assertSame($claim->run->workflow_instance_id, $constructed->workflowId());
        self::assertSame($claim->run->id, $constructed->runId());
        self::assertSame($claim->execution->id, $constructed->activityId());
        self::assertSame($claim->attempt->id, $constructed->attemptId());
        self::assertNull($constructed->effectCapability());
        self::assertNull($claim->attempt->getRawOriginal('effect_capability_verifier'));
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

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function continuationRaces(): iterable
    {
        yield 'continuation holds the run first' => [true, true];
        yield 'admission holds the run first' => [false, true];
        yield 'continuation cancels the running activity' => [true, false];
    }

    #[DataProvider('continuationRaces')]
    public function testAdmissionAndContinueAsNewShareOneLockOrder(bool $continuationFirst, bool $abandon): void
    {
        $database = DB::connection();
        if (! in_array($database->getDriverName(), ['mysql', 'pgsql'], true)
            || ($database->getDriverName() === 'mysql' && str_contains(
                strtolower((string) $database->selectOne('SELECT VERSION() AS version')->version),
                'mariadb',
            ))) {
            $this->markTestSkipped('MySQL performance_schema or PostgreSQL pg_locks is required.');
        }
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')
            || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Process control and local sockets are required.');
        }

        config()
            ->set('workflows.v2.activity_effect_consumer', 'fixture-booking');
        $workflow = WorkflowStub::make(TestEffectAdmissionRolloverWorkflow::class);
        $workflow->start();
        $runId = $workflow->runId();
        $this->app->call([new RunWorkflowTask($this->readyTask($runId, TaskType::Workflow)->id), 'handle']);
        $activityTask = $this->readyTask($runId, TaskType::Activity);
        if ($abandon) {
            // The closing run leaves this execution running, so continue-as-new
            // contends with admission only for the run and instance rows.
            $execution = ActivityExecution::query()->findOrFail($activityTask->payload['activity_execution_id']);
            $execution->forceFill([
                'activity_options' => [
                    ...($execution->activity_options ?? []),
                    'cancellation_policy' => 'abandon',
                ],
            ])->save();
        }

        $outcome = null;
        $child = null;
        $failure = null;
        $transactions = 0;
        TestEffectAdmissionRaceActivity::$duringHandler = function (
            TestEffectAdmissionRaceActivity $activity
        ) use ($workflow, $runId, $continuationFirst, &$outcome, &$child, &$failure, &$transactions): void {
            try {
                $capability = $activity->effectCapability();
                self::assertInstanceOf(ActivityEffectCapability::class, $capability);
                self::assertTrue($workflow->signal('rollover')->accepted());
                $continuation = $this->readyTask($runId, TaskType::Workflow);
                $counting = false;
                DB::connection()->getEventDispatcher()?->listen(
                    TransactionBeginning::class,
                    static function () use (&$counting, &$transactions): void {
                        if ($counting) {
                            $transactions++;
                        }
                    },
                );
                [$outcome, $child] = $this->raceContinuation(
                    $continuation->id,
                    $continuationFirst,
                    static function () use ($capability, &$counting): ActivityEffectResult {
                        $counting = true;
                        try {
                            return $capability->admit('booking', ['race', 1]);
                        } finally {
                            $counting = false;
                        }
                    },
                );
            } catch (Throwable $error) {
                $failure = $error;
            }
        };
        $this->app->call([new RunActivityTask($activityTask->id), 'handle']);

        // A lock cycle aborts one side: admission throws or the continuation reports it.
        self::assertNull($failure, $failure === null ? '' : $failure::class . ': ' . $failure->getMessage());
        self::assertInstanceOf(ActivityEffectResult::class, $outcome);
        self::assertTrue($child['continued']);
        // A close that writes the execution first can deadlock again after the
        // admission transaction retries and reacquires the activity attempt.
        self::assertSame($abandon ? [] : ['activity_attempts', 'activity_executions'], $child['activity_writes']);
        $run = WorkflowRun::query()->findOrFail($runId);
        self::assertSame(RunStatus::Completed, $run->status);
        self::assertSame('continued', $run->closed_reason);
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        self::assertNotSame($runId, $instance->current_run_id);
        if ($abandon) {
            // Admission and continue-as-new share run-before-instance, so
            // neither side is a deadlock victim and admission never retries.
            self::assertSame(1, $transactions);
        } else {
            // Close cancellation writes the execution after the run, against
            // the canonical attempt-first prefix. Only the retried victim waits.
            self::assertGreaterThanOrEqual(1, $transactions);
            self::assertLessThanOrEqual(3, $transactions);
        }
        $receipts = DB::table(ActivityEffectWriter::TABLE)->where('workflow_run_id', $runId)->count();
        if ($outcome->status === 'unavailable') {
            // Admission waited for the committed replacement and refused it.
            self::assertTrue($continuationFirst || ! $abandon);
            self::assertNull($outcome->receipt);
            self::assertSame(0, $receipts);
        } else {
            // The replacement waited for the committed original admission.
            self::assertSame('granted', $outcome->status);
            self::assertTrue(! $continuationFirst || ! $abandon);
            self::assertSame($runId, $outcome->receipt?->runId);
            self::assertSame(1, $receipts);
        }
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
        $pid = ProcessFork::fork();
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

    /**
     * Run the workflow task in a second connection and hold one side at its
     * run lock until the other side is observed waiting for that lock.
     *
     * @param Closure(): ActivityEffectResult $admit
     * @return array{ActivityEffectResult, array<string, mixed>}
     */
    private function raceContinuation(string $taskId, bool $continuationFirst, Closure $admit): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($sockets);
        DB::purge();
        $pid = ProcessFork::fork();
        self::assertNotSame(-1, $pid, 'Could not start the continuation worker.');
        if ($pid === 0) {
            fclose($sockets[0]);
            stream_set_timeout($sockets[1], 20);
            $ok = false;
            try {
                DB::reconnect();
                $this->send($sockets[1], [
                    'connection_id' => $this->connectionId(),
                ]);
                $peer = $this->receive($sockets[1])['connection_id'];
                $paused = false;
                $activityWrites = [];
                DB::listen(function (QueryExecuted $query) use (
                    &$paused,
                    &$activityWrites,
                    $sockets,
                    $continuationFirst,
                    $peer,
                ): void {
                    if (preg_match(
                        '/\Aupdate ["`]?(activity_attempts|activity_executions)["`]?\s/i',
                        $query->sql,
                        $table,
                    ) === 1) {
                        $activityWrites[$table[1]] = true;
                    }
                    if ($paused || ! $continuationFirst || ! $this->locksRun($query)) {
                        return;
                    }
                    $paused = true;
                    $this->send($sockets[1], [
                        'holding' => true,
                    ]);
                    $this->awaitLockWait($peer);
                });
                if (! $continuationFirst && $this->receive($sockets[1]) !== [
                    'go' => true,
                ]) {
                    throw new RuntimeException('The continuation was not released.');
                }
                $this->app->call([new RunWorkflowTask($taskId), 'handle']);
                $this->send($sockets[1], [
                    'continued' => true,
                    'activity_writes' => array_keys($activityWrites),
                ]);
                $ok = true;
            } catch (Throwable $error) {
                $this->send($sockets[1], [
                    'error' => $error::class . ': ' . $error->getMessage(),
                ]);
            } finally {
                DB::disconnect();
                fclose($sockets[1]);
            }
            exit($ok ? 0 : 1);
        }

        fclose($sockets[1]);
        stream_set_timeout($sockets[0], 20);
        $reaped = false;
        try {
            DB::reconnect();
            $peer = $this->receive($sockets[0])['connection_id'];
            $this->send($sockets[0], [
                'connection_id' => $this->connectionId(),
            ]);
            if ($continuationFirst) {
                self::assertSame([
                    'holding' => true,
                ], $this->receive($sockets[0]));
                $outcome = $admit();
            } else {
                $paused = false;
                DB::listen(function (QueryExecuted $query) use (&$paused, $sockets, $peer): void {
                    if ($paused || ! $this->locksRun($query)) {
                        return;
                    }
                    $paused = true;
                    $this->send($sockets[0], [
                        'go' => true,
                    ]);
                    $this->awaitLockWait($peer);
                });
                $outcome = $admit();
                self::assertTrue($paused, 'Admission did not lock the run.');
            }
            $child = $this->receive($sockets[0]);
            pcntl_waitpid($pid, $status);
            $reaped = true;
            self::assertArrayNotHasKey('error', $child, (string) ($child['error'] ?? ''));
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(0, pcntl_wexitstatus($status));

            return [$outcome, $child];
        } finally {
            if (! $reaped) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            fclose($sockets[0]);
        }
    }

    private function locksRun(QueryExecuted $query): bool
    {
        $sql = strtolower($query->sql);

        return $query->connection->transactionLevel() > 0 && str_contains($sql, 'workflow_runs')
            && str_contains($sql, 'for update');
    }

    private function connectionId(): int
    {
        return (int) DB::selectOne(DB::connection()->getDriverName() === 'mysql'
            ? 'SELECT CONNECTION_ID() AS id' : 'SELECT pg_backend_pid() AS id')->id;
    }

    private function awaitLockWait(int $connectionId): void
    {
        $query = DB::connection()->getDriverName() === 'mysql'
            ? 'SELECT COUNT(*) AS waiting FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID = ?'
            : 'SELECT COUNT(*) AS waiting FROM pg_locks WHERE pid = ? AND NOT granted';
        $until = microtime(true) + 10;
        do {
            if ((int) DB::selectOne($query, [$connectionId])->waiting > 0) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $until);

        throw new RuntimeException('The peer did not wait for the held run lock.');
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $message
     */
    private function send($socket, array $message): void
    {
        fwrite($socket, json_encode($message, JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    /**
     * @param resource $socket
     * @return array<string, mixed>
     */
    private function receive($socket): array
    {
        $line = fgets($socket);
        if (! is_string($line)) {
            throw new RuntimeException('The race peer did not respond.');
        }
        $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($message)) {
            throw new RuntimeException('The race peer sent an invalid message.');
        }

        return $message;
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
    /**
     * @var (Closure(self): void)|null
     */
    public static ?Closure $duringHandler = null;

    public function handle(): string
    {
        if (self::$duringHandler !== null) {
            (self::$duringHandler)($this);
        }

        if ($this->attemptCount() === 1) {
            throw new RuntimeException('Retry the contract fixture.');
        }

        return 'completed';
    }
}

#[Signal('rollover')]
final class TestEffectAdmissionRolloverWorkflow extends Workflow
{
    public function handle(int $round = 0): mixed
    {
        if ($round > 0) {
            return 'continued';
        }

        select([
            'work' => static fn () => activity(TestEffectAdmissionRaceActivity::class),
            'rollover' => static fn () => await('rollover'),
        ]);

        return continueAsNew($round + 1);
    }
}

final class TestEffectAdmissionRaceActivity extends Activity
{
    /**
     * @var (Closure(self): void)|null
     */
    public static ?Closure $duringHandler = null;

    public function handle(): string
    {
        if (self::$duringHandler !== null) {
            (self::$duringHandler)($this);
        }

        return 'completed';
    }
}
