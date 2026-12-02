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
use Workflow\V2\Support\WorkflowExecutionProfile;
use Workflow\V2\TaskWatchdog;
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
        $turns = [];
        $scheduled = 0;
        $killed = false;
        while ($task instanceof WorkflowTask) {
            if (! $killed && $scheduled === 512 && getenv('GENERAL_BOUNDED_KILL') === '1') {
                DB::purge();
                $pid = pcntl_fork();
                $this->assertNotSame(-1, $pid);
                if ($pid === 0) {
                    DB::reconnect();
                    $attemptedInserts = 0;
                    DB::listen(static function (QueryExecuted $query) use (&$attemptedInserts): void {
                        if (str_contains($query->sql, 'insert into `workflow_history_events`')
                            && in_array(HistoryEventType::ChildRunStarted->value, $query->bindings, true)
                            && ++$attemptedInserts === 3) {
                            if ($query->connection->transactionLevel() < 1) {
                                exit(46);
                            }
                            posix_kill(posix_getpid(), SIGKILL);
                        }
                    });
                    $this->app->call([new RunWorkflowTask($task->id), 'handle']);
                    exit(47);
                }
                $this->assertSame($pid, pcntl_waitpid($pid, $status));
                $this->assertTrue(pcntl_wifsignaled($status));
                $this->assertSame(SIGKILL, pcntl_wtermsig($status));
                DB::reconnect();
                $this->assertSame(512, WorkflowLink::query()->where('parent_workflow_run_id', $parent->id)->count());
                $this->assertSame(TaskStatus::Leased, $task->refresh()->status);
                $task->forceFill(['lease_expires_at' => now()->subSecond()])->save();
                $repair = TaskWatchdog::runPass(runIds: [(string) $parent->id]);
                fwrite(STDOUT, 'REPAIR ' . json_encode(array_filter($repair, 'is_int'), JSON_THROW_ON_ERROR) . "\n");
                $this->assertSame(TaskStatus::Ready, $task->refresh()->status);
                $this->assertSame(1, $task->lost_lease_count);
                $killed = true;
                fwrite(STDOUT, "KILL verified SIGKILL, rollback and watchdog repair at 512 children\n");
            }
            $turnStart = hrtime(true);
            $job = new RunWorkflowTask($task->id);
            $profile = new WorkflowExecutionProfile();
            $profile->collect(fn () => $this->app->call([$job, 'handle']));
            $snapshot = $profile->snapshot();
            $this->assertTrue($snapshot['balanced']);
            $phases = array_map(static fn (array $phase): array => [
                'wall' => round($phase['wall_ns'] / 1_000_000_000, 4),
                'cpu' => round($phase['cpu_us'] / 1_000_000, 4),
            ], $snapshot['phases']);
            fwrite(STDOUT, 'TURN_PROFILE ' . json_encode(['prior' => $scheduled, 'phases' => $phases], JSON_THROW_ON_ERROR) . "\n");
            $count = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id)->count();
            $turns[] = ['seconds' => (hrtime(true) - $turnStart) / 1_000_000_000, 'children' => $count - $scheduled];
            $scheduled = $count;
            $this->assertSame(TaskStatus::Completed, $task->refresh()->status);
            $task = WorkflowTask::query()->where('workflow_run_id', $parent->id)->where('status', TaskStatus::Ready)->first();
            $this->assertLessThan(15, count($turns), 'The scheduling pass failed to make progress.');
        }
        fwrite(STDOUT, 'BOUNDED ' . json_encode($turns, JSON_THROW_ON_ERROR) . "\n");
        $this->assertGreaterThan(1, count($turns));
        $this->assertLessThanOrEqual(256, max(array_column($turns, 'children')));
        $seconds = (hrtime(true) - $before) / 1_000_000_000;
        fwrite(STDOUT, 'SCHEDULING ' . json_encode([
            'seconds' => $seconds, 'queries' => $queries, 'sql_seconds' => $sqlTime / 1_000,
        ], JSON_THROW_ON_ERROR) . "\n");

        uasort($shapes, static fn (array $a, array $b): int => $b['sql_ms'] <=> $a['sql_ms']);
        foreach (array_slice($shapes, 0, 35, true) as $sql => $shape) {
            if (isset($stacks[$sql])) {
                fwrite(STDOUT, 'CALLSITE ' . json_encode([$shape['calls'], substr($sql, 0, 70), $stacks[$sql]], JSON_THROW_ON_ERROR) . "\n");
            }
            fwrite(STDOUT, 'QUERY_SHAPE '.json_encode([$shape['calls'], round($shape['sql_ms'], 1), $sql], JSON_THROW_ON_ERROR)."\n");
        }

        $this->assertSame(RunStatus::Waiting, $parent->refresh()->status);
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
