<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Ulid;
use Tests\Fixtures\V2\TestGreetingActivity;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\Fixtures\V2\TestPortableMemoBinaryContentDriftWorkflow;
use Tests\Fixtures\V2\TestPortableMemoDoubleDriftWorkflow;
use Tests\Fixtures\V2\TestPortableMemoTextDriftWorkflow;
use Tests\Fixtures\V2\TestPortableMemoWorkflow;
use Tests\Fixtures\V2\TestSignalResumedParallelWorkflow;
use Tests\Fixtures\V2\TestTimerWorkflow;
use Tests\TestCase;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\AvroMapValue;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\Serializer;
use Workflow\V2\Attributes\Signal;
use Workflow\V2\Attributes\Type;
use Workflow\V2\Contracts\ActivityTaskBridge;
use Workflow\V2\Contracts\ExternalPayloadStorageDriver;
use Workflow\V2\Contracts\ExternalPayloadStoragePolicy;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Contracts\WorkflowTaskBridge;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\ChildCallStatus;
use Workflow\V2\Enums\FailureCategory;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\SignalStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Enums\UpdateStatus;
use Workflow\V2\Exceptions\HistoryEventShapeMismatchException;
use Workflow\V2\Exceptions\StructuralLimitExceededException;
use Workflow\V2\Exceptions\WorkflowOutputCodecUnavailableException;
use Workflow\V2\Jobs\RunTimerTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowChildCall;
use Workflow\V2\Models\WorkflowChildProjectionRepair;
use Workflow\V2\Models\WorkflowChildSupervision;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowMemo;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunLineageEntry;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowRunWait;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimelineEntry;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\Support\ChildResolutionProjectionContext;
use Workflow\V2\Support\ChildRunHistory;
use Workflow\V2\Support\ConditionWaitResolutionClock;
use Workflow\V2\Support\ConditionWaits;
use Workflow\V2\Support\CurrentRunResolver;
use Workflow\V2\Support\DefaultHistoryProjectionRole;
use Workflow\V2\Support\DefaultWorkflowTaskBridge;
use Workflow\V2\Support\EmbeddedV2HistoryImport;
use Workflow\V2\Support\ExternalPayloadReference;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\ExternalPayloadStorage;
use Workflow\V2\Support\FailureSnapshots;
use Workflow\V2\Support\HistoryBudget;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\HistoryTimeline;
use Workflow\V2\Support\LocalFilesystemExternalPayloadStorage;
use Workflow\V2\Support\MemoPayload;
use Workflow\V2\Support\ParallelChildGroup;
use Workflow\V2\Support\PendingMessageTask;
use Workflow\V2\Support\QueryStateReplayer;
use Workflow\V2\Support\RunActivityView;
use Workflow\V2\Support\RunDetailView;
use Workflow\V2\Support\RunUpdateView;
use Workflow\V2\Support\SignalWaits;
use Workflow\V2\Support\TaskRepair;
use Workflow\V2\Support\WorkerHistoryPayloadContract;
use Workflow\V2\Support\WorkerProtocolVersion;
use Workflow\V2\Support\WorkflowCommandNormalizer;
use Workflow\V2\Support\WorkflowExecutionGate;
use Workflow\V2\Support\WorkflowFiberRunner;
use Workflow\V2\Support\WorkflowReplayer;
use Workflow\V2\Support\WorkflowStepHistory;
use Workflow\V2\Support\WorkflowTaskOwnership;
use Workflow\V2\Support\WorkflowTaskPayload;
use Workflow\V2\TaskWatchdog;
use Workflow\V2\Workflow as V2Workflow;
use Workflow\V2\WorkflowStub;

final class V2WorkflowTaskBridgeTest extends TestCase
{
    private WorkflowTaskBridge $bridge;

    private ?string $storageRoot = null;

    protected function setUp(): void
    {
        parent::setUp();

        config()
            ->set('workflows.v2.compatibility.current', 'build-a');
        config()
            ->set('workflows.v2.compatibility.supported', ['build-a']);

        $this->bridge = $this->app->make(WorkflowTaskBridge::class);
    }

    protected function tearDown(): void
    {
        ExternalPayloadStorage::flushVerifiedCache();

        if ($this->storageRoot !== null) {
            $this->removeDirectory($this->storageRoot);
            $this->storageRoot = null;
        }

        parent::tearDown();
    }

    public function testBridgeIsResolvableFromContainer(): void
    {
        $bridge = $this->app->make(WorkflowTaskBridge::class);

        $this->assertInstanceOf(DefaultWorkflowTaskBridge::class, $bridge);
    }

    public function testCleanupCommandFollowsCancellationDeliveryWithoutAnOpenedWait(): void
    {
        [$run, $task] = $this->createLeasedCooperativeCleanupRun();
        WorkflowHistoryEvent::record($run, HistoryEventType::CooperativeCancellationDelivered, [
            'workflow_command_id' => $run->cancellation_request_command_id,
            'workflow_run_id' => $run->id,
            'sequence' => 1,
            'call_kind' => 'activity',
        ], $task, $run->cancellation_request_command_id);
        $run->forceFill([
            'cancellation_delivery_sequence' => 1,
            'cancellation_delivered_at' => now(),
        ])->save();

        $result = $this->bridge->complete($task->id, [[
            'type' => 'start_timer',
            'delay_seconds' => 10,
        ]]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame(2, $run->timers()->sole()->sequence);
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered->value)->count());
    }

    public function testPollReturnsReadyWorkflowTasks(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $results = $this->bridge->poll('redis', 'default');

        $this->assertCount(1, $results);
        $this->assertSame($run->id, $results[0]['workflow_run_id']);
        $this->assertSame('redis', $results[0]['connection']);
        $this->assertSame('default', $results[0]['queue']);
        $this->assertSame('test-greeting-workflow', $results[0]['workflow_type']);
    }

    public function testPollExcludesNonWorkflowTasks(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
        ]);

        $results = $this->bridge->poll('redis', 'default');

        $this->assertCount(0, $results);
    }

    public function testPollExcludesFutureAvailableTasks(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->addMinutes(5),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $results = $this->bridge->poll('redis', 'default');

        $this->assertCount(0, $results);
    }

    public function testPollFiltersbyQueue(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $results = $this->bridge->poll('redis', 'other-queue');

        $this->assertCount(0, $results);
    }

    public function testPollWithNullFiltersReturnsAllReadyTasks(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $results = $this->bridge->poll(null, null);

        $this->assertCount(1, $results);
    }

    public function testClaimStatusClaimsReadyTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->claimStatus($task->id, 'server-worker-1');

        $this->assertTrue($result['claimed']);
        $this->assertSame($task->id, $result['task_id']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame('server-worker-1', $result['lease_owner']);
        $this->assertNotNull($result['lease_expires_at']);
        $this->assertNull($result['reason']);

        $task->refresh();
        $this->assertSame(TaskStatus::Leased, $task->status);
        $this->assertSame('server-worker-1', $task->lease_owner);
    }

    public function testClaimProjectionPreservesReplayBlockedBooleanSelectors(): void
    {
        $blockedRun = $this->createWaitingRun();
        /** @var WorkflowTask $blockedReadyTask */
        $blockedReadyTask = WorkflowTask::query()->create([
            'workflow_run_id' => $blockedRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);
        WorkflowTask::query()->create([
            'workflow_run_id' => $blockedRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Failed->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [
                'replay_blocked' => true,
                'replay_blocked_reason' => 'failure_resolution',
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'last_error' => 'Boolean true blocks replay.',
        ]);
        WorkflowTask::query()->create([
            'workflow_run_id' => $blockedRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Failed->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [
                'replay_blocked' => false,
                'replay_blocked_reason' => 'failure_resolution',
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'last_error' => 'Boolean false does not block replay.',
        ]);

        $blockedClaim = $this->bridge->claimStatus($blockedReadyTask->id, 'blocked-worker');
        $blockedSummary = WorkflowRunSummary::query()->findOrFail($blockedRun->id);

        $this->assertTrue($blockedClaim['claimed']);
        $this->assertSame('workflow_replay_blocked', $blockedSummary->liveness_state);
        $this->assertSame('Boolean true blocks replay.', $blockedSummary->liveness_reason);
        $this->assertTrue($blockedSummary->task_problem);

        $problemRun = $this->createWaitingRun();
        /** @var WorkflowTask $problemTask */
        $problemTask = WorkflowTask::query()->create([
            'workflow_run_id' => $problemRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [
                'replay_blocked' => true,
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $problemClaim = $this->bridge->claimStatus($problemTask->id, 'problem-worker');
        $problemSummary = WorkflowRunSummary::query()->findOrFail($problemRun->id);

        $this->assertTrue($problemClaim['claimed']);
        $this->assertSame('workflow_task_leased', $problemSummary->liveness_state);
        $this->assertTrue($problemSummary->task_problem);

        $healthyRun = $this->createWaitingRun();
        /** @var WorkflowTask $healthyTask */
        $healthyTask = WorkflowTask::query()->create([
            'workflow_run_id' => $healthyRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [
                'replay_blocked' => false,
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $healthyClaim = $this->bridge->claimStatus($healthyTask->id, 'healthy-worker');
        $healthySummary = WorkflowRunSummary::query()->findOrFail($healthyRun->id);

        $this->assertTrue($healthyClaim['claimed']);
        $this->assertSame('workflow_task_leased', $healthySummary->liveness_state);
        $this->assertFalse($healthySummary->task_problem);
    }

    public function testConfiguredShortLeaseDrivesClaimRenewalRecoveryAndFencing(): void
    {
        $claimedAt = Carbon::parse('2026-07-14 21:44:11 UTC');
        Carbon::setTestNow($claimedAt);
        $this->beforeApplicationDestroyed(static function (): void {
            Carbon::setTestNow();
        });
        config()
            ->set('workflows.v2.workflow_task_lease_seconds', 2);

        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $firstClaim = $this->bridge->claimStatus($task->id, 'worker-one');

        $this->assertTrue($firstClaim['claimed']);
        $this->assertSame($claimedAt->copy()->addSeconds(2)->toJSON(), $firstClaim['lease_expires_at']);
        $this->assertTrue($task->fresh()->lease_expires_at->equalTo($claimedAt->copy()->addSeconds(2)));

        $ownership = new WorkflowTaskOwnership($this->bridge);
        $resolveTask = static fn (string $namespace, string $taskId): ?WorkflowTask => WorkflowTask::query()
            ->find($taskId);
        $this->assertTrue($ownership->guard($resolveTask, 'default', $task->id, 1, 'worker-one')['valid']);

        Carbon::setTestNow($claimedAt->copy()->addSecond());
        $heartbeat = $this->bridge->heartbeat($task->id);

        $this->assertTrue($heartbeat['renewed']);
        $this->assertSame($claimedAt->copy()->addSeconds(3)->toJSON(), $heartbeat['lease_expires_at']);
        $this->assertTrue($task->fresh()->lease_expires_at->equalTo($claimedAt->copy()->addSeconds(3)));

        Carbon::setTestNow($claimedAt->copy()->addSeconds(4));
        $expired = $ownership->guard($resolveTask, 'default', $task->id, 1, 'worker-one');

        $this->assertFalse($expired['valid']);
        $this->assertSame('lease_expired', $expired['reason']);

        $recovered = TaskRepair::recoverExistingTask($task->fresh(), $run->fresh());

        $this->assertInstanceOf(WorkflowTask::class, $recovered);
        $this->assertSame(TaskStatus::Ready, $recovered->status);
        $this->assertNull($recovered->lease_owner);
        $this->assertNull($recovered->lease_expires_at);

        $replacementClaim = $this->bridge->claimStatus($task->id, 'worker-two');

        $this->assertTrue($replacementClaim['claimed']);
        $this->assertSame(2, $task->fresh()->attempt_count);
        $this->assertSame($claimedAt->copy()->addSeconds(6)->toJSON(), $replacementClaim['lease_expires_at']);

        $staleOwner = $ownership->guard($resolveTask, 'default', $task->id, 1, 'worker-one');
        $staleAttempt = $ownership->guard($resolveTask, 'default', $task->id, 1, 'worker-two');

        $this->assertFalse($staleOwner['valid']);
        $this->assertSame('lease_owner_mismatch', $staleOwner['reason']);
        $this->assertFalse($staleAttempt['valid']);
        $this->assertSame('workflow_task_attempt_mismatch', $staleAttempt['reason']);
    }

    public function testClaimStatusUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $customRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            public array $calls = [];

            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                $this->calls[] = ['projectRun', $run->id];

                return $this->delegate->projectRun($run);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                $this->calls[] = ['recordActivityStarted', $run->id, $execution->id, $attempt->id, $task->id];

                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };

        $this->app->instance(HistoryProjectionRole::class, $customRole);

        $result = $this->bridge->claimStatus($task->id, 'server-worker-1');

        $this->assertTrue($result['claimed']);
        $this->assertSame([['projectRun', $run->id]], $customRole->calls);
    }

    public function testSuccessfulClaimProjectionUsesSummaryCountersWithoutHydratingHistory(): void
    {
        $run = $this->createWaitingRun();
        $projectionCardinality = WorkerProtocolVersion::DEFAULT_HISTORY_PAGE_SIZE + 1;

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $expected = $this->recordClaimHistory($run, $task, $projectionCardinality);
        $this->createClaimProjectionCardinality($run, $projectionCardinality);
        $summaryBeforeClaim = $this->createHistoryBudgetSummary(
            $run,
            $expected['history_event_count'],
            $expected['history_size_bytes'],
            $expected['history_fan_out'],
        );
        $summaryBeforeClaim->forceFill([
            'exception_count' => $projectionCardinality,
        ])->save();

        $retrievedHistoryEvents = 0;
        $retrievedTasks = 0;
        $retrievedActivityExecutions = 0;
        $retrievedFailures = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowTask::class,
            static function () use (&$retrievedTasks): void {
                $retrievedTasks++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . ActivityExecution::class,
            static function () use (&$retrievedActivityExecutions): void {
                $retrievedActivityExecutions++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowFailure::class,
            static function () use (&$retrievedFailures): void {
                $retrievedFailures++;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->bridge->claimStatus($task->id, 'bounded-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $summary = WorkflowRunSummary::query()->findOrFail($run->id);

        $this->assertTrue($result['claimed']);
        $this->assertSame($projectionCardinality, $expected['history_event_count']);
        $this->assertSame(17, $expected['history_fan_out']);
        $this->assertSame($expected['history_event_count'], $summary->history_event_count);
        $this->assertSame($expected['history_size_bytes'], $summary->history_size_bytes);
        $this->assertSame($expected['history_fan_out'], $summary->history_fan_out);
        $this->assertSame($task->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertSame('workflow_task_leased', $summary->liveness_state);
        $this->assertSame('Workflow task leased to worker', $summary->wait_reason);
        $this->assertFalse($summary->task_problem);
        $this->assertSame($projectionCardinality, $summary->exception_count);
        $this->assertSame(0, $retrievedHistoryEvents);
        $this->assertSame(1, $retrievedTasks);
        $this->assertSame(0, $retrievedActivityExecutions);
        $this->assertSame(0, $retrievedFailures);
        $this->assertNotEmpty($retrievedRuns);
        $this->assertFalse($run->relationLoaded('historyEvents'));

        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
            $this->assertFalse($retrievedRun->relationLoaded('tasks'));
            $this->assertFalse($retrievedRun->relationLoaded('activityExecutions'));
            $this->assertFalse($retrievedRun->relationLoaded('failures'));
        }

        $historyQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'),
        ));

        $this->assertSame([], $historyQueries);

        $this->assertFalse(collect($queries)->contains(
            static fn (array $query): bool => str_contains($query['query'], 'activity_executions'),
        ));
        $this->assertFalse(collect($queries)->contains(
            static fn (array $query): bool => str_contains($query['query'], 'workflow_failures'),
        ));
    }

    #[DataProvider('claimHistorySummaryStates')]
    public function testSuccessfulClaimProjectionUsesOneBoundedAggregateWhenSummaryIsMissingOrStale(
        bool $staleSummary,
    ): void {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $this->recordClaimHistory($run, $task, 12);
        $history = $run->historyEvents;
        $history->push(WorkflowHistoryEvent::record($run, HistoryEventType::ActivityCompleted, [
            'sequence' => 13,
            'activity_type' => 'large-inline-echo',
            'result' => Serializer::serializeWithCodec('avro', str_repeat('x', 376832)),
            'payload_codec' => 'avro',
        ], $task));
        $expected = HistoryBudget::forRun($run);
        $run->unsetRelation('historyEvents');

        if ($staleSummary) {
            $this->createHistoryBudgetSummary($run, 1, 1, 1);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->bridge->claimStatus($task->id, 'bounded-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $summary = WorkflowRunSummary::query()->findOrFail($run->id);
        $historyQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'),
        ));

        $this->assertTrue($result['claimed']);
        $this->assertSame($expected['history_event_count'], $summary->history_event_count);
        $this->assertSame($expected['history_size_bytes'], $summary->history_size_bytes);
        $this->assertSame($expected['history_fan_out'], $summary->history_fan_out);
        $this->assertSame($task->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertFalse($run->relationLoaded('historyEvents'));
        $this->assertCount(1, $historyQueries);
        $this->assertStringContainsString('count(*)', strtolower($historyQueries[0]['query']));

        $payload = $this->bridge->historyPayloadPaginated($task->id);
        $this->assertNotNull($payload);
        $this->assertCount(13, $payload['history_events']);
        $this->assertHistoryBudgetResponseMatches($expected, $payload);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function claimHistorySummaryStates(): array
    {
        return [
            'missing summary' => [false],
            'stale summary' => [true],
        ];
    }

    public function testSuccessfulClaimProjectionRemainsBoundedThroughCustomHistoryRole(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $expected = $this->recordClaimHistory($run, $task, 8);
        $this->createHistoryBudgetSummary(
            $run,
            $expected['history_event_count'],
            $expected['history_size_bytes'],
            $expected['history_fan_out'],
        );

        $customRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            public array $calls = [];

            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                $this->calls[] = ['projectRun', $run->id];

                return $this->delegate->projectRun($run);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };

        $this->app->instance(HistoryProjectionRole::class, $customRole);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->bridge->claimStatus($task->id, 'custom-bounded-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($result['claimed']);
        $this->assertSame([['projectRun', $run->id]], $customRole->calls);
        $this->assertFalse($run->relationLoaded('historyEvents'));
        $this->assertFalse(collect($queries)->contains(
            static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'),
        ));
    }

    public function testSuccessfulClaimIncrementallyProjectsAcceptedUpdateWaitLease(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $command = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $command->command_sequence,
            'accepted_at' => now(),
        ]);

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forUpdate($update),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        (new DefaultHistoryProjectionRole())->projectRun($run);

        $waitId = sprintf('update:%s', $update->id);
        $waitBeforeClaim = WorkflowRunWait::query()
            ->where('workflow_run_id', $run->id)
            ->where('wait_id', $waitId)
            ->sole();

        $this->assertSame(TaskStatus::Ready->value, $waitBeforeClaim->task_status);

        $result = $this->bridge->claimStatus($task->id, 'update-worker');

        $summary = WorkflowRunSummary::query()->findOrFail($run->id);
        $waitAfterClaim = WorkflowRunWait::query()
            ->where('workflow_run_id', $run->id)
            ->where('wait_id', $waitId)
            ->sole();

        $this->assertTrue($result['claimed']);
        $this->assertSame('update', $summary->wait_kind);
        $this->assertSame('Waiting for update approve', $summary->wait_reason);
        $this->assertSame($waitId, $summary->open_wait_id);
        $this->assertSame($task->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertSame('workflow_task_leased', $summary->liveness_state);
        $this->assertSame(sprintf('Update task %s is leased to a worker.', $task->id), $summary->liveness_reason);
        $this->assertSame($task->id, $waitAfterClaim->task_id);
        $this->assertTrue($waitAfterClaim->task_backed);
        $this->assertSame(TaskType::Workflow->value, $waitAfterClaim->task_type);
        $this->assertSame(TaskStatus::Leased->value, $waitAfterClaim->task_status);
    }

    public function testPreUpgradeChildResumeClaimBoundedlyRepairsObservabilityProjections(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => 'test-greeting-workflow',
            'arguments' => Serializer::serialize(['child-arg']),
        ]]);

        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->sole();
        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();

        $preUpgradeRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                return WorkflowRunSummary::query()->findOrFail($run->id);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };
        $this->app->instance(HistoryProjectionRole::class, $preUpgradeRole);

        $this->assertTrue($this->bridge->claimStatus($childTask->id, 'child-worker')['claimed']);
        $completed = $this->bridge->complete($childTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize([
                'child_result' => 'ok',
            ]),
        ]]);

        $this->assertTrue($completed['completed']);
        $this->app->instance(HistoryProjectionRole::class, new DefaultHistoryProjectionRole());

        /** @var WorkflowHistoryEvent $resolution */
        $resolution = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->sole();
        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $waitId = sprintf('child:%s', $link->id);
        $summaryBeforeClaim = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $waitBeforeClaim = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('wait_id', $waitId)
            ->sole();
        $lineageBeforeClaim = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->where('lineage_id', $link->id)
            ->sole();

        $this->assertSame('child', $summaryBeforeClaim->wait_kind);
        $this->assertSame('waiting_for_child', $summaryBeforeClaim->liveness_state);
        $this->assertSame('open', $waitBeforeClaim->status);
        $this->assertSame(RunStatus::Waiting->value, $lineageBeforeClaim->status);
        $this->assertNull($lineageBeforeClaim->closed_reason);
        $this->assertDatabaseMissing('workflow_run_timeline_entries', [
            'workflow_run_id' => $parentRun->id,
            'history_event_id' => $resolution->id,
        ]);
        $this->assertDatabaseCount('workflow_child_projection_repairs', 0);

        $preUpgradePayload = is_array($resumeTask->payload) ? $resumeTask->payload : [];
        unset($preUpgradePayload['workflow_history_event_id']);
        $resumeTask->forceFill([
            'payload' => $preUpgradePayload,
        ])->save();
        $this->assertArrayNotHasKey('workflow_history_event_id', $resumeTask->refresh()->payload);

        $budgetRun = WorkflowRun::query()->findOrFail($parentRun->id);
        $expectedBudget = HistoryBudget::forRun($budgetRun);
        $budgetRun->unsetRelation('historyEvents');
        $customRole = $this->bindHistoryProjectionSpy();

        $retrievedHistoryEvents = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $claimed = $this->bridge->claimStatus($resumeTask->id, 'parent-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $summary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $wait = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('wait_id', $waitId)
            ->sole();
        $timeline = WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('history_event_id', $resolution->id)
            ->sole();
        $lineage = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->where('lineage_id', $link->id)
            ->sole();
        $historyQueries = collect($queries)
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'))
            ->values();
        $lineageQueries = collect($queries)
            ->filter(static fn (array $query): bool => str_contains(
                $query['query'],
                'workflow_run_lineage_entries',
            ))
            ->values();

        $this->assertTrue($claimed['claimed']);
        $this->assertSame([['projectRun', $parentRun->id]], $customRole->calls);
        $this->assertSame('workflow-task', $summary->wait_kind);
        $this->assertSame('Workflow task leased to worker', $summary->wait_reason);
        $this->assertSame(sprintf('workflow-task:%s', $resumeTask->id), $summary->open_wait_id);
        $this->assertSame('workflow_task_leased', $summary->liveness_state);
        $this->assertSame($resumeTask->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertTrue($summary->task_problem);
        $this->assertSame($expectedBudget['history_event_count'], $summary->history_event_count);
        $this->assertSame($expectedBudget['history_size_bytes'], $summary->history_size_bytes);
        $this->assertSame($expectedBudget['history_fan_out'], $summary->history_fan_out);

        $this->assertSame('resolved', $wait->status);
        $this->assertSame(RunStatus::Completed->value, $wait->source_status);
        $this->assertSame('Child workflow test-greeting-workflow completed.', $wait->summary);
        $this->assertSame($resolution->recorded_at?->toJSON(), $wait->resolved_at?->toJSON());
        $this->assertTrue($wait->task_backed);
        $this->assertSame($resumeTask->id, $wait->task_id);
        $this->assertSame(TaskStatus::Leased->value, $wait->task_status);

        $this->assertSame(HistoryEventType::ChildRunCompleted->value, $timeline->type);
        $this->assertSame('child', $timeline->kind);
        $this->assertSame('child_workflow_run', $timeline->source_kind);
        $this->assertSame($link->child_workflow_run_id, $timeline->source_id);
        $this->assertSame('Child workflow test-greeting-workflow completed.', $timeline->summary);

        $this->assertSame($link->id, $lineage->child_call_id);
        $this->assertSame($link->child_workflow_instance_id, $lineage->related_workflow_instance_id);
        $this->assertSame($link->child_workflow_run_id, $lineage->related_workflow_run_id);
        $this->assertSame(RunStatus::Completed->value, $lineage->status);
        $this->assertSame(RunStatus::Completed->statusBucket()->value, $lineage->status_bucket);
        $this->assertSame('completed', $lineage->closed_reason);
        $this->assertSame(
            ChildRunHistory::HISTORY_AUTHORITY_TYPED,
            $lineage->payload['history_authority'] ?? null,
        );
        $this->assertFalse($lineage->payload['diagnostic_only'] ?? true);

        $this->assertSame(1, $retrievedHistoryEvents);
        $this->assertNotEmpty($retrievedRuns);
        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
            $this->assertFalse($retrievedRun->relationLoaded('tasks'));
            $this->assertFalse($retrievedRun->relationLoaded('childLinks'));
            $this->assertFalse($retrievedRun->relationLoaded('lineageEntries'));
        }

        $this->assertCount(2, $historyQueries);
        $this->assertTrue($historyQueries->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'count(*)'),
        ));
        $this->assertTrue($historyQueries->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'limit 1'),
        ));
        $this->assertFalse($historyQueries->contains(static function (array $query): bool {
            $sql = strtolower($query['query']);

            return str_starts_with(ltrim($sql), 'select')
                && ! str_contains($sql, 'count(*)')
                && ! str_contains($sql, 'limit 1');
        }));
        $this->assertNotEmpty($lineageQueries);
        $this->assertFalse($lineageQueries->contains(static function (array $query): bool {
            $sql = strtolower($query['query']);

            return str_starts_with(ltrim($sql), 'select')
                && ! str_contains($sql, 'count(*)')
                && ! str_contains($sql, 'limit 1');
        }));
    }

    public function testChildResumeClaimKeepsEveryCoalescedResolutionProjectionBounded(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['first-child']),
            ],
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['second-child']),
            ],
        ]);

        $this->assertTrue($started['completed']);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $links);

        foreach ($links->values() as $index => $link) {
            /** @var WorkflowTask $childTask */
            $childTask = WorkflowTask::query()
                ->where('workflow_run_id', $link->child_workflow_run_id)
                ->where('task_type', TaskType::Workflow->value)
                ->sole();

            $this->assertTrue($this->bridge->claimStatus($childTask->id, "child-worker-{$index}")['claimed']);
            $completed = $this->bridge->complete($childTask->id, $index === 0
                ? [[
                    'type' => 'complete_workflow',
                    'result' => Serializer::serialize([
                        'child_result' => 'ok',
                    ]),
                ]]
                : [[
                    'type' => 'fail_workflow',
                    'message' => 'second child failed',
                    'exception_class' => RuntimeException::class,
                ]]);

            $this->assertTrue($completed['completed']);
        }

        $resolutions = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('event_type', [
                HistoryEventType::ChildRunCompleted->value,
                HistoryEventType::ChildRunFailed->value,
            ])
            ->orderBy('sequence')
            ->get();

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        /** @var WorkflowHistoryEvent $firstResolution */
        $firstResolution = $resolutions->first();
        /** @var WorkflowHistoryEvent $lastResolution */
        $lastResolution = $resolutions->last();

        $this->assertCount(2, $resolutions);
        $this->assertSame('child', $resumeTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame($firstResolution->id, $resumeTask->payload['workflow_history_event_id'] ?? null);
        $this->assertNotSame($lastResolution->id, $resumeTask->payload['workflow_history_event_id'] ?? null);

        $retrievedHistoryEvents = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $claimed = $this->bridge->claimStatus($resumeTask->id, 'parent-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $summary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $waits = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->orderBy('sequence')
            ->get();
        $timelineEventIds = WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->pluck('history_event_id')
            ->all();
        $lineageStatuses = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->orderBy('sequence')
            ->pluck('status')
            ->all();
        $historyQueries = collect($queries)
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'))
            ->values();

        $this->assertTrue($claimed['claimed']);
        $this->assertSame($resumeTask->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertTrue($summary->task_problem);
        $this->assertSame(1, $summary->exception_count);
        $this->assertCount(2, $waits);
        $this->assertSame([RunStatus::Completed->value, RunStatus::Failed->value], $waits->pluck('source_status')
            ->all());
        foreach ($waits as $wait) {
            $this->assertSame($resumeTask->id, $wait->task_id);
            $this->assertSame(TaskStatus::Leased->value, $wait->task_status);
        }
        $this->assertEqualsCanonicalizing($resolutions->pluck('id')->all(), $timelineEventIds);
        $this->assertSame([RunStatus::Completed->value, RunStatus::Failed->value], $lineageStatuses);

        $this->assertSame(1, $retrievedHistoryEvents);
        $this->assertNotEmpty($retrievedRuns);
        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
            $this->assertFalse($retrievedRun->relationLoaded('tasks'));
            $this->assertFalse($retrievedRun->relationLoaded('childLinks'));
            $this->assertFalse($retrievedRun->relationLoaded('lineageEntries'));
        }
        $this->assertCount(1, $historyQueries);
        $this->assertTrue($historyQueries->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'limit 1'),
        ));
    }

    public function testSignalTaskClaimKeepsMultipleChildResolutionProjectionsBounded(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['first-child']),
            ],
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['second-child']),
            ],
        ]);

        $this->assertTrue($started['completed']);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $links);

        $signal = $this->recordReceivedSignal($parentRun, 'advance', 'signal-wait-child-race');

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($signal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        (new DefaultHistoryProjectionRole())->projectRun($parentRun->fresh() ?? $parentRun);

        foreach ($links->values() as $index => $link) {
            /** @var WorkflowTask $childTask */
            $childTask = WorkflowTask::query()
                ->where('workflow_run_id', $link->child_workflow_run_id)
                ->where('task_type', TaskType::Workflow->value)
                ->sole();

            $this->assertTrue($this->bridge->claimStatus($childTask->id, "child-worker-{$index}")['claimed']);

            $completed = $this->bridge->complete($childTask->id, $index === 0
                ? [[
                    'type' => 'complete_workflow',
                    'result' => Serializer::serialize([
                        'child_result' => 'ok',
                    ]),
                ]]
                : [[
                    'type' => 'fail_workflow',
                    'message' => 'second child failed',
                    'exception_class' => RuntimeException::class,
                ]]);

            $this->assertTrue($completed['completed']);
        }

        $resolutions = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('event_type', [
                HistoryEventType::ChildRunCompleted->value,
                HistoryEventType::ChildRunFailed->value,
            ])
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $resolutions);
        $this->assertSame([
            HistoryEventType::ChildRunCompleted->value,
            HistoryEventType::ChildRunFailed->value,
        ], $resolutions->pluck('event_type')
            ->map(static fn (HistoryEventType $eventType): string => $eventType->value)
            ->all());
        $this->assertSame(1, WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->count());
        $this->assertSame('signal', $signalTask->payload['workflow_wait_kind'] ?? null);

        $budgetRun = WorkflowRun::query()->findOrFail($parentRun->id);
        $expectedBudget = HistoryBudget::forRun($budgetRun);
        $budgetRun->unsetRelation('historyEvents');

        $retrievedHistoryEvents = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $claimed = $this->bridge->claimStatus($signalTask->id, 'signal-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $summary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $waits = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->orderBy('sequence')
            ->get();
        $timeline = WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->orderBy('sequence')
            ->get();
        $lineage = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->orderBy('sequence')
            ->get();
        $historyQueries = collect($queries)
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'))
            ->values();

        $this->assertTrue($claimed['claimed']);
        $this->assertSame($signalTask->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertSame('workflow_task_leased', $summary->liveness_state);
        $this->assertSame(sprintf('Signal task %s is leased to a worker.', $signalTask->id), $summary->liveness_reason);
        $this->assertTrue($summary->task_problem);
        $this->assertSame(1, $summary->exception_count);
        $this->assertSame($expectedBudget['history_event_count'], $summary->history_event_count);
        $this->assertSame($expectedBudget['history_size_bytes'], $summary->history_size_bytes);
        $this->assertSame($expectedBudget['history_fan_out'], $summary->history_fan_out);

        $this->assertCount(2, $waits);
        $this->assertSame(['resolved', 'resolved'], $waits->pluck('status')->all());
        $this->assertSame([RunStatus::Completed->value, RunStatus::Failed->value], $waits->pluck('source_status')
            ->all());
        foreach ($waits as $wait) {
            $this->assertTrue($wait->task_backed);
            $this->assertSame($signalTask->id, $wait->task_id);
            $this->assertSame(TaskStatus::Leased->value, $wait->task_status);
        }

        $this->assertCount(2, $timeline);
        $this->assertSame([
            HistoryEventType::ChildRunCompleted->value,
            HistoryEventType::ChildRunFailed->value,
        ], $timeline->pluck('type')
            ->all());

        $this->assertCount(2, $lineage);
        $this->assertSame([RunStatus::Completed->value, RunStatus::Failed->value], $lineage->pluck('status') ->all());
        $this->assertSame(['completed', 'failed'], $lineage->pluck('closed_reason')->all());

        $this->assertSame(0, $retrievedHistoryEvents);
        $this->assertNotEmpty($retrievedRuns);
        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
            $this->assertFalse($retrievedRun->relationLoaded('tasks'));
            $this->assertFalse($retrievedRun->relationLoaded('childLinks'));
            $this->assertFalse($retrievedRun->relationLoaded('lineageEntries'));
        }
        $this->assertCount(0, $historyQueries);
    }

    public function testLaterTaskClaimDrainsEveryDeferredChildProjectionRepairFromCompletedLeaseBoundedly(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['first-child']),
            ],
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['second-child']),
            ],
        ]);

        $this->assertTrue($started['completed']);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->get();
        $childTasks = $links->map(static fn (WorkflowLink $link): WorkflowTask => WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole());

        $this->assertCount(2, $links);
        foreach ($childTasks->values() as $index => $childTask) {
            $this->assertTrue($this->bridge->claimStatus($childTask->id, "child-worker-{$index}")['claimed']);
        }
        $this->assertSame(2, WorkflowTask::query()
            ->whereKey($childTasks->pluck('id')->all())
            ->where('status', TaskStatus::Leased->value)
            ->count());

        $signal = $this->recordReceivedSignal($parentRun, 'advance', 'deferred-child-repair-signal');
        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($signal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);
        $this->assertTrue($this->bridge->claimStatus($signalTask->id, 'parent-worker-one')['claimed']);
        $signalTask->refresh();
        $this->assertSame(TaskStatus::Leased, $signalTask->status);

        $blockedReason = 'Workflow replay remains blocked by an unresolved failure.';
        WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Failed->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [
                'replay_blocked' => true,
                'replay_blocked_reason' => 'failure_resolution',
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'last_error' => $blockedReason,
        ]);

        (new DefaultHistoryProjectionRole())->projectRun(WorkflowRun::query()->findOrFail($parentRun->id));
        $this->app->instance(HistoryProjectionRole::class, new class() implements HistoryProjectionRole {
            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                if (ChildResolutionProjectionContext::projectionFor($run) !== null) {
                    throw new RuntimeException('projection unavailable');
                }

                return WorkflowRunSummary::query()->findOrFail($run->id);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->projectRun($run);
            }
        });

        foreach ($childTasks->values() as $index => $childTask) {
            $completed = $this->bridge->complete($childTask->id, $index === 0
                ? [[
                    'type' => 'complete_workflow',
                    'result' => Serializer::serialize([
                        'child_result' => 'ok',
                    ]),
                ]]
                : [[
                    'type' => 'fail_workflow',
                    'message' => 'second child failed',
                    'exception_class' => RuntimeException::class,
                ]]);

            $this->assertTrue($completed['completed']);
        }

        $resolutions = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('event_type', [
                HistoryEventType::ChildRunCompleted->value,
                HistoryEventType::ChildRunFailed->value,
            ])
            ->orderBy('sequence')
            ->get();
        $repairs = WorkflowChildProjectionRepair::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('workflow_task_id', $signalTask->id)
            ->orderBy('history_sequence')
            ->get();

        $this->assertCount(2, $resolutions);
        $this->assertCount(2, $repairs);
        $this->assertSame($resolutions->pluck('id')->all(), $repairs->pluck('workflow_history_event_id')->all());
        $this->assertSame('signal', $signalTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame(TaskStatus::Leased, $signalTask->status);
        $this->assertSame(0, WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->count());

        $completedSignalTask = $this->bridge->complete($signalTask->id, [[
            'type' => 'open_signal_wait',
            'signal_name' => 'resume-after-child-repairs',
        ]]);
        $this->assertTrue($completedSignalTask['completed']);
        $this->assertSame(RunStatus::Waiting->value, $completedSignalTask['run_status']);
        $signalTask->refresh();
        $this->assertSame(TaskStatus::Completed, $signalTask->status);
        $this->assertSame(2, WorkflowChildProjectionRepair::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('workflow_task_id', $signalTask->id)
            ->count());
        $staleSummary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $this->assertSame($signalTask->id, $staleSummary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $staleSummary->next_task_status);
        $this->assertSame(0, $staleSummary->exception_count);
        $this->assertSame(0, WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->where('status', 'resolved')
            ->count());
        $this->assertSame(0, WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->count());
        $this->assertSame(0, WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->whereIn('lineage_id', $links->pluck('id')->all())
            ->whereIn('status', [RunStatus::Completed->value, RunStatus::Failed->value])
            ->count());

        $openedSignalWait = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->sole();
        $openedSignalWaitId = (string) ($openedSignalWait->payload['signal_wait_id'] ?? '');
        $this->assertNotSame('', $openedSignalWaitId);

        $laterSignal = $this->recordReceivedSignal(
            $parentRun->fresh() ?? $parentRun,
            'resume-after-child-repairs',
            $openedSignalWaitId,
        );
        /** @var WorkflowTask $laterSignalTask */
        $laterSignalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($laterSignal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $recoveringRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            public array $calls = [];

            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                $this->calls[] = ['projectRun', $run->id];

                return $this->delegate->projectRun($run);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };
        $this->app->instance(HistoryProjectionRole::class, $recoveringRole);

        $expectedBudget = HistoryBudget::forRunBounded(WorkflowRun::query()->findOrFail($parentRun->id));
        $retrievedHistoryEvents = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );
        DB::flushQueryLog();
        DB::enableQueryLog();
        $claimed = $this->bridge->claimStatus($laterSignalTask->id, 'parent-worker-two');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $summary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $waits = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->orderBy('sequence')
            ->get();
        $timeline = WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->orderBy('sequence')
            ->get();
        $lineage = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->whereIn('lineage_id', $links->pluck('id')->all())
            ->orderBy('sequence')
            ->get();
        $historyQueries = collect($queries)
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'))
            ->values();

        $this->assertTrue($claimed['claimed']);
        $this->assertSame([['projectRun', $parentRun->id]], $recoveringRole->calls);
        $this->assertSame(0, WorkflowChildProjectionRepair::query()
            ->where('workflow_run_id', $parentRun->id)
            ->count());
        $this->assertSame($laterSignalTask->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertSame('workflow_replay_blocked', $summary->liveness_state);
        $this->assertSame($blockedReason, $summary->liveness_reason);
        $this->assertNull($summary->repair_blocked_reason);
        $this->assertFalse($summary->repair_attention);
        $this->assertTrue($summary->task_problem);
        $this->assertSame(1, $summary->exception_count);
        $this->assertSame($expectedBudget['history_event_count'], $summary->history_event_count);
        $this->assertSame($expectedBudget['history_size_bytes'], $summary->history_size_bytes);
        $this->assertSame($expectedBudget['history_fan_out'], $summary->history_fan_out);

        $this->assertCount(2, $waits);
        $this->assertSame(['resolved', 'resolved'], $waits->pluck('status')->all());
        $this->assertSame([RunStatus::Completed->value, RunStatus::Failed->value], $waits->pluck('source_status')
            ->all());
        foreach ($waits as $wait) {
            $this->assertSame($laterSignalTask->id, $wait->task_id);
            $this->assertSame(TaskStatus::Leased->value, $wait->task_status);
        }

        $this->assertSame($resolutions->pluck('id')->all(), $timeline->pluck('history_event_id')->all());
        $this->assertSame([
            HistoryEventType::ChildRunCompleted->value,
            HistoryEventType::ChildRunFailed->value,
        ], $timeline->pluck('type')
            ->all());
        $this->assertSame([RunStatus::Completed->value, RunStatus::Failed->value], $lineage->pluck('status') ->all());
        $this->assertSame(['completed', 'failed'], $lineage->pluck('closed_reason')->all());

        $this->assertSame(2, $retrievedHistoryEvents);
        $this->assertNotEmpty($retrievedRuns);
        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
            $this->assertFalse($retrievedRun->relationLoaded('tasks'));
            $this->assertFalse($retrievedRun->relationLoaded('childLinks'));
            $this->assertFalse($retrievedRun->relationLoaded('failures'));
        }
        $this->assertCount(3, $historyQueries);
        $this->assertCount(3, $historyQueries->filter(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'limit 1'),
        ));
        $this->assertCount(1, $historyQueries->filter(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'count(*)'),
        ));
    }

    public function testPendingFailedChildRepairCountsAfterLaterResolutionAdvancesSummary(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['first-child']),
            ],
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['second-child']),
            ],
        ]);

        $this->assertTrue($started['completed']);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->get();
        $childTasks = $links->map(static fn (WorkflowLink $link): WorkflowTask => WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole());

        $this->assertCount(2, $childTasks);
        foreach ($childTasks->values() as $index => $childTask) {
            $this->assertTrue($this->bridge->claimStatus($childTask->id, "child-worker-{$index}")['claimed']);
        }

        $signal = $this->recordReceivedSignal($parentRun, 'advance', 'ordered-child-repair-signal');
        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($signal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        (new DefaultHistoryProjectionRole())->projectRun(WorkflowRun::query()->findOrFail($parentRun->id));
        $projectionRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            private bool $deferNextChildResolution = true;

            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                if (ChildResolutionProjectionContext::projectionFor($run) !== null) {
                    if ($this->deferNextChildResolution) {
                        $this->deferNextChildResolution = false;

                        throw new RuntimeException('projection unavailable');
                    }

                    return $this->delegate->projectRun($run);
                }

                return WorkflowRunSummary::query()->findOrFail($run->id);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };
        $this->app->instance(HistoryProjectionRole::class, $projectionRole);

        /** @var WorkflowTask $failedChildTask */
        $failedChildTask = $childTasks->first();
        $failed = $this->bridge->complete($failedChildTask->id, [[
            'type' => 'fail_workflow',
            'message' => 'first child failed',
            'exception_class' => RuntimeException::class,
        ]]);
        /** @var WorkflowTask $completedChildTask */
        $completedChildTask = $childTasks->last();
        $completed = $this->bridge->complete($completedChildTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize([
                'child_result' => 'ok',
            ]),
        ]]);

        $this->assertTrue($failed['completed']);
        $this->assertTrue($completed['completed']);

        $resolutions = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('event_type', [
                HistoryEventType::ChildRunFailed->value,
                HistoryEventType::ChildRunCompleted->value,
            ])
            ->orderBy('sequence')
            ->get();
        /** @var WorkflowHistoryEvent $failedResolution */
        $failedResolution = $resolutions->first();
        /** @var WorkflowHistoryEvent $completedResolution */
        $completedResolution = $resolutions->last();
        $pendingRepair = WorkflowChildProjectionRepair::query()
            ->where('workflow_run_id', $parentRun->id)
            ->sole();
        $staleSummary = WorkflowRunSummary::query()->findOrFail($parentRun->id);

        $this->assertCount(2, $resolutions);
        $this->assertSame(HistoryEventType::ChildRunFailed, $failedResolution->event_type);
        $this->assertSame(HistoryEventType::ChildRunCompleted, $completedResolution->event_type);
        $this->assertSame($failedResolution->id, $pendingRepair->workflow_history_event_id);
        $this->assertSame($signalTask->id, $pendingRepair->workflow_task_id);
        $this->assertNull($pendingRepair->failed_child_counted_at);
        $this->assertSame(0, $staleSummary->exception_count);
        $this->assertGreaterThan((int) $failedResolution->sequence, $staleSummary->history_event_count);
        $this->assertSame([$completedResolution->id], WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->pluck('history_event_id')
            ->all());

        $this->app->instance(HistoryProjectionRole::class, new DefaultHistoryProjectionRole());
        $claimed = $this->bridge->claimStatus($signalTask->id, 'parent-worker');
        $summary = WorkflowRunSummary::query()->findOrFail($parentRun->id);

        $this->assertTrue($claimed['claimed']);
        $this->assertDatabaseMissing('workflow_child_projection_repairs', [
            'workflow_history_event_id' => $failedResolution->id,
        ]);
        $this->assertSame(1, $summary->exception_count);
        $this->assertSame($signalTask->id, $summary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $summary->next_task_status);
        $this->assertSame($resolutions->pluck('id')->all(), WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('history_event_id', $resolutions->pluck('id')->all())
            ->orderBy('sequence')
            ->pluck('history_event_id')
            ->all());
        $this->assertSame([RunStatus::Failed->value, RunStatus::Completed->value], WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->orderBy('sequence')
            ->pluck('source_status')
            ->all());
        $this->assertSame([RunStatus::Failed->value, RunStatus::Completed->value], WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->whereIn('lineage_id', $links->pluck('id')->all())
            ->orderBy('sequence')
            ->pluck('status')
            ->all());
    }

    public function testFullProjectionAndLaterRepairShareFailedChildApplicationIdentity(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => 'test-greeting-workflow',
            'arguments' => Serializer::serialize(['child-arg']),
        ]]);

        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->sole();
        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();
        $this->assertTrue($this->bridge->claimStatus($childTask->id, 'child-worker')['claimed']);

        $signal = $this->recordReceivedSignal($parentRun, 'advance', 'full-projection-repair-signal');
        /** @var WorkflowTask $owningTask */
        $owningTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($signal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);
        $this->assertTrue($this->bridge->claimStatus($owningTask->id, 'parent-worker-one')['claimed']);
        $owningTask->refresh();
        $this->assertSame(TaskStatus::Leased, $owningTask->status);

        $blockedReason = 'Workflow replay remains blocked by an unresolved failure.';
        WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Failed->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [
                'replay_blocked' => true,
                'replay_blocked_reason' => 'failure_resolution',
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'last_error' => $blockedReason,
        ]);

        (new DefaultHistoryProjectionRole())->projectRun(WorkflowRun::query()->findOrFail($parentRun->id));
        $this->app->instance(HistoryProjectionRole::class, new class() implements HistoryProjectionRole {
            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                if (ChildResolutionProjectionContext::projectionFor($run) !== null) {
                    throw new RuntimeException('projection unavailable');
                }

                return WorkflowRunSummary::query()->findOrFail($run->id);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->projectRun($run);
            }
        });

        $failed = $this->bridge->complete($childTask->id, [[
            'type' => 'fail_workflow',
            'message' => 'child failed before the owning task completed',
            'exception_class' => RuntimeException::class,
        ]]);

        $this->assertTrue($failed['completed']);
        $resolution = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunFailed->value)
            ->sole();
        $repair = WorkflowChildProjectionRepair::query()->findOrFail($resolution->id);
        $this->assertSame($owningTask->id, $repair->workflow_task_id);
        $this->assertSame($resolution->payload['failure_id'], $repair->failure_id);
        $this->assertNull($repair->failed_child_counted_at);
        $this->assertSame(0, WorkflowRunSummary::query()->findOrFail($parentRun->id)->exception_count);

        // The role recovers before the owning task completes. markRunWaiting()
        // performs its normal full projection but leaves repair acknowledgement
        // to a later successful claim because this task is now terminal.
        $this->app->instance(HistoryProjectionRole::class, new DefaultHistoryProjectionRole());
        $completedOwningTask = $this->bridge->complete($owningTask->id, [[
            'type' => 'open_signal_wait',
            'signal_name' => 'resume-after-full-projection',
        ]]);

        $this->assertTrue($completedOwningTask['completed']);
        $owningTask->refresh();
        $repair->refresh();
        $fullyProjectedSummary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $this->assertSame(TaskStatus::Completed, $owningTask->status);
        $this->assertNotNull($repair->failed_child_counted_at);
        $this->assertSame(1, $fullyProjectedSummary->exception_count);
        $this->assertSame('workflow_replay_blocked', $fullyProjectedSummary->liveness_state);
        $this->assertSame($blockedReason, $fullyProjectedSummary->liveness_reason);
        $this->assertNull($fullyProjectedSummary->repair_blocked_reason);
        $this->assertFalse($fullyProjectedSummary->repair_attention);
        $this->assertTrue($fullyProjectedSummary->task_problem);
        $projectedTimeline = WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('history_event_id', $resolution->id)
            ->sole();
        $this->assertSame(HistoryEventType::ChildRunFailed->value, $projectedTimeline->type);
        $projectedWait = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->sole();
        $this->assertSame('resolved', $projectedWait->status);
        $this->assertSame(RunStatus::Failed->value, $projectedWait->source_status);
        $projectedLineage = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->where('lineage_id', $link->id)
            ->sole();
        $this->assertSame(RunStatus::Failed->value, $projectedLineage->status);
        $this->assertSame('failed', $projectedLineage->closed_reason);

        $openedSignalWait = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->sole();
        $laterSignal = $this->recordReceivedSignal(
            $parentRun->fresh() ?? $parentRun,
            'resume-after-full-projection',
            (string) $openedSignalWait->payload['signal_wait_id'],
        );
        /** @var WorkflowTask $laterTask */
        $laterTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($laterSignal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $claimed = $this->bridge->claimStatus($laterTask->id, 'parent-worker-two');
        $repairedSummary = WorkflowRunSummary::query()->findOrFail($parentRun->id);

        $this->assertTrue($claimed['claimed']);
        $this->assertDatabaseMissing('workflow_child_projection_repairs', [
            'workflow_history_event_id' => $resolution->id,
        ]);
        $this->assertSame(1, $repairedSummary->exception_count);
        $this->assertSame($laterTask->id, $repairedSummary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $repairedSummary->next_task_status);
        $this->assertSame('workflow_replay_blocked', $repairedSummary->liveness_state);
        $this->assertSame($blockedReason, $repairedSummary->liveness_reason);
        $this->assertNull($repairedSummary->repair_blocked_reason);
        $this->assertFalse($repairedSummary->repair_attention);
        $this->assertTrue($repairedSummary->task_problem);
        $repairedTimeline = WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('history_event_id', $resolution->id)
            ->sole();
        $this->assertSame(HistoryEventType::ChildRunFailed->value, $repairedTimeline->type);
        $repairedWait = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->sole();
        $this->assertSame('resolved', $repairedWait->status);
        $this->assertSame(RunStatus::Failed->value, $repairedWait->source_status);
        $this->assertSame($laterTask->id, $repairedWait->task_id);
        $this->assertSame(TaskStatus::Leased->value, $repairedWait->task_status);
        $repairedLineage = WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->where('lineage_id', $link->id)
            ->sole();
        $this->assertSame(RunStatus::Failed->value, $repairedLineage->status);
        $this->assertSame('failed', $repairedLineage->closed_reason);
    }

    public function testChildProjectionRepairRetriesIdempotentlyWhenAcknowledgementFails(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => 'test-greeting-workflow',
            'arguments' => Serializer::serialize(['child-arg']),
        ]]);

        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->sole();
        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();
        $signal = $this->recordReceivedSignal($parentRun, 'advance', 'child-repair-ack-signal');
        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => WorkflowTaskPayload::forSignal($signal),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        (new DefaultHistoryProjectionRole())->projectRun(WorkflowRun::query()->findOrFail($parentRun->id));
        $this->assertTrue($this->bridge->claimStatus($childTask->id, 'child-worker')['claimed']);

        $failAcknowledgement = true;
        WorkflowChildProjectionRepair::deleting(static function () use (&$failAcknowledgement): void {
            if ($failAcknowledgement) {
                $failAcknowledgement = false;

                throw new RuntimeException('repair acknowledgement unavailable');
            }
        });

        $completed = $this->bridge->complete($childTask->id, [[
            'type' => 'fail_workflow',
            'message' => 'child failed before repair acknowledgement',
            'exception_class' => RuntimeException::class,
        ]]);

        $this->assertTrue($completed['completed']);
        $resolution = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunFailed->value)
            ->sole();
        $this->assertDatabaseHas('workflow_child_projection_repairs', [
            'workflow_history_event_id' => $resolution->id,
            'workflow_run_id' => $parentRun->id,
            'workflow_task_id' => $signalTask->id,
        ]);
        $pendingRepair = WorkflowChildProjectionRepair::query()->findOrFail($resolution->id);
        $this->assertNotNull($pendingRepair->failed_child_counted_at);
        $this->assertSame(1, WorkflowRunSummary::query() ->findOrFail($parentRun->id) ->exception_count);
        $this->assertSame(1, WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('history_event_id', $resolution->id)
            ->count());

        $claimed = $this->bridge->claimStatus($signalTask->id, 'parent-worker');

        $this->assertTrue($claimed['claimed']);
        $this->assertDatabaseMissing('workflow_child_projection_repairs', [
            'workflow_history_event_id' => $resolution->id,
        ]);
        $this->assertSame(1, WorkflowRunSummary::query() ->findOrFail($parentRun->id) ->exception_count);
        $this->assertSame(1, WorkflowTimelineEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('history_event_id', $resolution->id)
            ->count());
        $this->assertSame(1, WorkflowRunLineageEntry::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('direction', 'child')
            ->where('lineage_id', $link->id)
            ->count());
        $wait = WorkflowRunWait::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('kind', 'child')
            ->sole();
        $this->assertSame('resolved', $wait->status);
        $this->assertSame(RunStatus::Failed->value, $wait->source_status);
        $this->assertSame($signalTask->id, $wait->task_id);
        $this->assertSame(TaskStatus::Leased->value, $wait->task_status);
    }

    public function testChildResolutionClaimBoundedlyPreservesReplayBlockedLiveness(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentTask = $this->createLeasedTask($parentRun);

        $started = $this->bridge->complete($parentTask->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => 'test-greeting-workflow',
            'arguments' => Serializer::serialize(['child-arg']),
        ]]);

        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->sole();
        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();
        $blockedReason = 'Workflow replay remains blocked by an unresolved failure.';

        WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Failed->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [
                'replay_blocked' => true,
                'replay_blocked_reason' => 'failure_resolution',
            ],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'last_error' => $blockedReason,
        ]);

        $blockedSummary = (new DefaultHistoryProjectionRole())->projectRun(
            WorkflowRun::query()->findOrFail($parentRun->id),
        );

        $this->assertSame('workflow_replay_blocked', $blockedSummary->liveness_state);
        $this->assertSame($blockedReason, $blockedSummary->liveness_reason);
        $this->assertNull($blockedSummary->repair_blocked_reason);
        $this->assertFalse($blockedSummary->repair_attention);

        $this->assertTrue($this->bridge->claimStatus($childTask->id, 'child-worker')['claimed']);
        $completed = $this->bridge->complete($childTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize([
                'child_result' => 'ok',
            ]),
        ]]);

        $this->assertTrue($completed['completed']);

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $resolutionSummary = WorkflowRunSummary::query()->findOrFail($parentRun->id);

        $this->assertSame($resumeTask->id, $resolutionSummary->next_task_id);
        $this->assertSame(TaskStatus::Ready->value, $resolutionSummary->next_task_status);
        $this->assertSame('workflow_replay_blocked', $resolutionSummary->liveness_state);
        $this->assertSame($blockedReason, $resolutionSummary->liveness_reason);
        $this->assertNull($resolutionSummary->repair_blocked_reason);
        $this->assertFalse($resolutionSummary->repair_attention);
        $this->assertTrue($resolutionSummary->task_problem);

        $retrievedHistoryEvents = 0;
        $retrievedTasks = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowTask::class,
            static function () use (&$retrievedTasks): void {
                $retrievedTasks++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $claimed = $this->bridge->claimStatus($resumeTask->id, 'parent-worker');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $claimedSummary = WorkflowRunSummary::query()->findOrFail($parentRun->id);
        $historyQueries = collect($queries)
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'))
            ->values();
        $taskSelects = collect($queries)
            ->filter(static function (array $query): bool {
                $sql = strtolower($query['query']);

                return str_starts_with(ltrim($sql), 'select * from "workflow_tasks"')
                    || str_starts_with(ltrim($sql), 'select * from `workflow_tasks`')
                    || str_starts_with(ltrim($sql), 'select * from workflow_tasks');
            })
            ->values();

        $this->assertTrue($claimed['claimed']);
        $this->assertSame($resumeTask->id, $claimedSummary->next_task_id);
        $this->assertSame(TaskStatus::Leased->value, $claimedSummary->next_task_status);
        $this->assertSame('workflow_replay_blocked', $claimedSummary->liveness_state);
        $this->assertSame($blockedReason, $claimedSummary->liveness_reason);
        $this->assertNull($claimedSummary->repair_blocked_reason);
        $this->assertFalse($claimedSummary->repair_attention);
        $this->assertTrue($claimedSummary->task_problem);

        $this->assertSame(1, $retrievedHistoryEvents);
        $this->assertSame(2, $retrievedTasks);
        $this->assertNotEmpty($retrievedRuns);
        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
            $this->assertFalse($retrievedRun->relationLoaded('tasks'));
            $this->assertFalse($retrievedRun->relationLoaded('childLinks'));
            $this->assertFalse($retrievedRun->relationLoaded('failures'));
        }

        $this->assertCount(1, $historyQueries);
        $this->assertStringContainsString('limit 1', strtolower($historyQueries->first()['query']));
        $this->assertCount(2, $taskSelects);
        $this->assertTrue($taskSelects->every(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'limit 1'),
        ));
    }

    public function testClaimStatusRejectsNonExistentTask(): void
    {
        $result = $this->bridge->claimStatus('nonexistent-task-id');

        $this->assertFalse($result['claimed']);
        $this->assertSame('task_not_found', $result['reason']);
    }

    public function testClaimStatusRejectsAlreadyLeasedTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->claimStatus($task->id);

        $this->assertFalse($result['claimed']);
        $this->assertSame('task_not_claimable', $result['reason']);
    }

    public function testClaimStatusRejectsTaskOnTerminalRun(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'status' => RunStatus::Completed->value,
        ])->save();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->claimStatus($task->id);

        $this->assertFalse($result['claimed']);
        $this->assertSame('run_closed', $result['reason']);
    }

    public function testClaimReturnsNullOnFailure(): void
    {
        $result = $this->bridge->claim('nonexistent-task-id');

        $this->assertNull($result);
    }

    public function testClaimReturnsPayloadOnSuccess(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->claim($task->id, 'worker-1');

        $this->assertNotNull($result);
        $this->assertSame($task->id, $result['task_id']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertArrayNotHasKey('reason', $result);
    }

    public function testHistoryPayloadReturnsRunHistory(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowHistoryEvent::record($run, \Workflow\V2\Enums\HistoryEventType::WorkflowStarted, [
            'workflow_class' => TestGreetingWorkflow::class,
            'workflow_type' => 'test-greeting-workflow',
        ], $task);

        $result = $this->bridge->historyPayload($task->id);

        $this->assertNotNull($result);
        $this->assertSame($task->id, $result['task_id']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame('test-greeting-workflow', $result['workflow_type']);
        $this->assertCount(1, $result['history_events']);
        $this->assertSame('WorkflowStarted', $result['history_events'][0]['event_type']);
    }

    public function testFiberRunnerReplaysHistoryPayloadWithBridgeAssignedCommandSequences(): void
    {
        self::stopWorkers();
        Queue::fake();

        $run = $this->createWaitingRun();
        $workflowClass = BridgeHistorySequenceWorkflow::class;
        $workflowType = 'bridge-history-sequence-workflow';

        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $instance->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ])->save();
        $run->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', ['polyglot']),
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::StartAccepted, [
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ]);

        $firstTask = $this->createLeasedTask($run);
        $firstHistory = $this->bridge->historyPayload($firstTask->id);

        $this->assertNotNull($firstHistory);
        $this->assertSame(2, $firstHistory['last_history_sequence']);

        $firstStep = WorkflowFiberRunner::forClass(
            $workflowClass,
            $instance->id,
            $run->id,
            ['polyglot'],
            'avro',
            $firstHistory['history_events'],
        )->step();

        $this->assertSame('schedule_activity', $firstStep->command['type']);
        $this->assertSame('demo.first', $firstStep->command['activity_type']);

        $scheduled = $this->bridge->complete($firstTask->id, $firstStep->commands);

        $this->assertTrue($scheduled['completed']);
        $this->assertCount(1, $scheduled['created_task_ids']);

        /** @var WorkflowHistoryEvent $scheduledEvent */
        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->firstOrFail();

        $this->assertSame(3, (int) $scheduledEvent->sequence);
        $this->assertSame(1, $scheduledEvent->payload['sequence']);

        /** @var ActivityTaskBridge $activityBridge */
        $activityBridge = $this->app->make(ActivityTaskBridge::class);
        $activityClaim = $activityBridge->claim($scheduled['created_task_ids'][0], 'activity-worker-1');

        $this->assertNotNull($activityClaim);
        $this->assertIsString($activityClaim['activity_attempt_id']);

        $activityAttemptId = $activityClaim['activity_attempt_id'];
        $activityResult = $activityBridge->complete($activityAttemptId, 'first-result');

        $this->assertTrue($activityResult['recorded']);
        $this->assertIsString($activityResult['next_task_id']);

        $resumeTaskId = $activityResult['next_task_id'];
        $resumeClaim = $this->bridge->claim($resumeTaskId, 'external-worker-1');

        $this->assertNotNull($resumeClaim);

        $resumeHistory = $this->bridge->historyPayload($resumeTaskId);

        $this->assertNotNull($resumeHistory);

        $completedEvent = collect($resumeHistory['history_events'])
            ->firstWhere('event_type', 'ActivityCompleted');

        $this->assertIsArray($completedEvent);
        $this->assertSame(1, $completedEvent['payload']['sequence']);

        $resumedStep = WorkflowFiberRunner::forClass(
            $workflowClass,
            $instance->id,
            $run->id,
            ['polyglot'],
            'avro',
            $resumeHistory['history_events'],
        )->step();

        $this->assertSame('schedule_activity', $resumedStep->command['type']);
        $this->assertSame('demo.second', $resumedStep->command['activity_type']);
        $this->assertSame(
            ['first-result'],
            Serializer::unserializeWithCodec('avro', $resumedStep->command['arguments']),
        );
    }

    public function testFiberRunnerAuthorsAndWaitsOnNestedSelectionThroughPersistedBridgeHistory(): void
    {
        $run = $this->createWaitingRun();
        $workflowClass = BridgeNestedFailureSelectionWorkflow::class;
        $workflowType = 'nested-failure-selection';

        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $instance->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ])->save();
        $run->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', []),
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::StartAccepted, [
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ]);

        $task = $this->createLeasedTask($run);
        $initialHistory = $this->bridge->historyPayload($task->id);

        $this->assertNotNull($initialHistory);
        $authored = WorkflowFiberRunner::forClass(
            $workflowClass,
            $instance->id,
            $run->id,
            [],
            'avro',
            $initialHistory['history_events'],
        )->step();

        $this->assertSame(
            ['schedule_activity', 'schedule_activity', 'start_timer'],
            array_column($authored->commands, 'type'),
        );
        $this->assertSame([1, 1, 1], array_map(
            static fn (array $command): int => $command['parallel_group_path'][0][
                'parallel_group_base_sequence'
            ],
            $authored->commands,
        ));
        $this->assertSame(['group', 'group', 'timer'], array_map(
            static fn (array $command): string => $command['parallel_group_path'][0]['selection_member_kind'],
            $authored->commands,
        ));

        $scheduled = $this->bridge->complete($task->id, $authored->commands);

        $this->assertTrue($scheduled['completed']);
        $this->assertCount(3, $scheduled['created_task_ids']);

        $persistedHistory = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => [
                'id' => $event->id,
                'sequence' => $event->sequence,
                'event_type' => $event->event_type->value,
                'payload' => $event->payload,
                'recorded_at' => $event->recorded_at?->toJSON(),
            ])
            ->all();
        $waiting = WorkflowFiberRunner::forClass(
            $workflowClass,
            $instance->id,
            $run->id,
            [],
            'avro',
            $persistedHistory,
        )->step();

        $this->assertFalse($waiting->completed);
        $this->assertSame([], $waiting->commands);
        $this->assertSame(
            self::canonicalizeAssociativeMaps(array_column($authored->commands, 'parallel_group_path')),
            self::canonicalizeAssociativeMaps(WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->whereIn('event_type', [
                    HistoryEventType::ActivityScheduled->value,
                    HistoryEventType::TimerScheduled->value,
                ])
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): array => $event->payload['parallel_group_path'])
                ->all()),
        );
    }

    public function testBridgeRejectsOutOfDomainSelectionMemberKeys(): void
    {
        foreach (['', -1] as $memberKey) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $entry = [
                'parallel_group_id' => 'select-calls:1:1',
                'parallel_group_kind' => 'activity',
                'parallel_group_mode' => 'select',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 1,
                'parallel_group_index' => 0,
                'selection_member_key' => $memberKey,
                'selection_member_index' => 0,
                'selection_member_base_sequence' => 1,
                'selection_member_size' => 1,
                'selection_member_kind' => 'activity',
            ];

            $result = $this->bridge->complete($task->id, [[
                'type' => 'schedule_activity',
                'activity_type' => 'invalid-key',
                ...$entry,
                'parallel_group_path' => [$entry],
            ]]);

            $this->assertFalse($result['completed']);
            $this->assertSame('invalid_commands', $result['reason']);
        }
    }

    public function testFiberRunnerReplaysExternalPayloadHistoryWithBridgeNamespace(): void
    {
        $namespace = 'tenant-a';
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $policy = $this->bindNamespacedExternalPayloadPolicy($driver, $namespace);
        $run = $this->createWaitingRun($namespace);
        $workflowClass = BridgeHistorySequenceWorkflow::class;
        $workflowType = 'bridge-history-sequence-workflow';

        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $instance->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ])->save();
        $run->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', ['polyglot']),
        ])->save();

        $storedResult = ExternalPayloads::externalize(
            Serializer::serializeWithCodec('avro', 'first-result'),
            'avro',
            $driver,
            1,
        );

        WorkflowHistoryEvent::record($run, HistoryEventType::StartAccepted, [
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityCompleted, [
            'sequence' => 1,
            'result' => ExternalPayloads::historyValue($storedResult, 'avro', $namespace),
            'payload_codec' => 'avro',
        ]);

        $task = $this->createLeasedTask($run);
        $history = $this->bridge->historyPayload($task->id);

        $this->assertNotNull($history);
        $this->assertSame($namespace, $history['namespace']);
        $this->assertSame($namespace, $history['history_events'][0]['namespace']);

        $step = WorkflowFiberRunner::forClass(
            $workflowClass,
            $instance->id,
            $run->id,
            ['polyglot'],
            'avro',
            $history['history_events'],
        )->step();

        $this->assertSame('schedule_activity', $step->command['type']);
        $this->assertSame('demo.second', $step->command['activity_type']);
        $this->assertSame(['first-result'], Serializer::unserializeWithCodec('avro', $step->command['arguments']));
        $this->assertSame([$namespace], $policy->driverNamespaces);
    }

    public function testFiberRunnerReplaysRealWorkflowStubSignalReceivedPayloadFromBridgeHistory(): void
    {
        Queue::fake();
        BridgeProtocolSignalReplayWorkflow::reset();

        $workflow = WorkflowStub::make(BridgeProtocolSignalReplayWorkflow::class, 'bridge-protocol-signal-replay');
        $workflow->start();
        $runId = $workflow->runId();

        $this->assertIsString($runId);

        /** @var WorkflowTask $firstTask */
        $firstTask = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        $this->assertNotNull($this->bridge->claim($firstTask->id, 'protocol-worker-1'));

        $firstHistory = $this->bridge->historyPayload($firstTask->id);

        $this->assertNotNull($firstHistory);

        $firstStep = WorkflowFiberRunner::forClass(
            BridgeProtocolSignalReplayWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            $firstHistory['payload_codec'],
            $firstHistory['history_events'],
        )->step();

        $this->assertFalse($firstStep->completed);
        $this->assertSame('open_signal_wait', $firstStep->command['type']);
        $this->assertSame('increment', $firstStep->command['signal_name']);

        $opened = $this->bridge->complete($firstTask->id, $firstStep->commands);

        $this->assertTrue($opened['completed']);
        $this->assertSame('waiting', $opened['run_status']);

        $signalResult = $workflow->signal('increment', 7);

        $this->assertTrue($signalResult->accepted());

        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()
            ->where('workflow_command_id', $signalResult->commandId())
            ->sole();

        /** @var WorkflowHistoryEvent $storedSignalReceived */
        $storedSignalReceived = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::SignalReceived->value)
            ->sole();

        $this->assertSame($signal->id, $storedSignalReceived->payload['signal_id'] ?? null);
        $this->assertSame($signal->arguments, $storedSignalReceived->payload['arguments'] ?? null);
        $this->assertSame($signal->payload_codec, $storedSignalReceived->payload['payload_codec'] ?? null);
        $this->assertArrayNotHasKey('workflow_sequence', $storedSignalReceived->payload);

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        $this->assertSame($signal->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertNotNull($this->bridge->claim($signalTask->id, 'protocol-worker-2'));

        $resumeHistory = $this->bridge->historyPayload($signalTask->id);
        $pagedHistory = $this->bridge->historyPayloadPaginated($signalTask->id);

        $this->assertNotNull($resumeHistory);
        $this->assertNotNull($pagedHistory);

        foreach ([$resumeHistory, $pagedHistory] as $history) {
            $received = collect($history['history_events'])
                ->firstWhere('event_type', HistoryEventType::SignalReceived->value);

            $this->assertIsArray($received);
            $this->assertSame($signal->id, $received['payload']['signal_id'] ?? null);
            $this->assertSame($signal->payload_codec, $received['payload']['payload_codec'] ?? null);
            $this->assertSame(
                [7],
                Serializer::unserializeWithCodec(
                    $received['payload']['arguments']['codec'],
                    $received['payload']['arguments']['blob'],
                ),
            );
        }

        $resumeStep = WorkflowFiberRunner::forClass(
            BridgeProtocolSignalReplayWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            $resumeHistory['payload_codec'],
            $resumeHistory['history_events'],
        )->step();

        $this->assertFalse($resumeStep->completed);
        $this->assertSame('open_signal_wait', $resumeStep->command['type']);
        $this->assertSame('increment', $resumeStep->command['signal_name']);
        $this->assertSame(7, BridgeProtocolSignalReplayWorkflow::lastCount());
    }

    public function testBridgeHistoryExposesRapidAcceptedSignalsInInputOrder(): void
    {
        $run = $this->createWaitingRun();
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);
        $staleRun = $run->fresh();
        $codec = CodecRegistry::defaultCodec();

        foreach (range(1, 10) as $amount) {
            $command = WorkflowCommand::query()->create([
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'resolved_workflow_run_id' => $run->id,
                'command_type' => 'signal',
                'target_scope' => 'instance',
                'status' => 'accepted',
                'outcome' => 'signal_received',
                'workflow_class' => $run->workflow_class,
                'workflow_type' => $run->workflow_type,
                'payload_codec' => $codec,
                'payload' => Serializer::serializeWithCodec($codec, [
                    'name' => 'increment',
                    'arguments' => [$amount],
                ]),
                'command_sequence' => $amount,
                'message_sequence' => $amount,
                'accepted_at' => now()
                    ->addMicroseconds($amount),
            ]);
            $signal = WorkflowSignal::query()->create([
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'target_scope' => 'instance',
                'resolved_workflow_run_id' => $run->id,
                'signal_name' => 'increment',
                'signal_wait_id' => sprintf('signal:%02d', $amount),
                'status' => 'received',
                'outcome' => 'signal_received',
                'command_sequence' => $amount,
                'payload_codec' => $codec,
                'arguments' => Serializer::serializeWithCodec($codec, [$amount]),
                'received_at' => $command->accepted_at,
            ]);

            $staleRun->forceFill([
                'last_history_sequence' => 0,
            ]);
            $staleRun->syncOriginalAttributes(['last_history_sequence']);

            WorkflowHistoryEvent::record($staleRun, HistoryEventType::SignalReceived, [
                'workflow_command_id' => $command->id,
                'signal_id' => $signal->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'signal_name' => 'increment',
                'signal_wait_id' => $signal->signal_wait_id,
            ], null, $command);
        }

        $history = $this->bridge->historyPayload($task->id);
        $this->assertNotNull($history);

        $signalEvents = collect($history['history_events'])
            ->filter(static fn (array $event): bool => $event['event_type'] === HistoryEventType::SignalReceived->value)
            ->values();
        $observedAmounts = $signalEvents
            ->map(static function (array $event): int {
                $arguments = Serializer::unserializeWithCodec(
                    $event['payload']['arguments']['codec'],
                    $event['payload']['arguments']['blob'],
                );

                return (int) $arguments[0];
            })
            ->all();

        $this->assertSame(range(1, 10), $signalEvents->pluck('sequence')->all());
        $this->assertSame(range(1, 10), $observedAmounts);
        $this->assertSame(55, array_sum($observedAmounts));
    }

    public function testProtocolOpenSignalWaitUsesBufferedSignalWaitIdWhenSignalArrivesDuringLeasedTask(): void
    {
        Queue::fake();
        BridgeProtocolSignalReplayWorkflow::reset();

        $workflow = WorkflowStub::make(BridgeProtocolSignalReplayWorkflow::class, 'bridge-protocol-buffered-signal');
        $workflow->start();
        $runId = $workflow->runId();

        $this->assertIsString($runId);

        /** @var WorkflowTask $firstTask */
        $firstTask = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        $this->assertNotNull($this->bridge->claim($firstTask->id, 'protocol-worker-1'));

        $firstHistory = $this->bridge->historyPayload($firstTask->id);

        $this->assertNotNull($firstHistory);

        $firstStep = WorkflowFiberRunner::forClass(
            BridgeProtocolSignalReplayWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            $firstHistory['payload_codec'],
            $firstHistory['history_events'],
        )->step();

        $this->assertFalse($firstStep->completed);
        $this->assertSame('open_signal_wait', $firstStep->command['type']);
        $this->assertSame('increment', $firstStep->command['signal_name']);

        $signalResult = $workflow->signal('increment', 7);

        $this->assertTrue($signalResult->accepted());

        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()
            ->where('workflow_command_id', $signalResult->commandId())
            ->sole();
        $bufferedWaitId = $signal->signal_wait_id;

        $this->assertIsString($bufferedWaitId);

        /** @var WorkflowHistoryEvent $received */
        $received = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::SignalReceived->value)
            ->sole();

        $this->assertSame($bufferedWaitId, $received->payload['signal_wait_id'] ?? null);

        $opened = $this->bridge->complete($firstTask->id, $firstStep->commands);

        $this->assertTrue($opened['completed']);
        $this->assertSame('waiting', $opened['run_status']);
        $this->assertCount(1, $opened['created_task_ids']);

        /** @var WorkflowHistoryEvent $waitOpened */
        $waitOpened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->sole();

        $this->assertSame('increment', $waitOpened->payload['signal_name'] ?? null);
        $this->assertSame($bufferedWaitId, $waitOpened->payload['signal_wait_id'] ?? null);

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()
            ->whereKey($opened['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame($signal->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame($bufferedWaitId, $signalTask->payload['signal_wait_id'] ?? null);

        $this->assertNotNull($this->bridge->claim($signalTask->id, 'protocol-worker-2'));

        $resumeHistory = $this->bridge->historyPayload($signalTask->id);

        $this->assertNotNull($resumeHistory);

        $resumeStep = WorkflowFiberRunner::forClass(
            BridgeProtocolSignalReplayWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            $resumeHistory['payload_codec'],
            $resumeHistory['history_events'],
        )->step();

        $this->assertFalse($resumeStep->completed);
        $this->assertSame('open_signal_wait', $resumeStep->command['type']);
        $this->assertSame(7, BridgeProtocolSignalReplayWorkflow::lastCount());
    }

    public function testSignalWaitAndDeliverySeeAdmissionCommittedAfterTheTransactionSnapshot(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('This regression requires MySQL repeatable-read snapshots.');
        }
        Queue::fake();
        $run = $this->createWaitingRun();
        $this->makeDefinitionUnavailableWithDurableCommandContract($run);
        $task = $this->createLeasedTask($run);
        $signal = $this->recordReceivedSignal($run, 'advance', 'signal-command:snapshot-admission', [7]);
        $received = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalReceived->value)->sole();
        $signalAttributes = $signal->getAttributes();
        $receivedAttributes = $received->getAttributes();
        $signal->delete();
        $received->delete();
        config()
            ->set('database.connections.signal_snapshot_peer', DB::connection()->getConfig());
        $peer = DB::connection('signal_snapshot_peer');
        $level = DB::transactionLevel();
        try {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::beginTransaction();
            $this->assertSame(0, WorkflowSignal::query()->where('workflow_run_id', $run->id)->count());
            // A second committed connection models admission after that read,
            // before completion takes its existing run/task locks.
            $peer->table($signal->getTable())
                ->insert($signalAttributes);
            $peer->table($received->getTable())
                ->insert($receivedAttributes);
            $outcome = $this->bridge->complete($task->id, [[
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
            ]]);
            DB::commit();
            $this->assertTrue($outcome['completed']);
            $opened = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::SignalWaitOpened->value)->sole();
            $this->assertSame($signal->signal_wait_id, $opened->payload['signal_wait_id']);
            $this->assertCount(1, $outcome['created_task_ids']);
            $delivery = WorkflowTask::query()->findOrFail($outcome['created_task_ids'][0]);
            $this->assertSame($signal->id, $delivery->payload['workflow_signal_id']);
            $this->assertSame($signal->signal_wait_id, $delivery->payload['signal_wait_id']);
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            DB::purge('signal_snapshot_peer');
        }
    }

    public function testProtocolSignalAfterOpenSignalWaitUsesCommittedWaitId(): void
    {
        Queue::fake();
        BridgeProtocolSignalReplayWorkflow::reset();

        $workflow = WorkflowStub::make(BridgeProtocolSignalReplayWorkflow::class, 'bridge-protocol-open-signal');
        $workflow->start();
        $runId = $workflow->runId();

        $this->assertIsString($runId);

        /** @var WorkflowTask $firstTask */
        $firstTask = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        $this->assertNotNull($this->bridge->claim($firstTask->id, 'protocol-worker-1'));

        $firstHistory = $this->bridge->historyPayload($firstTask->id);

        $this->assertNotNull($firstHistory);

        $firstStep = WorkflowFiberRunner::forClass(
            BridgeProtocolSignalReplayWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            $firstHistory['payload_codec'],
            $firstHistory['history_events'],
        )->step();

        $opened = $this->bridge->complete($firstTask->id, $firstStep->commands);

        $this->assertTrue($opened['completed']);
        $this->assertSame('waiting', $opened['run_status']);

        /** @var WorkflowHistoryEvent $waitOpened */
        $waitOpened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->sole();
        $openWaitId = $waitOpened->payload['signal_wait_id'] ?? null;

        $this->assertIsString($openWaitId);

        $signalResult = $workflow->signal('increment', 3);

        $this->assertTrue($signalResult->accepted());

        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()
            ->where('workflow_command_id', $signalResult->commandId())
            ->sole();

        $this->assertSame($openWaitId, $signal->signal_wait_id);

        /** @var WorkflowHistoryEvent $received */
        $received = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::SignalReceived->value)
            ->sole();

        $this->assertSame($openWaitId, $received->payload['signal_wait_id'] ?? null);

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        $this->assertSame($signal->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame($openWaitId, $signalTask->payload['signal_wait_id'] ?? null);

        $this->assertNotNull($this->bridge->claim($signalTask->id, 'protocol-worker-2'));

        $resumeHistory = $this->bridge->historyPayload($signalTask->id);

        $this->assertNotNull($resumeHistory);

        $resumeStep = WorkflowFiberRunner::forClass(
            BridgeProtocolSignalReplayWorkflow::class,
            $workflow->id(),
            $runId,
            [],
            $resumeHistory['payload_codec'],
            $resumeHistory['history_events'],
        )->step();

        $this->assertFalse($resumeStep->completed);
        $this->assertSame('open_signal_wait', $resumeStep->command['type']);
        $this->assertSame(3, BridgeProtocolSignalReplayWorkflow::lastCount());
    }

    public function testHistoryPayloadReturnsLegacyArgumentsAndExternalizedEnvelope(): void
    {
        $run = $this->createWaitingRun();
        $codec = CodecRegistry::defaultCodec();
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $storedArguments = ExternalPayloads::externalize(
            Serializer::serializeWithCodec($codec, ['Taylor']),
            $codec,
            $driver,
            1,
        );
        $run->forceFill([
            'payload_codec' => $codec,
            'arguments' => $storedArguments,
        ])->save();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $full = $this->bridge->historyPayload($task->id);
        $page = $this->bridge->historyPayloadPaginated($task->id);

        foreach ([$full, $page] as $payload) {
            $this->assertIsArray($payload);
            $this->assertSame($storedArguments, $payload['arguments']);
            $this->assertIsArray($payload['arguments_envelope']);
            $this->assertSame($codec, $payload['arguments_envelope']['codec']);
            $this->assertArrayHasKey('external_storage', $payload['arguments_envelope']);
            $this->assertArrayNotHasKey('blob', $payload['arguments_envelope']);
            $this->assertSame(
                ExternalPayloadReference::SCHEMA,
                $payload['arguments_envelope']['external_storage']['schema']
            );
        }
    }

    public function testHistoryPayloadReturnsNullForMissingTask(): void
    {
        $result = $this->bridge->historyPayload('nonexistent');

        $this->assertNull($result);
    }

    public function testHistoryPayloadPublishesExactEventCountPressureBudget(): void
    {
        $this->assertHistoryBudgetPressureResponses(HistoryBudget::DIMENSION_EVENT_COUNT);
    }

    public function testHistoryPayloadPublishesExactByteSizePressureBudget(): void
    {
        $this->assertHistoryBudgetPressureResponses(HistoryBudget::DIMENSION_SIZE_BYTES);
    }

    public function testHistoryPayloadPublishesExactFanOutPressureBudget(): void
    {
        $this->assertHistoryBudgetPressureResponses(HistoryBudget::DIMENSION_FAN_OUT);
    }

    public function testHistoryPayloadPaginatedUsesConfiguredSummaryCountersWithoutHydratingHistory(): void
    {
        config()->set('workflows.v2.history_budget.continue_as_new_event_threshold', 20);
        config()
            ->set('workflows.v2.history_budget.continue_as_new_size_bytes_threshold', 1000000);
        config()
            ->set('workflows.v2.history_budget.continue_as_new_fan_out_threshold', 100);

        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        for ($sequence = 1; $sequence <= 25; $sequence++) {
            WorkflowHistoryEvent::record($run, HistoryEventType::SideEffectRecorded, [
                'sequence' => $sequence,
                'result' => "value-{$sequence}",
            ], $task);
        }

        $expected = HistoryBudget::forRun($run);
        $run->unsetRelation('historyEvents');
        $this->createHistoryBudgetSummary(
            $run,
            $expected['history_event_count'],
            $expected['history_size_bytes'],
            $expected['history_fan_out'],
        );
        ConfiguredBridgeWorkflowRunSummary::$retrievedCount = 0;
        config()
            ->set('workflows.v2.run_summary_model', ConfiguredBridgeWorkflowRunSummary::class);

        $retrievedHistoryEvents = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->bridge->historyPayloadPaginated($task->id, 0, 3);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($result);
        $this->assertHistoryBudgetResponseMatches($expected, $result);
        $this->assertCount(3, $result['history_events']);
        $this->assertSame($expected['history_event_count'], $result['total_history_events']);
        $this->assertSame($expected['history_size_bytes'], $result['history_size_bytes']);
        $this->assertSame($expected['history_fan_out'], $result['history_fan_out']);
        $this->assertTrue($result['continue_as_new_recommended']);
        $this->assertSame(HistoryBudget::PRESSURE_CONTINUE_AS_NEW_RECOMMENDED, $result['history_budget_pressure']);
        $this->assertSame($expected['pressure_dimensions'], $result['history_budget_pressure_dimensions']);
        $this->assertSame(4, $retrievedHistoryEvents);
        $this->assertSame(1, ConfiguredBridgeWorkflowRunSummary::$retrievedCount);
        $this->assertNotEmpty($retrievedRuns);
        $this->assertFalse($run->relationLoaded('historyEvents'));

        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
        }

        $historyQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'),
        ));

        $this->assertCount(1, $historyQueries);
        $this->assertStringContainsString('limit 4', strtolower($historyQueries[0]['query']));
    }

    public function testHistoryPayloadPaginatedUsesBoundedAggregatesWhenSummaryIsMissingOrStale(): void
    {
        config()->set('workflows.v2.history_budget.continue_as_new_event_threshold', 100);
        config()
            ->set('workflows.v2.history_budget.continue_as_new_size_bytes_threshold', 1000000);
        config()
            ->set('workflows.v2.history_budget.continue_as_new_fan_out_threshold', 10);

        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
            'sequence' => 1,
            'activity_type' => "bounded/fallback-é-東京-🧭-\u{2028}",
            'parallel_group_id' => 'fallback-group',
            'parallel_group_kind' => 'all',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => 'not-numeric',
            'parallel_group_index' => 0,
        ], $task);

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
            'sequence' => 2,
            'activity_type' => "bounded/fallback-é-東京-🧭-\u{2028}",
            'parallel_group_id' => 'fallback-group',
            'parallel_group_kind' => 'all',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => 12,
            'parallel_group_index' => 1,
        ], $task);

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
            'sequence' => 3,
            'activity_type' => "bounded/fallback-é-東京-🧭-\u{2028}",
            'parallel_group_id' => 'fallback-group',
            'parallel_group_kind' => 'all',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => 99,
            'parallel_group_index' => 2,
        ], $task);

        for ($sequence = 4; $sequence <= 25; $sequence++) {
            WorkflowHistoryEvent::record($run, HistoryEventType::SideEffectRecorded, [
                'sequence' => $sequence,
                'result' => "value-{$sequence}-literal-\\u00e9-/-é-東京-🧭",
            ], $task);
        }

        $expected = HistoryBudget::forRun($run);
        $run->unsetRelation('historyEvents');

        $this->assertSame(12, $expected['history_fan_out']);

        $retrievedHistoryEvents = 0;
        /** @var list<WorkflowRun> $retrievedRuns */
        $retrievedRuns = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function () use (&$retrievedHistoryEvents): void {
                $retrievedHistoryEvents++;
            },
        );
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $retrievedRun) use (&$retrievedRuns): void {
                $retrievedRuns[] = $retrievedRun;
            },
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = $this->bridge->historyPayloadPaginated($task->id, 0, 2);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $boundedBudget = HistoryBudget::forRunBounded($run);

        $this->assertNotNull($result);
        $this->assertHistoryBudgetResponseMatches($expected, $result);
        $this->assertCount(2, $result['history_events']);
        $this->assertSame($expected['history_event_count'], $result['total_history_events']);
        $this->assertSame($expected['history_size_bytes'], $result['history_size_bytes']);
        $this->assertSame($expected['history_fan_out'], $result['history_fan_out']);
        $this->assertSame($expected, $boundedBudget);
        $this->assertTrue($result['continue_as_new_recommended']);
        $this->assertSame(HistoryBudget::PRESSURE_CONTINUE_AS_NEW_RECOMMENDED, $result['history_budget_pressure']);
        $this->assertSame($expected['pressure_dimensions'], $result['history_budget_pressure_dimensions']);
        $this->assertSame(3, $retrievedHistoryEvents);
        $this->assertNotEmpty($retrievedRuns);
        $this->assertFalse($run->relationLoaded('historyEvents'));

        foreach ($retrievedRuns as $retrievedRun) {
            $this->assertFalse($retrievedRun->relationLoaded('historyEvents'));
        }

        $historyQueries = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], 'workflow_history_events'),
        ));

        $this->assertCount(2, $historyQueries);
        $this->assertTrue(collect($historyQueries)->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'count(*)'),
        ));
        $this->assertTrue(collect($historyQueries)->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'limit 3'),
        ));

        $incompleteSummary = $this->createHistoryBudgetSummary($run, $expected['history_event_count'], 0, 0);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $incompleteSummaryResult = $this->bridge->historyPayloadPaginated($task->id, 23, 2);
        $incompleteSummaryQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($incompleteSummaryResult);
        $this->assertHistoryBudgetResponseMatches($expected, $incompleteSummaryResult);
        $this->assertCount(2, $incompleteSummaryResult['history_events']);
        $this->assertSame($expected['history_event_count'], $incompleteSummaryResult['total_history_events']);
        $this->assertSame($expected['history_size_bytes'], $incompleteSummaryResult['history_size_bytes']);
        $this->assertSame($expected['history_fan_out'], $incompleteSummaryResult['history_fan_out']);
        $this->assertTrue($incompleteSummaryResult['continue_as_new_recommended']);
        $this->assertSame(
            $expected['pressure_dimensions'],
            $incompleteSummaryResult['history_budget_pressure_dimensions'],
        );
        $this->assertSame($expected, HistoryBudget::forRunBounded($run));
        $this->assertTrue(collect($incompleteSummaryQueries)->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'count(*)'),
        ));

        $incompleteSummary->forceFill([
            'history_event_count' => 1,
            'history_size_bytes' => 1,
            'history_fan_out' => 1,
        ])->save();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $staleSummaryResult = $this->bridge->historyPayloadPaginated($task->id, 23, 2);
        $staleSummaryQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($staleSummaryResult);
        $this->assertHistoryBudgetResponseMatches($expected, $staleSummaryResult);
        $this->assertSame($expected['history_event_count'], $staleSummaryResult['total_history_events']);
        $this->assertSame($expected['history_size_bytes'], $staleSummaryResult['history_size_bytes']);
        $this->assertSame($expected['history_fan_out'], $staleSummaryResult['history_fan_out']);
        $this->assertSame(
            $expected['pressure_dimensions'],
            $staleSummaryResult['history_budget_pressure_dimensions'],
        );
        $this->assertTrue(collect($staleSummaryQueries)->contains(
            static fn (array $query): bool => str_contains(strtolower($query['query']), 'count(*)'),
        ));
        $this->assertFalse($run->relationLoaded('historyEvents'));
    }

    public function testHistoryPayloadPaginatedReturnsFirstPage(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        for ($i = 1; $i <= 5; $i++) {
            WorkflowHistoryEvent::record($run, HistoryEventType::SideEffectRecorded, [
                'sequence' => $i,
                'result' => "value-{$i}",
            ], $task);
        }

        $result = $this->bridge->historyPayloadPaginated($task->id, 0, 3);

        $this->assertNotNull($result);
        $this->assertSame($task->id, $result['task_id']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame(0, $result['after_sequence']);
        $this->assertSame(3, $result['page_size']);
        $this->assertTrue($result['has_more']);
        $this->assertNotNull($result['next_after_sequence']);
        $this->assertCount(3, $result['history_events']);
        $this->assertSame(1, $result['history_events'][0]['sequence']);
        $this->assertSame(3, $result['history_events'][2]['sequence']);
    }

    public function testHistoryPayloadPaginatedReturnsLastPage(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        for ($i = 1; $i <= 5; $i++) {
            WorkflowHistoryEvent::record($run, HistoryEventType::SideEffectRecorded, [
                'sequence' => $i,
                'result' => "value-{$i}",
            ], $task);
        }

        $result = $this->bridge->historyPayloadPaginated($task->id, 3, 3);

        $this->assertNotNull($result);
        $this->assertFalse($result['has_more']);
        $this->assertNull($result['next_after_sequence']);
        $this->assertCount(2, $result['history_events']);
        $this->assertSame(4, $result['history_events'][0]['sequence']);
        $this->assertSame(5, $result['history_events'][1]['sequence']);
    }

    public function testHistoryPayloadPaginatedReturnsEmptyPageBeyondEnd(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => TestGreetingWorkflow::class,
            'workflow_type' => 'test-greeting-workflow',
        ], $task);

        $result = $this->bridge->historyPayloadPaginated($task->id, 999, 10);

        $this->assertNotNull($result);
        $this->assertFalse($result['has_more']);
        $this->assertNull($result['next_after_sequence']);
        $this->assertCount(0, $result['history_events']);
    }

    public function testHistoryPayloadPaginatedReturnsNullForMissingTask(): void
    {
        $result = $this->bridge->historyPayloadPaginated('nonexistent');

        $this->assertNull($result);
    }

    public function testHistoryPayloadPaginatedClampsPageSize(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => TestGreetingWorkflow::class,
            'workflow_type' => 'test-greeting-workflow',
        ], $task);

        // Request page_size of 5000, should be clamped to MAX_HISTORY_PAGE_SIZE
        $result = $this->bridge->historyPayloadPaginated($task->id, 0, 5000);

        $this->assertNotNull($result);
        $this->assertSame(1000, $result['page_size']);
    }

    public function testFailRecordsTaskFailure(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->fail($task->id, 'Worker crashed');

        $this->assertTrue($result['recorded']);
        $this->assertNull($result['reason']);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('Worker crashed', $task->last_error);
        $this->assertNull($task->lease_expires_at);
    }

    public function testFailWithThrowable(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->fail($task->id, new RuntimeException('Replay failed'));

        $this->assertTrue($result['recorded']);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('Replay failed', $task->last_error);
    }

    public function testFailRejectsCompletedTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Completed->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->fail($task->id, 'Late failure');

        $this->assertFalse($result['recorded']);
        $this->assertSame('task_not_active', $result['reason']);
    }

    #[DataProvider('expiredCooperativeCleanupOffsets')]
    public function testPortableCompletionRejectsExpiredCooperativeCleanup(int $secondsAfterDeadline): void
    {
        [$run, $task] = $this->createLeasedCooperativeCleanupRun();
        $deadline = $run->cancellation_deadline_at;
        $this->assertNotNull($deadline);

        try {
            Carbon::setTestNow($deadline->copy()->addSeconds($secondsAfterDeadline));
            $result = $this->bridge->complete($task->id, [[
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('late result'),
            ]]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertFalse($result['completed']);
        $this->assertSame('run_cancelled', $result['reason']);
        $this->assertSame('cancelled', $result['run_status']);
        $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
        $this->assertNull($run->output);
        $this->assertSame(TaskStatus::Cancelled, $task->refresh()->status);
        $this->assertNull($task->lease_expires_at);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->where('workflow_command_id', $run->cancellation_request_command_id)
            ->count());
        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => HistoryEventType::WorkflowCompleted->value,
        ]);

        $duplicate = $this->bridge->complete($task->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize('duplicate late result'),
        ]]);
        $this->assertFalse($duplicate['completed']);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->count());
    }

    #[DataProvider('expiredCooperativeCleanupOffsets')]
    public function testPortableHeartbeatRejectsExpiredCooperativeCleanup(int $secondsAfterDeadline): void
    {
        [$run, $task] = $this->createLeasedCooperativeCleanupRun();
        $deadline = $run->cancellation_deadline_at;
        $this->assertNotNull($deadline);

        try {
            Carbon::setTestNow($deadline->copy()->addSeconds($secondsAfterDeadline));
            $result = $this->bridge->heartbeat($task->id);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertFalse($result['renewed']);
        $this->assertSame('run_closed', $result['reason']);
        $this->assertSame('cancelled', $result['run_status']);
        $this->assertSame('cancelled', $result['run_closed_reason']);
        $this->assertSame('cancelled', $result['task_status']);
        $this->assertNotNull($result['run_closed_at']);
        $this->assertNull($result['lease_expires_at']);
        $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
        $this->assertSame(TaskStatus::Cancelled, $task->refresh()->status);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->where('workflow_command_id', $run->cancellation_request_command_id)
            ->count());
    }

    #[DataProvider('portableCleanupDeadlineBoundaries')]
    public function testPortableCleanupDeadlineCancelsOpenResources(string $boundary): void
    {
        [$run, $task] = $this->createLeasedCooperativeCleanupRun();
        $deadline = $run->cancellation_deadline_at;
        $this->assertNotNull($deadline);

        $cleanup = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'cleanup-activity',
            ],
            [
                'type' => 'start_timer',
                'delay_seconds' => 300,
            ],
        ]);
        $this->assertTrue($cleanup['completed']);
        $this->assertSame('waiting', $cleanup['run_status']);
        $this->assertSame(ActivityStatus::Pending, $run->activityExecutions()->sole()->status);
        $this->assertSame(TimerStatus::Pending, $run->timers()->sole()->status);
        $task = $this->createLeasedTask($run);

        try {
            Carbon::setTestNow($deadline);
            $report = TaskWatchdog::runPass(respectThrottle: false, runIds: [$run->id]);
            $this->assertSame(0, $report['deadline_expired_tasks_created']);
            $this->assertSame(1, $report['cancellation_deadlines_enforced']);
            $result = $boundary === 'heartbeat'
                ? $this->bridge->heartbeat($task->id)
                : $this->bridge->complete($task->id, [[
                    'type' => 'schedule_activity',
                    'activity_type' => 'too-late-activity',
                ]]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertFalse($result[$boundary === 'heartbeat' ? 'renewed' : 'completed']);
        $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
        $this->assertSame(ActivityStatus::Cancelled, $run->activityExecutions()->sole()->status);
        $this->assertSame(TimerStatus::Cancelled, $run->timers()->sole()->status);
        $this->assertSame(0, $run->tasks()->whereIn('status', [
            TaskStatus::Ready->value,
            TaskStatus::Leased->value,
        ])->count());
        $this->assertSame(0, $run->tasks()->whereNotNull('lease_expires_at')->count());
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityCancelled->value)
            ->where('workflow_command_id', $run->cancellation_request_command_id)
            ->count());
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::TimerCancelled->value)
            ->where('workflow_command_id', $run->cancellation_request_command_id)
            ->count());
        $this->assertDatabaseMissing('activity_executions', [
            'workflow_run_id' => $run->id,
            'activity_type' => 'too-late-activity',
        ]);

        $duplicate = $this->bridge->heartbeat($task->id);
        $this->assertFalse($duplicate['renewed']);
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->count());
    }

    public function testPortableCleanupDeadlineRejectsCompletionAfterWatchdogReclaimsLostWorker(): void
    {
        [$run, $task] = $this->createLeasedCooperativeCleanupRun();
        $deadline = $run->cancellation_deadline_at;
        $this->assertNotNull($deadline);
        $task->forceFill([
            'lease_expires_at' => $deadline->copy()
                ->subSecond(),
        ])->save();

        try {
            Carbon::setTestNow($deadline);
            $report = TaskWatchdog::runPass(respectThrottle: false, runIds: [$run->id]);
            $this->assertSame(1, $report['repaired_existing_tasks']);
            $this->assertSame(1, $report['cancellation_deadlines_enforced']);
            $this->assertSame(TaskStatus::Cancelled, $task->refresh()->status);
            $claimed = $this->bridge->claimStatus($task->id, 'replacement-cleanup-worker');
            $this->assertFalse($claimed['claimed']);
            $result = $this->bridge->complete($task->id, [[
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('late replacement result'),
            ]]);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertFalse($result['completed']);
        $this->assertSame('task_not_leased', $result['reason']);
        $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
        $this->assertNull($run->output);
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowCancelled->value)
            ->where('workflow_command_id', $run->cancellation_request_command_id)
            ->count());
    }

    public static function portableCleanupDeadlineBoundaries(): iterable
    {
        yield 'heartbeat' => ['heartbeat'];
        yield 'completion' => ['completion'];
    }

    public function testPortableHeartbeatRetainsCooperativeCleanupBeforeDeadline(): void
    {
        [$run, $task] = $this->createLeasedCooperativeCleanupRun();
        $deadline = $run->cancellation_deadline_at;
        $this->assertNotNull($deadline);

        try {
            Carbon::setTestNow($deadline->copy()->subSecond());
            $result = $this->bridge->heartbeat($task->id);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertTrue($result['renewed']);
        $this->assertNull($result['reason']);
        $this->assertSame(RunStatus::Waiting, $run->refresh()->status);
        $this->assertSame(TaskStatus::Leased, $task->refresh()->status);
        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => HistoryEventType::WorkflowCancelled->value,
        ]);
    }

    public static function expiredCooperativeCleanupOffsets(): iterable
    {
        yield 'at deadline' => [0];
        yield 'after deadline' => [1];
    }

    public function testHeartbeatExtendsLease(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_expires_at' => now()
                ->addMinute(),
        ]);

        $result = $this->bridge->heartbeat($task->id);

        $this->assertTrue($result['renewed']);
        $this->assertNotNull($result['lease_expires_at']);
        $this->assertNull($result['reason']);
        $this->assertSame('leased', $result['task_status']);

        $task->refresh();
        $this->assertTrue($task->lease_expires_at->isAfter(now()->addMinutes(4)));
    }

    public function testHeartbeatRejectsNonLeasedTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->heartbeat($task->id);

        $this->assertFalse($result['renewed']);
        $this->assertSame('task_not_leased', $result['reason']);
    }

    public function testHeartbeatRejectsTaskOnTerminalRun(): void
    {
        $run = $this->createWaitingRun();
        $closedAt = now()
            ->subSecond();
        $run->forceFill([
            'status' => RunStatus::Cancelled->value,
            'closed_reason' => 'cancelled',
            'closed_at' => $closedAt,
        ])->save();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_expires_at' => now()
                ->addMinute(),
        ]);

        $result = $this->bridge->heartbeat($task->id);

        $this->assertFalse($result['renewed']);
        $this->assertSame('run_closed', $result['reason']);
        $this->assertSame('cancelled', $result['run_status']);
        $this->assertSame('cancelled', $result['run_closed_reason']);
        $this->assertSame($closedAt->toJSON(), $result['run_closed_at']);
    }

    public function testStatusReturnsLeasedTaskMetadata(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
            'attempt_count' => 2,
        ]);

        $result = $this->bridge->status($task->id);

        $this->assertSame($task->id, $result['task_id']);
        $this->assertSame('leased', $result['task_status']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame($run->workflow_instance_id, $result['workflow_instance_id']);
        $this->assertSame('worker-1', $result['lease_owner']);
        $this->assertNotNull($result['lease_expires_at']);
        $this->assertFalse($result['lease_expired']);
        $this->assertSame(2, $result['attempt_count']);
        $this->assertNull($result['reason']);
    }

    public function testStatusDetectsExpiredLease(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'worker-1',
            'lease_expires_at' => now()
                ->subMinute(),
        ]);

        $result = $this->bridge->status($task->id);

        $this->assertSame('leased', $result['task_status']);
        $this->assertTrue($result['lease_expired']);
        $this->assertSame('worker-1', $result['lease_owner']);
        $this->assertNull($result['reason']);
    }

    public function testStatusReturnsReadyTaskWithNoLease(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->status($task->id);

        $this->assertSame($task->id, $result['task_id']);
        $this->assertSame('ready', $result['task_status']);
        $this->assertNull($result['lease_owner']);
        $this->assertNull($result['lease_expires_at']);
        $this->assertFalse($result['lease_expired']);
        $this->assertNull($result['reason']);
    }

    public function testStatusReturnsTaskNotFound(): void
    {
        $result = $this->bridge->status('nonexistent-task-id');

        $this->assertSame('nonexistent-task-id', $result['task_id']);
        $this->assertNull($result['task_status']);
        $this->assertSame('task_not_found', $result['reason']);
    }

    public function testStatusRejectsActivityTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
        ]);

        $result = $this->bridge->status($task->id);

        $this->assertSame('task_not_workflow', $result['reason']);
    }

    public function testStatusReturnsRunStatusFromRun(): void
    {
        $run = $this->createWaitingRun();
        $closedAt = now()
            ->subSecond();
        $run->forceFill([
            'status' => RunStatus::Cancelled->value,
            'closed_reason' => 'cancelled',
            'closed_at' => $closedAt,
        ])->save();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        $result = $this->bridge->status($task->id);

        $this->assertSame('cancelled', $result['run_status']);
        $this->assertSame('cancelled', $result['run_closed_reason']);
        $this->assertSame($closedAt->toJSON(), $result['run_closed_at']);
        $this->assertSame('leased', $result['task_status']);
    }

    public function testStatusNormalizesNullAttemptCount(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
            'attempt_count' => 0,
        ]);

        $result = $this->bridge->status($task->id);

        $this->assertNull($result['attempt_count']);
    }

    public function testClaimStatusRejectsActivityTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
        ]);

        $result = $this->bridge->claimStatus($task->id);

        $this->assertFalse($result['claimed']);
        $this->assertSame('task_not_workflow', $result['reason']);
    }

    // --- poll() compatibility filter ---

    public function testPollFiltersByCompatibility(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-b',
        ]);

        $results = $this->bridge->poll(null, null, 10, 'build-a');

        $this->assertCount(1, $results);
        $this->assertSame('build-a', $results[0]['compatibility']);
    }

    public function testPollWithNullCompatibilityReturnsAll(): void
    {
        $run = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-b',
        ]);

        $results = $this->bridge->poll(null, null, 10, null);

        $this->assertCount(2, $results);
    }

    public function testPollFiltersByWorkflowType(): void
    {
        $matchingRun = $this->createWaitingRun();
        $otherRun = $this->createWaitingRun();

        $otherRun->forceFill([
            'workflow_type' => 'other-workflow-type',
        ])->save();

        WorkflowTask::query()->create([
            'workflow_run_id' => $matchingRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        WorkflowTask::query()->create([
            'workflow_run_id' => $otherRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $results = $this->bridge->poll(null, null, 10, null, null, ['test-greeting-workflow']);

        $this->assertCount(1, $results);
        $this->assertSame($matchingRun->id, $results[0]['workflow_run_id']);
        $this->assertSame('test-greeting-workflow', $results[0]['workflow_type']);
    }

    #[DataProvider('numericWorkflowTypeFilters')]
    public function testPollPreservesExactNumericWorkflowTypes(array $workflowTypes, array $expectedTypes): void
    {
        $tasks = [];
        $expectedTaskIds = [];

        foreach (['17', '0', '017', 'numeric.control'] as $workflowType) {
            $task = $this->createTypedReadyWorkflowTask($workflowType);
            $tasks[$task->id] = $task->getAttributes();

            if (in_array($workflowType, $expectedTypes, true)) {
                $expectedTaskIds[] = $task->id;
            }
        }

        $results = $this->bridge->poll('redis', 'typed-work', 10, 'build-a', 'tenant-a', $workflowTypes);
        $actualTaskIds = array_column($results, 'task_id');
        $actualTypes = array_column($results, 'workflow_type');
        sort($expectedTaskIds, SORT_STRING);
        sort($actualTaskIds, SORT_STRING);
        sort($expectedTypes, SORT_STRING);
        sort($actualTypes, SORT_STRING);

        $this->assertSame($expectedTaskIds, $actualTaskIds);
        $this->assertSame($expectedTypes, $actualTypes);

        foreach ($tasks as $taskId => $attributes) {
            $this->assertSame($attributes, WorkflowTask::query()->findOrFail($taskId)->getAttributes());
        }

        $this->assertSame(0, WorkflowHistoryEvent::query()->count());
    }

    public static function numericWorkflowTypeFilters(): array
    {
        return [
            'zero only' => [['0'], ['0']],
            'mixed numeric names' => [['17', '0', '017'], ['17', '0', '017']],
            'leading zero remains distinct' => [['017'], ['017']],
            'ordinary name' => [['numeric.control'], ['numeric.control']],
            'invalid values do not broaden discovery' => [['', 0, false, null], []],
            'valid zero among invalid values' => [['', 0, false, null, '0'], ['0']],
            'omitted filter keeps unrestricted discovery' => [[], ['17', '0', '017', 'numeric.control']],
        ];
    }

    public function testZeroWorkflowTypePollPreservesRoutingAndAvailabilityGuards(): void
    {
        $matchingTask = $this->createTypedReadyWorkflowTask('0');
        $neighbors = [
            $this->createTypedReadyWorkflowTask('0', 'tenant-b'),
            $this->createTypedReadyWorkflowTask('0', 'tenant-a', [
                'queue' => 'another-queue',
            ]),
            $this->createTypedReadyWorkflowTask('0', 'tenant-a', [
                'connection' => 'another-connection',
            ]),
            $this->createTypedReadyWorkflowTask('0', 'tenant-a', [
                'compatibility' => 'build-b',
            ]),
            $this->createTypedReadyWorkflowTask('0', 'tenant-a', [
                'available_at' => now()
                    ->addMinutes(5),
            ]),
            $this->createTypedReadyWorkflowTask('0', 'tenant-a', [
                'status' => TaskStatus::Leased->value,
            ]),
            $this->createTypedReadyWorkflowTask('0', 'tenant-a', [
                'task_type' => TaskType::Activity->value,
            ]),
        ];
        $before = array_map(static fn (WorkflowTask $task): array => $task->getAttributes(), $neighbors);

        $results = $this->bridge->poll('redis', 'typed-work', 10, 'build-a', 'tenant-a', ['0']);

        $this->assertSame([$matchingTask->id], array_column($results, 'task_id'));
        $this->assertSame(['0'], array_column($results, 'workflow_type'));
        $this->assertSame($matchingTask->getAttributes(), $matchingTask->fresh()->getAttributes());

        foreach ($neighbors as $index => $task) {
            $this->assertSame($before[$index], $task->fresh()->getAttributes());
        }

        $this->assertSame(0, WorkflowHistoryEvent::query()->count());
    }

    public function testPollFiltersByWorkflowTypeBeforeApplyingLimit(): void
    {
        $firstRun = $this->createWaitingRun();
        $firstRun->forceFill([
            'workflow_type' => 'other-workflow-one',
        ])->save();

        WorkflowTask::query()->create([
            'workflow_run_id' => $firstRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subMinutes(3),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $secondRun = $this->createWaitingRun();
        $secondRun->forceFill([
            'workflow_type' => 'other-workflow-two',
        ])->save();

        WorkflowTask::query()->create([
            'workflow_run_id' => $secondRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subMinutes(2),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $matchingRun = $this->createWaitingRun();

        WorkflowTask::query()->create([
            'workflow_run_id' => $matchingRun->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $results = $this->bridge->poll(null, null, 2, null, null, ['test-greeting-workflow']);

        $this->assertCount(1, $results);
        $this->assertSame($matchingRun->id, $results[0]['workflow_run_id']);
        $this->assertSame('test-greeting-workflow', $results[0]['workflow_type']);
    }

    public function testPollByWorkflowTypeDeliversTaskForUnconfiguredPolyglotTypeOnSharedQueue(): void
    {
        // Polyglot routing contract: a worker filters its workflow-task
        // poll by an exact-string workflow_type, and the bridge must
        // return matching ready tasks regardless of whether the type-key
        // resolves to a loadable workflow class. The smoke that exposed
        // this on a real MySQL backend was a PHP-authored workflow whose
        // type-key is dotted and language-neutral. The cross-language
        // smoke runs against MySQL while this test runs against the
        // backends in CI; both must surface the matching task with the
        // same query so a regression here is caught at the package level
        // before the server image is published.
        $instance = WorkflowInstance::query()->create([
            // workflow_class is an unloadable string on purpose — mirrors
            // the polyglot smoke shape where the workflow class lives on
            // the PHP worker, not the server.
            'workflow_class' => 'polyglot.contract.PhpToPythonWorkflow',
            'workflow_type' => 'polyglot.contract.PhpToPythonWorkflow',
            'namespace' => 'default',
            'run_count' => 1,
            'reserved_at' => now()
                ->subMinute(),
            'started_at' => now()
                ->subMinute(),
        ]);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->create([
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => 'polyglot.contract.PhpToPythonWorkflow',
            'workflow_type' => 'polyglot.contract.PhpToPythonWorkflow',
            'namespace' => 'default',
            'status' => RunStatus::Pending->value,
            'arguments' => Serializer::serialize(['polyglot']),
            'connection' => 'redis',
            'queue' => 'polyglot-contract-shared',
            'compatibility' => null,
            'started_at' => now()
                ->subMinute(),
            'last_progress_at' => now()
                ->subSeconds(30),
            'last_history_sequence' => 0,
        ]);

        WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => 'default',
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'polyglot-contract-shared',
            'compatibility' => null,
        ]);

        $results = $this->bridge->poll(
            null,
            'polyglot-contract-shared',
            10,
            null,
            'default',
            ['polyglot.contract.PhpToPythonWorkflow'],
        );

        $this->assertCount(1, $results);
        $this->assertSame($run->id, $results[0]['workflow_run_id']);
        $this->assertSame('polyglot.contract.PhpToPythonWorkflow', $results[0]['workflow_type']);
        $this->assertSame('polyglot-contract-shared', $results[0]['queue']);
    }

    // --- complete() ---

    public function testCompleteWithWorkflowCompletionClosesRun(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'external-worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('Hello, Taylor'),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame('completed', $result['run_status']);
        $this->assertNull($result['reason']);

        $run->refresh();
        $this->assertSame(RunStatus::Completed, $run->status);
        $this->assertSame('completed', $run->closed_reason);
        $this->assertNotNull($run->closed_at);

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNull($task->lease_expires_at);

        $completionEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)
            ->first();

        $this->assertNotNull($completionEvent);
    }

    public function testLateExternalWorkflowCompletionClosesRunWithTypedRunTimeout(): void
    {
        $run = $this->createWaitingRun();
        $run->instance->forceFill([
            'execution_timeout_seconds' => 30,
        ])->save();
        $run->forceFill([
            'execution_deadline_at' => now()
                ->addSeconds(28),
            'run_timeout_seconds' => 1,
            'run_deadline_at' => now()
                ->subSecond(),
        ])->save();

        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('too late'),
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame('failed', $result['run_status']);
        $this->assertSame('run_timed_out', $result['reason']);

        $run->refresh();
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('timed_out', $run->closed_reason);

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNull($task->lease_expires_at);

        $failure = WorkflowFailure::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();
        $this->assertSame('timeout', $failure->failure_category->value);
        $this->assertSame('timeout', $failure->propagation_kind);

        $timedOutEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowTimedOut->value)
            ->firstOrFail();
        $this->assertSame('run_timeout', $timedOutEvent->payload['timeout_kind']);
        $this->assertSame('timeout', $timedOutEvent->payload['failure_category']);

        $snapshots = FailureSnapshots::forRun($run->fresh(['historyEvents', 'failures']));
        $this->assertSame('run_timeout', $snapshots[0]['reason']);
        $this->assertSame('timeout', $snapshots[0]['failure_category']);

        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => HistoryEventType::WorkflowCompleted->value,
        ]);
    }

    public function testInlineWorkflowAndChildCompletionPreserveCommandResultCodecAcrossSurfaces(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentRun->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $parentTask */
        $parentTask = $this->createLeasedTask($parentRun);
        $started = $this->bridge->complete($parentTask->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serializeWithCodec('avro', ['child-arg']),
                'payload_codec' => 'avro',
            ],
        ]);

        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();
        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        $this->assertSame('avro', $childRun->payload_codec);

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $childRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();
        $this->bridge->claimStatus($childTask->id, 'external-child-worker');

        $codec = 'avro';
        $expected = [
            'child_result' => 'inline',
        ];
        $payload = Serializer::serializeWithCodec($codec, $expected);
        $completed = $this->bridge->complete($childTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => $payload,
                'payload_codec' => $codec,
            ],
        ]);

        $this->assertTrue($completed['completed']);

        $childRun->refresh();
        $this->assertSame('avro', $childRun->payload_codec);
        $this->assertSame($codec, $childRun->output_payload_codec);
        $storedOutput = $childRun->output;
        $this->assertIsString($storedOutput);
        $this->assertSame($payload, $storedOutput);
        $this->assertFalse(ExternalPayloads::isStoredReference($storedOutput));
        $this->assertSame([
            'codec' => $codec,
            'blob' => $payload,
        ], $childRun->outputEnvelope());
        $this->assertSame($expected, $childRun->workflowOutput());

        $detail = RunDetailView::forRun($childRun->fresh());
        $this->assertSame($codec, $detail['output_payload_codec']);
        $this->assertSame($expected, $detail['output']);

        /** @var WorkflowHistoryEvent $childCompleted */
        $childCompleted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->firstOrFail();
        $this->assertSame($codec, $childCompleted->payload['payload_codec'] ?? null);
        $this->assertSame($payload, $childCompleted->payload['output'] ?? null);
        $this->assertSame($payload, $childCompleted->payload['result'] ?? null);
        $this->assertSame($expected, ChildRunHistory::outputForResolution($childCompleted, $childRun));

        $childExport = HistoryExport::forRun($childRun->fresh());
        $this->assertSame('avro', $childExport['payloads']['codec']);
        $this->assertSame($codec, $childExport['payloads']['output']['codec']);
        $this->assertSame(
            $codec,
            collect($childExport['payload_manifest']['entries'])
                ->firstWhere('path', 'payloads.output.data')['codec'] ?? null,
        );
        $workflowCompletedIndex = collect($childExport['history_events'])
            ->search(
                static fn (array $event): bool => ($event['type'] ?? null)
                    === HistoryEventType::WorkflowCompleted->value
            );
        $this->assertIsInt($workflowCompletedIndex);
        $this->assertSame(
            $codec,
            collect($childExport['payload_manifest']['entries'])
                ->firstWhere('path', "history_events.{$workflowCompletedIndex}.payload.output")['codec'] ?? null,
        );

        $replayedChild = (new WorkflowReplayer())->runFromHistoryExport($childExport);
        $this->assertSame($codec, $replayedChild->output_payload_codec);
        $this->assertSame($codec, $replayedChild->outputEnvelope()['codec']);
        $this->assertSame($expected, $replayedChild->workflowOutput());
        $legacyChildExport = $childExport;
        unset($legacyChildExport['payloads']['output']['codec']);
        $legacyReplayedChild = (new WorkflowReplayer())->runFromHistoryExport($legacyChildExport);
        $this->assertSame($codec, $legacyReplayedChild->output_payload_codec);
        $this->assertSame($expected, $legacyReplayedChild->workflowOutput());

        $parentExport = HistoryExport::forRun($parentRun->fresh());
        $childCompletedIndex = collect($parentExport['history_events'])
            ->search(
                static fn (array $event): bool => ($event['type'] ?? null)
                    === HistoryEventType::ChildRunCompleted->value
            );
        $this->assertIsInt($childCompletedIndex);
        foreach (['output', 'result'] as $field) {
            $entry = collect($parentExport['payload_manifest']['entries'])
                ->firstWhere('path', "history_events.{$childCompletedIndex}.payload.{$field}");
            $this->assertIsArray($entry);
            $this->assertSame($codec, $entry['codec']);
        }

        $replayedParent = (new WorkflowReplayer())->runFromHistoryExport($parentExport);
        /** @var WorkflowHistoryEvent $replayedResolution */
        $replayedResolution = $replayedParent->historyEvents
            ->firstWhere('event_type', HistoryEventType::ChildRunCompleted);
        $this->assertInstanceOf(WorkflowHistoryEvent::class, $replayedResolution);
        $this->assertSame($expected, ChildRunHistory::outputForResolution($replayedResolution));
    }

    public function testResultlessChildCompletionDoesNotRequireAnOutputCodecForLiveOrExportedReplay(): void
    {
        $parentRun = $this->createWaitingRun();
        $parentRun->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $parentTask */
        $parentTask = $this->createLeasedTask($parentRun);
        $started = $this->bridge->complete($parentTask->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serializeWithCodec('avro', ['child-arg']),
                'payload_codec' => 'avro',
            ],
        ]);

        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();
        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $childRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();
        $this->bridge->claimStatus($childTask->id, 'external-child-worker');

        $completed = $this->bridge->complete($childTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => null,
            ],
        ]);

        $this->assertTrue($completed['completed']);

        /** @var WorkflowHistoryEvent $workflowCompleted */
        $workflowCompleted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $childRun->id)
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)
            ->firstOrFail();
        $workflowCompletedPayload = $workflowCompleted->payload;
        unset($workflowCompletedPayload['payload_codec']);
        $workflowCompleted->forceFill([
            'payload' => $workflowCompletedPayload,
        ])->save();

        $childRun->forceFill([
            'output_payload_codec' => null,
        ])->save();
        /** @var WorkflowRun $childRun */
        $childRun = $childRun->fresh(['historyEvents']);

        $this->assertNull($childRun->output);
        $this->assertNull($childRun->output_payload_codec);

        /** @var WorkflowHistoryEvent $resolution */
        $resolution = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->firstOrFail();
        $this->assertArrayNotHasKey('output', $resolution->payload);
        $this->assertArrayNotHasKey('result', $resolution->payload);
        $this->assertArrayNotHasKey('payload_codec', $resolution->payload);
        $this->assertNull(ChildRunHistory::outputForResolution($resolution, $childRun));
        $this->assertNull(ChildRunHistory::outputForChildRun($childRun));

        $parentExport = HistoryExport::forRun($parentRun->fresh());
        $childExport = HistoryExport::forRun($childRun);
        $this->assertFalse($childExport['payloads']['output']['available']);
        $this->assertNull($childExport['payloads']['output']['codec']);

        $replayedParent = (new WorkflowReplayer())->runFromHistoryExport($parentExport);
        $replayedChild = (new WorkflowReplayer())->runFromHistoryExport($childExport);
        /** @var WorkflowHistoryEvent $replayedResolution */
        $replayedResolution = $replayedParent->historyEvents
            ->firstWhere('event_type', HistoryEventType::ChildRunCompleted);
        $this->assertInstanceOf(WorkflowHistoryEvent::class, $replayedResolution);
        $this->assertNull(ChildRunHistory::outputForResolution($replayedResolution, $replayedChild));
        $this->assertNull(ChildRunHistory::outputForChildRun($replayedChild));
    }

    public function testLegacyInlineWorkflowOutputWithoutProjectedCodecFailsExplicitly(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $payload = Serializer::serializeWithCodec('avro', [
            'legacy' => true,
        ]);

        $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => $payload,
                'payload_codec' => 'avro',
            ],
        ]);

        /** @var WorkflowHistoryEvent $completion */
        $completion = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)
            ->firstOrFail();
        $legacyPayload = $completion->payload;
        unset($legacyPayload['payload_codec']);
        $completion->forceFill([
            'payload' => $legacyPayload,
        ])->save();

        $run->refresh();
        $run->forceFill([
            'output_payload_codec' => null,
        ])->save();
        $run->refresh();

        foreach ([
            static fn (): string => $run->outputPayloadCodec(),
            static fn (): ?array => $run->outputEnvelope(),
            static fn (): mixed => $run->workflowOutput(),
        ] as $read) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $error = null;

            try {
                $read();
            } catch (WorkflowOutputCodecUnavailableException $exception) {
                $error = $exception;
            } finally {
                $queries = DB::getQueryLog();
                DB::disableQueryLog();
            }

            $this->assertInstanceOf(WorkflowOutputCodecUnavailableException::class, $error);
            $this->assertStringContainsString($run->id, $error->getMessage());
            $this->assertSame([], $queries, 'Terminal output reads must not query completion history.');
        }

        $this->expectException(WorkflowOutputCodecUnavailableException::class);

        RunDetailView::forRun($run);
    }

    public function testCompleteWithWorkflowCompletionPreservesExternalResultPayloadCodec(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->app->instance(
            ExternalPayloadStoragePolicy::class,
            new NamespacedExternalPayloadStoragePolicy($driver, 'default'),
        );

        $run = $this->createWaitingRun('default');
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $codec = 'avro';
        $expected = [
            'message' => str_repeat('Y', 64),
        ];
        $payload = Serializer::serializeWithCodec($codec, $expected);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => $payload,
                'payload_codec' => $codec,
            ],
        ]);

        $this->assertTrue($result['completed']);

        $run->refresh();
        $this->assertIsString($run->output);
        $this->assertStringStartsWith(ExternalPayloads::STORED_REFERENCE_PREFIX, $run->output);
        $this->assertSame($codec, $run->output_payload_codec);
        $this->assertSame($codec, $run->outputEnvelope()['codec']);
        $this->assertSame($expected, $run->workflowOutput());

        $completionEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)
            ->firstOrFail();

        $this->assertSame($codec, $completionEvent->payload['payload_codec'] ?? null);
        $this->assertSame($codec, $completionEvent->payload['output']['codec'] ?? null);
        $this->assertSame($codec, $completionEvent->payload['output']['external_storage']['codec'] ?? null);
    }

    public function testCompleteWithWorkflowCompletionPreservesResultEnvelopeCodec(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->app->instance(
            ExternalPayloadStoragePolicy::class,
            new NamespacedExternalPayloadStoragePolicy($driver, 'default'),
        );

        $run = $this->createWaitingRun('default');
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $codec = 'avro';
        $expected = [
            'message' => str_repeat('Y', 64),
        ];
        $payload = Serializer::serializeWithCodec($codec, $expected);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => [
                    'codec' => $codec,
                    'blob' => $payload,
                ],
            ],
        ]);

        $this->assertTrue($result['completed']);

        $run->refresh();
        $this->assertSame($expected, $run->workflowOutput());

        $completionEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)
            ->firstOrFail();

        $this->assertSame($codec, $completionEvent->payload['payload_codec'] ?? null);
        $this->assertSame($codec, $completionEvent->payload['output']['codec'] ?? null);
        $this->assertSame($codec, $completionEvent->payload['output']['external_storage']['codec'] ?? null);
    }

    public function testCompleteWithWorkflowFailureFailsRun(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'external-worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'compensation failed for unknown: activity failed',
                'exception_class' => RuntimeException::class,
                'exception_type' => RuntimeException::class,
                'exception' => [
                    'class' => RuntimeException::class,
                    'type' => 'TypedCancelFlightError',
                    'message' => 'cancel_flight typed compensation failure',
                ],
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('failed', $result['run_status']);

        $run->refresh();
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('failed', $run->closed_reason);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);

        $failureEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowFailed->value)
            ->first();

        $this->assertNotNull($failureEvent);
        $this->assertSame('compensation failed for unknown: activity failed', $failureEvent->payload['message']);
        $this->assertSame('TypedCancelFlightError', $failureEvent->payload['exception_type']);
        $this->assertSame(
            'cancel_flight typed compensation failure',
            $failureEvent->payload['exception']['message'] ?? null
        );

        $failure = WorkflowFailure::query()
            ->where('workflow_run_id', $run->id)
            ->first();

        $this->assertNotNull($failure);
        $this->assertSame('compensation failed for unknown: activity failed', $failure->message);
        $this->assertSame(RuntimeException::class, $failure->exception_class);

        $snapshots = FailureSnapshots::forRun($run->fresh(['historyEvents', 'failures']));
        $this->assertSame('TypedCancelFlightError', $snapshots[0]['exception_type'] ?? null);
        $this->assertSame('cancel_flight typed compensation failure', $snapshots[0]['message'] ?? null);
    }

    public function testWorkflowFailureRecordsOnlyVerifiedActivityBoundary(): void
    {
        foreach (['matching', 'wrong_execution', 'stale_event'] as $case) {
            $run = $this->createWaitingRun();
            $activityId = (string) Str::ulid();
            WorkflowHistoryEvent::record($run, HistoryEventType::ActivityFailed, [
                'activity_execution_id' => $activityId,
                'activity_type' => 'test-greeting-activity',
                'sequence' => 1,
                'message' => 'Activity failed.',
            ]);

            if ($case === 'stale_event') {
                WorkflowHistoryEvent::record($run, HistoryEventType::ActivityCompleted, [
                    'activity_execution_id' => (string) Str::ulid(),
                    'activity_type' => 'another-activity',
                    'sequence' => 2,
                ]);
            }

            $task = $this->createLeasedTask($run);
            $result = $this->bridge->complete($task->id, [[
                'type' => 'fail_workflow',
                'message' => 'Activity failed.',
                'failed_step_sequence' => 1,
                'failed_activity_execution_id' => $case === 'wrong_execution' ? (string) Str::ulid() : $activityId,
            ]]);

            $this->assertTrue($result['completed']);
            $failureEvent = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::WorkflowFailed)
                ->sole();

            if ($case === 'matching') {
                $this->assertSame(1, $failureEvent->payload['failed_step_sequence']);
                $this->assertSame('activity', $failureEvent->payload['failed_step_kind']);
            } else {
                $this->assertArrayNotHasKey('failed_step_sequence', $failureEvent->payload);
                $this->assertArrayNotHasKey('failed_step_kind', $failureEvent->payload);
            }
        }
    }

    /**
     * External workers meet the embedded executor's pending-count limits
     * (#933): a command past the limit refuses the whole completion, and
     * nothing of it is written.
     */
    #[DataProvider('pendingCountCommands')]
    public function testCompleteRefusesAPendingCountPastItsLimitWithoutWriting(string $limit, array $command): void
    {
        config([
            "workflows.v2.structural_limits.{$limit}" => 1,
        ]);
        $run = $this->createWaitingRun();
        $first = $this->createLeasedTask($run);
        $this->assertTrue($this->bridge->complete($first->id, [$command])['completed']);

        $task = $this->createLeasedTask($run->fresh());
        $leasedTask = $task->fresh()
            ->getRawOriginal();
        $before = self::pendingCountDurableState($run);

        try {
            $this->bridge->complete($task->id, [$command]);
            $this->fail("A second pending {$command['type']} passed a limit of one.");
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame($limit, $exception->limitKind->value);
            $this->assertSame(1, $exception->currentValue);
            $this->assertSame(1, $exception->configuredLimit);
        }

        $this->assertSame($before, self::pendingCountDurableState($run));
        $this->assertSame($leasedTask, $task->fresh()->getRawOriginal());
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);

        // At a limit of two, the same command is admitted.
        config([
            "workflows.v2.structural_limits.{$limit}" => 2,
        ]);
        $this->assertTrue($this->bridge->complete($task->id, [$command])['completed']);
    }

    /**
     * A limit refusal on the second command rolls back the first command too,
     * including every child row created before its sibling reaches the guard.
     */
    #[DataProvider('pendingCountCommands')]
    public function testCompleteRollsBackTheWholeBatchPastAPendingCountLimit(string $limit, array $command): void
    {
        config([
            "workflows.v2.structural_limits.{$limit}" => 1,
        ]);
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $leasedTask = $task->fresh()
            ->getRawOriginal();
        $before = self::pendingCountDurableState($run);

        try {
            $this->bridge->complete($task->id, [$command, $command]);
            $this->fail("Two pending {$command['type']} commands passed a limit of one.");
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame($limit, $exception->limitKind->value);
            $this->assertSame(1, $exception->currentValue);
            $this->assertSame(1, $exception->configuredLimit);
        }

        $this->assertSame($before, self::pendingCountDurableState($run));
        $this->assertSame($leasedTask, $task->fresh()->getRawOriginal());
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
    }

    /**
     * External workers get the same payload size limit as embedded code
     * (#865): an oversized activity, child or continue-as-new argument, or
     * workflow result, refuses the whole completion with no durable effect.
     */
    #[DataProvider('payloadCommands')]
    public function testCompleteRefusesAnOversizedPayloadBeforeAnyWrite(string $field, array $command): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $payload = Serializer::serializeWithCodec('avro', [str_repeat('x', 2048)]);
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => strlen($payload) - 1,
        ]);
        $command[$field] = $payload;
        $command['payload_codec'] = 'avro';
        $leasedTask = $task->fresh()
            ->getRawOriginal();
        $before = self::pendingCountDurableState($run);

        try {
            $outcome = $this->bridge->complete($task->id, [$command]);
            $this->fail("An oversized {$command['type']} payload was accepted: " . json_encode($outcome));
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame('payload_size', $exception->limitKind->value);
            $this->assertSame(strlen($payload), $exception->currentValue);
        }

        $this->assertSame($before, self::pendingCountDurableState($run));
        $this->assertSame($leasedTask, $task->fresh()->getRawOriginal());

        // A payload at the limit is admitted.
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => strlen($payload),
        ]);
        $this->assertTrue($this->bridge->complete($task->id, [$command])['completed']);
    }

    public function testUpsertSearchAttributesRefusesOversizedMergedAttributesBeforeAnyWrite(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $command = [
            'type' => 'upsert_search_attributes',
            'attributes' => [
                'note' => str_repeat('x', 200),
            ],
            'attribute_types' => [
                'note' => WorkflowSearchAttribute::TYPE_STRING,
            ],
        ];
        $merged = json_encode([
            'note' => str_repeat('x', 200),
        ], JSON_THROW_ON_ERROR);
        config([
            'workflows.v2.structural_limits.search_attribute_size_bytes' => strlen($merged) - 1,
        ]);
        $before = self::pendingCountDurableState($run);

        try {
            $this->bridge->complete($task->id, [$command]);
            $this->fail('Oversized search attributes were accepted.');
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame('search_attribute_size', $exception->limitKind->value);
        }
        $this->assertSame($before, self::pendingCountDurableState($run));
        $this->assertSame([], $run->fresh()->typedSearchAttributes());

        config([
            'workflows.v2.structural_limits.search_attribute_size_bytes' => strlen($merged),
        ]);
        $this->assertTrue($this->bridge->complete($task->id, [$command])['completed']);
    }

    public function testUpsertMemoRefusesAnOversizedValueBeforeAnyWrite(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $before = self::pendingCountDurableState($run);

        try {
            $this->bridge->complete($task->id, [[
                'type' => 'upsert_memo',
                'entries' => MemoPayload::envelope([
                    'big' => str_repeat('a', 20000),
                ]),
            ]]);
            $this->fail('A memo value over the fixed cap was accepted.');
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame('memo_size', $exception->limitKind->value);
            $this->assertSame('memo_value_bytes', $exception->limitName);
        }

        $this->assertSame($before, self::pendingCountDurableState($run));
        $this->assertSame(0, WorkflowMemo::query()->where('workflow_run_id', $run->id)->count());
    }

    public static function payloadCommands(): iterable
    {
        yield 'activity arguments' => ['arguments', [
            'type' => 'schedule_activity',
            'activity_type' => 'bridge-activity',
        ]];
        yield 'child arguments' => ['arguments', [
            'type' => 'start_child_workflow',
            'workflow_type' => 'bridge-child',
        ]];
        yield 'continue-as-new arguments' => ['arguments', [
            'type' => 'continue_as_new',
        ]];
        yield 'workflow result' => ['result', [
            'type' => 'complete_workflow',
        ]];
        yield 'side effect result' => ['result', [
            'type' => 'record_side_effect',
        ]];
        yield 'local activity arguments' => ['arguments', [
            'type' => 'record_local_activity',
            'activity_type' => 'bridge-local-activity',
            'result' => Serializer::serializeWithCodec('avro', 'ok'),
            'outcome' => 'completed',
            'attempts' => [[
                'attempt_number' => 1,
                'outcome' => 'completed',
            ]],
            'retry_policy' => [
                'max_attempts' => 1,
                'backoff_seconds' => [],
            ],
            'start_to_close_timeout' => 10,
        ]];
        yield 'local activity result' => ['result', [
            'type' => 'record_local_activity',
            'activity_type' => 'bridge-local-activity',
            'outcome' => 'completed',
            'attempts' => [[
                'attempt_number' => 1,
                'outcome' => 'completed',
            ]],
            'retry_policy' => [
                'max_attempts' => 1,
                'backoff_seconds' => [],
            ],
            'start_to_close_timeout' => 10,
        ]];
    }

    public function testCompleteUpdateRefusesAnOversizedResultBeforeAnyWrite(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $workflowCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);
        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $workflowCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', []),
            'payload_codec' => 'avro',
            'command_sequence' => $workflowCommand->command_sequence,
            'accepted_at' => now(),
        ]);
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forUpdate($update),
        ])->save();
        $payload = Serializer::serializeWithCodec('avro', [str_repeat('x', 2048)]);
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => strlen($payload) - 1,
        ]);
        $command = [
            'type' => 'complete_update',
            'update_id' => $update->id,
            'result' => $payload,
            'payload_codec' => 'avro',
        ];

        try {
            $this->bridge->complete($task->id, [$command]);
            $this->fail('An oversized update result was accepted.');
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame('payload_size', $exception->limitKind->value);
        }
        $this->assertSame('accepted', $update->fresh()->status->value);

        config([
            'workflows.v2.structural_limits.payload_size_bytes' => strlen($payload),
        ]);
        $this->assertTrue($this->bridge->complete($task->id, [$command])['completed']);
        $this->assertSame('completed', $update->fresh()->status->value);
    }

    public static function pendingCountCommands(): iterable
    {
        yield 'activity' => [
            'pending_activity_count', [
                'type' => 'schedule_activity',
                'activity_type' => 'bridge-activity',
            ]];
        yield 'timer' => [
            'pending_timer_count', [
                'type' => 'start_timer',
                'delay_seconds' => 60,
            ]];
        yield 'child workflow' => [
            'pending_child_count', [
                'type' => 'start_child_workflow',
                'workflow_type' => 'bridge-child',
            ]];
    }

    public function testCompleteRejectsNonLeasedTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('task_not_leased', $result['reason']);
    }

    public function testCompleteRejectsEmptyCommands(): void
    {
        $result = $this->bridge->complete('any-task', []);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
    }

    public function testCompleteRejectsMalformedMemoEnvelopeBeforeTaskLookup(): void
    {
        $result = $this->bridge->complete('any-task', [[
            'type' => 'upsert_memo',
            'entries' => [
                'codec' => 'avro',
                'blob' => base64_encode('not-an-avro-single-object'),
            ],
        ]]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
    }

    public function testCompleteRejectsInvalidOpenWaitTimeoutsBeforeTaskLookup(): void
    {
        $cases = [
            'condition negative timeout' => [
                'type' => 'open_condition_wait',
                'timeout_seconds' => -1,
            ],
            'condition string timeout' => [
                'type' => 'open_condition_wait',
                'timeout_seconds' => '30',
            ],
            'signal negative timeout' => [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
                'timeout_seconds' => -1,
            ],
            'signal string timeout' => [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
                'timeout_seconds' => '30',
            ],
        ];

        foreach ($cases as $label => $command) {
            $result = $this->bridge->complete('missing-task-' . $label, [$command]);

            $this->assertFalse($result['completed'], $label);
            $this->assertSame('invalid_commands', $result['reason'], $label);
        }
    }

    public function testCompleteRejectsMultipleTerminalCommands(): void
    {
        $result = $this->bridge->complete('any-task', [
            [
                'type' => 'complete_workflow',
            ],
            [
                'type' => 'fail_workflow',
                'message' => 'oops',
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
    }

    public function testCompleteRejectsTerminalRun(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'status' => RunStatus::Completed->value,
        ])->save();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => '"done"',
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('run_already_closed', $result['reason']);
    }

    public function testCompleteRejectsNonExistentTask(): void
    {
        $result = $this->bridge->complete('nonexistent', [
            [
                'type' => 'complete_workflow',
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('task_not_found', $result['reason']);
    }

    // --- complete() with non-terminal commands ---

    public function testCompleteRecordsSideEffectHistory(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $serialized = Serializer::serialize([
            'seed' => 123,
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'record_side_effect',
                'result' => $serialized,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame([], $result['created_task_ids']);

        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SideEffectRecorded->value)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(1, $event->payload['sequence']);
        $this->assertSame($serialized, $event->payload['result']);
    }

    public function testCompleteExternalizesLargeSideEffectResultPayload(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->bindExternalPayloadPolicy($driver);
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $serialized = Serializer::serializeWithCodec('avro', [
            'seed' => str_repeat('x', 256),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'record_side_effect',
                'result' => $serialized,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowHistoryEvent $event */
        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SideEffectRecorded->value)
            ->firstOrFail();

        $this->assertSame(1, $event->payload['sequence']);
        $this->assertIsArray($event->payload['result']);
        $this->assertSame('avro', $event->payload['result']['codec']);
        $this->assertArrayHasKey('external_storage', $event->payload['result']);
        $this->assertArrayNotHasKey('blob', $event->payload['result']);
        $this->assertSame(
            ExternalPayloadReference::SCHEMA,
            $event->payload['result']['external_storage']['schema'],
        );
        $this->assertSame($serialized, ExternalPayloads::payloadBlob($event->payload['result'], 'avro', null));
    }

    public function testCompleteExternalizesSideEffectResultWithCommandPayloadCodec(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->bindExternalPayloadPolicy($driver);
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $codec = 'avro';
        $serialized = Serializer::serializeWithCodec($codec, [
            'seed' => str_repeat('x', 256),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'record_side_effect',
                'result' => $serialized,
                'payload_codec' => $codec,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowHistoryEvent $event */
        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SideEffectRecorded->value)
            ->firstOrFail();

        $this->assertIsArray($event->payload['result']);
        $this->assertSame($codec, $event->payload['result']['codec']);
        $this->assertArrayHasKey('external_storage', $event->payload['result']);
        $this->assertSame($serialized, ExternalPayloads::payloadBlob($event->payload['result'], $codec, null));
    }

    public function testCompleteRecordsVersionMarkerBeforeWorkflowCompletion(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'record_version_marker',
                'change_id' => 'external-step',
                'version' => 2,
                'min_supported' => 1,
                'max_supported' => 2,
            ],
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('done'),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('completed', $result['run_status']);

        $events = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $events);
        $this->assertSame(HistoryEventType::VersionMarkerRecorded, $events[0]->event_type);
        $this->assertSame('external-step', $events[0]->payload['change_id']);
        $this->assertSame(2, $events[0]->payload['version']);
        $this->assertSame(HistoryEventType::WorkflowCompleted, $events[1]->event_type);
    }

    public function testCompleteUpsertsSearchAttributesAndProjectsSummary(): void
    {
        $run = $this->createWaitingRun();
        $this->createSearchAttribute($run, 'remove_me', 'legacy');
        $this->createSearchAttribute($run, 'tenant', 'acme');

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'upsert_search_attributes',
                'attributes' => [
                    'env' => 'staging',
                    'remove_me' => null,
                ],
                'attribute_types' => [
                    'env' => WorkflowSearchAttribute::TYPE_STRING,
                ],
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);

        $run->refresh();
        $runAttrs = $run->typedSearchAttributes();
        $this->assertSame([
            'env' => 'staging',
            'tenant' => 'acme',
        ], $runAttrs);

        $summary = WorkflowRunSummary::query()
            ->whereKey($run->id)
            ->first();

        $this->assertNotNull($summary);
        $this->assertSame($runAttrs, $summary->getTypedSearchAttributes());

        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SearchAttributesUpserted->value)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(1, $event->payload['sequence']);
        $this->assertSame([
            'env' => 'staging',
            'remove_me' => null,
        ], $event->payload['attributes']);
        $this->assertSame([
            'env' => WorkflowSearchAttribute::TYPE_STRING,
        ], $event->payload['attribute_types']);
        $this->assertSame($runAttrs, $event->payload['merged']);
        $this->assertSame(
            WorkflowSearchAttribute::TYPE_STRING,
            WorkflowSearchAttribute::query()
                ->where('workflow_run_id', $run->id)
                ->where('key', 'env')
                ->value('type'),
        );
    }

    public function testTypedSearchAttributeJsonCommandPersistsAvroHistoryAcrossRestartAndPagination(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => CodecRegistry::defaultCodec(),
        ])->save();
        $task = $this->createLeasedTask($run);
        $commands = json_decode(
            json_encode([[
                'type' => 'upsert_search_attributes',
                'attributes' => [
                    'customer_tier' => 'gold',
                ],
                'attribute_types' => [
                    'customer_tier' => WorkflowSearchAttribute::TYPE_KEYWORD,
                ],
            ]], JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $result = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed']);
        $this->assertSame(CodecRegistry::defaultCodec(), $run->fresh()->payload_codec);
        DB::purge();
        DB::reconnect();

        $full = $this->bridge->historyPayload($task->id);
        $page = $this->bridge->historyPayloadPaginated($task->id, pageSize: 1);
        $this->assertIsArray($full);
        $this->assertIsArray($page);

        $expectedTypes = [
            'customer_tier' => WorkflowSearchAttribute::TYPE_KEYWORD,
        ];
        $this->assertSame($expectedTypes, $full['history_events'][0]['payload']['attribute_types']);
        $this->assertSame($expectedTypes, $page['history_events'][0]['payload']['attribute_types']);
    }

    public function testCompleteUpsertsMemoOnceAndRecordsTheMergedReplayIdentity(): void
    {
        $run = $this->createWaitingRun();
        foreach ([
            'remove_me' => 'legacy',
            'tenant' => 'acme',
        ] as $key => $value) {
            $memo = new WorkflowMemo([
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'key' => $key,
                'upserted_at_sequence' => 0,
                'inherited_from_parent' => false,
            ]);
            $memo->setValue($value);
            $memo->save();
        }

        $task = $this->createLeasedTask($run);
        $entries = [
            'remove_me' => null,
            'stage' => 'waiting',
        ];
        $commands = [[
            'type' => 'upsert_memo',
            'entries' => MemoPayload::envelope($entries),
        ]];

        $result = $this->bridge->complete($task->id, $commands);
        $duplicate = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertFalse($duplicate['completed']);
        $this->assertSame('task_not_leased', $duplicate['reason']);

        $run->refresh();
        $this->assertSame([
            'stage' => 'waiting',
            'tenant' => 'acme',
        ], $run->typedMemos());

        $events = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->get();

        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]->payload['sequence']);
        $this->assertSame($entries, MemoPayload::decodeEntries($events[0]->payload['entries']));
        $this->assertSame($run->typedMemos(), MemoPayload::decodeEntries($events[0]->payload['merged']));
    }

    public function testCompleteRejectsNumericLookingTopLevelMemoKeyAtWireBoundary(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $wireCommands = json_decode(json_encode([[
            'type' => 'upsert_memo',
            'entries' => MemoPayload::envelope(AvroMapValue::fromPairs([['0', 'not-portable']])),
        ]], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $result = $this->bridge->complete($task->id, $wireCommands);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
        $this->assertSame([], $run->fresh()->typedMemos());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->count());
    }

    public function testCompleteReplacesAnAtLimitMemoWithOneLargerPatch(): void
    {
        $run = $this->createWaitingRun();
        $entries = [];

        for ($index = 0; $index < WorkflowMemo::MAX_MEMOS_PER_RUN; $index++) {
            $key = sprintf('existing_%03d', $index);
            $memo = new WorkflowMemo([
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'key' => $key,
                'upserted_at_sequence' => 0,
                'inherited_from_parent' => false,
            ]);
            $memo->setValue('stale');
            $memo->save();
            $entries[$key] = null;
        }
        $entries['replacement'] = 'current';

        $task = $this->createLeasedTask($run);
        $result = $this->bridge->complete($task->id, [[
            'type' => 'upsert_memo',
            'entries' => MemoPayload::envelope($entries),
        ]]);

        $this->assertTrue($result['completed']);
        $run->refresh();
        $this->assertSame([
            'replacement' => 'current',
        ], $run->typedMemos());

        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->sole();

        $this->assertCount(
            WorkflowMemo::MAX_MEMOS_PER_RUN + 1,
            MemoPayload::decodeEntries($event->payload['entries']),
        );
        $this->assertSame([
            'replacement' => 'current',
        ], MemoPayload::decodeEntries($event->payload['merged']));
    }

    public function testCompleteDeletingTheLastMemoPersistsAnEmptyMapProjection(): void
    {
        $run = $this->createWaitingRun();
        $memo = new WorkflowMemo([
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'key' => 'only',
            'upserted_at_sequence' => 0,
            'inherited_from_parent' => false,
        ]);
        $memo->setValue('stale');
        $memo->save();

        $task = $this->createLeasedTask($run);
        $result = $this->bridge->complete($task->id, [[
            'type' => 'upsert_memo',
            'entries' => MemoPayload::mapEnvelope([
                'only' => null,
            ]),
        ]]);

        $this->assertTrue($result['completed']);
        $run->refresh();
        $this->assertSame([], $run->typedMemos());

        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->sole();

        $this->assertSame([], MemoPayload::decodeEntries($event->payload['merged']));
        $this->assertSameJsonObject(MemoPayload::mapEnvelope([]), $event->payload['merged']);
    }

    public function testEncodedMemoCommandSurvivesColdReloadExportImportAndReplay(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $wireCommands = json_decode(json_encode([[
            'type' => 'upsert_memo',
            'entries' => MemoPayload::envelope(TestPortableMemoWorkflow::entries()),
        ]], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $result = $this->bridge->complete($task->id, $wireCommands);

        $this->assertTrue($result['completed']);

        DB::purge();
        DB::reconnect();

        /** @var WorkflowRun $reloadedRun */
        $reloadedRun = WorkflowRun::query()->findOrFail($run->id);
        /** @var WorkflowHistoryEvent $reloadedEvent */
        $reloadedEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->sole();

        $this->assertSame(
            MemoPayload::envelope(TestPortableMemoWorkflow::entries(reordered: true)),
            MemoPayload::canonicalMapEnvelope($reloadedEvent->payload['entries']),
        );
        $this->assertIsString(json_encode($reloadedEvent->payload, JSON_THROW_ON_ERROR));

        $memos = $reloadedRun->typedMemos();
        $this->assertIsInt($memos['long_value']);
        $this->assertIsFloat($memos['double_value']);
        $this->assertSame(7, $memos['long_value']);
        $this->assertSame(7.0, $memos['double_value']);
        $this->assertInstanceOf(AvroBinaryValue::class, $memos['binary_value']);
        $this->assertSame("\x00\xFF", $memos['binary_value']->bytes);
        $this->assertInstanceOf(AvroBinaryValue::class, $memos['binary_text_value']);
        $this->assertSame('same-bytes', $memos['binary_text_value']->bytes);
        $this->assertSame('same-bytes', $memos['text_value']);
        $this->assertInstanceOf(AvroMapValue::class, $memos['adapter_map']);

        $detail = RunDetailView::forRun($reloadedRun->fresh());
        $export = HistoryExport::forRun($reloadedRun->fresh());
        $expectedMemoProjection = [
            'adapter_map' => [
                '$type' => 'map',
                'entries' => [
                    [
                        'key' => '0',
                        'value' => 'numeric-string-key',
                    ],
                    [
                        'key' => 'word',
                        'value' => 'ordinary-key',
                    ],
                ],
            ],
            'binary_text_value' => [
                '$type' => 'bytes',
                'base64' => 'c2FtZS1ieXRlcw==',
            ],
            'binary_value' => [
                '$type' => 'bytes',
                'base64' => 'AP8=',
            ],
            'double_value' => 7.0,
            'long_value' => 7,
            'nested' => [
                'first' => true,
                'second' => [
                    'left' => 1,
                    'right' => [
                        '$type' => 'bytes',
                        'base64' => 'bmVzdGVkLWJ5dGVz',
                    ],
                ],
            ],
            'text_value' => 'same-bytes',
        ];

        $this->assertSame($expectedMemoProjection, $detail['memo']);
        $this->assertSame($expectedMemoProjection, $export['workflow']['memo']);
        $this->assertSame(
            MemoPayload::mapEnvelope(TestPortableMemoWorkflow::entries(reordered: true)),
            MemoPayload::canonicalMapEnvelope($export['workflow']['memo_payload']),
        );
        $this->assertJson(json_encode($detail, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

        $exportDocument = json_encode($export, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $this->assertJson($exportDocument);
        $export = json_decode($exportDocument, true, flags: JSON_THROW_ON_ERROR);
        $runId = $reloadedRun->id;
        $this->clearWorkflowStateForHistoryImport();

        $import = EmbeddedV2HistoryImport::import($export, [
            'import_id' => 'portable-memo-export-import',
        ]);

        $this->assertSame('imported', $import['status']);

        DB::purge();
        DB::reconnect();

        /** @var WorkflowRun $reloadedRun */
        $reloadedRun = WorkflowRun::query()->findOrFail($runId);
        /** @var WorkflowHistoryEvent $reloadedEvent */
        $reloadedEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->sole();

        $importedMemos = $reloadedRun->typedMemos();
        $this->assertIsInt($importedMemos['long_value']);
        $this->assertIsFloat($importedMemos['double_value']);
        $this->assertSame(7, $importedMemos['long_value']);
        $this->assertSame(7.0, $importedMemos['double_value']);
        $this->assertInstanceOf(AvroBinaryValue::class, $importedMemos['binary_value']);
        $this->assertSame("\x00\xFF", $importedMemos['binary_value']->bytes);
        $this->assertInstanceOf(AvroBinaryValue::class, $importedMemos['binary_text_value']);
        $this->assertSame('same-bytes', $importedMemos['binary_text_value']->bytes);
        $this->assertSame('same-bytes', $importedMemos['text_value']);
        $this->assertInstanceOf(AvroMapValue::class, $importedMemos['adapter_map']);
        $this->assertSame([
            ['0', 'numeric-string-key'],
            ['word', 'ordinary-key'],
        ], $importedMemos['adapter_map']->pairs);

        $importedDetail = RunDetailView::forRun($reloadedRun->fresh());
        $roundTripExport = HistoryExport::forRun($reloadedRun->fresh());
        $this->assertSame($expectedMemoProjection, $importedDetail['memo']);
        $this->assertSame($expectedMemoProjection, $roundTripExport['workflow']['memo']);
        $this->assertSame(
            MemoPayload::canonicalMapEnvelope($export['workflow']['memo_payload']),
            MemoPayload::canonicalMapEnvelope($roundTripExport['workflow']['memo_payload']),
        );
        $this->assertJson(json_encode($importedDetail, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        $this->assertJson(json_encode($roundTripExport, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

        $connection = (string) config('database.default');
        $database = config("database.connections.{$connection}");
        $this->assertIsArray($database);
        $coldReplay = new Process([
            PHP_BINARY,
            __DIR__ . '/../../Fixtures/V2/portable_memo_cold_replay.php',
        ], env: [
            'MEMO_DB_DRIVER' => (string) ($database['driver'] ?? ''),
            'MEMO_DB_DATABASE' => (string) ($database['database'] ?? ''),
            'MEMO_DB_HOST' => (string) ($database['host'] ?? ''),
            'MEMO_DB_PORT' => (string) ($database['port'] ?? ''),
            'MEMO_DB_USERNAME' => (string) ($database['username'] ?? ''),
            'MEMO_DB_PASSWORD' => (string) ($database['password'] ?? ''),
            'MEMO_EVENT_ID' => $reloadedEvent->id,
            'MEMO_RUN_ID' => $reloadedRun->id,
        ]);
        $coldReplay->mustRun();
        $coldResult = json_decode($coldReplay->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'matching_replay_completed' => true,
            'memo_readback_preserved' => true,
            'rejected_drift_count' => 3,
        ], $coldResult);

        $history = [[
            'sequence' => $reloadedEvent->sequence,
            'event_type' => $reloadedEvent->event_type->value,
            'payload' => $reloadedEvent->payload,
            'recorded_at' => $reloadedEvent->recorded_at?->toJSON(),
        ]];
        $replayed = WorkflowFiberRunner::forClass(
            TestPortableMemoWorkflow::class,
            'portable-memo-workflow',
            $reloadedRun->id,
            [],
            'avro',
            $history,
        )->step();

        $this->assertTrue($replayed->completed);
        $this->assertSame('complete_workflow', $replayed->command['type']);

        $unexpectedMatches = [];
        foreach ([
            TestPortableMemoDoubleDriftWorkflow::class,
            TestPortableMemoBinaryContentDriftWorkflow::class,
            TestPortableMemoTextDriftWorkflow::class,
        ] as $workflowClass) {
            try {
                WorkflowFiberRunner::forClass(
                    $workflowClass,
                    'portable-memo-workflow',
                    $reloadedRun->id,
                    [],
                    'avro',
                    $history,
                )->step();
                $unexpectedMatches[] = $workflowClass;
            } catch (HistoryEventShapeMismatchException) {
                // Expected: the persisted union branch or binary content drifted.
            }
        }

        $this->assertSame([], $unexpectedMatches);
    }

    public function testCompleteRejectsIncompatibleDeclaredSearchAttributeType(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'upsert_search_attributes',
                'attributes' => [
                    'tags' => 'alpha',
                ],
                'attribute_types' => [
                    'tags' => WorkflowSearchAttribute::TYPE_KEYWORD_LIST,
                ],
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);

        $task->refresh();
        $this->assertSame(TaskStatus::Leased, $task->status);
        $this->assertSame(0, WorkflowSearchAttribute::query()
            ->where('workflow_run_id', $run->id)
            ->where('key', 'tags')
            ->count());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SearchAttributesUpserted->value)
            ->count());
    }

    public function testCompleteRejectsUnknownAndOrphanedDeclaredSearchAttributeTypes(): void
    {
        foreach ([
            [
                'known' => 'opaque',
            ],
            [
                'orphaned' => WorkflowSearchAttribute::TYPE_KEYWORD,
            ],
        ] as $attributeTypes) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);

            $result = $this->bridge->complete($task->id, [[
                'type' => 'upsert_search_attributes',
                'attributes' => [
                    'known' => 'value',
                ],
                'attribute_types' => $attributeTypes,
            ]]);

            $this->assertFalse($result['completed']);
            $this->assertSame('invalid_commands', $result['reason']);
            $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
            $this->assertSame(0, WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::SearchAttributesUpserted->value)
                ->count());
        }
    }

    public function testCompleteUpdateCommandClosesAcceptedUpdateLifecycle(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $workflowCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $workflowCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $workflowCommand->command_sequence,
            'accepted_at' => now(),
        ]);

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forUpdate($update),
        ])->save();

        $resultPayload = Serializer::serializeWithCodec('avro', [
            'approved' => true,
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_update',
                'update_id' => $update->id,
                'result' => $resultPayload,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame([], $result['created_task_ids']);

        $update->refresh();
        $workflowCommand->refresh();
        $task->refresh();

        $this->assertSame('completed', $update->status->value);
        $this->assertSame('update_completed', $update->outcome->value);
        $this->assertSame($resultPayload, $update->result);
        $this->assertSame(1, $update->workflow_sequence);
        $this->assertNotNull($update->applied_at);
        $this->assertNotNull($update->closed_at);
        $this->assertSame('update_completed', $workflowCommand->outcome->value);
        $this->assertNotNull($workflowCommand->applied_at);
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNull($task->lease_expires_at);

        $events = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->whereIn('event_type', [
                HistoryEventType::UpdateApplied->value,
                HistoryEventType::UpdateCompleted->value,
            ])
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $events);
        $this->assertSame(HistoryEventType::UpdateApplied, $events[0]->event_type);
        $this->assertSame($update->id, $events[0]->payload['update_id']);
        $this->assertSame(1, $events[0]->payload['sequence']);
        $this->assertSame(HistoryEventType::UpdateCompleted, $events[1]->event_type);
        $this->assertSame($resultPayload, $events[1]->payload['result']);
    }

    public function testSignalTaskDispatchesLaterAcceptedUpdateInCommandOrder(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $signalWaitId = 'signal-wait-before-update';

        $signalCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'signal',
            'target_scope' => 'run',
            'status' => 'accepted',
            'outcome' => 'signal_received',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'advance',
                'arguments' => ['Taylor'],
            ]),
            'accepted_at' => now(),
        ]);

        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()->create([
            'workflow_command_id' => $signalCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'target_scope' => 'run',
            'signal_name' => 'advance',
            'signal_wait_id' => $signalWaitId,
            'status' => 'received',
            'outcome' => 'signal_received',
            'command_sequence' => $signalCommand->command_sequence,
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', ['Taylor']),
            'received_at' => now(),
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::SignalWaitOpened, [
            'signal_name' => 'advance',
            'signal_wait_id' => $signalWaitId,
            'sequence' => 1,
            'timeout_seconds' => null,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::SignalReceived, [
            'workflow_command_id' => $signalCommand->id,
            'signal_id' => $signal->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'signal_name' => 'advance',
            'signal_wait_id' => $signalWaitId,
        ], null, $signalCommand);

        $updateCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $updateCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'target_scope' => 'run',
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $updateCommand->command_sequence,
            'accepted_at' => now(),
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateAccepted, [
            'workflow_command_id' => $updateCommand->id,
            'update_id' => $update->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'arguments' => $update->arguments,
            'ordering_state' => 'queued',
            'queued_behind_command_id' => $signalCommand->id,
            'queued_behind_command_sequence' => $signalCommand->command_sequence,
            'queued_behind_command_type' => 'signal',
        ], null, $updateCommand);

        $signalTask = $this->createLeasedTask($run);
        $signalTask->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();

        $signalCompletion = $this->bridge->complete($signalTask->id, []);

        $this->assertTrue($signalCompletion['completed']);
        $this->assertCount(1, $signalCompletion['created_task_ids']);
        $signal->refresh();
        $this->assertSame('applied', $signal->status->value);

        /** @var WorkflowTask $updateTask */
        $updateTask = WorkflowTask::query()->findOrFail($signalCompletion['created_task_ids'][0]);
        $this->assertSame(TaskStatus::Ready, $updateTask->status);
        $this->assertSame('update', $updateTask->payload['workflow_wait_kind']);
        $this->assertSame($update->id, $updateTask->payload['workflow_update_id']);

        $claim = $this->bridge->claimStatus($updateTask->id, 'ordered-update-worker');
        $this->assertTrue($claim['claimed']);

        $updateCompletion = $this->bridge->complete($updateTask->id, [[
            'type' => 'complete_update',
            'update_id' => $update->id,
            'result' => Serializer::serializeWithCodec('avro', [
                'approved' => true,
            ]),
        ]]);

        $this->assertTrue($updateCompletion['completed']);
        $this->assertSame(
            ['SignalApplied', 'UpdateApplied', 'UpdateCompleted'],
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->whereIn('event_type', ['SignalApplied', 'UpdateApplied', 'UpdateCompleted'])
                ->orderBy('sequence')
                ->pluck('event_type')
                ->map(static fn ($type) => $type->value)
                ->all(),
        );

        $replayedCompletion = $this->bridge->complete($updateTask->id, [[
            'type' => 'complete_update',
            'update_id' => $update->id,
            'result' => Serializer::serializeWithCodec('avro', [
                'approved' => true,
            ]),
        ]]);

        $this->assertFalse($replayedCompletion['completed']);
        $this->assertSame('task_not_leased', $replayedCompletion['reason']);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::UpdateCompleted->value)
            ->count());
    }

    public function testPollReturnsDeclaredExternalSignalWithoutProjectedLocalWait(): void
    {
        $run = $this->createWaitingRun();
        $this->makeDefinitionUnavailableWithDurableCommandContract($run);

        $unknown = $this->recordReceivedSignal($run, 'not-declared', 'unknown-signal-wait');
        $declared = $this->recordReceivedSignal($run, 'advance', 'declared-signal-wait');

        $task = PendingMessageTask::createForRun($run);

        $this->assertNotNull($task);
        $this->assertSame($declared->id, $task->payload['workflow_signal_id'] ?? null);
        $this->assertNotSame($unknown->id, $task->payload['workflow_signal_id'] ?? null);

        $polled = $this->bridge->poll('redis', 'default');

        $this->assertCount(1, $polled);
        $this->assertSame($task->id, $polled[0]['task_id']);
    }

    public function testPollDoesNotReturnUnprojectedSignalWithoutDurableCommandContract(): void
    {
        $run = $this->createWaitingRun();
        $instance = $this->makeDefinitionUnavailable($run);
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $run->workflow_class,
            'workflow_type' => $run->workflow_type,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
        ]);
        $signal = $this->recordReceivedSignal($run, 'advance', 'unprojected-signal-without-contract');

        $this->assertNull(PendingMessageTask::createForRun($run));
        $this->assertSame([], $this->bridge->poll('redis', 'default'));
        $this->assertSame(SignalStatus::Received, $signal->fresh()?->status);
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->count());
    }

    public function testDeclaredExternalSignalTaskCompletesBeforeQueuedUpdateTaskIsPolled(): void
    {
        $run = $this->createWaitingRun();
        $this->makeDefinitionUnavailableWithDurableCommandContract($run);
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $signal = $this->recordReceivedSignal($run, 'advance', 'external-signal-before-update');

        $updateCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $updateCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'target_scope' => 'run',
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $updateCommand->command_sequence,
            'accepted_at' => now(),
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateAccepted, [
            'workflow_command_id' => $updateCommand->id,
            'update_id' => $update->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'arguments' => $update->arguments,
            'ordering_state' => 'queued',
            'queued_behind_command_id' => $signal->workflow_command_id,
            'queued_behind_command_sequence' => $signal->command_sequence,
            'queued_behind_command_type' => 'signal',
        ], null, $updateCommand);

        $signalTask = PendingMessageTask::createForRun($run);

        $this->assertNotNull($signalTask);
        $this->assertSame($signal->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('payload->workflow_update_id', $update->id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->count());

        $firstPoll = $this->bridge->poll('redis', 'default');

        $this->assertCount(1, $firstPoll);
        $this->assertSame($signalTask->id, $firstPoll[0]['task_id']);
        $this->assertTrue($this->bridge->claimStatus($signalTask->id, 'external-order-worker')['claimed']);

        $signalCompletion = $this->bridge->complete($signalTask->id, []);

        $this->assertTrue($signalCompletion['completed']);
        $this->assertCount(1, $signalCompletion['created_task_ids']);
        $signal->refresh();
        $this->assertSame('applied', $signal->status->value);
        $this->assertNotNull(WorkflowCommand::query()->whereKey($signal->workflow_command_id)->value('applied_at'));

        /** @var WorkflowTask $updateTask */
        $updateTask = WorkflowTask::query()->findOrFail($signalCompletion['created_task_ids'][0]);
        $this->assertSame(TaskStatus::Ready, $updateTask->status);
        $this->assertSame('update', $updateTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame($update->id, $updateTask->payload['workflow_update_id'] ?? null);

        $secondPoll = $this->bridge->poll('redis', 'default');

        $this->assertCount(1, $secondPoll);
        $this->assertSame($updateTask->id, $secondPoll[0]['task_id']);
    }

    public function testInitiallyLeasedExternalRunAppliesDeclaredSignalsBeforeQueuedUpdate(): void
    {
        $run = $this->createWaitingRun();
        $this->makeDefinitionUnavailableWithDurableCommandContract($run);
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $initialTask = $this->createLeasedTask($run);
        $firstSignal = $this->recordReceivedSignal($run, 'advance', null, [3]);
        $secondSignal = $this->recordReceivedSignal($run, 'advance', null, [5]);

        $updateCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [13],
            ]),
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $updateCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'target_scope' => 'run',
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [13]),
            'payload_codec' => 'avro',
            'command_sequence' => $updateCommand->command_sequence,
            'accepted_at' => now(),
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateAccepted, [
            'workflow_command_id' => $updateCommand->id,
            'update_id' => $update->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'arguments' => $update->arguments,
            'ordering_state' => 'queued',
            'queued_behind_command_id' => $secondSignal->workflow_command_id,
            'queued_behind_command_sequence' => $secondSignal->command_sequence,
            'queued_behind_command_type' => 'signal',
        ], null, $updateCommand);

        $initialCompletion = $this->bridge->complete($initialTask->id, [[
            'type' => 'start_timer',
            'delay_seconds' => 300,
        ]]);

        $this->assertTrue($initialCompletion['completed']);

        $firstTask = WorkflowTask::query()
            ->whereIn('id', $initialCompletion['created_task_ids'])
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();
        $this->assertSame($firstSignal->id, $firstTask->payload['workflow_signal_id'] ?? null);
        $this->assertTrue($this->bridge->claimStatus($firstTask->id, 'leased-start-worker')['claimed']);

        $firstCompletion = $this->bridge->complete($firstTask->id, []);

        $this->assertTrue($firstCompletion['completed']);
        $this->assertCount(1, $firstCompletion['created_task_ids']);

        $secondTask = WorkflowTask::query()->findOrFail($firstCompletion['created_task_ids'][0]);
        $this->assertSame($secondSignal->id, $secondTask->payload['workflow_signal_id'] ?? null);
        $this->assertTrue($this->bridge->claimStatus($secondTask->id, 'leased-start-worker')['claimed']);

        $secondCompletion = $this->bridge->complete($secondTask->id, []);

        $this->assertTrue($secondCompletion['completed']);
        $this->assertCount(1, $secondCompletion['created_task_ids']);

        $updateTask = WorkflowTask::query()->findOrFail($secondCompletion['created_task_ids'][0]);
        $this->assertSame($update->id, $updateTask->payload['workflow_update_id'] ?? null);
        $this->assertTrue($this->bridge->claimStatus($updateTask->id, 'leased-start-worker')['claimed']);

        $updateCompletion = $this->bridge->complete($updateTask->id, [[
            'type' => 'complete_update',
            'update_id' => $update->id,
            'result' => Serializer::serializeWithCodec('avro', [
                'accepted' => true,
                'value' => 13,
            ]),
        ]]);

        $this->assertTrue($updateCompletion['completed']);
        $this->assertSame(
            [SignalStatus::Applied, SignalStatus::Applied],
            [$firstSignal->fresh()?->status, $secondSignal->fresh()?->status],
        );
        $completedUpdate = $update->fresh();

        $this->assertSame(UpdateStatus::Completed, $completedUpdate?->status);
        $this->assertSame(
            [
                'accepted' => true,
                'value' => 13,
            ],
            Serializer::unserializeWithCodec('avro', (string) $completedUpdate?->result),
        );

        $receivedInputs = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalReceived->value)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): mixed => Serializer::unserializeWithCodec(
                (string) ($event->payload['payload_codec'] ?? 'avro'),
                (string) ($event->payload['arguments'] ?? ''),
            ))
            ->all();

        $this->assertSame([[3], [5]], $receivedInputs);
        $this->assertSame(
            ['SignalApplied', 'SignalApplied', 'UpdateApplied', 'UpdateCompleted'],
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->whereIn('event_type', ['SignalApplied', 'UpdateApplied', 'UpdateCompleted'])
                ->orderBy('sequence')
                ->pluck('event_type')
                ->map(static fn ($type) => $type->value)
                ->all(),
        );
    }

    public function testRequestIdIdempotencyColumnIsReservedForSignalAndUpdateCommands(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $commandTypes = ['start', 'signal', 'update', 'repair', 'cancel', 'terminate', 'archive'];

        foreach ($commandTypes as $commandType) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $command = WorkflowCommand::record($instance, $run, [
                    'command_type' => $commandType,
                    'target_scope' => 'instance',
                    'status' => 'accepted',
                    'context' => [
                        'request' => [
                            'request_id' => 'shared-' . $commandType . '-request',
                        ],
                    ],
                    'accepted_at' => now(),
                ]);

                if (in_array($commandType, ['signal', 'update'], true)) {
                    $this->assertStringStartsWith($commandType . '-v1:', $command->getAttribute('request_id'));
                } else {
                    $this->assertNull($command->getAttribute('request_id'));
                }
                $this->assertSame('shared-' . $commandType . '-request', $command->requestId());
            }
        }

        $this->assertSame(14, WorkflowCommand::query()
            ->where('workflow_instance_id', $instance->id)
            ->whereIn('command_type', $commandTypes)
            ->count());
    }

    public function testCompleteUpdateCommandExternalizesLargeResultPayload(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->bindExternalPayloadPolicy($driver);
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $workflowCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $workflowCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $workflowCommand->command_sequence,
            'accepted_at' => now(),
        ]);

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forUpdate($update),
        ])->save();

        $resultPayload = Serializer::serializeWithCodec('avro', [
            'approved' => true,
            'note' => str_repeat('r', 256),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_update',
                'update_id' => $update->id,
                'result' => $resultPayload,
            ],
        ]);

        $this->assertTrue($result['completed']);

        $update->refresh();
        $this->assertStringStartsWith(ExternalPayloads::STORED_REFERENCE_PREFIX, $update->result);
        $this->assertSame([
            'approved' => true,
            'note' => str_repeat('r', 256),
        ], $update->updateResult());

        /** @var WorkflowHistoryEvent $event */
        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::UpdateCompleted->value)
            ->firstOrFail();

        $this->assertIsArray($event->payload['result']);
        $this->assertSame('avro', $event->payload['result']['codec']);
        $this->assertArrayHasKey('external_storage', $event->payload['result']);
        $this->assertArrayNotHasKey('blob', $event->payload['result']);
        $this->assertSame(
            ExternalPayloadReference::SCHEMA,
            $event->payload['result']['external_storage']['schema'],
        );
        $this->assertSame($resultPayload, ExternalPayloads::payloadBlob($event->payload['result'], 'avro', null));

        $updateRows = RunUpdateView::forRun($run->fresh());
        $updateRow = collect($updateRows)
            ->first(static fn (array $row): bool => ($row['id'] ?? null) === $update->id);

        $this->assertIsArray($updateRow);
        $this->assertTrue($updateRow['result_available']);
        $this->assertIsArray($updateRow['result']);
        $this->assertArrayHasKey('external_storage', $updateRow['result']);
        $this->assertArrayNotHasKey('blob', $updateRow['result']);

        $detail = RunDetailView::forRun($run->fresh());
        $detailUpdate = collect($detail['updates'])
            ->first(static fn (array $row): bool => ($row['id'] ?? null) === $update->id);
        $detailCommand = collect($detail['commands'])
            ->first(static fn (array $row): bool => ($row['update_id'] ?? null) === $update->id);
        $timelineEntry = collect(HistoryTimeline::fromHistory($run->fresh()))
            ->first(static fn (array $entry): bool => ($entry['type'] ?? null) === 'UpdateCompleted');

        $this->assertIsArray($detailUpdate);
        $this->assertSame($updateRow['result'], $detailUpdate['result']);
        $this->assertIsArray($detailCommand);
        $this->assertSame($updateRow['result'], $detailCommand['result']);
        $this->assertIsArray($timelineEntry);
        $this->assertSame('update', $timelineEntry['kind']);
        $this->assertSame('approve', $timelineEntry['update_name']);
        $this->assertArrayNotHasKey('result', $timelineEntry);

        $export = HistoryExport::forRun($run->fresh());
        $exportUpdate = collect($export['updates'])
            ->first(static fn (array $row): bool => ($row['id'] ?? null) === $update->id);
        $exportEvent = collect($export['history_events'])
            ->first(static fn (array $entry): bool => ($entry['type'] ?? null) === 'UpdateCompleted');
        $manifestEntry = collect($export['payload_manifest']['entries'])
            ->first(static fn (array $entry): bool => ($entry['path'] ?? null) === 'updates.0.result');

        $this->assertIsArray($exportUpdate);
        $this->assertIsArray($exportUpdate['result']);
        $this->assertArrayHasKey('external_storage', $exportUpdate['result']);
        $this->assertArrayNotHasKey('blob', $exportUpdate['result']);
        $this->assertIsArray($exportEvent);
        $this->assertArrayHasKey('external_storage', $exportEvent['payload']['result']);
        $this->assertIsArray($manifestEntry);
        $this->assertSame('external-storage-reference', $manifestEntry['encoding']);
        $this->assertSame('external_storage_reference', $manifestEntry['diagnostic']);

        $replayedRun = (new WorkflowReplayer())->runFromHistoryExport($export);
        $replayedUpdate = collect(RunUpdateView::forRun($replayedRun))
            ->first(static fn (array $row): bool => ($row['id'] ?? null) === $update->id);

        $this->assertIsArray($replayedUpdate);
        $this->assertIsArray($replayedUpdate['result']);
        $this->assertArrayHasKey('external_storage', $replayedUpdate['result']);
        $this->assertArrayNotHasKey('blob', $replayedUpdate['result']);
    }

    public function testCompleteUpdateCommandUsesCommandPayloadCodecForResultPayload(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->bindExternalPayloadPolicy($driver);
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $workflowCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $workflowCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $workflowCommand->command_sequence,
            'accepted_at' => now(),
        ]);

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forUpdate($update),
        ])->save();

        $codec = 'avro';
        $resultPayload = Serializer::serializeWithCodec($codec, [
            'approved' => true,
            'note' => str_repeat('r', 256),
        ]);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_update',
                'update_id' => $update->id,
                'result' => $resultPayload,
                'payload_codec' => $codec,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowHistoryEvent $event */
        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::UpdateCompleted->value)
            ->firstOrFail();

        $this->assertIsArray($event->payload['result']);
        $this->assertSame($codec, $event->payload['result']['codec']);
        $this->assertSame($resultPayload, ExternalPayloads::payloadBlob($event->payload['result'], $codec, null));

        $updateRow = collect(RunUpdateView::forRun($run->fresh()))
            ->first(static fn (array $row): bool => ($row['id'] ?? null) === $update->id);

        $this->assertIsArray($updateRow);
        $this->assertTrue($updateRow['result_available']);
        $this->assertIsArray($updateRow['result']);
        $this->assertSame($codec, $updateRow['result']['codec']);
        $this->assertArrayHasKey('external_storage', $updateRow['result']);
    }

    public function testFailUpdateCommandClosesAcceptedUpdateLifecycleWithFailure(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $workflowCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $workflowCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $workflowCommand->command_sequence,
            'accepted_at' => now(),
        ]);

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forUpdate($update),
        ])->save();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'fail_update',
                'update_id' => $update->id,
                'message' => 'approval denied',
                'exception_class' => RuntimeException::class,
                'exception_type' => 'approval_denied',
                'non_retryable' => true,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);

        $update->refresh();
        $workflowCommand->refresh();
        $task->refresh();

        $this->assertSame('failed', $update->status->value);
        $this->assertSame('update_failed', $update->outcome->value);
        $this->assertSame('approval denied', $update->failure_message);
        $this->assertSame(1, $update->workflow_sequence);
        $this->assertNotNull($update->failure_id);
        $this->assertSame('update_failed', $workflowCommand->outcome->value);
        $this->assertSame(TaskStatus::Completed, $task->status);

        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->findOrFail($update->failure_id);

        $this->assertSame('workflow_command', $failure->source_kind);
        $this->assertSame($workflowCommand->id, $failure->source_id);
        $this->assertSame('update', $failure->propagation_kind);
        $this->assertTrue($failure->non_retryable);

        $events = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::UpdateCompleted->value)
            ->orderBy('sequence')
            ->get();

        $this->assertCount(1, $events);
        $this->assertSame(HistoryEventType::UpdateCompleted, $events[0]->event_type);
        $this->assertSame($update->id, $events[0]->payload['update_id']);
        $this->assertSame($failure->id, $events[0]->payload['failure_id']);
        $this->assertSame('approval_denied', $events[0]->payload['exception_type']);
    }

    public function testUpdateCommandRejectsMismatchedTaskResumeContext(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $workflowCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'update',
            'target_scope' => 'run',
            'status' => 'accepted',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'approve',
                'arguments' => [true],
            ]),
            'source' => 'worker-protocol',
            'accepted_at' => now(),
        ]);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $workflowCommand->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => 'approve',
            'status' => 'accepted',
            'arguments' => Serializer::serializeWithCodec('avro', [true]),
            'payload_codec' => 'avro',
            'command_sequence' => $workflowCommand->command_sequence,
            'accepted_at' => now(),
        ]);

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'update',
                'workflow_update_id' => '01MISMATCHEDUPDATE000000000',
            ],
        ])->save();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_update',
                'update_id' => $update->id,
                'result' => Serializer::serializeWithCodec('avro', [
                    'approved' => true,
                ]),
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);

        $update->refresh();
        $task->refresh();

        $this->assertSame('accepted', $update->status->value);
        $this->assertSame(TaskStatus::Leased, $task->status);

        $historyEventCount = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->count();

        $this->assertSame(0, $historyEventCount);
    }

    public function testCompleteRejectsMalformedRecordVersionMarkerCommand(): void
    {
        $result = $this->bridge->complete('any-task', [
            [
                'type' => 'record_version_marker',
                'change_id' => 'external-step',
                'version' => 3,
                'min_supported' => 1,
                'max_supported' => 2,
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
    }

    public function testCompleteSchedulesActivity(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'test-greeting-activity',
                'arguments' => Serializer::serialize(['Taylor']),
                'queue' => 'activities',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame($run->id, $result['workflow_run_id']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertNull($result['reason']);
        $this->assertCount(1, $result['created_task_ids']);

        $run->refresh();
        $this->assertSame(RunStatus::Waiting, $run->status);

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNull($task->lease_expires_at);

        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->first();

        $this->assertNotNull($execution);
        $this->assertSame('test-greeting-activity', $execution->activity_type);
        $this->assertSame(ActivityStatus::Pending, $execution->status);
        $this->assertSame('activities', $execution->queue);

        $activityTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->first();

        $this->assertNotNull($activityTask);
        $this->assertSame(TaskStatus::Ready, $activityTask->status);
        $this->assertSame('activities', $activityTask->queue);

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->first();

        $this->assertNotNull($scheduledEvent);
        $this->assertSame($execution->id, $scheduledEvent->payload['activity_execution_id']);
    }

    public function testCompleteAtomicallyRecordsLocalActivityAttemptsWithoutAnActivityTask(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [[
            'type' => 'record_local_activity',
            'activity_type' => 'test-local-activity',
            'arguments' => Serializer::serialize(['Taylor']),
            'result' => Serializer::serialize('Hello, Taylor'),
            'outcome' => 'completed',
            'attempts' => [
                [
                    'attempt_number' => 1,
                    'outcome' => 'failed',
                    'message' => 'retry once',
                    'retry_reason' => 'failure',
                    'backoff_seconds' => 1,
                    'heartbeats' => [[
                        'details' => [
                            'stage' => 'first-attempt',
                        ],
                        'elapsed_ms' => 10,
                    ]],
                ],
                [
                    'attempt_number' => 2,
                    'outcome' => 'completed',
                ],
            ],
            'retry_policy' => [
                'max_attempts' => 2,
                'backoff_seconds' => [1],
            ],
            'start_to_close_timeout' => 10,
            'schedule_to_close_timeout' => 30,
            'heartbeat_timeout' => 5,
            'execution_mode' => 'local',
        ]]);

        $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame(RunStatus::Waiting->value, $result['run_status']);
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->count());

        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->sole();
        $this->assertSame(ActivityStatus::Completed, $execution->status);
        $this->assertSame(2, $execution->attempt_count);
        $this->assertSame('local', $execution->activity_options['execution_mode']);
        $this->assertSame('Hello, Taylor', $execution->activityResult());

        $events = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get();
        $this->assertSame([
            HistoryEventType::ActivityScheduled,
            HistoryEventType::ActivityStarted,
            HistoryEventType::ActivityHeartbeatRecorded,
            HistoryEventType::ActivityRetryScheduled,
            HistoryEventType::ActivityStarted,
            HistoryEventType::ActivityCompleted,
        ], $events->pluck('event_type')
            ->all());
        foreach ($events as $event) {
            $this->assertSame('local', $event->payload['execution_mode']);
            $this->assertTrue($event->payload['local_activity']);
            $this->assertSame($task->id, $event->payload['workflow_task_id']);
        }

        $attempts = ActivityAttempt::query()
            ->where('activity_execution_id', $execution->id)
            ->orderBy('attempt_number')
            ->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(['failed', 'completed'], $attempts->pluck('status')
            ->map(static fn ($status): string => $status->value)
            ->all());
        $this->assertNotNull($attempts->first()->last_heartbeat_at);
        $this->assertNull($attempts->last()->last_heartbeat_at);
        $this->assertSame($attempts->last()->id, $execution->current_attempt_id);
        $this->assertSame(0, WorkflowFailure::query()
            ->where('source_kind', 'activity_execution')
            ->where('source_id', $execution->id)
            ->count());
    }

    public function testLocalActivityWorkflowTaskCompletionSelectsAttemptGrammarByNegotiatedProtocol(): void
    {
        $legacyRun = $this->createWaitingRun();
        $legacyTask = $this->createLeasedTask($legacyRun);
        $legacyCommand = [
            'type' => 'record_local_activity',
            'activity_type' => 'legacy-local-activity',
            'result' => Serializer::serialize('completed'),
            'outcome' => 'completed',
        ];

        $legacyResult = $this->bridge->complete(
            $legacyTask->id,
            WorkflowCommandNormalizer::normalize([$legacyCommand], '1.18'),
        );

        $this->assertTrue($legacyResult['completed'], json_encode($legacyResult, JSON_THROW_ON_ERROR));
        $legacyExecution = ActivityExecution::query()
            ->where('workflow_run_id', $legacyRun->id)
            ->sole();
        $legacyAttempt = ActivityAttempt::query()
            ->where('activity_execution_id', $legacyExecution->id)
            ->sole();
        $this->assertSame(1, $legacyExecution->attempt_count);
        $this->assertNull($legacyAttempt->worker_attempt_id);
        $this->assertNull($legacyAttempt->last_heartbeat_at);

        $currentRun = $this->createWaitingRun();
        $currentTask = $this->createLeasedTask($currentRun);
        $currentResult = $this->bridge->complete($currentTask->id, [$legacyCommand]);

        $this->assertFalse($currentResult['completed']);
        $this->assertSame('invalid_commands', $currentResult['reason']);
        $this->assertSame(TaskStatus::Leased, $currentTask->fresh()->status);
        $currentExecutionCount = ActivityExecution::query()
            ->where('workflow_run_id', $currentRun->id)
            ->count();
        $this->assertSame(0, $currentExecutionCount);
    }

    public function testLocalActivityWorkflowTaskCompletionSelectsNestedObjectStrictnessByNegotiatedProtocol(): void
    {
        $command = [
            'type' => 'record_local_activity',
            'activity_type' => 'forward-compatible-local-activity',
            'result' => Serializer::serialize('completed'),
            'outcome' => 'completed',
            'attempts' => [[
                'attempt_id' => 'worker-attempt-1',
                'attempt_number' => 1,
                'outcome' => 'completed',
                'duration_ms' => 10,
                'worker_extension' => [
                    'build' => 'next',
                ],
                'heartbeats' => [[
                    'elapsed_ms' => 5,
                    'heartbeat_extension' => true,
                ]],
            ]],
            'retry_policy' => [
                'max_attempts' => 1,
                'retry_extension' => 'future-policy',
            ],
        ];

        $retainedRun = $this->createWaitingRun();
        $retainedTask = $this->createLeasedTask($retainedRun);
        $retainedResult = $this->bridge->complete(
            $retainedTask->id,
            WorkflowCommandNormalizer::normalize([$command], '1.18'),
        );

        $this->assertTrue($retainedResult['completed'], json_encode($retainedResult, JSON_THROW_ON_ERROR));
        $retainedExecution = ActivityExecution::query()
            ->where('workflow_run_id', $retainedRun->id)
            ->sole();
        $retainedAttempt = ActivityAttempt::query()
            ->where('activity_execution_id', $retainedExecution->id)
            ->sole();
        $this->assertSame('worker-attempt-1', $retainedAttempt->worker_attempt_id);
        $this->assertNotNull($retainedAttempt->last_heartbeat_at);

        $currentRun = $this->createWaitingRun();
        $currentTask = $this->createLeasedTask($currentRun);
        $currentResult = $this->bridge->complete($currentTask->id, [$command]);

        $this->assertFalse($currentResult['completed']);
        $this->assertSame('invalid_commands', $currentResult['reason']);
        $this->assertSame(TaskStatus::Leased, $currentTask->fresh()->status);
        $currentExecutionCount = ActivityExecution::query()
            ->where('workflow_run_id', $currentRun->id)
            ->count();
        $this->assertSame(0, $currentExecutionCount);
    }

    public function testCompleteSeparatesPortableWorkerAttemptIdentityFromStrictDatabaseKeys(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $workerAttemptId = str_repeat('w', 255);
        $commands = [];

        foreach (['first-local-activity', 'second-local-activity'] as $activityType) {
            $commands[] = [
                'type' => 'record_local_activity',
                'activity_type' => $activityType,
                'result' => Serializer::serialize('completed'),
                'outcome' => 'completed',
                'attempts' => [[
                    'attempt_id' => $workerAttemptId,
                    'attempt_number' => 1,
                    'outcome' => 'completed',
                ]],
                'execution_mode' => 'local',
            ];
        }

        $result = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
        $executions = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get();
        $attempts = ActivityAttempt::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('activity_execution_id')
            ->get();

        $this->assertCount(2, $executions);
        $this->assertCount(2, $attempts);
        $this->assertCount(2, $attempts->pluck('id')->unique());
        $this->assertSame([$workerAttemptId, $workerAttemptId], $attempts->pluck('worker_attempt_id')->all());

        foreach ($executions as $execution) {
            $attempt = $attempts->firstWhere('activity_execution_id', $execution->id);

            $this->assertInstanceOf(ActivityAttempt::class, $attempt);
            $this->assertSame(26, strlen($attempt->id));
            $this->assertTrue(Ulid::isValid($attempt->id));
            $this->assertSame($attempt->id, $execution->current_attempt_id);
            $this->assertTrue(Ulid::isValid($execution->current_attempt_id));
            $this->assertSame($workerAttemptId, $attempt->worker_attempt_id);
        }

        $attemptEvents = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->whereIn('event_type', [
                HistoryEventType::ActivityStarted->value,
                HistoryEventType::ActivityCompleted->value,
            ])
            ->orderBy('sequence')
            ->get();
        $this->assertCount(4, $attemptEvents);
        foreach ($attemptEvents as $event) {
            $attempt = $attempts->firstWhere('id', $event->payload['activity_attempt_id']);

            $this->assertInstanceOf(ActivityAttempt::class, $attempt);
            $this->assertSame($attempt->activity_execution_id, $event->payload['activity_execution_id']);
            $this->assertSame($workerAttemptId, $event->payload['worker_attempt_id']);
            $this->assertTrue(Ulid::isValid($event->payload['activity_attempt_id']));
        }

        $operatorActivities = RunActivityView::activitiesForRun($run->fresh());
        $this->assertCount(2, $operatorActivities);
        foreach ($operatorActivities as $activity) {
            $this->assertSame($workerAttemptId, $activity['worker_attempt_id']);
            $this->assertSame($workerAttemptId, $activity['attempts'][0]['worker_attempt_id']);
            $this->assertTrue(Ulid::isValid($activity['attempt_id']));
        }

        $bundle = HistoryExport::forRun($run->fresh());
        foreach ($bundle['activities'] as $activity) {
            $this->assertSame($workerAttemptId, $activity['current_worker_attempt_id']);
            $this->assertSame($workerAttemptId, $activity['attempts'][0]['worker_attempt_id']);
            $this->assertTrue(Ulid::isValid($activity['current_attempt_id']));
        }
    }

    public function testPortableLocalActivityMixedWorkerIdentityAndHeartbeatTimingSurviveColdPersistenceAndReplay(): void
    {
        Carbon::setTestNow('2026-08-28T12:00:00.000000Z');

        try {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $result = $this->bridge->complete($task->id, [[
                'type' => 'record_local_activity',
                'activity_type' => 'mixed-worker-local-activity',
                'result' => Serializer::serialize('completed'),
                'outcome' => 'completed',
                'attempts' => [
                    [
                        'attempt_id' => 'worker-a-attempt-1',
                        'attempt_number' => 1,
                        'outcome' => 'failed',
                        'duration_ms' => 4000,
                        'message' => 'retry on another worker',
                        'retry_reason' => 'failure',
                        'backoff_seconds' => 1,
                        'heartbeats' => [[
                            'elapsed_ms' => 1500,
                            'details' => [
                                'worker' => 'worker-a',
                            ],
                        ]],
                    ],
                    [
                        'attempt_id' => 'worker-b-attempt-1',
                        'attempt_number' => 2,
                        'outcome' => 'completed',
                        'duration_ms' => 2000,
                        'heartbeats' => [[
                            'elapsed_ms' => 500,
                            'details' => [
                                'worker' => 'worker-b',
                            ],
                        ]],
                    ],
                ],
                'retry_policy' => [
                    'max_attempts' => 2,
                    'backoff_seconds' => [1],
                ],
                'execution_mode' => 'local',
            ]]);

            $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
            $runId = $run->id;

            DB::purge();
            DB::reconnect();

            $execution = ActivityExecution::query()
                ->where('workflow_run_id', $runId)
                ->sole();
            $attempts = ActivityAttempt::query()
                ->where('activity_execution_id', $execution->id)
                ->orderBy('attempt_number')
                ->get();

            $expectedStartedAt = ['2026-08-28T11:59:53.000000Z', '2026-08-28T11:59:58.000000Z'];
            $expectedHeartbeatAt = ['2026-08-28T11:59:54.500000Z', '2026-08-28T11:59:58.500000Z'];
            $expectedClosedAt = ['2026-08-28T11:59:57.000000Z', '2026-08-28T12:00:00.000000Z'];

            $this->assertSame($expectedStartedAt[0], $attempts[0]->started_at?->toJSON());
            $this->assertSame($expectedHeartbeatAt[0], $attempts[0]->last_heartbeat_at?->toJSON());
            $this->assertSame($expectedClosedAt[0], $attempts[0]->closed_at?->toJSON());
            $this->assertSame($expectedStartedAt[1], $attempts[1]->started_at?->toJSON());
            $this->assertSame($expectedHeartbeatAt[1], $attempts[1]->last_heartbeat_at?->toJSON());
            $this->assertSame($expectedClosedAt[1], $attempts[1]->closed_at?->toJSON());
            $this->assertSame($expectedStartedAt[0], $execution->started_at?->toJSON());
            $this->assertSame($expectedHeartbeatAt[1], $execution->last_heartbeat_at?->toJSON());
            $this->assertTrue(
                $attempts[0]->closed_at?->copy()->addSecond()->equalTo($attempts[1]->started_at),
                'The next attempt must start only after the reported retry backoff.',
            );

            $attemptEvents = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->whereIn('event_type', [
                    HistoryEventType::ActivityStarted->value,
                    HistoryEventType::ActivityHeartbeatRecorded->value,
                    HistoryEventType::ActivityRetryScheduled->value,
                    HistoryEventType::ActivityCompleted->value,
                ])
                ->orderBy('sequence')
                ->get();
            $this->assertSame([
                HistoryEventType::ActivityStarted,
                HistoryEventType::ActivityHeartbeatRecorded,
                HistoryEventType::ActivityRetryScheduled,
                HistoryEventType::ActivityStarted,
                HistoryEventType::ActivityHeartbeatRecorded,
                HistoryEventType::ActivityCompleted,
            ], $attemptEvents->pluck('event_type')
                ->all());
            $this->assertSame([
                'worker-a-attempt-1',
                'worker-a-attempt-1',
                'worker-a-attempt-1',
                'worker-b-attempt-1',
                'worker-b-attempt-1',
                'worker-b-attempt-1',
            ], $attemptEvents->pluck('payload')
                ->map(static fn (array $payload): mixed => $payload['worker_attempt_id'] ?? null)
                ->all());
            $this->assertSame([
                'running',
                'running',
                'pending',
                'running',
                'running',
                'completed',
            ], $attemptEvents->pluck('payload')
                ->map(static fn (array $payload): mixed => $payload['activity']['status'] ?? null)
                ->all());
            $this->assertSame([
                'running',
                'running',
                'failed',
                'running',
                'running',
                'completed',
            ], $attemptEvents->pluck('payload')
                ->map(static fn (array $payload): mixed => $payload['activity_attempt']['status'] ?? null)
                ->all());
            $this->assertSame($expectedHeartbeatAt, $attemptEvents
                ->where('event_type', HistoryEventType::ActivityHeartbeatRecorded)
                ->pluck('payload')
                ->map(static fn (array $payload): mixed => $payload['heartbeat_at'] ?? null)
                ->values()
                ->all());

            $reloadedRun = WorkflowRun::query()->findOrFail($runId);
            $export = HistoryExport::forRun($reloadedRun);
            $activity = $export['activities'][0];
            $this->assertSame('worker-b-attempt-1', $activity['current_worker_attempt_id']);
            $this->assertSame($expectedStartedAt[0], $activity['started_at']);
            $this->assertSame($expectedHeartbeatAt[1], $activity['last_heartbeat_at']);
            $this->assertSame(
                ['worker-a-attempt-1', 'worker-b-attempt-1'],
                array_column($activity['attempts'], 'worker_attempt_id'),
            );
            $this->assertSame($expectedStartedAt, array_column($activity['attempts'], 'started_at'));
            $this->assertSame($expectedHeartbeatAt, array_column($activity['attempts'], 'last_heartbeat_at'));
            $this->assertSame($expectedClosedAt, array_column($activity['attempts'], 'closed_at'));

            $this->clearWorkflowStateForHistoryImport();

            $replayedRun = (new WorkflowReplayer())->runFromHistoryExport($export);
            $replayedActivity = RunActivityView::activitiesForRun($replayedRun)[0];
            $this->assertSame('worker-b-attempt-1', $replayedActivity['worker_attempt_id']);
            $this->assertSame($expectedHeartbeatAt[1], $replayedActivity['last_heartbeat_at']);
            $this->assertSame(
                ['worker-a-attempt-1', 'worker-b-attempt-1'],
                array_column($replayedActivity['attempts'], 'worker_attempt_id'),
            );
            $this->assertSame($expectedStartedAt, array_map(
                static fn (Carbon $timestamp): string => $timestamp->toJSON(),
                array_column($replayedActivity['attempts'], 'started_at'),
            ));
            $this->assertSame($expectedHeartbeatAt, array_map(
                static fn (Carbon $timestamp): string => $timestamp->toJSON(),
                array_column($replayedActivity['attempts'], 'last_heartbeat_at'),
            ));
            $this->assertSame($expectedClosedAt, array_map(
                static fn (Carbon $timestamp): string => $timestamp->toJSON(),
                array_column($replayedActivity['attempts'], 'closed_at'),
            ));

            $import = EmbeddedV2HistoryImport::import($export, [
                'import_id' => 'portable-local-activity-contract-import',
            ]);
            $this->assertSame('imported', $import['status']);

            DB::purge();
            DB::reconnect();

            $importedExecution = ActivityExecution::query()
                ->where('workflow_run_id', $runId)
                ->sole();
            $importedAttempts = ActivityAttempt::query()
                ->where('activity_execution_id', $importedExecution->id)
                ->orderBy('attempt_number')
                ->get();
            $importedRetry = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::ActivityRetryScheduled->value)
                ->sole();

            $this->assertSame($expectedStartedAt[0], $importedExecution->started_at?->toJSON());
            $this->assertSame($expectedHeartbeatAt[1], $importedExecution->last_heartbeat_at?->toJSON());
            $this->assertSame(
                ['worker-a-attempt-1', 'worker-b-attempt-1'],
                $importedAttempts->pluck('worker_attempt_id')
                    ->all(),
            );
            $this->assertSame($expectedStartedAt, $importedAttempts->pluck('started_at')
                ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
                ->all());
            $this->assertSame($expectedHeartbeatAt, $importedAttempts->pluck('last_heartbeat_at')
                ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
                ->all());
            $this->assertSame($expectedClosedAt, $importedAttempts->pluck('closed_at')
                ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
                ->all());
            $this->assertSame('worker-a-attempt-1', $importedRetry->payload['worker_attempt_id']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testCompleteRecordsTerminalLocalActivityFailureProjection(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [[
            'type' => 'record_local_activity',
            'activity_type' => 'test-local-activity',
            'outcome' => 'timed_out',
            'message' => 'Heartbeat expired.',
            'exception_type' => 'App\\LocalActivityTimeout',
            'timeout_kind' => 'heartbeat',
            'attempts' => [[
                'attempt_number' => 1,
                'outcome' => 'timed_out',
                'message' => 'Heartbeat expired.',
                'exception_type' => 'App\\LocalActivityTimeout',
                'timeout_kind' => 'heartbeat',
                'heartbeats' => [[
                    'elapsed_ms' => 15,
                    'details' => [
                        'stage' => 'waiting',
                    ],
                ]],
            ]],
            'retry_policy' => [
                'max_attempts' => 1,
            ],
            'execution_mode' => 'local',
        ]]);

        $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->sole();
        $attempt = ActivityAttempt::query()
            ->where('activity_execution_id', $execution->id)
            ->sole();
        $this->assertSame('failed', $attempt->status->value);
        $this->assertSame('Heartbeat expired.', Serializer::unserializeWithCodec('avro', $execution->exception));

        $failure = WorkflowFailure::query()
            ->where('source_kind', 'activity_execution')
            ->where('source_id', $execution->id)
            ->sole();
        $this->assertSame(FailureCategory::Timeout, $failure->failure_category);
        $this->assertSame('App\\LocalActivityTimeout', $failure->exception_class);

        $terminal = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityTimedOut->value)
            ->sole();
        $this->assertSame($failure->id, $terminal->payload['failure_id']);
        $this->assertSame($execution->exception, $terminal->payload['activity']['exception']);
    }

    public function testCompleteProjectsFailedAndCancelledLocalActivityOutcomes(): void
    {
        foreach (['failed', 'cancelled'] as $outcome) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $message = "Local activity {$outcome}.";

            $result = $this->bridge->complete($task->id, [[
                'type' => 'record_local_activity',
                'activity_type' => 'test-local-activity',
                'outcome' => $outcome,
                'message' => $message,
                'exception_type' => $outcome === 'failed' ? 'App\\LocalActivityFailure' : null,
                'non_retryable' => $outcome === 'failed',
                'attempts' => [[
                    'attempt_number' => 1,
                    'outcome' => $outcome,
                    'message' => $message,
                    'exception_type' => $outcome === 'failed' ? 'App\\LocalActivityFailure' : null,
                    'non_retryable' => $outcome === 'failed',
                ]],
                'retry_policy' => [
                    'max_attempts' => 1,
                ],
                'execution_mode' => 'local',
            ]]);

            $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
            $execution = ActivityExecution::query()
                ->where('workflow_run_id', $run->id)
                ->sole();
            $this->assertSame($message, Serializer::unserializeWithCodec('avro', $execution->exception));
            $attempt = ActivityAttempt::query()
                ->where('activity_execution_id', $execution->id)
                ->sole();
            $this->assertSame($outcome, $attempt->status->value);

            $failures = WorkflowFailure::query()
                ->where('source_kind', 'activity_execution')
                ->where('source_id', $execution->id)
                ->get();
            if ($outcome === 'failed') {
                $this->assertCount(1, $failures);
                $this->assertSame(FailureCategory::Activity, $failures->sole()->failure_category);
            } else {
                $this->assertCount(0, $failures);
            }

            $terminal = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', $outcome === 'failed'
                    ? HistoryEventType::ActivityFailed->value
                    : HistoryEventType::ActivityCancelled->value)
                ->sole();
            $this->assertSame($attempt->id, $terminal->payload['activity_attempt_id']);
            $this->assertSame($execution->exception, $terminal->payload['activity']['exception']);
        }
    }

    #[DataProvider('localActivityTerminalOutcomes')]
    public function testLegacyLocalActivityExceptionsAreReencodedWithoutChangingTheirMessages(
        string $outcome,
        string $message,
    ): void {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $commandMessage = $message === '' ? 'Original failure.' : $message;
        $command = [
            'type' => 'record_local_activity',
            'activity_type' => 'legacy-local-activity',
            'outcome' => $outcome,
            'message' => $commandMessage,
            'attempts' => [[
                'attempt_number' => 1,
                'outcome' => $outcome,
                'message' => $commandMessage,
            ]],
        ];
        if ($outcome === 'timed_out') {
            $command['timeout_kind'] = 'heartbeat';
            $command['attempts'][0]['timeout_kind'] = 'heartbeat';
        }

        $result = $this->bridge->complete($task->id, [$command]);
        $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
        $execution = ActivityExecution::query()->where('workflow_run_id', $run->id)->sole();
        $eventType = match ($outcome) {
            'timed_out' => HistoryEventType::ActivityTimedOut,
            'cancelled' => HistoryEventType::ActivityCancelled,
            default => HistoryEventType::ActivityFailed,
        };
        $terminal = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', $eventType->value)
            ->sole();

        DB::table('activity_executions')->where('id', $execution->id)->update([
            'exception' => $message,
        ]);
        $payload = $terminal->payload;
        $payload['activity']['exception'] = $message;
        $payload['unrelated_value_identity'] = [
            'double' => 7.0,
            'map' => [
                'b' => 2,
                'a' => 1,
            ],
        ];
        DB::table('workflow_history_events')->where('id', $terminal->id)->update([
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]);
        $terminal->refresh();
        $persistedIdentity = $terminal->payload['unrelated_value_identity'];
        $this->assertSame(7.0, $persistedIdentity['double']);

        $migration = require __DIR__ . '/../../../src/migrations/2026_09_24_000100_encode_legacy_local_activity_exceptions.php';
        $migration->up();
        $migration->up();

        $execution->refresh();
        $terminal->refresh();
        $this->assertSame($message, Serializer::unserializeWithCodec('avro', $execution->exception));
        $this->assertSame($execution->exception, $terminal->payload['activity']['exception']);
        $this->assertSame($persistedIdentity, $terminal->payload['unrelated_value_identity']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function localActivityTerminalOutcomes(): array
    {
        return [
            'failure' => ['failed', 'Legacy local activity failed.'],
            'timeout' => ['timed_out', 'Legacy local activity timed_out.'],
            'cancellation' => ['cancelled', 'Legacy local activity cancelled.'],
            'empty failure' => ['failed', ''],
        ];
    }

    public function testCompleteSchedulesActivityPreservesExternalArgumentsPayloadCodec(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->app->instance(
            ExternalPayloadStoragePolicy::class,
            new NamespacedExternalPayloadStoragePolicy($driver, 'default'),
        );

        $run = $this->createWaitingRun('default');
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $codec = 'avro';
        $expected = ['Taylor', str_repeat('Y', 64)];
        $arguments = Serializer::serializeWithCodec($codec, $expected);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'test-greeting-activity',
                'arguments' => $arguments,
                'payload_codec' => $codec,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var ActivityExecution $execution */
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSame($codec, $execution->payload_codec);
        $this->assertIsString($execution->arguments);
        $this->assertStringStartsWith(ExternalPayloads::STORED_REFERENCE_PREFIX, $execution->arguments);
        $this->assertSame($expected, $execution->activityArguments());

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->firstOrFail();

        $this->assertSame($codec, $scheduledEvent->payload['activity']['payload_codec'] ?? null);
        $this->assertSame($codec, $scheduledEvent->payload['activity']['arguments']['codec'] ?? null);
        $this->assertSame(
            $codec,
            $scheduledEvent->payload['activity']['arguments']['external_storage']['codec'] ?? null
        );
    }

    public function testCompleteSchedulesActivityPreservesArgumentsEnvelopeCodec(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->app->instance(
            ExternalPayloadStoragePolicy::class,
            new NamespacedExternalPayloadStoragePolicy($driver, 'default'),
        );

        $run = $this->createWaitingRun('default');
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $codec = 'avro';
        $expected = ['Taylor', str_repeat('Y', 64)];
        $arguments = Serializer::serializeWithCodec($codec, $expected);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'test-greeting-activity',
                'arguments' => [
                    'codec' => $codec,
                    'blob' => $arguments,
                ],
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var ActivityExecution $execution */
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSame($codec, $execution->payload_codec);
        $this->assertSame($expected, $execution->activityArguments());

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->firstOrFail();

        $this->assertSame($codec, $scheduledEvent->payload['activity']['payload_codec'] ?? null);
        $this->assertSame($codec, $scheduledEvent->payload['activity']['arguments']['codec'] ?? null);
        $this->assertSame(
            $codec,
            $scheduledEvent->payload['activity']['arguments']['external_storage']['codec'] ?? null
        );
    }

    public function testCompleteSchedulesTimer(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_timer',
                'delay_seconds' => 300,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);

        $run->refresh();
        $this->assertSame(RunStatus::Waiting, $run->status);

        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->first();

        $this->assertNotNull($timer);
        $this->assertSame(TimerStatus::Pending, $timer->status);
        $this->assertSame(300, $timer->delay_seconds);
        $this->assertNotNull($timer->fire_at);

        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->first();

        $this->assertNotNull($timerTask);
        $this->assertSame(TaskStatus::Ready, $timerTask->status);

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->first();

        $this->assertNotNull($scheduledEvent);
        $this->assertSame($timer->id, $scheduledEvent->payload['timer_id']);
    }

    public function testTimerTaskCreatesResumeTaskWithTimerContext(): void
    {
        Queue::fake();

        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_timer',
                'delay_seconds' => 0,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertCount(1, $result['created_task_ids']);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][0]);
        $timerId = $timerTask->payload['timer_id'] ?? null;

        $this->assertIsString($timerId);

        $this->app->call([new RunTimerTask($timerTask->id), 'handle']);

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->assertSame('timer', $resumeTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame("timer:{$timerId}", $resumeTask->payload['open_wait_id'] ?? null);
        $this->assertSame('timer', $resumeTask->payload['resume_source_kind'] ?? null);
        $this->assertSame($timerId, $resumeTask->payload['resume_source_id'] ?? null);
        $this->assertSame($timerId, $resumeTask->payload['timer_id'] ?? null);
        $this->assertSame(1, $resumeTask->payload['workflow_sequence'] ?? null);
        $this->assertSame(HistoryEventType::TimerFired->value, $resumeTask->payload['workflow_event_type'] ?? null);
    }

    public function testRunTimerTaskUsesHistoryProjectionRoleBinding(): void
    {
        Queue::fake();

        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_timer',
                'delay_seconds' => 0,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertCount(1, $result['created_task_ids']);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][0]);

        $customRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            public array $calls = [];

            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                $this->calls[] = ['projectRun', $run->id];

                return $this->delegate->projectRun($run);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };

        $this->app->instance(HistoryProjectionRole::class, $customRole);
        $this->app->call([new RunTimerTask($timerTask->id), 'handle']);

        $this->assertGreaterThanOrEqual(2, count($customRole->calls));
        $this->assertSame(
            [['projectRun', $run->id], ['projectRun', $run->id]],
            array_slice($customRole->calls, 0, 2),
        );
    }

    public function testBridgeSourcesDoNotCallRunSummaryProjectorDirectly(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $workflowBridgeSource = file_get_contents($repoRoot . '/src/V2/Support/DefaultWorkflowTaskBridge.php');
        $activityBridgeSource = file_get_contents($repoRoot . '/src/V2/Support/DefaultActivityTaskBridge.php');

        $this->assertIsString($workflowBridgeSource);
        $this->assertIsString($activityBridgeSource);
        $this->assertStringNotContainsString('RunSummaryProjector::project(', $workflowBridgeSource);
        $this->assertStringNotContainsString('RunSummaryProjector::project(', $activityBridgeSource);
    }

    public function testBridgeSourcesDoNotMutateWorkflowRunSummaryDirectly(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $workflowBridgeSource = file_get_contents($repoRoot . '/src/V2/Support/DefaultWorkflowTaskBridge.php');
        $activityBridgeSource = file_get_contents($repoRoot . '/src/V2/Support/DefaultActivityTaskBridge.php');

        $this->assertIsString($workflowBridgeSource);
        $this->assertIsString($activityBridgeSource);
        $this->assertStringNotContainsString(
            'WorkflowRunSummary::query()',
            $workflowBridgeSource,
            'Bridge must mutate run summaries via HistoryProjectionRole, not direct queries.',
        );
        $this->assertStringNotContainsString(
            'WorkflowRunSummary::query()',
            $activityBridgeSource,
            'Bridge must mutate run summaries via HistoryProjectionRole, not direct queries.',
        );
    }

    public function testActivityBridgeProjectRunHelperOwnsRelationHydration(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $activityBridgeSource = file_get_contents($repoRoot . '/src/V2/Support/DefaultActivityTaskBridge.php');

        $this->assertIsString($activityBridgeSource);

        $this->assertStringContainsString(
            'PROJECTION_RUN_RELATIONS',
            $activityBridgeSource,
            'Activity bridge must declare a PROJECTION_RUN_RELATIONS constant so the relation list lives in one place.',
        );

        $this->assertMatchesRegularExpression(
            '/private static function projectRun\(WorkflowRun \$run, array \$with = \[\]\): void/',
            $activityBridgeSource,
            'projectRun() must accept the relation list so call sites do not hydrate inline.',
        );

        $this->assertSame(
            1,
            substr_count($activityBridgeSource, 'historyProjectionRole()->projectRun('),
            'Only the projectRun() helper may dispatch into HistoryProjectionRole::projectRun().',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/->fresh\(\[[^\]]*\]\)\s*\n?\s*\?\?\s*\$\w+\s*\)/',
            $activityBridgeSource,
            'Projection call sites must not inline `->fresh([...]) ?? $run` — '
                . 'the projectRun() helper owns relation hydration.',
        );
    }

    public function testWorkflowBridgeProjectRunHelperOwnsRelationHydration(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $workflowBridgeSource = file_get_contents($repoRoot . '/src/V2/Support/DefaultWorkflowTaskBridge.php');

        $this->assertIsString($workflowBridgeSource);

        $this->assertStringContainsString(
            'PROJECTION_RUN_RELATIONS',
            $workflowBridgeSource,
            'Workflow bridge must declare a PROJECTION_RUN_RELATIONS constant so the relation list lives in one place.',
        );

        $this->assertStringContainsString(
            'PROJECTION_RUN_RELATIONS_WITH_TIMERS',
            $workflowBridgeSource,
            'Workflow bridge must declare PROJECTION_RUN_RELATIONS_WITH_TIMERS for the post-execute terminal projection.',
        );

        $this->assertStringContainsString(
            'PROJECTION_RUN_RELATIONS_WITH_HISTORY',
            $workflowBridgeSource,
            'Workflow bridge must declare PROJECTION_RUN_RELATIONS_WITH_HISTORY for terminal-write call sites.',
        );

        $this->assertStringContainsString(
            'PROJECTION_RUN_RELATIONS_WITH_CHILDREN',
            $workflowBridgeSource,
            'Workflow bridge must declare PROJECTION_RUN_RELATIONS_WITH_CHILDREN for the parent-resume rebuild path.',
        );

        $this->assertMatchesRegularExpression(
            '/private static function projectRun\(WorkflowRun \$run, array \$with = \[\]\): void/',
            $workflowBridgeSource,
            'projectRun() must accept the relation list so call sites do not hydrate inline.',
        );

        $this->assertSame(
            1,
            substr_count($workflowBridgeSource, 'historyProjectionRole()->projectRun('),
            'Standard projections must dispatch through the projectRun() helper.',
        );

        $this->assertSame(
            2,
            substr_count($workflowBridgeSource, '$role->projectRun($run)'),
            'Bounded claims and child outcomes must dispatch through scoped custom-role entry points.',
        );

        $this->assertStringContainsString(
            'WorkflowTaskClaimProjectionContext::run(',
            $workflowBridgeSource,
            'Successful claim projection must scope the bounded hint around the configured role call.',
        );

        $this->assertStringContainsString(
            'ChildResolutionProjectionContext::run(',
            $workflowBridgeSource,
            'Recorded child outcomes must scope bounded projection around the configured role call.',
        );

        $this->assertDoesNotMatchRegularExpression(
            '/->fresh\(\[[^\]]*\]\)\s*\n?\s*\?\?\s*\$\w+\s*\)/',
            $workflowBridgeSource,
            'Projection call sites must not inline `->fresh([...]) ?? $run` — '
                . 'the projectRun() helper owns relation hydration.',
        );

        $this->assertStringNotContainsString(
            'projectRunSummary',
            $workflowBridgeSource,
            'projectRunSummary() must be removed in favor of the unified projectRun() helper.',
        );
    }

    #[DataProvider('groupedConditionModes')]
    public function testRecordedGroupedConditionCanReopenWithoutChoosingASelectionWinner(string $mode): void
    {
        $run = $this->createWaitingRun();
        [$commands, $condition] = $this->groupedConditionCommands($mode);
        $opened = $this->bridge->complete($this->createLeasedTask($run)->id, $commands);
        $this->assertTrue($opened['completed']);

        for ($wake = 0; $wake < 2; ++$wake) {
            $task = $this->groupedConditionSignalTask($run);
            $outcome = $this->bridge->complete($task->id, [$condition]);
            $this->assertTrue($outcome['completed'], (string) ($outcome['reason'] ?? ''));
            $this->assertSame('waiting', $outcome['run_status']);
            $events = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->orderBy('sequence')
                ->get();
            $opens = $events->where('event_type', HistoryEventType::ConditionWaitOpened);
            $this->assertCount($wake + 2, $opens);
            $this->assertCount($wake + 1, $events->where('event_type', HistoryEventType::ConditionWaitSatisfied));
            $this->assertCount(0, $events->where('event_type', HistoryEventType::SelectionResolved));
            foreach ($opens as $open) {
                $this->assertSame('rust:condition-wait:0', $open->payload['condition_wait_occurrence_id']);
                $this->assertSame('two-votes', $open->payload['condition_key']);
                $this->assertSame('sha256:two-votes-v1', $open->payload['condition_definition_fingerprint']);
                $this->assertSame(
                    ParallelChildGroup::metadataPathFromPayload($condition),
                    ParallelChildGroup::metadataPathFromPayload($open->payload),
                );
            }
        }

        if ($mode === 'select') {
            $outcome = $this->bridge->complete($this->groupedConditionSignalTask($run)->id, [[
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('approved'),
            ]]);
            $this->assertTrue($outcome['completed']);
            $this->assertSame('completed', $outcome['run_status']);
            $winner = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::SelectionResolved->value)
                ->sole();
            $this->assertSame('votes', $winner->payload['member_key'] ?? null);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function groupedConditionModes(): array
    {
        return [
            'parallel' => ['all'],
            'nested parallel' => ['nested'],
            'selection' => ['select'],
        ];
    }

    public function testResolvedReopenedConditionSelectionSchedulesItsCanonicalReplay(): void
    {
        $run = $this->createWaitingRun();
        [$commands, $condition] = $this->groupedConditionCommands('select');
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, $commands)['completed']);
        $this->assertTrue(
            $this->bridge->complete($this->groupedConditionSignalTask($run)->id, [$condition])['completed']
        );

        $outcome = $this->bridge->complete($this->groupedConditionSignalTask($run)->id, []);
        $this->assertTrue($outcome['completed']);
        $this->assertSame('waiting', $outcome['run_status']);
        $this->assertCount(1, $outcome['created_task_ids']);
        $replayTask = WorkflowTask::query()->findOrFail($outcome['created_task_ids'][0]);
        $this->assertSame(TaskType::Workflow, $replayTask->task_type);
        $this->assertSame(TaskStatus::Ready, $replayTask->status);
        $this->assertSame('condition_resolution', $replayTask->payload['resume_source_kind']);
        $this->assertSame('ConditionWaitSatisfied', $replayTask->payload['workflow_event_type']);
        $this->assertSame('rust:condition-wait:0', $replayTask->payload['condition_wait_occurrence_id']);
    }

    #[DataProvider('delayedSelectionWaitDeadlines')]
    public function testDelayedWaitDeadlineWakesItsAuthoredSelection(string $kind, bool $reopen): void
    {
        Queue::fake();
        $run = $this->createWaitingRun();
        [$commands, $condition] = $this->groupedConditionCommands('select');
        $condition['timeout_seconds'] = 1;
        if ($kind === 'signal') {
            $path = $condition['parallel_group_path'];
            $path[0]['selection_member_kind'] = 'signal';
            $condition = [
                'type' => 'open_signal_wait',
                'signal_name' => 'approval',
                'timeout_seconds' => 1,
                'parallel_group_path' => $path,
            ];
            $condition += $path[array_key_last($path)];
        }
        $commands[1] = $condition;
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, $commands)['completed']);
        if ($reopen) {
            $this->assertTrue(
                $this->bridge->complete($this->groupedConditionSignalTask($run)->id, [$condition])['completed']
            );
        }
        $timerTask = WorkflowTask::query()->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)->where('status', TaskStatus::Ready->value)->get()
            ->first(static fn (WorkflowTask $task): bool => isset($task->payload[$kind . '_wait_id']));
        $this->assertInstanceOf(WorkflowTask::class, $timerTask);
        Carbon::setTestNow(now()->addSeconds(2));

        (new RunTimerTask($timerTask->id))->handle();

        $this->assertSame(TaskStatus::Completed, $timerTask->refresh()->status);
        $winner = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)->sole();
        $this->assertSame($kind, $winner->payload['operation_kind']);
        $this->assertSame('TimerFired', $winner->payload['resolution_event_type']);
        $this->assertSame(1, WorkflowTask::query()->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->count());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function delayedSelectionWaitDeadlines(): array
    {
        return [
            'condition' => ['condition', false],
            'reopened condition' => ['condition', true],
            'signal' => ['signal', false],
        ];
    }

    #[DataProvider('changedGroupedConditions')]
    public function testGroupedConditionReopenRejectsChangedRecordedIdentity(string $mode, string $change): void
    {
        $run = $this->createWaitingRun();
        [$commands, $condition] = $this->groupedConditionCommands($mode);
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, $commands)['completed']);
        $task = $this->groupedConditionSignalTask($run);
        $before = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count();
        match ($change) {
            'occurrence' => $condition['condition_wait_occurrence_id'] = 'changed',
            'key' => $condition['condition_key'] = 'changed',
            'predicate' => $condition['condition_definition_fingerprint'] = 'changed',
            'timeout' => $condition['timeout_seconds'] = 30,
            'group' => $condition['parallel_group_path'][0]['parallel_group_id'] = 'changed',
            'index' => $condition['parallel_group_path'][0]['parallel_group_index'] = 0,
            'size' => $condition['parallel_group_path'][0]['parallel_group_size'] = 1,
            'member' => $condition['parallel_group_path'][0]['selection_member_key'] = 'changed',
            'nesting' => array_pop($condition['parallel_group_path']),
        };
        $outcome = $this->bridge->complete($task->id, [$condition]);
        $this->assertFalse($outcome['completed']);
        $this->assertSame('invalid_commands', $outcome['reason']);
        $this->assertSame($before, WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count());
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function changedGroupedConditions(): array
    {
        $cases = [];
        foreach (['all', 'nested', 'select'] as $mode) {
            foreach (['occurrence', 'key', 'predicate', 'timeout', 'group', 'index', 'size'] as $change) {
                $cases[$mode . ':' . $change] = [$mode, $change];
            }
        }
        $cases['selection member'] = ['select', 'member'];
        $cases['nested group path'] = ['nested', 'nesting'];

        return $cases;
    }

    public function testGroupedConditionDoesNotAdmitAnUnprovenPartialNewGroup(): void
    {
        $run = $this->createWaitingRun();
        [, $condition] = $this->groupedConditionCommands('nested');
        $outcome = $this->bridge->complete($this->createLeasedTask($run)->id, [$condition]);
        $this->assertFalse($outcome['completed']);
        $this->assertSame('invalid_commands', $outcome['reason']);
        $this->assertSame(0, WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count());
    }

    public function testGroupedConditionDoesNotAcceptTwoReopensOfOneOccurrence(): void
    {
        $run = $this->createWaitingRun();
        [$commands, $condition] = $this->groupedConditionCommands('nested');
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, $commands)['completed']);
        $task = $this->groupedConditionSignalTask($run);
        $before = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count();
        $outcome = $this->bridge->complete($task->id, [$condition, $condition]);
        $this->assertFalse($outcome['completed']);
        $this->assertSame('invalid_commands', $outcome['reason']);
        $this->assertSame($before, WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count());
    }

    #[DataProvider('resolvedGroupedConditions')]
    public function testGroupedConditionDoesNotReopenAfterItsRecordedResolution(HistoryEventType $resolution): void
    {
        $run = $this->createWaitingRun();
        [$commands, $condition] = $this->groupedConditionCommands('all');
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, $commands)['completed']);
        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->sole();
        $task = $this->groupedConditionSignalTask($run);
        $resolutionPayload = $opened->payload;
        unset($resolutionPayload['task']);
        WorkflowHistoryEvent::record($run, $resolution, $resolutionPayload, $task);
        $before = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count();
        $outcome = $this->bridge->complete($task->id, [$condition]);
        $this->assertFalse($outcome['completed']);
        $this->assertSame('invalid_commands', $outcome['reason']);
        $this->assertSame($before, WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count());
    }

    /**
     * @return array<string, array{HistoryEventType}>
     */
    public static function resolvedGroupedConditions(): array
    {
        return [
            'satisfied' => [HistoryEventType::ConditionWaitSatisfied],
            'timed out' => [HistoryEventType::ConditionWaitTimedOut],
        ];
    }

    public function testCompleteOpenConditionWaitWithoutTimeoutRecordsEventAndMarksWaiting(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'order-ready',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame([], $result['created_task_ids']);

        $run->refresh();
        $this->assertSame(RunStatus::Waiting, $run->status);

        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('order-ready', $event->payload['condition_key'] ?? null);
        $this->assertIsString($event->payload['condition_wait_id'] ?? null);
        $this->assertSame(1, $event->payload['sequence'] ?? null);
        $this->assertArrayNotHasKey('timeout_seconds', $event->payload);

        $this->assertSame(0, WorkflowTimer::query()->where('workflow_run_id', $run->id)->count());
    }

    public function testCompleteOpenConditionWaitWithTimeoutSchedulesConditionTimeoutTimer(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'payment-cleared',
                'condition_definition_fingerprint' => 'fp-1',
                'condition_wait_occurrence_id' => 'rust:condition-wait:0',
                'timeout_seconds' => 45,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->firstOrFail();

        $this->assertSame('payment-cleared', $opened->payload['condition_key'] ?? null);
        $this->assertSame('fp-1', $opened->payload['condition_definition_fingerprint'] ?? null);
        $this->assertSame('rust:condition-wait:0', $opened->payload['condition_wait_occurrence_id'] ?? null);
        $this->assertSame(45, $opened->payload['timeout_seconds'] ?? null);

        $waitId = $opened->payload['condition_wait_id'] ?? null;
        $this->assertIsString($waitId);

        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSame(TimerStatus::Pending, $timer->status);
        $this->assertSame(45, $timer->delay_seconds);
        $this->assertSame(1, $timer->sequence);

        $scheduled = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->firstOrFail();

        $this->assertSame('condition_timeout', $scheduled->payload['timer_kind'] ?? null);
        $this->assertSame($waitId, $scheduled->payload['condition_wait_id'] ?? null);
        $this->assertSame('rust:condition-wait:0', $scheduled->payload['condition_wait_occurrence_id'] ?? null);
        $this->assertSame('payment-cleared', $scheduled->payload['condition_key'] ?? null);
        $this->assertSame('fp-1', $scheduled->payload['condition_definition_fingerprint'] ?? null);

        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->firstOrFail();

        $this->assertSame($timer->id, $timerTask->payload['timer_id'] ?? null);
        $this->assertSame($waitId, $timerTask->payload['condition_wait_id'] ?? null);
        $this->assertSame('rust:condition-wait:0', $timerTask->payload['condition_wait_occurrence_id'] ?? null);
        $this->assertSame('payment-cleared', $timerTask->payload['condition_key'] ?? null);
    }

    #[DataProvider('conditionOccurrenceDeadlinePolicies')]
    public function testFalseWakeUsesTheSelectedOccurrenceDeadlinePolicy(
        bool $anchored,
        int $deadlineSeconds,
        bool $driftedTimer = false,
    ): void {
        $origin = Carbon::parse('2026-11-08T04:00:00.000000Z');
        Carbon::setTestNow($origin);

        try {
            $run = $this->createWaitingRun();
            $command = [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
                'condition_definition_fingerprint' => 'condition-fp-1',
                'condition_wait_occurrence_id' => 'php:condition-wait:0',
                'timeout_seconds' => 20,
            ];
            if ($anchored) {
                $command['deadline_policy'] = 'occurrence';
                $command['condition_wait_timeout_budget_seconds'] = 20;
            }
            $opened = $this->bridge->complete($this->createLeasedTask($run)->id, [$command]);
            $this->assertTrue($opened['completed']);
            $first = $run->timers()
                ->sole();
            $this->assertTrue($first->fire_at->equalTo($origin->copy()->addSeconds(20)));

            if ($driftedTimer) {
                // A historical MariaDB ON UPDATE column could already have
                // changed this projection. History still owns the anchor.
                DB::table('workflow_run_timers')->where('id', $first->id)->update([
                    'fire_at' => $origin->copy()
                        ->addHours(1)
                        ->format('Y-m-d H:i:s.u'),
                ]);
            }

            // S is the signal/replay clock. R is three seconds later; the
            // worker's remaining 15 seconds must not add those three to A.
            Carbon::setTestNow($origin->copy()->addSeconds(5));
            $signal = $this->recordReceivedSignal($run);
            $task = $this->createLeasedTask($run);
            $task->forceFill([
                'payload' => WorkflowTaskPayload::forSignal($signal),
            ])->save();
            Carbon::setTestNow($origin->copy()->addSeconds(8));
            $command['timeout_seconds'] = 15;
            $reopened = $this->bridge->complete($task->id, [$command]);

            $this->assertTrue($reopened['completed']);
            $timers = $run->timers()
                ->orderBy('sequence')
                ->get();
            $this->assertCount(2, $timers);
            $this->assertSame(TimerStatus::Cancelled, $timers[0]->status);
            $this->assertSame(15, $timers[1]->delay_seconds);
            $this->assertTrue($timers[1]->fire_at->equalTo($origin->copy()->addSeconds($deadlineSeconds)));
            $events = $run->historyEvents()
                ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
                ->orderBy('sequence')
                ->get();
            $this->assertCount(2, $events);
            $this->assertSame([20, 15], $events->pluck('payload.timeout_seconds')->all());
            if ($anchored) {
                $this->assertSame($first->fire_at->toJSON(), $events[1]->payload['occurrence_deadline_at'] ?? null);
                $this->assertSame([20, 20], $events->pluck('payload.condition_wait_timeout_budget_seconds')->all());
                foreach ($run->historyEvents()->where(
                    'event_type',
                    HistoryEventType::TimerScheduled->value
                )->get() as $scheduled) {
                    $this->assertSame('occurrence', $scheduled->payload['deadline_policy']);
                    $this->assertSame($first->fire_at->toJSON(), $scheduled->payload['occurrence_deadline_at']);
                    $this->assertArrayNotHasKey('condition_wait_timeout_budget_seconds', $scheduled->payload);
                }
            } else {
                $this->assertArrayNotHasKey('occurrence_deadline_at', $events[1]->payload);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public static function conditionOccurrenceDeadlinePolicies(): iterable
    {
        yield 'legacy keeps per-open scheduling' => [false, 23];
        yield 'anchored false wake keeps its first wall deadline' => [true, 20];
        yield 'recorded anchor survives a drifted physical timer' => [true, 20, true];
    }

    public function testOccurrenceDeadlineConflictsRollBackTheWholeBatchAndKeepTheLease(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $command = self::occurrenceDeadlineCommand();
        $withoutPolicy = $command;
        unset($withoutPolicy['deadline_policy'], $withoutPolicy['condition_wait_timeout_budget_seconds']);
        foreach ([
            [
                ...$command,
                'condition_key' => 'another-key',
            ],
            [
                ...$command,
                'condition_definition_fingerprint' => 'another-fingerprint',
            ],
            [
                ...$command,
                'condition_wait_timeout_budget_seconds' => 21,
            ],
            $withoutPolicy,
        ] as $repeat) {
            $before = $run->historyEvents()
                ->count();
            $result = $this->bridge->complete($task->id, [$command, $repeat]);
            $this->assertFalse($result['completed']);
            $this->assertSame('condition_wait_occurrence_mismatch', $result['reason']);
            $this->assertSame($before, $run->historyEvents()->count());
            $this->assertSame(0, $run->timers()->count());
            $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
        }
        $this->assertTrue($this->bridge->complete($task->id, [$command, $command])['completed']);
        $this->assertSame(
            1,
            $run->historyEvents()
                ->where('event_type', HistoryEventType::ConditionWaitOpened->value)->count()
        );
        $this->assertSame(1, $run->timers()->count());
    }

    public function testOccurrenceChainsCompareConditionFingerprintsWithinOneVersion(): void
    {
        $v1 = 'sha256:' . str_repeat('a', 64);
        $v2 = 'sha256-tokens:' . str_repeat('b', 64);
        foreach ([
            'same version 1' => [$v1, $v1, true],
            'same version 2' => [$v2, $v2, true],
            'changed version 2 definition' => [$v2, 'sha256-tokens:' . str_repeat('c', 64), false],
            // Different algorithms cannot be compared without the predicate.
            'version 1 chain reopened with version 2' => [$v1, $v2, false],
            'version 2 chain reopened with version 1' => [$v2, $v1, false],
        ] as $case => [$first, $reopen, $accepted]) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $command = [
                ...self::occurrenceDeadlineCommand(),
                'condition_definition_fingerprint' => $first,
            ];

            $result = $this->bridge->complete($task->id, [$command, [
                ...$command,
                'condition_definition_fingerprint' => $reopen,
            ]]);

            $this->assertSame($accepted, $result['completed'], $case);
            if (! $accepted) {
                $this->assertSame('condition_wait_occurrence_mismatch', $result['reason'], $case);
                $this->assertSame(0, $run->timers()->count(), $case);
            }
        }
    }

    public function testOccurrenceDeadlineCannotDowngradeAfterSignalResolution(): void
    {
        $run = $this->createWaitingRun();
        $command = self::occurrenceDeadlineCommand();
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, [$command])['completed']);
        $first = $run->timers()
            ->sole();
        $signal = $this->recordReceivedSignal($run);
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();
        $legacy = [
            ...$command,
            'timeout_seconds' => 15,
        ];
        unset($legacy['deadline_policy'], $legacy['condition_wait_timeout_budget_seconds']);
        $before = $run->historyEvents()
            ->count();
        $result = $this->bridge->complete($task->id, [$legacy]);
        $this->assertSame('condition_wait_occurrence_mismatch', $result['reason']);
        $this->assertSame($before, $run->historyEvents()->count());
        $this->assertSame(TimerStatus::Pending, $first->fresh()->status);
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
        $this->assertTrue($this->bridge->complete($task->id, [[
            ...$command,
            'timeout_seconds' => 15,
        ]])['completed']);
        $timers = $run->timers()
            ->orderBy('sequence')
            ->get();
        $this->assertSame(TimerStatus::Cancelled, $timers[0]->status);
        $this->assertTrue($timers[1]->fire_at->equalTo($first->fire_at));
    }

    public function testPastOccurrenceDeadlineIsDueAtItsAnchorAndNeverFiresInline(): void
    {
        Queue::fake();
        $origin = Carbon::parse('2026-11-08T04:00:00Z');
        Carbon::setTestNow($origin);
        try {
            $run = $this->createWaitingRun();
            $command = self::occurrenceDeadlineCommand();
            $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, [$command])['completed']);
            $firstTimerId = $run->timers()
                ->sole()
->id;
            $signal = $this->recordReceivedSignal($run);
            $task = $this->createLeasedTask($run);
            $task->forceFill([
                'payload' => WorkflowTaskPayload::forSignal($signal),
            ])->save();
            Carbon::setTestNow($origin->copy()->addSeconds(30));
            $this->assertTrue($this->bridge->complete($task->id, [[
                ...$command,
                'timeout_seconds' => 0,
            ]])['completed']);
            $this->assertSame(2, $run->timers()->count());
            $timer = $run->timers()
                ->where('id', '!=', $firstTimerId)
                ->sole();
            $this->assertSame(TimerStatus::Pending, $timer->status);
            $this->assertSame(0, $timer->delay_seconds);
            $this->assertTrue($timer->fire_at->equalTo($origin->copy()->addSeconds(20)));
            $this->assertSame(
                0,
                $run->historyEvents()
                    ->where('event_type', HistoryEventType::TimerFired->value)->count()
            );
            $timerTask = WorkflowTask::query()->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Timer->value)->orderByDesc('id')->firstOrFail();
            (new RunTimerTask($timerTask->id))->handle();
            $fired = $run->historyEvents()
                ->where('event_type', HistoryEventType::TimerFired->value)->sole();
            $this->assertSame($timer->fire_at->toJSON(), $fired->payload['fire_at']);
            $this->assertSame(now()->toJSON(), $fired->payload['fired_at']);
            $late = $this->createLeasedTask($run);
            $before = $run->historyEvents()
                ->count();
            $result = $this->bridge->complete($late->id, [[
                ...$command,
                'timeout_seconds' => 0,
            ]]);
            $this->assertSame('condition_wait_occurrence_timed_out', $result['reason']);
            $this->assertSame($before, $run->historyEvents()->count());
            $this->assertSame(TaskStatus::Leased, $late->fresh()->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[DataProvider('unavailableOccurrenceDeadlineAnchors')]
    public function testOccurrenceDeadlineRefusesAnUnavailableCanonicalTimer(bool $missingTimer): void
    {
        $run = $this->createWaitingRun();
        $command = self::occurrenceDeadlineCommand();
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, [$command])['completed']);
        if ($missingTimer) {
            $run->timers()
                ->delete();
        } else {
            $scheduled = $run->historyEvents()
                ->where('event_type', HistoryEventType::TimerScheduled->value)->sole();
            $payload = $scheduled->payload;
            unset($payload['fire_at']);
            $scheduled->update([
                'payload' => $payload,
            ]);
        }
        $signal = $this->recordReceivedSignal($run);
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();
        $before = $run->historyEvents()
            ->count();
        $result = $this->bridge->complete($task->id, [[
            ...$command,
            'timeout_seconds' => 15,
        ]]);
        $this->assertSame('condition_wait_anchor_unavailable', $result['reason']);
        $this->assertSame($before, $run->historyEvents()->count());
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
    }

    public static function unavailableOccurrenceDeadlineAnchors(): iterable
    {
        yield 'canonical timer missing' => [true];
        yield 'recorded schedule deadline missing' => [false];
    }

    public function testOccurrenceDeadlineRefusesALateOptInToALegacyChain(): void
    {
        $run = $this->createWaitingRun();
        $command = self::occurrenceDeadlineCommand();
        $legacy = $command;
        unset($legacy['deadline_policy'], $legacy['condition_wait_timeout_budget_seconds']);
        $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, [$legacy])['completed']);
        $signal = $this->recordReceivedSignal($run);
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();
        $before = $run->historyEvents()
            ->count();
        $result = $this->bridge->complete($task->id, [[
            ...$command,
            'timeout_seconds' => 15,
        ]]);
        $this->assertSame('condition_wait_anchor_unavailable', $result['reason']);
        $this->assertSame($before, $run->historyEvents()->count());
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
    }

    public function testNewOccurrencesAndOtherRunsHaveFreshOccurrenceDeadlines(): void
    {
        $origin = Carbon::parse('2026-11-08T04:00:00Z');
        Carbon::setTestNow($origin);
        try {
            $run = $this->createWaitingRun();
            $command = self::occurrenceDeadlineCommand();
            $this->assertTrue($this->bridge->complete($this->createLeasedTask($run)->id, [$command])['completed']);
            $firstTimerId = $run->timers()
                ->sole()
->id;
            Carbon::setTestNow($origin->copy()->addSeconds(5));
            $signal = $this->recordReceivedSignal($run);
            $task = $this->createLeasedTask($run);
            $task->forceFill([
                'payload' => WorkflowTaskPayload::forSignal($signal),
            ])->save();
            $next = [
                ...$command,
                'condition_wait_occurrence_id' => 'php:condition-wait:1',
                'timeout_seconds' => 30,
                'condition_wait_timeout_budget_seconds' => 30,
            ];
            $this->assertTrue($this->bridge->complete($task->id, [$next])['completed']);
            $this->assertSame(2, $run->timers()->count());
            $timer = $run->timers()
                ->where('id', '!=', $firstTimerId)
                ->sole();
            $this->assertTrue($timer->fire_at->equalTo($origin->copy()->addSeconds(35)));
            $other = $this->createWaitingRun();
            $this->assertTrue($this->bridge->complete($this->createLeasedTask($other)->id, [$command])['completed']);
            $this->assertTrue($other->timers()->sole()->fire_at->equalTo($origin->copy()->addSeconds(25)));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testCompleteOpenConditionWaitWithZeroTimeoutFiresWithoutSchedulingTimerTask(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_condition_wait',
                'timeout_seconds' => 0,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->count());

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->firstOrFail();

        $waitId = $opened->payload['condition_wait_id'] ?? null;

        $this->assertIsString($waitId);
        $this->assertSame(0, $opened->payload['timeout_seconds'] ?? null);

        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSame(TimerStatus::Fired, $timer->status);
        $this->assertSame(0, $timer->delay_seconds);
        $this->assertSame(0, WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->where('status', TimerStatus::Pending->value)
            ->count());

        $fired = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerFired->value)
            ->firstOrFail();

        $this->assertSame($timer->id, $fired->payload['timer_id'] ?? null);
        $this->assertSame($waitId, $fired->payload['condition_wait_id'] ?? null);
        $this->assertSame('condition_timeout', $fired->payload['timer_kind'] ?? null);

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame(TaskType::Workflow, $resumeTask->task_type);
        $this->assertSame(TaskStatus::Ready, $resumeTask->status);
        $this->assertSame('condition', $resumeTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame('timer', $resumeTask->payload['resume_source_kind'] ?? null);
        $this->assertSame($timer->id, $resumeTask->payload['timer_id'] ?? null);
        $this->assertSame(HistoryEventType::TimerFired->value, $resumeTask->payload['workflow_event_type'] ?? null);

        $resumeClaim = $this->bridge->claim($resumeTask->id, 'condition-timeout-worker');

        $this->assertNotNull($resumeClaim);
        $resumeHistory = $this->bridge->historyPayload($resumeTask->id);
        $this->assertNotNull($resumeHistory);
        $this->assertSame($fired->id, collect($resumeHistory['history_events'])
            ->firstWhere('event_type', HistoryEventType::TimerFired->value)['id'] ?? null);

        $resumed = $this->bridge->complete($resumeTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize(false),
        ]]);

        $this->assertTrue($resumed['completed']);
        $this->assertSame(RunStatus::Completed, $run->fresh()->status);
    }

    public function testCompleteOpenSignalWaitRecordsEventAndOptionalTimeout(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'increment',
                'timeout_seconds' => 45,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();

        $this->assertSame('increment', $opened->payload['signal_name'] ?? null);
        $this->assertSame(1, $opened->payload['sequence'] ?? null);
        $this->assertSame(45, $opened->payload['timeout_seconds'] ?? null);
        $this->assertIsString($opened->payload['signal_wait_id'] ?? null);

        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSame(TimerStatus::Pending, $timer->status);
        $this->assertSame(45, $timer->delay_seconds);
    }

    public function testCompleteOpenSignalWaitWithZeroTimeoutFiresImmediately(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
                'timeout_seconds' => 0,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->count());

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();
        $waitId = $opened->payload['signal_wait_id'] ?? null;

        $this->assertIsString($waitId);
        $this->assertSame('advance', $opened->payload['signal_name'] ?? null);
        $this->assertSame(0, $opened->payload['timeout_seconds'] ?? null);

        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSame(TimerStatus::Fired, $timer->status);
        $this->assertSame(0, $timer->delay_seconds);

        $scheduled = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->firstOrFail();
        $fired = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerFired->value)
            ->firstOrFail();

        foreach ([$scheduled, $fired] as $event) {
            $this->assertSame($timer->id, $event->payload['timer_id'] ?? null);
            $this->assertSame($waitId, $event->payload['signal_wait_id'] ?? null);
            $this->assertSame('advance', $event->payload['signal_name'] ?? null);
            $this->assertSame('signal_timeout', $event->payload['timer_kind'] ?? null);
            $this->assertSame(0, $event->payload['delay_seconds'] ?? null);
        }

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame(TaskType::Workflow, $resumeTask->task_type);
        $this->assertSame(TaskStatus::Ready, $resumeTask->status);
        $this->assertSame('signal', $resumeTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame('timer', $resumeTask->payload['resume_source_kind'] ?? null);
        $this->assertSame($timer->id, $resumeTask->payload['timer_id'] ?? null);
        $this->assertSame('signal_timeout', $resumeTask->payload['timer_kind'] ?? null);
        $this->assertSame($waitId, $resumeTask->payload['signal_wait_id'] ?? null);
        $this->assertSame('advance', $resumeTask->payload['signal_name'] ?? null);
        $this->assertSame(HistoryEventType::TimerFired->value, $resumeTask->payload['workflow_event_type'] ?? null);

        $lateSignal = $this->recordReceivedSignal($run, 'advance', $waitId);

        $wait = collect(\Workflow\V2\Support\SignalWaits::forRun($run))
            ->firstWhere('signal_wait_id', $waitId);

        $this->assertIsArray($wait);
        $this->assertSame('resolved', $wait['status'] ?? null);
        $this->assertSame('timed_out', $wait['source_status'] ?? null);
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalApplied->value)
            ->count());

        WorkflowHistoryEvent::record($run, HistoryEventType::SignalApplied, [
            'workflow_command_id' => $lateSignal->workflow_command_id,
            'signal_id' => $lateSignal->id,
            'signal_name' => 'advance',
            'signal_wait_id' => $waitId,
            'sequence' => 1,
            'value' => Serializer::serialize([
                'late' => true,
            ]),
        ]);

        $wait = collect(\Workflow\V2\Support\SignalWaits::forRun($run))
            ->firstWhere('signal_wait_id', $waitId);

        $this->assertIsArray($wait);
        $this->assertSame('resolved', $wait['status'] ?? null);
        $this->assertSame('timed_out', $wait['source_status'] ?? null);
    }

    public function testCompleteOpenSignalWaitReusesMatchingBufferedSignalWaitId(): void
    {
        $run = $this->createWaitingRun();

        $unrelated = $this->recordReceivedSignal($run, 'finish', 'signal-wait-finish');
        $matching = $this->recordReceivedSignal($run, 'advance', 'signal-wait-advance');

        $unrelated->forceFill([
            'received_at' => now()
                ->subSeconds(2),
            'created_at' => now()
                ->subSeconds(2),
        ])->save();
        $matching->forceFill([
            'received_at' => now()
                ->subSecond(),
            'created_at' => now()
                ->subSecond(),
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();

        $this->assertSame('advance', $opened->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-advance', $opened->payload['signal_wait_id'] ?? null);

        $signalTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame($matching->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame('advance', $signalTask->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-advance', $signalTask->payload['signal_wait_id'] ?? null);
    }

    public function testCompleteOpenSignalWaitWithZeroTimeoutUsesBufferedSignalBeforeTimeout(): void
    {
        $run = $this->createWaitingRun();
        $matching = $this->recordReceivedSignal($run, 'advance', 'signal-wait-advance');

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
                'timeout_seconds' => 0,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);
        $this->assertSame(0, WorkflowTimer::query()->where('workflow_run_id', $run->id)->count());

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();

        $this->assertSame('signal-wait-advance', $opened->payload['signal_wait_id'] ?? null);
        $this->assertSame(0, $opened->payload['timeout_seconds'] ?? null);

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame(TaskType::Workflow, $signalTask->task_type);
        $this->assertSame('workflow_signal', $signalTask->payload['resume_source_kind'] ?? null);
        $this->assertSame($matching->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame('advance', $signalTask->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-advance', $signalTask->payload['signal_wait_id'] ?? null);
    }

    public function testCompleteOpenSignalWaitWithPositiveTimeoutUsesBufferedSignalWithoutTimer(): void
    {
        $run = $this->createWaitingRun();
        $matching = $this->recordReceivedSignal($run, 'advance', 'signal-wait-advance');

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
                'timeout_seconds' => 45,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);
        $this->assertSame(0, WorkflowTimer::query()->where('workflow_run_id', $run->id)->count());
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->count());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->count());

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();

        $this->assertSame('advance', $opened->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-advance', $opened->payload['signal_wait_id'] ?? null);
        $this->assertSame(45, $opened->payload['timeout_seconds'] ?? null);

        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame(TaskType::Workflow, $signalTask->task_type);
        $this->assertSame('workflow_signal', $signalTask->payload['resume_source_kind'] ?? null);
        $this->assertSame($matching->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame('advance', $signalTask->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-advance', $signalTask->payload['signal_wait_id'] ?? null);
    }

    public function testCompleteOpenSignalWaitDoesNotEnqueueNonMatchingBufferedSignal(): void
    {
        $run = $this->createWaitingRun();
        $unrelated = $this->recordReceivedSignal($run, 'finish', 'signal-wait-finish');

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame([], $result['created_task_ids']);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();

        $this->assertSame('advance', $opened->payload['signal_name'] ?? null);
        $this->assertNotSame($unrelated->signal_wait_id, $opened->payload['signal_wait_id'] ?? null);

        $openSignalTaskExists = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->get()
            ->contains(
                static fn (WorkflowTask $workflowTask): bool => ($workflowTask->payload['workflow_signal_id'] ?? null)
                    === $unrelated->id
            );

        $this->assertFalse($openSignalTaskExists);
    }

    public function testSignalResumeCompletionRecordsSignalAppliedForOpenSignalWait(): void
    {
        $run = $this->createWaitingRun();

        $openTask = $this->createLeasedTask($run);

        $openedResult = $this->bridge->complete($openTask->id, [
            [
                'type' => 'open_signal_wait',
                'signal_name' => 'advance',
            ],
        ]);

        $this->assertTrue($openedResult['completed']);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->firstOrFail();
        $signalWaitId = $opened->payload['signal_wait_id'] ?? null;

        $this->assertIsString($signalWaitId);

        $signal = $this->recordReceivedSignal($run, 'advance', $signalWaitId);
        $resumeTask = $this->createLeasedTask($run);
        $resumeTask->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();

        $completed = $this->bridge->complete($resumeTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'ok' => true,
                ]),
            ],
        ]);

        $this->assertTrue($completed['completed']);
        $this->assertSame('completed', $completed['run_status']);

        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalApplied->value)
            ->firstOrFail();

        $this->assertSame('advance', $applied->payload['signal_name'] ?? null);
        $this->assertSame($signalWaitId, $applied->payload['signal_wait_id'] ?? null);
        $this->assertSame(1, $applied->payload['sequence'] ?? null);
        $this->assertSame('Ada', Serializer::unserialize($applied->payload['value']));

        $wait = collect(\Workflow\V2\Support\SignalWaits::forRun($run))
            ->firstWhere('signal_wait_id', $signalWaitId);

        $this->assertIsArray($wait);
        $this->assertSame('resolved', $wait['status'] ?? null);
        $this->assertSame('applied', $wait['source_status'] ?? null);

        $signal->refresh();
        $this->assertSame('applied', $signal->status->value);
        $this->assertSame(1, $signal->workflow_sequence);
    }

    public function testSignalResumeKeepsExternalArgumentsOutOfAppliedHistory(): void
    {
        $driver = new LocalFilesystemExternalPayloadStorage($this->makeStorageRoot());
        $this->bindExternalPayloadPolicy($driver);

        $run = $this->createWaitingRun();
        $openTask = $this->createLeasedTask($run);
        $this->bridge->complete($openTask->id, [[
            'type' => 'open_signal_wait',
            'signal_name' => 'advance',
        ]]);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->sole();
        $signalWaitId = $opened->payload['signal_wait_id'];
        $signal = $this->recordReceivedSignal($run, 'advance', $signalWaitId);
        $largeValue = str_repeat('S', 2048);
        $arguments = ExternalPayloads::externalizeForNamespace(
            Serializer::serializeWithCodec('avro', [$largeValue]),
            'avro',
            $run->namespace,
        );
        $signal->forceFill([
            'arguments' => $arguments,
        ])->save();
        $signal->command->forceFill([
            'payload' => $arguments,
        ])->save();

        $resumeTask = $this->createLeasedTask($run);
        $resumeTask->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();
        $result = $this->bridge->complete($resumeTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize([
                'ok' => true,
            ]),
        ]]);

        $this->assertTrue($result['completed']);
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalApplied->value)
            ->sole();
        $this->assertArrayHasKey('external_storage', $applied->payload['value']);
        $this->assertStringNotContainsString($largeValue, json_encode($applied->payload, JSON_THROW_ON_ERROR));
        $this->assertSame(
            $largeValue,
            Serializer::unserializeWithCodec('avro', ExternalPayloads::payloadBlob(
                $applied->payload['value'],
                'avro',
                $run->namespace,
            )),
        );
        $this->assertSame(SignalStatus::Applied, $signal->fresh()->status);
    }

    public function testCompletingLeasedTaskAfterSignalArrivesEnqueuesSignalResumeTask(): void
    {
        $run = $this->createWaitingRun();
        $leasedTask = $this->createLeasedTask($run);
        $signal = $this->recordReceivedSignal($run);

        $result = $this->bridge->complete($leasedTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $signalTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame(TaskType::Workflow, $signalTask->task_type);
        $this->assertSame(TaskStatus::Ready, $signalTask->status);
        $this->assertSame('signal', $signalTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame('workflow_signal', $signalTask->payload['resume_source_kind'] ?? null);
        $this->assertSame($signal->id, $signalTask->payload['resume_source_id'] ?? null);
        $this->assertSame($signal->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame('advance', $signalTask->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-race', $signalTask->payload['signal_wait_id'] ?? null);
    }

    public function testCompletingLeasedTaskAfterSignalArrivesForActivityWaitDoesNotEnqueueSignalResumeTask(): void
    {
        $run = $this->createWaitingRun();
        $leasedTask = $this->createLeasedTask($run);
        $signal = $this->recordReceivedSignal($run);

        $result = $this->bridge->complete($leasedTask->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'tests.example.activity',
                'arguments' => Serializer::serialize(['Ada']),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $activityTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();
        $openSignalTaskExists = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->get()
            ->contains(
                static fn (WorkflowTask $task): bool => ($task->payload['workflow_signal_id'] ?? null)
                    === $signal->id
            );

        $this->assertSame(TaskType::Activity, $activityTask->task_type);
        $this->assertFalse($openSignalTaskExists);
    }

    public function testCompletingUnconsumedSignalResumeDoesNotRequeueSameSignal(): void
    {
        $run = $this->createWaitingRun();
        $signal = $this->recordReceivedSignal($run);
        $resumeTask = $this->createLeasedTask($run);

        $resumeTask->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'signal',
                'open_wait_id' => 'signal-application:' . $signal->id,
                'resume_source_kind' => 'workflow_signal',
                'resume_source_id' => $signal->id,
                'workflow_signal_id' => $signal->id,
                'signal_name' => $signal->signal_name,
                'signal_wait_id' => $signal->signal_wait_id,
                'workflow_command_id' => $signal->workflow_command_id,
            ],
        ])->save();

        $result = $this->bridge->complete($resumeTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
            ],
        ]);

        $openSignalTaskExists = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->get()
            ->contains(
                static fn (WorkflowTask $task): bool => ($task->payload['workflow_signal_id'] ?? null)
                    === $signal->id
            );

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame([], $result['created_task_ids']);
        $this->assertFalse($openSignalTaskExists);
    }

    public function testCompletingSignalResumeEnqueuesNextReceivedSignal(): void
    {
        $run = $this->createWaitingRun();
        $first = $this->recordReceivedSignal($run, 'increment', 'signal-wait-1');
        $second = $this->recordReceivedSignal($run, 'finish', 'signal-wait-2');
        $resumeTask = $this->createLeasedTask($run);

        $first->forceFill([
            'received_at' => now()
                ->subSeconds(2),
            'created_at' => now()
                ->subSeconds(2),
        ])->save();
        $second->forceFill([
            'received_at' => now()
                ->subSecond(),
            'created_at' => now()
                ->subSecond(),
        ])->save();

        $resumeTask->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'signal',
                'open_wait_id' => 'signal-application:' . $first->id,
                'resume_source_kind' => 'workflow_signal',
                'resume_source_id' => $first->id,
                'workflow_signal_id' => $first->id,
                'signal_name' => $first->signal_name,
                'signal_wait_id' => $first->signal_wait_id,
                'workflow_command_id' => $first->workflow_command_id,
            ],
        ])->save();

        $result = $this->bridge->complete($resumeTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $signalTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame(TaskType::Workflow, $signalTask->task_type);
        $this->assertSame(TaskStatus::Ready, $signalTask->status);
        $this->assertSame($second->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame('finish', $signalTask->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-2', $signalTask->payload['signal_wait_id'] ?? null);

        $signalTask->forceFill([
            'status' => TaskStatus::Leased->value,
            'lease_owner' => 'external-worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ])->save();

        $secondResult = $this->bridge->complete($signalTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
            ],
        ]);

        $this->assertTrue($secondResult['completed']);
        $this->assertSame('waiting', $secondResult['run_status']);
        $this->assertSame([], $secondResult['created_task_ids']);
    }

    public function testCompletingSignalResumeUsesCommandSequenceForRapidReceivedSignals(): void
    {
        $run = $this->createWaitingRun();

        $openTask = $this->createLeasedTask($run);
        $openedResult = $this->bridge->complete($openTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
                'condition_definition_fingerprint' => 'condition-fp-1',
                'condition_wait_occurrence_id' => 'rust:condition-wait:0',
            ],
        ]);

        $this->assertTrue($openedResult['completed']);

        $first = $this->recordReceivedSignal($run, 'increment', 'signal-wait-1');
        $second = $this->recordReceivedSignal($run, 'increment', 'signal-wait-2');
        $third = $this->recordReceivedSignal($run, 'increment', 'signal-wait-3');
        $resumeTask = $this->createLeasedTask($run);

        $first->forceFill([
            'received_at' => now()
                ->subSeconds(3),
            'created_at' => now()
                ->subSeconds(3),
        ])->save();
        $third->forceFill([
            'received_at' => now()
                ->subSeconds(2),
            'created_at' => now()
                ->subSeconds(2),
        ])->save();
        $second->forceFill([
            'received_at' => now()
                ->subSecond(),
            'created_at' => now()
                ->subSecond(),
        ])->save();

        $resumeTask->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'signal',
                'open_wait_id' => 'signal-application:' . $first->id,
                'resume_source_kind' => 'workflow_signal',
                'resume_source_id' => $first->id,
                'workflow_signal_id' => $first->id,
                'signal_name' => $first->signal_name,
                'signal_wait_id' => $first->signal_wait_id,
                'workflow_command_id' => $first->workflow_command_id,
            ],
        ])->save();

        $result = $this->bridge->complete($resumeTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
                'condition_definition_fingerprint' => 'condition-fp-1',
                'condition_wait_occurrence_id' => 'rust:condition-wait:0',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertCount(1, $result['created_task_ids']);

        $signalTask = WorkflowTask::query()
            ->whereKey($result['created_task_ids'][0])
            ->firstOrFail();

        $this->assertSame($second->id, $signalTask->payload['workflow_signal_id'] ?? null);
        $this->assertNotSame($third->id, $signalTask->payload['workflow_signal_id'] ?? null);

        $first->refresh();
        $third->refresh();

        $this->assertSame('applied', $first->status->value);
        $this->assertSame(1, $first->workflow_sequence);
        $this->assertNotNull($first->applied_at);
        $this->assertNotNull($first->closed_at);
        $this->assertSame('received', $third->status->value);
        $this->assertNull($third->workflow_sequence);

        $firstSatisfied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
            ->get()
            ->first(
                static fn (WorkflowHistoryEvent $event): bool => ($event->payload['workflow_signal_id'] ?? null) === $first->id
            );

        $this->assertNotNull($firstSatisfied);
        $this->assertSame(1, $firstSatisfied->payload['sequence'] ?? null);
        $this->assertSame('rust:condition-wait:0', $firstSatisfied->payload['condition_wait_occurrence_id'] ?? null);
        $this->assertNotNull(WorkflowCommand::query() ->whereKey($first->workflow_command_id) ->value('applied_at'));

        $signalTask->forceFill([
            'status' => TaskStatus::Leased->value,
            'lease_owner' => 'external-worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ])->save();

        $secondResult = $this->bridge->complete($signalTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
                'condition_definition_fingerprint' => 'condition-fp-1',
                'condition_wait_occurrence_id' => 'rust:condition-wait:0',
            ],
        ]);

        $this->assertTrue($secondResult['completed']);
        $this->assertSame('waiting', $secondResult['run_status']);
        $this->assertCount(1, $secondResult['created_task_ids']);

        $thirdTask = WorkflowTask::query()
            ->whereKey($secondResult['created_task_ids'][0])
            ->firstOrFail();

        $second->refresh();

        $this->assertSame($third->id, $thirdTask->payload['workflow_signal_id'] ?? null);
        $this->assertSame('applied', $second->status->value);
        $this->assertIsInt($second->workflow_sequence);
        $this->assertGreaterThan($first->workflow_sequence, $second->workflow_sequence);

        $secondSatisfied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
            ->get()
            ->first(
                static fn (WorkflowHistoryEvent $event): bool => ($event->payload['workflow_signal_id'] ?? null) === $second->id
            );

        $this->assertNotNull($secondSatisfied);
        $this->assertSame($second->workflow_sequence, $secondSatisfied->payload['sequence'] ?? null);
        $this->assertSame('rust:condition-wait:0', $secondSatisfied->payload['condition_wait_occurrence_id'] ?? null);
        $this->assertSame(
            ['rust:condition-wait:0', 'rust:condition-wait:0', 'rust:condition-wait:0'],
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
                ->orderBy('sequence')
                ->get()
                ->map(
                    static fn (WorkflowHistoryEvent $event): mixed => $event->payload['condition_wait_occurrence_id'] ?? null
                )
                ->all(),
        );
        $this->assertSame(['applied', 'applied', 'received'], WorkflowSignal::query()
            ->whereIn('id', [$first->id, $second->id, $third->id])
            ->orderBy('command_sequence')
            ->pluck('status')
            ->map(static fn (SignalStatus $status): string => $status->value)
            ->all());
    }

    public function testSignalResumeCompletionRecordsSatisfiedConditionWaitAndCancelsTimeout(): void
    {
        $run = $this->createWaitingRun();

        $openTask = $this->createLeasedTask($run);

        $openedResult = $this->bridge->complete($openTask->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
                'condition_definition_fingerprint' => 'condition-fp-1',
                'condition_wait_occurrence_id' => 'rust:condition-wait:0',
                'timeout_seconds' => 60,
            ],
        ]);

        $this->assertTrue($openedResult['completed']);

        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->firstOrFail();
        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();
        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->firstOrFail();

        $conditionWaitId = $opened->payload['condition_wait_id'] ?? null;

        $this->assertIsString($conditionWaitId);
        $this->assertSame(TimerStatus::Pending, $timer->status);
        $this->assertSame(TaskStatus::Ready, $timerTask->status);

        $resumeTask = $this->createLeasedTask($run);
        $resumeTask->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'signal',
                'open_wait_id' => 'signal-application:signal-1',
                'resume_source_kind' => 'workflow_signal',
                'resume_source_id' => 'signal-1',
                'workflow_signal_id' => 'signal-1',
                'signal_name' => 'advance',
                'signal_wait_id' => 'signal-wait-1',
            ],
        ])->save();

        $completed = $this->bridge->complete($resumeTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'approved' => true,
                ]),
            ],
        ]);

        $this->assertTrue($completed['completed']);
        $this->assertSame('completed', $completed['run_status']);

        $satisfied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
            ->firstOrFail();

        $this->assertSame($conditionWaitId, $satisfied->payload['condition_wait_id'] ?? null);
        $this->assertSame('rust:condition-wait:0', $satisfied->payload['condition_wait_occurrence_id'] ?? null);
        $this->assertSame('approval.ready', $satisfied->payload['condition_key'] ?? null);
        $this->assertSame('condition-fp-1', $satisfied->payload['condition_definition_fingerprint'] ?? null);
        $this->assertSame(1, $satisfied->payload['sequence'] ?? null);
        $this->assertSame($timer->id, $satisfied->payload['timer_id'] ?? null);
        $this->assertSame(60, $satisfied->payload['timeout_seconds'] ?? null);
        $this->assertSame('signal-1', $satisfied->payload['workflow_signal_id'] ?? null);
        $this->assertSame('advance', $satisfied->payload['signal_name'] ?? null);
        $this->assertSame('signal-wait-1', $satisfied->payload['signal_wait_id'] ?? null);

        $timer->refresh();
        $timerTask->refresh();

        $this->assertSame(TimerStatus::Cancelled, $timer->status);
        $this->assertSame(TaskStatus::Cancelled, $timerTask->status);

        $cancelled = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerCancelled->value)
            ->firstOrFail();

        $this->assertSame($timer->id, $cancelled->payload['timer_id'] ?? null);
        $this->assertSame($conditionWaitId, $cancelled->payload['condition_wait_id'] ?? null);
        $this->assertSame('rust:condition-wait:0', $cancelled->payload['condition_wait_occurrence_id'] ?? null);
    }

    #[DataProvider('conditionResolutionCandidateAvailability')]
    public function testMarkedRootConditionUsesTheSignalTaskClockAcrossWorkerReplacement(string $candidate): void
    {
        config()->set('workflows.v2.workflow_task_lease_seconds', 5);
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $run = $this->createWaitingRun();
        $openTask = $this->createLeasedTask($run);
        $protocol = WorkerProtocolVersion::VERSION;
        $openCommand = [
            'type' => 'open_condition_wait',
            'condition_key' => 'approval.ready',
            'condition_wait_occurrence_id' => 'condition-approval',
            'condition_wait_resolution_clock_policy' => 'task_start_v1',
            'timeout_seconds' => 60,
            'deadline_policy' => 'occurrence',
            'condition_wait_timeout_budget_seconds' => 60,
        ];
        $reopenCommand = array_replace($openCommand, [
            'timeout_seconds' => 45,
        ]);

        $refused = $bridge->completeForLease($openTask->id, 'external-worker-1', [$openCommand], $protocol);
        $this->assertSame('condition_wait_resolution_clock_authoring_required', $refused['reason']);

        $openTask->forceFill([
            'status' => TaskStatus::Ready,
        ])->save();
        $claim = $bridge->claimStatus($openTask->id, 'clock-worker', supportsConditionWaitResolutionClock: true);
        $this->assertTrue($claim['condition_wait_resolution_clock_authoring']);
        $this->assertTrue(
            $bridge->completeForLease($openTask->id, 'clock-worker', [$openCommand], $protocol)['completed']
        );

        $events = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id);
        $openedEvents = (clone $events)->where('event_type', HistoryEventType::ConditionWaitOpened->value);
        $satisfiedEvents = (clone $events)->where('event_type', HistoryEventType::ConditionWaitSatisfied->value);
        $opened = (clone $openedEvents)->sole();
        $this->assertSame('task_start_v1', $opened->payload['condition_wait_resolution_clock_policy']);
        $waitId = $opened->payload['condition_wait_id'];
        $timer = WorkflowTimer::query()->where('workflow_run_id', $run->id)->sole();

        $falseSignal = $this->recordReceivedSignal($run, 'advance', 'false-wake');
        $falseWakeTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $falseWakeTask);
        $this->assertSame([], $bridge->poll('redis', 'default'));
        $capablePoll = $bridge->poll('redis', 'default', supportsConditionWaitResolutionClock: true);
        $this->assertSame([$falseWakeTask->id], array_column($capablePoll, 'task_id'));
        $legacyClaim = $bridge->claimStatus($falseWakeTask->id, 'legacy-worker');
        $this->assertSame('condition_wait_resolution_clock_required', $legacyClaim['reason']);

        $this->assertTrue($bridge->claimStatus($falseWakeTask->id, 'clock-worker', true)['claimed']);
        $falseWakeTask->refresh();
        $checkpoint = $bridge->checkpointLocalActivityPrefix(
            $falseWakeTask->id,
            'clock-worker',
            $falseWakeTask->attempt_count,
            'prefix-after-wait',
            2,
            [],
            $protocol,
        );
        $this->assertSame('condition_wait_resolution_clock_requires_completion', $checkpoint['reason']);
        $wrongWait = $bridge->completeForLease($falseWakeTask->id, 'clock-worker', [], $protocol, 'other-wait');
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $wrongWait['reason']);
        $reopenAndConfirm = $bridge->completeForLease(
            $falseWakeTask->id,
            'clock-worker',
            [$reopenCommand],
            $protocol,
            $waitId
        );
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $reopenAndConfirm['reason']);
        $completeWithoutConfirming = $bridge->completeForLease(
            $falseWakeTask->id,
            'clock-worker',
            [[
                'type' => 'complete_workflow',
                'result' => Serializer::serialize(true),
            ]],
            $protocol,
        );
        $this->assertSame(
            'condition_wait_resolution_clock_confirmation_required',
            $completeWithoutConfirming['reason']
        );
        $timerCommand = [
            'type' => 'start_timer',
            'delay_seconds' => 10,
        ];
        foreach ([[$timerCommand], [$reopenCommand, $timerCommand]] as $commands) {
            $advanceWithoutConfirming = $bridge->completeForLease(
                $falseWakeTask->id,
                'clock-worker',
                $commands,
                $protocol,
            );
            $this->assertSame(
                'condition_wait_resolution_clock_confirmation_required',
                $advanceWithoutConfirming['reason']
            );
        }
        $this->assertSame(SignalStatus::Received, $falseSignal->fresh()?->status);
        $this->assertFalse((clone $satisfiedEvents)->exists());

        $this->assertTrue(
            $bridge->completeForLease($falseWakeTask->id, 'clock-worker', [$reopenCommand], $protocol)['completed']
        );
        $this->assertSame(SignalStatus::Applied, $falseSignal->fresh()?->status);
        $this->assertFalse((clone $satisfiedEvents)->exists());
        $this->assertSame($opened->id, (clone $openedEvents)->sole()->id);
        $this->assertSame($timer->fire_at?->toJSON(), $timer->fresh()?->fire_at?->toJSON());

        $expectedClock = null;
        $creation = now()
            ->addSecond()
            ->setMicrosecond(123456);
        Carbon::setTestNow($creation);
        try {
            $this->recordReceivedSignal($run, 'advance', 'true-wake');
            $trueWakeTask = PendingMessageTask::createForRun($run);
            $this->assertInstanceOf(WorkflowTask::class, $trueWakeTask);
            if ($candidate === 'current') {
                $expectedClock = [
                    'schema' => 'durable-workflow.condition-wait-resolution-clock/v1',
                    'resolved_at' => $creation->toJSON(),
                ];
            } else {
                $payload = $trueWakeTask->payload;
                if ($candidate === 'older than the opening') {
                    $payload['condition_wait_resolution_clock']['resolved_at'] = $opened->recorded_at->copy()->subSecond()->toJSON();
                } elseif ($candidate === 'unsupported schema') {
                    $payload['condition_wait_resolution_clock']['schema'] = 'durable-workflow.condition-wait-resolution-clock/v2';
                } else {
                    unset($payload['condition_wait_resolution_clock']);
                }
                $trueWakeTask->forceFill([
                    'payload' => $payload,
                ])->save();
            }
            $firstClaim = $bridge->claimStatus($trueWakeTask->id, 'clock-worker', true);
            $this->assertTrue($firstClaim['claimed']);
            $this->assertSame($expectedClock, $firstClaim['condition_wait_resolution_clock'] ?? null);
            $this->assertSame(
                $expectedClock === null ? null : $waitId,
                $firstClaim['condition_wait_resolution_clock_wait_id'] ?? null
            );

            Carbon::setTestNow($creation->copy()->addSeconds(6));
            $repaired = TaskRepair::recoverExistingTask($trueWakeTask->refresh(), $run->refresh());
            $this->assertSame($trueWakeTask->id, $repaired?->id);
            $this->assertSame(TaskStatus::Ready, $repaired?->status);
            $replacement = $bridge->claimStatus($trueWakeTask->id, 'replacement-clock-worker', true);
            $this->assertTrue($replacement['claimed']);
            $this->assertSame($expectedClock, $replacement['condition_wait_resolution_clock'] ?? null);
            $this->assertSame(
                $expectedClock === null ? null : $waitId,
                $replacement['condition_wait_resolution_clock_wait_id'] ?? null
            );
            $stale = $bridge->completeForLease($trueWakeTask->id, 'clock-worker', [], $protocol, $waitId);
            $this->assertSame('lease_owner_mismatch', $stale['reason']);

            $result = $bridge->completeForLease(
                $trueWakeTask->id,
                'replacement-clock-worker',
                [],
                $protocol,
                $waitId,
            );
            $this->assertTrue($result['completed'], (string) $result['reason']);
            $this->assertCount(1, $result['created_task_ids']);
            $replayTaskId = $result['created_task_ids'][0];
            $replayClaim = $bridge->claimStatus($replayTaskId, 'replacement-clock-worker', true);
            $this->assertTrue($replayClaim['claimed']);
            $this->assertArrayNotHasKey('condition_wait_resolution_clock', $replayClaim);

            $completed = $bridge->completeForLease(
                $replayTaskId,
                'replacement-clock-worker',
                [[
                    'type' => 'complete_workflow',
                    'result' => Serializer::serialize(true),
                ]],
                $protocol,
            );
            $this->assertTrue($completed['completed'], (string) $completed['reason']);
        } finally {
            Carbon::setTestNow(null);
        }

        $satisfied = (clone $satisfiedEvents)->sole();
        $this->assertNotSame($creation->toJSON(), $satisfied->recorded_at?->toJSON());
        $this->assertSame($expectedClock, $satisfied->payload['condition_wait_resolution_clock'] ?? null);

        $export = HistoryExport::forRun($run->fresh());
        $resolution = collect($export['history_events'])->firstWhere('type', 'ConditionWaitSatisfied');
        $this->assertIsArray($resolution);
        $this->assertSame($expectedClock, $resolution['payload']['condition_wait_resolution_clock'] ?? null);
    }

    public static function conditionResolutionCandidateAvailability(): iterable
    {
        yield 'task created with the replay clock' => ['current'];
        yield 'existing task without a replay clock' => ['absent'];
        yield 'task candidate predates the physical opening' => ['older than the opening'];
        yield 'task candidate has an unsupported schema' => ['unsupported schema'];
    }

    #[DataProvider('conditionResolutionFailures')]
    public function testMarkedConditionSignalCanFailWithoutConfirmingSatisfaction(RunStatus $expectedStatus): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $run = $this->createWaitingRun();
        $openTask = $this->createLeasedTask($run);
        $openTask->forceFill([
            'status' => TaskStatus::Ready,
        ])->save();
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        $this->assertTrue($bridge->claimStatus($openTask->id, $worker, true)['claimed']);
        $this->assertTrue($bridge->completeForLease($openTask->id, $worker, [[
            'type' => 'open_condition_wait',
            'condition_key' => 'approval.ready',
            'condition_wait_occurrence_id' => 'condition-approval',
            'condition_wait_resolution_clock_policy' => 'task_start_v1',
            'timeout_seconds' => 60,
        ]], $protocol)['completed']);

        $signal = $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $claim = $bridge->claimStatus($signalTask->id, $worker, true);
        $this->assertTrue($claim['claimed']);
        $this->assertArrayHasKey('condition_wait_resolution_clock', $claim);
        if ($expectedStatus === RunStatus::Cancelled) {
            $cancellation = WorkflowStub::load($run->workflow_instance_id)->requestCancellation('maintenance', 60);
            $this->assertTrue($cancellation->accepted());
        }

        $result = $bridge->completeForLease($signalTask->id, $worker, [[
            'type' => 'fail_workflow',
            'message' => 'Workflow could not finish processing the signal.',
            'non_retryable' => true,
        ]], $protocol);

        $this->assertTrue($result['completed'], (string) $result['reason']);
        $this->assertSame($expectedStatus, $run->refresh()->status);
        $this->assertSame(SignalStatus::Applied, $signal->refresh()->status);
        $this->assertSame(TimerStatus::Cancelled, $run->timers()->sole()->status);
        $this->assertFalse($run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)->exists());
    }

    public static function conditionResolutionFailures(): iterable
    {
        yield 'signal handler failed' => [RunStatus::Failed];
        yield 'cooperative cancellation' => [RunStatus::Cancelled];
    }

    /**
     * A task that is not a signal resume can run past a marked wait. It
     * confirms the wait there, so a later signal task is never asked to
     * confirm a wait whose following code already committed.
     */
    #[DataProvider('nonSignalConfirmationCommands')]
    public function testNonSignalTaskConfirmsAMarkedWaitItRunsPast(bool $bare): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        [$run, $waitId, $conditionTimer] = $this->openMarkedWaitBesideTimer($bridge, $worker);
        $satisfied = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value);

        $timerResume = $this->fireUnrelatedTimer($run, $conditionTimer);
        $this->assertSame('timer', $timerResume->payload['resume_source_kind'] ?? null);
        $claim = $bridge->claimStatus($timerResume->id, $worker, true);
        $this->assertTrue($claim['claimed']);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock_wait_id', $claim);

        $wrongWait = $bridge->completeForLease($timerResume->id, $worker, [], $protocol, 'other-wait');
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $wrongWait['reason']);
        $reopenAndConfirm = $bridge->completeForLease($timerResume->id, $worker, [[
            'type' => 'open_condition_wait',
            'condition_key' => 'approval.ready',
            'condition_wait_occurrence_id' => 'condition-approval',
            'condition_wait_resolution_clock_policy' => 'task_start_v1',
            'timeout_seconds' => 60,
        ]], $protocol, $waitId);
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $reopenAndConfirm['reason']);
        $this->assertFalse((clone $satisfied)->exists());

        $nextWait = [
            'type' => 'open_condition_wait',
            'condition_key' => 'finish.ready',
            'condition_wait_occurrence_id' => 'condition-finish',
        ];
        $afterWait = $bare ? [] : [$nextWait];
        $passed = $bridge->completeForLease($timerResume->id, $worker, $afterWait, $protocol, $waitId);
        $this->assertTrue($passed['completed'], (string) $passed['reason']);

        $satisfied->where('payload->condition_wait_id', $waitId);
        $event = (clone $satisfied)->sole();
        $this->assertSame($timerResume->id, $event->workflow_task_id);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock', $event->payload);
        $this->assertArrayNotHasKey('workflow_signal_id', $event->payload);
        $this->assertSame(TimerStatus::Cancelled, $conditionTimer->refresh()->status);
        $this->assertNull(ConditionWaitResolutionClock::openMarkedWait($run->refresh()));

        $followUps = WorkflowTask::query()
            ->whereKey($passed['created_task_ids'])
            ->where('task_type', TaskType::Workflow->value);
        if ($bare) {
            $followUp = (clone $followUps)->sole();
            $this->assertTrue($bridge->claimStatus($followUp->id, $worker, true)['claimed']);
            $this->assertTrue($bridge->completeForLease($followUp->id, $worker, [$nextWait], $protocol)['completed']);
        } else {
            $this->assertFalse((clone $followUps)->exists());
        }

        $signal = $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $signalClaim = $bridge->claimStatus($signalTask->id, $worker, true);
        $this->assertTrue($signalClaim['claimed']);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock_wait_id', $signalClaim);
        $closedWait = $bridge->completeForLease($signalTask->id, $worker, [], $protocol, $waitId);
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $closedWait['reason']);

        $completed = $bridge->completeForLease($signalTask->id, $worker, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize(true),
        ]], $protocol);
        $this->assertTrue($completed['completed'], (string) $completed['reason']);
        $this->assertSame(RunStatus::Completed, $run->refresh()->status);
        $this->assertSame(SignalStatus::Applied, $signal->refresh()->status);
        $this->assertSame(1, (clone $satisfied)->count());
    }

    public static function nonSignalConfirmationCommands(): iterable
    {
        yield 'advances past the wait' => [false];
        yield 'confirms with no new commands' => [true];
    }

    public function testNonSignalTaskCannotConfirmAnUnmarkedWait(): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        [$run, $waitId, $conditionTimer] = $this->openMarkedWaitBesideTimer($bridge, $worker, marked: false);

        $timerResume = $this->fireUnrelatedTimer($run, $conditionTimer);
        $this->assertTrue($bridge->claimStatus($timerResume->id, $worker, true)['claimed']);
        $refused = $bridge->completeForLease(
            $timerResume->id,
            $worker,
            [],
            WorkerProtocolVersion::VERSION,
            $waitId,
        );

        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $refused['reason']);
        $this->assertFalse($run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)->exists());
        $this->assertSame(TimerStatus::Pending, $conditionTimer->refresh()->status);
    }

    public function testSignalConfirmationWithNoNewCommandsReplaysAsSatisfied(): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        [$run, $waitId, $conditionTimer] = $this->openMarkedWaitBesideTimer($bridge, $worker, besideTimer: false);

        $signal = $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $claim = $bridge->claimStatus($signalTask->id, $worker, true);
        $this->assertSame($waitId, $claim['condition_wait_resolution_clock_wait_id'] ?? null);
        $candidate = $claim['condition_wait_resolution_clock'];

        $confirmed = $bridge->completeForLease($signalTask->id, $worker, [], $protocol, $waitId);
        $this->assertTrue($confirmed['completed'], (string) $confirmed['reason']);
        $this->assertSame(SignalStatus::Applied, $signal->refresh()->status);
        $this->assertSame(TimerStatus::Cancelled, $conditionTimer->refresh()->status);
        $satisfied = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
            ->sole();
        $this->assertSame($candidate, $satisfied->payload['condition_wait_resolution_clock']);

        $followUp = WorkflowTask::query()->whereKey($confirmed['created_task_ids'])->sole();
        $this->assertTrue($bridge->claimStatus($followUp->id, $worker, true)['claimed']);
        $history = array_column($bridge->historyPayload($followUp->id)['history_events'] ?? [], 'event_type');
        $this->assertContains(HistoryEventType::ConditionWaitSatisfied->value, $history);
        $this->assertNotContains(HistoryEventType::ConditionWaitTimedOut->value, $history);

        $result = in_array(HistoryEventType::ConditionWaitSatisfied->value, $history, true);
        $completed = $bridge->completeForLease($followUp->id, $worker, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize([
                'satisfied' => $result,
            ]),
        ]], $protocol);
        $this->assertTrue($completed['completed'], (string) $completed['reason']);
        $run->refresh();
        $this->assertSame(RunStatus::Completed, $run->status);
        $this->assertSame([
            'satisfied' => true,
        ], Serializer::unserializeWithCodec($run->output_payload_codec, (string) $run->output));
    }

    public function testSignalResumedFlatMixedGroupUsesDurableCommandSequenceAcrossColdReplay(): void
    {
        $this->assertSignalResumedMixedGroupSurvivesColdReplay(false, true);
    }

    public function testSignalResumedNestedMixedGroupUsesDurableCommandSequenceAcrossColdReplay(): void
    {
        $this->assertSignalResumedMixedGroupSurvivesColdReplay(true, false);
    }

    public function testCompleteStartsChildWorkflow(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);

        $run->refresh();
        $this->assertSame(RunStatus::Waiting, $run->status);

        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->first();

        $this->assertNotNull($link);

        $childRun = WorkflowRun::query()->find($link->child_workflow_run_id);
        $this->assertNotNull($childRun);
        $this->assertSame(RunStatus::Pending, $childRun->status);
        $this->assertSame('test-greeting-workflow', $childRun->workflow_type);

        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $childRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->first();

        $this->assertNotNull($childTask);
        $this->assertSame(TaskStatus::Ready, $childTask->status);

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
            ->first();

        $this->assertNotNull($scheduledEvent);
        $this->assertSame($link->child_workflow_run_id, $scheduledEvent->payload['child_workflow_run_id']);

        $childStartedEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $childRun->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->first();

        $this->assertNotNull($childStartedEvent);
    }

    public function testCompleteStartsChildWorkflowPreservesArgumentsEnvelopeCodec(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $codec = 'avro';
        $arguments = Serializer::serializeWithCodec($codec, ['child-arg']);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => [
                    'codec' => $codec,
                    'blob' => $arguments,
                ],
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        $this->assertSame($codec, $childRun->payload_codec);
        $this->assertSame($arguments, $childRun->arguments);
        $this->assertSame(['child-arg'], $childRun->workflowArguments());
    }

    public function testCompleteStartsChildWorkflowWithParentNamespace(): void
    {
        $run = $this->createWaitingRun('production');

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->first();

        $this->assertNotNull($link);

        $childRun = WorkflowRun::query()->find($link->child_workflow_run_id);
        $this->assertNotNull($childRun);
        $this->assertSame('production', $childRun->namespace);

        $this->assertSame(
            'production',
            WorkflowInstance::query()->whereKey($link->child_workflow_instance_id)->value('namespace'),
        );

        $this->assertSame(
            'production',
            WorkflowTask::query()
                ->where('workflow_run_id', $childRun->id)
                ->where('task_type', TaskType::Workflow->value)
                ->value('namespace'),
        );
    }

    public function testCompleteStartsChildWorkflowWithParentClosePolicy(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => 'terminate',
            ],
        ]);

        $this->assertTrue($result['completed']);

        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->first();

        $this->assertNotNull($link);
        $this->assertSame('terminate', $link->parent_close_policy);

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
            ->first();

        $this->assertNotNull($scheduledEvent);
        $this->assertSame('terminate', $scheduledEvent->payload['parent_close_policy']);
    }

    public function testExternalWorkflowCompletionAppliesRequestCancelParentClosePolicy(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => 'request_cancel',
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $parentCloseTask = $this->createLeasedTask($run->fresh());

        $closed = $this->bridge->complete($parentCloseTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'parent' => 'done',
                ]),
            ],
        ]);

        $this->assertTrue($closed['completed']);
        $this->assertSame('completed', $closed['run_status']);

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        $this->assertSame(RunStatus::Cancelled, $childRun->status);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Cancelled, $childCall->status);

        $childTask->refresh();
        $this->assertSame(TaskStatus::Cancelled, $childTask->status);

        /** @var WorkflowHistoryEvent $applied */
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied->value)
            ->firstOrFail();

        $this->assertSame('request_cancel', $applied->payload['policy'] ?? null);
        $this->assertSame($link->child_workflow_instance_id, $applied->payload['child_instance_id'] ?? null);
        $this->assertSame($link->child_workflow_run_id, $applied->payload['child_run_id'] ?? null);
    }

    public function testExternalWorkflowCompletionRequestsCooperativeChildCleanup(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $started = $this->bridge->complete($task->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => 'test-greeting-workflow',
            'arguments' => Serializer::serialize(['child-arg']),
            'parent_close_policy' => 'request_cancellation',
        ]]);
        $this->assertTrue($started['completed']);
        $parentCloseTask = $this->createLeasedTask($run->fresh());
        $closed = $this->bridge->complete($parentCloseTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize([
                'parent' => 'done',
            ]),
        ]]);
        $this->assertTrue($closed['completed']);
        $this->assertSame('completed', $closed['run_status']);
        $link = WorkflowLink::query()->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->sole();
        $child = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        $this->assertFalse($child->status->isTerminal());
        $this->assertNotNull($child->cancellation_request_command_id);
        $root = \Workflow\V2\Support\ParentCloseCancellation::context($run->fresh());
        $context = \Workflow\V2\Support\CooperativeCancellationDelivery::context($child);
        $this->assertSame($root->rootRequestId, $context->rootRequestId);
        $this->assertSame($root->deadline()->toISOString(), $context->deadline()->toISOString());
        $childCall = WorkflowChildCall::query()->where('parent_workflow_run_id', $run->id)->sole();
        $this->assertSame(ChildCallStatus::Started, $childCall->status);
        $this->assertNull($run->fresh()->cancellation_request_command_id);
        $this->assertSame([], \Workflow\V2\Support\ParentClosePolicyEnforcer::enforce($run->fresh()));
        $receipts = $run->historyEvents()
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied);
        $this->assertSame(1, $receipts->count());
    }

    public function testExternalWorkflowFailureAppliesTerminateParentClosePolicy(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => 'terminate',
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        $parentCloseTask = $this->createLeasedTask($run->fresh());

        $closed = $this->bridge->complete($parentCloseTask->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'parent failed after child start',
                'exception_class' => RuntimeException::class,
            ],
        ]);

        $this->assertTrue($closed['completed']);
        $this->assertSame('failed', $closed['run_status']);

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        $this->assertSame(RunStatus::Terminated, $childRun->status);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Terminated, $childCall->status);

        /** @var WorkflowHistoryEvent $applied */
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied->value)
            ->firstOrFail();

        $this->assertSame('terminate', $applied->payload['policy'] ?? null);
    }

    public function testContinuedChildCompletionResolvesOriginalChildCall(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $initialLink */
        $initialLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $initialChildTask */
        $initialChildTask = WorkflowTask::query()
            ->where('workflow_run_id', $initialLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($initialChildTask->id, 'external-child-worker');

        $continued = $this->bridge->complete($initialChildTask->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['continued-child-arg']),
            ],
        ]);

        $this->assertTrue($continued['completed']);

        $childLinks = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $childLinks);

        /** @var WorkflowLink $continuedLink */
        $continuedLink = $childLinks->last();

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($continuedLink->child_workflow_run_id);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Started, $childCall->status);
        $this->assertSame($continuedRun->id, $childCall->resolved_child_run_id);

        /** @var WorkflowTask $continuedTask */
        $continuedTask = WorkflowTask::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($continuedTask->id, 'external-child-worker');

        $completed = $this->bridge->complete($continuedTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'child' => 'done',
                ]),
            ],
        ]);

        $this->assertTrue($completed['completed']);

        $childCall->refresh();
        $this->assertSame(ChildCallStatus::Completed, $childCall->status);
        $this->assertSame($continuedRun->id, $childCall->resolved_child_run_id);

        /** @var WorkflowHistoryEvent $childCompleted */
        $childCompleted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->firstOrFail();

        $this->assertSame($initialLink->id, $childCompleted->payload['child_call_id'] ?? null);
        $this->assertSame($continuedRun->id, $childCompleted->payload['child_workflow_run_id'] ?? null);

        /** @var WorkflowTask $parentResumeTask */
        $parentResumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->assertSame($initialLink->id, $parentResumeTask->payload['child_call_id'] ?? null);
        $this->assertSame($continuedRun->id, $parentResumeTask->payload['child_workflow_run_id'] ?? null);
    }

    public function testParentClosePolicyClosesContinuedChildCall(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => 'request_cancel',
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $initialLink */
        $initialLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $initialChildTask */
        $initialChildTask = WorkflowTask::query()
            ->where('workflow_run_id', $initialLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($initialChildTask->id, 'external-child-worker');

        $continued = $this->bridge->complete($initialChildTask->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['continued-child-arg']),
            ],
        ]);

        $this->assertTrue($continued['completed']);

        $childLinks = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $childLinks);

        /** @var WorkflowLink $continuedLink */
        $continuedLink = $childLinks->last();

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($continuedLink->child_workflow_run_id);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Started, $childCall->status);
        $this->assertSame($continuedRun->id, $childCall->resolved_child_run_id);

        $parentCloseTask = $this->createLeasedTask($run->fresh());

        $closed = $this->bridge->complete($parentCloseTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'parent' => 'done',
                ]),
            ],
        ]);

        $this->assertTrue($closed['completed']);

        $continuedRun->refresh();
        $this->assertSame(RunStatus::Cancelled, $continuedRun->status);

        $childCall->refresh();
        $this->assertSame(ChildCallStatus::Cancelled, $childCall->status);
        $this->assertSame($continuedRun->id, $childCall->resolved_child_run_id);

        /** @var WorkflowHistoryEvent $applied */
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied->value)
            ->firstOrFail();

        $this->assertSame('request_cancel', $applied->payload['policy'] ?? null);
        $this->assertSame($continuedRun->id, $applied->payload['child_run_id'] ?? null);
    }

    /**
     * @return array<string, array{string, RunStatus, bool}>
     */
    public static function continuedParentOpenChildPolicyProvider(): array
    {
        return [
            'request_cancel' => ['request_cancel', RunStatus::Cancelled, true],
            'terminate' => ['terminate', RunStatus::Terminated, true],
            'abandon' => ['abandon', RunStatus::Pending, false],
        ];
    }

    #[DataProvider('continuedParentOpenChildPolicyProvider')]
    public function testContinueAsNewHandsOpenChildToTheContinuedRunWhichAppliesItsPolicy(
        string $policy,
        RunStatus $expectedChildStatus,
        bool $expectApplied,
    ): void {
        $run = $this->createWaitingRun();

        $started = $this->bridge->complete($this->createLeasedTask($run)->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => $policy,
            ],
        ]);
        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $childLink */
        $childLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->sole();

        $continued = $this->bridge->complete($this->createLeasedTask($run->fresh())->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['next']),
            ],
        ]);
        $this->assertTrue($continued['completed']);

        /** @var WorkflowLink $continueLink */
        $continueLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->sole();
        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($continueLink->child_workflow_run_id);

        /** @var WorkflowChildSupervision $supervision */
        $supervision = WorkflowChildSupervision::query()
            ->where('supervising_workflow_run_id', $continuedRun->id)
            ->sole();
        $this->assertSame($childLink->id, $supervision->workflow_link_id);
        $this->assertSame($run->id, $supervision->parent_workflow_run_id);
        $this->assertSame($childLink->sequence, $supervision->sequence);
        $this->assertSame($childLink->child_workflow_run_id, $supervision->child_workflow_run_id);
        $this->assertSame($policy, $supervision->parent_close_policy);

        $predecessorEventCount = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->count();

        /** @var WorkflowTask $continuedTask */
        $continuedTask = WorkflowTask::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();
        $this->bridge->claimStatus($continuedTask->id, 'external-worker-2');

        $closed = $this->bridge->complete($continuedTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'parent' => 'done',
                ]),
            ],
        ]);
        $this->assertTrue($closed['completed']);

        $this->assertSame(RunStatus::Completed, $continuedRun->refresh()->status);
        $this->assertSame(
            $expectedChildStatus,
            WorkflowRun::query()->findOrFail($childLink->child_workflow_run_id)->status,
        );

        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied->value)
            ->get();
        $this->assertCount($expectApplied ? 1 : 0, $applied);
        if ($expectApplied) {
            $this->assertSame($policy, $applied->first()->payload['policy'] ?? null);
            $this->assertSame($childLink->child_workflow_run_id, $applied->first()->payload['child_run_id'] ?? null);
        }

        // Nothing is appended to the closed predecessor.
        $this->assertSame($predecessorEventCount, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->count());
        $this->assertSame(
            HistoryEventType::WorkflowContinuedAsNew,
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->orderByDesc('sequence')
                ->firstOrFail()
                ->event_type,
        );

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', $childLink->sequence)
            ->sole();
        $this->assertSame(match ($policy) {
            'request_cancel' => ChildCallStatus::Cancelled,
            'terminate' => ChildCallStatus::Terminated,
            default => ChildCallStatus::Started,
        }, $childCall->status);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function handedOverChildHopsProvider(): array
    {
        return [
            'one continue-as-new hop' => [1],
            'two continue-as-new hops' => [2],
        ];
    }

    #[DataProvider('handedOverChildHopsProvider')]
    public function testHandedOverChildFailureIsRetriedUnderTheRecordedRetryPolicy(int $hops): void
    {
        [$run, $childLink, $chain] = $this->startRetryableChildThenContinue($hops, 3, 'request_cancel');
        $finalRun = $chain[count($chain) - 1];
        $historyCounts = $this->historyCounts([$run, ...array_slice($chain, 0, -1)]);

        $this->failChildRun($childLink->child_workflow_run_id);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', $childLink->sequence)
            ->where('link_type', 'child_workflow')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $links);
        /** @var WorkflowRun $retryRun */
        $retryRun = WorkflowRun::query()->findOrFail($links->last()->child_workflow_run_id);
        $this->assertSame($childLink->child_workflow_instance_id, $retryRun->workflow_instance_id);
        $this->assertSame(2, $retryRun->run_number);
        $this->assertSame(RunStatus::Pending, $retryRun->status);
        $this->assertSame('request_cancel', $links->last()->parent_close_policy);

        // The retry keeps the original call identity and counts the attempt.
        /** @var WorkflowHistoryEvent $retryStarted */
        $retryStarted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $retryRun->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->sole();
        $this->assertSame($run->id, $retryStarted->payload['parent_workflow_run_id'] ?? null);
        $this->assertSame($childLink->sequence, $retryStarted->payload['parent_sequence'] ?? null);
        $this->assertSame(2, $retryStarted->payload['retry_attempt'] ?? null);
        $this->assertSame(
            $childLink->child_workflow_run_id,
            $retryStarted->payload['retry_of_child_workflow_run_id'] ?? null,
        );

        $failedChild = WorkflowRun::query()->findOrFail($childLink->child_workflow_run_id);
        $detail = RunDetailView::forRun($failedChild);
        $this->assertSame($retryRun->id, $detail['current_run_id']);
        $this->assertSame('child_retry_lineage', $detail['current_run_source']);
        $export = HistoryExport::forRun($failedChild);
        $this->assertSame($retryRun->id, $export['workflow']['current_run_id']);
        $this->assertSame('child_retry_lineage', $export['workflow']['current_run_source']);

        // Every supervision of the child now names the retry run.
        $this->assertSame(
            array_fill(0, $hops, $retryRun->id),
            WorkflowChildSupervision::query()
                ->where('workflow_link_id', $childLink->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->pluck('child_workflow_run_id')
                ->all(),
        );

        // Closed runs of the chain keep their final history.
        $this->assertSame($historyCounts, $this->historyCounts([$run, ...array_slice($chain, 0, -1)]));

        // The chain's final run applies the parent-close policy to the retry run.
        $this->completeRun($finalRun);
        $this->assertSame(RunStatus::Cancelled, $retryRun->refresh()->status);
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $finalRun->id)
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied->value)
            ->sole();
        $this->assertSame($retryRun->id, $applied->payload['child_run_id'] ?? null);
    }

    #[DataProvider('handedOverChildHopsProvider')]
    public function testHandedOverChildFailureIsFinalOnceItsAttemptsAreSpent(int $hops): void
    {
        [$run, $childLink, $chain] = $this->startRetryableChildThenContinue($hops, 2, 'request_cancel');
        $finalRun = $chain[count($chain) - 1];

        $this->failChildRun($childLink->child_workflow_run_id);
        /** @var WorkflowLink $retryLink */
        $retryLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', $childLink->sequence)
            ->where('link_type', 'child_workflow')
            ->where('child_workflow_run_id', '!=', $childLink->child_workflow_run_id)
            ->sole();
        $this->failChildRun($retryLink->child_workflow_run_id);

        $this->assertSame(2, WorkflowRun::query()
            ->where('workflow_instance_id', $childLink->child_workflow_instance_id)
            ->count());
        $this->assertSame(
            RunStatus::Failed,
            WorkflowRun::query()->findOrFail($retryLink->child_workflow_run_id)->status,
        );
        $this->assertFalse($finalRun->refresh()->status->isTerminal());

        // Nothing is left open for the chain to close.
        $this->completeRun($finalRun);
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $finalRun->id)
            ->whereIn('event_type', [
                HistoryEventType::ParentClosePolicyApplied->value,
                HistoryEventType::ParentClosePolicyFailed->value,
            ])
            ->count());
    }

    public function testHandedOverChildFailureIsFinalOnceTheChainHasClosed(): void
    {
        [$run, $childLink, $chain] = $this->startRetryableChildThenContinue(1, 3, 'abandon');

        $this->completeRun($chain[0]);
        $this->failChildRun($childLink->child_workflow_run_id);

        $this->assertSame(1, WorkflowRun::query()
            ->where('workflow_instance_id', $childLink->child_workflow_instance_id)
            ->count());
        $this->assertSame(1, WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->count());
    }

    public function testChildStartAuthoritativeStateSurvivesChildCallProjectionInsertFailure(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $this->failChildCallProjectionWrites('insert');

        try {
            $result = $this->bridge->complete($task->id, [
                [
                    'type' => 'start_child_workflow',
                    'workflow_type' => 'test-greeting-workflow',
                    'arguments' => Serializer::serialize(['child-arg']),
                    'parent_close_policy' => 'request_cancel',
                ],
            ]);
        } finally {
            $this->restoreChildCallProjectionWrites();
        }

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        $this->assertSame('request_cancel', $link->parent_close_policy);

        $this->assertFalse(
            WorkflowChildCall::query()
                ->where('parent_workflow_run_id', $run->id)
                ->where('sequence', 1)
                ->exists(),
        );

        $this->assertTrue(
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
                ->exists(),
        );
        $this->assertTrue(
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::ChildRunStarted->value)
                ->exists(),
        );

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        $this->assertSame(RunStatus::Pending, $childRun->status);

        $this->assertTrue(
            WorkflowTask::query()
                ->where('workflow_run_id', $childRun->id)
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)
                ->exists(),
        );
    }

    public function testChildCompletionAuthoritativeStateSurvivesChildCallProjectionUpdateFailure(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($childTask->id, 'external-child-worker');

        $this->failChildCallProjectionWrites('update');

        try {
            $completed = $this->bridge->complete($childTask->id, [
                [
                    'type' => 'complete_workflow',
                    'result' => Serializer::serialize([
                        'child_result' => 'ok',
                    ]),
                ],
            ]);
        } finally {
            $this->restoreChildCallProjectionWrites();
        }

        $this->assertTrue($completed['completed']);
        $this->assertSame('completed', $completed['run_status']);

        /** @var WorkflowHistoryEvent $childCompleted */
        $childCompleted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->firstOrFail();

        $this->assertSame(1, $childCompleted->payload['sequence'] ?? null);
        $this->assertSame($link->child_workflow_run_id, $childCompleted->payload['child_workflow_run_id'] ?? null);

        /** @var WorkflowTask $parentResumeTask */
        $parentResumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->assertSame('child', $parentResumeTask->payload['workflow_wait_kind'] ?? null);
        $this->assertSame($link->child_workflow_run_id, $parentResumeTask->payload['child_workflow_run_id'] ?? null);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Started, $childCall->status);
    }

    public function testParentClosePolicyAuthoritativeStateSurvivesChildCallProjectionUpdateFailure(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => 'request_cancel',
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        $parentCloseTask = $this->createLeasedTask($run->fresh());

        $this->failChildCallProjectionWrites('update');

        try {
            $closed = $this->bridge->complete($parentCloseTask->id, [
                [
                    'type' => 'complete_workflow',
                    'result' => Serializer::serialize([
                        'parent' => 'done',
                    ]),
                ],
            ]);
        } finally {
            $this->restoreChildCallProjectionWrites();
        }

        $this->assertTrue($closed['completed']);
        $this->assertSame('completed', $closed['run_status']);

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        $this->assertSame(RunStatus::Cancelled, $childRun->status);

        /** @var WorkflowHistoryEvent $applied */
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ParentClosePolicyApplied->value)
            ->firstOrFail();

        $this->assertSame('request_cancel', $applied->payload['policy'] ?? null);
        $this->assertSame($link->child_workflow_instance_id, $applied->payload['child_instance_id'] ?? null);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Started, $childCall->status);
    }

    public function testCompleteStartsChildWorkflowSnapshotsRetryPolicyAndTimeouts(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'retry_policy' => [
                    'max_attempts' => 3,
                    'backoff_seconds' => [2, 8],
                    'non_retryable_error_types' => ['ValidationError'],
                ],
                'execution_timeout_seconds' => 600,
                'run_timeout_seconds' => 120,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        $this->assertSame(120, $childRun->run_timeout_seconds);
        $this->assertNotNull($childRun->execution_deadline_at);
        $this->assertNotNull($childRun->run_deadline_at);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSameJsonObject([
            'snapshot_version' => 1,
            'max_attempts' => 3,
            'backoff_seconds' => [2, 8],
            'non_retryable_error_types' => ['ValidationError'],
        ], $childCall->retry_policy);
        $this->assertSameJsonObject([
            'snapshot_version' => 1,
            'execution_timeout_seconds' => 600,
            'run_timeout_seconds' => 120,
        ], $childCall->timeout_policy);
        $this->assertSame($childRun->id, $childCall->resolved_child_run_id);

        /** @var WorkflowHistoryEvent $scheduledEvent */
        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
            ->firstOrFail();

        $this->assertSame($childCall->retry_policy, $scheduledEvent->payload['retry_policy']);
        $this->assertSame($childCall->timeout_policy, $scheduledEvent->payload['timeout_policy']);

        /** @var WorkflowHistoryEvent $startedEvent */
        $startedEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $childRun->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->firstOrFail();

        $this->assertSame($childCall->retry_policy, $startedEvent->payload['retry_policy']);
        $this->assertSame(600, $startedEvent->payload['execution_timeout_seconds']);
        $this->assertSame(120, $startedEvent->payload['run_timeout_seconds']);
    }

    public function testChildWorkflowFailureStartsRetryAttemptBeforeParentResume(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'retry_policy' => [
                    'max_attempts' => 2,
                    'backoff_seconds' => [0],
                ],
                'run_timeout_seconds' => 120,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $initialLink */
        $initialLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $initialChildTask */
        $initialChildTask = WorkflowTask::query()
            ->where('workflow_run_id', $initialLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($initialChildTask->id, 'external-child-worker');

        $failed = $this->bridge->complete($initialChildTask->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'retryable child failure',
                'exception_class' => RuntimeException::class,
            ],
        ]);

        $this->assertTrue($failed['completed']);
        $this->assertSame('failed', $failed['run_status']);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('created_at')
            ->get();

        $this->assertCount(2, $links);

        /** @var WorkflowLink $retryLink */
        $retryLink = $links->last();

        /** @var WorkflowRun $retryRun */
        $retryRun = WorkflowRun::query()->findOrFail($retryLink->child_workflow_run_id);

        $this->assertSame(2, $retryRun->run_number);
        $this->assertSame(RunStatus::Pending, $retryRun->status);
        $this->assertSame(120, $retryRun->run_timeout_seconds);

        /** @var WorkflowTask $retryTask */
        $retryTask = WorkflowTask::query()
            ->where('workflow_run_id', $retryRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->assertSame(TaskStatus::Ready, $retryTask->status);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame($retryRun->id, $childCall->resolved_child_run_id);
        $this->assertSame(2, $childCall->metadata['attempt_count'] ?? null);
        $this->assertSame(
            $initialLink->child_workflow_run_id,
            $childCall->metadata['last_retry_of_child_workflow_run_id'] ?? null
        );

        $childStarts = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildRunStarted->value)
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $childStarts);
        /** @var WorkflowHistoryEvent $latestChildStart */
        $latestChildStart = $childStarts->last();

        $this->assertSame(2, $latestChildStart->payload['retry_attempt'] ?? null);
        $this->assertSame(
            $initialLink->child_workflow_run_id,
            $latestChildStart->payload['retry_of_child_workflow_run_id'] ?? null
        );

        $parentReadyTasks = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->count();

        $this->assertSame(0, $parentReadyTasks);
    }

    public function testChildRetryAndContinueAsNewRunsKeepThePredecessorScheduling(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'retry_policy' => [
                    'max_attempts' => 2,
                    'backoff_seconds' => [0],
                ],
            ],
        ]);

        /** @var WorkflowLink $initialLink */
        $initialLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        // The child run's own scheduling is the predecessor value to keep.
        WorkflowRun::query()
            ->whereKey($initialLink->child_workflow_run_id)
            ->update([
                'priority' => 2,
                'fairness_key' => 'child',
                'fairness_weight' => 4,
            ]);

        /** @var WorkflowTask $initialChildTask */
        $initialChildTask = WorkflowTask::query()
            ->where('workflow_run_id', $initialLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($initialChildTask->id, 'external-child-worker');
        $this->bridge->complete($initialChildTask->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'retryable child failure',
                'exception_class' => RuntimeException::class,
            ],
        ]);

        /** @var WorkflowLink $retryLink */
        $retryLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->last();

        /** @var WorkflowRun $retryRun */
        $retryRun = WorkflowRun::query()->findOrFail($retryLink->child_workflow_run_id);

        /** @var WorkflowTask $retryTask */
        $retryTask = WorkflowTask::query()
            ->where('workflow_run_id', $retryRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->assertSame(
            [2, 'child', 4],
            [$retryRun->priority, $retryRun->fairness_key, $retryRun->fairness_weight],
        );
        $this->assertSame(
            [2, 'child', 4],
            [$retryTask->priority, $retryTask->fairness_key, $retryTask->fairness_weight],
        );

        $this->bridge->claimStatus($retryTask->id, 'external-child-worker');
        $this->bridge->complete($retryTask->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['continued-child-arg']),
            ],
        ]);

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()
            ->where('workflow_instance_id', $retryRun->workflow_instance_id)
            ->where('run_number', $retryRun->run_number + 1)
            ->firstOrFail();

        /** @var WorkflowTask $continuedTask */
        $continuedTask = WorkflowTask::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->assertSame(
            [2, 'child', 4],
            [$continuedRun->priority, $continuedRun->fairness_key, $continuedRun->fairness_weight],
        );
        $this->assertSame(
            [2, 'child', 4],
            [$continuedTask->priority, $continuedTask->fairness_key, $continuedTask->fairness_weight],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function childRetryInstanceCommands(): iterable
    {
        yield 'signal' => ['signal'];
        yield 'repair' => ['repair'];
        yield 'cancel' => ['cancel'];
        yield 'terminate' => ['terminate'];
    }

    #[DataProvider('childRetryInstanceCommands')]
    public function testChildRetryAfterTheChildContinuedAsNewStaysTheCurrentRun(string $command): void
    {
        // A retrying child that had continued as new: run 1 continued to run
        // 2, run 2 failed, and run 3 is the pending retry of run 2. The retry
        // names its predecessor only through retry_of_child_workflow_run_id.
        $run = $this->createWaitingRun();
        $this->bridge->complete($this->createLeasedTask($run)->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'retry_policy' => [
                    'max_attempts' => 3,
                    'backoff_seconds' => [0],
                ],
            ],
        ]);
        /** @var WorkflowLink $childLink */
        $childLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->sole();
        $first = WorkflowRun::query()->findOrFail($childLink->child_workflow_run_id);
        $firstTask = $this->readyWorkflowTask($first);
        $this->bridge->claimStatus($firstTask->id, 'external-child-worker');
        $this->assertTrue($this->bridge->complete($firstTask->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['continued-child-arg']),
            ],
        ])['completed']);
        /** @var WorkflowRun $continued */
        $continued = WorkflowRun::query()
            ->where('workflow_instance_id', $first->workflow_instance_id)
            ->where('run_number', 2)
            ->sole();
        $continuedTask = $this->readyWorkflowTask($continued);
        $this->bridge->claimStatus($continuedTask->id, 'external-child-worker');
        $this->assertSame('failed', $this->bridge->complete($continuedTask->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'retryable child failure',
                'exception_class' => RuntimeException::class,
            ],
        ])['run_status']);
        /** @var WorkflowRun $retry */
        $retry = WorkflowRun::query()
            ->where('workflow_instance_id', $first->workflow_instance_id)
            ->where('run_number', 3)
            ->sole();
        $this->assertSame(RunStatus::Pending, $retry->status);
        $this->assertSame($continued->id, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $retry->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->sole()
            ->payload['retry_of_child_workflow_run_id'] ?? null);

        $instance = WorkflowInstance::query()->findOrFail($first->workflow_instance_id);
        $this->assertSame($retry->id, $instance->current_run_id);
        $this->assertSame($retry->id, CurrentRunResolver::forInstance($instance)?->id);
        $this->assertSame($retry->id, CurrentRunResolver::forInstance($instance->fresh(), lockForUpdate: true)?->id);

        // Instance commands reach the live retry rather than the failed run.
        $stub = WorkflowStub::load($first->workflow_instance_id);
        $result = match ($command) {
            'signal' => $stub->attemptSignal('nudge'),
            'repair' => $stub->attemptRepair(),
            'cancel' => $stub->attemptCancel('child retry'),
            'terminate' => $stub->attemptTerminate('child retry'),
        };
        $this->assertSame($retry->id, $result->resolvedRunId() ?? $result->runId(), $command);
        $this->assertSame($retry->id, $instance->fresh()->current_run_id);
        $this->assertSame(RunStatus::Failed, $continued->fresh()->status);
    }

    public function testChildWorkflowCompletionCreatesParentResumeTaskWithChildContext(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($childTask->id, 'external-child-worker');

        $completed = $this->bridge->complete($childTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'child_result' => 'ok',
                ]),
            ],
        ]);

        $this->assertTrue($completed['completed']);
        $this->assertSame('completed', $completed['run_status']);

        /** @var WorkflowHistoryEvent $childCompleted */
        $childCompleted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->firstOrFail();

        $this->assertSame(1, $childCompleted->payload['sequence'] ?? null);
        $this->assertSame($link->id, $childCompleted->payload['child_call_id'] ?? null);
        $this->assertSame($link->child_workflow_run_id, $childCompleted->payload['child_workflow_run_id'] ?? null);

        /** @var WorkflowChildCall $childCall */
        $childCall = WorkflowChildCall::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->firstOrFail();

        $this->assertSame(ChildCallStatus::Completed, $childCall->status);

        /** @var WorkflowTask $parentResumeTask */
        $parentResumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->assertSameJsonObject([
            'workflow_wait_kind' => 'child',
            'open_wait_id' => sprintf('child:%s', $link->id),
            'resume_source_kind' => 'child_workflow_run',
            'resume_source_id' => $link->child_workflow_run_id,
            'workflow_history_event_id' => $childCompleted->id,
            'child_call_id' => $link->id,
            'child_workflow_run_id' => $link->child_workflow_run_id,
            'workflow_sequence' => 1,
            'workflow_event_type' => HistoryEventType::ChildRunCompleted->value,
        ], $parentResumeTask->payload);
    }

    public function testChildWorkflowStartPersistsWhenProjectionFailsAfterChildStateIsRecorded(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $this->bindThrowingHistoryProjectionRole();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);
        $this->assertSame(TaskStatus::Completed->value, $task->refresh()->getRawOriginal('status'));

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        $this->assertSame($run->id, $link->parent_workflow_run_id);

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->assertSame(TaskStatus::Ready->value, $childTask->getRawOriginal('status'));

        $this->assertTrue(WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
            ->exists());
        $this->assertTrue(WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildRunStarted->value)
            ->exists());
    }

    public function testChildWorkflowCompletionPersistsParentResumeWhenChildProjectionFails(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $link->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($childTask->id, 'external-child-worker');
        $this->bindThrowingHistoryProjectionRole();

        $completed = $this->bridge->complete($childTask->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'child_result' => 'ok',
                ]),
            ],
        ]);

        $this->assertTrue($completed['completed']);
        $this->assertSame('completed', $completed['run_status']);

        /** @var WorkflowHistoryEvent $childCompleted */
        $childCompleted = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->firstOrFail();

        $this->assertSame($childCompleted->payload['output'] ?? null, $childCompleted->payload['result'] ?? null);
        $this->assertSame(CodecRegistry::defaultCodec(), $childCompleted->payload['payload_codec'] ?? null);

        /** @var WorkflowTask $parentResumeTask */
        $parentResumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->assertSameJsonObject([
            'workflow_wait_kind' => 'child',
            'open_wait_id' => sprintf('child:%s', $link->id),
            'resume_source_kind' => 'child_workflow_run',
            'resume_source_id' => $link->child_workflow_run_id,
            'workflow_history_event_id' => $childCompleted->id,
            'child_call_id' => $link->id,
            'child_workflow_run_id' => $link->child_workflow_run_id,
            'workflow_sequence' => 1,
            'workflow_event_type' => HistoryEventType::ChildRunCompleted->value,
        ], $parentResumeTask->payload);
    }

    public function testCompleteStartsChildWorkflowDefaultsToAbandonPolicy(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
            ],
        ]);

        $this->assertTrue($result['completed']);

        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->first();

        $this->assertNotNull($link);
        $this->assertSame('abandon', $link->parent_close_policy);

        $scheduledEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
            ->first();

        $this->assertNotNull($scheduledEvent);
        $this->assertSame('abandon', $scheduledEvent->payload['parent_close_policy']);
    }

    public function testCompleteContinuesAsNew(): void
    {
        $run = $this->createWaitingRun();
        foreach ([
            'remove_me' => 'legacy',
            'tenant' => 'acme',
        ] as $key => $value) {
            $memo = new WorkflowMemo([
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'key' => $key,
                'upserted_at_sequence' => 0,
                'inherited_from_parent' => false,
            ]);
            $memo->setValue($value);
            $memo->save();
        }
        $now = now();
        $executionDeadline = $now->copy()
            ->addMinutes(10);
        $run->forceFill([
            'run_timeout_seconds' => 90,
            'execution_deadline_at' => $executionDeadline,
            'run_deadline_at' => $now->copy()
                ->addSeconds(15),
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'upsert_memo',
                'entries' => MemoPayload::envelope([
                    'remove_me' => null,
                    'stage' => 'continued',
                ]),
            ],
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['new-args']),
                'workflow_type' => 'next-workflow-type',
                'queue' => 'next-workers',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('completed', $result['run_status']);

        $run->refresh();
        $this->assertSame(RunStatus::Completed, $run->status);
        $this->assertSame('continued', $run->closed_reason);

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);

        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->first();

        $this->assertNotNull($link);

        $continuedRun = WorkflowRun::query()->find($link->child_workflow_run_id);
        $this->assertNotNull($continuedRun);
        $this->assertSame(RunStatus::Pending, $continuedRun->status);
        $this->assertSame($run->run_number + 1, $continuedRun->run_number);
        $this->assertSame($run->workflow_instance_id, $continuedRun->workflow_instance_id);
        $this->assertSame('next-workflow-type', $continuedRun->workflow_type);
        $this->assertSame('next-workers', $continuedRun->queue);
        $this->assertSame(90, $continuedRun->run_timeout_seconds);
        $this->assertTrue($continuedRun->execution_deadline_at->equalTo($executionDeadline));
        $this->assertTrue($continuedRun->run_deadline_at->greaterThan($run->run_deadline_at));
        $this->assertSame([
            'stage' => 'continued',
            'tenant' => 'acme',
        ], $continuedRun->typedMemos());

        $continuedTask = WorkflowTask::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->first();

        $this->assertNotNull($continuedTask);
        $this->assertSame(TaskStatus::Ready, $continuedTask->status);

        $continuedEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowContinuedAsNew->value)
            ->first();

        $this->assertNotNull($continuedEvent);
        $this->assertSame($continuedRun->id, $continuedEvent->payload['continued_to_run_id']);

        $memoEvent = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::MemoUpserted->value)
            ->sole();

        $this->assertSame(1, $memoEvent->payload['sequence']);
        $this->assertSame([
            'remove_me' => null,
            'stage' => 'continued',
        ], MemoPayload::decodeEntries($memoEvent->payload['entries']));
    }

    public function testContinueAsNewMovesPendingStreamMessagesToTheContinuedRun(): void
    {
        $run = $this->createWaitingRun();
        $service = new \Workflow\V2\Support\MessageService();
        $service->sendMessage(
            $run,
            \Workflow\V2\Enums\MessageChannel::WorkflowMessage,
            $run->workflow_instance_id,
            'pending-at-continue',
            'chat',
        );
        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['next']),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $continuedRunId = WorkflowRun::query()
            ->where('workflow_instance_id', $run->workflow_instance_id)
            ->where('run_number', $run->run_number + 1)
            ->value('id');
        $this->assertIsString($continuedRunId);
        $message = \Workflow\V2\Models\WorkflowMessage::query()
            ->where('payload_reference', 'pending-at-continue')
            ->where('direction', \Workflow\V2\Enums\MessageDirection::Inbound->value)
            ->sole();
        // Pending stream messages move to the continued run (#1018).
        $this->assertSame($continuedRunId, $message->workflow_run_id);
        $this->assertSame(\Workflow\V2\Enums\MessageConsumeState::Pending, $message->consume_state);
    }

    public function testContinueAsNewTransfersInstanceUpdatesAndFailsOnlyRunUpdates(): void
    {
        $run = $this->createWaitingRun();
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $recordUpdate = static function (string $scope, string $name) use ($run, $instance): array {
            $command = WorkflowCommand::record($instance, $run, [
                'command_type' => 'update',
                'target_scope' => $scope,
                'status' => 'accepted',
                'payload_codec' => 'avro',
                'payload' => Serializer::serializeWithCodec('avro', [
                    'name' => $name,
                    'arguments' => [true],
                ]),
                'accepted_at' => now(),
            ]);

            /** @var WorkflowUpdate $update */
            $update = WorkflowUpdate::query()->create([
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'target_scope' => $scope,
                'requested_workflow_run_id' => $command->requestedRunId(),
                'resolved_workflow_run_id' => $command->resolvedRunId(),
                'update_name' => $name,
                'status' => 'accepted',
                'arguments' => Serializer::serializeWithCodec('avro', [true]),
                'payload_codec' => 'avro',
                'command_sequence' => $command->command_sequence,
                'accepted_at' => now(),
            ]);

            WorkflowHistoryEvent::record($run, HistoryEventType::UpdateAccepted, [
                'workflow_command_id' => $command->id,
                'update_id' => $update->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'update_name' => $name,
                'arguments' => $update->arguments,
            ], null, $command);

            return [$command, $update];
        };

        [$instanceCommand, $instanceUpdate] = $recordUpdate('instance', 'instance-update');
        [$runCommand, $runUpdate] = $recordUpdate('run', 'run-update');

        $task = $this->createLeasedTask($run);
        $result = $this->bridge->complete($task->id, [[
            'type' => 'continue_as_new',
        ]]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->firstOrFail();
        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        $instanceUpdate->refresh();
        $instanceCommand->refresh();
        $runUpdate->refresh();
        $runCommand->refresh();

        $this->assertSame($continuedRun->id, $instanceUpdate->workflow_run_id);
        $this->assertSame($continuedRun->id, $instanceUpdate->resolved_workflow_run_id);
        $this->assertSame('accepted', $instanceUpdate->status->value);
        $this->assertNull($instanceUpdate->failure_id);
        $this->assertSame($continuedRun->id, $instanceCommand->workflow_run_id);
        $this->assertSame($continuedRun->id, $instanceCommand->resolved_workflow_run_id);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('event_type', HistoryEventType::UpdateAccepted->value)
            ->where('workflow_command_id', $instanceCommand->id)
            ->count());
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::UpdateCompleted->value)
            ->where('workflow_command_id', $instanceCommand->id)
            ->count());

        $this->assertSame($run->id, $runUpdate->workflow_run_id);
        $this->assertSame('failed', $runUpdate->status->value);
        $this->assertSame('update_failed', $runUpdate->outcome->value);
        $this->assertNotNull($runUpdate->failure_id);
        $this->assertSame($run->id, $runCommand->workflow_run_id);
        $this->assertSame('update_failed', $runCommand->outcome->value);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::UpdateCompleted->value)
            ->where('workflow_command_id', $runCommand->id)
            ->where('payload->terminal_reason', 'continued')
            ->count());
    }

    public function testCompleteContinueAsNewIgnoresPayloadCodecWhenArgumentsAreInherited(): void
    {
        $run = $this->createWaitingRun();
        $inheritedArguments = Serializer::serializeWithCodec('avro', ['Taylor']);
        $run->forceFill([
            'payload_codec' => 'avro',
            'arguments' => $inheritedArguments,
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'continue_as_new',
                'payload_codec' => 'avro',
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->firstOrFail();

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        $this->assertSame('avro', $continuedRun->payload_codec);
        $this->assertSame($inheritedArguments, $continuedRun->arguments);
        $this->assertSame(['Taylor'], $continuedRun->workflowArguments());
    }

    public function testCompleteContinueAsNewRejectsUnknownPayloadCodec(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['Avery']),
                'payload_codec' => 'not-a-codec',
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);

        $run->refresh();
        $task->refresh();

        $this->assertSame(RunStatus::Waiting, $run->status);
        $this->assertSame(TaskStatus::Leased, $task->status);
        $this->assertSame(0, WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->count());
    }

    public function testCompleteContinueAsNewUsesPayloadCodecWithReplacementArguments(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', ['Taylor']),
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $replacementArguments = Serializer::serializeWithCodec('avro', ['Avery']);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => $replacementArguments,
                'payload_codec' => 'avro',
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->firstOrFail();

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        $this->assertSame('avro', $continuedRun->payload_codec);
        $this->assertSame($replacementArguments, $continuedRun->arguments);
        $this->assertSame(['Avery'], $continuedRun->workflowArguments());
    }

    public function testCompleteContinueAsNewPreservesArgumentsEnvelopeCodec(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'payload_codec' => 'avro',
        ])->save();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $codec = 'avro';
        $replacementArguments = Serializer::serializeWithCodec($codec, ['Avery']);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => [
                    'codec' => $codec,
                    'blob' => $replacementArguments,
                ],
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->firstOrFail();

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);

        $this->assertSame($codec, $continuedRun->payload_codec);
        $this->assertSame($replacementArguments, $continuedRun->arguments);
        $this->assertSame(['Avery'], $continuedRun->workflowArguments());
    }

    public function testCompleteWithMultipleNonTerminalCommands(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'activity-a',
            ],
            [
                'type' => 'schedule_activity',
                'activity_type' => 'activity-b',
            ],
            [
                'type' => 'start_timer',
                'delay_seconds' => 60,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('waiting', $result['run_status']);

        $activityExecutions = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->get();

        $this->assertCount(2, $activityExecutions);

        $activityTasks = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->get();

        $this->assertCount(2, $activityTasks);

        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->first();

        $this->assertNotNull($timerTask);
    }

    public function testCompletePreservesParallelMetadataAcrossActivityChildAndTimerHistory(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);
        $commands = [];
        foreach ([
            ['schedule_activity', 'activity_type', 'activity-a'],
            ['start_child_workflow', 'workflow_type', 'child-a'],
            ['start_timer', 'delay_seconds', 0],
        ] as $index => [$type, $field, $value]) {
            $entry = [
                'parallel_group_id' => 'parallel-calls:1:3',
                'parallel_group_kind' => 'mixed',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 3,
                'parallel_group_index' => $index,
            ];
            $commands[] = [
                'type' => $type,
                $field => $value,
                ...$entry,
                'parallel_group_path' => [$entry],
            ];
        }

        $result = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed']);
        $events = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->whereIn('event_type', [
                HistoryEventType::ActivityScheduled->value,
                HistoryEventType::ChildWorkflowScheduled->value,
                HistoryEventType::TimerScheduled->value,
            ])
            ->orderBy('sequence')
            ->get();
        $this->assertSame([0, 1, 2], $events->pluck('payload')->map(
            static fn (array $payload): mixed => $payload['parallel_group_index'] ?? null,
        )->all());
        $this->assertSame(
            ['parallel-calls:1:3', 'parallel-calls:1:3', 'parallel-calls:1:3'],
            $events->pluck('payload')
                ->map(
                    static fn (array $payload): mixed => $payload['parallel_group_path'][0]['parallel_group_id'] ?? null
                )->all(),
        );

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();
        $this->assertSame('parallel-calls:1:3', $link->parallel_group_path[0]['parallel_group_id']);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->firstOrFail();
        Queue::fake();
        (new RunTimerTask($timerTask->id))->handle();
        $fired = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerFired->value)
            ->firstOrFail();
        $this->assertSame('parallel-calls:1:3', $fired->payload['parallel_group_id']);

        $waits = \Workflow\V2\Support\RunWaitView::forRun($run->fresh());
        $timerWait = collect($waits)
            ->firstWhere('kind', 'timer');
        $this->assertSame('parallel-calls:1:3', $timerWait['parallel_group_id'] ?? null);
        $this->assertSame(2, $timerWait['parallel_group_index'] ?? null);
    }

    public function testParallelTimerGroupWakesWorkflowOnlyAfterEveryTimerFires(): void
    {
        Queue::fake();

        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $commands = [];

        foreach ([0, 1] as $index) {
            $entry = [
                'parallel_group_id' => 'parallel-timers:1:2',
                'parallel_group_kind' => 'timer',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 2,
                'parallel_group_index' => $index,
            ];
            $commands[] = [
                'type' => 'start_timer',
                'delay_seconds' => 0,
                ...$entry,
                'parallel_group_path' => [$entry],
            ];
        }

        $result = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed']);
        $this->assertCount(2, $result['created_task_ids']);

        /** @var WorkflowTask $secondTimerTask */
        $secondTimerTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][1]);
        $this->app->call([new RunTimerTask($secondTimerTask->id), 'handle']);

        $this->assertSame(0, $this->readyWorkflowTaskCount($run));

        /** @var WorkflowTask $firstTimerTask */
        $firstTimerTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][0]);
        $this->app->call([new RunTimerTask($firstTimerTask->id), 'handle']);

        $this->assertSame(1, $this->readyWorkflowTaskCount($run));
        $this->assertSame([2, 1], WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerFired->value)
            ->orderBy('sequence')
            ->get()
            ->pluck('payload')
            ->map(static fn (array $payload): mixed => $payload['sequence'] ?? null)
            ->all());

        $this->app->call([new RunTimerTask($secondTimerTask->id), 'handle']);

        $this->assertSame(1, $this->readyWorkflowTaskCount($run));
    }

    public function testSelectionGroupCommitsTimerWinnerAndPreservesActivityCompletion(): void
    {
        $this->assertSelectionWinnerIsStable(true);
    }

    public function testSelectionGroupCommitsActivityWinnerAndPreservesTimerCompletion(): void
    {
        $this->assertSelectionWinnerIsStable(false);
    }

    public function testRuntimeProducedSelectionHistoryMatchesCanonicalConformanceFixture(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-08-27T08:00:00.000000Z');
        $ulidAlphabet = str_split('0123456789ABCDEFGHJKMNPQRSTVWXYZ');
        $ulidCounter = 0;
        Str::createUlidsUsing(static function () use (&$ulidCounter, $ulidAlphabet): Ulid {
            $ulid = new Ulid(str_pad('01J', 24, '0')
                . $ulidAlphabet[intdiv($ulidCounter, 32)]
                . $ulidAlphabet[$ulidCounter % 32]);
            ++$ulidCounter;

            return $ulid;
        });

        try {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $commands = [];
            foreach (['slow', 'fast'] as $index => $key) {
                $entry = [
                    'parallel_group_id' => 'select-calls:1:2',
                    'parallel_group_kind' => 'activity',
                    'parallel_group_mode' => 'select',
                    'parallel_group_base_sequence' => 1,
                    'parallel_group_size' => 2,
                    'parallel_group_index' => $index,
                    'selection_member_key' => $key,
                    'selection_member_index' => $index,
                    'selection_member_base_sequence' => $index + 1,
                    'selection_member_size' => 1,
                    'selection_member_kind' => 'activity',
                ];
                $commands[] = [
                    'type' => 'schedule_activity',
                    'activity_type' => "{$key}-activity",
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ];
            }

            $scheduled = $this->bridge->complete($task->id, $commands);
            $this->assertTrue($scheduled['completed']);
            $activityBridge = $this->app->make(ActivityTaskBridge::class);
            $this->completeActivityForSequence($activityBridge, $run, 2, 'winner-value');
            $this->completeActivityForSequence($activityBridge, $run, 1, 'loser-value');

            $reloadedRun = WorkflowRun::query()->findOrFail($run->id);
            $history = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $reloadedRun->id)
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): array => [
                    'id' => $event->id,
                    'sequence' => $event->sequence,
                    'event_type' => $event->event_type->value,
                    'payload' => $event->payload,
                ])
                ->all();
            $fixture = self::canonicalSelectionFixtureProjection([
                'fixture_schema' => 'durable-workflow.selection-runtime-history/v1',
                'source' => [
                    'runtime' => 'workflow-php',
                    'producer' => DefaultWorkflowTaskBridge::class,
                    'worker_protocol_version' => '1.19',
                    'exported_columns' => ['id', 'sequence', 'event_type', 'payload'],
                ],
                'history' => $history,
                'expected' => [
                    'winner' => 'fast',
                    'winner_value' => 'winner-value',
                    'slow' => 'loser-value',
                ],
            ]);
            $canonicalJson = json_encode(
                $fixture,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . PHP_EOL;
            $fixturePath = dirname(__DIR__, 3)
                . '/resources/conformance/suite-v47/fixtures/durable-selection-runtime-history.json';
            if (! is_file($fixturePath)) {
                $this->fail('The canonical durable selection fixture has not been created.');
            }

            $this->assertSame((string) file_get_contents($fixturePath), $canonicalJson);

            $corpusPath = dirname(__DIR__, 2)
                . '/Fixtures/V2/ReplayRegression/durable-selection-recorded-winner.json';
            $corpus = json_decode((string) file_get_contents($corpusPath), true, flags: JSON_THROW_ON_ERROR);
            $corpusHistory = $corpus['history'] ?? null;
            $this->assertIsArray($corpusHistory);
            $this->assertSame([
                'ActivityScheduled',
                'ActivityScheduled',
                'ActivityCompleted',
                'SelectionResolved',
                'ActivityCompleted',
            ], array_column($corpusHistory, 'event_type'));

            $runtimeHistoryById = collect($history)
                ->keyBy('id');
            foreach ($corpusHistory as $corpusEvent) {
                $runtimeEvent = $runtimeHistoryById->get($corpusEvent['id'] ?? null);
                $this->assertIsArray($runtimeEvent);
                $this->assertSame($corpusEvent['sequence'], $runtimeEvent['sequence']);
                $this->assertSame($corpusEvent['event_type'], $runtimeEvent['event_type']);
                $this->assertEquals(
                    $corpusEvent['payload'],
                    array_intersect_key($runtimeEvent['payload'], $corpusEvent['payload']),
                    'Replay corpus selection history must remain a projection of runtime-persisted rows.',
                );
            }
        } finally {
            Str::createUlidsNormally();
            Carbon::setTestNow();
        }
    }

    public function testSignalDeadlineCanWinAServiceModeSelection(): void
    {
        $this->assertImmediateWaitDeadlineWinsSelection('open_signal_wait', [
            'signal_name' => 'resolved',
            'timeout_seconds' => 0,
        ], 'signal');
    }

    public function testConditionDeadlineCanWinAServiceModeSelection(): void
    {
        $this->assertImmediateWaitDeadlineWinsSelection('open_condition_wait', [
            'condition_key' => 'ready',
            'timeout_seconds' => 0,
        ], 'condition');
    }

    public function testPersistedSelectionPathRejectsMissingOrWrongMemberKind(): void
    {
        foreach ([null, 'timer'] as $memberKind) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $entry = $this->selectionCancellationEntry('work', 0, 1);
            if ($memberKind === null) {
                unset($entry['selection_member_kind']);
            } else {
                $entry['selection_member_kind'] = $memberKind;
            }
            $resolution = WorkflowHistoryEvent::record($run, HistoryEventType::ActivityCompleted, [
                'activity_execution_id' => 'persisted-activity-1',
                'activity_type' => 'lookup',
                'sequence' => 1,
                'result' => Serializer::serialize('completed'),
                'payload_codec' => 'avro',
                ...$entry,
                'parallel_group_path' => [$entry],
            ], $task);
            $reloaded = WorkflowHistoryEvent::query()->findOrFail($resolution->id);

            try {
                ParallelChildGroup::claimSelectionWinner(
                    $run->fresh(['historyEvents']),
                    $reloaded->payload['parallel_group_path'],
                    'activity',
                    $reloaded,
                );
                $this->fail('Malformed persisted selection member kind was accepted.');
            } catch (HistoryEventShapeMismatchException $exception) {
                $this->assertStringContainsString('selection_member_kind', $exception->getMessage());
            }
        }
    }

    public function testSelectionCancellationClosesUnboundedSignalAndConditionWaits(): void
    {
        Queue::fake();
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);

        foreach ([
            ['signal', HistoryEventType::SignalWaitOpened, 'signal_wait_id', 'signal-wait-1'],
            ['condition', HistoryEventType::ConditionWaitOpened, 'condition_wait_id', 'condition-wait-2'],
        ] as $index => [$kind, $eventType, $waitIdField, $waitId]) {
            $memberBase = $index + 1;
            $entry = [
                'parallel_group_id' => 'select-calls:1:3',
                'parallel_group_kind' => 'mixed',
                'parallel_group_mode' => 'select',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 3,
                'parallel_group_index' => $index,
                'selection_member_key' => $kind,
                'selection_member_index' => $index,
                'selection_member_base_sequence' => $memberBase,
                'selection_member_size' => 1,
            ];
            WorkflowHistoryEvent::record($run, $eventType, [
                $waitIdField => $waitId,
                ...($kind === 'signal' ? [
                    'signal_name' => 'resolved',
                ] : [
                    'condition_key' => 'ready',
                ]),
                'sequence' => $memberBase,
                ...$entry,
                'parallel_group_path' => [$entry],
            ], $task);
        }

        WorkflowHistoryEvent::record($run, HistoryEventType::SelectionResolved, [
            'selection_group_id' => 'select-calls:1:3',
            'selection_group_base_sequence' => 1,
            'selection_group_size' => 3,
            'member_key' => 'deadline',
            'member_index' => 2,
            'member_base_sequence' => 3,
            'member_size' => 1,
            'operation_kind' => 'timer',
            'operation_identity' => 'timer-3',
            'outcome' => 'completed',
        ], $task);

        $commands = [];
        foreach ([['signal', 0, 1], ['condition', 1, 2]] as [$kind, $index, $memberBase]) {
            $commands[] = [
                'type' => 'cancel_selection_operation',
                'selection_group_id' => 'select-calls:1:3',
                'member_key' => $kind,
                'member_index' => $index,
                'member_base_sequence' => $memberBase,
                'member_size' => 1,
                'operation_kind' => $kind,
                'operation_identity' => "{$kind}-wait-{$memberBase}",
            ];
        }

        $result = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed']);
        $this->assertSame('cancelled', SignalWaits::forRun($run->fresh(['historyEvents']))[0]['status']);
        $this->assertSame(
            'selection_cancelled',
            SignalWaits::forRun($run->fresh(['historyEvents']))[0]['source_status'],
        );
        $this->assertSame('cancelled', ConditionWaits::forRun($run->fresh(['historyEvents']))[0]['status']);
        $this->assertSame(
            'selection_cancelled',
            ConditionWaits::forRun($run->fresh(['historyEvents']))[0]['source_status'],
        );
    }

    public function testSelectionCancellationRejectsUntrustedKindAndIdentityClaims(): void
    {
        Queue::fake();

        foreach ([
            ['signal', 'activity-execution-1'],
            ['activity', 'forged-activity-execution'],
        ] as [$claimedKind, $claimedIdentity]) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $entry = $this->selectionCancellationEntry('work', 0, 1);
            WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
                'activity_execution_id' => 'activity-execution-1',
                'activity_type' => 'lookup',
                'sequence' => 1,
                ...$entry,
                'parallel_group_path' => [$entry],
            ], $task);
            $this->recordSelectionDeadlineWinner($run, $task);

            $result = $this->bridge->complete($task->id, [[
                'type' => 'cancel_selection_operation',
                'selection_group_id' => 'select-calls:1:2',
                'member_key' => 'work',
                'member_index' => 0,
                'member_base_sequence' => 1,
                'member_size' => 1,
                'operation_kind' => $claimedKind,
                'operation_identity' => $claimedIdentity,
            ]]);

            $this->assertFalse($result['completed']);
            $this->assertSame('invalid_commands', $result['reason']);
            $this->assertDatabaseMissing('workflow_history_events', [
                'workflow_run_id' => $run->id,
                'event_type' => HistoryEventType::SelectionOperationCancelled->value,
            ]);
        }
    }

    public function testTerminalSelectionMembersCannotBeRelabelledAsCancelled(): void
    {
        Queue::fake();

        foreach (['activity', 'signal', 'condition'] as $kind) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $entry = $this->selectionCancellationEntry('work', 0, 1);
            $identity = "{$kind}-identity-1";

            if ($kind === 'activity') {
                WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
                    'activity_execution_id' => $identity,
                    'activity_type' => 'lookup',
                    'sequence' => 1,
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ], $task);
            } elseif ($kind === 'signal') {
                WorkflowHistoryEvent::record($run, HistoryEventType::SignalWaitOpened, [
                    'signal_wait_id' => $identity,
                    'signal_name' => 'resolved',
                    'sequence' => 1,
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ], $task);
            } else {
                WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitOpened, [
                    'condition_wait_id' => $identity,
                    'condition_key' => 'ready',
                    'sequence' => 1,
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ], $task);
            }

            $this->recordSelectionDeadlineWinner($run, $task);

            if ($kind === 'activity') {
                WorkflowHistoryEvent::record($run, HistoryEventType::ActivityCompleted, [
                    'activity_execution_id' => $identity,
                    'activity_type' => 'lookup',
                    'sequence' => 1,
                    'result' => Serializer::serialize('completed-first'),
                    'payload_codec' => 'avro',
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ], $task);
            } elseif ($kind === 'signal') {
                WorkflowHistoryEvent::record($run, HistoryEventType::SignalReceived, [
                    'signal_wait_id' => $identity,
                    'signal_name' => 'resolved',
                ], $task);
            } else {
                WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitSatisfied, [
                    'condition_wait_id' => $identity,
                    'condition_key' => 'ready',
                    'sequence' => 1,
                ], $task);
            }

            $result = $this->bridge->complete($task->id, [[
                'type' => 'cancel_selection_operation',
                'selection_group_id' => 'select-calls:1:2',
                'member_key' => 'work',
                'member_index' => 0,
                'member_base_sequence' => 1,
                'member_size' => 1,
                'operation_kind' => $kind,
                'operation_identity' => $identity,
            ]]);

            $this->assertTrue($result['completed']);
            $this->assertDatabaseMissing('workflow_history_events', [
                'workflow_run_id' => $run->id,
                'event_type' => HistoryEventType::SelectionOperationCancelled->value,
            ]);
        }
    }

    public function testNestedSelectionCancellationUsesDurableGroupAuthority(): void
    {
        Queue::fake();
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);

        foreach ([
            ['signal', HistoryEventType::SignalWaitOpened, 'signal_wait_id', 'signal-wait-1'],
            ['condition', HistoryEventType::ConditionWaitOpened, 'condition_wait_id', 'condition-wait-2'],
        ] as $index => [$kind, $eventType, $identityField, $identity]) {
            $outer = $this->selectionCancellationEntry('nested', 0, 1, 2, $index, 3);
            $inner = [
                'parallel_group_id' => 'parallel-calls:1:2',
                'parallel_group_kind' => 'mixed',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 2,
                'parallel_group_index' => $index,
            ];
            WorkflowHistoryEvent::record($run, $eventType, [
                $identityField => $identity,
                ...($kind === 'signal' ? [
                    'signal_name' => 'resolved',
                ] : [
                    'condition_key' => 'ready',
                ]),
                'sequence' => $index + 1,
                ...$inner,
                'parallel_group_path' => [$outer, $inner],
            ], $task);
        }
        $this->recordSelectionDeadlineWinner($run, $task, 3, 3);

        $result = $this->bridge->complete($task->id, [[
            'type' => 'cancel_selection_operation',
            'selection_group_id' => 'select-calls:1:3',
            'member_key' => 'nested',
            'member_index' => 0,
            'member_base_sequence' => 1,
            'member_size' => 2,
            'operation_kind' => 'group',
            'operation_identity' => 'group:1:2',
        ]]);

        $this->assertTrue($result['completed']);
        $marker = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionOperationCancelled->value)
            ->sole();
        $this->assertSame('group', $marker->payload['operation_kind']);
        $this->assertSame('group:1:2', $marker->payload['operation_identity']);
        $this->assertSame('cancelled', SignalWaits::forRun($run->fresh(['historyEvents']))[0]['status']);
        $this->assertSame('cancelled', ConditionWaits::forRun($run->fresh(['historyEvents']))[0]['status']);
    }

    public function testNestedFailureBeforeCancellationPreservesTheFailureAndPendingSibling(): void
    {
        Queue::fake();
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $commands = [];

        for ($offset = 0; $offset < 2; ++$offset) {
            $outer = [
                'parallel_group_id' => 'select-calls:1:3',
                'parallel_group_kind' => 'mixed',
                'parallel_group_mode' => 'select',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 3,
                'parallel_group_index' => $offset,
                'selection_member_key' => 'nested',
                'selection_member_index' => 0,
                'selection_member_base_sequence' => 1,
                'selection_member_size' => 2,
                'selection_member_kind' => 'group',
            ];
            $inner = [
                'parallel_group_id' => 'parallel-activities:1:2',
                'parallel_group_kind' => 'activity',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 2,
                'parallel_group_index' => $offset,
            ];
            $commands[] = [
                'type' => 'schedule_activity',
                'activity_type' => "nested-{$offset}",
                ...$inner,
                'parallel_group_path' => [$outer, $inner],
            ];
        }

        $deadline = [
            'parallel_group_id' => 'select-calls:1:3',
            'parallel_group_kind' => 'mixed',
            'parallel_group_mode' => 'select',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => 3,
            'parallel_group_index' => 2,
            'selection_member_key' => 'deadline',
            'selection_member_index' => 1,
            'selection_member_base_sequence' => 3,
            'selection_member_size' => 1,
            'selection_member_kind' => 'timer',
        ];
        $commands[] = [
            'type' => 'start_timer',
            'delay_seconds' => 0,
            ...$deadline,
            'parallel_group_path' => [$deadline],
        ];

        $scheduled = $this->bridge->complete($task->id, $commands);
        $this->assertTrue($scheduled['completed']);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->firstOrFail();
        $this->app->call([new RunTimerTask($timerTask->id), 'handle']);

        /** @var ActivityExecution $laterExecution */
        $laterExecution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 2)
            ->sole();
        /** @var WorkflowTask $laterActivityTask */
        $laterActivityTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->get()
            ->first(static fn (WorkflowTask $candidate): bool =>
                ($candidate->payload['activity_execution_id'] ?? null) === $laterExecution->id);
        $activityBridge = $this->app->make(ActivityTaskBridge::class);
        $claim = $activityBridge->claim($laterActivityTask->id, 'selection-failure-worker');
        $this->assertNotNull($claim);
        $failure = $activityBridge->fail($claim['activity_attempt_id'], new RuntimeException('nested later failure'));
        $this->assertTrue($failure['recorded']);

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();
        $this->assertNotNull($this->bridge->claim($resumeTask->id, 'selection-worker'));
        $cancelled = $this->bridge->complete($resumeTask->id, [[
            'type' => 'cancel_selection_operation',
            'selection_group_id' => 'select-calls:1:3',
            'member_key' => 'nested',
            'member_index' => 0,
            'member_base_sequence' => 1,
            'member_size' => 2,
            'operation_kind' => 'group',
            'operation_identity' => 'group:1:2',
        ]]);

        $this->assertTrue($cancelled['completed']);
        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => HistoryEventType::SelectionOperationCancelled->value,
        ]);
        $this->assertDatabaseHas('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => HistoryEventType::ActivityFailed->value,
        ]);
        $this->assertSame(ActivityStatus::Pending, ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->sole()
            ->status);

        $expectedFailure = [
            'exception' => RuntimeException::class,
            'message' => 'nested later failure',
        ];
        $this->assertSame($expectedFailure, $this->replayNestedSelectionFailure($run));

        /** @var WorkflowTask $embeddedReplayTask */
        $embeddedReplayTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);
        $executed = $this->bridge->execute($embeddedReplayTask->id);
        $replayedRun = $run->fresh();

        $this->assertTrue($executed['executed']);
        $this->assertSame(RunStatus::Completed, $replayedRun->status);
        $this->assertIsString($replayedRun->output);
        $this->assertSame(
            $expectedFailure,
            Serializer::unserializeWithCodec($replayedRun->output_payload_codec, $replayedRun->output),
        );
    }

    public function testLaterNestedFailureDoesNotWakeAParentThatAlreadyHandledTheWinner(): void
    {
        Queue::fake();
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $commands = [];

        for ($offset = 0; $offset < 2; ++$offset) {
            $outer = [
                'parallel_group_id' => 'select-calls:1:3',
                'parallel_group_kind' => 'mixed',
                'parallel_group_mode' => 'select',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 3,
                'parallel_group_index' => $offset,
                'selection_member_key' => 'nested',
                'selection_member_index' => 0,
                'selection_member_base_sequence' => 1,
                'selection_member_size' => 2,
                'selection_member_kind' => 'group',
            ];
            $inner = [
                'parallel_group_id' => 'parallel-activities:1:2',
                'parallel_group_kind' => 'activity',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 2,
                'parallel_group_index' => $offset,
            ];
            $commands[] = [
                'type' => 'schedule_activity',
                'activity_type' => "nested-{$offset}",
                ...$inner,
                'parallel_group_path' => [$outer, $inner],
            ];
        }

        $deadline = [
            'parallel_group_id' => 'select-calls:1:3',
            'parallel_group_kind' => 'mixed',
            'parallel_group_mode' => 'select',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => 3,
            'parallel_group_index' => 2,
            'selection_member_key' => 'deadline',
            'selection_member_index' => 1,
            'selection_member_base_sequence' => 3,
            'selection_member_size' => 1,
            'selection_member_kind' => 'timer',
        ];
        $commands[] = [
            'type' => 'start_timer',
            'delay_seconds' => 60,
            ...$deadline,
            'parallel_group_path' => [$deadline],
        ];

        $scheduled = $this->bridge->complete($task->id, $commands);
        $this->assertTrue($scheduled['completed']);

        $activityBridge = $this->app->make(ActivityTaskBridge::class);
        $failActivity = function (int $sequence, string $message) use ($activityBridge, $run): void {
            /** @var ActivityExecution $execution */
            $execution = ActivityExecution::query()
                ->where('workflow_run_id', $run->id)
                ->where('sequence', $sequence)
                ->sole();
            /** @var WorkflowTask $activityTask */
            $activityTask = WorkflowTask::query()
                ->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Activity->value)
                ->get()
                ->sole(static fn (WorkflowTask $candidate): bool =>
                    ($candidate->payload['activity_execution_id'] ?? null) === $execution->id);
            $claim = $activityBridge->claim($activityTask->id, "nested-failure-worker-{$sequence}");

            $this->assertNotNull($claim);
            $failed = $activityBridge->fail($claim['activity_attempt_id'], new RuntimeException($message));
            $this->assertTrue($failed['recorded']);
        };

        $failActivity(2, 'nested authoritative failure');

        $winner = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)
            ->sole();
        $this->assertSame('nested', $winner->payload['member_key']);
        $this->assertSame('failed', $winner->payload['outcome']);
        $this->assertSame(1, $this->readyWorkflowTaskCount($run));

        /** @var WorkflowTask $resumeTask */
        $resumeTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $this->assertNotNull($this->bridge->claim($resumeTask->id, 'nested-selection-worker'));
        $completed = $this->bridge->complete($resumeTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize('nested failure handled'),
        ]]);

        $this->assertTrue($completed['completed']);
        $this->assertSame(RunStatus::Completed, $run->fresh()->status);
        $this->assertSame(0, $this->readyWorkflowTaskCount($run));

        // The close settled the still-open sibling (#1117): it is cancelled,
        // so a late worker cannot claim it and append to the closed run.
        /** @var ActivityExecution $lateSibling */
        $lateSibling = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 1)
            ->sole();
        $this->assertSame(ActivityStatus::Cancelled, $lateSibling->status);
        $lateSiblingTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->get()
            ->sole(static fn (WorkflowTask $candidate): bool =>
                ($candidate->payload['activity_execution_id'] ?? null) === $lateSibling->id);
        $this->assertNull($activityBridge->claim($lateSiblingTask->id, 'nested-failure-worker-1'));
        $this->assertSame(HistoryEventType::WorkflowCompleted, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->orderByDesc('sequence')
            ->firstOrFail()
            ->event_type);

        $persistedWinner = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)
            ->sole();
        $this->assertSame($winner->id, $persistedWinner->id);
        $this->assertSame($winner->payload['resolution_event_id'], $persistedWinner->payload['resolution_event_id']);
        $this->assertSame(0, WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->count());

        /** @var WorkflowHistoryEvent $authoritativeFailure */
        $authoritativeFailure = WorkflowHistoryEvent::query()
            ->findOrFail($persistedWinner->payload['resolution_event_id']);
        $this->assertSame(HistoryEventType::ActivityFailed, $authoritativeFailure->event_type);
        $this->assertSame(2, $authoritativeFailure->payload['sequence']);
        $this->assertSame(RuntimeException::class, $authoritativeFailure->payload['exception_class']);
        $this->assertSame('nested authoritative failure', $authoritativeFailure->payload['message']);

        $this->assertSame([
            'exception' => RuntimeException::class,
            'message' => 'nested authoritative failure',
        ], $this->replayNestedSelectionFailure($run));
    }

    public function testMixedParallelGroupWakesWorkflowOnceForEitherCompletionOrder(): void
    {
        Queue::fake();

        foreach ([true, false] as $timerFirst) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $commands = [];

            foreach ([
                ['schedule_activity', 'activity_type', 'activity-a'],
                ['start_timer', 'delay_seconds', 0],
            ] as $index => [$type, $field, $value]) {
                $entry = [
                    'parallel_group_id' => 'parallel-calls:1:2',
                    'parallel_group_kind' => 'mixed',
                    'parallel_group_base_sequence' => 1,
                    'parallel_group_size' => 2,
                    'parallel_group_index' => $index,
                ];
                $commands[] = [
                    'type' => $type,
                    $field => $value,
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ];
            }

            $result = $this->bridge->complete($task->id, $commands);

            $this->assertTrue($result['completed']);
            $this->assertCount(2, $result['created_task_ids']);

            /** @var WorkflowTask $activityTask */
            $activityTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][0]);
            /** @var WorkflowTask $timerTask */
            $timerTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][1]);
            /** @var ActivityTaskBridge $activityBridge */
            $activityBridge = $this->app->make(ActivityTaskBridge::class);
            $completeActivity = function () use ($activityBridge, $activityTask): array {
                $claim = $activityBridge->claim($activityTask->id, 'activity-worker-1');

                $this->assertNotNull($claim);
                $this->assertIsString($claim['activity_attempt_id']);

                return $activityBridge->complete($claim['activity_attempt_id'], 'activity-result');
            };
            $fireTimer = fn () => $this->app->call([new RunTimerTask($timerTask->id), 'handle']);

            $firstResult = $timerFirst ? $fireTimer() : $completeActivity();

            $this->assertSame(0, $this->readyWorkflowTaskCount($run));
            if (! $timerFirst) {
                $this->assertIsArray($firstResult);
                $this->assertNull($firstResult['next_task_id']);
            }

            $secondResult = $timerFirst ? $completeActivity() : $fireTimer();

            $this->assertSame(1, $this->readyWorkflowTaskCount($run));
            if ($timerFirst) {
                $this->assertIsArray($secondResult);
                $this->assertIsString($secondResult['next_task_id']);
            }

            $expectedResolutionOrder = $timerFirst
                ? [HistoryEventType::TimerFired->value, HistoryEventType::ActivityCompleted->value]
                : [HistoryEventType::ActivityCompleted->value, HistoryEventType::TimerFired->value];
            $this->assertSame($expectedResolutionOrder, WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->whereIn('event_type', [
                    HistoryEventType::ActivityCompleted->value,
                    HistoryEventType::TimerFired->value,
                ])
                ->orderBy('sequence')
                ->pluck('event_type')
                ->map(static fn (HistoryEventType $eventType): string => $eventType->value)
                ->all());
        }
    }

    public function testCompleteRejectsIncompleteParallelGroupBeforeRecordingHistory(): void
    {
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $entry = [
            'parallel_group_id' => 'parallel-activities:1:2',
            'parallel_group_kind' => 'activity',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => 2,
            'parallel_group_index' => 0,
        ];

        $result = $this->bridge->complete($task->id, [[
            'type' => 'schedule_activity',
            'activity_type' => 'only-one',
            ...$entry,
            'parallel_group_path' => [$entry],
        ]]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
        $this->assertDatabaseMissing('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => HistoryEventType::ActivityScheduled->value,
        ]);
    }

    public function testCompleteRetainsFailClosedParallelMetadataValidation(): void
    {
        $entry = static fn (int $base, int $size, int $index, string $kind = 'activity'): array => [
            'parallel_group_id' => ($kind === 'activity' ? 'parallel-activities' : 'parallel-calls')
                . ":{$base}:{$size}",
            'parallel_group_kind' => $kind,
            'parallel_group_base_sequence' => $base,
            'parallel_group_size' => $size,
            'parallel_group_index' => $index,
        ];
        $command = static fn (string $name, array $path): array => [
            'type' => 'schedule_activity',
            'activity_type' => $name,
            ...($path[array_key_last($path)] ?? []),
            'parallel_group_path' => $path,
        ];

        $group = [$entry(1, 3, 0), $entry(1, 3, 1), $entry(1, 3, 2)];
        $overlap = [$entry(2, 3, 0), $entry(2, 3, 1), $entry(2, 3, 2)];
        $relabelled = $entry(1, 3, 1, 'mixed');
        $nonContiguous = [$entry(1, 2, 0), $entry(1, 2, 1)];
        $cases = [
            'malformed path' => [[
                'type' => 'schedule_activity',
                'activity_type' => 'malformed',
                ...$group[0],
                'parallel_group_path' => 'not-a-path',
            ]],
            'overlapping groups' => [
                $command('overlap-0', [$group[0]]),
                $command('overlap-1', [$group[1], $overlap[0]]),
                $command('overlap-2', [$group[2], $overlap[1]]),
                $command('overlap-3', [$overlap[2]]),
            ],
            'incomplete group' => [$command('incomplete-0', [$group[0]]), $command('incomplete-1', [$group[1]])],
            'relabelled member' => [
                $command('relabelled-0', [$group[0]]),
                $command('relabelled-1', [$relabelled]),
                $command('relabelled-2', [$group[2]]),
            ],
            'non-contiguous group' => [
                $command('non-contiguous-0', [$nonContiguous[0]]),
                [
                    'type' => 'schedule_activity',
                    'activity_type' => 'interloper',
                ],
                $command('non-contiguous-1', [$nonContiguous[1]]),
            ],
        ];

        foreach ($cases as $label => $commands) {
            $run = $this->createWaitingRun();
            $task = $this->createLeasedTask($run);
            $result = $this->bridge->complete($task->id, $commands);

            $this->assertFalse($result['completed'], $label);
            $this->assertSame('invalid_commands', $result['reason'], $label);
            $this->assertDatabaseMissing('workflow_history_events', [
                'workflow_run_id' => $run->id,
                'event_type' => HistoryEventType::ActivityScheduled->value,
            ]);
        }
    }

    public function testCompleteWithNonTerminalAndTerminalCommands(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'fire-and-forget-activity',
            ],
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('done'),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame('completed', $result['run_status']);

        $run->refresh();
        $this->assertSame(RunStatus::Completed, $run->status);

        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->first();

        $this->assertNotNull($execution);
    }

    public function testCompleteRejectsOnlyUnrecognizedCommands(): void
    {
        $result = $this->bridge->complete('any-task', [
            [
                'type' => 'unknown_command',
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame('invalid_commands', $result['reason']);
    }

    public function testScheduleActivityUsesRunDefaultsForConnectionAndQueue(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'test-activity',
            ],
        ]);

        $this->assertTrue($result['completed']);

        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->first();

        $this->assertSame($run->connection, $execution->connection);
        $this->assertSame($run->queue, $execution->queue);
    }

    public function testScheduleActivitySnapshotsExternalRetryPolicyAndTimeouts(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'test-activity',
                'retry_policy' => [
                    'max_attempts' => 4,
                    'backoff_seconds' => [1, 5, 30],
                    'non_retryable_error_types' => ['ValidationError'],
                ],
                'start_to_close_timeout' => 120,
                'schedule_to_start_timeout' => 10,
                'schedule_to_close_timeout' => 300,
                'heartbeat_timeout' => 15,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var ActivityExecution $execution */
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        $this->assertSameJsonObject([
            'snapshot_version' => 1,
            'max_attempts' => 4,
            'backoff_seconds' => [1, 5, 30],
            'start_to_close_timeout' => 120,
            'schedule_to_start_timeout' => 10,
            'schedule_to_close_timeout' => 300,
            'heartbeat_timeout' => 15,
            'non_retryable_error_types' => ['ValidationError'],
        ], $execution->retry_policy);
        $this->assertSame(120, $execution->activity_options['start_to_close_timeout']);
        $this->assertSame(10, $execution->activity_options['schedule_to_start_timeout']);
        $this->assertSame(300, $execution->activity_options['schedule_to_close_timeout']);
        $this->assertSame(15, $execution->activity_options['heartbeat_timeout']);
        $this->assertNotNull($execution->schedule_deadline_at);
        $this->assertNotNull($execution->schedule_to_close_deadline_at);

        /** @var WorkflowHistoryEvent $scheduled */
        $scheduled = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->firstOrFail();

        $this->assertSame($execution->retry_policy, $scheduled->payload['activity']['retry_policy']);
    }

    public function testCompleteThenActivityPollReturnsSameTickTasks(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'test-greeting-activity',
                'arguments' => Serializer::serialize(['Taylor']),
                'queue' => 'default',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertCount(1, $result['created_task_ids']);

        // Poll for activity tasks immediately — same-tick tasks must be visible.
        $activityBridge = $this->app->make(\Workflow\V2\Contracts\ActivityTaskBridge::class);
        $polled = $activityBridge->poll('redis', 'default');

        $this->assertNotEmpty($polled, 'Same-tick activity tasks must be visible to ActivityTaskBridge::poll().');

        $polledTaskIds = array_column($polled, 'task_id');
        $this->assertContains($result['created_task_ids'][0], $polledTaskIds);
    }

    public function testCompleteReturnsCreatedTaskIdsForMixedCommands(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'schedule_activity',
                'activity_type' => 'activity-a',
            ],
            [
                'type' => 'start_timer',
                'delay_seconds' => 60,
            ],
            [
                'type' => 'schedule_activity',
                'activity_type' => 'activity-b',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertCount(3, $result['created_task_ids']);

        // Verify each created_task_id points to a real task.
        foreach ($result['created_task_ids'] as $createdId) {
            $this->assertNotNull(WorkflowTask::query()->find($createdId));
        }
    }

    public function testCompleteReturnsEmptyCreatedTaskIdsOnRejection(): void
    {
        $run = $this->createWaitingRun();

        $result = $this->bridge->complete('nonexistent-task', [
            [
                'type' => 'complete_workflow',
                'result' => null,
            ],
        ]);

        $this->assertFalse($result['completed']);
        $this->assertSame([], $result['created_task_ids']);
    }

    public function testExecuteClosedRunUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();
        $run->forceFill([
            'status' => RunStatus::Completed->value,
            'closed_reason' => 'completed',
            'closed_at' => now(),
        ])->save();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->execute($task->id);

        $this->assertTrue($result['executed']);
        $this->assertSame('completed', $result['run_status']);
        $this->assertSame([['projectRun', $run->id], ['projectRun', $run->id]], $customRole->calls);
    }

    public function testFailUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->fail($task->id, 'Worker crashed');

        $this->assertTrue($result['recorded']);
        $this->assertSame([['projectRun', $run->id]], $customRole->calls);
    }

    public function testCompleteWorkflowCompletionUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('Hello, Taylor'),
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame([['projectRun', $run->id]], $customRole->calls);
    }

    public function testCompleteWorkflowFailureUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'workflow failed',
                'exception_class' => RuntimeException::class,
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame([['projectRun', $run->id]], $customRole->calls);
    }

    public function testCompleteOpenConditionWaitUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'order-ready',
            ],
        ]);

        $this->assertTrue($result['completed']);
        $this->assertSame([['projectRun', $run->id]], $customRole->calls);
    }

    public function testStartChildWorkflowUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        $this->assertSame(
            [['projectRun', $link->child_workflow_run_id], ['projectRun', $run->id]],
            $customRole->calls,
        );
    }

    public function testChildWorkflowRetryUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'retry_policy' => [
                    'max_attempts' => 2,
                    'backoff_seconds' => [0],
                ],
                'run_timeout_seconds' => 120,
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $initialLink */
        $initialLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->firstOrFail();

        /** @var WorkflowTask $initialChildTask */
        $initialChildTask = WorkflowTask::query()
            ->where('workflow_run_id', $initialLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->bridge->claimStatus($initialChildTask->id, 'external-child-worker');

        $customRole = $this->bindHistoryProjectionSpy();

        $failed = $this->bridge->complete($initialChildTask->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'retryable child failure',
                'exception_class' => RuntimeException::class,
            ],
        ]);

        $this->assertTrue($failed['completed']);

        $links = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('created_at')
            ->get();

        /** @var WorkflowLink|null $retryLink */
        $retryLink = $links->last();

        $this->assertCount(2, $links);
        $this->assertNotNull($retryLink);
        $this->assertContains(['projectRun', $retryLink->child_workflow_run_id], $customRole->calls);
    }

    public function testCompleteContinueAsNewUsesHistoryProjectionRoleBinding(): void
    {
        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = $this->createLeasedTask($run);

        $customRole = $this->bindHistoryProjectionSpy();

        $result = $this->bridge->complete($task->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['new-args']),
            ],
        ]);

        $this->assertTrue($result['completed']);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->firstOrFail();

        $this->assertSame(
            [['projectRun', $run->id], ['projectRun', $link->child_workflow_run_id]],
            $customRole->calls,
        );
    }

    /**
     * A false wake reopens the same wait with the remaining time and can pin
     * the signal view its predicate read with version markers. Markers only
     * travel beside exactly one same-occurrence reopen.
     */
    #[DataProvider('unconfirmedReopenTerminals')]
    public function testUnconfirmedMarkedReopenAcceptsRemainingTimeoutAndVersionMarkers(?string $terminal): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        [$run, $waitId, $conditionTimer] = $this->openMarkedWaitBesideTimer($bridge, $worker, besideTimer: false);
        $fireAt = $conditionTimer->fire_at?->toJSON();
        $reopen = static fn (int $timeout): array => [
            'type' => 'open_condition_wait',
            'condition_key' => 'approval.ready',
            'condition_wait_occurrence_id' => 'condition-approval',
            'condition_wait_resolution_clock_policy' => 'task_start_v1',
            'timeout_seconds' => $timeout,
        ];
        $marker = [
            'type' => 'record_version_marker',
            'change_id' => 'pending-signal-view',
            'version' => 1,
            'min_supported' => 1,
            'max_supported' => 1,
        ];

        $signal = $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $this->assertTrue($bridge->claimStatus($signalTask->id, $worker, true)['claimed']);
        $complete = static fn (array $commands): array => $bridge->completeForLease(
            $signalTask->id,
            $worker,
            $commands,
            $protocol,
        );

        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $complete([$reopen(61)])['reason']);
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $complete([[
            ...$reopen(45),
            'timeout_seconds' => null,
        ]])['reason']);
        $timer = [
            'type' => 'start_timer',
            'delay_seconds' => 5,
        ];
        foreach ([[$marker], [$marker, $timer], [$reopen(45), $marker, $timer]] as $advancing) {
            $this->assertSame('condition_wait_resolution_clock_confirmation_required', $complete($advancing)['reason']);
        }

        $confirmedReopen = $bridge->completeForLease(
            $signalTask->id,
            $worker,
            [$reopen(45), $marker],
            $protocol,
            $waitId,
        );
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $confirmedReopen['reason']);

        $commands = [$reopen(45), $marker];
        if ($terminal !== null) {
            $commands[] = [
                'type' => $terminal,
                'message' => 'The signal handler failed.',
                'non_retryable' => true,
            ];
        }
        $result = $complete($commands);
        $this->assertTrue($result['completed'], (string) $result['reason']);

        $this->assertSame(SignalStatus::Applied, $signal->refresh()->status);
        $this->assertFalse($run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)->exists());
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)->count());
        $this->assertTrue($run->historyEvents()
            ->where('event_type', HistoryEventType::VersionMarkerRecorded->value)->exists());
        $run->refresh();
        if ($terminal === null) {
            $this->assertSame(RunStatus::Waiting, $run->status);
            $this->assertSame(
                $waitId,
                ConditionWaitResolutionClock::openMarkedWait($run)?->payload['condition_wait_id']
            );
            $this->assertSame(TimerStatus::Pending, $conditionTimer->refresh()->status);
            $this->assertSame($fireAt, $conditionTimer->fire_at?->toJSON());
        } else {
            $this->assertSame(RunStatus::Failed, $run->status);
            $this->assertSame(TimerStatus::Cancelled, $conditionTimer->refresh()->status);
        }
    }

    public static function unconfirmedReopenTerminals(): iterable
    {
        yield 'reopen with a version marker' => [null];
        yield 'reopen with a version marker and failure' => ['fail_workflow'];
    }

    /**
     * Two open marked waits share no candidate. Each confirmation stays bound
     * to the exact wait it names and records no clock.
     */
    public function testConcurrentMarkedWaitsOfferNoCandidateAndConfirmTheNamedWait(): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        $run = $this->createWaitingRun();
        $openTask = $this->createLeasedTask($run);
        $openTask->forceFill([
            'status' => TaskStatus::Ready,
        ])->save();
        $this->assertTrue($bridge->claimStatus($openTask->id, $worker, true)['claimed']);
        $opened = $bridge->completeForLease($openTask->id, $worker, array_map(static fn (string $branch): array => [
            'type' => 'open_condition_wait',
            'condition_key' => "{$branch}.ready",
            'condition_wait_occurrence_id' => "condition-{$branch}",
            'condition_wait_resolution_clock_policy' => 'task_start_v1',
            'timeout_seconds' => 60,
        ], ['first', 'second']), $protocol);
        $this->assertTrue($opened['completed'], (string) $opened['reason']);
        $waits = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->orderBy('sequence')
            ->get()
            ->mapWithKeys(static fn (WorkflowHistoryEvent $event): array => [
                $event->payload['condition_key'] => $event->payload['condition_wait_id'],
            ]);
        $this->assertCount(2, $waits);
        $this->assertNull(ConditionWaitResolutionClock::openMarkedWait($run->refresh()));

        $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock', $signalTask->payload);
        $claim = $bridge->claimStatus($signalTask->id, $worker, true);
        $this->assertTrue($claim['claimed']);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock', $claim);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock_wait_id', $claim);

        // A candidate bound to another wait never moves this wait's clock.
        $signalTask->refresh();
        $signalTask->forceFill([
            'payload' => [
                ...$signalTask->payload,
                'condition_wait_resolution_clock' => ConditionWaitResolutionClock::at(now()),
                'condition_wait_resolution_clock_wait_id' => $waits['second.ready'],
            ],
        ])->save();
        $confirmed = $bridge->completeForLease($signalTask->id, $worker, [], $protocol, $waits['first.ready']);
        $this->assertTrue($confirmed['completed'], (string) $confirmed['reason']);

        $satisfied = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
            ->sole();
        $this->assertSame($waits['first.ready'], $satisfied->payload['condition_wait_id']);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock', $satisfied->payload);
        $this->assertSame(
            $waits['second.ready'],
            ConditionWaitResolutionClock::openMarkedWait($run->refresh())?->payload['condition_wait_id'],
        );
        $this->assertSame(1, $run->timers()->where('status', TimerStatus::Pending->value)->count());
    }

    /**
     * The first retained checkpoint after a marked wait can carry the
     * confirmation. It records the satisfaction once. The completion on the
     * same claim omits it, and repeating it is refused.
     */
    public function testRetainedCheckpointConfirmsAMarkedWaitOnce(): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        [$run, $waitId, $conditionTimer] = $this->openMarkedWaitBesideTimer($bridge, $worker, besideTimer: false);
        $signal = $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $claim = $bridge->claimStatus($signalTask->id, $worker, true);
        $this->assertSame($waitId, $claim['condition_wait_resolution_clock_wait_id'] ?? null);
        $attempt = $signalTask->refresh()
->attempt_count;
        $start = WorkflowStepHistory::nextDurableCommandSequence($run->refresh());
        $prefix = [[
            'type' => 'start_timer',
            'delay_seconds' => 30,
        ]];
        $checkpoint = static fn (?string $confirmation, string $id = 'after-wait'): array => $bridge
            ->checkpointLocalActivityPrefix(
                $signalTask->id,
                $worker,
                $attempt,
                $id,
                $start,
                $prefix,
                $protocol,
                $confirmation,
            );
        $satisfied = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value);

        $this->assertSame('condition_wait_resolution_clock_requires_completion', $checkpoint(null)['reason']);
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $checkpoint('other-wait')['reason']);
        $this->assertSame('invalid_commands', $checkpoint(str_repeat('w', 192))['reason']);
        $this->assertSame('invalid_commands', $bridge->checkpointLocalActivityPrefix(
            $signalTask->id,
            $worker,
            $attempt,
            'bare-confirmation',
            $start,
            [],
            $protocol,
            $waitId,
        )['reason']);
        $this->assertFalse((clone $satisfied)->exists());

        $first = $checkpoint($waitId);
        $this->assertTrue($first['checkpointed'], (string) $first['reason']);
        $this->assertFalse($first['duplicate']);
        $event = (clone $satisfied)->sole();
        $this->assertSame($waitId, $event->payload['condition_wait_id']);
        $this->assertSame(
            $claim['condition_wait_resolution_clock'],
            $event->payload['condition_wait_resolution_clock']
        );
        $this->assertTrue($run->historyEvents()
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->where('sequence', '>', $event->sequence)
            ->exists());
        $this->assertSame(TimerStatus::Cancelled, $conditionTimer->refresh()->status);
        $this->assertSame(SignalStatus::Applied, $signal->refresh()->status);

        // A mid-claim boundary after the confirmed checkpoint proceeds normally.
        $scope = $bridge->openCancellationScope(
            $signalTask->id,
            $worker,
            $attempt,
            $first['next_sequence'],
            'root',
            false,
            $protocol,
        );
        $this->assertTrue($scope['opened'], (string) ($scope['reason'] ?? ''));

        $duplicate = $checkpoint($waitId);
        $this->assertTrue($duplicate['checkpointed'], (string) $duplicate['reason']);
        $this->assertTrue($duplicate['duplicate']);
        $this->assertSame('local_activity_checkpoint_mismatch', $checkpoint(null)['reason']);
        $this->assertSame(1, (clone $satisfied)->count());

        $close = [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize(true),
        ]];
        $repeated = $bridge->completeForLease($signalTask->id, $worker, $close, $protocol, $waitId);
        $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $repeated['reason']);
        $overlong = $bridge->completeForLease($signalTask->id, $worker, $close, $protocol, str_repeat('w', 192));
        $this->assertSame('invalid_commands', $overlong['reason']);
        $completed = $bridge->completeForLease($signalTask->id, $worker, $close, $protocol);
        $this->assertTrue($completed['completed'], (string) $completed['reason']);
        $this->assertSame(RunStatus::Completed, $run->refresh()->status);
        $this->assertSame(1, (clone $satisfied)->count());
    }

    /**
     * After a checkpoint confirms one wait, the task's later completion omits
     * the confirmation, even on a re-claim after the lease expires. Core never
     * re-evaluates it against another open wait, marked or not, and refuses
     * any further confirmation on the task.
     */
    #[DataProvider('otherConcurrentWaits')]
    public function testCompletionAfterAConfirmedCheckpointLeavesTheOtherWaitOpen(
        bool $otherMarked,
        ?string $reclaimedBy,
    ): void {
        config()->set('workflows.v2.workflow_task_lease_seconds', 5);
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        $run = $this->createWaitingRun();
        $openTask = $this->createLeasedTask($run);
        $openTask->forceFill([
            'status' => TaskStatus::Ready,
        ])->save();
        $this->assertTrue($bridge->claimStatus($openTask->id, $worker, true)['claimed']);
        $opened = $bridge->completeForLease($openTask->id, $worker, [
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'first.ready',
                'condition_wait_occurrence_id' => 'condition-first',
                'condition_wait_resolution_clock_policy' => 'task_start_v1',
                'timeout_seconds' => 60,
            ],
            array_filter([
                'type' => 'open_condition_wait',
                'condition_key' => 'second.ready',
                'condition_wait_occurrence_id' => 'condition-second',
                'condition_wait_resolution_clock_policy' => $otherMarked ? 'task_start_v1' : null,
                'timeout_seconds' => 60,
            ], static fn (mixed $value): bool => $value !== null),
        ], $protocol);
        $this->assertTrue($opened['completed'], (string) $opened['reason']);
        $waits = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->get()
            ->mapWithKeys(static fn (WorkflowHistoryEvent $event): array => [
                $event->payload['condition_key'] => $event->payload['condition_wait_id'],
            ]);

        $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $this->assertTrue($bridge->claimStatus($signalTask->id, $worker, true)['claimed']);
        $attempt = $signalTask->refresh()
            ->attempt_count;
        $start = WorkflowStepHistory::nextDurableCommandSequence($run->refresh());
        $confirmed = $bridge->checkpointLocalActivityPrefix($signalTask->id, $worker, $attempt, 'first-wait', $start, [[
            'type' => 'start_timer',
            'delay_seconds' => 30,
        ]], $protocol, $waits['first.ready']);
        $this->assertTrue($confirmed['checkpointed'], (string) $confirmed['reason']);

        $owner = $worker;
        if ($reclaimedBy !== null) {
            Carbon::setTestNow(now()->addSeconds(6));
            $repaired = TaskRepair::recoverExistingTask($signalTask->refresh(), $run->refresh());
            $this->assertSame(TaskStatus::Ready, $repaired?->status);
            $this->assertTrue($bridge->claimStatus($signalTask->id, $reclaimedBy, true)['claimed']);
            $owner = $reclaimedBy;
        }
        try {
            $claim = $signalTask->refresh();
            $this->assertSame($reclaimedBy === null ? $attempt : $attempt + 1, $claim->attempt_count);

            // The settled task no longer waits on the other wait to checkpoint.
            $next = $bridge->checkpointLocalActivityPrefix(
                $signalTask->id,
                $owner,
                $claim->attempt_count,
                'after-first-wait',
                WorkflowStepHistory::nextDurableCommandSequence($run->refresh()),
                [[
                    'type' => 'start_timer',
                    'delay_seconds' => 40,
                ]],
                $protocol,
            );
            $this->assertTrue($next['checkpointed'], (string) $next['reason']);

            $close = [[
                'type' => 'complete_workflow',
                'result' => Serializer::serialize(true),
            ]];
            foreach (['first.ready', 'second.ready'] as $wait) {
                $refused = $bridge->completeForLease($signalTask->id, $owner, $close, $protocol, $waits[$wait]);
                $this->assertSame('condition_wait_resolution_clock_wait_mismatch', $refused['reason'], $wait);
            }
            $completed = $bridge->completeForLease($signalTask->id, $owner, $close, $protocol);
            $this->assertTrue($completed['completed'], (string) $completed['reason']);
        } finally {
            Carbon::setTestNow(null);
        }

        $satisfied = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
            ->sole();
        $this->assertSame($waits['first.ready'], $satisfied->payload['condition_wait_id']);
        $this->assertSame(RunStatus::Completed, $run->refresh()->status);
    }

    public static function otherConcurrentWaits(): iterable
    {
        foreach ([
            'marked' => true,
            'unmarked' => false,
        ] as $label => $marked) {
            yield "other wait is {$label}" => [$marked, null];
            yield "other wait is {$label}, re-claimed by the same owner" => [$marked, 'clock-worker'];
            yield "other wait is {$label}, re-claimed by another owner" => [$marked, 'replacement-worker'];
        }
    }

    /**
     * A claim that confirms a wait before a mid-claim boundary sends a bare
     * confirmation. The follow-up claim replays the settled wait and opens
     * the scope normally.
     */
    public function testBareConfirmationLetsTheFollowUpClaimOpenAScope(): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        [$run, $waitId] = $this->openMarkedWaitBesideTimer($bridge, $worker, besideTimer: false);
        $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $this->assertTrue($bridge->claimStatus($signalTask->id, $worker, true)['claimed']);

        $confirmed = $bridge->completeForLease($signalTask->id, $worker, [], $protocol, $waitId);
        $this->assertTrue($confirmed['completed'], (string) $confirmed['reason']);
        $followUp = WorkflowTask::query()->whereKey($confirmed['created_task_ids'])->sole();
        $this->assertSame('condition_resolution', $followUp->payload['resume_source_kind'] ?? null);

        $claim = $bridge->claimStatus($followUp->id, $worker, true);
        $this->assertTrue($claim['claimed']);
        $this->assertArrayNotHasKey('condition_wait_resolution_clock_wait_id', $claim);
        $history = array_column($bridge->historyPayload($followUp->id)['history_events'] ?? [], 'event_type');
        $this->assertContains(HistoryEventType::ConditionWaitSatisfied->value, $history);

        $scope = $bridge->openCancellationScope(
            $followUp->id,
            $worker,
            $followUp->refresh()
->attempt_count,
            WorkflowStepHistory::nextDurableCommandSequence($run->refresh()),
            'root',
            false,
            $protocol,
        );
        $this->assertTrue($scope['opened'], (string) ($scope['reason'] ?? ''));

        $completed = $bridge->completeForLease($followUp->id, $worker, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serialize(true),
        ]], $protocol);
        $this->assertTrue($completed['completed'], (string) $completed['reason']);
        $this->assertSame(1, $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)->count());
    }

    /**
     * Local-activity preparation never carries a confirmation. On a signal
     * resume with an open marked wait it waits until the confirmation commits.
     */
    public function testLocalActivityPreparationWaitsForACommittedConfirmation(): void
    {
        Queue::fake();
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        [$run, $waitId] = $this->openMarkedWaitBesideTimer($bridge, $worker, besideTimer: false);
        $this->recordReceivedSignal($run);
        $signalTask = PendingMessageTask::createForRun($run);
        $this->assertInstanceOf(WorkflowTask::class, $signalTask);
        $this->assertTrue($bridge->claimStatus($signalTask->id, $worker, true)['claimed']);
        $attempt = $signalTask->refresh()
->attempt_count;
        $start = WorkflowStepHistory::nextDurableCommandSequence($run->refresh());
        $prepare = static fn (int $sequence): array => $bridge->prepareLocalActivity(
            $signalTask->id,
            $worker,
            $attempt,
            $sequence,
            'local-attempt-1',
            [
                'type' => 'record_local_activity',
                'activity_type' => 'tests.after-wait',
                'arguments' => Serializer::serializeWithCodec('avro', []),
                'payload_codec' => 'avro',
            ],
            $protocol,
        );

        $this->assertSame('condition_wait_resolution_clock_requires_completion', $prepare($start)['reason']);

        $confirmed = $bridge->checkpointLocalActivityPrefix(
            $signalTask->id,
            $worker,
            $attempt,
            'confirm-wait',
            $start,
            [[
                'type' => 'start_timer',
                'delay_seconds' => 30,
            ]],
            $protocol,
            $waitId,
        );
        $this->assertTrue($confirmed['checkpointed'], (string) $confirmed['reason']);
        $this->assertTrue($run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)->exists());

        $prepared = $prepare($confirmed['next_sequence']);
        $this->assertTrue($prepared['prepared'], (string) ($prepared['reason'] ?? ''));
    }

    /**
     * Opens a root condition wait with a 60 second timeout and, optionally, a
     * zero-delay timer from another branch in the same task.
     *
     * @return array{0: WorkflowRun, 1: string, 2: WorkflowTimer}
     */
    private function openMarkedWaitBesideTimer(
        DefaultWorkflowTaskBridge $bridge,
        string $worker,
        bool $marked = true,
        bool $besideTimer = true,
    ): array {
        $run = $this->createWaitingRun();
        $openTask = $this->createLeasedTask($run);
        $openTask->forceFill([
            'status' => TaskStatus::Ready,
        ])->save();
        $this->assertTrue($bridge->claimStatus($openTask->id, $worker, true)['claimed']);
        $commands = [array_filter([
            'type' => 'open_condition_wait',
            'condition_key' => 'approval.ready',
            'condition_wait_occurrence_id' => 'condition-approval',
            'condition_wait_resolution_clock_policy' => $marked ? 'task_start_v1' : null,
            'timeout_seconds' => 60,
        ], static fn (mixed $value): bool => $value !== null)];
        if ($besideTimer) {
            $commands[] = [
                'type' => 'start_timer',
                'delay_seconds' => 0,
            ];
        }
        $opened = $bridge->completeForLease($openTask->id, $worker, $commands, WorkerProtocolVersion::VERSION);
        $this->assertTrue($opened['completed'], (string) $opened['reason']);

        $opening = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->sole();
        $this->assertSame($marked, ConditionWaitResolutionClock::requiredForRun($run->refresh()));
        /** @var WorkflowTimer $conditionTimer */
        $conditionTimer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $opening->payload['sequence'])
            ->sole();

        return [$run, $opening->payload['condition_wait_id'], $conditionTimer];
    }

    private function fireUnrelatedTimer(WorkflowRun $run, WorkflowTimer $conditionTimer): WorkflowTask
    {
        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->whereKeyNot($conditionTimer->id)
            ->sole();
        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->where('payload->timer_id', $timer->id)
            ->sole();
        $this->app->call([new RunTimerTask($timerTask->id), 'handle']);
        $this->assertSame(TimerStatus::Fired, $timer->refresh()->status);
        $this->assertSame(TimerStatus::Pending, $conditionTimer->refresh()->status);

        /** @var WorkflowTask $resume */
        $resume = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        return $resume;
    }

    /**
     * @return array{WorkflowRun, WorkflowLink, list<WorkflowRun>}
     */
    private function startRetryableChildThenContinue(int $hops, int $maxAttempts, string $policy): array
    {
        Queue::fake();

        $run = $this->createWaitingRun();

        $started = $this->bridge->complete($this->createLeasedTask($run)->id, [
            [
                'type' => 'start_child_workflow',
                'workflow_type' => 'test-greeting-workflow',
                'arguments' => Serializer::serialize(['child-arg']),
                'parent_close_policy' => $policy,
                'retry_policy' => [
                    'max_attempts' => $maxAttempts,
                    'backoff_seconds' => [0],
                ],
            ],
        ]);
        $this->assertTrue($started['completed']);

        /** @var WorkflowLink $childLink */
        $childLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->sole();

        $continued = $this->bridge->complete($this->createLeasedTask($run->fresh())->id, [
            [
                'type' => 'continue_as_new',
                'arguments' => Serializer::serialize(['next']),
            ],
        ]);
        $this->assertTrue($continued['completed']);

        $chain = [$this->continuedRunOf($run)];

        for ($hop = 1; $hop < $hops; ++$hop) {
            $current = $chain[count($chain) - 1];
            $continued = $this->bridge->complete($this->claimWorkflowTaskOf($current)->id, [
                [
                    'type' => 'continue_as_new',
                    'arguments' => Serializer::serialize(['next']),
                ],
            ]);
            $this->assertTrue($continued['completed']);
            $chain[] = $this->continuedRunOf($current);
        }

        return [$run, $childLink, $chain];
    }

    private function continuedRunOf(WorkflowRun $run): WorkflowRun
    {
        /** @var WorkflowLink $continueLink */
        $continueLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'continue_as_new')
            ->sole();

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()->findOrFail($continueLink->child_workflow_run_id);

        return $continuedRun;
    }

    private function claimWorkflowTaskOf(WorkflowRun $run): WorkflowTask
    {
        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $this->bridge->claimStatus($task->id, 'external-worker');

        return $task;
    }

    private function failChildRun(string $childRunId): void
    {
        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->findOrFail($childRunId);
        $failed = $this->bridge->complete($this->claimWorkflowTaskOf($childRun)->id, [
            [
                'type' => 'fail_workflow',
                'message' => 'retryable child failure',
                'exception_class' => RuntimeException::class,
            ],
        ]);
        $this->assertTrue($failed['completed']);
        $this->assertSame('failed', $failed['run_status']);
    }

    private function completeRun(WorkflowRun $run): void
    {
        $run->refresh();
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->first();

        if (! $task instanceof WorkflowTask) {
            $task = $this->createLeasedTask($run);
        } else {
            $this->bridge->claimStatus($task->id, 'external-worker');
        }

        $closed = $this->bridge->complete($task->id, [
            [
                'type' => 'complete_workflow',
                'result' => Serializer::serialize([
                    'parent' => 'done',
                ]),
            ],
        ]);
        $this->assertTrue($closed['completed']);
    }

    /**
     * @param list<WorkflowRun> $runs
     * @return array<string, int>
     */
    private function historyCounts(array $runs): array
    {
        $counts = [];

        foreach ($runs as $run) {
            $counts[$run->id] = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->count();
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private static function occurrenceDeadlineCommand(): array
    {
        return [
            'type' => 'open_condition_wait',
            'condition_key' => 'ready',
            'condition_definition_fingerprint' => 'fingerprint',
            'condition_wait_occurrence_id' => 'php:condition-wait:0',
            'timeout_seconds' => 20,
            'deadline_policy' => 'occurrence',
            'condition_wait_timeout_budget_seconds' => 20,
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function pendingCountDurableState(WorkflowRun $run): array
    {
        return [
            'history' => WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->count(),
            'activity_executions' => ActivityExecution::query()->where('workflow_run_id', $run->id)->count(),
            'activity_attempts' => ActivityAttempt::query()->count(),
            'timers' => WorkflowTimer::query()->where('workflow_run_id', $run->id)->count(),
            'child_calls' => WorkflowChildCall::query()->where('parent_workflow_run_id', $run->id)->count(),
            'links' => WorkflowLink::query()->where('parent_workflow_run_id', $run->id)->count(),
            'commands' => WorkflowCommand::query()->where('workflow_run_id', $run->id)->count(),
            'instances' => WorkflowInstance::query()->count(),
            'runs' => WorkflowRun::query()->count(),
            'tasks' => WorkflowTask::query()->where('workflow_run_id', $run->id)->count(),
        ];
    }

    /**
     * @return array{list<array<string, mixed>>, array<string, mixed>}
     */
    private function groupedConditionCommands(string $mode): array
    {
        $size = $mode === 'nested' ? 3 : 2;
        $path = static function (int $index, string $kind) use ($mode, $size): array {
            $entry = [
                'parallel_group_id' => ($mode === 'select' ? 'select-calls:1:' : 'parallel-calls:1:') . $size,
                'parallel_group_kind' => 'mixed',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => $size,
                'parallel_group_index' => $index,
            ];
            if ($mode === 'select') {
                $entry += [
                    'parallel_group_mode' => 'select',
                    'selection_member_key' => $kind === 'condition' ? 'votes' : 'timer',
                    'selection_member_index' => $index,
                    'selection_member_base_sequence' => $index + 1,
                    'selection_member_size' => 1,
                    'selection_member_kind' => $kind,
                ];
            }
            $result = [$entry];
            if ($mode === 'nested' && $index > 0) {
                $result[] = [
                    'parallel_group_id' => 'parallel-calls:2:2',
                    'parallel_group_kind' => 'mixed',
                    'parallel_group_base_sequence' => 2,
                    'parallel_group_size' => 2,
                    'parallel_group_index' => $index - 1,
                ];
            }

            return $result;
        };
        $commands = [[
            'type' => 'start_timer',
            'delay_seconds' => 300,
            'parallel_group_path' => $path(0, 'timer'),
        ]];
        if ($mode === 'nested') {
            $commands[] = [
                'type' => 'open_signal_wait',
                'signal_name' => 'never',
                'parallel_group_path' => $path(1, 'signal'),
            ];
        }
        $condition = [
            'type' => 'open_condition_wait',
            'condition_wait_occurrence_id' => 'rust:condition-wait:0',
            'condition_key' => 'two-votes',
            'condition_definition_fingerprint' => 'sha256:two-votes-v1',
            'parallel_group_path' => $path($size - 1, 'condition'),
        ];
        $condition += $condition['parallel_group_path'][array_key_last($condition['parallel_group_path'])];
        $commands[] = $condition;
        foreach ($commands as &$command) {
            $command += $command['parallel_group_path'][array_key_last($command['parallel_group_path'])];
        }
        unset($command);

        return [$commands, $condition];
    }

    private function groupedConditionSignalTask(WorkflowRun $run): WorkflowTask
    {
        $signal = $this->recordReceivedSignal($run, 'vote', (string) Str::ulid());
        $task = $this->createLeasedTask($run);
        $task->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'signal',
                'resume_source_kind' => 'workflow_signal',
                'resume_source_id' => $signal->id,
                'workflow_signal_id' => $signal->id,
                'signal_name' => $signal->signal_name,
                'signal_wait_id' => $signal->signal_wait_id,
                'workflow_command_id' => $signal->workflow_command_id,
            ],
        ])->save();

        return $task;
    }

    /**
     * @param array<string, mixed> $waitCommand
     */
    private function assertImmediateWaitDeadlineWinsSelection(
        string $waitType,
        array $waitCommand,
        string $expectedKind,
    ): void {
        Queue::fake();
        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $commands = [];

        foreach ([['work', 'activity'], ['wait', $expectedKind]] as $index => [$memberKey, $leafKind]) {
            $entry = [
                'parallel_group_id' => 'select-calls:1:2',
                'parallel_group_kind' => 'mixed',
                'parallel_group_mode' => 'select',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 2,
                'parallel_group_index' => $index,
                'selection_member_key' => $memberKey,
                'selection_member_index' => $index,
                'selection_member_base_sequence' => 1 + $index,
                'selection_member_size' => 1,
                'selection_member_kind' => $leafKind,
            ];
            $commands[] = [
                'type' => $index === 0 ? 'schedule_activity' : $waitType,
                ...($index === 0 ? [
                    'activity_type' => 'activity-a',
                ] : $waitCommand),
                ...$entry,
                'parallel_group_path' => [$entry],
            ];
        }

        $result = $this->bridge->complete($task->id, $commands);

        $this->assertTrue($result['completed']);
        $winner = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)
            ->firstOrFail();
        $this->assertSame('wait', $winner->payload['member_key']);
        $this->assertSame($expectedKind, $winner->payload['operation_kind']);
        $openedType = $waitType === 'open_signal_wait'
            ? HistoryEventType::SignalWaitOpened
            : HistoryEventType::ConditionWaitOpened;
        $opened = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', $openedType->value)
            ->firstOrFail();
        $this->assertSame('select', $opened->payload['parallel_group_mode'] ?? null);
        $this->assertSame('wait', $opened->payload['selection_member_key'] ?? null);
    }

    private function assertSelectionWinnerIsStable(bool $timerFirst): void
    {
        Queue::fake();

        $run = $this->createWaitingRun();
        $task = $this->createLeasedTask($run);
        $commands = [];

        foreach ([
            ['schedule_activity', 'activity_type', 'activity-a', 'work'],
            ['start_timer', 'delay_seconds', 0, 'deadline'],
        ] as $index => [$type, $field, $value, $memberKey]) {
            $entry = [
                'parallel_group_id' => 'select-calls:1:2',
                'parallel_group_kind' => 'mixed',
                'parallel_group_mode' => 'select',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 2,
                'parallel_group_index' => $index,
                'selection_member_key' => $memberKey,
                'selection_member_index' => $index,
                'selection_member_base_sequence' => 1 + $index,
                'selection_member_size' => 1,
                'selection_member_kind' => $index === 0 ? 'activity' : 'timer',
            ];
            $commands[] = [
                'type' => $type,
                $field => $value,
                ...$entry,
                'parallel_group_path' => [$entry],
            ];
        }

        $result = $this->bridge->complete($task->id, $commands);
        $this->assertTrue($result['completed']);
        $this->assertCount(2, $result['created_task_ids']);

        $activityTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][0]);
        $timerTask = WorkflowTask::query()->findOrFail($result['created_task_ids'][1]);
        $activityBridge = $this->app->make(ActivityTaskBridge::class);
        $completeActivity = function () use ($activityBridge, $activityTask): void {
            $claim = $activityBridge->claim($activityTask->id, 'selection-worker');
            $this->assertNotNull($claim);
            $activityBridge->complete($claim['activity_attempt_id'], 'activity-result');
        };
        $fireTimer = fn () => $this->app->call([new RunTimerTask($timerTask->id), 'handle']);

        $timerFirst ? $fireTimer() : $completeActivity();

        $winner = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)
            ->firstOrFail();
        $this->assertSame($timerFirst ? 'deadline' : 'work', $winner->payload['member_key']);
        $this->assertSame($timerFirst ? 'timer' : 'activity', $winner->payload['operation_kind']);
        $this->assertSame(1, $this->readyWorkflowTaskCount($run));

        $timerFirst ? $completeActivity() : $fireTimer();

        $this->assertSame(1, $this->readyWorkflowTaskCount($run));
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)
            ->count());
        $this->assertDatabaseHas('workflow_history_events', [
            'workflow_run_id' => $run->id,
            'event_type' => $timerFirst
                ? HistoryEventType::ActivityCompleted->value
                : HistoryEventType::TimerFired->value,
        ]);
    }

    private function assertSignalResumedMixedGroupSurvivesColdReplay(bool $nested, bool $timerFirst): void
    {
        self::stopWorkers();
        Queue::fake();

        $run = $this->createWaitingRun();
        $run->forceFill([
            'workflow_class' => TestSignalResumedParallelWorkflow::class,
            'workflow_type' => 'test-signal-resumed-parallel-workflow',
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', [$nested]),
        ])->save();
        WorkflowInstance::query()
            ->findOrFail($run->workflow_instance_id)
            ->forceFill([
                'workflow_class' => TestSignalResumedParallelWorkflow::class,
                'workflow_type' => 'test-signal-resumed-parallel-workflow',
            ])->save();

        $openTask = $this->createLeasedTask($run);
        $opened = $this->bridge->complete($openTask->id, [
            [
                'type' => 'record_side_effect',
                'result' => Serializer::serializeWithCodec('avro', 'prepared'),
                'payload_codec' => 'avro',
            ],
            [
                'type' => 'record_side_effect',
                'result' => Serializer::serializeWithCodec('avro', 'ready'),
                'payload_codec' => 'avro',
            ],
            [
                'type' => 'open_condition_wait',
                'condition_key' => 'approval.ready',
                'condition_definition_fingerprint' => 'condition-fp-signal-parallel',
                'condition_wait_occurrence_id' => 'php:condition-wait:0',
                'timeout_seconds' => 60,
            ],
        ]);

        $this->assertTrue($opened['completed']);
        $this->assertSame('waiting', $opened['run_status']);
        $this->assertSame([1, 2, 3], WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->whereIn('event_type', [
                HistoryEventType::SideEffectRecorded->value,
                HistoryEventType::ConditionWaitOpened->value,
            ])
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): mixed => $event->payload['sequence'] ?? null)
            ->all());

        $run->forceFill([
            'last_command_sequence' => 9,
        ])->save();
        $signal = $this->recordReceivedSignal($run, 'approve', null, [true]);
        $this->assertSame(10, $signal->command_sequence);
        WorkflowHistoryEvent::record($run, HistoryEventType::RepairRequested, [
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'liveness_state' => 'waiting',
            'wait_kind' => 'condition',
        ]);

        $resumeTask = $this->createLeasedTask($run);
        $resumeTask->forceFill([
            'payload' => [
                'workflow_wait_kind' => 'condition',
                'open_wait_id' => 'signal-application:' . $signal->id,
                'resume_source_kind' => 'workflow_signal',
                'resume_source_id' => $signal->id,
                'workflow_signal_id' => $signal->id,
                'signal_name' => $signal->signal_name,
                'workflow_command_id' => $signal->workflow_command_id,
            ],
        ])->save();

        $scheduled = $this->bridge->complete($resumeTask->id, $this->signalResumedParallelCommands($nested));

        $this->assertTrue($scheduled['completed']);
        $this->assertSame('waiting', $scheduled['run_status']);
        $this->assertCount(3, $scheduled['created_task_ids']);
        $this->assertGreaterThan(6, (int) $run->fresh()->last_history_sequence);
        $this->assertSame([4, 5, 6], WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->whereIn('event_type', [
                HistoryEventType::ActivityScheduled->value,
                HistoryEventType::ChildWorkflowScheduled->value,
                HistoryEventType::TimerScheduled->value,
            ])
            ->get()
            ->filter(static fn (WorkflowHistoryEvent $event): bool =>
                is_array($event->payload['parallel_group_path'] ?? null))
            ->sortBy(static fn (WorkflowHistoryEvent $event): int => (int) $event->payload['sequence'])
            ->map(static fn (WorkflowHistoryEvent $event): int => (int) $event->payload['sequence'])
            ->values()
            ->all());

        /** @var ActivityTaskBridge $activityBridge */
        $activityBridge = $this->app->make(ActivityTaskBridge::class);
        /** @var ActivityExecution $activity */
        $activity = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 4)
            ->sole();
        /** @var WorkflowTask $activityTask */
        $activityTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->get()
            ->sole(static fn (WorkflowTask $task): bool =>
                ($task->payload['activity_execution_id'] ?? null) === $activity->id);
        $activityClaim = $activityBridge->claim($activityTask->id, 'activity-worker-one');
        $this->assertNotNull($activityClaim);
        $activityAttemptId = $activityClaim['activity_attempt_id'];
        $this->assertIsString($activityAttemptId);
        $completeActivity = function () use ($activityBridge, $activityAttemptId): void {
            $completed = $activityBridge->complete($activityAttemptId, 'Hello, Ada!');
            $this->assertTrue($completed['recorded']);
            $this->assertNull($completed['next_task_id']);

            $duplicate = $activityBridge->complete($activityAttemptId, 'duplicate');
            $this->assertFalse($duplicate['recorded']);
            $this->assertSame('stale_attempt', $duplicate['reason']);
        };

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 6)
            ->sole();
        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Timer->value)
            ->get()
            ->sole(static fn (WorkflowTask $task): bool => ($task->payload['timer_id'] ?? null) === $timer->id);
        $fireTimer = function () use ($run, $timerTask): void {
            $this->app->call([new RunTimerTask($timerTask->id), 'handle']);
            $this->app->call([new RunTimerTask($timerTask->id), 'handle']);
            $this->assertSame(1, WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::TimerFired->value)
                ->get()
                ->filter(static fn (WorkflowHistoryEvent $event): bool => ($event->payload['sequence'] ?? null) === 6)
                ->count());
        };

        $timerFirst ? $fireTimer() : $completeActivity();
        $this->assertSame(0, $this->readyWorkflowTaskCount($run));
        $timerFirst ? $completeActivity() : $fireTimer();
        $this->assertSame(0, $this->readyWorkflowTaskCount($run));

        $partialReplay = WorkflowFiberRunner::forClass(
            TestSignalResumedParallelWorkflow::class,
            $run->workflow_instance_id,
            $run->id,
            [$nested],
            'avro',
            $this->coldReplayHistory($run),
        )->step();
        $this->assertFalse($partialReplay->completed);
        $this->assertSame([], $partialReplay->commands);

        /** @var WorkflowLink $childLink */
        $childLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->where('sequence', 5)
            ->sole();
        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $childLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();
        $childClaim = $this->bridge->claimStatus($childTask->id, 'child-worker');
        $this->assertTrue($childClaim['claimed']);
        $childCompleted = $this->bridge->complete($childTask->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serializeWithCodec('avro', [
                'waited' => true,
            ]),
            'payload_codec' => 'avro',
        ]]);
        $this->assertTrue($childCompleted['completed']);
        $this->assertSame(1, $this->readyWorkflowTaskCount($run));

        /** @var WorkflowTask $replacementTask */
        $replacementTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $replacementClaim = $this->bridge->claimStatus($replacementTask->id, 'replacement-worker');
        $this->assertTrue($replacementClaim['claimed']);
        $replacementHistory = $this->bridge->historyPayload($replacementTask->id);
        $this->assertNotNull($replacementHistory);

        $coldReplay = WorkflowFiberRunner::forClass(
            TestSignalResumedParallelWorkflow::class,
            $run->workflow_instance_id,
            $run->id,
            [$nested],
            'avro',
            $replacementHistory['history_events'],
        )->step();
        $this->assertTrue($coldReplay->completed);
        $this->assertSame(['complete_workflow'], array_column($coldReplay->commands, 'type'));

        $finished = $this->bridge->complete($replacementTask->id, $coldReplay->commands);
        $this->assertTrue($finished['completed']);
        $this->assertSame('completed', $finished['run_status']);
        $duplicate = $this->bridge->complete($replacementTask->id, $coldReplay->commands);
        $this->assertFalse($duplicate['completed']);
        $this->assertSame('task_not_leased', $duplicate['reason']);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)
            ->count());
        $this->assertSame(1, ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 4)
            ->count());
        $this->assertSame(1, WorkflowLink::query()
            ->where('parent_workflow_run_id', $run->id)
            ->where('sequence', 5)
            ->count());
        $this->assertSame(1, WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', 6)
            ->count());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function signalResumedParallelCommands(bool $nested): array
    {
        $outer = static fn (int $index): array => [
            'parallel_group_id' => 'parallel-calls:4:3',
            'parallel_group_kind' => 'mixed',
            'parallel_group_base_sequence' => 4,
            'parallel_group_size' => 3,
            'parallel_group_index' => $index,
        ];
        $inner = static fn (int $index): array => [
            'parallel_group_id' => 'parallel-calls:5:2',
            'parallel_group_kind' => 'mixed',
            'parallel_group_base_sequence' => 5,
            'parallel_group_size' => 2,
            'parallel_group_index' => $index,
        ];
        $paths = $nested
            ? [[$outer(0)], [$outer(1), $inner(0)], [$outer(2), $inner(1)]]
            : [[$outer(0)], [$outer(1)], [$outer(2)]];

        return [
            [
                'type' => 'schedule_activity',
                'activity_type' => TestGreetingActivity::class,
                'arguments' => Serializer::serializeWithCodec('avro', ['Ada']),
                'payload_codec' => 'avro',
                ...$paths[0][array_key_last($paths[0])],
                'parallel_group_path' => $paths[0],
            ],
            [
                'type' => 'start_child_workflow',
                'workflow_type' => TestTimerWorkflow::class,
                'arguments' => Serializer::serializeWithCodec('avro', [0]),
                'payload_codec' => 'avro',
                ...$paths[1][array_key_last($paths[1])],
                'parallel_group_path' => $paths[1],
            ],
            [
                'type' => 'start_timer',
                'delay_seconds' => 0,
                ...$paths[2][array_key_last($paths[2])],
                'parallel_group_path' => $paths[2],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function coldReplayHistory(WorkflowRun $run): array
    {
        return WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => [
                'id' => $event->id,
                'sequence' => $event->sequence,
                'event_type' => $event->event_type->value,
                'payload' => $event->payload,
                'recorded_at' => $event->recorded_at?->toJSON(),
            ])
            ->all();
    }

    private function bindHistoryProjectionSpy()
    {
        $customRole = new class(new DefaultHistoryProjectionRole()) implements HistoryProjectionRole {
            public array $calls = [];

            public function __construct(
                private readonly DefaultHistoryProjectionRole $delegate,
            ) {
            }

            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                $this->calls[] = ['projectRun', $run->id];

                return $this->delegate->projectRun($run);
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                $this->calls[] = ['recordActivityStarted', $run->id, $execution->id, $attempt->id, $task->id];

                return $this->delegate->recordActivityStarted($run, $execution, $attempt, $task);
            }
        };

        $this->app->instance(HistoryProjectionRole::class, $customRole);

        return $customRole;
    }

    private function bindThrowingHistoryProjectionRole(): void
    {
        $this->app->instance(HistoryProjectionRole::class, new class() implements HistoryProjectionRole {
            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                throw new RuntimeException('projection unavailable');
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                \Workflow\V2\Models\ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                throw new RuntimeException('projection unavailable');
            }
        });
    }

    private function bindExternalPayloadPolicy(ExternalPayloadStorageDriver $driver): void
    {
        $this->app->instance(
            ExternalPayloadStoragePolicy::class,
            new class($driver) implements ExternalPayloadStoragePolicy {
                public function __construct(
                    private readonly ExternalPayloadStorageDriver $driver,
                ) {
                }

                public function driverFor(?string $namespace): ?ExternalPayloadStorageDriver
                {
                    return $this->driver;
                }

                public function thresholdBytesFor(?string $namespace): ?int
                {
                    return 1;
                }
            },
        );
    }

    private function bindNamespacedExternalPayloadPolicy(
        ExternalPayloadStorageDriver $driver,
        string $namespace,
    ): NamespacedExternalPayloadStoragePolicy {
        $policy = new NamespacedExternalPayloadStoragePolicy($driver, $namespace);

        $this->app->instance(ExternalPayloadStoragePolicy::class, $policy);

        return $policy;
    }

    private function failChildCallProjectionWrites(string ...$operations): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL trigger coverage is required for transaction-abort semantics.');
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fail_workflow_child_call_projection_write()
RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'workflow_child_calls projection write disabled for test';
END;
$$ LANGUAGE plpgsql;
SQL);

        foreach ($operations as $operation) {
            $operation = strtolower($operation);

            $this->assertContains($operation, ['insert', 'update']);

            DB::unprepared(sprintf(
                'CREATE TRIGGER fail_workflow_child_call_projection_%s BEFORE %s ON workflow_child_calls FOR EACH ROW EXECUTE FUNCTION fail_workflow_child_call_projection_write();',
                $operation,
                strtoupper($operation),
            ));
        }
    }

    private function restoreChildCallProjectionWrites(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS fail_workflow_child_call_projection_insert ON workflow_child_calls;');
        DB::unprepared('DROP TRIGGER IF EXISTS fail_workflow_child_call_projection_update ON workflow_child_calls;');
        DB::unprepared('DROP FUNCTION IF EXISTS fail_workflow_child_call_projection_write();');
    }

    /**
     * @param array<string, mixed> $fixture
     * @return array<string, mixed>
     */
    private static function canonicalSelectionFixtureProjection(array $fixture): array
    {
        foreach ($fixture['history'] as &$event) {
            if (! is_array($event) || ! is_array($event['payload']['task'] ?? null)) {
                continue;
            }

            // Eloquent's task connection name is the active database driver,
            // not durable worker-protocol history.
            unset($event['payload']['task']['connection']);
        }
        unset($event);

        return self::canonicalizeAssociativeMaps($fixture);
    }

    private static function canonicalizeAssociativeMaps(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalizeAssociativeMaps(...), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalizeAssociativeMaps($item);
        }

        return $value;
    }

    private function readyWorkflowTask(WorkflowRun $run): WorkflowTask
    {
        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        return $task;
    }

    private function createLeasedTask(WorkflowRun $run): WorkflowTask
    {
        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'external-worker-1',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    private function completeActivityForSequence(
        ActivityTaskBridge $activityBridge,
        WorkflowRun $run,
        int $sequence,
        mixed $result,
    ): void {
        /** @var ActivityExecution $execution */
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $sequence)
            ->sole();
        /** @var WorkflowTask $activityTask */
        $activityTask = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Activity->value)
            ->get()
            ->sole(static fn (WorkflowTask $candidate): bool =>
                ($candidate->payload['activity_execution_id'] ?? null) === $execution->id);
        $claim = $activityBridge->claim($activityTask->id, "canonical-selection-activity-{$sequence}");

        $this->assertNotNull($claim);
        $this->assertIsString($claim['activity_attempt_id']);
        $completed = $activityBridge->complete($claim['activity_attempt_id'], $result);
        $this->assertTrue($completed['recorded']);
    }

    /**
     * @return array<string, mixed>
     */
    private function selectionCancellationEntry(
        string $key,
        int $memberIndex,
        int $memberBase,
        int $memberSize = 1,
        int $groupIndex = 0,
        int $groupSize = 2,
    ): array {
        return [
            'parallel_group_id' => "select-calls:1:{$groupSize}",
            'parallel_group_kind' => 'mixed',
            'parallel_group_mode' => 'select',
            'parallel_group_base_sequence' => 1,
            'parallel_group_size' => $groupSize,
            'parallel_group_index' => $groupIndex,
            'selection_member_key' => $key,
            'selection_member_index' => $memberIndex,
            'selection_member_base_sequence' => $memberBase,
            'selection_member_size' => $memberSize,
            'selection_member_kind' => $memberSize > 1
                ? 'group'
                : (in_array($key, ['activity', 'child', 'timer', 'signal', 'condition'], true)
                    ? $key
                    : 'activity'),
        ];
    }

    private function recordSelectionDeadlineWinner(
        WorkflowRun $run,
        WorkflowTask $task,
        int $memberBase = 2,
        int $groupSize = 2,
    ): void {
        WorkflowHistoryEvent::record($run, HistoryEventType::SelectionResolved, [
            'selection_group_id' => "select-calls:1:{$groupSize}",
            'selection_group_base_sequence' => 1,
            'selection_group_size' => $groupSize,
            'member_key' => 'deadline',
            'member_index' => 1,
            'member_base_sequence' => $memberBase,
            'member_size' => 1,
            'operation_kind' => 'timer',
            'operation_identity' => "timer-{$memberBase}",
            'outcome' => 'completed',
        ], $task);
    }

    private function clearWorkflowStateForHistoryImport(): void
    {
        foreach ([
            'workflow_run_summaries',
            'workflow_run_waits',
            'workflow_run_timeline_entries',
            'workflow_run_timer_entries',
            'workflow_run_lineage_entries',
            'workflow_search_attributes',
            'workflow_memos',
            'workflow_history_events',
            'workflow_tasks',
            'activity_attempts',
            'activity_executions',
            'workflow_run_timers',
            'workflow_failures',
            'workflow_links',
            'workflow_signal_records',
            'workflow_updates',
            'workflow_commands',
            'workflow_runs',
            'workflow_instances',
        ] as $table) {
            DB::table($table)->delete();
        }
    }

    private function readyWorkflowTaskCount(WorkflowRun $run): int
    {
        return WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->count();
    }

    /**
     * @return array{exception: class-string, message: string}
     */
    private function replayNestedSelectionFailure(WorkflowRun $run): array
    {
        $workflowClass = BridgeNestedFailureSelectionWorkflow::class;
        $workflowType = 'nested-failure-selection';
        $run->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ])->save();
        WorkflowInstance::query()
            ->findOrFail($run->workflow_instance_id)
            ->forceFill([
                'workflow_class' => $workflowClass,
                'workflow_type' => $workflowType,
            ])->save();

        $replayed = (new QueryStateReplayer())->replayState(WorkflowRun::query()->findOrFail($run->id));

        $this->assertNull($replayed->current);
        $this->assertInstanceOf(BridgeNestedFailureSelectionWorkflow::class, $replayed->workflow);

        $history = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => [
                'id' => $event->id,
                'sequence' => $event->sequence,
                'event_type' => $event->event_type->value,
                'payload' => $event->payload,
                'recorded_at' => $event->recorded_at?->toJSON(),
            ])
            ->all();
        $fiberReplay = WorkflowFiberRunner::forClass(
            $workflowClass,
            $workflowType,
            $run->id,
            [],
            'avro',
            $history,
        )->step();

        $this->assertTrue($fiberReplay->completed);
        $this->assertSame($replayed->workflow->replayedFailure(), $fiberReplay->result);

        return $replayed->workflow->replayedFailure();
    }

    private function recordReceivedSignal(
        WorkflowRun $run,
        string $name = 'advance',
        ?string $waitId = 'signal-wait-race',
        array $arguments = ['Ada'],
    ): WorkflowSignal {
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $signalCommand = WorkflowCommand::record($instance, $run, [
            'command_type' => 'signal',
            'target_scope' => 'instance',
            'status' => 'accepted',
            'outcome' => 'signal_received',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => $name,
                'arguments' => $arguments,
            ]),
            'accepted_at' => now(),
        ]);

        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()->create([
            'workflow_command_id' => $signalCommand->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'target_scope' => 'instance',
            'resolved_workflow_run_id' => $run->id,
            'signal_name' => $name,
            'signal_wait_id' => $waitId,
            'status' => 'received',
            'outcome' => 'signal_received',
            'command_sequence' => $signalCommand->command_sequence,
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', $arguments),
            'received_at' => now(),
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::SignalReceived, [
            'workflow_command_id' => $signalCommand->id,
            'signal_id' => $signal->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'signal_name' => $name,
            'signal_wait_id' => $waitId,
            'arguments' => $signal->arguments,
            'payload_codec' => $signal->payload_codec,
        ], null, $signalCommand);

        return $signal;
    }

    private function makeDefinitionUnavailableWithDurableCommandContract(WorkflowRun $run): void
    {
        $instance = $this->makeDefinitionUnavailable($run);
        $workflowClass = (string) $run->workflow_class;
        $workflowType = (string) $run->workflow_type;

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'declared_queries' => [],
            'declared_query_contracts' => [],
            'declared_signals' => ['advance'],
            'declared_signal_contracts' => [[
                'name' => 'advance',
                'parameters' => [],
            ]],
            'declared_updates' => ['approve'],
            'declared_update_contracts' => [[
                'name' => 'approve',
                'parameters' => [],
            ]],
            'declared_entry_method' => 'handle',
            'declared_entry_mode' => 'canonical',
            'declared_entry_declaring_class' => $workflowClass,
        ]);
    }

    private function makeDefinitionUnavailable(WorkflowRun $run): WorkflowInstance
    {
        $workflowClass = 'Missing\\ExternalWorkerWorkflow';
        $workflowType = 'tests.external-worker-workflow';
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);

        $instance->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ])->save();
        $run->forceFill([
            'workflow_class' => $workflowClass,
            'workflow_type' => $workflowType,
        ])->save();

        $this->assertSame(
            WorkflowExecutionGate::BLOCKED_WORKFLOW_DEFINITION_UNAVAILABLE,
            WorkflowExecutionGate::blockedReason($run->fresh()),
        );

        return $instance;
    }

    /**
     * @return array{WorkflowRun, WorkflowTask}
     */
    private function createLeasedCooperativeCleanupRun(): array
    {
        Queue::fake();
        $run = $this->createWaitingRun();
        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'cleanup-worker',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);
        $request = WorkflowStub::load($run->workflow_instance_id)->requestCancellation('maintenance', 60);
        $this->assertTrue($request->accepted());

        return [$run->refresh(), $task];
    }

    private function createTypedReadyWorkflowTask(
        string $workflowType,
        string $namespace = 'tenant-a',
        array $taskAttributes = []
    ): WorkflowTask {
        $run = $this->createWaitingRun($namespace);
        $run->forceFill([
            'workflow_type' => $workflowType,
        ])->save();

        return WorkflowTask::query()->create(array_replace([
            'workflow_run_id' => $run->id,
            'namespace' => $namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now()
                ->subMinute(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'typed-work',
            'compatibility' => 'build-a',
        ], $taskAttributes))->refresh();
    }

    private function createWaitingRun(?string $namespace = null): WorkflowRun
    {
        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()->create([
            'workflow_class' => TestGreetingWorkflow::class,
            'workflow_type' => 'test-greeting-workflow',
            'namespace' => $namespace,
            'run_count' => 1,
            'reserved_at' => now()
                ->subMinute(),
            'started_at' => now()
                ->subMinute(),
        ]);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->create([
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => TestGreetingWorkflow::class,
            'workflow_type' => 'test-greeting-workflow',
            'namespace' => $namespace,
            'status' => RunStatus::Waiting->value,
            'arguments' => Serializer::serialize(['Taylor']),
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'started_at' => now()
                ->subMinute(),
            'last_progress_at' => now()
                ->subSeconds(30),
        ]);

        $instance->forceFill([
            'current_run_id' => $run->id,
        ])->save();

        return $run;
    }

    private function assertHistoryBudgetPressureResponses(string $dimension): void
    {
        config()->set('workflows.v2.history_budget.continue_as_new_event_threshold', 1_000_000);
        config()
            ->set('workflows.v2.history_budget.continue_as_new_size_bytes_threshold', 1_000_000_000);
        config()
            ->set('workflows.v2.history_budget.continue_as_new_fan_out_threshold', 1_000_000);

        match ($dimension) {
            HistoryBudget::DIMENSION_EVENT_COUNT => config()->set(
                'workflows.v2.history_budget.continue_as_new_event_threshold',
                1,
            ),
            HistoryBudget::DIMENSION_SIZE_BYTES => config()->set(
                'workflows.v2.history_budget.continue_as_new_size_bytes_threshold',
                1,
            ),
            HistoryBudget::DIMENSION_FAN_OUT => config()->set(
                'workflows.v2.history_budget.continue_as_new_fan_out_threshold',
                10,
            ),
            default => throw new RuntimeException("Unknown history budget dimension [{$dimension}]."),
        };

        $run = $this->createWaitingRun();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'redis',
            'queue' => 'default',
            'compatibility' => 'build-a',
        ]);

        $payload = [
            'sequence' => 1,
            'result' => str_repeat('history-budget-byte-pressure-', 4),
        ];
        $eventType = HistoryEventType::SideEffectRecorded;

        if ($dimension === HistoryBudget::DIMENSION_FAN_OUT) {
            $eventType = HistoryEventType::ActivityScheduled;
            $payload = [
                'sequence' => 1,
                'activity_type' => 'history-budget-fan-out',
                'parallel_group_id' => 'history-budget-group',
                'parallel_group_kind' => 'all',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 12,
                'parallel_group_index' => 0,
            ];
        }

        WorkflowHistoryEvent::record($run, $eventType, $payload, $task);

        $expected = HistoryBudget::forRun($run);
        $this->assertSame(1, $expected['history_event_count']);
        $this->assertGreaterThan(0, $expected['history_size_bytes']);
        $this->assertSame($dimension === HistoryBudget::DIMENSION_FAN_OUT ? 12 : 0, $expected['history_fan_out']);
        $this->assertTrue($expected['continue_as_new_recommended']);
        $this->assertSame(HistoryBudget::PRESSURE_CONTINUE_AS_NEW_RECOMMENDED, $expected['pressure']);
        $this->assertSame([$dimension], $expected['pressure_dimensions']);

        $this->createHistoryBudgetSummary(
            $run,
            $expected['history_event_count'],
            $expected['history_size_bytes'],
            $expected['history_fan_out'],
        );

        $fullResponse = $this->bridge->historyPayload($task->id);
        $paginatedResponse = $this->bridge->historyPayloadPaginated($task->id);

        $this->assertIsArray($fullResponse);
        $this->assertIsArray($paginatedResponse);
        $this->assertSame(WorkerHistoryPayloadContract::FULL_RESPONSE_REQUIRED_FIELDS, array_keys($fullResponse));
        $this->assertSame(
            WorkerHistoryPayloadContract::PAGINATED_RESPONSE_REQUIRED_FIELDS,
            array_keys($paginatedResponse),
        );
        $this->assertHistoryBudgetResponseMatches($expected, $fullResponse);
        $this->assertHistoryBudgetResponseMatches($expected, $paginatedResponse);
    }

    /**
     * @param array{
     *     history_event_count: int,
     *     history_size_bytes: int,
     *     history_fan_out: int,
     *     continue_as_new_recommended: bool,
     *     pressure: string,
     *     pressure_dimensions: list<string>
     * } $expected
     * @param array<string, mixed> $response
     */
    private function assertHistoryBudgetResponseMatches(array $expected, array $response): void
    {
        foreach (WorkerHistoryPayloadContract::fromBudget($expected) as $field => $value) {
            $this->assertArrayHasKey($field, $response);
            $this->assertSame($value, $response[$field]);
        }
    }

    /**
     * @return array{
     *     history_event_count: int,
     *     history_size_bytes: int,
     *     history_fan_out: int,
     *     continue_as_new_recommended: bool,
     *     pressure: string,
     *     pressure_dimensions: list<string>
     * }
     */
    private function recordClaimHistory(WorkflowRun $run, WorkflowTask $task, int $eventCount): array
    {
        for ($sequence = 1; $sequence <= $eventCount; $sequence++) {
            if ($sequence === 1) {
                WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
                    'sequence' => $sequence,
                    'activity_type' => 'bounded-claim-activity',
                    'parallel_group_id' => 'bounded-claim-group',
                    'parallel_group_kind' => 'all',
                    'parallel_group_base_sequence' => 1,
                    'parallel_group_size' => 17,
                    'parallel_group_index' => 0,
                ], $task);

                continue;
            }

            WorkflowHistoryEvent::record($run, HistoryEventType::SideEffectRecorded, [
                'sequence' => $sequence,
                'result' => "bounded-claim-value-{$sequence}",
            ], $task);
        }

        $budget = HistoryBudget::forRun($run);
        $run->unsetRelation('historyEvents');

        return $budget;
    }

    private function createClaimProjectionCardinality(WorkflowRun $run, int $cardinality): void
    {
        for ($index = 1; $index <= $cardinality; $index++) {
            WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Completed->value,
                'available_at' => now()
                    ->subMinute(),
                'payload' => [],
                'connection' => 'redis',
                'queue' => 'default',
                'compatibility' => 'build-a',
            ]);

            ActivityExecution::query()->create([
                'workflow_run_id' => $run->id,
                'sequence' => $index,
                'activity_class' => 'BoundedClaimActivity',
                'activity_type' => 'bounded-claim-activity',
                'status' => ActivityStatus::Completed->value,
                'started_at' => now()
                    ->subMinutes(2),
                'closed_at' => now()
                    ->subMinute(),
            ]);

            WorkflowFailure::query()->create([
                'workflow_run_id' => $run->id,
                'source_kind' => 'activity_execution',
                'source_id' => sprintf('claim-activity-%d', $index),
                'propagation_kind' => 'activity',
                'failure_category' => FailureCategory::Activity->value,
                'handled' => true,
                'exception_class' => RuntimeException::class,
                'message' => sprintf('Handled claim projection failure %d', $index),
                'file' => __FILE__,
                'line' => __LINE__,
            ]);
        }
    }

    private function createHistoryBudgetSummary(
        WorkflowRun $run,
        int $historyEventCount,
        int $historySizeBytes,
        int $historyFanOut,
    ): WorkflowRunSummary {
        /** @var WorkflowRunSummary $summary */
        $summary = WorkflowRunSummary::query()->create([
            'id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'run_number' => $run->run_number,
            'is_current_run' => true,
            'class' => $run->workflow_class,
            'workflow_type' => $run->workflow_type,
            'namespace' => $run->namespace,
            'status' => $run->status->value,
            'status_bucket' => $run->status->statusBucket()
->value,
            'history_event_count' => $historyEventCount,
            'history_size_bytes' => $historySizeBytes,
            'history_fan_out' => $historyFanOut,
        ]);

        return $summary;
    }

    private function makeStorageRoot(): string
    {
        $this->storageRoot = sys_get_temp_dir() . '/dw-workflow-task-bridge-' . bin2hex(random_bytes(6));

        return $this->storageRoot;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = scandir($directory);

        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }

    private function createSearchAttribute(WorkflowRun $run, string $key, mixed $value): void
    {
        $attribute = new WorkflowSearchAttribute([
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'key' => $key,
        ]);
        $attribute->setTypedValueWithInference($value);
        $attribute->upserted_at_sequence = 0;
        $attribute->inherited_from_parent = false;
        $attribute->save();
    }
}

final class ConfiguredBridgeWorkflowRunSummary extends WorkflowRunSummary
{
    public static int $retrievedCount = 0;

    protected static function booted(): void
    {
        static::retrieved(static function (): void {
            self::$retrievedCount++;
        });
    }
}

final class NamespacedExternalPayloadStoragePolicy implements ExternalPayloadStoragePolicy
{
    /**
     * @var list<string|null>
     */
    public array $driverNamespaces = [];

    public function __construct(
        private readonly ExternalPayloadStorageDriver $driver,
        private readonly string $namespace,
    ) {
    }

    public function driverFor(?string $namespace): ?ExternalPayloadStorageDriver
    {
        $this->driverNamespaces[] = $namespace;

        return $namespace === $this->namespace ? $this->driver : null;
    }

    public function thresholdBytesFor(?string $namespace): ?int
    {
        return $namespace === $this->namespace ? 1 : null;
    }
}

final class BridgeHistorySequenceWorkflow extends V2Workflow
{
    public function handle(string $input): mixed
    {
        $first = V2Workflow::activity('demo.first', $input);

        return V2Workflow::activity('demo.second', $first);
    }
}

final class BridgeNestedFailureSelectionWorkflow extends V2Workflow
{
    /**
     * @var array{exception: class-string, message: string}
     */
    private array $replayedFailure = [];

    /**
     * @return array{exception: class-string, message: string}
     */
    public function handle(): array
    {
        $selected = V2Workflow::select([
            'nested' => static fn () => V2Workflow::all([
                static fn () => V2Workflow::activity('nested-0'),
                static fn () => V2Workflow::activity('nested-1'),
            ]),
            'deadline' => static fn () => V2Workflow::timer(0),
        ]);
        $selected->handles['nested']->cancel();

        try {
            $selected->handles['nested']->await();
        } catch (RuntimeException $exception) {
            return $this->replayedFailure = [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ];
        }

        throw new RuntimeException('Expected the durable nested activity failure to replay.');
    }

    /**
     * @return array{exception: class-string, message: string}
     */
    public function replayedFailure(): array
    {
        return $this->replayedFailure;
    }
}

#[Type('bridge-protocol-signal-replay-workflow')]
#[Signal('increment')]
final class BridgeProtocolSignalReplayWorkflow extends V2Workflow
{
    private static int $lastCount = 0;

    private int $count = 0;

    public static function reset(): void
    {
        self::$lastCount = 0;
    }

    public static function lastCount(): int
    {
        return self::$lastCount;
    }

    public function handle(): mixed
    {
        while (true) {
            $this->count += (int) V2Workflow::awaitSignal('increment');
            self::$lastCount = $this->count;
        }
    }
}
