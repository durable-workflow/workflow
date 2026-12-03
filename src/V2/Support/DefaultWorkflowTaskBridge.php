<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;
use Throwable;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\Serializer;
use Workflow\V2\Contracts\CancellationScopeAdmission;
use Workflow\V2\Contracts\CooperativeWorkflowTaskBridge;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Contracts\LeaseAwareWorkflowTaskBridge;
use Workflow\V2\Contracts\PreparedCancellationScopeTaskBridge;
use Workflow\V2\Contracts\PreparedLocalActivityGroupTaskBridge;
use Workflow\V2\Contracts\ServiceControlPlane;
use Workflow\V2\Contracts\WorkflowControlPlane;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\CancellationPolicy;
use Workflow\V2\Enums\ChildCallStatus;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\FailureCategory;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\ParentClosePolicy;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\SignalStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Enums\UpdateStatus;
use Workflow\V2\Exceptions\ActivityTimeoutException;
use Workflow\V2\Exceptions\ChildWorkflowIdUnavailable;
use Workflow\V2\Exceptions\ConditionOccurrenceDeadlineConflict;
use Workflow\V2\Exceptions\ConditionWaitResolutionClockRefused;
use Workflow\V2\Exceptions\HistoryEventShapeMismatchException;
use Workflow\V2\Exceptions\HistoryTransactionLimitExceededException;
use Workflow\V2\Exceptions\ServiceOperationAuthorizationException;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;

final class DefaultWorkflowTaskBridge implements CooperativeWorkflowTaskBridge, PreparedLocalActivityGroupTaskBridge, CancellationScopeAdmission, PreparedCancellationScopeTaskBridge, LeaseAwareWorkflowTaskBridge
{
    public const POLL_BATCH_CAP = 100;

    public const AVAILABILITY_CEILING_SECONDS = 1;

    /**
     * The earliest timestamp every supported column type stores (MySQL
     * TIMESTAMP's 1970-01-01T00:00:01Z), in Unix milliseconds.
     */
    private const EARLIEST_STORED_TIMESTAMP_MS = 1000;

    /**
     * Relations the history-projection role consumes for a workflow-bridge
     * projection. Hydrated by {@see self::projectRun()} before the role is
     * invoked so the role implementation always sees an up-to-date graph,
     * regardless of which call path queued the projection.
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS = ['instance', 'tasks', 'activityExecutions', 'failures'];

    /**
     * Projection relations for call sites that also need to see active timer
     * rows on the run (e.g. the post-execute terminal-status projection that
     * cancels still-armed timers).
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS_WITH_TIMERS = [
        'instance',
        'tasks',
        'activityExecutions',
        'timers',
        'failures',
    ];

    /**
     * Projection relations for call sites that also need the full history
     * stream (terminal-write paths and command-application paths that close
     * out a workflow turn).
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS_WITH_HISTORY = [
        'instance',
        'tasks',
        'activityExecutions',
        'timers',
        'failures',
        'historyEvents',
    ];

    /**
     * Projection relations for the parent-resume rebuild path, which also
     * needs the parent's child-link graph hydrated so the projection sees
     * the same shape the parent will read on its next workflow task.
     *
     * @var list<string>
     */
    private const PROJECTION_RUN_RELATIONS_WITH_CHILDREN = ChildClosureParentState::PROJECTION_RELATIONS;

    private const TERMINAL_TYPES = ['complete_workflow', 'fail_workflow', 'continue_as_new'];

    private const NON_TERMINAL_TYPES = [
        'cancel_selection_operation',
        'schedule_activity',
        'start_timer',
        'start_child_workflow',
        'start_service_operation',
        'complete_update',
        'fail_update',
        'record_side_effect',
        'record_local_activity',
        'record_version_marker',
        'upsert_memo',
        'upsert_search_attributes',
        'open_condition_wait',
        'open_signal_wait',
    ];

    public function __construct(
        private readonly WorkflowExecutor $executor,
    ) {
    }

