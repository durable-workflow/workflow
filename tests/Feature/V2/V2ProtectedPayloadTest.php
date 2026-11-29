<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Fixtures\V2\TestProtectedPayloadWorkflow;
use Tests\TestCase;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\PayloadProtection;
use Workflow\Serializers\PayloadProtectionContext;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\Contracts\ExternalPayloadStoragePolicy;
use Workflow\V2\Contracts\PayloadProtectionKeys;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunTimerTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\ExternalPayloadStorage;
use Workflow\V2\Support\LocalFilesystemExternalPayloadStorage;
use Workflow\V2\Support\WorkflowContinuationCache;
use Workflow\V2\WorkflowStub;

#[RequiresPhpExtension('sodium')]
final class V2ProtectedPayloadTest extends TestCase
{
    private const TENANT = 'payload-residency-test';

    private const INPUT = 'private-world-τεστ-🧪';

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

    public function testUnsupportedIntakeCannotRecordArgumentsOnAProtectedRun(): void
    {
        $this->installKeys('old');
        $stub = WorkflowStub::make(TestProtectedPayloadWorkflow::class, 'protected-intake', self::TENANT)
            ->withPayloadProtection();
        $stub->start(self::INPUT);

        foreach ([
            static fn () => $stub->signal('wake', self::INPUT),
            static fn () => $stub->attemptUpdate('change', self::INPUT),
        ] as $operation) {
            try {
                $operation();
                self::fail('The unsupported operation unexpectedly admitted business arguments.');
            } catch (PayloadProtectionException $exception) {
                self::assertSame('payload_envelope_unsupported', $exception->getMessage());
            }
        }

        $run = $stub->refresh()
            ->run();
        self::assertNotNull($run);
        self::assertSame(1, $run->commands()->count());
    }

    public static function storageModes(): iterable
    {
        yield 'inline' => [false];
        yield 'external' => [true];
    }

    private function installKeys(string $active): void
    {
        $keys = $this->createMock(PayloadProtectionKeys::class);
        $keys->method('forNamespace')
            ->with(self::TENANT)->willReturn(new PayloadProtection([
                'old' => str_repeat('o', 32),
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

    private function assertProtectedBytes(string $stored, bool $offload): void
    {
        self::assertSame($offload, ExternalPayloads::isStoredReference($stored));
        $frame = ExternalPayloads::resolveStoredPayload($stored, 'avro', self::TENANT);
        self::assertTrue(PayloadProtection::hasFrame($frame));
        self::assertStringNotContainsString(self::INPUT, (string) base64_decode($frame, true));
    }
}
