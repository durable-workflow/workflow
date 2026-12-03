<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroMapValue;
use Workflow\UpdateMethod;
use Workflow\V2\Activity;
use function Workflow\V2\activity;
use Workflow\V2\Attributes\Signal;
use function Workflow\V2\child;
use Workflow\V2\Contracts\ExternalPayloadStorageDriver;
use Workflow\V2\Contracts\ExternalPayloadStoragePolicy;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use function Workflow\V2\signal;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\ExternalPayloadStorage;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\ReplayDiff;
use Workflow\V2\Support\RunTaskView;
use Workflow\V2\TaskWatchdog;
use Workflow\V2\Workflow;
use Workflow\V2\WorkflowStub;

final class V2RecordedPayloadRecoveryTest extends TestCase
{
    protected function tearDown(): void
    {
        ExternalPayloadStorage::flushVerifiedCache();
        parent::tearDown();
    }

    #[DataProvider('externalBoundaries')]
    public function testRestoringOriginalBytesRecoversTheSameRun(
        string $caseId,
        HistoryEventType $eventType,
        string $field,
        bool $wrongSize = false,
    ): void {
        $storage = new PayloadRecoveryStorage();
        $this->app->instance(ExternalPayloadStoragePolicy::class, $storage);
        $signal = $eventType === HistoryEventType::SignalReceived;
        [$stub, $run] = $this->startRun(ExternalPayloadRecoveryWorkflow::class, $eventType->value, $signal);

        $case = $this->sharedCase($caseId);
        $blob = $case['repair']['recovered_payload']['blob'];
        $value = Avro::unserialize($blob);
        if ($eventType === HistoryEventType::ActivityCompleted) {
            $task = $this->readyTask($run, TaskType::Activity);
            $this->app->call([new RunActivityTask($task->id), 'handle']);
        } elseif ($eventType === HistoryEventType::ChildRunCompleted) {
            $link = $run->childLinks()
                ->sole();
            $childRun = $link->childRun;
            self::assertInstanceOf(WorkflowRun::class, $childRun);
            $this->runTask($this->readyTask($childRun));
        } else {
            $arguments = [$value];
            $reference = ExternalPayloads::externalizeForNamespace(
                Avro::serialize($arguments),
                'avro',
                $run->namespace
            );
            self::assertTrue($stub->attemptSignalWithArguments('payload', $arguments, 'avro', $reference)->accepted());
        }

        $event = $this->event($run, $eventType);
        self::assertSame($case['expected_fault']['failure']['sequence'], (int) $event->sequence);
        $uri = $event->payload[$field]['external_storage']['uri'];
        $original = $storage->get($uri);
        $externalCase = $this->sharedCase('external_payload');
        $different = Avro::unserialize($externalCase['external_object']['before_repair']);
        $storedValue = $eventType === HistoryEventType::SignalReceived ? [$different] : $different;
        $storage->objects[$uri] = $wrongSize ? Avro::serialize('short') : Avro::serialize($storedValue);
        self::assertSame(! $wrongSize, strlen($original) === strlen($storage->get($uri)));
        self::assertNotSame($original, $storage->get($uri));
        ExternalPayloadStorage::flushVerifiedCache();

        $task = $this->readyTask($run);
        $originalHistory = $this->history($run);
        $codecError = $externalCase['expected_fault']['failure']['codec_error'];
        $this->assertHeldTwice($stub, $run, $task, $event, $codecError);
        $this->assertOfflineFailure($run, $event, $codecError);

        $storage->objects[$uri] = $original;
        self::assertTrue($stub->refresh()->attemptRepair()->accepted());
        $this->runTask($task);
        if ($signal) {
            // Replay reads the applied copy, which has its own external object.
            $applied = $this->event($run, HistoryEventType::SignalApplied);
            $appliedReference = $applied->payload['value']['external_storage'];
            $appliedUri = $appliedReference['uri'];
            $appliedBytes = $storage->get($appliedUri);
            self::assertNotSame($uri, $appliedUri);
            $storage->objects[$appliedUri] = Avro::serialize($different);
            ExternalPayloadStorage::flushVerifiedCache();
            self::assertSame($original, $storage->get($uri));
            self::assertTrue($stub->signal('finish')->accepted());
            $task = $this->readyTask($run);
            $payloadSource = [
                'payload_sequence' => (int) $applied->sequence,
                'payload_sha256' => $appliedReference['sha256'],
            ];
            $this->assertHeldTwice($stub, $run, $task, $event, $codecError, payloadSource: $payloadSource);
            $this->assertOfflineFailure($run, $event, $codecError, payloadSource: $payloadSource);
            $storage->objects[$appliedUri] = $appliedBytes;
            self::assertTrue($stub->refresh()->attemptRepair()->accepted());
            $this->runTask($task);
        }
        self::assertTrue($stub->refresh()->completed());
        self::assertSame($run->id, $stub->runId());
        self::assertSame($blob, Avro::serialize($stub->output()));
        self::assertSame($originalHistory, array_slice($this->history($run), 0, count($originalHistory)));
        $this->event($run, HistoryEventType::WorkflowCompleted);
        $this->assertOfflineSuccess($run);
    }

