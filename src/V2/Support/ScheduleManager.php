<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Cron\CronExpression;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use PDOException;
use Throwable;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\CommandContext;
use Workflow\V2\Contracts\ScheduleWorkflowStarter;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\ScheduleOverlapPolicy;
use Workflow\V2\Enums\ScheduleStatus;
use Workflow\V2\Exceptions\ScheduleAlreadyExistsException;
use Workflow\V2\Exceptions\WorkflowExecutionUnavailableException;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowSchedule;
use Workflow\V2\Models\WorkflowScheduleHistoryEvent;
use Workflow\V2\Models\WorkflowScheduleOccurrence;
use Workflow\V2\StartOptions;
use Workflow\V2\WorkflowStub;

/**
 * Single source of truth for workflow schedule lifecycle.
 *
 * Schedules store a rich Temporal-style descriptor:
 *   - `spec`   → { cron_expressions: [], intervals: [{every, offset}], timezone }
 *   - `action` → { workflow_type, workflow_class, task_queue, input, timeouts }
 *
 * `ScheduleManager` provides two create paths:
 *   - {@see create()}           — single-cron convenience (by workflowClass)
 *   - {@see createFromSpec()}   — rich spec/action form (used by the HTTP layer)
 *
 * All overlap and buffer semantics live in this class — no external enforcer.
 *
 * @api Stable class surface consumed by the standalone workflow-server.
 *      The public static and instance method signatures on this class are
 *      covered by the workflow package's semver guarantee. See
 *      docs/api-stability.md.
 */
final class ScheduleManager
{
    /**
     * @param  class-string         $workflowClass
     * @param  array<int, mixed>    $arguments
     * @param  array<string, string> $labels
     * @param  array<string, mixed> $memo
     * @param  array<string, scalar|null> $searchAttributes
     */
    public static function create(
        string $scheduleId,
        string $workflowClass,
        string $cronExpression,
        array $arguments = [],
        string $timezone = 'UTC',
        ScheduleOverlapPolicy $overlapPolicy = ScheduleOverlapPolicy::Skip,
        array $labels = [],
        array $memo = [],
        array $searchAttributes = [],
        int $jitterSeconds = 0,
        ?int $maxRuns = null,
        ?string $connection = null,
        ?string $queue = null,
        ?string $notes = null,
        ?string $namespace = null,
        ?int $executionTimeoutSeconds = null,
        ?int $runTimeoutSeconds = null,
        bool $protectPayloads = false,
    ): WorkflowSchedule {
        self::assertValidCron($cronExpression);

        $workflowType = TypeRegistry::for($workflowClass);

        return self::createFromSpec(
            scheduleId: $scheduleId,
            spec: [
                'cron_expressions' => [$cronExpression],
                'timezone' => $timezone,
            ],
            action: [
                'workflow_type' => $workflowType,
                'workflow_class' => $workflowClass,
                'input' => $arguments,
                ...array_filter([
                    'execution_timeout_seconds' => $executionTimeoutSeconds,
                    'run_timeout_seconds' => $runTimeoutSeconds,
                ], static fn (?int $value): bool => $value !== null),
            ],
            overlapPolicy: $overlapPolicy,
            labels: $labels,
            memo: $memo,
            searchAttributes: $searchAttributes,
            jitterSeconds: $jitterSeconds,
            maxRuns: $maxRuns,
            connection: $connection,
            queue: $queue,
            note: $notes,
            namespace: $namespace,
            protectPayloads: $protectPayloads,
        );
    }

