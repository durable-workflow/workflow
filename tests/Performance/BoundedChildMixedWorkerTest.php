<?php

declare(strict_types=1);

namespace Tests\Performance;

use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Fixtures\V2\TestFanOutPayloadChildWorkflow;
use Tests\Fixtures\V2\TestStagedEarlyFailureWorkflow;
use Tests\TestCase;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\TaskWatchdog;
use Workflow\V2\WorkflowStub;
use Workflow\WorkflowOptions;

final class BoundedChildMixedWorkerTest extends TestCase
{
    public function testPublishedSourceCanConsumeAQueuedContinuation(): void
    {
        $workflow = WorkflowStub::make(TestFanOutPayloadChildWorkflow::class, 'separate-release-worker');
        $workflow->start(1_000, 10_240, new WorkflowOptions(connection: 'redis', queue: 'bounded-parent'));
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $transport = Queue::connection('redis');
        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertTrue($job->isDeleted());
        $this->assertSame(256, (clone $links)->count());
        $continuation = WorkflowTask::query()->where('workflow_run_id', $parent->id)
            ->where('status', TaskStatus::Ready->value)->sole();
        $this->assertSame('parallel_child_scheduling', $continuation->payload['resume_reason']);

        $worker = new Process([
            PHP_BINARY, '-d', 'memory_limit=768M', '-d', 'auto_prepend_file=/legacy/verify-worker-source.php',
            '/legacy/vendor/bin/testbench', 'queue:work', 'redis',
            '--queue=bounded-parent', '--once', '--no-interaction', '--sleep=0', '-v',
        ], '/legacy', ['APP_ENV' => 'testing', 'LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'error'], timeout: 55);
        $worker->run();
        fwrite(STDOUT, 'CURRENT_CONFIG:' . json_encode([
            'prefix' => config('database.redis.options.prefix'),
            'redis_db' => config('database.redis.default.database'),
            'redis_host' => config('database.redis.default.host'),
            'db_connection' => config('database.default'),
            'db_host' => config('database.connections.mysql.host'),
            'pending' => $transport->size('bounded-parent'),
        ], JSON_THROW_ON_ERROR) . "\n");
        preg_match('/^LEGACY_CONFIG:[^\r\n]+/m', $worker->getOutput(), $diagnostic);
        fwrite(STDOUT, ($diagnostic[0] ?? 'LEGACY_CONFIG_MISSING') . "\n");
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput() . $worker->getOutput());
        $this->assertStringContainsString('PUBLISHED_243_WORKER_SOURCE_VERIFIED', $worker->getOutput());
        $stderr = preg_replace('/(?:password|auth_token|credential)=[^\s,]+/i', 'credential=[redacted]', $worker->getErrorOutput());
        foreach (explode("\n", $stderr ?? '') as $line) {
            if (preg_match('/\b(ERROR:|production.ERROR|testing.ERROR|[A-Za-z]+Exception|PHP Fatal error)\b/', $line)) {
                fwrite(STDOUT, 'LEGACY_ERROR:' . substr($line, 0, 400) . "\n");
            }
        }
        foreach (explode("\n", $worker->getOutput()) as $line) {
            if (str_contains($line, 'RUNNING') || str_contains($line, 'FAIL') || str_contains($line, 'DONE')) {
                fwrite(STDOUT, 'LEGACY_JOB:' . substr($line, 0, 300) . "\n");
            }
        }
        $this->assertSame(TaskStatus::Completed, $continuation->refresh()->status);
        $this->assertSame(RunStatus::Waiting, $parent->refresh()->status);
        $this->assertSame(1_000, (clone $links)->count());
        $this->assertSame(1_000, (clone $links)->pluck('child_workflow_run_id')->unique()->count());
        $this->assertSame(1_000, $transport->size('default'));
        $this->assertSame(0, $transport->size('bounded-parent'));
    }

    public function testCurrentWorkerRecoversAContinuationAfterThePublishedWorkerRunsOutOfMemory(): void
    {
        $workflow = WorkflowStub::make(TestFanOutPayloadChildWorkflow::class, 'mixed-worker-heap-recovery');
        $workflow->start(1_000, 10_240, new WorkflowOptions(connection: 'redis', queue: 'bounded-parent'));
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $transport = Queue::connection('redis');

        $first = $transport->pop('bounded-parent');
        $this->assertNotNull($first);
        $first->fire();
        $this->assertTrue($first->isDeleted());
        $this->assertSame(256, (clone $links)->count());
        $continuation = WorkflowTask::query()->where('workflow_run_id', $parent->id)
            ->where('status', TaskStatus::Ready->value)->sole();

        $worker = new Process([
            PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'auto_prepend_file=/legacy/verify-worker-source.php',
            '/legacy/vendor/bin/testbench', 'queue:work', 'redis',
            '--queue=bounded-parent', '--once', '--no-interaction', '--sleep=0',
        ], '/legacy', ['APP_ENV' => 'testing', 'LOG_CHANNEL' => 'stderr'], timeout: 55);
        $worker->run();
        $this->assertFalse($worker->isSuccessful());
        $this->assertStringContainsString('PUBLISHED_243_WORKER_SOURCE_VERIFIED', $worker->getOutput());
        $this->assertStringContainsString('Allowed memory size of 134217728 bytes exhausted', $worker->getErrorOutput());
        $this->assertSame(256, (clone $links)->count());
        $this->assertSame(TaskStatus::Leased, $continuation->refresh()->status);
        $leaseExpiry = $continuation->lease_expires_at;
        $this->assertNotNull($leaseExpiry);

        // Pass the abandoned task lease and Redis visibility deadline.
        $this->travelTo($leaseExpiry->copy()->addSeconds(121));
        $recovery = TaskWatchdog::runPass(runIds: [$parent->id]);
        $this->assertSame(1, $recovery['repaired_existing_tasks']);
        $this->assertSame(1, $recovery['dispatched_tasks']);

        foreach ([512, 768, 1_000] as $expected) {
            do {
                $job = $transport->pop('bounded-parent');
                $this->assertNotNull($job);
                $job->fire();
                $this->assertTrue($job->isDeleted());
            } while ((clone $links)->count() < $expected);

            $this->assertSame($expected, (clone $links)->count());
        }
        $this->assertSame(TaskStatus::Completed, $continuation->refresh()->status);
        $this->assertSame(RunStatus::Waiting, $parent->refresh()->status);
        $this->assertSame(1_000, (clone $links)->pluck('child_workflow_run_id')->unique()->count());
        $this->assertSame(1_000, $transport->size('default'));
    }

    public static function closePolicies(): iterable
    {
        yield 'abandon' => [false];
        yield 'terminate' => [true];
    }

    #[DataProvider('closePolicies')]
    public function testPublishedSourceKeepsQueuedSiblingsAfterAnEarlyChildFails(bool $terminate): void
    {
        $workflow = WorkflowStub::make(TestStagedEarlyFailureWorkflow::class, 'separate-worker-early-failure');
        $workflow->start($terminate, new WorkflowOptions(connection: 'redis', queue: 'bounded-parent'));
        $parent = WorkflowRun::query()->findOrFail($workflow->runId());
        $links = WorkflowLink::query()->where('parent_workflow_run_id', $parent->id);
        $transport = Queue::connection('redis');
        $job = $transport->pop('bounded-parent');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertSame(256, (clone $links)->count());
        $firstChild = (clone $links)->orderBy('sequence')->firstOrFail();

        $job = $transport->pop('default');
        $this->assertNotNull($job);
        $job->fire();
        $this->assertSame(RunStatus::Failed, WorkflowRun::query()->findOrFail($firstChild->child_workflow_run_id)->status);

        $worker = new Process([
            PHP_BINARY, '-d', 'memory_limit=768M', '-d', 'auto_prepend_file=/legacy/verify-worker-source.php',
            '/legacy/vendor/bin/testbench', 'queue:work', 'redis',
            '--queue=bounded-parent', '--once', '--no-interaction', '--sleep=0', '-v',
        ], '/legacy', ['APP_ENV' => 'testing'], timeout: 35);
        $worker->run();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        $expectImmediate = getenv('GENERAL_MIXED_IMMEDIATE') === '1';
        $witness = $expectImmediate ? 'PATCHED_WORKER_SOURCE_VERIFIED' : 'PUBLISHED_243_WORKER_SOURCE_VERIFIED';
        $this->assertStringContainsString($witness, $worker->getOutput());
        $this->assertSame(RunStatus::Failed, $parent->refresh()->status);
        $this->assertSame(257, (clone $links)->count());
        $childIds = (clone $links)->pluck('child_workflow_run_id');
        $ready = WorkflowTask::query()->whereIn('workflow_run_id', $childIds)
            ->where('status', TaskStatus::Ready->value)->count();
        $queued = $transport->size('default');
        fwrite(STDOUT, 'MIXED_FAILURE:' . json_encode(['durable_ready' => $ready, 'queued_jobs' => $queued], JSON_THROW_ON_ERROR) . "\n");
        $lastChild = (clone $links)->orderByDesc('sequence')->firstOrFail();
        $unpublished = WorkflowTask::query()->where('workflow_run_id', $lastChild->child_workflow_run_id)->sole();
        if ($terminate) {
            $this->assertSame(0, $ready);
            $this->assertSame(255, $queued);
            $this->assertSame(TaskStatus::Cancelled, $unpublished->status);
            $this->assertNull($unpublished->last_dispatched_at);
            $this->assertSame(RunStatus::Terminated, WorkflowRun::query()->findOrFail($lastChild->child_workflow_run_id)->status);
            return;
        }
        $this->assertSame(256, $ready);
        if ($expectImmediate) {
            $this->assertSame($ready, $queued);
            $this->assertNotNull($unpublished->last_dispatched_at);
            return;
        }
        $this->assertSame(255, $queued);
        $this->assertNull($unpublished->last_dispatched_at);

        $this->travel(8)->seconds();
        $result = TaskWatchdog::runPass(runIds: [$lastChild->child_workflow_run_id]);
        $this->assertSame(1, $result['repaired_existing_tasks']);
        $this->assertSame(1, $result['dispatched_tasks']);
        $this->assertNotNull($unpublished->refresh()->last_dispatched_at);
        $this->assertSame($ready, $transport->size('default'));
        fwrite(STDOUT, "MIXED_FAILURE_WATCHDOG_RECOVERED_LAST_CHILD\n");
    }

    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }
}
