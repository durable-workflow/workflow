<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Workflow\V2\Compensation\Persistence\ScopeStorage;
use Workflow\V2\Enums\CancellationPolicy;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowChildCall;
use Workflow\V2\Models\WorkflowChildProjectionRepair;
use Workflow\V2\Models\WorkflowChildSupervision;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowMemo;
use Workflow\V2\Models\WorkflowMessage;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunLineageEntry;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowRunTimerEntry;
use Workflow\V2\Models\WorkflowRunWait;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimelineEntry;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;

/**
 * Deletes retained run detail rows after a host has exported or expired a
 * terminal run.
 *
 * @api Stable class surface consumed by the standalone workflow-server.
 *      The public static method signatures on this class are covered by
 *      the workflow package's semver guarantee. See docs/api-stability.md.
 */
final class WorkflowRunRetentionCleanup
{
    /**
     * @return array{
     *     activity_attempts_deleted: int,
     *     activity_executions_deleted: int,
     *     child_calls_deleted: int,
     *     child_projection_repairs_deleted: int,
     *     commands_deleted: int,
     *     failures_deleted: int,
     *     history_events_deleted: int,
     *     links_deleted: int,
     *     memos_deleted: int,
     *     messages_deleted: int,
     *     run_deleted: int,
     *     run_lineage_entries_deleted: int,
     *     run_summary_deleted: int,
     *     run_timer_entries_deleted: int,
     *     run_waits_deleted: int,
     *     search_attributes_deleted: int,
     *     signals_deleted: int,
     *     tasks_deleted: int,
     *     timers_deleted: int,
     *     timeline_entries_deleted: int,
     *     updates_deleted: int
     * }
     */
    public static function pruneRun(WorkflowRun|string $run): array
    {
        $runId = $run instanceof WorkflowRun ? (string) $run->getKey() : $run;

        $runConnection = ConfiguredV2Models::query('run_model', WorkflowRun::class)
            ->getModel()
            ->getConnection();

        return SqliteTransaction::run(static function () use ($runId): array {
            /** @var WorkflowRun $lockedRun */
            $lockedRun = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->whereKey($runId)
                ->lockForUpdate()
                ->firstOrFail();

            self::assertPrunable($lockedRun);

            ActivityEffectWriter::retireResolvedReceipts($lockedRun);
            $report = self::emptyReport();

            $report['activity_attempts_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('activity_attempt_model', ActivityAttempt::class),
                $runId,
            );
            $report['updates_deleted'] = self::deleteByAnyRunReference(
                ConfiguredV2Models::query('update_model', WorkflowUpdate::class),
                $lockedRun,
            );
            $report['signals_deleted'] = self::deleteByAnyRunReference(
                ConfiguredV2Models::query('signal_model', WorkflowSignal::class),
                $lockedRun,
            );
            $report['messages_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('message_model', WorkflowMessage::class),
                $runId,
            );
            $report['child_calls_deleted'] = self::deleteByColumn(
                ConfiguredV2Models::query('child_call_model', WorkflowChildCall::class),
                'parent_workflow_run_id',
                $runId,
            );
            // A supervised child's row belongs to the run that applies its
            // policy; it outlives the earlier run that started the child.
            $report['links_deleted'] = self::deleteLinks($runId) + self::deleteByColumn(
                ConfiguredV2Models::query('child_supervision_model', WorkflowChildSupervision::class),
                'supervising_workflow_run_id',
                $runId,
            );
            $report['activity_executions_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('activity_execution_model', ActivityExecution::class),
                $runId,
            );
            $report['commands_deleted'] = self::deleteByAnyRunReference(
                ConfiguredV2Models::query('command_model', WorkflowCommand::class),
                $lockedRun,
            );
            $report['failures_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('failure_model', WorkflowFailure::class),
                $runId,
            );
            $report['child_projection_repairs_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('child_projection_repair_model', WorkflowChildProjectionRepair::class),
                $runId,
            );
            $report['run_waits_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('run_wait_model', WorkflowRunWait::class),
                $runId,
            );
            $report['timeline_entries_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('run_timeline_entry_model', WorkflowTimelineEntry::class),
                $runId,
            );
            $report['run_timer_entries_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('run_timer_entry_model', WorkflowRunTimerEntry::class),
                $runId,
            );
            $report['run_lineage_entries_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('run_lineage_entry_model', WorkflowRunLineageEntry::class),
                $runId,
            );
            $report['timers_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('timer_model', WorkflowTimer::class),
                $runId,
            );
            $report['memos_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('memo_model', WorkflowMemo::class),
                $runId,
            );
            $report['search_attributes_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('search_attribute_model', WorkflowSearchAttribute::class),
                $runId,
            );
            OpenActivityHistoryIndex::prune($lockedRun);
            WorkflowTaskTurns::prune($lockedRun);
            $report['history_events_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class),
                $runId,
            );
            $report['tasks_deleted'] = self::deleteByRun(
                ConfiguredV2Models::query('task_model', WorkflowTask::class),
                $runId,
            );
            $report['run_summary_deleted'] = ConfiguredV2Models::query('run_summary_model', WorkflowRunSummary::class)
                ->whereKey($runId)
                ->delete();

            if ($lockedRun->details_pruned_at === null) {
                $lockedRun->forceFill([
                    'details_pruned_at' => now('UTC'),
                ])->save();
            }

            return $report;
        }, admission: static function () use ($runId): void {
            $runs = ConfiguredV2Models::query('run_model', WorkflowRun::class);
            $key = $runs->getModel()
                ->getKeyName();
            $runs->whereKey($runId)
                ->toBase()
                ->update([
                    $key => $runId,
                ]);
        }, connection: $runConnection);
    }

