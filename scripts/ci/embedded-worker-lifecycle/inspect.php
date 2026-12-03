<?php

declare(strict_types=1);

use App\EmbeddedLifecycle\ProbeWorkflow;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\WorkflowStub;

require getcwd() . '/vendor/autoload.php';

$app = require getcwd() . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function emitLifecycleEvidence(array $data): void
{
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
}

$mode = $argv[1];
if ($mode === 'version') {
    $workflow = 'durable-workflow/workflow';
    $version = ltrim((string) InstalledVersions::getPrettyVersion($workflow), 'v');
    $reference = InstalledVersions::getReference($workflow);
    if ($version !== $argv[2] || $reference !== $argv[3]) {
        throw new RuntimeException('Installed Workflow package identity differs from the requested release.');
    }

    emitLifecycleEvidence([
        'workflow_version' => $version,
        'workflow_reference' => $reference,
        'laravel_version' => InstalledVersions::getPrettyVersion('laravel/framework'),
        'php_version' => PHP_VERSION,
        'storage' => config('database.default'),
        'queue' => config('queue.default'),
    ]);
    exit;
}

if ($mode === 'queue') {
    emitLifecycleEvidence([
        'jobs' => DB::table('jobs')->orderBy('id')->get(['id', 'attempts', 'reserved_at'])->all(),
    ]);
    exit;
}

$case = $argv[2];
$id = 'embedded-lifecycle-' . $case;
$stub = WorkflowStub::make(ProbeWorkflow::class, $id);
if ($mode === 'start') {
    $stub->start($case);
    exit;
}

if ($mode === 'cancel') {
    $command = $stub->requestCancellation('synthetic lifecycle cancellation', 30);
    if (! $command->accepted()) {
        throw new RuntimeException('The lifecycle cancellation request was refused.');
    }
    emitLifecycleEvidence(['accepted' => true, 'observed_ns' => hrtime(true)]);
    exit;
}

if ($mode !== 'snapshot') {
    throw new LogicException('Unknown embedded lifecycle inspection mode.');
}

$run = WorkflowRun::query()->findOrFail($stub->runId());
$events = $run->historyEvents()->orderBy('sequence')->get();
$attemptIds = $events->map(static fn (WorkflowHistoryEvent $event): ?string => $event->payload['activity_attempt_id'] ?? null)->filter()->unique();
emitLifecycleEvidence([
    'run_id' => $run->id,
    'status' => $run->status->value,
    'attempt_owners' => ActivityAttempt::query()->whereIn('id', $attemptIds)->pluck('lease_owner', 'id')->all(),
    'events' => $events->map(
        static fn (WorkflowHistoryEvent $event): array => [
            'sequence' => (int) $event->sequence,
            'type' => $event->event_type->value,
            'activity_id' => $event->payload['activity_execution_id'] ?? null,
            'attempt_id' => $event->payload['activity_attempt_id'] ?? null,
            'attempt' => $event->payload['attempt_number'] ?? null,
            'exception_type' => $event->payload['exception_type'] ?? null,
            'exception_class' => $event->payload['exception_class'] ?? null,
            'non_retryable' => $event->payload['non_retryable'] ?? null,
            'retry_reason' => $event->payload['retry_reason'] ?? null,
        ],
    )->all(),
]);
