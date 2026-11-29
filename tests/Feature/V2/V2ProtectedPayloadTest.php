<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;
use Tests\Fixtures\V2\TestContinueAsNewLargePayloadWorkflow;
use Tests\Fixtures\V2\TestProtectedChildParentWorkflow;
use Tests\Fixtures\V2\TestProtectedChildWorkflow;
use Tests\Fixtures\V2\TestProtectedContinuationWorkflow;
use Tests\Fixtures\V2\TestProtectedPayloadActivity;
use Tests\Fixtures\V2\TestProtectedPayloadWorkflow;
use Tests\Fixtures\V2\TestProtectedSignalWorkflow;
use Tests\Fixtures\V2\TestProtectedUpdateWorkflow;
use Tests\TestCase;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\PayloadProtection;
use Workflow\Serializers\PayloadProtectionContext;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\CommandContext;
use Workflow\V2\Contracts\ActivityTaskBridge;
use Workflow\V2\Contracts\ExternalPayloadStorageDriver;
use Workflow\V2\Contracts\ExternalPayloadStoragePolicy;
use Workflow\V2\Contracts\PayloadProtectionKeys;
use Workflow\V2\Contracts\ScheduleWorkflowStarter;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\StructuralLimitExceededException;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunTimerTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowChildCall;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\StartOptions;
use Workflow\V2\Support\ChildRunHistory;
use Workflow\V2\Support\CommandIntent;
use Workflow\V2\Support\CommandResponse;
use Workflow\V2\Support\DefaultWorkflowControlPlane;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\ExternalPayloadStorage;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\HistoryTimeline;
use Workflow\V2\Support\LocalFilesystemExternalPayloadStorage;
use Workflow\V2\Support\PhpClassScheduleStarter;
use Workflow\V2\Support\RunActivityView;
use Workflow\V2\Support\RunDetailView;
use Workflow\V2\Support\RunSignalView;
use Workflow\V2\Support\RunTimelineProjector;
use Workflow\V2\Support\RunUpdateView;
use Workflow\V2\Support\ScheduleManager;
use Workflow\V2\Support\WorkflowContinuationCache;
use Workflow\V2\Webhooks;
use Workflow\V2\WorkflowStub;

#[RequiresPhpExtension('sodium')]
final class V2ProtectedPayloadTest extends TestCase
{
    private const TENANT = 'payload-residency-test';

    private const INPUT = 'private-world-τεστ-🧪';