    /**
     * @api Allows hosts to check the hold before reclaiming external payloads.
     */
    public static function retentionHoldReason(WorkflowRun|string $run): ?string
    {
        $run = $run instanceof WorkflowRun ? $run
            : ConfiguredV2Models::query('run_model', WorkflowRun::class)->findOrFail($run);
        $database = $run->getConnection();
        // A bounded deadline close still settling its updates and children
        // keeps the run until the settlement completes (#1116).
        if (DeadlineCloseSettlement::heldQuery()->where('workflow_run_id', $run->id)->exists()) {
            return 'deadline_close_settlement_pending';
        }
        // Retained request keys still need both native receipt copies and
        // redrive links, even after verification. Only explicit release ends
        // this hold. A concurrent release can at most defer pruning one pass.
        if ($database->getSchemaBuilder()->hasTable(ScopeStorage::SCOPES)
            && $database->table(ScopeStorage::SCOPES)
                ->where('recovery_instance_id', $run->workflow_instance_id)
                ->where('status', '!=', 'released')
                ->exists()) {
            return 'retained_compensation_scope';
        }
        $schedules = $run->historyEvents()
            ->where('event_type', HistoryEventType::ActivityScheduled->value)
            ->where('payload->activity->cancellation_policy', CancellationPolicy::Abandon->value)->get();
        if ($schedules->isEmpty()) {
            return null;
        }
        $run->setRelation('historyEvents', $run->historyEvents()->get());
        foreach ($schedules as $scheduled) {
            if (! ActivityAbandonment::hasTerminalHistory($run, $scheduled)) {
                return 'detached_activity_still_open';
            }
        }
        return null;
    }

    private static function assertPrunable(WorkflowRun $run): void
    {
        $status = $run->status instanceof RunStatus
            ? $run->status
            : (is_string($run->status) ? RunStatus::tryFrom($run->status) : null);

        if ($status === null || ! $status->isTerminal()) {
            throw new LogicException(sprintf('Workflow run [%s] is not terminal.', $run->getKey()));
        }

        if ($run->closed_at === null) {
            throw new LogicException(sprintf('Workflow run [%s] has not been closed.', $run->getKey()));
        }
        $reason = self::retentionHoldReason($run);
        if ($reason !== null) {
            throw new LogicException(sprintf('Workflow run [%s] cannot be pruned: %s.', $run->getKey(), $reason));
        }
    }

