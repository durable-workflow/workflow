<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Query\Builder;
use LogicException;
use stdClass;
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

    public const TRACKING_COLUMN = 'workflow_task_turn_tracking';

    public static function tracking(WorkflowRun $run): bool
    {
        return array_key_exists(self::TRACKING_COLUMN, $run->getAttributes())
            && (bool) $run->getAttribute(self::TRACKING_COLUMN);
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

    public static function prune(WorkflowRun $run): void
    {
        if (self::tracking($run)) {
            $run->getConnection()
                ->table(self::TABLE)->where('workflow_run_id', $run->id)->delete();
        }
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