    private const PROTECTED = [
        '$type' => 'protected',
        'version' => 1,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'workflows.v2.namespaces' => [self::TENANT],
        ]);
        Queue::fake();
    }

    #[DataProvider('storageModes')]
    public function testProtectedWorkflowResumesWithRotatedKey(bool $offload): void
    {
        TestProtectedPayloadWorkflow::$sideEffects = 0;
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-replay', self::TENANT)
            ->withPayloadProtection();
        $receipt = $stub->start(self::INPUT);
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        self::assertSame(1, (int) $run->payload_protection_version);
        self::assertSame('avro', $run->payload_codec);
        $start = WorkflowCommand::query()->findOrFail($receipt->commandId());
        self::assertSame($run->arguments, $start->payload);
        self::assertSame([self::INPUT], $start->payloadArguments());
        $this->assertProtectedBytes($run->arguments, $offload);

        $this->app->forgetInstance(PayloadProtectionKeys::class);
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->firstOrFail();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        $task->refresh();
        self::assertSame(TaskStatus::Ready, $task->status);
        self::assertSame('payload_key_unavailable', $task->last_error);
        self::assertSame(0, TestProtectedPayloadWorkflow::$sideEffects);
        self::assertNull($run->fresh()->output);

        $this->installKeys('old');
        $this->travel(61)
            ->seconds();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertSame(1, TestProtectedPayloadWorkflow::$sideEffects);
        $record = $run->historyEvents()
            ->where('event_type', HistoryEventType::SideEffectRecorded->value)->sole();
        $sealedSideEffect = ExternalPayloads::payloadBlob($record->payload['result'], 'avro', self::TENANT);
        self::assertIsString($sealedSideEffect);
        self::assertTrue(PayloadProtection::hasFrame($sealedSideEffect));

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $this->installKeys('new');
        $this->travel(2)
            ->seconds();
        $timer = $run->tasks()
            ->where('task_type', TaskType::Timer->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunTimerTask($timer->id), 'handle']);
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);

        self::assertEquals(
            [self::INPUT, AvroBinaryValue::fromBytes("\x00\xff"), PHP_INT_MIN, null],
            $stub->refresh()
                ->output()
        );
        self::assertSame(1, TestProtectedPayloadWorkflow::$sideEffects);
        self::assertSame($record->payload, $record->fresh()->payload);
        $run->refresh();
        $this->assertProtectedBytes($run->output, $offload);
        $outputBytes = ExternalPayloads::resolveStoredPayload($run->output, 'avro', self::TENANT);
        $newReader = new PayloadProtection([
            'new' => str_repeat('n', 32),
        ]);
        self::assertEquals(
            $stub->output(),
            $newReader->open($outputBytes, new PayloadProtectionContext(self::TENANT, 'workflow_result')),
        );
        $event = $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowCompleted->value)->sole();
        self::assertSame(
            ExternalPayloads::resolveStoredPayload($run->output, 'avro', self::TENANT),
            ExternalPayloads::payloadBlob($event->payload['output'], 'avro', self::TENANT),
        );

        $this->expectNoKeyLookup();
        $details = RunDetailView::forRun($run->fresh());
        self::assertSame(self::PROTECTED, $details['arguments']);
        self::assertSame(self::PROTECTED, $details['output']);
        self::assertSame(self::PROTECTED, $details['commands'][0]['payload']);
        self::assertFalse($details['can_query']);
        $startPoint = collect(HistoryTimeline::fromHistory($run->fresh()))->firstWhere(
            'type',
            HistoryEventType::WorkflowStarted->value
        );
        self::assertSame(self::PROTECTED, $startPoint['command']['payload']);
        $staleStart = $run->timelineEntries()
            ->where('history_event_id', $startPoint['id'])->sole();
        $oldPayload = $staleStart->payload;
        $oldPayload['command']['payload'] = $run->arguments;
        $staleStart->forceFill([
            'payload' => $oldPayload,
        ])->save();
        $bounded = collect(RunTimelineProjector::snapshotForRun($run->fresh(), 100)['timeline'])
            ->firstWhere('id', $startPoint['id']);
        self::assertSame(self::PROTECTED, $bounded['command']['payload']);
        $export = HistoryExport::forRun($run->fresh());
        self::assertSame(
            ExternalPayloads::historyValue($run->arguments, 'avro', self::TENANT),
            $export['payloads']['arguments']['data'],
        );
    }

    #[DataProvider('storageModes')]
    public function testProtectedActivityAuthenticatesBeforeClaimAndReusesItsInputOnRetry(bool $offload): void
    {
        TestProtectedPayloadActivity::$invocations = 0;
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-activity', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT, true);
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $root = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);
        $execution = $run->activityExecutions()
            ->sole();
        $scheduled = $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityScheduled->value)->sole();
        $storedInput = $execution->arguments;
        $this->assertProtectedBytes($storedInput, $offload);
        $sealedInput = ExternalPayloads::resolveStoredPayload($storedInput, 'avro', self::TENANT);
        self::assertSame($sealedInput, ExternalPayloads::payloadBlob(
            $scheduled->payload['activity']['arguments'],
            'avro',
            self::TENANT,
        ));
        $task = $run->tasks()
            ->where('task_type', TaskType::Activity->value)->sole();
        self::assertSame(
            'payload_envelope_unsupported',
            $this->app->make(ActivityTaskBridge::class)->claimStatus($task->id)['reason'],
        );

        $this->app->forgetInstance(PayloadProtectionKeys::class);
        $this->app->call([new RunActivityTask($task->id), 'handle']);
        $task->refresh();
        self::assertSame(TaskStatus::Ready, $task->status);
        self::assertSame('payload_key_unavailable', $task->last_claim_error);
        self::assertSame(0, (int) $task->attempt_count);
        self::assertSame(0, TestProtectedPayloadActivity::$invocations);

        $this->installKeys('new');
        $execution->forceFill([
            'arguments' => Avro::serialize([self::INPUT]),
        ])->save();
        $this->travel(61)
            ->seconds();
        $this->app->call([new RunActivityTask($task->id), 'handle']);
        $task->refresh();
        self::assertSame('payload_protection_required', $task->last_claim_error);
        self::assertSame(0, (int) $task->attempt_count);
        self::assertSame(0, TestProtectedPayloadActivity::$invocations);

        $execution->forceFill([
            'arguments' => $storedInput,
        ])->save();
        $this->travel(61)
            ->seconds();
        $this->app->call([new RunActivityTask($task->id), 'handle']);
        self::assertSame(1, TestProtectedPayloadActivity::$invocations);
        self::assertSame($storedInput, $execution->fresh()->arguments);
        $failure = $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityRetryScheduled->value)->sole();
        self::assertStringNotContainsString(self::INPUT, json_encode($failure->payload, JSON_THROW_ON_ERROR));
        $exception = Avro::unserialize($execution->fresh()->exception);
        self::assertArrayNotHasKey('properties', $exception);
        self::assertSame('Retry requested by fixture.', $exception['message']);

        $this->travel(2)
            ->seconds();
        $retry = $run->tasks()
            ->where('task_type', TaskType::Activity->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunActivityTask($retry->id), 'handle']);
        $execution->refresh();
        self::assertSame(2, (int) $execution->attempt_count);
        self::assertSame($storedInput, $execution->arguments);
        self::assertSame($scheduled->payload, $scheduled->fresh()->payload);
        $this->assertProtectedBytes($execution->result, $offload);
        $completed = $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityCompleted->value)->sole();
        $resultBytes = ExternalPayloads::resolveStoredPayload($execution->result, 'avro', self::TENANT);
        self::assertSame(
            $resultBytes,
            ExternalPayloads::payloadBlob($completed->payload['result'], 'avro', self::TENANT)
        );
        self::assertSame(
            $resultBytes,
            ExternalPayloads::payloadBlob($completed->payload['activity']['result'], 'avro', self::TENANT)
        );

        $expected = [self::INPUT, AvroBinaryValue::fromBytes("\x00\xff"), PHP_INT_MIN, null];
        $newReader = new PayloadProtection([
            'new' => str_repeat('n', 32),
        ]);
        self::assertEquals(
            $expected,
            $newReader->open($resultBytes, new PayloadProtectionContext(self::TENANT, 'activity_result'))
        );
        self::assertEquals($expected, $execution->activityResult());

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        self::assertEquals($expected, $stub->refresh()->output());
        self::assertSame(2, TestProtectedPayloadActivity::$invocations);
        $this->expectNoKeyLookup();
        $activity = RunActivityView::activitiesForRun($run->fresh())[0];
        self::assertSame(self::PROTECTED, $activity['arguments']);
        self::assertSame(self::PROTECTED, $activity['result']);
    }

    public function testProtectedParallelActivitiesReuseTheAdmittedEnvelopes(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-parallel', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT, false, true);
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $root = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);
        $scheduled = $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->orderBy('sequence')
            ->get();
        $inputs = $run->activityExecutions()
            ->orderBy('sequence')
            ->get()
            ->pluck('arguments')
            ->all();
        self::assertCount(2, $inputs);
        self::assertNotSame($inputs[0], $inputs[1]);
        self::assertSame(
            $inputs,
            $scheduled->map(static fn ($event) => $event->payload['activity']['arguments'])->all()
        );
        foreach ($inputs as $input) {
            $this->assertProtectedBytes($input, false);
        }

        foreach ($run->tasks()->where('task_type', TaskType::Activity->value)->get() as $task) {
            $this->app->call([new RunActivityTask($task->id), 'handle']);
        }
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        self::assertSame(['Hello, ' . self::INPUT . '!', 'Hello, other!'], $stub->refresh()->output());
    }

    public function testProtectedRunRefusesInjectedPlaintextEvenWithCompatibilityReader(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-strict', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT);
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $run->forceFill([
            'arguments' => Avro::serialize(['injected']),
        ])->save();

        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_protection_required');
        $run->fresh()
            ->workflowArguments();
    }

    public function testRequestedProtectionRequiresKeysBeforePersistingStartArguments(): void
    {
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-unavailable', self::TENANT)
            ->withPayloadProtection();

        try {
            $stub->start(self::INPUT);
            self::fail('The protected start unexpectedly persisted without keys.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_key_unavailable', $exception->getMessage());
        }

        self::assertNull($stub->refresh()->run());
        self::assertSame(0, WorkflowCommand::query()->count());
    }

    #[DataProvider('storageModes')]
    public function testProtectedSignalRetainsItsCiphertextAndRequestIdentity(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-signal', self::TENANT)
            ->withPayloadProtection();
        $stub->start();
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $root = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);

        $invalid = $stub->withRequestId('invalid')
            ->attemptSignalWithArguments('wake', [
                'message' => self::INPUT,
                'quantity' => self::INPUT,
            ]);
        self::assertSame('invalid_signal_arguments', $invalid->rejectionReason());
        $rejected = $run->commands()
            ->findOrFail($invalid->commandId());
        self::assertNull($rejected->payload);
        self::assertNull($run->signals()->where('workflow_command_id', $rejected->id)->sole()->arguments);
        self::assertStringNotContainsString(self::INPUT, json_encode($rejected->context, JSON_THROW_ON_ERROR));

        $sender = $stub->withRequestId('wake-1');
        $receipt = $sender->attemptSignalWithArguments('wake', [
            'message' => self::INPUT,
            'quantity' => PHP_INT_MIN,
        ]);
        self::assertTrue($receipt->accepted());
        $command = $run->commands()
            ->findOrFail($receipt->commandId());
        $sealed = $command->payload;
        $this->assertProtectedBytes($sealed, $offload);
        $expected = [self::INPUT, PHP_INT_MIN, null];
        self::assertSame($expected, $command->payloadArguments());
        self::assertSame('wake', $command->targetName());
        self::assertNotSame(CommandIntent::digest(CommandType::Signal, 'wake', $expected), $command->intent_digest);
        self::assertSame('old', $command->protectedSignal()['intent_key_id']);
        $signal = $run->signals()
            ->where('workflow_command_id', $command->id)
            ->sole();
        self::assertSame($sealed, $signal->arguments);
        self::assertSame($expected, $signal->signalArguments());
        $received = $run->historyEvents()
            ->where('event_type', HistoryEventType::SignalReceived->value)->sole();
        self::assertSame(
            ExternalPayloads::resolveStoredPayload($sealed, 'avro', self::TENANT),
            ExternalPayloads::payloadBlob($received->payload['arguments'], 'avro', self::TENANT),
        );

        $this->installKeys('new');
        $again = $sender->attemptSignalWithArguments('wake', [
            'quantity' => PHP_INT_MIN,
            'message' => self::INPUT,
        ]);
        self::assertSame($receipt->commandId(), $again->commandId());
        self::assertTrue($again->retained() && $again->intentVerified());
        $conflict = $sender->attemptSignalWithArguments('wake', [
            'message' => self::INPUT,
            'quantity' => 1,
        ]);
        self::assertTrue($conflict->requestIdConflict());
        self::assertSame(3, $run->commands()->count());

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        $applied = $run->historyEvents()
            ->where('event_type', HistoryEventType::SignalApplied->value)->sole();
        self::assertSame($received->payload['arguments'], $applied->payload['arguments']);
        self::assertArrayNotHasKey('value', $applied->payload);

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        ExternalPayloadStorage::flushVerifiedCache();
        $this->travel(2)
            ->seconds();
        $timer = $run->tasks()
            ->where('task_type', TaskType::Timer->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunTimerTask($timer->id), 'handle']);
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        self::assertSame($expected, $stub->refresh()->output());
        self::assertSame($applied->payload, $applied->fresh()->payload);
        self::assertTrue($sender->attemptSignalWithArguments('wake', [
            'message' => self::INPUT,
            'quantity' => PHP_INT_MIN,
        ])->retained());

        $this->expectNoKeyLookup();
        $snapshot = $run->fresh();
        $signals = collect(RunSignalView::forRun($snapshot));
        self::assertSame(self::PROTECTED, $signals->firstWhere('id', $signal->id)['arguments']);
        $snapshot->setRelation('signals', collect());
        $fallback = collect(RunSignalView::forRun($snapshot))->firstWhere('command_id', $receipt->commandId());
        self::assertSame(self::PROTECTED, $fallback['arguments']);
    }

    public function testOversizedProtectedSignalRetainsOnlyTypedRejectionAndKeyedIntent(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-signal-limit', self::TENANT)
            ->withPayloadProtection();
        $stub->start();
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => 256,
        ]);

        $sender = $stub->withRequestId('oversized-wake');
        $arguments = [
            'message' => str_repeat(self::INPUT, 60),
            'quantity' => 1,
        ];
        $first = $sender->attemptSignalWithArguments('wake', $arguments);
        self::assertSame('structural_limit_exceeded', $first->rejectionReason());
        $diagnostics = $first->payloadValues(
            ['structural_limit_kind', 'structural_limit_value', 'structural_limit_configured']
        );
        self::assertSame('payload_size', $diagnostics['structural_limit_kind']);
        self::assertGreaterThan(256, $diagnostics['structural_limit_value']);
        self::assertSame(256, $diagnostics['structural_limit_configured']);
        $command = $run->commands()
            ->findOrFail($first->commandId());
        self::assertNull($command->payload);
        self::assertNull($run->signals()->where('workflow_command_id', $command->id)->sole()->arguments);
        self::assertStringNotContainsString(self::INPUT, json_encode($command->context, JSON_THROW_ON_ERROR));

        $this->installKeys('new');
        self::assertTrue($sender->attemptSignalWithArguments('wake', $arguments)->retained());
        $arguments['quantity'] = 2;
        self::assertTrue($sender->attemptSignalWithArguments('wake', $arguments)->requestIdConflict());
        self::assertSame(2, $run->commands()->count());

        $this->installKeys('new', retainOld: false);
        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_key_unavailable');
        $sender->attemptSignalWithArguments('wake', $arguments);
    }

    #[DataProvider('storageModes')]
    public function testProtectedSignalWithStartCommitsOnePairAndBindsBothInputs(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-atomic-intake', self::TENANT)
            ->withPayloadProtection();
        $sender = $stub->withRequestId('combined');
        $arguments = [
            'message' => self::INPUT,
            'quantity' => PHP_INT_MIN,
        ];
        $startValue = self::INPUT . '-start';

        $first = $sender->attemptSignalWithStart('wake', $arguments, false, $startValue);
        self::assertTrue($first->startedNew() && $first->accepted());
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        self::assertSame(1, (int) $run->payload_protection_version);
        $start = $run->commands()
            ->findOrFail($first->startCommandId());
        $signal = $run->commands()
            ->findOrFail($first->commandId());
        self::assertSame($run->arguments, $start->payload);
        self::assertSame([false, $startValue], $start->payloadArguments());
        self::assertSame([self::INPUT, PHP_INT_MIN, null], $signal->payloadArguments());
        self::assertSame($first->intakeGroupId(), $start->intakeGroupId());
        self::assertSame($first->intakeGroupId(), $signal->intakeGroupId());
        $this->assertProtectedBytes($start->payload, $offload);
        $this->assertProtectedBytes($signal->payload, $offload);
        self::assertNotSame($start->payload, $signal->payload);

        $this->installKeys('new');
        $repeat = $sender->attemptSignalWithStart('wake', array_reverse($arguments, true), false, $startValue);
        self::assertTrue($repeat->retained() && $repeat->intentVerified());
        self::assertSame($first->commandId(), $repeat->commandId());
        self::assertSame($first->startCommandId(), $repeat->startCommandId());
        self::assertSame($first->intakeGroupId(), $repeat->intakeGroupId());
        $changedStart = $sender->attemptSignalWithStart('wake', $arguments, false, 'changed');
        self::assertTrue($changedStart->requestIdConflict());
        self::assertTrue($sender->attemptSignalWithArguments('wake', $arguments)->requestIdConflict());
        self::assertSame(2, $run->commands()->count());
        self::assertSame(1, $run->tasks()->count());

        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertSame([self::INPUT, PHP_INT_MIN, null, $startValue], $stub->refresh()->output());

        $nextCaller = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-atomic-intake', self::TENANT)
            ->withRequestId('next-combined');
        $next = $nextCaller->attemptSignalWithStart('wake', $arguments, false, 'next');
        self::assertTrue($next->startedNew());
        self::assertNotSame($run->id, $next->runId());
        $successor = $nextCaller->refresh()
            ->run();
        self::assertNotNull($successor);
        self::assertSame(1, (int) $successor->payload_protection_version);
        $this->assertProtectedBytes($successor->arguments, $offload);
        self::assertSame($run->id, $sender->attemptSignalWithStart('wake', $arguments, false, $startValue)->runId());
    }

    public function testProtectedSignalWithStartCanAdoptAnActiveRun(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-atomic-adoption', self::TENANT)
            ->withPayloadProtection();
        $stub->start(false, 'original');
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $requestedArguments = [true, self::INPUT . '-adoption'];
        $sender = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-atomic-adoption', self::TENANT)
            ->withRequestId('adoption');
        $result = $sender->attemptSignalWithStart(
            'wake',
            [
                'message' => self::INPUT,
                'quantity' => 1,
            ],
            ...$requestedArguments,
        );
        self::assertTrue($result->returnedExistingActive() && $result->accepted());
        $start = $run->commands()
            ->findOrFail($result->startCommandId());
        self::assertSame($requestedArguments, $start->payloadArguments());
        $this->assertProtectedBytes($start->payload, false);
        self::assertSame([false, 'original'], $run->fresh()->workflowArguments());
        self::assertSame(1, $run->tasks()->count());

        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertSame([self::INPUT, 1, null, 'original'], $stub->refresh()->output());
    }

    public function testProtectedSignalWithStartRejectionRetainsIdentityWithoutCreatingARun(): void
    {
        $this->installKeys('old');
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => 256,
        ]);
        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-atomic-refusal', self::TENANT)
            ->withPayloadProtection();
        $sender = $stub->withRequestId('combined-refused');
        $arguments = [
            'message' => self::INPUT,
            'quantity' => 1,
        ];
        $startValue = str_repeat(self::INPUT, 60);
        $result = $sender->attemptSignalWithStart('wake', $arguments, false, $startValue);
        self::assertSame('structural_limit_exceeded', $result->rejectionReason());
        self::assertSame('payload_size', $result->payloadValues(['structural_limit_kind'])['structural_limit_kind']);
        self::assertNull($result->startCommandId());
        self::assertNull($stub->refresh()->run());
        self::assertSame(0, WorkflowTask::query()->count());
        $command = WorkflowCommand::query()->findOrFail($result->commandId());
        self::assertNull($command->payload);
        self::assertNull($command->signalRecord()->sole()->arguments);
        self::assertStringNotContainsString(self::INPUT, json_encode($command->context, JSON_THROW_ON_ERROR));
        self::assertSame(1, WorkflowCommand::query()->count());

        $this->installKeys('new');
        $repeat = $sender->attemptSignalWithStart('wake', $arguments, false, $startValue);
        self::assertTrue($repeat->retained() && $repeat->intentVerified());
        self::assertSame($result->commandId(), $repeat->commandId());
        self::assertTrue($sender->attemptSignalWithStart('wake', $arguments, false, 'changed')->requestIdConflict());
        self::assertNull($stub->refresh()->run());
        self::assertSame(1, WorkflowCommand::query()->count());
    }

    public function testProtectedSignalWithStartRollsBackBothCommandsWhenSignalPersistenceFails(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-atomic-rollback', self::TENANT)
            ->withPayloadProtection();
        $sender = $stub->withRequestId('combined-rollback');
        $fault = true;
        WorkflowSignal::creating(static function () use (&$fault): void {
            if ($fault) {
                throw new RuntimeException('Injected signal persistence failure.');
            }
        });

        $arguments = [
            'message' => self::INPUT,
            'quantity' => 1,
        ];
        try {
            $sender->attemptSignalWithStart('wake', $arguments, false, self::INPUT);
            self::fail('The intake unexpectedly committed.');
        } catch (RuntimeException $exception) {
            self::assertSame('Injected signal persistence failure.', $exception->getMessage());
        }
        self::assertNull($stub->refresh()->run());
        self::assertSame(0, WorkflowCommand::query()->count());
        self::assertSame(0, WorkflowTask::query()->count());

        $fault = false;
        $retry = $sender->attemptSignalWithStart('wake', $arguments, false, self::INPUT);
        self::assertTrue($retry->startedNew() && $retry->accepted());
        self::assertSame(2, WorkflowCommand::query()->count());
        self::assertSame(1, WorkflowTask::query()->count());
    }

    #[DataProvider('storageModes')]
    public function testProtectedUpdateValidatesReplayedStateAndRetainsItsOutcome(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedUpdateWorkflow::class, 'protected-update', self::TENANT)
            ->withPayloadProtection();
        $stub->start();
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $root = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);

        $this->app->forgetInstance(PayloadProtectionKeys::class);
        try {
            $stub->submitUpdateWithArguments('record', [
                'message' => self::INPUT,
                'quantity' => PHP_INT_MIN,
            ]);
            self::fail('A keyless caller unexpectedly admitted a protected update.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_key_unavailable', $exception->getMessage());
        }
        self::assertSame(0, $run->updates()->count());
        $this->installKeys('old');

        $sender = $stub->withRequestId('protected-record');
        $arguments = [
            'message' => self::INPUT,
            'quantity' => PHP_INT_MIN,
        ];
        $receipt = $sender->submitUpdateWithArguments('record', $arguments);
        self::assertTrue($receipt->accepted());
        $command = $run->commands()
            ->findOrFail($receipt->commandId());
        $update = $run->updates()
            ->findOrFail($receipt->updateId());
        $input = $update->arguments;
        self::assertSame($input, $command->payload);
        self::assertSame([self::INPUT, PHP_INT_MIN], $command->payloadArguments());
        self::assertSame([self::INPUT, PHP_INT_MIN], $update->updateArguments());
        $this->assertProtectedBytes($input, $offload);
        self::assertNotSame(
            CommandIntent::digest(CommandType::Update, 'record', [self::INPUT, PHP_INT_MIN]),
            $command->intent_digest
        );

        $this->installKeys('new');
        $again = $sender->submitUpdateWithArguments('record', array_reverse($arguments, true));
        self::assertTrue($again->retained() && $again->intentVerified());
        self::assertSame($receipt->updateId(), $again->updateId());
        self::assertTrue($sender->submitUpdateWithArguments('record', [
            'message' => self::INPUT,
            'quantity' => 0,
        ])->requestIdConflict());

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        $expected = [self::INPUT, PHP_INT_MIN, AvroBinaryValue::fromBytes("\x00\xff"), null];
        $outcome = $stub->inspectUpdate($update->id);
        self::assertTrue($outcome->completed());
        self::assertEquals($expected, $outcome->result());
        $operatorOutcome = CommandResponse::payload($outcome);
        self::assertSame(self::PROTECTED, $operatorOutcome['result']);
        self::assertNull($operatorOutcome['result_envelope']);
        $update->refresh();
        self::assertSame($input, $update->arguments);
        $this->assertProtectedBytes($update->result, $offload);
        $receipt = $sender->attemptUpdateWithArguments('record', $arguments);
        self::assertTrue($receipt->retained() && $receipt->completed());
        self::assertEquals($expected, $receipt->result());
        self::assertSame($outcome->resultEnvelope(), $receipt->resultEnvelope());

        $accepted = $run->historyEvents()
            ->where('event_type', HistoryEventType::UpdateAccepted->value)->sole();
        $applied = $run->historyEvents()
            ->where('event_type', HistoryEventType::UpdateApplied->value)->sole();
        $completed = $run->historyEvents()
            ->where('event_type', HistoryEventType::UpdateCompleted->value)->sole();
        self::assertSame($accepted->payload['arguments'], $applied->payload['arguments']);
        $resultFrame = ExternalPayloads::resolveStoredPayload($update->result, 'avro', self::TENANT);
        self::assertSame(
            $resultFrame,
            ExternalPayloads::payloadBlob($completed->payload['result'], 'avro', self::TENANT)
        );
        $reader = new PayloadProtection([
            'new' => str_repeat('n', 32),
        ]);
        self::assertEquals(
            $expected,
            $reader->open($resultFrame, new PayloadProtectionContext(self::TENANT, 'update_result'))
        );

        // The validator must replay the previous protected application and its side effect.
        $rejected = $stub->withRequestId('duplicate-business-value')
            ->submitUpdateWithArguments('record', $arguments);
        self::assertTrue($rejected->rejectedByValidator());
        self::assertSame('Protected update validation rejected.', $rejected->rejectionMessage());
        $rejectedRow = $run->updates()
            ->findOrFail($rejected->updateId());
        self::assertNull($rejectedRow->arguments);
        self::assertNull($rejectedRow->command->payload);
        $refusedEvent = $run->historyEvents()
            ->where('event_type', HistoryEventType::UpdateRejected->value)->sole();
        self::assertStringNotContainsString(self::INPUT, json_encode($refusedEvent->payload, JSON_THROW_ON_ERROR));

        $this->expectNoKeyLookup();
        $snapshot = collect(RunUpdateView::forRun($run->fresh()))->firstWhere('id', $update->id);
        self::assertSame(self::PROTECTED, $snapshot['arguments']);
        self::assertSame(self::PROTECTED, $snapshot['result']);
        config([
            'workflows.webhook_auth.method' => 'none',
        ]);
        Webhooks::routes([
            'protected-update-fixture' => TestProtectedUpdateWorkflow::class,
        ]);
        $instance = '/webhooks/instances/' . $stub->id();
        foreach ([$instance, $instance . '/runs/' . $run->id] as $path) {
            $this->getJson($path . '/updates/' . $update->id)
                ->assertStatus(200)
                ->assertJsonPath('update_status', 'completed')
                ->assertJsonPath('result.$type', 'protected')
                ->assertJsonPath('result.version', 1)
                ->assertJsonPath('result_envelope', null);
            $this->postJson($path . '/updates/record', [
                'arguments' => $arguments,
            ])->assertStatus(409)
                ->assertJsonPath('reason', 'payload_envelope_unsupported');
        }
        $refusal = (new DefaultWorkflowControlPlane())->update($stub->id(), 'record', [
            'namespace' => self::TENANT,
            'request_id' => 'protected-record',
            'arguments' => $arguments,
        ]);
        self::assertSame(409, $refusal['status']);
        self::assertSame('payload_envelope_unsupported', $refusal['reason']);
        self::assertNull($refusal['update_id']);
        self::assertSame(2, $run->updates()->count());

        $this->installKeys('new');
        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $stub->signal('finish');
        $finish = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($finish->id), 'handle']);
        self::assertSame([self::INPUT], $stub->refresh()->output());
    }

    public function testOversizedProtectedUpdateResultLeavesNoAppliedEvent(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedUpdateWorkflow::class, 'protected-update-result-limit', self::TENANT)
            ->withPayloadProtection();
        $stub->start();
        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        $root = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => 256,
        ]);

        $receipt = $stub->submitUpdateWithArguments('large-result', [
            'message' => self::INPUT,
        ]);
        self::assertTrue($receipt->accepted());
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);

        $outcome = $stub->inspectUpdate($receipt->updateId());
        self::assertTrue($outcome->failed());
        self::assertNull($outcome->resultEnvelope());
        self::assertSame(
            0,
            $run->historyEvents()
                ->where('event_type', HistoryEventType::UpdateApplied->value)->count()
        );

        $stub->signal('finish');
        $finish = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($finish->id), 'handle']);
        self::assertSame([], $stub->refresh()->output());
    }

    #[DataProvider('storageModes')]
    public function testProtectedQueryReplaysInProcessAndRefusesPlaintextTransports(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedUpdateWorkflow::class, 'protected-query', self::TENANT)
            ->withPayloadProtection();
        $stub->start();
        $run = $stub->run();
        self::assertNotNull($run);
        $root = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);

        self::assertTrue($stub->submitUpdateWithArguments('record', [self::INPUT, PHP_INT_MIN])->accepted());
        $resume = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $history = $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->toArray();
        $commandCount = $run->commands()
            ->count();
        $taskCount = $run->tasks()
            ->count();

        $context = [
            'kind' => 'private query ☃',
            'floor' => PHP_INT_MIN,
            'null' => null,
        ];
        $this->installKeys('new');
        $this->assertSame(
            ['ready', [self::INPUT], $context],
            WorkflowStub::loadRun($run->id, self::TENANT)->queryWithArguments('preview', [
                'context' => $context,
            ]),
        );

        config([
            'workflows.webhook_auth.method' => 'none',
        ]);
        Webhooks::routes([
            'protected-query-fixture' => TestProtectedUpdateWorkflow::class,
        ]);
        $instance = '/webhooks/instances/' . $stub->id();
        foreach ([$instance, $instance . '/runs/' . $run->id] as $path) {
            $this->postJson($path . '/queries/preview', [
                'arguments' => [
                    'context' => $context,
                ],
            ])
                ->assertStatus(409)
                ->assertJsonPath('reason', 'payload_envelope_unsupported')
                ->assertJsonMissingPath('result')
                ->assertJsonMissingPath('result_envelope');
        }
        $response = (new DefaultWorkflowControlPlane())->query($stub->id(), 'preview', [
            'namespace' => self::TENANT,
            'arguments' => [
                'context' => $context,
            ],
        ]);
        self::assertSame(409, $response['status']);
        self::assertSame('payload_envelope_unsupported', $response['reason']);
        self::assertNull($response['result']);
        self::assertArrayNotHasKey('result_envelope', $response);

        $this->installKeys('new', retainOld: false);
        try {
            $stub->query('preview', $context);
            self::fail('A caller without the retained key unexpectedly replayed a protected run.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_key_unavailable', $exception->getMessage());
        }

        self::assertEquals($history, $run->historyEvents()->orderBy('sequence')->get()->toArray());
        self::assertSame($commandCount, $run->commands()->count());
        self::assertSame($taskCount, $run->tasks()->count());
    }

    public function testUnsupportedIntakeCannotRecordArgumentsOnAProtectedRun(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-intake', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT);

        try {
            $stub->attemptRuntimeSignalWithArguments(WorkflowStub::MESSAGE_STREAM_RUNTIME_SIGNAL, [self::INPUT]);
            self::fail('The unsupported operation unexpectedly admitted business arguments.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_envelope_unsupported', $exception->getMessage());
        }

        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        self::assertSame(1, $run->commands()->count());
    }

    #[DataProvider('storageModes')]
    public function testPlaintextTransportsCannotWriteStartOrSignalArgumentsOnProtectedRuns(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $originalStorage = $offload ? $this->app->make(ExternalPayloadStoragePolicy::class) : null;
        $this->installKeys('old');
        config([
            'workflows.v2.namespace' => self::TENANT,
            'workflows.webhook_auth.method' => 'none',
        ]);
        Webhooks::routes([
            'protected-ingress-fixture' => TestProtectedSignalWorkflow::class,
        ]);

        $stub = WorkflowStub::make(TestProtectedSignalWorkflow::class, 'protected-ingress')->withPayloadProtection();
        $start = $stub->start(false, 'original');
        $run = $stub->run();
        self::assertNotNull($run);
        self::assertSame($start->runId(), $run->id);
        $startPayload = $run->arguments;
        $arguments = [
            'message' => self::INPUT,
            'quantity' => PHP_INT_MIN,
        ];
        $sender = $stub->withRequestId('protected-ingress-signal');
        $signal = $sender->attemptSignalWithArguments('wake', $arguments);
        self::assertTrue($signal->accepted());
        $historyCount = $run->historyEvents()
            ->count();
        $taskCount = $run->tasks()
            ->count();

        $this->expectNoKeyLookup();
        $storage = $this->createMock(ExternalPayloadStoragePolicy::class);
        $storage->expects(self::never())->method('driverFor');
        $storage->expects(self::never())->method('thresholdBytesFor');
        $this->app->instance(ExternalPayloadStoragePolicy::class, $storage);

        $header = [
            'X-Request-Id' => 'protected-ingress-signal',
        ];
        $instancePath = '/webhooks/instances/' . $stub->id();
        foreach ([$instancePath, $instancePath . '/runs/' . $run->id] as $path) {
            $this->postJson($path . '/signals/wake', [
                'arguments' => $arguments,
            ], $header)
                ->assertStatus(409)
                ->assertJsonPath('reason', 'payload_envelope_unsupported');
        }

        $startPath = '/webhooks/start/protected-ingress-fixture';
        $rawStart = [
            'workflow_id' => $stub->id(),
            'pause' => false,
            'startValue' => self::INPUT,
        ];
        $this->postJson($startPath, $rawStart)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'payload_envelope_unsupported');
        $this->postJson($startPath . '/signals/wake', $rawStart + [
            'signal_arguments' => $arguments,
        ], $header)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'payload_envelope_unsupported');

        $control = new DefaultWorkflowControlPlane();
        $scope = [
            'namespace' => self::TENANT,
            'command_context' => CommandContext::phpApi(),
        ];
        $startRefusal = $control->start($run->workflow_type, $stub->id(), $scope + [
            'arguments' => Avro::serialize([false, self::INPUT]),
        ]);
        self::assertSame(409, $startRefusal['status']);
        self::assertSame('payload_envelope_unsupported', $startRefusal['reason']);
        self::assertSame($run->id, $startRefusal['workflow_run_id']);
        $signalRefusal = $control->signal($stub->id(), 'wake', $scope + [
            'arguments' => $arguments,
        ]);
        self::assertSame(409, $signalRefusal['status']);
        self::assertSame('payload_envelope_unsupported', $signalRefusal['reason']);
        self::assertNull($signalRefusal['workflow_command_id']);
        self::assertFalse($control->describe($stub->id(), $scope)['actions']['can_signal']);

        self::assertSame($startPayload, $run->fresh()->arguments);
        self::assertSame($historyCount, $run->historyEvents()->count());
        self::assertSame($taskCount, $run->tasks()->count());
        self::assertSame(2, $run->commands()->count());
        self::assertSame(1, $run->signals()->count());

        if ($originalStorage !== null) {
            $this->app->instance(ExternalPayloadStoragePolicy::class, $originalStorage);
        } else {
            $this->app->forgetInstance(ExternalPayloadStoragePolicy::class);
        }
        $this->installKeys('new');
        $retry = $sender->attemptSignalWithArguments('wake', $arguments);
        self::assertTrue($retry->retained() && $retry->intentVerified());
        self::assertSame($signal->commandId(), $retry->commandId());
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertSame([self::INPUT, PHP_INT_MIN, null, 'original'], $stub->refresh()->output());

        // Plaintext intake cannot replace a terminal protected generation.
        $this->postJson($startPath . '/signals/wake', $rawStart + [
            'signal_arguments' => $arguments,
        ])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'payload_envelope_unsupported');
        self::assertSame($run->id, $stub->refresh()->runId());
        self::assertSame(1, $run->instance->runs()->count());
    }

    #[DataProvider('storageModes')]
    public function testProtectedContinuationReusesInputCopiesAndRetainedMessageCiphertext(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedContinuationWorkflow::class, 'protected-continue', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT, PHP_INT_MIN, new StartOptions(executionTimeoutSeconds: 70, runTimeoutSeconds: 20));
        $predecessor = $stub->run();
        self::assertNotNull($predecessor);
        $root = $predecessor->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();

        $updateValue = 'private update 漢';
        $updateSender = $stub->withRequestId('update-across-continuation');
        $updateReceipt = $updateSender->submitUpdateWithArguments('record', [$updateValue]);
        self::assertTrue($updateReceipt->accepted());
        $update = $predecessor->updates()
            ->findOrFail($updateReceipt->updateId());
        $recordedUpdate = $update->arguments;
        $this->assertProtectedBytes($recordedUpdate, $offload);

        $message = 'private signal ☃';
        $sender = $stub->withRequestId('retained-across-continuation');
        $admission = $sender->attemptSignalWithArguments('wake', [$message]);
        self::assertTrue($admission->accepted());
        $signal = $predecessor->signals()
            ->sole();
        $recordedSignal = $signal->arguments;
        $this->assertProtectedBytes($recordedSignal, $offload);

        $this->installKeys('new');
        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $this->travel(2)
            ->seconds();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);

        $successor = $stub->run();
        self::assertNotNull($successor);
        self::assertNotSame($predecessor->id, $successor->id);
        self::assertSame(2, (int) $successor->run_number);
        self::assertSame(1, (int) $successor->payload_protection_version);
        self::assertSame('continued', $predecessor->fresh()->closed_reason);
        self::assertNull($predecessor->fresh()->workflowOutput());
        self::assertTrue($successor->execution_deadline_at->equalTo($predecessor->execution_deadline_at));
        self::assertTrue($successor->run_deadline_at->greaterThan($predecessor->run_deadline_at));
        $this->assertProtectedBytes($successor->arguments, $offload);

        $command = $successor->commands()
            ->where('command_type', CommandType::Start->value)->sole();
        self::assertSame($successor->arguments, $command->payload);
        self::assertSame([self::INPUT, PHP_INT_MIN, 1], $command->payloadArguments());
        $frame = ExternalPayloads::resolveStoredPayload($successor->arguments, 'avro', self::TENANT);
        $newReader = new PayloadProtection([
            'new' => str_repeat('n', 32),
        ]);
        self::assertSame(
            [self::INPUT, PHP_INT_MIN, 1],
            $newReader->open($frame, new PayloadProtectionContext(self::TENANT, 'workflow_input')),
        );
        foreach ([HistoryEventType::StartAccepted, HistoryEventType::WorkflowStarted] as $type) {
            $event = $successor->historyEvents()
                ->where('event_type', $type->value)
                ->sole();
            self::assertSame('avro', $event->payload['command']['payload_codec']);
            self::assertSame(
                $frame,
                ExternalPayloads::payloadBlob($event->payload['command']['payload'], 'avro', self::TENANT),
            );
        }

        $signal->refresh();
        $update->refresh();
        self::assertSame($recordedSignal, $signal->arguments);
        self::assertSame($successor->id, $signal->workflow_run_id);
        self::assertSame($recordedUpdate, $update->arguments);
        self::assertSame($successor->id, $update->workflow_run_id);
        $admissions = $successor->historyEvents()
            ->whereIn('event_type', [HistoryEventType::SignalReceived->value, HistoryEventType::UpdateAccepted->value])
            ->orderBy('sequence')
            ->get();
        self::assertSame(
            [$updateReceipt->commandId(), $admission->commandId()],
            $admissions->pluck('workflow_command_id')
                ->all()
        );
        self::assertEquals(
            ExternalPayloads::historyValue($recordedUpdate, 'avro', self::TENANT),
            $admissions[0]->payload['arguments'],
        );
        $retry = $sender->attemptSignalWithArguments('wake', [$message]);
        self::assertTrue($retry->retained() && $retry->intentVerified());
        self::assertSame($admission->commandId(), $retry->commandId());
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);
        self::assertSame(2, $predecessor->instance->runs()->count());

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $next = $successor->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($next->id), 'handle']);
        $updateRetry = $updateSender->attemptUpdateWithArguments('record', [$updateValue]);
        self::assertTrue($updateRetry->retained() && $updateRetry->intentVerified() && $updateRetry->completed());
        self::assertSame($updateReceipt->updateId(), $updateRetry->updateId());
        self::assertSame($updateValue, $updateRetry->result());
        self::assertSame([
            'input' => self::INPUT,
            'number' => PHP_INT_MIN,
            'generation' => 1,
            'signal' => $message,
            'update' => $updateValue,
            'optional' => null,
        ], $stub->refresh()
            ->output());
    }

    public function testProtectedContinuationChecksEnvelopeSizeBeforeExternalStorage(): void
    {
        $this->useExternalStorage();
        $this->installKeys('old');
        $stub = WorkflowStub::make(
            TestContinueAsNewLargePayloadWorkflow::class,
            'protected-continue-limit',
            self::TENANT
        )
            ->withPayloadProtection();
        $stub->start(str_repeat(self::INPUT, 100));
        $run = $stub->run();
        self::assertNotNull($run);
        $driver = $this->app->make(ExternalPayloadStoragePolicy::class)->driverFor(self::TENANT);
        self::assertNotNull($driver);
        $readOnly = $this->createMock(ExternalPayloadStorageDriver::class);
        $readOnly->expects(self::never())->method('put');
        $readOnly->method('get')
            ->willReturnCallback($driver->get(...));
        $policy = $this->createStub(ExternalPayloadStoragePolicy::class);
        $policy->method('driverFor')
            ->willReturn($readOnly);
        $policy->method('thresholdBytesFor')
            ->willReturn(1);
        $this->app->instance(ExternalPayloadStoragePolicy::class, $policy);
        ExternalPayloadStorage::flushVerifiedCache();
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => 1024,
        ]);

        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertTrue($stub->refresh()->failed());
        self::assertSame(1, $run->instance->runs()->count());
        $failure = $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowFailed->value)->sole();
        self::assertSame('payload_size', $failure->payload['structural_limit_kind']);
    }

    #[DataProvider('storageModes')]
    public function testProtectedChildRetriesAndParentWaitsForRetainedResultKey(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('new');
        $stub = WorkflowStub::make(TestProtectedChildParentWorkflow::class, 'protected-child-retry', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT, PHP_INT_MIN);
        $parent = $stub->run();
        self::assertNotNull($parent);
        $root = $parent->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);

        $first = $parent->childLinks()
            ->sole()
