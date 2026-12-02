<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Workflow\Serializers\CodecRegistry;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\CurrentRunResolver;
use Workflow\V2\Support\DefaultWorkflowTaskBridge;
use Workflow\V2\Support\EmbeddedV2HistoryImport;
use Workflow\V2\Support\HistoryExport;

/**
 * An instance has at most one live run, and it is the current run. History
 * import and current-run pointer repair must not displace that run (#1355).
 * Shared by the SQLite unit suite and the MySQL/PostgreSQL feature suites.
 */
trait HistoryImportLiveRunScenarios
{
    private const LIVE_RUN_NAMESPACE = 'live-run-import';

    public function testImportRefusesToReplaceALiveCurrentRun(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 2, status: RunStatus::Waiting);
        $live = $this->liveRunTarget($bundle, runNumber: 1, status: RunStatus::Running);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $before = $this->liveRunStateSnapshot();

        $preview = $this->importLiveRunBundle($bundle, true);
        $report = $this->importLiveRunBundle($bundle);

        foreach ([$preview, $report] as $result) {
            $this->assertSame('rejected', $result['status']);
            $this->assertSame(['target.live_current_run'], array_column($result['eligibility']['errors'], 'rule'));
            $this->assertStringContainsString($live->id, $result['eligibility']['errors'][0]['message']);
            $this->assertSame(0, array_sum($result['rows']));
        }
        $this->assertSame($before, $this->liveRunStateSnapshot());
        $this->assertSame(
            $live->id,
            WorkflowInstance::query()->findOrFail($live->workflow_instance_id)->current_run_id
        );
    }

    public function testImportStillReplacesAClosedCurrentRun(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 2, status: RunStatus::Waiting);
        $closed = $this->liveRunTarget($bundle, runNumber: 1, status: RunStatus::Completed);
        $this->assertInstanceOf(WorkflowRun::class, $closed);

        $report = $this->importLiveRunBundle($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report['eligibility'], JSON_THROW_ON_ERROR));
        $instance = WorkflowInstance::query()->findOrFail($closed->workflow_instance_id);
        $this->assertSame($bundle['workflow']['run_id'], $instance->current_run_id);
        $this->assertSame(2, (int) $instance->run_count);
    }

    public function testImportedEmbeddedClockRequiresAReplayCapableWorker(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 1, status: RunStatus::Waiting, withConditionClock: true);
        $warning = 'target.condition_wait_clock_worker_required';
        $preview = $this->importLiveRunBundle($bundle, dryRun: true);
        $this->assertContains($warning, array_column($preview['eligibility']['warnings'], 'rule'));
        $report = $this->importLiveRunBundle($bundle);
        $this->assertSame('imported', $report['status'], json_encode($report['eligibility'], JSON_THROW_ON_ERROR));
        $this->assertContains($warning, array_column($report['eligibility']['warnings'], 'rule'));

        $task = WorkflowTask::query()->create([
            'workflow_run_id' => $bundle['workflow']['run_id'],
            'task_type' => TaskType::Workflow->value,
            'status' => TaskStatus::Ready->value,
            'connection' => 'redis',
            'queue' => 'default',
            'available_at' => now(),
            'payload' => [],
        ]);
        $bridge = app(DefaultWorkflowTaskBridge::class);
        $this->assertSame([], $bridge->poll('redis', 'default'));
        $this->assertSame('condition_wait_resolution_clock_required', $bridge->claimStatus($task->id)['reason']);
        $this->assertFalse($bridge->execute($task->id)['executed']);
        $this->app->call([new RunWorkflowTask($task->id), 'handle']);
        $this->assertSame(TaskStatus::Ready, $task->refresh()->status);
        $this->assertSame('condition_wait_resolution_clock_required', $task->last_claim_error);
        $capablePoll = $bridge->poll('redis', 'default', supportsConditionWaitResolutionClock: true);
        $this->assertSame([$task->id], array_column($capablePoll, 'task_id'));
        $this->assertTrue(
            $bridge->claimStatus($task->id, 'clock-worker', supportsConditionWaitResolutionClock: true)['claimed']
        );
    }

    public function testImportMayAddAnOlderClosedRunBesideTheLiveCurrentRun(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 1, status: RunStatus::Completed, successor: true);
        $this->assertFalse($bundle['workflow']['is_current_run']);
        $live = $this->liveRunTarget($bundle, runNumber: 2, status: RunStatus::Running);
        $this->assertInstanceOf(WorkflowRun::class, $live);

        $report = $this->importLiveRunBundle($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report['eligibility'], JSON_THROW_ON_ERROR));
        $instance = WorkflowInstance::query()->findOrFail($live->workflow_instance_id);
        $this->assertSame($live->id, $instance->current_run_id);
        $this->assertSame(RunStatus::Running, $live->fresh()->status);
        $this->assertSame($live->id, CurrentRunResolver::forInstance($instance)?->id);
    }

    public function testImportRefusesAClosedRunThatWouldOutrankTheLiveRun(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 1, status: RunStatus::Completed, successor: true);
        $this->assertFalse($bundle['workflow']['is_current_run']);
        $live = $this->liveRunTarget($bundle, runNumber: 1, status: RunStatus::Pending);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $before = $this->liveRunStateSnapshot();

        $report = $this->importLiveRunBundle($bundle);

        $this->assertSame('rejected', $report['status']);
        $this->assertSame(['target.live_current_run'], array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame($before, $this->liveRunStateSnapshot());
        $this->assertSame(
            $live->id,
            WorkflowInstance::query()->findOrFail($live->workflow_instance_id)->current_run_id
        );
    }

    public function testImportRefusesAClosedRunThatWouldBecomeTheLineageTailOverTheLiveRun(): void
    {
        // Run resolution follows continue-as-new lineage before run order, so
        // a lower-numbered run continued from the live run would replace it.
        $liveRunId = (string) Str::ulid();
        $bundle = $this->liveRunSourceBundle(
            runNumber: 1,
            status: RunStatus::Completed,
            successor: true,
            continuedFromRunId: $liveRunId,
        );
        $this->assertFalse($bundle['workflow']['is_current_run']);
        $live = $this->liveRunTarget($bundle, runNumber: 2, status: RunStatus::Running, runId: $liveRunId);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $before = $this->liveRunStateSnapshot();

        // The dry run judges the write's re-resolution too (#1361).
        $this->assertRefusedInDryRunAndWrite($bundle, 'target.live_current_run', $live->id, $before);
        $instance = WorkflowInstance::query()->findOrFail($live->workflow_instance_id);
        $this->assertSame($live->id, $instance->current_run_id);
        $this->assertSame($live->id, CurrentRunResolver::forInstance($instance)?->id);
        CurrentRunResolver::syncPointer($instance, CurrentRunResolver::forInstance($instance, lockForUpdate: true));
    }

    public function testImportRefusesARunWhosePredecessorAlreadyHasASuccessor(): void
    {
        // Closed run 1 continued to live run 3; the bundle's closed run 2 also
        // names run 1 as its predecessor (#1359).
        $predecessorId = (string) Str::ulid();
        $bundle = $this->liveRunSourceBundle(
            runNumber: 2,
            status: RunStatus::Completed,
            successor: true,
            continuedFromRunId: $predecessorId,
        );
        $live = $this->liveRunTarget($bundle, runNumber: 3, status: RunStatus::Running);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $instance = WorkflowInstance::query()->findOrFail($live->workflow_instance_id);
        $this->liveRunRow($instance, 1, RunStatus::Completed, $predecessorId);
        $this->recordStarted($live, $predecessorId);
        $before = $this->liveRunStateSnapshot();

        foreach ([true, false] as $dryRun) {
            $report = $this->importLiveRunBundle($bundle, $dryRun);

            $this->assertSame('rejected', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
            $this->assertSame(
                ['target.predecessor_has_successor'],
                array_column($report['eligibility']['errors'], 'rule'),
            );
            $this->assertStringContainsString($live->id, $report['eligibility']['errors'][0]['message']);
            $this->assertSame(0, array_sum($report['rows']));
            $this->assertSame($before, $this->liveRunStateSnapshot());
        }
        $this->assertSame($live->id, CurrentRunResolver::forInstance($instance->fresh())?->id);
    }

    public function testImportRefusesASecondWorkflowStartedThatNamesAPredecessorWithASuccessor(): void
    {
        // Run resolution counts every WorkflowStarted event, so a predecessor
        // named only by the bundle's second one still gains a successor.
        $predecessorId = (string) Str::ulid();
        $bundle = $this->liveRunSourceBundle(
            runNumber: 2,
            status: RunStatus::Completed,
            successor: true,
            laterStartedFromRunId: $predecessorId,
        );
        $started = array_values(array_filter(
            $bundle['history_events'],
            static fn (array $event): bool => $event['type'] === HistoryEventType::WorkflowStarted->value,
        ));
        $this->assertCount(2, $started);
        $this->assertArrayNotHasKey('continued_from_run_id', $started[0]['payload']);
        $live = $this->liveRunTarget($bundle, runNumber: 3, status: RunStatus::Running);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $instance = WorkflowInstance::query()->findOrFail($live->workflow_instance_id);
        $this->liveRunRow($instance, 1, RunStatus::Completed, $predecessorId);
        $this->recordStarted($live, $predecessorId);
        $before = $this->liveRunStateSnapshot();

        foreach ([true, false] as $dryRun) {
            $report = $this->importLiveRunBundle($bundle, $dryRun);

            $this->assertSame('rejected', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
            $this->assertSame(
                ['target.predecessor_has_successor'],
                array_column($report['eligibility']['errors'], 'rule'),
            );
            $this->assertStringContainsString($predecessorId, $report['eligibility']['errors'][0]['message']);
            $this->assertSame($before, $this->liveRunStateSnapshot());
        }
    }

    public function testImportedChildRetryStaysCurrentAfterTheChildContinuedAsNew(): void
    {
        // A mid-retry child: run 1 continued to run 2, run 2 failed, and the
        // imported run 3 retries run 2. The retry names run 2 only through
        // retry_of_child_workflow_run_id, which is a successor edge.
        $failedRunId = (string) Str::ulid();
        $bundle = $this->liveRunSourceBundle(runNumber: 3, status: RunStatus::Pending, retryOfRunId: $failedRunId);
        $first = $this->liveRunTarget($bundle, runNumber: 1, status: RunStatus::Completed);
        $this->assertInstanceOf(WorkflowRun::class, $first);
        $instance = WorkflowInstance::query()->findOrFail($first->workflow_instance_id);
        $this->recordStarted($first, null);
        $failed = $this->liveRunRow($instance, 2, RunStatus::Failed, $failedRunId);
        $this->recordStarted($failed, $first->id);
        $instance->forceFill([
            'current_run_id' => $failed->id,
            'run_count' => 2,
        ])->save();

        $report = $this->importLiveRunBundle($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report['eligibility'], JSON_THROW_ON_ERROR));
        $instance = $instance->fresh();
        $this->assertSame($bundle['workflow']['run_id'], $instance->current_run_id);
        $this->assertSame($bundle['workflow']['run_id'], CurrentRunResolver::forInstance($instance)?->id);
        CurrentRunResolver::syncPointer($instance, CurrentRunResolver::forInstance($instance, lockForUpdate: true));
        $this->assertSame($bundle['workflow']['run_id'], $instance->fresh()->current_run_id);
    }

    public function testLineageResolutionChoosesOneSuccessorDeterministically(): void
    {
        config()
            ->set('workflows.v2.all_namespaces', true);
        // Two successors of closed run 1, written in both orders. A live run
        // wins over a higher-numbered closed one; between closed runs the
        // higher run number wins (#1359).
        foreach ([
            [[2, RunStatus::Running], [3, RunStatus::Completed], 2],
            [[3, RunStatus::Completed], [2, RunStatus::Running], 2],
            [[2, RunStatus::Completed], [3, RunStatus::Failed], 3],
            [[3, RunStatus::Failed], [2, RunStatus::Completed], 3],
        ] as [$first, $second, $expected]) {
            $instance = WorkflowInstance::query()->create([
                'id' => 'live-run-successor-' . Str::lower((string) Str::ulid()),
                'workflow_class' => 'App\\Workflows\\LiveRunImportWorkflow',
                'workflow_type' => 'orders.live-run-import',
                'namespace' => self::LIVE_RUN_NAMESPACE,
                'run_count' => 3,
            ]);
            $predecessor = $this->liveRunRow($instance, 1, RunStatus::Completed);
            $this->recordStarted($predecessor, null);
            $successors = [];
            foreach ([$first, $second] as [$runNumber, $status]) {
                $successors[$runNumber] = $this->liveRunRow($instance, $runNumber, $status);
                $this->recordStarted($successors[$runNumber], $predecessor->id);
            }

            $this->assertSame(
                $successors[$expected]->id,
                CurrentRunResolver::forInstance($instance->fresh())?->id,
                sprintf('successors written as run %d then run %d', $first[0], $second[0]),
            );
            $this->assertSame(
                $successors[$expected]->id,
                CurrentRunResolver::forInstance($instance->fresh(), lockForUpdate: true)?->id,
            );
        }
    }

    public function testImportRefusesAnInstanceWhoseCurrentRunIsMissing(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 2, status: RunStatus::Waiting);
        $this->liveRunTarget($bundle, runNumber: null, status: RunStatus::Running);
        $missingRunId = (string) Str::ulid();
        WorkflowInstance::query()->whereKey($bundle['workflow']['instance_id'])->update([
            'current_run_id' => $missingRunId,
            'run_count' => 1,
        ]);
        $before = $this->liveRunStateSnapshot();

        $this->assertRefusedInDryRunAndWrite($bundle, 'target.current_run_missing', $missingRunId, $before);
    }

    public function testImportRefusesAnInstanceWhosePointerNamesAnotherInstancesRun(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 2, status: RunStatus::Waiting);
        $this->liveRunTarget($bundle, runNumber: null, status: RunStatus::Running);
        $other = WorkflowInstance::query()->create([
            'id' => 'live-run-other-' . Str::lower((string) Str::ulid()),
            'workflow_class' => 'App\\Workflows\\LiveRunImportWorkflow',
            'workflow_type' => 'orders.live-run-import',
            'namespace' => self::LIVE_RUN_NAMESPACE,
            'run_count' => 1,
        ]);
        $foreign = $this->liveRunRow($other, 1, RunStatus::Completed);
        WorkflowInstance::query()->whereKey($bundle['workflow']['instance_id'])->update([
            'current_run_id' => $foreign->id,
            'run_count' => 1,
        ]);
        $before = $this->liveRunStateSnapshot();

        $this->assertRefusedInDryRunAndWrite($bundle, 'target.current_run_changed', 'Retry the import', $before);
    }

    public function testImportRefusesAClosedRunThatLeavesAHigherClosedRunResolved(): void
    {
        // Closed run 3 already outranks live current run 2, so adding closed
        // run 1 leaves run resolution selecting run 3 (#1361).
        $bundle = $this->liveRunSourceBundle(runNumber: 1, status: RunStatus::Completed, successor: true);
        $live = $this->liveRunTarget($bundle, runNumber: 2, status: RunStatus::Running);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $instance = WorkflowInstance::query()->findOrFail($live->workflow_instance_id);
        $this->liveRunRow($instance, 3, RunStatus::Completed);
        $before = $this->liveRunStateSnapshot();

        $this->assertRefusedInDryRunAndWrite($bundle, 'target.live_current_run', $live->id, $before);
    }

    public function testALineageTailThatReusesAClosedRunNumberIsRefusedAsDisplacingTheLiveRun(): void
    {
        // The bundle reuses closed run 1's number and continues from live run
        // 3. The target rule answers before the run-number constraint, in the
        // dry run and the write, as the native Server does (#1361).
        $liveRunId = (string) Str::ulid();
        $bundle = $this->liveRunSourceBundle(
            runNumber: 1,
            status: RunStatus::Completed,
            successor: true,
            continuedFromRunId: $liveRunId,
        );
        $live = $this->liveRunTarget($bundle, runNumber: 3, status: RunStatus::Running, runId: $liveRunId);
        $this->assertInstanceOf(WorkflowRun::class, $live);
        $this->liveRunRow(WorkflowInstance::query()->findOrFail($live->workflow_instance_id), 1, RunStatus::Completed);
        $before = $this->liveRunStateSnapshot();

        $this->assertRefusedInDryRunAndWrite($bundle, 'target.live_current_run', $live->id, $before);
    }

    public function testImportRefusesAReusedRunNumberInADryRunAndTheWrite(): void
    {
        // No live run is displaced, but closed run 1 already has the number.
        $bundle = $this->liveRunSourceBundle(runNumber: 1, status: RunStatus::Completed, successor: true);
        $closed = $this->liveRunTarget($bundle, runNumber: 1, status: RunStatus::Completed);
        $this->assertInstanceOf(WorkflowRun::class, $closed);
        $before = $this->liveRunStateSnapshot();

        $this->assertRefusedInDryRunAndWrite($bundle, 'target.run_number_conflict', $closed->id, $before);
    }

    public function testImportRefusesALiveRunThatRunResolutionWouldNotSelect(): void
    {
        // A live run imported as current beside a higher closed run would be
        // the pointer's run while resolution selects the closed run (#1361).
        $bundle = $this->liveRunSourceBundle(runNumber: 2, status: RunStatus::Waiting);
        $closed = $this->liveRunTarget($bundle, runNumber: 3, status: RunStatus::Completed);
        $this->assertInstanceOf(WorkflowRun::class, $closed);
        $before = $this->liveRunStateSnapshot();

        $this->assertRefusedInDryRunAndWrite($bundle, 'target.live_current_run', $closed->id, $before);
    }

    public function testImportRefusesWhenTheCurrentRunChangesWhileItLocks(): void
    {
        $bundle = $this->liveRunSourceBundle(runNumber: 2, status: RunStatus::Waiting);
        $this->liveRunTarget($bundle, runNumber: null, status: RunStatus::Running);
        $before = $this->liveRunStateSnapshot();
        $raced = false;
        DB::listen(static function ($query) use (&$raced, $bundle): void {
            // Act right after the import has locked the instance's runs and
            // before it locks the instance, as a concurrent start would.
            if ($raced || DB::transactionLevel() === 0
                || preg_match(
                    '/run_number\W+status\W+started_at\W+created_at\W+from\W+workflow_runs/',
                    $query->sql
                ) !== 1) {
                return;
            }
            $raced = true;
            $started = WorkflowRun::query()->create([
                'id' => (string) Str::ulid(),
                'workflow_instance_id' => $bundle['workflow']['instance_id'],
                'run_number' => 1,
                'workflow_class' => $bundle['workflow']['workflow_class'],
                'workflow_type' => $bundle['workflow']['workflow_type'],
                'namespace' => self::LIVE_RUN_NAMESPACE,
                'status' => RunStatus::Pending->value,
                'payload_codec' => CodecRegistry::defaultCodec(),
            ]);
            WorkflowInstance::query()->whereKey($bundle['workflow']['instance_id'])->update([
                'current_run_id' => $started->id,
                'run_count' => 1,
            ]);
        });

        $report = $this->importLiveRunBundle($bundle);

        $this->assertTrue($raced);
        $this->assertSame('rejected', $report['status']);
        $this->assertSame(['target.current_run_changed'], array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($before, $this->liveRunStateSnapshot());
    }

    public function testCurrentRunPointerRepairNeverMovesAwayFromALiveRun(): void
    {
        [$instance, $pointed, $resolved] = $this->inconsistentPointer(RunStatus::Running);
        $this->assertSame($resolved->id, CurrentRunResolver::forInstance($instance)?->id);
        $before = $this->liveRunStateSnapshot();

        try {
            CurrentRunResolver::syncPointer($instance, $resolved);
            $this->fail('Pointer repair must not leave a live run outside the current-run checks.');
        } catch (LogicException $error) {
            $this->assertSame('workflow_instance_current_run_live', $error->getMessage());
        }

        $this->assertSame($before, $this->liveRunStateSnapshot());
        $this->assertSame($pointed->id, $instance->fresh()->current_run_id);
    }

    public function testCurrentRunPointerRepairStillMovesAwayFromAClosedRun(): void
    {
        [$instance, , $resolved] = $this->inconsistentPointer(RunStatus::Failed);

        CurrentRunResolver::syncPointer($instance, $resolved);

        $this->assertSame($resolved->id, $instance->fresh()->current_run_id);
        $this->assertSame(2, (int) $instance->fresh()->run_count);
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, list<array<string, mixed>>> $before
     */
    private function assertRefusedInDryRunAndWrite(array $bundle, string $rule, string $text, array $before): void
    {
        foreach ([true, false] as $dryRun) {
            $report = $this->importLiveRunBundle($bundle, $dryRun);

            $this->assertSame('rejected', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
            $this->assertSame([$rule], array_column($report['eligibility']['errors'], 'rule'));
            $this->assertStringContainsString($text, $report['eligibility']['errors'][0]['message']);
            $this->assertSame(0, array_sum($report['rows']));
            $this->assertSame($before, $this->liveRunStateSnapshot());
        }
    }

    /**
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function importLiveRunBundle(array $bundle, bool $dryRun = false): array
    {
        return EmbeddedV2HistoryImport::import($bundle, [
            'dry_run' => $dryRun,
            'namespace' => self::LIVE_RUN_NAMESPACE,
        ]);
    }

    /**
     * Export one run of a fresh source instance, then remove the source rows.
     *
     * @return array<string, mixed>
     */
    private function liveRunSourceBundle(
        int $runNumber,
        RunStatus $status,
        bool $successor = false,
        ?string $continuedFromRunId = null,
        ?string $laterStartedFromRunId = null,
        ?string $retryOfRunId = null,
        bool $withConditionClock = false,
    ): array {
        config()
            ->set('workflows.v2.all_namespaces', true);
        $instance = WorkflowInstance::query()->create([
            'id' => 'live-run-import-' . Str::lower((string) Str::ulid()),
            'workflow_class' => 'App\\Workflows\\LiveRunImportWorkflow',
            'workflow_type' => 'orders.live-run-import',
            'namespace' => self::LIVE_RUN_NAMESPACE,
            'run_count' => $runNumber + ($successor ? 1 : 0),
            'started_at' => now()
                ->subMinutes(10),
        ]);
        $run = $this->liveRunRow($instance, $runNumber, $status);
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $instance->workflow_class,
            'workflow_type' => $instance->workflow_type,
            ...($continuedFromRunId === null ? [] : [
                'continued_from_run_id' => $continuedFromRunId,
            ]),
            ...($retryOfRunId === null ? [] : [
                'retry_of_child_workflow_run_id' => $retryOfRunId,
            ]),
        ]);
        if ($laterStartedFromRunId !== null) {
            $this->recordStarted($run, $laterStartedFromRunId);
        }
        if ($withConditionClock) {
            WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitOpened, [
                'sequence' => 1,
                'condition_wait_id' => 'embedded-approval',
            ]);
            WorkflowHistoryEvent::record($run, HistoryEventType::ConditionWaitSatisfied, [
                'sequence' => 1,
                'condition_wait_id' => 'embedded-approval',
                'condition_wait_resolution_clock' => [
                    'schema' => 'durable-workflow.condition-wait-resolution-clock/v1',
                    'resolved_at' => now()
                        ->toJSON(),
                ],
            ]);
        }
        if ($status->isTerminal()) {
            WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowCompleted, [
                'output' => null,
            ]);
        }
        $current = $successor
            ? $this->liveRunRow($instance, $runNumber + 1, RunStatus::Completed)
            : $run;
        $instance->forceFill([
            'current_run_id' => $current->id,
        ])->save();

        $bundle = HistoryExport::forRun($run->fresh());

        foreach (['workflow_history_events', 'workflow_runs', 'workflow_instances'] as $table) {
            DB::table($table)->delete();
        }

        return $bundle;
    }

    /**
     * Prepare the target instance with one existing run, or none for a null run number.
     *
     * @param array<string, mixed> $bundle
     */
    private function liveRunTarget(
        array $bundle,
        ?int $runNumber,
        RunStatus $status,
        ?string $runId = null,
    ): ?WorkflowRun {
        $instance = WorkflowInstance::query()->create([
            'id' => $bundle['workflow']['instance_id'],
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'namespace' => self::LIVE_RUN_NAMESPACE,
            'run_count' => $runNumber ?? 0,
        ]);

        if ($runNumber === null) {
            return null;
        }

        $run = $this->liveRunRow($instance, $runNumber, $status, $runId);
        $instance->forceFill([
            'current_run_id' => $run->id,
        ])->save();

        return $run;
    }

    /**
     * The pointer names run 1 while run resolution selects the closed run 2.
     *
     * @return array{WorkflowInstance, WorkflowRun, WorkflowRun}
     */
    private function inconsistentPointer(RunStatus $pointedStatus): array
    {
        config()
            ->set('workflows.v2.all_namespaces', true);
        $instance = WorkflowInstance::query()->create([
            'id' => 'live-run-pointer-' . Str::lower((string) Str::ulid()),
            'workflow_class' => 'App\\Workflows\\LiveRunImportWorkflow',
            'workflow_type' => 'orders.live-run-import',
            'namespace' => self::LIVE_RUN_NAMESPACE,
            'run_count' => 2,
        ]);
        $pointed = $this->liveRunRow($instance, 1, $pointedStatus);
        $resolved = $this->liveRunRow($instance, 2, RunStatus::Completed);
        $instance->forceFill([
            'current_run_id' => $pointed->id,
        ])->save();

        return [$instance->fresh(), $pointed, $resolved];
    }

    private function liveRunRow(
        WorkflowInstance $instance,
        int $runNumber,
        RunStatus $status,
        ?string $id = null,
    ): WorkflowRun {
        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->create([
            'id' => $id ?? (string) Str::ulid(),
            'workflow_instance_id' => $instance->id,
            'run_number' => $runNumber,
            'workflow_class' => $instance->workflow_class,
            'workflow_type' => $instance->workflow_type,
            'namespace' => self::LIVE_RUN_NAMESPACE,
            'status' => $status->value,
            'payload_codec' => CodecRegistry::defaultCodec(),
            'started_at' => now()
                ->subMinutes(10 - $runNumber),
            'closed_at' => $status->isTerminal() ? now()
                ->subMinutes(9 - $runNumber) : null,
            'last_progress_at' => now()
                ->subMinute(),
        ]);

        return $run;
    }

    private function recordStarted(WorkflowRun $run, ?string $continuedFromRunId): void
    {
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => $run->workflow_class,
            'workflow_type' => $run->workflow_type,
            ...($continuedFromRunId === null ? [] : [
                'continued_from_run_id' => $continuedFromRunId,
            ]),
        ]);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function liveRunStateSnapshot(): array
    {
        $snapshot = [];
        foreach (['workflow_instances', 'workflow_runs', 'workflow_history_events', 'workflow_tasks',
            'workflow_run_summaries'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all();
        }

        return $snapshot;
    }
}
