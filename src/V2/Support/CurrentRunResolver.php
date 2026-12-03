<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowRun;

final class CurrentRunResolver
{
    public const SOURCE_CONTINUE_AS_NEW_LINEAGE = 'continue_as_new_lineage';

    public const SOURCE_CHILD_RETRY_LINEAGE = 'child_retry_lineage';

    public const SOURCE_RUN_ORDER_FALLBACK = 'run_order_fallback';

    /**
     * @param list<string> $relations
     */
    public static function forInstance(
        WorkflowInstance $instance,
        array $relations = [],
        bool $lockForUpdate = false,
    ): ?WorkflowRun {
        return self::resolutionForInstance($instance, $relations, $lockForUpdate)['run'];
    }

    /**
     * @internal A worker can already hold a run while waiting for its instance.
     */
    public static function forInstanceWithoutWaiting(WorkflowInstance $instance): ?WorkflowRun
    {
        return self::resolveInstance($instance, [], 'for update nowait')['run'];
    }

    /**
     * @param list<string> $relations
     * @return array{run: ?WorkflowRun, source: ?string}
     */
    public static function resolutionForInstance(
        WorkflowInstance $instance,
        array $relations = [],
        bool $lockForUpdate = false,
    ): array {
        return self::resolveInstance($instance, $relations, $lockForUpdate ? true : null);
    }

    /**
     * @param list<string> $relations
     */
    public static function forRun(
        WorkflowRun $run,
        array $relations = [],
        bool $lockForUpdate = false,
    ): ?WorkflowRun {
        $run->loadMissing('instance');

        if (! $run->instance instanceof WorkflowInstance || ! self::ownsRun($run->instance, $run)) {
            return null;
        }

        return self::forInstance($run->instance, $relations, $lockForUpdate);
    }

    /**
     * @param list<string> $relations
     * @return array{run: ?WorkflowRun, source: ?string}
     */
    public static function resolutionForRun(
        WorkflowRun $run,
        array $relations = [],
        bool $lockForUpdate = false,
    ): array {
        $run->loadMissing('instance');

        if (! $run->instance instanceof WorkflowInstance || ! self::ownsRun($run->instance, $run)) {
            return [
                'run' => null,
                'source' => null,
            ];
        }

        return self::resolutionForInstance($run->instance, $relations, $lockForUpdate);
    }

    public static function syncPointer(WorkflowInstance $instance, ?WorkflowRun $run): void
    {
        if ($run instanceof WorkflowRun && ! self::ownsRun($instance, $run)) {
            throw new LogicException('workflow_instance_current_run_mismatch');
        }

        $resolvedRunId = $run?->id;
        $resolvedRunCount = $run?->run_number ?? 0;
        $currentRunCount = (int) ($instance->run_count ?? 0);

        if ($instance->current_run_id === $resolvedRunId && $currentRunCount >= $resolvedRunCount) {
            self::attachResolvedRun($instance, $run);

            return;
        }

        self::refuseLiveRunDisplacement($instance, $resolvedRunId);

        $instance->forceFill([
            'current_run_id' => $resolvedRunId,
            'run_count' => max($currentRunCount, $resolvedRunCount),
        ])->save();

        self::attachResolvedRun($instance, $run);
    }

