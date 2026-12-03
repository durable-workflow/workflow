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
    public function testRestoringOriginalBytesRecoversTheSameRun(HistoryEventType $eventType, string $field): void
    {
        $storage = new PayloadRecoveryStorage();
        $this->app->instance(ExternalPayloadStoragePolicy::class, $storage);
        [$stub, $run] = $this->startRun(ExternalPayloadRecoveryWorkflow::class, $eventType->value);

        $value = AvroMapValue::fromPairs([['0', 'zero'], ['1', 'one']]);
        if ($eventType === HistoryEventType::ActivityCompleted) {
            $task = $this->readyTask($run, TaskType::Activity);
            $this->app->call([new RunActivityTask($task->id), 'handle']);
        } elseif ($eventType === HistoryEventType::ChildRunCompleted) {
            $childRun = $run->childLinks()
                ->sole()
->childRun;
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
        if ($eventType === HistoryEventType::SignalReceived) {
            self::assertSame(4, (int) $event->sequence);
        }
        $uri = $event->payload[$field]['external_storage']['uri'];
        $original = $storage->get($uri);
        $different = AvroMapValue::fromPairs([['0', 'zerr'], ['1', 'one']]);
        $storedValue = $eventType === HistoryEventType::SignalReceived ? [$different] : $different;
        $storage->objects[$uri] = Avro::serialize($storedValue);
        self::assertSame(strlen($original), strlen($storage->get($uri)));
        self::assertNotSame($original, $storage->get($uri));
        ExternalPayloadStorage::flushVerifiedCache();

        $task = $this->readyTask($run);
        $originalHistory = $this->history($run);
        $this->assertHeldTwice($stub, $run, $task, $event, 'external_payload_sha256_mismatch');
        if ($eventType !== HistoryEventType::SignalReceived) {
            $this->assertOfflineFailure($run, $event, 'external_payload_sha256_mismatch');
        }

        $storage->objects[$uri] = $original;
        self::assertTrue($stub->refresh()->attemptRepair()->accepted());
        $this->runTask($task);
        self::assertTrue($stub->refresh()->completed());
        self::assertSame($run->id, $stub->runId());
        self::assertSame(Avro::serialize($value), Avro::serialize($stub->output()));
        self::assertSame($originalHistory, array_slice($this->history($run), 0, count($originalHistory)));
        $this->event($run, $eventType);
        $this->event($run, HistoryEventType::WorkflowCompleted);
        if ($eventType === HistoryEventType::SignalReceived) {
            // Offline replay consumes the applied input. The un-applied
            // SignalReceived is only eligible for live task delivery.
            $applied = $this->event($run, HistoryEventType::SignalApplied);
            $appliedUri = $applied->payload['value']['external_storage']['uri'];
            $appliedBytes = $storage->objects[$appliedUri];
            $storage->objects[$appliedUri] = Avro::serialize($different);
            ExternalPayloadStorage::flushVerifiedCache();
            $this->assertOfflineFailure($run, $applied, 'external_payload_sha256_mismatch');
            $storage->objects[$appliedUri] = $appliedBytes;
        }
        $this->assertOfflineSuccess($run);
    }

    public static function externalBoundaries(): iterable
    {
        yield 'activity result' => [HistoryEventType::ActivityCompleted, 'result'];
        yield 'received signal' => [HistoryEventType::SignalReceived, 'arguments'];
        yield 'child result' => [HistoryEventType::ChildRunCompleted, 'output'];
    }

    public function testCommittedUpdateTypeMismatchIsHeldBeforeEnteringTheHandler(): void
    {
        [$stub, $run] = $this->startRun(RecordedUpdateRecoveryWorkflow::class);
        $accepted = $stub->submitUpdate('record', PHP_INT_MAX);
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
        self::assertSame(PHP_INT_MAX, $stub->output());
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
        string $codecError,
    ): void {
        $failure = [
            'reason' => 'payload_type_mismatch',
            'sequence' => (int) $event->sequence,
            'event_type' => $event->event_type->value,
            'codec_error' => $codecError,
        ];
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $before = $this->history($run);
            $attemptCount = (int) $task->fresh()
->attempt_count;
            $this->runTask($task);
            $held = $task->fresh();
            self::assertSame(TaskStatus::Failed, $held->status);
            self::assertSame($attemptCount + 1, (int) $held->attempt_count);
            self::assertNull($held->lease_owner);
            self::assertNull($held->lease_expires_at);
            self::assertTrue($held->payload['replay_blocked']);
            self::assertSame($failure, $held->payload['replay_blocked_failure']);
            self::assertFalse($run->fresh()->status->isTerminal());
            self::assertSame($before, $this->history($run));
            self::assertSame('workflow_replay_blocked', $stub->refresh()->summary()?->liveness_state);
            $taskView = collect(RunTaskView::forRun($run->fresh()))->firstWhere('id', $task->id);
            self::assertSame($failure, $taskView['replay_blocked_failure']);

            TaskWatchdog::wake();
            $this->runTask($task);
            self::assertSame($held->getAttributes(), $task->fresh()->getAttributes());
            if ($attempt === 1) {
                self::assertTrue($stub->refresh()->attemptRepair()->accepted());
            }
        }
    }

    private function assertOfflineFailure(WorkflowRun $run, WorkflowHistoryEvent $event, string $codecError): void
    {
        $bundle = HistoryExport::forRun($run->fresh());
        $report = (new ReplayDiff())->diffExport($bundle);
        self::assertSame('failed', $report['status']);
        self::assertSame('payload_type_mismatch', $report['reason']);
        self::assertSame((int) $event->sequence, $report['error']['failure']['sequence']);
        self::assertSame($codecError, $report['error']['failure']['codec_error']);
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
final class ExternalPayloadRecoveryWorkflow extends Workflow
{
    public function handle(string $event): mixed
    {
        return match ($event) {
            'ActivityCompleted' => activity(PayloadRecoveryActivity::class),
            'ChildRunCompleted' => child(PayloadRecoveryChild::class),
            'SignalReceived' => signal('payload'),
        };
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
    protected int $value = 0;

    public function handle(): int
    {
        signal('finish');

        return $this->value;
    }

    #[UpdateMethod]
    public function record(int $value): int
    {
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
