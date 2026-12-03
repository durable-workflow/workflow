<?php

declare(strict_types=1);

use Workflow\Serializers\Avro;

require_once getcwd() . '/vendor/autoload.php';

function readProjectionJson(string $file): array
{
    return json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
}

function avroValue(string $blob): array
{
    return Avro::envelope(Avro::unserialize($blob));
}

function activityFields(array $payload, array $activities): array
{
    $activity = $activities[$payload['activity_execution_id']];

    return [
        'activity_type' => $payload['activity_type'],
        'arguments' => avroValue($activity['arguments']),
        'options' => (object) [],
    ];
}

function authoredCommand(array $event, array $activities): ?array
{
    $payload = $event['payload'];
    $emptyOptions = (object) [];
    $command = match ($event['type']) {
        'ActivityScheduled' => ['schedule_activity', activityFields($payload, $activities)],
        'SignalWaitOpened' => ['open_signal_wait', [
            'name' => $payload['signal_name'],
            'options' => $emptyOptions,
        ]],
        'ConditionWaitOpened' => [
            'open_condition_wait', [
                'name' => $payload['condition_key'],
                'predicate' => $payload['condition_definition_fingerprint'],
                'options' => (object) array_intersect_key($payload, [
                    'timeout_seconds' => true,
                ]),
            ]],
        'ConditionWaitSatisfied', 'ConditionWaitTimedOut' => ['resolve_condition_wait', [
            'satisfied' => $event['type'] === 'ConditionWaitSatisfied',
            'options' => $emptyOptions,
        ]],
        'ChildWorkflowScheduled' => ['start_child_workflow', [
            'workflow_type' => $payload['child_workflow_type'],
            // The replay fixture invokes its child without arguments.
            'arguments' => Avro::envelope([]),
            'options' => $emptyOptions,
        ]],
        'VersionMarkerRecorded' => [
            'record_version_marker', [
                'marker_id' => $payload['change_id'],
                'version' => $payload['version'],
                'options' => (object) array_intersect_key($payload, [
                    'min_supported' => true,
                    'max_supported' => true,
                ]),
            ]],
        'UpdateCompleted' => ['complete_update', [
            'name' => $payload['update_name'],
            'result' => avroValue($payload['result']),
        ]],
        'WorkflowCompleted' => [
            'complete_workflow', [
                'result' => avroValue($payload['output']),
            ]],
        default => null,
    };
    if ($command === null) {
        return null;
    }

    return [
        'sequence' => $payload['sequence'] ?? null,
        'command_type' => $command[0],
        'authored' => $command[1],
    ];
}

$bundle = readProjectionJson($argv[1]);
$checkpoint = readProjectionJson($argv[2]);
$activities = array_column($bundle['activities'], null, 'id');
$decisions = [];
$previousTask = null;
foreach ($bundle['history_events'] as $event) {
    $command = authoredCommand($event, $activities);
    if ($command === null) {
        continue;
    }

    $task = $event['workflow_task_id'];
    if ($task === null) {
        throw new LogicException('An authored command is missing its workflow task.');
    }
    if ($previousTask !== $task) {
        if (isset($decisions[$task])) {
            throw new LogicException('Authored decisions from different tasks were interleaved.');
        }
        $decisions[$task] = [
            'index' => count($decisions) + 1,
            'history_sequence' => $event['sequence'] - 1,
            'commands' => [],
        ];
        $previousTask = $task;
    }
    $decisions[$task]['commands'][] = $command;
}

$finalDecision = end($decisions);
if (count($decisions) < 2) {
    throw new LogicException('The replay fixture is missing command-bearing decisions.');
}
$finalCommand = $finalDecision['commands'][array_key_last($finalDecision['commands'])] ?? null;
if (($finalCommand['command_type'] ?? null) !== 'complete_workflow') {
    throw new LogicException('The replay fixture is missing its final result.');
}
echo json_encode([
    'checkpoint_history_sequence' => $checkpoint['checkpoint_history_sequence'],
    'decisions' => array_values($decisions),
    'terminal' => [
        'status' => 'completed',
        'result' => $finalCommand['authored']['result'],
    ],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
