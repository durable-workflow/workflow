<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Workflow\V2\Contracts\HistoryProjectionMaintenanceRole;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTimelineEntry;

final class RunTimelineProjector
{
    /**
     * @param iterable<array<string, mixed>>|null $entries
     * @return list<WorkflowTimelineEntry>
     */
    public static function project(WorkflowRun $run, ?iterable $entries = null, bool $collectRows = true): array
    {
        $entryModel = self::entryModel();
        $seen = [];
        $projected = [];

        // A completed long run can already have thousands of projected signal
        // rows. Load only the existing rows for this page, and let callers that
        // only need the durable side effect avoid retaining every saved model.
        foreach (self::pages($entries ?? HistoryTimeline::iterateFromHistory($run)) as $page) {
            $projectionIds = [];

            foreach ($page as $entry) {
                $historyEventId = self::stringValue($entry['id'] ?? null);

                if ($historyEventId !== null) {
                    $projectionIds[] = self::projectionId($run->id, $historyEventId);
                }
            }

            $existing = $entryModel::query()
                ->where('workflow_run_id', $run->id)
                ->whereIn('id', $projectionIds)
                ->get()
                ->keyBy('id');
            $written = [];

            foreach ($page as $entry) {
                $historyEventId = self::stringValue($entry['id'] ?? null);

                if ($historyEventId === null) {
                    continue;
                }

                $projectionId = self::projectionId($run->id, $historyEventId);
                $seen[] = $projectionId;
                $row = self::upsertEntry(
                    $run,
                    $entryModel,
                    $projectionId,
                    $historyEventId,
                    $entry,
                    $existing->get($projectionId),
                    knownMissing: $entryModel === WorkflowTimelineEntry::class
                        && ! $existing->has($projectionId) && ! isset($written[$projectionId]),
                );
                // A duplicate input must use a fresh lookup after the first
                // write, preserving hooks and each returned model's own state.
                $written[$projectionId] = true;

                if ($collectRows) {
                    $projected[] = $row;
                }
            }

            unset($existing, $page);
        }

        // Active histories only append. A repair pass can start with an older
        // loaded history and finish after another process projects new events.
        // Pruning from that older snapshot would delete the newer rows. The
        // terminal projection reconciles stale rows once history stops growing.
        if ($run->status->isTerminal()) {
            self::historyProjectionMaintenanceRole()
                ->pruneStaleProjectionRowsForRun($entryModel, $run->id, $seen);
        }

        $run->unsetRelation('timelineEntries');

        return $projected;
    }

    /**
     * Incrementally project a single history event whose payload contains its
     * timeline metadata. Unlike project(), this does not prune or inspect any
     * other event in the run.
     */
    public static function projectChildResolutionEvent(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
    ): WorkflowTimelineEntry {
        if ($event->workflow_run_id !== $run->id) {
            throw new \LogicException('Timeline event must belong to the projected workflow run.');
        }

        $historyEventId = (string) $event->id;
        $entry = HistoryTimeline::fromChildResolutionEvent($event);
        $row = self::upsertEntry(
            $run,
            self::entryModel(),
            self::projectionId($run->id, $historyEventId),
            $historyEventId,
            $entry,
        );

        $run->unsetRelation('timelineEntries');

        return $row;
    }

    public static function hasProjectedSequence(WorkflowRun $run, int $sequence): bool
    {
        $entryModel = self::entryModel();

        return $entryModel::query()
            ->where('workflow_run_id', $run->id)
            ->where('sequence', $sequence)
            ->exists();
    }

    public static function projectSignalReceivedEvent(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
    ): WorkflowTimelineEntry {
        if ($event->workflow_run_id !== $run->id) {
            throw new \LogicException('Timeline event must belong to the projected workflow run.');
        }

        $historyEventId = (string) $event->id;
        $row = self::upsertEntry(
            $run,
            self::entryModel(),
            self::projectionId($run->id, $historyEventId),
            $historyEventId,
            HistoryTimeline::fromSignalReceivedEvent($event, RunPayloadProtection::version($run)),
        );

        $run->unsetRelation('timelineEntries');

        return $row;
    }

