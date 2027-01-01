<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Workflow\V2\Models\WorkflowRun;

/**
 * Compares the rows that Waterline's run detail reads with the history of each run. This reads every history, so it
 * belongs in a command, never in a web request (waterline#424).
 */
final class SelectedRunProjectionDrift
{
    /**
     * @param list<string> $runIds
     * @return list<string>
     */
    public static function waitRunIdsNeedingRebuild(
        array $runIds = [],
        ?string $instanceId = null,
        ?string $namespace = null
    ): array {
        return self::runIdsNeedingRebuild([
            'summary',
            'waits',
            'historyEvents',
            'commands',
            'updates.command.run',
            'updates.failure',
            'tasks',
            'activityExecutions.attempts',
            'timers',
            'failures',
            'childLinks.childRun.summary',
            'childLinks.childRun.instance',
            'childLinks.childRun.failures',
            'childLinks.childRun.historyEvents',
        ], SelectedRunSnapshot::waitDriftStatus(...), $runIds, $instanceId, $namespace);
    }

    /**
     * @param list<string> $runIds
     * @return list<string>
     */
    public static function timelineRunIdsNeedingRebuild(
        array $runIds = [],
        ?string $instanceId = null,
        ?string $namespace = null
    ): array {
        return self::runIdsNeedingRebuild([
            'timelineEntries',
            'historyEvents',
            'commands',
            'tasks',
            'activityExecutions',
            'timers',
            'failures',
        ], SelectedRunSnapshot::timelineDriftStatus(...), $runIds, $instanceId, $namespace);
    }

    /**
     * @param list<string> $runIds
     * @return list<string>
     */
    public static function timerRunIdsNeedingRebuild(
        array $runIds = [],
        ?string $instanceId = null,
        ?string $namespace = null
    ): array {
        return self::runIdsNeedingRebuild(
            ['timerEntries', 'timers', 'historyEvents'],
            SelectedRunSnapshot::timerDriftStatus(...),
            $runIds,
            $instanceId,
            $namespace,
        );
    }

    /**
     * @param list<string> $runIds
     * @return list<string>
     */
    public static function lineageRunIdsNeedingRebuild(
        array $runIds = [],
        ?string $instanceId = null,
        ?string $namespace = null
    ): array {
        return self::runIdsNeedingRebuild([
            'lineageEntries',
            'historyEvents',
            'parentLinks.parentRun.summary',
            'childLinks.childRun.summary',
            'childLinks.childRun.instance.currentRun.summary',
            'childLinks.childRun.failures',
            'instance.runs.summary',
        ], SelectedRunSnapshot::lineageDriftStatus(...), $runIds, $instanceId, $namespace);
    }

    /**
     * @param list<string> $relations everything that $driftStatus reads, so that no run needs a query of its own
     * @param callable(WorkflowRun): array{missing: bool, stale: bool, ...} $driftStatus
     * @param list<string> $runIds
     * @return list<string>
     */
    private static function runIdsNeedingRebuild(
        array $relations,
        callable $driftStatus,
        array $runIds,
        ?string $instanceId,
        ?string $namespace,
    ): array {
        /** @var class-string<WorkflowRun> $runModel */
        $runModel = config('workflows.v2.run_model', WorkflowRun::class);
        $query = $runModel::query()->with($relations);

        if ($runIds !== []) {
            $query->whereKey($runIds);
        }

        if ($instanceId !== null) {
            $query->where('workflow_instance_id', $instanceId);
        }

        if ($namespace !== null && trim($namespace) !== '') {
            $query->where((new $runModel())->getTable() . '.namespace', trim($namespace));
        }

        $needed = [];
        $query->chunkById(100, static function ($runs) use (&$needed, $driftStatus): void {
            foreach ($runs as $run) {
                $status = $driftStatus($run);

                if ($status['missing'] || $status['stale']) {
                    $needed[] = $run->id;
                }
            }
        }, 'id');

        return $needed;
    }
}
