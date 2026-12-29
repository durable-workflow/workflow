<?php

declare(strict_types=1);

namespace Workflow\V2;

use BadMethodCallException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use Throwable;
use Workflow\Serializers\AvroValueJsonProjection;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Compensation\Recovery\RecoveryRunAdmission;
use Workflow\V2\Contracts\BufferedSignalProjectionRole;
use Workflow\V2\Contracts\HistoryExportRedactor;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Contracts\OperatorObservabilityRepository;
use Workflow\V2\Contracts\TrackedHistoryExportRepository;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\CommandStatus;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\DuplicateStartPolicy;
use Workflow\V2\Enums\FailureCategory;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\ParentClosePolicy;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\SignalStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Enums\UpdateStatus;
use Workflow\V2\Exceptions\InvalidCommandRequestIdException;
use Workflow\V2\Exceptions\InvalidQueryArgumentsException;
use Workflow\V2\Exceptions\StructuralLimitExceededException;
use Workflow\V2\Exceptions\UpdateValidationFailedException;
use Workflow\V2\Exceptions\WorkflowExecutionUnavailableException;
use Workflow\V2\Interceptors\QueryTaskInterceptorContext;
use Workflow\V2\Interceptors\UpdateValidationInterceptorContext;
use Workflow\V2\Interceptors\WorkerInterceptors;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowSchedule;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\Support\ActivityCancellation;
use Workflow\V2\Support\BridgeCommandIdentity;
use Workflow\V2\Support\CancellationScopeDescendants;
use Workflow\V2\Support\CancellationScopeHistory;
use Workflow\V2\Support\CancellationScopeRequests;
use Workflow\V2\Support\ChildRunHistory;
use Workflow\V2\Support\ChildSupervision;
use Workflow\V2\Support\CommandIntent;
use Workflow\V2\Support\CommandRequestIdentity;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\CooperativeCancellationDelivery;
use Workflow\V2\Support\CurrentRunResolver;
use Workflow\V2\Support\ExecutionTracing;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\ExternalSignalHistory;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\LifecycleEventDispatcher;
use Workflow\V2\Support\MemoUpsertService;
use Workflow\V2\Support\NamespaceScope;
use Workflow\V2\Support\ParallelChildGroup;
use Workflow\V2\Support\ParallelGroupCancellation;
use Workflow\V2\Support\ParentCloseCancellation;
use Workflow\V2\Support\ParentClosePolicyEnforcer;
use Workflow\V2\Support\PendingMessageTask;
use Workflow\V2\Support\PendingUpdateCloser;
use Workflow\V2\Support\ProtectedSignalWithStart;
use Workflow\V2\Support\QueryStateReplayer;
use Workflow\V2\Support\RoutingResolver;
use Workflow\V2\Support\RunCommandContract;
use Workflow\V2\Support\RunPayloadProtection;
use Workflow\V2\Support\SchedulePayloadProtection;
use Workflow\V2\Support\SearchAttributeUpsertService;
use Workflow\V2\Support\SelectedRunLocator;
use Workflow\V2\Support\ServiceCallCancellationOrigin;
use Workflow\V2\Support\ServiceCallEffectIdentity;
use Workflow\V2\Support\ServiceOperationCancellation;
use Workflow\V2\Support\SignalWaits;
use Workflow\V2\Support\SourceFingerprint;
use Workflow\V2\Support\SqliteSavepointRelease;
use Workflow\V2\Support\SqliteTransaction;
use Workflow\V2\Support\StructuralLimits;
use Workflow\V2\Support\TaskDispatcher;
use Workflow\V2\Support\TaskRepair;
use Workflow\V2\Support\TaskSchedulingFields;
use Workflow\V2\Support\TerminalCancellationHistory;
use Workflow\V2\Support\TimeoutCleanup;
use Workflow\V2\Support\TimerCancellation;
use Workflow\V2\Support\TraceCarrier;
use Workflow\V2\Support\TypeRegistry;
use Workflow\V2\Support\UpdateCommandGate;
use Workflow\V2\Support\UpdateWaitPolicy;
use Workflow\V2\Support\UpsertMemosCall;
use Workflow\V2\Support\UpsertSearchAttributesCall;
use Workflow\V2\Support\WorkerCompatibility;
use Workflow\V2\Support\WorkflowDefinition;
use Workflow\V2\Support\WorkflowDefinitionFingerprint;
use Workflow\V2\Support\WorkflowExecutionGate;
use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Support\WorkflowInstanceId;
use Workflow\V2\Support\WorkflowQueryContract;
use Workflow\V2\Support\WorkflowStartGate;
use Workflow\V2\Support\WorkflowTaskPayload;
use Workflow\WorkflowMetadata;

final class WorkflowStub
{
    public const MESSAGE_STREAM_RUNTIME_SIGNAL = '__durable_workflow_message_stream';

    public const DEFAULT_VERSION = -1;

    /**
     * Rejection reason recorded when an update's validator refuses it.
     */
    public const UPDATE_VALIDATOR_REJECTED = 'update_validator_rejected';

    private const DISPATCHED_LIST = 'workflow.v2.dispatched';

    private const SIGNALS_SENT_LIST = 'workflow.v2.signals_sent';

    private const UPDATES_SENT_LIST = 'workflow.v2.updates_sent';

    private const MOCKS_LIST = 'workflow.v2.mocks';

    /**
     * Relations the history-projection role consumes for a run-only projection.
     *
     * Hydrated by {@see self::projectRun()} before the role is invoked so the
     * role implementation always sees an up-to-date graph regardless of which
     * call path queued the projection.
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS = [
        'instance',
        'tasks',
        'activityExecutions',
        'timers',
        'failures',
        'historyEvents',
    ];

    /**
     * Run relations plus the child-link graph required by parent-resume
     * projections. Child links are only needed when projecting a parent run
     * that has just observed a child closure.
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS_WITH_CHILDREN = [
        'instance',
        'tasks',
        'activityExecutions',
        'timers',
        'failures',
        'historyEvents',
        'childLinks.childRun.instance.currentRun',
        'childLinks.childRun.failures',
    ];

    private ?WorkflowRun $run = null;

    private ?string $selectedRunId = null;

    private ?CommandContext $commandContext = null;

    private ?int $updateWaitTimeoutSeconds = null;

    private bool $protectPayloads = false;

    private ?string $protectedScheduleInput = null;

    /**
     * The one reserved `workflow-signal:` key this stub may admit: set only by
     * the runtime's durable signal-external delivery (.github#223).
     */
    private ?string $externalSignalRequestId = null;

    private function __construct(
        private WorkflowInstance $instance,
        ?WorkflowRun $selectedRun = null,
        private readonly bool $runTargeted = false,
        private readonly bool $reservationNeedsCurrentRead = false,
    ) {
        $this->run = $selectedRun ?? CurrentRunResolver::forInstance(
            $this->instance,
            lockForUpdate: $this->reservationNeedsCurrentRead,
        );
        $this->selectedRunId = $this->run?->id;
    }