    /**
     * Refresh a terminal event after its worker command snapshot changes,
     * without loading or pruning the rest of a completed run's timeline.
     */
    public static function projectWorkerTerminalEvent(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
    ): WorkflowTimelineEntry {
        return self::projectHistoryPoint(
            $run,
            $event,
            HistoryTimeline::fromWorkerTerminalEvent($event, RunPayloadProtection::version($run)),
        );
    }

    public static function projectActivityOutcomeRejection(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
    ): WorkflowTimelineEntry {
        return self::projectHistoryPoint($run, $event, HistoryTimeline::fromActivityOutcomeRejection($event));
    }

    /**
     * @return array{source: string, timeline: list<array<string, mixed>>, total_count: int}
     */
    public static function snapshotForRun(WorkflowRun $run, ?int $limit = null): array
    {
        if ($limit !== null) {
            return self::projectedWindow($run, max(1, $limit));
        }

        $projected = self::projectedRows($run);
        $canonicalTimeline = HistoryTimeline::fromHistory($run);

        if ($projected->isEmpty() && $canonicalTimeline === []) {
            return [
                'source' => 'workflow_run_timeline_entries',
                'timeline' => [],
                'total_count' => 0,
            ];
        }

        if ($projected->isNotEmpty() && self::projectionMatchesHistory($projected, $canonicalTimeline)) {
            $timeline = $projected
                ->map(static fn (WorkflowTimelineEntry $entry): array => $entry->toTimelinePayload())
                ->values()
                ->all();

            return [
                'source' => 'workflow_run_timeline_entries',
                'timeline' => $timeline,
                'total_count' => count($timeline),
            ];
        }

        $reprojected = self::project($run, $canonicalTimeline);
        $timeline = collect($reprojected)
            ->map(static fn (WorkflowTimelineEntry $entry): array => $entry->toTimelinePayload())
            ->values()
            ->all();

        return [
            'source' => 'workflow_run_timeline_entries_rebuilt',
            'timeline' => $timeline,
            'total_count' => count($timeline),
        ];
    }