    public static function externalBoundaries(): iterable
    {
        yield 'activity result' => ['activity_result', HistoryEventType::ActivityCompleted, 'result'];
        yield 'received signal' => ['signal_input', HistoryEventType::SignalReceived, 'arguments'];
        yield 'child result' => ['child_result', HistoryEventType::ChildRunCompleted, 'output'];
        yield 'external object size' => ['external_payload', HistoryEventType::ActivityCompleted, 'result', true];
    }

    public function testCommittedUpdateTypeMismatchIsHeldBeforeEnteringTheHandler(): void
    {
        [$stub, $run] = $this->startRun(RecordedUpdateRecoveryWorkflow::class);
        $case = $this->sharedCase('update_input');
        $value = Avro::unserialize($case['repair']['recovered_payload']['blob']);
        $accepted = $stub->submitUpdate('record', $value);
        self::assertTrue($accepted->accepted());
        $this->runTask($this->readyTask($run));
        self::assertTrue($stub->inspectUpdate($accepted->updateId())->completed());
        $event = $this->event($run, HistoryEventType::UpdateAccepted);

        $stub->signal('finish');
        $task = $this->readyTask($run);
        $originalHistory = $this->history($run);
        $this->app->bind(RecordedUpdateRecoveryWorkflow::class, IncompatibleRecordedUpdateWorkflow::class);
        $this->assertHeldTwice($stub, $run, $task, $event, 'value_kind_mismatch');
        $this->assertOfflineFailure($run, $event, 'value_kind_mismatch');

        $this->app->bind(RecordedUpdateRecoveryWorkflow::class, RecordedUpdateRecoveryWorkflow::class);
        self::assertTrue($stub->refresh()->attemptRepair()->accepted());
        $this->runTask($task);
        self::assertTrue($stub->refresh()->completed());
        self::assertSame($run->id, $stub->runId());
        self::assertSame($value, $stub->output());
        self::assertSame($originalHistory, array_slice($this->history($run), 0, count($originalHistory)));
        $this->event($run, HistoryEventType::UpdateApplied);
        $this->event($run, HistoryEventType::UpdateCompleted);
        $this->assertOfflineSuccess($run);
    }

    public function testMalformedInlineAvroMakesTheRecordedActivityUnreadable(): void
    {
        [$stub, $run, $event] = $this->runWithMalformedActivityResult();

        $this->assertHeldTwice($stub, $run, $this->readyTask($run), $event, 'invalid_avro_payload');
        $this->assertOfflineFailure($run, $event, 'invalid_avro_payload');
    }

    public function testExternalReferenceWithCorrectDigestAndWrongSizeIsUnqualified(): void
    {
        $storage = new PayloadRecoveryStorage();
        $this->app->instance(ExternalPayloadStoragePolicy::class, $storage);
        [$stub, $run] = $this->startRun(ExternalPayloadRecoveryWorkflow::class, 'ActivityCompleted');
        $activity = $this->readyTask($run, TaskType::Activity);
        $this->app->call([new RunActivityTask($activity->id), 'handle']);
        $event = $this->event($run, HistoryEventType::ActivityCompleted);
        $payload = $event->payload;
        ++$payload['result']['external_storage']['size_bytes'];
        $event->forceFill([
            'payload' => $payload,
        ])->save();

        $this->assertHeldTwice($stub, $run, $this->readyTask($run), $event, null, 'external_payload_size_mismatch');
        $this->assertOfflineFailure($run, $event, null, 'external_payload_size_mismatch');
    }

    public function testSignalFaultRollsBackAnUpdateAppliedEarlierInTheSameTask(): void
    {
        [$stub, $run] = $this->startRun(RecordedUpdateRecoveryWorkflow::class);
        RecordedUpdateRecoveryWorkflow::$applications = 0;
        $update = $stub->submitUpdate('record', 7);
        self::assertTrue($update->accepted());
        self::assertTrue($stub->signal('finish')->accepted());
        $received = $this->event($run, HistoryEventType::SignalReceived);
        $received->forceFill([
            'payload' => array_replace($received->payload, [
                'arguments' => 'AA==',
            ]),
        ])->save();

        $before = $this->history($run);
        $task = $this->readyTask($run);
        $this->runTask($task);

        self::assertSame(1, RecordedUpdateRecoveryWorkflow::$applications);
        self::assertSame($before, $this->history($run));
        self::assertTrue($stub->inspectUpdate($update->updateId())->accepted());
        self::assertFalse($stub->inspectUpdate($update->updateId())->completed());
        self::assertFalse($run->fresh()->status->isTerminal());
        self::assertSame(TaskStatus::Failed, $task->fresh()->status);
        self::assertSame((int) $received->sequence, $task->fresh()->payload['replay_blocked_failure']['sequence']);
    }