    /**
     * Resolve among runs that are not all stored yet, so a history import
     * can judge its effect before writing (#1361). Stored runs contribute
     * their WorkflowStarted claims; planned runs supply theirs.
     *
     * @internal
     *
     * @param EloquentCollection<int, WorkflowRun> $runs every run of one instance, stored or planned
     * @param array<string, list<string>> $plannedPredecessors planned run ID => predecessor IDs its WorkflowStarted events name, continue-as-new or child retry
     */
    public static function resolveAmong(EloquentCollection $runs, array $plannedPredecessors): ?WorkflowRun
    {
        $runIds = $runs->pluck('id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->values()
            ->all();
        $runIdLookup = array_fill_keys($runIds, true);
        $claims = [];

        if (count($runIds) >= 2) {
            $storedIds = array_values(array_diff($runIds, array_keys($plannedPredecessors)));
            ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
                ->whereIn('workflow_run_id', $storedIds)
                ->where('event_type', HistoryEventType::WorkflowStarted->value)
                ->orderBy('workflow_run_id')
                ->get(['workflow_run_id', 'payload'])
                ->each(static function (WorkflowHistoryEvent $event) use (&$claims, $runIdLookup): void {
                    foreach (self::predecessorSources($event) as $predecessorId => $source) {
                        if (isset($runIdLookup[$predecessorId])) {
                            $claims[$predecessorId][$event->workflow_run_id] = $source;
                        }
                    }
                });
            foreach ($plannedPredecessors as $runId => $predecessorIds) {
                foreach ($predecessorIds as $predecessorId) {
                    if (isset($runIdLookup[$predecessorId])) {
                        $claims[$predecessorId][$runId] = null;
                    }
                }
            }
        }

        /** @var WorkflowRun|null $resolved */
        $resolved = self::lineageTail($runs, $claims)['run'] ?? self::orderedRuns($runs)->first();

        return $resolved;
    }

    /**
     * @param list<string> $relations
     * @return array{run: ?WorkflowRun, source: ?string}
     */
    private static function resolveInstance(
        WorkflowInstance $instance,
        array $relations,
        string|true|null $lock,
    ): array {
        if ($lock !== null && self::instanceHasNoRuns($instance)) {
            self::attachResolvedRun($instance, null);

            return [
                'run' => null,
                'source' => null,
            ];
        }

        if (! $instance->relationLoaded('runs') && (int) $instance->run_count === 1) {
            // Confirm the one-run hint against the owned rows. Older data can
            // have a stale count, so multiple runs still need lineage resolution.
            $candidates = self::queryForInstance($instance, lock: $lock)->limit(2)->get();
            if ($candidates->count() === 1) {
                /** @var WorkflowRun $run */
                $run = $candidates->first();
                $run->loadMissing($relations);
                self::attachResolvedRun($instance, $run);

                return [
                    'run' => $run,
                    'source' => self::SOURCE_RUN_ORDER_FALLBACK,
                ];
            }
        }

        $lineage = self::lineageForInstance($instance, $lock);
        $run = $lineage === null
            ? null
            : self::findRunById($instance, $lineage['run']->id, $relations, $lock);
        $source = $run instanceof WorkflowRun ? ($lineage['source'] ?? null) : null;

        if (! $run instanceof WorkflowRun) {
            $run = $lock !== null
                ? self::queryForInstance($instance, $relations, $lock)->first()
                : self::loadedOrQueriedRun($instance, $relations);
            $source = $run instanceof WorkflowRun
                ? self::SOURCE_RUN_ORDER_FALLBACK
                : null;
        }

        self::attachResolvedRun($instance, $run);

        return [
            'run' => $run,
            'source' => $source,
        ];
    }

    /**
     * The pointer repair never moves away from a live run: that run would stay
     * open outside every current-run check (#1355). Callers hold the instance
     * and resolved its runs for update, so the pointed run cannot close meanwhile.
     */
    private static function refuseLiveRunDisplacement(WorkflowInstance $instance, ?string $resolvedRunId): void
    {
        $pointedRunId = $instance->current_run_id;

        if (! is_string($pointedRunId) || $pointedRunId === $resolvedRunId) {
            return;
        }

        /** @var WorkflowRun|null $pointed */
        $pointed = self::ownedRunsQuery($instance)
            ->whereKey($pointedRunId)
            ->first(['id', 'workflow_instance_id', 'namespace', 'status']);

        if ($pointed instanceof WorkflowRun && ! $pointed->status->isTerminal()) {
            throw new LogicException('workflow_instance_current_run_live');
        }
    }

    /**
     * @param list<string> $relations
     */
    private static function findRunById(
        WorkflowInstance $instance,
        string $runId,
        array $relations = [],
        string|true|null $lock = null,
    ): ?WorkflowRun {
        if ($lock === null && $instance->relationLoaded('runs')) {
            /** @var WorkflowRun|null $loaded */
            $loaded = $instance->runs->first(static fn (WorkflowRun $candidate): bool =>
                $candidate->id === $runId && self::ownsRun($instance, $candidate));

            $loaded?->loadMissing($relations);

            return $loaded;
        }

        $query = self::ownedRunsQuery($instance)
            ->whereKey($runId);

        if ($relations !== []) {
            $query->with($relations);
        }

        if ($lock !== null) {
            $query->lock($lock);
        }

        /** @var WorkflowRun|null $run */
        $run = $query->first();

        return $run;
    }

    /**
     * @param list<string> $relations
     */
    private static function loadedOrQueriedRun(WorkflowInstance $instance, array $relations): ?WorkflowRun
    {
        if ($instance->relationLoaded('runs')) {
            /** @var WorkflowRun|null $run */
            $run = self::orderedRuns(
                $instance->runs->filter(static fn (mixed $candidate): bool =>
                    $candidate instanceof WorkflowRun && self::ownsRun($instance, $candidate))
            )
                ->first();

            $run?->loadMissing($relations);

            return $run;
        }

        return self::queryForInstance($instance, $relations)->first();
    }

    private static function instanceHasNoRuns(WorkflowInstance $instance): bool
    {
        return ($instance->current_run_id ?? null) === null
            && (int) ($instance->run_count ?? 0) === 0;
    }

    private static function ownsRun(WorkflowInstance $instance, WorkflowRun $run): bool
    {
        return $run->workflow_instance_id === $instance->id && $run->namespace === $instance->namespace;
    }

    private static function attachResolvedRun(WorkflowInstance $instance, ?WorkflowRun $run): void
    {
        $instance->setRelation('currentRun', $run);

        if ($run instanceof WorkflowRun) {
            $run->setRelation('instance', $instance);
        }
    }

    /**
     * @return array{run: WorkflowRun, source: ?string}|null
     */
    private static function lineageForInstance(WorkflowInstance $instance, string|true|null $lock): ?array
    {
        $runs = self::instanceRunsForLineage($instance, $lock);

        if ($runs->count() < 2) {
            return null;
        }

        $runIds = $runs->pluck('id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->values()
            ->all();

        if ($runIds === []) {
            return null;
        }

        $runIdLookup = array_fill_keys($runIds, true);
        $claims = [];

        ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->whereIn('workflow_run_id', $runIds)
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->orderBy('workflow_run_id')
            ->get(['workflow_run_id', 'payload'])
            ->each(static function (WorkflowHistoryEvent $event) use (&$claims, $runIdLookup): void {
                foreach (self::predecessorSources($event) as $predecessorId => $source) {
                    if (isset($runIdLookup[$predecessorId])) {
                        $claims[$predecessorId][$event->workflow_run_id] = $source;
                    }
                }
            });

        return self::lineageTail($runs, $claims);
    }

    /**
     * @param EloquentCollection<int, WorkflowRun> $runs
     * @param array<string, array<string, string|null>> $claims predecessor ID => successor IDs and their sources
     * @return array{run: WorkflowRun, source: ?string}|null
     */
    private static function lineageTail(EloquentCollection $runs, array $claims): ?array
    {
        // Engine paths give a run at most one successor. When inconsistent
        // data names several, choose one explicitly rather than by row order:
        // a live run first, then the usual run order (#1359).
        $runsById = $runs->keyBy('id');
        $successors = [];
        $successorSources = [];
        foreach ($claims as $predecessorId => $candidates) {
            /** @var WorkflowRun|null $successor */
            $successor = $runsById->only(array_keys($candidates))
                ->sort(static fn (WorkflowRun $left, WorkflowRun $right): int => self::compareSuccessors($left, $right))
                ->first();
            if ($successor instanceof WorkflowRun) {
                $successors[$predecessorId] = $successor->id;
                $source = $candidates[$successor->id];
                if ($source === self::SOURCE_CONTINUE_AS_NEW_LINEAGE) {
                    // Keep the established source if both edge types lead to this run.
                    $successorSources[$successor->id] = $source;
                } else {
                    $successorSources[$successor->id] ??= $source;
                }
            }
        }

        if ($successors === []) {
            return null;
        }

        $tailIds = array_values(array_diff(array_values($successors), array_keys($successors)));

        if ($tailIds === []) {
            return null;
        }

        $tailLookup = array_fill_keys($tailIds, true);
        $tailRuns = $runs
            ->filter(static fn (WorkflowRun $candidate): bool => isset($tailLookup[$candidate->id]))
            ->values();

        /** @var WorkflowRun|null $resolved */
        $resolved = self::orderedRuns($tailRuns)->first();

        return $resolved instanceof WorkflowRun ? [
            'run' => $resolved,
            'source' => $successorSources[$resolved->id] ?? null,
        ] : null;
    }

    /**
     * @return EloquentCollection<int, WorkflowRun>
     */
    private static function instanceRunsForLineage(
        WorkflowInstance $instance,
        string|true|null $lock,
    ): EloquentCollection {
        if ($lock === null && $instance->relationLoaded('runs')) {
            /** @var EloquentCollection<int, WorkflowRun> $runs */
            $runs = $instance->runs
                ->filter(static fn (mixed $candidate): bool =>
                    $candidate instanceof WorkflowRun && self::ownsRun($instance, $candidate))
                ->values();

            return $runs;
        }

        /** @var EloquentCollection<int, WorkflowRun> $runs */
        $runs = self::ownedRunsQuery($instance)
            ->select(['id', 'workflow_instance_id', 'namespace', 'run_number', 'status', 'started_at', 'created_at'])
            ->when($lock !== null, static fn ($query) => $query->lock($lock))
            ->get();

        return $runs;
    }

    /**
     * The runs a WorkflowStarted event succeeds: its continue-as-new or
     * redrive predecessor, and the failed run a child retry replaces. A
     * retry names its predecessor only through retry_of_child_workflow_run_id,
     * so without it a child that continued as new before failing resolves
     * to the failed run instead of its live retry.
     *
     * @return array<string, string> predecessor ID => source
     */
    private static function predecessorSources(WorkflowHistoryEvent $event): array
    {
        if (! is_array($event->payload)) {
            return [];
        }

        $sources = [];
        foreach ([
            'continued_from_run_id' => self::SOURCE_CONTINUE_AS_NEW_LINEAGE,
            'retry_of_child_workflow_run_id' => self::SOURCE_CHILD_RETRY_LINEAGE,
        ] as $field => $source) {
            $runId = $event->payload[$field] ?? null;
            if (is_string($runId) && $runId !== '') {
                $sources[$runId] ??= $source;
            }
        }

        return $sources;
    }

    /**
     * @param EloquentCollection<int, WorkflowRun> $runs
     * @return EloquentCollection<int, WorkflowRun>
     */
    private static function orderedRuns(EloquentCollection $runs): EloquentCollection
    {
        return $runs->sort(static fn (WorkflowRun $left, WorkflowRun $right): int => self::compareRuns($left, $right));
    }

    private static function compareSuccessors(WorkflowRun $left, WorkflowRun $right): int
    {
        $leftLive = ! $left->status->isTerminal();
        $rightLive = ! $right->status->isTerminal();

        return $leftLive === $rightLive ? self::compareRuns($left, $right) : ($leftLive ? -1 : 1);
    }

    private static function compareRuns(WorkflowRun $left, WorkflowRun $right): int
    {
        if ($left->run_number !== $right->run_number) {
            return $right->run_number <=> $left->run_number;
        }

        $leftStartedAt = $left->started_at?->getTimestampMs()
            ?? $left->created_at?->getTimestampMs()
            ?? 0;
        $rightStartedAt = $right->started_at?->getTimestampMs()
            ?? $right->created_at?->getTimestampMs()
            ?? 0;

        if ($leftStartedAt !== $rightStartedAt) {
            return $rightStartedAt <=> $leftStartedAt;
        }

        $leftCreatedAt = $left->created_at?->getTimestampMs() ?? 0;
        $rightCreatedAt = $right->created_at?->getTimestampMs() ?? 0;

        if ($leftCreatedAt !== $rightCreatedAt) {
            return $rightCreatedAt <=> $leftCreatedAt;
        }

        return $right->id <=> $left->id;
    }

    /**
     * @param list<string> $relations
     */
    private static function queryForInstance(
        WorkflowInstance $instance,
        array $relations = [],
        string|true|null $lock = null,
    ) {
        $query = self::ownedRunsQuery($instance)
            ->orderByDesc('run_number')
            ->orderByDesc('started_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($relations !== []) {
            $query->with($relations);
        }

        if ($lock !== null) {
            $query->lock($lock);
        }

        return $query;
    }

    /**
     * @return Builder<Model>
     */
    private static function ownedRunsQuery(WorkflowInstance $instance): Builder
    {
        return NamespaceIdentity::constrain(
            ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->where('workflow_instance_id', $instance->id),
            $instance->namespace,
        );
    }
}
