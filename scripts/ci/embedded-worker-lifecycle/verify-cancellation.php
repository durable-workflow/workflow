<?php

declare(strict_types=1);

[$script, $directory] = $argv;

$observations = file($directory . '/callback.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$phases = [];
foreach ($observations as $line) {
    $observation = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $phases[$observation['phase']] = $observation;
}
$request = $phases['request_observed']['observed_ns'] ?? null;
$delivery = $phases['delivery_observed']['observed_ns'] ?? null;
$stopped = $phases['callback_stopped'] ?? null;
if (! is_int($request) || ! is_int($delivery) || ! is_array($stopped)
    || ($stopped['cancel_requested'] ?? null) !== true || ($stopped['can_continue'] ?? null) !== false) {
    throw new RuntimeException('The callback did not observe the canonical cancellation state.');
}

$requestToDelivery = ($delivery - $request) / 1_000_000;
$deliveryToStop = ($stopped['observed_ns'] - $delivery) / 1_000_000;
$budget = $stopped['observation_interval_ms']
    + $stopped['observation_request_timeout_ms']
    + $stopped['callback_cleanup_timeout_ms'];
if ($requestToDelivery < 0 || $deliveryToStop < 0 || $deliveryToStop > $budget) {
    throw new RuntimeException('Cancellation evidence departed from the declared timing bounds.');
}

$snapshot = json_decode((string) file_get_contents($directory . '/cancelled.json'), true, flags: JSON_THROW_ON_ERROR);
$events = array_count_values(array_column($snapshot['events'], 'type'));
if (($events['CooperativeCancellationRequested'] ?? 0) !== 1 || ($events['CooperativeCancellationDelivered'] ?? 0) !== 1
    || ($events['ActivityCancelled'] ?? 0) !== 1 || ($events['ActivityCompleted'] ?? 0) !== 0) {
    throw new RuntimeException('The durable history does not show one canonical cancellation and no successful activity report.');
}

echo json_encode([
    'case' => 'cancel-observation',
    'observation' => 'embedded activity operator view polled by the test callback',
    'request_observed_to_delivery_ms' => $requestToDelivery,
    'delivery_to_callback_stop_ms' => $deliveryToStop,
    'callback_stop_budget_ms' => $budget,
    'cancel_requested' => $stopped['cancel_requested'],
    'can_continue' => $stopped['can_continue'],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
