<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;

final class HealthCheck
{
    public const CATEGORY_CORRECTNESS = 'correctness';

    public const CATEGORY_ACCELERATION = 'acceleration';

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(?CarbonInterface $now = null, ?string $namespace = null): array
    {
        $now ??= now();
        $metrics = OperatorMetrics::snapshot($now, $namespace);
        $metrics['command_contracts'] = array_replace(
            $metrics['command_contracts'],
            OperatorMetrics::commandContractsOfOpenRuns($namespace),
        );
        $checks = [
            self::backendCheck($metrics['backend'] ?? []),
            self::runSummaryProjectionCheck($metrics['projections']['run_summaries'] ?? []),
            self::selectedRunProjectionCheck($metrics['projections'] ?? []),
            self::historyRetentionInvariantCheck($metrics['history'] ?? []),
            self::commandContractCheck($metrics['command_contracts'] ?? []),
            self::taskTransportCheck($metrics['tasks'] ?? [], $metrics['backlog'] ?? []),
            self::activityPathCheck($metrics['activities'] ?? []),
            self::routingHealthCheck(
                $metrics['tasks'] ?? [],
                $metrics['backlog'] ?? [],
                $metrics['matching_role'] ?? [],
                $metrics['workers'] ?? [],
            ),
            self::durableResumePathCheck(
                $metrics['backlog'] ?? [],
                $metrics['repair'] ?? [],
                $metrics['runs'] ?? [],
            ),
            self::replayBlockedRunsCheck($metrics['runs'] ?? []),
            self::namespaceScopeRefusalsCheck($metrics['namespace_scope_refusals'] ?? []),
            self::workerCompatibilityCheck($metrics['workers'] ?? []),
            self::schedulerRoleCheck($metrics['schedules'] ?? []),
            self::longPollWakeAccelerationCheck(),
        ];
        $status = self::status($checks);

        return [
            'generated_at' => $metrics['generated_at'] ?? $now->toJSON(),
            'status' => $status,
            'healthy' => $status !== 'error',
            'checks' => $checks,
            'categories' => self::categorySummary($checks),
            'operator_metrics' => $metrics,
            'structural_limits' => StructuralLimits::snapshot(),
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public static function httpStatus(array $snapshot): int
    {
        return ($snapshot['status'] ?? null) === 'error' ? 503 : 200;
    }

    /**
     * @param array<string, mixed> $backend
     * @return array<string, mixed>
     */
    private static function backendCheck(array $backend): array
    {
        $issues = is_array($backend['issues'] ?? null) ? $backend['issues'] : [];
        $supported = BackendCapabilities::isSupported($backend);
        $severity = is_string($backend['severity'] ?? null) ? $backend['severity'] : ($supported ? 'ok' : 'error');

        return self::check(
            'backend_capabilities',
            match ($severity) {
                'error' => 'error',
                'warning' => 'warning',
                default => 'ok',
            },
            match ($severity) {
                'error' => 'One or more configured v2 backend capabilities are unsupported.',
                'warning' => 'One or more configured v2 backend capabilities are degraded but non-blocking.',
                default => 'The configured database, queue, cache, and codec backends satisfy the v2 capability contract.',
            },
            self::CATEGORY_CORRECTNESS,
            [
                'severity' => $severity,
                'issue_count' => count($issues),
                'issues' => $issues,
            ],
        );
    }

    /**
     * @param array<string, mixed> $projection
     * @return array<string, mixed>
     */
    private static function runSummaryProjectionCheck(array $projection): array
    {
        $needsRebuild = self::integer($projection['needs_rebuild'] ?? 0);

        return self::check(
            'run_summary_projection',
            $needsRebuild === 0 ? 'ok' : 'warning',
            $needsRebuild === 0
                ? 'Run-summary projections are aligned with durable v2 runs.'
                : 'Run-summary projections are missing, stale, schema-outdated, or orphaned; rebuild them before trusting Waterline lists.',
            self::CATEGORY_CORRECTNESS,
            [
                'needs_rebuild' => $needsRebuild,
                'missing' => self::integer($projection['missing'] ?? 0),
                'orphaned' => self::integer($projection['orphaned'] ?? 0),
                'stale' => self::integer($projection['stale'] ?? 0),
                'schema_outdated' => self::integer($projection['schema_outdated'] ?? 0),
                'projection_schema_version' => RunSummaryProjector::SCHEMA_VERSION,
            ],
        );
    }

    /**
     * @param array<string, mixed> $projections
     * @return array<string, mixed>
     */
    private static function selectedRunProjectionCheck(array $projections): array
    {
        $waits = $projections['run_waits'] ?? [];
        $timeline = $projections['run_timeline_entries'] ?? [];
        $timers = $projections['run_timer_entries'] ?? [];
        $lineage = $projections['run_lineage_entries'] ?? [];
        $found = [
            'run_waits_orphaned' => self::integer($waits['orphaned'] ?? 0),
            'timeline_orphaned' => self::integer($timeline['orphaned'] ?? 0),
            'timer_schema_version_mismatch_rows' => self::integer($timers['schema_version_mismatch_rows'] ?? 0),
            'timer_orphaned' => self::integer($timers['orphaned'] ?? 0),
            'lineage_orphaned' => self::integer($lineage['orphaned'] ?? 0),
        ];
        $aligned = array_sum($found) === 0;

        return self::check(
            'selected_run_projections',
            $aligned ? 'ok' : 'warning',
            $aligned
                ? 'No wait, timeline, timer, or lineage row is orphaned, and no timer row is outdated. This check doesn\'t compare the rows with the history of each run. To do that, run `php artisan workflow:v2:rebuild-projections --needs-rebuild --dry-run`.'
                : 'Some wait, timeline, timer, or lineage rows of the run detail in Waterline are orphaned or outdated. To repair them, run `php artisan workflow:v2:rebuild-projections --needs-rebuild --prune-stale`. Add `--dry-run` to see first what it would do.',
            self::CATEGORY_CORRECTNESS,
            [
                'history_audit' => 'not_evaluated',
                ...$found,
                // No faults by themselves: a run whose workflow task is ready has no wait row for it, and a run gets its
                // first timeline rows with its first workflow task.
                'run_waits_missing_current_open_waits' => self::integer($waits['missing_current_open_waits'] ?? 0),
                'timeline_missing_history_events' => self::integer($timeline['missing_history_events'] ?? 0),
                // Only the full audit knows these.
                ...array_fill_keys([
                    'needs_rebuild',
                    'run_waits_needs_rebuild',
                    'run_waits_missing_runs_with_waits',
                    'run_waits_stale_projected_runs',
                    'timeline_needs_rebuild',
                    'timeline_missing_runs_with_history',
                    'timeline_stale_projected_runs',
                    'timer_needs_rebuild',
                    'timer_missing_runs_with_timers',
                    'timer_stale_projected_runs',
                    'timer_schema_version_mismatch_runs',
                    'lineage_needs_rebuild',
                    'lineage_missing_runs_with_lineage',
                    'lineage_stale_projected_runs',
                ], null),
            ],
        );
    }

    /**
     * @param array<string, mixed> $history
     * @return array<string, mixed>
     */
    private static function historyRetentionInvariantCheck(array $history): array
    {
        $orphaned = self::integer($history['history_orphan_total'] ?? 0);

        return self::check(
            'history_retention_invariant',
            $orphaned === 0 ? 'ok' : 'warning',
            $orphaned === 0
                ? 'Workflow history events all reference retained workflow runs.'
                : 'Workflow history events exist without retained workflow runs; retention cleanup must reconcile them.',
            self::CATEGORY_CORRECTNESS,
            [
                'history_orphan_total' => $orphaned,
                'events' => self::integer($history['events'] ?? 0),
            ],
        );
    }

    /**
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    private static function commandContractCheck(array $metrics): array
    {
        $needed = self::integer($metrics['actionable_backfill_needed_runs'] ?? 0);

        return self::check(
            'command_contract_snapshots',
            $needed === 0 ? 'ok' : 'warning',
            $needed === 0
                ? 'The WorkflowStarted event of every open run has its command contract. Closed runs aren\'t checked here.'
                : 'Some open runs need WorkflowStarted command-contract backfill before operators can trust command forms.',
            self::CATEGORY_CORRECTNESS,
            [
                'actionable_backfill_needed_runs' => $needed,
                'actionable_backfill_available_runs' => self::integer(
                    $metrics['actionable_backfill_available_runs'] ?? 0,
                ),
                'actionable_backfill_unavailable_runs' => self::integer(
                    $metrics['actionable_backfill_unavailable_runs'] ?? 0,
                ),
                // These include closed runs.
                'backfill_needed_runs' => null,
                'backfill_available_runs' => null,
                'backfill_unavailable_runs' => null,
                'closed_backfill_needed_runs' => null,
            ],
        );
    }

    /**
     * @param array<string, mixed> $tasks
     * @param array<string, mixed> $backlog
     * @return array<string, mixed>
     */
    private static function taskTransportCheck(array $tasks, array $backlog): array
    {
        $unhealthyTasks = self::integer($tasks['unhealthy'] ?? 0);

        return self::check(
            'task_transport',
            $unhealthyTasks === 0 ? 'ok' : 'warning',
            $unhealthyTasks === 0
                ? 'No unhealthy durable task transport state is currently projected.'
                : 'One or more durable tasks have unhealthy transport, claim, dispatch, or lease state.',
            self::CATEGORY_CORRECTNESS,
            [
                'unhealthy_tasks' => $unhealthyTasks,
                'lease_expired_tasks' => self::integer($tasks['lease_expired'] ?? 0),
                'oldest_lease_expired_at' => is_string($tasks['oldest_lease_expired_at'] ?? null)
                    ? $tasks['oldest_lease_expired_at']
                    : null,
                'max_lease_expired_age_ms' => self::integer($tasks['max_lease_expired_age_ms'] ?? 0),
                'ready_due_tasks' => self::integer($tasks['ready_due'] ?? 0),
                'oldest_ready_due_at' => is_string($tasks['oldest_ready_due_at'] ?? null)
                    ? $tasks['oldest_ready_due_at']
                    : null,
                'max_ready_due_age_ms' => self::integer($tasks['max_ready_due_age_ms'] ?? 0),
                'dispatch_overdue_tasks' => self::integer($tasks['dispatch_overdue'] ?? 0),
                'oldest_dispatch_overdue_since' => is_string($tasks['oldest_dispatch_overdue_since'] ?? null)
                    ? $tasks['oldest_dispatch_overdue_since']
                    : null,
                'max_dispatch_overdue_age_ms' => self::integer($tasks['max_dispatch_overdue_age_ms'] ?? 0),
                'claim_failed_tasks' => self::integer($tasks['claim_failed'] ?? 0),
                'oldest_claim_failed_at' => is_string($tasks['oldest_claim_failed_at'] ?? null)
                    ? $tasks['oldest_claim_failed_at']
                    : null,
                'max_claim_failed_age_ms' => self::integer($tasks['max_claim_failed_age_ms'] ?? 0),
                'dispatch_failed_tasks' => self::integer($tasks['dispatch_failed'] ?? 0),
                'oldest_dispatch_failed_at' => is_string($tasks['oldest_dispatch_failed_at'] ?? null)
                    ? $tasks['oldest_dispatch_failed_at']
                    : null,
                'max_dispatch_failed_age_ms' => self::integer($tasks['max_dispatch_failed_age_ms'] ?? 0),
                'max_attempt_count' => self::integer($tasks['max_attempt_count'] ?? 0),
                'max_repair_count' => self::integer($tasks['max_repair_count'] ?? 0),
                'repair_needed_runs' => self::integer($backlog['repair_needed_runs'] ?? 0),
                'claim_failed_runs' => self::integer($backlog['claim_failed_runs'] ?? 0),
                'compatibility_blocked_runs' => self::integer($backlog['compatibility_blocked_runs'] ?? 0),
                'oldest_compatibility_blocked_started_at' => is_string(
                    $backlog['oldest_compatibility_blocked_started_at'] ?? null
                )
                    ? $backlog['oldest_compatibility_blocked_started_at']
                    : null,
                'max_compatibility_blocked_age_ms' => self::integer($backlog['max_compatibility_blocked_age_ms'] ?? 0),
            ],
        );
    }

    /**
     * Activity-path stuck and duplicate-risk indicator. Counterpart to
     * `task_transport` on the activity execution path: surfaces activity
     * executions whose schedule-to-start, start-to-close, schedule-to-close,
     * or heartbeat deadline has already passed but `ActivityTimeoutEnforcer`
     * has not yet enforced the timeout. A non-zero `timeout_overdue` paired
     * with a growing `max_timeout_overdue_age_ms` means the enforcement sweep
     * is lagging; on heartbeat-based deadlines this is also the canonical
     * activity-side duplicate-risk age indicator because a stalled enforcement
     * pass leaves a still-running attempt past its heartbeat budget while a
     * retry could be scheduled. The check also reports the retry backlog
     * (`retrying`, `oldest_retrying_started_at`, `max_retrying_age_ms`) so
     * operators can correlate sustained retry activity with worker, payload,
     * or downstream service health without re-aggregating metrics.
     *
     * @param array<string, mixed> $activities
     * @return array<string, mixed>
     */
    private static function activityPathCheck(array $activities): array
    {
        $timeoutOverdue = self::integer($activities['timeout_overdue'] ?? 0);

        return self::check(
            'activity_path',
            $timeoutOverdue === 0 ? 'ok' : 'warning',
            $timeoutOverdue === 0
                ? 'No activity executions have an enforcement-overdue deadline; the activity timeout sweep is keeping up.'
                : 'One or more activity executions have a schedule-to-start, start-to-close, schedule-to-close, or heartbeat deadline past due without enforcement; the activity timeout sweep is lagging or stalled.',
            self::CATEGORY_CORRECTNESS,
            [
                'timeout_overdue' => $timeoutOverdue,
                'oldest_timeout_overdue_at' => is_string($activities['oldest_timeout_overdue_at'] ?? null)
                    ? $activities['oldest_timeout_overdue_at']
                    : null,
                'max_timeout_overdue_age_ms' => self::integer($activities['max_timeout_overdue_age_ms'] ?? 0),
                'retrying' => self::integer($activities['retrying'] ?? 0),
                'oldest_retrying_started_at' => is_string($activities['oldest_retrying_started_at'] ?? null)
                    ? $activities['oldest_retrying_started_at']
                    : null,
                'max_retrying_age_ms' => self::integer($activities['max_retrying_age_ms'] ?? 0),
                'failed_attempts' => self::integer($activities['failed_attempts'] ?? 0),
                'max_attempt_count' => self::integer($activities['max_attempt_count'] ?? 0),
            ],
        );
    }

    /**
     * @param array<string, mixed> $tasks
     * @param array<string, mixed> $backlog
     * @param array<string, mixed> $matchingRole
     * @param array<string, mixed> $workers
     * @return array<string, mixed>
     */
    private static function routingHealthCheck(
        array $tasks,
        array $backlog,
        array $matchingRole,
        array $workers,
    ): array {
        $compatibilityBlockedRuns = self::integer($backlog['compatibility_blocked_runs'] ?? 0);
        $dispatchOverdueTasks = self::integer($tasks['dispatch_overdue'] ?? 0);
        $claimFailedTasks = self::integer($tasks['claim_failed'] ?? 0);
        $queueWakeEnabled = ($matchingRole['queue_wake_enabled'] ?? false) === true;
        $matchingShape = is_string($matchingRole['shape'] ?? null) ? $matchingRole['shape'] : 'in_worker';
        $wakeOwner = is_string($matchingRole['wake_owner'] ?? null)
            ? $matchingRole['wake_owner']
            : ($queueWakeEnabled ? 'worker_loop' : 'dedicated_repair_pass');
        $taskDispatchMode = is_string($matchingRole['task_dispatch_mode'] ?? null)
            ? $matchingRole['task_dispatch_mode']
            : 'queue';
        $activeWorkerScopes = self::integer($workers['active_worker_scopes'] ?? 0);
        $requiredCompatibility = is_string($workers['required_compatibility'] ?? null)
            ? $workers['required_compatibility']
            : null;
        $activeWorkers = self::integer($workers['active_workers'] ?? 0);
        $activeWorkersSupportingRequired = self::integer($workers['active_workers_supporting_required'] ?? 0);
        // True when no marker is required (unscoped) or at least one heartbeat advertises it.
        $fleetSupportsRequired = $requiredCompatibility === null
            || $activeWorkersSupportingRequired > 0;

        $compatibilityBlocked = $compatibilityBlockedRuns > 0;
        $compatibilityBlockedWithoutFleetCoverage = $compatibilityBlocked && ! $fleetSupportsRequired;

        $message = 'No routing drains, compatibility blocks, or uncleared claim failures are currently projected.';
        if ($compatibilityBlocked || $dispatchOverdueTasks > 0 || $claimFailedTasks > 0) {
            $signalCount = ($compatibilityBlocked ? 1 : 0)
                + ($dispatchOverdueTasks > 0 ? 1 : 0)
                + ($claimFailedTasks > 0 ? 1 : 0);

            $message = match (true) {
                $signalCount > 1 => 'Routing health is degraded: compatibility blocks, dispatch lag, or uncleared claim failures are visible in durable state.',
                $compatibilityBlockedWithoutFleetCoverage => 'One or more runs are blocked because no active worker heartbeat advertises the required compatibility marker.',
                $compatibilityBlocked => 'One or more runs are ready but waiting for a compatible worker in the active fleet.',
                $dispatchOverdueTasks > 0 => 'One or more ready tasks have waited past the redispatch window without a successful dispatch wake.',
                default => 'One or more ready tasks still carry an uncleared claim failure.',
            };
        }

        return self::check(
            'routing_health',
            ($compatibilityBlocked || $dispatchOverdueTasks > 0 || $claimFailedTasks > 0) ? 'warning' : 'ok',
            $message,
            self::CATEGORY_CORRECTNESS,
            [
                'compatibility_blocked_runs' => $compatibilityBlockedRuns,
                'oldest_compatibility_blocked_started_at' => is_string(
                    $backlog['oldest_compatibility_blocked_started_at'] ?? null
                )
                    ? $backlog['oldest_compatibility_blocked_started_at']
                    : null,
                'max_compatibility_blocked_age_ms' => self::integer($backlog['max_compatibility_blocked_age_ms'] ?? 0),
                'dispatch_overdue_tasks' => $dispatchOverdueTasks,
                'oldest_dispatch_overdue_since' => is_string($tasks['oldest_dispatch_overdue_since'] ?? null)
                    ? $tasks['oldest_dispatch_overdue_since']
                    : null,
                'max_dispatch_overdue_age_ms' => self::integer($tasks['max_dispatch_overdue_age_ms'] ?? 0),
                'claim_failed_tasks' => $claimFailedTasks,
                'oldest_claim_failed_at' => is_string($tasks['oldest_claim_failed_at'] ?? null)
                    ? $tasks['oldest_claim_failed_at']
                    : null,
                'max_claim_failed_age_ms' => self::integer($tasks['max_claim_failed_age_ms'] ?? 0),
                'queue_wake_enabled' => $queueWakeEnabled,
                'matching_shape' => $matchingShape,
                'wake_owner' => $wakeOwner,
                'task_dispatch_mode' => $taskDispatchMode,
                'active_worker_scopes' => $activeWorkerScopes,
                'required_compatibility' => $requiredCompatibility,
                'active_workers' => $activeWorkers,
                'active_workers_supporting_required' => $activeWorkersSupportingRequired,
                'fleet_supports_required' => $fleetSupportsRequired,
            ],
        );
    }

    /**
     * @param array<string, mixed> $backlog
     * @param array<string, mixed> $repair
     * @param array<string, mixed> $runs
     * @return array<string, mixed>
     */
    private static function durableResumePathCheck(array $backlog, array $repair, array $runs): array
    {
        $repairNeededRuns = self::integer($backlog['repair_needed_runs'] ?? 0);

        return self::check(
            'durable_resume_paths',
            $repairNeededRuns === 0 ? 'ok' : 'warning',
            $repairNeededRuns === 0
                ? 'Every open v2 run has a projected durable resume path.'
                : 'One or more open v2 runs are missing their durable next-resume source and need repair.',
            self::CATEGORY_CORRECTNESS,
            [
                'repair_needed_runs' => $repairNeededRuns,
                'oldest_repair_needed_at' => is_string($runs['oldest_repair_needed_at'] ?? null)
                    ? $runs['oldest_repair_needed_at']
                    : null,
                'max_repair_needed_age_ms' => self::integer($runs['max_repair_needed_age_ms'] ?? 0),
                'missing_task_candidates' => self::integer($repair['missing_task_candidates'] ?? 0),
                'selected_missing_task_candidates' => self::integer($repair['selected_missing_task_candidates'] ?? 0),
                'oldest_missing_run_started_at' => is_string($repair['oldest_missing_run_started_at'] ?? null)
                    ? $repair['oldest_missing_run_started_at']
                    : null,
                'max_missing_run_age_ms' => self::integer($repair['max_missing_run_age_ms'] ?? 0),
                'waiting_runs' => self::integer($runs['waiting'] ?? 0),
                'oldest_wait_started_at' => is_string($runs['oldest_wait_started_at'] ?? null)
                    ? $runs['oldest_wait_started_at']
                    : null,
                'max_wait_age_ms' => self::integer($runs['max_wait_age_ms'] ?? 0),
            ],
        );
    }

    /**
     * Advisory: open runs whose workflow task cannot replay need a code or
     * definition fix, then repair (#861).
     *
     * @param array<string, mixed> $runs
     * @return array<string, mixed>
     */
    private static function replayBlockedRunsCheck(array $runs): array
    {
        $replayBlocked = self::integer($runs['replay_blocked'] ?? 0);

        return self::check(
            'replay_blocked_runs',
            $replayBlocked === 0 ? 'ok' : 'warning',
            $replayBlocked === 0
                ? 'No open v2 run has a workflow task blocked on replay.'
                : 'One or more open v2 runs have a workflow task that cannot replay. Fix the workflow code or definition, then repair the run.',
            self::CATEGORY_CORRECTNESS,
            [
                'replay_blocked_runs' => $replayBlocked,
                'oldest_replay_blocked_at' => is_string($runs['oldest_replay_blocked_at'] ?? null)
                    ? $runs['oldest_replay_blocked_at']
                    : null,
                'max_replay_blocked_age_ms' => self::integer($runs['max_replay_blocked_age_ms'] ?? 0),
            ],
        );
    }

    /**
     * Advisory: this app keeps refusing work in namespaces outside its
     * allowlist. Usually an upgraded app that forgot to list a namespace it
     * uses in `DW_V2_NAMESPACES`, so those tasks wait for an app that serves
     * them. Clears once a full window passes without a refusal.
     *
     * @param array<string, mixed> $refusals
     * @return array<string, mixed>
     */
    private static function namespaceScopeRefusalsCheck(array $refusals): array
    {
        $total = self::integer($refusals['total'] ?? 0);
        $windowSeconds = self::integer($refusals['window_seconds'] ?? 0);
        $minutes = max(1, intdiv($windowSeconds, 60));

        return self::check(
            'namespace_scope_refusals',
            $total === 0 ? 'ok' : 'warning',
            $total === 0
                ? sprintf('No work outside this app\'s namespaces was refused in the last %d minutes.', $minutes)
                : sprintf(
                    'This app refused work in namespaces outside its allowlist in the last %d minutes. '
                    . 'List each namespace this app serves in DW_V2_NAMESPACES, or check that the app '
                    . 'that serves it is running.',
                    $minutes,
                ),
            self::CATEGORY_CORRECTNESS,
            [
                'total' => $total,
                'by_path' => is_array($refusals['by_path'] ?? null) ? $refusals['by_path'] : [],
                'namespaces' => is_array($refusals['namespaces'] ?? null) ? $refusals['namespaces'] : [],
                'window_seconds' => $windowSeconds,
                'window_started_at' => is_string($refusals['window_started_at'] ?? null)
                    ? $refusals['window_started_at']
                    : null,
                'truncated' => ($refusals['truncated'] ?? false) === true,
                'available' => ($refusals['available'] ?? true) === true,
                'scope' => is_array($refusals['scope'] ?? null) ? $refusals['scope'] : null,
            ],
        );
    }

    /**
     * @param array<string, mixed> $workers
     * @return array<string, mixed>
     */
    private static function workerCompatibilityCheck(array $workers): array
    {
        $required = is_string($workers['required_compatibility'] ?? null)
            ? $workers['required_compatibility']
            : null;
        $supportingWorkers = self::integer($workers['active_workers_supporting_required'] ?? 0);
        $activeWorkers = self::integer($workers['active_workers'] ?? 0);
        $activeWorkerScopes = self::integer($workers['active_worker_scopes'] ?? 0);
        $validationMode = self::fleetValidationMode();

        $data = [
            'required_compatibility' => $required,
            'active_workers' => $activeWorkers,
            'active_worker_scopes' => $activeWorkerScopes,
            'active_workers_supporting_required' => $supportingWorkers,
            'validation_mode' => $validationMode,
        ];

        if ($required === null || $supportingWorkers > 0) {
            return self::check(
                'worker_compatibility',
                'ok',
                $required === null
                    ? 'No current v2 compatibility marker is required.'
                    : 'At least one active worker heartbeat advertises the current v2 compatibility marker.',
                self::CATEGORY_CORRECTNESS,
                $data,
            );
        }

        $status = $validationMode === 'fail' ? 'error' : 'warning';

        $message = $validationMode === 'fail'
            ? 'No active worker heartbeat advertises the current v2 compatibility marker; fleet validation mode is fail-closed.'
            : 'No active worker heartbeat advertises the current v2 compatibility marker.';

        return self::check('worker_compatibility', $status, $message, self::CATEGORY_CORRECTNESS, $data);
    }

    /**
     * Resolve the fleet admission posture from configuration. Mirrors the
     * validation_mode dial used by the long-poll cache validator: any value
     * other than the explicit `fail` sentinel reports a warning so a
     * misconfigured value does not silently escalate readiness to 503.
     */
    private static function fleetValidationMode(): string
    {
        $value = config('workflows.v2.fleet.validation_mode', 'warn');

        if (! is_string($value)) {
            return 'warn';
        }

        $normalized = strtolower(trim($value));

        return $normalized === 'fail' ? 'fail' : 'warn';
    }

    /**
     * Scheduler-role health: surfaces scheduler lag through the
     * `schedules.missed` / `schedules.max_overdue_ms` metrics so operators
     * can tell whether the scheduler tick is keeping up with active
     * schedules without reading `workflow_schedules` directly.
     *
     * @param array<string, mixed> $schedules
     * @return array<string, mixed>
     */
    private static function schedulerRoleCheck(array $schedules): array
    {
        $active = self::integer($schedules['active'] ?? 0);
        $paused = self::integer($schedules['paused'] ?? 0);
        $missed = self::integer($schedules['missed'] ?? 0);
        $maxOverdueMs = self::integer($schedules['max_overdue_ms'] ?? 0);
        $firesTotal = self::integer($schedules['fires_total'] ?? 0);
        $failuresTotal = self::integer($schedules['failures_total'] ?? 0);
        $oldestOverdueAt = is_string($schedules['oldest_overdue_at'] ?? null)
            ? $schedules['oldest_overdue_at']
            : null;

        $data = [
            'active' => $active,
            'paused' => $paused,
            'missed' => $missed,
            'oldest_overdue_at' => $oldestOverdueAt,
            'max_overdue_ms' => $maxOverdueMs,
            'fires_total' => $firesTotal,
            'failures_total' => $failuresTotal,
        ];

        return self::check(
            'scheduler_role',
            $missed === 0 ? 'ok' : 'warning',
            $missed === 0
                ? 'The scheduler tick is caught up to every active schedule in the namespace.'
                : 'One or more active schedules are past their next_fire_at; the scheduler tick has not yet caught up.',
            self::CATEGORY_CORRECTNESS,
            $data,
        );
    }

    /**
     * Acceleration-layer health for the long-poll wake surface.
     *
     * The wake layer is optional by contract: correctness continues even
     * when this check reports `warning`. The check exists so operators
     * can answer "is the acceleration layer propagating?" as a separate
     * question from "is work being discovered?".
     *
     * @return array<string, mixed>
     */
    private static function longPollWakeAccelerationCheck(): array
    {
        $multiNode = (bool) config('workflows.v2.long_poll.multi_node', false);
        $data = [
            'multi_node' => $multiNode,
            'backend' => null,
            'capable' => null,
            'safe' => null,
            'reason' => null,
        ];

        $defaultStore = self::configuredDefaultCacheStore();
        $configuredDriver = self::configuredCacheDriver($defaultStore);

        if ($configuredDriver === null) {
            $data['backend'] = null;
            $data['capable'] = false;
            $data['safe'] = false;
            $data['reason'] = 'Cache backend is not resolvable; wake acceleration may be disabled. Durable discovery continues via bounded polling.';

            return self::check(
                'long_poll_wake_acceleration',
                'warning',
                $data['reason'],
                self::CATEGORY_ACCELERATION,
                $data,
            );
        }

        $validator = new LongPollCacheValidator();
        $capability = $validator->validateMultiNodeCapableFromDriver($configuredDriver);
        $safety = $validator->checkMultiNodeSafetyFromDriver($configuredDriver, $multiNode);

        $data['backend'] = is_string($capability['backend'] ?? null) ? $capability['backend'] : null;
        $data['capable'] = (bool) ($capability['capable'] ?? false);
        $data['safe'] = (bool) ($safety['safe'] ?? true);
        $data['reason'] = is_string($safety['message'] ?? null)
            ? $safety['message']
            : (is_string($capability['reason'] ?? null) ? $capability['reason'] : null);

        if ($data['safe'] === true) {
            return self::check(
                'long_poll_wake_acceleration',
                'ok',
                $multiNode
                    ? 'Wake acceleration backend is multi-node capable; dispatch discovery benefits from sub-second signalling.'
                    : 'Wake acceleration backend is configured; dispatch discovery benefits from sub-second signalling.',
                self::CATEGORY_ACCELERATION,
                $data,
            );
        }

        return self::check(
            'long_poll_wake_acceleration',
            'warning',
            $data['reason'] ?? 'Wake acceleration layer is degraded; durable discovery continues via bounded polling.',
            self::CATEGORY_ACCELERATION,
            $data,
        );
    }

    /**
     * Read the currently configured default cache store name. The check
     * deliberately reads `cache.default` (with a fall-through to the older
     * `cache.driver` alias) every snapshot so operator-visible config is
     * the source of truth, not a previously-resolved store memoized in the
     * cache manager.
     */
    private static function configuredDefaultCacheStore(): ?string
    {
        $value = config('cache.default') ?? config('cache.driver');

        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Resolve the driver name configured for the given default cache store.
     * Falls back to the store name itself when the driver entry is missing
     * (Laravel's CacheManager does the same — the store key is the driver
     * name when no explicit `driver` is configured).
     */
    private static function configuredCacheDriver(?string $store): ?string
    {
        if ($store === null) {
            return null;
        }

        $driver = config(sprintf('cache.stores.%s.driver', $store));

        if (is_string($driver)) {
            $normalized = trim($driver);

            if ($normalized !== '') {
                return $normalized;
            }
        }

        if (config(sprintf('cache.stores.%s', $store)) !== null) {
            return $store;
        }

        return null;
    }

    /**
     * Summarize check status per category so operators can answer
     * "is work being discovered?" (correctness) and "is the
     * acceleration layer propagating?" (acceleration) as separate
     * questions without re-aggregating the check list.
     *
     * @param list<array<string, mixed>> $checks
     * @return array<string, array<string, mixed>>
     */
    private static function categorySummary(array $checks): array
    {
        $categories = [
            self::CATEGORY_CORRECTNESS => [],
            self::CATEGORY_ACCELERATION => [],
        ];

        foreach ($checks as $check) {
            $category = $check['category'] ?? self::CATEGORY_CORRECTNESS;
            $categories[$category][] = $check;
        }

        $summaries = [];
        foreach ($categories as $name => $entries) {
            $summaries[$name] = [
                'status' => self::status($entries),
                'check_count' => count($entries),
            ];
        }

        return $summaries;
    }

    /**
     * @param list<array<string, mixed>> $checks
     */
    private static function status(array $checks): string
    {
        $statuses = array_column($checks, 'status');

        if (in_array('error', $statuses, true)) {
            return 'error';
        }

        if (in_array('warning', $statuses, true)) {
            return 'warning';
        }

        return 'ok';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function check(string $name, string $status, string $message, string $category, array $data): array
    {
        return [
            'name' => $name,
            'status' => $status,
            'category' => $category,
            'message' => $message,
            'data' => $data,
        ];
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