    /**
     * @param  array<string, mixed> $spec
     * @param  array<string, mixed> $action
     * @param  array<string, string> $labels
     * @param  array<string, mixed> $memo
     * @param  array<string, scalar|null> $searchAttributes
     */
    public static function createFromSpec(
        string $scheduleId,
        array $spec,
        array $action,
        ScheduleOverlapPolicy $overlapPolicy = ScheduleOverlapPolicy::Skip,
        array $labels = [],
        array $memo = [],
        array $searchAttributes = [],
        int $jitterSeconds = 0,
        ?int $maxRuns = null,
        ?string $connection = null,
        ?string $queue = null,
        ?string $note = null,
        ?string $namespace = null,
        ?CommandContext $context = null,
        bool $protectPayloads = false,
    ): WorkflowSchedule {
        $namespace ??= config('workflows.v2.namespace') ?? 'default';
        $action = WorkflowSchedule::normalizeActionTimeouts($action);
        self::assertValidPhpActionTimeouts($action);

        self::assertValidSpec($spec);

        // A deleted or exhausted schedule keeps its id, as on the Server (#876).
        /** @var WorkflowSchedule|null $existing */
        $existing = WorkflowSchedule::query()
            ->where('namespace', $namespace)
            ->where('schedule_id', $scheduleId)
            ->first();

        if ($existing instanceof WorkflowSchedule) {
            throw new ScheduleAlreadyExistsException($scheduleId, $namespace, $existing->status?->value);
        }

        $action = SchedulePayloadProtection::prepare($action, $namespace, $protectPayloads, $context);
        try {
            /** @var WorkflowSchedule $schedule */
            $schedule = WorkflowSchedule::query()->create([
                'schedule_id' => $scheduleId,
                'namespace' => $namespace,
                'spec' => $spec,
                'action' => $action,
                'status' => ScheduleStatus::Active->value,
                'overlap_policy' => $overlapPolicy->value,
                'memo' => $memo !== [] ? $memo : null,
                'search_attributes' => $searchAttributes !== [] ? $searchAttributes : null,
                'visibility_labels' => $labels !== [] ? $labels : null,
                'jitter_seconds' => $jitterSeconds,
                'max_runs' => $maxRuns,
                'remaining_actions' => $maxRuns,
                'fires_count' => 0,
                'failures_count' => 0,
                'connection' => $connection,
                'queue' => $queue,
                'note' => $note,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            throw new ScheduleAlreadyExistsException($scheduleId, $namespace, null, $exception);
        }

        $schedule->next_fire_at = $schedule->computeNextFireAtWithJitter();
        $schedule->save();

        self::recordScheduleEvent($schedule, HistoryEventType::ScheduleCreated, [
            'spec' => is_array($schedule->spec) ? $schedule->spec : [],
            'action' => is_array($schedule->action) ? $schedule->action : [],
            'overlap_policy' => $schedule->overlap_policy,
            'next_fire_at' => $schedule->next_fire_at?->toIso8601String(),
        ], $context);

        return $schedule;
    }

    public static function pause(
        WorkflowSchedule $schedule,
        ?string $reason = null,
        ?CommandContext $context = null,
    ): WorkflowSchedule {
        if ($schedule->status === ScheduleStatus::Deleted) {
            throw new LogicException(sprintf('Cannot pause deleted schedule [%s].', $schedule->schedule_id));
        }

        $updates = [
            'status' => ScheduleStatus::Paused->value,
            'paused_at' => now(),
        ];

        if ($reason !== null) {
            $updates['note'] = $reason;
        }

        $schedule->forceFill($updates)
            ->save();

        self::recordScheduleEvent($schedule, HistoryEventType::SchedulePaused, array_filter([
            'reason' => $reason,
            'paused_at' => $schedule->paused_at?->toIso8601String(),
        ], static fn (mixed $value): bool => $value !== null), $context);

        return $schedule;
    }

    public static function resume(WorkflowSchedule $schedule, ?CommandContext $context = null): WorkflowSchedule
    {
        if ($schedule->status !== ScheduleStatus::Paused) {
            throw new LogicException(sprintf('Schedule [%s] is not paused.', $schedule->schedule_id));
        }

        $schedule->forceFill([
            'status' => ScheduleStatus::Active->value,
            'paused_at' => null,
        ])->save();

        $schedule->next_fire_at = $schedule->computeNextFireAtWithJitter();
        $schedule->save();

        self::recordScheduleEvent($schedule, HistoryEventType::ScheduleResumed, [
            'next_fire_at' => $schedule->next_fire_at?->toIso8601String(),
        ], $context);

        return $schedule;
    }

    /**
     * @param  array<string, mixed>|null $spec
     * @param  array<string, mixed>|null $action
     */
    public static function update(
        WorkflowSchedule $schedule,
        ?string $cronExpression = null,
        ?string $timezone = null,
        ?ScheduleOverlapPolicy $overlapPolicy = null,
        ?int $jitterSeconds = null,
        ?string $notes = null,
        ?array $spec = null,
        ?array $action = null,
        ?array $memo = null,
        ?array $searchAttributes = null,
        ?int $maxRuns = null,
        ?CommandContext $context = null,
        bool $protectPayloads = false,
    ): WorkflowSchedule {
        $apply = static function () use (
            $schedule,
            $cronExpression,
            $timezone,
            $overlapPolicy,
            $jitterSeconds,
            $notes,
            $spec,
            $action,
            $memo,
            $searchAttributes,
            $maxRuns,
            $context,
            $protectPayloads,
        ): WorkflowSchedule {
            $locked = $schedule->newQuery()
                ->lockForUpdate()
                ->findOrFail($schedule->id);
            $schedule->setRawAttributes($locked->getAttributes(), true);
            if ($schedule->status === ScheduleStatus::Deleted) {
                throw new LogicException(sprintf('Cannot update deleted schedule [%s].', $schedule->schedule_id));
            }

            $currentSpec = is_array($schedule->spec) ? $schedule->spec : [];
            $currentAction = is_array($schedule->action) ? $schedule->action : [];

            if ($cronExpression !== null) {
                self::assertValidCron($cronExpression);
                $currentSpec['cron_expressions'] = [$cronExpression];
            }

            if ($timezone !== null) {
                $currentSpec['timezone'] = $timezone;
            }

            if ($spec !== null) {
                self::assertValidSpec($spec);
                $currentSpec = $spec;
            }

            if ($action !== null) {
                $action = WorkflowSchedule::normalizeActionTimeouts($action);
                self::assertValidPhpActionTimeouts($action);
                $currentAction = SchedulePayloadProtection::prepare(
                    $action,
                    $schedule->namespace ?? 'default',
                    $protectPayloads,
                    $context,
                    $currentAction,
                );
            } elseif ($protectPayloads) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            $updates = [
                'spec' => $currentSpec,
                'action' => $currentAction,
            ];

            if ($overlapPolicy !== null) {
                $updates['overlap_policy'] = $overlapPolicy->value;
            }

            if ($jitterSeconds !== null) {
                $updates['jitter_seconds'] = $jitterSeconds;
            }

            if ($notes !== null) {
                $updates['note'] = $notes;
            }

            if ($memo !== null) {
                $updates['memo'] = $memo !== [] ? $memo : null;
            }

            if ($searchAttributes !== null) {
                $updates['search_attributes'] = $searchAttributes !== [] ? $searchAttributes : null;
            }

            if ($maxRuns !== null) {
                $updates['max_runs'] = $maxRuns;
                $updates['remaining_actions'] = ($schedule->remaining_actions === null || $maxRuns > (int) $schedule->fires_count)
                    ? $maxRuns - (int) $schedule->fires_count
                    : (int) $schedule->remaining_actions;
            }

            $schedule->forceFill($updates);
            // Only fields whose stored value changes count. Re-applying the same
            // configuration, as deploy tooling does, records nothing and keeps
            // the next fire time and its jitter (#876).
            $changedFields = array_values(array_keys($schedule->getDirty()));

            if ($changedFields === []) {
                return $schedule;
            }

            $schedule->save();

            // Only a timing change moves the next fire. Metadata-only updates keep
            // it, so they cannot skip an occurrence that is already due.
            if (array_intersect($changedFields, ['spec', 'jitter_seconds']) !== []) {
                $schedule->next_fire_at = $schedule->computeNextFireAtWithJitter();
                $schedule->save();
            }

            // A buffered fire was buffered for the old action. Starting it with the
            // new action would silently run something nobody scheduled, so each
            // one is dropped with an explicit reason instead (#876).
            $droppedBuffer = in_array('action', $changedFields, true) && $schedule->hasBufferedActions()
                ? (array) $schedule->buffered_actions
                : [];

            self::recordScheduleEvent($schedule, HistoryEventType::ScheduleUpdated, [
                'changed_fields' => $changedFields,
                'spec' => is_array($schedule->spec) ? $schedule->spec : [],
                'action' => is_array($schedule->action) ? $schedule->action : [],
                'overlap_policy' => $schedule->overlap_policy,
                'next_fire_at' => $schedule->next_fire_at?->toIso8601String(),
            ], $context);

            if ($droppedBuffer !== []) {
                $schedule->forceFill([
                    'buffered_actions' => null,
                ])->save();

                foreach ($droppedBuffer as $buffered) {
                    $occurrenceTime = is_array($buffered) && is_string($buffered['occurrence_time'] ?? null)
                        ? $buffered['occurrence_time']
                        : null;
                    self::recordSkip($schedule, 'action_changed', $context, $occurrenceTime);
                }
            }

            return $schedule;
        };

        return SqliteTransaction::run($apply, admission: static function () use ($schedule): void {
            $schedule->newQuery()
                ->whereKey($schedule->getKey())
                ->toBase()
                ->update([
                    $schedule->getKeyName() => $schedule->getKey(),
                ]);
        }, connection: $schedule->getConnection());
    }

    public static function delete(WorkflowSchedule $schedule, ?CommandContext $context = null): WorkflowSchedule
    {
        ConfiguredV2Models::connection()->transaction(static function () use ($schedule, $context): void {
            /** @var WorkflowSchedule $locked */
            $locked = WorkflowSchedule::query()
                ->lockForUpdate()
                ->findOrFail($schedule->id);

            if ($locked->status === ScheduleStatus::Deleted) {
                return;
            }

            $locked->forceFill([
                'status' => ScheduleStatus::Deleted->value,
                'deleted_at' => now(),
                'next_fire_at' => null,
                'buffered_actions' => null,
            ])->save();

            self::recordScheduleEvent($locked, HistoryEventType::ScheduleDeleted, [
                'reason' => 'deleted',
                'deleted_at' => $locked->deleted_at?->toIso8601String(),
            ], $context);
        });

        $schedule->refresh();

        return $schedule;
    }

    /**
     * Trigger a schedule once. Returns the started workflow instance id, or null
     * if the trigger was skipped (exhausted, overlap policy blocked it, etc.).
     */
    public static function trigger(
        WorkflowSchedule $schedule,
        ?ScheduleOverlapPolicy $overlapPolicyOverride = null,
        ?CommandContext $context = null,
    ): ?string {
        return self::triggerDetailed($schedule, $overlapPolicyOverride, $context)->instanceId;
    }

    public static function triggerDetailed(
        WorkflowSchedule $schedule,
        ?ScheduleOverlapPolicy $overlapPolicyOverride = null,
        ?CommandContext $context = null,
        ?DateTimeInterface $occurrenceTime = null,
    ): ScheduleTriggerResult {
        return ExecutionTracing::scheduleAdmission(
            $schedule,
            static fn (): ScheduleTriggerResult => self::triggerAtomically(
                $schedule,
                $overlapPolicyOverride,
                $context,
                $occurrenceTime
            ),
            $occurrenceTime === null ? 'manual' : 'scheduled'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function tick(int $limit = 100, ?NamespaceScope $namespaces = null): array
    {
        $results = [];
        // Only this app's namespaces: firing resolves the workflow type with
        // this app's registry and starts the run with its configuration.
        $namespaces ??= NamespaceScope::configured();
        NamespaceScopeRefusals::sample(
            NamespaceScopeRefusals::PATH_SCHEDULE_TICK,
            $namespaces,
            static fn (CarbonInterface $staleBefore): array => [
                [self::dueSchedules($staleBefore), NamespaceScopeRefusals::NAMESPACE_OWN],
            ],
        );

        // Phase 1: drain buffered actions for schedules whose last run finished.
        $buffered = WorkflowSchedule::query()
            ->where('status', ScheduleStatus::Active->value)
            ->whereNotNull('buffered_actions');
        $namespaces->apply($buffered);
        $withBuffer = self::fairScheduleBatch($buffered, $limit, 'updated_at');

        foreach ($withBuffer as $schedule) {
            if (! $schedule->hasBufferedActions() || self::runningRunExists($schedule)) {
                continue;
            }

            try {
                $drained = ExecutionTracing::scheduleAdmission(
                    $schedule,
                    static function () use ($schedule): ?array {
                        $drained = ConfiguredV2Models::connection()->transaction(static function () use (
                            $schedule
                        ): ?array {
                            /** @var WorkflowSchedule $schedule */
                            $schedule = WorkflowSchedule::query()->lockForUpdate()->findOrFail($schedule->id);

                            $bufferedAction = $schedule->drainBuffer();

                            if ($bufferedAction === null) {
                                return null;
                            }

                            $schedule->save();

                            $occurrenceTime = self::dateTimeFromPayload($bufferedAction['occurrence_time'] ?? null);
                            if ($occurrenceTime !== null && self::hasFiredOccurrence($schedule, $occurrenceTime)) {
                                self::skipFiredOccurrence($schedule, $occurrenceTime);

                                return [
                                    'instance_id' => null,
                                    'run_id' => null,
                                    'outcome' => 'skipped',
                                    'reason' => 'already_fired_occurrence',
                                    'occurrence_time' => $occurrenceTime->format('Y-m-d\TH:i:s.uP'),
                                ];
                            }

                            $startResult = self::startRun(
                                $schedule,
                                occurrenceTime: $occurrenceTime,
                                outcome: 'drained'
                            );

                            return [
                                'instance_id' => $startResult->instanceId,
                                'run_id' => $startResult->runId,
                                'outcome' => 'drained',
                                'occurrence_time' => $occurrenceTime?->format('Y-m-d\TH:i:s.uP'),
                                'observability_context' => $bufferedAction['observability_context'] ?? null,
                            ];
                        });
                        if ($drained !== null) {
                            ExecutionTracing::linkBufferedSchedule(
                                $schedule,
                                $drained['observability_context'] ?? null
                            );
                            unset($drained['observability_context']);
                        }

                        return $drained;
                    },
                    'buffered'
                );

                if ($drained !== null) {
                    $schedule->refresh();

                    $results[] = array_filter([
                        'schedule_id' => $schedule->schedule_id,
                        'instance_id' => $drained['instance_id'],
                        'run_id' => $drained['run_id'],
                        'outcome' => $drained['outcome'],
                        'reason' => $drained['reason'] ?? null,
                        'occurrence_time' => $drained['occurrence_time'],
                        'last_fired_at' => $schedule->last_fired_at?->format('Y-m-d\TH:i:s.uP'),
                        'next_fire_at' => $schedule->next_fire_at?->format('Y-m-d\TH:i:s.uP'),
                    ], static fn (mixed $value): bool => $value !== null);
                }
            } catch (WorkflowExecutionUnavailableException $exception) {
                $schedule->refresh();
                self::recordSkip($schedule, $exception->blockedReason());
                $results[] = [
                    'schedule_id' => $schedule->schedule_id,
                    'instance_id' => null,
                    'outcome' => 'skipped',
                    'reason' => $exception->blockedReason(),
                ];
            } catch (\Throwable $e) {
                $schedule->refresh();
                self::recordStartFailure($schedule, $e);
                $results[] = [
                    'schedule_id' => $schedule->schedule_id,
                    'instance_id' => null,
                    'error' => $e->getMessage(),
                ];
            }
        }

        // Phase 2: evaluate due schedules.
        // DateTime query bindings otherwise lose the model's fractional precision.
        $dueSchedules = self::dueSchedules(now());
        $namespaces->apply($dueSchedules);
        $due = self::fairScheduleBatch($dueSchedules, $limit, 'next_fire_at');

        foreach ($due as $schedule) {
            $occurrenceTime = $schedule->next_fire_at;

            try {
                $detail = self::triggerDetailed($schedule, occurrenceTime: $occurrenceTime);
                $schedule->refresh();

                $results[] = self::tickResult($schedule, $detail, $occurrenceTime);
            } catch (\Throwable $e) {
                $schedule->refresh();
                self::recordStartFailure($schedule, $e);
                $row = [
                    'schedule_id' => $schedule->schedule_id,
                    'instance_id' => null,
                    'error' => $e->getMessage(),
                ];

                if ($occurrenceTime !== null) {
                    $row['occurrence_time'] = $occurrenceTime->format('Y-m-d\TH:i:s.uP');
                }

                if ($schedule->next_fire_at !== null) {
                    $row['next_fire_at'] = $schedule->next_fire_at->format('Y-m-d\TH:i:s.uP');
                }

                $results[] = $row;
            }
        }

        return $results;
    }

    public static function describe(WorkflowSchedule $schedule): ScheduleDescription
    {
        return new ScheduleDescription(
            id: $schedule->id,
            scheduleId: $schedule->schedule_id,
            spec: is_array($schedule->spec) ? $schedule->spec : [],
            action: SchedulePayloadProtection::operatorAction(is_array($schedule->action) ? $schedule->action : []),
            status: $schedule->status ?? ScheduleStatus::Active,
            overlapPolicy: ScheduleOverlapPolicy::tryFrom($schedule->overlap_policy ?? '')
                ?? ScheduleOverlapPolicy::Skip,
            firesCount: (int) $schedule->fires_count,
            failuresCount: (int) $schedule->failures_count,
            remainingActions: $schedule->remaining_actions !== null ? (int) $schedule->remaining_actions : null,
            nextFireAt: $schedule->next_fire_at,
            lastFiredAt: $schedule->last_fired_at,
            latestInstanceId: $schedule->latest_workflow_instance_id,
            jitterSeconds: (int) $schedule->jitter_seconds,
            note: $schedule->note,
            skippedTriggerCount: (int) ($schedule->skipped_trigger_count ?? 0),
            lastSkipReason: $schedule->last_skip_reason,
            lastSkippedAt: $schedule->last_skipped_at,
            namespace: $schedule->namespace ?? 'default',
        );
    }

    public static function findByScheduleId(string $scheduleId, ?string $namespace = null): ?WorkflowSchedule
    {
        $query = WorkflowSchedule::query()->where('schedule_id', $scheduleId);

        if ($namespace !== null) {
            $query->where('namespace', $namespace);
        }

        /** @var WorkflowSchedule|null */
        return $query->first();
    }

    /**
     * @return list<array{schedule_id: string, instance_id: string|null, cron_time: string}>
     */
    public static function backfill(
        WorkflowSchedule $schedule,
        DateTimeInterface $from,
        DateTimeInterface $to,
        ?ScheduleOverlapPolicy $overlapPolicyOverride = null,
        ?CommandContext $context = null,
    ): array {
        if ($schedule->status === ScheduleStatus::Deleted) {
            throw new LogicException(sprintf('Cannot backfill deleted schedule [%s].', $schedule->schedule_id));
        }

        $occurrences = self::enumerateOccurrences($schedule, $from, $to);
        $results = [];

        foreach ($occurrences as $occurrence) {
            $originalPolicy = ScheduleOverlapPolicy::tryFrom($schedule->overlap_policy ?? '')
                ?? ScheduleOverlapPolicy::Skip;
            $effectivePolicy = $overlapPolicyOverride ?? $originalPolicy;

            try {
                $instanceId = self::triggerForBackfill($schedule, $effectivePolicy, $occurrence['at'], $context);
                $schedule->refresh();

                $results[] = [
                    'schedule_id' => $schedule->schedule_id,
                    'instance_id' => $instanceId,
                    'cron_time' => $occurrence['cron_time'],
                ];
            } catch (\Throwable $e) {
                $schedule->refresh();
                self::recordStartFailure($schedule, $e);

                $results[] = [
                    'schedule_id' => $schedule->schedule_id,
                    'instance_id' => null,
                    'cron_time' => $occurrence['cron_time'],
                    'error' => $e->getMessage(),
                ];
            }

            if ($schedule->remaining_actions !== null && $schedule->remaining_actions <= 0) {
                break;
            }
        }

        return $results;
    }

    private static function triggerAtomically(
        WorkflowSchedule $schedule,
        ?ScheduleOverlapPolicy $overlapPolicyOverride,
        ?CommandContext $context,
        ?DateTimeInterface $occurrenceTime,
    ): ScheduleTriggerResult {
        $observabilityContext = ExecutionTracing::enabled() ? TraceCarrier::admissionParent() : null;

        return ConfiguredV2Models::connection()->transaction(static function () use (
            $schedule,
            $overlapPolicyOverride,
            $context,
            $occurrenceTime,
            $observabilityContext
        ): ScheduleTriggerResult {
            /** @var WorkflowSchedule $schedule */
            $schedule = WorkflowSchedule::query()
                ->lockForUpdate()
                ->findOrFail($schedule->id);

            // A tick may have selected this occurrence before another trigger
            // or update changed the schedule. Decide using the locked row.
            if ($occurrenceTime !== null && (
                $schedule->next_fire_at === null
                || UtcScheduleTimestamp::databaseValue($schedule->next_fire_at)
                    !== UtcScheduleTimestamp::databaseValue($occurrenceTime)
            )) {
                self::recordSkip($schedule, 'stale_occurrence', $context);

                return new ScheduleTriggerResult('skipped', null, null, 'stale_occurrence');
            }

            if (! $schedule->status->allowsTrigger()) {
                self::recordSkip($schedule, 'status_not_triggerable', $context);

                return new ScheduleTriggerResult('skipped', null, null, 'status_not_triggerable');
            }

            if ($schedule->remaining_actions !== null && $schedule->remaining_actions <= 0) {
                self::recordSkip($schedule, 'remaining_actions_exhausted', $context);

                return new ScheduleTriggerResult('skipped', null, null, 'remaining_actions_exhausted');
            }

            if ($occurrenceTime !== null && self::hasFiredOccurrence($schedule, $occurrenceTime)) {
                self::skipFiredOccurrence($schedule, $occurrenceTime, $context);

                return new ScheduleTriggerResult('skipped', null, null, 'already_fired_occurrence');
            }

            $overlapPolicy = $overlapPolicyOverride
                ?? ScheduleOverlapPolicy::tryFrom($schedule->overlap_policy ?? '')
                ?? ScheduleOverlapPolicy::Skip;

            if ($overlapPolicy->isBuffer() && self::runningRunExists($schedule)) {
                if ($schedule->isAtBufferCapacity($overlapPolicy->value)) {
                    self::recordSkip($schedule, 'buffer_full', $context);
                    $schedule->forceFill([
                        'next_fire_at' => $schedule->computeNextFireAtWithJitter(),
                    ])->save();

                    return new ScheduleTriggerResult('buffer_full', null, null, 'buffer_full');
                }

                $schedule->bufferAction($occurrenceTime, $observabilityContext);
                $schedule->next_fire_at = $schedule->computeNextFireAtWithJitter();
                $schedule->save();

                return new ScheduleTriggerResult('buffered', null, null, null);
            }

            if (! self::overlapAllowed($schedule, $overlapPolicy)) {
                $reason = 'overlap_policy_' . $overlapPolicy->value;
                self::recordSkip($schedule, $reason, $context);
                $schedule->forceFill([
                    'next_fire_at' => $schedule->computeNextFireAtWithJitter(),
                ])->save();

                return new ScheduleTriggerResult('skipped', null, null, $reason);
            }

            if ($overlapPolicy === ScheduleOverlapPolicy::CancelOther || $overlapPolicy === ScheduleOverlapPolicy::TerminateOther) {
                self::closeExistingRun($schedule, $overlapPolicy);
            }

            try {
                $startResult = self::startRun(
                    $schedule,
                    occurrenceTime: $occurrenceTime,
                    effectiveOverlapPolicy: $overlapPolicy->value,
                    context: $context,
                );
            } catch (WorkflowExecutionUnavailableException $exception) {
                self::recordSkip($schedule, $exception->blockedReason(), $context);
                $schedule->forceFill([
                    'next_fire_at' => $schedule->computeNextFireAtWithJitter(),
                ])->save();

                return new ScheduleTriggerResult('skipped', null, null, $exception->blockedReason());
            }

            return new ScheduleTriggerResult('triggered', $startResult->instanceId, $startResult->runId, null);
        });
    }

    /**
     * Active schedules due at `$at`, in every namespace.
     */
    private static function dueSchedules(CarbonInterface $at): Builder
    {
        return WorkflowSchedule::query()
            ->where('status', ScheduleStatus::Active->value)
            ->whereNotNull('next_fire_at')
            ->where('next_fire_at', '<=', UtcScheduleTimestamp::databaseValue($at));
    }

    /**
     * Select a bounded oldest-first batch without allowing one namespace to
     * occupy every slot. Namespace order is based on each namespace's oldest
     * eligible row, then rows are selected one per namespace per round.
     *
     * @param  Builder<WorkflowSchedule>  $eligible
     * @return Collection<int, WorkflowSchedule>
     */
    private static function fairScheduleBatch(Builder $eligible, int $limit, string $orderColumn): Collection
    {
        $limit = max(0, $limit);

        if ($limit === 0) {
            return new Collection();
        }

        $model = $eligible->getModel();
        $connection = $model->getConnection();
        $grammar = $connection->getQueryGrammar();
        $keyName = $model->getKeyName();
        $key = $grammar->wrap($keyName);
        $namespace = $grammar->wrap('namespace');
        $order = $grammar->wrap($orderColumn);

        $ranked = (clone $eligible)
            ->select([$keyName, 'namespace'])
            ->selectRaw(
                "ROW_NUMBER() OVER (PARTITION BY {$namespace} ORDER BY {$order}, {$key}) AS namespace_position"
            )
            ->selectRaw("MIN({$order}) OVER (PARTITION BY {$namespace}) AS namespace_oldest");

        $ids = $connection->query()
            ->fromSub($ranked->toBase(), 'fair_schedule_candidates')
            ->orderBy('namespace_position')
            ->orderBy('namespace_oldest')
            ->orderBy('namespace')
            ->limit($limit)
            ->pluck($keyName)
            ->all();

        if ($ids === []) {
            return new Collection();
        }

        $byId = (clone $eligible)
            ->whereIn($model->qualifyColumn($keyName), $ids)
            ->get()
            ->keyBy(static fn (WorkflowSchedule $schedule): string => (string) $schedule->getKey());

        return new Collection(array_values(array_filter(array_map(
            static fn (mixed $id): mixed => $byId->get((string) $id),
            $ids,
        ))));
    }

    /**
     * @return array<string, mixed>
     */
    private static function tickResult(
        WorkflowSchedule $schedule,
        ScheduleTriggerResult $detail,
        ?DateTimeInterface $occurrenceTime,
    ): array {
        $row = [
            'schedule_id' => $schedule->schedule_id,
            'instance_id' => $detail->instanceId,
            'outcome' => $detail->outcome,
        ];

        if ($detail->runId !== null) {
            $row['run_id'] = $detail->runId;
        }

        if ($detail->reason !== null) {
            $row['reason'] = $detail->reason;
        }

        if ($occurrenceTime !== null) {
            $row['occurrence_time'] = $occurrenceTime->format('Y-m-d\TH:i:s.uP');
        }

        if ($schedule->last_fired_at !== null) {
            $row['last_fired_at'] = $schedule->last_fired_at->format('Y-m-d\TH:i:s.uP');
        }

        if ($schedule->next_fire_at !== null) {
            $row['next_fire_at'] = $schedule->next_fire_at->format('Y-m-d\TH:i:s.uP');
        }

        return $row;
    }

    private static function dateTimeFromPayload(mixed $value): ?DateTimeInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    // ── Internals ────────────────────────────────────────────────────

    private static function triggerForBackfill(
        WorkflowSchedule $schedule,
        ScheduleOverlapPolicy $overlapPolicy,
        DateTimeInterface $occurrenceTime,
        ?CommandContext $context = null,
    ): ?string {
        return ExecutionTracing::scheduleAdmission(
            $schedule,
            static fn (): ?string => self::triggerBackfillAtomically(
                $schedule,
                $overlapPolicy,
                $occurrenceTime,
                $context
            ),
            'backfill'
        );
    }

    private static function triggerBackfillAtomically(
        WorkflowSchedule $schedule,
        ScheduleOverlapPolicy $overlapPolicy,
        DateTimeInterface $occurrenceTime,
        ?CommandContext $context,
    ): ?string {
        $effectivePolicy = $overlapPolicy->isBuffer()
            ? ScheduleOverlapPolicy::AllowAll
            : $overlapPolicy;

        return ConfiguredV2Models::connection()->transaction(static function () use (
            $schedule,
            $effectivePolicy,
            $occurrenceTime,
            $context
        ): ?string {
            /** @var WorkflowSchedule $schedule */
            $schedule = WorkflowSchedule::query()->lockForUpdate()->findOrFail($schedule->id);

            if (! $schedule->status->allowsTrigger()) {
                self::recordSkip($schedule, 'status_not_triggerable', $context);

                return null;
            }

            if ($schedule->remaining_actions !== null && $schedule->remaining_actions <= 0) {
                self::recordSkip($schedule, 'remaining_actions_exhausted', $context);

                return null;
            }

            if (self::hasFiredOccurrence($schedule, $occurrenceTime)) {
                self::skipFiredOccurrence($schedule, $occurrenceTime, $context);

                return null;
            }

            if (! self::overlapAllowed($schedule, $effectivePolicy)) {
                self::recordSkip($schedule, 'overlap_policy_' . $effectivePolicy->value, $context);

                return null;
            }

            if ($effectivePolicy === ScheduleOverlapPolicy::CancelOther || $effectivePolicy === ScheduleOverlapPolicy::TerminateOther) {
                self::closeExistingRun($schedule, $effectivePolicy);
            }

            try {
                return self::startRun(
                    $schedule,
                    occurrenceTime: $occurrenceTime,
                    outcome: 'backfilled',
                    effectiveOverlapPolicy: $effectivePolicy->value,
                    context: $context,
                )->instanceId;
            } catch (WorkflowExecutionUnavailableException $exception) {
                self::recordSkip($schedule, $exception->blockedReason(), $context);

                return null;
            }
        });
    }

    private static function hasFiredOccurrence(
        WorkflowSchedule $schedule,
        DateTimeInterface $occurrenceTime,
    ): bool {
        $key = WorkflowScheduleHistoryEvent::utcOccurrenceKey($occurrenceTime);
        if (ConfiguredV2Models::query('schedule_occurrence_model', WorkflowScheduleOccurrence::class)
            ->withoutGlobalScopes()
            ->where('workflow_schedule_id', $schedule->id)
            ->where('occurrence_at_utc', $key)
            ->exists()) {
            return true;
        }
        $history = ConfiguredV2Models::query('schedule_history_event_model', WorkflowScheduleHistoryEvent::class)
            ->withoutGlobalScopes()
            ->where('workflow_schedule_id', $schedule->id)
            ->where('event_type', HistoryEventType::ScheduleTriggered->value);

        if ((clone $history)->where('occurrence_at_utc', $key)->exists()) {
            return true;
        }

        // An older scheduler can still write during a rolling upgrade after
        // the migration has filled existing history. Its new rows lack the
        // indexed key until every scheduler runs the updated package.
        foreach ((clone $history)->whereNull('occurrence_at_utc')->cursor() as $event) {
            $payload = $event->payload;
            $stored = is_array($payload) ? ($payload['occurrence_time'] ?? null) : null;

            if (! is_string($stored) || $stored === '') {
                continue;
            }

            try {
                if (WorkflowScheduleHistoryEvent::utcOccurrenceKey(new \DateTimeImmutable($stored)) === $key) {
                    return true;
                }
            } catch (\Exception) {
                continue;
            }
        }

        return false;
    }

    private static function skipFiredOccurrence(
        WorkflowSchedule $schedule,
        DateTimeInterface $occurrenceTime,
        ?CommandContext $context = null,
    ): void {
        self::recordSkip($schedule, 'already_fired_occurrence', $context);

        if ($schedule->next_fire_at !== null
            && WorkflowScheduleHistoryEvent::utcOccurrenceKey($schedule->next_fire_at)
                === WorkflowScheduleHistoryEvent::utcOccurrenceKey($occurrenceTime)
            && now()
                ->getTimestamp() >= $occurrenceTime->getTimestamp()) {
            $schedule->forceFill([
                'next_fire_at' => $schedule->computeNextFireAtWithJitter(),
            ])->save();
        }
    }

    /**
     * Start a workflow run for this schedule. Caller is inside a transaction
     * with a row lock, and has already confirmed overlap policy allows this.
     */
    private static function startRun(
        WorkflowSchedule $schedule,
        ?DateTimeInterface $occurrenceTime = null,
        string $outcome = 'scheduled',
        ?string $effectiveOverlapPolicy = null,
        ?CommandContext $context = null,
    ): ScheduleStartResult {
        $schedule->refresh();

        if (! $schedule->status?->allowsTrigger()) {
            $reason = $schedule->status === ScheduleStatus::Deleted
                ? 'schedule_deleted'
                : 'schedule_not_triggerable';

            throw new WorkflowExecutionUnavailableException(
                'schedule_start',
                $schedule->schedule_id,
                $reason,
                sprintf('Schedule [%s] is no longer active and cannot start a workflow.', $schedule->schedule_id),
            );
        }

        $starter = app(ScheduleWorkflowStarter::class);

        try {
            if (SchedulePayloadProtection::marked(is_array($schedule->action) ? $schedule->action : [])
                && ! $starter instanceof PhpClassScheduleStarter) {
                throw new PayloadProtectionException('payload_envelope_unsupported');
            }
            $result = $starter->start($schedule, $occurrenceTime, $outcome, $effectiveOverlapPolicy);
        } catch (WorkflowExecutionUnavailableException $exception) {
            throw $exception;
        } catch (\Throwable $e) {
            self::recordStartFailure($schedule, $e);

            throw $e;
        }

        self::recordScheduleTriggered($schedule, $result->runId, $occurrenceTime);
        self::recordScheduleEvent($schedule, HistoryEventType::ScheduleTriggered, array_filter([
            'workflow_instance_id' => $result->instanceId,
            'workflow_run_id' => $result->runId,
            'outcome' => $outcome,
            'effective_overlap_policy' => $effectiveOverlapPolicy ?? $schedule->overlap_policy,
            'trigger_number' => (int) $schedule->fires_count + 1,
            'occurrence_time' => $occurrenceTime?->format('Y-m-d\TH:i:s.uP'),
        ], static fn (mixed $value): bool => $value !== null), $context);

        $schedule->recordFire($result->instanceId, $result->runId, $outcome, $occurrenceTime);
        $schedule->forceFill([
            'recent_actions' => $schedule->recent_actions,
            'fires_count' => $schedule->fires_count,
            'last_fired_at' => $schedule->last_fired_at,
            'next_fire_at' => $schedule->next_fire_at,
            'remaining_actions' => $schedule->remaining_actions !== null
                ? max(0, (int) $schedule->remaining_actions - 1)
                : null,
            'latest_workflow_instance_id' => $result->instanceId,
        ])->save();

        if ($schedule->remaining_actions !== null && $schedule->remaining_actions <= 0) {
            $schedule->forceFill([
                'status' => ScheduleStatus::Deleted->value,
                'deleted_at' => now(),
                'next_fire_at' => null,
                'buffered_actions' => null,
            ])->save();
            self::recordScheduleEvent($schedule, HistoryEventType::ScheduleDeleted, [
                'reason' => 'max_runs_exhausted',
                'deleted_at' => $schedule->deleted_at?->toIso8601String(),
            ], $context);
        }

        return $result;
    }

    private static function recordStartFailure(WorkflowSchedule $schedule, Throwable $exception): void
    {
        // SQLite may reject a deferred transaction's read-to-write upgrade even
        // with a busy timeout. No admission committed. Keep the original due
        // occurrence and action budget for the next tick, and avoid another write
        // against the same locked or invalidated snapshot while reporting failure.
        if ($schedule->getConnection()->getDriverName() === 'sqlite') {
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException && isset($cause->errorInfo[1])
                    && in_array(((int) $cause->errorInfo[1]) & 0xff, [5, 6], true)) {
                    return;
                }
            }
        }

        $schedule->recordFailure($exception->getMessage());
        $schedule->save();
    }

    private static function recordScheduleTriggered(
        WorkflowSchedule $schedule,
        ?string $runId,
        ?DateTimeInterface $occurrenceTime = null,
    ): void {
        if ($runId === null) {
            return;
        }

        $run = ConfiguredV2Models::query('run_model', WorkflowRun::class)->find($runId);

        if ($run === null) {
            return;
        }

        $spec = is_array($schedule->spec) ? $schedule->spec : [];
        $cronExpressions = $spec['cron_expressions'] ?? [];
        $primaryCron = is_array($cronExpressions) && $cronExpressions !== []
            ? (string) reset($cronExpressions)
            : null;

        WorkflowHistoryEvent::record($run, HistoryEventType::ScheduleTriggered, array_filter([
            'schedule_id' => $schedule->schedule_id,
            'schedule_ulid' => $schedule->id,
            'cron_expression' => $primaryCron,
            'timezone' => $spec['timezone'] ?? null,
            'overlap_policy' => $schedule->overlap_policy,
            'trigger_number' => (int) $schedule->fires_count + 1,
            'occurrence_time' => $occurrenceTime?->format('Y-m-d\TH:i:s.uP'),
        ], static fn (mixed $v): bool => $v !== null));
    }

    private static function recordSkip(
        WorkflowSchedule $schedule,
        string $reason,
        ?CommandContext $context = null,
        ?string $occurrenceTime = null,
    ): void {
        $schedule->forceFill([
            'last_skip_reason' => $reason,
            'last_skipped_at' => now(),
            'skipped_trigger_count' => ($schedule->skipped_trigger_count ?? 0) + 1,
        ])->save();

        self::recordScheduleEvent($schedule, HistoryEventType::ScheduleTriggerSkipped, array_filter([
            'reason' => $reason,
            'skipped_trigger_count' => (int) $schedule->skipped_trigger_count,
            'last_skipped_at' => $schedule->last_skipped_at?->toIso8601String(),
            'occurrence_time' => $occurrenceTime,
        ], static fn (mixed $value): bool => $value !== null), $context);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function recordScheduleEvent(
        WorkflowSchedule $schedule,
        HistoryEventType $eventType,
        array $payload = [],
        ?CommandContext $context = null,
    ): void {
        if ($context !== null && ! array_key_exists('command_context', $payload)) {
            $payload['command_context'] = $context->attributes();
        }

        WorkflowScheduleHistoryEvent::record($schedule, $eventType, $payload);
    }

    /**
     * @return list<array{at: DateTimeInterface, cron_time: string}>
     */
    private static function enumerateOccurrences(
        WorkflowSchedule $schedule,
        DateTimeInterface $from,
        DateTimeInterface $to,
    ): array {
        $occurrences = [];
        $cursor = \DateTimeImmutable::createFromInterface($from)->modify('-1 second');

        while (true) {
            $next = $schedule->computeNextFireAt($cursor);

            if ($next === null || $next >= $to) {
                break;
            }

            $occurrences[] = [
                'at' => $next,
                'cron_time' => $next->format('Y-m-d\TH:i:sP'),
            ];

            $cursor = $next;
        }

        return $occurrences;
    }

    private static function runningRunExists(WorkflowSchedule $schedule): bool
    {
        $latestInstanceId = $schedule->latest_workflow_instance_id;

        if ($latestInstanceId === null) {
            return false;
        }

        $instance = ConfiguredV2Models::query('instance_model', \Workflow\V2\Models\WorkflowInstance::class)
            ->find($latestInstanceId);

        if ($instance === null) {
            return false;
        }

        $latestRun = CurrentRunResolver::forInstance($instance);

        if ($latestRun === null) {
            return false;
        }

        return in_array($latestRun->status, [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting], true);
    }

    private static function overlapAllowed(WorkflowSchedule $schedule, ScheduleOverlapPolicy $policy): bool
    {
        if ($policy === ScheduleOverlapPolicy::AllowAll) {
            return true;
        }

        if (! self::runningRunExists($schedule)) {
            return true;
        }

        return match ($policy) {
            ScheduleOverlapPolicy::Skip => false,
            ScheduleOverlapPolicy::CancelOther, ScheduleOverlapPolicy::TerminateOther, ScheduleOverlapPolicy::AllowAll => true,
            ScheduleOverlapPolicy::BufferOne, ScheduleOverlapPolicy::BufferAll => false,
        };
    }

    private static function closeExistingRun(WorkflowSchedule $schedule, ScheduleOverlapPolicy $policy): void
    {
        $latestInstanceId = $schedule->latest_workflow_instance_id;

        if ($latestInstanceId === null) {
            return;
        }

        try {
            $stub = WorkflowStub::load($latestInstanceId);

            match ($policy) {
                ScheduleOverlapPolicy::CancelOther => $stub->attemptCancel(
                    'Schedule overlap: cancel_other policy applied.'
                ),
                ScheduleOverlapPolicy::TerminateOther => $stub->attemptTerminate(
                    'Schedule overlap: terminate_other policy applied.'
                ),
                default => null,
            };
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * @param array<string, mixed> $action
     */
    private static function assertValidPhpActionTimeouts(array $action): void
    {
        if (array_key_exists('workflow_class', $action)) {
            new StartOptions(
                executionTimeoutSeconds: $action['execution_timeout_seconds'] ?? null,
                runTimeoutSeconds: $action['run_timeout_seconds'] ?? null,
            );
        }
    }

    private static function assertValidCron(string $expression): void
    {
        if (! CronExpression::isValidExpression($expression)) {
            throw new LogicException(sprintf('Invalid cron expression: [%s].', $expression));
        }
    }

    /**
     * @param  array<string, mixed> $spec
     */
    private static function assertValidSpec(array $spec): void
    {
        $cronExpressions = $spec['cron_expressions'] ?? [];
        $intervals = $spec['intervals'] ?? [];

        if (! is_array($cronExpressions) || ! is_array($intervals)) {
            throw new LogicException('Schedule spec cron_expressions/intervals must be arrays.');
        }

        if ($cronExpressions === [] && $intervals === []) {
            throw new LogicException('Schedule spec must include at least one cron_expression or interval.');
        }

        foreach ($cronExpressions as $expression) {
            if (! is_string($expression) || ! CronExpression::isValidExpression($expression)) {
                throw new LogicException(sprintf('Invalid cron expression: [%s].', (string) $expression));
            }
        }
    }
}
