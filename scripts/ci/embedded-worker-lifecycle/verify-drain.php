<?php

declare(strict_types=1);

[$script, $directory, $case, $sent, $draining, $exited, $status] = $argv;

function requireLifecycle(bool $passed, string $message): void
{
    if (! $passed) {
        throw new RuntimeException($message);
    }
}

function lifecycleJSON(string $path): array
{
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

$observations = array_map(
    static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
    file($directory . '/callback.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
);
$elapsed = ((int) $exited - (int) $sent) / 1_000_000;
requireLifecycle((int) $status === 0 && $elapsed >= 0 && $elapsed <= 30_000, 'The worker missed its clean exit budget.');
$starts = array_values(array_filter($observations, static fn (array $row): bool => $row['phase'] === 'started'));
requireLifecycle(count($starts) === 1 && $starts[0]['case'] === $case, 'The draining worker reserved a second activity.');
$report = end($observations);
requireLifecycle($report['phase'] === 'reporting' && $report['observed_ns'] >= (int) $sent, 'The active callback did not report during drain.');

$active = lifecycleJSON($directory . '/active.json');
$waiting = lifecycleJSON($directory . '/waiting.json');
$queued = lifecycleJSON($directory . '/queued-before-drain.json')['jobs'];
$after = lifecycleJSON($directory . '/queued-after-drain.json')['jobs'];
requireLifecycle(count($queued) === 2, 'The fixture did not start with two ready activity jobs.');
$untouched = array_values(array_filter($after, static fn (array $row): bool => $row['id'] === $queued[1]['id']));
requireLifecycle(
    count($untouched) === 1 && (int) $untouched[0]['attempts'] === 0 && $untouched[0]['reserved_at'] === null,
    'The database queue reserved the waiting activity during drain.',
);
$count = static fn (array $snapshot, string $kind): int => count(array_filter(
    $snapshot['events'],
    static fn (array $event): bool => $event['type'] === $kind,
));
$expected = $case === 'terminal-report' ? 'ActivityFailed' : 'ActivityCompleted';
$terminal = array_values(array_filter($active['events'], static fn (array $event): bool => in_array(
    $event['type'],
    ['ActivityCancelled', 'ActivityCompleted', 'ActivityFailed'],
    true,
)));
requireLifecycle(count($terminal) === 1 && $terminal[0]['type'] === $expected, 'The original callback did not record exactly one expected outcome.');
requireLifecycle(
    $terminal[0]['activity_id'] === $report['activity_id'] && $terminal[0]['attempt_id'] === $report['attempt_id']
        && $terminal[0]['attempt'] === 1,
    'The durable outcome did not retain the in-flight activity attempt.',
);
requireLifecycle(
    $count($waiting, 'ActivityScheduled') === 1 && $count($waiting, 'ActivityStarted') === 0,
    'The second activity was consumed during drain.',
);
requireLifecycle($count($active, 'ActivityCancelled') === 0 && $count($active, 'ActivityRetryScheduled') === 0, 'The terminal report was replaced.');

$receipt = null;
if ($case === 'terminal-report') {
    $classification = array_values(array_filter($observations, static fn (array $row): bool => $row['phase'] === 'classified_failure'));
    requireLifecycle(count($classification) === 1 && $classification[0]['observed_ns'] <= (int) $sent, 'The application failure was selected after drain began.');
    requireLifecycle(
        $terminal[0]['exception_class'] === Workflow\Exceptions\NonRetryableException::class
            && $terminal[0]['non_retryable'] === true,
        'The report lost its failure type or non-retryable flag.',
    );
} else {
    $attemptId = $terminal[0]['attempt_id'];
    $activityId = $terminal[0]['activity_id'];
    $runId = $active['run_id'];
    $receipt = [
        'run_id' => $runId,
        'activity_id' => $activityId,
        'original_attempt' => [
            'id' => $attemptId,
            'owner' => $active['attempt_owners'][$attemptId],
            'number' => $terminal[0]['attempt'],
            'callbacks' => count($starts),
        ],
        'terminal_outcomes' => [[
            'run_id' => $runId,
            'activity_id' => $activityId,
            'attempt_id' => $attemptId,
            'kind' => 'completed',
        ]],
        'timeline_ms' => [
            'callback_started' => 0,
            'sigterm' => intdiv((int) $sent - $starts[0]['observed_ns'], 1_000_000),
            'drain_started' => intdiv((int) $draining - $starts[0]['observed_ns'], 1_000_000),
            // The durable attempt report is committed before the worker exits.
            'outcome_recorded' => intdiv((int) $exited - $starts[0]['observed_ns'], 1_000_000),
            'exit' => intdiv((int) $exited - $starts[0]['observed_ns'], 1_000_000),
        ],
        'exit_status' => (int) $status,
        'new_polls_after_drain_starts' => (int) $untouched[0]['attempts'],
    ];
}

echo json_encode([
    'case' => $case,
    'exit_ms' => $elapsed,
    'exit_status' => (int) $status,
    'callback_invocations' => count($starts),
    'waiting_job_reservations' => (int) $untouched[0]['attempts'],
    'durable_terminal_outcomes' => count($terminal),
    'durable_attempt' => $terminal[0]['attempt'],
    'outcome' => $terminal[0]['type'],
    'exception_type' => $terminal[0]['exception_type'],
    'exception_class' => $terminal[0]['exception_class'],
    'non_retryable' => $terminal[0]['non_retryable'],
    'shared_receipt' => $receipt,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