    /**
     * @return array{
     *     has_projection: bool,
     *     has_canonical: bool,
     *     missing: bool,
     *     stale: bool
     * }
     */
    public static function driftStatusForRun(WorkflowRun $run): array
    {
        $projected = self::projectedRows($run);
        $canonicalTimeline = HistoryTimeline::fromHistory($run);
        $hasProjection = $projected->isNotEmpty();
        $hasCanonical = $canonicalTimeline !== [];

        return [
            'has_projection' => $hasProjection,
            'has_canonical' => $hasCanonical,
            'missing' => $hasCanonical && ! $hasProjection,
            'stale' => $hasProjection && ! self::projectionMatchesHistory($projected, $canonicalTimeline),
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function projectHistoryPoint(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
        array $entry,
    ): WorkflowTimelineEntry {
        if ($event->workflow_run_id !== $run->id) {
            throw new \LogicException('Timeline event must belong to the projected workflow run.');
        }

        $historyEventId = (string) $event->id;
        $row = self::upsertEntry(
            $run,
            self::entryModel(),
            self::projectionId($run->id, $historyEventId),
            $historyEventId,
            $entry,
        );

        $run->unsetRelation('timelineEntries');

        return $row;
    }

    /**
     * @param class-string<WorkflowTimelineEntry> $entryModel
     * @param array<string, mixed> $entry
     */
    private static function upsertEntry(
        WorkflowRun $run,
        string $entryModel,
        string $projectionId,
        string $historyEventId,
        array $entry,
        ?WorkflowTimelineEntry $existing = null,
        bool $knownMissing = false,
    ): WorkflowTimelineEntry {
        $values = [
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'history_event_id' => $historyEventId,
            'sequence' => self::intValue($entry['sequence'] ?? null) ?? 0,
            'type' => self::stringValue($entry['type'] ?? null) ?? 'Unknown',
            'kind' => self::stringValue($entry['kind'] ?? null) ?? 'workflow',
            'entry_kind' => self::stringValue($entry['entry_kind'] ?? null) ?? 'point',
            'source_kind' => self::stringValue($entry['source_kind'] ?? null),
            'source_id' => self::stringValue($entry['source_id'] ?? null),
            'summary' => self::stringValue($entry['summary'] ?? null),
            'recorded_at' => self::timestamp($entry['recorded_at'] ?? null),
            'command_id' => self::stringValue($entry['command_id'] ?? null),
            'command_sequence' => self::intValue($entry['command_sequence'] ?? null),
            'task_id' => self::stringValue($entry['task_id'] ?? null),
            'activity_execution_id' => self::stringValue($entry['activity_execution_id'] ?? null),
            'timer_id' => self::stringValue($entry['timer_id'] ?? null),
            'failure_id' => self::stringValue($entry['failure_id'] ?? null),
            'payload' => self::normalizedPayload($entry),
        ];

        // MySQL normalizes JSON object key order on write. Filling the same
        // payload again can therefore make Eloquent issue an UPDATE for every
        // old timeline row even though its decoded value has not changed.
        if ($existing instanceof WorkflowTimelineEntry) {
            $storedPayload = $existing->payload;
            if ($storedPayload === $values['payload']
                || self::canonicalizeValue($storedPayload) === self::canonicalizeValue($values['payload'])) {
                unset($values['payload']);
            }
        }

        // PostgreSQL can omit trailing fractional zeroes when returning a
        // timestamp. Compare the UTC instant before filling the existing row.
        if (
            $existing instanceof WorkflowTimelineEntry
            && self::sameTimestamp($existing->recorded_at, $values['recorded_at'])
        ) {
            unset($values['recorded_at']);
        }

        /** @var WorkflowTimelineEntry $row */
        $key = [
            'id' => $projectionId,
        ];
        $row = IdempotentProjectionUpsert::upsert($entryModel, $key, $values, $existing, $knownMissing);

        return $row;
    }

    private static function historyProjectionMaintenanceRole(): HistoryProjectionMaintenanceRole
    {
        /** @var HistoryProjectionMaintenanceRole $role */
        $role = App::make(HistoryProjectionMaintenanceRole::class);

        return $role;
    }

    /**
     * @param iterable<array<string, mixed>> $entries
     * @return \Generator<int, list<array<string, mixed>>>
     */
    private static function pages(iterable $entries): \Generator
    {
        $page = [];

        foreach ($entries as $entry) {
            $page[] = $entry;

            if (count($page) === 100) {
                yield $page;
                $page = [];
            }
        }

        if ($page !== []) {
            yield $page;
        }
    }

    /**
     * @return array{source: string, timeline: list<array<string, mixed>>, total_count: int}
     */
    private static function projectedWindow(WorkflowRun $run, int $limit): array
    {
        $entryModel = self::entryModel();
        $baseQuery = $entryModel::query()
            ->where('workflow_run_id', $run->id);
        $total = (int) (clone $baseQuery)->count();

        if ($total === 0) {
            $canonicalTimeline = HistoryTimeline::fromHistory($run);

            if ($canonicalTimeline !== []) {
                $reprojected = self::project($run, $canonicalTimeline);

                return self::boundedTimelinePayload(
                    collect($reprojected)
                        ->map(static fn (WorkflowTimelineEntry $entry): array => $entry->toTimelinePayload())
                        ->values()
                        ->all(),
                    $limit,
                    'workflow_run_timeline_entries_rebuilt_window',
                );
            }

            return [
                'source' => 'workflow_run_timeline_entries_window',
                'timeline' => [],
                'total_count' => 0,
            ];
        }

        /** @var EloquentCollection<int, WorkflowTimelineEntry> $entries */
        $entries = $baseQuery
            ->orderByDesc('sequence')
            ->orderByDesc('history_event_id')
            ->limit($limit)
            ->get();
        $protectionVersion = RunPayloadProtection::version($run);

        return [
            'source' => 'workflow_run_timeline_entries_window',
            'timeline' => $entries
                ->reverse()
                ->map(static function (WorkflowTimelineEntry $entry) use ($protectionVersion): array {
                    $payload = $entry->toTimelinePayload();
                    $protected = RunPayloadProtection::operatorPreview(
                        RunPayloadProtection::commandInputVersion(
                            $protectionVersion,
                            self::stringValue($payload['command']['type'] ?? $payload['command_type'] ?? null),
                        ),
                        $payload['command']['payload'] ?? null,
                    );
                    if ($protected !== null) {
                        $payload['command']['payload'] = $protected;
                    }

                    return $payload;
                })
                ->values()
                ->all(),
            'total_count' => $total,
        ];
    }

    /**
     * @param list<array<string, mixed>> $timeline
     * @return array{source: string, timeline: list<array<string, mixed>>, total_count: int}
     */
    private static function boundedTimelinePayload(array $timeline, int $limit, string $source): array
    {
        return [
            'source' => $source,
            'timeline' => array_values(array_slice($timeline, -$limit)),
            'total_count' => count($timeline),
        ];
    }

    /**
     * @return class-string<WorkflowTimelineEntry>
     */
    private static function entryModel(): string
    {
        /** @var class-string<WorkflowTimelineEntry> $model */
        $model = config('workflows.v2.run_timeline_entry_model', WorkflowTimelineEntry::class);

        return $model;
    }

    /**
     * @return EloquentCollection<int, WorkflowTimelineEntry>
     */
    private static function projectedRows(WorkflowRun $run): EloquentCollection
    {
        if ($run->relationLoaded('timelineEntries')) {
            /** @var EloquentCollection<int, WorkflowTimelineEntry> $entries */
            $entries = $run->timelineEntries;

            return $entries;
        }

        $entryModel = self::entryModel();

        /** @var EloquentCollection<int, WorkflowTimelineEntry> $entries */
        $entries = $entryModel::query()
            ->where('workflow_run_id', $run->id)
            ->orderBy('sequence')
            ->orderBy('history_event_id')
            ->get();

        return $entries;
    }

    /**
     * @param EloquentCollection<int, WorkflowTimelineEntry> $entries
     * @param list<array<string, mixed>> $canonical
     */
    private static function projectionMatchesHistory(EloquentCollection $entries, array $canonical): bool
    {
        return self::canonicalEntries(
            $entries
                ->map(static fn (WorkflowTimelineEntry $entry): array => $entry->toTimelinePayload())
                ->values()
                ->all()
        ) === self::canonicalEntries($canonical);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function canonicalEntries(array $entries): array
    {
        return array_map(
            static fn (array $entry): array => self::canonicalizeValue(self::normalizedPayload($entry)),
            $entries,
        );
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function normalizedPayload(array $entry): array
    {
        return array_map(static fn (mixed $value): mixed => self::normalizeValue($value), $entry);
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof CarbonInterface) {
            return $value->toJSON();
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $nested): mixed => self::normalizeValue($nested), $value);
        }

        return $value;
    }

    private static function canonicalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $nested): mixed => self::canonicalizeValue($nested), $value);
        }

        ksort($value);

        foreach ($value as $key => $nested) {
            $value[$key] = self::canonicalizeValue($nested);
        }

        return $value;
    }

    private static function projectionId(string $runId, string $historyEventId): string
    {
        return hash('sha256', $runId . '|' . $historyEventId);
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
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

    private static function sameTimestamp(mixed $stored, ?CarbonInterface $projected): bool
    {
        if ($stored === null || $projected === null) {
            return $stored === $projected;
        }

        return $stored instanceof CarbonInterface
            && UtcScheduleTimestamp::databaseValue($stored) === UtcScheduleTimestamp::databaseValue($projected);
    }
}
