<?php

declare(strict_types=1);

[$script, $directory] = $argv;

$observations = file($directory . '/callback.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$phases = [];
$callbacks = 0;
foreach ($observations as $line) {
    $observation = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $phases[$observation['phase']] = $observation;
    if ($observation['phase'] === 'started') {
        ++$callbacks;
    }
}
$request = $phases['request_observed']['observed_ns'] ?? null;
$delivery = $phases['delivery_observed']['observed_ns'] ?? null;
$stopped = $phases['callback_stopped'] ?? null;
if (! is_int($request) || ! is_int($delivery) || ! is_array($stopped)
    || ($stopped['cancel_requested'] ?? null) !== true || ($stopped['can_continue'] ?? null) !== false) {
    throw new RuntimeException('The callback did not observe the canonical cancellation state.');
}

$publicObservation = $stopped['public_observation'] ?? null;
if ($publicObservation !== null || getenv('WORKFLOW_LIFECYCLE_REQUIRE_PUBLIC_OBSERVATION') === '1') {
    if (($phases['request_observed']['public_observation'] ?? null) !== [
        'cancel_requested' => false,
        'can_continue' => true,
        'reason' => null,
    ] || $publicObservation !== [
        'cancel_requested' => true,
        'can_continue' => false,
        'reason' => 'cancelled',
    ]) {
        throw new RuntimeException('The public callback observation did not distinguish a pending request from cancellation.');
    }
}

$requestToDelivery = ($delivery - $request) / 1_000_000;
$deliveryToStop = ($stopped['observed_ns'] - $delivery) / 1_000_000;
$budget = json_decode((string) file_get_contents($directory . '/observation-budget.json'), true, flags: JSON_THROW_ON_ERROR);
if ($requestToDelivery < 0 || $deliveryToStop < 0 || $deliveryToStop > array_sum($budget)) {
    throw new RuntimeException('Cancellation evidence departed from the declared timing bounds.');
}

$snapshot = json_decode((string) file_get_contents($directory . '/cancelled.json'), true, flags: JSON_THROW_ON_ERROR);
$events = array_count_values(array_column($snapshot['events'], 'type'));
$outcomes = array_filter($snapshot['events'], static fn (array $event): bool => in_array(
    $event['type'],
    ['ActivityCancelled', 'ActivityCompleted', 'ActivityFailed'],
    true,
));
if (($events['CooperativeCancellationRequested'] ?? 0) !== 1 || ($events['CooperativeCancellationDelivered'] ?? 0) !== 1
    || count($outcomes) !== 1 || ($events['ActivityCancelled'] ?? 0) !== 1 || $callbacks !== 1) {
    throw new RuntimeException('The durable history does not show one canonical cancellation and no successful activity report.');
}

$attempt = $phases['started'];
$outcome = reset($outcomes);
$requestReceipt = json_decode((string) file_get_contents($directory . '/request.json'), true, flags: JSON_THROW_ON_ERROR);
$observation = [
    'cancel_requested' => $stopped['cancel_requested'],
    'can_continue' => $stopped['can_continue'],
];

echo json_encode([
    'case' => 'cancel-observation',
    'observation' => $publicObservation === null
        ? 'embedded activity operator view polled by the test callback'
        : 'public activity cancellation observation',
    'request_observed_to_delivery_ms' => $requestToDelivery,
    'delivery_to_callback_stop_ms' => $deliveryToStop,
    'callback_stop_budget_ms' => array_sum($budget),
    ...$observation,
    'shared_receipt' => [
        'run_id' => $snapshot['run_id'],
        'activity_id' => $attempt['activity_id'],
        'original_attempt' => [
            'id' => $attempt['attempt_id'],
            'owner' => $snapshot['attempt_owners'][$attempt['attempt_id']],
            'number' => $attempt['attempt'],
            'callbacks' => $callbacks,
        ],
        'terminal_outcomes' => [[
            'run_id' => $snapshot['run_id'],
            'activity_id' => $outcome['activity_id'],
            'attempt_id' => $outcome['attempt_id'],
            'kind' => 'cancelled',
        ]],
        'timeline_ms' => [
            'callback_started' => 0,
            'request_accepted' => intdiv($requestReceipt['observed_ns'] - $attempt['observed_ns'], 1_000_000),
            'canonical_delivery' => intdiv($delivery - $attempt['observed_ns'], 1_000_000),
            'callback_stopped' => intdiv($stopped['observed_ns'] - $attempt['observed_ns'], 1_000_000),
        ],
        'observation' => $observation,
        'budget_ms' => $budget,
    ],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
