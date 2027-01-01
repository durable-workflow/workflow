<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\TestCase;
use Workflow\Serializers\Serializer;
use Workflow\V2\Contracts\OperatorObservabilityRepository;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunLineageEntry;
use Workflow\V2\Models\WorkflowRunTimerEntry;
use Workflow\V2\Models\WorkflowRunWait;
use Workflow\V2\Models\WorkflowTimelineEntry;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\Support\HealthCheck;
use Workflow\V2\Support\RunSummaryProjector;
use Workflow\V2\Support\WorkflowRunRetentionCleanup;
use Workflow\V2\WorkflowStub;

/** What the check of the projections reads, and when it warns (waterline#424). */
final class HealthCheckProjectionsTest extends TestCase
{
    public function testHealthAndMetricsDoNotReadClosedRuns(): void
    {
        $read = [];
        foreach ([WorkflowRun::class, WorkflowHistoryEvent::class] as $model) {
            $model::retrieved(static function () use (&$read, $model): void {
                $read[] = $model;
            });
        }
        $reads = [
            'health' => static fn (): array => HealthCheck::snapshot(),
            'metrics' => static fn (): array => app(OperatorObservabilityRepository::class)->metrics(),
        ];

        $this->closedRuns(5);
        $few = array_map($this->queries(...), $reads);
        $this->closedRuns(40);
        $read = [];
        $many = array_map($this->queries(...), $reads);

        $this->assertSame($few, $many);
        $this->assertSame([], $read);
        $this->assertWarnsOf([]);
    }

    public function testTheCommandLoadsTheRunsInBatches(): void
    {
        $audit = function (): void {
            $this->artisan('workflow:v2:rebuild-projections --needs-rebuild --dry-run')
                ->expectsOutputToContain('Would rebuild 0 run-summary projection row(s).')
                ->assertSuccessful()
                ->run();
        };

        $this->closedRuns(5);
        $few = $this->queries($audit);
        $this->closedRuns(40);

        $this->assertSame($few, $this->queries($audit));
    }

    /**
     * @param array<string, int> $expected
     */
    #[DataProvider('damages')]
    public function testEachWarningGoesAfterTheCommandThatItNames(string $damage, array $expected): void
    {
        $this->closedRuns(1);
        $this->assertWarnsOf([]);

        match ($damage) {
            'old timer row' => WorkflowRunTimerEntry::query()->firstOrFail()->forceFill([
                'schema_version' => WorkflowRunTimerEntry::CURRENT_SCHEMA_VERSION - 1,
            ])->save(),
            'wait without run' => WorkflowRunWait::query()->firstOrFail()->forceFill([
                'workflow_run_id' => 'gone',
            ])->save(),
            'timer without run' => WorkflowRunTimerEntry::query()->firstOrFail()->forceFill([
                'workflow_run_id' => 'gone',
            ])->save(),
            'lineage without run' => WorkflowRunLineageEntry::query()->firstOrFail()->forceFill([
                'workflow_run_id' => 'gone',
            ])->save(),
            'timeline row without event' => WorkflowTimelineEntry::query()->firstOrFail()->forceFill([
                'history_event_id' => 'gone',
            ])->save(),
        };
        $message = $this->assertWarnsOf($expected);

        $this->assertSame(1, preg_match('/`php artisan (workflow:v2:rebuild-projections [^`]+)`/', $message, $command));
        $this->artisan($command[1])
            ->assertSuccessful()
            ->run();
        $this->assertWarnsOf([]);
    }

    public static function damages(): iterable
    {
        yield 'timeline row without event' => ['timeline row without event', [
            'timeline_orphaned' => 1,
            'timeline_missing_history_events' => 1,
        ]];
        yield 'old timer row' => [
            'old timer row', [
                'timer_schema_version_mismatch_rows' => 1,
            ]];
        yield 'wait without run' => [
            'wait without run', [
                'run_waits_orphaned' => 1,
            ]];
        yield 'timer without run' => [
            'timer without run', [
                'timer_orphaned' => 1,
            ]];
        yield 'lineage without run' => [
            'lineage without run', [
                'lineage_orphaned' => 1,
            ]];
    }

    public function testEveryTypeOfEventHasItsTimelineRow(): void
    {
        $run = $this->closedRun();
        foreach (HistoryEventType::cases() as $type) {
            WorkflowHistoryEvent::query()->create([
                'workflow_run_id' => $run->id,
                'sequence' => WorkflowHistoryEvent::query()->max('sequence') + 1,
                'event_type' => $type->value,
                'payload' => [],
                'recorded_at' => now(),
            ]);
        }
        RunSummaryProjector::project($run->fresh());

        $this->assertWarnsOf([]);
    }

    public function testAPrunedRunIsNoReasonToWarn(): void
    {
        $this->closedRuns(1);
        foreach (WorkflowRun::query()->get() as $run) {
            WorkflowRunRetentionCleanup::pruneRun($run);
        }

        $this->assertSame(0, WorkflowHistoryEvent::query()->count());
        $this->assertWarnsOf([]);
    }

    public function testARunThatWaitsForItsFirstWorkerIsNoReasonToWarn(): void
    {
        config()
            ->set('queue.default', 'redis');
        Queue::fake();
        WorkflowStub::make(TestGreetingWorkflow::class)->start('World');

        // The library itself writes no wait row for a ready workflow task, and the timeline rows only with its first one.
        $this->assertWarnsOf([
            'run_waits_missing_current_open_waits' => 1,
            'timeline_missing_history_events' => 2,
        ], 'ok');
    }

