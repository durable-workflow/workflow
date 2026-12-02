<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\TestCase;
use Workflow\Serializers\Serializer;
use Workflow\V2\Contracts\WorkflowTaskBridge;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

final class CoalescedBridgeChildProbeTest extends TestCase
{
    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }

    public function testServiceWorkerSubmitsACompletionWithManyChildren(): void
    {
        Queue::fake();
        $active = false;
        $queryCount = 0;
        $sqlSeconds = 0.0;
        $queryGroups = [];
        DB::listen(static function (QueryExecuted $event) use (&$active, &$queryCount, &$sqlSeconds, &$queryGroups): void {
            if ($active) {
                $queryCount++;
                $sqlSeconds += $event->time / 1000;
                if (preg_match('/^(select|update|insert|delete)\b/i', $event->sql, $verb)
                    && preg_match('/(?:\bfrom\b|\binto\b|^update)\s+["`]?([_a-z0-9]+)/i', $event->sql, $table)) {
                    $key = strtolower($verb[1]) . ' ' . $table[1];
                    if (preg_match('/^select count\(\*\)/i', $event->sql)) {
                        $key .= ' count';
                    }
                    $queryGroups[$key]['count'] = ($queryGroups[$key]['count'] ?? 0) + 1;
                    $queryGroups[$key]['seconds'] = ($queryGroups[$key]['seconds'] ?? 0.0) + $event->time / 1000;
                }
            }
        });

        foreach (explode(',', getenv('BRIDGE_WIDTHS') ?: '3,100,300,600') as $widthText) {
            $width = (int) $widthText;
            $parent = WorkflowInstance::query()->create([
                'workflow_class' => TestGreetingWorkflow::class,
                'workflow_type' => 'test-greeting-workflow',
                'run_count' => 1,
                'reserved_at' => now()->subSecond(),
                'started_at' => now()->subSecond(),
            ]);
            $run = WorkflowRun::query()->create([
                'workflow_instance_id' => $parent->id,
                'run_number' => 1,
                'workflow_class' => TestGreetingWorkflow::class,
                'workflow_type' => 'test-greeting-workflow',
                'status' => RunStatus::Waiting->value,
                'arguments' => Serializer::serialize(['Taylor']),
                'connection' => 'redis',
                'queue' => 'default',
                'compatibility' => 'build-a',
                'started_at' => now()->subSecond(),
                'last_progress_at' => now()->subSecond(),
            ]);
            $parent->forceFill(['current_run_id' => $run->id])->save();
            $task = WorkflowTask::query()->create([
                'workflow_run_id' => $run->id,
                'task_type' => TaskType::Workflow->value,
                'status' => TaskStatus::Leased->value,
                'available_at' => now()->subSecond(),
                'payload' => [],
                'connection' => 'redis',
                'queue' => 'default',
                'compatibility' => 'build-a',
                'lease_owner' => 'service-worker-fixture',
                'lease_expires_at' => now()->addMinutes(8),
            ]);
            $commands = [];
            for ($position = 0; $position < $width; $position++) {
                $entry = [
                    'parallel_group_id' => "parallel-children:1:$width",
                    'parallel_group_kind' => 'child',
                    'parallel_group_base_sequence' => 1,
                    'parallel_group_size' => $width,
                    'parallel_group_index' => $position,
                ];
                $commands[] = [
                    'type' => 'start_child_workflow',
                    'workflow_type' => 'test-greeting-workflow',
                    'parent_close_policy' => 'terminate',
                    'arguments' => Serializer::serialize([str_repeat(chr(97 + $position % 26), 1024)]),
                    ...$entry,
                    'parallel_group_path' => [$entry],
                ];
            }

            $queryGroups = [];
            $queryCount = 0;
            $sqlSeconds = 0.0;
            $active = true;
            $started = hrtime(true);
            $result = \Workflow\V2\Support\TaskDispatcher::coalescingRunSummaries(
                fn () => $this->app->make(WorkflowTaskBridge::class)->complete($task->id, $commands)
            );
            $wall = (hrtime(true) - $started) / 1_000_000_000;
            $active = false;
            uasort($queryGroups, static fn ($a, $b): int => $b['seconds'] <=> $a['seconds']);
            fwrite(STDOUT, json_encode([
                'width' => $width,
                'wall_seconds' => round($wall, 3),
                'query_count' => $queryCount,
                'sql_seconds' => round($sqlSeconds, 3),
                'most_expensive' => array_slice($queryGroups, 0, 8, true),
                'completed' => $result['completed'],
                'reason' => $result['reason'] ?? null,
            ], JSON_THROW_ON_ERROR) . "\n");
            $this->assertTrue($result['completed'], $result['reason'] ?? '');
            $this->assertCount($width, $result['created_task_ids']);
            $this->assertSame($width, WorkflowLink::query()->where('parent_workflow_run_id', $run->id)->count());
            $this->assertSame($width, WorkflowHistoryEvent::query()->where('workflow_run_id', $run->id)
                ->where('event_type', HistoryEventType::ChildRunStarted->value)->count());

            if (getenv('BRIDGE_PARENT_CLOSE') !== '1') {
                continue;
            }
            $closeTask = $task->replicate(['id', 'created_at', 'updated_at']);
            $closeTask->forceFill([
                'status' => TaskStatus::Leased->value,
                'lease_owner' => 'service-worker-fixture',
                'lease_expires_at' => now()->addMinutes(8),
            ])->save();
            $queryGroups = [];
            $queryCount = 0;
            $sqlSeconds = 0.0;
            $active = true;
            $started = hrtime(true);
            $closed = $this->app->make(WorkflowTaskBridge::class)->complete($closeTask->id, [[
                'type' => 'complete_workflow',
                'result' => Serializer::serialize('finished'),
            ]]);
            $wall = (hrtime(true) - $started) / 1_000_000_000;
            $active = false;
            uasort($queryGroups, static fn ($a, $b): int => $b['seconds'] <=> $a['seconds']);
            fwrite(STDOUT, json_encode([
                'close_width' => $width,
                'wall_seconds' => round($wall, 3),
                'query_count' => $queryCount,
                'sql_seconds' => round($sqlSeconds, 3),
                'most_expensive' => array_slice($queryGroups, 0, 8, true),
                'completed' => $closed['completed'],
                'reason' => $closed['reason'] ?? null,
            ], JSON_THROW_ON_ERROR) . "\n");
            $this->assertTrue($closed['completed'], $closed['reason'] ?? '');
            $this->assertSame($width, WorkflowRun::query()->whereIn('id', WorkflowLink::query()
                ->select('child_workflow_run_id')->where('parent_workflow_run_id', $run->id))
                ->where('status', RunStatus::Terminated->value)->count());
        }
    }
}
