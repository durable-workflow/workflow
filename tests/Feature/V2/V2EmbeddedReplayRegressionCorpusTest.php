<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use DateTimeImmutable;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\Uid\Ulid;
use Tests\Fixtures\V2\TestFanOutPayloadActivity;
use Tests\Fixtures\V2\TestFanOutPayloadChildWorkflow;
use Tests\Fixtures\V2\TestGreetingActivity;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\Fixtures\V2\TestLocalActivityWorkflow;
use Tests\Fixtures\V2\TestParallelGreetingChildrenWorkflow;
use Tests\Fixtures\V2\TestParallelMultipleActivityFailureWorkflow;
use Tests\Fixtures\V2\TestParallelSettlementWorkflow;
use Tests\Fixtures\V2\TestQueryReplayGuardActivity;
use Tests\Fixtures\V2\TestRedriveFractionalClockWorkflow;
use Tests\Fixtures\V2\TestReorderedReplayWorkflow;
use Tests\Fixtures\V2\TestRepeatedPatchClockWorkflow;
use Tests\Fixtures\V2\TestSinglePatchReplayWorkflow;
use Tests\Fixtures\V2\TestTimerWorkflow;
use Tests\Fixtures\V2\TestVersionPendingRangeRepairWorkflow;
use Tests\Fixtures\V2\TestVersionRangeRepairActivity;
use Tests\Support\NexusCallerDeliveryScenario;
use Tests\Support\ProtectedReplayFixture;
use Tests\TestCase;
use Throwable;
use Workflow\Serializers\Serializer;
use Workflow\V2\Activity;
use Workflow\V2\Contracts\ActivityTaskBridge;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Contracts\OperatorObservabilityRepository;
use Workflow\V2\Contracts\ProtocolAwareWorkflowTaskBridge;
use Workflow\V2\Contracts\ServiceControlPlane;
use Workflow\V2\Contracts\WorkflowControlPlane;
use Workflow\V2\Contracts\WorkflowServiceOperationAuthorizer;
use Workflow\V2\Contracts\WorkflowTaskBridge;
use Workflow\V2\Enums\CancellationPolicy;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\ScheduleOverlapPolicy;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Events\WorkflowStarted;
use Workflow\V2\Exceptions\ActivityRetryPolicyMismatchException;
use Workflow\V2\Exceptions\HistoryEventShapeMismatchException;
use Workflow\V2\Exceptions\StructuralLimitExceededException;
use Workflow\V2\Exceptions\VersionRangeMismatchException;
use Workflow\V2\Exceptions\WorkflowEntryArgumentsMismatchException;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunServiceCall;
use Workflow\V2\Jobs\RunTimerTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowChildCall;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowMemo;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowSchedule;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowService;
use Workflow\V2\Models\WorkflowServiceCall;
use Workflow\V2\Models\WorkflowServiceCallDispatch;
use Workflow\V2\Models\WorkflowServiceEndpoint;
use Workflow\V2\Models\WorkflowServiceOperation;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimelineEntry;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\StartOptions;
use Workflow\V2\Support\ActivityCall;
use Workflow\V2\Support\ActivityCancellationAcknowledgement;
use Workflow\V2\Support\ActivityReplayIdentity;
use Workflow\V2\Support\BundleIntegrityVerifier;
use Workflow\V2\Support\CancellationScopeDelivery;
use Workflow\V2\Support\CancellationScopeHistory;
use Workflow\V2\Support\CancellationScopeRequests;
use Workflow\V2\Support\ChildRunHistory;
use Workflow\V2\Support\ConditionWaits;
use Workflow\V2\Support\DefaultHistoryProjectionRole;
use Workflow\V2\Support\DefaultServiceControlPlane;
use Workflow\V2\Support\DefaultWorkflowTaskBridge;
use Workflow\V2\Support\EmbeddedV2HistoryImport;
use Workflow\V2\Support\FailedRunRedriveEligibility;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\MemoPayload;
use Workflow\V2\Support\MessageStreamCursor;
use Workflow\V2\Support\ParallelChildGroup;
use Workflow\V2\Support\QueryStateReplayer;
use Workflow\V2\Support\ReplayDiff;
use Workflow\V2\Support\RunActivityView;
use Workflow\V2\Support\RunDetailView;
use Workflow\V2\Support\RunLineageView;
use Workflow\V2\Support\RunSummaryProjector;
use Workflow\V2\Support\RunTimelineProjector;
use Workflow\V2\Support\RunWaitProjector;
use Workflow\V2\Support\ScheduleManager;
use Workflow\V2\Support\ServiceCallPrincipal;
use Workflow\V2\Support\ServiceCallScheduler;
use Workflow\V2\Support\SignalWaits;
use Workflow\V2\Support\TaskRepairPolicy;
use Workflow\V2\Support\VersionUsageQuery;
use Workflow\V2\Support\WorkerProtocolVersion;
use Workflow\V2\Support\WorkflowCommandNormalizer;
use Workflow\V2\Support\WorkflowDefinition;
use Workflow\V2\Support\WorkflowDefinitionFingerprint;
use Workflow\V2\Support\WorkflowExecutionGate;
use Workflow\V2\Support\WorkflowFiberRunner;
use Workflow\V2\Support\WorkflowReplayer;
use Workflow\V2\Support\WorkflowRunRetentionCleanup;
use Workflow\V2\Support\WorkflowStep;
use Workflow\V2\Support\WorkflowStepHistory;
use Workflow\V2\Support\WorkflowTaskPayload;
use Workflow\V2\Support\WorkflowTaskTurns;
use Workflow\V2\TaskWatchdog;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

final class V2EmbeddedReplayRegressionCorpusTest extends TestCase
{
    use NexusCallerDeliveryScenario;

    private const FIXTURE_DIR = __DIR__ . '/../../Fixtures/V2/ReplayRegression';

    private int $workflowNumber = 0;

    public function testSelectionChildAwaitCorpusRetainsOriginalMemberAcrossReplay(): void
    {
        $path = self::FIXTURE_DIR . '/selection-child-await-history.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The selection child await evidence is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['selection_child_await'];
        self::stopWorkers();
        $this->clearWorkflowState();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $parent->start(...$fixture['workflow']['arguments']);
        $runId = $parent->runId();
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        foreach ($scenario['signals'] as $signal => $value) {
            $parent->signal($signal, $value);
            $this->runReadyTaskOfType($runId, TaskType::Workflow);
        }

        $records = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', HistoryEventType::ChildWorkflowAwaited)
            ->orderBy('sequence');
        $waiting = (clone $records)->sole();
        $this->assertSame($scenario['statuses'][0], $waiting->payload['selection_handle']['status']);

        // Replay the parked run through another task before its child finishes.
        $run = WorkflowRun::query()->findOrFail($runId);
        WorkflowTask::query()->create([
            'workflow_run_id' => $runId,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow,
            'status' => TaskStatus::Ready,
            'available_at' => now(),
            'payload' => [],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $this->assertSame($waiting->id, (clone $records)->sole()->id);

        $child = WorkflowLink::query()->where('parent_workflow_run_id', $runId)
            ->where('link_type', 'child_workflow')
            ->sole();
        $this->runReadyTaskOfType($child->child_workflow_run_id, TaskType::Workflow);
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $this->assertSame($scenario['result'], $parent->refresh()->output());

        $events = $records->get();
        $this->assertSame($scenario['statuses'], $events->pluck('payload.selection_handle.status')->all());
        foreach ($events as $event) {
            $this->assertArrayNotHasKey('sequence', $event->payload);
            $this->assertArrayContains($scenario['member'], $event->payload['selection_handle'], $fixture['id']);
        }
    }

    public function testVersionUsageCorpusAlsoExecutesDeclaredReplayConsumers(): void
    {
        $path = self::FIXTURE_DIR . '/version-usage-retained-reused-decision.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retained version-usage evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
            'app.key' => 'version-usage-corpus-signing-key',
        ]);
        $this->assertVersionUsageRetainedDecision($fixture);
    }

