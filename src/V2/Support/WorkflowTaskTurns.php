<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Query\Builder;
use LogicException;
use stdClass;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

/**
 * The turn ledger belongs to the run. The physical task binding exists only
 * to fence writers and stay stable across a replacement. Callers own the run
 * and task locks, and commit turn changes with their claim or completion.
 *
 * @internal
 */
final class WorkflowTaskTurns
{
    public const TABLE = 'workflow_task_turns';

    public const INPUTS_TABLE = 'workflow_task_turn_inputs';

    public const TRACKING_COLUMN = 'workflow_task_turn_tracking';

    public static function tracking(WorkflowRun $run): bool
    {
        return array_key_exists(self::TRACKING_COLUMN, $run->getAttributes())
            && (bool) $run->getAttribute(self::TRACKING_COLUMN);
    }

    public static function requiresImportedReplay(WorkflowRun $run): bool
    {
        return self::tracking($run) && $run->import_source === EmbeddedV2ImportContract::IMPORT_SOURCE;
    }

    public static function canRestoreClosedTurns(WorkflowRun $run): bool
    {
        $schema = $run->getConnection()
            ->getSchemaBuilder();
        if (! $schema->hasColumn($run->getTable(), self::TRACKING_COLUMN) || ! $schema->hasTable(self::INPUTS_TABLE)) {
            return false;
        }

        foreach ($schema->getColumns(self::TABLE) as $column) {
            if ($column['name'] === 'writing_task_id') {
                return $column['nullable'];
            }
        }

        return false;
    }

    /**
     * @return array{turn_sequence: int, history_start_sequence: int, history_end_sequence: null}|null
     */
    public static function claim(WorkflowRun $run, WorkflowTask $task): ?array
    {
        $query = self::forWriter($run, $task);
        // A claim can have an older consistent-read snapshot on MySQL even
        // after locking the run. Read the committed ledger through the writer.
        $latest = $query->orderByDesc('turn_sequence')
            ->lockForUpdate()
            ->first();
        if ($latest !== null && $latest->history_end_sequence === null) {
            return $latest->writing_task_id === $task->id ? self::openRecord($latest) : null;
        }

        $turn = [
            'turn_sequence' => (int) ($latest->turn_sequence ?? 0) + 1,
            'history_start_sequence' => (int) ($run->last_history_sequence ?? 0),
            'history_end_sequence' => null,
        ];
        $row = [
            'workflow_run_id' => $run->id,
            'writing_task_id' => $task->id,
            ...$turn,
        ];
        $run->getConnection()
            ->table(self::TABLE)->insert($row);

        return $turn;
    }

    public static function advance(WorkflowRun $run, WorkflowTask $task): void
    {
        if (! self::tracking($run)) {
            return;
        }

        $end = (int) ($run->last_history_sequence ?? 0);
        $advanced = self::openTurnForWriter($run, $task)
            ->where('history_start_sequence', '<=', $end)
            ->update([
                'history_end_sequence' => $end,
            ]);
        if ($advanced !== 1) {
            throw new LogicException('Only the writer of the open workflow task turn can advance it.');
        }
    }

    public static function replace(WorkflowRun $run, WorkflowTask $task, WorkflowTask $replacement): void
    {
        if (! self::tracking($run)) {
            return;
        }

        self::forWriter($run, $replacement);
        $updated = self::openTurnForWriter($run, $task)->update([
            'writing_task_id' => $replacement->id,
        ]);
        if ($updated !== 1) {
            throw new LogicException('Only the writer of the open workflow task turn can transfer it.');
        }
    }

    public static function recordApplication(WorkflowRun $run, ?WorkflowTask $task, WorkflowHistoryEvent $event): void
    {
        if ($task === null || $event->workflow_task_id !== $task->id) {
            throw new LogicException('A tracked input application requires its owning workflow task.');
        }

        self::storeApplication($run, $task, $event, allowPreviouslyApplied: false);
    }

    public static function recordOutcomeApplication(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowHistoryEvent $outcome,
    ): void {
        self::storeApplication($run, $task, $outcome, allowPreviouslyApplied: true);
    }

    public static function prune(WorkflowRun $run): void
    {
        if (self::tracking($run)) {
            $run->getConnection()
                ->table(self::INPUTS_TABLE)->where('workflow_run_id', $run->id)->delete();
            $run->getConnection()
                ->table(self::TABLE)->where('workflow_run_id', $run->id)->delete();
        }
    }