    public function poll(
        ?string $connection,
        ?string $queue,
        int $limit = 1,
        ?string $compatibility = null,
        ?string $namespace = null,
        array $workflowTypes = [],
        bool $supportsConditionWaitResolutionClock = false,
    ): array {
        $requestedWorkflowTypes = self::nonEmptyStrings($workflowTypes);

        if ($workflowTypes !== [] && $requestedWorkflowTypes === []) {
            return [];
        }

        // The availability ceiling is a deliberate cross-backend tolerance so tasks
        // created in the same request tick are reliably surfaced on backends with
        // sub-second timestamp drift (notably SQLite). It is part of the matching
        // contract; tightening it would silently de-list freshly-available tasks.
        $availabilityCutoff = now()
            ->addSeconds(self::AVAILABILITY_CEILING_SECONDS);

        // Resolve the configured task and run model class names so callers
        // that swap a model implementation still hit the right tables when
        // we drop down to qualified column names. Using $task->getTable()
        // would break for non-default model classes that override $table.
        /** @var class-string<WorkflowTask> $taskModel */
        $taskModel = ConfiguredV2Models::resolve('task_model', WorkflowTask::class);
        /** @var class-string<WorkflowRun> $runModel */
        $runModel = ConfiguredV2Models::resolve('run_model', WorkflowRun::class);

        $taskTable = (new $taskModel())->getTable();
        $runModelInstance = new $runModel();
        $runTable = $runModelInstance->getTable();

        // Polyglot routing fix: when the caller filters by workflow_type, we
        // join workflow_tasks to workflow_runs and constrain the join's
        // run-side directly. The earlier shape — a `WHERE workflow_run_id IN
        // (SELECT id FROM workflow_runs WHERE workflow_type IN (?, ...))`
        // correlated subquery — is functionally equivalent in standard SQL
        // but, on shared-queue MySQL workloads where one queue carries
        // workflow tasks for several language-neutral workflow types, the
        // subquery form returned no rows even when an exact-string-match
        // run was Ready. The join form keeps the same projection and
        // matching semantics (exact string equality on the run's stored
        // workflow_type column, no class resolution, no canonicalization)
        // and surfaces the matching task on every backend the package
        // supports. We always return `$taskTable.*` so downstream Eloquent
        // hydration sees the WorkflowTask shape it expects.
        $query = $taskModel::query()
            ->select($taskTable . '.*')
            ->where($taskTable . '.task_type', TaskType::Workflow->value)
            ->where($taskTable . '.status', TaskStatus::Ready->value)
            ->where(static function ($q) use ($availabilityCutoff, $taskTable) {
                $q->whereNull($taskTable . '.available_at')
                    ->orWhere($taskTable . '.available_at', '<=', $availabilityCutoff);
            })
            // Dispatch order is (priority asc, available_at asc, id) so urgent
            // tasks lead and FIFO order is preserved within a tier. Fairness
            // across workload classes (fairness_key) is a separate reorder pass
            // applied to the candidate batch by the caller.
            ->orderBy($taskTable . '.priority')
            ->orderBy($taskTable . '.available_at')
            ->orderBy($taskTable . '.id')
            ->limit(max(1, min($limit, self::POLL_BATCH_CAP)));

        if ($connection !== null) {
            $query->where($taskTable . '.connection', $connection);
        }

        if ($queue !== null) {
            $query->where($taskTable . '.queue', $queue);
        }

        if ($compatibility !== null) {
            $query->where($taskTable . '.compatibility', $compatibility);
        }

        if ($namespace !== null) {
            NamespaceScope::of([$namespace])->applyToOwnedTasks($query, $taskTable . '.namespace');
        }

        if ($requestedWorkflowTypes !== []) {
            $query->join($runTable, $runTable . '.id', '=', $taskTable . '.workflow_run_id')
                ->whereIn($runTable . '.workflow_type', $requestedWorkflowTypes);
        }

        if (! $supportsConditionWaitResolutionClock && ConditionWaitResolutionClock::storageAvailable(
            $runModelInstance
        )) {
            $query->whereNotExists($runModel::query()
                ->whereColumn($runTable . '.id', $taskTable . '.workflow_run_id')
                ->where($runTable . '.' . ConditionWaitResolutionClock::REQUIRED_COLUMN, true)
                ->toBase());
        }

        $tasks = $query->get();

        return $tasks->map(static function (WorkflowTask $task) {
            /** @var WorkflowRun|null $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->find($task->workflow_run_id);

            return [
                'task_id' => $task->id,
                'workflow_run_id' => $task->workflow_run_id,
                'workflow_instance_id' => $run?->workflow_instance_id ?? '',
                'namespace' => self::nonEmptyString($task->namespace)
                    ?? self::nonEmptyString($run?->namespace),
                'workflow_type' => self::nonEmptyString($run?->workflow_type),
                'workflow_class' => self::nonEmptyString($run?->workflow_class),
                'connection' => self::nonEmptyString($task->connection),
                'queue' => self::nonEmptyString($task->queue),
                'compatibility' => self::nonEmptyString($task->compatibility),
                'sticky_worker_id' => self::nonEmptyString($task->sticky_worker_id),
                'sticky_until' => $task->sticky_until?->toJSON(),
                'available_at' => $task->available_at?->toJSON(),
                'priority' => is_int($task->priority) ? $task->priority : TaskPriority::DEFAULT,
                'fairness_key' => self::nonEmptyString($task->fairness_key),
                'fairness_weight' => is_int($task->fairness_weight) ? $task->fairness_weight : 1,
            ];
        })->values()
            ->all();
    }

    /**
     * A transport may opt in after verifying the registered worker's capability.
     */
    public function claimStatus(
        string $taskId,
        ?string $leaseOwner = null,
        bool $supportsConditionWaitResolutionClock = false,
    ): array {
        return ConfiguredV2Models::connection()->transaction(static function () use (
            $taskId,
            $leaseOwner,
            $supportsConditionWaitResolutionClock,
        ): array {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($taskId);

            if ($task === null) {
                return self::claimRejected($taskId, 'task_not_found', 'The workflow task does not exist.');
            }

            if ($task->task_type !== TaskType::Workflow) {
                return self::claimRejected($taskId, 'task_not_workflow', 'The task is not a workflow task.');
            }

            if ($task->status !== TaskStatus::Ready) {
                return self::claimRejected(
                    $taskId,
                    'task_not_claimable',
                    "The task status is {$task->status->value} and cannot be claimed.",
                );
            }

            /** @var WorkflowRun|null $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->lockForUpdate()
                ->find($task->workflow_run_id);

            if ($run === null) {
                return self::claimRejected($taskId, 'run_not_found', 'The workflow run does not exist.');
            }

            if ($run->status->isTerminal()) {
                return self::claimRejected($taskId, 'run_closed', "The workflow run is {$run->status->value}.");
            }

            if (WorkflowTaskTurns::tracking($run)) {
                return self::claimRejected(
                    $taskId,
                    'workflow_task_turn_tracking_requires_embedded_queue',
                    'Tracked workflow task turns currently require embedded queue workers.',
                );
            }

            if (! $supportsConditionWaitResolutionClock && ConditionWaitResolutionClock::requiredForRun($run)) {
                return self::claimRejected(
                    $taskId,
                    'condition_wait_resolution_clock_required',
                    'The workflow requires a worker that supports the condition wait resolution clock.',
                );
            }

            // This increment admits timeout cleanup only for embedded queue
            // workers. A bridge worker must not silently run ordinary work.
            if ($run->timeout_cleanup_work_deadline_at !== null) {
                return self::claimRejected(
                    $taskId,
                    'timeout_cleanup_not_supported',
                    'Timeout cleanup requires embedded queue workers.'
                );
            }

            if (RunPayloadProtection::version($run) !== null) {
                return self::claimRejected(
                    $taskId,
                    'payload_envelope_unsupported',
                    'Protected workflow runs require embedded queue workers.',
                );
            }

            TaskCompatibility::sync($task, $run);

            if (TaskBackendCapabilities::recordClaimFailureIfUnsupported($task) !== null) {
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

                return self::claimRejected(
                    $taskId,
                    'backend_unavailable',
                    'The backend does not support the required capabilities.',
                );
            }

            if (! TaskCompatibility::supported($task, $run)) {
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

                $mismatch = TaskCompatibility::mismatchReason($task, $run);

                return self::claimRejected(
                    $taskId,
                    'compatibility_blocked',
                    $mismatch ?? 'The task compatibility marker does not match this worker.',
                );
            }

            $resolvedLeaseOwner = $leaseOwner ?? $taskId;
            $leaseExpiresAt = CancellationCleanupLease::expiresAt($run);
            $stickyReplayMode = StickyExecution::claimReplayMode($task, $resolvedLeaseOwner);
            $taskPayload = is_array($task->payload) ? $task->payload : [];
            $clock = $taskPayload[ConditionWaitResolutionClock::CLOCK_FIELD] ?? null;
            $clockAuthoring = $supportsConditionWaitResolutionClock && ConditionWaitResolutionClock::hasLoadedStorage(
                $run
            );
            $authoring = $clockAuthoring
                ? [
                    ConditionWaitResolutionClock::AUTHORING_FIELD => true,
                ]
                : [];
            $clockWait = $clockAuthoring ? self::offeredConditionClockWait($run, $task, $clock) : null;
            unset($taskPayload[ConditionWaitResolutionClock::AUTHORING_FIELD], $taskPayload[ConditionWaitResolutionClock::CLAIM_WAIT_FIELD]);
            if ($clockWait !== null) {
                $taskPayload[ConditionWaitResolutionClock::CLAIM_WAIT_FIELD] = $clockWait;
            }

            $task->forceFill([
                'status' => TaskStatus::Leased,
                'leased_at' => now(),
                'payload' => array_replace($taskPayload, [
                    'history_sequence_at_claim' => (int) ($run->last_history_sequence ?? 0),
                ], $authoring),
                'lease_owner' => $resolvedLeaseOwner,
                'lease_expires_at' => $leaseExpiresAt,
                'attempt_count' => $task->attempt_count + 1,
                'sticky_replay_mode' => $stickyReplayMode,
                'sticky_claimed_at' => now(),
                'last_claim_failed_at' => null,
                'last_claim_error' => null,
            ])->save();

            ServiceCallWorkflowDelivery::recordForClaim($task, $run);
            self::projectWorkflowTaskClaim($run, $task);

            return [
                'claimed' => true,
                'task_id' => $task->id,
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'namespace' => self::nonEmptyString($run->namespace),
                'workflow_type' => self::nonEmptyString($run->workflow_type),
                'workflow_class' => self::nonEmptyString($run->workflow_class),
                'payload_codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
                'connection' => self::nonEmptyString($task->connection),
                'queue' => self::nonEmptyString($task->queue),
                'compatibility' => self::nonEmptyString($task->compatibility),
                'sticky_worker_id' => self::nonEmptyString($task->sticky_worker_id),
                'sticky_until' => $task->sticky_until?->toJSON(),
                'sticky_replay_mode' => $stickyReplayMode,
                'lease_owner' => $resolvedLeaseOwner,
                'lease_expires_at' => $leaseExpiresAt->toJSON(),
                ...$authoring,
                ...($clockWait !== null
                    ? [
                        ConditionWaitResolutionClock::CLOCK_FIELD => $clock,
                        ConditionWaitResolutionClock::CLAIM_WAIT_FIELD => $clockWait,
                    ]
                    : []),
                'reason' => null,
                'reason_detail' => null,
            ];
        });
    }

    public function claim(string $taskId, ?string $leaseOwner = null): ?array
    {
        $result = $this->claimStatus($taskId, $leaseOwner);

        if ($result['claimed'] !== true) {
            return null;
        }

        return [
            'task_id' => $result['task_id'],
            'workflow_run_id' => $result['workflow_run_id'],
            'workflow_instance_id' => $result['workflow_instance_id'],
            'namespace' => $result['namespace'],
            'workflow_type' => $result['workflow_type'],
            'workflow_class' => $result['workflow_class'],
            'payload_codec' => $result['payload_codec'],
            'connection' => $result['connection'],
            'queue' => $result['queue'],
            'compatibility' => $result['compatibility'],
            'sticky_worker_id' => $result['sticky_worker_id'] ?? null,
            'sticky_until' => $result['sticky_until'] ?? null,
            'sticky_replay_mode' => $result['sticky_replay_mode'] ?? StickyExecution::MODE_COLD_REPLAY,
            'lease_owner' => $result['lease_owner'],
            'lease_expires_at' => $result['lease_expires_at'],
        ];
    }

    public function historyPayload(string $taskId): ?array
    {
        /** @var WorkflowTask|null $task */
        $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->find($taskId);

        if ($task === null || $task->task_type !== TaskType::Workflow) {
            return null;
        }

        /** @var WorkflowRun|null $run */
        $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
            ->find($task->workflow_run_id);

        if ($run === null) {
            return null;
        }

        $historyEvents = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get();
        $run->setRelation('historyEvents', $historyEvents);
        $historyBudget = HistoryBudget::forRun($run);
        $historyBudgetPayload = WorkerHistoryPayloadContract::fromBudget($historyBudget);

        return [
            'task_id' => $task->id,
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'namespace' => self::nonEmptyString($run->namespace),
            'workflow_type' => self::nonEmptyString($run->workflow_type),
            'workflow_class' => self::nonEmptyString($run->workflow_class),
            'payload_codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
            'arguments' => self::nonEmptyString($run->arguments),
            'arguments_envelope' => ExternalPayloads::wireEnvelope(
                self::nonEmptyString($run->arguments),
                $run->payload_codec ?? CodecRegistry::defaultCodec(),
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'run_status' => $run->status->value,
            'sticky_worker_id' => self::nonEmptyString($task->sticky_worker_id),
            'sticky_until' => $task->sticky_until?->toJSON(),
            'sticky_replay_mode' => self::nonEmptyString($task->sticky_replay_mode),
            'last_history_sequence' => (int) ($run->last_history_sequence ?? 0),
            ...$historyBudgetPayload,
            'history_events' => $historyEvents->map(static fn (WorkflowHistoryEvent $event) => [
                'id' => $event->id,
                'sequence' => (int) $event->sequence,
                'event_type' => $event->event_type->value,
                'namespace' => self::nonEmptyString($run->namespace),
                'payload' => self::workerHistoryEventPayload($event, $run),
                'workflow_task_id' => self::nonEmptyString($event->workflow_task_id),
                'workflow_command_id' => self::nonEmptyString($event->workflow_command_id),
                'recorded_at' => $event->recorded_at?->toJSON(),
            ])->values()
                ->all(),
        ];
    }

    public function historyPayloadPaginated(
        string $taskId,
        int $afterSequence = 0,
        int $pageSize = WorkerProtocolVersion::DEFAULT_HISTORY_PAGE_SIZE,
    ): ?array {
        $pageSize = max(1, min($pageSize, WorkerProtocolVersion::MAX_HISTORY_PAGE_SIZE));

        /** @var WorkflowTask|null $task */
        $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->find($taskId);

        if ($task === null || $task->task_type !== TaskType::Workflow) {
            return null;
        }

        /** @var WorkflowRun|null $run */
        $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
            ->find($task->workflow_run_id);

        if ($run === null) {
            return null;
        }

        $historyQuery = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('sequence', '>', $afterSequence);
        $historyModel = $historyQuery->getModel();
        $keyColumn = $historyModel->getQualifiedKeyName();
        // MySQL may otherwise filesort entire JSON payloads even with a small
        // page. Materialize only ordered keys, then sort the bounded PHP page.
        $pageKeys = (clone $historyQuery)
            ->select($keyColumn . ' as history_event_id')
            ->orderBy('sequence')
            ->limit($pageSize + 1);
        $historyEvents = $historyQuery
            ->joinSub($pageKeys, 'history_page', $keyColumn, '=', 'history_page.history_event_id')
            ->select($historyModel->qualifyColumn('*'))
            ->get()
            ->sortBy('sequence')
            ->values();

        $hasMore = $historyEvents->count() > $pageSize;

        if ($hasMore) {
            $historyEvents = $historyEvents->take($pageSize);
        }

        $historyBudget = HistoryBudget::forRunBounded($run);
        $historyBudgetPayload = WorkerHistoryPayloadContract::fromBudget($historyBudget);

        $lastEventSequence = $historyEvents->isNotEmpty()
            ? (int) $historyEvents->last()
->sequence
            : null;

        return [
            'task_id' => $task->id,
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'namespace' => self::nonEmptyString($run->namespace),
            'workflow_type' => self::nonEmptyString($run->workflow_type),
            'workflow_class' => self::nonEmptyString($run->workflow_class),
            'payload_codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
            'arguments' => self::nonEmptyString($run->arguments),
            'arguments_envelope' => ExternalPayloads::wireEnvelope(
                self::nonEmptyString($run->arguments),
                $run->payload_codec ?? CodecRegistry::defaultCodec(),
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'run_status' => $run->status->value,
            'last_history_sequence' => (int) ($run->last_history_sequence ?? 0),
            'sticky_worker_id' => self::nonEmptyString($task->sticky_worker_id),
            'sticky_until' => $task->sticky_until?->toJSON(),
            'sticky_replay_mode' => self::nonEmptyString($task->sticky_replay_mode),
            ...$historyBudgetPayload,
            'after_sequence' => $afterSequence,
            'page_size' => $pageSize,
            'has_more' => $hasMore,
            'next_after_sequence' => $hasMore ? $lastEventSequence : null,
            'history_events' => $historyEvents->map(static fn (WorkflowHistoryEvent $event) => [
                'id' => $event->id,
                'sequence' => (int) $event->sequence,
                'event_type' => $event->event_type->value,
                'namespace' => self::nonEmptyString($run->namespace),
                'payload' => self::workerHistoryEventPayload($event, $run),
                'workflow_task_id' => self::nonEmptyString($event->workflow_task_id),
                'workflow_command_id' => self::nonEmptyString($event->workflow_command_id),
                'recorded_at' => $event->recorded_at?->toJSON(),
            ])->values()
                ->all(),
        ];
    }

    public function execute(string $taskId): array
    {
        if (! $this->claimIfReady($taskId)) {
            return [
                'executed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'next_task_id' => null,
                'reason' => 'claim_failed',
            ];
        }

        $nextTask = null;

        try {
            $nextTask = ConfiguredV2Models::connection()->transaction(function () use ($taskId): ?WorkflowTask {
                /** @var WorkflowTask $task */
                $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                    ->lockForUpdate()
                    ->findOrFail($taskId);

                /** @var WorkflowRun $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->lockForUpdate()
                    ->findOrFail($task->workflow_run_id);

                if (ConditionWaitResolutionClock::requiredForRun($run)) {
                    throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_required');
                }

                if ($run->status->isTerminal()) {
                    $task->forceFill([
                        'status' => $task->status === TaskStatus::Cancelled
                            ? TaskStatus::Cancelled
                            : ($run->status === RunStatus::Failed ? TaskStatus::Failed : TaskStatus::Completed),
                        'lease_expires_at' => null,
                    ])->save();

                    self::projectRun($run, self::PROJECTION_RUN_RELATIONS_WITH_TIMERS);

                    return null;
                }

                return $this->executor->run($run, $task);
            });
        } catch (ConditionWaitResolutionClockRefused $refusal) {
            return [
                'executed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'next_task_id' => null,
                'reason' => $refusal->getMessage(),
            ];
        } catch (Throwable $throwable) {
            ConfiguredV2Models::connection()->transaction(static function () use ($taskId, $throwable): void {
                /** @var WorkflowTask|null $task */
                $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                    ->lockForUpdate()
                    ->find($taskId);

                if ($task === null) {
                    return;
                }

                $task->forceFill([
                    'status' => TaskStatus::Failed,
                    'last_error' => $throwable->getMessage(),
                    'lease_expires_at' => null,
                ])->save();

                /** @var WorkflowRun $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->findOrFail($task->workflow_run_id);
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);
            });

            return [
                'executed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'next_task_id' => null,
                'reason' => 'execution_failed',
            ];
        }

        /** @var WorkflowRun|null $run */
        $run = null;

        /** @var WorkflowTask|null $task */
        $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)->find($taskId);
        if ($task !== null) {
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)->find($task->workflow_run_id);
        }

        return [
            'executed' => true,
            'task_id' => $taskId,
            'workflow_run_id' => $run?->id,
            'run_status' => $run?->status?->value,
            'next_task_id' => $nextTask?->id,
            'reason' => null,
        ];
    }

    public function fail(
        string $taskId,
        Throwable|array|string $failure,
        ?string $codec = null,
        ?string $requiredLeaseOwner = null,
    ): array {
        return ConfiguredV2Models::connection()->transaction(static function () use (
            $taskId,
            $failure,
            $requiredLeaseOwner,
        ): array {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($taskId);

            if ($task === null) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'task_not_found',
                    'next_task_id' => null,
                ];
            }

            if ($task->task_type !== TaskType::Workflow) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'task_not_workflow',
                    'next_task_id' => null,
                ];
            }

            if ($requiredLeaseOwner !== null && $task->status !== TaskStatus::Leased) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'task_not_leased',
                    'next_task_id' => null,
                ];
            }

            if ($requiredLeaseOwner === null
                && ! in_array($task->status, [TaskStatus::Ready, TaskStatus::Leased], true)) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'task_not_active',
                    'next_task_id' => null,
                ];
            }

            if ($requiredLeaseOwner !== null && $task->lease_owner !== $requiredLeaseOwner) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'lease_owner_mismatch',
                    'next_task_id' => null,
                ];
            }

            // A stale worker's failure must not drop a bounded close's
            // settlement hold (#1116); the run is already closed.
            if (DeadlineCloseSettlement::holds($task)) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'run_already_closed',
                    'next_task_id' => null,
                ];
            }

            /** @var WorkflowRun $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->findOrFail($task->workflow_run_id);

            if (RunPayloadProtection::version($run) !== null) {
                return [
                    'recorded' => false,
                    'task_id' => $taskId,
                    'reason' => 'payload_envelope_unsupported',
                    'next_task_id' => null,
                ];
            }

            $errorMessage = self::failureMessage($failure);

            $task->forceFill([
                'status' => TaskStatus::Failed,
                'last_error' => $errorMessage,
                'lease_expires_at' => null,
            ])->save();

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

            return [
                'recorded' => true,
                'task_id' => $taskId,
                'reason' => null,
                'next_task_id' => null,
            ];
        });
    }

    public function failForLease(
        string $taskId,
        string $leaseOwner,
        Throwable|array|string $failure,
        ?string $codec = null,
    ): array {
        return $this->fail($taskId, $failure, $codec, $leaseOwner);
    }

    /**
     * @internal Portable remote policy admission marker for an installed bridge.
     */
    public function supportsRemoteActivityCancellationPolicies(): bool
    {
        return true;
    }

    /**
     * @internal Policy admission supported by this installed prepared-local bridge.
     * @return list<string>
     */
    public function supportedLocalActivityCancellationPolicies(): array
    {
        return [CancellationPolicy::TryCancel->value, CancellationPolicy::WaitCancellationCompleted->value];
    }

    public function deliverCancellation(
        string $taskId,
        string $requestId,
        int $sequence,
        string $callKind,
        int $sequenceSpan = 1,
        ?int $operationSequence = null,
        int $operationSequenceSpan = 1,
    ): array {
        return ConfiguredV2Models::connection()->transaction(function () use (
            $taskId,
            $requestId,
            $sequence,
            $callKind,
            $sequenceSpan,
            $operationSequence,
            $operationSequenceSpan,
        ): array {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)->lockForUpdate()->find($taskId);
            $response = static fn (?string $reason, ?WorkflowRun $run = null, ?WorkflowHistoryEvent $event = null): array => [
                'delivered' => $event !== null,
                'task_id' => $taskId,
                'workflow_run_id' => $run?->id,
                'request_id' => $event?->workflow_command_id,
                'sequence' => $event?->payload['sequence'] ?? null,
                'call_kind' => $event?->payload['call_kind'] ?? null,
                'sequence_span' => $event === null ? null : ($event->payload['sequence_span'] ?? 1),
                'operation_sequence' => $event?->payload['operation_sequence'] ?? null,
                'operation_sequence_span' => $event === null ? null : ($event->payload['operation_sequence_span'] ?? 1),
                'reason' => $reason,
                ...(in_array($reason, ['cancellation_waiting_for_child', 'cancellation_waiting_for_activity',
                    'cancellation_waiting_for_service_operation'], true) ? [
                        'claim_released' => true,
                    ] : []),
            ];
            if ($task === null || $task->task_type !== TaskType::Workflow) {
                return $response($task === null ? 'task_not_found' : 'task_not_workflow');
            }
            if ($task->status !== TaskStatus::Leased) {
                return $response('task_not_leased');
            }
            /** @var WorkflowRun|null $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->lockForUpdate()
                ->find($task->workflow_run_id);
            if ($run === null || $run->status->isTerminal()) {
                return $response($run === null ? 'run_not_found' : 'run_closed', $run);
            }
            if ($this->executor->cancelIfCleanupDeadlineExpired($run, $task)) {
                return $response('run_cancelled', $run);
            }
            $deadlineClose = $this->executor->closeExpiredDeadline($run, $task);
            if ($deadlineClose !== WorkflowExecutor::DEADLINE_NOT_EXPIRED) {
                return $response(
                    $deadlineClose === WorkflowExecutor::DEADLINE_CLOSING ? 'run_deadline_closing' : 'run_timed_out',
                    $run
                );
            }
            if ($task->lease_expires_at === null || now()->gte($task->lease_expires_at)) {
                return $response('lease_expired', $run);
            }
            $invalid = CooperativeCancellationDelivery::validate(
                $run,
                $requestId,
                $sequence,
                $callKind,
                $sequenceSpan,
                $operationSequence,
                $operationSequenceSpan,
            );
            if ($invalid !== null) {
                return $response($invalid, $run);
            }
            $event = $this->executor->deliverPortableCancellation(
                $run,
                $task,
                $sequence,
                $callKind,
                $sequenceSpan,
                $operationSequence,
                $operationSequenceSpan,
            );
            if ($event instanceof WorkflowHistoryEvent) {
                LocalActivityRuntime::renewWorkflowTask($task, CancellationCleanupLease::deadline($run));
            }
            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

            return $response($event === null ? (
                isset($task->payload['cancellation_service_wait']) ? 'cancellation_waiting_for_service_operation' : (
                    isset($task->payload['cancellation_activity_wait'])
                        ? 'cancellation_waiting_for_activity' : 'cancellation_waiting_for_child'
                )
            ) : null, $run, $event);
        });
    }

    public function heartbeat(string $taskId, ?string $requiredLeaseOwner = null): array
    {
        return ConfiguredV2Models::connection()->transaction(function () use (
            $taskId,
            $requiredLeaseOwner,
        ): array {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($taskId);

            if ($task === null) {
                return [
                    'renewed' => false,
                    'task_id' => $taskId,
                    'lease_expires_at' => null,
                    'run_status' => null,
                    'run_closed_reason' => null,
                    'run_closed_at' => null,
                    'task_status' => null,
                    'reason' => 'task_not_found',
                ];
            }

            if ($task->task_type !== TaskType::Workflow || $task->status !== TaskStatus::Leased) {
                return [
                    'renewed' => false,
                    'task_id' => $taskId,
                    'lease_expires_at' => $task->lease_expires_at?->toJSON(),
                    'run_status' => null,
                    'run_closed_reason' => null,
                    'run_closed_at' => null,
                    'task_status' => $task->status->value,
                    'reason' => $task->status !== TaskStatus::Leased ? 'task_not_leased' : 'task_not_workflow',
                ];
            }

            if ($requiredLeaseOwner !== null && $task->lease_owner !== $requiredLeaseOwner) {
                return [
                    'renewed' => false,
                    'task_id' => $taskId,
                    'lease_expires_at' => $task->lease_expires_at?->toJSON(),
                    'run_status' => null,
                    'run_closed_reason' => null,
                    'run_closed_at' => null,
                    'task_status' => $task->status->value,
                    'reason' => 'lease_owner_mismatch',
                ];
            }

            /** @var WorkflowRun|null $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->lockForUpdate()
                ->find($task->workflow_run_id);

            if ($run !== null && $this->executor->cancelIfCleanupDeadlineExpired($run, $task)) {
                $task->refresh();
            }

            if ($run !== null && $run->status->isTerminal()) {
                return [
                    'renewed' => false,
                    'task_id' => $taskId,
                    'lease_expires_at' => $task->lease_expires_at?->toJSON(),
                    'run_status' => $run->status->value,
                    'run_closed_reason' => $run->closed_reason,
                    'run_closed_at' => $run->closed_at?->toJSON(),
                    'task_status' => $task->status->value,
                    'reason' => 'run_closed',
                ];
            }

            $leaseExpiresAt = CancellationCleanupLease::expiresAt($run);

            $task->forceFill([
                'lease_expires_at' => $leaseExpiresAt,
            ])->save();

            return [
                'renewed' => true,
                'task_id' => $taskId,
                'lease_expires_at' => $leaseExpiresAt->toJSON(),
                'run_status' => $run?->status?->value,
                'run_closed_reason' => $run?->closed_reason,
                'run_closed_at' => $run?->closed_at?->toJSON(),
                'task_status' => $task->status->value,
                'reason' => null,
            ];
        });
    }

    public function heartbeatForLease(string $taskId, string $leaseOwner): array
    {
        return $this->heartbeat($taskId, $leaseOwner);
    }

    public function status(string $taskId): array
    {
        /** @var WorkflowTask|null $task */
        $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->find($taskId);

        if ($task === null) {
            return [
                'task_id' => $taskId,
                'task_status' => null,
                'run_status' => null,
                'run_closed_reason' => null,
                'run_closed_at' => null,
                'workflow_run_id' => null,
                'workflow_instance_id' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'lease_expired' => false,
                'attempt_count' => null,
                'reason' => 'task_not_found',
            ];
        }

        if ($task->task_type !== TaskType::Workflow) {
            return [
                'task_id' => $taskId,
                'task_status' => $task->status?->value,
                'run_status' => null,
                'run_closed_reason' => null,
                'run_closed_at' => null,
                'workflow_run_id' => $task->workflow_run_id,
                'workflow_instance_id' => null,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'lease_expired' => false,
                'attempt_count' => null,
                'reason' => 'task_not_workflow',
            ];
        }

        $leaseOwner = is_string($task->lease_owner) && trim($task->lease_owner) !== ''
            ? trim($task->lease_owner)
            : null;
        $leaseExpiresAt = $task->lease_expires_at;
        $leaseExpired = $leaseExpiresAt !== null && $leaseExpiresAt->lte(now());

        /** @var WorkflowRun|null $run */
        $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
            ->find($task->workflow_run_id);

        $attemptCount = is_int($task->attempt_count) && $task->attempt_count > 0
            ? (int) $task->attempt_count
            : null;

        return [
            'task_id' => $taskId,
            'task_status' => $task->status?->value,
            'run_status' => $run?->status?->value,
            'run_closed_reason' => $run?->closed_reason,
            'run_closed_at' => $run?->closed_at?->toJSON(),
            'workflow_run_id' => $task->workflow_run_id,
            'workflow_instance_id' => $run?->workflow_instance_id,
            'lease_owner' => $leaseOwner,
            'lease_expires_at' => $leaseExpiresAt?->toJSON(),
            'lease_expired' => $leaseExpired,
            'attempt_count' => $attemptCount,
            'reason' => null,
        ];
    }

    /**
     * @internal Candidate scope registration before workflow body execution.
     * @return array<string, mixed>
     */
    public function openCancellationScope(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        int $sequence,
        string $parentScopeId = 'root',
        bool $shieldParent = false,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableCancellationScopeOpening::open(
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $sequence,
            $parentScopeId,
            $shieldParent,
            $protocolVersion
        );
    }

    public function prepareCancellationScopeDelivery(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        string $scopeId,
        string $requestId,
        int $sequence,
        string $callKind,
        int $sequenceSpan = 1,
        ?int $operationSequence = null,
        int $operationSequenceSpan = 1,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableCancellationScopeDelivery::mutate(
            true,
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $scopeId,
            $requestId,
            $sequence,
            $callKind,
            $sequenceSpan,
            $operationSequence,
            $operationSequenceSpan,
            $protocolVersion
        );
    }

    public function deliverCancellationScope(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        string $scopeId,
        string $requestId,
        int $sequence,
        string $callKind,
        int $sequenceSpan = 1,
        ?int $operationSequence = null,
        int $operationSequenceSpan = 1,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableCancellationScopeDelivery::mutate(
            false,
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $scopeId,
            $requestId,
            $sequence,
            $callKind,
            $sequenceSpan,
            $operationSequence,
            $operationSequenceSpan,
            $protocolVersion
        );
    }

    /**
     * @internal Candidate prepared local callback admission.
     * @param array<string, mixed> $descriptor
     * @return array<string, mixed>
     */
    public function prepareLocalActivity(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        int $sequence,
        string $workerAttemptId,
        array $descriptor,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableLocalActivityPreparation::prepare(
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $sequence,
            $workerAttemptId,
            $descriptor,
            $protocolVersion
        );
    }

    public function recordLocalActivityOutcome(
        string $attemptId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        array $report,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return app(LocalActivityExecutor::class)->recordPortableOutcome(
            $attemptId,
            $leaseOwner,
            $workflowTaskAttempt,
            $report,
            $protocolVersion
        );
    }

    public function controlLocalActivity(
        string $attemptId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        bool $renewLease = false,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableLocalActivityControl::poll(
            $attemptId,
            $leaseOwner,
            $workflowTaskAttempt,
            $renewLease,
            $protocolVersion,
        );
    }

    public function recoverLocalActivity(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        int $sequence,
        array $descriptor,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableLocalActivityPreparation::recover(
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $sequence,
            $descriptor,
            $protocolVersion
        );
    }

    public function heartbeatLocalActivity(
        string $attemptId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        array $progress = [],
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        return PortableLocalActivityControl::heartbeat(
            $attemptId,
            $leaseOwner,
            $workflowTaskAttempt,
            $progress,
            $protocolVersion,
        );
    }

    public function acknowledgeLocalActivityCancellation(
        string $attemptId,
        string $leaseOwner,
        string $requestId,
        int $workflowTaskAttempt,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
    ): array {
        if (preg_match('/^[0-9]+\.[0-9]+$/D', $protocolVersion) !== 1
            || version_compare($protocolVersion, PortableLocalActivityPreparation::MINIMUM_PROTOCOL_VERSION, '<')) {
            return [
                'acknowledged' => false,
                'duplicate' => false,
                'reason' => 'local_activity_stop_receipt_requires_protocol_1_20',
            ];
        }
        return ActivityCancellationAcknowledgement::recordLocalStopped(
            $attemptId,
            $leaseOwner,
            $requestId,
            $workflowTaskAttempt
        );
    }

    /**
     * @internal Candidate local callback prefix checkpoint. This retains the
     * claim and is not callback admission. Preparation must follow separately.
     * The SDK must replay committed history before submitting later commands.
     *
     * Only the latest sequential checkpoint receipt is retained on the claim.
     * An SDK must acknowledge it before sending a subsequent checkpoint.
     *
     * @param list<array{type: string, ...}> $commands
     * @return array<string, mixed>
     */
    public function checkpointLocalActivityPrefix(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        string $checkpointId,
        int $startSequence,
        array $commands,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
        ?string $conditionWaitResolutionClockWaitId = null,
    ): array {
        return $this->checkpointCommands(
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $checkpointId,
            $startSequence,
            $commands,
            $protocolVersion,
            'local',
            $conditionWaitResolutionClockWaitId,
        );
    }

    public function checkpointLocalActivityGroup(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        string $checkpointId,
        int $startSequence,
        array $commands,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
        ?string $conditionWaitResolutionClockWaitId = null,
    ): array {
        return $this->checkpointCommands(
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $checkpointId,
            $startSequence,
            $commands,
            $protocolVersion,
            'local_group',
            $conditionWaitResolutionClockWaitId,
        );
    }

    public function checkpointCancellationScopePrefix(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        string $checkpointId,
        int $startSequence,
        array $commands,
        string $protocolVersion = WorkerProtocolVersion::VERSION,
        ?string $conditionWaitResolutionClockWaitId = null,
    ): array {
        return $this->checkpointCommands(
            $taskId,
            $leaseOwner,
            $workflowTaskAttempt,
            $checkpointId,
            $startSequence,
            $commands,
            $protocolVersion,
            'cancellation_scope',
            $conditionWaitResolutionClockWaitId,
        );
    }

    public function complete(string $taskId, array $commands): array
    {
        return $this->completeForProtocol($taskId, $commands, WorkerProtocolVersion::VERSION);
    }

    public function completeForProtocol(
        string $taskId,
        array $commands,
        string $protocolVersion,
        ?string $requiredLeaseOwner = null,
        ?string $conditionWaitResolutionClockWaitId = null,
    ): array {
        if ($conditionWaitResolutionClockWaitId !== null
            && ! ConditionWaitResolutionClock::wellFormedWaitId($conditionWaitResolutionClockWaitId)) {
            return [
                'completed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'created_task_ids' => [],
                'reason' => 'invalid_commands',
            ];
        }
        if (! WorkerProtocolVersion::isWellFormed($protocolVersion)) {
            return [
                'completed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'created_task_ids' => [],
                'reason' => 'invalid_protocol_version',
            ];
        }
        if (! WorkerProtocolVersion::isSupportedRequestVersion($protocolVersion)) {
            return [
                'completed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'created_task_ids' => [],
                'reason' => 'unsupported_protocol_version',
            ];
        }

        foreach ($commands as $command) {
            if (is_array($command) && ($command['type'] ?? null) === 'continue_as_new'
                && array_key_exists('target_build', $command)) {
                $target = $command['target_build'];
                return [
                    'completed' => false,
                    'task_id' => $taskId,
                    'workflow_run_id' => null,
                    'run_status' => null,
                    'created_task_ids' => [],
                    'reason' => is_string($target) && \Workflow\V2\Enums\ContinueAsNewTarget::tryFrom($target) !== null
                        ? 'unsupported_target_build'
                        : 'invalid_target_build',
                    'retryable' => false,
                    'request_admitted' => false,
                ];
            }
        }

        $parsed = self::parseCommands($commands);

        if ($parsed === null && $commands !== []) {
            return [
                'completed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'created_task_ids' => [],
                'reason' => 'invalid_commands',
            ];
        }

        // The whole completion runs under one history transaction meter
        // (#930): every event, byte, row and staged external payload is
        // charged as it is written, and a refusal rolls everything back,
        // leaving the task's lease as it was.
        try {
            return self::meteredTransaction(function () use (
                $taskId,
                $parsed,
                $commands,
                $protocolVersion,
                $requiredLeaseOwner,
                $conditionWaitResolutionClockWaitId,
            ): array {
                /** @var WorkflowTask|null $task */
                $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                    ->lockForUpdate()
                    ->find($taskId);

                // A signal resume or a condition wait confirmation can
                // settle with no new commands.
                if ($parsed === null && ($task === null
                    || (! self::isSignalResumeTask($task) && $conditionWaitResolutionClockWaitId === null))) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $task?->workflow_run_id,
                        'run_status' => null,
                        'created_task_ids' => [],
                        'reason' => 'invalid_commands',
                    ];
                }

                if ($task === null || $task->task_type !== TaskType::Workflow) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => null,
                        'run_status' => null,
                        'created_task_ids' => [],
                        'reason' => $task === null ? 'task_not_found' : 'task_not_workflow',
                    ];
                }

                $parsed ??= [
                    'non_terminal' => [],
                    'terminal' => null,
                ];

                if ($task->status !== TaskStatus::Leased) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $task->workflow_run_id,
                        'run_status' => null,
                        'created_task_ids' => [],
                        'reason' => 'task_not_leased',
                    ];
                }

                if ($requiredLeaseOwner !== null && $task->lease_owner !== $requiredLeaseOwner) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $task->workflow_run_id,
                        'run_status' => null,
                        'created_task_ids' => [],
                        'reason' => 'lease_owner_mismatch',
                    ];
                }

                $clockAuthoring = $requiredLeaseOwner !== null
                    && ($task->payload[ConditionWaitResolutionClock::AUTHORING_FIELD] ?? null) === true;
                if (! $clockAuthoring) {
                    if ($conditionWaitResolutionClockWaitId !== null) {
                        throw new ConditionWaitResolutionClockRefused(
                            'condition_wait_resolution_clock_authoring_required'
                        );
                    }
                    foreach ($parsed['non_terminal'] as $command) {
                        if (isset($command[ConditionWaitResolutionClock::POLICY_FIELD])) {
                            throw new ConditionWaitResolutionClockRefused(
                                'condition_wait_resolution_clock_authoring_required'
                            );
                        }
                    }
                }

                /** @var WorkflowRun|null $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->lockForUpdate()
                    ->find($task->workflow_run_id);

                if ($run === null) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $task->workflow_run_id,
                        'run_status' => null,
                        'created_task_ids' => [],
                        'reason' => 'run_not_found',
                    ];
                }

                if (WorkflowTaskTurns::tracking($run)) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => 'workflow_task_turn_tracking_requires_embedded_queue',
                    ];
                }

                if ($run->status->isTerminal()) {
                    // A task held for a bounded close's settlement stays
                    // held; only the watchdog completes it (#1116).
                    if (! DeadlineCloseSettlement::holds($task)) {
                        $task->forceFill([
                            'status' => $run->status === RunStatus::Failed ? TaskStatus::Failed : TaskStatus::Completed,
                            'lease_expires_at' => null,
                        ])->save();
                    }

                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => 'run_already_closed',
                    ];
                }

                if (! $clockAuthoring && ConditionWaitResolutionClock::requiredForRun($run)) {
                    throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_authoring_required');
                }

                // A run's deadline close is the server's own work on stored
                // state, not the worker's commands, so the worker's budget
                // never refuses it (#930). It is bounded instead (#1116): an
                // oversized ordinary close cancels one batch of open work,
                // releases this task and continues on later passes.
                $deadlineClose = HistoryTransactionMeter::unmetered(
                    fn (): string => $this->executor->closeExpiredDeadline($run, $task)
                );
                if ($deadlineClose !== WorkflowExecutor::DEADLINE_NOT_EXPIRED) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => $deadlineClose === WorkflowExecutor::DEADLINE_CLOSING
                            ? 'run_deadline_closing'
                            : 'run_timed_out',
                    ];
                }

                if (RunPayloadProtection::version($run) !== null) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => 'payload_envelope_unsupported',
                    ];
                }

                if (HistoryTransactionMeter::unmetered(
                    fn (): bool => $this->executor->cancelIfCleanupDeadlineExpired($run, $task)
                )) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => 'run_cancelled',
                    ];
                }

                // The early whole-completion check (#930): after any deadline
                // close, before the worker's first write; the lease stays.
                // The row estimate is an upper bound on the rows the commands
                // write, so an over-limit completion is refused here without
                // a single write (#1116). The meter stays the exact backstop.
                $rowLimit = StructuralLimits::completionRowsLimit();
                if (WorkflowCommandNormalizer::completionBudgetErrors(array_values($commands)) !== []
                    || ($rowLimit > 0 && CompletionRowEstimate::rows($run, array_values($commands)) > $rowLimit)) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => null,
                        'created_task_ids' => [],
                        'reason' => 'completion_budget_exceeded',
                    ];
                }

                $sequence = WorkflowStepHistory::nextDurableCommandSequence($run);
                $createdTaskIds = [];
                $childStartTurn = null;
                $serviceError = $this->serviceOperationAuthorityError($run, $parsed['non_terminal'], $sequence);
                if ($serviceError !== null) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => $serviceError,
                    ];
                }
                $scopeError = $this->validateCancellationScopeMembership($run, $parsed['non_terminal'], $sequence);
                if ($scopeError !== null) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => $scopeError,
                    ];
                }
                $invalidUpdateCommands = $this->validateUpdateCommands($run, $task, $parsed['non_terminal']);

                if ($invalidUpdateCommands !== null) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => $invalidUpdateCommands,
                    ];
                }

                if (! $this->selectionCancellationCommandsAreValid($run, $parsed['non_terminal'])) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => 'invalid_commands',
                    ];
                }

                if (! self::parallelCommandsMatchSequences($parsed['non_terminal'], $sequence, $run)) {
                    return [
                        'completed' => false,
                        'task_id' => $taskId,
                        'workflow_run_id' => $run->id,
                        'run_status' => $run->status->value,
                        'created_task_ids' => [],
                        'reason' => 'invalid_commands',
                    ];
                }

                if (($parsed['terminal']['type'] ?? null) === 'fail_workflow'
                    && $parsed['non_terminal'] === []
                    && ! is_string($run->cancellation_request_command_id)
                    && self::workflowSignalIdForTask($task) === null) {
                    PendingUpdateCloser::guardFailureHistoryBudget($run);
                }

                $this->recordAppliedSignalForSignalResume($run, $task);
                $conditionResumeEvent = $this->recordSatisfiedConditionWait(
                    $run,
                    $task,
                    $parsed['non_terminal'],
                    $conditionWaitResolutionClockWaitId,
                    in_array($parsed['terminal']['type'] ?? null, ['complete_workflow', 'continue_as_new'], true),
                );

                foreach ($parsed['non_terminal'] as $command) {
                    $sequence = $this->applyNonTerminalCommand(
                        $run,
                        $task,
                        $command,
                        $sequence,
                        $createdTaskIds,
                        $protocolVersion,
                        $childStartTurn,
                    );
                }

                $terminal = $parsed['terminal'];

                // A signal may commit after the worker has read history. Give it
                // an ordered delivery turn before accepting that worker's close.
                if (in_array($terminal['type'] ?? null, ['complete_workflow', 'continue_as_new'], true)
                    && ! is_string($run->cancellation_request_command_id)
                    && PendingMessageTask::hasDeliverableSignal($run, self::workflowSignalIdForTask($task))) {
                    $terminal = null;
                }

                // An update accepted while this task was leased gets the same
                // turn before a successful close, instead of being failed by
                // the close. Continue-as-new already hands updates to the
                // continued run.
                if (($terminal['type'] ?? null) === 'complete_workflow'
                    && ! is_string($run->cancellation_request_command_id)
                    && PendingMessageTask::hasUpdateAcceptedDuringTask($run, $task)) {
                    $terminal = null;
                }

                if ($terminal !== null) {
                    if ($terminal['type'] === 'continue_as_new') {
                        $this->applyContinueAsNew($run, $task, $sequence, $terminal, $createdTaskIds);
                    } elseif ($terminal['type'] === 'complete_workflow') {
                        $this->applyWorkflowCompletion($run, $task, $terminal);
                    } else {
                        $this->applyWorkflowFailure($run, $task, $terminal);
                    }
                } else {
                    $this->markRunWaiting(
                        $run,
                        $task,
                        $parsed['non_terminal'],
                        $createdTaskIds,
                        $conditionResumeEvent,
                        $childStartTurn,
                    );
                }

                return [
                    'completed' => true,
                    'task_id' => $taskId,
                    'workflow_run_id' => $run->id,
                    'run_status' => $run->status->value,
                    'created_task_ids' => $createdTaskIds,
                    'reason' => null,
                ];
            });
        } catch (ServiceOperationAuthorizationException|ConditionOccurrenceDeadlineConflict|ConditionWaitResolutionClockRefused|ChildWorkflowIdUnavailable $refusal) {
            return [
                'completed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'created_task_ids' => [],
                'reason' => $refusal->getMessage(),
            ];
        } catch (HistoryTransactionLimitExceededException $refusal) {
            return [
                'completed' => false,
                'task_id' => $taskId,
                'workflow_run_id' => null,
                'run_status' => null,
                'created_task_ids' => [],
                'reason' => self::meterRefusalReason($refusal),
                'limit' => $refusal->dimension,
                'message' => $refusal->getMessage(),
            ];
        }
    }

    public function completeForLease(
        string $taskId,
        string $leaseOwner,
        array $commands,
        string $protocolVersion,
        ?string $conditionWaitResolutionClockWaitId = null,
    ): array {
        return $this->completeForProtocol(
            $taskId,
            $commands,
            $protocolVersion,
            $leaseOwner,
            $conditionWaitResolutionClockWaitId
        );
    }

    /**
     * @param list<array{type: string, ...}> $commands
     */
    public function validateCancellationScopeMembership(WorkflowRun $run, array $commands, int $sequence): ?string
    {
        if (! self::operationScopesAreRecorded($run, $commands, $sequence)) {
            return 'operation_scope_not_recorded';
        }
        foreach ($commands as $offset => $command) {
            if ($command['type'] === 'start_timer') {
                $cleanupError = ScopedCancellationCleanup::timerRefusal($run, $command, $sequence + $offset);
                if ($cleanupError !== null) {
                    return $cleanupError;
                }
            }
            // Implicit-root commands also share the authored cursor. A pending
            // scoped delivery must consume its reserved position before any
            // unrelated operation or metadata write can take that position.
            $refusal = CancellationScopeDelivery::admissionRefusal(
                $run,
                $command['cancellation_scope_id'] ?? CancellationScopeHistory::ROOT_SCOPE_ID,
                $sequence + $offset,
                in_array($command['type'], ['prepare_local_activity', 'start_timer'], true)
                    ? ($command['cancellation_cleanup'] ?? null) : null,
            );
            if ($refusal !== null) {
                return $refusal;
            }
            if ($command['type'] === 'prepare_local_activity'
                && ! CancellationScopeHistory::isRecordedBefore(
                    $run,
                    $command['cancellation_scope_id'] ?? CancellationScopeHistory::ROOT_SCOPE_ID,
                    $sequence + $offset,
                )) {
                return 'local_activity_scope_not_recorded';
            }
        }
        return null;
    }

    private static function offeredConditionClockWait(WorkflowRun $run, WorkflowTask $task, mixed $clock): ?string
    {
        $instant = self::isSignalResumeTask($task) ? ConditionWaitResolutionClock::read($clock) : null;
        if ($instant === null) {
            return null;
        }

        $opened = ConditionWaitResolutionClock::openMarkedWait($run);
        if ($opened?->recorded_at === null || $instant->lt($opened->recorded_at)) {
            return null;
        }

        return self::nonEmptyString($opened->payload['condition_wait_id'] ?? null);
    }

    /**
     * Each attempt gets a fresh history meter and pending-operation counts.
     * Lifecycle events leave the transaction only after it commits.
     *
     * @template T
     * @param callable(HistoryTransactionMeter): T $body
     * @return T
     */
    private static function meteredTransaction(callable $body, int $attempts = 1): mixed
    {
        [$result, $events] = ConfiguredV2Models::connection()->transaction(
            static fn (): array => TaskScopeMemo::scope(
                static fn (): array => LifecycleEventDispatcher::collect(
                    static fn (): mixed => HistoryTransactionMeter::run($body),
                ),
                isolated: true,
            ),
            $attempts,
        );
        LifecycleEventDispatcher::release($events);

        return $result;
    }

    /**
     * The completion refusal reason for a history transaction meter refusal:
     * its own reason, or history_transaction_limit_exceeded for a limit.
     */
    private static function meterRefusalReason(HistoryTransactionLimitExceededException $refusal): string
    {
        return in_array($refusal->dimension, [
            HistoryTransactionLimitExceededException::MEASURE_UNAVAILABLE,
            HistoryTransactionLimitExceededException::STAGED_URI_MISMATCH,
            HistoryTransactionLimitExceededException::STAGED_URI_COLLISION,
            HistoryTransactionLimitExceededException::TIMESTAMP_OUT_OF_RANGE,
        ], true) ? $refusal->dimension : 'history_transaction_limit_exceeded';
    }

    private function checkpointCommands(
        string $taskId,
        string $leaseOwner,
        int $workflowTaskAttempt,
        string $checkpointId,
        int $startSequence,
        array $commands,
        string $protocolVersion,
        string $kind,
        ?string $conditionWaitResolutionClockWaitId = null,
    ): array {
        $group = $kind === 'local_group';
        $scopePrefix = $kind === 'cancellation_scope';
        $checkpointName = $scopePrefix ? 'cancellation_scope' : 'local_activity';
        $refused = static fn (string $reason): array => [
            'checkpointed' => false,
            'duplicate' => false,
            'task_id' => $taskId,
            'reason' => $reason,
        ];
        if (($scopePrefix && ! WorkerProtocolVersion::supportsCancellationScopeMembership($protocolVersion))
            || preg_match('/^[0-9]+\.[0-9]+$/D', $protocolVersion) !== 1
            || version_compare($protocolVersion, PortableLocalActivityPreparation::MINIMUM_PROTOCOL_VERSION, '<')) {
            return $refused($checkpointName . '_checkpoint_requires_protocol_1_20');
        }
        // A bare confirmation belongs on a completion.
        if ($conditionWaitResolutionClockWaitId !== null && ($commands === []
            || ! ConditionWaitResolutionClock::wellFormedWaitId($conditionWaitResolutionClockWaitId))) {
            return $refused('invalid_commands');
        }
        if ($startSequence < 1 || $workflowTaskAttempt < 1 || $leaseOwner === ''
            || trim($checkpointId) === '' || strlen($checkpointId) > 255
            || preg_match('//u', $checkpointId) !== 1 || ! array_is_list($commands)
            || count($commands) > 100) {
            return $refused('invalid_' . $checkpointName . '_checkpoint');
        }
        $parsed = $group ? self::parsePreparedLocalGroupCommands($commands) : ($commands === [] ? [
            'non_terminal' => [],
            'terminal' => null,
        ] : self::parseCommands($commands));
        if ($parsed === null || $parsed['terminal'] !== null) {
            return $refused('invalid_' . $checkpointName . '_checkpoint_commands');
        }
        foreach ($parsed['non_terminal'] as $command) {
            if (($command['await'] ?? null) === 'started') {
                return $refused('child_start_turn_not_at_checkpoint');
            }
            if (isset($command['cancellation_scope_id'])
                && ! WorkerProtocolVersion::supportsCancellationScopeMembership($protocolVersion)) {
                return $refused('operation_scope_requires_protocol_1_20');
            }
            // A wait closes a turn, a local report reconstructs an executed
            // callback, and selection cancellation requires activity fencing.
            // None belongs in this retained-claim preparation prefix.
            if (in_array($command['type'], ['record_local_activity', 'open_condition_wait',
                'open_signal_wait', 'cancel_selection_operation'], true)) {
                return $refused('invalid_' . $checkpointName . '_checkpoint_commands');
            }
        }
        try {
            $fingerprint = hash('sha256', json_encode($parsed['non_terminal'], JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return $refused('invalid_' . $checkpointName . '_checkpoint_commands');
        }
        /** @var WorkflowTask|null $snapshot */
        $snapshot = ConfiguredV2Models::query('task_model', WorkflowTask::class)->find($taskId);
        if ($snapshot === null) {
            return $refused('task_not_found');
        }

        // Checkpointed commands are metered like a completion (#930); each
        // retried transaction attempt starts a fresh meter and stage.
        try {
            return self::meteredTransaction(function () use (
                $snapshot,
                $taskId,
                $leaseOwner,
                $workflowTaskAttempt,
                $checkpointId,
                $startSequence,
                $parsed,
                $fingerprint,
                $refused,
                $group,
                $scopePrefix,
                $checkpointName,
                $protocolVersion,
                $conditionWaitResolutionClockWaitId,
            ): array {
                /** @var WorkflowRun|null $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->lockForUpdate()
                    ->find($snapshot->workflow_run_id);
                /** @var WorkflowTask|null $task */
                $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)->lockForUpdate()->find($taskId);
                if ($run === null || $task === null || $task->workflow_run_id !== $run->id) {
                    return $refused('workflow_claim_not_found');
                }
                if ($task->task_type !== TaskType::Workflow || $task->status !== TaskStatus::Leased
                    || $task->lease_owner !== $leaseOwner || $task->attempt_count !== $workflowTaskAttempt) {
                    return $refused('workflow_claim_mismatch');
                }
                if ($task->lease_expires_at === null || now()->gte($task->lease_expires_at)) {
                    return $refused('workflow_claim_expired');
                }
                if ($run->status->isTerminal()) {
                    return $refused('run_closed');
                }
                if (($run->execution_deadline_at !== null && now()->gte($run->execution_deadline_at))
                    || ($run->run_deadline_at !== null && now()->gte($run->run_deadline_at))) {
                    return $refused('run_deadline_expired');
                }
                if (RunPayloadProtection::version($run) !== null) {
                    return $refused('payload_envelope_unsupported');
                }
                // The first retained checkpoint after a marked wait can carry its
                // confirmation. Without one, a signal resume must complete instead.
                if ($conditionWaitResolutionClockWaitId !== null
                    && ($task->payload[ConditionWaitResolutionClock::AUTHORING_FIELD] ?? null) !== true) {
                    return $refused('condition_wait_resolution_clock_authoring_required');
                }
                if ($conditionWaitResolutionClockWaitId === null
                    && ConditionWaitResolutionClock::hasPendingSignalWait($run, $task)) {
                    return $refused('condition_wait_resolution_clock_requires_completion');
                }
                $serviceError = $this->serviceOperationAuthorityError($run, $parsed['non_terminal'], $startSequence);
                if ($serviceError !== null) {
                    return $refused($serviceError);
                }
                $payload = is_array($task->payload) ? $task->payload : [];
                $receiptKey = $scopePrefix ? 'portable_scope_checkpoint'
                    : ($group ? 'portable_local_group_checkpoint' : 'portable_local_checkpoint');
                $receipt = $payload[$receiptKey] ?? null;
                if (is_array($receipt) && ($receipt['checkpoint_id'] ?? null) === $checkpointId) {
                    if (($receipt['workflow_task_attempt'] ?? null) !== $workflowTaskAttempt
                        || ($receipt['lease_owner'] ?? null) !== $leaseOwner
                        || ($receipt['start_sequence'] ?? null) !== $startSequence
                        || ($receipt['fingerprint'] ?? null) !== $fingerprint
                        || ($receipt[ConditionWaitResolutionClock::CLAIM_WAIT_FIELD] ?? null)
                            !== $conditionWaitResolutionClockWaitId) {
                        return $refused($checkpointName . '_checkpoint_mismatch');
                    }
                    // This receipt proves prefix commit, not permission to start
                    // application code. Preparation still checks cancellation.
                    if (! $group && ($receipt['next_sequence'] ?? null) === $startSequence + count(
                        $parsed['non_terminal']
                    )) {
                        // Repair an older update-tail cursor from its original
                        // commands, without replaying them or using later history.
                        $receipt['next_sequence'] = self::retainedPrefixNextSequence(
                            $parsed['non_terminal'],
                            $receipt['next_sequence'],
                        );
                    }
                    return [
                        ...$receipt,
                        'checkpointed' => true,
                        'duplicate' => true,
                        'reason' => null,
                    ];
                }
                if ($run->cancellation_request_command_id !== null) {
                    $delivery = $run->historyEvents()
                        ->where('event_type', HistoryEventType::CooperativeCancellationDelivered)
                        ->where('workflow_command_id', $run->cancellation_request_command_id)
                        ->first();
                    $cleanup = PortableLocalActivityCleanup::snapshot($run, [
                        'request_id' => $run->cancellation_request_command_id,
                        'delivery_history_event_id' => $delivery?->id,
                    ], $startSequence);
                    if ($cleanup === null) {
                        // An atomic local group can prove scoped cleanup on every
                        // member. Ordinary prefixes still need root delivery.
                        if (! $group || $parsed['non_terminal'] === []) {
                            return $refused('cancellation_requested');
                        }
                        foreach ($parsed['non_terminal'] as $offset => $command) {
                            if ($command['type'] !== 'prepare_local_activity') {
                                return $refused('cancellation_requested');
                            }
                            $memberCleanup = PortableLocalActivityCleanup::snapshot(
                                $run,
                                $command['cancellation_cleanup'] ?? null,
                                $startSequence + $offset,
                                $command['cancellation_scope_id'] ?? CancellationScopeHistory::ROOT_SCOPE_ID,
                            );
                            if (! PortableLocalActivityCleanup::belongsToRunRequest($run, $memberCleanup)) {
                                return $refused('cancellation_requested');
                            }
                        }
                    }
                    if (now()->gte($run->cancellation_deadline_at)) {
                        return $refused('cancellation_deadline_expired');
                    }
                }
                $sequence = WorkflowStepHistory::nextDurableCommandSequence($run);
                if ($sequence !== $startSequence) {
                    return $refused($checkpointName . '_checkpoint_sequence_mismatch');
                }
                $scopeError = $this->validateCancellationScopeMembership($run, $parsed['non_terminal'], $sequence);
                if ($scopeError !== null) {
                    return $refused($scopeError);
                }
                $invalidUpdate = $this->validateUpdateCommands($run, $task, $parsed['non_terminal']);
                if ($invalidUpdate !== null) {
                    return $refused($invalidUpdate);
                }
                if (! self::parallelCommandsMatchSequences($parsed['non_terminal'], $sequence, $run)) {
                    return $refused('invalid_' . $checkpointName . '_checkpoint_commands');
                }
                // Validate every local scope/cleanup member before creating any sibling.
                foreach ($parsed['non_terminal'] as $offset => $command) {
                    if ($command['type'] !== 'prepare_local_activity') {
                        continue;
                    }
                    if (! CancellationScopeHistory::isRecordedBefore(
                        $run,
                        $command['cancellation_scope_id'] ?? CancellationScopeHistory::ROOT_SCOPE_ID,
                        $sequence + $offset,
                    )) {
                        return $refused('local_activity_scope_not_recorded');
                    }
                    $cleanup = PortableLocalActivityCleanup::snapshot(
                        $run,
                        $command['cancellation_cleanup'] ?? null,
                        $sequence + $offset,
                        $command['cancellation_scope_id'] ?? CancellationScopeHistory::ROOT_SCOPE_ID,
                    );
                    if ((isset($command['cancellation_cleanup']) && $cleanup === null)
                        || ($run->cancellation_request_command_id !== null
                            && ! PortableLocalActivityCleanup::belongsToRunRequest($run, $cleanup))
                        || ($run->cancellation_request_command_id === null && isset($command['cancellation_cleanup']) && ! isset($cleanup['scope_id']))) {
                        return $refused('local_activity_cleanup_authority_mismatch');
                    }
                    if ($cleanup !== null && now()->gte(PortableLocalActivityCleanup::snapshotDeadline($cleanup))) {
                        return $refused(isset($cleanup['scope_id']) ? 'local_activity_cleanup_deadline_expired' : 'cancellation_deadline_expired');
                    }
                    if (isset($cleanup['scope_id']) && now()->gte(
                        PortableLocalActivityCleanup::currentDeadline($run, $cleanup)
                    )) {
                        return $refused('local_activity_cleanup_authority_expired');
                    }
                }
                $this->recordAppliedSignalForSignalResume($run, $task);
                $this->recordSatisfiedConditionWait(
                    $run,
                    $task,
                    $parsed['non_terminal'],
                    confirmedWaitId: $conditionWaitResolutionClockWaitId,
                    closesSuccessfully: false,
                );
                $createdTaskIds = [];
                $localActivities = [];
                foreach ($parsed['non_terminal'] as $command) {
                    if ($command['type'] === 'prepare_local_activity') {
                        $execution = PortableLocalActivityPreparation::admitGroupMember(
                            $run,
                            $task,
                            $sequence,
                            [
                                ...$command,
                                'type' => 'record_local_activity',
                            ],
                            $checkpointId,
                            $fingerprint
                        );
                        $localActivities[] = [
                            'sequence' => $sequence,
                            'activity_execution_id' => $execution->id,
                        ];
                        ++$sequence;
                        continue;
                    }
                    $sequence = $this->applyNonTerminalCommand(
                        $run,
                        $task,
                        $command,
                        $sequence,
                        $createdTaskIds,
                        $protocolVersion,
                    );
                }
                // Command application can update task payload (for example signal
                // consumption). Preserve that state rather than the old snapshot.
                $payload = is_array($task->payload) ? $task->payload : [];
                $receipt = [
                    'checkpoint_id' => $checkpointId,
                    'task_id' => $taskId,
                    'workflow_run_id' => $run->id,
                    'workflow_task_attempt' => $workflowTaskAttempt,
                    'lease_owner' => $leaseOwner,
                    'lease_expires_at' => $task->lease_expires_at->toISOString(),
                    'start_sequence' => $startSequence,
                    'next_sequence' => $group ? $sequence : self::retainedPrefixNextSequence(
                        $parsed['non_terminal'],
                        $sequence
                    ),
                    'fingerprint' => $fingerprint,
                    ...($conditionWaitResolutionClockWaitId === null ? [] : [
                        ConditionWaitResolutionClock::CLAIM_WAIT_FIELD => $conditionWaitResolutionClockWaitId,
                    ]),
                    'created_task_ids' => $createdTaskIds,
                    'recorded_at' => now()
                        ->toISOString(),
                    ...($group ? [
                        'local_activities' => $localActivities,
                    ] : []),
                ];
                $task->forceFill([
                    'payload' => [
                        ...$payload,
                        $receiptKey => $receipt,
                        ...($conditionWaitResolutionClockWaitId === null ? [] : [
                            ConditionWaitResolutionClock::CONFIRMED_FIELD => ConditionWaitResolutionClock::taskConfirmation(
                                $task,
                                $conditionWaitResolutionClockWaitId,
                            ),
                        ]),
                    ],
                ])->save();

                return [
                    ...$receipt,
                    'checkpointed' => true,
                    'duplicate' => false,
                    'reason' => null,
                ];
            }, 5);
        } catch (ServiceOperationAuthorizationException|ConditionOccurrenceDeadlineConflict|ConditionWaitResolutionClockRefused|ChildWorkflowIdUnavailable $refusal) {
            return $refused($refusal->getMessage());
        } catch (HistoryTransactionLimitExceededException $refusal) {
            return $refused(self::meterRefusalReason($refusal));
        }
    }

    /**
     * Update outcomes do not consume yielded-workflow identities. Keep the
     * existing positions within a mixed batch, but omit its trailing update
     * outcomes from the cursor a retained prefix returns to its next caller.
     *
     * @param list<array{type: string, ...}> $commands
     */
    private static function retainedPrefixNextSequence(array $commands, int $sequence): int
    {
        for ($offset = count($commands) - 1; $offset >= 0; --$offset) {
            if (! in_array($commands[$offset]['type'], ['complete_update', 'fail_update'], true)) {
                break;
            }
            --$sequence;
        }

        return $sequence;
    }

    /**
     * Local descriptors have no fabricated outcomes. Validate their common
     * activity grammar with a scheduling shadow, then restore admission-only
     * descriptors. Ordinary task completion does not recognize this command.
     * Selection groups remain refused until their stop-policy path is qualified.
     * @param list<array{type: string, ...}> $commands
     * @return array{non_terminal: list<array{type: string, ...}>, terminal: null}|null
     */
    private static function parsePreparedLocalGroupCommands(array $commands): ?array
    {
        $shadows = [];
        $locals = [];
        try {
            foreach ($commands as $offset => $command) {
                if (! is_array($command)) {
                    return null;
                }
                if (($command['type'] ?? null) === 'prepare_local_activity') {
                    $local = PortableLocalActivityPreparation::normalizeDescriptor([
                        ...$command,
                        'type' => 'record_local_activity',
                    ]);
                    if (($local['parallel_group_path'] ?? []) === []) {
                        return null;
                    }
                    foreach ($local['parallel_group_path'] as $entry) {
                        if (($entry['parallel_group_mode'] ?? 'all') !== 'all') {
                            return null;
                        }
                    }
                    $locals[$offset] = [
                        ...$local,
                        'type' => 'prepare_local_activity',
                    ];
                    unset($local['execution_mode'], $local['cancellation_cleanup'], $local['cancellation_scope_id']);
                    $command = [
                        ...$local,
                        'type' => 'schedule_activity',
                    ];
                }
                $shadows[] = $command;
            }
            if ($locals === []) {
                return null;
            }
            $normalized = WorkflowCommandNormalizer::normalize(
                $shadows,
                PortableLocalActivityPreparation::MINIMUM_PROTOCOL_VERSION
            );
            foreach ($normalized as $command) {
                foreach ($command['parallel_group_path'] ?? [] as $entry) {
                    if (($entry['parallel_group_mode'] ?? 'all') !== 'all') {
                        return null;
                    }
                }
            }
        } catch (ValidationException|InvalidArgumentException) {
            return null;
        }
        $parsed = self::parseCommands($normalized);
        if ($parsed === null || $parsed['terminal'] !== null
            || count($parsed['non_terminal']) !== count($commands)) {
            return null;
        }
        foreach ($locals as $offset => $local) {
            $parsed['non_terminal'][$offset] = $local;
        }
        return $parsed;
    }

    /**
     * @param array{type: string, result?: string|null, payload_codec?: string|null} $command
     */
    private function applyWorkflowCompletion(WorkflowRun $run, WorkflowTask $task, array $command): void
    {
        if ($this->executor->finishPortableCooperativeCancellation($run, $task)) {
            return;
        }
        $outputCodec = is_string($command['payload_codec'] ?? null) && $command['payload_codec'] !== ''
            ? $command['payload_codec']
            : ($run->payload_codec ?? CodecRegistry::defaultCodec());
        $result = self::storedWorkerPayload($command['result'] ?? null, $outputCodec, $run);
        $resultCodec = $result === null ? null : $outputCodec;
        $abandonedActivities = ClosingRunOpenWork::settle($run, $task);

        $run->forceFill([
            'status' => RunStatus::Completed,
            'closed_reason' => 'completed',
            'output' => $result,
            'output_payload_codec' => $resultCodec,
            'closed_at' => now(),
            'last_progress_at' => now(),
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowCompleted, array_filter([
            'output' => $result === null
                ? null
                : ExternalPayloads::historyValue(
                    $result,
                    $outputCodec,
                    is_string($run->namespace) ? $run->namespace : null,
                ),
            'payload_codec' => $resultCodec,
            ClosingRunOpenWork::ABANDONED_ACTIVITIES => $abandonedActivities === [] ? null : $abandonedActivities,
        ], static fn (mixed $value): bool => $value !== null), $task);

        PendingUpdateCloser::closeForTerminalRun($run, $task);

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        LifecycleEventDispatcher::workflowCompleted($run);

        ParentClosePolicyEnforcer::enforce($run);

        $this->dispatchParentResumeTasksForRun($run);

        if (self::isChildWorkflowRun($run)) {
            self::projectRunBestEffort($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY, 'child_workflow_completion');
        } else {
            self::projectRun($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY);
        }
    }

    /**
     * @param array{
     *     type: string,
     *     message: string,
     *     exception_class?: string,
     *     exception_type?: string,
     *     exception?: array<string, mixed>,
     *     non_retryable?: bool,
     *     failed_step_sequence?: int,
     *     failed_activity_execution_id?: string
     * } $command
     */
    private function applyWorkflowFailure(WorkflowRun $run, WorkflowTask $task, array $command): void
    {
        if ($this->executor->finishPortableCooperativeCancellation($run, $task)) {
            return;
        }
        $structuredException = self::normalizeExceptionPayload($command['exception'] ?? null) ?? [];
        $message = self::normalizeOptionalString($command['message'] ?? null)
            ?? self::normalizeOptionalString($structuredException['message'] ?? null)
            ?? 'External workflow task failed';
        $exceptionClass = self::normalizeOptionalString($structuredException['class'] ?? null)
            ?? self::normalizeOptionalString($command['exception_class'] ?? null)
            ?? RuntimeException::class;
        $exceptionType = self::normalizeOptionalString($structuredException['type'] ?? null)
            ?? self::normalizeOptionalString($command['exception_type'] ?? null);
        $exceptionMessage = self::normalizeOptionalString($structuredException['message'] ?? null)
            ?? $message;

        $failureCategory = FailureFactory::classifyFromStrings('terminal', 'workflow_run', $exceptionClass, $message);
        $nonRetryable = (bool) ($command['non_retryable'] ?? FailureFactory::isNonRetryableFromStrings(
            $exceptionClass
        ));
        $claimedSequence = $command['failed_step_sequence'] ?? null;
        $claimedActivityId = $command['failed_activity_execution_id'] ?? null;
        $lastEvent = is_int($claimedSequence) && $claimedSequence > 0
            && is_string($claimedActivityId) && $claimedActivityId !== ''
                ? WorkflowHistoryEvent::query()
                    ->where('workflow_run_id', $run->id)
                    ->orderByDesc('sequence')
                    ->first()
                : null;
        $lastPayload = $lastEvent instanceof WorkflowHistoryEvent && is_array($lastEvent->payload)
            ? $lastEvent->payload
            : [];
        $failedActivityBoundary = $lastEvent instanceof WorkflowHistoryEvent
            && $lastEvent->event_type === HistoryEventType::ActivityFailed
            && ($lastPayload['sequence'] ?? null) === $claimedSequence
            && ($lastPayload['activity_execution_id'] ?? null) === $claimedActivityId;

        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->create([
            'workflow_run_id' => $run->id,
            'source_kind' => 'workflow_run',
            'source_id' => $run->id,
            'propagation_kind' => 'terminal',
            'failure_category' => $failureCategory->value,
            'non_retryable' => $nonRetryable,
            'handled' => false,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'file' => '',
            'line' => 0,
            'trace_preview' => '',
        ]);

        $abandonedActivities = ClosingRunOpenWork::settle($run, $task);

        $run->forceFill([
            'status' => RunStatus::Failed,
            'closed_reason' => 'failed',
            'closed_at' => now(),
            'last_progress_at' => now(),
        ])->save();

        $failurePayload = [
            'failure_id' => $failure->id,
            'source_kind' => 'workflow_run',
            'source_id' => $run->id,
            'failure_category' => $failureCategory->value,
            'non_retryable' => $nonRetryable,
            'exception_type' => $exceptionType,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'exception' => array_replace([
                'class' => $exceptionClass,
                'type' => $exceptionType,
                'message' => $exceptionMessage,
                'code' => 0,
                'file' => '',
                'line' => 0,
                'trace' => [],
                'properties' => [],
            ], $structuredException),
        ];
        if ($failedActivityBoundary) {
            $failurePayload['failed_step_sequence'] = $claimedSequence;
            $failurePayload['failed_step_kind'] = 'activity';
        }
        if ($abandonedActivities !== []) {
            $failurePayload[ClosingRunOpenWork::ABANDONED_ACTIVITIES] = $abandonedActivities;
        }
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowFailed, $failurePayload, $task);

        PendingUpdateCloser::closeForTerminalRun($run, $task);

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'lease_expires_at' => null,
        ])->save();

        LifecycleEventDispatcher::workflowFailed($run, $exceptionClass, $message);
        LifecycleEventDispatcher::failureRecorded(
            $run,
            (string) $failure->id,
            'workflow_run',
            (string) $run->id,
            $exceptionClass,
            $message,
        );

        ParentClosePolicyEnforcer::enforce($run);

        $this->dispatchParentResumeTasksForRun($run);

        if (self::isChildWorkflowRun($run)) {
            self::projectRunBestEffort($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY, 'child_workflow_failure');
        } else {
            self::projectRun($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY);
        }
    }

    /**
     * @param list<array{type: string, ...}> $nonTerminalCommands
     * @param list<string> $createdTaskIds
     */
    private function markRunWaiting(
        WorkflowRun $run,
        WorkflowTask $task,
        array $nonTerminalCommands,
        array &$createdTaskIds,
        ?WorkflowHistoryEvent $conditionResumeEvent = null,
        ?WorkflowHistoryEvent $childStartTurn = null,
    ): void {
        $run->forceFill([
            'status' => RunStatus::Waiting,
            'last_progress_at' => now(),
        ])->save();

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        // A received wait can resolve after this worker read its history.
        // Offer that signal a turn while fencing the one this task attempted.
        $nextMessageTask = PendingMessageTask::createForRun($run, self::workflowSignalIdForTask($task));

        if ($nextMessageTask instanceof WorkflowTask) {
            $createdTaskIds[] = $nextMessageTask->id;
        }

        $this->createPendingChildResumeTask($run, $task, $createdTaskIds);

        if ($conditionResumeEvent !== null
            && ! WorkflowTask::query()->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Workflow->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->exists()) {
            $replayTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => WorkflowTaskPayload::forConditionResolution($conditionResumeEvent),
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);
            $createdTaskIds[] = $replayTask->id;
        }

        // A ready root task can read the new history. A leased task may
        // have already read history, and an update task executes its handler.
        if ($childStartTurn !== null && ! ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->where('workflow_run_id', $run->id)
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->whereNull('payload->workflow_update_id')
            ->exists()) {
            $startTask = ConfiguredV2Models::query('task_model', WorkflowTask::class)->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => WorkflowTaskPayload::forChildStart($childStartTurn),
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);
            $createdTaskIds[] = $startTask->id;
        }

        if (self::commandsIncludeChildWorkflowStart($nonTerminalCommands)) {
            self::projectRunBestEffort($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY, 'child_workflow_parent_wait');
        } else {
            self::projectRun($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY);
        }
    }

    /**
     * Child closure cannot change the history already held by a leased worker.
     * Record the claim's history position on that task and offer newer child
     * outcomes one replay after completion, without modifying the leased task
     * from child closure or admitting a second concurrent workflow task.
     *
     * @param list<string> $createdTaskIds
     */
    private function createPendingChildResumeTask(WorkflowRun $run, WorkflowTask $task, array &$createdTaskIds): void
    {
        if (self::hasOpenWorkflowTask($run->id)) {
            return;
        }

        $payload = is_array($task->payload) ? $task->payload : [];
        $claimedSequence = $payload['history_sequence_at_claim'] ?? null;
        $query = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->whereIn('event_type', array_map(
                static fn (HistoryEventType $type): string => $type->value,
                ChildRunHistory::resolutionEventTypes(),
            ));

        if (is_int($claimedSequence)) {
            $query->where('sequence', '>', $claimedSequence);
        }

        // An older claim has no recorded prefix. One conservative replay is
        // safe; its next claim records the current prefix and cannot spin.

        foreach ($query->orderBy('sequence')->get() as $resolution) {
            $parallelPath = ParallelChildGroup::metadataPathFromPayload($resolution->payload);
            $childStatus = ChildRunHistory::resolvedStatus($resolution);
            if ($parallelPath !== [] && $childStatus instanceof RunStatus
                && ! ParallelChildGroup::shouldWakeParentOnChildClosure(
                    $run,
                    $parallelPath,
                    $childStatus,
                    lockHistoryForUpdate: true,
                )) {
                continue;
            }

            $resumeTask = ConfiguredV2Models::query('task_model', WorkflowTask::class)->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => WorkflowTaskPayload::forChildResolution($resolution),
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);
            $createdTaskIds[] = $resumeTask->id;

            return;
        }
    }

    /**
     * @param list<array{type: string, ...}> $commands
     */
    private static function commandsIncludeChildWorkflowStart(array $commands): bool
    {
        foreach ($commands as $command) {
            if (($command['type'] ?? null) === 'start_child_workflow') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{type: string, ...}> $nonTerminalCommands
     */
    private function waitingRunCanAdvanceFromSignal(WorkflowRun $run, array $nonTerminalCommands): bool
    {
        $latestOpenedWait = null;

        foreach ($nonTerminalCommands as $command) {
            $type = $command['type'] ?? null;

            if (in_array($type, ['open_condition_wait', 'open_signal_wait'], true)) {
                $latestOpenedWait = 'signal';
            } elseif (in_array($type, ['schedule_activity', 'start_timer', 'start_child_workflow'], true)) {
                $latestOpenedWait = 'non_signal';
            }
        }

        if ($latestOpenedWait !== null) {
            return $latestOpenedWait === 'signal';
        }

        return self::hasOpenSignalAdvanceableWait($run);
    }

    private static function hasOpenSignalAdvanceableWait(WorkflowRun $run): bool
    {
        foreach (ConditionWaits::forRun($run) as $wait) {
            if (($wait['status'] ?? null) === 'open' && ($wait['source_status'] ?? null) !== 'timeout_fired') {
                return true;
            }
        }

        foreach (SignalWaits::forRun($run) as $wait) {
            if (($wait['status'] ?? null) === 'open') {
                return true;
            }
        }

        return false;
    }

    /**
     * Store a payload from a worker command the way it is persisted, then
     * apply the payload size limit embedded mode applies (#865). A refusal
     * throws before anything else in the completion is written.
     */
    private static function storedWorkerPayload(mixed $payload, string $codec, WorkflowRun $run): ?string
    {
        if (! is_string($payload)) {
            return null;
        }

        $stored = ExternalPayloads::externalizeForNamespace(
            $payload,
            $codec,
            is_string($run->namespace) ? $run->namespace : null,
        );
        StructuralLimits::guardPayloadSize($stored);

        return $stored;
    }

    private static function workflowSignalIdForTask(WorkflowTask $task): ?string
    {
        $payload = is_array($task->payload) ? $task->payload : [];
        $signalId = $payload['workflow_signal_id'] ?? $payload['resume_source_id'] ?? null;

        return is_string($signalId) && $signalId !== ''
            ? $signalId
            : null;
    }

    private static function isSignalResumeTask(WorkflowTask $task): bool
    {
        $payload = is_array($task->payload) ? $task->payload : [];

        return ($payload['resume_source_kind'] ?? null) === 'workflow_signal'
            && self::workflowSignalIdForTask($task) !== null
            && self::nonEmptyString($payload['signal_name'] ?? null) !== null;
    }

    private function recordAppliedSignalForSignalResume(WorkflowRun $run, WorkflowTask $task): void
    {
        $taskPayload = is_array($task->payload) ? $task->payload : [];

        if (($taskPayload['resume_source_kind'] ?? null) !== 'workflow_signal') {
            return;
        }

        $signalId = self::nonEmptyString($taskPayload['workflow_signal_id'] ?? null)
            ?? self::nonEmptyString($taskPayload['resume_source_id'] ?? null);
        $signalWaitId = self::nonEmptyString($taskPayload['signal_wait_id'] ?? null);
        $signalName = self::nonEmptyString($taskPayload['signal_name'] ?? null);

        if ($signalId === null || $signalName === null) {
            return;
        }

        /** @var WorkflowSignal|null $signal */
        $signal = ConfiguredV2Models::query('signal_model', WorkflowSignal::class)
            ->whereKey($signalId)
            ->where('workflow_run_id', $run->id)
            ->first();

        if (! $signal instanceof WorkflowSignal || $signal->signal_name !== $signalName) {
            return;
        }

        if ($signal->status === SignalStatus::Applied) {
            return;
        }

        /** @var WorkflowHistoryEvent|null $opened */
        $opened = $signalWaitId === null
            ? null
            : ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
                ->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::SignalWaitOpened->value)
                ->get()
                ->first(static function (WorkflowHistoryEvent $event) use ($signalWaitId, $signalName): bool {
                    return ($event->payload['signal_wait_id'] ?? null) === $signalWaitId
                        && ($event->payload['signal_name'] ?? null) === $signalName;
                });

        // A signal admitted before a wait was committed still carries its
        // buffered identity. Delivery consumes the active wait, so persist
        // that authored occurrence for the next cold replay as well.
        if (! $opened instanceof WorkflowHistoryEvent && str_starts_with($signalWaitId ?? '', 'signal-command:')) {
            $activeWaitId = SignalWaits::openWaitIdForName($run->fresh(['historyEvents']) ?? $run, $signalName);
            if ($activeWaitId !== null) {
                $opened = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
                    ->where('workflow_run_id', $run->id)
                    ->where('event_type', HistoryEventType::SignalWaitOpened->value)
                    ->get()
                    ->first(
                        static fn (WorkflowHistoryEvent $event): bool => ($event->payload['signal_wait_id'] ?? null) === $activeWaitId
                    );
                $signalWaitId = $activeWaitId;
            }
        }

        $openedPayload = $opened instanceof WorkflowHistoryEvent && is_array($opened->payload)
            ? $opened->payload
            : [];
        $sequence = is_int($openedPayload['sequence'] ?? null)
            ? (int) $openedPayload['sequence']
            : null;

        if ($sequence === null && ! UnprojectedSignalDelivery::allows($run, $signal)) {
            return;
        }

        if ($signalWaitId !== null && ScopedWaitCancellation::cancelled($run, 'signal', $signalWaitId)) {
            // Keep the received signal bytes, but deny this cancelled occurrence.
            return;
        }

        $alreadyApplied = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalApplied->value)
            ->get()
            ->contains(static function (WorkflowHistoryEvent $event) use ($signalId): bool {
                return ($event->payload['signal_id'] ?? null) === $signalId;
            });

        if ($alreadyApplied) {
            return;
        }

        /** @var WorkflowCommand|null $command */
        $command = ConfiguredV2Models::query('command_model', WorkflowCommand::class)
            ->whereKey($signal->workflow_command_id)
            ->where('workflow_instance_id', $run->workflow_instance_id)
            ->where('workflow_run_id', $run->id)
            ->where('command_type', CommandType::Signal->value)
            ->first();

        $appliedAt = now();

        if ($command instanceof WorkflowCommand) {
            $command->forceFill([
                'applied_at' => $appliedAt,
            ])->save();
        }

        $signal->forceFill([
            'signal_wait_id' => $signalWaitId,
            'status' => SignalStatus::Applied->value,
            'workflow_sequence' => $sequence,
            'applied_at' => $appliedAt,
            'closed_at' => $appliedAt,
        ])->save();

        if ($command instanceof WorkflowCommand && $command->message_sequence !== null) {
            MessageStreamCursor::advanceCursor($run, (int) $command->message_sequence, $task);
        }

        $value = self::signalValueFromRecord($signal, $run);

        if ($sequence !== null && $signalWaitId !== null) {
            $this->cancelOpenSignalTimer($run, $task, $sequence, $signalWaitId);
        }

        $parallelPath = ParallelChildGroup::metadataPathFromPayload($openedPayload);
        $parallelMetadata = ParallelChildGroup::payloadForPath($parallelPath);
        $payloadCodec = $run->payload_codec ?? CodecRegistry::defaultCodec();
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $storedValue = ExternalPayloads::externalizeForNamespace(
            Serializer::serializeWithCodec($payloadCodec, $value),
            $payloadCodec,
            $namespace,
        );
        $appliedEvent = WorkflowHistoryEvent::record($run, HistoryEventType::SignalApplied, array_filter([
            'workflow_command_id' => $signal->workflow_command_id,
            'signal_id' => $signal->id,
            'signal_name' => $signalName,
            'signal_wait_id' => $signalWaitId,
            'sequence' => $sequence,
            'value' => ExternalPayloads::historyValue($storedValue, $payloadCodec, $namespace),
            ...$parallelMetadata,
        ], static fn (mixed $payloadValue): bool => $payloadValue !== null), $task, $command);
        ParallelChildGroup::claimSelectionWinner($run, $parallelPath, 'signal', $appliedEvent);
    }

    /**
     * Signals can be accepted while a workflow task is already leased. In that
     * case the signal path cannot create a second workflow task. Completing
     * the leased task only enqueues the pending signal when the workflow is
     * now parked at a wait that signal history can advance.
     *
     * @param list<string> $createdTaskIds
     */
    private function createPendingSignalResumeTask(
        WorkflowRun $run,
        array &$createdTaskIds,
        ?string $alreadyAttemptedSignalId = null,
    ): void {
        if (self::hasOpenWorkflowTask($run->id)) {
            return;
        }

        /** @var \Illuminate\Support\Collection<int, WorkflowSignal> $signals */
        $signals = WorkflowSignal::query()
            ->where('workflow_run_id', $run->id)
            ->where('status', SignalStatus::Received->value)
            ->whereNull('closed_at')
            ->orderByRaw('CASE WHEN command_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('command_sequence')
            ->orderBy('received_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $freshRun = $run->fresh(['historyEvents']) ?? $run;
        $hasAdvanceableConditionWait = self::hasAdvanceableConditionWait($freshRun);
        $openSignalWaitsById = self::openSignalWaitsById($freshRun);

        $eligibleSignals = $signals
            ->filter(
                static fn (WorkflowSignal $candidate): bool => self::signalCanAdvanceOpenWait(
                    $candidate,
                    $hasAdvanceableConditionWait,
                    $openSignalWaitsById,
                )
            )
            ->values();

        /** @var WorkflowSignal|null $signal */
        $signal = null;
        $afterAttemptedSignal = $alreadyAttemptedSignalId === null;

        foreach ($eligibleSignals as $candidate) {
            if ($afterAttemptedSignal) {
                $signal = $candidate;
                break;
            }

            if ($candidate->id === $alreadyAttemptedSignalId) {
                $afterAttemptedSignal = true;
            }
        }

        if (! $afterAttemptedSignal) {
            $signal = $eligibleSignals->first();
        }

        if (! $signal instanceof WorkflowSignal) {
            return;
        }

        $now = now();
        $clock = ConditionWaitResolutionClock::openMarkedWait($freshRun) === null ? null : $now;
        /** @var WorkflowTask $signalTask */
        $signalTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $now,
            'payload' => WorkflowTaskPayload::forSignal($signal, $clock),
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        $createdTaskIds[] = $signalTask->id;
    }

    /**
     * @param array<string, string> $openSignalWaitsById
     */
    private static function signalCanAdvanceOpenWait(
        WorkflowSignal $signal,
        bool $hasAdvanceableConditionWait,
        array $openSignalWaitsById,
    ): bool {
        if ($hasAdvanceableConditionWait) {
            return true;
        }

        $signalWaitId = self::nonEmptyString($signal->signal_wait_id);

        return $signalWaitId !== null
            && ($openSignalWaitsById[$signalWaitId] ?? null) === $signal->signal_name;
    }

    private static function hasAdvanceableConditionWait(WorkflowRun $run): bool
    {
        foreach (ConditionWaits::forRun($run) as $wait) {
            if (($wait['status'] ?? null) === 'open' && ($wait['source_status'] ?? null) !== 'timeout_fired') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private static function openSignalWaitsById(WorkflowRun $run): array
    {
        $waits = [];

        foreach (SignalWaits::forRun($run) as $wait) {
            if (($wait['status'] ?? null) !== 'open') {
                continue;
            }

            $signalWaitId = self::nonEmptyString($wait['signal_wait_id'] ?? null);
            $signalName = self::nonEmptyString($wait['signal_name'] ?? null);

            if ($signalWaitId !== null && $signalName !== null) {
                $waits[$signalWaitId] = $signalName;
            }
        }

        return $waits;
    }

    private static function hasOpenWorkflowTask(string $runId): bool
    {
        return WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', TaskType::Workflow->value)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->exists();
    }

    /**
     * Apply a single non-terminal command and return the next sequence number.
     *
     * @param array{type: string, ...} $command
     * @param list<string> $createdTaskIds
     */
    private function applyNonTerminalCommand(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds,
        string $protocolVersion,
        ?WorkflowHistoryEvent &$childStartTurn = null,
    ): int {
        return match ($command['type']) {
            'cancel_selection_operation' => $this->applyCancelSelectionOperation($run, $task, $command, $sequence),
            'schedule_activity' => $this->applyScheduleActivity($run, $task, $command, $sequence, $createdTaskIds),
            'start_timer' => $this->applyStartTimer($run, $task, $command, $sequence, $createdTaskIds),
            'start_child_workflow' => $this->applyStartChildWorkflow(
                $run,
                $task,
                $command,
                $sequence,
                $createdTaskIds,
                $childStartTurn,
            ),
            'start_service_operation' => $this->applyStartServiceOperation(
                $run,
                $task,
                $command,
                $sequence,
                $createdTaskIds,
                $protocolVersion,
            ),
            'complete_update' => $this->applyCompleteUpdate($run, $task, $command, $sequence),
            'fail_update' => $this->applyFailUpdate($run, $task, $command, $sequence),
            'record_side_effect' => $this->applyRecordSideEffect($run, $task, $command, $sequence),
            'record_local_activity' => $this->applyRecordLocalActivity($run, $task, $command, $sequence),
            'record_version_marker' => $this->applyRecordVersionMarker($run, $task, $command, $sequence),
            'upsert_memo' => $this->applyUpsertMemo($run, $task, $command, $sequence),
            'upsert_search_attributes' => $this->applyUpsertSearchAttributes($run, $task, $command, $sequence),
            'open_condition_wait' => $this->applyOpenConditionWait($run, $task, $command, $sequence, $createdTaskIds),
            'open_signal_wait' => $this->applyOpenSignalWait($run, $task, $command, $sequence, $createdTaskIds),
            default => $sequence,
        };
    }

    /**
     * Explicitly cancel one non-winning selection member without consuming a
     * new workflow operation sequence. The durable cancellation marker makes
     * retries idempotent and keeps replay independent of transport retries.
     *
     * @param array<string, mixed> $command
     */
    private function applyCancelSelectionOperation(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
    ): int {
        $groupId = $command['selection_group_id'];
        $memberBase = $command['member_base_sequence'];

        $existing = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionOperationCancelled->value)
            ->get()
            ->first(static fn (WorkflowHistoryEvent $event): bool =>
                ($event->payload['selection_group_id'] ?? null) === $groupId
                && ($event->payload['member_base_sequence'] ?? null) === $memberBase);
        if ($existing instanceof WorkflowHistoryEvent) {
            return $sequence;
        }

        $winner = WorkflowHistoryEvent::query()
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SelectionResolved->value)
            ->get()
            ->first(static fn (WorkflowHistoryEvent $event): bool =>
                ($event->payload['selection_group_id'] ?? null) === $groupId);
        if (! $winner instanceof WorkflowHistoryEvent
            || ($winner->payload['member_base_sequence'] ?? null) === $memberBase) {
            return $sequence;
        }

        $member = $this->selectionCancellationMember($run, $command);
        if ($member === null) {
            return $sequence;
        }

        if (ParallelChildGroup::selectionMemberIsTerminal(
            $run,
            $memberBase,
            $command['member_size'],
            $member['kind'],
        )) {
            return $sequence;
        }

        $cancelled = false;
        for ($offset = 0; $offset < $command['member_size']; ++$offset) {
            $cancelled = $this->cancelSelectionLeaf($run, $task, $memberBase + $offset) || $cancelled;
        }
        if (! $cancelled) {
            return $sequence;
        }

        WorkflowHistoryEvent::record($run, HistoryEventType::SelectionOperationCancelled, [
            'selection_group_id' => $groupId,
            'member_key' => $command['member_key'],
            'member_index' => $command['member_index'],
            'member_base_sequence' => $memberBase,
            'member_size' => $command['member_size'],
            'operation_kind' => $member['kind'],
            'operation_identity' => $member['identity'],
            'cancelled_at' => now()
                ->toJSON(),
        ], $task);

        return $sequence;
    }

    /**
     * @param list<array{type: string, ...}> $commands
     */
    private function selectionCancellationCommandsAreValid(WorkflowRun $run, array $commands): bool
    {
        foreach ($commands as $command) {
            if (($command['type'] ?? null) !== 'cancel_selection_operation') {
                continue;
            }

            $member = $this->selectionCancellationMember($run, $command);
            if ($member === null
                || $command['operation_kind'] !== $member['kind']
                || $command['operation_identity'] !== $member['identity']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Derive cancellation authority from the durable member-opening history.
     * Worker-provided kind and identity are assertions, never authority.
     *
     * @param array<string, mixed> $command
     * @return array{kind: string, identity: string}|null
     */
    private function selectionCancellationMember(WorkflowRun $run, array $command): ?array
    {
        /** @var array<int, array{kind: string, identity: string, priority: int}> $openings */
        $openings = [];
        $nested = false;
        $memberBase = $command['member_base_sequence'];
        $memberSize = $command['member_size'];

        $events = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->get();

        foreach ($events as $event) {
            if (! $event instanceof WorkflowHistoryEvent) {
                continue;
            }

            $path = $event->payload['parallel_group_path'] ?? null;
            if (! is_array($path)) {
                continue;
            }

            $selectionDepth = null;
            foreach ($path as $depth => $entry) {
                if (is_array($entry) && self::selectionEntryMatchesCommand($entry, $command)) {
                    $selectionDepth = $depth;
                    break;
                }
            }
            if (! is_int($selectionDepth)) {
                continue;
            }

            $eventSequence = $event->payload['sequence'] ?? null;
            if (! is_int($eventSequence)
                || $eventSequence < $memberBase
                || $eventSequence >= $memberBase + $memberSize) {
                continue;
            }

            $opening = self::selectionOpeningIdentity($event);
            if ($opening === null) {
                continue;
            }

            if (! isset($openings[$eventSequence])
                || $opening['priority'] > $openings[$eventSequence]['priority']) {
                $openings[$eventSequence] = $opening;
            }
            $nested = $nested || count($path) > $selectionDepth + 1;
        }

        if (count($openings) !== $memberSize) {
            return null;
        }

        if ($nested || $memberSize > 1) {
            return [
                'kind' => 'group',
                'identity' => sprintf('group:%d:%d', $memberBase, $memberSize),
            ];
        }

        $opening = $openings[$memberBase] ?? null;

        return $opening === null ? null : [
            'kind' => $opening['kind'],
            'identity' => $opening['identity'],
        ];
    }

    /** @param array<string, mixed> $entry
     *  @param array<string, mixed> $command
     */
    private static function selectionEntryMatchesCommand(array $entry, array $command): bool
    {
        return ($entry['parallel_group_mode'] ?? 'all') === 'select'
            && ($entry['parallel_group_id'] ?? null) === $command['selection_group_id']
            && ($entry['selection_member_key'] ?? null) === $command['member_key']
            && ($entry['selection_member_index'] ?? null) === $command['member_index']
            && ($entry['selection_member_base_sequence'] ?? null) === $command['member_base_sequence']
            && ($entry['selection_member_size'] ?? null) === $command['member_size'];
    }

    /**
     * @return array{kind: string, identity: string, priority: int}|null
     */
    private static function selectionOpeningIdentity(WorkflowHistoryEvent $event): ?array
    {
        $descriptor = match ($event->event_type) {
            HistoryEventType::ActivityScheduled => ['activity', 'activity_execution_id', 10],
            HistoryEventType::ChildWorkflowScheduled => ['child', 'child_workflow_run_id', 10],
            HistoryEventType::TimerScheduled => ['timer', 'timer_id', 1],
            HistoryEventType::SignalWaitOpened => ['signal', 'signal_wait_id', 20],
            HistoryEventType::ConditionWaitOpened => ['condition', 'condition_wait_id', 20],
            default => null,
        };
        if ($descriptor === null) {
            return null;
        }

        [$kind, $field, $priority] = $descriptor;
        $identity = self::nonEmptyString($event->payload[$field] ?? null);

        return $identity === null ? null : [
            'kind' => $kind,
            'identity' => $identity,
            'priority' => $priority,
        ];
    }

    private function cancelSelectionLeaf(WorkflowRun $run, WorkflowTask $task, int $sequence): bool
    {
        /** @var ActivityExecution|null $execution */
        $execution = ActivityExecution::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $sequence)
            ->first();
        if ($execution instanceof ActivityExecution && in_array($execution->status, [
            ActivityStatus::Pending,
            ActivityStatus::Running,
        ], true)) {
            /** @var WorkflowTask|null $activityTask */
            $activityTask = WorkflowTask::query()
                ->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Activity->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->get()
                ->first(static fn (WorkflowTask $candidate): bool =>
                    ($candidate->payload['activity_execution_id'] ?? null) === $execution->id);
            ActivityCancellation::record($run, $execution, $activityTask);

            return true;
        }

        /** @var WorkflowTimer|null $timer */
        $timer = WorkflowTimer::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $sequence)
            ->where('status', TimerStatus::Pending->value)
            ->first();
        if ($timer instanceof WorkflowTimer) {
            $timer->forceFill([
                'status' => TimerStatus::Cancelled,
            ])->save();
            TimerCancellation::record($run, $timer, $task);
            WorkflowTask::query()
                ->where('workflow_run_id', $run->id)
                ->where('task_type', TaskType::Timer->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->get()
                ->filter(static fn (WorkflowTask $candidate): bool =>
                    ($candidate->payload['timer_id'] ?? null) === $timer->id)
                ->each(static fn (WorkflowTask $candidate) => $candidate->forceFill([
                    'status' => TaskStatus::Cancelled,
                    'lease_expires_at' => null,
                ])->save());

            return true;
        }

        $childRun = ChildRunHistory::childRunForSequence($run, $sequence);
        if ($childRun instanceof WorkflowRun && in_array($childRun->status, [
            RunStatus::Pending,
            RunStatus::Running,
            RunStatus::Waiting,
        ], true)) {
            $result = app(WorkflowControlPlane::class)->cancel($childRun->workflow_instance_id, [
                'reason' => 'Cancelled by durable selection handle.',
            ]);

            return ($result['accepted'] ?? false) === true;
        }

        $run->unsetRelation('historyEvents');
        foreach (SignalWaits::forRun($run, replayCompatible: true) as $wait) {
            if (($wait['sequence'] ?? null) === $sequence && ($wait['status'] ?? null) === 'open') {
                return true;
            }
        }

        $run->unsetRelation('historyEvents');
        foreach (ConditionWaits::forRun($run) as $wait) {
            if (($wait['sequence'] ?? null) === $sequence && ($wait['status'] ?? null) === 'open') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{type: string, ...}> $commands
     */
    private function validateUpdateCommands(WorkflowRun $run, WorkflowTask $task, array $commands): ?string
    {
        $taskPayload = is_array($task->payload) ? $task->payload : [];
        $taskUpdateId = self::nonEmptyString($taskPayload['workflow_update_id'] ?? null);
        $taskCommandId = self::nonEmptyString($taskPayload['workflow_command_id'] ?? null);
        $seen = [];

        foreach ($commands as $command) {
            if (! in_array($command['type'] ?? null, ['complete_update', 'fail_update'], true)) {
                continue;
            }

            $updateId = self::nonEmptyString($command['update_id'] ?? null);

            if ($updateId === null || isset($seen[$updateId])) {
                return 'invalid_commands';
            }

            if ($taskUpdateId !== null && $taskUpdateId !== $updateId) {
                return 'invalid_commands';
            }

            /** @var WorkflowUpdate|null $update */
            $update = ConfiguredV2Models::query('update_model', WorkflowUpdate::class)
                ->lockForUpdate()
                ->whereKey($updateId)
                ->where('workflow_run_id', $run->id)
                ->first();

            if (! $update instanceof WorkflowUpdate || $update->status !== UpdateStatus::Accepted) {
                return 'invalid_commands';
            }

            if (UpdateCommandGate::blockingSignal(
                $run,
                $update->command_sequence,
                $taskCommandId,
            ) instanceof WorkflowCommand) {
                return 'invalid_commands';
            }

            $seen[$updateId] = true;
        }

        return null;
    }

    /**
     * External SDKs resolve condition waits by replaying signal history, then
     * either re-opening the wait or advancing to the next command. When a signal
     * resume advances, make that resolution explicit in history for replay and
     * Waterline instead of leaving only SignalReceived as an implicit cue.
     *
     * A worker confirms a marked wait in the task that first runs past it.
     * That can be a timer, update or activity task as well as a signal task.
     * Without a candidate bound to the wait, the satisfaction has no clock.
     *
     * @param list<array{type: string, ...}> $commands
     */
    private function recordSatisfiedConditionWait(
        WorkflowRun $run,
        WorkflowTask $task,
        array $commands,
        ?string $confirmedWaitId,
        bool $closesSuccessfully,
    ): ?WorkflowHistoryEvent {
        $taskPayload = is_array($task->payload) ? $task->payload : [];
        $signalResume = ($taskPayload['resume_source_kind'] ?? null) === 'workflow_signal';

        // A retained checkpoint already settled this task's confirmation, for
        // every later claim of the task. Omitting it records nothing more.
        // Any further confirmation, of that wait or another, is refused.
        if (ConditionWaitResolutionClock::confirmedByTask($task) !== []) {
            if ($confirmedWaitId !== null) {
                throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_wait_mismatch');
            }
            return null;
        }

        if (! $signalResume && $confirmedWaitId === null) {
            return null;
        }

        // Concurrent branches can leave another wait open after this one.
        $wait = $confirmedWaitId === null
            ? $this->latestOpenConditionWait($run)
            : $this->openConditionWait($run, $confirmedWaitId);

        if ($wait === null) {
            if ($confirmedWaitId !== null) {
                throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_wait_mismatch');
            }
            return null;
        }

        /** @var WorkflowHistoryEvent|null $opened */
        $opened = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->get()
            ->first(static fn (WorkflowHistoryEvent $event): bool =>
                ($event->payload['condition_wait_id'] ?? null) === $wait['condition_wait_id']);
        $parallelPath = ParallelChildGroup::metadataPathFromPayload(
            $opened instanceof WorkflowHistoryEvent && is_array($opened->payload) ? $opened->payload : [],
        );
        $parallelMetadata = ParallelChildGroup::payloadForPath($parallelPath);
        $occurrenceId = $wait['condition_wait_occurrence_id'];
        $reopened = false;
        foreach ($commands as $command) {
            if ($occurrenceId !== null && $command['type'] === 'open_condition_wait'
                && ($command['condition_wait_occurrence_id'] ?? null) === $occurrenceId) {
                $reopened = true;
                break;
            }
        }
        $marked = ($opened?->payload[ConditionWaitResolutionClock::POLICY_FIELD] ?? null)
            === ConditionWaitResolutionClock::POLICY;
        $claimSequence = $taskPayload['history_sequence_at_claim'] ?? null;
        if ($confirmedWaitId !== null && (! $marked || $reopened || $parallelPath !== [] || $occurrenceId === null
            || ! is_int($claimSequence) || $opened->sequence > $claimSequence)) {
            throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_wait_mismatch');
        }

        if ($marked && $confirmedWaitId === null) {
            // Version markers beside the same-occurrence reopen pin the signal
            // view the predicate read. The only terminal allowed is fail_workflow.
            $advancing = array_filter(
                $commands,
                static fn (array $command): bool => $command['type'] !== 'record_version_marker',
            );
            if ($closesSuccessfully || ($commands !== [] && (! $reopened || count($advancing) !== 1))) {
                throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_confirmation_required');
            }
            $this->markConditionWaitSignalConsumed($run, $task, $wait);
            return null;
        }

        if ($signalResume) {
            $this->markConditionWaitSignalConsumed($run, $task, $wait);
        }
        $clock = $confirmedWaitId !== null
            && ($taskPayload[ConditionWaitResolutionClock::CLAIM_WAIT_FIELD] ?? null) === $confirmedWaitId
                ? ($taskPayload[ConditionWaitResolutionClock::CLOCK_FIELD] ?? null)
                : null;
        $satisfiedEvent = WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitSatisfied, array_filter([
            'condition_wait_id' => $wait['condition_wait_id'],
            'condition_wait_occurrence_id' => $wait['condition_wait_occurrence_id'],
            'condition_key' => $wait['condition_key'],
            'condition_definition_fingerprint' => $wait['condition_definition_fingerprint'],
            'sequence' => $wait['sequence'],
            'timer_id' => $wait['timer_id'],
            'timeout_seconds' => $wait['timeout_seconds'],
            ...($signalResume ? [
                'workflow_signal_id' => self::nonEmptyString($taskPayload['workflow_signal_id'] ?? null),
                'signal_name' => self::nonEmptyString($taskPayload['signal_name'] ?? null),
                'signal_wait_id' => self::nonEmptyString($taskPayload['signal_wait_id'] ?? null),
            ] : []),
            ConditionWaitResolutionClock::CLOCK_FIELD => ConditionWaitResolutionClock::read(
                $clock
            ) === null ? null : $clock,
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null), $task);
        $selectionResolved = ! $reopened
            && ParallelChildGroup::claimSelectionWinner($run, $parallelPath, 'condition', $satisfiedEvent);

        $this->cancelOpenConditionTimer($run, $task, $wait);

        // A bare confirmation lets the next claim replay the settled wait
        // before it prepares any retained-claim work.
        return $selectionResolved || ($marked && $commands === []) ? $satisfiedEvent : null;
    }

    /**
     * @param array{sequence: int|null} $wait
     */
    private function markConditionWaitSignalConsumed(WorkflowRun $run, WorkflowTask $task, array $wait): void
    {
        $taskPayload = is_array($task->payload) ? $task->payload : [];
        $signalId = self::nonEmptyString($taskPayload['workflow_signal_id'] ?? null)
            ?? self::nonEmptyString($taskPayload['resume_source_id'] ?? null);
        $signalName = self::nonEmptyString($taskPayload['signal_name'] ?? null);
        $sequence = is_int($wait['sequence'] ?? null)
            ? (int) $wait['sequence']
            : null;

        if ($signalId === null || $signalName === null || $sequence === null) {
            return;
        }

        /** @var WorkflowSignal|null $signal */
        $signal = ConfiguredV2Models::query('signal_model', WorkflowSignal::class)
            ->whereKey($signalId)
            ->where('workflow_run_id', $run->id)
            ->first();

        if (! $signal instanceof WorkflowSignal || $signal->signal_name !== $signalName) {
            return;
        }

        if ($signal->status === SignalStatus::Applied) {
            return;
        }

        /** @var WorkflowCommand|null $command */
        $command = ConfiguredV2Models::query('command_model', WorkflowCommand::class)
            ->whereKey($signal->workflow_command_id)
            ->where('workflow_instance_id', $run->workflow_instance_id)
            ->where('workflow_run_id', $run->id)
            ->where('command_type', CommandType::Signal->value)
            ->first();

        $appliedAt = now();

        if ($command instanceof WorkflowCommand) {
            $command->forceFill([
                'applied_at' => $appliedAt,
            ])->save();
        }

        $signal->forceFill([
            'status' => SignalStatus::Applied->value,
            'workflow_sequence' => $sequence,
            'applied_at' => $appliedAt,
            'closed_at' => $appliedAt,
        ])->save();

        if ($command instanceof WorkflowCommand && $command->message_sequence !== null) {
            MessageStreamCursor::advanceCursor($run, (int) $command->message_sequence, $task);
        }
    }

    /**
     * @return array{
     *     condition_wait_id: string,
     *     condition_wait_occurrence_id: string|null,
     *     condition_key: string|null,
     *     condition_definition_fingerprint: string|null,
     *     sequence: int|null,
     *     status: string,
     *     source_status: string,
     *     timeout_seconds: int|null,
     *     timer_id: string|null
     * }|null
     */
    private function latestOpenConditionWait(WorkflowRun $run): ?array
    {
        $open = $this->openConditionWaits($run);

        if ($open === []) {
            return null;
        }

        usort(
            $open,
            static fn (array $left, array $right): int => ((int) ($left['sequence'] ?? 0))
                <=> ((int) ($right['sequence'] ?? 0)),
        );

        /** @var array{
         *     condition_wait_id: string,
         *     condition_wait_occurrence_id: string|null,
         *     condition_key: string|null,
         *     condition_definition_fingerprint: string|null,
         *     sequence: int|null,
         *     status: string,
         *     source_status: string,
         *     timeout_seconds: int|null,
         *     timer_id: string|null
         * } $wait
         */
        $wait = end($open);

        return $wait;
    }

    /**
     * @return array{
     *     condition_wait_id: string,
     *     condition_wait_occurrence_id: string|null,
     *     condition_key: string|null,
     *     condition_definition_fingerprint: string|null,
     *     sequence: int|null,
     *     status: string,
     *     source_status: string,
     *     timeout_seconds: int|null,
     *     timer_id: string|null
     * }|null
     */
    private function openConditionWait(WorkflowRun $run, string $conditionWaitId): ?array
    {
        foreach ($this->openConditionWaits($run) as $wait) {
            if ($wait['condition_wait_id'] === $conditionWaitId) {
                return $wait;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openConditionWaits(WorkflowRun $run): array
    {
        return array_values(array_filter(
            ConditionWaits::forRun($run),
            static fn (array $wait): bool => ($wait['status'] ?? null) === 'open'
                && ($wait['source_status'] ?? null) !== 'timeout_fired'
                && self::nonEmptyString($wait['condition_wait_id'] ?? null) !== null,
        ));
    }

    /**
     * @param array{timer_id: string|null} $wait
     */
    private function cancelOpenConditionTimer(WorkflowRun $run, WorkflowTask $task, array $wait): void
    {
        $timerId = self::nonEmptyString($wait['timer_id'] ?? null);

        if ($timerId === null) {
            return;
        }

        /** @var WorkflowTimer|null $timer */
        $timer = ConfiguredV2Models::query('timer_model', WorkflowTimer::class)
            ->whereKey($timerId)
            ->where('workflow_run_id', $run->id)
            ->first();

        if (! $timer instanceof WorkflowTimer || $timer->status !== TimerStatus::Pending) {
            return;
        }

        $timer->forceFill([
            'status' => TimerStatus::Cancelled,
        ])->save();

        TimerCancellation::record($run, $timer, $task);

        ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->where('workflow_run_id', $run->id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->where('payload->timer_id', $timer->id)
            ->get()
            ->each(static function (WorkflowTask $timerTask): void {
                $timerTask->forceFill([
                    'status' => TaskStatus::Cancelled,
                    'lease_expires_at' => null,
                    'last_error' => null,
                ])->save();
            });
    }

    private function cancelOpenSignalTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $signalWaitId,
    ): void {
        /** @var WorkflowTimer|null $timer */
        $timer = ConfiguredV2Models::query('timer_model', WorkflowTimer::class)
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $sequence)
            ->where('status', TimerStatus::Pending->value)
            ->first();

        if (! $timer instanceof WorkflowTimer) {
            return;
        }

        $hasSignalTimeoutHistory = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::TimerScheduled->value)
            ->get()
            ->contains(static function (WorkflowHistoryEvent $event) use ($signalWaitId, $timer): bool {
                return ($event->payload['timer_id'] ?? null) === $timer->id
                    && ($event->payload['timer_kind'] ?? null) === 'signal_timeout'
                    && ($event->payload['signal_wait_id'] ?? null) === $signalWaitId;
            });

        if (! $hasSignalTimeoutHistory) {
            return;
        }

        $timer->forceFill([
            'status' => TimerStatus::Cancelled,
        ])->save();

        TimerCancellation::record($run, $timer, $task);

        ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->where('workflow_run_id', $run->id)
            ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
            ->where('payload->timer_id', $timer->id)
            ->get()
            ->each(static function (WorkflowTask $timerTask): void {
                $timerTask->forceFill([
                    'status' => TaskStatus::Cancelled,
                    'lease_expires_at' => null,
                    'last_error' => null,
                ])->save();
            });
    }

    private static function signalValueFromRecord(WorkflowSignal $signal, WorkflowRun $run): mixed
    {
        $codec = self::nonEmptyString($signal->payload_codec)
            ?? $run->payload_codec
            ?? CodecRegistry::defaultCodec();
        $serialized = ExternalPayloads::payloadBlob(
            $signal->arguments,
            $codec,
            is_string($run->namespace) ? $run->namespace : null,
        );

        if ($serialized === null) {
            return true;
        }

        $arguments = Serializer::unserializeWithCodec($codec, $serialized);

        if (! is_array($arguments)) {
            return $arguments;
        }

        $arguments = is_string($signal->arguments) && ExternalPayloads::isStoredReference($signal->arguments)
            ? RunCommandContract::acceptedSignalArguments($run, $signal->signal_name, $arguments)
            : array_values($arguments);

        if ($arguments === []) {
            return true;
        }

        return count($arguments) === 1 ? $arguments[0] : $arguments;
    }

    /**
     * @param array{type: string, update_id: string, result?: string|null, payload_codec?: string|null} $command
     */
    private function applyCompleteUpdate(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
    ): int {
        /** @var WorkflowUpdate $update */
        $update = ConfiguredV2Models::query('update_model', WorkflowUpdate::class)
            ->lockForUpdate()
            ->whereKey($command['update_id'])
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        /** @var WorkflowCommand|null $workflowCommand */
        $workflowCommand = $update->workflow_command_id === null
            ? null
            : ConfiguredV2Models::query('command_model', WorkflowCommand::class)
                ->whereKey($update->workflow_command_id)
                ->where('workflow_instance_id', $run->workflow_instance_id)
                ->where('workflow_run_id', $run->id)
                ->where('command_type', CommandType::Update->value)
                ->first();

        $fallbackCodec = self::payloadCodecForUpdate($update, $run);
        $payloadCodec = self::payloadCodecForCommand($command) ?? $fallbackCodec;
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $result = self::storedWorkerPayload($command['result'] ?? null, $payloadCodec, $run);
        $now = now();

        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateApplied, [
            'workflow_command_id' => $workflowCommand?->id,
            'update_id' => $update->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => $update->update_name,
            'arguments' => $update->arguments,
            'sequence' => $sequence,
        ], $task, $workflowCommand);

        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateCompleted, [
            'workflow_command_id' => $workflowCommand?->id,
            'update_id' => $update->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => $update->update_name,
            'sequence' => $sequence,
            'result' => self::historyPayloadValue($result, $payloadCodec, $namespace, $fallbackCodec),
        ], $task, $workflowCommand);

        $update->forceFill([
            'workflow_sequence' => $sequence,
            'status' => UpdateStatus::Completed->value,
            'outcome' => CommandOutcome::UpdateCompleted->value,
            'result' => $result,
            'applied_at' => $now,
            'closed_at' => $now,
        ])->save();

        if ($workflowCommand instanceof WorkflowCommand) {
            $workflowCommand->forceFill([
                'outcome' => CommandOutcome::UpdateCompleted->value,
                'applied_at' => $now,
            ])->save();

            if ($workflowCommand->message_sequence !== null) {
                MessageStreamCursor::advanceCursor($run, (int) $workflowCommand->message_sequence, $task);
            }
        }

        return $sequence + 1;
    }

    /**
     * @param array{
     *     type: string,
     *     update_id: string,
     *     message: string,
     *     exception_class?: string,
     *     exception_type?: string,
     *     non_retryable?: bool
     * } $command
     */
    private function applyFailUpdate(WorkflowRun $run, WorkflowTask $task, array $command, int $sequence): int
    {
        /** @var WorkflowUpdate $update */
        $update = ConfiguredV2Models::query('update_model', WorkflowUpdate::class)
            ->lockForUpdate()
            ->whereKey($command['update_id'])
            ->where('workflow_run_id', $run->id)
            ->firstOrFail();

        /** @var WorkflowCommand|null $workflowCommand */
        $workflowCommand = $update->workflow_command_id === null
            ? null
            : ConfiguredV2Models::query('command_model', WorkflowCommand::class)
                ->whereKey($update->workflow_command_id)
                ->where('workflow_instance_id', $run->workflow_instance_id)
                ->where('workflow_run_id', $run->id)
                ->where('command_type', CommandType::Update->value)
                ->first();

        $message = self::normalizeRequiredString($command['message'] ?? null) ?? 'External update failed';
        $exceptionClass = self::normalizeOptionalString($command['exception_class'] ?? null) ?? RuntimeException::class;
        $exceptionType = self::normalizeOptionalString($command['exception_type'] ?? null);
        $failureCategory = FailureFactory::classifyFromStrings('update', 'workflow_command', $exceptionClass, $message);
        $nonRetryable = (bool) ($command['non_retryable'] ?? FailureFactory::isNonRetryableFromStrings(
            $exceptionClass
        ));

        /** @var WorkflowFailure $failure */
        $failure = WorkflowFailure::query()->create([
            'workflow_run_id' => $run->id,
            'source_kind' => $workflowCommand instanceof WorkflowCommand ? 'workflow_command' : 'workflow_update',
            'source_id' => $workflowCommand?->id ?? $update->id,
            'propagation_kind' => 'update',
            'failure_category' => $failureCategory->value,
            'non_retryable' => $nonRetryable,
            'handled' => false,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'file' => '',
            'line' => 0,
            'trace_preview' => '',
        ]);

        $exceptionPayload = [
            'class' => $exceptionClass,
            'type' => $exceptionType,
            'message' => $message,
            'code' => 0,
            'file' => '',
            'line' => 0,
            'trace' => [],
            'properties' => [],
        ];

        WorkflowHistoryEvent::record($run, HistoryEventType::UpdateCompleted, [
            'workflow_command_id' => $workflowCommand?->id,
            'update_id' => $update->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'update_name' => $update->update_name,
            'sequence' => $sequence,
            'failure_id' => $failure->id,
            'failure_category' => $failureCategory->value,
            'non_retryable' => $nonRetryable,
            'exception_type' => $exceptionType,
            'exception_class' => $exceptionClass,
            'message' => $message,
            'code' => 0,
            'exception' => $exceptionPayload,
        ], $task, $workflowCommand);

        $now = now();

        $update->forceFill([
            'workflow_sequence' => $sequence,
            'status' => UpdateStatus::Failed->value,
            'outcome' => CommandOutcome::UpdateFailed->value,
            'failure_id' => $failure->id,
            'failure_message' => $message,
            'applied_at' => $now,
            'closed_at' => $now,
        ])->save();

        if ($workflowCommand instanceof WorkflowCommand) {
            $workflowCommand->forceFill([
                'outcome' => CommandOutcome::UpdateFailed->value,
                'applied_at' => $now,
            ])->save();

            if ($workflowCommand->message_sequence !== null) {
                MessageStreamCursor::advanceCursor($run, (int) $workflowCommand->message_sequence, $task);
            }
        }

        return $sequence + 1;
    }

    /**
     * @param array<string, mixed> $command
     */
    private static function activityOptionsFromCommand(array $command): ?ActivityOptions
    {
        $retryPolicy = is_array($command['retry_policy'] ?? null) ? $command['retry_policy'] : [];
        $hasOptions = $retryPolicy !== []
            || array_key_exists('start_to_close_timeout', $command)
            || array_key_exists('schedule_to_start_timeout', $command)
            || array_key_exists('schedule_to_close_timeout', $command)
            || array_key_exists('heartbeat_timeout', $command)
            || array_key_exists('worker_session', $command);

        if (! $hasOptions) {
            return null;
        }

        return new ActivityOptions(
            connection: self::nonEmptyString($command['connection'] ?? null),
            queue: self::nonEmptyString($command['queue'] ?? null),
            maxAttempts: is_int($retryPolicy['max_attempts'] ?? null) ? (int) $retryPolicy['max_attempts'] : null,
            backoff: is_array($retryPolicy['backoff_seconds'] ?? null) ? $retryPolicy['backoff_seconds'] : null,
            startToCloseTimeout: is_int($command['start_to_close_timeout'] ?? null)
                ? (int) $command['start_to_close_timeout']
                : null,
            scheduleToStartTimeout: is_int($command['schedule_to_start_timeout'] ?? null)
                ? (int) $command['schedule_to_start_timeout']
                : null,
            scheduleToCloseTimeout: is_int($command['schedule_to_close_timeout'] ?? null)
                ? (int) $command['schedule_to_close_timeout']
                : null,
            heartbeatTimeout: is_int($command['heartbeat_timeout'] ?? null)
                ? (int) $command['heartbeat_timeout']
                : null,
            nonRetryableErrorTypes: is_array($retryPolicy['non_retryable_error_types'] ?? null)
                ? $retryPolicy['non_retryable_error_types']
                : [],
            workerSession: self::workerSessionOptionsFromCommand($command['worker_session'] ?? null),
        );
    }

    private static function workerSessionOptionsFromCommand(mixed $value): ?WorkerSessionOptions
    {
        if (! is_array($value)) {
            return null;
        }

        $sessionId = self::nonEmptyString($value['session_id'] ?? null);

        if ($sessionId === null) {
            return null;
        }

        return new WorkerSessionOptions(
            sessionId: $sessionId,
            connection: self::nonEmptyString($value['connection'] ?? null),
            queue: self::nonEmptyString($value['queue'] ?? null),
            requirements: is_array($value['requirements'] ?? null) ? array_values($value['requirements']) : [],
            leaseSeconds: is_int($value['lease_seconds'] ?? null) ? (int) $value['lease_seconds'] : null,
            ttlSeconds: is_int($value['ttl_seconds'] ?? null) ? (int) $value['ttl_seconds'] : null,
            maxConcurrentActivities: is_int($value['max_concurrent_activities'] ?? null)
                ? (int) $value['max_concurrent_activities']
                : null,
            createIfMissing: is_bool($value['create_if_missing'] ?? null) ? (bool) $value['create_if_missing'] : true,
            allowReacquireAfterFailure: is_bool($value['allow_reacquire_after_failure'] ?? null)
                ? (bool) $value['allow_reacquire_after_failure']
                : true,
        );
    }

    /**
     * @param array{
     *     type: string,
     *     activity_type: string,
     *     arguments?: string|null,
     *     payload_codec?: string|null,
     *     connection?: string|null,
     *     queue?: string|null,
     *     retry_policy?: array<string, mixed>,
     *     start_to_close_timeout?: int,
     *     schedule_to_start_timeout?: int,
     *     schedule_to_close_timeout?: int,
     *     heartbeat_timeout?: int,
     *     worker_session?: array<string, mixed>
     * } $command
     * @param list<string> $createdTaskIds
     */
    private function applyScheduleActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds,
    ): int {
        // The embedded executor's pending-count limit holds for external
        // workers too (#933), checked before anything is written.
        StructuralLimits::guardPendingActivities($run);
        $activityType = $command['activity_type'];
        $payloadCodec = is_string($command['payload_codec'] ?? null) && $command['payload_codec'] !== ''
            ? $command['payload_codec']
            : ($run->payload_codec ?? CodecRegistry::defaultCodec());
        $arguments = self::storedWorkerPayload($command['arguments'] ?? null, $payloadCodec, $run);
        $connection = $command['connection'] ?? $run->connection;
        $queue = $command['queue'] ?? $run->queue;
        $options = self::activityOptionsFromCommand($command);
        $scheduleDeadlineAt = $options?->scheduleToStartTimeout !== null
            ? now()
                ->addSeconds($options->scheduleToStartTimeout)
            : null;
        $scheduleToCloseDeadlineAt = $options?->scheduleToCloseTimeout !== null
            ? now()
                ->addSeconds($options->scheduleToCloseTimeout)
            : null;
        $retryPolicy = ActivityRetryPolicy::snapshotExternal(
            is_array($command['retry_policy'] ?? null) ? $command['retry_policy'] : null,
            $options,
        );
        $activityOptions = $options?->toSnapshot();
        if (isset($command['cancellation_policy']) || isset($command['cancellation_scope_id'])) {
            $activityOptions = [
                ...($activityOptions ?? []),
                ...(isset($command['cancellation_policy']) ? [
                    'cancellation_policy' => $command['cancellation_policy'],
                ] : []),
                ...(isset($command['cancellation_scope_id']) ? [
                    'cancellation_scope_id' => $command['cancellation_scope_id'],
                ] : []),
            ];
        }

        /** @var ActivityExecution $execution */
        $execution = ActivityExecution::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'activity_class' => $activityType,
            'activity_type' => $activityType,
            'status' => ActivityStatus::Pending->value,
            'attempt_count' => 0,
            'payload_codec' => $payloadCodec,
            'arguments' => $arguments,
            'connection' => $connection,
            'queue' => $queue,
            'retry_policy' => $retryPolicy,
            'activity_options' => $activityOptions,
            'schedule_deadline_at' => $scheduleDeadlineAt,
            'schedule_to_close_deadline_at' => $scheduleToCloseDeadlineAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, [
            'activity_execution_id' => $execution->id,
            'activity_class' => $activityType,
            'activity_type' => $activityType,
            'sequence' => $sequence,
            'activity' => ActivitySnapshot::fromExecution($execution),
            ...self::parallelMetadataForCommand($command),
        ], $task);

        /** @var WorkflowTask $activityTask */
        $activityTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => now(),
            'payload' => [
                'activity_execution_id' => $execution->id,
            ],
            'connection' => $connection,
            'queue' => $queue,
            'compatibility' => $run->compatibility,
            ...TaskSchedulingFields::forActivity($run, $execution),
        ]);

        $createdTaskIds[] = $activityTask->id;

        return $sequence + 1;
    }

    /**
     * @param array{type: string, delay_seconds: int} $command
     * @param list<string> $createdTaskIds
     */
    private function applyStartTimer(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds
    ): int {
        StructuralLimits::guardPendingTimers($run);
        $delaySeconds = max(0, (int) ($command['delay_seconds'] ?? 0));
        $fireAt = now()
            ->addSeconds($delaySeconds);

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Pending->value,
            'delay_seconds' => $delaySeconds,
            'fire_at' => $fireAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $delaySeconds,
            'fire_at' => $fireAt->toJSON(),
            ...(isset($command['cancellation_cleanup']) ? [
                'cancellation_cleanup' => PortableLocalActivityCleanup::snapshot(
                    $run,
                    $command['cancellation_cleanup'],
                    $sequence,
                    $command['cancellation_scope_id'],
                ),
            ] : []),
            ...self::operationScopeMetadata($command),
            ...self::parallelMetadataForCommand($command),
        ], $task);

        /** @var WorkflowTask $timerTask */
        $timerTask = WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Timer->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $fireAt,
            'payload' => [
                'timer_id' => $timer->id,
                ...self::operationScopeMetadata($command),
                ...self::parallelMetadataForCommand($command),
            ],
            'connection' => $run->connection,
            'queue' => $run->queue,
            'compatibility' => $run->compatibility,
        ]);

        $createdTaskIds[] = $timerTask->id;

        return $sequence + 1;
    }

    /**
     * @param array{type: string, endpoint_name: string, service_name: string, operation_name: string, request_payload?: string|null, payload_codec?: string|null, namespace?: string, caller_namespace?: string, service_call_id?: string, idempotency_key?: string, mode_override?: string, wait_for?: string, wait_timeout_seconds?: int, target_workflow_instance_id?: string, target_workflow_run_id?: string, connection?: string, queue?: string, business_key?: string, labels?: array<string, mixed>, memo?: array<string, mixed>, search_attributes?: array<string, mixed>, duplicate_start_policy?: string, metadata?: array<string, mixed>, request_payload_reference?: string, principal_subject?: string, principal_method?: string, principal_roles?: list<string>, principal_tenant?: string, principal_claims?: array<string, mixed>} $command
     * @param list<string> $createdTaskIds
     */
    private function applyStartServiceOperation(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds,
        string $protocolVersion,
    ): int {
        $payloadCodec = is_string($command['payload_codec'] ?? null) && $command['payload_codec'] !== ''
            ? $command['payload_codec']
            : ($run->payload_codec ?? CodecRegistry::defaultCodec());
        $options = $this->serviceOperationControlPlaneOptions(
            $run,
            $command,
            $sequence,
            $payloadCodec,
            $protocolVersion,
        );
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $requestPayload = isset($command['request_payload']) && is_string($command['request_payload'])
            ? ExternalPayloads::externalizeForNamespace($command['request_payload'], $payloadCodec, $namespace)
            : null;
        $surface = $this->serviceControlPlane()
            ->execute($command['endpoint_name'], $command['service_name'], $command['operation_name'], $options);

        $eventType = self::serviceOperationEventTypeForSurface($surface);
        $event = WorkflowHistoryEvent::record($run, $eventType, $this->serviceOperationEventPayload(
            $run,
            $sequence,
            $command,
            $surface,
            $eventType,
            $requestPayload,
            $payloadCodec,
        ), $task);

        if (self::serviceOperationEventIsWorkflowVisible($eventType, $command, $surface)) {
            /** @var WorkflowTask $resumeTask */
            $resumeTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => [
                    'resume_source_kind' => 'service_call',
                    'service_call_id' => self::nonEmptyString($surface['service_call_id'] ?? null),
                    'workflow_event_type' => $event->event_type->value,
                    'workflow_history_event_id' => $event->id,
                    'workflow_sequence' => $sequence,
                ],
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);

            $createdTaskIds[] = $resumeTask->id;
        }

        return $sequence + 1;
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    private function serviceOperationControlPlaneOptions(
        WorkflowRun $run,
        array $command,
        int $sequence,
        string $payloadCodec,
        string $protocolVersion,
    ): array {
        if (! isset($command['service_call_id'])) {
            $command['idempotency_key'] ??= $this->defaultServiceOperationIdempotencyKey($run, $sequence);
        }
        $metadata = is_array($command['metadata'] ?? null) ? $command['metadata'] : [];
        $metadata = [
            'caller_sdk_language' => self::metadataString($metadata, 'caller_sdk_language') ?? 'workflow-php',
            'caller_workflow_instance_id' => $run->workflow_instance_id,
            'caller_workflow_run_id' => $run->id,
            'workflow_sequence' => $sequence,
        ] + $metadata;

        $options = WorkflowServiceOperationAuthority::options($run, $command) + array_filter([
            'arguments' => $this->serviceOperationRequestArguments($command, $payloadCodec),
            'payload_blob' => self::nonEmptyString($command['request_payload'] ?? null),
            'payload_codec' => $payloadCodec,
            'service_call_id' => self::nonEmptyString($command['service_call_id'] ?? null),
            'idempotency_key' => self::nonEmptyString($command['idempotency_key'] ?? null),
            'mode_override' => self::nonEmptyString($command['mode_override'] ?? null),
            'wait_for' => self::nonEmptyString($command['wait_for'] ?? null),
            'wait_timeout_seconds' => is_int($command['wait_timeout_seconds'] ?? null)
                ? $command['wait_timeout_seconds']
                : null,
            'caller_workflow_instance_id' => $run->workflow_instance_id,
            'caller_workflow_run_id' => $run->id,
            'target_workflow_instance_id' => self::nonEmptyString($command['target_workflow_instance_id'] ?? null),
            'target_workflow_run_id' => self::nonEmptyString($command['target_workflow_run_id'] ?? null),
            'connection' => self::nonEmptyString($command['connection'] ?? null),
            'queue' => self::nonEmptyString($command['queue'] ?? null),
            'business_key' => self::nonEmptyString($command['business_key'] ?? null),
            'labels' => is_array($command['labels'] ?? null) ? $command['labels'] : null,
            'memo' => is_array($command['memo'] ?? null) ? $command['memo'] : null,
            'search_attributes' => is_array($command['search_attributes'] ?? null)
                ? $command['search_attributes']
                : null,
            'duplicate_start_policy' => self::nonEmptyString($command['duplicate_start_policy'] ?? null),
            'metadata' => $metadata,
            'request_payload_reference' => self::nonEmptyString($command['request_payload_reference'] ?? null),
        ], static fn (mixed $value): bool => $value !== null);

        if (WorkerProtocolVersion::supportsDurableServiceOperationScheduler($protocolVersion)) {
            $options = ServiceCallScheduler::withAfterCommitAuthority($options);
        }

        return $options;
    }

    /**
     * @param list<array{type: string, ...}> $commands
     */
    private function serviceOperationAuthorityError(WorkflowRun $run, array $commands, int $sequence): ?string
    {
        try {
            foreach ($commands as $command) {
                if ($command['type'] === 'start_service_operation') {
                    if (! isset($command['service_call_id'])) {
                        $command['idempotency_key'] ??= $this->defaultServiceOperationIdempotencyKey($run, $sequence);
                    }
                    WorkflowServiceOperationAuthority::options($run, $command);
                }
                if ($command['type'] !== 'cancel_selection_operation') {
                    ++$sequence;
                }
            }
        } catch (ServiceOperationAuthorizationException $exception) {
            return $exception->getMessage();
        }
        return null;
    }

    /**
     * @param array<string, mixed> $command
     */
    private function serviceOperationRequestArguments(array $command, string $payloadCodec): mixed
    {
        $payload = self::nonEmptyString($command['request_payload'] ?? null);

        if ($payload === null) {
            return null;
        }

        return Serializer::unserializeWithCodec($payloadCodec, $payload);
    }

    private function defaultServiceOperationIdempotencyKey(WorkflowRun $run, int $sequence): string
    {
        return implode(':', [
            'workflow-service-operation',
            $run->workflow_instance_id,
            $run->id,
            (string) $sequence,
        ]);
    }

    /**
     * @param array<string, mixed> $surface
     */
    private static function serviceOperationEventTypeForSurface(array $surface): HistoryEventType
    {
        if (($surface['retry_scheduled'] ?? false) === true) {
            return HistoryEventType::ServiceOperationScheduled;
        }

        $status = self::nonEmptyString($surface['status'] ?? null);

        return match ($status) {
            'completed' => HistoryEventType::ServiceCallCompleted,
            'failed' => HistoryEventType::ServiceCallFailed,
            'cancelled' => HistoryEventType::ServiceCallCancelled,
            default => ($surface['accepted'] ?? null) === false
                ? HistoryEventType::ServiceCallFailed
                : HistoryEventType::ServiceCallStarted,
        };
    }

    /**
     * @param array<string, mixed> $command
     * @param array<string, mixed> $surface
     */
    private static function serviceOperationEventIsWorkflowVisible(
        HistoryEventType $eventType,
        array $command,
        array $surface,
    ): bool {
        if (! in_array($eventType, [
            HistoryEventType::ServiceOperationScheduled,
            HistoryEventType::ServiceCallStarted,
        ], true)) {
            return true;
        }

        if ($eventType === HistoryEventType::ServiceOperationScheduled) {
            return self::nonEmptyString($command['wait_for'] ?? null) === 'accepted'
                || self::nonEmptyString($command['mode_override'] ?? null) === 'async'
                || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async';
        }

        return self::nonEmptyString($command['wait_for'] ?? null) === 'accepted'
            || self::nonEmptyString($command['mode_override'] ?? null) === 'async'
            || self::nonEmptyString($surface['wait_for'] ?? null) === 'accepted'
            || self::nonEmptyString($surface['operation_mode'] ?? null) === 'async';
    }

    /**
     * @param array<string, mixed> $command
     * @param array<string, mixed> $surface
     * @return array<string, mixed>
     */
    private function serviceOperationEventPayload(
        WorkflowRun $run,
        int $sequence,
        array $command,
        array $surface,
        HistoryEventType $eventType,
        ?string $requestPayload,
        string $payloadCodec,
    ): array {
        $responsePayload = $surface['response_payload'] ?? $surface['result_envelope'] ?? $surface['result'] ?? null;
        $payload = [
            'sequence' => $sequence,
            'service_call_id' => self::nonEmptyString($surface['service_call_id'] ?? null)
                ?? self::nonEmptyString($surface['id'] ?? null),
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'caller_workflow_instance_id' => $run->workflow_instance_id,
            'caller_workflow_run_id' => $run->id,
            'caller_sdk_language' => self::metadataString($command['metadata'] ?? null, 'caller_sdk_language')
                ?? 'workflow-php',
            'endpoint_name' => $command['endpoint_name'],
            'service_name' => $command['service_name'],
            'operation_name' => $command['operation_name'],
            'service_sdk_language' => self::metadataString($surface, 'service_sdk_language')
                ?? self::metadataString($command['metadata'] ?? null, 'service_sdk_language'),
            'request_payload' => ExternalPayloads::historyValue(
                $requestPayload,
                $payloadCodec,
                is_string($run->namespace) ? $run->namespace : null,
            ),
            'response_payload' => $responsePayload,
            'payload_codec' => $payloadCodec,
            'operation_mode' => self::nonEmptyString($surface['operation_mode'] ?? null)
                ?? self::nonEmptyString($command['mode_override'] ?? null),
            'wait_for' => self::nonEmptyString($surface['wait_for'] ?? null)
                ?? self::nonEmptyString($command['wait_for'] ?? null),
            'workflow_resume_on_admission' => $eventType === HistoryEventType::ServiceOperationScheduled
                ? self::serviceOperationEventIsWorkflowVisible($eventType, $command, $surface)
                : null,
            'status' => self::nonEmptyString($surface['status'] ?? null),
            'outcome' => self::nonEmptyString($surface['outcome'] ?? null),
            'resolved_binding_kind' => self::nonEmptyString($surface['resolved_binding_kind'] ?? null),
            'resolved_target_reference' => self::nonEmptyString($surface['resolved_target_reference'] ?? null),
            'linked_workflow_instance_id' => self::nonEmptyString($surface['linked_workflow_instance_id'] ?? null),
            'linked_workflow_run_id' => self::nonEmptyString($surface['linked_workflow_run_id'] ?? null),
            'linked_workflow_update_id' => self::nonEmptyString($surface['linked_workflow_update_id'] ?? null),
            'service_call' => $surface,
            'response_or_failure_surface' => $surface,
        ];

        if (($surface['accepted'] ?? null) === false || ($payload['status'] ?? null) === 'failed') {
            $failure = self::serviceOperationFailurePayload($surface);
            $payload += [
                'exception_type' => $failure['type'] ?? null,
                'exception_class' => $failure['class'] ?? RuntimeException::class,
                'message' => $failure['message'] ?? 'Service operation failed.',
                'code' => $failure['code'] ?? 0,
                'exception' => $failure,
            ];
        }

        if (($payload['status'] ?? null) === 'cancelled') {
            $payload += [
                'exception_type' => 'service_call_cancelled',
                'exception_class' => RuntimeException::class,
                'message' => self::nonEmptyString(
                    $surface['failure_message'] ?? null
                ) ?? 'Service operation cancelled.',
                'code' => 0,
                'exception' => [
                    'class' => RuntimeException::class,
                    'type' => 'service_call_cancelled',
                    'message' => self::nonEmptyString($surface['failure_message'] ?? null)
                        ?? 'Service operation cancelled.',
                    'code' => 0,
                ],
            ];
        }

        return array_filter($payload, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $surface
     * @return array<string, mixed>
     */
    private static function serviceOperationFailurePayload(array $surface): array
    {
        $type = self::metadataString($surface, 'caller_observed_error_type')
            ?? self::metadataString($surface, 'service_error_type')
            ?? self::metadataString($surface['outcome_metadata'] ?? null, 'caller_observed_error_type')
            ?? self::metadataString($surface['outcome_metadata'] ?? null, 'service_error_type')
            ?? self::nonEmptyString($surface['failure_type'] ?? null)
            ?? self::nonEmptyString($surface['error_type'] ?? null)
            ?? self::nonEmptyString($surface['outcome_reason'] ?? null)
            ?? self::nonEmptyString($surface['reason'] ?? null)
            ?? 'service_operation_failed';
        $message = self::metadataString($surface, 'typed_error_message')
            ?? self::metadataString($surface['outcome_metadata'] ?? null, 'typed_error_message')
            ?? self::nonEmptyString($surface['outcome_message'] ?? null)
            ?? self::nonEmptyString($surface['failure_message'] ?? null)
            ?? self::nonEmptyString($surface['message'] ?? null)
            ?? self::nonEmptyString($surface['reason'] ?? null)
            ?? 'Service operation failed.';

        return [
            'class' => RuntimeException::class,
            'type' => $type,
            'message' => $message,
            'code' => 0,
        ];
    }

    private function serviceControlPlane(): ServiceControlPlane
    {
        /** @var ServiceControlPlane $controlPlane */
        $controlPlane = app(ServiceControlPlane::class);

        return $controlPlane;
    }

    private static function metadataString(mixed $container, string $key): ?string
    {
        if (! is_array($container)) {
            return null;
        }

        $value = $container[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array{
     *     type: string,
     *     condition_key?: string|null,
     *     condition_definition_fingerprint?: string|null,
     *     condition_wait_occurrence_id?: string|null,
     *     timeout_seconds?: int|null
     * } $command
     * @param list<string> $createdTaskIds
     */
    private function applyOpenConditionWait(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds,
    ): int {
        $deadline = ConditionOccurrenceDeadline::resolve($run, $command);
        if ($this->keepsMarkedConditionWaitOpen($run, $task, $command, $deadline['keep_open'])
            || $deadline['keep_open']) {
            return $sequence;
        }
        $deadlineMetadata = [
            ...(ConditionOccurrenceDeadline::fields($command) ?? []),
            'occurrence_deadline_at' => $deadline['deadline_at']?->toJSON(),
        ];
        $conditionKey = self::nonEmptyString($command['condition_key'] ?? null);
        $conditionDefinitionFingerprint = self::nonEmptyString(
            $command['condition_definition_fingerprint'] ?? null,
        );
        $conditionWaitOccurrenceId = self::nonEmptyString($command['condition_wait_occurrence_id'] ?? null);
        $clockPolicy = $command[ConditionWaitResolutionClock::POLICY_FIELD] ?? null;
        $timeoutSeconds = is_int($command['timeout_seconds'] ?? null) && $command['timeout_seconds'] >= 0
            ? (int) $command['timeout_seconds']
            : null;
        $parallelMetadata = [...self::parallelMetadataForCommand($command), ...self::operationScopeMetadata($command)];
        $parallelPath = ParallelChildGroup::metadataPathFromPayload($parallelMetadata);

        $waitId = (string) Str::ulid();

        WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitOpened, array_filter([
            'condition_wait_id' => $waitId,
            'condition_wait_occurrence_id' => $conditionWaitOccurrenceId,
            'condition_key' => $conditionKey,
            'condition_definition_fingerprint' => $conditionDefinitionFingerprint,
            'sequence' => $sequence,
            'timeout_seconds' => $timeoutSeconds,
            ConditionWaitResolutionClock::POLICY_FIELD => $clockPolicy,
            ...$deadlineMetadata,
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null), $task);

        if ($timeoutSeconds === 0 && $deadline['deadline_at'] === null) {
            $firedEvent = $this->fireImmediateConditionTimeout(
                $run,
                $task,
                $sequence,
                $waitId,
                $conditionWaitOccurrenceId,
                $conditionKey,
                $conditionDefinitionFingerprint,
                $parallelMetadata,
            );
            ParallelChildGroup::claimSelectionWinner($run, $parallelPath, 'condition', $firedEvent);

            /** @var WorkflowTask $resumeTask */
            $resumeTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => WorkflowTaskPayload::forTimerResolution($firedEvent),
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);
            $createdTaskIds[] = $resumeTask->id;
        }

        if ($timeoutSeconds !== null && ($timeoutSeconds > 0 || $deadline['deadline_at'] !== null)) {
            $fireAt = $deadline['deadline_at'] ?? now()->addSeconds($timeoutSeconds);

            /** @var WorkflowTimer $timer */
            $timer = WorkflowTimer::query()->create([
                'workflow_run_id' => $run->id,
                'sequence' => $sequence,
                'status' => TimerStatus::Pending->value,
                'delay_seconds' => $timeoutSeconds,
                'fire_at' => $fireAt,
            ]);

            WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, array_filter([
                'timer_id' => $timer->id,
                'sequence' => $sequence,
                'delay_seconds' => $timer->delay_seconds,
                'fire_at' => $timer->fire_at?->toJSON(),
                'timer_kind' => 'condition_timeout',
                'deadline_policy' => $deadlineMetadata['deadline_policy'] ?? null,
                'occurrence_deadline_at' => $deadlineMetadata['occurrence_deadline_at'],
                'condition_wait_id' => $waitId,
                'condition_wait_occurrence_id' => $conditionWaitOccurrenceId,
                'condition_key' => $conditionKey,
                'condition_definition_fingerprint' => $conditionDefinitionFingerprint,
                ...$parallelMetadata,
            ], static fn (mixed $value): bool => $value !== null), $task);

            /** @var WorkflowTask $timerTask */
            $timerTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Timer->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => $fireAt,
                'payload' => array_filter([
                    'timer_id' => $timer->id,
                    'condition_wait_id' => $waitId,
                    'condition_wait_occurrence_id' => $conditionWaitOccurrenceId,
                    'condition_key' => $conditionKey,
                    'condition_definition_fingerprint' => $conditionDefinitionFingerprint,
                    ...$parallelMetadata,
                ], static fn (mixed $value): bool => $value !== null),
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);

            $createdTaskIds[] = $timerTask->id;
        }

        return $sequence + 1;
    }

    /**
     * A false wake keeps the original physical opening and its timeout.
     * @param array<string, mixed> $command
     */
    private function keepsMarkedConditionWaitOpen(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        bool $fixedDeadlineKeepsOpen,
    ): bool {
        $policy = $command[ConditionWaitResolutionClock::POLICY_FIELD] ?? null;
        $occurrence = $command['condition_wait_occurrence_id'] ?? null;
        if (! is_string($occurrence) || ($policy === null
            && ($task->payload[ConditionWaitResolutionClock::AUTHORING_FIELD] ?? null) !== true)) {
            return false;
        }

        /** @var WorkflowHistoryEvent|null $opened */
        $opened = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->where('payload->condition_wait_occurrence_id', $occurrence)
            ->orderByDesc('sequence')
            ->first();
        if ($opened === null) {
            return false;
        }

        $opening = $opened->payload;
        $recordedPolicy = $opening[ConditionWaitResolutionClock::POLICY_FIELD] ?? null;
        if ($recordedPolicy === null && $policy === null) {
            return false;
        }
        if ($recordedPolicy !== $policy) {
            throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_policy_mismatch');
        }
        // The fixed-deadline resolver already checked the identity and original
        // budget. Its remaining timeout is allowed to be smaller on replay.
        if (! $fixedDeadlineKeepsOpen) {
            foreach (['condition_key', 'condition_definition_fingerprint'] as $field) {
                if (($command[$field] ?? null) !== ($opening[$field] ?? null)) {
                    throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_wait_mismatch');
                }
            }
            // A reopen keeps the original timer. Workers send the remaining time.
            $timeout = $command['timeout_seconds'] ?? null;
            $original = $opening['timeout_seconds'] ?? null;
            if (is_int($original) ? ! is_int($timeout) || $timeout < 0 || $timeout > $original : $timeout !== null) {
                throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_wait_mismatch');
            }
        }

        $current = clone $run;
        $current->unsetRelation('historyEvents');
        $wait = $this->latestOpenConditionWait($current);
        if ($wait === null || $wait['condition_wait_id'] !== ($opening['condition_wait_id'] ?? null)) {
            throw new ConditionWaitResolutionClockRefused('condition_wait_resolution_clock_wait_mismatch');
        }

        return true;
    }

    /**
     * @param array{
     *     type: string,
     *     signal_name: string,
     *     timeout_seconds?: int|null
     * } $command
     * @param list<string> $createdTaskIds
     */
    private function applyOpenSignalWait(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds,
    ): int {
        $signalName = $command['signal_name'];
        $timeoutSeconds = is_int($command['timeout_seconds'] ?? null) && $command['timeout_seconds'] >= 0
            ? (int) $command['timeout_seconds']
            : null;
        $parallelMetadata = [...self::parallelMetadataForCommand($command), ...self::operationScopeMetadata($command)];
        $parallelPath = ParallelChildGroup::metadataPathFromPayload($parallelMetadata);
        $pendingSignalWaitId = $this->pendingSignalWaitIdForOpenSignalWait($run, $signalName);
        $waitId = $pendingSignalWaitId ?? (string) Str::ulid();

        WorkflowHistoryEvent::record($run, HistoryEventType::SignalWaitOpened, array_filter([
            'signal_name' => $signalName,
            'signal_wait_id' => $waitId,
            'sequence' => $sequence,
            'timeout_seconds' => $timeoutSeconds,
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null), $task);

        if ($timeoutSeconds === 0 && $pendingSignalWaitId === null) {
            $firedEvent = $this->fireImmediateSignalTimeout(
                $run,
                $task,
                $sequence,
                $waitId,
                $signalName,
                $parallelMetadata,
            );
            ParallelChildGroup::claimSelectionWinner($run, $parallelPath, 'signal', $firedEvent);

            /** @var WorkflowTask $resumeTask */
            $resumeTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => now(),
                'payload' => WorkflowTaskPayload::forTimerResolution($firedEvent),
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);

            $createdTaskIds[] = $resumeTask->id;
        } elseif ($timeoutSeconds !== null && $timeoutSeconds > 0 && $pendingSignalWaitId === null) {
            $fireAt = now()
                ->addSeconds($timeoutSeconds);

            /** @var WorkflowTimer $timer */
            $timer = WorkflowTimer::query()->create([
                'workflow_run_id' => $run->id,
                'sequence' => $sequence,
                'status' => TimerStatus::Pending->value,
                'delay_seconds' => $timeoutSeconds,
                'fire_at' => $fireAt,
            ]);

            WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
                'timer_id' => $timer->id,
                'sequence' => $sequence,
                'delay_seconds' => $timer->delay_seconds,
                'fire_at' => $timer->fire_at?->toJSON(),
                'timer_kind' => 'signal_timeout',
                'signal_wait_id' => $waitId,
                'signal_name' => $signalName,
                ...$parallelMetadata,
            ], $task);

            /** @var WorkflowTask $timerTask */
            $timerTask = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'namespace' => $run->namespace,
                'task_type' => TaskType::Timer->value,
                'status' => TaskStatus::Ready->value,
                'available_at' => $fireAt,
                'payload' => [
                    'timer_id' => $timer->id,
                    'signal_wait_id' => $waitId,
                    'signal_name' => $signalName,
                    ...$parallelMetadata,
                ],
                'connection' => $run->connection,
                'queue' => $run->queue,
                'compatibility' => $run->compatibility,
            ]);

            $createdTaskIds[] = $timerTask->id;
        }

        return $sequence + 1;
    }

    private function fireImmediateSignalTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        string $signalName,
        array $parallelMetadata = [],
    ): WorkflowHistoryEvent {
        $recordedAt = now();

        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Fired->value,
            'delay_seconds' => 0,
            'fire_at' => $recordedAt,
            'fired_at' => $recordedAt,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at?->toJSON(),
            'timer_kind' => 'signal_timeout',
            'signal_wait_id' => $waitId,
            'signal_name' => $signalName,
            ...$parallelMetadata,
        ], $task);

        return WorkflowHistoryEvent::record($run, HistoryEventType::TimerFired, [
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fired_at' => $timer->fired_at?->toJSON(),
            ...(isset($parallelMetadata['cancellation_scope_id']) ? [
                'fire_at' => $recordedAt->toJSON(),
            ] : []),
            'timer_kind' => 'signal_timeout',
            'signal_wait_id' => $waitId,
            'signal_name' => $signalName,
            ...$parallelMetadata,
        ], $task);
    }

    /**
     * @param array<string, mixed> $parallelMetadata
     */
    private function fireImmediateConditionTimeout(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        string $waitId,
        ?string $occurrenceId,
        ?string $conditionKey,
        ?string $definitionFingerprint,
        array $parallelMetadata = [],
    ): WorkflowHistoryEvent {
        $recordedAt = now();
        /** @var WorkflowTimer $timer */
        $timer = WorkflowTimer::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'status' => TimerStatus::Fired->value,
            'delay_seconds' => 0,
            'fire_at' => $recordedAt,
            'fired_at' => $recordedAt,
        ]);
        $payload = array_filter([
            'timer_id' => $timer->id,
            'sequence' => $sequence,
            'delay_seconds' => 0,
            'timer_kind' => 'condition_timeout',
            'condition_wait_id' => $waitId,
            'condition_wait_occurrence_id' => $occurrenceId,
            'condition_key' => $conditionKey,
            'condition_definition_fingerprint' => $definitionFingerprint,
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null);

        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            ...$payload,
            'fire_at' => $recordedAt->toJSON(),
        ], $task);

        return WorkflowHistoryEvent::record($run, HistoryEventType::TimerFired, [
            ...$payload,
            'fired_at' => $recordedAt->toJSON(),
            ...(isset($parallelMetadata['cancellation_scope_id']) ? [
                'fire_at' => $recordedAt->toJSON(),
            ] : []),
        ], $task);
    }

    private function pendingSignalWaitIdForOpenSignalWait(WorkflowRun $run, string $signalName): ?string
    {
        $openedWaitIds = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::SignalWaitOpened->value)
            ->lockForUpdate()
            ->get()
            ->filter(static function (WorkflowHistoryEvent $event) use ($signalName): bool {
                return ($event->payload['signal_name'] ?? null) === $signalName
                    && self::nonEmptyString($event->payload['signal_wait_id'] ?? null) !== null;
            })
            ->mapWithKeys(static fn (WorkflowHistoryEvent $event): array => [
                (string) $event->payload['signal_wait_id'] => true,
            ])
            ->all();

        /** @var \Illuminate\Support\Collection<int, WorkflowSignal> $signals */
        $signals = ConfiguredV2Models::query('signal_model', WorkflowSignal::class)
            ->where('workflow_run_id', $run->id)
            ->where('signal_name', $signalName)
            ->where('status', SignalStatus::Received->value)
            ->whereNull('closed_at')
            ->orderByRaw('CASE WHEN command_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('command_sequence')
            ->orderBy('received_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($signals as $signal) {
            $signalWaitId = self::nonEmptyString($signal->signal_wait_id);

            if ($signalWaitId !== null && ! isset($openedWaitIds[$signalWaitId])) {
                return $signalWaitId;
            }
        }

        return null;
    }

    /**
     * @param array{
     *     type: string,
     *     workflow_type: string,
     *     arguments?: string|null,
     *     payload_codec?: string|null,
     *     connection?: string|null,
     *     queue?: string|null,
     *     parent_close_policy?: string|null,
     *     cancellation_policy?: string,
     *     retry_policy?: array<string, mixed>,
     *     execution_timeout_seconds?: int,
     *     run_timeout_seconds?: int
     * } $command
     * @param list<string> $createdTaskIds
     */
    private function applyStartChildWorkflow(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
        array &$createdTaskIds,
        ?WorkflowHistoryEvent &$childStartTurn,
    ): int {
        StructuralLimits::guardPendingChildren($run);
        $workflowType = $command['workflow_type'];
        $payloadCodec = is_string($command['payload_codec'] ?? null) && $command['payload_codec'] !== ''
            ? $command['payload_codec']
            : ($run->payload_codec ?? CodecRegistry::defaultCodec());
        $arguments = self::storedWorkerPayload($command['arguments'] ?? null, $payloadCodec, $run);
        $connection = $command['connection'] ?? $run->connection;
        $queue = $command['queue'] ?? $run->queue;
        $now = now();
        $executionTimeoutSeconds = is_int($command['execution_timeout_seconds'] ?? null)
            ? (int) $command['execution_timeout_seconds']
            : null;
        $runTimeoutSeconds = is_int($command['run_timeout_seconds'] ?? null)
            ? (int) $command['run_timeout_seconds']
            : null;
        $executionDeadlineAt = $executionTimeoutSeconds !== null
            ? $now->copy()
                ->addSeconds($executionTimeoutSeconds)
            : null;
        $runDeadlineAt = $runTimeoutSeconds !== null
            ? $now->copy()
                ->addSeconds($runTimeoutSeconds)
            : null;
        $retryPolicy = ChildWorkflowRetryPolicy::snapshotExternal(
            is_array($command['retry_policy'] ?? null) ? $command['retry_policy'] : null,
        );
        $timeoutPolicy = ChildWorkflowRetryPolicy::timeoutSnapshot($executionTimeoutSeconds, $runTimeoutSeconds);

        $workflowId = $command['workflow_id'] ?? null;
        $attributes = [
            'workflow_class' => $workflowType,
            'workflow_type' => $workflowType,
            'namespace' => $run->namespace,
            'reserved_at' => $now,
            'started_at' => $now,
            'run_count' => 1,
        ];
        if ($workflowId !== null) {
            $attributes['id'] = $workflowId;
        }

        try {
            /** @var WorkflowInstance $childInstance */
            $childInstance = WorkflowInstance::query()->create($attributes);
        } catch (UniqueConstraintViolationException $exception) {
            if ($workflowId === null) {
                throw $exception;
            }

            // Let the uniqueness constraint arbitrate concurrent starts. A
            // uniform refusal avoids looking up or describing the other owner.
            throw new ChildWorkflowIdUnavailable('child_workflow_id_unavailable', previous: $exception);
        }

        /** @var WorkflowRun $childRun */
        $childRun = WorkflowRun::query()->create([
            'workflow_instance_id' => $childInstance->id,
            'run_number' => 1,
            'observability_context' => TraceCarrier::fromRun($run),
            'workflow_class' => $workflowType,
            'workflow_type' => $workflowType,
            'namespace' => $run->namespace,
            'status' => RunStatus::Pending->value,
            'compatibility' => $run->compatibility ?? WorkerCompatibility::current(),
            'payload_codec' => $payloadCodec,
            'arguments' => $arguments,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt,
            'run_deadline_at' => $runDeadlineAt,
            'connection' => $connection,
            'queue' => $queue,
            'started_at' => $now,
            'last_progress_at' => $now,
            'last_history_sequence' => 0,
        ]);

        $this->inheritTypedVisibilityMetadata($run, $childRun);

        $childInstance->forceFill([
            'current_run_id' => $childRun->id,
        ])->save();

        $childCallId = (string) Str::ulid();

        $parentClosePolicy = $command['parent_close_policy'] ?? ParentClosePolicy::Abandon->value;
        $cancellationPolicy = CancellationPolicy::from(
            $command['cancellation_policy'] ?? CancellationPolicy::Abandon->value
        );

        ChildRunHistory::recordChildCallStarted([
            'parent_workflow_run_id' => $run->id,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'sequence' => $sequence,
            'child_workflow_type' => $workflowType,
            'child_workflow_class' => $workflowType,
            'requested_child_id' => $workflowId,
            'parent_close_policy' => $parentClosePolicy,
            'connection' => $connection,
            'queue' => $queue,
            'compatibility' => $childRun->compatibility,
            'retry_policy' => $retryPolicy,
            'timeout_policy' => $timeoutPolicy,
            'cancellation_propagation' => $cancellationPolicy !== CancellationPolicy::Abandon,
            'status' => ChildCallStatus::Started,
            'scheduled_at' => $now,
            'started_at' => $now,
            'arguments' => $arguments === null ? null : [
                'payload' => $arguments,
            ],
            'metadata' => [
                'child_call_id' => $childCallId,
                'attempt_count' => 1,
                'cancellation_policy' => $cancellationPolicy->value,
                ...self::operationScopeMetadata($command),
            ],
            'resolved_child_instance_id' => $childInstance->id,
            'resolved_child_run_id' => $childRun->id,
        ]);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()->create([
            'id' => $childCallId,
            'link_type' => 'child_workflow',
            'sequence' => $sequence,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'parent_workflow_run_id' => $run->id,
            'child_workflow_instance_id' => $childInstance->id,
            'child_workflow_run_id' => $childRun->id,
            'is_primary_parent' => true,
            'parallel_group_path' => $command['parallel_group_path'] ?? null,
            'parent_close_policy' => $parentClosePolicy,
        ]);

        WorkflowHistoryEvent::record($run, HistoryEventType::ChildWorkflowScheduled, [
            'sequence' => $sequence,
            ...($workflowId === null ? [] : [
                'requested_child_id' => $workflowId,
            ]),
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'child_workflow_instance_id' => $childInstance->id,
            'child_workflow_run_id' => $childRun->id,
            'child_workflow_class' => $workflowType,
            'child_workflow_type' => $workflowType,
            'parent_close_policy' => $parentClosePolicy,
            'cancellation_policy' => $cancellationPolicy->value,
            'retry_policy' => $retryPolicy,
            'timeout_policy' => $timeoutPolicy,
            ...self::operationScopeMetadata($command),
            ...self::parallelMetadataForCommand($command),
        ], $task);

        $started = WorkflowHistoryEvent::record($run, HistoryEventType::ChildRunStarted, [
            'sequence' => $sequence,
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'child_workflow_instance_id' => $childInstance->id,
            'child_workflow_run_id' => $childRun->id,
            'child_workflow_class' => $workflowType,
            'child_workflow_type' => $workflowType,
            'child_run_number' => 1,
            'parent_close_policy' => $parentClosePolicy,
            'cancellation_policy' => $cancellationPolicy->value,
            ...self::operationScopeMetadata($command),
            'retry_policy' => $retryPolicy,
            'timeout_policy' => $timeoutPolicy,
            'execution_timeout_seconds' => $executionTimeoutSeconds,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt?->toIso8601String(),
            'run_deadline_at' => $runDeadlineAt?->toIso8601String(),
            ...self::parallelMetadataForCommand($command),
        ], $task);

        if (($command['await'] ?? null) === 'started') {
            $childStartTurn ??= $started;
        }

        WorkflowHistoryEvent::record($childRun, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $workflowType,
            'workflow_type' => $workflowType,
            ...self::embeddedChildDefinition($workflowType),
            'workflow_instance_id' => $childRun->workflow_instance_id,
            'workflow_run_id' => $childRun->id,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'parent_workflow_run_id' => $run->id,
            'parent_sequence' => $sequence,
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'retry_policy' => $retryPolicy,
            'timeout_policy' => $timeoutPolicy,
            'execution_timeout_seconds' => $executionTimeoutSeconds,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt?->toIso8601String(),
            'run_deadline_at' => $runDeadlineAt?->toIso8601String(),
        ]);

        /** @var WorkflowTask $childTask */
        $childTask = WorkflowTask::query()->create([
            'workflow_run_id' => $childRun->id,
            'namespace' => $childRun->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $now,
            'payload' => [],
            'connection' => $connection,
            'queue' => $queue,
            'compatibility' => $childRun->compatibility,
        ]);

        $createdTaskIds[] = $childTask->id;

        self::projectRunBestEffort($childRun, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY, 'child_workflow_start');

        return $sequence + 1;
    }

    /**
     * @return array{workflow_definition_fingerprint?: string}
     */
    private static function embeddedChildDefinition(string $workflowType): array
    {
        try {
            $class = TypeRegistry::resolveWorkflowClass($workflowType, $workflowType);
        } catch (LogicException) {
            return [];
        }
        $fingerprint = WorkflowDefinition::fingerprint($class);
        return $fingerprint === null ? [] : [
            'workflow_definition_fingerprint' => $fingerprint,
        ];
    }

    /**
     * @param array{type: string, result: string, payload_codec?: string|null} $command
     */
    private function applyRecordSideEffect(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
    ): int {
        $fallbackCodec = is_string($run->payload_codec) && $run->payload_codec !== ''
            ? $run->payload_codec
            : CodecRegistry::defaultCodec();
        $payloadCodec = self::payloadCodecForCommand($command) ?? $fallbackCodec;
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $result = ExternalPayloads::externalizeForNamespace($command['result'], $payloadCodec, $namespace);
        StructuralLimits::guardPayloadSize($result);

        WorkflowHistoryEvent::record($run, HistoryEventType::SideEffectRecorded, [
            'sequence' => $sequence,
            'result' => self::historyPayloadValue($result, $payloadCodec, $namespace, $fallbackCodec),
        ], $task);

        return $sequence + 1;
    }

    /**
     * Persist a local activity that was executed by the workflow worker.
     *
     * The worker reports every in-process attempt in the same workflow-task
     * completion that carries the terminal outcome. The database transaction
     * therefore records one atomic, replayable activity history sequence; a
     * retried or redelivered workflow task sees the terminal event and never
     * repeats the already-recorded side effect.
     *
     * @param array<string, mixed> $command
     */
    private function applyRecordLocalActivity(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
    ): int {
        $fallbackCodec = is_string($run->payload_codec) && $run->payload_codec !== ''
            ? $run->payload_codec
            : CodecRegistry::defaultCodec();
        $payloadCodec = self::payloadCodecForCommand($command) ?? $fallbackCodec;
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $arguments = self::storedWorkerPayload($command['arguments'] ?? null, $payloadCodec, $run);
        $result = self::storedWorkerPayload($command['result'] ?? null, $payloadCodec, $run);
        $outcome = (string) ($command['outcome'] ?? 'failed');
        $status = match ($outcome) {
            'completed' => ActivityStatus::Completed,
            'cancelled' => ActivityStatus::Cancelled,
            'timed_out' => ActivityStatus::Failed,
            default => ActivityStatus::Failed,
        };
        $exception = $outcome === 'completed' ? null : ExternalPayloads::externalizeForNamespace(
            Serializer::serializeWithCodec($payloadCodec, $command['message'] ?? 'Local activity failed.'),
            $payloadCodec,
            $namespace,
        );
        $attempts = is_array($command['attempts'] ?? null)
            ? array_values($command['attempts'])
            : [];
        $now = now();
        // The normalizer bounds every timing field (#930); the total the walk
        // below subtracts is also checked, and its earliest timestamp must be
        // one every supported column type stores, before anything is written.
        $backdatedMs = 0;
        foreach ($attempts as $index => $attempt) {
            $heartbeats = is_array($attempt['heartbeats'] ?? null) ? $attempt['heartbeats'] : [];
            $lastHeartbeat = $heartbeats[array_key_last($heartbeats)] ?? null;
            $span = max(
                is_array($lastHeartbeat) && is_int(
                    $lastHeartbeat['elapsed_ms'] ?? null
                ) ? $lastHeartbeat['elapsed_ms'] : 0,
                is_int($attempt['duration_ms'] ?? null) ? $attempt['duration_ms'] : 0,
            );
            $backdatedMs = HistoryTransactionMeter::checkedAdd($backdatedMs, $span);
            if ($index < count($attempts) - 1 && is_int($attempt['backoff_seconds'] ?? null)) {
                $backdatedMs = HistoryTransactionMeter::checkedAdd(
                    $backdatedMs,
                    HistoryTransactionMeter::checkedMultiply($attempt['backoff_seconds'], 1000),
                );
            }
        }
        if ($now->getTimestampMs() - $backdatedMs < self::EARLIEST_STORED_TIMESTAMP_MS) {
            throw HistoryTransactionLimitExceededException::refused(
                HistoryTransactionLimitExceededException::TIMESTAMP_OUT_OF_RANGE,
                'The local activity report reaches back before the earliest storable timestamp.',
            );
        }
        // Attempt reports carry elapsed durations rather than wall-clock
        // timestamps. Walk backward from completion so each attempt ends
        // before the following attempt's declared retry backoff.
        $attemptClosedAt = $now->copy();
        $latestHeartbeatAt = null;
        for ($index = count($attempts) - 1; $index >= 0; $index--) {
            $attempt = $attempts[$index];
            $heartbeats = is_array($attempt['heartbeats'] ?? null) ? $attempt['heartbeats'] : [];
            $lastHeartbeat = $heartbeats[array_key_last($heartbeats)] ?? null;
            $lastElapsedMs = is_array($lastHeartbeat) ? $lastHeartbeat['elapsed_ms'] : 0;
            $durationMs = is_int($attempt['duration_ms'] ?? null) ? $attempt['duration_ms'] : 0;
            $startedAt = $attemptClosedAt->copy()
                ->subMilliseconds(max($lastElapsedMs, $durationMs));
            $lastHeartbeatAt = $heartbeats === []
                ? null
                : $startedAt->copy()
                    ->addMilliseconds($lastElapsedMs);

            $attempts[$index] = $attempt + [
                'internal_attempt_id' => (string) Str::ulid(),
                'started_at' => $startedAt,
                'last_heartbeat_at' => $lastHeartbeatAt,
                'closed_at' => $attemptClosedAt,
            ];
            if ($lastHeartbeatAt !== null && (
                $latestHeartbeatAt === null || $lastHeartbeatAt->greaterThan($latestHeartbeatAt)
            )) {
                $latestHeartbeatAt = $lastHeartbeatAt;
            }

            if ($index > 0) {
                $backoffSeconds = is_int($attempts[$index - 1]['backoff_seconds'] ?? null)
                    ? $attempts[$index - 1]['backoff_seconds']
                    : 0;
                $attemptClosedAt = $startedAt->copy()
                    ->subSeconds($backoffSeconds);
            }
        }
        $lastAttempt = $attempts[array_key_last($attempts)];

        /** @var ActivityExecution $execution */
        HistoryTransactionMeter::current()?->chargeRows(1);
        $execution = ActivityExecution::query()->create([
            'workflow_run_id' => $run->id,
            'sequence' => $sequence,
            'activity_class' => $command['activity_type'],
            'activity_type' => $command['activity_type'],
            'status' => $status->value,
            'attempt_count' => count($attempts),
            'current_attempt_id' => $lastAttempt['internal_attempt_id'],
            'payload_codec' => $payloadCodec,
            'arguments' => $arguments,
            'result' => $result,
            'connection' => $run->connection,
            'queue' => $run->queue,
            'retry_policy' => is_array($command['retry_policy'] ?? null) ? $command['retry_policy'] : null,
            'activity_options' => array_filter([
                'execution_mode' => LocalActivityRuntime::EXECUTION_MODE,
                'queue_bypassed' => true,
                'routing' => 'same_process_workflow_task',
                'start_to_close_timeout' => $command['start_to_close_timeout'] ?? null,
                'schedule_to_close_timeout' => $command['schedule_to_close_timeout'] ?? null,
                'heartbeat_timeout' => $command['heartbeat_timeout'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
            'exception' => $exception,
            'started_at' => $attempts[0]['started_at'] ?? $now,
            'last_heartbeat_at' => $latestHeartbeatAt,
            'closed_at' => $now,
        ]);

        $terminalActivitySnapshot = ActivitySnapshot::fromExecution($execution);
        $scheduledActivitySnapshot = $terminalActivitySnapshot;
        $scheduledActivitySnapshot['status'] = ActivityStatus::Pending->value;
        $scheduledActivitySnapshot['attempt_count'] = 0;
        unset(
            $scheduledActivitySnapshot['attempt_id'],
            $scheduledActivitySnapshot['started_at'],
            $scheduledActivitySnapshot['last_heartbeat_at'],
            $scheduledActivitySnapshot['closed_at'],
            $scheduledActivitySnapshot['result'],
            $scheduledActivitySnapshot['exception'],
        );
        $basePayload = LocalActivityRuntime::eventPayload([
            'activity_execution_id' => $execution->id,
            'activity_class' => $execution->activity_class,
            'activity_type' => $execution->activity_type,
            'sequence' => $sequence,
            'workflow_task_id' => $task->id,
            'activity' => $scheduledActivitySnapshot,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::ActivityScheduled, $basePayload, $task);

        $latestEmittedHeartbeatAt = null;
        foreach ($attempts as $index => $attempt) {
            $attemptNumber = $attempt['attempt_number'];
            $attemptId = $attempt['internal_attempt_id'];
            $workerAttemptId = $attempt['attempt_id'] ?? null;
            $heartbeats = $attempt['heartbeats'] ?? [];
            $startedAt = $attempt['started_at'];
            $attemptStatus = match ($attempt['outcome']) {
                'completed' => ActivityAttemptStatus::Completed,
                'cancelled' => ActivityAttemptStatus::Cancelled,
                default => ActivityAttemptStatus::Failed,
            };

            HistoryTransactionMeter::current()?->chargeRows(1);
            $attemptRecord = ActivityAttempt::query()->create([
                'id' => $attemptId,
                'workflow_run_id' => $run->id,
                'activity_execution_id' => $execution->id,
                'workflow_task_id' => $task->id,
                'worker_attempt_id' => $workerAttemptId,
                'attempt_number' => $attemptNumber,
                'status' => $attemptStatus->value,
                'lease_owner' => $task->lease_owner,
                'started_at' => $startedAt,
                'last_heartbeat_at' => $attempt['last_heartbeat_at'],
                'lease_expires_at' => null,
                'closed_at' => $attempt['closed_at'],
            ]);

            $terminalAttemptSnapshot = array_filter([
                'id' => $attemptRecord->id,
                'worker_attempt_id' => $attemptRecord->worker_attempt_id,
                'attempt_number' => $attemptRecord->attempt_number,
                'status' => $attemptRecord->status->value,
                'task_id' => $attemptRecord->workflow_task_id,
                'lease_owner' => $attemptRecord->lease_owner,
                'started_at' => $attemptRecord->started_at?->toJSON(),
                'last_heartbeat_at' => $attemptRecord->last_heartbeat_at?->toJSON(),
                'closed_at' => $attemptRecord->closed_at?->toJSON(),
            ], static fn (mixed $value): bool => $value !== null);
            $runningAttemptSnapshot = $terminalAttemptSnapshot;
            $runningAttemptSnapshot['status'] = ActivityAttemptStatus::Running->value;
            unset($runningAttemptSnapshot['last_heartbeat_at'], $runningAttemptSnapshot['closed_at']);

            $runningActivitySnapshot = $terminalActivitySnapshot;
            $runningActivitySnapshot['attempt_id'] = $attemptId;
            $runningActivitySnapshot['attempt_count'] = $attemptNumber;
            $runningActivitySnapshot['status'] = ActivityStatus::Running->value;
            unset(
                $runningActivitySnapshot['closed_at'],
                $runningActivitySnapshot['result'],
                $runningActivitySnapshot['exception'],
            );
            if ($latestEmittedHeartbeatAt === null) {
                unset($runningActivitySnapshot['last_heartbeat_at']);
            } else {
                $runningActivitySnapshot['last_heartbeat_at'] = $latestEmittedHeartbeatAt->toJSON();
            }

            $attemptPayload = $basePayload;
            $attemptPayload['activity'] = $runningActivitySnapshot;
            $attemptPayload += [
                'activity_attempt_id' => $attemptId,
                'worker_attempt_id' => $workerAttemptId,
                'attempt_number' => $attemptNumber,
                'activity_attempt' => $runningAttemptSnapshot,
            ];
            WorkflowHistoryEvent::record($run, HistoryEventType::ActivityStarted, $attemptPayload, $task);

            foreach ($heartbeats as $heartbeat) {
                $elapsedMs = $heartbeat['elapsed_ms'];
                $heartbeatAt = $startedAt->copy()
                    ->addMilliseconds($elapsedMs);
                $heartbeatPayload = $attemptPayload + [
                    'heartbeat_at' => $heartbeatAt->toJSON(),
                    'lease_expires_at' => null,
                ];
                if ($latestEmittedHeartbeatAt === null || $heartbeatAt->greaterThan($latestEmittedHeartbeatAt)) {
                    $latestEmittedHeartbeatAt = $heartbeatAt;
                }
                $heartbeatActivitySnapshot = $runningActivitySnapshot;
                $heartbeatActivitySnapshot['last_heartbeat_at'] = $latestEmittedHeartbeatAt->toJSON();
                $heartbeatPayload['activity'] = $heartbeatActivitySnapshot;
                $heartbeatPayload['activity_attempt'] = $runningAttemptSnapshot + [
                    'last_heartbeat_at' => $heartbeatAt->toJSON(),
                ];
                if (is_array($heartbeat['details'] ?? null)) {
                    $heartbeatPayload['progress'] = $heartbeat['details'];
                }

                WorkflowHistoryEvent::record(
                    $run,
                    HistoryEventType::ActivityHeartbeatRecorded,
                    $heartbeatPayload,
                    $task,
                );
            }

            if ($index < count($attempts) - 1) {
                $retryActivitySnapshot = $runningActivitySnapshot;
                $retryActivitySnapshot['status'] = ActivityStatus::Pending->value;
                if ($latestEmittedHeartbeatAt === null) {
                    unset($retryActivitySnapshot['last_heartbeat_at']);
                } else {
                    $retryActivitySnapshot['last_heartbeat_at'] = $latestEmittedHeartbeatAt->toJSON();
                }
                $retryPayload = $basePayload;
                $retryPayload['activity'] = $retryActivitySnapshot;
                $retryPayload += [
                    'activity_attempt_id' => $attemptId,
                    'worker_attempt_id' => $workerAttemptId,
                    'activity_attempt' => $terminalAttemptSnapshot,
                    'retry_after_attempt_id' => $attemptId,
                    'retry_after_attempt' => $attemptNumber,
                    'message' => is_string(
                        $attempt['message'] ?? null
                    ) ? $attempt['message'] : 'Local activity attempt failed.',
                    'exception_type' => is_string(
                        $attempt['exception_type'] ?? null
                    ) ? $attempt['exception_type'] : null,
                    'retry_reason' => is_string(
                        $attempt['retry_reason'] ?? null
                    ) ? $attempt['retry_reason'] : 'failure',
                    'retry_backoff_seconds' => is_int(
                        $attempt['backoff_seconds'] ?? null
                    ) ? $attempt['backoff_seconds'] : 0,
                ];
                WorkflowHistoryEvent::record($run, HistoryEventType::ActivityRetryScheduled, $retryPayload, $task);
            }
        }

        $terminalPayload = $basePayload;
        $terminalPayload['activity'] = $terminalActivitySnapshot;
        $terminalPayload += [
            'activity_attempt_id' => $lastAttempt['internal_attempt_id'],
            'worker_attempt_id' => $lastAttempt['attempt_id'] ?? null,
            'attempt_number' => $lastAttempt['attempt_number'],
            'activity_attempt' => array_filter([
                'id' => $lastAttempt['internal_attempt_id'],
                'worker_attempt_id' => $lastAttempt['attempt_id'] ?? null,
                'attempt_number' => $lastAttempt['attempt_number'],
                'status' => match ($lastAttempt['outcome']) {
                    'completed' => ActivityAttemptStatus::Completed->value,
                    'cancelled' => ActivityAttemptStatus::Cancelled->value,
                    default => ActivityAttemptStatus::Failed->value,
                },
                'task_id' => $task->id,
                'lease_owner' => $task->lease_owner,
                'started_at' => $lastAttempt['started_at']->toJSON(),
                'last_heartbeat_at' => $lastAttempt['last_heartbeat_at']?->toJSON(),
                'closed_at' => $lastAttempt['closed_at']->toJSON(),
            ], static fn (mixed $value): bool => $value !== null),
        ];

        $failure = null;
        if (in_array($outcome, ['failed', 'timed_out'], true)) {
            $failureCategory = $outcome === 'timed_out'
                ? FailureCategory::Timeout
                : FailureCategory::Activity;
            $exceptionClass = is_string($command['exception_type'] ?? null)
                ? $command['exception_type']
                : ($outcome === 'timed_out'
                    ? ActivityTimeoutException::class
                    : RuntimeException::class);
            HistoryTransactionMeter::current()?->chargeRows(1);
            $failure = WorkflowFailure::query()->create([
                'workflow_run_id' => $run->id,
                'source_kind' => 'activity_execution',
                'source_id' => $execution->id,
                'propagation_kind' => $outcome === 'timed_out' ? 'timeout' : 'activity',
                'failure_category' => $failureCategory->value,
                'non_retryable' => (bool) ($command['non_retryable'] ?? false),
                'handled' => false,
                'exception_class' => $exceptionClass,
                'message' => $command['message'],
                'file' => '',
                'line' => 0,
                'trace_preview' => '',
            ]);
        }

        $terminalEvent = match ($outcome) {
            'completed' => HistoryEventType::ActivityCompleted,
            'cancelled' => HistoryEventType::ActivityCancelled,
            'timed_out' => HistoryEventType::ActivityTimedOut,
            default => HistoryEventType::ActivityFailed,
        };
        $terminalPayload += match ($outcome) {
            'completed' => [
                'result' => self::historyPayloadValue($result, $payloadCodec, $namespace, $fallbackCodec),
                'payload_codec' => $payloadCodec,
            ],
            'cancelled' => [
                'cancelled_at' => $now->toJSON(),
            ],
            'timed_out' => [
                'failure_id' => $failure?->id,
                'failure_category' => 'timeout',
                'timeout_kind' => is_string($command['timeout_kind'] ?? null)
                    ? $command['timeout_kind']
                    : 'start_to_close',
                'message' => $command['message'] ?? 'Local activity timed out.',
                'exception_class' => $command['exception_type'] ?? null,
            ],
            default => [
                'failure_id' => $failure?->id,
                'failure_category' => 'application',
                'message' => $command['message'] ?? 'Local activity failed.',
                'exception_type' => $command['exception_type'] ?? null,
                'non_retryable' => (bool) ($command['non_retryable'] ?? false),
            ],
        };
        WorkflowHistoryEvent::record($run, $terminalEvent, $terminalPayload, $task);

        if ($failure instanceof WorkflowFailure) {
            LifecycleEventDispatcher::activityFailed(
                $run,
                (string) $execution->id,
                (string) $execution->activity_type,
                (string) $execution->activity_class,
                (int) $execution->sequence,
                (int) $lastAttempt['attempt_number'],
                $failure->exception_class,
                $failure->message,
            );
            LifecycleEventDispatcher::failureRecorded(
                $run,
                (string) $failure->id,
                'activity_execution',
                (string) $execution->id,
                $failure->exception_class,
                $failure->message,
            );
        }

        return $sequence + 1;
    }

    private static function payloadCodecForUpdate(WorkflowUpdate $update, WorkflowRun $run): string
    {
        if (is_string($update->payload_codec) && $update->payload_codec !== '') {
            return $update->payload_codec;
        }

        if (is_string($run->payload_codec) && $run->payload_codec !== '') {
            return $run->payload_codec;
        }

        return CodecRegistry::defaultCodec();
    }

    /**
     * @param array{payload_codec?: mixed} $command
     */
    private static function payloadCodecForCommand(array $command): ?string
    {
        return is_string($command['payload_codec'] ?? null) && $command['payload_codec'] !== ''
            ? $command['payload_codec']
            : null;
    }

    private static function historyPayloadValue(
        ?string $payload,
        string $payloadCodec,
        ?string $namespace,
        string $fallbackCodec,
    ): mixed {
        if ($payload === null) {
            return null;
        }

        if ($payloadCodec !== $fallbackCodec) {
            return ExternalPayloads::wireEnvelope($payload, $payloadCodec, $namespace);
        }

        return ExternalPayloads::historyValue($payload, $payloadCodec, $namespace);
    }

    /**
     * @param array{type: string, change_id: string, version: int, min_supported: int, max_supported: int} $command
     */
    private function applyRecordVersionMarker(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
    ): int {
        WorkflowHistoryEvent::record($run, HistoryEventType::VersionMarkerRecorded, [
            'sequence' => $sequence,
            'change_id' => $command['change_id'],
            'version' => $command['version'],
            'min_supported' => $command['min_supported'],
            'max_supported' => $command['max_supported'],
        ], $task);

        return $sequence + 1;
    }

    /**
     * @param array{
     *     type: string,
     *     attributes: array<string, scalar|list<string>|null>,
     *     attribute_types?: array<string, string>
     * } $command
     */
    private function applyUpsertSearchAttributes(
        WorkflowRun $run,
        WorkflowTask $task,
        array $command,
        int $sequence,
    ): int {
        $call = new UpsertSearchAttributesCall($command['attributes']);
        $existing = $run->typedSearchAttributes();
        $merged = $existing;
        $attributeTypes = self::normalizeSearchAttributeTypes($command['attribute_types'] ?? null);

        if ($attributeTypes === null) {
            throw new InvalidArgumentException('Search attribute type declarations are malformed.');
        }

        $canonicalTypes = SearchAttributeUpsertService::canonicalTypes($call, $attributeTypes);

        foreach ($call->attributes as $key => $value) {
            if ($value === null) {
                unset($merged[$key]);

                continue;
            }

            $merged[$key] = $value;
        }

        ksort($merged);
        // The merged attributes get the limits start and embedded mode apply (#865, #853).
        StructuralLimits::guardSearchAttributeMap($merged);
        app(SearchAttributeUpsertService::class)->upsert($run, $call, $sequence, attributeTypes: $attributeTypes);
        $run->unsetRelation('searchAttributes');

        WorkflowHistoryEvent::record($run, HistoryEventType::SearchAttributesUpserted, [
            'sequence' => $sequence,
            'attributes' => $call->attributes,
            'attribute_types' => $canonicalTypes,
            'merged' => $merged,
        ], $task);

        return $sequence + 1;
    }

    /**
     * @param array{type: string, entries: array{codec: string, blob: string}} $command
     */
    private function applyUpsertMemo(WorkflowRun $run, WorkflowTask $task, array $command, int $sequence): int
    {
        $call = new UpsertMemosCall(MemoPayload::decodeEntries($command['entries']));
        $merged = $run->typedMemos();

        foreach ($call->memos as $key => $value) {
            if ($value === null) {
                unset($merged[$key]);

                continue;
            }

            $merged[$key] = $value;
        }

        ksort($merged);
        // The same memo limits as start and embedded mode (#853).
        StructuralLimits::guardMemoMap($merged);

        app(MemoUpsertService::class)->upsert($run, $call, $sequence);
        $run->unsetRelation('memos');

        WorkflowHistoryEvent::record($run, HistoryEventType::MemoUpserted, [
            'sequence' => $sequence,
            'entries' => $command['entries'],
            'merged' => MemoPayload::mapEnvelope($merged),
        ], $task);

        return $sequence + 1;
    }

    /**
     * @param array{type: string, arguments?: string|null, payload_codec?: string|null, workflow_type?: string|null, queue?: string|null} $command
     * @param list<string> $createdTaskIds
     */
    private function applyContinueAsNew(
        WorkflowRun $run,
        WorkflowTask $task,
        int $sequence,
        array $command,
        array &$createdTaskIds = [],
    ): void {
        if ($this->executor->finishPortableCooperativeCancellation($run, $task)) {
            return;
        }
        $now = now();
        $namespace = is_string($run->namespace) ? $run->namespace : null;
        $hasReplacementArguments = isset($command['arguments'])
            && is_string($command['arguments'])
            && $command['arguments'] !== '';
        $commandPayloadCodec = $hasReplacementArguments
            ? self::canonicalPayloadCodec($command['payload_codec'] ?? null)
            : null;
        $argumentsPayloadCodec = $commandPayloadCodec ?? ($run->payload_codec ?? CodecRegistry::defaultCodec());
        $arguments = $hasReplacementArguments ? $command['arguments'] : $run->arguments;
        $arguments = self::storedWorkerPayload($arguments, $argumentsPayloadCodec, $run);
        $workflowType = is_string($command['workflow_type'] ?? null) ? $command['workflow_type'] : $run->workflow_type;
        $queue = is_string($command['queue'] ?? null) ? $command['queue'] : $run->queue;
        $runTimeoutSeconds = is_int($run->run_timeout_seconds) ? $run->run_timeout_seconds : null;
        $executionDeadlineAt = $run->execution_deadline_at;
        $runDeadlineAt = $runTimeoutSeconds !== null
            ? $now->copy()
                ->addSeconds($runTimeoutSeconds)
            : null;

        /** @var WorkflowInstance $instance */
        $instance = WorkflowInstance::query()
            ->lockForUpdate()
            ->findOrFail($run->workflow_instance_id);

        /** @var WorkflowRun $continuedRun */
        \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertOrdinaryStartAllowed($instance);
        $continuedRun = WorkflowRun::query()->create([
            'workflow_instance_id' => $run->workflow_instance_id,
            'run_number' => $run->run_number + 1,
            'workflow_class' => $workflowType,
            'workflow_type' => $workflowType,
            'namespace' => $run->namespace,
            'business_key' => $run->business_key,
            'visibility_labels' => $run->visibility_labels,
            'status' => RunStatus::Pending->value,
            'compatibility' => $run->compatibility,
            'payload_codec' => $commandPayloadCodec ?? $run->payload_codec,
            'arguments' => $arguments,
            'run_timeout_seconds' => $runTimeoutSeconds,
            'execution_deadline_at' => $executionDeadlineAt,
            'run_deadline_at' => $runDeadlineAt,
            // Only an opted-in run writes the column, so custom run tables without
            // it keep working until they migrate (#863).
            ...(($timeoutCleanupWorkDeadline = TimeoutCleanup::workDeadline(
                $timeoutCleanupAllowance = TimeoutCleanup::allowanceForRun($run),
                $executionDeadlineAt,
                $runDeadlineAt,
            )) === null ? [] : [
                'timeout_cleanup_work_deadline_at' => $timeoutCleanupWorkDeadline,
            ]),
            'connection' => $run->connection,
            'queue' => $queue,
            ...TaskSchedulingFields::nonDefault(TaskSchedulingFields::forRun($run)),
            'started_at' => $now,
            'last_progress_at' => $now,
            'last_history_sequence' => 0,
        ]);

        $this->inheritTypedVisibilityMetadata($run, $continuedRun);

        $instance->forceFill([
            'current_run_id' => $continuedRun->id,
            'run_count' => $continuedRun->run_number,
            'workflow_class' => $workflowType,
        ])->save();

        // Pending stream messages move with the cursor, so the continued run
        // receives what this run had not consumed yet (#1018).
        (new MessageService())->transferMessagesToContinuedRun($run, $continuedRun);

        // Open children stay with their links, calls and policies; the
        // continued run applies those policies when the chain closes (#868).
        ChildSupervision::transferToContinuedRun($run, $continuedRun);

        $childCallId = ChildRunHistory::childCallIdForRun($run);

        /** @var WorkflowLink $link */
        $link = WorkflowLink::query()->create([
            'link_type' => 'continue_as_new',
            'sequence' => $sequence,
            'parent_workflow_instance_id' => $run->workflow_instance_id,
            'parent_workflow_run_id' => $run->id,
            'child_workflow_instance_id' => $continuedRun->workflow_instance_id,
            'child_workflow_run_id' => $continuedRun->id,
            'is_primary_parent' => true,
        ]);

        $parentChildLinks = WorkflowLink::query()
            ->where('child_workflow_run_id', $run->id)
            ->where('link_type', 'child_workflow')
            ->lockForUpdate()
            ->get();

        $parentRunsToProject = [];
        $trustedParentReference = null;

        foreach ($parentChildLinks as $parentChildLink) {
            /** @var WorkflowRun|null $parentRun */
            $parentRun = is_string($parentChildLink->parent_workflow_run_id)
                && $parentChildLink->parent_workflow_run_id !== ''
                ? ConfiguredV2Models::query('run_model', WorkflowRun::class)
                    ->lockForUpdate()
                    ->find($parentChildLink->parent_workflow_run_id)
                : null;
            $requiresImportedEdge = ImportedLineageReferences::imported($run)
                || ($parentRun instanceof WorkflowRun && ImportedLineageReferences::imported($parentRun));
            if ($requiresImportedEdge && (! $parentRun instanceof WorkflowRun
                || ! is_int($parentChildLink->sequence)
                || ! ImportedLineageReferences::allowsChild(
                    $parentRun,
                    $run,
                    $parentChildLink->sequence,
                    $childCallId,
                    true,
                ))) {
                continue;
            }

            /** @var WorkflowLink $continuedChildLink */
            $continuedChildLink = WorkflowLink::query()->create([
                'link_type' => 'child_workflow',
                'sequence' => $parentChildLink->sequence,
                'parent_workflow_instance_id' => $parentChildLink->parent_workflow_instance_id,
                'parent_workflow_run_id' => $parentChildLink->parent_workflow_run_id,
                'child_workflow_instance_id' => $continuedRun->workflow_instance_id,
                'child_workflow_run_id' => $continuedRun->id,
                'is_primary_parent' => $parentChildLink->is_primary_parent,
                'parallel_group_path' => $parentChildLink->parallel_group_path,
                'parent_close_policy' => $parentChildLink->parent_close_policy,
            ]);

            if (ImportedLineageReferences::imported($run) && $parentRun instanceof WorkflowRun
                && is_int($parentChildLink->sequence) && $trustedParentReference === null) {
                $trustedParentReference = [
                    'parent_workflow_instance_id' => $parentRun->workflow_instance_id,
                    'parent_workflow_run_id' => $parentRun->id,
                    'parent_sequence' => $parentChildLink->sequence,
                ];
            }

            if (! $parentRun instanceof WorkflowRun || ! is_int($parentChildLink->sequence)
                || $parentRun->status->isTerminal()) {
                continue;
            }

            $parentRunsToProject[$parentRun->id] = true;
            $parentRun->loadMissing('historyEvents');

            ChildRunHistory::markChildCallContinued(
                $parentRun,
                $parentChildLink->sequence,
                $continuedRun,
                $run,
                $childCallId,
            );

            $alreadyRecorded = $parentRun->historyEvents->contains(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::ChildRunStarted
                    && ($event->payload['sequence'] ?? null) === $parentChildLink->sequence
                    && ($event->payload['child_workflow_run_id'] ?? null) === $continuedRun->id
            );

            if ($alreadyRecorded) {
                continue;
            }

            $parallelMetadata = ParallelChildGroup::payloadForPath(
                ChildRunHistory::parallelGroupPathForSequence($parentRun, $parentChildLink->sequence)
            );

            WorkflowHistoryEvent::record($parentRun, HistoryEventType::ChildRunStarted, array_filter(array_merge([
                'sequence' => $parentChildLink->sequence,
                'workflow_link_id' => $continuedChildLink->id,
                'child_call_id' => $childCallId,
                'child_workflow_instance_id' => $continuedRun->workflow_instance_id,
                'child_workflow_run_id' => $continuedRun->id,
                'child_workflow_class' => $continuedRun->workflow_class,
                'child_workflow_type' => $continuedRun->workflow_type,
                'child_run_number' => $continuedRun->run_number,
                'parent_close_policy' => $continuedChildLink->parent_close_policy,
            ], $parallelMetadata), static fn (mixed $value): bool => $value !== null));
        }

        $parentReference = ImportedLineageReferences::imported($run)
            ? $trustedParentReference
            : ChildRunHistory::parentReferenceForRun($run);

        WorkflowHistoryEvent::record($continuedRun, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $workflowType,
            'workflow_type' => $workflowType,
            'workflow_instance_id' => $continuedRun->workflow_instance_id,
            'workflow_run_id' => $continuedRun->id,
            ...(($timeoutCleanup = TimeoutCleanup::startedPayload(
                $timeoutCleanupAllowance,
                $executionDeadlineAt,
                $runDeadlineAt,
            )) === null ? [] : [
                TimeoutCleanup::STARTED_KEY => $timeoutCleanup,
            ]),
            'continued_from_run_id' => $run->id,
            'workflow_link_id' => $link->id,
            'child_call_id' => $childCallId,
            'parent_workflow_instance_id' => $parentReference['parent_workflow_instance_id'] ?? null,
            'parent_workflow_run_id' => $parentReference['parent_workflow_run_id'] ?? null,
            'parent_sequence' => $parentReference['parent_sequence'] ?? null,
        ]);

        ContinuedRunMessageHandoff::closePredecessor($run, $continuedRun, $task, $sequence, $link->id, $now);

        /** @var WorkflowTask $continuedTask */
        $continuedTask = WorkflowTask::query()->create([
            'workflow_run_id' => $continuedRun->id,
            'namespace' => $continuedRun->namespace,
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'available_at' => $now,
            'payload' => [],
            'connection' => $continuedRun->connection,
            'queue' => $continuedRun->queue,
            'compatibility' => $continuedRun->compatibility,
        ]);

        $createdTaskIds[] = $continuedTask->id;

        $task->forceFill([
            'status' => TaskStatus::Completed,
            'lease_expires_at' => null,
        ])->save();

        LifecycleEventDispatcher::workflowStarted($continuedRun);

        self::projectRun($run, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY);

        foreach (array_keys($parentRunsToProject) as $parentRunId) {
            /** @var WorkflowRun|null $parentRun */
            $parentRun = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->find($parentRunId);

            if ($parentRun instanceof WorkflowRun) {
                self::projectRun($parentRun, self::PROJECTION_RUN_RELATIONS_WITH_CHILDREN);
            }
        }

        self::projectRun($continuedRun, self::PROJECTION_RUN_RELATIONS_WITH_HISTORY);
    }

    private function startChildRetryIfAvailable(
        WorkflowRun $parentRun,
        int $sequence,
        WorkflowRun $failedChildRun,
        bool $handedOver = false,
    ): ?WorkflowTask {
        return ChildRetryStart::start(
            $parentRun,
            $sequence,
            $failedChildRun,
            $handedOver,
            static fn (WorkflowRun $retryRun) => self::projectRunBestEffort(
                $retryRun,
                self::PROJECTION_RUN_RELATIONS_WITH_HISTORY,
                'child_workflow_retry_start'
            ),
        );
    }

    /**
     * Dispatch parent resume tasks when a child run closes through the bridge.
     */
    private function dispatchParentResumeTasksForRun(WorkflowRun $childRun): void
    {
        $childRun->unsetRelation('historyEvents');
        $childRun->unsetRelation('failures');
        $childRun->load(['historyEvents', 'failures']);

        $parentLinks = WorkflowLink::query()
            ->where('child_workflow_run_id', $childRun->id)
            ->where('link_type', 'child_workflow')
            ->lockForUpdate()
            ->get();

        foreach ($parentLinks as $parentLink) {
            if (! is_string($parentLink->parent_workflow_run_id) || $parentLink->parent_workflow_run_id === '') {
                continue;
            }

            /** @var WorkflowRun|null $parentRun */
            $parentRun = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->lockForUpdate()
                ->find($parentLink->parent_workflow_run_id);

            if ($parentRun === null) {
                continue;
            }

            if ($parentRun->status->isTerminal()) {
                $handedOverSequence = is_int($parentLink->sequence) ? $parentLink->sequence : null;
                if ($handedOverSequence !== null
                    && ChildSupervision::prepareHandedOverRetry($parentRun, $handedOverSequence, $childRun)) {
                    $this->startChildRetryIfAvailable($parentRun, $handedOverSequence, $childRun, true);
                }

                continue;
            }

            $sequence = is_int($parentLink->sequence) ? $parentLink->sequence : null;
            $parentTaskPayload = [];
            $resolutionEvent = null;
            $parallelMetadataPath = [];

            if ($sequence !== null) {
                if ($this->startChildRetryIfAvailable($parentRun, $sequence, $childRun) !== null) {
                    continue;
                }

                try {
                    [$resolutionEvent, $parallelMetadataPath] = ChildClosureParentState::recordResolution(
                        $parentRun,
                        $sequence,
                        $childRun,
                        self::historyProjectionRole() instanceof DefaultHistoryProjectionRole,
                        fn (): WorkflowHistoryEvent => $this->recordChildResolution(
                            $parentRun,
                            null,
                            $sequence,
                            $childRun
                        ),
                    );
                } catch (HistoryEventShapeMismatchException) {
                    self::projectRun($parentRun, self::PROJECTION_RUN_RELATIONS_WITH_CHILDREN);

                    continue;
                }

                $parentTaskPayload = WorkflowTaskPayload::forChildResolution($resolutionEvent);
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
                    $defaultProjection = self::historyProjectionRole() instanceof DefaultHistoryProjectionRole;
                    ChildResolutionProjectionContext::run(
                        $parentRun,
                        null,
                        $resolutionEvent,
                        static fn () => self::projectRunBestEffort(
                            $defaultProjection ? ($parentRun->fresh() ?? $parentRun) : $parentRun,
                            $defaultProjection ? [] : self::PROJECTION_RUN_RELATIONS_WITH_CHILDREN,
                            'child_workflow_parallel_wait',
                        ),
                    );

                    continue;
                }
            }

            $existingTask = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->where('workflow_run_id', $parentRun->id)
                ->where('task_type', TaskType::Workflow->value)
                ->whereIn('status', [TaskStatus::Ready->value, TaskStatus::Leased->value])
                ->first();

            if ($existingTask !== null) {
                $parentTask = $existingTask;
            } else {
                /** @var WorkflowTask $parentTask */
                $parentTask = WorkflowTask::query()->create([
                    'workflow_run_id' => $parentRun->id,
                    'namespace' => $parentRun->namespace,
                    'task_type' => TaskType::Workflow->value,
                    'status' => TaskStatus::Ready->value,
                    'available_at' => now(),
                    'payload' => $parentTaskPayload,
                    'connection' => $parentRun->connection,
                    'queue' => $parentRun->queue,
                    'compatibility' => $parentRun->compatibility,
                ]);
            }

            if ($resolutionEvent instanceof WorkflowHistoryEvent) {
                $parentRun->unsetRelation('historyEvents');
                $parentRun->unsetRelation('childLinks');
                $parentRun->unsetRelation('tasks');
                $parentRun->unsetRelation('failures');

                foreach (
                    $this->childResolutionEventsForParallelBarrier(
                        $parentRun,
                        $resolutionEvent,
                        $parallelMetadataPath,
                    ) as $event
                ) {
                    self::projectChildResolutionBestEffort($parentRun, $parentTask, $event);
                }
            }
        }
    }

    /**
     * Associate every child outcome released by one parallel barrier with the
     * workflow task that will replay the joined result. Earlier successful
     * children were deliberately recorded without a resume task while their
     * siblings were open.
     *
     * @param list<array{
     *     parallel_group_id: string,
     *     parallel_group_kind: string,
     *     parallel_group_base_sequence: int,
     *     parallel_group_size: int,
     *     parallel_group_index: int
     * }> $parallelMetadataPath
     * @return list<WorkflowHistoryEvent>
     */
    private function childResolutionEventsForParallelBarrier(
        WorkflowRun $parentRun,
        WorkflowHistoryEvent $currentEvent,
        array $parallelMetadataPath,
    ): array {
        $outermostGroup = $parallelMetadataPath[array_key_first($parallelMetadataPath)] ?? null;

        if (! is_array($outermostGroup)) {
            return [$currentEvent];
        }

        $groupSequences = ParallelChildGroup::sequences($outermostGroup);

        return ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $parentRun->id)
            ->whereIn('event_type', array_map(
                static fn (HistoryEventType $eventType): string => $eventType->value,
                ChildRunHistory::resolutionEventTypes(),
            ))
            ->orderBy('sequence')
            ->get()
            ->filter(static fn (WorkflowHistoryEvent $event): bool => in_array(
                $event->payload['sequence'] ?? null,
                $groupSequences,
                true,
            ))
            ->values()
            ->all();
    }

    private function recordChildResolution(
        WorkflowRun $run,
        ?WorkflowTask $task,
        int $sequence,
        WorkflowRun $childRun,
    ): WorkflowHistoryEvent {
        $link = ChildRunHistory::latestLinkForSequence($run, $sequence);
        $eventType = match (ChildRunHistory::resolvedStatus(null, $childRun)) {
            RunStatus::Completed => HistoryEventType::ChildRunCompleted,
            RunStatus::Cancelled => HistoryEventType::ChildRunCancelled,
            RunStatus::Terminated => HistoryEventType::ChildRunTerminated,
            default => HistoryEventType::ChildRunFailed,
        };

        ChildRunHistory::markChildCallResolved($run, $sequence, $childRun);

        $alreadyRecorded = $run->historyEvents->contains(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === $eventType
                && ($event->payload['sequence'] ?? null) === $sequence
                && ($event->payload['child_workflow_run_id'] ?? null) === $childRun->id
        );

        if ($alreadyRecorded) {
            /** @var WorkflowHistoryEvent $event */
            $event = $run->historyEvents->first(
                static fn (WorkflowHistoryEvent $event): bool => $event->event_type === $eventType
                    && ($event->payload['sequence'] ?? null) === $sequence
                    && ($event->payload['child_workflow_run_id'] ?? null) === $childRun->id
            );

            return $event;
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
        $parallelMetadataPath = ChildRunHistory::parallelGroupPathForSequence($run, $sequence);
        $parallelMetadata = ParallelChildGroup::payloadForPath($parallelMetadataPath);
        $childOutput = $childTerminalEvent?->event_type === HistoryEventType::WorkflowCompleted
            ? $childTerminalEvent->payload['output'] ?? $childRun->output
            : null;
        $childOutputCodec = $childOutput !== null
            ? self::nonEmptyString($childTerminalEvent?->payload['payload_codec'] ?? null)
                ?? $childRun->outputPayloadCodec()
            : null;

        $resolution = WorkflowHistoryEvent::record($run, $eventType, array_filter([
            'sequence' => $sequence,
            'workflow_link_id' => $link?->id,
            'child_call_id' => ChildRunHistory::childCallIdForSequence($run, $sequence),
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
        ], static fn ($value): bool => $value !== null), $task);
        ParallelGroupCancellation::recordBeforeWake($run, $resolution);

        return $resolution;
    }

    /**
     * Parse the command list into non-terminal and terminal commands.
     *
     * Returns null when the command list is invalid: empty, contains multiple
     * terminal commands, or contains only unrecognized command types.
     *
     * @param list<array{type: string, ...}> $commands
     * @return array{non_terminal: list<array{type: string, ...}>, terminal: array{type: string, ...}|null}|null
     */
    private static function parseCommands(array $commands): ?array
    {
        $nonTerminal = [];
        $terminal = null;

        foreach ($commands as $command) {
            if (! is_array($command)) {
                return null;
            }

            $command = self::normalizeCommand($command);

            if ($command === null) {
                return null;
            }

            if (in_array($command['type'], self::TERMINAL_TYPES, true)) {
                if ($terminal !== null) {
                    return null; // Multiple terminal commands — reject.
                }
                $terminal = $command;
            } elseif (in_array($command['type'], self::NON_TERMINAL_TYPES, true)) {
                $nonTerminal[] = $command;
            }
        }

        if ($terminal === null && $nonTerminal === []) {
            return null; // No recognized commands at all.
        }

        return [
            'non_terminal' => $nonTerminal,
            'terminal' => $terminal,
        ];
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, ...}|null
     */
    private static function normalizeCommand(array $command): ?array
    {
        $type = is_string($command['type'] ?? null) ? $command['type'] : null;

        if ($type === null || ($type !== 'start_child_workflow'
            && (array_key_exists('await', $command) || array_key_exists('workflow_id', $command)))) {
            return null;
        }

        $scopeMetadata = self::operationScopeMetadata($command);
        $cleanupMetadata = ScopedCancellationCleanup::metadata($command);
        if ($cleanupMetadata === null || ($cleanupMetadata !== [] && $type !== 'start_timer')) {
            return null;
        }
        if (array_key_exists('cancellation_scope_id', $command)
            && ($scopeMetadata === [] || ! in_array(
                $type,
                ['schedule_activity', 'start_timer', 'start_child_workflow', 'open_signal_wait', 'open_condition_wait'],
                true
            ))) {
            return null;
        }
        $normalized = match ($type) {
            'cancel_selection_operation' => self::normalizeCancelSelectionOperationCommand($command),
            'complete_workflow' => self::normalizeCompleteWorkflowCommand($command),
            'fail_workflow' => self::normalizeFailWorkflowCommand($command),
            'schedule_activity' => self::normalizeScheduleActivityCommand($command),
            'start_timer' => self::normalizeStartTimerCommand($command),
            'start_child_workflow' => self::normalizeStartChildWorkflowCommand($command),
            'start_service_operation' => self::normalizeStartServiceOperationCommand($command),
            'continue_as_new' => self::normalizeContinueAsNewCommand($command),
            'complete_update' => self::normalizeCompleteUpdateCommand($command),
            'fail_update' => self::normalizeFailUpdateCommand($command),
            'record_side_effect' => self::normalizeRecordSideEffectCommand($command),
            'record_local_activity' => self::normalizeRecordLocalActivityCommand($command),
            'record_version_marker' => self::normalizeRecordVersionMarkerCommand($command),
            'upsert_memo' => self::normalizeUpsertMemoCommand($command),
            'upsert_search_attributes' => self::normalizeUpsertSearchAttributesCommand($command),
            'open_condition_wait' => self::normalizeOpenConditionWaitCommand($command),
            'open_signal_wait' => self::normalizeOpenSignalWaitCommand($command),
            default => null,
        };
        return $normalized === null ? null : [...$normalized, ...$scopeMetadata, ...$cleanupMetadata];
    }

    /** @param array<string, mixed> $command
     * @return array{cancellation_scope_id?: string}
     */
    private static function operationScopeMetadata(array $command): array
    {
        $scopeId = $command['cancellation_scope_id'] ?? null;
        return is_string($scopeId) && trim($scopeId) !== '' && strlen($scopeId) <= 255
            && preg_match('//u', $scopeId) === 1 ? [
                'cancellation_scope_id' => $scopeId,
            ] : [];
    }

    /**
     * Scope opening is checkpointed separately. Every operation in this batch
     * must already have its exact-run scope before the first admission.
     * @param list<array{type: string, ...}> $commands
     */
    private static function operationScopesAreRecorded(WorkflowRun $run, array $commands, int $sequence): bool
    {
        foreach ($commands as $command) {
            if (isset($command['cancellation_scope_id']) && in_array(
                $command['type'],
                ['schedule_activity', 'start_timer', 'start_child_workflow', 'open_signal_wait', 'open_condition_wait'],
                true,
            ) && ! CancellationScopeHistory::isRecordedBefore($run, $command['cancellation_scope_id'], $sequence)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $command
     */
    private static function normalizeCancelSelectionOperationCommand(array $command): ?array
    {
        $groupId = self::normalizeOptionalString($command['selection_group_id'] ?? null);
        $memberKey = $command['member_key'] ?? null;
        $memberIndex = $command['member_index'] ?? null;
        $memberBase = $command['member_base_sequence'] ?? null;
        $memberSize = $command['member_size'] ?? null;
        $operationKind = self::normalizeOptionalString($command['operation_kind'] ?? null);
        $operationIdentity = self::normalizeOptionalString($command['operation_identity'] ?? null);
        if ($groupId === null || ! preg_match('/^select-calls:[1-9][0-9]*:[1-9][0-9]*$/', $groupId)
            || ! self::validSelectionKey($memberKey)
            || ! is_int($memberIndex) || $memberIndex < 0
            || ! is_int($memberBase) || $memberBase < 1
            || ! is_int($memberSize) || $memberSize < 1
            || $operationKind === null || ! in_array(
                $operationKind,
                ['activity', 'child', 'timer', 'signal', 'condition', 'group'],
                true,
            )
            || $operationIdentity === null) {
            return null;
        }

        return [
            'type' => 'cancel_selection_operation',
            'selection_group_id' => $groupId,
            'member_key' => $memberKey,
            'member_index' => $memberIndex,
            'member_base_sequence' => $memberBase,
            'member_size' => $memberSize,
            'operation_kind' => $operationKind,
            'operation_identity' => $operationIdentity,
        ];
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     condition_key?: string,
     *     condition_definition_fingerprint?: string,
     *     condition_wait_occurrence_id?: string,
     *     timeout_seconds?: int
     * }|null
     */
    private static function normalizeOpenConditionWaitCommand(array $command): ?array
    {
        $deadlineFields = ConditionOccurrenceDeadline::fields($command);
        if ($deadlineFields === null || self::hasInvalidWaitTimeoutSeconds($command)) {
            return null;
        }

        $parallelMetadata = self::normalizeParallelCommandMetadata($command, 'condition');
        if ($parallelMetadata === null) {
            return null;
        }
        $occurrenceId = self::normalizeOptionalString($command['condition_wait_occurrence_id'] ?? null);
        $clockPolicy = $command[ConditionWaitResolutionClock::POLICY_FIELD] ?? null;
        if (array_key_exists(ConditionWaitResolutionClock::POLICY_FIELD, $command)
            && ($clockPolicy !== ConditionWaitResolutionClock::POLICY || $parallelMetadata !== [] || $occurrenceId === null)) {
            return null;
        }

        return array_filter([
            'type' => 'open_condition_wait',
            'condition_key' => self::normalizeOptionalString($command['condition_key'] ?? null),
            'condition_definition_fingerprint' => self::normalizeOptionalString(
                $command['condition_definition_fingerprint'] ?? null,
            ),
            'condition_wait_occurrence_id' => $occurrenceId,
            ConditionWaitResolutionClock::POLICY_FIELD => $clockPolicy,
            'timeout_seconds' => self::normalizeWaitTimeoutSeconds($command),
            ...$deadlineFields,
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     signal_name: string,
     *     timeout_seconds?: int
     * }|null
     */
    private static function normalizeOpenSignalWaitCommand(array $command): ?array
    {
        $signalName = self::normalizeOptionalString($command['signal_name'] ?? null);

        if ($signalName === null) {
            return null;
        }

        if (self::hasInvalidWaitTimeoutSeconds($command)) {
            return null;
        }

        $parallelMetadata = self::normalizeParallelCommandMetadata($command, 'signal');
        if ($parallelMetadata === null) {
            return null;
        }

        return array_filter([
            'type' => 'open_signal_wait',
            'signal_name' => $signalName,
            'timeout_seconds' => self::normalizeWaitTimeoutSeconds($command),
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     */
    private static function hasInvalidWaitTimeoutSeconds(array $command): bool
    {
        if (! array_key_exists('timeout_seconds', $command) || $command['timeout_seconds'] === null) {
            return false;
        }

        return ! is_int($command['timeout_seconds']) || $command['timeout_seconds'] < 0;
    }

    /**
     * @param array<string, mixed> $command
     */
    private static function normalizeWaitTimeoutSeconds(array $command): ?int
    {
        $timeoutSeconds = $command['timeout_seconds'] ?? null;

        return is_int($timeoutSeconds) ? $timeoutSeconds : null;
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, result?: mixed, payload_codec?: string}|null
     */
    private static function normalizeCompleteWorkflowCommand(array $command): ?array
    {
        $result = self::normalizeCommandPayloadString($command, 'result');

        if ($result === null) {
            return null;
        }

        return array_filter([
            'type' => 'complete_workflow',
            'result' => $result['payload'],
            'payload_codec' => $result['payload_codec'],
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     message: string,
     *     exception_class?: string,
     *     exception_type?: string,
     *     exception?: array<string, mixed>,
     *     non_retryable?: bool,
     *     failed_step_sequence?: int,
     *     failed_activity_execution_id?: string
     * }|null
     */
    private static function normalizeFailWorkflowCommand(array $command): ?array
    {
        $message = self::normalizeRequiredString($command['message'] ?? null);

        if ($message === null) {
            return null;
        }

        return array_filter([
            'type' => 'fail_workflow',
            'message' => $message,
            'exception_class' => self::normalizeOptionalString($command['exception_class'] ?? null),
            'exception_type' => self::normalizeOptionalString($command['exception_type'] ?? null),
            'exception' => self::normalizeExceptionPayload($command['exception'] ?? null),
            'non_retryable' => is_bool($command['non_retryable'] ?? null) ? $command['non_retryable'] : null,
            'failed_step_sequence' => self::normalizePositiveInt($command['failed_step_sequence'] ?? null),
            'failed_activity_execution_id' => self::normalizeOptionalString(
                $command['failed_activity_execution_id'] ?? null
            ),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     activity_type: string,
     *     arguments?: string|null,
     *     payload_codec?: string|null,
     *     connection?: string|null,
     *     queue?: string|null,
     *     retry_policy?: array<string, mixed>,
     *     start_to_close_timeout?: int,
     *     schedule_to_start_timeout?: int,
     *     schedule_to_close_timeout?: int,
     *     heartbeat_timeout?: int,
     *     cancellation_policy?: string,
     *     worker_session?: array<string, mixed>
     * }|null
     */
    private static function normalizeScheduleActivityCommand(array $command): ?array
    {
        $activityType = self::normalizeRequiredString($command['activity_type'] ?? null);
        $retryPolicy = self::normalizeActivityRetryPolicy($command['retry_policy'] ?? null);
        $startToCloseTimeout = self::normalizePositiveInt($command['start_to_close_timeout'] ?? null);
        $scheduleToStartTimeout = self::normalizePositiveInt($command['schedule_to_start_timeout'] ?? null);
        $scheduleToCloseTimeout = self::normalizePositiveInt($command['schedule_to_close_timeout'] ?? null);
        $heartbeatTimeout = self::normalizePositiveInt($command['heartbeat_timeout'] ?? null);
        $cancellationPolicy = self::normalizeOptionalString($command['cancellation_policy'] ?? null);
        $arguments = self::normalizeCommandPayloadString($command, 'arguments');

        if ($activityType === null) {
            return null;
        }

        if ($arguments === null) {
            return null;
        }

        if (($command['retry_policy'] ?? null) !== null && $retryPolicy === null) {
            return null;
        }

        if (($command['cancellation_policy'] ?? null) !== null
            && ($cancellationPolicy === null || CancellationPolicy::tryFrom($cancellationPolicy) === null
                || ($cancellationPolicy === CancellationPolicy::Abandon->value && $scheduleToCloseTimeout === null))) {
            return null;
        }

        foreach (
            [
                'start_to_close_timeout' => $startToCloseTimeout,
                'schedule_to_start_timeout' => $scheduleToStartTimeout,
                'schedule_to_close_timeout' => $scheduleToCloseTimeout,
                'heartbeat_timeout' => $heartbeatTimeout,
            ] as $field => $value
        ) {
            if (($command[$field] ?? null) !== null && $value === null) {
                return null;
            }
        }

        $parallelMetadata = self::normalizeParallelCommandMetadata($command, 'activity');
        if ($parallelMetadata === null) {
            return null;
        }

        return array_filter([
            'type' => 'schedule_activity',
            'activity_type' => $activityType,
            'arguments' => $arguments['payload'],
            'payload_codec' => $arguments['payload_codec'],
            'connection' => self::normalizeOptionalString($command['connection'] ?? null),
            'queue' => self::normalizeOptionalString($command['queue'] ?? null),
            'retry_policy' => $retryPolicy,
            'start_to_close_timeout' => $startToCloseTimeout,
            'schedule_to_start_timeout' => $scheduleToStartTimeout,
            'schedule_to_close_timeout' => $scheduleToCloseTimeout,
            'heartbeat_timeout' => $heartbeatTimeout,
            'cancellation_policy' => $cancellationPolicy,
            'worker_session' => self::normalizeWorkerSessionCommand($command['worker_session'] ?? null),
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function normalizeWorkerSessionCommand(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $sessionId = self::normalizeRequiredString($value['session_id'] ?? null);

        if ($sessionId === null) {
            return null;
        }

        return array_filter([
            'session_id' => $sessionId,
            'connection' => self::normalizeOptionalString($value['connection'] ?? null),
            'queue' => self::normalizeOptionalString($value['queue'] ?? null),
            'requirements' => self::normalizeStringList($value['requirements'] ?? null),
            'lease_seconds' => self::normalizePositiveInt($value['lease_seconds'] ?? null),
            'ttl_seconds' => self::normalizePositiveInt($value['ttl_seconds'] ?? null),
            'max_concurrent_activities' => self::normalizePositiveInt($value['max_concurrent_activities'] ?? null),
            'create_if_missing' => is_bool($value['create_if_missing'] ?? null)
                ? (bool) $value['create_if_missing']
                : null,
            'allow_reacquire_after_failure' => is_bool($value['allow_reacquire_after_failure'] ?? null)
                ? (bool) $value['allow_reacquire_after_failure']
                : null,
        ], static fn (mixed $item): bool => $item !== null);
    }

    /**
     * @return list<string>|null
     */
    private static function normalizeStringList(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $strings = [];

        foreach (array_values($value) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $strings[] = trim($item);
            }
        }

        return $strings === [] ? null : array_values(array_unique($strings));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function normalizeExceptionPayload(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, delay_seconds: int}|null
     */
    private static function normalizeStartTimerCommand(array $command): ?array
    {
        if (! is_int($command['delay_seconds'] ?? null) || (int) $command['delay_seconds'] < 0) {
            return null;
        }

        $parallelMetadata = self::normalizeParallelCommandMetadata($command, 'timer');
        if ($parallelMetadata === null) {
            return null;
        }

        return [
            'type' => 'start_timer',
            'delay_seconds' => (int) $command['delay_seconds'],
            ...$parallelMetadata,
        ];
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     workflow_type: string,
     *     workflow_id?: string,
     *     arguments?: string|null,
     *     payload_codec?: string|null,
     *     connection?: string|null,
     *     queue?: string|null,
     *     parent_close_policy?: string|null,
     *     cancellation_policy?: string,
     *     retry_policy?: array<string, mixed>,
     *     execution_timeout_seconds?: int,
     *     run_timeout_seconds?: int
     * }|null
     */
    private static function normalizeStartChildWorkflowCommand(array $command): ?array
    {
        $workflowId = $command['workflow_id'] ?? null;
        if (array_key_exists('workflow_id', $command)
            && (! is_string($workflowId) || ! WorkflowInstanceId::isValidWorkerChildId($workflowId))) {
            return null;
        }

        $await = $command['await'] ?? null;
        if (array_key_exists('await', $command) && ! in_array($await, ['result', 'started'], true)) {
            return null;
        }

        $workflowType = self::normalizeRequiredString($command['workflow_type'] ?? null);
        $retryPolicy = self::normalizeActivityRetryPolicy($command['retry_policy'] ?? null);
        $executionTimeoutSeconds = self::normalizePositiveInt($command['execution_timeout_seconds'] ?? null);
        $runTimeoutSeconds = self::normalizePositiveInt($command['run_timeout_seconds'] ?? null);
        $arguments = self::normalizeCommandPayloadString($command, 'arguments');
        $cancellationPolicy = $command['cancellation_policy'] ?? null;
        if ($cancellationPolicy !== null && (! is_string($cancellationPolicy) || CancellationPolicy::tryFrom(
            $cancellationPolicy
        ) === null)) {
            return null;
        }

        if ($workflowType === null) {
            return null;
        }

        if ($arguments === null) {
            return null;
        }

        if (($command['retry_policy'] ?? null) !== null && $retryPolicy === null) {
            return null;
        }

        foreach (
            [
                'execution_timeout_seconds' => $executionTimeoutSeconds,
                'run_timeout_seconds' => $runTimeoutSeconds,
            ] as $field => $value
        ) {
            if (($command[$field] ?? null) !== null && $value === null) {
                return null;
            }
        }

        $parallelMetadata = self::normalizeParallelCommandMetadata($command, 'child');
        if ($parallelMetadata === null) {
            return null;
        }

        return array_filter([
            'type' => 'start_child_workflow',
            'workflow_type' => $workflowType,
            'workflow_id' => $workflowId,
            'arguments' => $arguments['payload'],
            'payload_codec' => $arguments['payload_codec'],
            'connection' => self::normalizeOptionalString($command['connection'] ?? null),
            'queue' => self::normalizeOptionalString($command['queue'] ?? null),
            'parent_close_policy' => self::normalizeOptionalString($command['parent_close_policy'] ?? null),
            'await' => $await === 'started' ? $await : null,
            'cancellation_policy' => $cancellationPolicy,
            'retry_policy' => $retryPolicy,
            'execution_timeout_seconds' => $executionTimeoutSeconds,
            'run_timeout_seconds' => $runTimeoutSeconds,
            ...$parallelMetadata,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array<string, mixed>|null
     */
    private static function normalizeParallelCommandMetadata(array $command, string $leafKind): ?array
    {
        $fields = [
            'parallel_group_id',
            'parallel_group_kind',
            'parallel_group_mode',
            'parallel_group_policy',
            'parallel_group_base_sequence',
            'parallel_group_size',
            'parallel_group_index',
            'selection_member_key',
            'selection_member_index',
            'selection_member_base_sequence',
            'selection_member_size',
            'selection_member_kind',
        ];
        $present = array_key_exists('parallel_group_path', $command);
        foreach ($fields as $field) {
            $present = $present || array_key_exists($field, $command);
        }
        if (! $present) {
            return [];
        }

        $path = $command['parallel_group_path'] ?? null;
        $top = self::normalizeParallelCommandEntry($command, $leafKind);
        if ($top === null || ! is_array($path) || ! array_is_list($path) || $path === []) {
            return null;
        }

        $normalizedPath = [];
        foreach ($path as $entry) {
            $normalized = is_array($entry)
                ? self::normalizeParallelCommandEntry($entry, $leafKind)
                : null;
            if ($normalized === null) {
                return null;
            }
            $normalizedPath[] = $normalized;
        }

        if ($normalizedPath[array_key_last($normalizedPath)] !== $top) {
            return null;
        }

        return [
            ...$top,
            'parallel_group_path' => $normalizedPath,
        ];
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>|null
     */
    private static function normalizeParallelCommandEntry(array $value, string $leafKind): ?array
    {
        if (array_key_exists('parallel_group_policy', $value)) {
            return null;
        }
        $id = $value['parallel_group_id'] ?? null;
        $kind = $value['parallel_group_kind'] ?? null;
        $base = $value['parallel_group_base_sequence'] ?? null;
        $size = $value['parallel_group_size'] ?? null;
        $index = $value['parallel_group_index'] ?? null;
        $mode = $value['parallel_group_mode'] ?? 'all';
        $limit = StructuralLimits::commandBatchSizeLimit();
        if (! is_string($id) || $id === ''
            || ! is_string($kind) || ! in_array($kind, [$leafKind, 'mixed'], true)
            || ! is_int($base) || $base < 1
            || ! is_int($size) || $size < 1 || ($limit > 0 && $size > $limit)
            || ! is_int($index) || $index < 0 || $index >= $size
            || ! is_string($mode) || ! in_array($mode, ['all', 'select'], true)) {
            return null;
        }

        $prefix = $mode === 'select' ? 'select-calls' : match ($kind) {
            'activity' => 'parallel-activities',
            'child' => 'parallel-children',
            'timer' => 'parallel-timers',
            default => 'parallel-calls',
        };
        if ($id !== sprintf('%s:%d:%d', $prefix, $base, $size)) {
            return null;
        }

        $memberKey = $value['selection_member_key'] ?? null;
        $memberIndex = $value['selection_member_index'] ?? null;
        $memberBase = $value['selection_member_base_sequence'] ?? null;
        $memberSize = $value['selection_member_size'] ?? null;
        $memberKind = $value['selection_member_kind'] ?? null;
        if ($mode === 'select' && (
            ! self::validSelectionKey($memberKey)
            || ! is_int($memberIndex) || $memberIndex < 0
            || ! is_int($memberBase) || $memberBase < $base || $memberBase >= $base + $size
            || ! is_int($memberSize) || $memberSize < 1 || $memberBase + $memberSize > $base + $size
            || ! is_string($memberKind)
            || ! in_array($memberKind, ['activity', 'child', 'timer', 'signal', 'condition', 'group'], true)
        )) {
            return null;
        }

        return array_filter([
            'parallel_group_id' => $id,
            'parallel_group_kind' => $kind,
            'parallel_group_mode' => $mode === 'select' ? $mode : null,
            'parallel_group_base_sequence' => $base,
            'parallel_group_size' => $size,
            'parallel_group_index' => $index,
            'selection_member_key' => $mode === 'select' ? $memberKey : null,
            'selection_member_index' => $mode === 'select' ? $memberIndex : null,
            'selection_member_base_sequence' => $mode === 'select' ? $memberBase : null,
            'selection_member_size' => $mode === 'select' ? $memberSize : null,
            'selection_member_kind' => $mode === 'select' ? $memberKind : null,
        ], static fn (mixed $item): bool => $item !== null);
    }

    private static function validSelectionKey(mixed $value): bool
    {
        return (is_string($value) && $value !== '') || (is_int($value) && $value >= 0);
    }

    /** @param array<string, mixed> $command
     *  @return array<string, mixed>
     */
    private static function parallelMetadataForCommand(array $command): array
    {
        $path = $command['parallel_group_path'] ?? null;

        return is_array($path) ? ParallelChildGroup::payloadForPath($path) : [];
    }

    /**
     * @param list<array{type: string, ...}> $commands
     */
    private static function parallelCommandsMatchSequences(array $commands, int $baseSequence, WorkflowRun $run): bool
    {
        $commandsBySequence = [];
        $reopenedOccurrences = [];
        $sequence = $baseSequence;
        foreach ($commands as $command) {
            if (($command['type'] ?? null) === 'cancel_selection_operation') {
                continue;
            }
            $path = $command['parallel_group_path'] ?? null;
            if (is_array($path) && ($command['type'] ?? null) === 'open_condition_wait'
                && self::recordedGroupedConditionReopenMatches($run, $command)) {
                $occurrenceId = (string) $command['condition_wait_occurrence_id'];
                if (isset($reopenedOccurrences[$occurrenceId])) {
                    return false;
                }
                $reopenedOccurrences[$occurrenceId] = true;
                ++$sequence;
                continue;
            }
            $commandsBySequence[$sequence] = $command;
            if (is_array($path)) {
                foreach ($path as $entry) {
                    if (! is_array($entry)
                        || ($entry['parallel_group_base_sequence'] ?? null)
                            + ($entry['parallel_group_index'] ?? null) !== $sequence) {
                        return false;
                    }
                }
            }
            ++$sequence;
        }

        foreach ($commandsBySequence as $command) {
            $path = $command['parallel_group_path'] ?? null;
            if (! is_array($path)) {
                continue;
            }
            foreach ($path as $depth => $entry) {
                if (! is_array($entry)) {
                    return false;
                }
                $groupBase = $entry['parallel_group_base_sequence'] ?? null;
                $groupSize = $entry['parallel_group_size'] ?? null;
                if (! is_int($groupBase) || ! is_int($groupSize)) {
                    return false;
                }

                $memberBase = $entry['selection_member_base_sequence'] ?? null;
                $memberSize = $entry['selection_member_size'] ?? null;
                if (($entry['parallel_group_mode'] ?? 'all') === 'select') {
                    if (! is_int($memberBase) || ! is_int($memberSize)) {
                        return false;
                    }

                    $commandSequence = $groupBase + (int) ($entry['parallel_group_index'] ?? -1);
                    if ($commandSequence < $memberBase || $commandSequence >= $memberBase + $memberSize) {
                        return false;
                    }

                    for ($memberOffset = 0; $memberOffset < $memberSize; ++$memberOffset) {
                        $memberPath = $commandsBySequence[$memberBase + $memberOffset]['parallel_group_path'] ?? null;
                        $selectionMember = is_array($memberPath) ? ($memberPath[$depth] ?? null) : null;
                        if (! is_array($selectionMember)
                            || ($selectionMember['selection_member_key'] ?? null)
                                !== ($entry['selection_member_key'] ?? null)
                            || ($selectionMember['selection_member_index'] ?? null)
                                !== ($entry['selection_member_index'] ?? null)
                            || ($selectionMember['selection_member_base_sequence'] ?? null) !== $memberBase
                            || ($selectionMember['selection_member_size'] ?? null) !== $memberSize) {
                            return false;
                        }
                    }
                }

                for ($index = 0; $index < $groupSize; ++$index) {
                    $memberPath = $commandsBySequence[$groupBase + $index]['parallel_group_path'] ?? null;
                    $member = is_array($memberPath) ? ($memberPath[$depth] ?? null) : null;
                    if (! is_array($member)
                        || ($member['parallel_group_id'] ?? null) !== ($entry['parallel_group_id'] ?? null)
                        || ($member['parallel_group_kind'] ?? null) !== ($entry['parallel_group_kind'] ?? null)
                        || ($member['parallel_group_mode'] ?? 'all') !== ($entry['parallel_group_mode'] ?? 'all')
                        || ($member['parallel_group_base_sequence'] ?? null) !== $groupBase
                        || ($member['parallel_group_size'] ?? null) !== $groupSize
                        || ($member['parallel_group_index'] ?? null) !== $index) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * A physical reopen keeps the original authored group/member path. Only
     * existing, unresolved condition history can authorize that exception to
     * the complete new-group batch and sequence checks.
     *
     * @param array<string, mixed> $command
     */
    private static function recordedGroupedConditionReopenMatches(WorkflowRun $run, array $command): bool
    {
        $occurrenceId = self::nonEmptyString($command['condition_wait_occurrence_id'] ?? null);
        if ($occurrenceId === null) {
            return false;
        }
        $opens = $run->historyEvents->filter(
            static fn (WorkflowHistoryEvent $event): bool => $event->event_type === HistoryEventType::ConditionWaitOpened
                && ($event->payload['condition_wait_occurrence_id'] ?? null) === $occurrenceId,
        );
        $original = $opens->first();
        $latest = $opens->last();
        if (! $original instanceof WorkflowHistoryEvent || ! $latest instanceof WorkflowHistoryEvent) {
            return false;
        }
        $path = ParallelChildGroup::metadataPathFromPayload($command);
        if ($path === []
            || $path !== ParallelChildGroup::metadataPathFromPayload($original->payload)
            || $path !== ParallelChildGroup::metadataPathFromPayload($latest->payload)) {
            return false;
        }
        foreach (['condition_key', 'condition_definition_fingerprint', 'timeout_seconds'] as $field) {
            if (($command[$field] ?? null) !== ($original->payload[$field] ?? null)
                || ($command[$field] ?? null) !== ($latest->payload[$field] ?? null)) {
                return false;
            }
        }
        foreach ($path as $entry) {
            if ($entry['parallel_group_base_sequence'] + $entry['parallel_group_index']
                !== ($original->payload['sequence'] ?? null)) {
                return false;
            }
        }

        return ! $run->historyEvents->contains(
            static fn (WorkflowHistoryEvent $event): bool => $event->sequence > $latest->sequence
                && in_array(
                    $event->event_type,
                    [HistoryEventType::ConditionWaitSatisfied, HistoryEventType::ConditionWaitTimedOut],
                    true
                )
                && ($event->payload['condition_wait_occurrence_id'] ?? null) === $occurrenceId,
        );
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     endpoint_name: string,
     *     service_name: string,
     *     operation_name: string,
     *     request_payload?: string|null,
     *     payload_codec?: string|null,
     *     namespace?: string,
     *     caller_namespace?: string,
     *     service_call_id?: string,
     *     idempotency_key?: string,
     *     mode_override?: string,
     *     wait_for?: string,
     *     wait_timeout_seconds?: int,
     *     target_workflow_instance_id?: string,
     *     target_workflow_run_id?: string,
     *     connection?: string,
     *     queue?: string,
     *     business_key?: string,
     *     labels?: array<string, mixed>,
     *     memo?: array<string, mixed>,
     *     search_attributes?: array<string, mixed>,
     *     duplicate_start_policy?: string,
     *     metadata?: array<string, mixed>,
     *     request_payload_reference?: string,
     *     principal_subject?: string,
     *     principal_method?: string,
     *     principal_roles?: list<string>,
     *     principal_tenant?: string,
     *     principal_claims?: array<string, mixed>
     * }|null
     */
    private static function normalizeStartServiceOperationCommand(array $command): ?array
    {
        $endpointName = self::normalizeRequiredString($command['endpoint_name'] ?? null);
        $serviceName = self::normalizeRequiredString($command['service_name'] ?? null);
        $operationName = self::normalizeRequiredString($command['operation_name'] ?? null);
        $requestPayload = self::normalizeCommandPayloadString($command, 'request_payload');
        $modeOverride = self::normalizeServiceOperationMode($command['mode_override'] ?? null);
        $waitFor = self::normalizeServiceOperationWaitFor($command['wait_for'] ?? null);
        $waitTimeoutSeconds = self::normalizeNonNegativeInt($command['wait_timeout_seconds'] ?? null);

        if ($endpointName === null || $serviceName === null || $operationName === null || $requestPayload === null) {
            return null;
        }

        if (($command['mode_override'] ?? null) !== null && $modeOverride === null) {
            return null;
        }

        if (($command['wait_for'] ?? null) !== null && $waitFor === null) {
            return null;
        }

        if (($command['wait_timeout_seconds'] ?? null) !== null && $waitTimeoutSeconds === null) {
            return null;
        }

        if ($waitTimeoutSeconds !== null
            && $waitTimeoutSeconds > UpdateWaitPolicy::MAX_COMPLETION_TIMEOUT_SECONDS) {
            return null;
        }

        return array_filter([
            'type' => 'start_service_operation',
            'endpoint_name' => $endpointName,
            'service_name' => $serviceName,
            'operation_name' => $operationName,
            'request_payload' => $requestPayload['payload'],
            'payload_codec' => $requestPayload['payload_codec'],
            'namespace' => self::normalizeOptionalString($command['namespace'] ?? null),
            'caller_namespace' => self::normalizeOptionalString($command['caller_namespace'] ?? null),
            'service_call_id' => self::normalizeOptionalString($command['service_call_id'] ?? null),
            'idempotency_key' => self::normalizeOptionalString($command['idempotency_key'] ?? null),
            'mode_override' => $modeOverride,
            'wait_for' => $waitFor,
            'wait_timeout_seconds' => $waitTimeoutSeconds,
            'target_workflow_instance_id' => self::normalizeOptionalString(
                $command['target_workflow_instance_id'] ?? null,
            ),
            'target_workflow_run_id' => self::normalizeOptionalString($command['target_workflow_run_id'] ?? null),
            'connection' => self::normalizeOptionalString($command['connection'] ?? null),
            'queue' => self::normalizeOptionalString($command['queue'] ?? null),
            'business_key' => self::normalizeOptionalString($command['business_key'] ?? null),
            'labels' => is_array($command['labels'] ?? null) ? $command['labels'] : null,
            'memo' => is_array($command['memo'] ?? null) ? $command['memo'] : null,
            'search_attributes' => is_array($command['search_attributes'] ?? null)
                ? $command['search_attributes']
                : null,
            'duplicate_start_policy' => self::normalizeOptionalString($command['duplicate_start_policy'] ?? null),
            'metadata' => is_array($command['metadata'] ?? null) ? $command['metadata'] : null,
            'request_payload_reference' => self::normalizeOptionalString($command['request_payload_reference'] ?? null),
            'principal_subject' => self::normalizeOptionalString($command['principal_subject'] ?? null),
            'principal_method' => self::normalizeOptionalString($command['principal_method'] ?? null),
            'principal_roles' => self::normalizeStringList($command['principal_roles'] ?? null),
            'principal_tenant' => self::normalizeOptionalString($command['principal_tenant'] ?? null),
            'principal_claims' => is_array($command['principal_claims'] ?? null) ? $command['principal_claims'] : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function normalizeServiceOperationMode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        return in_array($value, ['sync', 'async'], true) ? $value : null;
    }

    private static function normalizeServiceOperationWaitFor(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        return in_array($value, ['accepted', 'completed'], true) ? $value : null;
    }

    private static function normalizeNonNegativeInt(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, arguments?: string|null, payload_codec?: string, workflow_type?: string}|null
     */
    private static function normalizeContinueAsNewCommand(array $command): ?array
    {
        $workflowType = self::normalizeOptionalString($command['workflow_type'] ?? null);
        $arguments = self::normalizeCommandPayloadString($command, 'arguments');
        $queue = self::normalizeOptionalString($command['queue'] ?? null);

        if (($command['workflow_type'] ?? null) !== null && $workflowType === null) {
            return null;
        }

        if ($arguments === null) {
            return null;
        }

        if (($command['queue'] ?? null) !== null && $queue === null) {
            return null;
        }

        return array_filter([
            'type' => 'continue_as_new',
            'arguments' => $arguments['payload'] === '' ? null : $arguments['payload'],
            'payload_codec' => $arguments['payload'] === '' ? null : $arguments['payload_codec'],
            'workflow_type' => $workflowType,
            'queue' => $queue,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{payload: string|null, payload_codec: string|null}|null
     */
    private static function normalizeCommandPayloadString(array $command, string $field): ?array
    {
        $payloadCodec = self::normalizeOptionalPayloadCodec($command['payload_codec'] ?? null);

        if (($command['payload_codec'] ?? null) !== null && $payloadCodec === null) {
            return null;
        }

        if (! array_key_exists($field, $command) || $command[$field] === null) {
            return [
                'payload' => null,
                'payload_codec' => null,
            ];
        }

        try {
            $resolved = PayloadEnvelopeResolver::resolveCommandPayloadWithCodec($command[$field], $field);
        } catch (ValidationException) {
            return null;
        }

        $payload = $resolved['payload'];

        if ($payload !== null && ! is_string($payload)) {
            return null;
        }

        $envelopeCodec = is_string($resolved['codec'] ?? null) && $resolved['codec'] !== ''
            ? $resolved['codec']
            : null;

        if ($payloadCodec !== null && $envelopeCodec !== null && $payloadCodec !== $envelopeCodec) {
            return null;
        }

        return [
            'payload' => $payload,
            'payload_codec' => $payload !== null ? ($payloadCodec ?? $envelopeCodec) : null,
        ];
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, update_id: string, result?: string|null, payload_codec?: string|null}|null
     */
    private static function normalizeCompleteUpdateCommand(array $command): ?array
    {
        $updateId = self::normalizeRequiredString($command['update_id'] ?? null);
        $result = self::normalizeCommandPayloadString($command, 'result');

        if ($updateId === null || $result === null) {
            return null;
        }

        return array_filter([
            'type' => 'complete_update',
            'update_id' => $updateId,
            'result' => $result['payload'],
            'payload_codec' => $result['payload_codec'],
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     update_id: string,
     *     message: string,
     *     exception_class?: string,
     *     exception_type?: string,
     *     non_retryable?: bool
     * }|null
     */
    private static function normalizeFailUpdateCommand(array $command): ?array
    {
        $updateId = self::normalizeRequiredString($command['update_id'] ?? null);
        $message = self::normalizeRequiredString($command['message'] ?? null);

        if ($updateId === null || $message === null) {
            return null;
        }

        return array_filter([
            'type' => 'fail_update',
            'update_id' => $updateId,
            'message' => $message,
            'exception_class' => self::normalizeOptionalString($command['exception_class'] ?? null),
            'exception_type' => self::normalizeOptionalString($command['exception_type'] ?? null),
            'non_retryable' => is_bool($command['non_retryable'] ?? null) ? $command['non_retryable'] : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, result: string, payload_codec?: string|null}|null
     */
    private static function normalizeRecordSideEffectCommand(array $command): ?array
    {
        $result = self::normalizeCommandPayloadString($command, 'result');

        if ($result === null || ! is_string($result['payload'] ?? null) || $result['payload'] === '') {
            return null;
        }

        return array_filter([
            'type' => 'record_side_effect',
            'result' => $result['payload'],
            'payload_codec' => $result['payload_codec'],
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, ...}|null
     */
    private static function normalizeRecordLocalActivityCommand(array $command): ?array
    {
        try {
            return WorkflowCommandNormalizer::normalize([$command])[0] ?? null;
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, change_id: string, version: int, min_supported: int, max_supported: int}|null
     */
    private static function normalizeRecordVersionMarkerCommand(array $command): ?array
    {
        $changeId = self::normalizeRequiredString($command['change_id'] ?? null);

        if ($changeId === null) {
            return null;
        }

        if (! is_int($command['version'] ?? null)) {
            return null;
        }

        if (! is_int($command['min_supported'] ?? null)) {
            return null;
        }

        if (! is_int($command['max_supported'] ?? null)) {
            return null;
        }

        try {
            $versionCall = new VersionCall(
                $changeId,
                (int) $command['min_supported'],
                (int) $command['max_supported'],
            );
        } catch (LogicException) {
            return null;
        }

        $version = (int) $command['version'];

        if ($version < $versionCall->minSupported || $version > $versionCall->maxSupported) {
            return null;
        }

        return [
            'type' => 'record_version_marker',
            'change_id' => $versionCall->changeId,
            'version' => $version,
            'min_supported' => $versionCall->minSupported,
            'max_supported' => $versionCall->maxSupported,
        ];
    }

    /**
     * @param array<string, mixed> $command
     * @return array{
     *     type: string,
     *     attributes: array<string, scalar|list<string>|null>,
     *     attribute_types?: array<string, string>
     * }|null
     */
    private static function normalizeUpsertSearchAttributesCommand(array $command): ?array
    {
        if (! is_array($command['attributes'] ?? null)) {
            return null;
        }

        try {
            $call = new UpsertSearchAttributesCall($command['attributes']);
        } catch (LogicException) {
            return null;
        }

        $attributeTypes = self::normalizeSearchAttributeTypes($command['attribute_types'] ?? null);

        if ($attributeTypes === null) {
            return null;
        }

        try {
            SearchAttributeUpsertService::assertDeclaredTypesCompatible($call, $attributeTypes);
        } catch (InvalidArgumentException) {
            return null;
        }

        return [
            'type' => 'upsert_search_attributes',
            'attributes' => $call->attributes,
        ] + array_filter([
            'attribute_types' => $attributeTypes,
        ], static fn (mixed $value): bool => $value !== []);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{type: string, entries: array{codec: string, blob: string}}|null
     */
    private static function normalizeUpsertMemoCommand(array $command): ?array
    {
        if (! is_array($command['entries'] ?? null)) {
            return null;
        }

        try {
            $resolved = PayloadEnvelopeResolver::resolveCommandPayloadWithCodec($command['entries'], 'entries');
            if (($resolved['codec'] ?? null) !== MemoPayload::CODEC || ! is_string($resolved['payload'])) {
                return null;
            }

            $entries = MemoPayload::canonicalMapEnvelope([
                'codec' => $resolved['codec'],
                'blob' => $resolved['payload'],
            ]);
            new UpsertMemosCall(MemoPayload::decodeEntries($entries));
        } catch (CodecDecodeException|InvalidArgumentException|LogicException|ValidationException) {
            return null;
        }

        return [
            'type' => 'upsert_memo',
            'entries' => $entries,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeSearchAttributeTypes(mixed $types): ?array
    {
        if ($types === null) {
            return [];
        }

        if (! is_array($types)) {
            return null;
        }

        $normalized = [];

        foreach ($types as $key => $type) {
            if (
                ! is_string($key)
                || ! is_string($type)
                || ! in_array($type, WorkflowSearchAttribute::VALID_TYPES, true)
            ) {
                return null;
            }

            $normalized[$key] = $type;
        }

        ksort($normalized);

        return $normalized;
    }

    private static function normalizeRequiredString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function normalizeOptionalString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::normalizeRequiredString($value);
    }

    private static function normalizeOptionalPayloadCodec(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CodecRegistry::canonicalize(trim($value));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function canonicalPayloadCodec(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CodecRegistry::canonicalize(trim($value));
    }

    private static function normalizePositiveInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value) || $value < 1) {
            return null;
        }

        return $value;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function normalizeActivityRetryPolicy(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            return null;
        }

        $policy = [];

        if (array_key_exists('max_attempts', $value)) {
            if (! is_int($value['max_attempts']) || $value['max_attempts'] < 1) {
                return null;
            }

            $policy['max_attempts'] = $value['max_attempts'];
        }

        if (array_key_exists('backoff_seconds', $value)) {
            if (! is_array($value['backoff_seconds'])) {
                return null;
            }

            $backoff = [];
            foreach (array_values($value['backoff_seconds']) as $seconds) {
                if (! is_int($seconds) || $seconds < 0) {
                    return null;
                }

                $backoff[] = $seconds;
            }

            $policy['backoff_seconds'] = $backoff;
        }

        if (array_key_exists('non_retryable_error_types', $value)) {
            if (! is_array($value['non_retryable_error_types'])) {
                return null;
            }

            $types = [];
            foreach (array_values($value['non_retryable_error_types']) as $type) {
                if (! is_string($type) || trim($type) === '') {
                    return null;
                }

                $types[] = trim($type);
            }

            $policy['non_retryable_error_types'] = array_values(array_unique($types));
        }

        return $policy === [] ? null : $policy;
    }

    /**
     * @return array<string, mixed>
     */
    private static function workerHistoryEventPayload(WorkflowHistoryEvent $event, WorkflowRun $run): array
    {
        $payload = is_array($event->payload) ? $event->payload : [];

        if ($event->event_type !== HistoryEventType::SignalReceived) {
            return $payload;
        }

        $signalId = self::nonEmptyString($payload['signal_id'] ?? null);

        if ($signalId === null) {
            return $payload;
        }

        /** @var WorkflowSignal|null $signal */
        $signal = ConfiguredV2Models::query('signal_model', WorkflowSignal::class)
            ->whereKey($signalId)
            ->where('workflow_run_id', $run->id)
            ->first();

        if (! $signal instanceof WorkflowSignal) {
            return $payload;
        }

        $codec = self::nonEmptyString($signal->payload_codec)
            ?? self::nonEmptyString($run->payload_codec)
            ?? CodecRegistry::defaultCodec();
        $namespace = is_string($run->namespace) ? $run->namespace : null;

        $storedArguments = self::nonEmptyString($signal->arguments);

        if ($storedArguments !== null) {
            $payload['arguments'] = ExternalPayloads::wireEnvelope($storedArguments, $codec, $namespace);
        }

        if (! array_key_exists('payload_codec', $payload) || $payload['payload_codec'] === null) {
            $payload['payload_codec'] = $codec;
        }

        if (! array_key_exists('signal_name', $payload) || $payload['signal_name'] === null) {
            $payload['signal_name'] = self::nonEmptyString($signal->signal_name);
        }

        if (! array_key_exists('signal_wait_id', $payload) || $payload['signal_wait_id'] === null) {
            $payload['signal_wait_id'] = self::nonEmptyString($signal->signal_wait_id);
        }

        if (! array_key_exists('workflow_sequence', $payload) || $payload['workflow_sequence'] === null) {
            $payload['workflow_sequence'] = is_int($signal->workflow_sequence)
                ? $signal->workflow_sequence
                : null;
        }

        return array_filter($payload, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Claim a task if it is still in Ready status.
     * Used internally by execute() to avoid double-claiming.
     */
    private function claimIfReady(string $taskId): bool
    {
        return ConfiguredV2Models::connection()->transaction(static function () use ($taskId): bool {
            /** @var WorkflowTask|null $task */
            $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)
                ->lockForUpdate()
                ->find($taskId);

            if ($task === null || $task->task_type !== TaskType::Workflow) {
                return false;
            }

            if (! in_array($task->status, [TaskStatus::Ready, TaskStatus::Leased], true)) {
                return false;
            }

            // Already leased by a prior claim() call — allow execute() to proceed.
            if ($task->status === TaskStatus::Leased) {
                /** @var WorkflowRun|null $run */
                $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)->find($task->workflow_run_id);

                return $run === null || ! WorkflowTaskTurns::tracking($run);
            }

            /** @var WorkflowRun $run */
            $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)->findOrFail($task->workflow_run_id);

            if (WorkflowTaskTurns::tracking($run)) {
                return false;
            }

            if (ConditionWaitResolutionClock::requiredForRun($run)) {
                return false;
            }

            TaskCompatibility::sync($task, $run);

            if (TaskBackendCapabilities::recordClaimFailureIfUnsupported($task) !== null) {
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

                return false;
            }

            if (! TaskCompatibility::supported($task, $run)) {
                self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

                return false;
            }

            $task->forceFill([
                'status' => TaskStatus::Leased,
                'leased_at' => now(),
                'payload' => array_replace(is_array($task->payload) ? $task->payload : [], [
                    'history_sequence_at_claim' => (int) ($run->last_history_sequence ?? 0),
                ]),
                'lease_owner' => $taskId,
                'lease_expires_at' => CancellationCleanupLease::forScopes($run),
                'attempt_count' => $task->attempt_count + 1,
                'sticky_replay_mode' => StickyExecution::claimReplayMode($task, $taskId),
                'sticky_claimed_at' => now(),
                'last_claim_failed_at' => null,
                'last_claim_error' => null,
            ])->save();

            self::projectRun($run, self::PROJECTION_RUN_RELATIONS);

            return true;
        });
    }

    /**
     * @return array{
     *     claimed: bool,
     *     task_id: string,
     *     workflow_run_id: string|null,
     *     workflow_instance_id: string|null,
     *     namespace: string|null,
     *     workflow_type: string|null,
     *     workflow_class: string|null,
     *     payload_codec: string|null,
     *     connection: string|null,
     *     queue: string|null,
     *     compatibility: string|null,
     *     lease_owner: string|null,
     *     lease_expires_at: string|null,
     *     reason: string|null,
     *     reason_detail: string|null,
     * }
     */
    private static function claimRejected(string $taskId, string $reason, string $reasonDetail): array
    {
        return [
            'claimed' => false,
            'task_id' => $taskId,
            'workflow_run_id' => null,
            'workflow_instance_id' => null,
            'namespace' => null,
            'workflow_type' => null,
            'workflow_class' => null,
            'payload_codec' => null,
            'connection' => null,
            'queue' => null,
            'compatibility' => null,
            'lease_owner' => null,
            'lease_expires_at' => null,
            'reason' => $reason,
            'reason_detail' => $reasonDetail,
        ];
    }

    /**
     * @param Throwable|array<string, mixed>|string $failure
     */
    private static function failureMessage(Throwable|array|string $failure): string
    {
        if ($failure instanceof Throwable) {
            return $failure->getMessage();
        }

        if (is_string($failure)) {
            return $failure;
        }

        return is_string($failure['message'] ?? null)
            ? $failure['message']
            : 'External workflow task failed';
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    /**
     * @return list<string>
     */
    private static function nonEmptyStrings(array $values): array
    {
        return array_values(array_filter(
            array_map(static fn (mixed $value): ?string => self::nonEmptyString($value), $values),
            static fn (?string $value): bool => $value !== null,
        ));
    }

    /**
     * Hydrate the relations the projection needs and dispatch into the
     * {@see HistoryProjectionRole} contract. Every projection emitted by the
     * standard workflow bridge projections through the role contract. Scoped
     * bounded claim and child-resolution projections use their adjacent
     * helpers, and no call site reaches into `RunSummaryProjector` directly.
     * Relation-hydration shapes live in the `PROJECTION_RUN_RELATIONS*`
     * constants rather than at each call site.
     *
     * @param list<string> $with
     */
    private static function projectRun(WorkflowRun $run, array $with = []): void
    {
        if ($with !== [] && $run::class === WorkflowRun::class) {
            // Preserve the complete fallback when its root has disappeared,
            // without retaining two inventories when a fresh root exists.
            $fresh = $run->fresh();
            if ($fresh !== null) {
                foreach ($with as $relation) {
                    $run->unsetRelation(explode('.', $relation, 2)[0]);
                }
                $run = $fresh->load($with);
            }
        } elseif ($with !== []) {
            $run = $run->fresh($with) ?? $run;
        }

        self::historyProjectionRole()->projectRun($run);
    }

    /**
     * Dispatch successful claims through the configured projection role while
     * scoping the bounded-claim hint and every indexed pending child repair
     * consumed by the default projector. Repairs owned by an earlier terminal
     * task are also eligible so a resolution recorded during that task's lease
     * cannot be stranded after it completes. The role still receives
     * projectRun(), including when an application binds a custom implementation
     * that delegates to the default role. Repairs are acknowledged only after
     * it returns successfully.
     */
    private static function projectWorkflowTaskClaim(WorkflowRun $run, WorkflowTask $task): void
    {
        $pendingRepairs = ChildProjectionRepairStore::pendingFor($run, $task);
        $role = self::historyProjectionRole();

        WorkflowTaskClaimProjectionContext::run(
            $run,
            $task,
            static fn () => $role->projectRun($run),
            $pendingRepairs['events'],
        );

        ChildProjectionRepairStore::acknowledge($pendingRepairs['repairs']);
    }

    /**
     * Persist and project each newly recorded child resolution through the
     * configured role before another resolution can be coalesced onto the same
     * open task. A failed projection or acknowledgement leaves the bounded
     * repair identity available to the task's next successful claim.
     */
    private static function projectChildResolutionBestEffort(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowHistoryEvent $event,
    ): void {
        $repair = ChildProjectionRepairStore::remember($run, $task, $event);

        try {
            $role = self::historyProjectionRole();

            ChildResolutionProjectionContext::run($run, $task, $event, static fn () => $role->projectRun($run));

            ChildProjectionRepairStore::acknowledge([$repair]);
        } catch (Throwable $exception) {
            Log::warning('Workflow child-resolution projection repair remains pending.', [
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_history_event_id' => $event->id,
                'workflow_task_id' => $task->id,
                'exception_class' => get_class($exception),
                'exception_message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Child-workflow state transitions must remain durable even when the
     * operator-facing projection is stale; rebuild can repair projections
     * from history, but it cannot recover a rolled-back child completion.
     *
     * @param list<string> $with
     */
    private static function projectRunBestEffort(
        WorkflowRun $run,
        array $with = [],
        string $operation = 'projection'
    ): void {
        try {
            self::projectRun($run, $with);
        } catch (Throwable $exception) {
            Log::warning('Workflow run projection failed after child-workflow state changed.', [
                'operation' => $operation,
                'workflow_run_id' => $run->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'exception_class' => get_class($exception),
                'exception_message' => $exception->getMessage(),
            ]);
        }
    }

    private static function isChildWorkflowRun(WorkflowRun $run): bool
    {
        return WorkflowLink::query()
            ->where('link_type', 'child_workflow')
            ->where('child_workflow_run_id', $run->id)
            ->exists();
    }

    private static function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }

    private function inheritTypedVisibilityMetadata(WorkflowRun $sourceRun, WorkflowRun $targetRun): void
    {
        app(MemoUpsertService::class)->inheritFromParent($sourceRun, $targetRun, 1);
        app(SearchAttributeUpsertService::class)->inheritFromParent($sourceRun, $targetRun, 1);

        $targetRun->unsetRelation('memos');
        $targetRun->unsetRelation('searchAttributes');
    }
}