    public function testEntityReferenceAttemptCorpusLoadsCurrentStateAndNeverLoadsOnReplay(): void
    {
        $path = self::FIXTURE_DIR . '/entity-reference-attempt-current-state.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The entity reference attempt evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['entity_reference_attempt'];
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
            'workflows.v2.entity_references' => [
                $scenario['logical_type'] => [
                    'entity_class' => \Tests\Fixtures\V2\EntityReferences\Order::class,
                    'adapter' => \Tests\Fixtures\V2\EntityReferences\OrderReferenceAdapter::class,
                    'resolver' => \Tests\Fixtures\V2\EntityReferences\OrderReferenceResolver::class,
                ],
            ],
        ]);
        \Tests\Fixtures\V2\EntityReferences\OrderRepository::reset();
        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-entity-reference');
        $stub->start(...$fixture['workflow']['arguments']);
        $runId = $stub->runId();
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $execution = ActivityExecution::query()->where('workflow_run_id', $runId)->sole();
        $this->assertSame($scenario['recorded_positions'], $execution->activity_options['entity_reference_positions']);
        $this->assertSame([
            'type' => $scenario['logical_type'],
            'id' => $scenario['entity_id'],
            'version' => 1,
        ], $execution->activityArguments()[0]);
        \Tests\Fixtures\V2\EntityReferences\OrderRepository::save(new \Tests\Fixtures\V2\EntityReferences\Order(
            $scenario['entity_id'],
            $scenario['state_at_attempt'],
        ));
        $this->runReadyTaskOfType($runId, TaskType::Activity);
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $this->assertSame($scenario['expected_result'], $stub->refresh()->output());
        (new WorkflowReplayer())->replay(WorkflowRun::query()->findOrFail($runId));
        $this->assertSame($scenario['loads_after_replay'], \Tests\Fixtures\V2\EntityReferences\OrderRepository::$loads);
        $this->assertSame([0], \Tests\Fixtures\V2\EntityReferences\OrderRepository::$transactionLevels);
    }

    public function testImportedChildLineageCorpusDoesNotAttachAnUnrelatedLaterRun(): void
    {
        $path = self::FIXTURE_DIR . '/imported-child-lineage-requires-owned-edge.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retained imported-lineage evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
        ]);
        $this->clearWorkflowState();
        $parent = $this->createRunFromFixture($fixture);
        $bundle = HistoryExport::forRun($parent->fresh());
        $this->assertCount(1, $bundle['links']['children']);
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle, [
            'namespace' => 'lineage-import',
        ])['status']);
        $this->assertSame(0, WorkflowLink::query()->count());
        $identity = $fixture['history'][2]['payload'];
        WorkflowInstance::query()->create([
            'id' => $identity['child_workflow_instance_id'],
            'namespace' => 'lineage-import',
            'workflow_type' => 'unrelated-later',
            'workflow_class' => 'unrelated-later',
            'current_run_id' => $identity['child_workflow_run_id'],
            'run_count' => 1,
        ]);
        WorkflowRun::query()->create([
            'id' => $identity['child_workflow_run_id'],
            'workflow_instance_id' => $identity['child_workflow_instance_id'],
            'namespace' => 'lineage-import',
            'workflow_type' => 'unrelated-later',
            'workflow_class' => 'unrelated-later',
            'run_number' => 1,
            'status' => RunStatus::Waiting,
            'payload_codec' => $fixture['workflow']['payload_codec'],
            'arguments' => Serializer::serialize([]),
        ]);
        $imported = WorkflowRun::query()->findOrFail($parent->id);
        $this->assertNull(ChildRunHistory::childRunForSequence($imported, 1));
        foreach ([RunDetailView::forRun($imported->fresh()), HistoryExport::forRun($imported->fresh())] as $view) {
            $this->assertStringNotContainsString('unrelated-later', json_encode($view, JSON_THROW_ON_ERROR));
        }
    }

    public function testRetentionPrunedRunExportCorpusIsNeverCompleteHistory(): void
    {
        $path = self::FIXTURE_DIR . '/retention-pruned-run-export.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retention-pruned export evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['retention_pruned_export'];
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
        ]);

        foreach ($scenario['terminal_statuses'] as $status) {
            $this->clearWorkflowState();
            $run = $this->createRunFromFixture($fixture);
            $run->forceFill([
                'status' => RunStatus::from($status),
                'closed_at' => now(),
            ])->save();

            $full = HistoryExport::forRun($run->fresh());
            $this->assertTrue($full['history_complete'], $status);
            $this->assertNotSame([], $full['history_events'], $status);

            WorkflowRunRetentionCleanup::pruneRun($run->id);
            $pruned = HistoryExport::forRun(WorkflowRun::query()->findOrFail($run->id));

            $this->assertFalse($pruned['history_complete'], $status);
            $this->assertSame($status, $pruned['workflow']['status']);
            $this->assertSame('pruned', $pruned['workflow']['details_state'] ?? null, $status);
            $this->assertNotNull($pruned['workflow']['details_pruned_at'] ?? null, $status);
            $this->assertSame([], $pruned['history_events'], $status);
            $this->assertNotSame($full['dedupe_key'], $pruned['dedupe_key'], $status);
            $this->assertStringStartsWith($full['dedupe_key'] . ':details-pruned:', $pruned['dedupe_key']);
            $this->assertContains(
                $scenario['pruned_verification_rule'],
                array_column(BundleIntegrityVerifier::verify($pruned)['findings'], 'rule'),
                $status,
            );
            $this->assertContains(
                $scenario['pruned_import_rule'],
                array_column(EmbeddedV2HistoryImport::import($pruned, [
                    'dry_run' => true,
                ])['eligibility']['errors'], 'rule'),
                $status,
            );
        }
    }

    public function testRedriveStartVisibilityCorpusCarriesToTheSuccessor(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-start-visibility-carryover.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive start-visibility evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_start_visibility'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-visibility');
        $stub->start(...[
            ...$fixture['workflow']['arguments'],
            StartOptions::rejectDuplicate()
                ->withMemo($scenario['memo'])
                ->withSearchAttributes($scenario['search_attributes']),
        ]);
        $this->assertTrue($stub->refresh()->failed());
        $source = WorkflowRun::query()->findOrFail($stub->runId());

        $result = app(WorkflowControlPlane::class)->redrive($source->workflow_instance_id, $source->id);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame($source->typedMemos(), $successor->typedMemos());
        $this->assertSame($source->typedSearchAttributes(), $successor->typedSearchAttributes());
        $this->assertSame(
            $scenario['search_attributes']['region'],
            $successor->typedSearchAttributes()['region'] ?? null
        );
    }

    public function testTimeoutCleanupOutcomeCorpusEndsTimedOutWithEachOutcome(): void
    {
        $path = self::FIXTURE_DIR . '/timeout-cleanup-outcome-recorded.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The timeout cleanup outcome evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['timeout_cleanup_outcome'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        foreach ($scenario['outcomes'] as $mode => $outcome) {
            $this->travelTo(now()->startOfSecond());
            $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-timeout-cleanup-' . $mode);
            $stub->start($mode, new StartOptions(
                executionTimeoutSeconds: $scenario['execution_timeout_seconds'],
                timeoutCleanupSeconds: $scenario['timeout_cleanup_seconds'],
            ));
            $runId = $stub->runId();
            $this->runReadyTaskOfType($runId, TaskType::Workflow);
            $workSeconds = $scenario['execution_timeout_seconds'] - $scenario['timeout_cleanup_seconds'];
            $this->travel($workSeconds + 1)
                ->seconds();
            \Workflow\V2\TaskWatchdog::runPass(runIds: [$runId]);
            $this->runReadyTaskOfType($runId, TaskType::Workflow);
            if ($outcome === 'expired') {
                $this->travel($scenario['timeout_cleanup_seconds'])->seconds();
                \Workflow\V2\TaskWatchdog::runPass(runIds: [$runId]);
            }

            $terminal = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)->orderByDesc(
                'sequence'
            )->firstOrFail();
            $this->assertSame(HistoryEventType::WorkflowTimedOut, $terminal->event_type, $mode);
            $this->assertSame($outcome, $terminal->payload['timeout_cleanup']['outcome'] ?? null, $mode);
            $this->assertTrue(WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::WorkflowTimeoutCleanupStarted->value)
                ->exists(), $mode);
        }
    }

    public function testTimeoutCleanupObservationCorpusKeepsTheRecordedClockAndOutcome(): void
    {
        $path = self::FIXTURE_DIR . '/timeout-cleanup-observation-preempted.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The timeout cleanup observation evidence is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['observation'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $this->travelTo(Carbon::parse($fixture['history'][0]['recorded_at']));
        $stub = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $stub->start($fixture['workflow']['arguments'][0], new StartOptions(
            executionTimeoutSeconds: $scenario['execution_timeout_seconds'],
            runTimeoutSeconds: $scenario['run_timeout_seconds'],
            timeoutCleanupSeconds: $scenario['timeout_cleanup_seconds'],
        ));
        $runId = $stub->runId();
        $this->runReadyTaskOfType($runId, TaskType::Workflow);

        $this->travel($scenario['detect_after_seconds'])->seconds();
        TaskWatchdog::runPass(runIds: [$runId]);
        $run = WorkflowRun::query()->findOrFail($runId);
        $observer = $this->app->make(OperatorObservabilityRepository::class);
        $controlPlane = $this->app->make(WorkflowControlPlane::class);
        $description = $controlPlane->describe($run->workflow_instance_id, [
            'run_id' => $runId,
        ]);
        $this->assertSame($scenario['running'], $description['run']['timeout_cleanup'] ?? null);
        // The bounded Waterline endpoint selects identity, status and ordinary deadlines only.
        $partialRun = WorkflowRun::query()->findOrFail($runId, [
            'id', 'workflow_instance_id', 'namespace', 'workflow_type', 'workflow_class', 'run_number', 'status',
            'execution_deadline_at', 'run_deadline_at',
        ]);
        $this->assertSame($scenario['running'], $observer->runObservation($partialRun)['timeout_cleanup'] ?? null);

        $this->travel(1)
            ->seconds();
        $stub->refresh()
            ->terminate('Operator stopped cleanup');
        $run->refresh();
        $this->assertSame(RunStatus::Terminated, $run->status);
        $description = $controlPlane->describe($run->workflow_instance_id, [
            'run_id' => $runId,
        ]);
        $this->assertEquals($scenario['terminal'], $description['run']['timeout_cleanup'] ?? null);
        $this->assertEquals($scenario['terminal'], $observer->runDetail($run)['timeout_cleanup'] ?? null);
    }

    public function testTimeoutCleanupSummaryCorpusListsTheRecordedOutcome(): void
    {
        $path = self::FIXTURE_DIR . '/timeout-cleanup-summary-listed.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The timeout cleanup summary evidence is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['summary'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $this->travelTo(Carbon::parse($fixture['history'][0]['recorded_at']));
        $stub = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $stub->start($fixture['workflow']['arguments'][0], new StartOptions(
            executionTimeoutSeconds: $scenario['execution_timeout_seconds'],
            timeoutCleanupSeconds: $scenario['timeout_cleanup_seconds'],
        ));
        $runId = $stub->runId();
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $observer = $this->app->make(OperatorObservabilityRepository::class);
        $listed = static fn (): mixed => $observer->listItem(
            WorkflowRunSummary::query()->findOrFail($runId)
        )['timeout_cleanup'];
        $this->assertNull($listed());

        // The watchdog enters cleanup and projects the run.
        $this->travel($scenario['detect_after_seconds'])->seconds();
        TaskWatchdog::runPass(runIds: [$runId]);
        $this->assertEquals($scenario['running'], $listed());

        // The cleanup turn returns; the close projects the recorded outcome.
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $this->assertSame(RunStatus::Failed, WorkflowRun::query()->findOrFail($runId)->status);
        $this->assertEquals($scenario['terminal'], $listed());
        $this->assertEquals(
            $scenario['terminal'],
            WorkflowRunSummary::query()->findOrFail($runId)->toArray()['timeout_cleanup']
        );
    }

    public function testTimeoutCleanupTaskExpiryCorpusKeepsTheOutcome(): void
    {
        $path = self::FIXTURE_DIR . '/timeout-cleanup-task-expiry.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The timeout cleanup task expiry evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['timeout_cleanup_task_expiry'];
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        $this->travelTo(now()->startOfSecond());
        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-timeout-cleanup-task-expiry');
        $stub->start($fixture['workflow']['arguments'][0], new StartOptions(
            executionTimeoutSeconds: $scenario['execution_timeout_seconds'],
            timeoutCleanupSeconds: $scenario['timeout_cleanup_seconds'],
        ));
        $runId = $stub->runId();
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $this->travel($scenario['detect_after_seconds'])->seconds();
        \Workflow\V2\TaskWatchdog::runPass(runIds: [$runId]);
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $run = WorkflowRun::query()->findOrFail($runId);
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $runId,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow,
            'status' => TaskStatus::Ready,
            'available_at' => now(),
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
            'payload' => [
                'reason' => 'cleanup_resume',
            ],
        ]);
        $this->travel($scenario['execution_timeout_seconds'] - $scenario['detect_after_seconds'])->seconds();
        // The embedded task boundary must agree with watchdog expiry.
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        $terminal = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)->orderByDesc(
            'sequence'
        )->firstOrFail();
        $this->assertSame(HistoryEventType::WorkflowTimedOut, $terminal->event_type);
        $this->assertSame($scenario['outcome'], $terminal->payload['timeout_cleanup']['outcome'] ?? null);
        $this->assertSame(
            $run->execution_deadline_at->toIso8601String(),
            $terminal->payload['timeout_cleanup']['cleanup_deadline_at'] ?? null
        );
    }

    /**
     * An ordinary run past its execution deadline whose workflow task is
     * Ready and unclaimed is closed by the watchdog with the history the
     * evidence records, instead of staying open (#1116).
     */
    public function testLegacyDeadlineCloseCorpusClosesAnUnclaimedRun(): void
    {
        $path = self::FIXTURE_DIR . '/legacy-deadline-close-batched-cancellations.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The legacy deadline close evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['legacy_deadline_close'];
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        $this->travelTo(now()->startOfSecond());
        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-legacy-deadline-close');
        $stub->start(...[
            ...$fixture['workflow']['arguments'],
            new StartOptions(executionTimeoutSeconds: $scenario['execution_timeout_seconds']),
        ]);
        $runId = $stub->runId();
        $this->runReadyTaskOfType($runId, TaskType::Workflow);
        $this->travel($scenario['execution_timeout_seconds'] + 1)->seconds();

        // The first pass gives the run a deadline task no worker claims; the
        // next pass must not leave the run open behind it.
        TaskWatchdog::runPass(runIds: [$runId]);
        TaskWatchdog::runPass(runIds: [$runId]);

        $run = WorkflowRun::query()->findOrFail($runId);
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('timed_out', $run->closed_reason);
        $this->assertSame(0, WorkflowTask::query()->where('workflow_run_id', $runId)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])->count());
        $this->assertSame(
            array_map(static fn (array $event): array => [
                $event['event_type'],
                $event['payload']['sequence'] ?? null,
            ], $fixture['history']),
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', '!=', HistoryEventType::StartAccepted->value)
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): array => [
                    $event->event_type->value,
                    $event->payload['sequence'] ?? null,
                ])
                ->values()
                ->all(),
        );
    }

    /**
     * A terminate-policy child's whole terminate is charged to the deadline
     * close that runs it (#1290): under a 20-row limit the close records the
     * parent's timeout alone and the settlement terminates the child, with
     * the single close's history.
     */
    public function testDeadlineCloseCorpusChargesAChildItsTerminate(): void
    {
        $path = self::FIXTURE_DIR . '/deadline-close-child-charged-its-terminate.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The deadline close child cascade evidence is absent from the baseline.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['deadline_close_child_cascade'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $this->travelTo(now()->startOfSecond());
        $parent = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $parent->start(...[
            ...$fixture['workflow']['arguments'],
            new StartOptions(executionTimeoutSeconds: $scenario['execution_timeout_seconds']),
        ]);
        $parentRunId = $parent->runId();
        $this->runReadyTaskOfType($parentRunId, TaskType::Workflow);
        $childRunId = (string) WorkflowLink::query()->where('parent_workflow_run_id', $parentRunId)
            ->where('link_type', 'child_workflow')
            ->value('child_workflow_run_id');
        $this->runReadyTaskOfType($childRunId, TaskType::Workflow);
        $this->travel($scenario['execution_timeout_seconds'] + 1)->seconds();
        config([
            'workflows.v2.structural_limits.history_transaction_size' => 0,
            'workflows.v2.structural_limits.completion_rows' => $scenario['completion_rows'],
        ]);
        $history = static fn (string $runId): array => WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $runId)
            ->where('event_type', '!=', HistoryEventType::StartAccepted->value)
            ->orderBy('sequence')
            ->pluck('event_type')
            ->map(static fn (HistoryEventType $type): string => $type->value)
            ->all();

        // Which top-level transaction wrote each of the parent's close events.
        $transaction = 0;
        $writtenIn = [];
        $recording = true;
        Event::listen(
            \Illuminate\Database\Events\TransactionBeginning::class,
            static function ($began) use (&$transaction, &$recording): void {
                if ($recording && $began->connection->transactionLevel() === 1) {
                    ++$transaction;
                }
            }
        );
        DB::listen(static function (QueryExecuted $query) use (&$transaction, &$writtenIn, &$recording): void {
            if (! $recording || ! str_contains(strtolower($query->sql), 'insert into')
                || ! str_contains($query->sql, 'workflow_history_events')) {
                return;
            }
            foreach (['WorkflowTimedOut', 'ParentClosePolicyApplied'] as $type) {
                if (in_array($type, $query->bindings, true)) {
                    $writtenIn[$type] = $transaction;
                }
            }
        });

        // The watchdog closes the parent, first giving it a workflow task if
        // it has none, and continues the held settlement.
        try {
            for ($passes = 0; $passes < 3 && count($writtenIn) < 2; ++$passes) {
                TaskWatchdog::runPass(runIds: [$parentRunId]);
            }
        } finally {
            $recording = false;
        }

        $this->assertSame(RunStatus::Failed, WorkflowRun::query()->findOrFail($parentRunId)->status);
        $this->assertSame($scenario['parent_history_after_settlement'], $history($parentRunId));
        // The close did not terminate the child: its terminate does not fit
        // what the close leaves of the limit, so a settlement pass took it.
        $this->assertCount(2, $writtenIn);
        $this->assertGreaterThan($writtenIn['WorkflowTimedOut'], $writtenIn['ParentClosePolicyApplied']);
        $this->assertSame(RunStatus::Terminated, WorkflowRun::query()->findOrFail($childRunId)->status);
        $this->assertSame(
            $scenario['child_terminal_event'],
            $history($childRunId)[array_key_last($history($childRunId))]
        );
        $this->assertSame(0, WorkflowTask::query()->where('workflow_run_id', $parentRunId)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])->count());
    }

    /**
     * An all() whose member is over payload_size_bytes is refused before its
     * first member is written (#1232): the run's history is exactly the
     * evidence, the typed refusal and no member event.
     */
    public function testOversizedFanOutMemberCorpusIsRefusedBeforeFirstWrite(): void
    {
        $path = self::FIXTURE_DIR . '/all-oversized-member-refused-before-first-write.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The oversized fan-out member evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $run = $this->runOversizedFanOutMemberScenario($fixture, 'regression-oversized-fan-out-member');

        $this->assertSame(
            array_map(static fn (array $event): array => [
                $event['event_type'],
                $event['payload']['structural_limit_kind'] ?? null,
                $event['payload']['message'] ?? null,
            ], $fixture['history']),
            $this->oversizedFanOutMemberHistory($run),
        );
        $this->assertSame(0, ActivityExecution::query()->where('workflow_run_id', $run->id)->count());
        $this->assertSame(1, (new WorkflowReplayer())->replay($run->fresh(['historyEvents']))->sequence);
    }

    /**
     * A workflow task that lost its lease three times, as when a pcntl worker
     * kills it at its timeout, fails its run with the typed lease-lost
     * failure on the next claim when fail_run is enabled (#1231). The run's
     * history is exactly the evidence: no lost lease writes history.
     */
    public function testWorkflowTaskLeaseLostCorpusFailsTheRunWhenOptedIn(): void
    {
        $path = self::FIXTURE_DIR . '/workflow-task-lease-lost-fails-run-opt-in.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The workflow task lease-lost evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        config([
            'queue.default' => 'redis',
            'workflows.v2.workflow_task_lost_leases.fail_run' => true,
            'workflows.v2.workflow_task_lost_leases.attention_threshold' => $fixture['workflow_task_lease_lost']['attention_threshold'],
        ]);
        Queue::fake();

        $workflow = WorkflowStub::make($fixture['workflow']['type'], 'regression-workflow-task-lease-lost');
        $workflow->start(...$fixture['workflow']['arguments']);
        $runId = $workflow->runId();

        for ($lost = 0; $lost < $fixture['workflow_task_lease_lost']['attention_threshold']; $lost++) {
            $task = WorkflowTask::query()
                ->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)
                ->sole();
            $task->forceFill([
                'status' => TaskStatus::Leased,
                'leased_at' => now()
                    ->subMinutes(10),
                'lease_owner' => $task->id,
                'lease_expires_at' => now()
                    ->subMinute(),
                'attempt_count' => $task->attempt_count + 1,
            ])->save();
            Cache::forget(TaskWatchdog::LOOP_THROTTLE_KEY);
            TaskWatchdog::runPass(connection: 'redis', queue: 'default', respectThrottle: false);
        }

        $task = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);

        $this->assertSame(
            array_map(static fn (array $event): array => [
                $event['event_type'],
                $event['payload']['failure_category'] ?? null,
                $event['payload']['exception_class'] ?? null,
            ], $fixture['history']),
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->where('event_type', '!=', HistoryEventType::StartAccepted->value)
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): array => [
                    $event->event_type->value,
                    $event->payload['failure_category'] ?? null,
                    $event->payload['exception_class'] ?? null,
                ])
                ->all(),
        );
    }

    /**
     * The partial-group history 2.32.0 recorded for the same refusal still
     * replays through the embedded replayer to the all(), while a new run of
     * the same workflow writes only the refusal (#1232).
     */
    public function testLegacyOversizedFanOutMemberCorpusStillReplays(): void
    {
        $path = self::FIXTURE_DIR . '/legacy-all-oversized-member-scheduled-then-cancelled.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The legacy oversized fan-out member evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        config()
            ->set('queue.default', 'database');
        Queue::fake();

        $legacy = $this->createRunFromFixture($fixture);
        $this->assertSame(
            array_column($fixture['history'], 'event_type'),
            $legacy->historyEvents()
                ->where('event_type', '!=', HistoryEventType::StartAccepted->value)
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): string => $event->event_type->value)
                ->all(),
        );
        $state = (new WorkflowReplayer())->replay($legacy->fresh(['historyEvents']));
        $this->assertSame(1, $state->sequence);
        $this->assertInstanceOf(\Workflow\V2\Support\AllCall::class, $state->current);

        $run = $this->runOversizedFanOutMemberScenario($fixture, 'regression-legacy-oversized-fan-out-member');
        $refusal = $fixture['history'][array_key_last($fixture['history'])];
        $this->assertSame(
            [
                [HistoryEventType::WorkflowStarted->value, null, null],
                [
                    HistoryEventType::WorkflowFailed->value,
                    $refusal['payload']['structural_limit_kind'],
                    $refusal['payload']['message'],
                ],
            ],
            $this->oversizedFanOutMemberHistory($run),
        );
    }

    public function testTimeoutCleanupContinueAsNewCorpusKeepsTheWorkDeadline(): void
    {
        $path = self::FIXTURE_DIR . '/timeout-cleanup-continue-as-new-inheritance.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The timeout cleanup continue-as-new evidence is absent.');
        }
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $this->travelTo(now()->startOfSecond());

        $stub = WorkflowStub::make(
            \Tests\Fixtures\V2\TestContinueAsNewLargePayloadWorkflow::class,
            'regression-corpus-timeout-cleanup-continue',
        );
        $stub->start('x', 0, new StartOptions(executionTimeoutSeconds: 70, timeoutCleanupSeconds: 10));
        $first = WorkflowRun::query()->findOrFail($stub->runId());
        $this->runReadyTaskOfType($first->id, TaskType::Workflow);
        $second = WorkflowRun::query()
            ->where('workflow_instance_id', $first->workflow_instance_id)
            ->where('run_number', 2)
            ->sole();

        $this->assertNotNull($first->timeout_cleanup_work_deadline_at);
        $this->assertTrue($second->timeout_cleanup_work_deadline_at->equalTo($first->timeout_cleanup_work_deadline_at));
        $this->assertSame(10, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $second->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->sole()
            ->payload['timeout_cleanup']['allowance_seconds'] ?? null);
    }

    public function testTimeoutCleanupRedriveCorpusKeepsTheWorkDeadline(): void
    {
        $path = self::FIXTURE_DIR . '/timeout-cleanup-redrive-inheritance.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The timeout cleanup redrive evidence is absent.');
        }
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make(
            \Tests\Fixtures\V2\TestRedriveWorkflow::class,
            'regression-corpus-timeout-cleanup-redrive'
        );
        $stub->start('Taylor', new StartOptions(executionTimeoutSeconds: 3600, timeoutCleanupSeconds: 60));
        $this->assertTrue($stub->refresh()->failed());
        $source = WorkflowRun::query()->findOrFail($stub->runId());

        $result = app(WorkflowControlPlane::class)->redrive($source->workflow_instance_id, $source->id);

        $this->assertTrue($result['accepted'], (string) $result['reason']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertNotNull($source->timeout_cleanup_work_deadline_at);
        $this->assertTrue(
            $successor->timeout_cleanup_work_deadline_at->equalTo($source->timeout_cleanup_work_deadline_at)
        );
        $this->assertSame(60, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $successor->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->sole()
            ->payload['timeout_cleanup']['allowance_seconds'] ?? null);
    }

    public function testRedriveServiceFenceCorpusRefusesUnqualifiedReuse(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-service-unqualified-history.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive service-fence evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_service_unqualified_history'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        $this->clearWorkflowState();
        $controlPlane = app(WorkflowControlPlane::class);
        $options = [
            'namespace' => 'regression-corpus-service',
            'queue' => 'service-workflows',
            'external_workflow_definition_fingerprint' => $scenario['worker_fingerprint'],
        ];

        $start = $controlPlane->start(
            $scenario['service_workflow_type'],
            'regression-corpus-service-fence',
            $options + [
                'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
            ]
        );
        $this->assertTrue($start['started']);
        $source = WorkflowRun::query()->findOrFail($start['workflow_run_id']);
        // Step 1: the worker's memo upsert. Step 2: an activity that fails the run.
        WorkflowHistoryEvent::record($source, HistoryEventType::MemoUpserted, [
            'sequence' => 1,
            'entries' => MemoPayload::mapEnvelope($scenario['memo']),
            'merged' => MemoPayload::mapEnvelope($scenario['memo']),
        ]);
        $activityId = (string) Str::ulid();
        WorkflowHistoryEvent::record($source, HistoryEventType::ActivityScheduled, [
            'activity_execution_id' => $activityId,
            'activity_type' => 'remote.second',
            'sequence' => 2,
        ]);
        WorkflowHistoryEvent::record($source, HistoryEventType::ActivityFailed, [
            'activity_execution_id' => $activityId,
            'activity_type' => 'remote.second',
            'sequence' => 2,
            'message' => 'temporary failure',
        ]);
        $task = WorkflowTask::query()->where('workflow_run_id', $source->id)->firstOrFail();
        $task->forceFill([
            'status' => TaskStatus::Leased,
            'lease_owner' => 'service-worker',
            'lease_expires_at' => now()
                ->addMinute(),
        ])->save();
        $source->forceFill([
            'status' => RunStatus::Waiting,
        ])->save();
        $this->assertTrue(app(DefaultWorkflowTaskBridge::class)->complete($task->id, [[
            'type' => 'fail_workflow',
            'message' => 'temporary failure',
            'failed_step_sequence' => 2,
            'failed_activity_execution_id' => $activityId,
        ]])['completed']);
        $runs = WorkflowRun::query()->count();
        $events = WorkflowHistoryEvent::query()->count();

        $result = $controlPlane->redrive('regression-corpus-service-fence', $source->id, $options);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted']);
        $this->assertSame($scenario['reason'], $result['reason']);
        $this->assertSame($runs, WorkflowRun::query()->count());
        $this->assertSame($events, WorkflowHistoryEvent::query()->count());
        $this->assertSame($source->id, $source->instance->fresh()->current_run_id);
    }

    public function testRedriveReusedMarkersCorpusKeepsTheirStepsAndTime(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-markers-clock.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive reused-marker evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_reused_markers'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        foreach (['first-calls', 'second-calls', 'side-effect-calls'] as $counter) {
            Cache::forget("test:redrive:{$counter}");
        }
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-markers');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $sourceTimes = [];
        foreach ($scenario['reused_steps'] as $step) {
            $sourceTimes[$step['sequence']] = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $sourceRunId)
                ->where('event_type', $step['event_type'])
                ->firstOrFail()
                ->recorded_at?->toIso8601String();
        }

        $this->travel($scenario['redrive_after_minutes'])
            ->minutes();
        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-markers', $sourceRunId);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $this->assertSame($scenario['resume_step_sequence'], $result['resume_step_sequence']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame($scenario['side_effect_calls'], (int) Cache::get('test:redrive:side-effect-calls'));
        foreach ($scenario['reused_steps'] as $step) {
            $reused = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $successor->id)
                ->where('event_type', $step['event_type'])
                ->firstOrFail();
            $this->assertSame($step['sequence'], $reused->payload['sequence']);
            $this->assertSame($sourceRunId, $reused->payload['reused_from_run_id'] ?? null);
            $this->assertSame(
                $sourceTimes[$step['sequence']],
                Carbon::parse($reused->payload['reused_recorded_at'])->toIso8601String(),
            );
        }
        $output = $successor->workflowOutput();
        $this->assertSame($scenario['version'], $output['version']);
        $this->assertSame([
            'time_after_side_effect' => $sourceTimes[1],
            'time_after_version' => $sourceTimes[2],
        ], [
            'time_after_side_effect' => $output['time_after_side_effect'],
            'time_after_version' => $output['time_after_version'],
        ]);
    }

    public function testRedriveReusedUpsertsCorpusKeepsTheirStepsRowsAndTime(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-upserts-clock.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive reused-upsert evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_reused_upserts'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        foreach (['first-calls', 'second-calls'] as $counter) {
            Cache::forget("test:redrive:{$counter}");
        }
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-upserts');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $sourceTimes = [];
        foreach ($scenario['reused_steps'] as $step) {
            $sourceTimes[$step['sequence']] = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $sourceRunId)
                ->where('event_type', $step['event_type'])
                ->firstOrFail()
                ->recorded_at?->toIso8601String();
        }

        $this->travel($scenario['redrive_after_minutes'])
            ->minutes();
        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-upserts', $sourceRunId);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $this->assertSame($scenario['resume_step_sequence'], $result['resume_step_sequence']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame(1, (int) Cache::get('test:redrive:first-calls'));
        foreach ($scenario['reused_steps'] as $step) {
            $reused = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $successor->id)
                ->where('event_type', $step['event_type'])
                ->sole();
            $this->assertSame($step['sequence'], $reused->payload['sequence']);
            $this->assertSame($sourceRunId, $reused->payload['reused_from_run_id'] ?? null);
            $this->assertSame(
                $sourceTimes[$step['sequence']],
                Carbon::parse($reused->payload['reused_recorded_at'])->toIso8601String(),
            );
        }
        $this->assertEquals($scenario['memo'], $successor->typedMemos());
        $this->assertEquals($scenario['search_attributes'], $successor->typedSearchAttributes());
        $output = $successor->workflowOutput();
        $this->assertSame([
            'time_after_memo' => $sourceTimes[1],
            'time_after_search_attributes' => $sourceTimes[2],
        ], [
            'time_after_memo' => $output['time_after_memo'],
            'time_after_search_attributes' => $output['time_after_search_attributes'],
        ]);
    }

    public function testRedriveReusedSignalWaitCorpusKeepsItsValueAndTime(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-signal-wait-clock.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive reused-signal evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_reused_signal_wait'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        foreach (['first-calls', 'second-calls'] as $counter) {
            Cache::forget("test:redrive:{$counter}");
        }
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-signal');
        $stub->start(...$fixture['workflow']['arguments']);
        $stub->signal($scenario['signal_name'], $scenario['signal_value']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $sourceTimes = [];
        foreach ($scenario['reused_events'] as $type) {
            $sourceTimes[$type] = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $sourceRunId)
                ->where('event_type', $type)
                ->sole()
                ->recorded_at?->toIso8601String();
        }

        $this->travel($scenario['redrive_after_minutes'])
            ->minutes();
        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-signal', $sourceRunId);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $this->assertSame($scenario['resume_step_sequence'], $result['resume_step_sequence']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame(1, (int) Cache::get('test:redrive:first-calls'));
        $reused = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $successor->id)
            ->whereIn('event_type', $scenario['reused_events'])
            ->orderBy('sequence')
            ->get();
        $this->assertSame(
            $scenario['reused_events'],
            $reused->map(static fn (WorkflowHistoryEvent $event): string => $event->event_type->value)
                ->all(),
        );
        foreach ($reused as $event) {
            $this->assertSame($sourceRunId, $event->payload['reused_from_run_id'] ?? null);
            $this->assertSame(
                $sourceTimes[$event->event_type->value],
                Carbon::parse($event->payload['reused_recorded_at'])->toIso8601String(),
            );
        }
        $output = $successor->workflowOutput();
        $this->assertSame($scenario['signal_value'], $output['approved_by']);
        $this->assertSame($sourceTimes['SignalApplied'], $output['time_after_signal']);
    }

    public function testRedriveCorrectedDefinitionCorpusReplaysThePrefixWithNewCode(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-corrected-definition.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive corrected-definition evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_corrected_definition'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
            'workflows.v2.testing.redrive_failures_before_success' => 0,
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();
        $controlPlane = app(WorkflowControlPlane::class);
        $useDefinition = static fn (string $class) => config([
            'workflows.v2.types.workflows' => [
                $scenario['workflow_type'] => $class,
            ],
        ]);

        $useDefinition($scenario['failing_definition']);
        $stub = WorkflowStub::make($scenario['failing_definition'], 'regression-corpus-redrive-corrected');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $failure = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $sourceRunId)
            ->where('event_type', HistoryEventType::WorkflowFailed)
            ->sole()
            ->payload;
        $this->assertSame($scenario['failed_step_kind'], $failure['failed_step_kind'] ?? null);
        $this->assertSame($scenario['resume_step_sequence'], $failure['failed_step_sequence'] ?? null);

        $this->assertSame(
            $scenario['same_definition_reason'],
            $controlPlane->redrive('regression-corpus-redrive-corrected', $sourceRunId)['reason'],
        );
        $useDefinition($scenario['incompatible_definition']);
        $this->assertSame(
            $scenario['incompatible_reason'],
            $controlPlane->redrive('regression-corpus-redrive-corrected', $sourceRunId, [
                'allow_definition_change' => true,
            ])['reason'],
        );
        $this->assertSame(
            1,
            WorkflowRun::query()->where('workflow_instance_id', 'regression-corpus-redrive-corrected')->count()
        );

        $useDefinition($fixture['workflow']['type']);
        $result = $controlPlane->redrive('regression-corpus-redrive-corrected', $sourceRunId, [
            'allow_definition_change' => true,
        ]);

        $this->assertTrue($result['accepted'], (string) $result['reason']);
        $this->assertSame($scenario['resume_step_sequence'], $result['resume_step_sequence']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame($scenario['result'], $successor->workflowOutput());
        $this->assertSame(1, (int) Cache::get('test:redrive:first-calls'));
        $started = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $successor->id)
            ->where('event_type', HistoryEventType::WorkflowStarted)
            ->sole()
            ->payload;
        $this->assertSame(
            WorkflowDefinition::fingerprint($scenario['failing_definition']),
            $started['definition_changed_from'] ?? null,
        );
    }

    public function testRedriveReusedUpdateCorpusReappliesItsStateChange(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-update.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive reused-update evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_reused_update'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-update');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertSame(
            $scenario['update_result'],
            $stub->update($scenario['update'], ...$scenario['update_arguments'])
        );
        $stub->signal($scenario['signal']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();

        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-update', $sourceRunId);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame($scenario['output'], $successor->workflowOutput());
        $this->assertSame(1, (int) Cache::get('test:redrive:first-calls'));
        foreach ($scenario['reused_events'] as $type) {
            $reused = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $successor->id)
                ->where('event_type', $type)
                ->sole();
            $this->assertSame($sourceRunId, $reused->payload['reused_from_run_id'] ?? null);
        }
    }

    public function testLegacyUpdateTargetDecodeCorpusFailsWithoutPayloadBytes(): void
    {
        $path = self::FIXTURE_DIR . '/legacy-update-target-decode-is-value-free.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The legacy update-target decode evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['legacy_update_target_decode'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $drain = function (): void {
            for ($i = 0; $i < 20; ++$i) {
                $task = WorkflowTask::query()
                    ->where('status', TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $this->app->call([new RunWorkflowTask($task->id), 'handle']);
            }
        };

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-legacy-update-target');
        $stub->start(...$fixture['workflow']['arguments']);
        $drain();
        $stub->attemptUpdate($scenario['update'], ...$scenario['update_arguments']);
        $drain();

        // Histories recorded before UpdateApplied carried update_name resolve the
        // handler from the update command, so replay decodes that command payload.
        $applied = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $stub->runId())
            ->where('event_type', HistoryEventType::UpdateApplied->value)
            ->sole();
        $payload = $applied->payload;
        unset($payload['update_name']);
        $applied->forceFill([
            'payload' => $payload,
        ])->save();
        WorkflowCommand::query()
            ->whereKey($applied->workflow_command_id)
            ->update([
                'payload' => $scenario['malformed_command_payload'],
            ]);

        $warnings = [];
        Event::listen(
            \Illuminate\Log\Events\MessageLogged::class,
            static function (\Illuminate\Log\Events\MessageLogged $logged) use (&$warnings): void {
                if ($logged->message === 'Workflow payload decode failed.') {
                    $warnings[] = $logged->context;
                }
            },
        );
        $assertValueFree = function (array $context, string $consumer) use ($scenario, $applied, $stub): void {
            $keys = array_keys($context);
            sort($keys);
            $this->assertSame($scenario['diagnostic_keys'], $keys, "{$consumer} diagnostic fields");
            foreach ($scenario['diagnostics'] as $key => $value) {
                $this->assertSame($value, $context[$key], "{$consumer} {$key}");
            }
            $this->assertSame($applied->id, $context['event_id'], "{$consumer} event_id");
            $this->assertSame($applied->workflow_command_id, $context['workflow_command_id']);
            $this->assertSame($stub->runId(), $context['run_id']);
            $encoded = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->assertStringNotContainsString(substr($scenario['malformed_command_payload'], 0, 16), $encoded);
            $this->assertStringNotContainsString($scenario['payload_text'], $encoded);
        };

        try {
            (new QueryStateReplayer())->replayState(WorkflowRun::query()->findOrFail($stub->runId()));
            $this->fail('QueryStateReplayer accepted a legacy update whose command payload is malformed.');
        } catch (\Workflow\V2\Exceptions\WorkflowPayloadDecodeException $exception) {
            $this->assertSame($scenario['exception'], $exception::class);
            $this->assertSame($scenario['message'], $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $assertValueFree($exception->context, 'QueryStateReplayer exception');
        }
        $this->assertCount(1, $warnings);
        $assertValueFree($warnings[0], 'QueryStateReplayer warning');

        $warnings = [];
        $stub->refresh()
            ->signal($scenario['signal'], ...$scenario['signal_arguments']);
        try {
            $drain();
            $this->fail('WorkflowExecutor accepted a legacy update whose command payload is malformed.');
        } catch (\Workflow\V2\Exceptions\WorkflowPayloadDecodeException $exception) {
            $this->assertSame($scenario['exception'], $exception::class);
            $this->assertSame($scenario['message'], $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $assertValueFree($exception->context, 'WorkflowExecutor exception');
        }
        $this->assertCount(1, $warnings);
        $assertValueFree($warnings[0], 'WorkflowExecutor warning');
        $failedTask = WorkflowTask::query()
            ->where('workflow_run_id', $stub->runId())
            ->where('status', TaskStatus::Failed->value)
            ->sole();
        $this->assertSame($scenario['message'], $failedTask->last_error);
        $this->assertSame($scenario['run_status'], $stub->refresh()->status());
    }

    public function testMessageStreamSendCorpusWritesEachSendOnceAcrossReplaysAndQueries(): void
    {
        $path = self::FIXTURE_DIR . '/message-stream-send-once.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The message stream send-once evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['message_stream_send_once'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $instanceId = 'regression-corpus-message-send-once';
        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $rows = static fn (string $direction): int => \Workflow\V2\Models\WorkflowMessage::query()
            ->where('workflow_instance_id', $instanceId)
            ->where('stream_key', $scenario['stream'])
            ->where('direction', $direction)
            ->count();

        foreach ($scenario['steps'] as $index => $step) {
            if ($step['action'] === 'signal') {
                $stub->signal($scenario['signal'], $step['argument']);
            } else {
                $this->assertSame($step['result'], $stub->refresh()->query($scenario['query']), "step {$index}");
            }
            $this->assertSame(
                [$step['outbound'], $step['inbound']],
                [$rows('outbound'), $rows('inbound')],
                "step {$index} ({$step['action']})",
            );
        }

        $this->assertTrue($stub->refresh()->completed());
        $this->assertSame($scenario['output'], $stub->output());
    }

    public function testMessageStreamIdenticalSendsCorpusLoadsCandidatesOncePerReplay(): void
    {
        $path = self::FIXTURE_DIR . '/message-stream-identical-sends-load-once.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The message stream identical-sends evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['message_stream_identical_sends'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $instanceId = 'regression-corpus-message-identical-sends';
        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $stub->signal($scenario['signal'], $scenario['argument']);
        $this->assertSame($scenario['copies'], \Workflow\V2\Models\WorkflowMessage::query()
            ->where('workflow_instance_id', $instanceId)
            ->where('stream_key', $scenario['stream'])
            ->where('direction', 'outbound')
            ->count());

        $loads = 0;
        DB::listen(static function ($query) use (&$loads): void {
            if (str_contains($query->sql, 'workflow_messages') && str_contains($query->sql, 'source_workflow_run_id')) {
                ++$loads;
            }
        });
        $this->assertSame(1, $stub->refresh()->query($scenario['query']));
        $this->assertSame(
            $scenario['candidate_loads_per_replay'],
            $loads,
            'Replaying identical sends reloaded their candidates for each send.',
        );
        $this->assertTrue($stub->refresh()->completed());
        $this->assertSame($scenario['output'], $stub->output());
    }

    public function testMessageStreamUpdateReceiveCorpusAnswersQueriesWithWhatTheHandlerTook(): void
    {
        $path = self::FIXTURE_DIR . '/message-stream-update-receive-query.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The message stream update-receive evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['message_stream_update_receive_query'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $drain = function (): void {
            for ($i = 0; $i < 50; ++$i) {
                $task = \Workflow\V2\Models\WorkflowTask::query()
                    ->where('status', \Workflow\V2\Enums\TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $job = match ($task->task_type) {
                    \Workflow\V2\Enums\TaskType::Workflow => new RunWorkflowTask($task->id),
                    \Workflow\V2\Enums\TaskType::Activity => new \Workflow\V2\Jobs\RunActivityTask($task->id),
                    \Workflow\V2\Enums\TaskType::Timer => new \Workflow\V2\Jobs\RunTimerTask($task->id),
                };
                $this->app->call([$job, 'handle']);
            }
        };
        $messageRows = static fn (): array => \Workflow\V2\Models\WorkflowMessage::query()
            ->orderBy('id')
            ->get()
            ->map(static fn ($message): array => $message->getRawOriginal())
            ->all();

        $instanceId = 'regression-corpus-update-receive-query';
        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $drain();
        $run = WorkflowRun::query()->where('workflow_instance_id', $instanceId)->sole();

        foreach ($scenario['steps'] as $index => $step) {
            if ($step['action'] === 'signal') {
                $stub->signal($step['signal']);
                $drain();

                continue;
            }

            if ($step['action'] === 'update') {
                (new \Workflow\V2\Support\MessageService())->sendMessage(
                    $run,
                    \Workflow\V2\Enums\MessageChannel::WorkflowMessage,
                    $instanceId,
                    $step['message'],
                    $scenario['stream'],
                );
                $this->assertSame(
                    $step['result'],
                    $stub->refresh()
                        ->attemptUpdate($scenario['update'])
                        ->result(),
                    "step {$index}",
                );

                continue;
            }

            // A query answers with what each update handler took and writes nothing.
            $before = $messageRows();
            $this->assertSame($step['result'], $stub->refresh()->query($scenario['query']), "step {$index}");
            $this->assertSame($before, $messageRows(), "step {$index}");
        }

        $this->assertTrue($stub->refresh()->completed());
        $this->assertSame($scenario['output'], $stub->output());
    }

    public function testUpdateAcceptedDuringClosingTaskCorpusRunsBeforeTheRunCompletes(): void
    {
        $path = self::FIXTURE_DIR . '/update-accepted-during-closing-task.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The update-before-close evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['update_accepted_during_closing_task'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $drain = function (): void {
            for ($i = 0; $i < 50; ++$i) {
                $task = \Workflow\V2\Models\WorkflowTask::query()
                    ->where('status', \Workflow\V2\Enums\TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $job = match ($task->task_type) {
                    \Workflow\V2\Enums\TaskType::Workflow => new RunWorkflowTask($task->id),
                    \Workflow\V2\Enums\TaskType::Activity => new \Workflow\V2\Jobs\RunActivityTask($task->id),
                    \Workflow\V2\Enums\TaskType::Timer => new \Workflow\V2\Jobs\RunTimerTask($task->id),
                };
                $this->app->call([$job, 'handle']);
            }
        };

        $workflowClass = $fixture['workflow']['type'];
        $stub = WorkflowStub::make($workflowClass, 'regression-corpus-update-before-close');
        $stub->start(...$fixture['workflow']['arguments']);

        // The workflow's hook runs inside the task that completes the run, so
        // the update is accepted while that task is leased. It runs in
        // workflow code, where now() is the workflow clock; a real caller
        // accepts the update at wall time.
        $updateId = null;
        $workflowClass::$beforeReturn = static function (string $instanceId) use (&$updateId, $scenario): void {
            $updateId = WorkflowStub::load($instanceId)
                ->submitUpdate($scenario['update'], $scenario['argument'])
                ->updateId();
            \Workflow\V2\Models\WorkflowUpdate::query()->findOrFail($updateId)->forceFill([
                'accepted_at' => \Carbon\CarbonImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true))),
            ])->save();
        };

        try {
            $drain();
        } finally {
            $workflowClass::$beforeReturn = null;
        }

        $this->assertIsString($updateId);
        $this->assertSame($scenario['result'], $stub->refresh()->inspectUpdate($updateId)->result());
        $this->assertTrue($stub->refresh()->completed());
        $this->assertSame($scenario['output'], $stub->output());
    }

    public function testClocklessMarkedConfirmationCorpusSettlesTheWaitFromATimerTask(): void
    {
        $path = self::FIXTURE_DIR . '/confirmed-marked-condition-without-clock.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The clockless marked confirmation evidence is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['bridge_confirmation'];
        self::stopWorkers();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $stub->start(false);
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $worker = 'clock-corpus-worker';
        $protocol = WorkerProtocolVersion::VERSION;
        $claimNext = function () use ($run, $bridge, $worker): WorkflowTask {
            $task = $run->tasks()
                ->where('task_type', TaskType::Workflow)
                ->where('status', TaskStatus::Ready)
                ->sole();
            $this->assertTrue($bridge->claimStatus($task->id, $worker, true)['claimed']);

            return $task;
        };

        $opened = $bridge->completeForLease($claimNext()->id, $worker, $scenario['open_commands'], $protocol);
        $this->assertTrue($opened['completed'], (string) $opened['reason']);
        $opening = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitOpened)
            ->sole();
        $waitId = $opening->payload['condition_wait_id'];
        $timerTask = $run->tasks()
            ->where('task_type', TaskType::Timer)
            ->get()
            ->sortBy('available_at')
            ->first();
        $this->app->call([new RunTimerTask($timerTask->id), 'handle']);

        $resumed = $claimNext();
        $this->assertSame('timer', $resumed->fresh()->payload['resume_source_kind'] ?? null);
        $confirmed = $bridge->completeForLease(
            $resumed->id,
            $worker,
            $scenario['confirmation_commands'],
            $protocol,
            $waitId,
        );
        $this->assertTrue($confirmed['completed'], (string) $confirmed['reason']);

        $satisfied = $run->historyEvents()
            ->where('event_type', HistoryEventType::ConditionWaitSatisfied)
            ->sole();
        $this->assertSame($waitId, $satisfied->payload['condition_wait_id']);
        $this->assertSame($resumed->id, $satisfied->workflow_task_id);
        foreach ($scenario['satisfied_payload_omits'] as $field) {
            $this->assertArrayNotHasKey($field, $satisfied->payload);
        }
        $this->assertCount(1, $confirmed['created_task_ids']);
        $this->assertSame(
            ['condition_resolution'],
            $run->tasks()
                ->whereKey($confirmed['created_task_ids'])
                ->get()
                ->map(static fn (WorkflowTask $task): ?string => $task->payload['resume_source_kind'] ?? null)
                ->all(),
        );
    }

    public function testWorkflowFailureBudgetCorpusKeepsTheLeaseAndAcceptedUpdates(): void
    {
        $path = self::FIXTURE_DIR . '/workflow-failure-pending-update-history-budget.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The workflow failure budget evidence is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['failure_budget'];
        self::stopWorkers();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $stub->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow)->sole();
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $this->assertNotNull($bridge->claim($task->id, 'workflow-failure-corpus-worker'));
        $leasedTask = $task->fresh()
            ->getRawOriginal();

        $updateIds = [];
        foreach ($scenario['update_arguments'] as $arguments) {
            $updateIds[] = $stub->submitUpdate($scenario['update'], ...$arguments)->updateId();
        }
        // Simulate a retained cursor that has already passed the first update.
        $first = WorkflowUpdate::query()->findOrFail($updateIds[0]);
        $command = WorkflowCommand::query()->findOrFail($first->workflow_command_id);
        MessageStreamCursor::advanceCursor($run->fresh(), (int) $command->message_sequence);

        config([
            'workflows.v2.structural_limits.history_transaction_size' => $scenario['refusal_limit'],
        ]);
        $measuring = true;
        $writes = 0;
        DB::listen(static function (QueryExecuted $query) use (&$measuring, &$writes): void {
            if ($measuring && preg_match('/^\s*(?:insert|update|delete)\b/i', $query->sql) === 1) {
                ++$writes;
            }
        });
        try {
            $refusal = $bridge->complete($task->id, [$scenario['command']]);
        } finally {
            $measuring = false;
        }
        $this->assertFalse($refusal['completed']);
        $this->assertSame($scenario['refusal'], $refusal['reason']);
        $this->assertSame('history_transaction_size', $refusal['limit']);
        $this->assertSame($scenario['refusal_writes'], $writes);
        $this->assertSame($leasedTask, $task->fresh()->getRawOriginal());

        config([
            'workflows.v2.structural_limits.history_transaction_size' => $scenario['admission_limit'],
        ]);
        $this->assertTrue($bridge->complete($task->id, [$scenario['command']])['completed']);
        $this->assertSame(RunStatus::Failed, $run->fresh()->status);
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
        $this->assertSame(
            count($updateIds),
            WorkflowUpdate::query()->whereKey($updateIds)->where('status', 'failed')->count()
        );
    }

    public function testActivityAttemptBudgetCorpusRefusesNewBudgetsBelowOne(): void
    {
        $path = self::FIXTURE_DIR . '/activity-attempt-budget-below-one.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The activity attempt budget evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['activity_attempt_budget_below_one'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $drain = function (): void {
            for ($i = 0; $i < 50; ++$i) {
                $task = \Workflow\V2\Models\WorkflowTask::query()
                    ->where('status', \Workflow\V2\Enums\TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $job = match ($task->task_type) {
                    \Workflow\V2\Enums\TaskType::Workflow => new RunWorkflowTask($task->id),
                    \Workflow\V2\Enums\TaskType::Activity => new \Workflow\V2\Jobs\RunActivityTask($task->id),
                    \Workflow\V2\Enums\TaskType::Timer => new \Workflow\V2\Jobs\RunTimerTask($task->id),
                };
                $this->app->call([$job, 'handle']);
            }
        };

        foreach ([false, true] as $local) {
            foreach ($scenario['refused_budgets'] as $budget) {
                $stub = WorkflowStub::make($fixture['workflow']['type']);
                $stub->start($budget, $local);
                $drain();
                $this->assertTrue($stub->refresh()->failed(), "budget {$budget}");
                $this->assertSame(0, \Workflow\V2\Models\ActivityExecution::query()
                    ->where('workflow_run_id', $stub->runId())
                    ->count());
            }

            $stub = WorkflowStub::make($fixture['workflow']['type']);
            $stub->start($scenario['accepted_budget'], $local);
            $drain();
            $this->assertTrue($stub->refresh()->completed());
            $this->assertSame($scenario['output'], $stub->output());
        }
    }

    public function testDeterminismScanCorpusFlagsImplicitCurrentTimeAndShuffles(): void
    {
        $path = self::FIXTURE_DIR . '/determinism-scan-implicit-time.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The implicit-time determinism scan evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['determinism_scan_implicit_time'];

        $diagnostics = \Workflow\V2\Support\WorkflowDeterminismDiagnostics::forWorkflowClass(
            $fixture['workflow']['type'],
        );

        $this->assertSame('warning', $diagnostics['status']);
        $this->assertSame($scenario['flagged'], array_column($diagnostics['findings'], 'symbol'));
    }

    public function testServiceChildAdmissionCorpusCountsOnceAfterARolledBackCompletion(): void
    {
        $path = self::FIXTURE_DIR . '/service-child-admission-counts-once.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The service child admission fixture is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $workflow = $fixture['workflow'];
        $admission = $fixture['service_child_admission'];
        self::stopWorkers();
        $this->clearWorkflowState();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make($workflow['type'], 'service-child-admission-corpus');
        $parent->start(...$workflow['arguments']);
        $run = WorkflowRun::query()->findOrFail($parent->runId());
        $task = WorkflowTask::query()->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)->sole();
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $this->assertTrue($bridge->claimStatus($task->id, 'service-child-admission-worker')['claimed']);
        $history = $bridge->historyPayload($task->id);
        $this->assertNotNull($history);
        $step = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $run->workflow_instance_id,
            $run->id,
            $workflow['arguments'],
            $workflow['payload_codec'],
            $history['history_events'],
        )->step();
        $this->assertStepMatches($fixture['expected'], $step, $fixture['id']);

        config([
            'workflows.v2.structural_limits.pending_child_count' => 1,
        ]);
        try {
            $bridge->complete($task->id, $step->commands);
            $this->fail('The two child starts exceeded the pending limit of one.');
        } catch (StructuralLimitExceededException $exception) {
            $this->assertSame('pending_child_count', $exception->limitKind->value);
        }

        $links = WorkflowLink::query()->where('parent_workflow_run_id', $run->id)->where('link_type', 'child_workflow');
        $this->assertSame(0, $links->count());
        $this->assertSame(TaskStatus::Leased, $task->refresh()->status);

        config([
            'workflows.v2.structural_limits.pending_child_count' => $admission['pending_limit'],
        ]);
        DB::enableQueryLog();
        try {
            $result = $bridge->complete($task->id, $step->commands);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertTrue($result['completed'], $result['reason'] ?? '');
        $this->assertCount($admission['pending_limit'], $result['created_task_ids']);
        $this->assertSame($admission['pending_limit'], $links->count());
        $pendingCounts = array_filter($queries, static function (array $query): bool {
            $sql = strtolower($query['query']);

            return str_starts_with($sql, 'select count(') && str_contains($sql, 'workflow_links')
                && str_contains($sql, 'exists (') && str_contains($sql, 'not in');
        });
        $this->assertCount($admission['pending_count_queries'], $pendingCounts);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function serviceChildStartCorpus(): iterable
    {
        yield 'generated identity' => ['service-child-start-turn-cold-replay'];

        // The counterfactual gate first runs the consumer without new evidence.
        $explicit = 'service-child-explicit-id-cold-replay';
        if (is_file(self::FIXTURE_DIR . '/' . $explicit . '.json')) {
            yield 'explicit identity' => [$explicit];
        }
    }

    #[DataProvider('serviceChildStartCorpus')]
    public function testServiceChildStartCorpusReopensTheParentFromCommittedHistory(string $evidence): void
    {
        $json = file_get_contents(self::FIXTURE_DIR . '/' . $evidence . '.json');
        $this->assertIsString($json);
        $fixture = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $workflow = $fixture['workflow'];
        $scenario = $fixture['service_child_start_turn'];
        self::stopWorkers();
        $this->clearWorkflowState();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make($workflow['type'], $fixture['id']);
        $parent->start(...$workflow['arguments']);
        $runId = $parent->runId();
        $tasks = WorkflowTask::query()->where('workflow_run_id', $runId)->where('task_type', TaskType::Workflow);
        $initial = (clone $tasks)->sole();
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $this->assertTrue($bridge->claimStatus($initial->id, 'service-child-start-worker')['claimed']);
        $history = $bridge->historyPayload($initial->id);
        $this->assertNotNull($history);
        $step = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $history['workflow_instance_id'],
            $runId,
            $workflow['arguments'],
            $workflow['payload_codec'],
            $history['history_events'],
        )->step();
        $this->assertCount(1, $step->commands);
        $this->assertSame('start_child_workflow', $step->commands[0]['type']);
        $result = $bridge->complete($initial->id, [[
            ...$step->commands[0],
            'await' => $scenario['await'],
            ...(isset($scenario['workflow_id']) ? [
                'workflow_id' => $scenario['workflow_id'],
            ] : []),
        ]]);
        $this->assertTrue($result['completed'], $result['reason'] ?? '');
        $this->assertSame(1, (clone $tasks)->where('status', TaskStatus::Ready)->count());
        $turn = $tasks->where('status', TaskStatus::Ready)->sole();
        $this->assertSame($scenario['wait_kind'], $turn->payload['workflow_wait_kind']);
        $this->assertFalse(
            WorkflowRun::query()->findOrFail($turn->payload['child_workflow_run_id'])->status->isTerminal()
        );

        $this->assertTrue($bridge->claimStatus($turn->id, 'service-child-start-replacement')['claimed']);
        $replacement = $bridge->historyPayload($turn->id);
        $this->assertNotNull($replacement);
        $events = $replacement['history_events'];
        $this->assertSame(array_column($fixture['history'], 'event_type'), array_column($events, 'event_type'));
        $start = $events[array_key_last($events)]['payload'];
        $this->assertSame($turn->payload['child_call_id'], $start['child_call_id']);
        $this->assertSame($turn->payload['child_workflow_run_id'], $start['child_workflow_run_id']);
        $scheduled = $events[array_key_last($events) - 1]['payload'];
        if (isset($scenario['workflow_id'])) {
            $this->assertSame(
                $fixture['history'][2]['payload']['requested_child_id'],
                $scheduled['requested_child_id']
            );
            $this->assertSame($scenario['workflow_id'], $scheduled['child_workflow_instance_id']);
            $this->assertSame($scenario['workflow_id'], $start['child_workflow_instance_id']);
        } else {
            $this->assertArrayNotHasKey('requested_child_id', $scheduled);
        }
        $this->assertSame(1, WorkflowLink::query()->where('parent_workflow_run_id', $runId)->count());
        $replay = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $replacement['workflow_instance_id'],
            $runId,
            $workflow['arguments'],
            $workflow['payload_codec'],
            $events,
        )->step();
        $this->assertStepMatches($fixture['expected'], $replay, $fixture['id']);
    }

    public function testServiceParentCloseCorpusKeepsReceiptsAcrossChildLinkPages(): void
    {
        $path = self::FIXTURE_DIR . '/service-parent-close-across-child-link-pages.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The service parent-close evidence is absent from the baseline.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $workflow = $fixture['workflow'];
        $close = $fixture['parent_close'];
        self::stopWorkers();
        $this->clearWorkflowState();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make($workflow['type'], $fixture['id']);
        $parent->start(...$workflow['arguments']);
        $run = WorkflowRun::query()->findOrFail($parent->runId());
        $initial = WorkflowTask::query()->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)->sole();
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $worker = 'service-parent-close-worker';
        $this->assertTrue($bridge->claimStatus($initial->id, $worker)['claimed']);
        $history = $bridge->historyPayload($initial->id);
        $this->assertNotNull($history);
        $step = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $run->workflow_instance_id,
            $run->id,
            $workflow['arguments'],
            $workflow['payload_codec'],
            $history['history_events'],
        )->step();
        $this->assertStepMatches($fixture['expected'], $step, $fixture['id']);
        $commands = array_map(static fn (array $command): array => [
            ...$command,
            'parent_close_policy' => $close['policy'],
        ], $step->commands);
        $started = $bridge->complete($initial->id, $commands);
        $this->assertTrue($started['completed'], $started['reason'] ?? '');
        $children = WorkflowLink::query()->where('parent_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->pluck('child_workflow_run_id')
            ->all();
        $this->assertCount($close['receipts'], array_unique($children));

        $closing = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow,
            'status' => TaskStatus::Ready,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);
        $this->assertTrue($bridge->claimStatus($closing->id, $worker)['claimed']);
        $parentRunId = $run->id;
        $pageLimits = [];
        DB::listen(static function (QueryExecuted $query) use ($parentRunId, &$pageLimits): void {
            $sql = strtolower($query->sql);
            if (str_starts_with($sql, 'select * from ') && str_contains($sql, 'workflow_links')
                && str_contains($sql, 'parent_close_policy') && in_array($parentRunId, $query->bindings, true)) {
                $pageLimits[] = preg_match('/\blimit (\d+)\b/', $sql, $matches) === 1 ? (int) $matches[1] : null;
            }
        });
        $completed = $bridge->complete($closing->id, [[
            'type' => 'complete_workflow',
            'result' => Serializer::serializeWithCodec($workflow['payload_codec'], 'finished'),
            'payload_codec' => $workflow['payload_codec'],
        ]]);
        $this->assertTrue($completed['completed'], $completed['reason'] ?? '');
        $this->assertSame(RunStatus::Completed->value, $completed['run_status']);
        $this->assertSame($close['child_link_page_limits'], $pageLimits);

        $this->assertSame([], \Workflow\V2\Support\ParentClosePolicyEnforcer::enforce($run->refresh()));
        $events = $run->historyEvents()
            ->where('event_type', $close['receipt_type'])->get();
        $this->assertEqualsCanonicalizing($children, $events->map(
            static fn (WorkflowHistoryEvent $event): string => $event->payload['child_run_id'],
        )->all());
        $this->assertSame([$close['policy']], $events->pluck('payload.policy')->unique()->values()->all());
        $this->assertSame($close['receipts'], WorkflowRun::query()->whereKey($children)
            ->where('status', $close['child_status'])->count());
        $this->assertFalse(
            $run->historyEvents()
                ->where('event_type', HistoryEventType::ParentClosePolicyFailed)->exists()
        );
    }

    public function testServiceCommandPayloadLimitCorpusRefusesOversizedWorkerPayloads(): void
    {
        $this->assertServiceCommandPayloadLimitCorpus(
            'service-command-payload-limit.json',
            'service_command_payload_limit',
            'regression-corpus-payload-limit',
        );
    }

    public function testServiceCommandResultPayloadLimitCorpusRefusesOversizedWorkerResults(): void
    {
        $this->assertServiceCommandPayloadLimitCorpus(
            'service-command-result-payload-limit.json',
            'service_command_result_payload_limit',
            'regression-corpus-result-payload-limit',
        );
    }

    public function testServiceSearchAttributeLimitCorpusRefusesOversizedUpserts(): void
    {
        $path = self::FIXTURE_DIR . '/service-command-search-attribute-limit.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The search attribute limit evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['service_command_search_attribute_limit'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        $this->clearWorkflowState();
        $attributes = [
            $scenario['attribute'] => str_repeat('x', $scenario['value_bytes']),
        ];
        $start = app(WorkflowControlPlane::class)->start(
            $scenario['service_workflow_type'],
            'regression-corpus-search-attribute-limit',
            [
                'namespace' => 'regression-corpus-service',
                'queue' => 'service-workflows',
                'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
            ],
        );
        $task = WorkflowTask::query()->where('workflow_run_id', $start['workflow_run_id'])->firstOrFail();
        $task->forceFill([
            'status' => TaskStatus::Leased,
            'lease_owner' => 'service-worker',
            'lease_expires_at' => now()
                ->addMinute(),
        ])->save();
        $command = [
            'type' => 'upsert_search_attributes',
            'attributes' => $attributes,
            'attribute_types' => [
                $scenario['attribute'] => 'string',
            ],
        ];
        $limit = strlen(json_encode($attributes, JSON_THROW_ON_ERROR));

        config([
            'workflows.v2.structural_limits.search_attribute_size_bytes' => $limit - 1,
        ]);
        try {
            app(DefaultWorkflowTaskBridge::class)->complete($task->id, [$command]);
            $this->fail('Oversized search attributes were accepted.');
        } catch (\Workflow\V2\Exceptions\StructuralLimitExceededException $exception) {
            $this->assertSame($scenario['refusal'], $exception->limitKind->value);
        }

        config([
            'workflows.v2.structural_limits.search_attribute_size_bytes' => $limit,
        ]);
        $this->assertTrue(app(DefaultWorkflowTaskBridge::class)->complete($task->id, [$command])['completed']);
    }

    public function testScheduleUnchangedReapplyCorpusRecordsNothingAndKeepsTheNextFire(): void
    {
        $path = self::FIXTURE_DIR . '/schedule-unchanged-reapply.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The schedule reapply evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['schedule_unchanged_reapply'];
        $this->clearWorkflowState();
        $schedule = ScheduleManager::create(
            scheduleId: 'regression-corpus-schedule-reapply',
            workflowClass: $fixture['workflow']['type'],
            cronExpression: $scenario['cron'],
            timezone: $scenario['timezone'],
            jitterSeconds: $scenario['jitter_seconds'],
            notes: $scenario['notes'],
        );
        $nextFire = $schedule->fresh()
->next_fire_at;
        $updates = static fn () => \Workflow\V2\Models\WorkflowScheduleHistoryEvent::query()
            ->where('workflow_schedule_id', $schedule->id)
            ->where('event_type', HistoryEventType::ScheduleUpdated->value)
            ->get();

        for ($apply = 0; $apply < $scenario['applies']; ++$apply) {
            ScheduleManager::update(
                $schedule->fresh(),
                cronExpression: $scenario['cron'],
                timezone: $scenario['timezone'],
                jitterSeconds: $scenario['jitter_seconds'],
                notes: $scenario['notes'],
            );
        }
        $this->assertCount(0, $updates());
        $this->assertEquals($nextFire, $schedule->fresh()->next_fire_at);

        ScheduleManager::update($schedule->fresh(), notes: $scenario['metadata_update']['notes']);
        $this->assertSame(
            $scenario['metadata_update']['changed_fields'],
            $updates()
                ->sole()
->payload['changed_fields']
        );
        $this->assertEquals($nextFire, $schedule->fresh()->next_fire_at);
    }

    public function testScheduleDeletedIdConflictCorpusRefusesReuseWithATypedConflict(): void
    {
        $path = self::FIXTURE_DIR . '/schedule-deleted-id-conflict.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The schedule id conflict evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['schedule_deleted_id_conflict'];
        $this->clearWorkflowState();
        $create = static fn (): WorkflowSchedule => ScheduleManager::create(
            scheduleId: $scenario['schedule_id'],
            workflowClass: $fixture['workflow']['type'],
            cronExpression: $scenario['cron'],
        );
        ScheduleManager::delete($create());

        try {
            $create();
            $this->fail('A deleted schedule id was reused.');
        } catch (\Workflow\V2\Exceptions\ScheduleAlreadyExistsException $exception) {
            $this->assertSame($scenario['existing_status'], $exception->existingStatus);
        }
    }

    public function testOperatorMetricsCorpusCountsReplayBlockedRuns(): void
    {
        $path = self::FIXTURE_DIR . '/operator-metrics-replay-blocked.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The replay-blocked metrics evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['operator_metrics_replay_blocked'];
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-replay-blocked-metric');
        $stub->start(...$fixture['workflow']['arguments']);
        \Workflow\V2\Models\WorkflowRunSummary::query()->whereKey($stub->runId())->update([
            'liveness_state' => $scenario['liveness_state'],
        ]);

        $health = \Workflow\V2\Support\HealthCheck::snapshot();
        $checks = array_column($health['checks'], 'status', 'name');

        $this->assertSame(1, $health['operator_metrics']['runs']['replay_blocked']);
        $this->assertNotNull($health['operator_metrics']['runs']['oldest_replay_blocked_at']);
        $this->assertSame('warning', $checks[$scenario['health_check']]);
    }

    public function testActivityHeartbeatHistoryCorpusBoundsRecordedHeartbeats(): void
    {
        $path = self::FIXTURE_DIR . '/activity-heartbeat-history-bound.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The activity heartbeat history evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['activity_heartbeat_history_bound'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $startedAt = Carbon::parse('2026-11-11 00:00:00');
        $bridge = app(ActivityTaskBridge::class);

        try {
            foreach (['unchanged', 'changing'] as $mode) {
                Carbon::setTestNow($startedAt);
                $stub = WorkflowStub::make($fixture['workflow']['type'], "regression-corpus-heartbeat-{$mode}");
                $stub->start(...$fixture['workflow']['arguments']);
                $run = WorkflowRun::query()->findOrFail($stub->runId());
                $this->runReadyWorkflowTask($run);
                $activityTask = WorkflowTask::query()
                    ->where('workflow_run_id', $run->id)
                    ->where('task_type', TaskType::Activity->value)
                    ->sole();
                $claim = $bridge->claim($activityTask->id, 'corpus-heartbeat-worker');
                $this->assertIsArray($claim);

                for ($second = 1; $second <= $scenario['heartbeat_seconds']; ++$second) {
                    Carbon::setTestNow($startedAt->copy()->addSeconds($second));
                    $bridge->heartbeat($claim['activity_attempt_id'], $mode === 'unchanged'
                        ? $scenario['unchanged_progress']
                        : [
                            'current' => $second,
                        ]);
                }

                $recorded = WorkflowHistoryEvent::query()
                    ->where('workflow_run_id', $run->id)
                    ->where('event_type', HistoryEventType::ActivityHeartbeatRecorded->value)
                    ->orderBy('sequence')
                    ->get();
                if ($mode === 'unchanged') {
                    $this->assertCount($scenario['unchanged_events'], $recorded);
                } else {
                    $this->assertSame(
                        $scenario['changing_recorded_current'],
                        $recorded->map(
                            static fn (WorkflowHistoryEvent $event): mixed => $event->payload['progress']['current'] ?? null,
                        )->all(),
                    );
                }
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testScheduleBufferedActionChangeCorpusDropsTheBufferedFire(): void
    {
        $path = self::FIXTURE_DIR . '/schedule-buffered-action-change.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The buffered action change evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['schedule_buffered_action_change'];
        $this->clearWorkflowState();
        $schedule = ScheduleManager::create(
            scheduleId: 'regression-corpus-buffered-action-change',
            workflowClass: $fixture['workflow']['type'],
            cronExpression: $scenario['cron'],
            overlapPolicy: \Workflow\V2\Enums\ScheduleOverlapPolicy::BufferOne,
        );
        $schedule->bufferAction(\Carbon\CarbonImmutable::parse($scenario['occurrence']));
        $schedule->save();
        $action = $schedule->fresh()
->action;
        $action['input'] = ['changed'];

        ScheduleManager::update($schedule->fresh(), action: $action);

        $this->assertFalse($schedule->fresh()->hasBufferedActions());
        $skip = \Workflow\V2\Models\WorkflowScheduleHistoryEvent::query()
            ->where('workflow_schedule_id', $schedule->id)
            ->where('event_type', HistoryEventType::ScheduleTriggerSkipped->value)
            ->sole();
        $this->assertSame($scenario['reason'], $skip->payload['reason']);
    }

    public function testMetadataLimitParityCorpusRefusesTheSameMemoOnStartAndUpsert(): void
    {
        $path = self::FIXTURE_DIR . '/metadata-limit-parity.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The metadata limit parity evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['metadata_limit_parity'];
        $this->clearWorkflowState();
        WorkflowStub::fake();
        $memo = [
            $scenario['memo_key'] => str_repeat('a', $scenario['memo_value_characters']),
        ];

        try {
            WorkflowStub::make(\Tests\Fixtures\V2\TestLargeMemoWorkflow::class, 'regression-corpus-memo-cap-start')
                ->start([
                    'ok' => 'x',
                ], \Workflow\V2\StartOptions::rejectDuplicate()->withMemo($memo));
            $this->fail('Start accepted a memo value over the fixed cap.');
        } catch (\Workflow\V2\Exceptions\StructuralLimitExceededException $exception) {
            $this->assertSame($scenario['limit_name'], $exception->limitName);
        }

        $workflow = WorkflowStub::make(\Tests\Fixtures\V2\TestLargeMemoWorkflow::class, 'regression-corpus-memo-cap');
        $workflow->start($memo);
        $failed = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('event_type', HistoryEventType::WorkflowFailed->value)
            ->sole();
        $this->assertSame($scenario['failure_category'], $failed->payload['failure_category']);
        $this->assertSame($scenario['limit_kind'], $failed->payload['structural_limit_kind']);
        $this->assertSame($scenario['limit_name'], $failed->payload['structural_limit_name']);
        $this->assertSame($scenario['limit'], $failed->payload['structural_limit_configured']);
    }

    public function testRedrivePendingMessageCorpusReachesTheSuccessor(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-pending-message-transfer.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive pending-message evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_pending_message_transfer'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
            'workflows.v2.testing.redrive_failures_before_success' => 1,
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $drain = function (): void {
            for ($i = 0; $i < 50; ++$i) {
                $task = \Workflow\V2\Models\WorkflowTask::query()
                    ->where('status', \Workflow\V2\Enums\TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $job = match ($task->task_type) {
                    \Workflow\V2\Enums\TaskType::Workflow => new RunWorkflowTask($task->id),
                    \Workflow\V2\Enums\TaskType::Activity => new \Workflow\V2\Jobs\RunActivityTask($task->id),
                    \Workflow\V2\Enums\TaskType::Timer => new \Workflow\V2\Jobs\RunTimerTask($task->id),
                };
                $this->app->call([$job, 'handle']);
            }
        };
        $send = static function (WorkflowRun $run, string $reference) use ($scenario): void {
            (new \Workflow\V2\Support\MessageService())->sendMessage(
                $run,
                \Workflow\V2\Enums\MessageChannel::WorkflowMessage,
                $run->workflow_instance_id,
                $reference,
                $scenario['stream'],
            );
        };

        $instanceId = 'regression-corpus-redrive-pending-message';
        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $drain();
        $source = WorkflowRun::query()->where('workflow_instance_id', $instanceId)->sole();
        $stub->signal($scenario['signal']);
        $send($source, $scenario['before_failure']);
        $drain();
        $this->assertTrue($stub->refresh()->failed());
        $send($source->fresh(), $scenario['while_failed']);

        $result = app(WorkflowControlPlane::class)->redrive($instanceId, $source->id);
        $this->assertTrue($result['accepted'], (string) $result['reason']);
        $drain();

        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['output'], $successor->workflowOutput());
    }

    public function testMessageStreamEmptyReceiveCorpusReplaysTheBranchTheRunTook(): void
    {
        $path = self::FIXTURE_DIR . '/message-stream-empty-receive-replays-empty.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The empty-receive replay evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['message_stream_empty_receive_replays_empty'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        Cache::forget('test:redrive:first-calls');
        $drain = function (): void {
            for ($i = 0; $i < 50; ++$i) {
                $task = \Workflow\V2\Models\WorkflowTask::query()
                    ->where('status', \Workflow\V2\Enums\TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $job = match ($task->task_type) {
                    \Workflow\V2\Enums\TaskType::Workflow => new RunWorkflowTask($task->id),
                    \Workflow\V2\Enums\TaskType::Activity => new \Workflow\V2\Jobs\RunActivityTask($task->id),
                    \Workflow\V2\Enums\TaskType::Timer => new \Workflow\V2\Jobs\RunTimerTask($task->id),
                };
                $this->app->call([$job, 'handle']);
            }
        };

        $instanceId = 'regression-corpus-empty-receive';
        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $drain();
        $run = WorkflowRun::query()->where('workflow_instance_id', $instanceId)->sole();
        $stub->signal($scenario['signal']);
        $drain();
        (new \Workflow\V2\Support\MessageService())->sendMessage(
            $run,
            \Workflow\V2\Enums\MessageChannel::WorkflowMessage,
            $instanceId,
            $scenario['arrives_after_first_turn'],
            $scenario['stream'],
        );
        $stub->signal($scenario['signal']);
        $drain();

        $this->assertTrue($stub->refresh()->completed(), (string) $stub->refresh()->status());
        $this->assertSame($scenario['output'], $stub->output());
    }

    public function testContinueAsNewPendingMessageCorpusReachesTheContinuedRun(): void
    {
        $path = self::FIXTURE_DIR . '/continue-as-new-pending-message-transfer.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The continue-as-new pending-message evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['continue_as_new_pending_message_transfer'];
        self::stopWorkers();
        $this->clearWorkflowState();
        Queue::fake();
        config([
            'workflows.v2.task_dispatch_mode' => 'poll',
        ]);
        $drain = function (): void {
            for ($i = 0; $i < 50; ++$i) {
                $task = \Workflow\V2\Models\WorkflowTask::query()
                    ->where('status', \Workflow\V2\Enums\TaskStatus::Ready->value)
                    ->orderBy('created_at')
                    ->first();
                if ($task === null) {
                    return;
                }
                $this->app->call([new RunWorkflowTask($task->id), 'handle']);
            }
        };

        $instanceId = 'regression-corpus-continue-as-new-pending-message';
        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $drain();
        $first = WorkflowRun::query()->where('workflow_instance_id', $instanceId)->sole();
        $stub->signal($scenario['signal']);
        foreach ($scenario['messages'] as $reference) {
            (new \Workflow\V2\Support\MessageService())->sendMessage(
                $first,
                \Workflow\V2\Enums\MessageChannel::WorkflowMessage,
                $instanceId,
                $reference,
                $scenario['stream'],
            );
        }
        $drain();

        $continued = WorkflowRun::query()
            ->where('workflow_instance_id', $instanceId)
            ->where('run_number', 2)
            ->sole();
        $this->assertSame($scenario['output'], $continued->workflowOutput());
    }

    public function testRedriveTypedLineageCorpusLinksBothRunsFromHistory(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-typed-lineage.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive typed-lineage evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_typed_lineage'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-lineage');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertTrue($stub->refresh()->failed());
        $source = WorkflowRun::query()->findOrFail($stub->runId());
        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-lineage', $source->id);
        $this->assertTrue($result['accepted'], (string) $result['reason']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);

        foreach ([
            [RunLineageView::parentsForRun($successor->fresh()), $source->id, $scenario['source_run_number']],
            [
                RunLineageView::continuedWorkflowsForRun($source->fresh()),
                $successor->id,
                $scenario['successor_run_number'],
            ],
        ] as [$entries, $runId, $runNumber]) {
            $redrive = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => $entry['link_type'] === $scenario['link_type'],
            ));
            $this->assertCount(1, $redrive);
            $this->assertSame($runId, $redrive[0]['workflow_run_id']);
            $this->assertSame($runNumber, $redrive[0]['run_number']);
            $this->assertSame($scenario['history_authority'], $redrive[0]['history_authority']);
            $this->assertSame($scenario['diagnostic_only'], $redrive[0]['diagnostic_only']);
        }
    }

    public function testFractionalRedriveClocksSurviveRepeatedNativeAdmissionAndColdReplay(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-fractional-clock.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The fractional redrive clock evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_fractional_clock'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
            'workflows.v2.testing.redrive_failures_before_success' => $scenario['redrives'],
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();
        try {
            Carbon::setTestNow(Carbon::parse($scenario['source_times']['started_at']));
            $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-fractional-clock');
            $stub->start(...$fixture['workflow']['arguments']);
            Carbon::setTestNow(Carbon::parse($scenario['source_times']['timer_fired_at']));
            $timer = WorkflowTask::query()
                ->where('workflow_run_id', $stub->runId())
                ->where('task_type', TaskType::Timer->value)
                ->sole();
            $this->app->call([new RunTimerTask($timer->id), 'handle']);
            $source = WorkflowRun::query()->findOrFail($stub->runId());
            $this->assertSame(RunStatus::Failed, $source->status);
            // Give the consumed activity a distinct persisted instant. The real
            // admission, timer and failure lifecycle ran before this clock mutation.
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $source->id)
                ->where('event_type', HistoryEventType::ActivityCompleted)
                ->sole()
                ->forceFill([
                    'recorded_at' => Carbon::parse($scenario['source_times']['activity_completed_at']),
                ])->save();
            $originalHistory = $source->historyEvents()
                ->get()
                ->toArray();
            $predecessor = $source;
            $firstSerializedClocks = null;
            for ($attempt = 1; $attempt <= $scenario['redrives']; ++$attempt) {
                Carbon::setTestNow(now()->addMinutes($scenario['redrive_after_minutes']));
                $result = app(WorkflowControlPlane::class)->redrive($source->workflow_instance_id, $predecessor->id);
                $this->assertTrue($result['accepted'], (string) $result['reason']);
                $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
                $this->assertSame(
                    $attempt === $scenario['redrives'] ? RunStatus::Completed : RunStatus::Failed,
                    $successor->status,
                );
                if ($successor->status === RunStatus::Completed) {
                    $this->assertSame(
                        $scenario['expected_times'],
                        (new QueryStateReplayer())->query($successor->fresh(), 'recordedTimes', []),
                    );
                    $replayed = (new WorkflowReplayer())->replay($successor->fresh())
->workflow;
                    $this->assertInstanceOf(TestRedriveFractionalClockWorkflow::class, $replayed);
                    $this->assertSame($scenario['expected_times'], $replayed->recordedTimes());
                }
                $started = $successor->historyEvents()
                    ->where('event_type', HistoryEventType::WorkflowStarted)
                    ->sole();
                $activity = $successor->historyEvents()
                    ->where('event_type', HistoryEventType::ActivityCompleted)
                    ->orderBy('sequence')
                    ->firstOrFail();
                $fired = $successor->historyEvents()
                    ->where('event_type', HistoryEventType::TimerFired)
                    ->sole();
                $serializedClocks = [
                    $started->payload['replayed_started_at'],
                    $activity->payload['reused_recorded_at'],
                    $fired->payload['reused_recorded_at'],
                ];
                $this->assertSame(array_values($scenario['expected_times']), array_map(
                    static fn (string $clock): string => Carbon::parse($clock)->format('U.u'),
                    $serializedClocks,
                ));
                if ($firstSerializedClocks !== null) {
                    $this->assertSame($firstSerializedClocks, $serializedClocks);
                }
                $firstSerializedClocks ??= $serializedClocks;
                $this->assertSame(0, WorkflowTimer::query() ->where('workflow_run_id', $successor->id) ->count());
                $this->assertSame(0, WorkflowTask::query()
                    ->where('workflow_run_id', $successor->id)
                    ->where('task_type', TaskType::Timer->value)
                    ->count());
                $this->assertSame($originalHistory, $source->historyEvents()->get()->toArray());
                $predecessor = $successor;
            }
            $output = $predecessor->workflowOutput();
            unset($output['result']);
            $this->assertSame($scenario['expected_times'], $output);
            $this->assertSame(1, (int) Cache::get('test:redrive:first-calls'));
            $this->assertSame(3, (int) Cache::get('test:redrive:second-calls'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testRedriveReusedTimerCorpusDoesNotWaitAgain(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-timer-clock.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive reused-timer evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_reused_timer'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-timer');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->travel($scenario['timer_seconds'] + 1)
            ->seconds();
        $timerTask = WorkflowTask::query()
            ->where('workflow_run_id', $stub->runId())
            ->where('task_type', TaskType::Timer->value)
            ->firstOrFail();
        $this->app->call([new RunTimerTask($timerTask->id), 'handle']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $sourceFiredAt = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $sourceRunId)
            ->where('event_type', HistoryEventType::TimerFired->value)
            ->firstOrFail()
            ->recorded_at?->toIso8601String();

        $this->travel($scenario['redrive_after_minutes'])
            ->minutes();
        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-timer', $sourceRunId);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $this->assertSame($scenario['resume_step_sequence'], $result['resume_step_sequence']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame($scenario['successor_timer_tasks'], WorkflowTask::query()
            ->where('workflow_run_id', $successor->id)
            ->where('task_type', TaskType::Timer->value)
            ->count());
        $this->assertSame(
            $scenario['successor_timer_rows'],
            WorkflowTimer::query()->where('workflow_run_id', $successor->id)->count()
        );
        $this->assertSame($sourceFiredAt, $successor->workflowOutput()['time_after_timer']);
    }

    public function testRedriveReusedChildCorpusDoesNotRunTheChildAgain(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-reused-child-workflow.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive reused-child evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_reused_child_workflow'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-child');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $sourceCompletedAt = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $sourceRunId)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->sole()
            ->recorded_at?->toIso8601String();

        $this->travel($scenario['redrive_after_minutes'])
            ->minutes();
        $result = app(WorkflowControlPlane::class)->redrive('regression-corpus-redrive-child', $sourceRunId);

        $this->assertSame($scenario['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $this->assertSame($scenario['resume_step_sequence'], $result['resume_step_sequence']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($scenario['successor_status'], $successor->status->value);
        $this->assertSame($scenario['result'], $successor->workflowOutput()['result']);
        // A successor that ran the child again, or resumed it at its own
        // event time, would report the redrive time instead.
        $this->assertSame($sourceCompletedAt, $successor->workflowOutput()['time_after_child']);
        $this->assertSame($scenario['child_activity_calls'], (int) Cache::get('test:redrive:first-calls'));
        $this->assertSame(
            $scenario['child_links'],
            WorkflowLink::query()->where('link_type', 'child_workflow')->count()
        );
        $this->assertSame(
            $scenario['child_runs'],
            WorkflowRun::query()->where('workflow_type', 'test-redrive-greeting-child-workflow')->count()
        );
        foreach ($scenario['reused_events'] as $type) {
            $reused = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $successor->id)
                ->where('event_type', $type)
                ->sole();
            $this->assertSame($sourceRunId, $reused->payload['reused_from_run_id'] ?? null);
        }
    }

    public function testRedriveEligibilityCorpusReportsWhatRedriveDoes(): void
    {
        $path = self::FIXTURE_DIR . '/redrive-eligibility-report.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The redrive eligibility report evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['redrive_eligibility_report'];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        Cache::forget('test:redrive:first-calls');
        Cache::forget('test:redrive:second-calls');
        $this->clearWorkflowState();
        WorkflowStub::fake();
        $controlPlane = app(WorkflowControlPlane::class);

        $redrivable = $scenario['redrivable'];
        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-redrive-report');
        $stub->start(...$fixture['workflow']['arguments']);
        $this->assertTrue($stub->refresh()->failed());
        $sourceRunId = $stub->runId();
        $this->assertRedriveReport($controlPlane, $sourceRunId, $redrivable['before']);

        $result = $controlPlane->redrive('regression-corpus-redrive-report', $sourceRunId);

        $this->assertSame($redrivable['redrive'] === 'accepted', $result['accepted'], (string) $result['reason']);
        $successor = WorkflowRun::query()->findOrFail($result['workflow_run_id']);
        $this->assertSame($redrivable['successor_status'], $successor->status->value);
        $this->assertRedriveReport($controlPlane, $sourceRunId, $redrivable['source_after']);
        $this->assertRedriveReport($controlPlane, $successor->id, $redrivable['successor']);

        $refused = $scenario['refused'];
        $refusedStub = WorkflowStub::make($refused['workflow'], 'regression-corpus-redrive-report-refused');
        $refusedStub->start(...$refused['arguments']);
        $this->assertTrue($refusedStub->refresh()->failed());
        // This evidence covers a workflow-code failure from a release that
        // recorded no failure boundary. Current releases record one (#864 A3).
        $failure = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $refusedStub->runId())
            ->where('event_type', HistoryEventType::WorkflowFailed)
            ->sole();
        $legacyPayload = $failure->payload;
        unset($legacyPayload['failed_step_sequence'], $legacyPayload['failed_step_kind']);
        $failure->forceFill([
            'payload' => $legacyPayload,
        ])->save();
        $this->assertRedriveReport($controlPlane, $refusedStub->runId(), $refused['report']);
        $this->assertSame(
            $refused['redrive_reason'],
            $controlPlane->redrive('regression-corpus-redrive-report-refused', $refusedStub->runId())['reason'],
        );
    }

    public function testRecordedWorkflowFailureCorpusReplaysAsTheRecordedFailure(): void
    {
        $path = self::FIXTURE_DIR . '/recorded-workflow-failure-replay.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The recorded workflow failure replay evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['recorded_workflow_failure'];
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
        ]);
        $this->clearWorkflowState();

        $stub = WorkflowStub::make($scenario['workflow'], 'regression-corpus-recorded-workflow-failure');
        $stub->start();
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $this->runReadyWorkflowTask($run);
        $this->assertSame(RunStatus::Failed, $run->fresh()->status);

        $bundle = HistoryExport::forRun($run->fresh());
        $report = (new ReplayDiff())->diffExport($bundle);

        $this->assertSame($scenario['reproduced_status'], $report['status'], json_encode($report));
        $this->assertSame([
            'exception_class' => $scenario['exception_class'],
            'message' => $scenario['message'],
        ], $report['replay']['recorded_failure'] ?? null);

        foreach ($bundle['history_events'] as &$event) {
            if (($event['type'] ?? null) === HistoryEventType::WorkflowFailed->value) {
                $event['payload']['message'] = $scenario['different_message'];
            }
        }
        unset($event);
        $different = (new ReplayDiff())->diffExport($bundle);

        $this->assertSame($scenario['different_failure_status'], $different['status']);
        $this->assertSame($scenario['different_failure_reason'], $different['reason']);
        $this->assertSame($scenario['different_message'], $different['error']['recorded_failure']['message'] ?? null);
    }

    public function testAuthoredSourceReplayCorpusReportsTheSuspendedCall(): void
    {
        $path = self::FIXTURE_DIR . '/authored-call-step-reorder.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The authored replay source evidence is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
        ]);
        $this->clearWorkflowState();
        $run = $this->createRunFromFixture($fixture);

        TestReorderedReplayWorkflow::$timerFirst = false;
        try {
            $report = (new ReplayDiff())->diffRun($run->fresh());
        } finally {
            TestReorderedReplayWorkflow::$timerFirst = true;
        }
        $expected = $fixture['authored_replay_source'];
        $this->assertSame($expected['status'], $report['status']);
        $this->assertSame($expected['workflow_sequence'], $report['divergence']['workflow_sequence']);
        $location = $report['divergence']['workflow_source'];
        $this->assertSame($expected['workflow_source']['function'], $location['function']);
        $this->assertSame($expected['workflow_source']['file'], $location['file']);
        $this->assertGreaterThan(0, $location['line']);
    }

    public function testLateChildResumeCorpusCreatesDeliveryAfterALeasedParentWaits(): void
    {
        $path = self::FIXTURE_DIR . '/late-child-resolution-during-parent-lease.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retained late child delivery evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
            'workflows.v2.compatibility.current' => 'build-a',
            'workflows.v2.compatibility.supported' => ['build-a'],
        ]);
        $this->executeColdReplayFixture($fixture);
        $workflow = $fixture['workflow'];
        $stub = WorkflowStub::make($workflow['type']);
        $stub->start(...$workflow['arguments']);
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $parentTask = WorkflowTask::query()->where('workflow_run_id', $stub->runId())
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->assertTrue($bridge->claimStatus($parentTask->id, 'corpus-parent')['claimed']);
        $scheduled = array_values(array_filter($fixture['history'], static fn (array $event): bool =>
            $event['event_type'] === HistoryEventType::ChildWorkflowScheduled->value));
        $this->assertCount(2, $scheduled);
        $commands = [];
        foreach ($scheduled as $index => $event) {
            $commands[] = [
                'type' => 'start_child_workflow',
                'workflow_type' => $event['payload']['child_workflow_type'],
                'arguments' => Serializer::serialize([$workflow['arguments'][$index]]),
            ];
        }
        $this->assertTrue($bridge->complete($parentTask->id, $commands)['completed']);
        $childTasks = WorkflowLink::query()->where('parent_workflow_run_id', $stub->runId())
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowLink $link): WorkflowTask => WorkflowTask::query()
                ->where('workflow_run_id', $link->child_workflow_run_id)
                ->where('task_type', TaskType::Workflow->value)->sole());
        $this->assertCount(2, $childTasks);
        $outcomes = array_values(array_filter($fixture['history'], static fn (array $event): bool =>
            $event['event_type'] === HistoryEventType::ChildRunCompleted->value));
        $resumeTask = null;
        foreach ($outcomes as $index => $event) {
            $this->assertTrue($bridge->claimStatus($childTasks[$index]->id, 'corpus-child')['claimed']);
            $this->assertTrue($bridge->complete($childTasks[$index]->id, [[
                'type' => 'complete_workflow',
                'result' => $event['payload']['output'],
                'payload_codec' => $event['payload']['payload_codec'],
            ]])['completed']);
            if ($index === 0) {
                $resumeTask = WorkflowTask::query()->where('workflow_run_id', $stub->runId())
                    ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)
                    ->sole();
                $this->assertTrue($bridge->claimStatus($resumeTask->id, 'corpus-parent')['claimed']);
                $history = $bridge->historyPayload($resumeTask->id);
                $this->assertCount(1, array_filter($history['history_events'], static fn (array $event): bool =>
                    $event['event_type'] === HistoryEventType::ChildRunCompleted->value));
            }
        }
        $this->assertInstanceOf(WorkflowTask::class, $resumeTask);
        $timer = array_values(array_filter($fixture['history'], static fn (array $event): bool =>
            $event['event_type'] === HistoryEventType::TimerScheduled->value))[0];
        $waiting = $bridge->complete($resumeTask->id, [[
            'type' => 'start_timer',
            'delay_seconds' => $timer['payload']['delay_seconds'],
        ]]);
        $this->assertTrue($waiting['completed']);
        $this->assertSame(RunStatus::Waiting->value, $waiting['run_status']);
        $ready = WorkflowTask::query()->where('workflow_run_id', $stub->runId())
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->get();
        $this->assertCount(1, $ready, 'Late child history needs delivery before the unrelated timer fires.');
        $followUp = $ready->sole();
        $this->assertContains($followUp->id, $waiting['created_task_ids']);
        $this->assertTrue($followUp->available_at->lessThanOrEqualTo(now()));
        $this->assertTrue($bridge->claimStatus($followUp->id, 'corpus-parent-replay')['claimed']);
        $history = $bridge->historyPayload($followUp->id);
        $step = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $stub->id(),
            $stub->runId(),
            $workflow['arguments'],
            $workflow['payload_codec'],
            $history['history_events'],
        )->step();
        $this->assertTrue($step->completed);
        $this->assertSame($fixture['expected']['result']['children'], $step->result['children']);
        $this->assertTrue($bridge->complete($followUp->id, $step->commands)['completed']);
        $this->assertSame(RunStatus::Completed, WorkflowRun::query()->findOrFail($stub->runId())->status);
    }

    public function testSeparateStorageCorpusPublishesOnlyAfterItsTransactionCommits(): void
    {
        $this->assertStorageCorpusFixture('separate-storage-transaction-commit', false);
        $this->assertStorageCorpusFixture('separate-storage-interleaved-callbacks', true);
    }

    public function testTerminalCloseCorpusRetainsEveryCancellationWithinItsHistoryReadBudget(): void
    {
        $path = self::FIXTURE_DIR . '/terminal-close-inventory-history-budget.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The terminal close inventory evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['terminal_close_inventory'];
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
            'workflows.v2.history_event_model' => TerminalCloseCorpusHistory::class,
        ]);

        foreach ($scenario['commands'] as $command) {
            $this->clearWorkflowState();
            $stub = WorkflowStub::make($fixture['workflow']['type']);
            $stub->start(...$fixture['workflow']['arguments']);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            $bridge = app(DefaultWorkflowTaskBridge::class);
            $task = $run->tasks()
                ->where('task_type', TaskType::Workflow)->where('status', TaskStatus::Ready)->sole();
            $this->assertNotNull($bridge->claim($task->id, 'terminal-corpus-worker'));
            $commands = [
                ...array_fill(0, $scenario['timers'], [
                    'type' => 'start_timer',
                    'delay_seconds' => 3600,
                ]),
                ...array_fill(0, $scenario['activities'], [
                    'type' => 'schedule_activity',
                    'activity_type' => 'terminal-corpus-activity',
                ]),
                [
                    'type' => 'open_signal_wait',
                    'signal_name' => 'terminal-corpus-wait',
                ],
            ];
            $completed = $bridge->completeForProtocol($task->id, $commands, $fixture['protocol_version']);
            $this->assertTrue($completed['completed'], json_encode($completed, JSON_THROW_ON_ERROR));
            $before = $run->historyEvents()
                ->count();
            TerminalCloseCorpusHistory::$reads = 0;
            TerminalCloseCorpusHistory::$watch = true;
            try {
                $closed = $command === 'cancel' ? $stub->attemptCancel($scenario['reason'])
                    : $stub->attemptTerminate($scenario['reason']);
            } finally {
                TerminalCloseCorpusHistory::$watch = false;
            }
            $reads = TerminalCloseCorpusHistory::$reads;
            $this->assertTrue($closed->accepted());
            $this->assertSame(
                $command === 'cancel' ? RunStatus::Cancelled : RunStatus::Terminated,
                $run->fresh()
->status
            );
            foreach ([
                HistoryEventType::TimerCancelled->value => $scenario['timers'],
                HistoryEventType::ActivityCancelled->value => $scenario['activities'],
            ] as $type => $count) {
                $this->assertSame($count, $run->historyEvents()->where('event_type', $type)->count());
            }
            $units = $before + 2 * ($scenario['timers'] + $scenario['activities']) + 64;
            $this->assertLessThanOrEqual($scenario['maximum_history_reads_per_unit'] * $units, $reads);
        }
    }

    public function testTerminalNotificationCorpusWaitsForCleanupAndTheStorageCommit(): void
    {
        $path = self::FIXTURE_DIR . '/cooperative-cleanup-terminal-notification.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retained terminal lifecycle notification evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
            'workflows.v2.compatibility.current' => 'build-a',
            'workflows.v2.compatibility.supported' => ['build-a'],
        ]);
        $events = [];
        foreach (['WorkflowCancelled', 'WorkflowTerminated'] as $name) {
            Event::listen('Workflow\\V2\\Events\\' . $name, static function ($event) use (&$events): void {
                $events[] = $event;
            });
        }
        $this->executeColdReplayFixture($fixture);
        $this->assertCount(0, $events, 'Cold replay with pending cleanup cannot announce a terminal close.');
        $scenario = $fixture['terminal_notification'];

        foreach ($scenario['commands'] as $command) {
            $this->clearWorkflowState();
            $events = [];
            $stub = WorkflowStub::make($fixture['workflow']['type']);
            $stub->start(...$fixture['workflow']['arguments']);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            $this->runReadyWorkflowTask($run);

            try {
                if ($command === 'cooperative') {
                    $this->assertTrue($stub->requestCancellation(
                        $scenario['reason'],
                        $scenario['cleanup_timeout_seconds']
                    )->accepted());
                    $this->assertCount(0, $events, 'Admission is not terminal cancellation.');
                    $this->runReadyWorkflowTask($run);
                    $runActivity = function () use ($run): void {
                        $task = $run->tasks()
                            ->where('task_type', TaskType::Activity)
                            ->where('status', TaskStatus::Ready)->sole();
                        $this->app->call([new RunActivityTask($task->id), 'handle']);
                    };
                    $runActivity();
                    $this->assertSame(1, $run->historyEvents()
                        ->where('event_type', HistoryEventType::ActivityRetryScheduled)->count());
                    $this->assertCount(0, $events, 'Cleanup retry is not terminal cancellation.');
                    Carbon::setTestNow(now()->addSeconds($scenario['cleanup_retry_delay_seconds']));
                    $runActivity();
                    $this->assertCount(0, $events);
                }

                DB::connection()->transaction(function () use ($command, $scenario, $stub, $run, &$events): void {
                    if ($command === 'cooperative') {
                        $this->runReadyWorkflowTask($run);
                        $this->assertSame($scenario['cleanup_memo'], $stub->refresh()->memo());
                    } else {
                        $result = $command === 'cancel' ? $stub->cancel($scenario['reason']) : $stub->terminate(
                            $scenario['reason']
                        );
                        $this->assertTrue($result->accepted());
                    }
                    $this->assertTrue($stub->refresh()->run()->status->isTerminal());
                    $this->assertCount(0, $events, 'The storage transaction has not committed yet.');
                });

                $run->refresh();
                $terminal = $command === 'terminate' ? 'WorkflowTerminated' : 'WorkflowCancelled';
                $this->assertCount(1, $events, 'The committed close must notify the embedded application.');
                $this->assertSame('Workflow\\V2\\Events\\' . $terminal, $events[0]::class);
                $this->assertSame($stub->id(), $events[0]->instanceId);
                $this->assertSame($run->id, $events[0]->runId);
                $this->assertSame($scenario['reason'], $events[0]->reason);
                $this->assertSame($run->closed_at->toISOString(), $events[0]->closedAt);
                $this->assertSame(1, $run->historyEvents()->where('event_type', $terminal)->count());
                $history = $run->historyEvents()
                    ->get()
                    ->toArray();
                $lastWorkflowTask = $run->tasks()
                    ->where('task_type', TaskType::Workflow)
                    ->latest('created_at')
                    ->firstOrFail()
                    ->id;
                $this->app->call([new RunWorkflowTask($lastWorkflowTask), 'handle']);
                $this->assertCount(1, $events, 'A redelivered workflow job cannot announce another close.');
                $this->assertSame($history, $run->historyEvents()->get()->toArray());
            } finally {
                Carbon::setTestNow();
            }
        }
    }

    public function testRetriedActivityCancellationCorpusKeepsTheCompletedTaskAndAcknowledgesTheLiveTask(): void
    {
        $path = self::FIXTURE_DIR . '/retried-activity-cancellation-live-task.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retained retried-activity cancellation evidence is absent.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        Queue::fake();
        config([
            'queue.default' => 'database',
            'workflows.v2.compatibility.current' => 'build-a',
            'workflows.v2.compatibility.supported' => ['build-a'],
        ]);
        $this->executeColdReplayFixture($fixture);
        $scenario = $fixture['retry_cancellation'];
        $scheduled = collect($fixture['history'])->firstWhere('event_type', 'ActivityScheduled')['payload'];
        $recordedCancellation = collect($fixture['history'])->firstWhere('event_type', 'ActivityCancelled')['payload'];
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $activities = $this->app->make(ActivityTaskBridge::class);
        $lease = static function (WorkflowTask $task): WorkflowTask {
            $task->forceFill([
                'status' => TaskStatus::Leased,
                'lease_owner' => 'portable-worker',
                'lease_expires_at' => now()
                    ->addMinutes(5),
            ])->save();
            return $task;
        };
        foreach ($scenario['policies'] as $policyValue) {
            $this->clearWorkflowState();
            $policy = CancellationPolicy::from($policyValue);
            $stub = WorkflowStub::make(
                $fixture['workflow']['type'],
                'corpus-retried-cancellation-' . ++$this->workflowNumber
            );
            $stub->start(...$fixture['workflow']['arguments']);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            $initial = $lease($run->tasks()->where('task_type', TaskType::Workflow)->sole());
            $commands = WorkflowCommandNormalizer::normalize([[
                'type' => 'schedule_activity',
                'activity_type' => $scheduled['activity_type'],
                'arguments' => Serializer::serialize($scenario['activity_arguments']),
                'cancellation_policy' => $policy->value,
                'retry_policy' => $scenario['retry_policy'],
            ]], $fixture['protocol_version']);
            $this->assertTrue($bridge->complete($initial->id, $commands)['completed']);
            $execution = $run->activityExecutions()
                ->sole();
            $firstTask = $run->tasks()
                ->where('task_type', TaskType::Activity)->sole();
            $this->assertTrue($activities->claimStatus($firstTask->id, 'first-owner')['claimed']);
            $firstAttempt = $execution->attempts()
                ->sole();
            $retry = $activities->fail($firstAttempt->id, [
                'class' => \RuntimeException::class,
                'message' => 'temporary failure',
            ]);
            $this->assertTrue($retry['recorded']);
            $liveTask = WorkflowTask::query()->findOrFail($retry['next_task_id']);
            $this->assertTrue($activities->claimStatus($liveTask->id, 'replacement-owner')['claimed']);
            $liveAttempt = $execution->attempts()
                ->where('attempt_number', $recordedCancellation['attempt_number'])->sole();
            $this->assertSame($scenario['completed_task_status'], $firstTask->refresh()->status->value);
            $completedBefore = $firstTask->getRawOriginal();
            $this->assertTrue(
                $stub->requestCancellation('maintenance', $scenario['cleanup_timeout_seconds'])->accepted()
            );
            $run->refresh();
            $deadline = $run->cancellation_deadline_at->toISOString();
            $ready = static fn (): WorkflowTask => $run->tasks()
                ->where('task_type', TaskType::Workflow)->where('status', TaskStatus::Ready)->sole();
            $deliver = static fn (WorkflowTask $task): array => $bridge->deliverCancellation(
                $task->id,
                $run->cancellation_request_command_id,
                $scheduled['sequence'],
                'activity'
            );
            $delivery = $deliver($lease($ready()));
            $this->assertSame($policy === CancellationPolicy::TryCancel, $delivery['delivered']);
            if ($policy === CancellationPolicy::WaitCancellationCompleted) {
                $this->assertTrue($delivery['claim_released']);
                $this->assertSame('cancellation_waiting_for_activity', $delivery['reason']);
            }
            $this->assertSame($completedBefore, $firstTask->refresh()->getRawOriginal());
            $this->assertSame($scenario['live_task_status'], $liveTask->refresh()->status->value);
            $this->assertNull($liveTask->lease_expires_at);
            $cancelled = $run->historyEvents()
                ->where('event_type', HistoryEventType::ActivityCancelled)->sole();
            $this->assertSame($liveTask->id, $cancelled->payload['task']['id']);
            $this->assertSame($liveAttempt->id, $cancelled->payload['activity_attempt']['id']);
            $accepted = ActivityCancellationAcknowledgement::recordStopped(
                $liveAttempt->id,
                'replacement-owner',
                $run->cancellation_request_command_id
            );
            $this->assertTrue($accepted['acknowledged']);
            $this->assertFalse($accepted['duplicate']);
            $duplicate = ActivityCancellationAcknowledgement::recordStopped(
                $liveAttempt->id,
                'replacement-owner',
                $run->cancellation_request_command_id
            );
            $this->assertTrue($duplicate['acknowledged']);
            $this->assertTrue($duplicate['duplicate']);
            $this->assertSame($accepted['history_event_id'], $duplicate['history_event_id']);
            $this->assertSame(
                1,
                $run->historyEvents()
                    ->where('event_type', HistoryEventType::ActivityCancellationAcknowledged)->count()
            );
            if ($policy === CancellationPolicy::WaitCancellationCompleted) {
                $this->assertTrue($deliver($lease($ready()))['delivered']);
            }
            $this->assertSame($deadline, $run->refresh()->cancellation_deadline_at->toISOString());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCommittedTimerContinuationUsesOneWorkflowConstruction(): void
    {
        $path = self::FIXTURE_DIR . '/embedded-committed-timer-continuation.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The retained timer evidence is not present in this source revision.');
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->clearWorkflowState();
        $previousQueue = Queue::getFacadeRoot();
        $keys = ['queue.default', 'queue.connections.database', 'workflows.v2.queue',
            'workflows.v2.task_dispatch_mode', 'workflows.v2.live_execution'];
        $previous = array_combine($keys, array_map(static fn (string $key): mixed => config($key), $keys));
        config([
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'table' => 'jobs',
                'queue' => 'corpus-live',
                'retry_after' => 90,
            ],
            'workflows.v2.queue' => 'corpus-live',
            'workflows.v2.task_dispatch_mode' => 'queue',
            'workflows.v2.live_execution' => [
                'workflows' => [$fixture['workflow']['type']],
                'build' => 'corpus-live',
            ],
        ]);
        $this->app->forgetInstance('queue');
        Queue::swap($this->app->make('queue'));
        $constructions = 0;
        $count = false;
        $this->app->resolving($fixture['workflow']['type'], static function () use (&$constructions, &$count): void {
            if ($count) {
                ++$constructions;
            }
        });
        Carbon::setTestNow('2026-10-17 15:15:00.123456');
        try {
            $stub = WorkflowStub::make($fixture['workflow']['type'], 'corpus-live');
            $stub->start(...[...$fixture['workflow']['arguments'], new StartOptions(
                executionTimeoutSeconds: 120,
                runTimeoutSeconds: 90,
            )]);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            $deadlines = [$run->getRawOriginal('execution_deadline_at'), $run->getRawOriginal('run_deadline_at')];
            $worker = $this->app->make('queue.worker');
            $work = static fn () => $worker->runNextJob('database', 'corpus-live', new WorkerOptions(sleep: 0));
            $count = true;
            $work();
            $prefix = $run->historyEvents()
                ->get()
                ->map->getRawOriginal()
                ->all();
            Carbon::setTestNow(now()->addSeconds(2));
            $work();
            $work();
            $this->assertSame('completed', $stub->refresh()->status());
            $this->assertSame([
                'waited' => true,
                'workflow_id' => $stub->id(),
                'run_id' => $run->id,
            ], $stub->output());
            $this->assertSame(
                1,
                $constructions,
                'The committed timer continuation must not reconstruct its completed prefix.'
            );
            $this->assertSame(
                $prefix,
                $run->historyEvents()
                    ->limit(count($prefix))
                    ->get()
                    ->map->getRawOriginal()
                    ->all()
            );
            $this->assertSame($deadlines, [$run->fresh()->getRawOriginal('execution_deadline_at'),
                $run->fresh()
                    ->getRawOriginal('run_deadline_at')]);
            $this->assertSame(3, $run->tasks()->count());
            $this->assertSame(3, $run->tasks()->where('status', 'completed')->where('attempt_count', 1)->count());
            $this->assertSame(0, (int) $run->tasks()->sum('repair_count'));
        } finally {
            Carbon::setTestNow();
            Queue::swap($previousQueue);
            config($previous);
            DB::table('jobs')->where('queue', 'corpus-live')->delete();
        }
    }

    public function testFixturesExecuteThroughDeclaredReplayConsumers(): void
    {
        self::stopWorkers();

        config([
            'app.name' => 'Embedded Upgrade Host',
            'queue.default' => 'database',
            'workflows.v2.compatibility.current' => 'build-a',
            'workflows.v2.compatibility.supported' => ['build-a'],
        ]);
        Queue::fake();

        foreach ($this->fixtures() as $fixture) {
            if (isset($fixture['protected_payload'])) {
                $this->assertStepMatches($fixture['expected'], ProtectedReplayFixture::step($fixture), $fixture['id']);

                continue;
            }
            $this->executeColdReplayFixture($fixture);
            if ($fixture['id'] === 'embedded-authored-call-step-reorder') {
                continue; // The offline replay report is asserted in the dedicated corpus test.
            }

            if ($fixture['id'] === 'replay-aware-logger-committed-prefix') {
                $this->assertReplayAwareLoggerSkipsTheCommittedPrefix($fixture);
                continue;
            }

            if (in_array($fixture['id'], [
                'embedded-parallel-propagate-same-millisecond',
                'embedded-parallel-explicit-failure-clock',
                'embedded-parallel-cancel-sibling',
                'embedded-parallel-settle-last-member',
            ], true)) {
                $this->assertEmbeddedParallelFailurePolicyReplay($fixture);
                continue;
            }

            if ($fixture['id'] === 'signal-timeout-before-later-cancellation') {
                $this->assertSignalTimeoutSurvivesLaterCancellation($fixture);
                continue;
            }
            if ($fixture['id'] === 'selection-cancelled-signal-occurrence') {
                $this->assertLaterSignalBelongsToItsCurrentSelection($fixture);
                continue;
            }
            if ($fixture['id'] === 'cooperative-delivery-ends-signal-wait-attribution') {
                $this->assertDeliveredCancellationEndsTheSignalWait($fixture);
                continue;
            }

            if ($fixture['id'] === 'selection-child-await-history') {
                // The live park and resume records are covered by the dedicated test.
                continue;
            }

            if (in_array($fixture['id'], [
                'tracked-embedded-child-scheduling-turn',
                'tracked-embedded-signal-and-update-applications',
                'tracked-embedded-timer-outcome-before-turn',
                'tracked-embedded-timer-application-export',
                'terminal-tracked-history-import',
            ], true)) {
                // Dedicated tests run the queued workflow and inspect its persisted turn records.
                continue;
            }

            if ($fixture['id'] === 'workflow-failure-pending-update-history-budget') {
                // The live refusal and retry are covered by the dedicated corpus test.
                continue;
            }

            if ($fixture['id'] === 'timeout-cleanup-observation-preempted') {
                // The live timeout and terminal readback run in the dedicated corpus test.
                continue;
            }

            if ($fixture['id'] === 'timeout-cleanup-summary-listed') {
                // The live projection at entry and close runs in the dedicated corpus test.
                continue;
            }

            if ($fixture['id'] === 'version-usage-retained-reused-decision') {
                config()->set('app.key', 'version-usage-corpus-signing-key');
                $this->assertVersionUsageRetainedDecision($fixture);
                continue;
            }

            if ($fixture['id'] === 'cooperative-cleanup-terminal-notification') {
                // Its live cleanup, commit and notification proof runs in the dedicated corpus test.
                continue;
            }

            if ($fixture['id'] === 'retried-activity-cancellation-live-task') {
                // Its live retry/delivery proof is exercised by the dedicated corpus test.
                continue;
            }

            if ($fixture['id'] === 'embedded-committed-timer-continuation') {
                // Its positive executor path runs in the isolated queue test above.
                continue;
            }

            if ($fixture['id'] === 'activity-lease-expired-late-completion-audit') {
                $this->clearWorkflowState();
                $this->assertExpiredLeaseLateCompletionAppendsItsAudit($fixture);
                continue;
            }

            if ($fixture['id'] === 'external-worker-pending-count-limit-rollback') {
                $this->assertExternalWorkerPendingCountLimitRollsBackCompletion($fixture);
                continue;
            }

            if ($fixture['id'] === 'update-tail-checkpoint-cursor') {
                $this->assertUpdateTailCheckpointRetainsItsCursor($fixture);
                continue;
            }

            if ($fixture['id'] === 'embedded-local-activity-retry-queue-delivery') {
                $this->assertEmbeddedLocalRetryQueuesItsOriginalTask($fixture);
                continue;
            }

            if ($fixture['id'] === 'prepared-v1-policy-refusal-legacy-zero-tail') {
                $this->clearWorkflowState();
                $run = $this->createRunFromFixture($fixture);
                $scheduled = collect($fixture['history'])->firstWhere('event_type', 'ActivityScheduled')['payload'];
                $completed = collect($fixture['history'])->firstWhere('event_type', 'ActivityCompleted')['payload'];
                // Embedded execution reloads both retained history and its
                // activity projection, unlike the history-only fiber runner.
                ActivityExecution::query()->create([
                    'id' => $scheduled['activity_execution_id'],
                    'workflow_run_id' => $run->id,
                    'sequence' => $scheduled['sequence'],
                    'activity_class' => $scheduled['activity_class'],
                    'activity_type' => $scheduled['activity_type'],
                    'status' => \Workflow\V2\Enums\ActivityStatus::Completed,
                    'attempt_count' => $completed['attempt_number'],
                    'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
                    'result' => $completed['result'],
                    'payload_codec' => $completed['payload_codec'],
                    'retry_policy' => $scheduled['activity']['retry_policy'],
                    'activity_options' => [
                        'execution_mode' => 'local',
                        'queue_bypassed' => true,
                        'routing' => 'workflow_worker_process',
                    ],
                    'connection' => $run->connection,
                    'queue' => $run->queue,
                ]);
                $before = $run->historyEvents()
                    ->count();
                $this->runReadyWorkflowTask($run);
                $this->assertSame(RunStatus::Completed, $run->refresh()->status);
                $this->assertSame([
                    ...$fixture['expected']['result'],
                    'workflow_id' => $run->workflow_instance_id,
                    'run_id' => $run->id,
                ], Serializer::unserializeWithCodec($run->outputPayloadCodec(), $run->output));
                $this->assertSame([120, 0], $run->historyEvents()
                    ->where('event_type', HistoryEventType::ActivityRetryScheduled)
                    ->orderBy('sequence')
                    ->get()
                    ->map(static fn (WorkflowHistoryEvent $event): int => $event->payload['retry_backoff_seconds'])
                    ->all());
                $this->assertSame($before + 1, $run->historyEvents()->count());
                $this->assertSame(1, $run->activityExecutions()->count());
                $this->assertSame(0, ActivityAttempt::query()->where('workflow_run_id', $run->id)->count());
                $this->assertEquals(
                    $scheduled['activity']['retry_policy'],
                    $run->activityExecutions()
                        ->sole()
->retry_policy
                );
                continue;
            }

            if ($fixture['id'] === 'nexus-sdk-caller-attribution') {
                $this->clearWorkflowState();
                $this->assertNexusCallerSdkAttribution($fixture);
                continue;
            }

            if ($fixture['id'] === 'workflow-service-operation-host-authority') {
                $this->clearWorkflowState();
                $this->assertNexusWorkerCannotSupplyAuthority($fixture);
                continue;
            }

            if (str_starts_with($fixture['id'], 'workflow-service-operation-protocol-')) {
                $this->assertServiceOperationProtocolPersistence($fixture);
                if ($fixture['protocol_version'] === '1.21') {
                    $this->assertServiceOperationProtocolPersistence($fixture, embedded: true);
                }
                continue;
            }

            if ($fixture['id'] === 'nexus-waiting-caller-terminal-delivery') {
                $this->clearWorkflowState();
                $this->assertWaitingNexusCallerReceivesResult(
                    $fixture['workflow']['type'],
                    $fixture['workflow']['arguments'],
                    $fixture['terminal_result'],
                );
                continue;
            }

            if ($fixture['id'] === 'nexus-original-deadline-cold-delivery') {
                $this->clearWorkflowState();
                $this->assertWaitingNexusCallerReceivesResult(
                    $fixture['workflow']['type'],
                    $fixture['workflow']['arguments'],
                    $fixture['terminal_result'],
                    $fixture['deadline_policy'],
                );
                continue;
            }

            if ($fixture['id'] === 'manual-repair-blocked-replay-with-pending-activity') {
                $this->assertRepairPrioritizesBlockedReplayAndPreservesAnOlderPendingActivity($fixture);
                continue;
            }

            if ($fixture['id'] === 'workflow-fault-backoff-repair-receipt') {
                $this->assertTargetedRepairReceiptPreservesColdReplay($fixture);
                continue;
            }

            if ($fixture['id'] === 'datetime-search-projection-history-repair') {
                $this->assertDatetimeSearchProjectionRepairPreservesItsOriginal($fixture);
                continue;
            }

            if ($fixture['id'] === 'repeated-version-legacy-clock-boundaries') {
                $this->assertRepeatedVersionClockBoundaries($fixture);
                continue;
            }

            if (in_array($fixture['id'], [
                'repeated-version-legacy-duplicates-completed',
                'repeated-version-legacy-duplicates-pending',
            ], true)) {
                $this->assertRepeatedVersionLegacyDuplicates($fixture);
                continue;
            }

            if (($fixture['id'] ?? null) === 'adjacent-condition-wait-occurrence-identity') {
                $this->assertAdjacentConditionWaitOccurrencesRemainDistinct($fixture);
            }

            if (($fixture['id'] ?? null) === 'parallel-child-group-final-sibling-release') {
                $this->assertLegacyParallelChildRawHistoryGap($fixture);
            }

            if (in_array($fixture['id'] ?? null, [
                'parallel-child-group-durable-command-sequence',
                'parallel-child-group-stranded-parent-recovery',
            ], true)) {
                $this->assertStandaloneParallelChildBarrierFixture($fixture);
            }

            if (($fixture['id'] ?? null) === 'signal-resumed-mixed-group-command-sequence') {
                $this->assertSignalResumedMixedGroupCommandSequenceFixture($fixture);
            }

            if (($fixture['id'] ?? null) === 'service-grouped-condition-physical-reopen') {
                $this->assertServiceGroupedConditionPhysicalReopen($fixture);
            }

            if (($fixture['id'] ?? null) === 'signal-applied-envelope-cold-replay') {
                $this->assertSignalAppliedEnvelopeColdReplay($fixture);
            }

            if (($fixture['id'] ?? null) === 'buffered-signal-committed-wait-reconciliation') {
                $this->assertBufferedSignalCommittedWaitReconciliation($fixture);
            }

            if (($fixture['id'] ?? null) === 'portable-local-activity-attempt-identity-cold-reload') {
                $this->assertPortableLocalActivityAttemptIdentitySurvivesColdReload($fixture);
            }

            if (($fixture['id'] ?? null) === 'portable-local-activity-mixed-worker-heartbeat-replay') {
                $this->assertPortableLocalActivityMixedWorkerHeartbeatReplay($fixture);
            }

            if (($fixture['id'] ?? null) === 'portable-local-activity-attempt-timeline-replay') {
                $this->assertPortableLocalActivityAttemptTimelineReplay($fixture);
            }

            if (($fixture['id'] ?? null) === 'portable-local-activity-timing-caps-cold-replay') {
                $this->assertLocalActivityTimingCapsBoundTheRecordedWalk($fixture);
            }

            if (($fixture['id'] ?? null) === 'portable-local-activity-failure-avro-cold-replay') {
                $this->assertPortableLocalActivityFailureUsesAvro($fixture);
            }

            if (($fixture['id'] ?? null) === 'portable-cooperative-cleanup-deadline-cold-reload') {
                $this->assertPortableCleanupDeadlineAfterColdReload($fixture);
            }

            if (($fixture['id'] ?? null) === 'run-inherited-scoped-cleanup-cold-reload') {
                $this->assertRunInheritedScopedCleanupAfterColdReload($fixture);
            }

            if (($fixture['id'] ?? null) === 'continue-as-new-preserves-run-scheduling') {
                $this->assertContinueAsNewPreservesRunScheduling($fixture);
            }

            if (($fixture['id'] ?? null) === 'schedule-namespace-instance-identity') {
                $this->assertScheduleNamespaceInstanceIdentity($fixture);
            }

            if ($fixture['id'] === 'legacy-version-shared-step-position') {
                $this->assertLegacyVersionSharesTheRecordedStepPosition($fixture);

                continue;
            }

            if ($fixture['id'] === 'comment-only-definition-edit-keeps-recorded-branch') {
                $this->assertCommentOnlyEditKeepsTheRecordedDefinition($fixture);

                continue;
            }

            if ($fixture['id'] === 'parallel-child-parent-resolution-authority') {
                $this->assertParallelChildParentResolutionAuthority($fixture);

                continue;
            }

            if ($fixture['id'] === 'embedded-namespace-boundary-foreign-task') {
                $this->assertForeignNamespaceTaskIsRefusedByAnotherEmbeddedApp($fixture);

                continue;
            }

            if ($fixture['id'] === 'handed-over-child-retry-run-replays') {
                $this->assertHandedOverChildFailureStartsTheRecordedRetry($fixture);

                continue;
            }

            if ($fixture['id'] === 'child-retry-definition-recorded-cold-replay') {
                $this->assertNativeChildProducersRetainDefinition($fixture);
                $run = $this->createRunFromFixture($fixture);
                $before = $run->historyEvents()
                    ->orderBy('sequence')
                    ->get()
                    ->toArray();
                $state = (new QueryStateReplayer())->replayState($run->fresh(['historyEvents']));
                $this->assertSame(2, $state->sequence);
                $this->assertNull($state->current);
                $this->assertSame($before, $run->historyEvents()->orderBy('sequence')->get()->toArray());
                $this->runReadyWorkflowTask($run);
                $this->assertSame(RunStatus::Completed, $run->fresh()->status);
                $this->assertSame($fixture['expected']['result'], WorkflowStub::loadRun($run->id)->output());
                $this->assertSame(1, $run->historyEvents()
                    ->where('event_type', HistoryEventType::VersionMarkerRecorded)->count());

                // Legacy absence is a compatibility control, not new regression
                // evidence: neither query nor execution may acquire a current
                // definition when the historical start recorded none.
                $fixture['id'] .= '-legacy-absence-control';
                $fixture['history'] = [$fixture['history'][0]];
                unset(
                    $fixture['history'][0]['payload']['workflow_definition_fingerprint'],
                    $fixture['history'][0]['payload']['workflow_definition_fingerprint_source'],
                    $fixture['expected'],
                );
                $fixture['expected_failure'] = [
                    'exception' => VersionRangeMismatchException::class,
                ];
            }

            if ($fixture['id'] === 'child-closure-sibling-history-bound') {
                $this->assertChildClosureReadsNoSiblingHistory($fixture);

                continue;
            }

            if ($fixture['id'] === 'retained-child-reservation-cold-replay') {
                $this->assertRetainedChildReservationReplaysWithoutNewOwnership($fixture);

                continue;
            }

            if ($fixture['id'] === 'cooperative-delivery-before-wait-sequence') {
                $run = $this->createRunFromFixture($fixture);
                $this->assertSame(2, WorkflowStepHistory::nextDurableCommandSequence($run->fresh()));
            }

            if ($fixture['id'] === 'cooperative-delivery-before-signal-wait') {
                // Query-state replay must deliver the recorded cancellation where the executor did.
                $run = $this->createRunFromFixture($fixture);
                $state = (new QueryStateReplayer())->replayState($run->fresh(['historyEvents']));
                $this->assertSame(2, $state->sequence, "{$fixture['id']} query-state replay position");
                $this->assertInstanceOf(\Workflow\V2\Support\ActivityCall::class, $state->current);
                $this->assertSame(\Tests\Fixtures\V2\TestRetryActivity::class, $state->current->activity);
            }

            $consumers = $fixture['consumers'] ?? ['workflow-fiber-runner'];
            if (in_array('embedded-history-import', $consumers, true)) {
                $this->assertHistoryImportMetadataRoundTrips($fixture);
            }

            $embeddedConsumers = array_intersect(['query-state-replayer', 'workflow-executor'], $consumers);

            if ($embeddedConsumers === []) {
                continue;
            }

            $this->assertArrayHasKey(
                'expected_failure',
                $fixture,
                "{$fixture['id']} embedded replay evidence must declare its failure.",
            );
            $mismatches = [];

            if (in_array('query-state-replayer', $consumers, true)) {
                $run = $this->createRunFromFixture($fixture);
                $operation = static fn (): mixed => (new QueryStateReplayer())->replay(
                    $run->fresh(['historyEvents']),
                );
                $mismatch = $this->replayFailureMismatch($operation, $fixture, 'QueryStateReplayer');
                if ($mismatch !== null) {
                    $mismatches[] = $mismatch;
                }
            }

            if (in_array('workflow-executor', $consumers, true)) {
                $run = $this->createRunFromFixture($fixture);
                $historyBefore = $run->historyEvents()
                    ->orderBy('sequence')
                    ->get()
                    ->toArray();
                $this->runReadyWorkflowTask($run);

                /** @var WorkflowFailure|null $failure */
                $failure = WorkflowFailure::query()
                    ->where('workflow_run_id', $run->id)
                    ->latest('created_at')
                    ->first();

                $blockedTask = WorkflowTask::query()
                    ->where('workflow_run_id', $run->id)
                    ->where('status', TaskStatus::Failed->value)
                    ->latest('created_at')
                    ->first();
                $blockedPayload = is_array($blockedTask?->payload) ? $blockedTask->payload : [];
                $expectedReplayBlockReason = match ($fixture['expected_failure']['exception']) {
                    ActivityRetryPolicyMismatchException::class => 'activity_retry_policy_mismatch',
                    HistoryEventShapeMismatchException::class => 'history_shape_mismatch',
                    VersionRangeMismatchException::class => 'version_marker_incompatible_range',
                    WorkflowEntryArgumentsMismatchException::class => 'workflow_entry_arguments_mismatch',
                    default => null,
                };
                $expectedReplayBlock = $expectedReplayBlockReason !== null
                    && ($blockedPayload['replay_blocked'] ?? false) === true
                    && ($blockedPayload['replay_blocked_reason'] ?? null) === $expectedReplayBlockReason;

                if ($expectedReplayBlock) {
                    $this->assertFalse($run->fresh()->status->isTerminal());
                    $this->assertNull($run->fresh()->closed_at);
                    $this->assertSame($historyBefore, $run->historyEvents()->orderBy('sequence')->get()->toArray());
                    $this->assertFalse($run->historyEvents()->whereIn('event_type', [
                        HistoryEventType::WorkflowCompleted->value,
                        HistoryEventType::WorkflowFailed->value,
                    ])->exists());
                }

                if ($expectedReplayBlockReason !== null) {
                    if (! $expectedReplayBlock || $failure !== null) {
                        $mismatches[] = "{$fixture['id']} did not preserve a nonterminal blocked replay.";
                    }
                } elseif ($failure === null) {
                    if (! $expectedReplayBlock) {
                        $mismatches[] = "{$fixture['id']} was accepted by WorkflowExecutor instead of failing closed.";
                    }
                } elseif ($failure->exception_class !== $fixture['expected_failure']['exception']) {
                    $mismatches[] = "{$fixture['id']} produced the wrong WorkflowExecutor failure "
                        . "[{$failure->exception_class}].";
                }
            }

            $this->assertSame([], $mismatches, implode(' ', $mismatches));
        }
    }

    public function testChildSchedulingContinuationCorpusDoesNotReadmitRecordedChildren(): void
    {
        $path = self::FIXTURE_DIR . '/embedded-child-scheduling-continuation.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Child scheduling continuation fixture is absent from the base corpus.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->executeColdReplayFixture($fixture);
        $unmarked = $fixture;
        unset($unmarked['history'][1]['payload']['parallel_child_scheduling_continuation']);
        $unmarked['expected_failure']['exception'] = HistoryEventShapeMismatchException::class;
        $this->executeColdReplayFixture($unmarked);
        $gap = $unmarked;
        $laterChild = $fixture['history'][1];
        $laterChild['sequence'] = 3;
        $laterChild['payload']['sequence'] = 3;
        $laterChild['payload']['parallel_group_index'] = 2;
        $gap['history'][] = $laterChild;
        $this->executeColdReplayFixture($gap);

        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $workflow = WorkflowStub::make($fixture['workflow']['type'], 'embedded-child-scheduling-continuation');
        $workflow->start(...$fixture['workflow']['arguments']);
        $runId = $workflow->runId();
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $runId)->orderBy('sequence');
        $previous = [];
        $run = WorkflowRun::query()->findOrFail($runId);

        foreach ($fixture['embedded_child_scheduling']['committed_child_counts'] as $expected) {
            $this->runReadyTaskOfType($runId, TaskType::Workflow);
            $children = (clone $links)->pluck('child_workflow_run_id')
                ->all();
            $this->assertCount($expected, $children);
            $this->assertSame($previous, array_slice($children, 0, count($previous)));
            $this->assertCount($expected, array_unique($children));
            $previous = $children;

            $fixture['history'] = $run->historyEvents()->orderBy('sequence')->get()->toArray();
            $this->executeColdReplayFixture($fixture);
        }

        $this->assertSame(RunStatus::Waiting, $run->refresh()->status);
        $this->assertFalse($run->tasks()->where('status', TaskStatus::Ready->value)->exists());
        $this->assertSame(
            count($previous),
            $run->historyEvents()
                ->where('event_type', HistoryEventType::ChildRunStarted->value)->count(),
        );
    }

    public function testTimerOutcomesStayBoundToTheirFirstApplyingWorkflowTurn(): void
    {
        $path = self::FIXTURE_DIR . '/tracked-embedded-timer-outcome-before-turn.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Tracked timer outcome evidence is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->executeColdReplayFixture($fixture);
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        $applications = $run->getConnection()
            ->table(WorkflowTaskTurns::INPUTS_TABLE)
            ->where('workflow_run_id', $run->id);
        $firedEvents = $run->historyEvents()
            ->where('event_type', HistoryEventType::TimerFired->value);
        $turns = $run->getConnection()
            ->table(WorkflowTaskTurns::TABLE)->where('workflow_run_id', $run->id);

        foreach ($fixture['workflow']['arguments'] as $index => $seconds) {
            $this->travel($seconds + 1)
                ->seconds();
            $timer = $run->tasks()
                ->where('task_type', TaskType::Timer->value)
                ->where('status', TaskStatus::Ready->value)->sole();
            $this->app->call([new RunTimerTask($timer->id), 'handle']);
            $fired = (clone $firedEvents)->reorder('sequence', 'desc')
                ->firstOrFail();
            $historySequence = (int) $fired->sequence;
            self::assertFalse((clone $applications)->where('history_sequence', $historySequence)->exists());

            // A durable event can appear between the produced outcome and the workflow claim.
            $laterEvent = WorkflowHistoryEvent::record($run->fresh(), HistoryEventType::RepairRequested);
            $this->runReadyTaskOfType($run->id, TaskType::Workflow);
            $turnSequence = $fixture['embedded_timer_outcomes']['turn_sequences'][$index];
            $turn = (clone $turns)->where('turn_sequence', $turnSequence)
                ->sole();
            self::assertSame((int) $laterEvent->sequence, (int) $turn->history_start_sequence);
            self::assertLessThan((int) $turn->history_start_sequence, $historySequence);
            self::assertSame(
                $turnSequence,
                (int) (clone $applications)->where('history_sequence', $historySequence)
                    ->value('turn_sequence'),
            );
        }

        self::assertSame(
            $fixture['embedded_timer_outcomes']['turn_sequences'],
            $applications->orderBy('history_sequence')
                ->pluck('turn_sequence')
                ->map(static fn ($value): int => (int) $value)
                ->all(),
        );
        self::assertTrue($workflow->refresh()->completed());
        self::assertTrue($workflow->output()['timers_completed']);
    }

    public function testTrackedHistoryExportPreservesTheFirstApplyingTurn(): void
    {
        $path = self::FIXTURE_DIR . '/tracked-embedded-timer-application-export.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Tracked timer export evidence is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $this->runReadyTaskOfType($run->id, TaskType::Workflow);

        $target = [
            'target' => $run->id,
            '--run' => true,
        ];
        $export = static function () use ($target): array {
            self::assertSame(0, Artisan::call('workflow:v2:history-export', [
                ...$target,
                '--schema-version' => '3',
            ]));
            $wire = Artisan::output();
            self::assertTrue(BundleIntegrityVerifier::verifyJson($wire)['integrity']['checksum_matches']);

            return json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
        };

        $applications = [];
        $scenario = $fixture['embedded_timer_export'];
        foreach ($fixture['workflow']['arguments'] as $index => $seconds) {
            $this->travel($seconds + 1)
                ->seconds();
            $this->runReadyTaskOfType($run->id, TaskType::Timer);
            $event = $run->historyEvents()
                ->where('event_type', HistoryEventType::TimerFired->value)
                ->reorder('sequence', 'desc')
                ->firstOrFail();

            // The timer result is durable before the workflow consumes it.
            $pending = $export();
            self::assertSame(3, $pending['schema_version']);
            self::assertContains((int) $event->sequence, array_column($pending['history_events'], 'sequence'));
            self::assertSame($applications, $pending['workflow_task_turn_inputs']);
            self::assertFalse($pending['history_complete']);

            $this->runReadyTaskOfType($run->id, TaskType::Workflow);
            $applications[] = [
                'history_sequence' => (int) $event->sequence,
                'turn_sequence' => $scenario['applying_turns'][$index],
            ];
            $applied = $export();
            self::assertSame($applications, $applied['workflow_task_turn_inputs']);
            self::assertSame(
                range(1, $scenario['applying_turns'][$index]),
                array_column($applied['workflow_task_turns'], 'turn_sequence'),
            );
            self::assertSame($scenario['history_complete_after_application'][$index], $applied['history_complete']);
            self::assertArrayNotHasKey('workflow_task_open_turn', $applied);
            self::assertNotSame($pending['dedupe_key'], $applied['dedupe_key']);
        }

        self::assertTrue($workflow->refresh()->completed());
        self::assertSame(1, Artisan::call('workflow:v2:history-export', $target));
        self::assertStringContainsString('requires a history format that includes task turns', Artisan::output());
    }

    public function testTerminalTrackedImportRestoresClosedTurnsAndApplications(): void
    {
        $path = self::FIXTURE_DIR . '/terminal-tracked-history-import.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Terminal tracked import evidence is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $projection = $fixture['embedded_tracked_import'];
        config()
            ->set('queue.default', 'database');
        Queue::fake();

        $workflow = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $this->runReadyTaskOfType($run->id, TaskType::Workflow);

        $export = static fn (): array => HistoryExport::forRun(
            $run->fresh(),
            schemaVersion: HistoryExport::TRACKED_SCHEMA_VERSION,
        );
        $open = EmbeddedV2HistoryImport::import($export(), [
            'dry_run' => true,
        ]);
        self::assertSame('rejected', $open['status']);
        foreach ($fixture['workflow']['arguments'] as $seconds) {
            $this->travel($seconds + 1)
                ->seconds();
            $this->runReadyTaskOfType($run->id, TaskType::Timer);
            $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        }

        $applied = $export();
        self::assertTrue($applied['history_complete']);
        self::assertTrue(BundleIntegrityVerifier::verify($applied)['integrity']['checksum_matches']);
        self::assertSame($projection['turns'], array_column($applied['workflow_task_turns'], 'turn_sequence'));
        self::assertSame(
            $projection['input_turns'],
            array_column($applied['workflow_task_turn_inputs'], 'turn_sequence'),
        );
        self::assertSame(
            array_column(
                array_filter(
                    $applied['history_events'],
                    static fn (array $event): bool => $event['type'] === HistoryEventType::TimerFired->value,
                ),
                'sequence',
            ),
            array_column($applied['workflow_task_turn_inputs'], 'history_sequence'),
        );

        WorkflowTaskTurns::prune($run->fresh());
        $this->clearWorkflowState();
        $dryRun = EmbeddedV2HistoryImport::import($applied, [
            'dry_run' => true,
        ]);
        self::assertSame('dry_run', $dryRun['status'], json_encode($dryRun, JSON_THROW_ON_ERROR));
        self::assertContains($projection['open_refusal'], array_column($open['eligibility']['errors'], 'rule'));
        self::assertSame(count($projection['turns']), $dryRun['rows']['workflow_task_turns']);
        self::assertSame(count($projection['input_turns']), $dryRun['rows']['workflow_task_turn_inputs']);
        self::assertNull(WorkflowRun::query()->find($run->id));

        $import = EmbeddedV2HistoryImport::import($applied);
        self::assertSame('imported', $import['status'], json_encode($import, JSON_THROW_ON_ERROR));
        self::assertSame(count($projection['turns']), $import['rows']['workflow_task_turns']);
        self::assertSame(count($projection['input_turns']), $import['rows']['workflow_task_turn_inputs']);
        $restored = WorkflowRun::query()->findOrFail($run->id);
        self::assertTrue(WorkflowTaskTurns::tracking($restored));
        self::assertSame(count($projection['turns']), $restored->getConnection()
            ->table(WorkflowTaskTurns::TABLE)
            ->where('workflow_run_id', $restored->id)
            ->whereNull('writing_task_id')
            ->count());
        self::assertSame(
            WorkflowExecutionGate::BLOCKED_IMPORTED_WORKFLOW_TASK_TURNS,
            WorkflowExecutionGate::blockedReason($restored),
        );
        $failed = clone $restored;
        $failed->status = RunStatus::Failed;
        self::assertSame(
            WorkflowExecutionGate::BLOCKED_IMPORTED_WORKFLOW_TASK_TURNS,
            FailedRunRedriveEligibility::evaluate($failed, $failed)['reason'],
        );
        $roundTrip = $export();
        foreach (['workflow_task_turns', 'workflow_task_turn_inputs'] as $field) {
            self::assertSame($applied[$field], $roundTrip[$field]);
        }
        self::assertSame(
            array_column($applied['history_events'], 'sequence', 'id'),
            array_column($roundTrip['history_events'], 'sequence', 'id'),
        );
        self::assertArrayNotHasKey('workflow_task_open_turn', $roundTrip);
        $retry = EmbeddedV2HistoryImport::import($applied);
        self::assertSame('already_imported', $retry['status']);
        self::assertSame(0, $retry['rows']['workflow_task_turns']);
        self::assertSame(0, $retry['rows']['workflow_task_turn_inputs']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Replaying an imported tracked history requires a turn-aware embedded replayer.');
        (new WorkflowReplayer())->replay($restored);
    }

    public function testSignalAndUpdateApplicationsFollowTheirWorkflowTurns(): void
    {
        $path = self::FIXTURE_DIR . '/tracked-embedded-signal-and-update-applications.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Tracked input application evidence is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->executeColdReplayFixture($fixture);
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        self::assertTrue($run->getConnection()->getSchemaBuilder()->hasTable('workflow_task_turn_inputs'));
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();

        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        self::assertTrue($workflow->signal('advance', 'Taylor')->accepted());
        self::assertTrue($workflow->submitUpdate('approve', true)->accepted());
        $this->assertDatabaseMissing(WorkflowTaskTurns::INPUTS_TABLE, [
            'workflow_run_id' => $run->id,
        ]);
        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        self::assertTrue($workflow->signal('finish')->accepted());
        $this->runReadyTaskOfType($run->id, TaskType::Workflow);

        $applications = $run->getConnection()
            ->table(WorkflowTaskTurns::INPUTS_TABLE)->where('workflow_run_id', $run->id)
            ->orderBy('history_sequence')
            ->get();
        $history = $run->historyEvents()
            ->whereIn('event_type', [
                HistoryEventType::SignalApplied->value,
                HistoryEventType::UpdateApplied->value,
            ])->orderBy('sequence')
            ->get();
        self::assertSame(
            $fixture['embedded_input_application']['event_types'],
            $history->pluck('event_type')
                ->map(static fn (HistoryEventType $type): string => $type->value)
                ->all(),
        );
        self::assertSame(
            $history->pluck('sequence')
                ->map(static fn ($value): int => (int) $value)
                ->all(),
            $applications->pluck('history_sequence')
                ->map(static fn ($value): int => (int) $value)
                ->all(),
        );
        self::assertSame(
            $fixture['embedded_input_application']['turn_sequences'],
            $applications->pluck('turn_sequence')
                ->map(static fn ($value): int => (int) $value)
                ->all(),
        );
        self::assertTrue($workflow->refresh()->completed());
        self::assertSame($fixture['embedded_input_application']['workflow_events'], $workflow->output()['events']);

        WorkflowRunRetentionCleanup::pruneRun($run->fresh());
        $this->assertDatabaseMissing(WorkflowTaskTurns::INPUTS_TABLE, [
            'workflow_run_id' => $run->id,
        ]);
    }

    public function testTrackedChildSchedulingKeepsOneTurnAcrossPhysicalTasks(): void
    {
        $path = self::FIXTURE_DIR . '/tracked-embedded-child-scheduling-turn.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Tracked child scheduling evidence is absent.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->executeColdReplayFixture($fixture);
        config()
            ->set('queue.default', 'database');
        Queue::fake();
        $workflow = WorkflowStub::make($fixture['workflow']['type'], $fixture['id']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $connection = $run->getConnection();
        $this->assertTrue($connection->getSchemaBuilder()->hasColumn($run->getTable(), 'workflow_task_turn_tracking'));
        $run->forceFill([
            WorkflowTaskTurns::TRACKING_COLUMN => true,
        ])->save();
        $cut = (int) $run->last_history_sequence;
        $initialTask = $run->tasks()
            ->sole();
        $turns = $connection->table(WorkflowTaskTurns::TABLE)->where('workflow_run_id', $run->id);

        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        $this->assertSame(TaskStatus::Completed, $initialTask->fresh()->status);
        $replacement = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)->sole();
        $open = (clone $turns)->sole();
        $this->assertNotSame($initialTask->id, $replacement->id);
        $this->assertSame($replacement->id, $open->writing_task_id);
        $this->assertSame($cut, (int) $open->history_start_sequence);
        $this->assertNull($open->history_end_sequence);
        $this->assertSame($fixture['embedded_task_turn']['committed_child_counts'][0], $run->childLinks()->count());

        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        $closed = (clone $turns)->sole();
        $run->refresh();
        $this->assertSame($fixture['embedded_task_turn']['turn_sequence'], (int) $closed->turn_sequence);
        $this->assertSame($cut, (int) $closed->history_start_sequence);
        $this->assertSame((int) $run->last_history_sequence, (int) $closed->history_end_sequence);
        $this->assertSame($fixture['embedded_task_turn']['committed_child_counts'][1], $run->childLinks()->count());
        $fixture['history'] = $run->historyEvents()->orderBy('sequence')->get()->toArray();
        $this->executeColdReplayFixture($fixture);
    }

    public function testChildDispatchCorpusRefreshesSummariesBeforeTheNextBatch(): void
    {
        $path = self::FIXTURE_DIR . '/child-dispatch-summary-before-later-batch.json';
        if (! is_file($path)) {
            $this->markTestSkipped('Child dispatch summary fixture is not present in the base corpus.');
        }

        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $dispatch = $fixture['coalesced_dispatch'];
        $firstBatchSize = $dispatch['first_batch_size'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        Carbon::setTestNow($fixture['history'][0]['recorded_at']);
        $workflow = WorkflowStub::make(TestFanOutPayloadChildWorkflow::class, 'coalesced-child-summary');
        $workflow->start($dispatch['children'], strlen($fixture['workflow']['arguments'][1]));
        $pushed = new \ArrayObject();
        $bus = $this->app->make(BusDispatcher::class);
        $this->app->instance(BusDispatcher::class, new class(
            $bus,
            $pushed,
            $firstBatchSize,
            $dispatch['delay_after_redispatch_seconds']
        ) {
            public function __construct(
                private readonly object $bus,
                private readonly \ArrayObject $pushed,
                private readonly int $firstBatchSize,
                private readonly int $delayAfterRedispatchSeconds,
            ) {
            }

            public function dispatch(mixed $job): mixed
            {
                if ($job instanceof RunWorkflowTask) {
                    $this->pushed[] = $job->taskId;
                    if (count($this->pushed) === $this->firstBatchSize + 1) {
                        Carbon::setTestNow(now()->addSeconds(
                            TaskRepairPolicy::redispatchAfterSeconds() + $this->delayAfterRedispatchSeconds
                        ));
                    }
                }

                return $this->bus->dispatch($job);
            }

            public function __call(string $method, array $arguments): mixed
            {
                return $this->bus->{$method}(...$arguments);
            }
        });

        try {
            $this->runReadyTaskOfType($workflow->runId(), TaskType::Workflow);
        } finally {
            $this->app->instance(BusDispatcher::class, $bus);
            Carbon::setTestNow();
        }

        $this->assertCount($dispatch['children'], $pushed);
        $firstBatchRuns = WorkflowTask::query()->whereIn('id', array_slice($pushed->getArrayCopy(), 0, $firstBatchSize))
            ->pluck('workflow_run_id');
        $secondBatchRuns = WorkflowTask::query()->whereIn('id', array_slice($pushed->getArrayCopy(), $firstBatchSize))
            ->pluck('workflow_run_id');
        $this->assertSame($firstBatchSize, WorkflowRunSummary::query()->whereIn('id', $firstBatchRuns)
            ->where('liveness_state', 'workflow_task_ready')
            ->count());
        $this->assertSame(
            $dispatch['children'] - $firstBatchSize,
            WorkflowRunSummary::query()->whereIn('id', $secondBatchRuns)
                ->where('liveness_state', 'repair_needed')
                ->count()
        );
    }

    public function testChildFanOutCorpusProjectsWithoutReadingChildArguments(): void
    {
        $path = self::FIXTURE_DIR . '/child-fan-out-projection-keeps-arguments-out-of-hydration.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The child projection hydration fixture is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture['child_projection'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make(TestFanOutPayloadChildWorkflow::class, 'projection-child-arguments');
        $parent->start($scenario['children'], $scenario['argument_bytes']);
        $measuring = true;
        $batchedReads = 0;
        $argumentReads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$measuring, &$batchedReads, &$argumentReads): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            if ($measuring
                && preg_match('/^select (.+) from workflow_runs where workflow_runs\.id in \(/', $sql, $match)) {
                ++$batchedReads;
                if ($match[1] === '*' || in_array('arguments', explode(', ', $match[1]), true)) {
                    ++$argumentReads;
                }
            }
        });
        try {
            $this->runReadyTaskOfType($parent->runId(), TaskType::Workflow);
        } finally {
            $measuring = false;
        }

        $this->assertGreaterThan(0, $batchedReads);
        $this->assertLessThanOrEqual($scenario['max_batched_argument_reads'], $argumentReads);
        $children = WorkflowLink::query()->where('parent_workflow_run_id', $parent->runId())
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id');
        $this->assertCount($scenario['children'], $children);
        foreach ($children as $child) {
            $this->runReadyTaskOfType($child, TaskType::Workflow);
        }
        $this->runReadyTaskOfType($parent->runId(), TaskType::Workflow);
        $this->assertSame([
            'members' => $scenario['children'],
            'total_bytes' => $scenario['children'] * $scenario['argument_bytes'],
        ], $parent->refresh()
            ->output());
    }

    public function testChildStartCorpusAppendsOrderedHistoryWithoutSeparatePositionReads(): void
    {
        $path = self::FIXTURE_DIR . '/child-start-bounded-history-position-reads.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The child start history position evidence is absent from the baseline.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $workflow = $fixture['workflow'];
        $scenario = $fixture['child_start'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make($workflow['type'], $fixture['id']);
        $parent->start(...$workflow['arguments']);
        $measuring = true;
        $separateReads = [];
        DB::listen(static function (QueryExecuted $query) use (&$measuring, &$separateReads): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            if ($measuring && str_starts_with($sql, 'select max(sequence) as aggregate from workflow_history_events')) {
                $runId = (string) $query->bindings[0];
                $separateReads[$runId] = ($separateReads[$runId] ?? 0) + 1;
            }
        });
        try {
            $this->runReadyTaskOfType($parent->runId(), TaskType::Workflow);
        } finally {
            $measuring = false;
        }

        $children = WorkflowLink::query()->where('parent_workflow_run_id', $parent->runId())
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id');
        $this->assertCount($scenario['parent_result']['members'], $children);
        foreach ($children as $child) {
            $events = WorkflowHistoryEvent::query()->where('workflow_run_id', $child)->orderBy('sequence')->get();
            $this->assertSame([1, 2], $events->pluck('sequence')->all());
            $this->assertSame($scenario['initial_events'], $events->map(
                static fn (WorkflowHistoryEvent $event): string => $event->event_type->value
            )->all());
            $this->assertLessThanOrEqual(
                $scenario['max_separate_history_position_reads_per_child'],
                $separateReads[$child] ?? 0,
                'A child start read the history maximum separately from the locked run.'
            );
            $this->runReadyTaskOfType($child, TaskType::Workflow);
        }

        $this->runReadyTaskOfType($parent->runId(), TaskType::Workflow);
        $this->assertSame($scenario['parent_result'], $parent->refresh()->output());
    }

    public function testChildStartCorpusSharesOneHistoryAppendPerRunAndKeepsTheHistory(): void
    {
        $path = self::FIXTURE_DIR . '/child-start-shared-history-append.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The shared child start append evidence is absent from the baseline.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $workflow = $fixture['workflow'];
        $scenario = $fixture['child_start'];
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $parent = WorkflowStub::make($workflow['type'], $fixture['id']);
        $parent->start(...$workflow['arguments']);
        $parentRunId = $parent->runId();
        $measuring = true;
        $runWrites = [];
        DB::listen(static function (QueryExecuted $query) use (&$measuring, &$runWrites): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            if ($measuring && str_starts_with($sql, 'update workflow_runs set')) {
                $runId = (string) $query->bindings[array_key_last($query->bindings)];
                $runWrites[$runId] = ($runWrites[$runId] ?? 0) + 1;
            }
        });
        try {
            $this->runReadyTaskOfType($parentRunId, TaskType::Workflow);
        } finally {
            $measuring = false;
        }

        $children = WorkflowLink::query()->where('parent_workflow_run_id', $parentRunId)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id');
        $this->assertCount($scenario['parent_result']['members'], $children);
        // A child start's two parent events stay adjacent and in order.
        $parentEvents = WorkflowHistoryEvent::query()->where('workflow_run_id', $parentRunId)
            ->whereIn('event_type', $scenario['parent_events_per_child'])
            ->orderBy('sequence')
            ->get();
        foreach ($parentEvents->chunk(2) as $pair) {
            $pair = $pair->values();
            $this->assertSame($scenario['parent_events_per_child'], $pair->map(
                static fn (WorkflowHistoryEvent $event): string => $event->event_type->value
            )->all());
            $this->assertSame($pair[0]->sequence + 1, $pair[1]->sequence);
            $this->assertSame($pair[0]->payload['child_workflow_run_id'], $pair[1]->payload['child_workflow_run_id']);
        }
        $this->assertLessThanOrEqual(
            $scenario['max_parent_run_row_writes_per_child'] * count($children) + 1,
            $runWrites[$parentRunId] ?? 0,
            'Each child start wrote the parent run row more than once.'
        );
        foreach ($children as $child) {
            $events = WorkflowHistoryEvent::query()->where('workflow_run_id', $child)->orderBy('sequence')->get();
            $this->assertSame([1, 2], $events->pluck('sequence')->all());
            $this->assertSame($scenario['child_events'], $events->map(
                static fn (WorkflowHistoryEvent $event): string => $event->event_type->value
            )->all());
            $command = WorkflowCommand::query()->where('workflow_run_id', $child)->sole();
            $this->assertSame($scenario['child_start_command_sequence'], $command->command_sequence);
            $childRun = WorkflowRun::query()->findOrFail($child);
            $this->assertSame($scenario['child_start_command_sequence'], (int) $childRun->last_command_sequence);
            $this->assertSame(2, (int) $childRun->last_history_sequence);
            $this->assertLessThanOrEqual(
                $scenario['max_child_run_row_writes'],
                $runWrites[$child] ?? 0,
                'A new child run row was written more than once while it started.'
            );
            $this->runReadyTaskOfType($child, TaskType::Workflow);
        }

        $this->runReadyTaskOfType($parentRunId, TaskType::Workflow);
        $this->assertSame($scenario['parent_result'], $parent->refresh()->output());
    }

    public function testChildClosureCorpusReadsEachSiblingRunABoundedNumberOfTimes(): void
    {
        $fixturePath = self::FIXTURE_DIR . '/child-closure-sibling-run-rows-bound.json';

        if (! is_file($fixturePath)) {
            $this->markTestSkipped('Child closure sibling run-row fixture is not present in the base corpus.');
        }

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        $workflow = WorkflowStub::make(TestParallelGreetingChildrenWorkflow::class, 'child-closure-run-rows');
        $workflow->start(4);
        $parentId = $workflow->runId();
        $this->runReadyTaskOfType($parentId, TaskType::Workflow);
        /** @var list<string> $childIds */
        $childIds = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentId)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id')
            ->all();
        $this->assertCount(4, $childIds);
        $closingChild = WorkflowRun::query()->findOrFail($childIds[3]);
        $this->assertSame($fixture['workflow']['type'], $closingChild->workflow_class);
        $this->assertSame(
            $fixture['history'][0]['payload']['parent_sequence'],
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $closingChild->id)
                ->where('event_type', HistoryEventType::WorkflowStarted->value)
                ->sole()
                ->payload['parent_sequence'],
        );

        foreach ($childIds as $childId) {
            $this->runReadyTaskOfType($childId, TaskType::Workflow);
            $this->runReadyTaskOfType($childId, TaskType::Activity);
        }

        $closingChildId = null;
        /** @var array<string, int> $siblingReads */
        $siblingReads = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowRun::class,
            static function (WorkflowRun $run) use (&$closingChildId, &$siblingReads, $childIds): void {
                if ($closingChildId !== null
                    && $run->id !== $closingChildId
                    && in_array($run->id, $childIds, true)) {
                    $siblingReads[$run->id] = ($siblingReads[$run->id] ?? 0) + 1;
                }
            },
        );

        $mostReadsPerClose = [];
        foreach ($childIds as $childId) {
            $siblingReads = [];
            $closingChildId = $childId;
            try {
                $this->runReadyTaskOfType($childId, TaskType::Workflow);
            } finally {
                $closingChildId = null;
            }
            $mostReadsPerClose[] = $siblingReads === [] ? 0 : max($siblingReads);
        }

        // Each parent projection batch-loads a child run twice: through its
        // link and as its instance's current run. The final close also
        // projects the woken parent once more. Before #892 every wait, lineage
        // and summary lookup fetched each sibling again (9 reads per close for
        // four children, 12 on the final close).
        $this->assertLessThanOrEqual(
            4,
            max($mostReadsPerClose),
            'Closing one child re-read a sibling run: ' . json_encode($mostReadsPerClose),
        );
        $this->runReadyTaskOfType($parentId, TaskType::Workflow);
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame(
            ['Hello, 0!', 'Hello, 1!', 'Hello, 2!', 'Hello, 3!'],
            array_column($workflow->output(), 'greeting'),
        );
    }

    public function testDurableOnlyTimelineProjectionRetainsEveryBufferedSignal(): void
    {
        $fixturePath = self::FIXTURE_DIR . '/unrelated-buffered-signals-cold-replay.json';

        if (! is_file($fixturePath)) {
            $this->markTestSkipped('Durable-only timeline projection fixture is not present in the base corpus.');
        }

        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);

        $this->assertDurableOnlyTimelineProjection($fixture);
    }

    public function testSelectionLoserCorpusIsSettledWhenTheRunCloses(): void
    {
        $fixturePath = self::FIXTURE_DIR . '/selection-loser-settled-at-close.json';

        if (! is_file($fixturePath)) {
            $this->markTestSkipped('Selection loser close fixture is not present in the base corpus.');
        }

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();

        foreach ($fixture['selection_loser_settled_at_close']['closes'] as $close) {
            $mode = match ($close) {
                'continue_as_new' => 'continue',
                'cancel' => 'timer-loser',
                default => $close,
            };
            $workflow = WorkflowStub::make($fixture['workflow']['type'], 'selection-loser-close-' . $close);
            $workflow->start($mode);
            $runId = $workflow->runId();
            $this->runReadyTaskOfType($runId, TaskType::Workflow);

            if ($close === 'cancel') {
                $this->assertTrue($workflow->refresh()->attemptCancel('operator')->accepted());
            }

            $run = WorkflowRun::query()->findOrFail($runId);
            $this->assertTrue($run->status->isTerminal(), $close);
            $events = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $runId)
                ->orderBy('sequence')
                ->get();
            $terminal = $events->last();
            $this->assertSame(match ($close) {
                'complete' => HistoryEventType::WorkflowCompleted,
                'fail' => HistoryEventType::WorkflowFailed,
                'continue_as_new' => HistoryEventType::WorkflowContinuedAsNew,
                'cancel' => HistoryEventType::WorkflowCancelled,
            }, $terminal->event_type, $close);
            $cancelled = $events->firstWhere('event_type', HistoryEventType::ActivityCancelled);
            $this->assertInstanceOf(
                WorkflowHistoryEvent::class,
                $cancelled,
                "{$close} left the select() loser without a recorded outcome.",
            );
            $this->assertLessThan($terminal->sequence, $cancelled->sequence, $close);
            $this->assertSame(0, WorkflowTask::query()
                ->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Activity->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->count(), $close);
        }
    }

    /**
     * Replaying a fan-out looks up every member by sequence. Each lookup
     * family indexes the loaded history once, so the recorded events are read
     * a bounded number of times however many members the group has; a scan
     * per member read the whole history again for each one (#1203, #1231).
     * A live run on the current code records the evidence history unchanged.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function fanOutHistoryIndexCorpus(): iterable
    {
        yield 'activities' => [
            'fan-out-activity-all-history-index',
            WorkflowStepHistory::ACTIVITY,
            'activity_type',
        ];
        yield 'children' => [
            'fan-out-child-all-history-index',
            WorkflowStepHistory::CHILD_WORKFLOW,
            'child_workflow_type',
        ];
    }

    #[DataProvider('fanOutHistoryIndexCorpus')]
    public function testFanOutCorpusReadsRecordedHistoryOncePerLookupFamily(
        string $fixtureId,
        string $shape,
        string $detailField,
    ): void {
        $path = self::FIXTURE_DIR . "/{$fixtureId}.json";
        if (! is_file($path)) {
            $this->markTestSkipped('The fan-out history index evidence is absent.');
        }
        /** @var array<string, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $history = $fixture['history'];
        $members = [];
        foreach ($history as $event) {
            if (in_array($event['event_type'], ['ActivityScheduled', 'ChildWorkflowScheduled'], true)) {
                $members[$event['payload']['sequence']] = $event['payload'][$detailField];
            }
        }
        $this->assertCount(3, $members);

        $run = new WorkflowRun([
            'id' => 'fan-out-corpus-' . $fixtureId,
        ]);
        $run->setRelation('historyEvents', new EloquentCollection(array_map(
            static fn (array $event): FanOutPayloadReadCountingEvent => (new FanOutPayloadReadCountingEvent())
                ->forceFill([
                    ...$event,
                    'workflow_run_id' => $run->id,
                ]),
            $history,
        )));
        FanOutPayloadReadCountingEvent::$foreignReads = 0;
        $indexed = false;

        foreach ($members as $sequence => $type) {
            // The first member's lookups may read the whole history.
            FanOutPayloadReadCountingEvent::$member = $indexed ? $sequence : null;
            WorkflowStepHistory::assertCompatible($run, $sequence, $shape, [
                $detailField => $type,
            ]);
            if ($shape === WorkflowStepHistory::ACTIVITY) {
                ActivityReplayIdentity::assertCall(
                    $run,
                    new ActivityCall(TestFanOutPayloadActivity::class, [$sequence - 1, '']),
                    $sequence,
                );
            }
            $this->assertSame(
                $sequence,
                ParallelChildGroup::metadataPathForSequence($run, $sequence)[0]['parallel_group_base_sequence']
                    + ParallelChildGroup::metadataPathForSequence($run, $sequence)[0]['parallel_group_index'],
            );
            if ($shape === WorkflowStepHistory::CHILD_WORKFLOW) {
                $this->assertSame(
                    'ChildWorkflowScheduled',
                    ChildRunHistory::scheduledEventForSequence($run, $sequence)?->event_type->value,
                );
                $this->assertSame(
                    'ChildRunStarted',
                    ChildRunHistory::startedEventForSequence($run, $sequence)?->event_type->value,
                );
                $this->assertSame(
                    'ChildRunCompleted',
                    ChildRunHistory::resolutionEventForSequence($run, $sequence)?->event_type->value,
                );
            }
            $indexed = true;
        }
        FanOutPayloadReadCountingEvent::$member = null;

        // Indexing reads each recorded event at most once per lookup family,
        // so all later members together read fewer foreign events than one
        // more pass over the history. A scan per member reads them all again.
        $this->assertLessThan(
            count($history),
            FanOutPayloadReadCountingEvent::$foreignReads,
            'Fan-out replay lookups rescanned other members\' recorded events for each member.',
        );

        $this->assertLiveFanOutRecordsEvidenceHistory($fixture);
    }

    public function testOutOfOrderFanOutCorpusProjectsOnlyTheChangedActivity(): void
    {
        $path = self::FIXTURE_DIR . '/fan-out-activity-out-of-order-member-projection.json';
        if (! is_file($path)) {
            $this->markTestSkipped('The out-of-order activity projection evidence is absent.');
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        config()
            ->set('queue.default', 'redis');
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-01-01T00:00:00.290160Z'));

        $workflow = WorkflowStub::make(
            $fixture['workflow']['type'],
            $fixture['history'][1]['payload']['workflow_instance_id']
        );
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        $members = $run->activityExecutions()
            ->pluck('id', 'sequence');
        $tasks = $run->tasks()
            ->where('task_type', TaskType::Activity->value)->get()
            ->keyBy(static fn (WorkflowTask $task): string => $task->payload['activity_execution_id']);
        $completions = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => $event['event_type'] === 'ActivityCompleted',
        ));

        foreach ($completions as $position => $event) {
            $member = $members[$event['payload']['sequence']];
            $nextSequence = $fixture['parallel_activity_member_projection']['next_open_sequence_after_completion'][$position];
            DB::enableQueryLog();
            try {
                $this->app->call([new RunActivityTask($tasks[$member]->id), 'handle']);
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $summary = $run->summary()
                ->sole();
            if ($nextSequence !== null) {
                $wideReads = array_values(array_filter($queries, static fn (array $query): bool =>
                    str_starts_with(strtolower($query['query']), 'select *')
                    && str_contains($query['query'], 'workflow_history_events')
                    && ! str_contains($query['query'], 'indexed_activity_execution_id')
                    && ! str_contains($query['query'], 'event_type')
                    && preg_match('/["`]?sequence["`]?\s*=\s*\?/i', $query['query']) !== 1
                    && in_array($run->id, $query['bindings'], true)));
                $this->assertSame([], array_column($wideReads, 'query'), 'The member reread the entire run history.');
                $this->assertSame($members[$nextSequence], $summary->resume_source_id);
            }
            $this->assertFalse(RunWaitProjector::driftStatusForRun($run->fresh())['stale']);
            $this->assertFalse(RunTimelineProjector::driftStatusForRun($run->fresh())['stale']);
            $rebuilt = RunSummaryProjector::project($run->fresh())
                ->refresh();
            $this->assertEquals($summary->getAttributes(), $rebuilt->getAttributes());
        }

        $this->runReadyTaskOfType($run->id, TaskType::Workflow);
        $this->assertRecordedFanOutHistory($fixture, $workflow);
    }

    public function testRestoredActivityPayloadCorpusReportsTheMalformedProjection(): void
    {
        $file = dirname(__DIR__, 2) . '/Fixtures/V2/ReplayRegression/restored-activity-payload-map-cold-replay.json';
        if (! is_file($file)) {
            // The corpus policy also runs the current tests against the
            // unmodified baseline before adding each new fixture.
            self::markTestSkipped('The restored payload corpus case is absent.');
        }

        self::stopWorkers();
        config([
            'queue.default' => 'database',
        ]);
        Queue::fake();
        $fixture = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        // The live start below writes its own receipt at sequence 1.
        $fixture['history'] = array_slice($fixture['history'], 1);
        $run = $this->createRunFromFixture($fixture);
        $run->load('historyEvents');
        $event = $run->historyEvents->firstWhere('event_type', HistoryEventType::ActivityCompleted);
        $this->assertInstanceOf(WorkflowHistoryEvent::class, $event);
        $original = $event->getRawOriginal();
        $payload = $event->payload;
        $payload['result']['blob'] = 'AA==';
        $event->forceFill([
            'payload' => $payload,
        ]);

        $replay = new ReplayDiff();
        $fault = $replay->diffRun($run);
        $this->assertSame('failed', $fault['status']);
        $this->assertSame('payload_type_mismatch', $fault['reason']);
        $this->assertSame([
            'reason' => 'payload_type_mismatch',
            'sequence' => 5,
            'event_type' => 'ActivityCompleted',
            'codec_error' => 'invalid_avro_payload',
        ], $fault['error']['failure']);
        $this->assertSame($original, $event->fresh()->getRawOriginal());

        $fresh = $run->fresh(['historyEvents']);
        $this->assertSame('replayed', $replay->diffRun($fresh)['status']);
        $this->runReadyWorkflowTask($fresh);
        $this->assertSame(RunStatus::Completed, $run->fresh()->status);
        $this->assertSame($fixture['expected']['result'], WorkflowStub::loadRun($run->id)->output());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function runOversizedFanOutMemberScenario(array $fixture, string $instanceId): WorkflowRun
    {
        config()
            ->set('queue.default', 'database');
        config()
            ->set(
                'workflows.v2.structural_limits.payload_size_bytes',
                $fixture['oversized_fan_out_member']['payload_size_bytes'],
            );
        Queue::fake();

        $stub = WorkflowStub::make($fixture['workflow']['type'], $instanceId);
        $stub->start(...$fixture['workflow']['arguments']);
        $this->runReadyTaskOfType($stub->runId(), TaskType::Workflow);

        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $this->assertSame(RunStatus::Failed, $run->status);

        return $run;
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: mixed}>
     */
    private function oversizedFanOutMemberHistory(WorkflowRun $run): array
    {
        return WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', '!=', HistoryEventType::StartAccepted->value)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => [
                $event->event_type->value,
                $event->payload['structural_limit_kind'] ?? null,
                $event->payload['message'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertVersionUsageRetainedDecision(array $fixture): void
    {
        $this->assertTrue(
            class_exists(VersionUsageQuery::class),
            'The retained version-usage reader capability is unavailable.'
        );
        $this->clearWorkflowState();
        $run = $this->createRunFromFixture($fixture);
        $history = $run->historyEvents()
            ->get()
            ->toArray();
        $attempts = ActivityAttempt::query()->count();
        $query = new VersionUsageQuery();
        foreach ([[1, 'current'], [2, 'legacy']] as [$minimum, $state]) {
            $page = $query->page($run->namespace, $run->workflow_type, 'same', $minimum);
            $this->assertSame(1, $page['counts']['total']);
            $this->assertSame(1, $page['counts'][$state]);
            $this->assertSame($state, $page['runs'][0]['state']);
            $this->assertSame(1, $page['runs'][0]['recorded_version']);
        }
        $missing = $query->page($run->namespace, $run->workflow_type, 'unreached-change', 1);
        $this->assertSame(1, $missing['counts']['unknown']);
        $this->assertSame('marker_absent', $missing['runs'][0]['unknown_reason']);
        $this->assertSame($attempts, ActivityAttempt::query()->count());
        $this->assertSame($history, $run->historyEvents()->get()->toArray());

        $state = (new QueryStateReplayer())->replayState($run->fresh());
        $this->assertInstanceOf(TestSinglePatchReplayWorkflow::class, $state->workflow);
        $this->assertSame([true, null], $state->workflow->currentState());
        $this->assertSame(2, $state->sequence);
        $this->assertNotNull($state->current);
        $this->assertSame($history, $run->historyEvents()->get()->toArray());
        TestQueryReplayGuardActivity::$executions = 0;
        $this->runReadyWorkflowTask($run);
        $this->assertSame(RunStatus::Waiting, $run->fresh()->status);
        $this->assertSame(0, TestQueryReplayGuardActivity::$executions);
        $this->assertSame(
            1,
            $run->historyEvents()
                ->where('event_type', HistoryEventType::VersionMarkerRecorded)->count()
        );
        $this->assertSame(1, $run->historyEvents()->where('event_type', HistoryEventType::ActivityScheduled)->count());
        $this->assertSame($history, array_slice($run->historyEvents()->get()->toArray(), 0, count($history)));
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertLiveFanOutRecordsEvidenceHistory(array $fixture): void
    {
        self::stopWorkers();
        // The evidence was recorded on the redis queue connection.
        config([
            'queue.default' => 'redis',
        ]);
        Queue::fake();
        $started = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => $event['event_type'] === 'WorkflowStarted',
        ))[0];
        $workflow = WorkflowStub::make($fixture['workflow']['type'], $started['payload']['workflow_instance_id']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $runId = $workflow->runId();

        for ($step = 0; $step < 100; $step++) {
            /** @var WorkflowTask|null $task */
            $task = WorkflowTask::query()
                ->where('status', TaskStatus::Ready->value)
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();
            if ($task === null) {
                break;
            }
            $job = match ($task->task_type) {
                TaskType::Workflow => new RunWorkflowTask($task->id),
                TaskType::Activity => new RunActivityTask($task->id),
                TaskType::Timer => new RunTimerTask($task->id),
            };
            $this->app->call([$job, 'handle']);
        }

        $this->assertRecordedFanOutHistory($fixture, $workflow);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertRecordedFanOutHistory(array $fixture, WorkflowStub $workflow): void
    {
        $this->assertTrue($workflow->refresh()->completed());
        $this->assertSame($fixture['expected']['result'], $workflow->output());
        $recorded = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $workflow->runId())
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => [
                'sequence' => $event->sequence,
                'event_type' => $event->event_type->value,
                // Evidence omits the claimed task and command snapshots.
                'payload' => array_diff_key($event->payload, [
                    'task' => true,
                    'command' => true,
                ]),
            ])
            ->all();
        $evidence = array_map(static fn (array $event): array => [
            'sequence' => $event['sequence'],
            'event_type' => $event['event_type'],
            'payload' => $event['payload'],
        ], $fixture['history']);

        $this->assertSame(self::withoutRunIdentity($evidence), self::withoutRunIdentity($recorded));
    }

    /**
     * Mask generated identifiers and timestamps and ignore object key order;
     * every other recorded value, key and event position must match.
     */
    private static function withoutRunIdentity(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map(self::withoutRunIdentity(...), $value);
            // MySQL's JSON column reorders object keys; compare objects by key.
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (strlen($value) > 40 && preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $value) === 1) {
            $decoded = base64_decode($value, true);
            if ($decoded !== false && preg_match('/01[0-9A-Za-z]{24}/', $decoded) === 1) {
                return 'payload-with-identity';
            }
        }

        return preg_replace(
            ['/01[0-9A-Za-z]{24}/', '/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})?/'],
            ['<id>', '<time>'],
            $value,
        );
    }

    private function runReadyTaskOfType(string $runId, TaskType $taskType): void
    {
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', $taskType->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();

        $job = match ($taskType) {
            TaskType::Activity => new RunActivityTask($task->id),
            TaskType::Timer => new RunTimerTask($task->id),
            default => new RunWorkflowTask($task->id),
        };

        $this->app->call([$job, 'handle']);
    }

    /**
     * Runs each worker command from a payload-limit fixture against a fresh
     * service-mode run: one byte over the limit refuses with no history
     * written, and a payload at the limit completes (#865).
     */
    /**
     * A child that fails after its parent continued as new is retried under
     * the retry policy the parent recorded, while the continued run still
     * supervises it (#1105). The retry run's start event matches the evidence.
     *
     * @param array<string, mixed> $fixture
     */
    /**
     * Two embedded apps share one database, connection and queue, separated
     * only by namespace (#889). App A's queue job and repair pass must leave
     * app B's task untouched; app B still executes it.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertForeignNamespaceTaskIsRefusedByAnotherEmbeddedApp(array $fixture): void
    {
        $previous = config()
            ->get('workflows.v2');
        $previousNow = Carbon::getTestNow();

        try {
            $asApp = static function (string $namespace): void {
                config()->set([
                    'workflows.v2.namespace' => $namespace,
                    'workflows.v2.namespaces' => null,
                    'workflows.v2.all_namespaces' => false,
                    'workflows.v2.connection' => 'redis',
                    'workflows.v2.queue' => 'shared-queue',
                ]);
            };
            $asApp('app-b');
            $stub = WorkflowStub::make(TestGreetingWorkflow::class);
            $stub->start(...$fixture['workflow']['arguments']);
            $task = WorkflowTask::query()
                ->where('workflow_run_id', $stub->runId())
                ->where('task_type', TaskType::Workflow->value)
                ->sole();
            $this->assertSame('app-b', $task->namespace);
            Carbon::setTestNow(now()->addMinute());
            $before = $task->fresh()
                ->getAttributes();

            $asApp('app-a');
            $this->app->call([new RunWorkflowTask($task->id), 'handle']);
            TaskWatchdog::runPass('redis', 'shared-queue', runIds: [$stub->runId()]);

            $this->assertSame($before, $task->fresh()->getAttributes(), $fixture['id']);

            $asApp('app-b');
            $this->app->call([new RunWorkflowTask($task->id), 'handle']);

            $this->assertSame(TaskStatus::Completed, $task->fresh()->status, $fixture['id']);
        } finally {
            Carbon::setTestNow($previousNow);
            config()
                ->set('workflows.v2', $previous);
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertNativeChildProducersRetainDefinition(array $fixture): void
    {
        $parent = WorkflowStub::make(TestGreetingWorkflow::class);
        $parent->start('definition-parent');
        $bridge = app(DefaultWorkflowTaskBridge::class);
        $parentTask = WorkflowTask::query()->where('workflow_run_id', $parent->runId())->sole();
        $this->assertTrue($bridge->claimStatus($parentTask->id, 'definition-parent-worker')['claimed']);
        $admitted = $bridge->complete($parentTask->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => $fixture['workflow']['type'],
            'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
            'payload_codec' => 'avro',
            'retry_policy' => [
                'max_attempts' => 2,
                'backoff_seconds' => [0],
            ],
        ]]);
        $this->assertTrue($admitted['completed'], json_encode($admitted, JSON_THROW_ON_ERROR));
        $link = WorkflowLink::query()->where('parent_workflow_run_id', $parent->runId())->sole();
        $child = WorkflowRun::query()->findOrFail($link->child_workflow_run_id);
        // The fixture pins this definition's version 1 fingerprint; the second
        // argument selects version 1 (releases before versioned fingerprints
        // ignore it). A child started now records the current version.
        $this->assertSame(
            $fixture['history'][0]['payload']['workflow_definition_fingerprint'],
            WorkflowDefinition::fingerprint($fixture['workflow']['type'], 1),
        );
        $expected = WorkflowDefinition::fingerprint($fixture['workflow']['type']);
        $this->assertSame($expected, WorkflowDefinitionFingerprint::recordedForRun($child));

        $childTask = WorkflowTask::query()->where('workflow_run_id', $child->id)->sole();
        $this->assertTrue($bridge->claimStatus($childTask->id, 'definition-child-worker')['claimed']);
        $failed = $bridge->complete($childTask->id, [[
            'type' => 'fail_workflow',
            'message' => 'retry the recorded child definition',
        ]]);
        $this->assertTrue($failed['completed'], json_encode($failed, JSON_THROW_ON_ERROR));
        $retry = WorkflowRun::query()->where('workflow_instance_id', $child->workflow_instance_id)
            ->where('run_number', 2)
            ->sole();
        $this->assertSame($expected, WorkflowDefinitionFingerprint::recordedForRun($retry));
    }

    private function assertHandedOverChildFailureStartsTheRecordedRetry(array $fixture): void
    {
        $this->clearWorkflowState();
        $expected = $fixture['history'][0]['payload'];
        $bridge = app(DefaultWorkflowTaskBridge::class);

        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()->create([
            'workflow_class' => 'handed-over-child-parent',
            'workflow_type' => 'handed-over-child-parent',
            'run_count' => 1,
            'reserved_at' => now(),
            'started_at' => now(),
        ]);
        /** @var WorkflowRun $parentRun */
        $parentRun = WorkflowRun::query()->create([
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => 'handed-over-child-parent',
            'workflow_type' => 'handed-over-child-parent',
            'status' => RunStatus::Waiting->value,
            'arguments' => Serializer::serializeWithCodec('avro', []),
            'payload_codec' => 'avro',
            'connection' => 'database',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'started_at' => now(),
            'last_progress_at' => now(),
        ]);
        $instance->forceFill([
            'current_run_id' => $parentRun->id,
        ])->save();

        $leasedParentTask = static function (WorkflowRun $run): WorkflowTask {
            /** @var WorkflowTask $task */
            $task = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Leased->value,
                'available_at' => now()
                    ->subSecond(),
                'payload' => [],
                'connection' => 'database',
                'queue' => 'default',
                'compatibility' => 'build-a',
                'lease_owner' => 'external-parent-worker',
                'lease_expires_at' => now()
                    ->addMinutes(5),
            ]);

            return $task;
        };

        $this->assertTrue($bridge->complete($leasedParentTask($parentRun)->id, [[
            'type' => 'start_child_workflow',
            'workflow_type' => $expected['workflow_type'],
            'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
            'payload_codec' => 'avro',
            'parent_close_policy' => 'request_cancel',
            'retry_policy' => [
                'max_attempts' => $expected['retry_policy']['max_attempts'],
                'backoff_seconds' => $expected['retry_policy']['backoff_seconds'],
            ],
        ]])['completed']);
        /** @var WorkflowLink $childLink */
        $childLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->sole();

        $this->assertTrue($bridge->complete($leasedParentTask($parentRun->fresh())->id, [[
            'type' => 'continue_as_new',
            'arguments' => Serializer::serializeWithCodec('avro', []),
            'payload_codec' => 'avro',
        ]])['completed']);
        $this->assertSame('continued', $parentRun->refresh()->closed_reason);

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()
            ->where('workflow_run_id', $childLink->child_workflow_run_id)
            ->where('task_type', TaskType::Workflow->value)
            ->sole();
        $bridge->claimStatus($childTask->id, 'external-child-worker');
        $failed = $bridge->complete($childTask->id, [[
            'type' => 'fail_workflow',
            'message' => 'handed-over child failure',
            'exception_class' => \RuntimeException::class,
        ]]);
        $this->assertSame('failed', $failed['run_status'] ?? null);

        /** @var WorkflowLink|null $retryLink */
        $retryLink = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->where('child_workflow_run_id', '!=', $childLink->child_workflow_run_id)
            ->first();
        $this->assertNotNull($retryLink, 'A handed-over child failure did not start the recorded retry.');

        /** @var WorkflowHistoryEvent $started */
        $started = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $retryLink->child_workflow_run_id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->sole();
        foreach (['workflow_type', 'parent_sequence', 'retry_attempt'] as $key) {
            $this->assertSame($expected[$key], $started->payload[$key] ?? null, $key);
        }
        // MySQL's JSON column reorders object keys, so compare the policy by content.
        $this->assertEquals($expected['retry_policy'], $started->payload['retry_policy'] ?? null);
        $this->assertSame($parentRun->id, $started->payload['parent_workflow_run_id'] ?? null);
        $this->assertSame(
            $childLink->child_workflow_run_id,
            $started->payload['retry_of_child_workflow_run_id'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertChildClosureReadsNoSiblingHistory(array $fixture): void
    {
        $this->clearWorkflowState();
        $bridge = app(DefaultWorkflowTaskBridge::class);

        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()->create([
            'workflow_class' => 'child-closure-parent',
            'workflow_type' => 'child-closure-parent',
            'run_count' => 1,
            'reserved_at' => now(),
            'started_at' => now(),
        ]);
        /** @var WorkflowRun $parentRun */
        $parentRun = WorkflowRun::query()->create([
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => 'child-closure-parent',
            'workflow_type' => 'child-closure-parent',
            'status' => RunStatus::Waiting->value,
            'arguments' => Serializer::serializeWithCodec('avro', []),
            'payload_codec' => 'avro',
            'connection' => 'database',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'started_at' => now(),
            'last_progress_at' => now(),
        ]);
        $instance->forceFill([
            'current_run_id' => $parentRun->id,
        ])->save();
        /** @var WorkflowTask $parentTask */
        $parentTask = WorkflowTask::query()->create([
            'workflow_run_id' => $parentRun->id,
            'namespace' => $parentRun->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Leased->value,
            'available_at' => now()
                ->subSecond(),
            'payload' => [],
            'connection' => 'database',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'external-parent-worker',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        $commands = [];
        foreach ([0, 1, 2] as $index) {
            $entry = [
                'parallel_group_id' => 'parallel-children:1:3',
                'parallel_group_kind' => 'child',
                'parallel_group_base_sequence' => 1,
                'parallel_group_size' => 3,
                'parallel_group_index' => $index,
            ];
            $commands[] = [
                'type' => 'start_child_workflow',
                'workflow_type' => $fixture['history'][0]['payload']['workflow_type'],
                'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
                'payload_codec' => 'avro',
                ...$entry,
                'parallel_group_path' => [$entry],
            ];
        }
        $this->assertTrue($bridge->complete($parentTask->id, $commands)['completed']);
        /** @var list<string> $childIds */
        $childIds = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->orderBy('sequence')
            ->pluck('child_workflow_run_id')
            ->all();
        $this->assertCount(3, $childIds);

        $closingChildId = null;
        $siblingRows = [];
        Event::listen(
            'eloquent.retrieved: ' . WorkflowHistoryEvent::class,
            static function (WorkflowHistoryEvent $event) use (&$closingChildId, &$siblingRows, $childIds): void {
                if ($closingChildId !== null
                    && $event->workflow_run_id !== $closingChildId
                    && in_array($event->workflow_run_id, $childIds, true)) {
                    $siblingRows[] = $event->workflow_run_id;
                }
            },
        );

        foreach ($childIds as $childId) {
            /** @var WorkflowTask $childTask */
            $childTask = WorkflowTask::query()
                ->where('workflow_run_id', $childId)
                ->where('task_type', TaskType::Workflow->value)
                ->sole();
            $this->assertTrue($bridge->claimStatus($childTask->id, 'external-child-worker')['claimed']);
            $closingChildId = $childId;
            try {
                $this->assertTrue($bridge->complete($childTask->id, [[
                    'type' => 'complete_workflow',
                    'result' => Serializer::serializeWithCodec('avro', 'child-result'),
                    'payload_codec' => 'avro',
                ]])['completed']);
            } finally {
                $closingChildId = null;
            }
        }

        $this->assertSame([], $siblingRows, 'Closing one child read its siblings\' history.');
        $this->assertSame(3, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->count());
        $this->assertSame(1, WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->count());
    }

    private function assertServiceCommandPayloadLimitCorpus(string $file, string $section, string $instancePrefix): void
    {
        $path = self::FIXTURE_DIR . '/' . $file;
        if (! is_file($path)) {
            $this->markTestSkipped("The {$file} evidence is absent.");
        }
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $scenario = $fixture[$section];
        self::stopWorkers();
        config([
            'queue.default' => 'sync',
            'queue.connections.sync.driver' => 'sync',
        ]);
        $this->clearWorkflowState();
        $payload = Serializer::serializeWithCodec('avro', [str_repeat('x', $scenario['payload_bytes'])]);
        $bridge = app(DefaultWorkflowTaskBridge::class);

        foreach ($scenario['commands'] as $index => $command) {
            $field = $command['field'];
            unset($command['field']);
            $command[$field] = $payload;
            $command['payload_codec'] = 'avro';
            $start = app(WorkflowControlPlane::class)->start(
                $scenario['service_workflow_type'],
                "{$instancePrefix}-{$index}",
                [
                    'namespace' => 'regression-corpus-service',
                    'queue' => 'service-workflows',
                    'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
                ],
            );
            $this->assertTrue($start['started']);
            $task = WorkflowTask::query()->where('workflow_run_id', $start['workflow_run_id'])->firstOrFail();
            $task->forceFill([
                'status' => TaskStatus::Leased,
                'lease_owner' => 'service-worker',
                'lease_expires_at' => now()
                    ->addMinute(),
            ])->save();
            $events = WorkflowHistoryEvent::query()->count();

            config([
                'workflows.v2.structural_limits.payload_size_bytes' => strlen($payload) - 1,
            ]);
            try {
                $bridge->complete($task->id, [$command]);
                $this->fail("An oversized {$command['type']} payload was accepted.");
            } catch (\Workflow\V2\Exceptions\StructuralLimitExceededException $exception) {
                $this->assertSame($scenario['refusal'], $exception->limitKind->value);
            }
            $this->assertSame($events, WorkflowHistoryEvent::query()->count());
            $this->assertSame(TaskStatus::Leased, $task->fresh()->status);

            config([
                'workflows.v2.structural_limits.payload_size_bytes' => strlen($payload),
            ]);
            $this->assertTrue($bridge->complete($task->id, [$command])['completed'], $command['type']);
        }
    }

    private function assertStorageCorpusFixture(string $id, bool $interleaved): void
    {
        $fixturePath = self::FIXTURE_DIR . '/' . $id . '.json';
        if (! is_file($fixturePath)) {
            return;
        }
        $fixture = json_decode(file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
        self::stopWorkers();
        $this->executeColdReplayFixture($fixture);
        $previous = config('workflows.storage.connection');
        foreach ([true, false] as $commit) {
            $path = tempnam(sys_get_temp_dir(), 'workflow-corpus-storage-');
            config([
                'database.connections.corpus_storage' => [
                    'driver' => 'sqlite',
                    'database' => $path,
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
                'workflows.storage.connection' => 'corpus_storage',
                'queue.default' => 'database',
            ]);
            $storage = DB::connection('corpus_storage');
            $application = DB::connection();
            $applicationDepth = $application->transactionLevel();
            try {
                $this->artisan('migrate', [
                    '--database' => 'corpus_storage',
                    '--force' => true,
                ])->assertExitCode(0);
                Queue::fake();
                Event::fake([WorkflowStarted::class]);
                $storage->beginTransaction();
                if ($interleaved) {
                    $application->beginTransaction();
                }
                $workflow = WorkflowStub::make($fixture['workflow']['type']);
                $workflow->start(...$fixture['workflow']['arguments']);
                Queue::assertNothingPushed();
                Event::assertNotDispatched(WorkflowStarted::class);
                $commit ? $storage->commit() : $storage->rollBack();
                $this->assertStorageCorpusPublication($commit);
                if ($interleaved) {
                    $commit ? $application->rollBack() : $application->commit();
                    $this->assertStorageCorpusPublication($commit);
                }
            } finally {
                if ($storage->transactionLevel() > 0) {
                    $storage->rollBack();
                }
                if ($application->transactionLevel() > $applicationDepth) {
                    $application->rollBack();
                }
                DB::purge('corpus_storage');
                config()
                    ->set('workflows.storage.connection', $previous);
                foreach (['', '-wal', '-shm'] as $suffix) {
                    if (is_file($path . $suffix)) {
                        unlink($path . $suffix);
                    }
                }
            }
        }
    }

    private function assertStorageCorpusPublication(bool $committed): void
    {
        if ($committed) {
            Queue::assertPushed(RunWorkflowTask::class, 1);
            Event::assertDispatched(WorkflowStarted::class, 1);

            return;
        }

        Queue::assertNothingPushed();
        Event::assertNotDispatched(WorkflowStarted::class);
        $this->assertSame(0, WorkflowRun::query()->count());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertUpdateTailCheckpointRetainsItsCursor(array $fixture): void
    {
        $this->clearWorkflowState();
        $initial = $fixture;
        $initial['history'] = array_slice($fixture['history'], 0, 1);
        $run = $this->createRunFromFixture($initial);
        $case = $fixture['checkpoint_prefix'];
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $task->forceFill([
            'status' => TaskStatus::Leased->value,
            'attempt_count' => 1,
            'lease_owner' => 'regression-corpus-worker',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ])->save();
        $command = WorkflowCommand::query()->create([
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'command_type' => 'update',
            'status' => 'accepted',
            'command_sequence' => 1,
        ]);
        $update = WorkflowUpdate::query()->create([
            'id' => $case['update_id'],
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => $case['update_name'],
            'status' => 'accepted',
            'command_sequence' => 1,
            'payload_codec' => 'avro',
            'arguments' => Serializer::serializeWithCodec('avro', []),
            'accepted_at' => now(),
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateAccepted, [
            'workflow_command_id' => $command->id,
            'update_id' => $update->id,
            'update_name' => $update->update_name,
            'arguments' => $update->arguments,
        ], $task, $command);
        $commands = $case['commands'];
        $commands[1]['result'] = Serializer::serializeWithCodec('avro', $commands[1]['result']);
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
        $reply = $bridge->checkpointCancellationScopePrefix(
            $task->id,
            'regression-corpus-worker',
            1,
            'before',
            $case['sequence'],
            $commands,
            $fixture['protocol_version'],
        );
        $this->assertTrue($reply['checkpointed'], json_encode($reply));
        $this->assertSame($case['next_sequence'], $reply['next_sequence']);
        $next = $bridge->checkpointCancellationScopePrefix(
            $task->id,
            'regression-corpus-worker',
            1,
            'after',
            $reply['next_sequence'],
            $case['followup_commands'],
            $fixture['protocol_version'],
        );
        $this->assertTrue($next['checkpointed'], json_encode($next));
        $this->assertSame($case['followup_next_sequence'], $next['next_sequence']);
        $replayed = WorkflowFiberRunner::forClass(
            $fixture['workflow']['type'],
            $run->workflow_instance_id,
            $run->id,
            $fixture['workflow']['arguments'],
            $fixture['workflow']['payload_codec'],
            $run->historyEvents()
                ->orderBy('sequence')
                ->get()
                ->toArray(),
        )->step();
        $this->assertTrue($replayed->completed);
        $this->assertSame($case['replay_result'], $replayed->result);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    /**
     * #878: a completion that arrives after its lease expired is refused by the
     * early expired-attempt fence. That refusal must still append the bounded
     * audit fact this fixture records, and nothing else.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertExpiredLeaseLateCompletionAppendsItsAudit(array $fixture): void
    {
        $expected = collect($fixture['history'])->firstWhere('event_type', 'ActivityOutcomeRejected')['payload'];
        $workflow = \Workflow\V2\WorkflowStub::make($fixture['workflow']['type'], 'late-completion-audit');
        $workflow->start(...$fixture['workflow']['arguments']);
        $task = \Workflow\V2\Models\WorkflowTask::query()
            ->where('task_type', TaskType::Workflow)
            ->where('status', TaskStatus::Ready)
            ->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        $bridge = $this->app->make(ActivityTaskBridge::class);
        $claim = $bridge->claimStatus($bridge->poll(null, null, 1)[0]['task_id'], $expected['lease_owner']);
        $this->assertTrue($claim['claimed']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $before = $run->historyEvents()
            ->count();

        $this->travel(301)
            ->seconds();
        $reply = $bridge->complete($claim['activity_attempt_id'], 'late result');

        $this->assertFalse($reply['recorded']);
        $this->assertSame($expected['reason'], $reply['reason']);
        $events = $run->historyEvents()
            ->orderBy('sequence')
            ->get();
        $this->assertCount($before + 1, $events);
        $audit = $events->last();
        $this->assertSame(HistoryEventType::ActivityOutcomeRejected, $audit->event_type);
        $this->assertSame($claim['activity_attempt_id'], $audit->payload['activity_attempt_id']);
        // JSON columns do not keep key order on every database (MySQL reorders).
        $expectedKeys = array_keys($expected);
        $actualKeys = array_keys($audit->payload);
        sort($expectedKeys);
        sort($actualKeys);
        $this->assertSame($expectedKeys, $actualKeys);
        foreach (['attempt_number', 'lease_owner', 'outcome', 'reason'] as $key) {
            $this->assertSame($expected[$key], $audit->payload[$key], $key);
        }
    }

    private function assertExternalWorkerPendingCountLimitRollsBackCompletion(array $fixture): void
    {
        $cases = $fixture['external_worker_pending_counts'];
        $limitKeys = array_map(
            static fn (array $case): string => "workflows.v2.structural_limits.{$case['limit']}",
            $cases,
        );
        $previous = array_combine(
            $limitKeys,
            array_map(static fn (string $key): mixed => config($key), $limitKeys),
        );
        $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);

        try {
            foreach ($cases as $case) {
                $this->clearWorkflowState();
                config($previous);
                config([
                    "workflows.v2.structural_limits.{$case['limit']}" => 1,
                ]);
                $run = $this->createRunFromFixture($fixture);
                /** @var WorkflowTask $task */
                $task = $run->tasks()
                    ->where('task_type', TaskType::Workflow->value)
                    ->sole();
                $task->forceFill([
                    'status' => TaskStatus::Leased->value,
                    'lease_owner' => 'regression-corpus-worker',
                    'lease_expires_at' => now()
                        ->addMinutes(5),
                ])->save();
                $leasedTask = $task->fresh()
                    ->getRawOriginal();
                $before = self::pendingCountDurableState($run);

                try {
                    $bridge->complete($task->id, [$case['command'], $case['command']]);
                    $this->fail("Two pending {$case['command']['type']} commands passed a limit of one.");
                } catch (StructuralLimitExceededException $exception) {
                    $this->assertSame($case['limit'], $exception->limitKind->value);
                    $this->assertSame(1, $exception->currentValue);
                    $this->assertSame(1, $exception->configuredLimit);
                }

                $this->assertSame($before, self::pendingCountDurableState($run));
                $this->assertSame($leasedTask, $task->fresh()->getRawOriginal());
                $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
            }
        } finally {
            config($previous);
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertServiceOperationProtocolPersistence(array $fixture, bool $embedded = false): void
    {
        $this->clearWorkflowState();
        Queue::fake();
        $previousControlPlane = $this->app->make(ServiceControlPlane::class);
        $previousAuthorizer = $this->installNexusServiceAuthority();
        $scheduled = $fixture['protocol_version'] === '1.21';
        $failed = str_ends_with($fixture['id'], '-failure');
        $targetInstance = WorkflowInstance::query()->create([
            'id' => 'protocol-target',
            'namespace' => 'service',
            'workflow_class' => 'protocol-service',
            'workflow_type' => 'protocol-service',
            'run_count' => 1,
        ]);
        $targetRun = WorkflowRun::query()->create([
            'workflow_instance_id' => $targetInstance->id,
            'namespace' => 'service',
            'run_number' => 1,
            'workflow_class' => 'protocol-service',
            'workflow_type' => 'protocol-service',
            'status' => $failed ? RunStatus::Failed->value : RunStatus::Completed->value,
            'payload_codec' => 'avro',
            'connection' => 'database',
            'queue' => 'default',
            'started_at' => now(),
            'closed_at' => now(),
        ]);
        WorkflowHistoryEvent::record(
            $targetRun,
            $failed ? HistoryEventType::WorkflowFailed : HistoryEventType::WorkflowCompleted,
            $failed ? [
                'exception_type' => 'invoice_declined',
                'message' => 'The invoice approval was denied.',
            ] : [
                'output' => Serializer::serializeWithCodec('avro', $fixture['terminal_result']),
                'payload_codec' => 'avro',
            ],
        );
        $handlerCalls = 0;
        $handler = Mockery::mock(WorkflowControlPlane::class);
        $handler->shouldReceive('start')
            ->once()
            ->withArgs(
                function (string $workflowType, ?string $instanceId, array $options) use (&$handlerCalls): bool {
                    ++$handlerCalls;
                    $this->assertGreaterThan(0, DB::transactionLevel());
                    return $workflowType === 'protocol-service';
                },
            )->andReturn([
                'started' => true,
                'workflow_instance_id' => $targetInstance->id,
                'workflow_run_id' => $targetRun->id,
            ]);
        $this->app->instance(ServiceControlPlane::class, new DefaultServiceControlPlane($handler));

        try {
            $endpoint = WorkflowServiceEndpoint::query()->create([
                'namespace' => 'service',
                'endpoint_name' => 'php-service',
            ]);
            $service = WorkflowService::query()->create([
                'namespace' => 'service',
                'workflow_service_endpoint_id' => $endpoint->id,
                'service_name' => 'greeter',
            ]);
            WorkflowServiceOperation::query()->create([
                'namespace' => 'service',
                'workflow_service_endpoint_id' => $endpoint->id,
                'workflow_service_id' => $service->id,
                'operation_name' => 'greet',
                'operation_mode' => 'sync',
                'handler_binding_kind' => 'workflow_run',
                'handler_target_reference' => 'protocol-service',
            ]);
            $workflow = $fixture['workflow'];
            $stub = WorkflowStub::make(
                $workflow['type'],
                sprintf('regression-corpus-protocol-%d', ++$this->workflowNumber),
                'caller',
            );
            $stub->start(...$workflow['arguments']);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            $task = $run->tasks()
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)
                ->sole();
            $bridge = $this->app->make(WorkflowTaskBridge::class);
            $claim = $bridge->claimStatus($task->id, 'regression-corpus-protocol-worker');
            $this->assertTrue($claim['claimed'], json_encode($claim, JSON_THROW_ON_ERROR));
            $history = $bridge->historyPayload($task->id);
            $this->assertNotNull($history);
            $authored = WorkflowFiberRunner::forClass(
                $workflow['type'],
                $run->workflow_instance_id,
                $run->id,
                $workflow['arguments'],
                $workflow['payload_codec'],
                $history['history_events'],
            )->step();
            $this->assertSame(['start_service_operation'], array_column($authored->commands, 'type'));
            Queue::fake();

            DB::transaction(function () use ($bridge, $task, $authored, $fixture, $embedded, $scheduled): void {
                $result = $embedded
                    ? $bridge->execute($task->id)
                    : ($bridge instanceof ProtocolAwareWorkflowTaskBridge
                        ? $bridge->completeForProtocol($task->id, $authored->commands, $fixture['protocol_version'])
                        : $bridge->complete($task->id, $authored->commands));
                $this->assertTrue(
                    $result[$embedded ? 'executed' : 'completed'],
                    json_encode($result, JSON_THROW_ON_ERROR)
                );
                $this->assertSame($scheduled ? 1 : 0, WorkflowServiceCallDispatch::query()->count());
                Queue::assertNothingPushed();
            });

            $call = WorkflowServiceCall::query()->where('caller_workflow_run_id', $run->id)->sole();
            $this->assertSame($scheduled ? 'accepted' : ($failed ? 'failed' : 'completed'), $call->status);
            $event = $run->historyEvents()
                ->whereIn(
                    'event_type',
                    ['ServiceCallCompleted', 'ServiceCallFailed', 'ServiceOperationScheduled']
                )->sole();
            $this->assertSame($fixture['history'][1]['event_type'], $event->event_type->value);
            $this->assertSame(
                $scheduled ? 1 : 0,
                $run->historyEvents()
                    ->where('event_type', 'ServiceOperationScheduled')
                    ->count()
            );
            if ($scheduled) {
                $this->assertFalse($event->payload['workflow_resume_on_admission']);
                $dispatch = WorkflowServiceCallDispatch::query()->sole();
                $this->assertSame($call->id, $dispatch->service_call_id);
                $this->assertSame('scheduled', $dispatch->state);
                $this->assertFalse(ServiceCallScheduler::hasAfterCommitAuthority($dispatch->dispatch_options));
                Queue::assertPushed(RunServiceCall::class, 1);
                Queue::assertPushed(
                    RunServiceCall::class,
                    static fn (RunServiceCall $job): bool => $job->serviceCallId === $call->id
                );
            } else {
                Queue::assertNothingPushed();
                if ($failed) {
                    $this->assertSame('invoice_declined', $event->payload['exception_type']);
                    $this->assertSame('The invoice approval was denied.', $event->payload['message']);
                }
            }
            $cold = WorkflowFiberRunner::forClass(
                $workflow['type'],
                $run->workflow_instance_id,
                $run->id,
                $workflow['arguments'],
                $workflow['payload_codec'],
                HistoryExport::forRun($run->fresh())['history_events'],
            )->step();
            $this->assertStepMatches($fixture['expected'], $cold, $fixture['id'] . ' persisted history');
            $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
            $this->assertSame($scheduled ? 0 : 1, $handlerCalls);
            if ($scheduled) {
                if ($embedded) {
                    // Cold embedded replay of the retained scheduled history
                    // must wait without dispatching its handler a second time.
                    $replayRun = $this->createRunFromFixture($fixture);
                    Queue::fake();
                    $this->runReadyWorkflowTask($replayRun);
                    $this->assertSame(RunStatus::Waiting, $replayRun->fresh()->status);
                    $this->assertSame(
                        1,
                        $replayRun->historyEvents()
                            ->where('event_type', 'ServiceOperationScheduled')
                            ->count()
                    );
                    $this->assertSame(1, WorkflowServiceCallDispatch::query()->count());
                    $this->assertSame(0, $handlerCalls);
                    Queue::assertNothingPushed();
                }

                // The same 1.21 host must still execute a direct HTTP-style
                // idempotent call inline, despite carrying the caller identity.
                Queue::fake();
                $direct = $this->app->make(ServiceControlPlane::class)->execute('php-service', 'greeter', 'greet', [
                    'namespace' => 'service',
                    'caller_namespace' => 'caller',
                    'caller_workflow_instance_id' => $run->workflow_instance_id,
                    'caller_workflow_run_id' => $run->id,
                    'principal' => new ServiceCallPrincipal(subject: 'workflow:' . $run->id, method: 'workflow'),
                    'idempotency_key' => 'direct-protocol-call',
                    'wait_for' => 'completed',
                ]);
                $this->assertSame('completed', $direct['status']);
                $this->assertSame($fixture['terminal_result'], Serializer::unserializeWithCodec(
                    $direct['result_envelope']['codec'],
                    $direct['result_envelope']['blob'],
                ));
                $this->assertSame(1, $handlerCalls);
                $this->assertSame(1, WorkflowServiceCallDispatch::query()->count());
                Queue::assertNothingPushed();
            }
        } finally {
            $this->app->instance(ServiceControlPlane::class, $previousControlPlane);
            if ($previousAuthorizer !== null) {
                $this->app->instance(WorkflowServiceOperationAuthorizer::class, $previousAuthorizer);
            }
        }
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
     * @param array<string, mixed> $fixture
     */
    private function assertTargetedRepairReceiptPreservesColdReplay(array $fixture): void
    {
        $workflow = WorkflowStub::make($fixture['workflow']['type']);
        $workflow->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($workflow->runId());
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow)->where('status', TaskStatus::Ready)->sole();
        $repair = $fixture['fault_backoff_repair'];
        $deadline = now()
            ->addSeconds($repair['delay_seconds']);
        $task->forceFill([
            'available_at' => $deadline,
            'payload' => [
                ...$task->payload,
                'workflow_task_consecutive_faults' => $repair['consecutive_faults'],
            ],
        ])->save();
        $options = [
            'retry_task_id' => $task->id,
            'request_id' => $repair['request_id'],
        ];
        $dispatches = Queue::pushed(RunWorkflowTask::class)->count();
        $prefix = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        $control = $this->app->make(WorkflowControlPlane::class);
        $accepted = $control->repair($workflow->id(), $options);
        $this->assertSame($fixture['history'][1]['payload']['outcome'], $accepted['outcome']);
        $this->assertTrue($task->fresh()->available_at->lessThan($deadline));
        $retained = $this->app->make(WorkflowControlPlane::class)->repair($workflow->id(), $options);
        $this->assertTrue($retained['retained']);
        $this->assertSame($accepted['workflow_command_id'], $retained['workflow_command_id']);
        Queue::assertPushedTimes(RunWorkflowTask::class, $dispatches + 1);
        $history = $run->historyEvents()
            ->orderBy('sequence')
            ->get();
        $this->assertSame($prefix, $history->take(count($prefix))->toArray());
        $this->assertCount(count($prefix) + 1, $history);
        $this->assertSame(HistoryEventType::RepairRequested, $history->last()->event_type);
        $this->assertSame($task->id, $history->last()->payload['task_id']);
        $this->assertSame($accepted['workflow_command_id'], $history->last()->payload['workflow_command_id']);

        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame(
            $fixture['expected']['commands'][0]['activity_type'],
            $run->historyEvents()
                ->where('event_type', HistoryEventType::ActivityScheduled)->sole()->payload['activity_type'],
        );
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertRepairPrioritizesBlockedReplayAndPreservesAnOlderPendingActivity(array $fixture): void
    {
        self::stopWorkers();
        Queue::fake();
        $previousProjection = $this->app->make(HistoryProjectionRole::class);
        $this->app->instance(HistoryProjectionRole::class, new DefaultHistoryProjectionRole());
        Carbon::setTestNow('2026-10-11 10:00:00 UTC');
        TestVersionRangeRepairActivity::$executions = 0;
        TestVersionPendingRangeRepairWorkflow::$minSupported = 1;
        TestVersionPendingRangeRepairWorkflow::$maxSupported = 1;
        $value = $fixture['workflow']['arguments'][0];

        try {
            $workflow = WorkflowStub::make(
                TestVersionPendingRangeRepairWorkflow::class,
                'version-pending-range-repair'
            );
            $workflow->start($value);
            $runId = (string) $workflow->runId();
            $initial = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow)->where('status', TaskStatus::Ready)->firstOrFail();
            $this->app->call([new RunWorkflowTask($initial->id), 'handle']);
            $activity = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Activity)->where('status', TaskStatus::Ready)->firstOrFail();
            $timer = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Timer)->where('status', TaskStatus::Ready)->firstOrFail();
            $this->assertNotNull($timer->available_at);
            Carbon::setTestNow($timer->available_at->copy()->addSecond());
            $this->app->call([new RunTimerTask($timer->id), 'handle']);
            $resume = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow)->where('status', TaskStatus::Ready)->firstOrFail();

            TestVersionPendingRangeRepairWorkflow::$minSupported = 2;
            TestVersionPendingRangeRepairWorkflow::$maxSupported = 2;
            $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
            $blocked = $resume->fresh();
            $this->assertSame(TaskStatus::Failed, $blocked->status);
            $this->assertSame(true, $blocked->payload['replay_blocked']);
            $this->assertSame('version_marker_incompatible_range', $blocked->payload['replay_blocked_reason']);
            $this->assertSame(RunStatus::Waiting, WorkflowRun::query()->findOrFail($runId)->status);
            $this->assertFalse(WorkflowFailure::query()->where('workflow_run_id', $runId)->exists());
            $this->assertSame($resume->id, $blocked->id);
            $this->assertSame(0, TestVersionRangeRepairActivity::$executions);
            $pendingBeforeRepair = $activity->fresh()
                ->toArray();
            $prefix = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                ->orderBy('sequence')
                ->get()
                ->toArray();

            TestVersionPendingRangeRepairWorkflow::$minSupported = 1;
            TestVersionPendingRangeRepairWorkflow::$maxSupported = 1;
            $repair = WorkflowStub::loadSelection('version-pending-range-repair', $runId)->attemptRepair();
            $this->assertTrue($repair->accepted());
            $this->assertSame('repair_dispatched', $repair->outcome());
            $repairEvent = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                ->where('event_type', HistoryEventType::RepairRequested)->firstOrFail();
            $this->assertSame($blocked->id, $repairEvent->payload['task_id']);
            $this->assertSame('workflow', $repairEvent->payload['task_type']);
            $this->assertSame('workflow_replay_blocked', $repairEvent->payload['liveness_state']);
            $this->assertSame('activity', $repairEvent->payload['wait_kind']);
            $this->assertSame($pendingBeforeRepair, $activity->fresh()->toArray());
            $this->assertSame(TaskStatus::Ready, $blocked->fresh()->status);
            $this->assertSame($blocked->repair_count + 1, $blocked->fresh()->repair_count);
            $afterRepair = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                ->orderBy('sequence')
                ->get()
                ->toArray();
            $this->assertSame($prefix, array_slice($afterRepair, 0, count($prefix)));
            $this->assertCount(count($prefix) + 1, $afterRepair);

            $this->app->call([new RunWorkflowTask($blocked->id), 'handle']);
            $this->assertSame(TaskStatus::Completed, $blocked->fresh()->status);
            $this->assertSame($blocked->attempt_count + 1, $blocked->fresh()->attempt_count);
            $this->assertSame($pendingBeforeRepair, $activity->fresh()->toArray());
            $this->assertSame(0, TestVersionRangeRepairActivity::$executions);
            $this->assertSame('waiting', $workflow->refresh()->status());
            $this->assertSame($afterRepair, WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                ->orderBy('sequence')
                ->get()
                ->toArray());

            $this->app->call([new RunActivityTask($activity->id), 'handle']);
            $final = WorkflowTask::query()->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow)->where('status', TaskStatus::Ready)->firstOrFail();
            $this->assertNotSame($blocked->id, $final->id);
            $this->app->call([new RunWorkflowTask($final->id), 'handle']);
            $this->assertTrue($workflow->refresh()->completed());
            $this->assertSame($runId, $workflow->runId());
            $this->assertSame($value, $workflow->output());
            $this->assertSame(1, TestVersionRangeRepairActivity::$executions);
            $history = WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)
                ->orderBy('sequence')
                ->get()
                ->toArray();
            $this->assertSame($prefix, array_slice($history, 0, count($prefix)));
            $this->assertSame(
                ['RepairRequested', 'ActivityStarted', 'ActivityCompleted', 'WorkflowCompleted'],
                array_column(array_slice($history, count($prefix)), 'event_type')
            );
        } finally {
            $this->app->instance(HistoryProjectionRole::class, $previousProjection);
            Carbon::setTestNow();
            TestVersionPendingRangeRepairWorkflow::$minSupported = 1;
            TestVersionPendingRangeRepairWorkflow::$maxSupported = 1;
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertRepeatedVersionClockBoundaries(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $markers = $run->historyEvents()
            ->where('event_type', HistoryEventType::VersionMarkerRecorded)->get()
            ->keyBy(static fn (WorkflowHistoryEvent $marker): int => $marker->payload['sequence']);
        foreach ($fixture['history'] as $event) {
            if ($event['event_type'] === HistoryEventType::VersionMarkerRecorded->value) {
                $markers[$event['payload']['sequence']]->update([
                    'recorded_at' => Carbon::parse($event['recorded_at']),
                ]);
            }
        }
        $before = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        TestQueryReplayGuardActivity::$executions = 0;

        foreach ([1, 2] as $coldReplay) {
            $state = (new QueryStateReplayer())->replayState($run->fresh());
            $this->assertInstanceOf(TestRepeatedPatchClockWorkflow::class, $state->workflow);
            $this->assertSame($fixture['expected']['result'], $state->workflow->currentState());
            $this->assertSame(4, $state->sequence);
            $this->assertNull($state->current);
        }

        $this->runReadyWorkflowTask($run);
        $events = $run->historyEvents()
            ->orderBy('sequence')
            ->get();
        $this->assertSame($before, array_slice($events->toArray(), 0, count($before)));
        $this->assertCount(2, $events->where('event_type', HistoryEventType::VersionMarkerRecorded));
        $this->assertCount(1, $events->where('event_type', HistoryEventType::WorkflowCompleted));
        $activity = $events->firstWhere('event_type', HistoryEventType::ActivityScheduled);
        $this->assertNotNull($activity);
        $this->assertSame(3, $activity->payload['sequence']);
        $this->assertSame(0, TestQueryReplayGuardActivity::$executions);
        $this->assertSame('completed', $run->fresh()->status->value);
        $this->assertSame($fixture['expected']['result'], $run->fresh()->workflowOutput());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertRepeatedVersionLegacyDuplicates(array $fixture): void
    {
        $completed = ($fixture['expected']['completed'] ?? false) === true;
        $run = $this->createRunFromFixture($fixture);
        $before = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        TestQueryReplayGuardActivity::$executions = 0;

        foreach ([1, 2] as $coldReplay) {
            $state = (new QueryStateReplayer())->replayState($run->fresh());
            $this->assertInstanceOf(TestSinglePatchReplayWorkflow::class, $state->workflow);
            $this->assertSame([true, $completed ? 'recorded-result' : null], $state->workflow->currentState());
            $this->assertSame($completed ? 4 : 3, $state->sequence);
            $this->assertSame($completed, $state->current === null);
        }
        $this->runReadyWorkflowTask($run);
        $events = $run->historyEvents()
            ->orderBy('sequence')
            ->get();
        $this->assertSame($before, array_slice($events->toArray(), 0, count($before)));
        $this->assertCount(2, $events->where('event_type', HistoryEventType::VersionMarkerRecorded));
        $this->assertCount(1, $events->where('event_type', HistoryEventType::ActivityScheduled));
        $this->assertSame(0, TestQueryReplayGuardActivity::$executions);
        if ($completed) {
            $this->assertSame('completed', $run->fresh()->status->value);
            $this->assertSame([true, 'recorded-result'], $run->fresh()->workflowOutput());
        } else {
            $this->assertSame('waiting', $run->fresh()->status->value);
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertAdjacentConditionWaitOccurrencesRemainDistinct(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);

        $this->assertSame(
            $fixture['expected_condition_wait_occurrence_ids'],
            array_column(ConditionWaits::forRun($run->fresh(['historyEvents'])), 'condition_wait_occurrence_id'),
        );
    }

    /**
     * The fixture's unrelated signals cross a timeline page boundary. A full
     * projection must persist every row without returning a growing model list.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertDurableOnlyTimelineProjection(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $signalPayload = $fixture['history'][3]['payload'];
        $extraSignals = $fixture['projection_extra_unrelated_signals'];

        for ($index = 0; $index < $extraSignals; $index++) {
            WorkflowHistoryEvent::record($run, HistoryEventType::SignalReceived, array_merge($signalPayload, [
                'signal_id' => sprintf('projection-unrelated-%d', $index),
                'signal_wait_id' => sprintf('projection-unrelated-wait-%d', $index),
            ]));
        }

        $eventCount = $run->historyEvents()
            ->count();
        $this->assertSame([], RunTimelineProjector::project($run, collectRows: false));
        $this->assertSame(
            $eventCount,
            WorkflowTimelineEntry::query()->where('workflow_run_id', $run->id)->count(),
        );
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertPortableLocalActivityFailureUsesAvro(array $fixture): void
    {
        $this->clearWorkflowState();

        $terminal = $fixture['history'][count($fixture['history']) - 1]['payload'];
        $expectedException = $terminal['activity']['exception'];
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $stub = WorkflowStub::make(
            $fixture['workflow']['type'],
            sprintf('regression-corpus-local-failure-%d', ++$this->workflowNumber),
        );
        $stub->start(...$fixture['workflow']['arguments']);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();
        $this->assertTrue($bridge->claimStatus($task->id, 'regression-corpus-local-failure')['claimed']);

        $completion = $bridge->complete($task->id, [[
            'type' => 'record_local_activity',
            'activity_type' => $terminal['activity_type'],
            'outcome' => 'failed',
            'message' => $terminal['message'],
            'attempts' => [[
                'attempt_number' => 1,
                'outcome' => 'failed',
                'message' => $terminal['message'],
            ]],
            'retry_policy' => [
                'max_attempts' => 1,
            ],
            'execution_mode' => 'local',
        ]]);

        $this->assertTrue($completion['completed']);
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->sole();
        $event = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ActivityFailed->value)
            ->sole();
        $this->assertSame($expectedException, $execution->exception);
        $this->assertSame($expectedException, $event->payload['activity']['exception']);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertLegacyParallelChildRawHistoryGap(array $fixture): void
    {
        $scheduledEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'ChildWorkflowScheduled',
        ));
        $completionEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'ChildRunCompleted',
        ));

        $this->assertSame([2, 3], array_column($scheduledEvents, 'sequence'));
        $this->assertSame([3, 4], array_column(array_column($scheduledEvents, 'payload'), 'sequence'));
        $this->assertSame([3, 3], array_column(
            array_column($scheduledEvents, 'payload'),
            'parallel_group_base_sequence',
        ));
        $this->assertSame([4, 3], array_column(array_column($completionEvents, 'payload'), 'sequence'));
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertStandaloneParallelChildBarrierFixture(array $fixture): void
    {
        $this->clearWorkflowState();

        $workflow = $fixture['workflow'];
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $stub = WorkflowStub::make(
            $workflow['type'],
            sprintf('regression-corpus-bridge-%d', ++$this->workflowNumber),
        );
        $stub->start(...$workflow['arguments']);

        /** @var WorkflowRun $parentRun */
        $parentRun = WorkflowRun::query()->findOrFail($stub->runId());
        /** @var WorkflowTask $parentTask */
        $parentTask = WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $claim = $bridge->claimStatus($parentTask->id, 'regression-corpus-parent-worker');
        $this->assertTrue($claim['claimed']);

        $initialHistory = $bridge->historyPayload($parentTask->id);
        $this->assertNotNull($initialHistory);

        $authored = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $parentRun->workflow_instance_id,
            $parentRun->id,
            $workflow['arguments'],
            $workflow['payload_codec'],
            $initialHistory['history_events'],
        )->step();
        $this->assertFalse($authored->completed);
        $this->assertSame(
            ['start_child_workflow', 'start_child_workflow'],
            array_column($authored->commands, 'type'),
        );

        $scheduledEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'ChildWorkflowScheduled',
        ));
        $this->assertCount(2, $scheduledEvents);

        $parallelKeys = array_flip([
            'parallel_group_id',
            'parallel_group_kind',
            'parallel_group_base_sequence',
            'parallel_group_size',
            'parallel_group_index',
            'parallel_group_path',
        ]);
        $this->assertSame([1, 2], array_column(array_column($scheduledEvents, 'payload'), 'sequence'));
        $this->assertEquals(
            array_map(
                static fn (array $event): array => array_intersect_key($event['payload'], $parallelKeys),
                $scheduledEvents,
            ),
            array_map(
                static fn (array $command): array => array_intersect_key($command, $parallelKeys),
                $authored->commands,
            ),
        );

        $scheduled = $bridge->complete($parentTask->id, $authored->commands);
        $this->assertTrue($scheduled['completed'], json_encode($scheduled, JSON_THROW_ON_ERROR));
        $this->assertCount(2, $scheduled['created_task_ids']);
        $this->assertSame(0, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::SideEffectRecorded->value)
            ->count());
        $this->assertSame([1, 2], WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildWorkflowScheduled->value)
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): mixed => $event->payload['sequence'] ?? null)
            ->all());

        $childTasks = WorkflowLink::query()
            ->where('parent_workflow_run_id', $parentRun->id)
            ->where('link_type', 'child_workflow')
            ->get()
            ->mapWithKeys(static fn (WorkflowLink $link): array => [
                $link->sequence => WorkflowTask::query()
                    ->where('workflow_run_id', $link->child_workflow_run_id)
                    ->where('task_type', TaskType::Workflow->value)
                    ->firstOrFail(),
            ]);
        $completionEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'ChildRunCompleted',
        ));
        $this->assertSame([2, 1], array_column(array_column($completionEvents, 'payload'), 'sequence'));

        $openParentTaskCount = static fn (): int => WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->count();

        foreach ($completionEvents as $index => $event) {
            $payload = $event['payload'];
            $sequence = $payload['sequence'];
            /** @var WorkflowTask $childTask */
            $childTask = $childTasks->get($sequence);
            $this->assertInstanceOf(WorkflowTask::class, $childTask);

            $childClaim = $bridge->claimStatus($childTask->id, "regression-corpus-child-{$sequence}");
            $this->assertTrue($childClaim['claimed']);

            $completion = $bridge->complete($childTask->id, [[
                'type' => 'complete_workflow',
                'result' => $payload['output'],
                'payload_codec' => $payload['payload_codec'],
            ]]);
            $this->assertTrue($completion['completed'], json_encode($completion, JSON_THROW_ON_ERROR));

            if ($index === 0) {
                $this->assertSame(0, $openParentTaskCount());
                continue;
            }

            $this->assertSame(1, $openParentTaskCount());
        }

        $firstPayload = $completionEvents[0]['payload'];
        /** @var WorkflowTask $firstChildTask */
        $firstChildTask = $childTasks->get($firstPayload['sequence']);
        $this->assertInstanceOf(WorkflowTask::class, $firstChildTask);
        $duplicate = $bridge->complete($firstChildTask->id, [[
            'type' => 'complete_workflow',
            'result' => $firstPayload['output'],
            'payload_codec' => $firstPayload['payload_codec'],
        ]]);

        $this->assertFalse($duplicate['completed']);
        $this->assertSame('task_not_leased', $duplicate['reason']);
        $this->assertSame(1, $openParentTaskCount());

        $this->assertSame(2, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)
            ->count());

        if ($fixture['id'] === 'parallel-child-group-stranded-parent-recovery') {
            $this->app->instance(HistoryProjectionRole::class, new DefaultHistoryProjectionRole());
            // Keep closed child histories, but reconstruct the parent's pre-fix lost-wake state.
            WorkflowTask::query()->where('workflow_run_id', $parentRun->id)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])->delete();
            WorkflowHistoryEvent::query()->where('workflow_run_id', $parentRun->id)
                ->where('event_type', HistoryEventType::ChildRunCompleted->value)->delete();
            $parentRun->refresh()
                ->forceFill([
                    'last_history_sequence' => $parentRun->historyEvents()
                        ->max('sequence'),
                ])->save();
            $projection = $this->app->make(HistoryProjectionRole::class);
            $this->assertSame('waiting_for_child', $projection->projectRun($parentRun->fresh())->liveness_state);
            DB::purge();
            DB::reconnect();
            $this->assertSame(1, TaskWatchdog::runPass(runIds: [$parentRun->id])['repaired_missing_tasks']);
            $this->assertSame(0, TaskWatchdog::runPass(runIds: [$parentRun->id])['repaired_missing_tasks']);
            $this->assertSame(1, $openParentTaskCount());
        }

        /** @var WorkflowTask $replacementTask */
        $replacementTask = WorkflowTask::query()
            ->where('workflow_run_id', $parentRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
        $replacementClaim = $bridge->claimStatus($replacementTask->id, 'regression-corpus-replacement-worker');
        $this->assertTrue($replacementClaim['claimed']);

        $replacementHistory = $bridge->historyPayload($replacementTask->id);
        $this->assertNotNull($replacementHistory);
        $coldReplay = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $parentRun->workflow_instance_id,
            $parentRun->id,
            $workflow['arguments'],
            $workflow['payload_codec'],
            $replacementHistory['history_events'],
        )->step();

        $this->assertTrue($coldReplay->completed);
        $this->assertSame(['complete_workflow'], array_column($coldReplay->commands, 'type'));
        $this->assertSame($fixture['expected']['result']['children'], $coldReplay->result['children'] ?? null);
        $this->assertSame($stub->workflowId(), $coldReplay->result['workflow_id'] ?? null);
        $this->assertSame($parentRun->id, $coldReplay->result['run_id'] ?? null);

        $finished = $bridge->complete($replacementTask->id, $coldReplay->commands);
        $this->assertTrue($finished['completed'], json_encode($finished, JSON_THROW_ON_ERROR));
        $this->assertSame('completed', $finished['run_status']);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertSignalResumedMixedGroupCommandSequenceFixture(array $fixture): void
    {
        $this->clearWorkflowState();

        $workflow = $fixture['workflow'];
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $stub = WorkflowStub::make(
            $workflow['type'],
            sprintf('regression-corpus-signal-resume-%d', ++$this->workflowNumber),
        );
        $stub->start(...$workflow['arguments']);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $claim = $bridge->claimStatus($task->id, 'regression-corpus-signal-resume-worker');
        $this->assertTrue($claim['claimed']);

        foreach ($fixture['history'] as $event) {
            if (is_array($event['payload']['parallel_group_path'] ?? null)) {
                continue;
            }

            WorkflowHistoryEvent::record(
                $run,
                HistoryEventType::from($event['event_type']),
                $event['payload'],
                $task,
            );
        }

        $parallelKeys = array_flip([
            'parallel_group_id',
            'parallel_group_kind',
            'parallel_group_base_sequence',
            'parallel_group_size',
            'parallel_group_index',
            'parallel_group_path',
        ]);
        $commands = [];
        foreach ($fixture['history'] as $event) {
            $payload = $event['payload'];
            $command = match ($event['event_type']) {
                'ActivityScheduled' => [
                    'type' => 'schedule_activity',
                    'activity_type' => $payload['activity_type'],
                    'arguments' => Serializer::serializeWithCodec($workflow['payload_codec'], ['Ada']),
                    'payload_codec' => $workflow['payload_codec'],
                ],
                'ChildWorkflowScheduled' => [
                    'type' => 'start_child_workflow',
                    'workflow_type' => $payload['child_workflow_type'],
                    'arguments' => Serializer::serializeWithCodec($workflow['payload_codec'], [0]),
                    'payload_codec' => $workflow['payload_codec'],
                ],
                'TimerScheduled' => [
                    'type' => 'start_timer',
                    'delay_seconds' => $payload['delay_seconds'],
                ],
                default => null,
            };

            if ($command === null || ! is_array($payload['parallel_group_path'] ?? null)) {
                continue;
            }

            $commands[] = [...$command, ...array_intersect_key($payload, $parallelKeys)];
        }

        $scheduled = $bridge->complete($task->id, $commands);

        $this->assertTrue($scheduled['completed'], json_encode($scheduled, JSON_THROW_ON_ERROR));
        $this->assertCount(3, $scheduled['created_task_ids']);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertDatetimeSearchProjectionRepairPreservesItsOriginal(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $payload = $fixture['history'][1]['payload'];
        $original = $payload['attributes']['SubmittedAt'];
        $attribute = new WorkflowSearchAttribute([
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'key' => 'SubmittedAt',
            'upserted_at_sequence' => $payload['sequence'],
        ]);
        $attribute->setTypedValue($original, WorkflowSearchAttribute::TYPE_DATETIME);
        $attribute->save();
        $connection = $run->getConnection();
        $connection->table('workflow_search_attributes')
            ->where('id', $attribute->id)
            ->update([
                'value_datetime' => (new DateTimeImmutable($original))->format('Y-m-d H:i:s.u'),
            ]);
        $history = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        $tasks = $connection->table('workflow_tasks')
            ->where('workflow_run_id', $run->id)
            ->get()
            ->all();
        $options = [
            'run' => $run->id,
            '--namespace' => $run->namespace,
            '--json' => true,
        ];

        $this->assertSame(0, Artisan::call('workflow:v2:repair-search-datetimes', $options));
        $preview = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $preview['would_repair']);
        $this->assertSame(0, $preview['repaired']);
        $this->assertSame(0, Artisan::call('workflow:v2:repair-search-datetimes', [
            ...$options,
            '--apply' => true,
        ]));
        $this->assertSame('2026-10-08T10:34:56.123456Z', $attribute->fresh() ->getValue()?->toISOString());
        $this->assertSame($history, $run->historyEvents()->orderBy('sequence')->get()->toArray());
        $tasksAfter = $connection->table('workflow_tasks')
            ->where('workflow_run_id', $run->id)
            ->get()
            ->all();
        $this->assertEquals($tasks, $tasksAfter);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertHistoryImportMetadataRoundTrips(array $fixture): void
    {
        $metadata = $fixture['history_import_metadata'];
        $run = $this->createRunFromFixture($fixture);

        foreach ($metadata['memo'] as $key => $value) {
            $memo = new WorkflowMemo([
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'key' => $key,
                'upserted_at_sequence' => $run->last_history_sequence,
                'inherited_from_parent' => false,
            ]);
            $memo->setValue($value);
            $memo->save();
        }

        foreach ($metadata['search_attributes'] as $key => $value) {
            $attribute = new WorkflowSearchAttribute([
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'key' => $key,
                'upserted_at_sequence' => $run->last_history_sequence,
                'inherited_from_parent' => false,
            ]);
            $attribute->setTypedValueWithInference($value);
            $attribute->save();
        }

        $bundle = HistoryExport::forRun($run->fresh());
        $runId = $bundle['workflow']['run_id'];
        $this->assertEquals($metadata['memo'], $bundle['workflow']['memo']);
        $this->assertEquals($metadata['search_attributes'], $bundle['workflow']['search_attributes']);

        $this->clearWorkflowState();
        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status']);
        $this->assertNotContains(
            'payload_codec.unsupported',
            array_column($report['eligibility']['errors'], 'rule'),
        );

        /** @var WorkflowRun $importedRun */
        $importedRun = WorkflowRun::query()->findOrFail($runId);
        $roundTrip = HistoryExport::forRun($importedRun->fresh());

        $this->assertEquals($metadata['memo'], $roundTrip['workflow']['memo']);
        $this->assertEquals($metadata['search_attributes'], $roundTrip['workflow']['search_attributes']);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertPortableLocalActivityAttemptIdentitySurvivesColdReload(array $fixture): void
    {
        $attemptsByActivity = [];
        $workerAttemptId = null;

        foreach ($fixture['history'] as $event) {
            if (($event['event_type'] ?? null) !== HistoryEventType::ActivityStarted->value) {
                continue;
            }

            $payload = $event['payload'];
            $activityExecutionId = $payload['activity_execution_id'] ?? null;
            $activityAttemptId = $payload['activity_attempt_id'] ?? null;
            $reportedAttemptId = $payload['worker_attempt_id'] ?? null;

            $this->assertIsString($activityExecutionId);
            $this->assertIsString($activityAttemptId);
            $this->assertIsString($reportedAttemptId);
            $this->assertTrue(Ulid::isValid($activityAttemptId));
            $this->assertSame(255, strlen($reportedAttemptId));

            $workerAttemptId ??= $reportedAttemptId;
            $this->assertSame($workerAttemptId, $reportedAttemptId);
            $attemptsByActivity[$activityExecutionId] = $activityAttemptId;
        }

        $this->assertIsString($workerAttemptId);
        $this->assertCount(2, $attemptsByActivity);
        $this->assertCount(2, array_unique(array_values($attemptsByActivity)));

        $run = $this->createRunFromFixture($fixture);
        $this->assertPortableOperatorActivityIdentities($run, $attemptsByActivity, $workerAttemptId);

        $bundle = HistoryExport::forRun($run->fresh());
        $this->assertPortableExportActivityIdentities($bundle, $attemptsByActivity, $workerAttemptId);

        $runId = $bundle['workflow']['run_id'];
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);
        $this->assertSame('imported', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertSame(2, $report['rows']['activity_executions']);
        $this->assertSame(2, $report['rows']['activity_attempts']);

        /** @var WorkflowRun $importedRun */
        $importedRun = WorkflowRun::query()->findOrFail($runId);
        $this->assertPortableStoredActivityIdentities($importedRun, $attemptsByActivity, $workerAttemptId);
        $this->assertPortableOperatorActivityIdentities($importedRun, $attemptsByActivity, $workerAttemptId);

        $roundTrip = HistoryExport::forRun($importedRun->fresh());
        $this->assertPortableExportActivityIdentities($roundTrip, $attemptsByActivity, $workerAttemptId);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertPortableLocalActivityMixedWorkerHeartbeatReplay(array $fixture): void
    {
        $expectedWorkerAttemptIds = ['worker-a-attempt-1', 'worker-b-attempt-1'];
        $expectedHeartbeats = ['2026-08-28T11:59:57.500000Z', '2026-08-28T11:59:58.500000Z'];
        $run = $this->createRunFromFixture($fixture);
        $activity = RunActivityView::activitiesForRun($run->fresh())[0];

        $this->assertSame('worker-b-attempt-1', $activity['worker_attempt_id']);
        $this->assertSame($expectedWorkerAttemptIds, array_column($activity['attempts'], 'worker_attempt_id'));
        $this->assertSame($expectedHeartbeats, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($activity['attempts'], 'last_heartbeat_at'),
        ));

        $bundle = HistoryExport::forRun($run->fresh());
        $exportedActivity = $bundle['activities'][0];
        $this->assertSame('worker-b-attempt-1', $exportedActivity['current_worker_attempt_id']);
        $this->assertSame($expectedWorkerAttemptIds, array_column(
            $exportedActivity['attempts'],
            'worker_attempt_id',
        ));
        $this->assertSame($expectedHeartbeats, array_column($exportedActivity['attempts'], 'last_heartbeat_at'));

        $replayed = (new WorkflowReplayer())->runFromHistoryExport($bundle);
        $replayedActivity = RunActivityView::activitiesForRun($replayed)[0];
        $this->assertSame($expectedWorkerAttemptIds, array_column(
            $replayedActivity['attempts'],
            'worker_attempt_id',
        ));
        $this->assertSame($expectedHeartbeats, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($replayedActivity['attempts'], 'last_heartbeat_at'),
        ));

        $runId = $bundle['workflow']['run_id'];
        $this->clearWorkflowState();
        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $report['rows']['activity_executions']);
        $this->assertSame(2, $report['rows']['activity_attempts']);

        $importedAttempts = ActivityAttempt::query()
            ->where('workflow_run_id', $runId)
            ->orderBy('attempt_number')
            ->get();
        $this->assertSame($expectedWorkerAttemptIds, $importedAttempts->pluck('worker_attempt_id')->all());
        $this->assertSame($expectedHeartbeats, $importedAttempts->pluck('last_heartbeat_at')
            ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
            ->all());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertPortableLocalActivityAttemptTimelineReplay(array $fixture): void
    {
        $expectedWorkerAttemptIds = ['worker-a-attempt-1', 'worker-b-attempt-1'];
        $expectedStartedAt = ['2026-08-28T11:59:53.000000Z', '2026-08-28T11:59:58.000000Z'];
        $expectedHeartbeats = ['2026-08-28T11:59:54.500000Z', '2026-08-28T11:59:58.500000Z'];
        $expectedClosedAt = ['2026-08-28T11:59:57.000000Z', '2026-08-28T12:00:00.000000Z'];
        $attemptEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => in_array($event['event_type'], [
                HistoryEventType::ActivityStarted->value,
                HistoryEventType::ActivityHeartbeatRecorded->value,
            ], true),
        ));
        $this->assertSame(['running', 'running', 'running', 'running'], array_map(
            static fn (array $event): mixed => $event['payload']['activity']['status'] ?? null,
            $attemptEvents,
        ));
        $this->assertSame(['running', 'running', 'running', 'running'], array_map(
            static fn (array $event): mixed => $event['payload']['activity_attempt']['status'] ?? null,
            $attemptEvents,
        ));

        $run = $this->createRunFromFixture($fixture);
        $activity = RunActivityView::activitiesForRun($run->fresh())[0];

        $this->assertSame('worker-b-attempt-1', $activity['worker_attempt_id']);
        $this->assertSame($expectedHeartbeats[1], $activity['last_heartbeat_at']);
        $this->assertSame($expectedWorkerAttemptIds, array_column($activity['attempts'], 'worker_attempt_id'));
        $this->assertSame($expectedStartedAt, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($activity['attempts'], 'started_at'),
        ));
        $this->assertSame($expectedHeartbeats, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($activity['attempts'], 'last_heartbeat_at'),
        ));
        $this->assertSame($expectedClosedAt, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($activity['attempts'], 'closed_at'),
        ));

        $bundle = HistoryExport::forRun($run->fresh());
        $exportedActivity = $bundle['activities'][0];
        $this->assertSame('worker-b-attempt-1', $exportedActivity['current_worker_attempt_id']);
        $this->assertSame($expectedWorkerAttemptIds, array_column(
            $exportedActivity['attempts'],
            'worker_attempt_id',
        ));
        $this->assertSame($expectedStartedAt, array_column($exportedActivity['attempts'], 'started_at'));
        $this->assertSame($expectedHeartbeats, array_column($exportedActivity['attempts'], 'last_heartbeat_at'));
        $this->assertSame($expectedClosedAt, array_column($exportedActivity['attempts'], 'closed_at'));

        $replayed = (new WorkflowReplayer())->runFromHistoryExport($bundle);
        $replayedActivity = RunActivityView::activitiesForRun($replayed)[0];
        $this->assertSame($expectedWorkerAttemptIds, array_column(
            $replayedActivity['attempts'],
            'worker_attempt_id',
        ));
        $this->assertSame($expectedStartedAt, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($replayedActivity['attempts'], 'started_at'),
        ));
        $this->assertSame($expectedHeartbeats, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($replayedActivity['attempts'], 'last_heartbeat_at'),
        ));
        $this->assertSame($expectedClosedAt, array_map(
            static fn (Carbon $timestamp): string => $timestamp->toJSON(),
            array_column($replayedActivity['attempts'], 'closed_at'),
        ));

        $runId = $bundle['workflow']['run_id'];
        $this->clearWorkflowState();
        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $report['rows']['activity_executions']);
        $this->assertSame(2, $report['rows']['activity_attempts']);

        $importedExecution = ActivityExecution::query()
            ->where('workflow_run_id', $runId)
            ->sole();
        $importedAttempts = ActivityAttempt::query()
            ->where('workflow_run_id', $runId)
            ->orderBy('attempt_number')
            ->get();
        $this->assertSame($expectedStartedAt[0], $importedExecution->started_at?->toJSON());
        $this->assertSame($expectedHeartbeats[1], $importedExecution->last_heartbeat_at?->toJSON());
        $this->assertSame($expectedWorkerAttemptIds, $importedAttempts->pluck('worker_attempt_id')->all());
        $this->assertSame($expectedStartedAt, $importedAttempts->pluck('started_at')
            ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
            ->all());
        $this->assertSame($expectedHeartbeats, $importedAttempts->pluck('last_heartbeat_at')
            ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
            ->all());
        $this->assertSame($expectedClosedAt, $importedAttempts->pluck('closed_at')
            ->map(static fn (Carbon $timestamp): string => $timestamp->toJSON())
            ->all());
    }

    /**
     * The longest local activity timings a worker may report record exactly
     * the attempt walk this fixture replays, and one past any of them is
     * refused before anything is written.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertLocalActivityTimingCapsBoundTheRecordedWalk(array $fixture): void
    {
        $report = $fixture['local_activity_report'];
        $expected = [];
        foreach ($fixture['history'] as $event) {
            $attempt = $event['payload']['activity_attempt'] ?? null;
            if (is_array($attempt)) {
                $expected[$attempt['attempt_number']] = [
                    $attempt['started_at'] ?? null,
                    $attempt['last_heartbeat_at'] ?? null,
                    $attempt['closed_at'] ?? null,
                ];
            }
        }
        ksort($expected);
        $command = static fn (array $attempts): array => [
            'type' => 'record_local_activity',
            'activity_type' => TestGreetingActivity::class,
            'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
            'result' => Serializer::serializeWithCodec('avro', 'Hello, Ada!'),
            'payload_codec' => 'avro',
            'outcome' => 'completed',
            'attempts' => $attempts,
            'retry_policy' => [
                'max_attempts' => count($attempts),
            ],
            'execution_mode' => 'local',
        ];
        $bridge = $this->app->make(WorkflowTaskBridge::class);

        Carbon::setTestNow($report['completed_at']);

        try {
            [$run, $task] = $this->leasedLocalActivityRun();
            $accepted = $bridge->complete($task->id, [$command($report['attempts'])]);
            $this->assertTrue($accepted['completed'] ?? false, json_encode($accepted, JSON_THROW_ON_ERROR));
            $recorded = [];
            $attempts = ActivityAttempt::query()
                ->where('workflow_run_id', $run->id)
                ->orderBy('attempt_number')
                ->get();
            foreach ($attempts as $attempt) {
                $recorded[$attempt->attempt_number] = [
                    $attempt->started_at?->toJSON(),
                    $attempt->last_heartbeat_at?->toJSON(),
                    $attempt->closed_at?->toJSON(),
                ];
            }
            $this->assertSame($expected, $recorded);

            foreach ($report['one_over'] as $case) {
                $over = $command($report['attempts']);
                data_set($over, $case['field'], $case['value']);
                $errors = [];
                try {
                    WorkflowCommandNormalizer::normalize([$over]);
                } catch (ValidationException $refusal) {
                    $errors = $refusal->errors();
                }
                $this->assertSame(
                    ["commands.0.{$case['field']}"],
                    array_keys($errors),
                    "{$case['field']} one past its cap must be refused by that field alone."
                );

                [$run, $task] = $this->leasedLocalActivityRun();
                $refused = $bridge->complete($task->id, [$over]);

                $this->assertFalse($refused['completed'] ?? true, "{$case['field']} one past its cap was accepted.");
                $this->assertSame(0, ActivityAttempt::query()->where('workflow_run_id', $run->id)->count());
                $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * @return array{WorkflowRun, WorkflowTask}
     */
    private function leasedLocalActivityRun(): array
    {
        $instance = WorkflowInstance::query()->create([
            'workflow_class' => TestLocalActivityWorkflow::class,
            'workflow_type' => TestLocalActivityWorkflow::class,
            'run_count' => 1,
            'started_at' => now()
                ->subMinute(),
        ]);
        $run = WorkflowRun::query()->create([
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => TestLocalActivityWorkflow::class,
            'workflow_type' => TestLocalActivityWorkflow::class,
            'status' => RunStatus::Waiting,
            'arguments' => Serializer::serializeWithCodec('avro', ['Ada']),
            'payload_codec' => 'avro',
            'connection' => 'database',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'started_at' => now()
                ->subMinute(),
        ]);
        $instance->forceFill([
            'current_run_id' => $run->id,
        ])->save();
        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'task_type' => TaskType::Workflow,
            'status' => TaskStatus::Leased,
            'attempt_count' => 1,
            'payload' => [],
            'connection' => 'database',
            'queue' => 'default',
            'compatibility' => 'build-a',
            'lease_owner' => 'timing-caps-worker',
            'lease_expires_at' => now()
                ->addMinutes(5),
        ]);

        return [$run, $task];
    }

    /**
     * @param array<string, string> $attemptsByActivity
     */
    private function assertPortableStoredActivityIdentities(
        WorkflowRun $run,
        array $attemptsByActivity,
        string $workerAttemptId,
    ): void {
        $executions = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->get()
            ->keyBy('id');
        $attempts = ActivityAttempt::query()
            ->where('workflow_run_id', $run->id)
            ->get()
            ->keyBy('activity_execution_id');

        $this->assertCount(2, $executions);
        $this->assertCount(2, $attempts);

        foreach ($attemptsByActivity as $activityExecutionId => $activityAttemptId) {
            /** @var ActivityExecution $execution */
            $execution = $executions->get($activityExecutionId);
            /** @var ActivityAttempt $attempt */
            $attempt = $attempts->get($activityExecutionId);

            $this->assertInstanceOf(ActivityExecution::class, $execution);
            $this->assertInstanceOf(ActivityAttempt::class, $attempt);
            $this->assertSame($activityAttemptId, $execution->current_attempt_id);
            $this->assertSame($activityAttemptId, $attempt->id);
            $this->assertSame($workerAttemptId, $attempt->worker_attempt_id);
            $this->assertTrue(Ulid::isValid($execution->current_attempt_id));
        }
    }

    /**
     * @param array<string, string> $attemptsByActivity
     */
    private function assertPortableOperatorActivityIdentities(
        WorkflowRun $run,
        array $attemptsByActivity,
        string $workerAttemptId,
    ): void {
        $activities = RunActivityView::activitiesForRun($run->fresh());
        $this->assertCount(2, $activities);

        foreach ($activities as $activity) {
            $activityExecutionId = $activity['id'] ?? null;
            $this->assertIsString($activityExecutionId);
            $this->assertArrayHasKey($activityExecutionId, $attemptsByActivity);

            $activityAttemptId = $attemptsByActivity[$activityExecutionId];
            $this->assertSame($activityAttemptId, $activity['attempt_id']);
            $this->assertSame($workerAttemptId, $activity['worker_attempt_id']);
            $this->assertTrue(Ulid::isValid($activity['attempt_id']));
            $this->assertCount(1, $activity['attempts']);
            $this->assertSame($activityAttemptId, $activity['attempts'][0]['id']);
            $this->assertSame($workerAttemptId, $activity['attempts'][0]['worker_attempt_id']);
        }
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, string> $attemptsByActivity
     */
    private function assertPortableExportActivityIdentities(
        array $bundle,
        array $attemptsByActivity,
        string $workerAttemptId,
    ): void {
        $activities = $bundle['activities'] ?? null;
        $this->assertIsArray($activities);
        $this->assertCount(2, $activities);

        foreach ($activities as $activity) {
            $activityExecutionId = $activity['id'] ?? null;
            $this->assertIsString($activityExecutionId);
            $this->assertArrayHasKey($activityExecutionId, $attemptsByActivity);

            $activityAttemptId = $attemptsByActivity[$activityExecutionId];
            $this->assertSame($activityAttemptId, $activity['current_attempt_id']);
            $this->assertSame($workerAttemptId, $activity['current_worker_attempt_id']);
            $this->assertTrue(Ulid::isValid($activity['current_attempt_id']));
            $this->assertCount(1, $activity['attempts']);
            $this->assertSame($activityAttemptId, $activity['attempts'][0]['id']);
            $this->assertSame($workerAttemptId, $activity['attempts'][0]['worker_attempt_id']);
        }

        $attemptEventsByActivity = [];
        foreach ($bundle['history_events'] as $event) {
            if (! in_array($event['type'] ?? null, [
                HistoryEventType::ActivityStarted->value,
                HistoryEventType::ActivityCompleted->value,
            ], true)) {
                continue;
            }

            $payload = $event['payload'];
            $activityExecutionId = $payload['activity_execution_id'] ?? null;
            $this->assertIsString($activityExecutionId);
            $this->assertArrayHasKey($activityExecutionId, $attemptsByActivity);
            $this->assertSame($attemptsByActivity[$activityExecutionId], $payload['activity_attempt_id']);
            $this->assertSame($workerAttemptId, $payload['worker_attempt_id']);
            $attemptEventsByActivity[$activityExecutionId][] = $event['type'];
        }

        foreach (array_keys($attemptsByActivity) as $activityExecutionId) {
            $this->assertSame([
                HistoryEventType::ActivityStarted->value,
                HistoryEventType::ActivityCompleted->value,
            ], $attemptEventsByActivity[$activityExecutionId] ?? []);
        }
    }

    private function assertEmbeddedLocalRetryQueuesItsOriginalTask(array $fixture): void
    {
        $this->clearWorkflowState();
        $previousQueue = Queue::getFacadeRoot();
        $keys = [
            'queue.default',
            'queue.connections.database',
            'workflows.v2.queue',
            'workflows.v2.task_dispatch_mode',
        ];
        $previous = array_combine($keys, array_map(static fn (string $key): mixed => config($key), $keys));
        config([
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'table' => 'jobs',
                'queue' => 'corpus-local-retry',
                'retry_after' => 90,
            ],
            'workflows.v2.queue' => 'corpus-local-retry',
            'workflows.v2.task_dispatch_mode' => 'queue',
        ]);
        $this->app->forgetInstance('queue');
        Queue::swap($this->app->make('queue'));
        $activityClass = \Tests\Fixtures\V2\TestGreetingActivity::class;
        $this->app->bind($activityClass, static fn (): object => new class() extends Activity {
            public int $tries = 2;

            public function backoff(): int
            {
                return 0;
            }

            public function handle(string $name): string
            {
                if ($name === 'Retry' && $this->attemptCount() === 1) {
                    throw new \RuntimeException('A real local callback failure.');
                }

                return "Hello, {$name}!";
            }
        });
        try {
            $stub = WorkflowStub::make($fixture['workflow']['type'], 'corpus-local-retry');
            $stub->start(...[...$fixture['workflow']['arguments'], new StartOptions(
                executionTimeoutSeconds: 30,
                runTimeoutSeconds: 20,
            )]);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            $deadlines = [$run->getRawOriginal('execution_deadline_at'), $run->getRawOriginal('run_deadline_at')];
            $work = static fn (): int => Artisan::call('queue:work', [
                'connection' => 'database',
                '--queue' => 'corpus-local-retry',
                '--once' => true,
                '--tries' => 1,
            ]);
            $this->assertSame(0, $work());
            $retry = $run->historyEvents()
                ->where('event_type', HistoryEventType::ActivityRetryScheduled)->sole();
            $this->assertSame(1, DB::table('jobs')->where('queue', 'corpus-local-retry')->count());
            $this->assertNotNull(
                WorkflowTask::query()->findOrFail($retry->payload['retry_task_id'])->last_dispatched_at
            );
            $this->assertSame(0, $work());
            $this->assertSame($fixture['expected']['result'], $stub->refresh()->output());
            $this->assertSame('completed', $run->fresh()->status->value);
            $this->assertSame($deadlines, [
                $run->fresh()
                    ->getRawOriginal('execution_deadline_at'), $run->fresh()
                    ->getRawOriginal('run_deadline_at'),
            ]);
            $this->assertSame(3, ActivityAttempt::query()->count());
            $this->assertSame(2, ActivityExecution::query()->count());
            $this->assertSame(0, (int) WorkflowTask::query()->sum('repair_count'));
            $this->assertSame(0, DB::table('jobs')->where('queue', 'corpus-local-retry')->count());
        } finally {
            $this->app->offsetUnset($activityClass);
            Queue::swap($previousQueue);
            config($previous);
            DB::table('jobs')->where('queue', 'corpus-local-retry')->delete();
        }
    }

    private function clearWorkflowState(): void
    {
        foreach ([
            'workflow_service_call_dispatches',
            'workflow_service_calls',
            'workflow_service_operations',
            'workflow_services',
            'workflow_service_endpoints',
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

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertLegacyVersionSharesTheRecordedStepPosition(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $started = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->firstOrFail();
        $payload = $started->payload;
        unset($payload['workflow_definition_fingerprint']);
        $started->forceFill([
            'payload' => $payload,
        ])->save();
        $bundle = HistoryExport::forRun($run->fresh());
        $before = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->get()->toArray();
        TestQueryReplayGuardActivity::$executions = 0;

        $this->assertSame(
            $fixture['expected']['result'],
            (new QueryStateReplayer())->query($run->fresh(), 'currentState'),
        );
        $this->assertSame(ReplayDiff::STATUS_REPLAYED, (new ReplayDiff())->diffExport($bundle)['status']);
        $this->assertSame(
            $before,
            WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->get()->toArray(),
        );

        $this->runReadyWorkflowTask($run);
        $workflow = WorkflowStub::loadRun($run->id);
        $this->assertTrue($workflow->completed());
        $this->assertSame($fixture['expected']['result'], $workflow->output());
        $this->assertSame(0, TestQueryReplayGuardActivity::$executions);
        $this->assertFalse(WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::VersionMarkerRecorded->value)
            ->exists());
    }

    /**
     * The run recorded token fingerprints with a build of its workflow that had
     * different comments. Query replay and the executor both keep matching its
     * condition wait and take the current branch for the missing patch marker.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertCommentOnlyEditKeepsTheRecordedDefinition(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $before = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->get()->toArray();

        $this->assertSame(
            $fixture['expected']['result'],
            (new QueryStateReplayer())->query($run->fresh(), 'currentState'),
        );
        $this->assertSame(
            $before,
            WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)->get()->toArray(),
        );

        $this->runReadyWorkflowTask($run);
        $workflow = WorkflowStub::loadRun($run->id);
        $this->assertTrue($workflow->completed(), (string) $run->fresh()->closed_reason);
        $this->assertSame($fixture['expected']['result'], $workflow->output());
        $marker = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::VersionMarkerRecorded->value)
            ->sole();
        $this->assertSame('comment-only-fingerprint', $marker->payload['change_id'] ?? null);
        $this->assertSame(1, $marker->payload['version'] ?? null);
        $this->assertSame(1, WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->count());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertParallelChildParentResolutionAuthority(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        foreach (array_slice($fixture['history'], 1) as $event) {
            $payload = $event['payload'];
            $instance = WorkflowInstance::query()->create([
                'id' => $payload['child_workflow_instance_id'],
                'workflow_class' => TestTimerWorkflow::class,
                'workflow_type' => TestTimerWorkflow::class,
                'run_count' => 1,
            ]);
            $child = WorkflowRun::query()->create([
                'id' => $payload['child_workflow_run_id'],
                'workflow_instance_id' => $instance->id,
                'run_number' => 1,
                'workflow_class' => TestTimerWorkflow::class,
                'workflow_type' => TestTimerWorkflow::class,
                'status' => RunStatus::Completed->value,
                'closed_reason' => 'completed',
                'closed_at' => now(),
                'payload_codec' => $run->payload_codec,
                'output_payload_codec' => $run->payload_codec,
                'output' => Serializer::serializeWithCodec($run->payload_codec, 'uncommitted-child-output'),
                'connection' => 'database',
                'queue' => 'default',
            ]);
            $instance->forceFill([
                'current_run_id' => $child->id,
            ])->save();
        }
        $before = WorkflowRun::query()->orderBy('id')->get()->toArray();
        $history = WorkflowHistoryEvent::query()->orderBy('id')->get()->toArray();
        foreach ([1, 2] as $repetition) {
            $this->assertSame(
                [
                    'stage' => 'waiting-for-children',
                    'value' => null,
                    'failure' => null,
                ],
                (new QueryStateReplayer())->query($run->fresh(), 'currentState'),
            );
            $this->assertSame($before, WorkflowRun::query()->orderBy('id')->get()->toArray());
            $this->assertSame($history, WorkflowHistoryEvent::query()->orderBy('id')->get()->toArray());
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertRetainedChildReservationReplaysWithoutNewOwnership(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $history = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        $ownership = [
            DB::table('workflow_compensation_scopes')->count(),
            DB::table('workflow_compensation_obligations')->count(),
            DB::table('workflow_compensation_children')->count(),
            WorkflowInstance::query()->count(),
            ActivityExecution::query()->count(),
            ActivityAttempt::query()->count(),
        ];
        $workflow = (new QueryStateReplayer())->replay($run->fresh(['historyEvents']));
        $this->assertInstanceOf(\Tests\Fixtures\V2\TestReservedScopeReplayWorkflow::class, $workflow);
        $this->assertSame($fixture['expected']['result'], $workflow->reservation);
        $this->assertSame($history, $run->historyEvents()->orderBy('sequence')->get()->toArray());
        $this->runReadyWorkflowTask($run);
        $this->assertSame(RunStatus::Completed, $run->fresh()->status);
        $this->assertSame($fixture['expected']['result'], WorkflowStub::loadRun($run->id)->output());
        $this->assertSame(
            $history,
            $run->historyEvents()
                ->orderBy('sequence')
                ->limit(count($history))
                ->get()
                ->toArray()
        );
        $this->assertSame($ownership, [
            DB::table('workflow_compensation_scopes')->count(),
            DB::table('workflow_compensation_obligations')->count(),
            DB::table('workflow_compensation_children')->count(),
            WorkflowInstance::query()->count(),
            ActivityExecution::query()->count(),
            ActivityAttempt::query()->count(),
        ]);
    }

    private function executeColdReplayFixture(array $fixture): void
    {
        $workflow = $fixture['workflow'];
        $workflowClass = $workflow['type'];

        $this->assertIsString($workflowClass);
        $this->assertTrue(
            is_a($workflowClass, Workflow::class, true),
            sprintf('Replay fixture workflow [%s] must be an autoloadable V2 workflow.', $workflowClass),
        );

        if (isset($fixture['expected_failure'])) {
            $this->assertReplayFailure(
                static fn (): WorkflowStep => WorkflowFiberRunner::forClass(
                    $workflowClass,
                    'regression-corpus-' . $fixture['id'],
                    'regression-corpus-run-' . $fixture['id'],
                    $workflow['arguments'],
                    $workflow['payload_codec'],
                    $fixture['history'],
                )->step(),
                $fixture,
                'WorkflowFiberRunner',
            );

            return;
        }

        $runner = WorkflowFiberRunner::forClass(
            $workflowClass,
            'regression-corpus-' . $fixture['id'],
            'regression-corpus-run-' . $fixture['id'],
            $workflow['arguments'],
            $workflow['payload_codec'],
            $fixture['history'] ?? [],
            // Only a fixture that carries the task's replay_clock passes it.
            ...(isset($fixture['worker_task']['replay_clock'])
                ? [
                    'replayClock' => $fixture['worker_task']['replay_clock'],
                ]
                : []),
        );
        $step = $runner->step();

        if (isset($fixture['command_sequence'])) {
            foreach ($fixture['command_sequence'] as $index => $expectedStep) {
                $this->assertStepMatches($expectedStep, $step, "{$fixture['id']} command step {$index}");

                if ($index < count($fixture['command_sequence']) - 1) {
                    $step = $runner->step($expectedStep['resume_with']);
                }
            }
        }

        $this->assertStepMatches($fixture['expected'], $step, "{$fixture['id']} final outcome");
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertServiceGroupedConditionPhysicalReopen(array $fixture): void
    {
        $this->clearWorkflowState();
        $workflow = $fixture['workflow'];
        $stub = WorkflowStub::make(
            $workflow['type'],
            sprintf('regression-corpus-condition-reopen-%d', ++$this->workflowNumber),
        );
        $stub->start(...$workflow['arguments']);
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $runner = WorkflowFiberRunner::forClass(
            $workflow['type'],
            $stub->id(),
            $run->id,
            $workflow['arguments'],
            $workflow['payload_codec'],
        );
        $commands = $runner->step()
->commands;
        foreach ($commands as &$command) {
            if ($command['type'] === 'open_condition_wait') {
                // Service Workers supply the authored identity across physical
                // reopens, as in the published Rust reproduction for #601.
                $command['condition_wait_occurrence_id'] = 'rust:condition-wait:0';
            }
        }
        unset($command);
        $condition = collect($commands)
            ->firstWhere('type', 'open_condition_wait');
        $this->assertIsArray($condition);

        for ($wake = 0; $wake < 3; ++$wake) {
            $task = WorkflowTask::query()
                ->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)
                ->firstOrFail();
            $this->assertTrue($bridge->claimStatus($task->id, 'corpus-condition-worker')['claimed']);
            $outcome = $bridge->complete($task->id, $wake === 0 ? $commands : [$condition]);
            $this->assertTrue($outcome['completed'], json_encode($outcome, JSON_THROW_ON_ERROR));
            $this->assertSame('waiting', $outcome['run_status']);
            $opens = WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
                ->orderBy('sequence')
                ->get();
            $this->assertCount($wake + 1, $opens);
            $this->assertSame(
                [$condition['condition_wait_occurrence_id']],
                $opens->pluck('payload.condition_wait_occurrence_id')
                    ->unique()
                    ->values()
                    ->all(),
            );
            if ($wake < 2) {
                $this->assertTrue($stub->signal('vote', 'insufficient')->accepted());
            }
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertSignalAppliedEnvelopeColdReplay(array $fixture): void
    {
        $this->clearWorkflowState();
        $run = $this->createRunFromFixture($fixture);

        $this->runReadyWorkflowTask($run);

        $this->assertSame('completed', $run->fresh()->status->value);
        $this->assertSame($fixture['expected']['result'], $run->fresh()->workflowOutput());
    }

    private function assertBufferedSignalCommittedWaitReconciliation(array $fixture): void
    {
        $this->clearWorkflowState();
        $prefix = $fixture;
        $prefix['history'] = array_values(
            array_filter(
                $fixture['history'],
                static fn (array $event): bool => $event['event_type'] !== 'SignalApplied'
            )
        );
        $run = $this->createRunFromFixture($prefix);
        $received = $fixture['history'][1]['payload'];
        $expectedApplied = $fixture['history'][3]['payload'];
        $instance = WorkflowInstance::query()->findOrFail($run->workflow_instance_id);
        $command = WorkflowCommand::record($instance, $run, [
            'command_type' => 'signal',
            'target_scope' => 'run',
            'status' => 'accepted',
            'outcome' => 'signal_received',
            'payload_codec' => 'avro',
            'payload' => Serializer::serializeWithCodec('avro', [
                'name' => 'append',
                'arguments' => ['first'],
            ]),
            'accepted_at' => now(),
        ]);
        $signal = WorkflowSignal::query()->create([
            'id' => $received['signal_id'],
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'target_scope' => 'run',
            'signal_name' => $received['signal_name'],
            'signal_wait_id' => $received['signal_wait_id'],
            'status' => 'received',
            'outcome' => 'signal_received',
            'payload_codec' => 'avro',
            'arguments' => $received['arguments'],
            'command_sequence' => $command->command_sequence,
            'received_at' => now(),
        ]);
        $task = WorkflowTask::query()->where('workflow_run_id', $run->id)->sole();
        $task->forceFill([
            'payload' => WorkflowTaskPayload::forSignal($signal),
        ])->save();
        $bridge = $this->app->make(WorkflowTaskBridge::class);
        $this->assertTrue($bridge->claimStatus($task->id, 'buffered-signal-worker')['claimed']);
        $this->assertTrue($bridge->complete($task->id, [])['completed']);

        $applied = WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalApplied->value)->sole();
        $this->assertSame($received['signal_id'], $applied->payload['signal_id']);
        $this->assertSame($expectedApplied['signal_wait_id'], $applied->payload['signal_wait_id']);
        $this->assertSame($expectedApplied['sequence'], $applied->payload['sequence']);
        $this->assertSame($expectedApplied['signal_wait_id'], $signal->fresh()->signal_wait_id);
        $cold = WorkflowFiberRunner::forClass(
            $fixture['workflow']['type'],
            $instance->id,
            $run->id,
            $fixture['workflow']['arguments'],
            'avro',
            HistoryExport::forRun($run->fresh())['history_events']
        )->step();
        $this->assertTrue($cold->completed);
        $this->assertSame($fixture['expected']['result'], $cold->result);
    }

    /**
     * The fixture's committed prefix replays without logging; each workflow
     * task logs only the code past its committed history (#227).
     *
     * @param array<string, mixed> $fixture
     */
    private function assertReplayAwareLoggerSkipsTheCommittedPrefix(array $fixture): void
    {
        $logged = [];
        $listener = static function (\Illuminate\Log\Events\MessageLogged $event) use (&$logged): void {
            if (str_starts_with($event->message, 'logged steps')) {
                $logged[] = $event->message;
            }
        };
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, $listener);

        $stub = WorkflowStub::make($fixture['workflow']['type'], 'regression-corpus-' . $fixture['id']);
        $stub->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($stub->runId());

        $this->runReadyWorkflowTask($run);
        $this->assertSame(['logged steps started'], $logged);

        $this->runReadyTaskOfType($run->id, TaskType::Activity);
        $this->runReadyWorkflowTask($run);
        $this->assertSame(['logged steps started', 'logged steps first done'], $logged);

        // The task replayed exactly the fixture's committed prefix before
        // scheduling the second activity, as the cold replay above did.
        $completed = $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityCompleted->value)
            ->orderBy('sequence')
            ->first();
        $this->assertSame(1, $completed?->payload['sequence'] ?? null);
        $this->assertSame(2, ActivityExecution::query()->where('workflow_run_id', $run->id)->count());

        $this->runReadyTaskOfType($run->id, TaskType::Activity);
        $this->runReadyWorkflowTask($run);
        $this->assertSame(
            ['logged steps started', 'logged steps first done', 'logged steps second done'],
            $logged,
        );
        $this->assertSame(['Hello, first!', 'Hello, second!'], $stub->refresh()->output());

        // A cold replay of the closed run, and the offline replayer, stay quiet.
        (new WorkflowReplayer())->replay($run->fresh(['historyEvents']));
        $this->assertCount(3, $logged);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fixtures(): array
    {
        $paths = glob(self::FIXTURE_DIR . '/*.json') ?: [];
        sort($paths);

        return array_map(
            static fn (string $path): array => json_decode(
                (string) file_get_contents($path),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
            $paths,
        );
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertLaterSignalBelongsToItsCurrentSelection(array $fixture): void
    {
        $scenario = $fixture['signal_occurrences'];
        $stub = WorkflowStub::make($fixture['workflow']['type']);
        $stub->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $this->runReadyWorkflowTask($run);
        $stub->withRequestId('first-selection')
            ->signal($scenario['first']);
        $this->runReadyWorkflowTask($run);
        $prefix = $run->historyEvents()
            ->orderBy('sequence')
            ->get();
        $wait = $prefix->filter(static fn (WorkflowHistoryEvent $event): bool =>
            $event->event_type === HistoryEventType::SignalWaitOpened && $event->payload['signal_name'] === $scenario['second'])->last();
        $this->assertInstanceOf(WorkflowHistoryEvent::class, $wait);
        $original = $prefix->map(static fn (WorkflowHistoryEvent $event): array => $event->getRawOriginal())
            ->all();
        $stub->withRequestId('second-selection')
            ->signal($scenario['second']);
        $this->runReadyWorkflowTask($run);
        $this->assertSame(
            RunStatus::Completed,
            $run->fresh()
->status,
            'A cancelled selection must not consume a later signal.'
        );
        $this->assertSame([$scenario['first'], $scenario['second']], $stub->refresh()->output());
        $applied = $run->historyEvents()
            ->where('event_type', HistoryEventType::SignalApplied)->reorder('sequence', 'desc')->firstOrFail();
        $this->assertSame($wait->payload['sequence'], $applied->payload['sequence']);
        $this->assertSame($wait->payload['signal_wait_id'], $applied->payload['signal_wait_id']);
        $this->assertSame(
            $original,
            $run->historyEvents()
                ->where('sequence', '<=', count($original))
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): array => $event->getRawOriginal())
                ->all()
        );
        $this->assertSame(0, $run->tasks()->where('status', TaskStatus::Failed)->count());
    }

    /**
     * A cooperative cancellation delivered at a signal wait ends that wait.
     * The retained history attributed a later signal to the interrupted wait,
     * as engines before #1315 did; it still replays, but the derived views
     * report the wait as ended at delivery. A live run then attributes a
     * signal accepted after delivery to no wait.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertDeliveredCancellationEndsTheSignalWait(array $fixture): void
    {
        $expected = $fixture['interrupted_wait'];
        $assertInterrupted = function (WorkflowRun $run, string $waitId) use ($expected): void {
            $run = $run->fresh(['historyEvents']);
            $wait = collect(SignalWaits::forRun($run))->firstWhere('signal_wait_id', $waitId);
            $this->assertIsArray($wait);
            $this->assertSame('cancelled', $wait['status']);
            $this->assertSame($expected['source_status'], $wait['source_status']);
            $this->assertNull($wait['signal_id']);
            $this->assertNull(SignalWaits::openWaitIdForName($run, $expected['signal_name']));
            $detail = collect(RunDetailView::forRun($run)['waits'])
                ->first(static fn (array $row): bool => ($row['kind'] ?? null) === 'signal'
                    && ($row['id'] ?? null) === $waitId);
            $this->assertIsArray($detail);
            $this->assertSame('cancelled', $detail['status']);
            $this->assertSame($expected['source_status'], $detail['source_status']);
        };

        $retained = $this->createRunFromFixture($fixture);
        $assertInterrupted($retained, $expected['signal_wait_id']);

        $stub = WorkflowStub::make(
            $fixture['workflow']['type'],
            sprintf('regression-corpus-embedded-%d', ++$this->workflowNumber),
        );
        $stub->start(...$fixture['workflow']['arguments']);
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $this->runReadyWorkflowTask($run);
        $opened = $run->historyEvents()
            ->where('event_type', HistoryEventType::SignalWaitOpened)->sole();
        $request = WorkflowStub::loadRun($run->id)->requestCancellation('interrupt the signal wait', 30);
        $this->runReadyWorkflowTask($run);
        $delivery = $run->historyEvents()
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered)->sole();
        $this->assertSame($request->commandId(), $delivery->workflow_command_id);
        $this->assertSame('signal', $delivery->payload['call_kind']);
        $this->assertSame($opened->payload['sequence'], $delivery->payload['sequence']);
        $assertInterrupted($run, $opened->payload['signal_wait_id']);

        $late = $stub->refresh()
            ->attemptSignal($expected['signal_name']);
        $this->assertTrue($late->accepted());
        $bufferedWaitId = SignalWaits::bufferedWaitIdForCommandId($late->commandId());
        $received = $run->historyEvents()
            ->where('event_type', HistoryEventType::SignalReceived)->sole();
        $this->assertSame($bufferedWaitId, $received->payload['signal_wait_id']);
        $this->assertSame(
            $bufferedWaitId,
            WorkflowSignal::query()->where('workflow_command_id', $late->commandId())->sole()->signal_wait_id,
        );
        $assertInterrupted($run, $opened->payload['signal_wait_id']);
        $this->assertSame(0, $run->historyEvents()->where('event_type', HistoryEventType::SignalApplied)->count());

        // The retained history still replays to its cleanup unchanged.
        $before = $retained->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        $state = (new QueryStateReplayer())->replayState($retained->fresh(['historyEvents']));
        $this->assertSame(2, $state->sequence);
        $this->assertInstanceOf(ActivityCall::class, $state->current);
        $this->assertSame($before, $retained->historyEvents()->orderBy('sequence')->get()->toArray());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertSignalTimeoutSurvivesLaterCancellation(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $prefix = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => $event->getRawOriginal())
            ->all();
        $request = WorkflowStub::loadRun($run->id)->requestCancellation('after retained signal timeout', 30);
        $this->runReadyWorkflowTask($run);
        $delivery = $run->historyEvents()
            ->where('event_type', HistoryEventType::CooperativeCancellationDelivered)->sole();
        $this->assertSame($fixture['later_cancellation']['delivery_sequence'], $delivery->payload['sequence']);
        $this->assertSame($request->commandId(), $delivery->workflow_command_id);
        $task = $run->tasks()
            ->where('task_type', TaskType::Activity)->where('status', TaskStatus::Ready)->sole();
        $this->app->call([new RunActivityTask($task->id), 'handle']);
        $this->runReadyWorkflowTask($run);
        $this->assertSame(RunStatus::Cancelled, $run->fresh()->status);
        $cleanup = ActivityExecution::query()->where('workflow_run_id', $run->id)->sole();
        $this->assertSame($fixture['later_cancellation']['cleanup_sequence'], $cleanup->sequence);
        $this->assertSame($fixture['later_cancellation']['cleanup_result'], $cleanup->activityResult());
        $this->assertSame(
            $prefix,
            $run->historyEvents()
                ->where('sequence', '<=', count($prefix))
                ->orderBy('sequence')
                ->get()
                ->map(static fn (WorkflowHistoryEvent $event): array => $event->getRawOriginal())
                ->all()
        );
        $this->assertSame(0, $run->tasks()->where('status', TaskStatus::Failed)->count());
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function createRunFromFixture(array $fixture): WorkflowRun
    {
        $workflow = $fixture['workflow'];
        $stub = WorkflowStub::make(
            $workflow['type'],
            sprintf('regression-corpus-embedded-%d', ++$this->workflowNumber),
        );
        $stub->start(...$workflow['arguments']);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->findOrFail($stub->runId());

        foreach ($fixture['history'] as $event) {
            $eventType = HistoryEventType::from($event['event_type']);
            if ($eventType === HistoryEventType::WorkflowStarted) {
                $started = $run->historyEvents()
                    ->where('event_type', HistoryEventType::WorkflowStarted)->sole();
                $payload = $started->payload;
                // Keep the new run's routing/command IDs, but import definition
                // authority exactly. A synthetic current fingerprint must not
                // turn legacy absence into a fresh version decision.
                foreach (['workflow_definition_fingerprint', 'workflow_definition_fingerprint_source'] as $key) {
                    unset($payload[$key]);
                    if (array_key_exists($key, $event['payload'])) {
                        $payload[$key] = $event['payload'][$key];
                    }
                }
                $started->forceFill([
                    'payload' => $payload,
                ])->save();
                continue;
            }

            WorkflowHistoryEvent::record($run, $eventType, $event['payload']);
        }

        return $run;
    }

    /**
     * @param callable(): mixed $operation
     * @param array<string, mixed> $fixture
     */
    private function assertReplayFailure(callable $operation, array $fixture, string $consumer): void
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            $this->assertSame(
                $fixture['expected_failure']['exception'],
                $exception::class,
                "{$fixture['id']} produced the wrong {$consumer} failure.",
            );

            return;
        }

        $this->fail("{$fixture['id']} was accepted by {$consumer} instead of failing closed.");
    }

    /**
     * @param callable(): mixed $operation
     * @param array<string, mixed> $fixture
     */
    private function replayFailureMismatch(callable $operation, array $fixture, string $consumer): ?string
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            if ($exception::class === $fixture['expected_failure']['exception']) {
                return null;
            }

            $exceptionClass = $exception::class;

            return "{$fixture['id']} produced the wrong {$consumer} failure [{$exceptionClass}].";
        }

        return "{$fixture['id']} was accepted by {$consumer} instead of failing closed.";
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertStepMatches(array $expected, WorkflowStep $actual, string $context): void
    {
        $this->assertSame($expected['completed'], $actual->completed, "{$context} completion mismatch.");
        $this->assertSame($expected['result'], $actual->result, "{$context} result mismatch.");
        $this->assertCount(count($expected['commands']), $actual->commands, "{$context} command count mismatch.");

        foreach ($expected['commands'] as $index => $expectedCommand) {
            $this->assertArrayContains($expectedCommand, $actual->commands[$index], "{$context} command {$index}");
        }
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertArrayContains(array $expected, array $actual, string $context): void
    {
        foreach ($expected as $key => $expectedValue) {
            $this->assertArrayHasKey($key, $actual, "{$context} is missing [{$key}].");

            if (is_array($expectedValue) && is_array($actual[$key])) {
                $this->assertArrayContains($expectedValue, $actual[$key], "{$context}.{$key}");
                continue;
            }

            $this->assertSame($expectedValue, $actual[$key], "{$context}.{$key} mismatch.");
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertEmbeddedParallelFailurePolicyReplay(array $fixture): void
    {
        if ($fixture['id'] === 'embedded-parallel-settle-last-member') {
            $prefix = array_slice($fixture['history'], 0, -1);
            $step = WorkflowFiberRunner::forClass(
                TestParallelSettlementWorkflow::class,
                'regression-corpus-embedded-settle-prefix',
                'regression-corpus-embedded-settle-prefix-run',
                $fixture['workflow']['arguments'],
                $fixture['workflow']['payload_codec'],
                $prefix,
            )->step();
            $this->assertStepMatches([
                'completed' => false,
                'result' => null,
                'commands' => [],
            ], $step, 'settle with a pending sibling after the failure');
        }

        $previousNow = Carbon::getTestNow();
        $last = $fixture['history'][array_key_last($fixture['history'])];
        Carbon::setTestNow(Carbon::parse($last['recorded_at']));
        try {
            $run = $this->createRunFromFixture($fixture);
            $workflow = (new QueryStateReplayer())->replay($run->fresh(['historyEvents']));
            if ($fixture['id'] === 'embedded-parallel-settle-last-member') {
                $this->assertInstanceOf(TestParallelSettlementWorkflow::class, $workflow);
                $this->assertSame($fixture['expected']['result'], $workflow->outcomes());
            } else {
                $this->assertInstanceOf(TestParallelMultipleActivityFailureWorkflow::class, $workflow);
                $this->assertSame($fixture['expected']['result'], $workflow->currentState());
            }

            $this->runReadyWorkflowTask($run);
            $this->assertSame(RunStatus::Completed, $run->refresh()->status);
            $this->assertSame($fixture['expected']['result'], $run->workflowOutput());
        } finally {
            Carbon::setTestNow($previousNow);
        }
    }

    private function runReadyWorkflowTask(WorkflowRun $run): void
    {
        $this->bindNoOpHistoryProjection();

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
    }

    /**
     * The fixture's scheduled workflow, backfilled for one occurrence by the
     * same schedule ID in two namespaces, starts one instance per namespace
     * instead of colliding on the global instance key (#874).
     *
     * @param array<string, mixed> $fixture
     */
    private function assertScheduleNamespaceInstanceIdentity(array $fixture): void
    {
        $from = Carbon::parse('2026-10-20T12:00:00Z');
        $to = Carbon::parse('2026-10-20T13:00:00Z');
        $instances = [];

        foreach (['default', 'corpus-tenant-b'] as $namespace) {
            $schedule = ScheduleManager::create(
                scheduleId: 'corpus-shared',
                workflowClass: $fixture['workflow']['type'],
                cronExpression: '0 * * * *',
                arguments: $fixture['workflow']['arguments'],
                overlapPolicy: ScheduleOverlapPolicy::AllowAll,
                namespace: $namespace,
            );
            $results = ScheduleManager::backfill($schedule, $from, $to);

            $this->assertCount(1, $results, "{$fixture['id']} {$namespace} occurrence count.");
            $this->assertArrayNotHasKey('error', $results[0], "{$fixture['id']} {$namespace} start failed.");
            $instanceId = $results[0]['instance_id'];
            $this->assertIsString($instanceId, "{$fixture['id']} {$namespace} started no instance.");
            $this->assertSame(
                $namespace,
                WorkflowInstance::query()->findOrFail($instanceId)->namespace,
                "{$fixture['id']} {$namespace} instance namespace.",
            );
            $instances[] = $instanceId;
        }

        $this->assertNotSame($instances[0], $instances[1]);
    }

    /**
     * The recorded history continues as new through WorkflowExecutor; the
     * persisted successor run and its first task keep the run's priority and
     * fairness (#971).
     *
     * @param array<string, mixed> $fixture
     */
    private function assertContinueAsNewPreservesRunScheduling(array $fixture): void
    {
        $run = $this->createRunFromFixture($fixture);
        $run->forceFill([
            'priority' => 1,
            'fairness_key' => 'x',
            'fairness_weight' => 3,
        ])->save();

        $this->runReadyWorkflowTask($run);

        /** @var WorkflowRun $continuedRun */
        $continuedRun = WorkflowRun::query()
            ->where('workflow_instance_id', $run->workflow_instance_id)
            ->where('run_number', $run->run_number + 1)
            ->firstOrFail();

        /** @var WorkflowTask $continuedTask */
        $continuedTask = WorkflowTask::query()
            ->where('workflow_run_id', $continuedRun->id)
            ->where('task_type', TaskType::Workflow->value)
            ->firstOrFail();

        $this->assertSame(
            [1, 'x', 3],
            [$continuedRun->priority, $continuedRun->fairness_key, $continuedRun->fairness_weight],
            "{$fixture['id']} successor run lost the run's scheduling.",
        );
        $this->assertSame(
            [1, 'x', 3],
            [$continuedTask->priority, $continuedTask->fairness_key, $continuedTask->fairness_weight],
            "{$fixture['id']} successor task lost the run's scheduling.",
        );
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertPortableCleanupDeadlineAfterColdReload(array $fixture): void
    {
        /** @var WorkflowTaskBridge $bridge */
        $bridge = $this->app->make(WorkflowTaskBridge::class);

        try {
            foreach (['heartbeat', 'completion'] as $boundary) {
                Carbon::setTestNow(Carbon::parse($fixture['history'][0]['recorded_at']));
                $stub = WorkflowStub::make(
                    $fixture['workflow']['type'],
                    sprintf('regression-corpus-deadline-%d', ++$this->workflowNumber),
                );
                $stub->start(...$fixture['workflow']['arguments']);
                /** @var WorkflowRun $run */
                $run = WorkflowRun::query()->findOrFail($stub->runId());
                $requestCommandId = null;

                foreach ($fixture['history'] as $event) {
                    Carbon::setTestNow(Carbon::parse($event['recorded_at']));
                    $eventType = HistoryEventType::from($event['event_type']);
                    if ($eventType === HistoryEventType::WorkflowStarted) {
                        continue;
                    }
                    if ($eventType === HistoryEventType::CooperativeCancellationRequested) {
                        $request = $stub->requestCancellation('cleanup deadline corpus', 60);
                        $this->assertTrue($request->accepted());
                        $requestCommandId = $request->commandId();
                        $run->refresh();
                        continue;
                    }

                    $payload = $event['payload'];
                    if (isset($payload['workflow_command_id'])) {
                        $payload['workflow_command_id'] = $requestCommandId;
                    }
                    WorkflowHistoryEvent::record($run, $eventType, $payload);
                }

                $run = $run->fresh();
                $this->assertNotNull($run);
                $deadline = $run->cancellation_deadline_at;
                $this->assertNotNull($deadline);
                /** @var WorkflowTask $task */
                $task = $run->tasks()
                    ->where('task_type', TaskType::Workflow->value)->sole();
                $this->assertTrue($bridge->claimStatus($task->id, 'cold-cleanup-worker')['claimed']);

                Carbon::setTestNow($deadline);
                $result = $boundary === 'heartbeat'
                    ? $bridge->heartbeat($task->id)
                    : $bridge->complete($task->id, [[
                        'type' => 'start_timer',
                        'delay_seconds' => 1,
                    ]]);
                $this->assertFalse($result[$boundary === 'heartbeat' ? 'renewed' : 'completed']);
                $this->assertSame('cancelled', $result['run_status']);
                $this->assertSame('cancelled', $run->refresh()->status->value);
                $this->assertNull($run->output);
                $this->assertSame(1, $run->historyEvents()
                    ->where('event_type', HistoryEventType::WorkflowCancelled->value)
                    ->where('workflow_command_id', $requestCommandId)
                    ->count());
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * The portable bridge resumes the frozen scope prefix. Embedded scope
     * authoring remains unavailable, as the fixture's cold replay asserts.
     *
     * @param array<string, mixed> $fixture
     */
    private function assertRunInheritedScopedCleanupAfterColdReload(array $fixture): void
    {
        $this->clearWorkflowState();
        Carbon::setTestNow(Carbon::parse($fixture['history'][0]['recorded_at']));
        try {
            $stub = WorkflowStub::make(
                $fixture['workflow']['type'],
                sprintf('regression-corpus-inherited-cleanup-%d', ++$this->workflowNumber),
            );
            $stub->start(...$fixture['workflow']['arguments']);
            $run = WorkflowRun::query()->findOrFail($stub->runId());
            foreach (array_slice($fixture['history'], 1) as $event) {
                // Only the synthetic run identity changes on import.
                WorkflowHistoryEvent::record($run, HistoryEventType::CancellationScopeOpened, [
                    ...$event['payload'],
                    'workflow_run_id' => $run->id,
                ]);
            }
            $scope = $fixture['history'][1]['payload']['scope_id'];
            $child = $fixture['history'][2]['payload']['scope_id'];
            DB::purge();
            DB::reconnect();
            $run = $run->fresh();
            $this->assertSame([$scope, $child], array_keys(CancellationScopeHistory::forRun($run)));
            $task = $run->tasks()
                ->where('task_type', TaskType::Workflow)->sole();
            $task->forceFill([
                'status' => TaskStatus::Leased,
                'lease_owner' => 'cold-scoped-cleanup',
                'attempt_count' => 1,
                'lease_expires_at' => now()
                    ->addSeconds(60),
            ])->save();
            $this->assertTrue($stub->requestCancellation('clean up the run', 30)->accepted());
            $run->refresh();
            $originalRequest = $run->cancellation_request_command_id;
            $originalDeadline = $run->cancellation_deadline_at->toISOString();
            $request = CancellationScopeRequests::request($run, $scope, '1.20', 300);
            CancellationScopeDelivery::prepare(
                $run,
                $task,
                $scope,
                $request->payload['request_id'],
                3,
                'local_activity',
                '1.20'
            );
            $delivery = CancellationScopeDelivery::record(
                $run,
                $task,
                $scope,
                $request->payload['request_id'],
                3,
                'local_activity',
                '1.20'
            );
            $descriptor = [
                'type' => 'record_local_activity',
                'activity_type' => 'tests.scoped-cleanup',
                'arguments' => Serializer::serializeWithCodec('avro', []),
                'payload_codec' => 'avro',
                'cancellation_scope_id' => $child,
                'cancellation_cleanup' => [
                    'scope_id' => $scope,
                    'request_id' => $request->payload['request_id'],
                    'delivery_history_event_id' => $delivery->id,
                ],
            ];
            $bridge = $this->app->make(DefaultWorkflowTaskBridge::class);
            $prepared = $bridge->prepareLocalActivity(
                $task->id,
                'cold-scoped-cleanup',
                1,
                4,
                'inherited-cleanup',
                $descriptor,
                '1.20'
            );
            $this->assertTrue($prepared['prepared'], $prepared['reason'] ?? '');
            $snapshot = $prepared['cancellation_cleanup'];
            $this->assertSame($originalRequest, $snapshot['root_request_id']);
            $this->assertSame($originalDeadline, $snapshot['cleanup_deadline_at']);
            DB::purge();
            DB::reconnect();
            foreach ([8, 8, 8] as $seconds) {
                Carbon::setTestNow(now()->addSeconds($seconds));
                $control = $bridge->controlLocalActivity(
                    $prepared['activity_attempt_id'],
                    'cold-scoped-cleanup',
                    1,
                    true,
                    '1.20'
                );
                $this->assertTrue($control['active'], $control['reason'] ?? '');
            }
            $this->assertSame($originalDeadline, $task->fresh()->lease_expires_at->toISOString());
            $completed = $bridge->recordLocalActivityOutcome(
                $prepared['activity_attempt_id'],
                'cold-scoped-cleanup',
                1,
                [
                    'outcome' => 'completed',
                    'result' => Serializer::serializeWithCodec('avro', 'cleaned'),
                    'payload_codec' => 'avro',
                ],
                '1.20'
            );
            $this->assertTrue($completed['recorded'], $completed['reason'] ?? '');
            $this->assertTrue($stub->requestCancellation('duplicate with longer budget', 300)->accepted());
            $run->refresh();
            $this->assertSame($originalRequest, $run->cancellation_request_command_id);
            $this->assertSame($originalDeadline, $run->cancellation_deadline_at->toISOString());
            $this->assertTrue($bridge->deliverCancellation($task->id, $originalRequest, 5, 'timer')['delivered']);
            $this->assertTrue($bridge->complete($task->id, [[
                'type' => 'complete_workflow',
                'output' => Serializer::serializeWithCodec('avro', 'cleaned'),
                'payload_codec' => 'avro',
            ]])['completed']);
            $this->assertSame(RunStatus::Cancelled, $run->refresh()->status);
            $this->assertTrue(now()->lt($run->cancellation_deadline_at));
            $this->assertSame(
                1,
                $run->historyEvents()
                    ->where('event_type', HistoryEventType::CancellationScopeDelivered)->count()
            );
            $this->assertSame(
                1,
                $run->historyEvents()
                    ->where('event_type', HistoryEventType::CooperativeCancellationDelivered)->count()
            );
            $this->assertSame(
                0,
                $run->historyEvents()
                    ->where('event_type', HistoryEventType::ActivityHeartbeatRecorded)->count()
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    private function bindNoOpHistoryProjection(): void
    {
        $this->app->instance(HistoryProjectionRole::class, new class() implements HistoryProjectionRole {
            public function projectRun(WorkflowRun $run): WorkflowRunSummary
            {
                return new WorkflowRunSummary();
            }

            public function recordActivityStarted(
                WorkflowRun $run,
                ActivityExecution $execution,
                ActivityAttempt $attempt,
                WorkflowTask $task,
            ): WorkflowRunSummary {
                return $this->projectRun($run);
            }
        });
    }

    /**
     * @param array{can_redrive: bool, redrive_blocked_reason: string|null} $expected
     */
    private function assertRedriveReport(WorkflowControlPlane $controlPlane, string $runId, array $expected): void
    {
        $run = WorkflowRun::query()->findOrFail($runId);
        $detail = RunDetailView::forRun($run);
        $describe = $controlPlane->describe($run->workflow_instance_id, [
            'run_id' => $runId,
        ]);

        foreach ([
            'run detail' => $detail,
            'describe' => $describe['actions'] ?? [],
        ] as $surface => $actions) {
            $this->assertSame(
                $expected['can_redrive'],
                $actions['can_redrive'] ?? null,
                "{$surface} can_redrive for {$runId}"
            );
            $this->assertArrayHasKey('redrive_blocked_reason', $actions, "{$surface} for {$runId}");
            $this->assertSame(
                $expected['redrive_blocked_reason'],
                $actions['redrive_blocked_reason'],
                "{$surface} redrive_blocked_reason for {$runId}",
            );
        }
    }
}

final class TerminalCloseCorpusHistory extends WorkflowHistoryEvent
{
    public static bool $watch = false;

    public static int $reads = 0;

    protected function castAttribute($key, $value)
    {
        if (self::$watch && in_array($key, ['event_type', 'payload'], true)) {
            ++self::$reads;
        }

        return parent::castAttribute($key, $value);
    }
}

/**
 * Counts payload reads of events outside the member being looked up. A
 * subclass skips the model's own decoded-payload cache, so each read decodes.
 */
final class FanOutPayloadReadCountingEvent extends WorkflowHistoryEvent
{
    public static ?int $member = null;

    public static int $foreignReads = 0;

    public function getAttribute($key): mixed
    {
        if ($key === 'payload' && self::$member !== null) {
            $stored = $this->getAttributes()['payload'] ?? null;
            $payload = is_string($stored) ? json_decode($stored, true) : $stored;

            if (! is_array($payload) || ($payload['sequence'] ?? null) !== self::$member) {
                ++self::$foreignReads;
            }
        }

        return parent::getAttribute($key);
    }
}