    /**
     * Read while holding the run lock so the turn projection and history share a cutoff.
     *
     * @return array{
     *     workflow_task_turns: list<array{turn_sequence: int, history_start_sequence: int, history_end_sequence: int|null}>,
     *     workflow_task_turn_inputs: list<array{history_sequence: int, turn_sequence: int}>,
     *     workflow_task_open_turn?: array{turn_sequence: int, workflow_task_id: string, staged_patch_states: stdClass}
     * }
     */
    public static function exportProjection(WorkflowRun $run): array
    {
        $connection = $run->getConnection();
        $rows = $connection->table(self::TABLE)
            ->where('workflow_run_id', $run->id)
            ->orderBy('turn_sequence')
            ->get(['turn_sequence', 'history_start_sequence', 'history_end_sequence', 'writing_task_id']);
        $projection = [
            'workflow_task_turns' => [],
            'workflow_task_turn_inputs' => [],
        ];
        foreach ($rows as $row) {
            if (isset($projection['workflow_task_open_turn'])) {
                throw new LogicException('Only the last recorded workflow task turn may be open.');
            }
            $sequence = (int) $row->turn_sequence;
            $projection['workflow_task_turns'][] = [
                'turn_sequence' => $sequence,
                'history_start_sequence' => (int) $row->history_start_sequence,
                'history_end_sequence' => $row->history_end_sequence === null ? null : (int) $row->history_end_sequence,
            ];
            if ($row->history_end_sequence === null) {
                $projection['workflow_task_open_turn'] = [
                    'turn_sequence' => $sequence,
                    'workflow_task_id' => (string) $row->writing_task_id,
                    'staged_patch_states' => new stdClass(),
                ];
            }
        }

        $projection['workflow_task_turn_inputs'] = $connection->table(self::INPUTS_TABLE)
            ->where('workflow_run_id', $run->id)
            ->orderBy('history_sequence')
            ->get(['history_sequence', 'turn_sequence'])
            ->map(static fn (stdClass $row): array => [
                'history_sequence' => (int) $row->history_sequence,
                'turn_sequence' => (int) $row->turn_sequence,
            ])->all();

        return $projection;
    }

    private static function storeApplication(
        WorkflowRun $run,
        WorkflowTask $task,
        WorkflowHistoryEvent $event,
        bool $allowPreviouslyApplied,
    ): void {
        $connection = $run->getConnection();
        if ($event->workflow_run_id !== $run->id || $event->getConnection() !== $connection) {
            throw new LogicException('A tracked input application requires history for its owning run.');
        }

        $turn = self::openTurnForWriter($run, $task)->lockForUpdate()->value('turn_sequence');
        if ($turn === null) {
            throw new LogicException('Only the writer of the open workflow task turn can apply a tracked input.');
        }

        $historySequence = (int) $event->sequence;
        $inputs = $connection->table(self::INPUTS_TABLE);
        // Cold replay may walk through an outcome whose first application
        // already belongs to an earlier turn.
        if ($allowPreviouslyApplied && (clone $inputs)->where('workflow_run_id', $run->id)
            ->where('history_sequence', $historySequence)
            ->lockForUpdate()
            ->first() !== null) {
            return;
        }

        HistoryTransactionMeter::current()?->chargeRows(1);
        $inputs->insert([
            'workflow_run_id' => $run->id,
            'history_sequence' => $historySequence,
            'turn_sequence' => (int) $turn,
        ]);
    }

    private static function openTurnForWriter(WorkflowRun $run, WorkflowTask $task): Builder
    {
        return self::forWriter($run, $task)
            ->whereNull('history_end_sequence')
            ->where('writing_task_id', $task->id);
    }

    private static function forWriter(WorkflowRun $run, WorkflowTask $task): Builder
    {
        $connection = $run->getConnection();
        if ($connection !== $task->getConnection() || $connection->transactionLevel() === 0
            || $task->workflow_run_id !== $run->id) {
            throw new LogicException('Workflow task turn writes require the owning run and task transaction.');
        }

        return $connection->table(self::TABLE)->where('workflow_run_id', $run->id);
    }

    /**
     * @return array{turn_sequence: int, history_start_sequence: int, history_end_sequence: null}
     */
    private static function openRecord(stdClass $row): array
    {
        return [
            'turn_sequence' => (int) $row->turn_sequence,
            'history_start_sequence' => (int) $row->history_start_sequence,
            'history_end_sequence' => null,
        ];
    }
}