    public function testOlderClaimCannotPutAReplacementClaimOnHold(): void
    {
        [, $run] = $this->runWithMalformedActivityResult();
        $task = $this->readyTask($run);
        $prefix = $this->history($run);
        $replacement = null;
        Event::listen(TransactionRolledBack::class, static function (TransactionRolledBack $rollback) use (
            $task,
            &$replacement,
        ): void {
            if ($replacement !== null || $rollback->connection !== $task->getConnection()
                || $rollback->connection->transactionLevel() !== 0) {
                return;
            }

            // Interleave a new lease between rollback and the old claim's
            // attempt to persist its hold. Embedded claims reuse the owner ID.
            $leased = $task->fresh();
            self::assertSame(TaskStatus::Leased, $leased->status);
            $leased->forceFill([
                'attempt_count' => (int) $leased->attempt_count + 1,
                'lease_expires_at' => now()
                    ->addMinute(),
            ])->save();
            $replacement = $leased->fresh()
                ->getRawOriginal();
        });

        $this->runTask($task);
        self::assertNotNull($replacement);
        self::assertSame($replacement, $task->fresh()->getRawOriginal());
        self::assertSame($prefix, $this->history($run));
        self::assertFalse($run->fresh()->status->isTerminal());
    }

    /**
     * @return array{WorkflowStub, WorkflowRun, WorkflowHistoryEvent}
     */
    private function runWithMalformedActivityResult(): array
    {
        [$stub, $run] = $this->startRun(ExternalPayloadRecoveryWorkflow::class, 'ActivityCompleted');
        $activity = $this->readyTask($run, TaskType::Activity);
        $this->app->call([new RunActivityTask($activity->id), 'handle']);
        $event = $this->event($run, HistoryEventType::ActivityCompleted);
        $event->forceFill([
            'payload' => array_replace($event->payload, [
                'result' => 'AA==',
            ]),
        ])->save();

        return [$stub, $run, $event];
    }

