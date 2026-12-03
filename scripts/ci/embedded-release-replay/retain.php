<?php

declare(strict_types=1);

const CASES = [
    'single-activity' => 'activity',
    'signal-wait' => 'signal-update',
    'condition-timeout' => 'wait-condition',
    'update-wait' => 'wait-condition',
    'version-marker' => 'version-marker',
    'saga-compensation' => 'saga-compensation',
];
const REORDERED = 'controls/reorder-after-restart.json';

function readEvidence(string $path): array
{
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function artifact(array $package): array
{
    if (! preg_match('/^[a-f0-9]{64}$/D', $package['archive_sha256'] ?? '')) {
        throw new LogicException('Release evidence requires the installed archive checksum.');
    }

    return [
        'registry' => 'packagist',
        'package' => 'durable-workflow/workflow',
        'version' => $package['workflow_version'],
        'artifact_sha256' => $package['archive_sha256'],
    ];
}

function verifiedCopy(string $source, string $target): string
{
    if (! copy($source, $target)) {
        throw new RuntimeException("Could not retain {$source}.");
    }

    return hash_file('sha256', $target);
}

function retainSet(string $evidence, string $role, string $direction, ?array $predecessor): void
{
    $package = readEvidence("{$evidence}/{$role}-package.json");
    $version = $package['workflow_version'];
    $backend = $package['backend'];
    $output = "{$evidence}/sets/embedded-php/workflow/{$version}/{$backend}";
    if (! mkdir("{$output}/controls", 0755, true)) {
        throw new RuntimeException("Could not create corpus output for {$role}.");
    }

    $cases = [];
    foreach (CASES as $case => $family) {
        $source = "{$evidence}/{$direction}/{$case}";
        $projection = json_decode(
            (string) file_get_contents("{$source}/writer-portable.json"),
            flags: JSON_THROW_ON_ERROR
        );
        $cases[$case] = [
            'golden_family' => $family,
            'variant' => 'default',
            'sha256' => verifiedCopy("{$source}/history.json", "{$output}/{$case}.json"),
        ] + (array) $projection;
    }
    $control = "{$evidence}/{$direction}/single-activity";
    $manifest = [
        'schema' => 'durable-workflow.cross-release-replay-set.v1',
        'sdk' => 'embedded-php',
        'package_key' => 'workflow',
        'artifact' => artifact($package),
        'source_revision' => $package['workflow_reference'],
        'predecessor' => $predecessor,
        'runtime' => [
            'kind' => 'embedded',
            'backend' => $backend,
            'version' => 'laravel-' . ltrim($package['laravel'], 'v') . '-php-' . $package['php']
                . '-sqlite-' . $package['backend_version'],
        ],
        'cases' => $cases,
        'controls' => [
            'reorder-after-restart' => [
                'sha256' => verifiedCopy("{$control}/" . REORDERED, "{$output}/" . REORDERED),
                'expected' => readEvidence("{$control}/reordered-offline.json"),
            ],
        ],
    ];
    file_put_contents(
        "{$output}/manifest.json",
        json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );
}

function verifyRetainedPredecessor(string $evidence, string $retained, array $package): void
{
    $manifest = readEvidence("{$retained}/manifest.json");
    if ($manifest['artifact'] !== artifact($package) || $manifest['source_revision'] !== $package['workflow_reference']
        || $manifest['runtime']['backend'] !== $package['backend']) {
        throw new RuntimeException('The retained predecessor does not identify the installed package and backend.');
    }

    $record = "{$evidence}/previous-to-candidate";
    foreach (CASES as $case => $family) {
        $retainedCase = $manifest['cases'][$case];
        if ($retainedCase['golden_family'] !== $family || $retainedCase['variant'] !== 'default'
            || $retainedCase['sha256'] !== hash_file('sha256', "{$retained}/{$case}.json")) {
            throw new RuntimeException("The retained {$case} history does not match the manifest.");
        }
        unset($retainedCase['golden_family'], $retainedCase['variant'], $retainedCase['sha256']);
        if ($retainedCase !== readEvidence("{$record}/{$case}/writer-portable.json")) {
            throw new RuntimeException("The predecessor no longer produces the retained {$case} decisions and result.");
        }
    }

    $control = $manifest['controls']['reorder-after-restart'];
    if ($control['sha256'] !== hash_file('sha256', "{$retained}/" . REORDERED)
        || $control['expected'] !== readEvidence("{$record}/single-activity/reordered-offline.json")) {
        throw new RuntimeException('The retained predecessor reorder control does not match the qualified decision.');
    }
}

$evidence = $argv[1];
$previous = readEvidence("{$evidence}/previous-package.json");
$retained = $argv[2] ?? '';
if ($retained !== '') {
    verifyRetainedPredecessor($evidence, $retained, $previous);
} else {
    retainSet($evidence, 'previous', 'previous-to-candidate', null);
}
retainSet($evidence, 'candidate', 'candidate-to-previous', artifact($previous));
