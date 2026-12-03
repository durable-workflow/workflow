<?php

declare(strict_types=1);

[$script, $directory, $workflowSha256, $laravelSha256] = $argv;

function readEvidence(string $path): array
{
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

$package = readEvidence($directory . '/package.json');
$cases = [];
foreach ([
    'sigterm_drain' => 'sigterm-drain',
    'stale_report' => 'stale-report',
    'cancellation_latency' => 'cancel-observation',
] as $shared => $embedded) {
    $cases[$shared] = readEvidence($directory . '/' . $embedded . '/result.json')['shared_receipt'];
}

echo json_encode([
    'schema' => 'durable-workflow.worker-lifecycle-receipts/v1',
    'sdk' => [
        'name' => 'durable-workflow/workflow',
        'version' => $package['workflow_version'],
        'sha256' => $workflowSha256,
    ],
    'runtime' => [
        'name' => 'laravel/framework',
        'version' => $package['laravel_version'],
        'sha256' => $laravelSha256,
    ],
    'cases' => $cases,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