    private function assertHeldTwice(
        WorkflowStub $stub,
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowHistoryEvent $event,
        ?string $codecError,
        ?string $sourceCodecError = null,
        array $payloadSource = [],
    ): void {
        $failure = [
            'reason' => 'payload_type_mismatch',
            'sequence' => (int) $event->sequence,
            'event_type' => $event->event_type->value,
            ...($codecError === null ? [] : [
                'codec_error' => $codecError,
            ]),
            ...($sourceCodecError === null ? [] : [
                'source_codec_error' => $sourceCodecError,
            ]),
            ...$payloadSource,
        ];
        ksort($failure);
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $before = $this->history($run);
            $attemptCount = (int) ($task->fresh()->attempt_count);
            $this->runTask($task);
            $held = $task->fresh();
            self::assertSame(TaskStatus::Failed, $held->status);
            self::assertSame($attemptCount + 1, (int) $held->attempt_count);
            self::assertNull($held->lease_owner);
            self::assertNull($held->lease_expires_at);
            self::assertTrue($held->payload['replay_blocked']);
            $observed = $held->payload['replay_blocked_failure'];
            ksort($observed);
            self::assertSame($failure, $observed);
            self::assertFalse($run->fresh()->status->isTerminal());
            self::assertSame($before, $this->history($run));
            self::assertSame('workflow_replay_blocked', $stub->refresh()->summary()?->liveness_state);
            $taskView = collect(RunTaskView::forRun($run->fresh()))->firstWhere('id', $task->id);
            self::assertSame($held->payload['replay_blocked_failure'], $taskView['replay_blocked_failure']);

            TaskWatchdog::wake();
            $this->runTask($task);
            self::assertSame($held->getAttributes(), $task->fresh()->getAttributes());
            if ($attempt === 1) {
                self::assertTrue($stub->refresh()->attemptRepair()->accepted());
            }
        }
    }

    private function assertOfflineFailure(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
        ?string $codecError,
        ?string $sourceCodecError = null,
        array $payloadSource = [],
    ): void {
        $bundle = HistoryExport::forRun($run->fresh());
        $report = (new ReplayDiff())->diffExport($bundle);
        self::assertSame('failed', $report['status']);
        self::assertSame('payload_type_mismatch', $report['reason']);
        self::assertSame((int) $event->sequence, $report['error']['failure']['sequence']);
        self::assertSame($event->event_type->value, $report['error']['failure']['event_type']);
        self::assertSame($codecError, $report['error']['failure']['codec_error'] ?? null);
        self::assertSame($sourceCodecError, $report['error']['failure']['source_codec_error'] ?? null);
        self::assertSame($payloadSource, array_intersect_key($report['error']['failure'], [
            'payload_sequence' => true,
            'payload_sha256' => true,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function sharedCase(string $id): array
    {
        $fixture = dirname(__DIR__, 2) . '/Fixtures/V2/PayloadDecodeRecovery/payload-decode-recovery-v1.json';
        $corpus = json_decode((string) file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);

        return collect($corpus['cases'])->firstWhere('id', $id);
    }

    private function assertOfflineSuccess(WorkflowRun $run): void
    {
        $report = (new ReplayDiff())->diffExport(HistoryExport::forRun($run->fresh()));
        self::assertSame('replayed', $report['status'], json_encode($report['error'], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{WorkflowStub, WorkflowRun}
     */
    private function startRun(string $workflow, mixed ...$arguments): array
    {
        self::stopWorkers();
        Queue::fake();
        $stub = WorkflowStub::make($workflow);
        $stub->start(...$arguments);
        $run = WorkflowRun::query()->findOrFail($stub->runId());
        $this->runTask($this->readyTask($run));

        return [$stub, $run];
    }

    private function history(WorkflowRun $run): array
    {
        return $run->historyEvents()
            ->orderBy('sequence')
            ->get()
            ->map(static fn (WorkflowHistoryEvent $event): array => $event->getRawOriginal())
            ->all();
    }

    private function readyTask(WorkflowRun $run, TaskType $type = TaskType::Workflow): WorkflowTask
    {
        return $run->tasks()
            ->where('task_type', $type->value)
            ->where('status', TaskStatus::Ready->value)->sole();
    }

    private function event(WorkflowRun $run, HistoryEventType $type): WorkflowHistoryEvent
    {
        return $run->historyEvents()
            ->where('event_type', $type->value)
            ->sole();
    }

    private function runTask(WorkflowTask $task): void
    {
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
    }
}

#[Signal('payload')]
#[Signal('finish')]
final class ExternalPayloadRecoveryWorkflow extends Workflow
{
    public function handle(string $event, bool $waitForFinish = false): mixed
    {
        $value = match ($event) {
            'ActivityCompleted' => activity(PayloadRecoveryActivity::class),
            'ChildRunCompleted' => child(PayloadRecoveryChild::class),
            'SignalReceived' => signal('payload'),
        };
        if ($waitForFinish) {
            signal('finish');
        }

        return $value;
    }
}

final class PayloadRecoveryActivity extends Activity
{
    public function handle(): AvroMapValue
    {
        return AvroMapValue::fromPairs([['0', 'zero'], ['1', 'one']]);
    }
}

final class PayloadRecoveryChild extends Workflow
{
    public function handle(): AvroMapValue
    {
        return AvroMapValue::fromPairs([['0', 'zero'], ['1', 'one']]);
    }
}

#[Signal('finish')]
class RecordedUpdateRecoveryWorkflow extends Workflow
{
    public static int $applications = 0;

    protected int $value = 0;

    public function handle(): int
    {
        signal('finish');

        return $this->value;
    }

    #[UpdateMethod]
    public function record(int $value): int
    {
        ++self::$applications;

        return $this->value = $value;
    }
}

#[Signal('finish')]
final class IncompatibleRecordedUpdateWorkflow extends Workflow
{
    public function handle(): int
    {
        signal('finish');

        return 0;
    }

    #[UpdateMethod]
    public function record(array $value): int
    {
        throw new \LogicException('Incompatible update handler executed.');
    }
}

final class PayloadRecoveryStorage implements ExternalPayloadStoragePolicy, ExternalPayloadStorageDriver
{
    /**
     * @var array<string, string>
     */
    public array $objects = [];

    public function driverFor(?string $namespace): ExternalPayloadStorageDriver
    {
        return $this;
    }

    public function thresholdBytesFor(?string $namespace): int
    {
        return 1;
    }

    public function put(string $data, string $sha256, string $codec): string
    {
        $uri = 'fixture://payloads/' . $sha256;
        $this->objects[$uri] = $data;

        return $uri;
    }

    public function get(string $uri): string
    {
        return $this->objects[$uri];
    }

    public function delete(string $uri): void
    {
        unset($this->objects[$uri]);
    }
}
