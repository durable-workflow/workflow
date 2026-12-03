<?php

declare(strict_types=1);

use App\ReleaseReplay\ReleaseReplayWorkflow;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\WorkflowReplayer;
use Workflow\V2\WorkflowStub;

require getcwd() . '/vendor/autoload.php';

$app = require getcwd() . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function requireEvidence(bool $valid, string $message): void
{
    if (! $valid) {
        throw new RuntimeException($message);
    }
}

function readJson(string $path): array
{
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function emitJson(array $data): void
{
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
}

function expectedOutcome(string $family): array
{
    return [
        'family' => $family,
        'decision' => match ($family) {
            'activity' => ['recorded:ada', 'second:grace', 'greeting'],
            'signal-update' => ['selected', true],
            'wait-condition' => true,
            'version-marker' => [2, 'new'],
            'saga-compensation' => ['recorded:reserve', 'compensated'],
            default => throw new LogicException('Unknown embedded replay fixture family.'),
        },
        'resume' => 'released',
    ];
}

$mode = $argv[1];

if ($mode === 'version') {
    $package = 'durable-workflow/workflow';
    $version = ltrim((string) InstalledVersions::getPrettyVersion($package), 'v');
    $reference = InstalledVersions::getReference($package);
    requireEvidence($version === $argv[2], 'The installed Workflow package has the wrong version.');
    requireEvidence($reference === $argv[3], 'The installed Workflow package has the wrong reference.');
    $backend = new PDO('sqlite::memory:');
    emitJson([
        'workflow_version' => $version,
        'workflow_reference' => $reference,
        'php' => PHP_VERSION,
        'laravel' => InstalledVersions::getPrettyVersion('laravel/framework'),
        'backend' => 'sqlite',
        'backend_version' => $backend->getAttribute(PDO::ATTR_SERVER_VERSION),
        'queue' => 'database',
    ]);
    exit;
}

$family = $argv[2];

if ($mode === 'offline-mismatch') {
    $report = readJson($argv[3]);
    $mutation = readJson($argv[4]);
    $diff = $report['replay_diff'];
    $shape = $diff['divergence'];
    requireEvidence(
        $report['verdict'] === 'drifted' && $diff['reason'] === 'shape_mismatch',
        'Offline replay did not classify the altered activity binding.'
    );
    requireEvidence(
        $shape['workflow_sequence'] === $mutation['workflow_sequence'],
        'Offline replay reported the wrong durable position.'
    );
    requireEvidence(
        $shape['recorded_event_types'] === ['ActivityCompleted'],
        'Offline replay did not identify the altered completion.'
    );
    emitJson([
        'workflow_sequence' => $shape['workflow_sequence'],
        'expected_shape' => $shape['expected_shape'],
        'recorded_event_types' => $shape['recorded_event_types'],
        'message' => $shape['message'],
    ]);
    exit;
}

if ($mode === 'offline') {
    $bundle = readJson($argv[3]);
    $report = readJson($argv[4]);
    requireEvidence($report['verdict'] === 'ok', "Offline verification drifted for {$family}.");
    $replay = (new WorkflowReplayer())->replayExport($bundle);
    requireEvidence($replay->current === null, "Offline replay left {$family} suspended.");
    requireEvidence($replay->workflow instanceof ReleaseReplayWorkflow, 'Offline replay loaded the wrong workflow.');
    $outcome = $replay->workflow->outcome();
    requireEvidence($outcome === expectedOutcome($family), "Offline outcome changed for {$family}.");
    emitJson([
        'sequence' => $replay->sequence,
        'outcome' => $outcome,
    ]);
    exit;
}

$identifier = "release-replay-{$family}";

if ($mode === 'start') {
    $stub = WorkflowStub::make(ReleaseReplayWorkflow::class, $identifier);
    requireEvidence($stub->start($family)->accepted(), "Start was refused for {$family}.");
    exit;
}

$stub = WorkflowStub::load($identifier);

if ($mode === 'choose') {
    requireEvidence($stub->signal('choose', 'selected')->accepted(), 'The choice signal was refused.');
    exit;
}
if ($mode === 'approve') {
    requireEvidence($stub->submitUpdate('approve')->accepted(), 'The approval update was refused.');
    exit;
}
if ($mode === 'resume') {
    requireEvidence($stub->signal('resume', 'released')->accepted(), 'The resume signal was refused.');
    exit;
}

$run = WorkflowRun::query()->findOrFail($stub->runId());
$history = $run->historyEvents()
    ->orderBy('sequence')
    ->get();
$types = $history->map(static fn (WorkflowHistoryEvent $event): string => $event->event_type->value)
    ->all();

if ($mode === 'move-completion') {
    $outcomes = $history->filter(static fn (WorkflowHistoryEvent $event): bool =>
        $event->event_type === HistoryEventType::ActivityCompleted)->values();
    requireEvidence($outcomes->count() === 2, 'The reordered control needs exactly two completed activities.');
    [$first, $second] = $outcomes->all();
    $original = $first->payload;
    $other = $second->payload;
    requireEvidence(
        $original['activity_type'] !== $other['activity_type'],
        'The recorded activity bindings must be distinct.'
    );

    // Keep the event order and original durable command position, but deliver
    // the other activity's recorded completion at that position.
    $binding = array_flip([
        'activity', 'activity_type', 'activity_class', 'activity_execution_id',
        'activity_attempt_id', 'payload_codec', 'result',
    ]);
    $first->forceFill([
        'payload' => array_replace($original, array_intersect_key($other, $binding)),
    ])->save();
    emitJson([
        'workflow_sequence' => $original['sequence'],
        'original_activity_type' => $original['activity_type'],
        'delivered_activity_type' => $other['activity_type'],
    ]);
    exit;
}

if ($mode === 'live-mismatch') {
    $task = $run->tasks()
        ->get()
        ->filter(static fn (WorkflowTask $task): bool =>
                ($task->payload['replay_blocked_reason'] ?? null) === 'history_shape_mismatch')->sole();
    $problem = $task->payload;
    requireEvidence(! $run->status->isTerminal(), 'An incompatible worker terminally settled the run.');
    emitJson([
        'workflow_sequence' => $problem['replay_blocked_workflow_sequence'],
        'expected_shape' => $problem['replay_blocked_expected_history_shape'],
        'recorded_event_types' => $problem['replay_blocked_recorded_event_types'],
        'message' => $task->last_error,
    ]);
    exit;
}

if ($mode === 'wait') {
    $required = match ($family) {
        'activity' => ['ActivityScheduled', 'ActivityCompleted'],
        'signal-update' => ['SignalApplied', 'UpdateApplied', 'ConditionWaitSatisfied'],
        'wait-condition' => ['ConditionWaitOpened', 'UpdateApplied', 'ConditionWaitSatisfied'],
        'version-marker' => ['VersionMarkerRecorded'],
        'saga-compensation' => ['ActivityCompleted', 'ChildRunFailed'],
        default => throw new LogicException('Unknown embedded replay fixture family.'),
    };
    foreach ($required as $type) {
        requireEvidence(in_array($type, $types, true), "Missing {$type} before restart of {$family}.");
    }
    if (in_array($family, ['activity', 'saga-compensation'], true)) {
        $counts = array_count_values($types);
        requireEvidence(($counts['ActivityCompleted'] ?? 0) === 2, "Unexpected activity count in {$family}.");
    }
    requireEvidence(
        $history->contains(static fn (WorkflowHistoryEvent $event): bool =>
            $event->event_type->value === 'SignalWaitOpened' && ($event->payload['signal_name'] ?? null) === 'resume'),
        "Missing durable restart barrier for {$family}.",
    );
    requireEvidence(! $stub->completed(), "Workflow {$family} completed before worker replacement.");
    emitJson([
        'run_id' => $run->id,
        'prefix_sha256' => hash('sha256', json_encode($history->map(
            static fn (WorkflowHistoryEvent $event): array => $event->getRawOriginal()
        )->all(), JSON_THROW_ON_ERROR)),
        'event_types' => $types,
    ]);
    exit;
}

requireEvidence($mode === 'finish', 'Unknown release replay inspection mode.');
requireEvidence($stub->completed(), "The restarted worker did not complete {$family}.");
$outcome = $stub->output();
requireEvidence($outcome === expectedOutcome($family), "The restarted worker changed {$family}'s outcome.");

$decisionFields = [
    'sequence', 'activity_type', 'activity_class', 'condition_key', 'condition_definition_fingerprint',
    'workflow_type', 'child_workflow_type', 'signal_name', 'update_name', 'version', 'change_id',
    'arguments', 'result', 'value', 'payload_codec',
];
$decisions = $history->map(static fn (WorkflowHistoryEvent $event): array => [
    'type' => $event->event_type->value,
    'values' => array_intersect_key($event->payload, array_flip($decisionFields)),
])->all();

emitJson([
    'run_id' => $run->id,
    'outcome' => $outcome,
    'decisions' => $decisions,
]);