    /**
     * @return array{
     *     activity_attempts_deleted: int,
     *     activity_executions_deleted: int,
     *     child_calls_deleted: int,
     *     child_projection_repairs_deleted: int,
     *     commands_deleted: int,
     *     failures_deleted: int,
     *     history_events_deleted: int,
     *     links_deleted: int,
     *     memos_deleted: int,
     *     messages_deleted: int,
     *     run_deleted: int,
     *     run_lineage_entries_deleted: int,
     *     run_summary_deleted: int,
     *     run_timer_entries_deleted: int,
     *     run_waits_deleted: int,
     *     search_attributes_deleted: int,
     *     signals_deleted: int,
     *     tasks_deleted: int,
     *     timers_deleted: int,
     *     timeline_entries_deleted: int,
     *     updates_deleted: int
     * }
     */
    private static function emptyReport(): array
    {
        return [
            'activity_attempts_deleted' => 0,
            'activity_executions_deleted' => 0,
            'child_calls_deleted' => 0,
            'child_projection_repairs_deleted' => 0,
            'commands_deleted' => 0,
            'failures_deleted' => 0,
            'history_events_deleted' => 0,
            'links_deleted' => 0,
            'memos_deleted' => 0,
            'messages_deleted' => 0,
            'run_deleted' => 0,
            'run_lineage_entries_deleted' => 0,
            'run_summary_deleted' => 0,
            'run_timer_entries_deleted' => 0,
            'run_waits_deleted' => 0,
            'search_attributes_deleted' => 0,
            'signals_deleted' => 0,
            'tasks_deleted' => 0,
            'timers_deleted' => 0,
            'timeline_entries_deleted' => 0,
            'updates_deleted' => 0,
        ];
    }

    /**
     * @param Builder<Model> $query
     */
    private static function deleteByRun(Builder $query, string $runId): int
    {
        return self::deleteByColumn($query, 'workflow_run_id', $runId);
    }

    /**
     * @param Builder<Model> $query
     */
    private static function deleteByColumn(Builder $query, string $column, string $runId): int
    {
        return $query
            ->where($column, $runId)
            ->delete();
    }

    /**
     * @param Builder<Model> $query
     */
    private static function deleteByAnyRunReference(Builder $query, WorkflowRun $run): int
    {
        $runId = (string) $run->getKey();

        return $query
            // A copied diagnostic reference cannot grant deletion authority
            // over messages owned by a different instance or namespace,
            // including legacy imports that incorrectly shared an instance.
            ->where('workflow_instance_id', $run->workflow_instance_id)
            ->where(static function (Builder $query) use ($run): void {
                $query->whereHas('run', static fn (Builder $owner): Builder => NamespaceIdentity::constrain(
                    $owner->where('workflow_instance_id', $run->workflow_instance_id),
                    $run->namespace,
                ))->orWhere(static function (Builder $unbound) use ($run): void {
                    $unbound->whereNull('workflow_run_id')
                        ->whereHas('instance', static fn (Builder $owner): Builder =>
                            NamespaceIdentity::constrain($owner, $run->namespace));
                });
            })
            ->where(static function (Builder $query) use ($runId): void {
                $query
                    ->where('workflow_run_id', $runId)
                    ->orWhere('requested_workflow_run_id', $runId)
                    ->orWhere('resolved_workflow_run_id', $runId);
            })
            ->delete();
    }

    private static function deleteLinks(string $runId): int
    {
        return ConfiguredV2Models::query('link_model', WorkflowLink::class)
            ->where(static function (Builder $query) use ($runId): void {
                $query
                    ->where('parent_workflow_run_id', $runId)
                    ->orWhere('child_workflow_run_id', $runId);
            })
            ->delete();
    }
}