    /**
     * @param array<string, int> $expected
     */
    private function assertWarnsOf(array $expected, ?string $status = null): string
    {
        $check = collect(HealthCheck::snapshot()['checks'])->firstWhere('name', 'selected_run_projections');
        $this->assertSame(
            $expected,
            array_filter($check['data'], static fn (mixed $value): bool => is_int($value) && $value > 0)
        );
        $this->assertSame($status ?? ($expected === [] ? 'ok' : 'warning'), $check['status']);

        return $check['message'];
    }

    private function queries(callable $read): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    /**
     * Each with a child, and something in every table that a check compares with the history. The command reads 100 runs
     * at a time.
     */
    private function closedRuns(int $count): void
    {
        for ($index = 0; $index < $count; ++$index) {
            $run = $this->closedRun();
            $child = $this->closedRun([
                'parent_workflow_instance_id' => $run->workflow_instance_id,
                'parent_workflow_run_id' => $run->id,
                'parent_sequence' => 3,
                'child_call_id' => 'call-' . $run->id,
            ]);
            $failure = WorkflowFailure::query()->create([
                'workflow_run_id' => $run->id,
                'source_kind' => 'update',
                'source_id' => 'update',
                'propagation_kind' => 'update',
                'failure_category' => 'application',
                'non_retryable' => false,
                'handled' => true,
                'exception_class' => 'RuntimeException',
                'message' => 'Refused',
                'file' => 'fixture.php',
                'line' => 1,
                'trace_preview' => '',
            ]);
            $command = WorkflowCommand::record($run->instance, $run, [
                'command_type' => 'update',
                'target_scope' => 'instance',
                'payload_codec' => 'avro',
                'payload' => Serializer::serialize([
                    'name' => 'approve',
                ]),
                'source' => 'api',
                'status' => 'accepted',
                'accepted_at' => now(),
            ]);
            WorkflowUpdate::query()->create([
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $run->workflow_instance_id,
                'workflow_run_id' => $run->id,
                'command_sequence' => $command->command_sequence,
                'update_name' => 'approve',
                'status' => 'failed',
                'failure_id' => $failure->id,
                'payload_codec' => 'avro',
                'arguments' => Serializer::serialize([]),
                'accepted_at' => now(),
                'closed_at' => now(),
            ]);
            ActivityExecution::query()->create([
                'workflow_run_id' => $run->id,
                'sequence' => 1,
                'activity_class' => 'Activity',
                'activity_type' => 'activity.test',
                'status' => 'completed',
                'arguments' => serialize([]),
                'attempt_count' => 1,
                'closed_at' => now(),
            ]);
            WorkflowTimer::query()->create([
                'workflow_run_id' => $run->id,
                'sequence' => 2,
                'status' => 'fired',
                'delay_seconds' => 1,
                'fire_at' => now(),
                'fired_at' => now(),
            ]);
            WorkflowLink::query()->create([
                'link_type' => 'child_workflow',
                'sequence' => 3,
                'parent_workflow_instance_id' => $run->workflow_instance_id,
                'parent_workflow_run_id' => $run->id,
                'child_workflow_instance_id' => $child->workflow_instance_id,
                'child_workflow_run_id' => $child->id,
                'is_primary_parent' => true,
            ]);
            foreach ([
                [HistoryEventType::ActivityScheduled, 1, []],
                [HistoryEventType::ActivityCompleted, 1, []],
                [HistoryEventType::TimerScheduled, 2, [
                    'timer_id' => 'timer-' . $run->id,
                    'delay_seconds' => 1,
                ]],
                [HistoryEventType::TimerFired, 2, [
                    'timer_id' => 'timer-' . $run->id,
                ]],
                [HistoryEventType::ChildWorkflowScheduled, 3, $childCall = [
                    'child_call_id' => 'call-' . $run->id,
                    'child_workflow_instance_id' => $child->workflow_instance_id,
                    'child_workflow_run_id' => $child->id,
                ]],
                [HistoryEventType::ChildRunStarted, 3, $childCall],
                [HistoryEventType::ChildRunCompleted, 3, $childCall],
            ] as [$type, $sequence, $payload]) {
                WorkflowHistoryEvent::record($run, $type, [
                    'sequence' => $sequence,
                    ...$payload,
                ]);
            }
            foreach ([$run, $child] as $changed) {
                RunSummaryProjector::project($changed->fresh());
            }
        }
    }

    /**
     * @param array<string, mixed> $parent
     */
    private function closedRun(array $parent = []): WorkflowRun
    {
        $id = (string) Str::ulid();
        $instance = WorkflowInstance::query()->create([
            'id' => 'instance-' . $id,
            'workflow_class' => 'WorkflowClass',
            'workflow_type' => 'workflow.test',
            'run_count' => 1,
        ]);
        $run = WorkflowRun::query()->create([
            'id' => $id,
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => 'WorkflowClass',
            'workflow_type' => 'workflow.test',
            'status' => 'completed',
            'closed_reason' => 'completed',
            'started_at' => now()
                ->subMinute(),
            'closed_at' => now(),
            'last_progress_at' => now(),
        ]);
        $instance->forceFill([
            'current_run_id' => $run->id,
        ])->save();
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_type' => 'workflow.test',
            ...$parent,
        ]);
        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowCompleted, []);

        return $run;
    }
}
