<?php

declare(strict_types=1);

[$script, $directory, $case] = $argv;

function requireRecovery(bool $passed, string $message): void
{
    if (! $passed) {
        throw new RuntimeException($message);
    }
}

$lines = file($directory . '/callback.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$observations = array_map(
    static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
    $lines,
);
$starts = array_values(array_filter($observations, static fn (array $row): bool => $row['phase'] === 'started'));
requireRecovery(array_column($starts, 'attempt') === [1, 2], 'The worker did not execute an original and replacement attempt.');
requireRecovery($starts[0]['activity_id'] === $starts[1]['activity_id'], 'The retry received a different activity identity.');
requireRecovery($starts[0]['attempt_id'] !== $starts[1]['attempt_id'], 'The retry reused the old attempt identity.');

$snapshot = json_decode((string) file_get_contents($directory . '/recovered.json'), true, flags: JSON_THROW_ON_ERROR);
$events = $snapshot['events'];
$outcomes = array_values(array_filter(
    $events,
    static fn (array $event): bool => in_array($event['type'], ['ActivityCompleted', 'ActivityFailed', 'ActivityCancelled'], true),
));
$retries = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'ActivityRetryScheduled'));
requireRecovery(count($retries) === 1 && $retries[0]['retry_reason'] === 'lease_expired', 'The retry did not follow natural lease expiry.');
requireRecovery(count($outcomes) === 1 && $outcomes[0]['type'] === 'ActivityCompleted', 'The activity did not retain a single durable terminal outcome.');
requireRecovery(
    $outcomes[0]['attempt'] === 2 && $outcomes[0]['attempt_id'] === $starts[1]['attempt_id']
        && $outcomes[0]['activity_id'] === $starts[0]['activity_id'],
    'The durable result did not belong to the replacement attempt on the original activity.',
);
$reports = array_values(array_filter($observations, static fn (array $row): bool => $row['phase'] === 'reporting'));
$expectedReports = $case === 'stale-report' ? [2, 1] : [2];
requireRecovery(array_column($reports, 'attempt') === $expectedReports, 'The callback reports did not reach the requested boundary.');

$receipt = null;
$publicObservations = null;
if ($case === 'stale-report') {
    $before = json_decode((string) file_get_contents($directory . '/before-stale-report.json'), true, flags: JSON_THROW_ON_ERROR);
    requireRecovery($before === $snapshot, 'Returning the old callback changed the settled workflow history.');
    $replacementObservation = $reports[0]['public_observation'] ?? null;
    $originalObservation = $reports[1]['public_observation'] ?? null;
    if ($replacementObservation !== null || $originalObservation !== null
        || getenv('WORKFLOW_LIFECYCLE_REQUIRE_PUBLIC_OBSERVATION') === '1') {
        requireRecovery($replacementObservation === [
            'cancel_requested' => false,
            'can_continue' => true,
            'reason' => null,
        ] && $originalObservation === [
            'cancel_requested' => false,
            'can_continue' => false,
            'reason' => 'lease_lost',
        ], 'The public callback observation did not distinguish the replacement from the stale attempt.');
        $publicObservations = [
            'original' => $originalObservation,
            'replacement' => $replacementObservation,
        ];
    }
    $original = $starts[0]['attempt_id'];
    $replacement = $starts[1]['attempt_id'];
    $runId = $snapshot['run_id'];
    $receipt = [
        'run_id' => $runId,
        'activity_id' => $starts[0]['activity_id'],
        'original_attempt' => [
            'id' => $original,
            'owner' => $snapshot['attempt_owners'][$original],
            'number' => $starts[0]['attempt'],
            'callbacks' => 1,
        ],
        'replacement_attempt' => [
            'id' => $replacement,
            'owner' => $snapshot['attempt_owners'][$replacement],
            'number' => $starts[1]['attempt'],
            'callbacks' => 1,
        ],
        'retry' => [
            'reason' => $retries[0]['retry_reason'],
            'activity_id' => $retries[0]['activity_id'],
            'attempt_id' => $retries[0]['attempt_id'],
        ],
        'terminal_outcomes' => [[
            'run_id' => $runId,
            'activity_id' => $outcomes[0]['activity_id'],
            'attempt_id' => $outcomes[0]['attempt_id'],
            'kind' => 'completed',
        ]],
        'stale_report' => [
            'attempt_id' => $reports[1]['attempt_id'],
            'recorded' => false,
        ],
    ];
}

echo json_encode([
    'case' => $case,
    'retry_reason' => $retries[0]['retry_reason'],
    'callback_invocations' => count($starts),
    'callback_reports' => array_column($reports, 'attempt'),
    'durable_terminal_outcomes' => count($outcomes),
    'durable_attempt' => $outcomes[0]['attempt'],
    'public_observations' => $publicObservations,
    'shared_receipt' => $receipt,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
