<?php
declare(strict_types=1);

namespace Tests\Performance;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\V2\TestFanOutPayloadChildWorkflow;
use Tests\TestCase;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\WorkflowStub;

final class SchedulingOnlyFanOutTest extends TestCase
{
    public function testOneThousandChildStartsInOneWorkflowTurn(): void
    {
        Queue::fake();
        $workflow = WorkflowStub::make(TestFanOutPayloadChildWorkflow::class, 'scheduling-only-fanout');
        $workflow->start(1_000, 10_240);
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $task = WorkflowTask::query()->where('workflow_run_id', $parent->id)->sole();
        $queries = 0;
        $sqlTime = 0.0;
        $shapes = [];
        $stacks = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries, &$sqlTime, &$shapes, &$stacks): void {
            ++$queries;
            $sqlTime += $query->time;
            $sql = preg_replace('/\b(?:trans|laravel_reserved_)\d+\b/', '?', $query->sql);
            if (! is_string($sql)) {
                return;
            }
            $shapes[$sql] ??= ['calls' => 0, 'sql_ms' => 0.0];
            ++$shapes[$sql]['calls'];
            $shapes[$sql]['sql_ms'] += $query->time;
            if (isset($stacks[$sql]) || $shapes[$sql]['calls'] !== 20) {
                return;
            }
            $stacks[$sql] = [];
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $file = $frame['file'] ?? '';
                if (str_starts_with($file, '/app/src/')) {
                    $stacks[$sql][] = substr($file, 5) . ':' . $frame['line'];
                }
            }
        });

        $before = hrtime(true);
        $job = new RunWorkflowTask($task->id);
        $this->app->call([$job, 'handle']);
        $seconds = (hrtime(true) - $before) / 1_000_000_000;
        fwrite(STDOUT, 'SCHEDULING ' . json_encode([
            'seconds' => $seconds, 'queries' => $queries, 'sql_seconds' => $sqlTime / 1_000,
        ], JSON_THROW_ON_ERROR) . "\n");

        fwrite(STDOUT, 'CHILD_PHASES ' . json_encode(
            array_map(static fn (int $ns): float => $ns / 1_000_000_000, $GLOBALS['generalChildNs'] ?? []),
            JSON_THROW_ON_ERROR,
        ) . "\n");

        uasort($shapes, static fn (array $a, array $b): int => $b['sql_ms'] <=> $a['sql_ms']);
        foreach (array_slice($shapes, 0, 35, true) as $sql => $shape) {
            if (isset($stacks[$sql])) {
                fwrite(STDOUT, 'CALLSITE ' . json_encode([$shape['calls'], substr($sql, 0, 70), $stacks[$sql]], JSON_THROW_ON_ERROR) . "\n");
            }
            fwrite(STDOUT, 'QUERY_SHAPE '.json_encode([$shape['calls'], round($shape['sql_ms'], 1), $sql], JSON_THROW_ON_ERROR)."\n");
        }

        $this->assertSame(RunStatus::Waiting, $parent->refresh()->status);
        $this->assertSame(TaskStatus::Completed, $task->refresh()->status);
        $children = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id)->pluck('child_workflow_run_id');
        $this->assertCount(1_000, $children->unique());
        $this->assertSame(1_000, WorkflowHistoryEvent::query()->where('workflow_run_id', $parent->id)
            ->where('event_type', HistoryEventType::ChildRunStarted)->count());
        $this->assertSame(1_000, WorkflowTask::query()->whereIn('workflow_run_id', $children)
            ->where('status', TaskStatus::Ready)->count());
    }

    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }
}
