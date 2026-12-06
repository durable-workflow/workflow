<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use Workflow\Serializers\CodecRegistry;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\CommandStatus;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\SignalStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Enums\UpdateStatus;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowMemo;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;

/**
 * @api Stable v2 server/operator import entry point for embedded history bundles.
 */
final class EmbeddedV2HistoryImport
{
    /**
     * Serialized payload fields in the frozen history-event contract.
     *
     * @var array<string, list<string>>
     */
    private const HISTORY_EVENT_PAYLOAD_FIELDS = [
        'ActivityCompleted' => ['result'],
        'ChildRunCompleted' => ['output', 'result'],
        'MemoUpserted' => ['entries', 'merged'],
        'ServiceOperationScheduled' => ['request_payload', 'response_payload'],
        'ServiceCallStarted' => ['request_payload', 'response_payload'],
        'ServiceCallCompleted' => ['request_payload', 'response_payload'],
        'ServiceCallFailed' => ['request_payload', 'response_payload'],
        'ServiceCallCancelled' => ['request_payload', 'response_payload'],
        'SideEffectRecorded' => ['result'],
        'SignalReceived' => ['arguments'],
        'SignalApplied' => ['arguments', 'value'],
        'UpdateAccepted' => ['arguments'],
        'UpdateRejected' => ['arguments'],
        'UpdateApplied' => ['arguments'],
        'UpdateCompleted' => ['result'],
        'WorkflowCompleted' => ['output'],
    ];

    /**
     * @var list<string>
     */
    private const ACTIVITY_SNAPSHOT_EVENT_TYPES = [
        'ActivityScheduled',
        'ActivityStarted',
        'ActivityHeartbeatRecorded',
        'ActivityRetryScheduled',
        'ActivityCompleted',
        'ActivityFailed',
        'ActivityCancelled',
        'ActivityTimedOut',
    ];

    /**
     * @var list<string>
     */
    private const FAILURE_PAYLOAD_EVENT_TYPES = [
        'ActivityRetryScheduled',
        'ActivityFailed',
        'ChildRunFailed',
        'ServiceCallFailed',
        'ServiceCallCancelled',
        'UpdateCompleted',
        'WorkflowFailed',
    ];

    /**
     * @var list<string>
     */
    private const SERVICE_CALL_EVENT_TYPES = [
        'ServiceOperationScheduled',
        'ServiceCallStarted',
        'ServiceCallCompleted',
        'ServiceCallFailed',
        'ServiceCallCancelled',
    ];

    /**
     * Payload rows copied from the history-export bundle.
     *
     * @var array<string, list<string>>
     */
    private const PAYLOAD_ROW_FIELDS = [
        'commands' => ['payload'],
        'signals' => ['arguments'],
        'updates' => ['arguments', 'result'],
        'activities' => ['arguments', 'result'],
    ];