    public function __call(string $method, array $arguments): mixed
    {
        $this->refresh();

        $workflowClass = $this->run?->workflow_class ?? $this->instance->workflow_class;
        $workflowType = $this->run?->workflow_type ?? $this->instance->workflow_type;
        $resolvedClass = TypeRegistry::resolveWorkflowClass($workflowClass, $workflowType);

        if (WorkflowDefinition::hasQueryMethod($resolvedClass, $method)) {
            return $this->query($method, ...$arguments);
        }

        if (WorkflowDefinition::hasUpdateMethod($resolvedClass, $method)) {
            $target = WorkflowDefinition::resolveUpdateTarget($resolvedClass, $method);

            return $this->update($target['name'] ?? $method, ...$arguments);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method [%s::%s].', static::class, $method));
    }

    public static function faked(): bool
    {
        return App::bound(self::MOCKS_LIST) || App::bound(self::DISPATCHED_LIST);
    }

    public static function fake(): void
    {
        App::instance(self::MOCKS_LIST, []);
        App::instance(self::DISPATCHED_LIST, []);
        App::instance(self::SIGNALS_SENT_LIST, []);
        App::instance(self::UPDATES_SENT_LIST, []);
    }

    /**
     * @return array<string, mixed>
     */
    public static function mocks(): array
    {
        if (! App::bound(self::MOCKS_LIST)) {
            return [];
        }

        /** @var array<string, mixed> $mocks */
        $mocks = App::make(self::MOCKS_LIST);

        return $mocks;
    }

    public static function mock(string $activity, mixed $result): void
    {
        if (class_exists($activity) && is_subclass_of($activity, Workflow::class)) {
            throw new LogicException(sprintf(
                'WorkflowStub::mock() does not support mocking workflow classes. [%s] is a Workflow, not an Activity. Child workflows execute as real nested V2 runs under fake mode — test them through their observable output instead.',
                $activity,
            ));
        }

        if (! self::faked()) {
            self::fake();
        }

        $mocks = self::mocks();
        $mocks[$activity] = $result;

        App::instance(self::MOCKS_LIST, $mocks);
    }

    public static function hasMock(string $activity): bool
    {
        return array_key_exists($activity, self::mocks());
    }

    /**
     * @param array<int, mixed> $arguments
     * @return array{mocked: bool, result: mixed, throwable: Throwable|null}
     */
    public static function mockedResult(string $activity, mixed $context, array $arguments): array
    {
        $mocks = self::mocks();

        if (! array_key_exists($activity, $mocks)) {
            return [
                'mocked' => false,
                'result' => null,
                'throwable' => null,
            ];
        }

        try {
            $result = is_callable($mocks[$activity])
                ? $mocks[$activity]($context, ...$arguments)
                : $mocks[$activity];

            return [
                'mocked' => true,
                'result' => $result,
                'throwable' => null,
            ];
        } catch (Throwable $throwable) {
            return [
                'mocked' => true,
                'result' => null,
                'throwable' => $throwable,
            ];
        }
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public static function recordDispatched(string $activity, array $arguments): void
    {
        if (! self::faked()) {
            return;
        }

        /** @var array<string, list<array<int, mixed>>> $dispatched */
        $dispatched = App::bound(self::DISPATCHED_LIST)
            ? App::make(self::DISPATCHED_LIST)
            : [];

        $dispatched[$activity] ??= [];
        $dispatched[$activity][] = $arguments;

        App::instance(self::DISPATCHED_LIST, $dispatched);
    }

    /**
     * @param callable(...mixed): bool|null $callback
     * @return Collection<int, array<int, mixed>>
     */
    public static function dispatched(string $activity, ?callable $callback = null): Collection
    {
        /** @var array<string, list<array<int, mixed>>> $dispatched */
        $dispatched = App::bound(self::DISPATCHED_LIST)
            ? App::make(self::DISPATCHED_LIST)
            : [];

        if (! array_key_exists($activity, $dispatched)) {
            return collect();
        }

        $callback ??= static fn (): bool => true;

        return collect($dispatched[$activity])
            ->filter(static fn (array $arguments): bool => $callback(...$arguments))
            ->values();
    }

    public static function assertDispatched(string $activity, callable|int|null $callback = null): void
    {
        if (is_int($callback)) {
            self::assertDispatchedTimes($activity, $callback);

            return;
        }

        \PHPUnit\Framework\Assert::assertTrue(
            self::dispatched($activity, $callback)->isNotEmpty(),
            sprintf('The expected [%s] activity was not dispatched.', $activity),
        );
    }

    public static function assertDispatchedTimes(string $activity, int $times = 1): void
    {
        $count = self::dispatched($activity)->count();

        \PHPUnit\Framework\Assert::assertSame(
            $times,
            $count,
            sprintf(
                'The expected [%s] activity was dispatched %d times instead of %d times.',
                $activity,
                $count,
                $times,
            ),
        );
    }

    public static function assertNotDispatched(string $activity, ?callable $callback = null): void
    {
        \PHPUnit\Framework\Assert::assertTrue(
            self::dispatched($activity, $callback)->isEmpty(),
            sprintf('The unexpected [%s] activity was dispatched.', $activity),
        );
    }

    public static function assertNothingDispatched(): void
    {
        /** @var array<string, list<array<int, mixed>>> $dispatched */
        $dispatched = App::bound(self::DISPATCHED_LIST)
            ? App::make(self::DISPATCHED_LIST)
            : [];

        \PHPUnit\Framework\Assert::assertSame(
            0,
            array_sum(array_map(static fn (array $entries): int => count($entries), $dispatched)),
            'An unexpected activity was dispatched.',
        );
    }

    /**
     * Record that a signal was sent in fake mode.
     *
     * @param array<int, mixed> $arguments
     */
    public static function recordSignalSent(string $instanceId, string $signal, array $arguments): void
    {
        if (! self::faked()) {
            return;
        }

        /** @var array<string, list<array{instance_id: string, signal: string, arguments: array<int, mixed>}>> $sent */
        $sent = App::bound(self::SIGNALS_SENT_LIST)
            ? App::make(self::SIGNALS_SENT_LIST)
            : [];

        $sent[$signal] ??= [];
        $sent[$signal][] = [
            'instance_id' => $instanceId,
            'signal' => $signal,
            'arguments' => $arguments,
        ];

        App::instance(self::SIGNALS_SENT_LIST, $sent);
    }

    /**
     * @param callable(string $instanceId, mixed ...$arguments): bool|null $callback
     * @return Collection<int, array{instance_id: string, signal: string, arguments: array<int, mixed>}>
     */
    public static function signalsSent(string $signal, ?callable $callback = null): Collection
    {
        /** @var array<string, list<array{instance_id: string, signal: string, arguments: array<int, mixed>}>> $sent */
        $sent = App::bound(self::SIGNALS_SENT_LIST)
            ? App::make(self::SIGNALS_SENT_LIST)
            : [];

        if (! array_key_exists($signal, $sent)) {
            return collect();
        }

        $callback ??= static fn (): bool => true;

        return collect($sent[$signal])
            ->filter(static fn (array $entry): bool => $callback($entry['instance_id'], ...$entry['arguments']))
            ->values();
    }

    public static function assertSignalSent(string $signal, callable|int|null $callback = null): void
    {
        if (is_int($callback)) {
            self::assertSignalSentTimes($signal, $callback);

            return;
        }

        \PHPUnit\Framework\Assert::assertTrue(
            self::signalsSent($signal, $callback)->isNotEmpty(),
            sprintf('The expected [%s] signal was not sent.', $signal),
        );
    }

    public static function assertSignalSentTimes(string $signal, int $times = 1): void
    {
        $count = self::signalsSent($signal)->count();

        \PHPUnit\Framework\Assert::assertSame(
            $times,
            $count,
            sprintf('The expected [%s] signal was sent %d times instead of %d times.', $signal, $count, $times),
        );
    }

    public static function assertSignalNotSent(string $signal, ?callable $callback = null): void
    {
        \PHPUnit\Framework\Assert::assertTrue(
            self::signalsSent($signal, $callback)->isEmpty(),
            sprintf('The unexpected [%s] signal was sent.', $signal),
        );
    }

    /**
     * Record that an update was sent in fake mode.
     *
     * @param array<int, mixed> $arguments
     */
    public static function recordUpdateSent(string $instanceId, string $update, array $arguments): void
    {
        if (! self::faked()) {
            return;
        }

        /** @var array<string, list<array{instance_id: string, update: string, arguments: array<int, mixed>}>> $sent */
        $sent = App::bound(self::UPDATES_SENT_LIST)
            ? App::make(self::UPDATES_SENT_LIST)
            : [];

        $sent[$update] ??= [];
        $sent[$update][] = [
            'instance_id' => $instanceId,
            'update' => $update,
            'arguments' => $arguments,
        ];

        App::instance(self::UPDATES_SENT_LIST, $sent);
    }

    /**
     * @param callable(string $instanceId, mixed ...$arguments): bool|null $callback
     * @return Collection<int, array{instance_id: string, update: string, arguments: array<int, mixed>}>
     */
    public static function updatesSent(string $update, ?callable $callback = null): Collection
    {
        /** @var array<string, list<array{instance_id: string, update: string, arguments: array<int, mixed>}>> $sent */
        $sent = App::bound(self::UPDATES_SENT_LIST)
            ? App::make(self::UPDATES_SENT_LIST)
            : [];

        if (! array_key_exists($update, $sent)) {
            return collect();
        }

        $callback ??= static fn (): bool => true;

        return collect($sent[$update])
            ->filter(static fn (array $entry): bool => $callback($entry['instance_id'], ...$entry['arguments']))
            ->values();
    }

    public static function assertUpdateSent(string $update, callable|int|null $callback = null): void
    {
        if (is_int($callback)) {
            self::assertUpdateSentTimes($update, $callback);

            return;
        }

        \PHPUnit\Framework\Assert::assertTrue(
            self::updatesSent($update, $callback)->isNotEmpty(),
            sprintf('The expected [%s] update was not sent.', $update),
        );
    }

    public static function assertUpdateSentTimes(string $update, int $times = 1): void
    {
        $count = self::updatesSent($update)->count();

        \PHPUnit\Framework\Assert::assertSame(
            $times,
            $count,
            sprintf('The expected [%s] update was sent %d times instead of %d times.', $update, $count, $times),
        );
    }

    public static function assertUpdateNotSent(string $update, ?callable $callback = null): void
    {
        \PHPUnit\Framework\Assert::assertTrue(
            self::updatesSent($update, $callback)->isEmpty(),
            sprintf('The unexpected [%s] update was sent.', $update),
        );
    }

    public static function runReadyTasks(int $limit = 100): int
    {
        if (! self::faked()) {
            throw new LogicException('WorkflowStub::runReadyTasks() requires WorkflowStub::fake().');
        }

        if ($limit < 1) {
            throw new LogicException('WorkflowStub::runReadyTasks() requires a positive task limit.');
        }

        $processed = 0;

        while ($processed < $limit) {
            $query = self::taskQuery();
            $dueAt = $query->getModel()
                ->fromDateTime(now());

            /** @var WorkflowTask|null $task */
            $task = $query
                ->where('status', TaskStatus::Ready->value)
                ->where(static function ($query) use ($dueAt): void {
                    $query->whereNull('available_at')
                        ->orWhere('available_at', '<=', $dueAt);
                })
                ->orderBy('available_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if (! $task instanceof WorkflowTask) {
                break;
            }

            TaskDispatcher::dispatch($task);
            $task->refresh();

            if (
                $task->status === TaskStatus::Ready
                && ($task->available_at === null || ! $task->available_at->isFuture())
            ) {
                throw new LogicException(sprintf(
                    'WorkflowStub::runReadyTasks() could not drain ready task [%s].',
                    $task->id,
                ));
            }

            $processed++;
        }

        return $processed;
    }

    /**
     * @param class-string<Workflow> $workflow
     */
    public static function make(string $workflow, ?string $instanceId = null, ?string $namespace = null): self
    {
        $workflowType = TypeRegistry::for($workflow);
        $namespace ??= config('workflows.v2.namespace');
        $namespace = is_string($namespace) && trim($namespace) !== '' ? trim($namespace) : null;

        if ($instanceId === null) {
            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()->create([
                'workflow_class' => $workflow,
                'workflow_type' => $workflowType,
                'namespace' => $namespace,
                'reserved_at' => now(),
                'run_count' => 0,
            ]);

            return new self($instance->fresh());
        }

        WorkflowInstanceId::assertValid($instanceId);

        [$instance, $reservationNeedsCurrentRead] = self::reserveCallerSuppliedInstance(
            workflow: $workflow,
            workflowType: $workflowType,
            instanceId: $instanceId,
            namespace: $namespace,
        );

        return new self($instance, reservationNeedsCurrentRead: $reservationNeedsCurrentRead);
    }

    public static function load(string $instanceId, ?string $namespace = null): self
    {
        $query = self::instanceQuery();

        if ($namespace !== null) {
            $query->where('namespace', $namespace);
        }

        /** @var WorkflowInstance $instance */
        $instance = $query->findOrFail($instanceId);

        return new self($instance);
    }

    public static function loadSelection(string $instanceId, ?string $runId = null, ?string $namespace = null): self
    {
        $query = self::instanceQuery();

        if ($namespace !== null) {
            $query->where('namespace', $namespace);
        }

        /** @var WorkflowInstance $instance */
        $instance = $query->findOrFail($instanceId);

        if ($runId === null) {
            return new self($instance);
        }

        $run = SelectedRunLocator::forInstanceOrFail($instance, $runId, [], $namespace);

        return new self($instance, $run, true);
    }

    public static function loadRun(string $runId, ?string $namespace = null): self
    {
        $run = SelectedRunLocator::forRunIdOrFail($runId, ['instance'], $namespace);

        $instance = $run->instance;

        return new self($instance, $run, true);
    }

    public function id(): string
    {
        return $this->instance->id;
    }

    /**
     * Stable logical workflow identifier for app-owned projections.
     *
     * Alias of {@see id()} using the workflow authoring name.
     *
     * @api Stable v2 workflow handle identity API.
     */
    public function workflowId(): string
    {
        return $this->id();
    }

    /**
     * Stable run identifier for the currently selected execution generation.
     *
     * @api Stable v2 workflow handle identity API.
     */
    public function runId(): ?string
    {
        return $this->run?->id;
    }

    public function run(): ?WorkflowRun
    {
        return $this->refresh()
->run;
    }

    public function payloadCodec(): string
    {
        return $this->run?->payload_codec ?? CodecRegistry::defaultCodec();
    }

    public function currentRunId(): ?string
    {
        return $this->currentRunForInstance($this->instance)?->id;
    }

    public function currentRunIsSelected(): bool
    {
        return $this->selectedRunId !== null && $this->selectedRunId === $this->currentRunId();
    }

    public function businessKey(): ?string
    {
        return $this->run?->business_key ?? $this->instance->business_key;
    }

    /**
     * @return array<string, string>
     */
    public function visibilityLabels(): array
    {
        $labels = $this->run?->visibility_labels ?? $this->instance->visibility_labels ?? [];

        return is_array($labels) ? $labels : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function memo(): array
    {
        if ($this->run !== null) {
            return $this->run->typedMemos();
        }

        $instanceMemo = $this->instance->memo ?? [];

        return is_array($instanceMemo) ? $instanceMemo : [];
    }

    /**
     * @return array<string, string>
     */
    public function searchAttributes(): array
    {
        return $this->run?->typedSearchAttributes() ?? [];
    }

    public function status(): string
    {
        return $this->run?->status->value ?? 'reserved';
    }

    public function running(): bool
    {
        return $this->run !== null && in_array($this->run->status, [
            RunStatus::Pending,
            RunStatus::Running,
            RunStatus::Waiting,
        ], true);
    }

    public function completed(): bool
    {
        return $this->run?->status === RunStatus::Completed;
    }

    public function failed(): bool
    {
        return $this->run?->status === RunStatus::Failed;
    }

    public function cancelled(): bool
    {
        return $this->run?->status === RunStatus::Cancelled;
    }

    public function terminated(): bool
    {
        return $this->run?->status === RunStatus::Terminated;
    }

    public function output(): mixed
    {
        return $this->run?->workflowOutput();
    }

    public function query(string $method, ...$arguments): mixed
    {
        return $this->queryWithArguments($method, $arguments);
    }

    /**
     * @return array{name: string, method: string}|null
     */
    public function resolveQueryTarget(string $target): ?array
    {
        $this->refresh();

        if (! $this->run instanceof WorkflowRun) {
            return null;
        }

        return $this->resolveQueryTargetForRun($this->run, $target);
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @param bool $supportsProtection whether the caller can receive a protected run's result in process
     */
    public function queryWithArguments(string $method, array $arguments, bool $supportsProtection = true): mixed
    {
        $this->refresh();

        if ($this->run === null) {
            throw new LogicException(sprintf('Workflow instance [%s] has not started yet.', $this->instance->id));
        }

        $this->assertCommandProtectionMode(
            $this->run,
            $supportsProtection && $this->resolvedCommandContext()
                ->supportsProtectedPayloads(),
        );

        $resolvedTarget = $this->resolveQueryTargetForRun($this->run, $method);

        if ($resolvedTarget === null) {
            throw new LogicException(sprintf(
                'Workflow query [%s] is not declared on run [%s].',
                $method,
                $this->run->id,
            ));
        }

        $validatedArguments = $this->validatedQueryArgumentsForRun($this->run, $resolvedTarget['name'], $arguments);

        if ($validatedArguments['validation_errors'] !== []) {
            throw new InvalidQueryArgumentsException($resolvedTarget['name'], $validatedArguments['validation_errors']);
        }

        $queryBlockedReason = WorkflowExecutionGate::blockedReason($this->run);

        if ($queryBlockedReason !== null) {
            throw new WorkflowExecutionUnavailableException(
                'query',
                $resolvedTarget['name'],
                $queryBlockedReason,
                WorkflowExecutionGate::blockedMessage($this->run, 'query', $resolvedTarget['name'])
                    ?? sprintf(
                        'Workflow query [%s] cannot execute for run [%s].',
                        $resolvedTarget['name'],
                        $this->run->id,
                    ),
            );
        }

        $run = $this->run;

        return WorkerInterceptors::queryTask(
            static fn (): QueryTaskInterceptorContext => QueryTaskInterceptorContext::forRun(
                $run,
                $resolvedTarget['name'],
                $validatedArguments['arguments'],
            ),
            $validatedArguments['arguments'],
            static function (array $arguments) use ($run, $resolvedTarget, $validatedArguments): mixed {
                // Arguments an interceptor rewrote go through the same query contract.
                if ($arguments !== $validatedArguments['arguments']) {
                    $revalidated = WorkflowQueryContract::validatedArgumentsForRun(
                        $run,
                        $resolvedTarget['name'],
                        $arguments
                    );
                    if ($revalidated['validation_errors'] !== []) {
                        throw new InvalidQueryArgumentsException(
                            $resolvedTarget['name'],
                            $revalidated['validation_errors']
                        );
                    }
                    $arguments = $revalidated['arguments'];
                }

                return (new QueryStateReplayer())->query($run, $resolvedTarget['method'], $arguments);
            },
        );
    }

    public function summary(): ?WorkflowRunSummary
    {
        if ($this->run === null) {
            return null;
        }

        return WorkflowRunSummary::query()->find($this->run->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function historyExport(
        HistoryExportRedactor|callable|null $redactor = null,
        int $schemaVersion = HistoryExport::SCHEMA_VERSION,
    ): array {
        $this->refresh();

        if ($this->run === null) {
            throw new LogicException(sprintf('Workflow instance [%s] has not started yet.', $this->instance->id));
        }

        /** @var OperatorObservabilityRepository $repository */
        $repository = app(OperatorObservabilityRepository::class);

        if ($schemaVersion === HistoryExport::TRACKED_SCHEMA_VERSION && $repository instanceof TrackedHistoryExportRepository) {
            return $repository->runTrackedHistoryExport($this->run, $redactor);
        }
        if ($schemaVersion !== HistoryExport::SCHEMA_VERSION) {
            throw new LogicException('The requested history export format is unavailable for this repository.');
        }

        return $repository->runHistoryExport($this->run, redactor: $redactor);
    }

    public function refresh(): self
    {
        $instanceQuery = self::instanceQuery();

        if ($this->reservationNeedsCurrentRead) {
            $instanceQuery->lockForUpdate();
        }

        $this->instance = $instanceQuery->findOrFail($this->instance->id);

        if ($this->runTargeted && $this->selectedRunId !== null) {
            /** @var WorkflowRun $selectedRun */
            $selectedRun = self::runQuery()->findOrFail($this->selectedRunId);
            $this->run = $selectedRun;
        } else {
            $this->run = CurrentRunResolver::forInstance(
                $this->instance,
                lockForUpdate: $this->reservationNeedsCurrentRead,
            );
            $this->selectedRunId = $this->run?->id;
        }

        return $this;
    }

    public function withCommandContext(CommandContext $commandContext): self
    {
        $clone = clone $this;
        $clone->commandContext = $commandContext;

        return $clone;
    }

    /**
     * Attach the caller's command key for the next signal or update.
     *
     * A retry with the same key and the same command returns the retained
     * admission instead of recording another command; reuse of the key with a
     * different command name, arguments or run target is refused.
     * Keys contain 1 to 255 Unicode characters without normalization. Null
     * clears the explicit key; invalid UTF-8 or length throws before admission.
     *
     * @api Stable v2 command identity API.
     */
    public function withRequestId(?string $requestId): self
    {
        CommandRequestIdentity::validate($requestId);

        $context = $this->resolvedCommandContext();
        $attributes = $context->attributes()['context'];
        $patch = [
            'request' => [
                'request_id' => $requestId,
            ],
        ];

        if (is_array($attributes['server'] ?? null) && isset($attributes['server']['command'])) {
            $patch['server'] = [
                'metadata' => [
                    'request_id' => $requestId,
                ],
            ];
        }

        return $this->withCommandContext($context->with($patch));
    }

    public function withUpdateWaitTimeout(?int $seconds): self
    {
        if ($seconds !== null && $seconds < 1) {
            throw new LogicException('Workflow v2 update wait timeout must be a positive integer.');
        }

        $clone = clone $this;
        $clone->updateWaitTimeoutSeconds = $seconds;

        return $clone;
    }

    /**
     * Require ProtectedValue for a new embedded run in this stub's explicit namespace.
     */
    public function withPayloadProtection(): self
    {
        $clone = clone $this;
        $clone->protectPayloads = true;

        return $clone;
    }

    /**
     * @internal Admit the protected input of a locked application schedule.
     */
    public function startWithProtectedScheduleInput(
        WorkflowSchedule $schedule,
        \Workflow\WorkflowOptions $routing,
        StartOptions $options,
    ): StartResult {
        if ($schedule->namespace !== $this->instance->namespace
            || $schedule->workflow_class !== $this->instance->workflow_class) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }

        $stub = $this->withPayloadProtection();
        $stub->protectedScheduleInput = SchedulePayloadProtection::storedInput($schedule);

        return $stub->start($routing, $options);
    }

    public function start(...$arguments): StartResult
    {
        $result = $this->attemptStart(...$arguments);

        if ($result->rejected()) {
            if ($result->rejectionReason() === WorkflowStartGate::BLOCKED_COMPATIBILITY) {
                throw new WorkflowExecutionUnavailableException(
                    'start',
                    $this->instance->id,
                    WorkflowStartGate::BLOCKED_COMPATIBILITY,
                    $result->message()
                        ?? sprintf('Workflow instance [%s] cannot start.', $this->instance->id),
                );
            }

            throw new LogicException(sprintf('Workflow instance [%s] has already started.', $this->instance->id));
        }

        return $result;
    }

    /**
     * @internal Host-authorized original-root admission, outside workflow replay.
     */
    public static function startReservedRoot(
        \Workflow\V2\Compensation\Admission\RootReservationStore $store,
        \Workflow\V2\Compensation\Admission\RootReservation $reservation,
        string $principal,
        array $arguments,
    ): \Workflow\V2\Compensation\Admission\RootBinding|\Workflow\V2\Compensation\Admission\NeverAdmittedRoot {
        $store->authorizeStart($reservation, $principal, $arguments);
        $profile = $reservation->identity->profile;
        TimeoutCleanup::assertEmbeddedAdmission($profile->options->timeoutCleanupSeconds);
        $stub = self::load($reservation->identity->instanceId(), $reservation->identity->scope->namespace);
        $metadata = new WorkflowMetadata($arguments, new \Workflow\WorkflowOptions(
            connection: $profile->connection,
            queue: $profile->queue,
        ));
        $result = $stub->admitStart($metadata, $profile->options, null, rootReservation: $reservation);
        if (! $result instanceof \Workflow\V2\Compensation\Admission\RootBinding
            && ! $result instanceof \Workflow\V2\Compensation\Admission\NeverAdmittedRoot) {
            throw new LogicException('Root admission did not retain its original binding.');
        }
        return $result;
    }

    public function attemptStart(...$arguments): StartResult
    {
        [$arguments, $startOptions] = $this->extractStartArguments($arguments);
        TimeoutCleanup::assertEmbeddedAdmission($startOptions->timeoutCleanupSeconds);
        $metadata = WorkflowMetadata::fromStartArguments($arguments);
        // Capture outside the storage transaction and preserve it across its retries.
        $observabilityContext = null;
        $diagnostic = null;
        $tracing = ExecutionTracing::enabled();
        if ($tracing) {
            $observabilityContext = TraceCarrier::admissionParent($diagnostic);
        }
        if (! $tracing) {
            return $this->admitOrdinaryStart($metadata, $startOptions, $observabilityContext);
        }

        return ExecutionTracing::admission(
            $this->instance,
            fn (): StartResult => $this->admitOrdinaryStart($metadata, $startOptions, $observabilityContext),
            enabled: true,
            diagnostic: $diagnostic
        );
    }

    /**
     * The scope service must authorize and retain the request's first predecessor
     * before calling this data-only native boundary. Ordinary start is unchanged.
     *
     * @internal Experimental compensation recovery admission.
     */
    public function attemptRecoveryStart(RecoveryRunAdmission $admission): StartResult
    {
        if ($this->runTargeted) {
            throw new LogicException('Recovery admission requires a canonical instance-targeted stub.');
        }
        TimeoutCleanup::assertEmbeddedAdmission($admission->profile->timeoutCleanupSeconds);

        return $this->admitOrdinaryStart(
            WorkflowMetadata::fromStartArguments([$admission->scope->toArray()]),
            $admission->profile,
            null,
            $admission,
        );
    }

    public function signalWithStart(
        string $name,
        array $signalArguments = [],
        ...$startArguments
    ): SignalWithStartResult {
        $result = $this->attemptSignalWithStart($name, $signalArguments, ...$startArguments);

        if ($result->rejected()) {
            if ($result->rejectionReason() === WorkflowStartGate::BLOCKED_COMPATIBILITY) {
                throw new WorkflowExecutionUnavailableException(
                    'signal_with_start',
                    $name,
                    WorkflowStartGate::BLOCKED_COMPATIBILITY,
                    $result->message()
                        ?? sprintf(
                            'Workflow instance [%s] cannot start via signal-with-start [%s].',
                            $this->instance->id,
                            $name,
                        ),
                );
            }

            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot receive signal-with-start [%s]: %s.',
                $this->instance->id,
                $name,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function attemptSignalWithStart(
        string $name,
        array $signalArguments = [],
        ...$startArguments
    ): SignalWithStartResult {
        if ($this->runTargeted) {
            throw new LogicException('Workflow v2 signalWithStart only supports instance-targeted workflow stubs.');
        }

        [$startArguments, $startOptions] = $this->extractStartArguments(
            $startArguments,
            DuplicateStartPolicy::ReturnExistingActive,
        );
        TimeoutCleanup::assertEmbeddedAdmission($startOptions->timeoutCleanupSeconds);

        if ($startOptions->duplicateStartPolicy !== DuplicateStartPolicy::ReturnExistingActive) {
            throw new LogicException(
                'Workflow v2 signalWithStart requires StartOptions::returnExistingActive() semantics.'
            );
        }

        $signalArguments = array_is_list($signalArguments)
            ? array_values($signalArguments)
            : $signalArguments;

        return $this->attemptSignalWithStartInternal($name, $signalArguments, $startArguments, $startOptions);
    }

    public function cancel(?string $reason = null): CommandResult
    {
        $result = $this->attemptCancel($reason);

        if ($result->rejected()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot be cancelled: %s.',
                $this->instance->id,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function requestCancellation(?string $reason = null, int $cleanupTimeoutSeconds = 600): CommandResult
    {
        $result = $this->attemptRequestCancellation($reason, $cleanupTimeoutSeconds);

        if ($result->rejected()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot receive a cancellation request: %s.',
                $this->instance->id,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function signal(string $name, ...$arguments): CommandResult
    {
        $result = $this->attemptSignalWithArguments($name, $arguments);

        if ($result->rejected()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot receive signal [%s]: %s.',
                $this->instance->id,
                $name,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function update(string $method, ...$arguments): mixed
    {
        $result = $this->attemptUpdate($method, ...$arguments);

        if ($result->rejected()) {
            $rejectionMessage = $result->rejectionMessage();

            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot apply update [%s]: %s%s.',
                $this->instance->id,
                $method,
                $result->rejectionReason() ?? 'unknown',
                $rejectionMessage === null ? '' : sprintf(' (%s)', rtrim($rejectionMessage, '.')),
            ));
        }

        if ($result->failed()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] update [%s] failed: %s.',
                $this->instance->id,
                $method,
                $result->failureMessage() ?? 'unknown',
            ));
        }

        if (! $result->completed()) {
            $timedOutSuffix = $result->waitTimedOut()
                ? sprintf(
                    ' after waiting %d second%s',
                    $result->waitTimeoutSeconds(),
                    $result->waitTimeoutSeconds() === 1 ? '' : 's',
                )
                : '';

            throw new LogicException(sprintf(
                'Workflow instance [%s] update [%s] was accepted but did not finish applying%s. Use inspectUpdate(%s) to read the durable update lifecycle or submitUpdate() to return immediately after acceptance.',
                $this->instance->id,
                $method,
                $timedOutSuffix,
                var_export($result->updateId(), true),
            ));
        }

        return $result->result();
    }

    public function attemptUpdate(string $method, ...$arguments): UpdateResult
    {
        return $this->attemptUpdateWithArguments($method, $arguments);
    }

    public function submitUpdate(string $method, ...$arguments): UpdateResult
    {
        return $this->submitUpdateWithArguments($method, $arguments);
    }

    public function inspectUpdate(string $updateId, bool $supportsProtection = true): UpdateResult
    {
        $this->refresh();

        if ($updateId === '') {
            throw new LogicException('Update id cannot be empty.');
        }

        /** @var WorkflowUpdate|null $update */
        $update = $this->scopedUpdateQuery($updateId)
            ->first();

        if (! $update instanceof WorkflowUpdate) {
            $scopeLabel = $this->runTargeted && $this->selectedRunId !== null
                ? sprintf('run [%s]', $this->selectedRunId)
                : sprintf('workflow instance [%s]', $this->instance->id);

            throw new LogicException(sprintf('Update [%s] was not found for %s.', $updateId, $scopeLabel));
        }

        return $this->updateResultFor(
            $update,
            'status',
            readResult: ($supportsProtection && $this->resolvedCommandContext()->supportsProtectedPayloads())
                || RunPayloadProtection::version($update->run) === null,
        );
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    public function submitUpdateWithArguments(
        string $method,
        array $arguments,
        bool $supportsProtection = true
    ): UpdateResult {
        [$command, $update, $resumeTask, $retained] = $this->recordAcceptedUpdateWithArguments(
            $method,
            $arguments,
            $supportsProtection,
        );

        $this->refresh();

        if ($resumeTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch($resumeTask);
        }

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record an update command.',
                $this->instance->id,
            ));
        }

        if ($retained !== null) {
            return UpdateResult::fromCommand($command, null, null, $update, 'accepted')
                ->asRetainedReceipt($retained['verified']);
        }

        if ($command->status !== CommandStatus::Rejected) {
            self::recordUpdateSent($this->instance->id, $method, $arguments);
        }

        return UpdateResult::fromCommand($command, null, null, $update, 'accepted');
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    public function attemptUpdateWithArguments(
        string $method,
        array $arguments,
        bool $supportsProtection = true
    ): UpdateResult {
        [$command, $update, $resumeTask, $retained] = $this->recordAcceptedUpdateWithArguments(
            $method,
            $arguments,
            $supportsProtection,
        );

        $this->refresh();

        if ($resumeTask instanceof WorkflowTask) {
            TaskDispatcher::dispatch($resumeTask);
        }

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record an update command.',
                $this->instance->id,
            ));
        }

        if ($retained === null && $command->status !== CommandStatus::Rejected) {
            self::recordUpdateSent($this->instance->id, $method, $arguments);
        }

        if (! $update instanceof WorkflowUpdate || $command->status === CommandStatus::Rejected) {
            $result = UpdateResult::fromCommand(
                $command,
                null,
                null,
                $update,
                'completed',
                false,
                $this->updateWaitTimeoutSeconds(),
            );

            return $retained === null ? $result : $result->asRetainedReceipt($retained['verified']);
        }

        if ($this->shouldInlineAcceptedUpdateCompletion($update)) {
            $this->processAcceptedUpdateInline($command->workflow_run_id, $update->id);
        }

        $waitTimedOut = $this->waitForAcceptedUpdateToClose($update->id, $this->updateWaitTimeoutSeconds());

        $result = $this->freshUpdateResult(
            $command->id,
            $update->id,
            'completed',
            $waitTimedOut,
            $this->updateWaitTimeoutSeconds(),
        );

        return $retained === null ? $result : $result->asRetainedReceipt($retained['verified']);
    }

    public function repair(): CommandResult
    {
        $result = $this->attemptRepair();

        if ($result->rejected()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot be repaired: %s.',
                $this->instance->id,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function attemptSignal(string $name, ...$arguments): CommandResult
    {
        return $this->attemptSignalWithArguments($name, $arguments);
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    public function attemptSignalWithArguments(
        string $name,
        array $arguments,
        ?string $payloadCodec = null,
        ?string $payloadBlob = null,
        bool $supportsProtection = true,
    ): CommandResult {
        $arguments = array_is_list($arguments)
            ? array_values($arguments)
            : $arguments;

        if ($name === '') {
            throw new LogicException('Signal name cannot be empty.');
        }

        return $this->attemptSignalInternal(
            $name,
            $arguments,
            $payloadCodec,
            $payloadBlob,
            supportsProtection: $supportsProtection,
        );
    }

    /**
     * Deliver a runtime-owned signal that is intentionally absent from the
     * workflow's user-declared signal contract.
     *
     * @param array<int|string, mixed> $arguments
     */
    public function attemptRuntimeSignalWithArguments(
        string $name,
        array $arguments,
        ?string $payloadCodec = null,
        ?string $payloadBlob = null,
    ): CommandResult {
        if ($name !== self::MESSAGE_STREAM_RUNTIME_SIGNAL) {
            throw new LogicException(sprintf('Signal [%s] is not runtime-reserved.', $name));
        }

        $arguments = array_is_list($arguments)
            ? array_values($arguments)
            : $arguments;

        return $this->attemptSignalInternal($name, $arguments, $payloadCodec, $payloadBlob, true);
    }

    /**
     * @internal Control-plane repair of one delayed ordinary workflow-task retry.
     */
    public function attemptFaultBackoffRepair(string $retryTaskId, string $requestId): CommandResult
    {
        CommandRequestIdentity::validate($requestId);
        if (! Str::isUlid($retryTaskId)) {
            throw new InvalidArgumentException('The retry task ID must be a ULID.');
        }

        $context = $this->resolvedCommandContext();
        $attributes = $context->attributes();
        $principal = $attributes['context']['principal'] ?? [];
        $requestedRunId = $this->runTargeted ? $this->selectedRunId : null;
        $digest = hash('sha256', json_encode([
            'workflow-task-fault-backoff-repair-v1',
            $this->commandTargetScope(),
            $requestedRunId,
            $retryTaskId,
            $attributes['source'],
            $principal['type'] ?? null,
            $principal['id'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $token = 'repair-fault-backoff-v1:' . hash('sha256', $requestId);
        $context = $context->with([
            'fault_backoff_repair' => [
                'request_id' => $requestId,
                'retry_task_id' => $retryTaskId,
            ],
        ]);

        $result = SqliteTransaction::run(function () use (
            $retryTaskId,
            $requestedRunId,
            $digest,
            $token,
            $context
        ): CommandResult {
            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()->lockForUpdate()->findOrFail($this->instance->id);
            /** @var WorkflowCommand|null $retained */
            $retained = WorkflowCommand::query()
                ->where('workflow_instance_id', $instance->id)
                ->where('command_type', CommandType::Repair->value)
                ->where('request_id', $token)
                ->lockForUpdate()
                ->first();
            if ($retained !== null) {
                if (CommandRequestIdentity::compareIntent($retained, $digest) === CommandRequestIdentity::INTENT_SAME) {
                    return (new CommandResult($retained))->asRetainedReceipt(true);
                }

                return new CommandResult($this->requestIdConflictSnapshot($instance, $retained, $retryTaskId));
            }

            $run = TaskRepair::currentRunForTargetedRepair($instance);
            $reason = match (true) {
                $run === null => 'instance_not_started',
                $requestedRunId !== null && $run->id !== $requestedRunId => 'selected_run_not_current',
                $run->status->isTerminal() => 'run_not_active',
                default => null,
            };
            $at = now();
            $task = $reason === null && $run instanceof WorkflowRun
                ? TaskRepair::releaseWorkflowTaskFaultBackoff($run, $retryTaskId, $at)
                : null;
            $outcome = $task instanceof WorkflowTask
                ? CommandOutcome::RepairDispatched->value
                : CommandOutcome::RepairNotNeeded->value;
            $codec = $run?->payload_codec ?? CodecRegistry::defaultCodec();
            $command = WorkflowCommand::record($instance, $run, $this->commandAttributesForContext($context, [
                'command_type' => CommandType::Repair->value,
                'target_scope' => $this->commandTargetScope(),
                'requested_workflow_run_id' => $requestedRunId,
                'status' => $reason === null ? CommandStatus::Accepted->value : CommandStatus::Rejected->value,
                'outcome' => $reason === null ? $outcome : $this->rejectionOutcome($reason),
                'rejection_reason' => $reason,
                'payload_codec' => $codec,
                'payload' => Serializer::serializeWithCodec($codec, [
                    'task_id' => $task?->id,
                    'task_type' => $task?->task_type?->value,
                ]),
                'intent_digest' => $digest,
                'accepted_at' => $reason === null ? $at : null,
                'applied_at' => $reason === null ? $at : null,
                'rejected_at' => $reason !== null ? $at : null,
            ]));
            $command->forceFill([
                'request_id' => $token,
            ])->save();
            if ($task instanceof WorkflowTask && $run instanceof WorkflowRun) {
                WorkflowHistoryEvent::record($run, HistoryEventType::RepairRequested, [
                    'workflow_command_id' => $command->id,
                    'workflow_instance_id' => $instance->id,
                    'workflow_run_id' => $run->id,
                    'command_type' => CommandType::Repair->value,
                    'outcome' => $outcome,
                    'task_id' => $task->id,
                    'task_type' => $task->task_type->value,
                ], $task, $command);
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
                TaskDispatcher::dispatch($task);
            }

            return new CommandResult($command);
        }, self::mysqlCommandTransactionAttempts(), admission: function (): void {
            $this->acquireInstanceWriter();
        });

        $this->refresh();

        return $result;
    }

    public function attemptRepair(): CommandResult
    {
        /** @var WorkflowCommand|null $command */
        $command = null;
        $task = null;

        ConfiguredV2Models::connection()->transaction(function () use (&$command, &$task): void {
            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $currentRun = $this->currentRunForInstance($instance, true);

            if (! $currentRun instanceof WorkflowRun) {
                $command = $this->rejectCommand(
                    $instance,
                    null,
                    CommandType::Repair,
                    'instance_not_started',
                    $this->commandTargetScope(),
                );

                return;
            }

            if ($this->runTargeted) {
                /** @var WorkflowRun $run */
                $run = self::runQuery()
                    ->lockForUpdate()
                    ->findOrFail($this->selectedRunId);

                if ($run->id !== $currentRun->id) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::Repair,
                        'selected_run_not_current',
                        $this->commandTargetScope(),
                        [
                            'resolved_workflow_run_id' => $currentRun->id,
                        ],
                    );

                    return;
                }
            } else {
                $run = $currentRun;
            }

            if (in_array($run->status, [
                RunStatus::Completed,
                RunStatus::Failed,
                RunStatus::Cancelled,
                RunStatus::Terminated,
            ], true)) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    CommandType::Repair,
                    'run_not_active',
                    $this->commandTargetScope(),
                );

                return;
            }

            $run->setRelation('instance', $instance);
            $run->setRelation(
                'tasks',
                self::taskQuery()
                    ->where('workflow_run_id', $run->id)
                    ->orderBy('available_at')
                    ->lockForUpdate()
                    ->get()
            );
            $run->setRelation(
                'activityExecutions',
                ActivityExecution::query()
                    ->where('workflow_run_id', $run->id)
                    ->orderBy('sequence')
                    ->lockForUpdate()
                    ->get()
            );
            $run->setRelation(
                'timers',
                WorkflowTimer::query()
                    ->where('workflow_run_id', $run->id)
                    ->orderBy('sequence')
                    ->lockForUpdate()
                    ->get()
            );
            $run->setRelation(
                'failures',
                WorkflowFailure::query()
                    ->where('workflow_run_id', $run->id)
                    ->latest('created_at')
                    ->lockForUpdate()
                    ->get()
            );
            $run->setRelation(
                'historyEvents',
                WorkflowHistoryEvent::query()
                    ->where('workflow_run_id', $run->id)
                    ->orderBy('sequence')
                    ->lockForUpdate()
                    ->get()
            );
            $run->setRelation(
                'childLinks',
                \Workflow\V2\Models\WorkflowLink::query()
                    ->where('parent_workflow_run_id', $run->id)
                    ->oldest('created_at')
                    ->lockForUpdate()
                    ->get()
            );

            app(\Workflow\V2\Support\WorkflowExecutor::class)->recoverClosedChildResolutions($run);
            $summary = self::projectRun($run);

            if (in_array($summary->liveness_state, ['repair_needed', 'workflow_replay_blocked'], true)) {
                $task = TaskRepair::repairRun($run, $summary);
            }

            $run->forceFill([
                'last_progress_at' => now(),
            ])->save();

            /** @var WorkflowCommand $command */
            $command = WorkflowCommand::record($instance, $run, $this->commandAttributes([
                'command_type' => CommandType::Repair->value,
                'target_scope' => $this->commandTargetScope(),
                'status' => CommandStatus::Accepted->value,
                'outcome' => $task instanceof WorkflowTask
                    ? CommandOutcome::RepairDispatched->value
                    : CommandOutcome::RepairNotNeeded->value,
                'payload_codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
                'payload' => Serializer::serializeWithCodec($run->payload_codec ?? CodecRegistry::defaultCodec(), [
                    'liveness_state' => $summary->liveness_state,
                    'wait_kind' => $summary->wait_kind,
                    'task_id' => $task?->id,
                    'task_type' => $task?->task_type?->value,
                ]),
                'accepted_at' => now(),
                'applied_at' => now(),
            ]));

            WorkflowHistoryEvent::record($run, HistoryEventType::RepairRequested, [
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'command_type' => CommandType::Repair->value,
                'outcome' => $command->outcome?->value,
                'liveness_state' => $summary->liveness_state,
                'wait_kind' => $summary->wait_kind,
                'task_id' => $task?->id,
                'task_type' => $task?->task_type?->value,
            ], $task, $command);

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
        });

        $this->refresh();

        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record a repair command.',
                $this->instance->id,
            ));
        }

        return new CommandResult($command);
    }

    public function attemptCancel(?string $reason = null): CommandResult
    {
        return $this->attemptTerminalCommand(CommandType::Cancel, $reason);
    }

    public function attemptRequestCancellation(?string $reason = null, int $cleanupTimeoutSeconds = 600): CommandResult
    {
        return $this->recordCancellationRequest($reason, $cleanupTimeoutSeconds);
    }

    /**
     * Request cooperative cancellation from a recorded direct parent.
     *
     * Reads the parent's accepted context from storage. Callers cannot supply
     * or replace its root identity, requester, lineage or original deadline.
     *
     * @internal Used by cancellation propagation and parent-close enforcement.
     */
    public function attemptRequestCancellationFromParent(string $parentWorkflowRunId): CommandResult
    {
        return $this->recordCancellationRequest(null, 600, $parentWorkflowRunId);
    }

    /**
     * @internal Inherit the accepted context of an original owned Nexus caller.
     */
    public function attemptRequestCancellationFromServiceCall(string $serviceCallId): CommandResult
    {
        return $this->recordCancellationRequest(null, 600, serviceCallId: $serviceCallId);
    }

    /**
     * @internal Read the frozen scope origin from canonical parent history.
     */
    public function attemptRequestCancellationFromScope(
        string $parentWorkflowRunId,
        string $scopeId,
        string $preparationHistoryEventId,
        string $childCallId,
    ): CommandResult {
        return $this->recordCancellationRequest(null, 600, $parentWorkflowRunId, [
            'scope_id' => $scopeId,
            'preparation_history_event_id' => $preparationHistoryEventId,
            'child_call_id' => $childCallId,
        ]);
    }

    /**
     * @internal Read the first failure and child opening from the locked parent history.
     */
    public function attemptRequestCancellationFromParallelGroup(
        string $parentWorkflowRunId,
        string $failureHistoryEventId,
        string $openingHistoryEventId,
    ): CommandResult {
        return $this->recordCancellationRequest(null, 600, $parentWorkflowRunId, parallelGroupTarget: [
            'failure_history_event_id' => $failureHistoryEventId,
            'opening_history_event_id' => $openingHistoryEventId,
        ]);
    }

    public function terminate(?string $reason = null): CommandResult
    {
        $result = $this->attemptTerminate($reason);

        if ($result->rejected()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot be terminated: %s.',
                $this->instance->id,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function attemptTerminate(?string $reason = null): CommandResult
    {
        return $this->attemptTerminalCommand(CommandType::Terminate, $reason);
    }

    /**
     * @internal Apply an immediate policy using the child already selected by the enforcer.
     */
    public static function closeChildWithParentPolicy(
        WorkflowRun $childRun,
        string $childInstanceId,
        WorkflowRun $parentRun,
        ParentClosePolicy $policy,
        string $reason,
    ): void {
        $instance = $childRun->instance;
        if (! $instance instanceof WorkflowInstance || $instance->id !== $childInstanceId) {
            $instance = self::instanceQuery()->findOrFail($childInstanceId);
        }

        // The command still locks the instance and resolves its current run.
        // The temporary handle never needs a second current-run lookup afterwards.
        $stub = new self($instance, $childRun);
        $closedParentId = $parentRun->status->isTerminal() ? $parentRun->id : null;
        $command = match ($policy) {
            ParentClosePolicy::RequestCancel => CommandType::Cancel,
            ParentClosePolicy::Terminate => CommandType::Terminate,
            default => throw new LogicException('An immediate parent-close policy is required.'),
        };
        $stub->attemptTerminalCommand($command, $reason, refresh: false, closedParentId: $closedParentId);
    }

    public function archive(?string $reason = null): CommandResult
    {
        $result = $this->attemptArchive($reason);

        if ($result->rejected()) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot be archived: %s.',
                $this->instance->id,
                $result->rejectionReason() ?? 'unknown',
            ));
        }

        return $result;
    }

    public function attemptArchive(?string $reason = null): CommandResult
    {
        /** @var WorkflowCommand|null $command */
        $command = null;

        ConfiguredV2Models::connection()->transaction(function () use (&$command, $reason): void {
            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $currentRun = $this->currentRunForInstance($instance, true);

            if (! $currentRun instanceof WorkflowRun) {
                $command = $this->rejectCommand(
                    $instance,
                    null,
                    CommandType::Archive,
                    'instance_not_started',
                    $this->commandTargetScope(),
                    $this->archiveCommandPayloadAttributes($reason),
                );

                return;
            }

            if ($this->runTargeted) {
                /** @var WorkflowRun $run */
                $run = self::runQuery()
                    ->lockForUpdate()
                    ->findOrFail($this->selectedRunId);
            } else {
                $run = $currentRun;
            }

            if (! $run->status->isTerminal()) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    CommandType::Archive,
                    'run_not_closed',
                    $this->commandTargetScope(),
                    $this->archiveCommandPayloadAttributes($reason, [
                        'resolved_workflow_run_id' => $currentRun->id,
                    ]),
                );

                return;
            }

            $alreadyArchived = $run->archived_at !== null;

            /** @var WorkflowCommand $command */
            $command = WorkflowCommand::record($instance, $run, $this->commandAttributes([
                'command_type' => CommandType::Archive->value,
                'target_scope' => $this->commandTargetScope(),
                'status' => CommandStatus::Accepted->value,
                'outcome' => $alreadyArchived
                    ? CommandOutcome::ArchiveNotNeeded->value
                    : CommandOutcome::Archived->value,
                ...$this->archiveCommandPayloadAttributes($reason),
                'accepted_at' => now(),
                'applied_at' => now(),
            ]));

            WorkflowHistoryEvent::record($run, HistoryEventType::ArchiveRequested, array_filter([
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'command_type' => CommandType::Archive->value,
                'outcome' => $command->outcome?->value,
                'reason' => $reason,
            ], static fn (mixed $value): bool => $value !== null), null, $command);

            if (! $alreadyArchived) {
                $run->forceFill([
                    'archived_at' => \now('UTC'),
                    'archive_command_id' => $command->id,
                    'archive_reason' => $reason,
                    'last_progress_at' => now(),
                ])->save();

                WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowArchived, array_filter([
                    'workflow_command_id' => $command->id,
                    'workflow_instance_id' => $instance->id,
                    'workflow_run_id' => $run->id,
                    'archive_command_id' => $command->id,
                    'reason' => $reason,
                ], static fn (mixed $value): bool => $value !== null), null, $command);
            }

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
        });

        $this->refresh();

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record an archive command.',
                $this->instance->id,
            ));
        }

        return new CommandResult($command);
    }

    /**
     * Admit one durable signal-external delivery from workflow code.
     *
     * The runtime's delivery calls this after the sender recorded its request,
     * in the target's own transaction, keyed on the target as
     * `workflow-signal:<sender run>:<sequence>`. A repeated delivery returns
     * the retained receipt. Applications cannot use that key prefix.
     *
     * Private: only the runtime's delivery reaches it, through a scoped
     * closure, so no caller can admit a reserved key.
     *
     * @param array<int|string, mixed> $arguments
     */
    private function attemptExternalWorkflowSignal(string $requestId, string $name, array $arguments): CommandResult
    {
        if (! ExternalSignalHistory::isReservedRequestId($requestId)) {
            throw new LogicException('A durable signal-external delivery requires its reserved command key.');
        }

        $clone = $this->withRequestId($requestId);
        $clone->externalSignalRequestId = $requestId;

        return $clone->attemptSignalWithArguments($name, $arguments);
    }

    private function admitOrdinaryStart(
        WorkflowMetadata $metadata,
        StartOptions $options,
        ?array $context,
        ?RecoveryRunAdmission $recovery = null,
    ): StartResult {
        $result = $this->admitStart($metadata, $options, $context, $recovery);
        if (! $result instanceof StartResult) {
            throw new LogicException('Ordinary admission returned a reserved root result.');
        }
        return $result;
    }

    private function admitStart(
        WorkflowMetadata $metadata,
        StartOptions $startOptions,
        ?array $observabilityContext,
        ?RecoveryRunAdmission $recoveryAdmission = null,
        ?\Workflow\V2\Compensation\Admission\RootReservation $rootReservation = null,
    ): StartResult|\Workflow\V2\Compensation\Admission\RootBinding|\Workflow\V2\Compensation\Admission\NeverAdmittedRoot {
        /** @var WorkflowCommand|null $command */
        $command = null;
        $task = null;
        $startedRun = null;
        $rootOutcome = null;
        $preparedProtectedInput = null;

        SqliteTransaction::run(function () use (
            $metadata,
            $startOptions,
            $observabilityContext,
            $recoveryAdmission,
            $rootReservation,
            &$task,
            &$command,
            &$startedRun,
            &$rootOutcome,
            &$preparedProtectedInput,
        ): void {
            $task = null;
            $command = null;
            $startedRun = null;
            $rootOutcome = null;

            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $recoveryIntent = null;
            if ($rootReservation === null) {
                \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertOrdinaryStartAllowed($instance);
            } else {
                if ($recoveryAdmission !== null || $instance->getRawOriginal('native_child_reservation') !== null) {
                    throw new LogicException('Root admission cannot reuse a child or recovery admission.');
                }
                $rootOutcome = \Workflow\V2\Compensation\Admission\RootReservationStore::prepareAdmission(
                    $instance,
                    $rootReservation,
                );
                if ($rootOutcome !== null) {
                    return;
                }
            }
            if ($recoveryAdmission !== null) {
                $workflowClass = TypeRegistry::resolveWorkflowClass(
                    $instance->workflow_class,
                    $instance->workflow_type
                );
                $recoveryIntent = $recoveryAdmission->intent(
                    $instance,
                    $workflowClass,
                    RoutingResolver::workflowConnection($workflowClass, $metadata),
                    RoutingResolver::workflowQueue($workflowClass, $metadata),
                );
                $command = $recoveryAdmission->retained($instance, $recoveryIntent);
                if ($command !== null) {
                    return;
                }
            }

            // Refused recovery requests must not repair pointers or append to a
            // stopped predecessor. The instance writer still serializes admission.
            $run = $recoveryAdmission === null
                ? $this->currentRunForInstance($instance, true)
                : CurrentRunResolver::forInstance($instance, lockForUpdate: true);
            $predecessor = null;
            if ($recoveryAdmission !== null && $recoveryIntent !== null) {
                $creationReceipt = $recoveryAdmission->predecessor($instance, $run, $recoveryIntent);
                if ($run !== null && ! $run->status->isTerminal()) {
                    $command = $this->recordExistingStart(
                        $instance,
                        $run,
                        $metadata,
                        StartOptions::returnExistingActive(),
                        $recoveryAdmission->context(
                            CommandContext::system('compensation_recovery'),
                            $recoveryIntent,
                            $run,
                            $creationReceipt,
                        ),
                    );
                    $recoveryAdmission->bind($command, $run);
                    return;
                }
                $predecessor = $run;
            }

            if ($recoveryAdmission === null && $run instanceof WorkflowRun) {
                $command = $this->recordExistingStart($instance, $run, $metadata, $startOptions);

                return;
            }

            $workflowClass = TypeRegistry::resolveWorkflowClass($instance->workflow_class, $instance->workflow_type);
            if ($rootReservation !== null && $workflowClass !== $rootReservation->identity->workflowClass) {
                throw new LogicException('A root reservation cannot be retargeted through a deployed type alias.');
            }
            $commandContract = RunCommandContract::snapshot($workflowClass);
            [$businessKey, $visibilityLabels, $memo, $searchAttributes] = $this->initialVisibilityMetadata(
                $instance,
                $startOptions,
            );
            if ($recoveryAdmission !== null) {
                $businessKey = $startOptions->businessKey;
                $visibilityLabels = $startOptions->labels ?: null;
                $memo = $startOptions->memo ?: null;
                $searchAttributes = $startOptions->searchAttributes ?: null;
            }
            $executionTimeoutSeconds = $startOptions->executionTimeoutSeconds;
            $runTimeoutSeconds = $startOptions->runTimeoutSeconds;
            $connection = RoutingResolver::workflowConnection($workflowClass, $metadata);
            $queue = RoutingResolver::workflowQueue($workflowClass, $metadata);
            $protectionVersion = $this->protectPayloads ? RunPayloadProtection::VERSION : RunPayloadProtection::version(
                $predecessor
            );
            if ($protectionVersion !== null && ! $this->resolvedCommandContext()->supportsProtectedPayloads()) {
                throw new PayloadProtectionException('payload_envelope_unsupported');
            }
            $command = $this->rejectIncompatibleStart(
                $instance,
                $metadata->arguments,
                $connection,
                $queue,
                $protectionVersion,
            );
            if ($command instanceof WorkflowCommand) {
                if ($rootReservation !== null) {
                    throw new LogicException('The reserved root is incompatible with the available worker fleet.');
                }
                return;
            }

            if ($instance->workflow_class !== $workflowClass) {
                $instance->forceFill([
                    'workflow_class' => $workflowClass,
                ])->save();
            }

            $startedAt = now();
            $executionDeadlineAt = $executionTimeoutSeconds !== null
                ? $startedAt->copy()
                    ->addSeconds($executionTimeoutSeconds)
                : null;
            $runDeadlineAt = $runTimeoutSeconds !== null
                ? $startedAt->copy()
                    ->addSeconds($runTimeoutSeconds)
                : null;
            if ($predecessor !== null) {
                $executionDeadlineAt = $predecessor->execution_deadline_at;
                $runDeadlineAt = $predecessor->run_deadline_at;
            }
            $payloadCodec = $this->protectedScheduleInput === null ? CodecRegistry::defaultCodec() : 'avro';
            $namespace = is_string($instance->namespace) ? $instance->namespace : null;
            if ($this->protectedScheduleInput !== null) {
                $serializedArguments = $this->protectedScheduleInput;
                StructuralLimits::guardPayloadSize($serializedArguments);
            } elseif ($protectionVersion === null) {
                $serializedArguments = ExternalPayloads::externalizeForNamespace(
                    Serializer::serializeWithCodec($payloadCodec, $metadata->arguments),
                    $payloadCodec,
                    $namespace,
                );
            } else {
                // The transaction may retry after offload. Keep one envelope
                // and reference for this admission even if it has to retry.
                $preparedProtectedInput ??= ExternalPayloads::externalizeForNamespace(
                    RunPayloadProtection::seal(
                        $protectionVersion,
                        $namespace,
                        $payloadCodec,
                        'workflow_input',
                        $metadata->arguments
                    ),
                    $payloadCodec,
                    $namespace,
                );
                $serializedArguments = $preparedProtectedInput;
                StructuralLimits::guardPayloadSize($serializedArguments);
            }

            /** @var WorkflowRun $run */
            $run = self::runQuery()->create([
                ...($rootReservation === null ? [] : [
                    'id' => $rootReservation->originalRunId,
                ]),
                'workflow_instance_id' => $instance->id,
                'run_number' => $instance->run_count + 1,
                'observability_context' => $observabilityContext,
                'workflow_class' => $workflowClass,
                'workflow_type' => $instance->workflow_type,
                'namespace' => $instance->namespace,
                'business_key' => $businessKey,
                'visibility_labels' => $visibilityLabels,
                'run_timeout_seconds' => $runTimeoutSeconds,
                'execution_deadline_at' => $executionDeadlineAt,
                'run_deadline_at' => $runDeadlineAt,
                // Only an opted-in run writes the column, so custom run tables without
                // it keep working until they migrate (#863).
                ...(($timeoutCleanupWorkDeadline = TimeoutCleanup::workDeadline(
                    $startOptions->timeoutCleanupSeconds,
                    $executionDeadlineAt,
                    $runDeadlineAt,
                )) === null ? [] : [
                    'timeout_cleanup_work_deadline_at' => $timeoutCleanupWorkDeadline,
                ]),
                'status' => RunStatus::Pending->value,
                'compatibility' => WorkerCompatibility::current(),
                'payload_codec' => $payloadCodec,
                ...($protectionVersion === null ? [] : [
                    'payload_protection_version' => $protectionVersion,
                ]),
                'arguments' => $serializedArguments,
                'connection' => $connection,
                'queue' => $queue,
                ...TaskSchedulingFields::nonDefault([
                    'priority' => $startOptions->priority,
                    'fairness_key' => $startOptions->fairnessKey,
                    'fairness_weight' => $startOptions->fairnessWeight,
                ]),
                'started_at' => $startedAt,
                'last_progress_at' => $startedAt,
                'last_history_sequence' => 0,
            ]);

            $this->seedTypedVisibilityMetadata($run, $memo, $searchAttributes);

            $startContext = null;
            if ($recoveryAdmission !== null && $recoveryIntent !== null) {
                $startContext = $recoveryAdmission->context(
                    CommandContext::system('compensation_recovery'),
                    $recoveryIntent,
                    $run,
                );
            } elseif ($rootReservation !== null) {
                $startContext = CommandContext::system('root_scope_admission')->with([
                    'root_scope_admission' => [
                        'version' => 1,
                        'reservationFingerprint' => $rootReservation->fingerprint(),
                        'originalRunId' => $rootReservation->originalRunId,
                        'scope' => $rootReservation->identity->scope->toArray(),
                    ],
                ]);
            }
            $command = $this->recordNewStartCommand(
                $instance,
                $run,
                $payloadCodec,
                $serializedArguments,
                $startContext,
            );
            $recoveryAdmission?->bind($command, $run);
            $recoveryLink = null;
            if ($recoveryAdmission !== null && $predecessor !== null) {
                $recoveryLink = $recoveryAdmission->link($predecessor, $run);
            }

            $instance->forceFill([
                'current_run_id' => $run->id,
                'business_key' => $businessKey,
                'visibility_labels' => $visibilityLabels,
                'memo' => $memo,
                'execution_timeout_seconds' => $executionTimeoutSeconds,
                'started_at' => $predecessor === null ? $startedAt : $instance->started_at,
                'run_count' => $run->run_number,
            ])->save();

            $memoPayload = self::visibilityMetadataPayload($memo);
            $searchAttributesPayload = self::visibilityMetadataPayload($searchAttributes);

            $this->recordInitialStartAccepted($instance, $run, $command, $memoPayload, $searchAttributesPayload);
            $this->recordWorkflowStartedHistory($instance, $run, $command, $workflowClass, $commandContract, [
                'memo' => $memoPayload,
                'search_attributes' => $searchAttributesPayload,
                'execution_timeout_seconds' => $executionTimeoutSeconds,
                'run_timeout_seconds' => $runTimeoutSeconds,
                'execution_deadline_at' => $executionDeadlineAt,
                'run_deadline_at' => $runDeadlineAt,
                ...($recoveryAdmission === null ? [] : [
                    'compensation_recovery' => $command->context['compensation_recovery'],
                ]),
                ...($recoveryLink === null ? [] : [
                    'continued_from_run_id' => $predecessor->id,
                    'workflow_link_id' => $recoveryLink->id,
                    'recovery_kind' => 'compensation_recovery_restart',
                ]),
                ...($rootReservation === null ? [] : [
                    'root_scope_admission' => $command->context['root_scope_admission'],
                ]),
                TimeoutCleanup::STARTED_KEY => TimeoutCleanup::startedPayload(
                    $startOptions->timeoutCleanupSeconds,
                    $executionDeadlineAt,
                    $runDeadlineAt,
                ),
            ]);

            if ($rootReservation !== null) {
                $rootOutcome = \Workflow\V2\Compensation\Admission\RootReservationStore::recordAdmission(
                    $instance,
                    $rootReservation,
                    $run,
                    $command,
                );
            }
            $task = $this->createInitialWorkflowTask($run);

            self::projectRun($run, ['instance', 'tasks', 'activityExecutions', 'failures', 'historyEvents']);

            $startedRun = $run;
        }, self::storageTransactionAttempts(), admission: function (): void {
            $this->acquireInstanceWriter();
        });

        if ($startedRun instanceof WorkflowRun) {
            LifecycleEventDispatcher::workflowStarted($startedRun);
        }

        $this->refresh();

        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }

        if ($rootReservation !== null && $rootOutcome !== null) {
            return $rootOutcome;
        }
        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record a start command.',
                $this->instance->id
            ));
        }

        return StartResult::fromCommand($command);
    }

    private function recordExistingStart(
        WorkflowInstance $instance,
        WorkflowRun $run,
        WorkflowMetadata $metadata,
        StartOptions $startOptions,
        ?CommandContext $commandContext = null,
    ): WorkflowCommand {
        $canReturnExisting = $startOptions->duplicateStartPolicy === DuplicateStartPolicy::ReturnExistingActive
            && in_array($run->status, [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting], true);

        $protectionVersion = RunPayloadProtection::version($run);
        $context = $commandContext ?? $this->resolvedCommandContext();
        $this->assertCommandProtectionMode($run, $context->supportsProtectedPayloads());
        $codec = $run->payload_codec ?? CodecRegistry::defaultCodec();
        if ($this->protectedScheduleInput !== null && ($protectionVersion !== RunPayloadProtection::VERSION || $codec !== 'avro')) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }

        $command = WorkflowCommand::record($instance, $run, $this->commandAttributesForContext(
            $this->startPayloadContext($commandContext, $protectionVersion),
            [
                'command_type' => CommandType::Start->value,
                'target_scope' => 'instance',
                'status' => $canReturnExisting
                    ? CommandStatus::Accepted->value
                    : CommandStatus::Rejected->value,
                'outcome' => $canReturnExisting
                    ? CommandOutcome::ReturnedExistingActive->value
                    : CommandOutcome::RejectedDuplicate->value,
                'payload_codec' => $codec,
                'payload' => $this->protectedScheduleInput ?? RunPayloadProtection::seal(
                    $protectionVersion,
                    $run->namespace,
                    $codec,
                    'workflow_input',
                    $metadata->arguments,
                ),
                'rejection_reason' => $canReturnExisting
                    ? null
                    : 'instance_already_started',
                'accepted_at' => $canReturnExisting
                    ? now()
                    : null,
                'applied_at' => $canReturnExisting
                    ? now()
                    : null,
                'rejected_at' => $canReturnExisting
                    ? null
                    : now(),
            ]
        ));

        WorkflowHistoryEvent::record($run, $canReturnExisting
            ? HistoryEventType::StartAccepted
            : HistoryEventType::StartRejected, [
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'workflow_class' => $run->workflow_class,
                'workflow_type' => $run->workflow_type,
                'business_key' => $run->business_key,
                'visibility_labels' => $run->visibility_labels,
                'memo' => AvroValueJsonProjection::project($run->typedMemos()),
                'search_attributes' => $run->typedSearchAttributes(),
                'outcome' => $command->outcome?->value,
                'rejection_reason' => $command->rejection_reason,
            ], null, $command);

        self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

        return $command;
    }

    /**
     * @return array{mixed, array|null, array|null, array|null}
     */
    private function initialVisibilityMetadata(WorkflowInstance $instance, StartOptions $startOptions): array
    {
        $businessKey = $startOptions->businessKey ?? $instance->business_key;
        $visibilityLabels = $startOptions->labels !== []
            ? $startOptions->labels
            : (is_array($instance->visibility_labels) ? $instance->visibility_labels : null);
        $memo = $startOptions->memo !== []
            ? $startOptions->memo
            : (is_array($instance->memo) ? $instance->memo : null);
        $searchAttributes = $startOptions->searchAttributes !== []
            ? $startOptions->searchAttributes
            : null;

        return [$businessKey, $visibilityLabels, $memo, $searchAttributes];
    }

    private function createInitialWorkflowTask(WorkflowRun $run): WorkflowTask
    {
        return self::taskQuery()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now(),
            'payload' => [],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);
    }

    private function acquireInstanceWriter(): void
    {
        $instance = self::instanceQuery();
        $key = $instance->getModel()
            ->getKeyName();
        $instance->whereKey($this->instance->id)
            ->toBase()
            ->update([
                $key => $this->instance->id,
            ]);
    }

    private function rejectIncompatibleStart(
        WorkflowInstance $instance,
        array $arguments,
        ?string $connection,
        ?string $queue,
        ?int $protectionVersion,
    ): ?WorkflowCommand {
        $reason = WorkflowStartGate::blockedReason(WorkerCompatibility::current(), $connection, $queue);
        if ($reason === null) {
            return null;
        }

        $message = WorkflowStartGate::blockedMessage(
            sprintf('Workflow instance [%s] cannot start.', $instance->id),
            WorkerCompatibility::current(),
            $connection,
            $queue,
        ) ?? sprintf('Workflow instance [%s] cannot start.', $instance->id);
        if ($this->protectedScheduleInput !== null) {
            throw new WorkflowExecutionUnavailableException('start', $instance->id, $reason, $message);
        }

        return $this->rejectStartCommand($instance, $arguments, $reason, $message, $protectionVersion);
    }

    private function recordInitialStartAccepted(
        WorkflowInstance $instance,
        WorkflowRun $run,
        WorkflowCommand $command,
        ?array $memo,
        ?array $searchAttributes,
    ): void {
        WorkflowHistoryEvent::record($run, HistoryEventType::StartAccepted, [
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $run->workflow_class,
            'workflow_type' => $run->workflow_type,
            'business_key' => $run->business_key,
            'visibility_labels' => $run->visibility_labels,
            'memo' => $memo,
            'search_attributes' => $searchAttributes,
            'outcome' => $command->outcome?->value,
        ], null, $command);
    }

    private function recordNewStartCommand(
        WorkflowInstance $instance,
        WorkflowRun $run,
        string $payloadCodec,
        string $arguments,
        ?CommandContext $commandContext = null,
    ): WorkflowCommand {
        $attributes = [
            'command_type' => CommandType::Start->value,
            'target_scope' => 'instance',
            'status' => CommandStatus::Accepted->value,
            'outcome' => CommandOutcome::StartedNew->value,
            'payload_codec' => $payloadCodec,
            'payload' => $arguments,
            'accepted_at' => now(),
            'applied_at' => now(),
        ];

        return WorkflowCommand::record($instance, $run, $this->commandAttributesForContext(
            $this->startPayloadContext($commandContext, RunPayloadProtection::version($run)),
            $attributes,
        ));
    }

    private function startPayloadContext(?CommandContext $context, ?int $version): CommandContext
    {
        $context ??= $this->resolvedCommandContext();

        return $version === null ? $context : $context->with([
            'payload_protection_version' => $version,
        ]);
    }

    /**
     * A compensation recovery run records the definition version its admission
     * receipt bound, which stays version 1 like other compensation descriptors.
     * Other starts record the configured version.
     *
     * @param array<string, mixed> $startMetadata
     */
    private static function recoveryDefinitionFingerprintVersion(array $startMetadata): ?int
    {
        $receipt = $startMetadata['compensation_recovery'] ?? null;
        $definition = is_array($receipt) ? ($receipt['intent']['binding']['definition'] ?? null) : null;

        return is_string($definition) ? SourceFingerprint::versionOf($definition) : null;
    }

    /**
     * @param array{
     *     memo: array|null,
     *     search_attributes: array|null,
     *     execution_timeout_seconds: int|null,
     *     run_timeout_seconds: int|null,
     *     execution_deadline_at: CarbonInterface|null,
     *     run_deadline_at: CarbonInterface|null
     * } $startMetadata
     */
    private function recordWorkflowStartedHistory(
        WorkflowInstance $instance,
        WorkflowRun $run,
        WorkflowCommand $command,
        string $workflowClass,
        array $commandContract,
        array $startMetadata,
    ): void {
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $run->workflow_class,
            'workflow_type' => $run->workflow_type,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_command_id' => $command->id,
            'business_key' => $run->business_key,
            'visibility_labels' => $run->visibility_labels,
            'memo' => $startMetadata['memo'],
            'search_attributes' => $startMetadata['search_attributes'],
            'execution_timeout_seconds' => $startMetadata['execution_timeout_seconds'],
            'run_timeout_seconds' => $startMetadata['run_timeout_seconds'],
            'execution_deadline_at' => $startMetadata['execution_deadline_at']?->toIso8601String(),
            'run_deadline_at' => $startMetadata['run_deadline_at']?->toIso8601String(),
            ...(isset($startMetadata['compensation_recovery']) ? [
                'compensation_recovery' => $startMetadata['compensation_recovery'],
            ] : []),
            ...(isset($startMetadata['root_scope_admission']) ? [
                'root_scope_admission' => $startMetadata['root_scope_admission'],
            ] : []),
            ...(isset($startMetadata['continued_from_run_id']) ? [
                'continued_from_run_id' => $startMetadata['continued_from_run_id'],
                'workflow_link_id' => $startMetadata['workflow_link_id'],
                'recovery_kind' => $startMetadata['recovery_kind'],
            ] : []),
            ...(isset($startMetadata[TimeoutCleanup::STARTED_KEY]) ? [
                TimeoutCleanup::STARTED_KEY => $startMetadata[TimeoutCleanup::STARTED_KEY],
            ] : []),
            'workflow_definition_fingerprint' => WorkflowDefinition::fingerprint(
                $workflowClass,
                self::recoveryDefinitionFingerprintVersion($startMetadata),
            ),
            'declared_queries' => $commandContract['queries'],
            'declared_query_contracts' => $commandContract['query_contracts'],
            'declared_signals' => $commandContract['signals'],
            'declared_signal_contracts' => $commandContract['signal_contracts'],
            'declared_updates' => $commandContract['updates'],
            'declared_update_contracts' => $commandContract['update_contracts'],
            'declared_entry_method' => $commandContract['entry_method'],
            'declared_entry_mode' => $commandContract['entry_mode'],
            'declared_entry_declaring_class' => $commandContract['entry_declaring_class'],
        ], null, $command);
    }

    /**
     * @param array{scope_id: string, preparation_history_event_id: string, child_call_id: string}|null $scopeTarget
     * @param array{failure_history_event_id: string, opening_history_event_id: string}|null $parallelGroupTarget
     */
    private function recordCancellationRequest(
        ?string $reason,
        int $cleanupTimeoutSeconds,
        ?string $parentWorkflowRunId = null,
        ?array $scopeTarget = null,
        ?string $serviceCallId = null,
        ?array $parallelGroupTarget = null,
    ): CommandResult {
        if ($cleanupTimeoutSeconds < 1 || $cleanupTimeoutSeconds > 3600) {
            throw new LogicException('Cancellation cleanup timeout must be between 1 and 3600 seconds.');
        }

        $incomingContext = $parentWorkflowRunId === null && $scopeTarget === null && $serviceCallId === null
            ? TraceCarrier::captureConfigured() : null;
        /** @var WorkflowCommand|null $command */
        $command = null;
        $task = null;

        ConfiguredV2Models::connection()->transaction(function () use (
            &$command,
            &$task,
            $reason,
            $cleanupTimeoutSeconds,
            $parentWorkflowRunId,
            $scopeTarget,
            $serviceCallId,
            $parallelGroupTarget,
            $incomingContext
        ): void {
            $command = null;
            $task = null;
            // Scoped actors hold the parent prefix before touching a child instance.
            /** @var WorkflowRun|null $scopeParent */
            $scopeParent = $scopeTarget === null ? null : self::runQuery()->lockForUpdate()->findOrFail(
                $parentWorkflowRunId
            );
            /** @var WorkflowRun|null $parallelParent */
            $parallelParent = $parallelGroupTarget === null ? null : self::runQuery()->lockForUpdate()->findOrFail(
                $parentWorkflowRunId
            );
            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()->lockForUpdate()->findOrFail($this->instance->id);
            $currentRun = $this->currentRunForInstance($instance, true);

            if (! $currentRun instanceof WorkflowRun) {
                $command = $this->rejectCommand(
                    $instance,
                    null,
                    CommandType::RequestCancellation,
                    'instance_not_started',
                    $this->commandTargetScope(),
                );

                return;
            }

            if ($this->runTargeted) {
                /** @var WorkflowRun $run */
                $run = self::runQuery()->lockForUpdate()->findOrFail($this->selectedRunId);

                if ($run->id !== $currentRun->id) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        'selected_run_not_current',
                        $this->commandTargetScope(),
                        [
                            'resolved_workflow_run_id' => $currentRun->id,
                        ],
                    );

                    return;
                }
            } else {
                $run = $currentRun;
            }

            $parentContext = null;
            $scopeOrigin = null;
            $scopePreparation = null;
            $scopeDeadline = null;
            if ($scopeParent !== null && $scopeTarget !== null) {
                try {
                    $scopePreparation = \Workflow\V2\Support\ScopedCancellationPreparation::forScope(
                        $scopeParent,
                        $scopeTarget['scope_id'],
                        $scopeTarget['preparation_history_event_id']
                    );
                } catch (LogicException $error) {
                    if (! in_array($error->getMessage(), [
                        'cancellation_scope_preparation_reference_invalid', 'cancellation_scope_descendant_not_prepared',
                    ], true)) {
                        throw $error;
                    }
                }
                $member = $scopePreparation === null ? null : collect($scopePreparation->childMembers)
                    ->firstWhere('child_call_id', $scopeTarget['child_call_id']);
                if ((\Workflow\V2\Support\ImportedLineageReferences::imported($scopeParent)
                    || \Workflow\V2\Support\ImportedLineageReferences::imported($run))
                    && ($member === null || ! \Workflow\V2\Support\ImportedLineageReferences::allowsChild(
                        $scopeParent,
                        $run,
                        $member['sequence'],
                        $scopeTarget['child_call_id'],
                        true
                    ))) {
                    throw new LogicException('cancellation_scope_child_target_mismatch');
                }
                if ($scopePreparation === null || $scopePreparation->historyEventId !== $scopeTarget['preparation_history_event_id']
                    || $member === null || $member['child_workflow_instance_id'] !== $instance->id
                    || $member['child_workflow_run_id'] !== $run->id || $member['cancellation_policy'] === 'abandon'
                    || $scopeParent->namespace !== $run->namespace) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        'cancellation_scope_child_target_mismatch',
                        $this->commandTargetScope()
                    );
                    return;
                }
                $scopeOrigin = $scopePreparation->context;
                $parentContext = $scopeOrigin->rootContext;
            } elseif ($parallelParent instanceof WorkflowRun && $parallelGroupTarget !== null) {
                $parentContext = ParallelGroupCancellation::childOrigin(
                    $parallelParent,
                    $run,
                    $parallelGroupTarget['failure_history_event_id'],
                    $parallelGroupTarget['opening_history_event_id'],
                );
                if ($parentContext === null) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        'cancellation_parallel_group_target_mismatch',
                        $this->commandTargetScope(),
                    );
                    return;
                }
            } elseif ($serviceCallId !== null) {
                try {
                    $parentContext = ServiceCallCancellationOrigin::forTarget($serviceCallId, $run);
                } catch (LogicException $error) {
                    if (! str_starts_with($error->getMessage(), 'nexus_cancellation_')) {
                        throw $error;
                    }
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        $error->getMessage(),
                        $this->commandTargetScope()
                    );
                    return;
                }
            } elseif ($parentWorkflowRunId !== null) {
                $linked = WorkflowLink::query()
                    ->where('parent_workflow_run_id', $parentWorkflowRunId)
                    ->where('child_workflow_run_id', $run->id)
                    ->where('child_workflow_instance_id', $instance->id)
                    ->where('link_type', 'child_workflow')
                    ->exists()
                    // A continued run applies the policy of a child its chain handed to it (#868).
                    || ChildSupervision::supervisesTransferredChild($parentWorkflowRunId, $instance->id);
                /** @var WorkflowRun|null $parent */
                $parent = $linked ? self::runQuery()->find($parentWorkflowRunId) : null;
                /** @var WorkflowCommand|null $parentCommand */
                $parentCommand = $parent instanceof WorkflowRun && is_string($parent->cancellation_request_command_id)
                    ? WorkflowCommand::query()->find($parent->cancellation_request_command_id) : null;
                $parentContext = $parentCommand instanceof WorkflowCommand
                    ? (new CommandResult($parentCommand))->cancellationContext()
                    : ($parent instanceof WorkflowRun && $parent->cancellation_request_command_id === null
                        ? ParentCloseCancellation::context($parent) : null);
                $parentEntry = $parentContext !== null ? $parentContext->lineage[count(
                    $parentContext->lineage
                ) - 1] : null;
                $failure = ! $linked ? 'cancellation_parent_not_linked'
                    : ($parentContext === null ? 'cancellation_parent_context_unavailable'
                        : (($parentCommand !== null && ($parentCommand->status !== CommandStatus::Accepted
                            || $parentCommand->command_type !== CommandType::RequestCancellation
                            || $parentContext->requestId !== $parentCommand->id))
                            || $parentEntry['workflow_run_id'] !== $parent->id
                            || $parentEntry['workflow_instance_id'] !== $parent->workflow_instance_id
                                ? 'cancellation_parent_context_mismatch'
                                : (in_array($run->id, array_column($parentContext->lineage, 'workflow_run_id'), true)
                                    ? 'cancellation_lineage_cycle' : null)));
                if ($failure !== null) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        $failure,
                        $this->commandTargetScope()
                    );

                    return;
                }
            }

            if (is_string($run->cancellation_request_command_id)) {
                $existing = WorkflowCommand::query()->findOrFail($run->cancellation_request_command_id);
                $existingContext = (new CommandResult($existing))->cancellationContext();
                if ($existingContext?->isTimeout() === true && $parentContext === null && $this->runIsActive($run)) {
                    // Audit the user's request without replacing the engine's
                    // timeout interruption or renewing its admitted budget.
                    $codec = $run->payload_codec ?? CodecRegistry::defaultCodec();
                    $command = WorkflowCommand::record($instance, $run, $this->commandAttributes([
                        'command_type' => CommandType::RequestCancellation->value,
                        'target_scope' => $this->commandTargetScope(),
                        'status' => CommandStatus::Accepted->value,
                        'outcome' => CommandOutcome::CancellationRequested->value,
                        'payload_codec' => $codec,
                        'payload' => Serializer::serializeWithCodec($codec, [
                            'reason' => $reason,
                            'existing_request_id' => $existing->id,
                            'cleanup_deadline_at' => $run->cancellation_deadline_at?->toISOString(),
                            'cancellation' => $existingContext->toArray(),
                        ]),
                        'accepted_at' => now(),
                        'applied_at' => now(),
                    ]));

                    return;
                }
                if ($parentContext !== null && $existingContext?->rootRequestId !== $parentContext->rootRequestId) {
                    $codec = $run->payload_codec ?? CodecRegistry::defaultCodec();
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        'cancellation_root_conflict',
                        $this->commandTargetScope(),
                        [
                            'payload' => Serializer::serializeWithCodec($codec, [
                                'existing_request_id' => $existing->id,
                                'existing_root_request_id' => $existingContext?->rootRequestId,
                                'existing_cleanup_deadline_at' => $run->cancellation_deadline_at?->toISOString(),
                                'incoming_root_request_id' => $parentContext->rootRequestId,
                                'incoming_cleanup_deadline_at' => ($scopeOrigin?->deadline() ?? $parentContext->deadline())
                                    ->toISOString(),
                            ]),
                        ]
                    );
                } else {
                    if ($scopeOrigin !== null && $existingContext?->scopeOrigin?->toArray() !== $scopeOrigin->toArray()) {
                        $command = $this->rejectCommand(
                            $instance,
                            $run,
                            CommandType::RequestCancellation,
                            'cancellation_scope_child_origin_conflict',
                            $this->commandTargetScope()
                        );
                    } else {
                        $command = $existing;
                    }
                }

                return;
            }

            if (! $this->runIsActive($run)) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    CommandType::RequestCancellation,
                    'run_not_active',
                    $this->commandTargetScope(),
                );

                return;
            }
            $unsupported = ServiceOperationCancellation::unsupportedReason($run, $parentContext?->rootRequestId);
            if ($unsupported !== null) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    CommandType::RequestCancellation,
                    'nexus_cooperative_cancellation_not_supported',
                    $this->commandTargetScope(),
                    [
                        'payload' => Serializer::serializeWithCodec($run->payload_codec, $unsupported),
                    ]
                );
                return;
            }
            if ($scopeOrigin !== null && $scopeParent !== null && $scopeTarget !== null) {
                $authority = CancellationScopeRequests::authority($scopeParent, $scopeTarget['scope_id']);
                if (! $authority['active'] || now()->gte($scopeOrigin->deadline())
                    || now()
                        ->gte(CarbonImmutable::parse($scopePreparation->authorityDeadlineAt))) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::RequestCancellation,
                        'cancellation_scope_authority_expired',
                        $this->commandTargetScope()
                    );
                    return;
                }
                $scopeDeadline = CarbonImmutable::parse($scopePreparation->authorityDeadlineAt);
                if ($authority['deadline_at'] !== null && CarbonImmutable::parse($authority['deadline_at'])->lessThan(
                    $scopeDeadline
                )) {
                    $scopeDeadline = CarbonImmutable::parse($authority['deadline_at']);
                }
            }

            $requestedAt = now();
            $deadline = $scopeDeadline ?? $scopeOrigin?->deadline() ?? $parentContext?->deadline() ?? $requestedAt->copy()
                ->addSeconds($cleanupTimeoutSeconds);
            if ($run->timeout_cleanup_work_deadline_at !== null) {
                [, $hardDeadline] = TimeoutCleanup::earliestHardDeadline($run);
                if ($hardDeadline !== null && $hardDeadline->lt($deadline)) {
                    $deadline = $hardDeadline;
                }
            }
            $reason = $parentContext?->reason ?? $reason;
            $requestId = (string) Str::ulid();
            $caller = $this->resolvedCommandContext()
                ->attributes();
            $context = $scopeOrigin !== null
                ? CancellationContext::fromScopeContext(
                    $scopeOrigin,
                    $requestId,
                    $instance->id,
                    $run->id,
                    $scopeDeadline
                )->toArray()
                : ($parentContext !== null
                ? $parentContext->forDescendant($requestId, $instance->id, $run->id)
                    ->toArray()
                : CancellationContext::fromArray([
                    'schema' => 'durable-workflow.cancellation-context/v1',
                    'request_id' => $requestId,
                    'root_request_id' => $requestId,
                    'root_workflow_instance_id' => $instance->id,
                    'root_workflow_run_id' => $run->id,
                    'parent_request_id' => null,
                    'reason' => $reason,
                    'requester' => array_intersect_key(
                        $caller['context']['principal'] ?? $caller['context']['caller'],
                        array_flip(['type', 'id', 'label']),
                    ),
                    'source' => $caller['source'],
                    'requested_at' => $requestedAt->toISOString(),
                    'cleanup_deadline_at' => $deadline->toISOString(),
                    'lineage' => [[
                        'request_id' => $requestId,
                        'workflow_instance_id' => $instance->id,
                        'workflow_run_id' => $run->id,
                    ]],
                ])->toArray());
            /** @var WorkflowCommand $command */
            $command = WorkflowCommand::record($instance, $run, $this->commandAttributes([
                'id' => $requestId,
                'command_type' => CommandType::RequestCancellation->value,
                'target_scope' => $this->commandTargetScope(),
                'status' => CommandStatus::Accepted->value,
                'outcome' => CommandOutcome::CancellationRequested->value,
                'observability_context' => $incomingContext,
                'payload_codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
                'payload' => Serializer::serializeWithCodec(
                    $run->payload_codec ?? CodecRegistry::defaultCodec(),
                    [
                        'reason' => $reason,
                        'cleanup_deadline_at' => $deadline->toISOString(),
                        'cancellation' => $context,
                    ],
                ),
                'accepted_at' => $requestedAt,
                'applied_at' => $requestedAt,
            ]));

            $run->forceFill([
                'cancellation_request_command_id' => $command->id,
                'cancellation_requested_at' => $requestedAt,
                'cancellation_deadline_at' => $deadline,
                'last_progress_at' => $requestedAt,
            ])->save();

            WorkflowHistoryEvent::record($run, HistoryEventType::CooperativeCancellationRequested, array_filter([
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'command_type' => CommandType::RequestCancellation->value,
                'reason' => $reason,
                'cleanup_deadline_at' => $deadline->toISOString(),
                'cancellation' => $context,
            ], static fn (mixed $value): bool => $value !== null), null, $command);

            // Accept the unshielded subtree in this same transaction. Replay
            // and replacement workers inherit this request's original budget.
            CancellationScopeDescendants::request($run, CancellationScopeHistory::ROOT_SCOPE_ID);

            if (! $this->hasOpenWorkflowTask($run->id)) {
                /** @var WorkflowTask $task */
                $task = self::taskQuery()->create([
                    'workflow_run_id' => $run->id,
                    'namespace' => $run->namespace,
                    'task_type' => TaskType::Workflow->value,
                    'status' => TaskStatus::Ready->value,
                    'available_at' => $requestedAt,
                    'payload' => [
                        'resume_source_kind' => 'cancellation_request',
                        'resume_source_id' => $command->id,
                        'workflow_command_id' => $command->id,
                    ],
                    'connection' => $run->connection,
                    'queue' => $run->queue,
                    'compatibility' => $run->compatibility,
                ]);
            }

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
        }, 3);

        $this->refresh();

        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record a cancellation request.',
                $this->instance->id,
            ));
        }

        return new CommandResult($command);
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @return array{0: WorkflowCommand|null, 1: WorkflowUpdate|null, 2: WorkflowTask|null, 3: array{verified: bool}|null}
     */
    private function recordAcceptedUpdateWithArguments(
        string $method,
        array $arguments,
        bool $supportsProtection
    ): array {
        $this->validateCommandRequestId(CommandType::Update);
        $this->refresh();
        $incomingContext = TraceCarrier::captureConfigured();

        /** @var WorkflowCommand|null $command */
        $command = null;
        /** @var WorkflowUpdate|null $update */
        $update = null;
        /** @var WorkflowTask|null $resumeTask */
        $resumeTask = null;
        /** @var array{verified: bool}|null $retained */
        $retained = null;
        $preparedProtectedUpdate = null;

        ConfiguredV2Models::connection()->transaction(function () use (
            $method,
            $arguments,
            $supportsProtection,
            &$command,
            &$update,
            &$resumeTask,
            &$retained,
            &$preparedProtectedUpdate,
            $incomingContext
        ): void {
            $retained = null;

            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $internalCommand = $this->existingInternalCommandForRequest($instance, CommandType::Update);
            if ($internalCommand instanceof WorkflowCommand) {
                RunPayloadProtection::refuseUnsupported($internalCommand->run);
                $command = $internalCommand;
                $update = $this->updateForCommand($command);
                return;
            }

            $commandContext = $this->resolvedCommandContext();
            $supportsProtection = $supportsProtection && $commandContext->supportsProtectedPayloads()
                && ! $this->usesInternalCommandIdentity($commandContext->attributes()['context']);

            // A keyed retry is answered from its retained receipt before any run
            // resolution, so closure or continuation never admits it again.
            $retainedReceipt = $this->retainedCommandForRequest(
                $instance,
                CommandType::Update,
                fn (?WorkflowRun $retainedRun): string => $this->updateIntentDigest($retainedRun, $method, $arguments),
                $supportsProtection,
            );

            if ($retainedReceipt !== null) {
                if ($retainedReceipt['intent'] !== CommandRequestIdentity::INTENT_DIFFERENT) {
                    $command = $retainedReceipt['command'];
                    $update = $this->updateForCommand($command);
                    $retained = [
                        'verified' => $retainedReceipt['intent'] === CommandRequestIdentity::INTENT_SAME,
                    ];

                    return;
                }

                $command = $this->requestIdConflictSnapshot($instance, $retainedReceipt['command'], $method);

                return;
            }

            $currentRun = $this->currentRunForInstance($instance, true);

            if (! $currentRun instanceof WorkflowRun) {
                $this->assertCommandProtectionMode(null, $supportsProtection);
                $command = $this->rejectCommand(
                    $instance,
                    null,
                    CommandType::Update,
                    'instance_not_started',
                    $this->commandTargetScope(),
                    array_merge($this->updateCommandPayloadAttributes($method, $arguments), [
                        'intent_digest' => $this->updateIntentDigest(null, $method, $arguments),
                    ]),
                );

                $update = $this->recordRejectedUpdate($command, $method, $arguments);

                return;
            }

            if ($this->runTargeted) {
                /** @var WorkflowRun $run */
                $run = self::runQuery()
                    ->lockForUpdate()
                    ->findOrFail($this->selectedRunId);
                $this->assertCommandProtectionMode($run, $supportsProtection);
                $updateName = $method;
                $updateCommandAttributes = $this->updateCommandPayloadAttributes(
                    $updateName,
                    $arguments,
                    protectedRun: $run,
                    intent: $this->updateIntentDigest($run, $updateName, $arguments),
                );

                if ($run->id !== $currentRun->id) {
                    [$command, $update] = $this->rejectUpdateCommand(
                        $instance,
                        $run,
                        $updateName,
                        $arguments,
                        'selected_run_not_current',
                        $this->commandTargetScope(),
                        array_merge($updateCommandAttributes, [
                            'resolved_workflow_run_id' => $currentRun->id,
                        ]),
                    );

                    return;
                }
            } else {
                $run = $currentRun;
                $this->assertCommandProtectionMode($run, $supportsProtection);
                $updateName = $method;
                $updateCommandAttributes = $this->updateCommandPayloadAttributes(
                    $updateName,
                    $arguments,
                    protectedRun: $run,
                    intent: $this->updateIntentDigest($run, $updateName, $arguments),
                );
            }

            if (in_array($run->status, [
                RunStatus::Completed,
                RunStatus::Failed,
                RunStatus::Cancelled,
                RunStatus::Terminated,
            ], true)) {
                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    $arguments,
                    'run_not_active',
                    $this->commandTargetScope(),
                    $updateCommandAttributes,
                );

                return;
            }

            $this->loadLockedRunRelations($run, $instance);

            if (! RunCommandContract::hasUpdateMethod($run, $updateName)) {
                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    $arguments,
                    'unknown_update',
                    $this->commandTargetScope(),
                    $updateCommandAttributes,
                );

                return;
            }

            $validatedArguments = $this->validatedUpdateArgumentsForRun($run, $updateName, $arguments);

            if ($validatedArguments['validation_errors'] !== []) {
                $updateCommandAttributes = $this->updateCommandPayloadAttributes(
                    $updateName,
                    $arguments,
                    $validatedArguments['validation_errors'],
                    protectedRun: $run,
                    intent: $this->updateIntentDigestFromArguments($updateName, $arguments),
                );

                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    $arguments,
                    'invalid_update_arguments',
                    $this->commandTargetScope(),
                    $updateCommandAttributes,
                    $validatedArguments['validation_errors'],
                );

                return;
            }

            $arguments = $validatedArguments['arguments'];
            $protectionVersion = RunPayloadProtection::version($run);
            $updateCodec = $run->payload_codec ?? CodecRegistry::defaultCodec();
            try {
                StructuralLimits::guardPendingUpdates($run);
            } catch (StructuralLimitExceededException $e) {
                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    [],
                    'structural_limit_exceeded',
                    $this->commandTargetScope(),
                    $this->updateLimitAttributes($updateName, $updateCodec, $e, $updateCommandAttributes),
                    [
                        'arguments' => [$e->getMessage()],
                    ],
                );

                return;
            }

            if ($protectionVersion === null) {
                $serializedUpdateArguments = Serializer::serializeWithCodec($updateCodec, $arguments);
            } else {
                $intent = $this->updateIntentDigestFromArguments($updateName, $arguments);
                if (($preparedProtectedUpdate['run_id'] ?? null) !== $run->id
                    || ($preparedProtectedUpdate['intent'] ?? null) !== $intent) {
                    $preparedProtectedUpdate = [
                        'run_id' => $run->id,
                        'intent' => $intent,
                        'payload' => ExternalPayloads::externalizeForNamespace(
                            RunPayloadProtection::seal(
                                $protectionVersion,
                                $run->namespace,
                                $updateCodec,
                                'update_input',
                                array_values($arguments),
                            ),
                            $updateCodec,
                            $run->namespace,
                        ),
                    ];
                }
                $serializedUpdateArguments = $preparedProtectedUpdate['payload'];
            }

            StructuralLimits::logWarning(
                StructuralLimits::warnApproachingPayloadSize($serializedUpdateArguments),
                [
                    'workflow_run_id' => $run->id,
                    'workflow_type' => $run->workflow_type,
                    'payload_site' => 'update_input',
                    'update_name' => $updateName,
                ],
            );

            try {
                StructuralLimits::guardPayloadSize($serializedUpdateArguments);
            } catch (StructuralLimitExceededException $e) {
                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    [],
                    'structural_limit_exceeded',
                    $this->commandTargetScope(),
                    $this->updateLimitAttributes($updateName, $updateCodec, $e, $updateCommandAttributes),
                    [
                        'arguments' => [$e->getMessage()],
                    ],
                );

                return;
            }

            $workflowExecutionBlockedReason = WorkflowExecutionGate::blockedReason($run);

            if ($workflowExecutionBlockedReason !== null) {
                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    $arguments,
                    $workflowExecutionBlockedReason,
                    $this->commandTargetScope(),
                    $updateCommandAttributes,
                );

                return;
            }

            $validatorRejection = $this->updateValidatorRejection(
                $run,
                $updateName,
                $updateCodec,
                $serializedUpdateArguments,
            );

            if ($validatorRejection !== null) {
                if ($protectionVersion !== null) {
                    $updateCommandAttributes['context']['protected_update']['validation_errors'] = [
                        'arguments' => ['Protected update validation rejected.'],
                    ];
                    $validatorRejection['message'] = 'Protected update validation rejected.';
                } else {
                    $updateCommandAttributes = array_merge(
                        $this->updateCommandPayloadAttributes(
                            $updateName,
                            $arguments,
                            $validatorRejection['validation_errors'],
                            [
                                'rejection_message' => $validatorRejection['message'],
                                'rejection_exception_type' => $validatorRejection['exception_type'],
                            ],
                        ),
                        [
                            'intent_digest' => $updateCommandAttributes['intent_digest'] ?? null,
                        ],
                    );
                }

                [$command, $update] = $this->rejectUpdateCommand(
                    $instance,
                    $run,
                    $updateName,
                    $arguments,
                    self::UPDATE_VALIDATOR_REJECTED,
                    $this->commandTargetScope(),
                    $updateCommandAttributes,
                    $validatorRejection['validation_errors'],
                    $validatorRejection['message'],
                );

                return;
            }

            if ($protectionVersion !== null) {
                $updateCommandAttributes['payload'] = $serializedUpdateArguments;
            }

            /** @var WorkflowCommand $command */
            $command = WorkflowCommand::record($instance, $run, $this->commandAttributes(array_merge([
                'command_type' => CommandType::Update->value,
                'target_scope' => $this->commandTargetScope(),
                'status' => CommandStatus::Accepted->value,
                'accepted_at' => now(),
                'observability_context' => $incomingContext,
            ], $updateCommandAttributes)));

            /** @var WorkflowUpdate $update */
            $update = WorkflowUpdate::query()->create([
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'target_scope' => $command->target_scope,
                'requested_workflow_run_id' => $command->requestedRunId(),
                'resolved_workflow_run_id' => $command->resolvedRunId(),
                'update_name' => $updateName,
                'status' => UpdateStatus::Accepted->value,
                'command_sequence' => $command->command_sequence,
                'payload_codec' => $updateCodec,
                'arguments' => $serializedUpdateArguments,
                'accepted_at' => $command->accepted_at,
            ]);

            $predecessor = UpdateCommandGate::blockingSignal($run, $command->command_sequence);

            WorkflowHistoryEvent::record($run, HistoryEventType::UpdateAccepted, [
                'workflow_command_id' => $command->id,
                'update_id' => $update->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'update_name' => $updateName,
                'arguments' => ExternalPayloads::historyValue(
                    $serializedUpdateArguments,
                    $updateCodec,
                    $run->namespace
                ),
                'ordering_state' => $predecessor instanceof WorkflowCommand ? 'queued' : 'ready',
                'queued_behind_command_id' => $predecessor?->id,
                'queued_behind_command_sequence' => $predecessor?->command_sequence,
                'queued_behind_command_type' => $predecessor?->command_type?->value,
            ], null, $command);

            $resumeTask = $this->readyWorkflowTaskForDispatch($run->id);

            if (! $predecessor instanceof WorkflowCommand && $resumeTask instanceof WorkflowTask) {
                $resumeTask = $this->mergeWorkflowTaskPayload(
                    $resumeTask,
                    WorkflowTaskPayload::forUpdate($update),
                );
            }

            if (! $resumeTask instanceof WorkflowTask && ! $this->hasOpenWorkflowTask($run->id)) {
                $resumeTask = PendingMessageTask::createForRun($run);
            }

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
        });

        return [$command, $update, $resumeTask, $retained];
    }

    private function shouldInlineAcceptedUpdateCompletion(WorkflowUpdate $update): bool
    {
        if (! Queue::getFacadeRoot() instanceof QueueFake) {
            return false;
        }

        $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
            ->find($update->workflow_run_id);

        return ! $run instanceof WorkflowRun
            || ! (UpdateCommandGate::blockingSignal($run, $update->command_sequence) instanceof WorkflowCommand);
    }

    private function updateForCommand(WorkflowCommand $command): ?WorkflowUpdate
    {
        return ConfiguredV2Models::query('update_model', WorkflowUpdate::class)
            ->where('workflow_command_id', $command->id)
            ->lockForUpdate()
            ->first();
    }

    private function processAcceptedUpdateInline(?string $runId, string $updateId): void
    {
        if (! is_string($runId) || $runId === '') {
            return;
        }

        $attempts = 0;

        while ($attempts < 25) {
            /** @var WorkflowUpdate|null $update */
            $update = WorkflowUpdate::query()->find($updateId);

            if (! $update instanceof WorkflowUpdate || $update->status !== UpdateStatus::Accepted) {
                return;
            }

            /** @var WorkflowTask|null $task */
            $task = self::taskQuery()
                ->where('workflow_run_id', $runId)
                ->where('task_type', TaskType::Workflow->value)
                ->where('status', TaskStatus::Ready->value)
                ->orderBy('available_at')
                ->orderBy('created_at')
                ->first();

            if (! $task instanceof WorkflowTask) {
                return;
            }

            // Another app's run keeps its task for that app's own workers.
            if (! NamespaceScope::configured()->admitsTask($task->id)) {
                return;
            }

            app()
                ->call([new RunWorkflowTask($task->id), 'handle']);

            $attempts++;
        }
    }

    private function waitForAcceptedUpdateToClose(string $updateId, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $pollIntervalSeconds = UpdateWaitPolicy::pollIntervalMilliseconds() / 1000;

        while (true) {
            /** @var WorkflowUpdate|null $update */
            $update = WorkflowUpdate::query()->find($updateId);

            if (! $update instanceof WorkflowUpdate || $update->status !== UpdateStatus::Accepted) {
                return false;
            }

            $remainingSeconds = $deadline - microtime(true);

            if ($remainingSeconds <= 0) {
                return true;
            }

            usleep((int) (min($pollIntervalSeconds, $remainingSeconds) * 1000000));
        }
    }

    private function freshUpdateResult(
        string $commandId,
        string $updateId,
        string $waitFor = 'completed',
        bool $waitTimedOut = false,
        ?int $waitTimeoutSeconds = null,
    ): UpdateResult {
        /** @var WorkflowUpdate|null $update */
        $update = WorkflowUpdate::query()->find($updateId);

        if (! $update instanceof WorkflowUpdate) {
            /** @var WorkflowCommand $command */
            $command = WorkflowCommand::query()->findOrFail($commandId);

            return UpdateResult::fromCommand($command, null, null, null, $waitFor, $waitTimedOut, $waitTimeoutSeconds);
        }

        return $this->updateResultFor($update, $waitFor, $waitTimedOut, $waitTimeoutSeconds);
    }

    private function updateResultFor(
        WorkflowUpdate $update,
        string $waitFor = 'completed',
        bool $waitTimedOut = false,
        ?int $waitTimeoutSeconds = null,
        bool $readResult = true,
    ): UpdateResult {
        /** @var WorkflowCommand $command */
        $command = WorkflowCommand::query()->findOrFail($update->workflow_command_id);
        /** @var WorkflowFailure|null $failure */
        $failure = is_string($update->failure_id)
            ? WorkflowFailure::query()->find($update->failure_id)
            : null;

        return UpdateResult::fromCommand(
            $command,
            $readResult && $update->status === UpdateStatus::Completed ? $update->updateResult() : null,
            $failure,
            $update,
            $waitFor,
            $waitTimedOut,
            $waitTimeoutSeconds,
        );
    }

    private function scopedUpdateQuery(string $updateId)
    {
        $query = WorkflowUpdate::query()
            ->whereKey($updateId)
            ->where('workflow_instance_id', $this->instance->id);

        if ($this->runTargeted && $this->selectedRunId !== null) {
            $query->where('workflow_run_id', $this->selectedRunId);
        }

        return $query;
    }

    private function updateWaitTimeoutSeconds(): int
    {
        return $this->updateWaitTimeoutSeconds ?? UpdateWaitPolicy::completionTimeoutSeconds();
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function attemptSignalInternal(
        string $name,
        array $arguments,
        ?string $payloadCodec = null,
        ?string $payloadBlob = null,
        bool $runtimeReserved = false,
        bool $supportsProtection = true,
    ): CommandResult {
        $this->validateCommandRequestId(CommandType::Signal);

        if ($name === '') {
            throw new LogicException('Signal name cannot be empty.');
        }

        $payloadCodec = $payloadCodec !== null
            ? CodecRegistry::canonicalize($payloadCodec)
            : null;

        /** @var WorkflowCommand|null $command */
        $command = null;
        $task = null;
        $preparedProtectedSignal = null;
        /** @var array{verified: bool}|null $retained */
        $retained = null;
        $observabilityContext = $runtimeReserved ? null : TraceCarrier::captureConfigured();

        SqliteTransaction::run(function () use (
            $name,
            $arguments,
            $payloadCodec,
            $payloadBlob,
            $runtimeReserved,
            $supportsProtection,
            $observabilityContext,
            &$command,
            &$task,
            &$retained,
            &$preparedProtectedSignal,
        ): void {
            $command = null;
            $task = null;
            $retained = null;

            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $commandContext = $this->resolvedCommandContext();
            $context = $commandContext->attributes()['context'];
            $identity = ServiceCallEffectIdentity::fromContext($context);
            $bridgeIdentity = BridgeCommandIdentity::fromContext($context);
            if ($identity !== null || $bridgeIdentity !== null) {
                /** @var WorkflowCommand|null $existing */
                $existing = $identity !== null ? ConfiguredV2Models::query('command_model', WorkflowCommand::class)
                    ->where('workflow_instance_id', $instance->id)
                    ->where('command_type', CommandType::Signal->value)
                    ->where('request_id', $identity->storageToken())
                    ->lockForUpdate()
                    ->first() : $bridgeIdentity->find($instance, CommandType::Signal);
                if ($existing instanceof WorkflowCommand) {
                    RunPayloadProtection::refuseUnsupported($existing->run);
                    $command = $existing;

                    return;
                }
            }

            $supportsProtection = $supportsProtection && $commandContext->supportsProtectedPayloads()
                && ! $runtimeReserved && $payloadBlob === null
                && $identity === null && $bridgeIdentity === null && $this->externalSignalRequestId === null;

            // A keyed retry is answered from its retained receipt before any run
            // resolution, so closure or continuation never admits it again.
            $retainedReceipt = $this->retainedCommandForRequest(
                $instance,
                CommandType::Signal,
                fn (?WorkflowRun $retainedRun): string => $this->signalIntentDigest(
                    $retainedRun,
                    $name,
                    $arguments,
                    $runtimeReserved
                ),
                $supportsProtection,
            );

            if ($retainedReceipt !== null) {
                if ($retainedReceipt['intent'] !== CommandRequestIdentity::INTENT_DIFFERENT) {
                    $command = $retainedReceipt['command'];
                    $retained = [
                        'verified' => $retainedReceipt['intent'] === CommandRequestIdentity::INTENT_SAME,
                    ];

                    return;
                }

                $command = $this->requestIdConflictSnapshot($instance, $retainedReceipt['command'], $name);

                return;
            }

            $target = $this->signalRunOrRejection($instance, $name, $arguments, $payloadCodec, $supportsProtection);
            if ($target instanceof WorkflowCommand) {
                $command = $target;
                return;
            }
            $run = $target;

            $projectionRole = self::historyProjectionRole();
            $bufferedSignalSummary = null;

            if (
                ! $runtimeReserved
                && $projectionRole instanceof BufferedSignalProjectionRole
                && $this->hasOpenWorkflowTask($run->id)
                && WorkflowSignal::query()
                    ->where('workflow_run_id', $run->id)
                    ->where('signal_name', $name)
                    ->where('status', SignalStatus::Received->value)
                    ->exists()
            ) {
                $bufferedSignalSummary = $projectionRole->bufferedSignalSummary($run);
            }

            if (! $bufferedSignalSummary instanceof WorkflowRunSummary) {
                $this->loadLockedRunRelations($run, $instance);
            }

            if (! $runtimeReserved) {
                $signalAdmission = $this->signalAdmissionForRun($run, $name);

                if (($signalAdmission['allowed'] ?? false) !== true) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::Signal,
                        'unknown_signal',
                        $this->commandTargetScope(),
                        $this->signalCommandPayloadAttributes(
                            $name,
                            $arguments,
                            [],
                            $payloadCodec,
                            $signalAdmission['payload'] ?? [],
                            protectedRun: $run,
                        ),
                    );
                    $this->recordRejectedSignal($command, $name, $arguments);

                    return;
                }

                $validatedArguments = $this->validatedSignalArgumentsForRun($run, $name, $arguments);

                if ($validatedArguments['validation_errors'] !== []) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        CommandType::Signal,
                        'invalid_signal_arguments',
                        $this->commandTargetScope(),
                        $this->signalCommandPayloadAttributes(
                            $name,
                            $arguments,
                            $validatedArguments['validation_errors'],
                            $payloadCodec,
                            protectedRun: $run,
                        ),
                    );
                    $this->recordRejectedSignal($command, $name, $arguments, $validatedArguments['validation_errors']);

                    return;
                }

                $arguments = $validatedArguments['arguments'];
            }

            try {
                StructuralLimits::guardPendingSignals($run);
            } catch (StructuralLimitExceededException $e) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    CommandType::Signal,
                    'structural_limit_exceeded',
                    $this->commandTargetScope(),
                    $this->signalCommandPayloadAttributes($name, $arguments, [], $payloadCodec, protectedRun: $run),
                );
                $this->recordRejectedSignal($command, $name, $arguments);

                return;
            }

            $signalCodec = CodecRegistry::canonicalize(
                $payloadCodec ?? $run->payload_codec ?? CodecRegistry::defaultCodec(),
            );
            $protectionVersion = RunPayloadProtection::version($run);
            if ($protectionVersion === null) {
                $serializedSignalArguments = $payloadBlob ?? Serializer::serializeWithCodec($signalCodec, $arguments);
            } else {
                $intent = $this->signalIntentDigestFromArguments($name, $arguments);
                if (($preparedProtectedSignal['run_id'] ?? null) !== $run->id
                    || ($preparedProtectedSignal['intent'] ?? null) !== $intent) {
                    $preparedProtectedSignal = [
                        'run_id' => $run->id,
                        'intent' => $intent,
                        'payload' => ExternalPayloads::externalizeForNamespace(
                            RunPayloadProtection::seal(
                                $protectionVersion,
                                $run->namespace,
                                $signalCodec,
                                'signal_input',
                                array_values($arguments),
                            ),
                            $signalCodec,
                            $run->namespace,
                        ),
                    ];
                }
                $serializedSignalArguments = $preparedProtectedSignal['payload'];
            }

            $command = $this->rejectOversizedSignal(
                $instance,
                $run,
                $name,
                $signalCodec,
                $serializedSignalArguments,
                $arguments
            );
            if ($command instanceof WorkflowCommand) {
                return;
            }

            $command = $this->recordAcceptedSignalCommand(
                $instance,
                $run,
                $name,
                $arguments,
                $signalCodec,
                $protectionVersion === null ? $payloadBlob : $serializedSignalArguments,
                $observabilityContext,
            );

            $signalWaitId = $bufferedSignalSummary instanceof WorkflowRunSummary
                ? SignalWaits::bufferedWaitIdForCommandId($command->id)
                : $this->signalWaitIdForAcceptedCommand($run, $name, $command->id);
            $signal = $this->recordAcceptedSignal(
                $instance,
                $run,
                $command,
                $name,
                $arguments,
                $signalWaitId,
                $signalCodec,
                $serializedSignalArguments,
            );

            $event = $this->recordSignalReceivedHistory($instance, $run, $command, $signal, $name, $signalWaitId);

            if (! $bufferedSignalSummary instanceof WorkflowRunSummary && ! $this->hasOpenWorkflowTask($run->id)) {
                $task = PendingMessageTask::createForRun($run);
            }

            if (
                $bufferedSignalSummary instanceof WorkflowRunSummary
                && $projectionRole instanceof BufferedSignalProjectionRole
            ) {
                $projectionRole->projectBufferedSignal($run, $event, $bufferedSignalSummary);
            } else {
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
            }
        }, self::mysqlCommandTransactionAttempts(), admission: function (): void {
            $this->acquireInstanceWriter();
        });

        $this->refresh();

        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record a signal command.',
                $this->instance->id
            ));
        }

        $result = new CommandResult($command);

        if ($retained !== null) {
            return $result->asRetainedReceipt($retained['verified']);
        }

        if ($result->accepted()) {
            self::recordSignalSent($this->instance->id, $name, $arguments);
        }

        return $result;
    }

    private function signalRunOrRejection(
        WorkflowInstance $instance,
        string $name,
        array $arguments,
        ?string $payloadCodec,
        bool $supportsProtection,
    ): WorkflowRun|WorkflowCommand {
        $currentRun = $this->currentRunForInstance($instance, true);
        if (! $currentRun instanceof WorkflowRun) {
            $this->assertCommandProtectionMode(null, $supportsProtection);
            $command = $this->rejectCommand(
                $instance,
                null,
                CommandType::Signal,
                'instance_not_started',
                $this->commandTargetScope(),
                $this->signalCommandPayloadAttributes($name, $arguments, [], $payloadCodec),
            );
            $this->recordRejectedSignal($command, $name, $arguments);

            return $command;
        }

        if ($this->runTargeted) {
            /** @var WorkflowRun $run */
            $run = self::runQuery()
                ->lockForUpdate()
                ->findOrFail($this->selectedRunId);
            $this->assertCommandProtectionMode($run, $supportsProtection);

            if ($run->id !== $currentRun->id) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    CommandType::Signal,
                    'selected_run_not_current',
                    $this->commandTargetScope(),
                    array_merge(
                        $this->signalCommandPayloadAttributes($name, $arguments, [], $payloadCodec, protectedRun: $run),
                        [
                            'resolved_workflow_run_id' => $currentRun->id,
                        ]
                    ),
                );
                $this->recordRejectedSignal($command, $name, $arguments);

                return $command;
            }
        } else {
            $run = $currentRun;
            $this->assertCommandProtectionMode($run, $supportsProtection);
        }

        if (in_array($run->status, [
            RunStatus::Completed,
            RunStatus::Failed,
            RunStatus::Cancelled,
            RunStatus::Terminated,
        ], true)) {
            $command = $this->rejectCommand(
                $instance,
                $run,
                CommandType::Signal,
                'run_not_active',
                $this->commandTargetScope(),
                $this->signalCommandPayloadAttributes($name, $arguments, [], $payloadCodec, protectedRun: $run),
            );
            $this->recordRejectedSignal($command, $name, $arguments);

            return $command;
        }

        return $run;
    }

    private function assertCommandProtectionMode(?WorkflowRun $run, bool $supportsProtection): void
    {
        if (! $supportsProtection) {
            RunPayloadProtection::refuseUnsupported($run);
        }
        if ($this->protectPayloads && RunPayloadProtection::version($run) === null) {
            throw new PayloadProtectionException('payload_protection_required');
        }
    }

    private function recordSignalReceivedHistory(
        WorkflowInstance $instance,
        WorkflowRun $run,
        WorkflowCommand $command,
        WorkflowSignal $signal,
        string $name,
        ?string $signalWaitId,
    ): WorkflowHistoryEvent {
        return WorkflowHistoryEvent::record($run, HistoryEventType::SignalReceived, array_filter([
            'workflow_command_id' => $command->id,
            'signal_id' => $signal->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'signal_name' => $name,
            'signal_wait_id' => $signalWaitId,
            'arguments' => ExternalPayloads::historyValue(
                is_string($signal->arguments) ? $signal->arguments : null,
                is_string($signal->payload_codec) ? $signal->payload_codec : null,
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'payload_codec' => $signal->payload_codec,
        ], static fn (mixed $value): bool => $value !== null), null, $command);
    }

    private function recordAcceptedSignalCommand(
        WorkflowInstance $instance,
        WorkflowRun $run,
        string $name,
        array $arguments,
        string $signalCodec,
        ?string $payloadBlob,
        ?array $observabilityContext,
        ?CommandContext $commandContext = null,
        ?ProtectedSignalWithStart $protectedIntake = null,
    ): WorkflowCommand {
        $commandContext ??= $this->resolvedCommandContext();
        if (RunPayloadProtection::version($run) !== null) {
            return WorkflowCommand::record($instance, $run, $this->commandAttributesForContext($commandContext, [
                'command_type' => CommandType::Signal->value,
                'observability_context' => $observabilityContext,
                'target_scope' => $this->commandTargetScope(),
                'status' => CommandStatus::Accepted->value,
                'outcome' => CommandOutcome::SignalReceived->value,
                ...$this->signalCommandPayloadAttributes(
                    $name,
                    $arguments,
                    payloadCodec: $signalCodec,
                    protectedRun: $run,
                    protectedPayload: $payloadBlob,
                    protectedIntake: $protectedIntake,
                ),
                'accepted_at' => now(),
            ]));
        }

        $storedExternally = $payloadBlob !== null && ExternalPayloads::isStoredReference($payloadBlob);
        $attributes = $this->commandAttributesForContext($commandContext, [
            'command_type' => CommandType::Signal->value,
            'intent_digest' => $this->signalIntentDigestFromArguments($name, $arguments),
            'observability_context' => $observabilityContext,
            'target_scope' => $this->commandTargetScope(),
            'status' => CommandStatus::Accepted->value,
            'outcome' => CommandOutcome::SignalReceived->value,
            ...($storedExternally
                ? [
                    'payload_codec' => $signalCodec,
                    'payload' => $payloadBlob,
                ]
                : $this->signalCommandPayloadAttributes($name, $arguments, [], $signalCodec)),
            'accepted_at' => now(),
        ]);
        if ($storedExternally) {
            $attributes['context'] = array_merge($attributes['context'], [
                'signal_name' => $name,
            ]);
        }

        return WorkflowCommand::record($instance, $run, $attributes);
    }

    /**
     * @param array<int|string, mixed> $signalArguments
     */
    private function rejectOversizedSignal(
        WorkflowInstance $instance,
        WorkflowRun $run,
        string $name,
        string $signalCodec,
        string $arguments,
        array $signalArguments,
    ): ?WorkflowCommand {
        StructuralLimits::logWarning(StructuralLimits::warnApproachingPayloadSize($arguments), [
            'workflow_run_id' => $run->id,
            'workflow_type' => $run->workflow_type,
            'payload_site' => 'signal_input',
            'signal_name' => $name,
        ]);

        try {
            StructuralLimits::guardPayloadSize($arguments);
        } catch (StructuralLimitExceededException $e) {
            $command = $this->rejectCommand(
                $instance,
                $run,
                CommandType::Signal,
                'structural_limit_exceeded',
                $this->commandTargetScope(),
                RunPayloadProtection::version($run) === null
                    ? array_merge($this->structuralLimitExceededCommandPayloadAttributes($name, $signalCodec, $e), [
                        'intent_digest' => $this->signalIntentDigestFromArguments($name, $signalArguments),
                    ])
                    : $this->signalCommandPayloadAttributes(
                        $name,
                        $signalArguments,
                        [
                            'arguments' => [$e->getMessage()],
                        ],
                        $signalCodec,
                        [
                            'structural_limit_kind' => $e->limitKind->value,
                            'structural_limit_value' => $e->currentValue,
                            'structural_limit_configured' => $e->configuredLimit,
                        ],
                        protectedRun: $run,
                    ),
            );
            $this->recordRejectedSignal($command, $name, [], [
                'arguments' => [$e->getMessage()],
            ]);

            return $command;
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $signalArguments
     * @param list<mixed> $startArguments
     */
    private function attemptSignalWithStartInternal(
        string $name,
        array $signalArguments,
        array $startArguments,
        StartOptions $startOptions,
    ): SignalWithStartResult {
        $this->validateCommandRequestId(CommandType::Signal);

        if ($name === '') {
            throw new LogicException('Signal name cannot be empty.');
        }

        $this->refresh();

        $intakeGroupId = (string) Str::ulid();
        // Capture before locking. An existing run retains its original admission carrier.
        $observabilityContext = null;
        $diagnostic = null;
        $tracing = ExecutionTracing::enabled();
        if ($tracing) {
            $observabilityContext = TraceCarrier::admissionParent($diagnostic);
        }
        $operation = fn (): SignalWithStartResult => $this->admitSignalWithStart(
            $name,
            $signalArguments,
            $startArguments,
            $startOptions,
            $intakeGroupId,
            $observabilityContext,
        );
        if (! $tracing) {
            return $operation();
        }

        return ExecutionTracing::admission($this->instance, $operation, enabled: true, diagnostic: $diagnostic);
    }

    private function admitSignalWithStart(
        string $name,
        array $signalArguments,
        array $startArguments,
        StartOptions $startOptions,
        string $intakeGroupId,
        ?array $observabilityContext,
    ): SignalWithStartResult {
        /** @var WorkflowCommand|null $startCommand */
        $startCommand = null;
        /** @var WorkflowCommand|null $signalCommand */
        $signalCommand = null;
        $task = null;
        $protectedIntake = null;
        $atomicDigest = static fn (): string => CommandIntent::digest(CommandType::Signal, $name, [
            'operation' => 'signal_with_start',
            'signal_arguments' => $signalArguments,
            'start_arguments' => $startArguments,
            'start_options' => [
                'duplicateStartPolicy' => $startOptions->duplicateStartPolicy->value,
                'businessKey' => $startOptions->businessKey,
                'labels' => $startOptions->labels,
                'memo' => $startOptions->memo,
                'searchAttributes' => $startOptions->searchAttributes,
                'executionTimeoutSeconds' => $startOptions->executionTimeoutSeconds,
                'runTimeoutSeconds' => $startOptions->runTimeoutSeconds,
                'timeoutCleanupSeconds' => $startOptions->timeoutCleanupSeconds,
                'priority' => $startOptions->priority,
                'fairnessKey' => $startOptions->fairnessKey,
                'fairnessWeight' => $startOptions->fairnessWeight,
            ],
        ]);
        $startedRun = null;
        /** @var array{verified: bool}|null $retained */
        $retained = null;

        ConfiguredV2Models::connection()->transaction(function () use (
            $name,
            $signalArguments,
            $startArguments,
            $startOptions,
            $intakeGroupId,
            $observabilityContext,
            $atomicDigest,
            &$protectedIntake,
            &$startCommand,
            &$signalCommand,
            &$task,
            &$startedRun,
            &$retained,
        ): void {
            $task = null;
            $startCommand = null;
            $signalCommand = null;
            $startedRun = null;
            $retained = null;

            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $commandContext = $this->signalWithStartCommandContext($intakeGroupId);
            $supportsProtection = $commandContext->supportsProtectedPayloads()
                && ! $this->usesInternalCommandIdentity($commandContext->attributes()['context']);
            \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertOrdinaryStartAllowed($instance);
            // A keyed retry returns the original intake instead of recording a
            // second start/signal pair under a new intake group.
            $retainedReceipt = $this->retainedCommandForRequest(
                $instance,
                CommandType::Signal,
                fn (?WorkflowRun $retainedRun): string => $this->signalIntentDigest(
                    $retainedRun,
                    $name,
                    $signalArguments
                ),
                $supportsProtection,
                $atomicDigest,
            );

            if ($retainedReceipt !== null) {
                if ($retainedReceipt['intent'] !== CommandRequestIdentity::INTENT_DIFFERENT) {
                    $signalCommand = $retainedReceipt['command'];
                    $startCommand = $this->intakeStartCommand($signalCommand);
                    $retained = [
                        'verified' => $retainedReceipt['intent'] === CommandRequestIdentity::INTENT_SAME,
                    ];

                    return;
                }

                $signalCommand = $this->requestIdConflictSnapshot($instance, $retainedReceipt['command'], $name);

                return;
            }

            $currentRun = $this->currentRunForInstance($instance, true);
            $existingActive = $currentRun instanceof WorkflowRun && $this->runIsActive($currentRun);
            $namespace = $existingActive ? $currentRun->namespace : $instance->namespace;
            $version = RunPayloadProtection::version($currentRun)
                ?? ($this->protectPayloads ? RunPayloadProtection::VERSION : null);
            if ($version !== null) {
                if (! $supportsProtection) {
                    throw new PayloadProtectionException('payload_envelope_unsupported');
                }
                if ($protectedIntake?->version !== $version || $protectedIntake->namespace !== $namespace) {
                    $protectedIntake = new ProtectedSignalWithStart(
                        $version,
                        $namespace,
                        $commandContext,
                        $atomicDigest(),
                    );
                }
            } else {
                $protectedIntake = null;
            }

            if ($existingActive) {
                $this->assertCommandProtectionMode($currentRun, $supportsProtection);
                [$startCommand, $signalCommand, $task] = $this->admitSignalWithExistingStart(
                    $instance,
                    $currentRun,
                    $commandContext,
                    $name,
                    $signalArguments,
                    $startArguments,
                    $observabilityContext,
                    $protectedIntake,
                );

                return;
            }

            [$startCommand, $signalCommand, $task, $startedRun] = $this->admitSignalWithNewRun(
                $instance,
                $commandContext,
                $name,
                $signalArguments,
                $startArguments,
                $startOptions,
                $observabilityContext,
                $protectedIntake,
            );
        }, self::mysqlCommandTransactionAttempts() ?? 1);

        if ($startedRun instanceof WorkflowRun) {
            LifecycleEventDispatcher::workflowStarted($startedRun);
        }

        $this->refresh();

        if ($task instanceof WorkflowTask) {
            TaskDispatcher::dispatch($task);
        }

        if (! $signalCommand instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record a signal-with-start command.',
                $this->instance->id,
            ));
        }

        if ($retained !== null) {
            return SignalWithStartResult::fromCommands($signalCommand, $startCommand, $signalCommand->intakeGroupId())
                ->asRetainedReceipt($retained['verified']);
        }

        $signalWithStartResult = SignalWithStartResult::fromCommands(
            $signalCommand,
            $startCommand,
            $signalCommand->rejection_reason === CommandRequestIdentity::CONFLICT_REASON ? null : $intakeGroupId,
        );

        if ($signalWithStartResult->accepted()) {
            self::recordSignalSent($this->instance->id, $name, $signalArguments);
        }

        return $signalWithStartResult;
    }

    /**
     * @return array{WorkflowCommand|null, WorkflowCommand, WorkflowTask|null, WorkflowRun|null}
     */
    private function admitSignalWithNewRun(
        WorkflowInstance $instance,
        CommandContext $commandContext,
        string $name,
        array $signalArguments,
        array $startArguments,
        StartOptions $startOptions,
        ?array $observabilityContext,
        ?ProtectedSignalWithStart $protectedIntake,
    ): array {
        $workflowClass = TypeRegistry::resolveWorkflowClass($instance->workflow_class, $instance->workflow_type);
        $signalAdmission = $this->validateNewRunSignal(
            $instance,
            $workflowClass,
            $commandContext,
            $name,
            $signalArguments,
            $protectedIntake,
        );
        if ($signalAdmission instanceof WorkflowCommand) {
            return [null, $signalAdmission, null, null];
        }

        $signalArguments = $signalAdmission;
        $metadata = WorkflowMetadata::fromStartArguments($startArguments);
        $commandContract = RunCommandContract::snapshot($workflowClass);
        [$businessKey, $visibilityLabels, $memo, $searchAttributes] = $this->initialVisibilityMetadata(
            $instance,
            $startOptions,
        );
        $executionTimeoutSeconds = $startOptions->executionTimeoutSeconds;
        $runTimeoutSeconds = $startOptions->runTimeoutSeconds;
        $connection = RoutingResolver::workflowConnection($workflowClass, $metadata);
        $queue = RoutingResolver::workflowQueue($workflowClass, $metadata);
        $signalCommand = $this->rejectIncompatibleSignalWithStart(
            $instance,
            $commandContext,
            $name,
            $signalArguments,
            $connection,
            $queue,
            $protectedIntake,
        );
        if ($signalCommand instanceof WorkflowCommand) {
            return [null, $signalCommand, null, null];
        }

        $payloadCodec = CodecRegistry::defaultCodec();
        $prepared = $this->prepareProtectedSignalWithStart(
            $instance,
            null,
            $protectedIntake,
            $name,
            $signalArguments,
            $metadata->arguments,
            $payloadCodec,
        );
        if ($prepared instanceof WorkflowCommand) {
            return [null, $prepared, null, null];
        }
        [$protectedStartPayload, $protectedSignalPayload] = $prepared;

        if ($instance->workflow_class !== $workflowClass) {
            $instance->forceFill([
                'workflow_class' => $workflowClass,
            ])->save();
        }

        $startedAt = now();
        $executionDeadlineAt = $executionTimeoutSeconds !== null
            ? $startedAt->copy()
                ->addSeconds($executionTimeoutSeconds)
            : null;
        $runDeadlineAt = $runTimeoutSeconds !== null
            ? $startedAt->copy()
                ->addSeconds($runTimeoutSeconds)
            : null;
        $serializedArguments = $protectedStartPayload ?? ExternalPayloads::externalizeForNamespace(
            Serializer::serializeWithCodec($payloadCodec, $metadata->arguments),
            $payloadCodec,
            is_string($instance->namespace) ? $instance->namespace : null,
        );

        /** @var WorkflowRun $run */
        $run = self::runQuery()->create([
            'workflow_instance_id' => $instance->id,
            'run_number' => $instance->run_count + 1,
            'observability_context' => $observabilityContext,
            'workflow_class' => $workflowClass,
            'workflow_type' => $instance->workflow_type,
            'namespace' => $instance->namespace,
            'business_key' => $businessKey,
            'visibility_labels' => $visibilityLabels,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt,
            'run_deadline_at' => $runDeadlineAt,
            // Only an opted-in run writes the column, so custom run tables without
            // it keep working until they migrate (#863).
            ...(($timeoutCleanupWorkDeadline = TimeoutCleanup::workDeadline(
                $startOptions->timeoutCleanupSeconds,
                $executionDeadlineAt,
                $runDeadlineAt,
            )) === null ? [] : [
                'timeout_cleanup_work_deadline_at' => $timeoutCleanupWorkDeadline,
            ]),
            'status' => RunStatus::Pending->value,
            'compatibility' => WorkerCompatibility::current(),
            'payload_codec' => $payloadCodec,
            ...($protectedIntake === null ? [] : [
                'payload_protection_version' => $protectedIntake->version,
            ]),
            'arguments' => $serializedArguments,
            'connection' => $connection,
            'queue' => $queue,
            ...TaskSchedulingFields::nonDefault([
                'priority' => $startOptions->priority,
                'fairness_key' => $startOptions->fairnessKey,
                'fairness_weight' => $startOptions->fairnessWeight,
            ]),
            'started_at' => $startedAt,
            'last_progress_at' => $startedAt,
            'last_history_sequence' => 0,
        ]);

        $this->seedTypedVisibilityMetadata($run, $memo, $searchAttributes);

        $startCommand = $this->recordNewStartCommand(
            $instance,
            $run,
            $payloadCodec,
            $serializedArguments,
            $commandContext,
        );

        $instance->forceFill([
            'current_run_id' => $run->id,
            'business_key' => $businessKey,
            'visibility_labels' => $visibilityLabels,
            'memo' => $memo,
            'execution_timeout_seconds' => $executionTimeoutSeconds,
            'started_at' => $startedAt,
            'run_count' => $run->run_number,
        ])->save();

        $memoPayload = self::visibilityMetadataPayload($memo);
        $searchAttributesPayload = self::visibilityMetadataPayload($searchAttributes);

        $this->recordInitialStartAccepted($instance, $run, $startCommand, $memoPayload, $searchAttributesPayload);
        $this->recordWorkflowStartedHistory($instance, $run, $startCommand, $workflowClass, $commandContract, [
            'memo' => $memoPayload,
            'search_attributes' => $searchAttributesPayload,
            'execution_timeout_seconds' => $executionTimeoutSeconds,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt,
            'run_deadline_at' => $runDeadlineAt,
            TimeoutCleanup::STARTED_KEY => TimeoutCleanup::startedPayload(
                $startOptions->timeoutCleanupSeconds,
                $executionDeadlineAt,
                $runDeadlineAt,
            ),
        ]);

        $task = $this->createInitialWorkflowTask($run);

        /** @var WorkflowCommand $signalCommand */
        $signalCommand = $this->recordAcceptedSignalCommand(
            $instance,
            $run,
            $name,
            $signalArguments,
            $payloadCodec,
            $protectedSignalPayload,
            $observabilityContext,
            $commandContext,
            $protectedIntake,
        );

        $signalWaitId = $this->signalWaitIdForAcceptedCommand($run, $name, $signalCommand->id);
        $signal = $this->recordAcceptedSignal(
            $instance,
            $run,
            $signalCommand,
            $name,
            $signalArguments,
            $signalWaitId,
            $payloadCodec,
            $protectedSignalPayload,
        );

        $this->recordSignalReceivedHistory($instance, $run, $signalCommand, $signal, $name, $signalWaitId);

        self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

        return [$startCommand, $signalCommand, $task, $run];
    }

    /**
     * @return array{WorkflowCommand|null, WorkflowCommand, WorkflowTask|null}
     */
    private function admitSignalWithExistingStart(
        WorkflowInstance $instance,
        WorkflowRun $run,
        CommandContext $commandContext,
        string $name,
        array $signalArguments,
        array $startArguments,
        ?array $observabilityContext,
        ?ProtectedSignalWithStart $protectedIntake,
    ): array {
        $this->loadLockedRunRelations($run, $instance);
        $signalAdmission = $this->signalAdmissionForRun($run, $name);
        if (($signalAdmission['allowed'] ?? false) !== true) {
            return [null, $this->rejectSignalCommandForContext(
                $commandContext,
                $instance,
                $run,
                $name,
                $signalArguments,
                'unknown_signal',
                [],
                $signalAdmission['message'] ?? null,
                $signalAdmission['payload'] ?? [],
                protectedIntake: $protectedIntake,
            ), null];
        }

        $validatedSignalArguments = $this->validatedSignalArgumentsForRun($run, $name, $signalArguments);
        if ($validatedSignalArguments['validation_errors'] !== []) {
            return [null, $this->rejectSignalCommandForContext(
                $commandContext,
                $instance,
                $run,
                $name,
                $signalArguments,
                'invalid_signal_arguments',
                $validatedSignalArguments['validation_errors'],
                protectedIntake: $protectedIntake,
            ), null];
        }
        $signalArguments = $validatedSignalArguments['arguments'];

        try {
            StructuralLimits::guardPendingSignals($run);
        } catch (StructuralLimitExceededException $e) {
            return [null, $this->rejectSignalCommandForContext(
                $commandContext,
                $instance,
                $run,
                $name,
                $signalArguments,
                'structural_limit_exceeded',
                protectedIntake: $protectedIntake,
            ), null];
        }

        $metadata = WorkflowMetadata::fromStartArguments($startArguments);
        $payloadCodec = $run->payload_codec ?? CodecRegistry::defaultCodec();
        $prepared = $this->prepareProtectedSignalWithStart(
            $instance,
            $run,
            $protectedIntake,
            $name,
            $signalArguments,
            $metadata->arguments,
            $payloadCodec,
        );
        if ($prepared instanceof WorkflowCommand) {
            return [null, $prepared, null];
        }
        [$protectedStartPayload, $protectedSignalPayload] = $prepared;
        $startCommand = WorkflowCommand::record($instance, $run, $this->commandAttributesForContext(
            $this->startPayloadContext($commandContext, $protectedIntake?->version),
            [
                'command_type' => CommandType::Start->value,
                'target_scope' => 'instance',
                'status' => CommandStatus::Accepted->value,
                'outcome' => CommandOutcome::ReturnedExistingActive->value,
                'payload_codec' => $payloadCodec,
                'payload' => $protectedStartPayload ?? Serializer::serializeWithCodec(
                    $payloadCodec,
                    $metadata->arguments
                ),
                'accepted_at' => now(),
                'applied_at' => now(),
            ],
        ));
        WorkflowHistoryEvent::record($run, HistoryEventType::StartAccepted, [
            'workflow_command_id' => $startCommand->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'workflow_class' => $run->workflow_class,
            'workflow_type' => $run->workflow_type,
            'business_key' => $run->business_key,
            'visibility_labels' => $run->visibility_labels,
            'memo' => AvroValueJsonProjection::project($run->typedMemos()),
            'outcome' => $startCommand->outcome?->value,
        ], null, $startCommand);

        $signalCommand = $this->recordAcceptedSignalCommand(
            $instance,
            $run,
            $name,
            $signalArguments,
            $payloadCodec,
            $protectedSignalPayload,
            $observabilityContext,
            $commandContext,
            $protectedIntake,
        );

        $signalWaitId = $this->signalWaitIdForAcceptedCommand($run, $name, $signalCommand->id);
        $signal = $this->recordAcceptedSignal(
            $instance,
            $run,
            $signalCommand,
            $name,
            $signalArguments,
            $signalWaitId,
            $payloadCodec,
            $protectedSignalPayload,
        );
        $this->recordSignalReceivedHistory($instance, $run, $signalCommand, $signal, $name, $signalWaitId);

        $task = null;
        if (! $this->hasOpenWorkflowTask($run->id)) {
            $task = PendingMessageTask::createForRun($run);
        }
        self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

        return [$startCommand, $signalCommand, $task];
    }

    /**
     * @return array{?string, ?string}|WorkflowCommand
     */
    private function prepareProtectedSignalWithStart(
        WorkflowInstance $instance,
        ?WorkflowRun $run,
        ?ProtectedSignalWithStart $intake,
        string $name,
        array $signalArguments,
        array $startArguments,
        string $codec,
    ): array|WorkflowCommand {
        if ($intake === null) {
            return [null, null];
        }

        try {
            $signalPayload = $intake->prepare($codec, 'signal_input', array_values($signalArguments));
            $startPayload = $intake->prepare($codec, 'workflow_input', $startArguments);

            return [$startPayload, $signalPayload];
        } catch (StructuralLimitExceededException $error) {
            return $this->rejectSignalCommandForContext(
                $intake->context,
                $instance,
                $run,
                $name,
                $signalArguments,
                'structural_limit_exceeded',
                [
                    'arguments' => [$error->getMessage()],
                ],
                extraPayload: [
                    'structural_limit_kind' => $error->limitKind->value,
                    'structural_limit_value' => $error->currentValue,
                    'structural_limit_configured' => $error->configuredLimit,
                ],
                protectedIntake: $intake,
            );
        }
    }

    /**
     * @return array<int|string, mixed>|WorkflowCommand
     */
    private function validateNewRunSignal(
        WorkflowInstance $instance,
        string $workflowClass,
        CommandContext $commandContext,
        string $name,
        array $signalArguments,
        ?ProtectedSignalWithStart $protectedIntake,
    ): array|WorkflowCommand {
        if (! WorkflowDefinition::hasSignal($workflowClass, $name)) {
            return $this->rejectSignalCommandForContext(
                $commandContext,
                $instance,
                null,
                $name,
                $signalArguments,
                'unknown_signal',
                protectedIntake: $protectedIntake,
            );
        }

        $validated = $this->validatedSignalArgumentsForWorkflow($workflowClass, $name, $signalArguments);
        if ($validated['validation_errors'] !== []) {
            return $this->rejectSignalCommandForContext(
                $commandContext,
                $instance,
                null,
                $name,
                $signalArguments,
                'invalid_signal_arguments',
                $validated['validation_errors'],
                protectedIntake: $protectedIntake,
            );
        }

        return $validated['arguments'];
    }

    private function rejectIncompatibleSignalWithStart(
        WorkflowInstance $instance,
        CommandContext $commandContext,
        string $name,
        array $signalArguments,
        ?string $connection,
        ?string $queue,
        ?ProtectedSignalWithStart $protectedIntake,
    ): ?WorkflowCommand {
        $reason = WorkflowStartGate::blockedReason(WorkerCompatibility::current(), $connection, $queue);
        if ($reason === null) {
            return null;
        }

        return $this->rejectSignalCommandForContext(
            $commandContext,
            $instance,
            null,
            $name,
            $signalArguments,
            $reason,
            [],
            WorkflowStartGate::blockedMessage(
                sprintf('Workflow instance [%s] cannot start via signal-with-start [%s].', $instance->id, $name),
                WorkerCompatibility::current(),
                $connection,
                $queue,
            ) ?? sprintf('Workflow instance [%s] cannot start via signal-with-start [%s].', $instance->id, $name),
            protectedIntake: $protectedIntake,
        );
    }

    /**
     * @param array<int, mixed> $arguments
     * @return array{0: array<int, mixed>, 1: StartOptions}
     */
    private function extractStartArguments(
        array $arguments,
        DuplicateStartPolicy $defaultDuplicateStartPolicy = DuplicateStartPolicy::RejectDuplicate,
    ): array {
        $startOptions = null;

        foreach ($arguments as $index => $argument) {
            if (! $argument instanceof StartOptions) {
                continue;
            }

            $startOptions = $argument;
            unset($arguments[$index]);
        }

        return [array_values($arguments), $startOptions ?? new StartOptions($defaultDuplicateStartPolicy)];
    }

    private function attemptTerminalCommand(
        CommandType $commandType,
        ?string $reason = null,
        bool $refresh = true,
        ?string $closedParentId = null,
    ): CommandResult {
        $cancel = $commandType === CommandType::Cancel;
        $terminalStatus = $cancel ? RunStatus::Cancelled : RunStatus::Terminated;
        $requestedEventType = $cancel ? HistoryEventType::CancelRequested : HistoryEventType::TerminateRequested;
        $terminalEventType = $cancel ? HistoryEventType::WorkflowCancelled : HistoryEventType::WorkflowTerminated;
        $closedReason = $terminalStatus->value;

        /** @var WorkflowCommand|null $command */
        $command = null;
        $parentTasks = [];
        $closedRun = null;

        SqliteSavepointRelease::transaction($this->instance->getConnection(), function () use (
            &$command,
            &$parentTasks,
            &$closedRun,
            $commandType,
            $terminalStatus,
            $requestedEventType,
            $terminalEventType,
            $closedReason,
            $reason,
            $closedParentId,
        ): void {
            $command = null;
            $parentTasks = [];
            $closedRun = null;
            /** @var WorkflowInstance $instance */
            $instance = self::instanceQuery()
                ->lockForUpdate()
                ->findOrFail($this->instance->id);

            $currentRun = $this->currentRunForInstance($instance, true);

            if (! $currentRun instanceof WorkflowRun) {
                $command = $this->rejectCommand(
                    $instance,
                    null,
                    $commandType,
                    'instance_not_started',
                    $this->commandTargetScope(),
                );

                return;
            }

            if ($this->runTargeted) {
                /** @var WorkflowRun $run */
                $run = self::runQuery()
                    ->lockForUpdate()
                    ->findOrFail($this->selectedRunId);

                if ($run->id !== $currentRun->id) {
                    $command = $this->rejectCommand(
                        $instance,
                        $run,
                        $commandType,
                        'selected_run_not_current',
                        $this->commandTargetScope(),
                        [
                            'resolved_workflow_run_id' => $currentRun->id,
                        ],
                    );

                    return;
                }
            } else {
                $run = $currentRun;
            }

            $openTasks = self::taskQuery()
                ->where('workflow_run_id', $run->id)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $openActivityExecutions = ActivityExecution::query()
                ->where('workflow_run_id', $run->id)
                ->whereIn('status', [ActivityStatus::Pending->value, ActivityStatus::Running->value])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $openTimers = WorkflowTimer::query()
                ->where('workflow_run_id', $run->id)
                ->where('status', TimerStatus::Pending->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (in_array($run->status, [
                RunStatus::Completed,
                RunStatus::Failed,
                RunStatus::Cancelled,
                RunStatus::Terminated,
            ], true)) {
                $command = $this->rejectCommand(
                    $instance,
                    $run,
                    $commandType,
                    'run_not_active',
                    $this->commandTargetScope(),
                );

                return;
            }

            $commandPayload = $reason !== null && $reason !== ''
                ? Serializer::serializeWithCodec($run->payload_codec ?? CodecRegistry::defaultCodec(), [
                    'reason' => $reason,
                ])
                : null;

            /** @var WorkflowCommand $command */
            $command = WorkflowCommand::record($instance, $run, $this->commandAttributes([
                'command_type' => $commandType->value,
                'target_scope' => $this->commandTargetScope(),
                'status' => CommandStatus::Accepted->value,
                'outcome' => match ($commandType) {
                    CommandType::Cancel => CommandOutcome::Cancelled->value,
                    CommandType::Terminate => CommandOutcome::Terminated->value,
                    default => null,
                },
                'payload_codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
                'payload' => $commandPayload,
                'accepted_at' => now(),
            ]));

            $requestedHistoryPayload = [
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'command_type' => $commandType->value,
            ];

            if ($reason !== null && $reason !== '') {
                $requestedHistoryPayload['reason'] = $reason;
            }

            $requestedHistoryEvent = WorkflowHistoryEvent::recordWhileRunLocked(
                $run,
                $requestedEventType,
                $requestedHistoryPayload,
                $command
            );

            foreach ($openTasks as $task) {
                $task->forceFill([
                    'status' => TaskStatus::Cancelled,
                    'lease_expires_at' => null,
                    'last_error' => null,
                ])->save();
            }

            $tasksByActivityExecutionId = $openTasks
                ->filter(
                    static fn (WorkflowTask $task): bool => is_string($task->payload['activity_execution_id'] ?? null)
                )
                ->keyBy(static fn (WorkflowTask $task): string => $task->payload['activity_execution_id']);

            $terminalHistory = $openActivityExecutions->isNotEmpty() || $openTimers->isNotEmpty()
                ? TerminalCancellationHistory::forRun($run, $command, $requestedHistoryEvent)
                : null;

            foreach ($openActivityExecutions as $execution) {
                $execution->forceFill([
                    'status' => ActivityStatus::Cancelled,
                    'closed_at' => $execution->closed_at ?? now(),
                ])->save();

                /** @var WorkflowTask|null $activityTask */
                $activityTask = $tasksByActivityExecutionId->get($execution->id);

                ActivityCancellation::record(
                    $run,
                    $execution,
                    $activityTask,
                    $command,
                    terminalHistory: $terminalHistory
                );
            }

            foreach ($openTimers as $timer) {
                $timer->forceFill([
                    'status' => TimerStatus::Cancelled,
                ])->save();

                TimerCancellation::record($run, $timer, null, $command, terminalHistory: $terminalHistory);
            }
            // The final projection hydrates the current run graph again.
            unset(
                $terminalHistory,
                $openTasks,
                $openActivityExecutions,
                $openTimers,
                $tasksByActivityExecutionId,
                $task,
                $execution,
                $timer,
                $activityTask
            );

            $run->forceFill([
                'status' => $terminalStatus,
                'closed_reason' => $closedReason,
                'closed_at' => now(),
                'last_progress_at' => now(),
            ])->save();

            $propagationKind = $commandType === CommandType::Cancel ? 'cancelled' : 'terminated';
            $failureCategory = $commandType === CommandType::Cancel
                ? FailureCategory::Cancelled
                : FailureCategory::Terminated;
            $failureExceptionClass = $commandType === CommandType::Cancel
                ? 'Workflow\\V2\\Exceptions\\WorkflowCancelledException'
                : 'Workflow\\V2\\Exceptions\\WorkflowTerminatedException';
            $failureMessage = $reason !== null && $reason !== ''
                ? sprintf('Workflow %s: %s', $closedReason, $reason)
                : sprintf('Workflow %s.', $closedReason);

            // PostgreSQL text cannot store NUL. A whole JSON string literal is
            // reversible and distinct from ordinary "Workflow " diagnostics.
            // The original reason remains unchanged in Avro command/history.
            if (str_contains($failureMessage, "\0")) {
                $failureMessage = json_encode(
                    $failureMessage,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        | JSON_UNESCAPED_LINE_TERMINATORS,
                );
            }

            /** @var WorkflowFailure $failure */
            $failure = WorkflowFailure::query()->create([
                'workflow_run_id' => $run->id,
                'source_kind' => 'workflow_run',
                'source_id' => $run->id,
                'propagation_kind' => $propagationKind,
                'failure_category' => $failureCategory->value,
                'handled' => false,
                'exception_class' => $failureExceptionClass,
                'message' => $failureMessage,
                'file' => '',
                'line' => 0,
                'trace_preview' => '',
            ]);

            $terminalHistoryPayload = [
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'failure_id' => $failure->id,
                'failure_category' => $failureCategory->value,
                'closed_reason' => $closedReason,
                'exception_class' => $failureExceptionClass,
                'message' => $failureMessage,
            ];

            if ($reason !== null && $reason !== '') {
                $terminalHistoryPayload['reason'] = $reason;
            }

            // A hard cancel or terminate ends deadline-triggered cleanup early (#863).
            if (is_string($run->cancellation_request_command_id)
                && CooperativeCancellationDelivery::context($run)?->isTimeout() === true) {
                $terminalHistoryPayload[TimeoutCleanup::STARTED_KEY] = TimeoutCleanup::outcome($run, 'preempted');
            }

            WorkflowHistoryEvent::recordWhileRunLocked($run, $terminalEventType, $terminalHistoryPayload, $command);

            PendingUpdateCloser::closeForTerminalRun($run);

            $command->forceFill([
                'applied_at' => now(),
            ])->save();

            ParentClosePolicyEnforcer::enforceLocked($run);

            $parentTasks = $this->createParentResumeTasks($run, $closedParentId);

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
            $closedRun = $run;
        }, self::mysqlCommandTransactionAttempts(), admission: function (): void {
            $instances = self::instanceQuery();
            $key = $instances->getModel()
                ->getKeyName();
            $instances->whereKey($this->instance->id)
                ->toBase()
                ->update([
                    $key => $this->instance->id,
                ]);
        });

        if ($closedRun instanceof WorkflowRun) {
            if ($commandType === CommandType::Cancel) {
                LifecycleEventDispatcher::workflowCancelled($closedRun, $reason === '' ? null : $reason);
            } else {
                LifecycleEventDispatcher::workflowTerminated($closedRun, $reason === '' ? null : $reason);
            }
        }

        if ($refresh) {
            $this->refresh();
        }

        foreach ($parentTasks as $task) {
            if ($task instanceof WorkflowTask) {
                TaskDispatcher::dispatch($task);
            }
        }

        if (! $command instanceof WorkflowCommand) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] failed to record a %s command.',
                $this->instance->id,
                $commandType->value,
            ));
        }

        return new CommandResult($command);
    }

    private function rejectCommand(
        WorkflowInstance $instance,
        ?WorkflowRun $run,
        CommandType $commandType,
        string $reason,
        string $targetScope = 'instance',
        array $attributes = [],
        ?HistoryEventType $historyEventType = null,
        array $historyPayload = [],
    ): WorkflowCommand {
        /** @var WorkflowCommand $command */
        $command = WorkflowCommand::record($instance, $run, $this->commandAttributes(array_merge([
            'command_type' => $commandType->value,
            'target_scope' => $targetScope,
            'status' => CommandStatus::Rejected->value,
            'outcome' => $this->rejectionOutcome($reason),
            'payload_codec' => $run?->payload_codec ?? CodecRegistry::defaultCodec(),
            'rejection_reason' => $reason,
            'rejected_at' => now(),
        ], $attributes)));

        if ($run instanceof WorkflowRun && $historyEventType instanceof HistoryEventType) {
            WorkflowHistoryEvent::record(
                $run,
                $historyEventType,
                array_filter([
                    'workflow_command_id' => $command->id,
                    'workflow_instance_id' => $instance->id,
                    'workflow_run_id' => $run->id,
                ] + $historyPayload, static fn (mixed $value): bool => $value !== null),
                null,
                $command,
            );
        }

        return $command;
    }

    private static function updateArgumentsForValidation(
        WorkflowRun $run,
        string $codec,
        string $payload,
    ): mixed {
        $version = RunPayloadProtection::version($run);
        return $version === null
            ? Serializer::unserializeWithCodec($codec, $payload)
            : RunPayloadProtection::inputArguments($version, $run->namespace, $codec, 'update_input', $payload);
    }

    /**
     * Run the update's pre-acceptance validator against replayed state.
     *
     * Returns null when the update declares no validator or the validator
     * approves. An application exception (or `false`) is a rejection. When the
     * validator cannot be evaluated at all, nothing is recorded and a typed
     * {@see UpdateValidationFailedException} is thrown instead.
     *
     * @return array{message: string, exception_type: string, validation_errors: array<string, list<string>>}|null
     */
    private function updateValidatorRejection(
        WorkflowRun $run,
        string $updateName,
        string $codec,
        string $serializedArguments,
    ): ?array {
        try {
            $workflowClass = WorkflowDefinitionFingerprint::resolveClassForRun($run);
        } catch (Throwable) {
            // An unloadable definition is refused by the execution gate; no
            // validator can be declared by a class that cannot be loaded.
            return null;
        }

        $validatorMethod = WorkflowDefinition::updateValidator($workflowClass, $updateName);

        if ($validatorMethod === null) {
            return null;
        }

        return WorkerInterceptors::updateValidation(
            static function () use (
                $run,
                $updateName,
                $codec,
                $serializedArguments
            ): UpdateValidationInterceptorContext {
                $arguments = self::updateArgumentsForValidation($run, $codec, $serializedArguments);

                return UpdateValidationInterceptorContext::forRun(
                    $run,
                    $updateName,
                    is_array($arguments) ? array_values($arguments) : [],
                );
            },
            fn (): ?array => $this->runUpdateValidator(
                $run,
                $updateName,
                $validatorMethod,
                $codec,
                $serializedArguments
            ),
            static fn (string $reason, ?Throwable $previous): Throwable => $previous instanceof PayloadProtectionException
                ? $previous : new UpdateValidationFailedException(
                    $run->workflow_instance_id,
                    $run->id,
                    $updateName,
                    $previous instanceof Throwable && $previous->getMessage() !== ''
                        ? sprintf('%s: %s', $reason, $previous->getMessage())
                        : $reason,
                    $previous,
                ),
        );
    }

    /**
     * Replay the run's state and call only the update's validator.
     *
     * @return array{message: string, exception_type: string, validation_errors: array<string, list<string>>}|null
     */
    private function runUpdateValidator(
        WorkflowRun $run,
        string $updateName,
        string $validatorMethod,
        string $codec,
        string $serializedArguments,
    ): ?array {
        try {
            $workflow = (new QueryStateReplayer())->replay($run);
            $workflow->setCommandDispatchEnabled(false);
            $arguments = self::updateArgumentsForValidation($run, $codec, $serializedArguments);
            $parameters = $workflow->resolveMethodDependencies(
                is_array($arguments) ? array_values($arguments) : [],
                new \ReflectionMethod($workflow, $validatorMethod),
            );
        } catch (PayloadProtectionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new UpdateValidationFailedException(
                $run->workflow_instance_id,
                $run->id,
                $updateName,
                sprintf('workflow state could not be replayed before update validation: %s', $exception->getMessage()),
                $exception,
            );
        }

        try {
            $result = WorkflowFiberContext::validatingUpdate(
                $updateName,
                static fn (): mixed => $workflow->{$validatorMethod}(...$parameters),
            );
        } catch (QueryException|PDOException $exception) {
            // A storage failure is not the validator's decision; the admission
            // transaction may already be aborted, so record nothing.
            throw new UpdateValidationFailedException(
                $run->workflow_instance_id,
                $run->id,
                $updateName,
                sprintf('the update validator hit a storage error: %s', $exception->getMessage()),
                $exception,
            );
        } catch (Throwable $exception) {
            return [
                'message' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : sprintf('Update validator for [%s] rejected the update.', $updateName),
                'exception_type' => $exception::class,
                'validation_errors' => self::validatorValidationErrors($exception),
            ];
        }

        if ($result === false) {
            return [
                'message' => sprintf('Update validator for [%s] returned false.', $updateName),
                'exception_type' => 'false',
                'validation_errors' => [],
            ];
        }

        if ($result instanceof \Generator) {
            // A generator body never ran; validators must run synchronously.
            return [
                'message' => sprintf(
                    'Update validator for [%s] is a generator; update validators must run synchronously.',
                    $updateName,
                ),
                'exception_type' => \Generator::class,
                'validation_errors' => [],
            ];
        }

        return null;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function validatorValidationErrors(Throwable $exception): array
    {
        if (! $exception instanceof ValidationException) {
            return [];
        }

        $errors = $exception->errors();
        $normalized = [];

        foreach ($errors as $field => $messages) {
            $messages = array_values(array_filter(
                is_array($messages) ? $messages : [$messages],
                static fn (mixed $message): bool => is_string($message) && $message !== '',
            ));

            if (is_string($field) && $messages !== []) {
                $normalized[$field] = $messages;
            }
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @param array<string, mixed> $commandAttributes
     * @param array<string, list<string>> $validationErrors
     * @return array{0: WorkflowCommand, 1: WorkflowUpdate}
     */
    private function rejectUpdateCommand(
        WorkflowInstance $instance,
        ?WorkflowRun $run,
        string $updateName,
        array $arguments,
        string $reason,
        string $targetScope = 'instance',
        array $commandAttributes = [],
        array $validationErrors = [],
        ?string $rejectionMessage = null,
    ): array {
        /** @var WorkflowCommand $command */
        $command = WorkflowCommand::record($instance, $run, $this->commandAttributes(array_merge([
            'command_type' => CommandType::Update->value,
            'target_scope' => $targetScope,
            'status' => CommandStatus::Rejected->value,
            'outcome' => $this->rejectionOutcome($reason),
            'payload_codec' => $run?->payload_codec ?? CodecRegistry::defaultCodec(),
            'rejection_reason' => $reason,
            'rejected_at' => now(),
        ], $commandAttributes)));

        $protected = $command->protectedInput() !== null;
        if ($protected) {
            $validationErrors = $command->validationErrors();
        }
        $storedArguments = $protected
            ? null : Serializer::serializeWithCodec($run?->payload_codec ?? CodecRegistry::defaultCodec(), $arguments);

        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run?->id,
            'target_scope' => $command->target_scope,
            'requested_workflow_run_id' => $command->requestedRunId(),
            'resolved_workflow_run_id' => $command->resolvedRunId(),
            'update_name' => $updateName,
            'status' => UpdateStatus::Rejected->value,
            'outcome' => $command->outcome?->value,
            'command_sequence' => $command->command_sequence,
            'payload_codec' => $run?->payload_codec ?? CodecRegistry::defaultCodec(),
            'arguments' => $storedArguments,
            'validation_errors' => $validationErrors,
            'rejection_reason' => $reason,
            'failure_message' => $rejectionMessage,
            'rejected_at' => $command->rejected_at,
            'closed_at' => $command->rejected_at,
        ]);

        if ($run instanceof WorkflowRun) {
            WorkflowHistoryEvent::record(
                $run,
                HistoryEventType::UpdateRejected,
                array_filter([
                    'workflow_command_id' => $command->id,
                    'update_id' => $update->id,
                    'workflow_instance_id' => $instance->id,
                    'workflow_run_id' => $run->id,
                    'update_name' => $updateName,
                    'arguments' => $storedArguments,
                    'validation_errors' => $validationErrors,
                ], static fn (mixed $value): bool => $value !== null && $value !== []),
                null,
                $command,
            );
        }

        return [$command, $update];
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function recordRejectedUpdate(
        WorkflowCommand $command,
        string $updateName,
        array $arguments,
    ): WorkflowUpdate {
        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->create([
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $command->workflow_instance_id,
            'workflow_run_id' => $command->workflow_run_id,
            'target_scope' => $command->target_scope,
            'requested_workflow_run_id' => $command->requestedRunId(),
            'resolved_workflow_run_id' => $command->resolvedRunId(),
            'update_name' => $updateName,
            'status' => UpdateStatus::Rejected->value,
            'outcome' => $command->outcome?->value,
            'command_sequence' => $command->command_sequence,
            'payload_codec' => $command->payload_codec,
            'arguments' => Serializer::serializeWithCodec($command->payload_codec, $arguments),
            'validation_errors' => $command->validationErrors(),
            'rejection_reason' => $command->rejection_reason,
            'rejected_at' => $command->rejected_at,
            'closed_at' => $command->rejected_at,
        ]);

        return $update;
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function recordAcceptedSignal(
        WorkflowInstance $instance,
        WorkflowRun $run,
        WorkflowCommand $command,
        string $name,
        array $arguments,
        string $signalWaitId,
        ?string $payloadCodec = null,
        ?string $payloadBlob = null,
    ): WorkflowSignal {
        $codec = $payloadCodec ?? $run->payload_codec ?? CodecRegistry::defaultCodec();
        $serializedArguments = $payloadBlob ?? Serializer::serializeWithCodec($codec, $arguments);
        StructuralLimits::guardPayloadSize($serializedArguments);

        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()->create([
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'target_scope' => $command->target_scope,
            'requested_workflow_run_id' => $command->requestedRunId(),
            'resolved_workflow_run_id' => $command->resolvedRunId(),
            'signal_name' => $name,
            'signal_wait_id' => $signalWaitId,
            'status' => SignalStatus::Received->value,
            'outcome' => $command->outcome?->value,
            'command_sequence' => $command->command_sequence,
            'payload_codec' => $codec,
            'arguments' => $serializedArguments,
            'received_at' => $command->accepted_at,
        ]);

        return $signal;
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @param array<string, list<string>> $validationErrors
     */
    private function recordRejectedSignal(
        WorkflowCommand $command,
        string $name,
        array $arguments,
        array $validationErrors = [],
    ): WorkflowSignal {
        $protected = $command->protectedSignal() !== null;
        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()->create([
            'workflow_command_id' => $command->id,
            'workflow_instance_id' => $command->workflow_instance_id,
            'workflow_run_id' => $command->workflow_run_id,
            'target_scope' => $command->target_scope,
            'requested_workflow_run_id' => $command->requestedRunId(),
            'resolved_workflow_run_id' => $command->resolvedRunId(),
            'signal_name' => $name,
            'status' => SignalStatus::Rejected->value,
            'outcome' => $command->outcome?->value,
            'command_sequence' => $command->command_sequence,
            'payload_codec' => $command->payload_codec,
            'arguments' => $protected ? null : Serializer::serializeWithCodec($command->payload_codec, $arguments),
            'validation_errors' => $protected || $validationErrors === [] ? $command->validationErrors() : $validationErrors,
            'rejection_reason' => $command->rejection_reason,
            'rejected_at' => $command->rejected_at,
            'closed_at' => $command->rejected_at,
        ]);

        return $signal;
    }

    private function rejectionOutcome(string $reason): ?string
    {
        return match ($reason) {
            self::UPDATE_VALIDATOR_REJECTED => CommandOutcome::RejectedInvalidArguments->value,
            'instance_not_started' => CommandOutcome::RejectedNotStarted->value,
            'run_not_active' => CommandOutcome::RejectedNotActive->value,
            'selected_run_not_current' => CommandOutcome::RejectedNotCurrent->value,
            'run_not_closed' => CommandOutcome::RejectedRunNotClosed->value,
            'unknown_signal' => CommandOutcome::RejectedUnknownSignal->value,
            'unknown_update' => CommandOutcome::RejectedUnknownUpdate->value,
            'invalid_signal_arguments' => CommandOutcome::RejectedInvalidArguments->value,
            'invalid_update_arguments' => CommandOutcome::RejectedInvalidArguments->value,
            CommandRequestIdentity::CONFLICT_REASON => CommandOutcome::RejectedRequestIdConflict->value,
            WorkflowStartGate::BLOCKED_COMPATIBILITY => CommandOutcome::RejectedCompatibilityBlocked->value,
            WorkflowExecutionGate::BLOCKED_WORKFLOW_DEFINITION_UNAVAILABLE => CommandOutcome::RejectedWorkflowDefinitionUnavailable->value,
            default => null,
        };
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @param array<string, list<string>> $validationErrors
     */
    private function rejectSignalCommandForContext(
        CommandContext $commandContext,
        WorkflowInstance $instance,
        ?WorkflowRun $run,
        string $name,
        array $arguments,
        string $reason,
        array $validationErrors = [],
        ?string $message = null,
        array $extraPayload = [],
        ?ProtectedSignalWithStart $protectedIntake = null,
    ): WorkflowCommand {
        /** @var WorkflowCommand $command */
        $command = WorkflowCommand::record($instance, $run, $this->commandAttributesForContext(
            $commandContext,
            [
                'command_type' => CommandType::Signal->value,
                'target_scope' => 'instance',
                'status' => CommandStatus::Rejected->value,
                'outcome' => $this->rejectionOutcome($reason),
                'payload_codec' => $run?->payload_codec ?? CodecRegistry::defaultCodec(),
                'rejection_reason' => $reason,
                'rejected_at' => now(),
                'intent_digest' => CommandIntent::digest(CommandType::Signal, $name, $arguments),
                ...$this->signalCommandPayloadAttributes(
                    $name,
                    $arguments,
                    $validationErrors,
                    null,
                    array_merge(
                        $extraPayload,
                        $message === null
                            ? []
                            : [
                                'reason' => $reason,
                                'message' => $message,
                            ],
                    ),
                    protectedIntake: $protectedIntake,
                ),
            ],
        ));

        $this->recordRejectedSignal($command, $name, $arguments, $validationErrors);

        return $command;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function usesInternalCommandIdentity(array $context): bool
    {
        return ServiceCallEffectIdentity::fromContext($context) !== null
            || BridgeCommandIdentity::fromContext($context) !== null;
    }

    private function existingInternalCommandForRequest(WorkflowInstance $instance, CommandType $type): ?WorkflowCommand
    {
        $context = $this->resolvedCommandContext()
            ->attributes()['context'];
        $serviceCall = ServiceCallEffectIdentity::fromContext($context);
        if ($serviceCall !== null) {
            return ConfiguredV2Models::query('command_model', WorkflowCommand::class)
                ->where('workflow_instance_id', $instance->id)
                ->where('command_type', $type->value)
                ->where('request_id', $serviceCall->storageToken())
                ->lockForUpdate()
                ->first();
        }

        return BridgeCommandIdentity::fromContext($context)?->find($instance, $type);
    }

    private function validateCommandRequestId(CommandType $type): void
    {
        $context = $this->resolvedCommandContext()
            ->attributes()['context'];
        if ($this->usesInternalCommandIdentity($context)) {
            return;
        }
        CommandRequestIdentity::validateContext($context, $type);

        // A durable signal-external delivery owns `workflow-signal:` keys on its
        // target. No caller may occupy or answer for one (request_id_reserved).
        $requestId = CommandRequestIdentity::fromContext($context, $type);
        if ($type === CommandType::Signal
            && ExternalSignalHistory::isReservedRequestId($requestId)
            && $requestId !== $this->externalSignalRequestId) {
            throw InvalidCommandRequestIdException::reserved(ExternalSignalHistory::REQUEST_ID_PREFIX);
        }
    }

    /**
     * Find the receipt retained for the caller's command key, if any, and
     * compare the retry's intent against it. Called under the instance lock.
     *
     * @param callable(WorkflowRun|null): string $digestForRun
     * @return array{command: WorkflowCommand, run: WorkflowRun|null, intent: string, digest: string}|null
     */
    private function retainedCommandForRequest(
        WorkflowInstance $instance,
        CommandType $type,
        callable $digestForRun,
        bool $supportsProtectedInput = false,
        ?callable $protectedDigest = null,
    ): ?array {
        $context = $this->resolvedCommandContext()
            ->attributes()['context'];
        if ($this->usesInternalCommandIdentity($context)) {
            return null;
        }
        $retained = CommandRequestIdentity::find($instance, $type, $context);

        if (! $retained instanceof WorkflowCommand) {
            return null;
        }

        $run = is_string($retained->workflow_run_id)
            ? self::runQuery()->find($retained->workflow_run_id)
            : null;
        $run = $run instanceof WorkflowRun ? $run : null;
        $protectedInput = $retained->protectedInput();
        if (! $supportsProtectedInput && ($protectedInput !== null || RunPayloadProtection::version($run) !== null)) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }
        if ($protectedInput === null && $this->protectPayloads) {
            throw new PayloadProtectionException('payload_protection_required');
        }
        $digest = $protectedInput !== null && $protectedDigest !== null
            ? $protectedDigest() : $digestForRun($run);
        if ($protectedInput !== null) {
            if (! CommandIntent::isDigest($retained->intentDigest())) {
                throw new PayloadProtectionException('payload_protection_required');
            }
            $digest = RunPayloadProtection::commandIntent(
                $protectedInput['version'],
                $run?->namespace ?? $instance->namespace,
                $retained->payload_codec ?? 'avro',
                $type === CommandType::Update ? 'update_input' : 'signal_input',
                $digest,
                $protectedInput['intent_key_id'],
            )['digest'];
        }

        return [
            'command' => $retained,
            'run' => $run,
            'intent' => CommandRequestIdentity::compareIntent($retained, $digest),
            'digest' => $digest,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requestIdConflictPayload(WorkflowCommand $retained, string $name): array
    {
        return [
            'retained_command_id' => $retained->id,
            'retained_command_type' => $retained->command_type?->value,
            'retained_outcome' => $retained->outcome?->value ?? $retained->rejection_reason,
            'conflict' => CommandRequestIdentity::conflictingParts(
                $retained,
                $name,
                $this->commandTargetScope(),
                $this->runTargeted ? $this->selectedRunId : null,
            ),
        ];
    }

    /**
     * A conflict is a response associated with the retained command, never a
     * new durable command. The snapshot keeps that ID for the embedded result
     * API but has no new sequence, update/signal record or admission timestamp.
     * CommandResponse exposes the retained ID in its explicit conflict field.
     */
    private function requestIdConflictSnapshot(
        WorkflowInstance $instance,
        WorkflowCommand $retained,
        string $name,
    ): WorkflowCommand {
        return $retained->newInstance($this->commandAttributes(array_merge([
            'id' => $retained->id,
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $retained->workflow_run_id,
            'workflow_type' => $retained->workflow_type,
            'workflow_class' => $retained->workflow_class,
            'command_type' => $retained->command_type,
            'target_scope' => $this->commandTargetScope(),
            'requested_workflow_run_id' => $this->runTargeted ? $this->selectedRunId : null,
            'resolved_workflow_run_id' => $instance->current_run_id,
            'status' => CommandStatus::Rejected,
            'outcome' => CommandOutcome::RejectedRequestIdConflict,
            'rejection_reason' => CommandRequestIdentity::CONFLICT_REASON,
        ], $this->signalCommandPayloadAttributes(
            $name,
            [],
            extraPayload: $this->requestIdConflictPayload($retained, $name),
        ))));
    }

    /**
     * Intent of a signal as it would be admitted against the given run: the
     * validated arguments when the signal is declared and valid, otherwise the
     * arguments as submitted. The admission paths record the same digest.
     *
     * @param array<int|string, mixed> $arguments
     */
    private function signalIntentDigest(
        ?WorkflowRun $run,
        string $name,
        array $arguments,
        bool $runtimeReserved = false,
    ): string {
        $normalized = $arguments;

        if ($run instanceof WorkflowRun && ! $runtimeReserved) {
            $admission = $this->signalAdmissionForRun($run, $name);

            if (($admission['allowed'] ?? false) === true) {
                $validated = $this->validatedSignalArgumentsForRun($run, $name, $arguments);

                if ($validated['validation_errors'] === []) {
                    $normalized = $validated['arguments'];
                }
            }
        }

        return $this->signalIntentDigestFromArguments($name, $normalized);
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function signalIntentDigestFromArguments(string $name, array $arguments): string
    {
        return CommandIntent::digest(
            CommandType::Signal,
            $name,
            $arguments,
            $this->commandTargetScope(),
            $this->runTargeted ? $this->selectedRunId : null,
        );
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function updateIntentDigest(?WorkflowRun $run, string $updateName, array $arguments): string
    {
        $normalized = $arguments;

        if ($run instanceof WorkflowRun && RunCommandContract::hasUpdateMethod($run, $updateName)) {
            $validated = $this->validatedUpdateArgumentsForRun($run, $updateName, $arguments);

            if ($validated['validation_errors'] === []) {
                $normalized = $validated['arguments'];
            }
        }

        return $this->updateIntentDigestFromArguments($updateName, $normalized);
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function updateIntentDigestFromArguments(string $updateName, array $arguments): string
    {
        return CommandIntent::digest(
            CommandType::Update,
            $updateName,
            $arguments,
            $this->commandTargetScope(),
            $this->runTargeted ? $this->selectedRunId : null,
        );
    }

    private function intakeStartCommand(WorkflowCommand $signalCommand): ?WorkflowCommand
    {
        $groupId = $signalCommand->intakeGroupId();

        if ($groupId === null) {
            return null;
        }

        return ConfiguredV2Models::query('command_model', WorkflowCommand::class)
            ->where('workflow_instance_id', $signalCommand->workflow_instance_id)
            ->where('command_type', CommandType::Start->value)
            ->where('context->intake->group_id', $groupId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    private function signalCommandPayloadAttributes(
        string $name,
        array $arguments,
        array $validationErrors = [],
        ?string $payloadCodec = null,
        array $extraPayload = [],
        ?WorkflowRun $protectedRun = null,
        ?string $protectedPayload = null,
        ?ProtectedSignalWithStart $protectedIntake = null,
    ): array {
        $codec = $payloadCodec ?? CodecRegistry::defaultCodec();
        $intent = $this->signalIntentDigestFromArguments($name, $arguments);
        $version = $protectedIntake?->version ?? RunPayloadProtection::version($protectedRun);
        if ($version !== null) {
            $authenticated = $protectedIntake?->authenticateIntent($codec) ?? RunPayloadProtection::commandIntent(
                $version,
                $protectedRun->namespace,
                $codec,
                'signal_input',
                $intent,
            );
            // Rejections retain bounded field diagnostics and an authenticated
            // intent receipt. No rejected business arguments are persisted.
            $validationErrors = $validationErrors === [] ? [] : [
                'arguments' => ['Invalid protected signal arguments.'],
            ];

            return [
                'intent_digest' => $authenticated['digest'],
                'payload_codec' => $codec,
                'payload' => $protectedPayload,
                'context' => array_replace(
                    ($protectedIntake?->context ?? $this->resolvedCommandContext())
                        ->attributes()['context'],
                    [
                        'signal_name' => $name,
                        'protected_signal' => [
                            'version' => $version,
                            'name' => $name,
                            'intent_key_id' => $authenticated['key_id'],
                            'validation_errors' => $validationErrors,
                            'diagnostics' => array_intersect_key($extraPayload, array_flip([
                                'structural_limit_kind', 'structural_limit_value', 'structural_limit_configured', 'message',
                            ])),
                        ],
                    ],
                ),
            ];
        }

        return [
            'intent_digest' => $intent,
            'payload_codec' => $codec,
            'payload' => Serializer::serializeWithCodec($codec, array_merge([
                'name' => $name,
                'arguments' => $arguments,
                'validation_errors' => $validationErrors,
            ], $extraPayload)),
        ];
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function rejectStartCommand(
        WorkflowInstance $instance,
        array $arguments,
        string $reason,
        string $message,
        ?int $protectionVersion,
    ): WorkflowCommand {
        /** @var WorkflowCommand $command */
        $codec = CodecRegistry::defaultCodec();
        $command = WorkflowCommand::record($instance, null, $this->commandAttributesForContext(
            $this->startPayloadContext(null, $protectionVersion),
            [
                'command_type' => CommandType::Start->value,
                'target_scope' => 'instance',
                'status' => CommandStatus::Rejected->value,
                'outcome' => $this->rejectionOutcome($reason),
                'payload_codec' => $codec,
                'payload' => RunPayloadProtection::seal(
                    $protectionVersion,
                    $instance->namespace,
                    $codec,
                    'workflow_input',
                    [
                        'arguments' => $arguments,
                        'reason' => $reason,
                        'message' => $message,
                    ],
                ),
                'rejection_reason' => $reason,
                'rejected_at' => now(),
            ]
        ));

        return $command;
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @param array<string, list<string>> $validationErrors
     * @return array<string, mixed>
     */
    private function updateCommandPayloadAttributes(
        string $method,
        array $arguments,
        array $validationErrors = [],
        array $extraPayload = [],
        ?WorkflowRun $protectedRun = null,
        ?string $intent = null,
    ): array {
        $version = RunPayloadProtection::version($protectedRun);
        if ($version !== null) {
            $codec = $protectedRun->payload_codec ?? CodecRegistry::defaultCodec();
            $authenticated = RunPayloadProtection::commandIntent(
                $version,
                $protectedRun->namespace,
                $codec,
                'update_input',
                $intent ?? $this->updateIntentDigestFromArguments($method, $arguments),
            );

            return [
                'payload_codec' => $codec,
                'payload' => null,
                'intent_digest' => $authenticated['digest'],
                'context' => array_replace($this->resolvedCommandContext()->attributes()['context'], [
                    'protected_update' => [
                        'version' => $version,
                        'name' => $method,
                        'intent_key_id' => $authenticated['key_id'],
                        'validation_errors' => $validationErrors === [] ? [] : [
                            'arguments' => ['Invalid protected update arguments.'],
                        ],
                    ],
                ]),
            ];
        }

        return [
            ...($intent === null ? [] : [
                'intent_digest' => $intent,
            ]),
            'payload_codec' => CodecRegistry::defaultCodec(),
            'payload' => Serializer::serializeWithCodec(CodecRegistry::defaultCodec(), array_merge([
                'name' => $method,
                'arguments' => $arguments,
                'validation_errors' => $validationErrors,
            ], $extraPayload)),
        ];
    }

    private function updateLimitAttributes(
        string $name,
        string $codec,
        StructuralLimitExceededException $error,
        array $attributes,
    ): array {
        if (isset($attributes['context']['protected_update'])) {
            $attributes['context']['protected_update']['diagnostics'] = [
                'structural_limit_kind' => $error->limitKind->value,
                'structural_limit_value' => $error->currentValue,
                'structural_limit_configured' => $error->configuredLimit,
            ];
            $attributes['context']['protected_update']['validation_errors'] = [
                'arguments' => [$error->getMessage()],
            ];

            return $attributes;
        }

        return array_merge($this->structuralLimitExceededCommandPayloadAttributes($name, $codec, $error), [
            'intent_digest' => $attributes['intent_digest'] ?? null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function structuralLimitExceededCommandPayloadAttributes(
        string $name,
        string $codec,
        StructuralLimitExceededException $exception,
    ): array {
        return [
            'payload_codec' => $codec,
            'payload' => Serializer::serializeWithCodec($codec, [
                'name' => $name,
                'arguments' => [],
                'validation_errors' => [
                    'arguments' => [$exception->getMessage()],
                ],
                'structural_limit_kind' => $exception->limitKind->value,
                'structural_limit_value' => $exception->currentValue,
                'structural_limit_configured' => $exception->configuredLimit,
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function archiveCommandPayloadAttributes(?string $reason, array $attributes = []): array
    {
        return array_merge([
            'payload_codec' => CodecRegistry::defaultCodec(),
            'payload' => Serializer::serializeWithCodec(CodecRegistry::defaultCodec(), [
                'reason' => $reason,
            ]),
        ], $attributes);
    }

    /**
     * @return array{name: string, method: string}
     */
    private function resolveUpdateTargetForRun(WorkflowRun $run, string $target): array
    {
        try {
            $workflowClass = TypeRegistry::resolveWorkflowClass($run->workflow_class, $run->workflow_type);
        } catch (LogicException) {
            return [
                'name' => $target,
                'method' => $target,
            ];
        }

        return WorkflowDefinition::resolveUpdateTarget($workflowClass, $target) ?? [
            'name' => $target,
            'method' => $target,
        ];
    }

    /**
     * @return array{name: string, method: string}|null
     */
    private function resolveQueryTargetForRun(WorkflowRun $run, string $target): ?array
    {
        return WorkflowQueryContract::resolveTargetForRun($run, $target);
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @return array{arguments: list<mixed>, validation_errors: array<string, list<string>>}
     */
    private function validatedSignalArgumentsForRun(WorkflowRun $run, string $signalName, array $arguments): array
    {
        if (array_is_list($arguments)) {
            $normalized = array_values($arguments);
            $contract = RunCommandContract::signalContract($run, $signalName);

            if ($contract === null) {
                try {
                    $workflowClass = TypeRegistry::resolveWorkflowClass($run->workflow_class, $run->workflow_type);
                } catch (LogicException) {
                    return [
                        'arguments' => $normalized,
                        'validation_errors' => [],
                    ];
                }

                $contract = WorkflowDefinition::signalContract($workflowClass, $signalName);
            }

            return $contract === null
                ? [
                    'arguments' => $normalized,
                    'validation_errors' => [],
                ]
                : $this->normalizePositionalCommandArguments($contract, $arguments, 'signal');
        }

        $contract = RunCommandContract::signalContract($run, $signalName);

        if ($contract !== null) {
            return $this->normalizeNamedCommandArguments($contract, $arguments);
        }

        try {
            $workflowClass = TypeRegistry::resolveWorkflowClass($run->workflow_class, $run->workflow_type);
        } catch (LogicException) {
            return [
                'arguments' => [],
                'validation_errors' => [
                    'arguments' => ['Named arguments require a durable or loadable workflow signal contract.'],
                ],
            ];
        }

        $contract = WorkflowDefinition::signalContract($workflowClass, $signalName);

        return $contract === null
            ? [
                'arguments' => [$arguments],
                'validation_errors' => [],
            ]
            : $this->normalizeNamedCommandArguments($contract, $arguments);
    }

    /**
     * @return array{
     *     allowed: bool,
     *     payload?: array<string, mixed>,
     *     message?: string
     * }
     */
    private function signalAdmissionForRun(WorkflowRun $run, string $signalName): array
    {
        $contract = RunCommandContract::forRun($run);
        $diagnostics = $this->signalContractDiagnostics($contract);

        if ($signalName === self::MESSAGE_STREAM_RUNTIME_SIGNAL) {
            return [
                'allowed' => false,
                'payload' => [
                    ...$diagnostics,
                    'signal_admission' => 'runtime_reserved_signal',
                    'reason' => 'unknown_signal',
                    'message' => 'This signal name is reserved for runtime-owned message-stream delivery.',
                ],
                'message' => 'This signal name is reserved for runtime-owned message-stream delivery.',
            ];
        }

        if (in_array($signalName, $contract['signals'], true)) {
            return [
                'allowed' => true,
                'payload' => [
                    ...$diagnostics,
                    'signal_admission' => 'declared_signal',
                ],
            ];
        }

        if (($contract['source'] ?? null) !== RunCommandContract::SOURCE_DURABLE_HISTORY) {
            try {
                $workflowClass = TypeRegistry::resolveWorkflowClass($run->workflow_class, $run->workflow_type);
            } catch (LogicException) {
                return [
                    'allowed' => true,
                    'payload' => [
                        ...$diagnostics,
                        'signal_admission' => 'external_contract_unavailable',
                    ],
                ];
            }

            if (WorkflowDefinition::hasSignal($workflowClass, $signalName)) {
                return [
                    'allowed' => true,
                    'payload' => [
                        ...$diagnostics,
                        'signal_admission' => 'loadable_workflow_class',
                    ],
                ];
            }

            $diagnostics = [
                ...$diagnostics,
                'signal_admission' => 'handler_not_declared_in_loadable_class',
            ];
            $message = $this->unknownSignalMessage($run, $signalName, $diagnostics);

            return [
                'allowed' => false,
                'payload' => [
                    ...$diagnostics,
                    'reason' => 'unknown_signal',
                    'message' => $message,
                ],
                'message' => $message,
            ];
        }

        $diagnostics = [
            ...$diagnostics,
            'signal_admission' => 'handler_not_declared',
        ];
        $message = $this->unknownSignalMessage($run, $signalName, $diagnostics);

        return [
            'allowed' => false,
            'payload' => [
                ...$diagnostics,
                'reason' => 'unknown_signal',
                'message' => $message,
            ],
            'message' => $message,
        ];
    }

    /**
     * @param array<string, mixed> $contract
     * @return array{
     *     command_contract_source: string|null,
     *     command_contract_backfill_needed: bool,
     *     command_contract_backfill_available: bool,
     *     declared_signals: list<string>
     * }
     */
    private function signalContractDiagnostics(array $contract): array
    {
        $signals = $contract['signals'] ?? [];

        return [
            'command_contract_source' => is_string($contract['source'] ?? null)
                ? $contract['source']
                : null,
            'command_contract_backfill_needed' => ($contract['backfill_needed'] ?? false) === true,
            'command_contract_backfill_available' => ($contract['backfill_available'] ?? false) === true,
            'declared_signals' => is_array($signals)
                ? array_values(
                    array_filter($signals, static fn (mixed $signal): bool => is_string($signal) && $signal !== '')
                )
                : [],
        ];
    }

    /**
     * @param array<string, mixed> $diagnostics
     */
    private function unknownSignalMessage(WorkflowRun $run, string $signalName, array $diagnostics): string
    {
        $declaredSignals = $diagnostics['declared_signals'] ?? [];
        $declaredSummary = is_array($declaredSignals) && $declaredSignals !== []
            ? implode(', ', $declaredSignals)
            : 'none';
        $contractSource = is_string($diagnostics['command_contract_source'] ?? null)
            ? $diagnostics['command_contract_source']
            : RunCommandContract::SOURCE_UNAVAILABLE;
        $admission = is_string($diagnostics['signal_admission'] ?? null)
            ? $diagnostics['signal_admission']
            : 'handler_not_declared';

        $detail = $admission === 'handler_not_declared'
            ? 'the durable command contract does not declare that handler'
            : 'the server did not receive durable signal declarations and the loadable workflow class does not declare that handler';

        return sprintf(
            'Workflow signal [%s] is unknown for workflow type [%s]: %s. Command contract source [%s], declared signals [%s].',
            $signalName,
            $run->workflow_type,
            $detail,
            $contractSource,
            $declaredSummary,
        );
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @return array{arguments: list<mixed>, validation_errors: array<string, list<string>>}
     */
    private function validatedSignalArgumentsForWorkflow(
        string $workflowClass,
        string $signalName,
        array $arguments,
    ): array {
        $contract = WorkflowDefinition::signalContract($workflowClass, $signalName);

        if ($contract === null) {
            return array_is_list($arguments)
                ? [
                    'arguments' => array_values($arguments),
                    'validation_errors' => [],
                ]
                : [
                    'arguments' => [$arguments],
                    'validation_errors' => [],
                ];
        }

        return array_is_list($arguments)
            ? $this->normalizePositionalCommandArguments($contract, $arguments, 'signal')
            : $this->normalizeNamedCommandArguments($contract, $arguments);
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @return array{arguments: list<mixed>, validation_errors: array<string, list<string>>}
     */
    private function validatedQueryArgumentsForRun(WorkflowRun $run, string $queryName, array $arguments): array
    {
        return WorkflowQueryContract::validatedArgumentsForRun($run, $queryName, $arguments);
    }

    /**
     * @param array<int|string, mixed> $arguments
     * @return array{arguments: list<mixed>, validation_errors: array<string, list<string>>}
     */
    private function validatedUpdateArgumentsForRun(WorkflowRun $run, string $updateName, array $arguments): array
    {
        if (array_is_list($arguments)) {
            $normalized = array_values($arguments);
        } else {
            $normalized = [];
        }

        $contract = RunCommandContract::updateContract($run, $updateName);

        if ($contract === null) {
            try {
                $workflowClass = TypeRegistry::resolveWorkflowClass($run->workflow_class, $run->workflow_type);
            } catch (LogicException) {
                return array_is_list($arguments)
                    ? [
                        'arguments' => $normalized,
                        'validation_errors' => [],
                    ]
                    : [
                        'arguments' => [],
                        'validation_errors' => [
                            'arguments' => ['Named arguments require a durable or loadable workflow update contract.'],
                        ],
                    ];
            }

            $contract = WorkflowDefinition::updateContract($workflowClass, $updateName);
        }

        if ($contract === null) {
            return array_is_list($arguments)
                ? [
                    'arguments' => $normalized,
                    'validation_errors' => [],
                ]
                : [
                    'arguments' => [],
                    'validation_errors' => [
                        'arguments' => ['Named arguments require a durable or loadable workflow update contract.'],
                    ],
                ];
        }

        return array_is_list($arguments)
            ? $this->normalizePositionalCommandArguments($contract, $arguments, 'update')
            : $this->normalizeNamedCommandArguments($contract, $arguments);
    }

    /**
     * @param array{name: string, parameters: list<array<string, mixed>>} $contract
     * @param array<int, mixed> $arguments
     * @return array{arguments: list<mixed>, validation_errors: array<string, list<string>>}
     */
    private function normalizePositionalCommandArguments(array $contract, array $arguments, string $commandType): array
    {
        $normalized = [];
        $errors = [];
        $providedCount = count($arguments);
        $consumed = 0;

        foreach ($contract['parameters'] as $parameter) {
            if (($parameter['variadic'] ?? false) === true) {
                while ($consumed < $providedCount) {
                    $normalized[] = $arguments[$consumed];
                    $this->appendParameterValidationErrors($errors, $parameter, $arguments[$consumed]);
                    $consumed++;
                }

                continue;
            }

            if ($consumed < $providedCount) {
                $normalized[] = $arguments[$consumed];
                $this->appendParameterValidationErrors($errors, $parameter, $arguments[$consumed]);
                $consumed++;

                continue;
            }

            if (($parameter['default_available'] ?? false) === true) {
                $normalized[] = $parameter['default'] ?? null;

                continue;
            }

            if (($parameter['required'] ?? false) === true) {
                $errors[$parameter['name']][] = sprintf('The %s argument is required.', $parameter['name']);
            }
        }

        if ($consumed < $providedCount) {
            $errors['arguments'][] = sprintf(
                'Too many arguments were provided for %s [%s].',
                $commandType,
                $contract['name'],
            );
        }

        return [
            'arguments' => $normalized,
            'validation_errors' => $errors,
        ];
    }

    /**
     * @param array{name: string, parameters: list<array<string, mixed>>} $contract
     * @param array<string, mixed> $arguments
     * @return array{arguments: list<mixed>, validation_errors: array<string, list<string>>}
     */
    private function normalizeNamedCommandArguments(array $contract, array $arguments): array
    {
        $normalized = [];
        $errors = [];
        $knownParameters = [];

        foreach ($contract['parameters'] as $parameter) {
            $name = $parameter['name'];
            $knownParameters[] = $name;

            if (($parameter['variadic'] ?? false) === true) {
                if (! array_key_exists($name, $arguments)) {
                    continue;
                }

                $values = $arguments[$name];

                if (is_array($values)) {
                    foreach (array_values($values) as $value) {
                        $normalized[] = $value;
                        $this->appendParameterValidationErrors($errors, $parameter, $value);
                    }
                } else {
                    $normalized[] = $values;
                    $this->appendParameterValidationErrors($errors, $parameter, $values);
                }

                continue;
            }

            if (array_key_exists($name, $arguments)) {
                $normalized[] = $arguments[$name];
                $this->appendParameterValidationErrors($errors, $parameter, $arguments[$name]);

                continue;
            }

            if (($parameter['default_available'] ?? false) === true) {
                $normalized[] = $parameter['default'] ?? null;

                continue;
            }

            if (($parameter['required'] ?? false) === true) {
                $errors[$name][] = sprintf('The %s argument is required.', $name);
            }
        }

        foreach (array_keys($arguments) as $name) {
            if (in_array($name, $knownParameters, true)) {
                continue;
            }

            $errors[(string) $name][] = sprintf('Unknown argument [%s].', (string) $name);
        }

        return [
            'arguments' => $normalized,
            'validation_errors' => $errors,
        ];
    }

    /**
     * @param array<string, list<string>> $errors
     * @param array<string, mixed> $parameter
     */
    private function appendParameterValidationErrors(array &$errors, array $parameter, mixed $value): void
    {
        $name = is_string($parameter['name'] ?? null)
            ? $parameter['name']
            : 'argument';

        foreach ($this->validationErrorsForParameterValue($parameter, $value) as $message) {
            $errors[$name][] = $message;
        }
    }

    /**
     * @param array<string, mixed> $parameter
     * @return list<string>
     */
    private function validationErrorsForParameterValue(array $parameter, mixed $value): array
    {
        $name = is_string($parameter['name'] ?? null)
            ? $parameter['name']
            : 'argument';

        if ($value === null) {
            return $this->parameterAllowsNull($parameter)
                ? []
                : [sprintf('The %s argument cannot be null.', $name)];
        }

        $type = is_string($parameter['type'] ?? null)
            ? trim($parameter['type'])
            : null;

        if ($type === null || $type === '' || $type === 'mixed') {
            return [];
        }

        if ($this->valueMatchesDeclaredType($value, $type)) {
            return [];
        }

        return [sprintf('The %s argument must be of type %s.', $name, $type)];
    }

    /**
     * @param array<string, mixed> $parameter
     */
    private function parameterAllowsNull(array $parameter): bool
    {
        if (is_bool($parameter['allows_null'] ?? null)) {
            return $parameter['allows_null'];
        }

        $type = is_string($parameter['type'] ?? null)
            ? trim($parameter['type'])
            : null;

        if ($type === null || $type === '') {
            return true;
        }

        return str_starts_with($type, '?')
            || in_array('null', $this->splitDeclaredType($type, '|'), true);
    }

    private function valueMatchesDeclaredType(mixed $value, string $type): bool
    {
        $type = trim($type);

        if ($type === '' || $type === 'mixed') {
            return true;
        }

        if (str_starts_with($type, '?')) {
            return $value === null || $this->valueMatchesDeclaredType($value, substr($type, 1));
        }

        $unionTypes = $this->splitDeclaredType($type, '|');

        if (count($unionTypes) > 1) {
            foreach ($unionTypes as $unionType) {
                if ($this->valueMatchesDeclaredType($value, $unionType)) {
                    return true;
                }
            }

            return false;
        }

        $intersectionTypes = $this->splitDeclaredType($type, '&');

        if (count($intersectionTypes) > 1) {
            foreach ($intersectionTypes as $intersectionType) {
                if (! $this->valueMatchesDeclaredType($value, $intersectionType)) {
                    return false;
                }
            }

            return true;
        }

        $type = trim($type, "() \t\n\r\0\x0B");

        return match ($type) {
            'int' => is_int($value),
            'float' => is_float($value) || is_int($value),
            'string' => is_string($value),
            'bool' => is_bool($value),
            'array' => is_array($value),
            'object' => is_object($value),
            'callable' => is_callable($value),
            'iterable' => is_iterable($value),
            'scalar' => is_scalar($value),
            'true' => $value === true,
            'false' => $value === false,
            'null' => $value === null,
            'mixed' => true,
            'never', 'void' => false,
            'self', 'static', 'parent' => is_object($value),
            default => is_object($value)
                && (
                    ! class_exists($type)
                    && ! interface_exists($type)
                    && ! enum_exists($type)
                    || $value instanceof $type
                ),
        };
    }

    /**
     * @return list<string>
     */
    private function splitDeclaredType(string $type, string $delimiter): array
    {
        $parts = [];
        $current = '';
        $depth = 0;

        for ($index = 0, $length = strlen($type); $index < $length; $index++) {
            $character = $type[$index];

            if ($character === '(') {
                $depth++;
            } elseif ($character === ')' && $depth > 0) {
                $depth--;
            }

            if ($character === $delimiter && $depth === 0) {
                $parts[] = trim($current);
                $current = '';

                continue;
            }

            $current .= $character;
        }

        $parts[] = trim($current);

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function commandAttributesForContext(CommandContext $commandContext, array $attributes): array
    {
        return array_merge($commandContext->attributes(), $attributes);
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function commandAttributes(array $attributes): array
    {
        return array_merge($this->resolvedCommandContext()->attributes(), $attributes);
    }

    private static function storageTransactionAttempts(): int
    {
        return max(1, (int) config('workflows.storage.transaction_attempts', 5));
    }

    private static function mysqlCommandTransactionAttempts(): ?int
    {
        $connection = ConfiguredV2Models::connection();
        if ($connection->getDriverName() !== 'mysql' || $connection->transactionLevel() !== 0) {
            return null;
        }

        return self::storageTransactionAttempts();
    }

    private function signalWithStartCommandContext(string $intakeGroupId): CommandContext
    {
        return $this->resolvedCommandContext()
            ->withIntake('signal_with_start', $intakeGroupId);
    }

    private function currentRunForInstance(
        WorkflowInstance $instance,
        bool $lockForUpdate = false,
    ): ?WorkflowRun {
        $run = CurrentRunResolver::forInstance($instance, lockForUpdate: $lockForUpdate);

        if ($lockForUpdate) {
            CurrentRunResolver::syncPointer($instance, $run);
        }

        return $run;
    }

    private function resolvedCommandContext(): CommandContext
    {
        return $this->commandContext ?? CommandContext::phpApi();
    }

    private function hasOpenWorkflowTask(string $runId): bool
    {
        return self::taskQuery()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->exists();
    }

    private function runIsActive(WorkflowRun $run): bool
    {
        return in_array($run->status, [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting], true);
    }

    private function readyWorkflowTaskForDispatch(string $runId): ?WorkflowTask
    {
        /** @var WorkflowTask|null $task */
        $task = self::taskQuery()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->orderBy('available_at')
            ->orderBy('created_at')
            ->lockForUpdate()
            ->first();

        return $task;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mergeWorkflowTaskPayload(WorkflowTask $task, array $payload): WorkflowTask
    {
        $existing = is_array($task->payload) ? $task->payload : [];
        $existingWaitKind = is_string($existing['workflow_wait_kind'] ?? null)
            ? $existing['workflow_wait_kind']
            : null;
        $newWaitKind = is_string($payload['workflow_wait_kind'] ?? null)
            ? $payload['workflow_wait_kind']
            : null;

        if (
            $existingWaitKind !== null
            && $newWaitKind !== null
            && $existingWaitKind !== $newWaitKind
        ) {
            return $task;
        }

        $task->forceFill([
            'payload' => array_filter(
                array_merge($existing, $payload),
                static fn (mixed $value): bool => $value !== null,
            ),
        ])->save();

        return $task->fresh() ?? $task;
    }

    private function loadLockedRunRelations(WorkflowRun $run, WorkflowInstance $instance): void
    {
        $run->setRelation('instance', $instance);
        $run->setRelation(
            'tasks',
            self::taskQuery()
                ->where('workflow_run_id', $run->id)
                ->orderBy('available_at')
                ->lockForUpdate()
                ->get()
        );
        $run->setRelation(
            'activityExecutions',
            ActivityExecution::query()
                ->where('workflow_run_id', $run->id)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get()
        );
        $run->setRelation(
            'timers',
            WorkflowTimer::query()
                ->where('workflow_run_id', $run->id)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get()
        );
        $run->setRelation(
            'failures',
            WorkflowFailure::query()
                ->where('workflow_run_id', $run->id)
                ->latest('created_at')
                ->lockForUpdate()
                ->get()
        );
        $run->setRelation(
            'commands',
            WorkflowCommand::query()
                ->where('workflow_run_id', $run->id)
                ->orderBy('command_sequence')
                ->oldest('created_at')
                ->oldest('id')
                ->lockForUpdate()
                ->get()
        );
        $run->setRelation(
            'historyEvents',
            WorkflowHistoryEvent::query()
                ->where('workflow_run_id', $run->id)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get()
        );
        $run->setRelation(
            'childLinks',
            \Workflow\V2\Models\WorkflowLink::query()
                ->where('parent_workflow_run_id', $run->id)
                ->oldest('created_at')
                ->lockForUpdate()
                ->get()
        );
    }

    private function signalWaitIdForAcceptedCommand(WorkflowRun $run, string $name, string $commandId): string
    {
        $hasEarlierPendingSignal = $run->commands->contains(
            static fn (WorkflowCommand $command): bool => $command->command_type === CommandType::Signal
                && $command->status === CommandStatus::Accepted
                && $command->applied_at === null
                && $command->id !== $commandId
                && $command->targetName() === $name
        );

        if ($hasEarlierPendingSignal) {
            return SignalWaits::bufferedWaitIdForCommandId($commandId);
        }

        return SignalWaits::openWaitIdForName($run, $name)
            ?? SignalWaits::bufferedWaitIdForCommandId($commandId);
    }

    private function commandTargetScope(): string
    {
        return $this->runTargeted ? 'run' : 'instance';
    }

    /**
     * @return list<WorkflowTask>
     */
    private function createParentResumeTasks(WorkflowRun $childRun, ?string $closedParentId = null): array
    {
        $tasks = [];

        $parentLinks = \Workflow\V2\Models\WorkflowLink::query()
            ->where('child_workflow_run_id', $childRun->id)
            ->where('link_type', 'child_workflow')
            ->lockForUpdate()
            ->get();

        /** @var array<string, array{parent_workflow_instance_id: string, parent_workflow_run_id: string, parent_sequence: int|null, child_call_id?: string|null}> $parentReferences */
        $parentReferences = [];

        foreach ($parentLinks as $parentLink) {
            if (! is_string($parentLink->parent_workflow_run_id) || $parentLink->parent_workflow_run_id === '') {
                continue;
            }

            $parentReferences[$parentLink->parent_workflow_run_id] = [
                'parent_workflow_instance_id' => $parentLink->parent_workflow_instance_id,
                'parent_workflow_run_id' => $parentLink->parent_workflow_run_id,
                'parent_sequence' => is_int($parentLink->sequence)
                    ? $parentLink->sequence
                    : ($parentReferences[$parentLink->parent_workflow_run_id]['parent_sequence'] ?? null),
            ];
        }

        if ($parentReferences === [] && ! \Workflow\V2\Support\ImportedLineageReferences::imported($childRun)) {
            $parentReference = ChildRunHistory::parentReferenceForRun($childRun);

            if ($parentReference !== null) {
                $parentReferences[$parentReference['parent_workflow_run_id']] = $parentReference;
            }
        }

        foreach ($parentReferences as $parentReference) {
            if ($parentReference['parent_workflow_run_id'] === $closedParentId) {
                continue;
            }

            /** @var WorkflowRun|null $parentRun */
            $parentRun = self::runQuery()
                ->where('namespace', $childRun->namespace)
                ->lockForUpdate()
                ->find($parentReference['parent_workflow_run_id']);

            if ($parentRun === null || $parentRun->workflow_instance_id !== $parentReference['parent_workflow_instance_id']
                || ! \Workflow\V2\Support\ImportedLineageReferences::allowsChild(
                    $parentRun,
                    $childRun,
                    $parentReference['parent_sequence'],
                    $parentReference['child_call_id'] ?? null,
                    true
                )
                || in_array($parentRun->status, [
                    RunStatus::Completed,
                    RunStatus::Failed,
                    RunStatus::Cancelled,
                    RunStatus::Terminated,
                ], true)) {
                continue;
            }

            /** @var WorkflowInstance|null $parentInstance */
            $parentInstance = self::instanceQuery()
                ->lockForUpdate()
                ->find($parentRun->workflow_instance_id);

            if ($parentInstance instanceof WorkflowInstance) {
                $this->loadLockedRunRelations($parentRun, $parentInstance);
            }

            $taskPayload = [];

            if (is_int($parentReference['parent_sequence'])) {
                $resolutionEvent = $this->recordParentChildResolution(
                    $parentRun,
                    $parentReference['parent_sequence'],
                    $childRun,
                );
                $taskPayload = WorkflowTaskPayload::forChildResolution($resolutionEvent);
                $parallelMetadataPath = ParallelChildGroup::metadataPathForSequence(
                    $parentRun,
                    $parentReference['parent_sequence']
                );
                $childStatus = ChildRunHistory::resolvedStatus($resolutionEvent, $childRun);

                if (
                    $parallelMetadataPath !== []
                    && $childStatus instanceof RunStatus
                    && ! ParallelChildGroup::shouldWakeParentOnChildClosure(
                        $parentRun,
                        $parallelMetadataPath,
                        $childStatus,
                        lockHistoryForUpdate: true,
                    )
                ) {
                    self::projectRun($parentRun, self::PROJECTION_RUN_RELATIONS_WITH_CHILDREN);

                    continue;
                }
            }

            $hasOpenWorkflowTask = self::taskQuery()
                ->where('workflow_run_id', $parentRun->id)
                ->where('task_type', TaskType::Workflow->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->exists();

            if ($hasOpenWorkflowTask) {
                continue;
            }

            /** @var WorkflowTask $task */
            $task = self::taskQuery()->create([
                'workflow_run_id' => $parentRun->id,
                'namespace' => $parentRun->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => $taskPayload,
                'connection' => $parentRun->connection,
                'queue' => $parentRun->queue,
                'compatibility' => $parentRun->compatibility,
            ]);

            self::projectRun($parentRun, self::PROJECTION_RUN_RELATIONS_WITH_CHILDREN);

            $tasks[] = $task;
        }

        return $tasks;
    }

    private function recordParentChildResolution(
        WorkflowRun $parentRun,
        int $sequence,
        WorkflowRun $childRun,
    ): WorkflowHistoryEvent {
        $childRun->unsetRelation('historyEvents');
        $childRun->unsetRelation('failures');
        $childRun->load(['historyEvents', 'failures']);

        $link = ChildRunHistory::latestLinkForSequence($parentRun, $sequence);
        $eventType = match (ChildRunHistory::resolvedStatus(null, $childRun)) {
            RunStatus::Completed => HistoryEventType::ChildRunCompleted,
            RunStatus::Cancelled => HistoryEventType::ChildRunCancelled,
            RunStatus::Terminated => HistoryEventType::ChildRunTerminated,
            default => HistoryEventType::ChildRunFailed,
        };

        ChildRunHistory::markChildCallResolved($parentRun, $sequence, $childRun);

        /** @var WorkflowHistoryEvent|null $alreadyRecorded */
        $alreadyRecorded = $parentRun->historyEvents->first(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === $eventType
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['child_workflow_run_id'] ?? null) === $childRun->id
        );

        if ($alreadyRecorded instanceof WorkflowHistoryEvent) {
            return $alreadyRecorded;
        }

        $childTerminalEvent = $childRun->historyEvents
            ->filter(
                static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, [
                    HistoryEventType::WorkflowCompleted,
                    HistoryEventType::WorkflowFailed,
                    HistoryEventType::WorkflowCancelled,
                    HistoryEventType::WorkflowTerminated,
                ], true)
            )
            ->sortByDesc('sequence')
            ->first();
        $failure = ChildRunHistory::terminalFailureForRun($childRun);
        $parallelMetadataPath = ChildRunHistory::parallelGroupPathForSequence($parentRun, $sequence);
        $parallelMetadata = ParallelChildGroup::payloadForPath($parallelMetadataPath);
        $childOutput = $childTerminalEvent?->event_type === HistoryEventType::WorkflowCompleted
            ? $childTerminalEvent->payload['output'] ?? $childRun->output
            : null;
        $terminalOutputCodec = is_string($childTerminalEvent?->payload['payload_codec'] ?? null)
            && $childTerminalEvent->payload['payload_codec'] !== ''
                ? $childTerminalEvent->payload['payload_codec']
                : null;
        $childOutputCodec = $childOutput !== null
            ? $terminalOutputCodec ?? $childRun->outputPayloadCodec()
            : null;

        return WorkflowHistoryEvent::record($parentRun, $eventType, array_filter([
            'sequence' => $sequence,
            'workflow_link_id' => $link?->id,
            'child_call_id' => ChildRunHistory::childCallIdForSequence($parentRun, $sequence),
            'child_workflow_instance_id' => $childRun->workflow_instance_id,
            'child_workflow_run_id' => $childRun->id,
            'child_workflow_class' => $childRun->workflow_class,
            'child_workflow_type' => $childRun->workflow_type,
            'child_run_number' => $childRun->run_number,
            'child_status' => $childRun->status->value,
            'closed_reason' => $childRun->closed_reason,
            'closed_at' => $childRun->closed_at?->toJSON(),
            'output' => $childOutput,
            'result' => $childOutput,
            'payload_codec' => $childOutputCodec,
            'failure_id' => $failure?->id,
            'failure_category' => match ($eventType) {
                HistoryEventType::ChildRunFailed => $failure?->failure_category ?? FailureCategory::ChildWorkflow->value,
                HistoryEventType::ChildRunCancelled => $failure?->failure_category ?? FailureCategory::Cancelled->value,
                HistoryEventType::ChildRunTerminated => $failure?->failure_category ?? FailureCategory::Terminated->value,
                default => null,
            },
            'exception' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['exception'] ?? null
                : null,
            'exception_type' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['exception_type'] ?? null
                : null,
            'exception_class' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['exception_class'] ?? $failure?->exception_class
                : $failure?->exception_class,
            'message' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['message'] ?? $failure?->message
                : $failure?->message,
            'code' => $childTerminalEvent?->event_type === HistoryEventType::WorkflowFailed
                ? $childTerminalEvent->payload['code'] ?? null
                : null,
            ...($parallelMetadata ?? []),
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * @param class-string<Workflow> $workflow
     * @return array{WorkflowInstance, bool}
     */
    private static function reserveCallerSuppliedInstance(
        string $workflow,
        string $workflowType,
        string $instanceId,
        ?string $namespace,
    ): array {
        $now = now();

        $inserted = self::instanceQuery()->insertOrIgnore([
            'id' => $instanceId,
            'workflow_class' => $workflow,
            'workflow_type' => $workflowType,
            'namespace' => $namespace,
            'reserved_at' => $now,
            'run_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $instanceQuery = self::instanceQuery();
        $reservationNeedsCurrentRead = $inserted === 0
            && $instanceQuery->getModel()
                ->getConnection()
                ->transactionLevel() > 0;

        if ($reservationNeedsCurrentRead) {
            $instanceQuery->lockForUpdate();
        }

        /** @var WorkflowInstance $instance */
        $instance = $instanceQuery->findOrFail($instanceId);

        \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertOrdinaryStartAllowed($instance);

        if ($instance->workflow_type !== $workflowType) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] is reserved for durable type [%s] and cannot be reused for [%s].',
                $instanceId,
                $instance->workflow_type,
                $workflowType,
            ));
        }

        if ($instance->namespace !== $namespace) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot be reused with a different namespace.',
                $instanceId,
            ));
        }

        if ($instance->workflow_class !== $workflow) {
            $instance->forceFill([
                'workflow_class' => $workflow,
            ])->save();
        }

        return [$instance, $reservationNeedsCurrentRead];
    }

    private static function instanceQuery()
    {
        return ConfiguredV2Models::query('instance_model', WorkflowInstance::class);
    }

    private static function runQuery()
    {
        return ConfiguredV2Models::query('run_model', WorkflowRun::class);
    }

    private static function taskQuery()
    {
        return ConfiguredV2Models::query('task_model', WorkflowTask::class);
    }

    /**
     * Hydrate the relations the projection needs and dispatch into the
     * {@see HistoryProjectionRole} contract. Every projection emitted by
     * WorkflowStub flows through this helper so the role contract is the
     * single entry point — no call site reaches into `RunSummaryProjector`
     * directly, and the relation-hydration shape lives in one place rather
     * than at each call site.
     *
     * @param list<string> $with
     */
    private static function projectRun(WorkflowRun $run, array $with = []): WorkflowRunSummary
    {
        if ($with !== [] && $run::class === WorkflowRun::class) {
            // Fetch the root before discarding its old relation cache. A missing
            // row keeps the complete fallback graph; an existing row loads its
            // fresh relations only after the previous inventory is released.
            $fresh = $run->fresh();
            if ($fresh !== null) {
                foreach ($with as $relation) {
                    $run->unsetRelation(explode('.', $relation, 2)[0]);
                }
                $run = $fresh->load($with);
            }
        } elseif ($with !== []) {
            // Configured models keep their fresh() override and hydration hooks.
            $run = $run->fresh($with) ?? $run;
        }

        return self::historyProjectionRole()->projectRun($run);
    }

    private static function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = App::make(HistoryProjectionRole::class);

        return $role;
    }

    /**
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>|null
     */
    private static function visibilityMetadataPayload(?array $values): ?array
    {
        return is_array($values) && $values !== [] ? $values : null;
    }

    /**
     * @param array<string, mixed>|null $memo
     * @param array<string, scalar|list<string>|null>|null $searchAttributes
     */
    private function seedTypedVisibilityMetadata(WorkflowRun $run, ?array $memo, ?array $searchAttributes): void
    {
        // Start gets the memo and search attribute limits upserts get (#853).
        StructuralLimits::guardStartMetadata($memo, $searchAttributes);

        if (is_array($memo) && $memo !== []) {
            app(MemoUpsertService::class)->upsert($run, new UpsertMemosCall($memo), 0);
            $run->unsetRelation('memos');
        }

        if (is_array($searchAttributes) && $searchAttributes !== []) {
            app(SearchAttributeUpsertService::class)->upsert(
                $run,
                new UpsertSearchAttributesCall($searchAttributes),
                0,
            );
            $run->unsetRelation('searchAttributes');
        }
    }
}