->childRun;
        self::assertNotNull($first);
        self::assertSame(self::TENANT, $first->namespace);
        self::assertSame(1, (int) $first->payload_protection_version);
        $input = $first->arguments;
        $this->assertProtectedBytes($input, $offload);
        self::assertSame($input, $first->commands()->sole()->payload);
        $admission = $first->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowStarted->value)->sole();
        self::assertEquals(
            ExternalPayloads::historyValue($input, 'avro', self::TENANT),
            $admission->payload['command']['payload'],
        );
        $call = WorkflowChildCall::query()->where('parent_workflow_run_id', $parent->id)->sole();
        self::assertSame($input, $call->arguments['payload']);
        $call->forceFill([
            'retry_policy' => [
                'max_attempts' => 2,
            ],
        ])->save();

        $this->installKeys('old');
        $firstTask = $first->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($firstTask->id), 'handle']);
        self::assertSame('failed', $first->fresh()->status->value);
        $retry = $first->instance->runs()
            ->where('run_number', 2)
            ->sole();
        self::assertSame(1, (int) $retry->payload_protection_version);
        self::assertSame($input, $retry->arguments);
        $retryTask = $retry->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($retryTask->id), 'handle']);
        $result = $retry->fresh()
->output;
        $this->assertProtectedBytes($result, $offload);
        $resolution = $parent->historyEvents()
            ->where('event_type', HistoryEventType::ChildRunCompleted->value)->sole();
        self::assertEquals(
            ExternalPayloads::historyValue($result, 'avro', self::TENANT),
            $resolution->payload['output'],
        );

        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $this->installKeys('new', retainOld: false);
        $resume = $parent->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        self::assertSame(TaskStatus::Ready, $resume->fresh()->status);
        self::assertSame('payload_key_unavailable', $resume->fresh()->last_error);
        self::assertNull($parent->fresh()->output);

        $this->installKeys('new');
        $this->travel(61)
            ->seconds();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        $expected = [self::INPUT, PHP_INT_MIN, AvroBinaryValue::fromBytes("\x00\xff"), null];
        self::assertEquals($expected, $stub->refresh()->output());
        self::assertEquals($expected, $stub->query('result'));

        // The retained parent result has enough authority for cold replay without the child row.
        $snapshot = $resolution->replicate();
        $payload = $snapshot->payload;
        unset($payload['child_workflow_run_id']);
        $snapshot->payload = $payload;
        self::assertEquals($expected, ChildRunHistory::outputForResolution($snapshot, parentRun: $parent));
        $payload['output'] = Avro::serialize($expected);
        $snapshot->payload = $payload;
        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_protection_required');
        ChildRunHistory::outputForResolution($snapshot, parentRun: $parent);
    }

    #[DataProvider('protectedChildModes')]
    public function testProtectedChildStartHandlesAndParallelChildren(string $mode, bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedChildParentWorkflow::class, 'protected-child-' . $mode, self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT, PHP_INT_MIN, $mode);
        $parent = $stub->run();
        self::assertNotNull($parent);
        $root = $parent->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->app->call([new RunWorkflowTask($root->id), 'handle']);
        $children = $parent->childLinks()
            ->with('childRun')
            ->orderBy('sequence')
            ->get();
        self::assertCount($mode === 'parallel' ? 2 : 1, $children);
        foreach ($children as $link) {
            self::assertSame(1, (int) $link->childRun->payload_protection_version);
            $task = $link->childRun->tasks()
                ->where('task_type', TaskType::Workflow->value)->sole();
            $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        }
        $this->app->forgetInstance(WorkflowContinuationCache::class);
        $resume = $parent->tasks()
            ->where('task_type', TaskType::Workflow->value)->where('status', TaskStatus::Ready->value)->sole();
        $this->app->call([new RunWorkflowTask($resume->id), 'handle']);
        $expected = [self::INPUT, PHP_INT_MIN, AvroBinaryValue::fromBytes("\x00\xff"), null];
        if ($mode === 'parallel') {
            $second = $expected;
            $second[0] .= ' 2';
            $expected = [$expected, $second];
        }
        self::assertEquals($expected, $stub->refresh()->output());
        self::assertEquals($expected, $stub->query('result'));
    }

    #[DataProvider('storageModes')]
    public function testProtectedScheduleStartsOpaqueAndPreservesTypedInput(bool $offload): void
    {
        if ($offload) {
            $this->useExternalStorage();
        }
        $this->installKeys('old');
        $originalStorage = $offload ? $this->app->make(ExternalPayloadStoragePolicy::class) : null;
        $input = [self::INPUT, PHP_INT_MIN];
        $schedule = ScheduleManager::create(
            'protected-template',
            TestProtectedChildWorkflow::class,
            '*/5 * * * *',
            $input,
            maxRuns: 3,
            namespace: self::TENANT,
            executionTimeoutSeconds: 180,
            runTimeoutSeconds: 120,
            protectPayloads: true,
        );
        self::assertArrayNotHasKey('input', $schedule->action);
        self::assertNull($schedule->workflow_arguments);
        $stored = $schedule->action['protected_input'];
        $this->assertProtectedBytes($stored, $offload);
        self::assertSame(self::PROTECTED, ScheduleManager::describe($schedule)->action['input']);
        self::assertArrayNotHasKey('protected_input', ScheduleManager::describe($schedule)->action);
        $created = $schedule->historyEvents()
            ->sole();
        self::assertEquals($schedule->action, $created->payload['action']);

        // An unchanged action keeps its stored envelope, even after the write key rotates.
        $this->installKeys('new');
        $action = $schedule->action;
        unset($action['payload_protection_version'], $action['protected_input']);
        $action['input'] = $input;
        ScheduleManager::update($schedule, action: $action, protectPayloads: true);
        self::assertSame($stored, $schedule->fresh()->action['protected_input']);
        self::assertSame(1, $schedule->historyEvents()->count());

        $this->expectNoKeyLookup();
        $storage = $this->createMock(ExternalPayloadStoragePolicy::class);
        $storage->expects(self::never())->method('driverFor');
        $this->app->instance(ExternalPayloadStoragePolicy::class, $storage);
        ScheduleManager::update($schedule, notes: 'Operator metadata');
        $occurrence = $schedule->next_fire_at;
        self::assertNotNull($occurrence);
        $this->travelTo($occurrence);
        $trigger = ScheduleManager::triggerDetailed($schedule, occurrenceTime: $occurrence);
        self::assertSame('triggered', $trigger->outcome);
        self::assertNotNull($trigger->runId);
        self::assertSame('skipped', ScheduleManager::triggerDetailed($schedule, occurrenceTime: $occurrence)->outcome);
        self::assertSame(1, (int) $schedule->fresh()->fires_count);
        self::assertSame(2, (int) $schedule->fresh()->remaining_actions);

        $stub = WorkflowStub::loadRun($trigger->runId, self::TENANT);
        $run = $stub->run();
        self::assertNotNull($run);
        self::assertSame(1, (int) $run->payload_protection_version);
        self::assertSame($stored, $run->arguments);
        self::assertSame($stored, $run->commands()->sole()->payload);
        self::assertTrue($occurrence->copy()->addSeconds(180)->equalTo($run->execution_deadline_at));
        self::assertTrue($occurrence->copy()->addSeconds(120)->equalTo($run->run_deadline_at));
        $started = $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowStarted->value)->sole();
        self::assertEquals(
            ExternalPayloads::historyValue($stored, 'avro', self::TENANT),
            $started->payload['command']['payload'],
        );

        if ($originalStorage !== null) {
            $this->app->instance(ExternalPayloadStoragePolicy::class, $originalStorage);
        } else {
            $this->app->forgetInstance(ExternalPayloadStoragePolicy::class);
        }
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $this->installKeys('new', retainOld: false);
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertSame(TaskStatus::Ready, $task->fresh()->status);
        self::assertSame('payload_key_unavailable', $task->fresh()->last_error);
        $this->installKeys('new');
        $this->travel(61)
            ->seconds();
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        self::assertEquals(
            [self::INPUT, PHP_INT_MIN, AvroBinaryValue::fromBytes("\x00\xff"), null],
            $stub->refresh()
                ->output(),
        );
    }

    public function testProtectedScheduleRefusesStalePlaintextReplacementAndIncompatibleStarters(): void
    {
        $this->installKeys('old');
        $schedule = ScheduleManager::create(
            'protected-replacement',
            TestProtectedChildWorkflow::class,
            '*/5 * * * *',
            ['original legacy value', 1],
            namespace: self::TENANT,
        );
        $stale = $schedule->fresh();
        $action = $schedule->action;
        $action['input'] = [self::INPUT, PHP_INT_MIN];
        ScheduleManager::update($schedule, action: $action, protectPayloads: true);
        $stored = $schedule->action['protected_input'];
        $this->expectNoKeyLookup();
        try {
            ScheduleManager::update($stale, action: $action);
            self::fail('The stale action unexpectedly replaced protected input.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_protection_required', $exception->getMessage());
        }
        self::assertSame($stored, $schedule->fresh()->action['protected_input']);
        self::assertArrayNotHasKey('input', $schedule->fresh()->action);
        $updated = $schedule->historyEvents()
            ->where('event_type', HistoryEventType::ScheduleUpdated->value)->sole();
        self::assertArrayNotHasKey('input', $updated->payload['action']);

        $starter = $this->createMock(ScheduleWorkflowStarter::class);
        $starter->expects(self::never())->method('start');
        $this->app->instance(ScheduleWorkflowStarter::class, $starter);
        try {
            ScheduleManager::triggerDetailed($schedule);
            self::fail('An incompatible starter unexpectedly received protected input.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_envelope_unsupported', $exception->getMessage());
        }

        $this->app->instance(ScheduleWorkflowStarter::class, new PhpClassScheduleStarter());
        $tampered = $schedule->action;
        $tampered['protected_input'] = Avro::serialize([self::INPUT, PHP_INT_MIN]);
        $schedule->forceFill([
            'action' => $tampered,
        ])->save();
        try {
            ScheduleManager::triggerDetailed($schedule);
            self::fail('A substituted plaintext frame unexpectedly started.');
        } catch (PayloadProtectionException $exception) {
            self::assertSame('payload_protection_required', $exception->getMessage());
        }
        self::assertSame(0, (int) $schedule->fresh()->fires_count);
        self::assertNull($schedule->fresh()->latest_workflow_instance_id);
    }

    public function testProtectedScheduleChecksNewSizeLimitWithoutReadingExternalPayload(): void
    {
        $this->useExternalStorage();
        $this->installKeys('old');
        $schedule = ScheduleManager::create(
            'protected-template-size',
            TestProtectedChildWorkflow::class,
            '*/5 * * * *',
            [str_repeat(self::INPUT, 100), PHP_INT_MIN],
            namespace: self::TENANT,
            protectPayloads: true,
        );
        $stored = $schedule->action['protected_input'];
        self::assertLessThan(1024, strlen($stored));
        self::assertGreaterThan(1024, ExternalPayloads::storedEnvelope($stored)['external_storage']['size_bytes']);
        config([
            'workflows.v2.structural_limits.payload_size_bytes' => 1024,
        ]);
        $this->expectNoKeyLookup();
        $storage = $this->createMock(ExternalPayloadStoragePolicy::class);
        $storage->expects(self::never())->method('driverFor');
        $this->app->instance(ExternalPayloadStoragePolicy::class, $storage);

        try {
            ScheduleManager::triggerDetailed($schedule);
            self::fail('The oversized scheduled payload unexpectedly started.');
        } catch (StructuralLimitExceededException $exception) {
            self::assertSame('payload_size', $exception->limitKind->value);
        }
        self::assertSame(0, (int) $schedule->fresh()->fires_count);
        self::assertNull($schedule->fresh()->latest_workflow_instance_id);
    }

    public static function protectedChildModes(): iterable
    {
        yield 'start handle' => ['start', false];
        yield 'parallel offload' => ['parallel', true];
    }

    public static function storageModes(): iterable
    {
        yield 'inline' => [false];
        yield 'external' => [true];
    }

    private function installKeys(string $active, bool $retainOld = true): void
    {
        $keys = $this->createMock(PayloadProtectionKeys::class);
        $keys->method('forNamespace')
            ->with(self::TENANT)->willReturn(new PayloadProtection([
                ...($retainOld ? [
                    'old' => str_repeat('o', 32),
                ] : []),
                'new' => str_repeat('n', 32),
            ], $active, allowPlaintext: true));
        $this->app->instance(PayloadProtectionKeys::class, $keys);
    }

    private function useExternalStorage(): void
    {
        $directory = sys_get_temp_dir() . '/workflow-protected-payload-' . Str::ulid();
        $driver = new LocalFilesystemExternalPayloadStorage($directory);
        $policy = $this->createStub(ExternalPayloadStoragePolicy::class);
        $policy->method('driverFor')
            ->willReturn($driver);
        $policy->method('thresholdBytesFor')
            ->willReturn(1);
        $this->app->instance(ExternalPayloadStoragePolicy::class, $policy);
        $this->beforeApplicationDestroyed(static function () use ($directory): void {
            ExternalPayloadStorage::flushVerifiedCache();
            (new Filesystem())->deleteDirectory($directory);
        });
    }

    private function expectNoKeyLookup(): void
    {
        $provider = $this->createMock(PayloadProtectionKeys::class);
        $provider->expects(self::never())->method('forNamespace');
        $this->app->instance(PayloadProtectionKeys::class, $provider);
    }

    private function assertProtectedBytes(string $stored, bool $offload): void
    {
        self::assertSame($offload, ExternalPayloads::isStoredReference($stored));
        $frame = ExternalPayloads::resolveStoredPayload($stored, 'avro', self::TENANT);
        self::assertTrue(PayloadProtection::hasFrame($frame));
        self::assertStringNotContainsString(self::INPUT, (string) base64_decode($frame, true));
    }
}