    /**
     * Import one embedded v2 history-export bundle into the current v2 store.
     *
     * @param array<string, mixed> $bundle
     * @param array{
     *     dry_run?: bool,
     *     namespace?: string|null,
     *     import_id?: string|null,
     *     signing_key?: string|null,
     *     require_signature?: bool,
     *     allow_open_leases?: bool
     * } $options
     *
     * @return array<string, mixed>
     */
    public static function import(array $bundle, array $options = []): array
    {
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $workflow = self::workflowSummary($bundle, self::stringValue($options['namespace'] ?? null));
        $integrity = BundleIntegrityVerifier::verify($bundle, self::stringValue($options['signing_key'] ?? null));
        $eligibility = self::eligibility($bundle, $integrity, $workflow, $options);
        $base = self::baseReport($bundle, $workflow, $integrity, $eligibility, $dryRun);

        if (! $eligibility['eligible']) {
            return [
                ...$base,
                'status' => 'rejected',
                'rows' => self::emptyRows($bundle),
            ];
        }

        $namespace = self::stringValue($workflow['namespace'] ?? null);
        $connection = ConfiguredV2Models::connection();
        $existing = self::existingRunOutcome(
            $workflow['run_id'],
            self::stringValue($bundle['dedupe_key'] ?? null),
            $namespace
        );

        if ($existing['status'] === 'conflict') {
            return [
                ...$base,
                'status' => 'rejected',
                'eligibility' => self::withEligibilityError(
                    $eligibility,
                    'target.run_id_conflict',
                    'A workflow run with this run_id already exists and was not imported from the same bundle.',
                ),
                'rows' => self::emptyRows($bundle),
            ];
        }

        $instance = WorkflowInstance::query()->find($workflow['instance_id']);
        if ($instance instanceof WorkflowInstance && $instance->namespace !== $namespace) {
            return [
                ...$base,
                'status' => 'rejected',
                'eligibility' => self::withEligibilityError(
                    $eligibility,
                    'target.instance_namespace_conflict',
                    'A workflow instance with this instance_id already exists outside the target namespace.',
                ),
                'rows' => self::emptyRows($bundle),
            ];
        }

        if ($instance instanceof WorkflowInstance && $existing['status'] !== 'already_imported') {
            // The write's rules in the write's order, so a dry run reports
            // every refusal the write would make (#1361).
            $targetRuns = self::instanceRuns($instance->id, false);
            $refusal = self::pointerRefusal($instance->current_run_id, $targetRuns, false)
                ?? self::liveRunDisplacement($targetRuns, $namespace, $instance->current_run_id, $workflow)
                ?? self::successorRefusal($targetRuns, $namespace, $bundle, $workflow['run_id'])
                ?? self::resolutionRefusal($targetRuns, $namespace, $workflow, $bundle, now())
                ?? self::runNumberRefusal($targetRuns, $workflow);
            if ($refusal instanceof EmbeddedV2ImportTargetRefusal) {
                return [
                    ...$base,
                    'status' => 'rejected',
                    'eligibility' => self::withEligibilityError($eligibility, $refusal->rule, $refusal->getMessage()),
                    'rows' => self::emptyRows($bundle),
                ];
            }
        }

        if ($dryRun) {
            return [
                ...$base,
                'status' => $existing['status'] === 'already_imported' ? 'already_imported' : 'dry_run',
                'rows' => $existing['status'] === 'already_imported' ? self::emptyRows($bundle) : self::estimatedRows(
                    $bundle
                ),
            ];
        }

        if ($connection->getDriverName() === 'pgsql' && $connection->transactionLevel() !== 0) {
            return [
                ...$base,
                'status' => 'rejected',
                'eligibility' => self::withEligibilityError(
                    $eligibility,
                    'target.transaction_in_progress',
                    'PostgreSQL history import must run outside an existing transaction so its serializable transaction can be retried safely.',
                ),
                'rows' => self::emptyRows($bundle),
            ];
        }

        $importId = self::stringValue($options['import_id'] ?? null) ?? (string) Str::ulid();
        $importedAt = now();

        try {
            $rows = self::importRows(
                $connection,
                $bundle,
                $workflow,
                $existing['status'] === 'already_imported',
                $importId,
                $importedAt,
            );
        } catch (Throwable $throwable) {
            return [
                ...$base,
                'status' => 'rejected',
                'eligibility' => self::withEligibilityError(
                    $eligibility,
                    $throwable instanceof EmbeddedV2ImportTargetRefusal ? $throwable->rule : 'target.write_failed',
                    $throwable->getMessage(),
                ),
                'rows' => self::emptyRows($bundle),
            ];
        }

        return [
            ...$base,
            'status' => $existing['status'] === 'already_imported' ? 'already_imported' : 'imported',
            ...($existing['status'] === 'already_imported' ? [] : [
                'import_id' => $importId,
                'imported_at' => $importedAt->toJSON(),
            ]),
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $workflow
     * @return array<string, int>
     */
    private static function importRows(
        Connection $connection,
        array $bundle,
        array $workflow,
        bool $alreadyImported,
        string $importId,
        CarbonInterface $importedAt,
    ): array {
        $attempt = 0;
        $write = static function (Connection $transaction) use (
            $bundle,
            $workflow,
            $alreadyImported,
            $importId,
            $importedAt,
            &$attempt,
        ): array {
            if ($transaction->getDriverName() === 'pgsql') {
                if ($attempt++ > 0) {
                    // Let a conflicting importer finish before taking a new
                    // serializable snapshot. Laravel still owns the three
                    // complete transaction attempts.
                    usleep(random_int(10_000, 50_000));
                }
                // Row locks cannot lock a missing endpoint on PostgreSQL.
                // Serializable predicate checks prevent reciprocal imports
                // from both committing without seeing the other's run.
                $transaction->statement('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
            }
            if ($alreadyImported) {
                $rows = self::emptyRows($bundle);
                $rows['workflow_links'] = self::repairExistingLinks($bundle, $workflow);

                return $rows;
            }

            return self::writeBundle($bundle, $workflow, $importId, $importedAt);
        };

        return $connection->getDriverName() === 'sqlite'
            ? SqliteTransaction::run($write, 64, connection: $connection)
            : $connection->transaction($write, 3);
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $workflow
     * @return array<string, int>
     */
    private static function writeBundle(
        array $bundle,
        array $workflow,
        string $importId,
        CarbonInterface $importedAt,
    ): array {
        // Command paths lock an instance before its runs. The import instead
        // locks the target instance's runs before any other row, including the
        // runs and instances the reference and lineage checks lock, so a live
        // run cannot close, continue or be displaced while the import decides
        // whether it may add this run (#1355). A command that already holds the
        // instance can deadlock with this; the database aborts one transaction.
        $runs = self::instanceRuns((string) $workflow['instance_id'], true);

        $referenceErrors = EmbeddedV2ImportReferences::errors($bundle, $workflow, true);
        if ($referenceErrors !== []) {
            throw new InvalidArgumentException($referenceErrors[0]['message']);
        }
        $lineageErrors = EmbeddedV2ImportLineage::errors($bundle, $workflow, true);
        if ($lineageErrors !== []) {
            throw new InvalidArgumentException($lineageErrors[0]['message']);
        }
        $rows = self::emptyRows($bundle);
        $namespace = self::stringValue($workflow['namespace'] ?? null);
        $runStatus = RunStatus::from($workflow['status']);
        $runId = $workflow['run_id'];
        $instanceId = $workflow['instance_id'];
        $runNumber = self::intValue($workflow['run_number'] ?? null) ?? 1;
        $historySequence = max(
            self::intValue($workflow['last_history_sequence'] ?? null) ?? 0,
            self::maxSequence(self::listValue($bundle['history_events'] ?? null), 'sequence'),
        );
        $lastCommandSequence = self::maxSequence(self::listValue($bundle['commands'] ?? null), 'sequence');
        $messageCursor = self::maxSequence(self::listValue($bundle['commands'] ?? null), 'message_sequence');
        $payloads = self::arrayValue($bundle['payloads'] ?? null);
        $payloadCodec = self::stringValue($payloads['codec'] ?? null) ?? CodecRegistry::defaultCodec();
        $outputPayload = self::arrayValue($payloads['output'] ?? null);
        $outputPayloadCodec = ($outputPayload['available'] ?? false) === true
            ? self::stringValue($outputPayload['codec'] ?? null)
                ?? self::payloadEnvelopeCodec($outputPayload['data'] ?? null)
                ?? self::workflowOutputCodec($bundle)
            : null;

        /** @var WorkflowInstance|null $instance */
        $instance = NamespaceIdentity::constrain(WorkflowInstance::query(), $namespace)
            ->lockForUpdate()
            ->find($instanceId);

        if (! $instance instanceof WorkflowInstance) {
            /** @var WorkflowInstance $instance */
            $instance = WorkflowInstance::query()->create([
                'id' => $instanceId,
                'workflow_class' => $workflow['workflow_class'],
                'workflow_type' => $workflow['workflow_type'],
                'namespace' => $namespace,
                'business_key' => self::stringValue($workflow['business_key'] ?? null),
                'visibility_labels' => self::arrayValue($workflow['visibility_labels'] ?? null) ?? [],
                'memo' => self::arrayValue($workflow['memo'] ?? null) ?? [],
                'current_run_id' => null,
                'run_count' => $runNumber,
                'last_message_sequence' => $messageCursor,
                'started_at' => self::timestamp($workflow['started_at'] ?? null),
                'created_at' => self::timestamp($workflow['started_at'] ?? null) ?? $importedAt,
                'updated_at' => $importedAt,
            ]);
            $rows['workflow_instances']++;
        }

        if ($instance->namespace !== $namespace) {
            throw new InvalidArgumentException('The stored workflow instance no longer matches the target namespace.');
        }

        $refusal = self::pointerRefusal($instance->current_run_id, $runs, true)
            ?? self::liveRunDisplacement($runs, $namespace, $instance->current_run_id, $workflow)
            ?? self::successorRefusal($runs, $namespace, $bundle, $runId)
            ?? self::runNumberRefusal($runs, $workflow);
        if ($refusal instanceof EmbeddedV2ImportTargetRefusal) {
            throw $refusal;
        }

        \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertOrdinaryStartAllowed($instance);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->create([
            'id' => $runId,
            'workflow_instance_id' => $instanceId,
            'run_number' => $runNumber,
            'workflow_class' => $workflow['workflow_class'],
            'workflow_type' => $workflow['workflow_type'],
            'namespace' => $namespace,
            'business_key' => self::stringValue($workflow['business_key'] ?? null),
            'visibility_labels' => self::arrayValue($workflow['visibility_labels'] ?? null) ?? [],
            'status' => $runStatus->value,
            'closed_reason' => self::stringValue($workflow['closed_reason'] ?? null),
            'compatibility' => self::stringValue($workflow['compatibility'] ?? null),
            'payload_codec' => $payloadCodec,
            'output_payload_codec' => $outputPayloadCodec,
            'arguments' => self::payloadData($payloads, 'arguments'),
            'output' => self::payloadData($payloads, 'output'),
            'connection' => self::stringValue($workflow['connection'] ?? null),
            'queue' => self::stringValue($workflow['queue'] ?? null),
            'last_history_sequence' => $historySequence,
            'last_command_sequence' => $lastCommandSequence,
            'message_cursor_position' => $messageCursor,
            'started_at' => self::timestamp($workflow['started_at'] ?? null),
            'closed_at' => self::timestamp($workflow['closed_at'] ?? null),
            'archived_at' => self::timestamp($workflow['archived_at'] ?? null),
            'archive_command_id' => self::stringValue($workflow['archive_command_id'] ?? null),
            'archive_reason' => self::stringValue($workflow['archive_reason'] ?? null),
            'last_progress_at' => self::timestamp($workflow['last_progress_at'] ?? null) ?? $importedAt,
            'import_source' => EmbeddedV2ImportContract::IMPORT_SOURCE,
            'import_id' => $importId,
            'import_dedupe_key' => self::stringValue($bundle['dedupe_key'] ?? null),
            'import_contract_version' => EmbeddedV2ImportContract::VERSION,
            'imported_at' => $importedAt,
            ...(self::tracksTurns($bundle) ? [
                WorkflowTaskTurns::TRACKING_COLUMN => true,
            ] : []),
            'created_at' => self::timestamp($workflow['started_at'] ?? null) ?? $importedAt,
            'updated_at' => self::timestamp($workflow['last_progress_at'] ?? null) ?? $importedAt,
            ...(self::requiresConditionResolutionClock($bundle)
                ? [
                    ConditionWaitResolutionClock::REQUIRED_COLUMN => true,
                ]
                : []),
        ]);
        $rows['workflow_runs']++;

        $shouldBeCurrent = self::shouldBecomeCurrent($workflow, $instance->current_run_id);
        $instance->forceFill([
            'current_run_id' => $shouldBeCurrent ? $runId : $instance->current_run_id,
            'run_count' => max((int) $instance->run_count, $runNumber),
            'last_message_sequence' => max((int) $instance->last_message_sequence, $messageCursor),
            'updated_at' => $importedAt,
        ])->save();

        $rows['workflow_history_events'] += self::writeHistoryEvents($bundle, $runId);
        if (self::tracksTurns($bundle)) {
            self::writeClosedTurns($bundle, $run, $rows);
        }

        $rows['workflow_commands'] += self::writeCommands($bundle, $instanceId, $runId, $workflow);
        $rows['workflow_signal_records'] += self::writeSignals($bundle, $instanceId, $runId);
        $rows['workflow_updates'] += self::writeUpdates($bundle, $instanceId, $runId);
        $rows['workflow_tasks'] += self::writeTasks($bundle, $runId, $namespace);
        $rows['activity_executions'] += self::writeActivities($bundle, $runId, $payloadCodec);
        $rows['activity_attempts'] += self::writeActivityAttempts($bundle, $runId);
        $rows['workflow_run_timers'] += self::writeTimers($bundle, $runId);
        $rows['workflow_failures'] += self::writeFailures($bundle, $runId);
        $rows['workflow_links'] += self::writeLinks($bundle, $runId, $instanceId, $namespace);
        $rows['workflow_memos'] += self::writeMemos($workflow, $runId, $instanceId, $historySequence);
        $rows['workflow_search_attributes'] += self::writeSearchAttributes(
            $workflow,
            $runId,
            $instanceId,
            $historySequence
        );

        // Run resolution follows continue-as-new lineage from the imported
        // history before run order. The live run, existing (#1355) or
        // imported (#1361), must still resolve as current.
        $live = self::liveRun($runs, $namespace, $runId) ?? ($runStatus->isTerminal() ? null : $run);
        if ($live instanceof WorkflowRun) {
            $resolved = CurrentRunResolver::forInstance($instance, lockForUpdate: true);
            if ($resolved?->id !== $live->id) {
                throw $live->id === $runId
                    ? self::unresolvedImportRefusal($runId, $resolved?->id)
                    : self::liveRunRefusal($live);
            }
        }

        RunSummaryProjector::project($run->fresh([
            'instance',
            'tasks',
            'activityExecutions',
            'timers',
            'failures',
            'historyEvents',
            'commands',
            'signals',
            'updates',
            'childLinks.childRun.instance.currentRun',
            'childLinks.childRun.failures',
        ]) ?? $run);

        $rows['workflow_run_summaries'] = 1;

        return $rows;
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, int> $rows
     */
    private static function writeClosedTurns(array $bundle, WorkflowRun $run, array &$rows): void
    {
        $connection = $run->getConnection();
        $turns = self::listValue($bundle['workflow_task_turns']);
        foreach (array_chunk($turns, 100) as $chunk) {
            $connection->table(WorkflowTaskTurns::TABLE)->insert(array_map(static fn (array $turn): array => [
                'workflow_run_id' => $run->id,
                'turn_sequence' => $turn['turn_sequence'],
                'history_start_sequence' => $turn['history_start_sequence'],
                'history_end_sequence' => $turn['history_end_sequence'],
                'writing_task_id' => null,
            ], $chunk));
        }

        $inputs = self::listValue($bundle['workflow_task_turn_inputs']);
        foreach (array_chunk($inputs, 100) as $chunk) {
            $connection->table(WorkflowTaskTurns::INPUTS_TABLE)->insert(array_map(static fn (array $input): array => [
                'workflow_run_id' => $run->id,
                'history_sequence' => $input['history_sequence'],
                'turn_sequence' => $input['turn_sequence'],
            ], $chunk));
        }

        $rows[WorkflowTaskTurns::TABLE] = count($turns);
        $rows[WorkflowTaskTurns::INPUTS_TABLE] = count($inputs);
    }

    /**
     * @param array<string, mixed> $bundle
     */
    private static function tracksTurns(array $bundle): bool
    {
        return ($bundle['schema_version'] ?? null) === HistoryExport::TRACKED_SCHEMA_VERSION;
    }

    /**
     * @param array<string, mixed> $workflow
     */
    private static function shouldBecomeCurrent(array $workflow, ?string $currentRunId): bool
    {
        return (bool) ($workflow['is_current_run'] ?? false)
            || ($currentRunId === null && RunStatus::from($workflow['status'])->isTerminal());
    }

    /**
     * Read every run row under the target instance ID, keyed by run ID.
     *
     * @return array<string, WorkflowRun>
     */
    private static function instanceRuns(string $instanceId, bool $lockForUpdate): array
    {
        $query = WorkflowRun::query()
            ->where('workflow_instance_id', $instanceId)
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        /** @var array<string, WorkflowRun> $runs */
        $runs = $query->get(
            ['id', 'workflow_instance_id', 'namespace', 'run_number', 'status', 'started_at', 'created_at']
        )
            ->keyBy('id')
            ->all();

        return $runs;
    }

    /**
     * An instance has at most one live run, and it is the current run. Refuse
     * an import that would become current, or outrank that run, while it is live.
     *
     * @param array<string, WorkflowRun> $runs
     * @param array<string, mixed> $workflow
     */
    private static function liveRunDisplacement(
        array $runs,
        ?string $namespace,
        ?string $currentRunId,
        array $workflow,
    ): ?EmbeddedV2ImportTargetRefusal {
        $runNumber = self::intValue($workflow['run_number'] ?? null) ?? 1;
        $live = self::liveRun($runs, $namespace, $workflow['run_id']);

        if ($live instanceof WorkflowRun
            && (self::shouldBecomeCurrent($workflow, $currentRunId) || $runNumber >= (int) $live->run_number)) {
            return self::liveRunRefusal($live);
        }

        return null;
    }

    /**
     * Engine paths give a run at most one continue-as-new or redrive
     * successor. Refuse a bundle whose predecessor already has one in the
     * target instance, so lineage resolution never has to choose (#1359).
     *
     * @param array<string, WorkflowRun> $runs
     * @param array<string, mixed> $bundle
     */
    private static function successorRefusal(
        array $runs,
        ?string $namespace,
        array $bundle,
        mixed $importedRunId,
    ): ?EmbeddedV2ImportTargetRefusal {
        $predecessorIds = self::continuedFromRunIds($bundle);
        $siblingIds = array_keys(array_filter(
            $runs,
            static fn (WorkflowRun $run): bool => $run->id !== $importedRunId && $run->namespace === $namespace,
        ));
        if ($predecessorIds === [] || $siblingIds === []) {
            return null;
        }

        // Read lineage through the configured model, as run resolution does.
        /** @var WorkflowHistoryEvent|null $successor */
        $successor = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->whereIn('workflow_run_id', $siblingIds)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->orderBy('workflow_run_id')
            ->orderBy('sequence')
            ->get(['workflow_run_id', 'sequence', 'payload'])
            ->first(static fn (WorkflowHistoryEvent $event): bool => is_array($event->payload)
                && in_array($event->payload['continued_from_run_id'] ?? null, $predecessorIds, true));

        return $successor instanceof WorkflowHistoryEvent
            ? new EmbeddedV2ImportTargetRefusal(
                'target.predecessor_has_successor',
                sprintf(
                    'Workflow run [%s] already has successor run [%s] in this instance. A run cannot have two successors.',
                    $successor->payload['continued_from_run_id'],
                    $successor->workflow_run_id,
                ),
            )
            : null;
    }

    /**
     * Every predecessor the bundle's WorkflowStarted events name. Run
     * resolution counts each WorkflowStarted event, and eligibility accepts a
     * bundle with more than one, so the import judges all of them (#1359).
     *
     * @param array<string, mixed> $bundle
     * @return list<string>
     */
    private static function continuedFromRunIds(array $bundle): array
    {
        return self::startedRunIds($bundle, ['continued_from_run_id']);
    }

    /**
     * The predecessors run resolution follows from the bundle's
     * WorkflowStarted events: continue-as-new or redrive, and the failed run a
     * child retry replaces (#1366).
     *
     * @param array<string, mixed> $bundle
     * @return list<string>
     */
    private static function resolutionPredecessorIds(array $bundle): array
    {
        return self::startedRunIds($bundle, ['continued_from_run_id', 'retry_of_child_workflow_run_id']);
    }

    /**
     * @param array<string, mixed> $bundle
     * @param list<string> $fields
     * @return list<string>
     */
    private static function startedRunIds(array $bundle, array $fields): array
    {
        $runIds = [];
        foreach (self::listValue($bundle['history_events'] ?? null) as $event) {
            if (! is_array($event) || ($event['type'] ?? null) !== HistoryEventType::WorkflowStarted->value) {
                continue;
            }
            $payload = self::arrayValue($event['payload'] ?? null) ?? [];
            foreach ($fields as $field) {
                $runId = self::stringValue($payload[$field] ?? null);
                if ($runId !== null && ! in_array($runId, $runIds, true)) {
                    $runIds[] = $runId;
                }
            }
        }

        return $runIds;
    }

    /**
     * The instance pointer must name one of its runs. Under the write's
     * locks, a named run outside the set appeared while the import locked.
     *
     * @param array<string, WorkflowRun> $runs
     */
    private static function pointerRefusal(
        ?string $currentRunId,
        array $runs,
        bool $lockForUpdate
    ): ?EmbeddedV2ImportTargetRefusal {
        if ($currentRunId === null || isset($runs[$currentRunId])) {
            return null;
        }

        $query = WorkflowRun::query()->whereKey($currentRunId);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->exists()
            ? new EmbeddedV2ImportTargetRefusal(
                'target.current_run_changed',
                'The workflow instance current run changed while the import was locking it. Retry the import.',
            )
            : new EmbeddedV2ImportTargetRefusal(
                'target.current_run_missing',
                sprintf(
                    'The workflow instance names current run [%s], which does not exist. Repair the instance before importing into it.',
                    $currentRunId,
                ),
            );
    }

    /**
     * Judge the write's post-write re-resolution before writing: with the
     * imported run planned beside the stored ones, run resolution must still
     * select the live run, existing or imported (#1361).
     *
     * @param array<string, WorkflowRun> $runs
     * @param array<string, mixed> $workflow
     * @param array<string, mixed> $bundle
     */
    private static function resolutionRefusal(
        array $runs,
        ?string $namespace,
        array $workflow,
        array $bundle,
        CarbonInterface $importedAt,
    ): ?EmbeddedV2ImportTargetRefusal {
        $runId = (string) $workflow['run_id'];
        $status = RunStatus::from($workflow['status']);
        $startedAt = self::timestamp($workflow['started_at'] ?? null);
        $planned = (new WorkflowRun())->forceFill([
            'id' => $runId,
            'workflow_instance_id' => $workflow['instance_id'],
            'namespace' => $namespace,
            'run_number' => self::intValue($workflow['run_number'] ?? null) ?? 1,
            'status' => $status->value,
            'started_at' => $startedAt,
            'created_at' => $startedAt ?? $importedAt,
        ]);
        $live = self::liveRun($runs, $namespace, $runId) ?? ($status->isTerminal() ? null : $planned);
        if (! $live instanceof WorkflowRun) {
            return null;
        }

        $owned = new EloquentCollection(array_values(array_filter(
            $runs,
            static fn (WorkflowRun $run): bool => $run->id !== $runId && $run->namespace === $namespace,
        )));
        $owned->push($planned);
        $resolved = CurrentRunResolver::resolveAmong($owned, [
            $runId => self::resolutionPredecessorIds($bundle),
        ]);

        if ($resolved?->id === $live->id) {
            return null;
        }

        return $live === $planned
            ? self::unresolvedImportRefusal($runId, $resolved?->id)
            : self::liveRunRefusal($live);
    }

    /**
     * Run numbers are unique within an instance. Refuse a reused number as a
     * target rule, so a dry run and the write give the same answer rather
     * than the write failing on the constraint (#1361).
     *
     * @param array<string, WorkflowRun> $runs
     * @param array<string, mixed> $workflow
     */
    private static function runNumberRefusal(array $runs, array $workflow): ?EmbeddedV2ImportTargetRefusal
    {
        $runNumber = self::intValue($workflow['run_number'] ?? null) ?? 1;
        foreach ($runs as $run) {
            if ($run->id !== $workflow['run_id'] && (int) $run->run_number === $runNumber) {
                return new EmbeddedV2ImportTargetRefusal(
                    'target.run_number_conflict',
                    sprintf('Workflow run [%s] of this instance already has run number %d.', $run->id, $runNumber),
                );
            }
        }

        return null;
    }

    private static function unresolvedImportRefusal(
        string $runId,
        ?string $resolvedRunId
    ): EmbeddedV2ImportTargetRefusal {
        return new EmbeddedV2ImportTargetRefusal(
            'target.live_current_run',
            sprintf(
                'The imported run [%s] is live, but run [%s] would still resolve as the instance\'s current run.',
                $runId,
                $resolvedRunId ?? 'none',
            ),
        );
    }

    /**
     * @param array<string, WorkflowRun> $runs
     */
    private static function liveRun(array $runs, ?string $namespace, mixed $importedRunId): ?WorkflowRun
    {
        foreach ($runs as $run) {
            if ($run->id !== $importedRunId && $run->namespace === $namespace && ! $run->status->isTerminal()) {
                return $run;
            }
        }

        return null;
    }

    private static function liveRunRefusal(WorkflowRun $live): EmbeddedV2ImportTargetRefusal
    {
        return new EmbeddedV2ImportTargetRefusal(
            'target.live_current_run',
            sprintf(
                'Workflow run [%s] of this instance is still %s. Close it before importing a run that would replace it.',
                $live->id,
                $live->status->value,
            ),
        );
    }

    /**
     * Reconcile a verified imported bundle whose counterpart arrived later.
     *
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $workflow
     */
    private static function repairExistingLinks(array $bundle, array $workflow): int
    {
        $referenceErrors = EmbeddedV2ImportReferences::errors($bundle, $workflow, true);
        if ($referenceErrors !== []) {
            throw new InvalidArgumentException($referenceErrors[0]['message']);
        }
        $lineageErrors = EmbeddedV2ImportLineage::errors($bundle, $workflow, true);
        if ($lineageErrors !== []) {
            throw new InvalidArgumentException($lineageErrors[0]['message']);
        }
        $runId = self::stringValue($workflow['run_id'] ?? null);
        $instanceId = self::stringValue($workflow['instance_id'] ?? null);
        $namespace = self::stringValue($workflow['namespace'] ?? null);
        if ($runId === null || $instanceId === null) {
            throw new InvalidArgumentException('Imported workflow identity is incomplete.');
        }
        /** @var WorkflowRun|null $stored */
        $stored = WorkflowRun::query()->lockForUpdate()->find($runId);
        if (! $stored instanceof WorkflowRun
            || $stored->workflow_instance_id !== $instanceId
            || $stored->namespace !== $namespace
            || $stored->import_source !== EmbeddedV2ImportContract::IMPORT_SOURCE
            || $stored->import_dedupe_key !== self::stringValue($bundle['dedupe_key'] ?? null)) {
            throw new InvalidArgumentException('The stored imported run no longer matches this bundle identity.');
        }

        $recoveryErrors = EmbeddedV2ImportLineage::recoveryErrors($bundle, $workflow, true);
        if ($recoveryErrors !== []) {
            throw new InvalidArgumentException($recoveryErrors[0]['message']);
        }

        $count = self::writeLinks($bundle, $runId, $instanceId, $namespace);
        if ($count > 0) {
            RunSummaryProjector::project($stored->fresh([
                'instance',
                'tasks',
                'activityExecutions',
                'timers',
                'failures',
                'historyEvents',
                'commands',
                'signals',
                'updates',
                'childLinks.childRun.instance.currentRun',
                'childLinks.childRun.failures',
            ]) ?? $stored);
        }

        return $count;
    }

    private static function writeHistoryEvents(array $bundle, string $runId): int
    {
        $count = 0;

        foreach (self::listValue($bundle['history_events'] ?? null) as $event) {
            $eventType = self::enumString(HistoryEventType::class, $event['type'] ?? null);

            if ($eventType === null) {
                continue;
            }

            WorkflowHistoryEvent::query()->create([
                'id' => self::stringValue($event['id'] ?? null) ?? (string) Str::ulid(),
                'workflow_run_id' => $runId,
                'sequence' => self::intValue($event['sequence'] ?? null) ?? 0,
                'event_type' => $eventType,
                'payload' => self::arrayValue($event['payload'] ?? null) ?? [],
                'workflow_task_id' => self::stringValue($event['workflow_task_id'] ?? null),
                'workflow_command_id' => self::stringValue($event['workflow_command_id'] ?? null),
                'recorded_at' => self::timestamp($event['recorded_at'] ?? null),
                'created_at' => self::timestamp($event['recorded_at'] ?? null) ?? now(),
                'updated_at' => self::timestamp($event['recorded_at'] ?? null) ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function requiresConditionResolutionClock(array $bundle): bool
    {
        foreach (self::listValue($bundle['history_events'] ?? null) as $event) {
            $type = is_string($event['type'] ?? null) ? HistoryEventType::tryFrom($event['type']) : null;
            if ($type !== null && ConditionWaitResolutionClock::eventRequiresClock(
                $type,
                self::arrayValue($event['payload'] ?? null) ?? []
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $workflow
     */
    private static function writeCommands(array $bundle, string $instanceId, string $runId, array $workflow): int
    {
        $count = 0;

        foreach (self::listValue($bundle['commands'] ?? null) as $command) {
            $type = self::enumString(CommandType::class, $command['type'] ?? null);
            $status = self::enumString(CommandStatus::class, $command['status'] ?? null);

            if ($type === null || $status === null) {
                continue;
            }

            $acceptedAt = self::timestamp($command['accepted_at'] ?? null);
            WorkflowCommand::query()->create([
                'id' => self::stringValue($command['id'] ?? null) ?? (string) Str::ulid(),
                'workflow_instance_id' => $instanceId,
                'workflow_run_id' => $runId,
                'requested_workflow_run_id' => self::stringValue($command['requested_run_id'] ?? null),
                'resolved_workflow_run_id' => self::stringValue($command['resolved_run_id'] ?? null) ?? $runId,
                'command_type' => $type,
                'target_scope' => self::stringValue($command['target_scope'] ?? null) ?? 'instance',
                'source' => self::stringValue($command['source'] ?? null) ?? 'embedded_v2_import',
                'context' => self::arrayValue($command['context'] ?? null) ?? [],
                'status' => $status,
                'outcome' => self::stringValue($command['outcome'] ?? null),
                'workflow_class' => self::stringValue($workflow['workflow_class'] ?? null),
                'workflow_type' => self::stringValue($workflow['workflow_type'] ?? null),
                'payload_codec' => self::stringValue($command['payload_codec'] ?? null),
                'payload' => self::payloadRowValue($command['payload'] ?? null),
                'rejection_reason' => self::stringValue($command['rejection_reason'] ?? null),
                'command_sequence' => self::intValue($command['sequence'] ?? null),
                'message_sequence' => self::intValue($command['message_sequence'] ?? null),
                'accepted_at' => $acceptedAt,
                'applied_at' => self::timestamp($command['applied_at'] ?? null),
                'rejected_at' => self::timestamp($command['rejected_at'] ?? null),
                'created_at' => $acceptedAt ?? now(),
                'updated_at' => self::timestamp($command['applied_at'] ?? null)
                    ?? self::timestamp($command['rejected_at'] ?? null)
                    ?? $acceptedAt
                    ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeSignals(array $bundle, string $instanceId, string $runId): int
    {
        $count = 0;

        foreach (self::listValue($bundle['signals'] ?? null) as $signal) {
            $status = self::enumString(SignalStatus::class, $signal['status'] ?? null);

            if ($status === null) {
                continue;
            }

            $receivedAt = self::timestamp($signal['received_at'] ?? null);
            WorkflowSignal::query()->create([
                'id' => self::stringValue($signal['id'] ?? null) ?? (string) Str::ulid(),
                'workflow_command_id' => self::stringValue($signal['command_id'] ?? null) ?? (string) Str::ulid(),
                'workflow_instance_id' => $instanceId,
                'workflow_run_id' => $runId,
                'target_scope' => self::stringValue($signal['target_scope'] ?? null) ?? 'instance',
                'requested_workflow_run_id' => self::stringValue($signal['requested_run_id'] ?? null),
                'resolved_workflow_run_id' => self::stringValue($signal['resolved_run_id'] ?? null) ?? $runId,
                'signal_name' => self::stringValue($signal['name'] ?? null) ?? 'imported-signal',
                'signal_wait_id' => self::stringValue($signal['signal_wait_id'] ?? null),
                'status' => $status,
                'outcome' => self::stringValue($signal['outcome'] ?? null),
                'rejection_reason' => self::stringValue($signal['rejection_reason'] ?? null),
                'validation_errors' => self::arrayValue($signal['validation_errors'] ?? null) ?? [],
                'command_sequence' => self::intValue($signal['command_sequence'] ?? null),
                'workflow_sequence' => self::intValue($signal['workflow_sequence'] ?? null),
                'payload_codec' => self::stringValue($signal['payload_codec'] ?? null),
                'arguments' => self::payloadRowValue($signal['arguments'] ?? null),
                'received_at' => $receivedAt,
                'applied_at' => self::timestamp($signal['applied_at'] ?? null),
                'rejected_at' => self::timestamp($signal['rejected_at'] ?? null),
                'closed_at' => self::timestamp($signal['closed_at'] ?? null),
                'created_at' => $receivedAt ?? now(),
                'updated_at' => self::timestamp($signal['closed_at'] ?? null) ?? $receivedAt ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeUpdates(array $bundle, string $instanceId, string $runId): int
    {
        $count = 0;

        foreach (self::listValue($bundle['updates'] ?? null) as $update) {
            $status = self::enumString(UpdateStatus::class, $update['status'] ?? null);

            if ($status === null) {
                continue;
            }

            $acceptedAt = self::timestamp($update['accepted_at'] ?? null);
            WorkflowUpdate::query()->create([
                'id' => self::stringValue($update['id'] ?? null) ?? (string) Str::ulid(),
                'workflow_command_id' => self::stringValue($update['command_id'] ?? null) ?? (string) Str::ulid(),
                'workflow_instance_id' => $instanceId,
                'workflow_run_id' => $runId,
                'target_scope' => self::stringValue($update['target_scope'] ?? null) ?? 'instance',
                'requested_workflow_run_id' => self::stringValue($update['requested_run_id'] ?? null),
                'resolved_workflow_run_id' => self::stringValue($update['resolved_run_id'] ?? null) ?? $runId,
                'update_name' => self::stringValue($update['name'] ?? null) ?? 'imported-update',
                'status' => $status,
                'outcome' => self::stringValue($update['outcome'] ?? null),
                'command_sequence' => self::intValue($update['command_sequence'] ?? null),
                'workflow_sequence' => self::intValue($update['workflow_sequence'] ?? null),
                'payload_codec' => self::stringValue($update['payload_codec'] ?? null),
                'arguments' => self::payloadRowValue($update['arguments'] ?? null),
                'result' => self::payloadRowValue($update['result'] ?? null),
                'validation_errors' => self::arrayValue($update['validation_errors'] ?? null) ?? [],
                'rejection_reason' => self::stringValue($update['rejection_reason'] ?? null),
                'failure_id' => self::stringValue($update['failure_id'] ?? null),
                'accepted_at' => $acceptedAt,
                'applied_at' => self::timestamp($update['applied_at'] ?? null),
                'rejected_at' => self::timestamp($update['rejected_at'] ?? null),
                'closed_at' => self::timestamp($update['closed_at'] ?? null),
                'created_at' => $acceptedAt ?? now(),
                'updated_at' => self::timestamp($update['closed_at'] ?? null) ?? $acceptedAt ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeTasks(array $bundle, string $runId, ?string $namespace): int
    {
        $count = 0;

        foreach (self::listValue($bundle['tasks'] ?? null) as $task) {
            $type = self::enumString(TaskType::class, $task['type'] ?? null);
            $status = self::enumString(TaskStatus::class, $task['status'] ?? null);

            if ($type === null || $status === null) {
                continue;
            }

            $availableAt = self::timestamp($task['available_at'] ?? null);
            WorkflowTask::query()->create([
                'id' => self::stringValue($task['id'] ?? null) ?? (string) Str::ulid(),
                'workflow_run_id' => $runId,
                'namespace' => $namespace,
                'task_type' => $type,
                'status' => $status,
                'payload' => self::arrayValue($task['payload'] ?? null) ?? [],
                'connection' => self::stringValue($task['connection'] ?? null),
                'queue' => self::stringValue($task['queue'] ?? null),
                'compatibility' => self::stringValue($task['compatibility'] ?? null),
                'available_at' => $availableAt,
                'leased_at' => self::timestamp($task['leased_at'] ?? null),
                'lease_owner' => self::stringValue($task['lease_owner'] ?? null),
                'lease_expires_at' => self::timestamp($task['lease_expires_at'] ?? null),
                'attempt_count' => self::intValue($task['attempt_count'] ?? null) ?? 0,
                'repair_count' => self::intValue($task['repair_count'] ?? null) ?? 0,
                'last_dispatch_attempt_at' => self::timestamp($task['last_dispatch_attempt_at'] ?? null),
                'last_dispatched_at' => self::timestamp($task['last_dispatched_at'] ?? null),
                'last_dispatch_error' => self::stringValue($task['last_dispatch_error'] ?? null),
                'last_claim_failed_at' => self::timestamp($task['last_claim_failed_at'] ?? null),
                'last_claim_error' => self::stringValue($task['last_claim_error'] ?? null),
                'repair_available_at' => self::timestamp($task['repair_available_at'] ?? null),
                'created_at' => $availableAt ?? now(),
                'updated_at' => self::timestamp($task['last_dispatched_at'] ?? null) ?? $availableAt ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeActivities(array $bundle, string $runId, string $runCodec): int
    {
        $count = 0;

        foreach (self::listValue($bundle['activities'] ?? null) as $activity) {
            $status = self::enumString(ActivityStatus::class, $activity['status'] ?? null);
            $activityId = self::stringValue($activity['id'] ?? null);

            if ($activityId === null || $status === null) {
                continue;
            }

            $createdAt = self::timestamp($activity['created_at'] ?? null);
            ActivityExecution::query()->create([
                'id' => $activityId,
                'workflow_run_id' => $runId,
                'sequence' => self::intValue($activity['sequence'] ?? null) ?? 0,
                'activity_class' => self::stringValue($activity['activity_class'] ?? null)
                    ?? self::stringValue($activity['activity_type'] ?? null)
                    ?? 'imported-activity',
                'activity_type' => self::stringValue($activity['activity_type'] ?? null)
                    ?? self::stringValue($activity['activity_class'] ?? null)
                    ?? 'imported-activity',
                'status' => $status,
                'payload_codec' => self::stringValue($activity['payload_codec'] ?? null) ?? $runCodec,
                'arguments' => self::payloadRowValue($activity['arguments'] ?? null),
                'result' => self::payloadRowValue($activity['result'] ?? null),
                'exception' => self::stringValue($activity['exception'] ?? null),
                'connection' => self::stringValue($activity['connection'] ?? null),
                'queue' => self::stringValue($activity['queue'] ?? null),
                'attempt_count' => self::intValue($activity['attempt_count'] ?? null) ?? 0,
                'current_attempt_id' => self::stringValue($activity['current_attempt_id'] ?? null),
                'retry_policy' => self::arrayValue($activity['retry_policy'] ?? null) ?? [],
                'activity_options' => isset($activity[EntityReferenceArguments::POSITIONS])
                    ? [
                        EntityReferenceArguments::POSITIONS => $activity[EntityReferenceArguments::POSITIONS],
                    ] : null,
                'parallel_group_path' => self::arrayValue($activity['parallel_group_path'] ?? null) ?? [],
                'started_at' => self::timestamp($activity['started_at'] ?? null),
                'closed_at' => self::timestamp($activity['closed_at'] ?? null),
                'last_heartbeat_at' => self::timestamp($activity['last_heartbeat_at'] ?? null),
                'created_at' => $createdAt ?? now(),
                'updated_at' => self::timestamp($activity['closed_at'] ?? null) ?? $createdAt ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeActivityAttempts(array $bundle, string $runId): int
    {
        $count = 0;

        foreach (self::listValue($bundle['activities'] ?? null) as $activity) {
            $activityId = self::stringValue($activity['id'] ?? null);

            if ($activityId === null) {
                continue;
            }

            foreach (self::listValue($activity['attempts'] ?? null) as $attempt) {
                $status = self::enumString(ActivityAttemptStatus::class, $attempt['status'] ?? null);

                if ($status === null) {
                    continue;
                }

                $startedAt = self::timestamp($attempt['started_at'] ?? null) ?? now();
                ActivityAttempt::query()->create([
                    'id' => self::stringValue($attempt['id'] ?? null) ?? (string) Str::ulid(),
                    'workflow_run_id' => $runId,
                    'activity_execution_id' => $activityId,
                    'workflow_task_id' => self::stringValue($attempt['workflow_task_id'] ?? null)
                        ?? self::stringValue($attempt['task_id'] ?? null),
                    'worker_attempt_id' => self::stringValue($attempt['worker_attempt_id'] ?? null),
                    'attempt_number' => self::intValue($attempt['attempt_number'] ?? null) ?? 1,
                    'status' => $status,
                    'lease_owner' => self::stringValue($attempt['lease_owner'] ?? null),
                    'started_at' => $startedAt,
                    'last_heartbeat_at' => self::timestamp($attempt['last_heartbeat_at'] ?? null),
                    'lease_expires_at' => self::timestamp($attempt['lease_expires_at'] ?? null),
                    'closed_at' => self::timestamp($attempt['closed_at'] ?? null),
                    'created_at' => $startedAt,
                    'updated_at' => self::timestamp($attempt['closed_at'] ?? null) ?? $startedAt,
                ]);
                $count++;
            }
        }

        return $count;
    }

    private static function writeTimers(array $bundle, string $runId): int
    {
        $count = 0;

        foreach (self::listValue($bundle['timers'] ?? null) as $timer) {
            $status = self::enumString(TimerStatus::class, $timer['status'] ?? null);
            $timerId = self::stringValue($timer['id'] ?? null);

            if ($timerId === null || $status === null) {
                continue;
            }

            $createdAt = self::timestamp($timer['created_at'] ?? null);
            WorkflowTimer::query()->create([
                'id' => $timerId,
                'workflow_run_id' => $runId,
                'sequence' => self::intValue($timer['sequence'] ?? null) ?? 0,
                'status' => $status,
                'delay_seconds' => max(0, self::intValue($timer['delay_seconds'] ?? null) ?? 0),
                'fire_at' => self::timestamp($timer['fire_at'] ?? null) ?? $createdAt ?? now(),
                'fired_at' => self::timestamp($timer['fired_at'] ?? null),
                'created_at' => $createdAt ?? now(),
                'updated_at' => self::timestamp($timer['fired_at'] ?? null) ?? $createdAt ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeFailures(array $bundle, string $runId): int
    {
        $count = 0;

        foreach (self::listValue($bundle['failures'] ?? null) as $failure) {
            $createdAt = self::timestamp($failure['created_at'] ?? null);
            WorkflowFailure::query()->create([
                'id' => self::stringValue($failure['id'] ?? null) ?? (string) Str::ulid(),
                'workflow_run_id' => $runId,
                'source_kind' => self::stringValue($failure['source_kind'] ?? null) ?? 'workflow',
                'source_id' => self::stringValue($failure['source_id'] ?? null) ?? $runId,
                'propagation_kind' => self::stringValue($failure['propagation_kind'] ?? null) ?? 'local',
                'failure_category' => self::stringValue($failure['failure_category'] ?? null),
                'non_retryable' => (bool) ($failure['non_retryable'] ?? false),
                'handled' => (bool) ($failure['handled'] ?? false),
                'exception_class' => self::stringValue($failure['exception_class'] ?? null)
                    ?? self::stringValue($failure['exception_type'] ?? null)
                    ?? 'ImportedWorkflowFailure',
                'message' => self::stringValue($failure['message'] ?? null) ?? '',
                'file' => self::stringValue($failure['file'] ?? null) ?? '',
                'line' => self::intValue($failure['line'] ?? null),
                'trace_preview' => self::stringValue($failure['trace_preview'] ?? null),
                'created_at' => $createdAt ?? now(),
                'updated_at' => $createdAt ?? now(),
            ]);
            $count++;
        }

        return $count;
    }

    private static function writeLinks(array $bundle, string $runId, string $instanceId, ?string $namespace): int
    {
        $links = self::arrayValue($bundle['links'] ?? null);
        $count = 0;

        foreach (self::listValue($links['parents'] ?? null) as $link) {
            $parentInstance = self::stringValue($link['parent_workflow_instance_id'] ?? null);
            $parentRun = self::stringValue($link['parent_workflow_run_id'] ?? null);

            if ($parentInstance === null || $parentRun === null) {
                continue;
            }
            $related = EmbeddedV2ImportLineage::existingEndpoint($namespace, $parentRun, $parentInstance, $runId);
            if ($related === null) {
                continue;
            }

            $inserted = self::insertLink([
                'id' => self::ulidValue($link['id'] ?? null) ?? (string) Str::ulid(),
                'link_type' => self::stringValue($link['type'] ?? null) ?? 'parent',
                'sequence' => EmbeddedV2ImportLineage::linkSequence($link, $related, $runId),
                'parent_workflow_instance_id' => $parentInstance,
                'parent_workflow_run_id' => $parentRun,
                'child_workflow_instance_id' => $instanceId,
                'child_workflow_run_id' => $runId,
                'is_primary_parent' => (bool) ($link['is_primary_parent'] ?? false),
                'created_at' => self::timestamp($link['created_at'] ?? null) ?? now(),
                'updated_at' => self::timestamp($link['created_at'] ?? null) ?? now(),
            ]);
            if ($inserted) {
                $count++;
                RunSummaryProjector::project($related->fresh() ?? $related);
            }
        }

        foreach (self::listValue($links['children'] ?? null) as $link) {
            $childInstance = self::stringValue($link['child_workflow_instance_id'] ?? null);
            $childRun = self::stringValue($link['child_workflow_run_id'] ?? null);

            if ($childInstance === null || $childRun === null) {
                continue;
            }
            $related = EmbeddedV2ImportLineage::existingEndpoint($namespace, $childRun, $childInstance, $runId);
            if ($related === null) {
                continue;
            }

            $inserted = self::insertLink([
                'id' => self::ulidValue($link['id'] ?? null) ?? (string) Str::ulid(),
                'link_type' => self::stringValue($link['type'] ?? null) ?? 'child',
                'sequence' => self::intValue($link['sequence'] ?? null),
                'parent_workflow_instance_id' => $instanceId,
                'parent_workflow_run_id' => $runId,
                'child_workflow_instance_id' => $childInstance,
                'child_workflow_run_id' => $childRun,
                'is_primary_parent' => (bool) ($link['is_primary_parent'] ?? false),
                'created_at' => self::timestamp($link['created_at'] ?? null) ?? now(),
                'updated_at' => self::timestamp($link['created_at'] ?? null) ?? now(),
            ]);
            if ($inserted) {
                $count++;
                RunSummaryProjector::project($related->fresh() ?? $related);
            }
        }

        return $count;
    }

    /**
     * A link appears in both run exports when its parent and child are imported separately.
     *
     * @param array<string, mixed> $attributes
     */
    private static function insertLink(array $attributes): bool
    {
        /** @var WorkflowLink|null $existing */
        $existing = WorkflowLink::query()->find($attributes['id']);

        if ($existing instanceof WorkflowLink) {
            foreach ([
                'link_type',
                'sequence',
                'parent_workflow_instance_id',
                'parent_workflow_run_id',
                'child_workflow_instance_id',
                'child_workflow_run_id',
                'is_primary_parent',
            ] as $field) {
                if ($existing->{$field} !== $attributes[$field]) {
                    throw new InvalidArgumentException(sprintf(
                        'Imported workflow link [%s] conflicts on [%s].',
                        $attributes['id'],
                        $field
                    ));
                }
            }

            return false;
        }

        WorkflowLink::query()->create($attributes);

        return true;
    }

    /**
     * @param array<string, mixed> $workflow
     */
    private static function writeMemos(array $workflow, string $runId, string $instanceId, int $sequence): int
    {
        $count = 0;
        $memoPayload = self::arrayValue($workflow['memo_payload'] ?? null);

        if ($memoPayload === null) {
            throw new InvalidArgumentException(
                'workflow.memo_payload must contain the lossless portable memo payload envelope.',
            );
        }

        foreach (MemoPayload::decodeEntries($memoPayload) as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            $memo = new WorkflowMemo([
                'workflow_run_id' => $runId,
                'workflow_instance_id' => $instanceId,
                'key' => $key,
                'upserted_at_sequence' => $sequence,
                'inherited_from_parent' => false,
            ]);
            $memo->setValue($value);
            $memo->save();
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $workflow
     */
    private static function writeSearchAttributes(
        array $workflow,
        string $runId,
        string $instanceId,
        int $sequence
    ): int {
        $count = 0;

        foreach (self::arrayValue($workflow['search_attributes'] ?? null) ?? [] as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            $attribute = new WorkflowSearchAttribute([
                'workflow_run_id' => $runId,
                'workflow_instance_id' => $instanceId,
                'key' => $key,
                'upserted_at_sequence' => $sequence,
                'inherited_from_parent' => false,
            ]);
            $attribute->setTypedValueWithInference($value);
            $attribute->save();
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private static function workflowSummary(array $bundle, ?string $namespaceOverride): array
    {
        $workflow = self::arrayValue($bundle['workflow'] ?? null) ?? [];
        $status = self::stringValue($workflow['status'] ?? null) ?? RunStatus::Running->value;
        $type = self::stringValue($workflow['workflow_type'] ?? null)
            ?? self::stringValue($workflow['workflow_class'] ?? null)
            ?? 'imported-workflow';

        return [
            ...$workflow,
            'instance_id' => self::stringValue($workflow['instance_id'] ?? null),
            'run_id' => self::stringValue($workflow['run_id'] ?? null),
            'run_number' => self::intValue($workflow['run_number'] ?? null) ?? 1,
            'workflow_type' => $type,
            'workflow_class' => self::stringValue($workflow['workflow_class'] ?? null) ?? $type,
            'namespace' => $namespaceOverride
                ?? self::stringValue($workflow['namespace'] ?? null)
                ?? self::stringValue(config('workflows.v2.namespace')),
            'status' => $status,
        ];
    }

    /**
     * @param array<string, mixed> $integrity
     * @param array<string, mixed> $workflow
     * @param array<string, mixed> $options
     * @return array{eligible: bool, errors: list<array<string, string>>, warnings: list<array<string, string>>}
     */
    private static function eligibility(array $bundle, array $integrity, array $workflow, array $options): array
    {
        $errors = [];
        $warnings = [];
        $runStatus = is_string($workflow['status'] ?? null) ? RunStatus::tryFrom($workflow['status']) : null;

        if (self::tracksTurns($bundle)) {
            if ($runStatus === null || ! $runStatus->isTerminal() || array_key_exists(
                'workflow_task_open_turn',
                $bundle
            )) {
                self::addFinding(
                    $errors,
                    'target.open_workflow_task_turn_import_unsupported',
                    'Tracked imports require a terminal run with all workflow task turns closed.'
                );
            } elseif (! WorkflowTaskTurns::canRestoreClosedTurns(new WorkflowRun())) {
                self::addFinding(
                    $errors,
                    'target.workflow_task_turn_storage_missing',
                    'Run the workflow task turn import migration before restoring tracked history.'
                );
            }
        }

        if (! ConfiguredV2Models::connection()->getSchemaBuilder()->hasColumn('workflow_runs', 'import_source')) {
            self::addFinding(
                $errors,
                'target.import_markers_missing',
                'Run import marker columns are missing; run migrations before importing.'
            );
        }

        if (self::requiresConditionResolutionClock($bundle)) {
            if (! ConfiguredV2Models::connection()->getSchemaBuilder()
                ->hasColumn('workflow_runs', ConditionWaitResolutionClock::REQUIRED_COLUMN)) {
                self::addFinding(
                    $errors,
                    'target.condition_wait_clock_storage_missing',
                    'The target needs the condition resolution clock migration to preserve replay.'
                );
            }
            if ($runStatus !== null && ! $runStatus->isTerminal()) {
                self::addFinding(
                    $warnings,
                    'target.condition_wait_clock_worker_required',
                    'This run can resume only on workers that support condition_wait_resolution_clock.'
                );
            }
        }

        if (($integrity['status'] ?? null) === BundleIntegrityVerifier::STATUS_FAILED) {
            self::addFinding($errors, 'bundle.integrity_failed', 'Bundle integrity verification failed.');
        } elseif (($integrity['status'] ?? null) === BundleIntegrityVerifier::STATUS_WARNING) {
            self::addFinding($warnings, 'bundle.integrity_warning', 'Bundle integrity verification reported warnings.');
        }

        if ((bool) ($options['require_signature'] ?? false)) {
            $signatureVerified = $integrity['integrity']['signature_verified'] ?? null;

            if ($signatureVerified !== true) {
                self::addFinding(
                    $errors,
                    'bundle.signature_required',
                    'A verified history-export signature is required for this import.'
                );
            }
        }

        if (self::stringValue($workflow['instance_id'] ?? null) === null) {
            self::addFinding($errors, 'workflow.instance_id_missing', 'Bundle workflow.instance_id is required.');
        }

        if (self::stringValue($workflow['run_id'] ?? null) === null) {
            self::addFinding($errors, 'workflow.run_id_missing', 'Bundle workflow.run_id is required.');
        }

        if ($runStatus === null) {
            self::addFinding(
                $errors,
                'workflow.status_unsupported',
                'Bundle workflow.status is not a supported v2 run status.'
            );
        } elseif ($runStatus->isTerminal()) {
            if (($bundle['history_complete'] ?? null) !== true) {
                self::addFinding(
                    $errors,
                    'workflow.terminal_history_incomplete',
                    'Terminal run imports require history_complete=true.'
                );
            }
        } elseif ((bool) ($workflow['is_current_run'] ?? false) !== true) {
            self::addFinding(
                $errors,
                'workflow.non_terminal_not_current',
                'Non-terminal embedded v2 imports must be the current run.'
            );
        }

        if (self::stringValue($workflow['source_runtime'] ?? null) !== EmbeddedV2ImportContract::SOURCE_RUNTIME) {
            self::addFinding(
                $errors,
                'workflow.source_runtime_unsupported',
                'Bundle workflow.source_runtime must be embedded.'
            );
        }

        $redaction = self::arrayValue($bundle['redaction'] ?? null) ?? [];
        if (self::listValue($redaction['paths'] ?? null) !== []) {
            self::addFinding(
                $errors,
                'bundle.redacted_payloads',
                'Redacted history bundles cannot be imported as server-managed state.'
            );
        }

        self::rejectUnsupportedPayloadCodecs($bundle, $errors);

        if (! (bool) ($options['allow_open_leases'] ?? false)) {
            self::rejectOpenLeases($bundle, $errors);
        }

        $errors = [...$errors, ...EmbeddedV2ImportMessageReferences::errors($bundle)];
        $errors = [...$errors, ...EmbeddedV2ImportReferences::errors($bundle, $workflow)];
        $errors = [...$errors, ...EmbeddedV2ImportLineage::errors($bundle, $workflow)];
        $errors = [...$errors, ...EmbeddedV2ImportLineage::recoveryErrors($bundle, $workflow)];

        return [
            'eligible' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param list<array<string, string>> $errors
     */
    private static function rejectUnsupportedPayloadCodecs(array $bundle, array &$errors): void
    {
        $payloads = self::arrayValue($bundle['payloads'] ?? null) ?? [];
        $arguments = self::arrayValue($payloads['arguments'] ?? null) ?? [];
        $output = self::arrayValue($payloads['output'] ?? null) ?? [];

        self::rejectPayloadCodec($payloads['codec'] ?? null, 'payloads.codec', $errors);
        self::rejectPayloadCodec($output['codec'] ?? null, 'payloads.output.codec', $errors);
        self::inspectPayloadEnvelope($arguments['data'] ?? null, 'payloads.arguments.data', $errors);
        self::inspectPayloadEnvelope($output['data'] ?? null, 'payloads.output.data', $errors);

        foreach (self::PAYLOAD_ROW_FIELDS as $section => $payloadFields) {
            foreach (self::listValue($bundle[$section] ?? null) as $index => $row) {
                self::inspectPayloadRow($row, sprintf('%s.%d', $section, $index), $payloadFields, $errors);
            }
        }

        foreach (self::listValue($bundle['history_events'] ?? null) as $index => $event) {
            $eventType = self::stringValue($event['type'] ?? null);
            $payloadFields = $eventType === null
                ? null
                : (self::HISTORY_EVENT_PAYLOAD_FIELDS[$eventType] ?? null);

            $payload = self::arrayValue($event['payload'] ?? null) ?? [];
            $payloadPath = sprintf('history_events.%d.payload', $index);

            if ($payloadFields !== null) {
                self::inspectPayloadRow($payload, $payloadPath, $payloadFields, $errors);
            }

            if ($eventType !== null && in_array($eventType, self::ACTIVITY_SNAPSHOT_EVENT_TYPES, true)) {
                $activity = self::arrayValue($payload['activity'] ?? null);

                if ($activity !== null) {
                    self::inspectPayloadRow(
                        $activity,
                        $payloadPath . '.activity',
                        ['arguments', 'result', 'exception'],
                        $errors,
                    );
                    self::inspectFailureDetails(
                        $activity['exception'] ?? null,
                        $payloadPath . '.activity.exception',
                        $errors,
                    );
                }
            }

            if ($eventType !== null && in_array($eventType, self::FAILURE_PAYLOAD_EVENT_TYPES, true)) {
                self::inspectFailureDetails($payload['exception'] ?? null, $payloadPath . '.exception', $errors);
            }

            if ($eventType !== null && in_array($eventType, self::SERVICE_CALL_EVENT_TYPES, true)) {
                foreach (['service_call', 'response_or_failure_surface'] as $surfaceField) {
                    $surface = self::arrayValue($payload[$surfaceField] ?? null);

                    if ($surface === null) {
                        continue;
                    }

                    self::inspectPayloadRow(
                        $surface,
                        $payloadPath . '.' . $surfaceField,
                        ['request_payload', 'response_payload'],
                        $errors,
                    );
                    self::inspectFailureDetails(
                        $surface['exception'] ?? null,
                        $payloadPath . '.' . $surfaceField . '.exception',
                        $errors,
                    );
                }
            }
        }

        $payloadManifest = self::arrayValue($bundle['payload_manifest'] ?? null) ?? [];

        foreach (self::listValue($payloadManifest['entries'] ?? null) as $index => $entry) {
            self::rejectPayloadCodec(
                $entry['codec'] ?? null,
                sprintf('payload_manifest.entries.%d.codec', $index),
                $errors,
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $payloadFields
     * @param list<array<string, string>> $errors
     */
    private static function inspectPayloadRow(array $row, string $path, array $payloadFields, array &$errors): void
    {
        self::rejectPayloadCodec($row['payload_codec'] ?? null, $path . '.payload_codec', $errors);

        foreach ($payloadFields as $payloadField) {
            self::inspectPayloadEnvelope($row[$payloadField] ?? null, $path . '.' . $payloadField, $errors);
        }
    }

    /**
     * @param list<array<string, string>> $errors
     */
    private static function inspectPayloadEnvelope(mixed $value, string $path, array &$errors): void
    {
        if (! is_array($value)) {
            return;
        }

        if (array_key_exists('blob', $value) || array_key_exists('external_storage', $value)) {
            self::rejectPayloadCodec($value['codec'] ?? null, $path . '.codec', $errors);
        }

        $externalStorage = self::arrayValue($value['external_storage'] ?? null);

        if ($externalStorage !== null) {
            self::rejectPayloadCodec(
                $externalStorage['codec'] ?? null,
                $path . '.external_storage.codec',
                $errors,
            );
        }
    }

    /**
     * @param list<array<string, string>> $errors
     */
    private static function inspectFailureDetails(mixed $value, string $path, array &$errors): void
    {
        if (! is_array($value)) {
            return;
        }

        self::rejectPayloadCodec(
            $value['details_payload_codec'] ?? null,
            $path . '.details_payload_codec',
            $errors,
        );
        self::inspectPayloadEnvelope($value['details'] ?? null, $path . '.details', $errors);
    }

    /**
     * @param list<array<string, string>> $errors
     */
    private static function rejectPayloadCodec(mixed $codec, string $path, array &$errors): void
    {
        if ($codec === null || $codec === '' || $codec === CodecRegistry::defaultCodec()) {
            return;
        }

        self::addFinding(
            $errors,
            'payload_codec.unsupported',
            sprintf(
                'Bundle payload codec at [%s] must be "avro"; found %s. JSON is only the HTTP document transport and cannot be imported as durable payload data.',
                $path,
                is_string($codec) ? sprintf('"%s"', $codec) : get_debug_type($codec),
            ),
        );
    }

    /**
     * @param list<array<string, string>> $errors
     */
    private static function rejectOpenLeases(array $bundle, array &$errors): void
    {
        foreach (self::listValue($bundle['tasks'] ?? null) as $task) {
            if (($task['status'] ?? null) === TaskStatus::Leased->value) {
                self::addFinding(
                    $errors,
                    'tasks.leased_task_present',
                    'Leased workflow or activity tasks must be completed, failed, or released before import.'
                );

                return;
            }
        }

        foreach (self::listValue($bundle['activities'] ?? null) as $activity) {
            foreach (self::listValue($activity['attempts'] ?? null) as $attempt) {
                if (($attempt['status'] ?? null) === ActivityAttemptStatus::Running->value) {
                    self::addFinding(
                        $errors,
                        'activities.running_attempt_present',
                        'Running activity attempts must be released before import.'
                    );

                    return;
                }
            }
        }
    }

    /**
     * @return array{status: string}
     */
    private static function existingRunOutcome(?string $runId, ?string $dedupeKey, ?string $namespace): array
    {
        if ($runId === null) {
            return [
                'status' => 'none',
            ];
        }

        /** @var WorkflowRun|null $run */
        $run = WorkflowRun::query()->find($runId);

        if (! $run instanceof WorkflowRun) {
            return [
                'status' => 'none',
            ];
        }

        if (
            $run->namespace === $namespace
            && $run->import_source === EmbeddedV2ImportContract::IMPORT_SOURCE
            && is_string($run->import_dedupe_key)
            && $run->import_dedupe_key === $dedupeKey
        ) {
            return [
                'status' => 'already_imported',
            ];
        }

        return [
            'status' => 'conflict',
        ];
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $workflow
     * @param array<string, mixed> $integrity
     * @param array<string, mixed> $eligibility
     * @return array<string, mixed>
     */
    private static function baseReport(
        array $bundle,
        array $workflow,
        array $integrity,
        array $eligibility,
        bool $dryRun,
    ): array {
        return [
            'schema' => EmbeddedV2ImportContract::REPORT_SCHEMA,
            'schema_version' => EmbeddedV2ImportContract::REPORT_SCHEMA_VERSION,
            'contract_version' => EmbeddedV2ImportContract::VERSION,
            'source' => EmbeddedV2ImportContract::IMPORT_SOURCE,
            'dry_run' => $dryRun,
            'workflow' => [
                'instance_id' => self::stringValue($workflow['instance_id'] ?? null),
                'run_id' => self::stringValue($workflow['run_id'] ?? null),
                'run_number' => self::intValue($workflow['run_number'] ?? null),
                'workflow_type' => self::stringValue($workflow['workflow_type'] ?? null),
                'namespace' => self::stringValue($workflow['namespace'] ?? null),
                'status' => self::stringValue($workflow['status'] ?? null),
                'is_current_run' => (bool) ($workflow['is_current_run'] ?? false),
                'history_complete' => (bool) ($bundle['history_complete'] ?? false),
                'dedupe_key' => self::stringValue($bundle['dedupe_key'] ?? null),
            ],
            'eligibility' => $eligibility,
            'integrity' => $integrity,
            'rollback' => [
                'mode' => 'database_transaction',
                'partial_import_behavior' => 'no_rows_committed_on_failure',
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function estimatedRows(array $bundle): array
    {
        return [
            ...self::emptyRows($bundle),
            'workflow_instances' => 1,
            'workflow_runs' => 1,
            'workflow_history_events' => count(self::listValue($bundle['history_events'] ?? null)),
            'workflow_commands' => count(self::listValue($bundle['commands'] ?? null)),
            'workflow_signal_records' => count(self::listValue($bundle['signals'] ?? null)),
            'workflow_updates' => count(self::listValue($bundle['updates'] ?? null)),
            'workflow_tasks' => count(self::listValue($bundle['tasks'] ?? null)),
            'activity_executions' => count(self::listValue($bundle['activities'] ?? null)),
            'activity_attempts' => array_sum(array_map(
                static fn (array $activity): int => count(self::listValue($activity['attempts'] ?? null)),
                self::listValue($bundle['activities'] ?? null),
            )),
            'workflow_run_timers' => count(self::listValue($bundle['timers'] ?? null)),
            'workflow_failures' => count(self::listValue($bundle['failures'] ?? null)),
            'workflow_links' => count(
                self::listValue((self::arrayValue($bundle['links'] ?? null) ?? [])['parents'] ?? null)
            )
                + count(self::listValue((self::arrayValue($bundle['links'] ?? null) ?? [])['children'] ?? null)),
            'workflow_run_summaries' => 1,
            ...(self::tracksTurns($bundle) ? [
                WorkflowTaskTurns::TABLE => count(self::listValue($bundle['workflow_task_turns'] ?? null)),
                WorkflowTaskTurns::INPUTS_TABLE => count(self::listValue($bundle['workflow_task_turn_inputs'] ?? null)),
            ] : []),
        ];
    }

    /**
     * @param array<string, mixed> $bundle
     * @return array<string, int>
     */
    private static function emptyRows(array $bundle): array
    {
        return [
            'workflow_instances' => 0,
            'workflow_runs' => 0,
            'workflow_history_events' => 0,
            'workflow_commands' => 0,
            'workflow_signal_records' => 0,
            'workflow_updates' => 0,
            'workflow_tasks' => 0,
            'activity_executions' => 0,
            'activity_attempts' => 0,
            'workflow_run_timers' => 0,
            'workflow_failures' => 0,
            'workflow_links' => 0,
            'workflow_memos' => 0,
            'workflow_search_attributes' => 0,
            'workflow_run_summaries' => 0,
            ...(self::tracksTurns($bundle) ? [
                WorkflowTaskTurns::TABLE => 0,
                WorkflowTaskTurns::INPUTS_TABLE => 0,
            ] : []),
        ];
    }

    /**
     * @param array{eligible: bool, errors: list<array<string, string>>, warnings: list<array<string, string>>} $eligibility
     * @return array{eligible: false, errors: list<array<string, string>>, warnings: list<array<string, string>>}
     */
    private static function withEligibilityError(array $eligibility, string $rule, string $message): array
    {
        self::addFinding($eligibility['errors'], $rule, $message);
        $eligibility['eligible'] = false;

        return $eligibility;
    }

    /**
     * @param list<array<string, string>> $findings
     */
    private static function addFinding(array &$findings, string $rule, string $message): void
    {
        $findings[] = [
            'rule' => $rule,
            'message' => $message,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function maxSequence(array $rows, string $key): int
    {
        $max = 0;

        foreach ($rows as $row) {
            $value = self::intValue($row[$key] ?? null);

            if ($value !== null && $value > $max) {
                $max = $value;
            }
        }

        return $max;
    }

    /**
     * @param class-string<\BackedEnum> $enum
     */
    private static function enumString(string $enum, mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $enum::tryFrom($value)?->value;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function arrayValue(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $bundle
     */
    private static function workflowOutputCodec(array $bundle): ?string
    {
        $events = array_reverse(self::listValue($bundle['history_events'] ?? null));

        foreach ($events as $event) {
            if (($event['type'] ?? null) !== HistoryEventType::WorkflowCompleted->value
                || ! is_array($event['payload'] ?? null)
            ) {
                continue;
            }

            return self::stringValue($event['payload']['payload_codec'] ?? null);
        }

        return null;
    }

    private static function payloadEnvelopeCodec(mixed $payload): ?string
    {
        return is_array($payload)
            ? self::stringValue($payload['codec'] ?? null)
            : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listValue(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $row): bool => is_array($row)));
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function ulidValue(mixed $value): ?string
    {
        $value = self::stringValue($value);

        return $value !== null && strlen($value) <= 26
            ? $value
            : null;
    }

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value)
            ? (int) $value
            : null;
    }

    private static function timestamp(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        return is_string($value) && $value !== ''
            ? Carbon::parse($value)
            : null;
    }

    /**
     * @param array<string, mixed> $payloads
     */
    private static function payloadData(?array $payloads, string $key): ?string
    {
        if ($payloads === null) {
            return null;
        }

        $payload = self::arrayValue($payloads[$key] ?? null);

        if ($payload === null || ($payload['available'] ?? null) !== true) {
            return null;
        }

        return self::payloadRowValue($payload['data'] ?? null);
    }

    private static function payloadRowValue(mixed $value): ?string
    {
        $string = self::stringValue($value);

        if ($string !== null) {
            return $string;
        }

        if (! is_array($value)) {
            return null;
        }

        $blob = self::stringValue($value['blob'] ?? null);

        if ($blob !== null) {
            return $blob;
        }

        if (isset($value['external_storage']) && is_array($value['external_storage'])) {
            return ExternalPayloads::encodeStoredEnvelope($value);
        }

        return null;
    }
}
