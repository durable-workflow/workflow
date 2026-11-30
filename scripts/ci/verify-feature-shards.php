<?php

declare(strict_types=1);

const FEATURE_SHARDS = [
    'mysql' => 30,
    'postgresql' => 17,
];
const PULL_REQUEST_CONDITION = "github.event_name == 'pull_request'";

// Shard budgets in predicted seconds. Each shard runs under a 20-minute
// timeout, and hosted run times vary by about 30% between runs: a shard
// predicted over 15 minutes is warned about, one predicted at the timeout
// cannot pass and fails verification.
const SHARD_WARNING_SECONDS = 900;
const SHARD_TIMEOUT_SECONDS = 1200;

$root = dirname(__DIR__, 2);
$workflow = $root . '/.github/workflows/php.yml';
$publicBoundaryWorkflow = $root . '/.github/workflows/public-boundary.yml';
$weightsFile = $root . '/.github/feature-test-timings.json';
$splitter = $root . '/scripts/ci/split-feature-tests.php';
$featureDirectory = $root . '/tests/Feature';
$profiles = [
    'mysql' => 'feature-mysql',
    'postgresql' => 'feature-postgresql',
];

$expectedFiles = feature_files($featureDirectory, $root);
$weights = json_file($weightsFile);
$workflowContents = read_file($workflow);

verify_gate_wiring($workflowContents, read_file($publicBoundaryWorkflow));

foreach ($profiles as $profile => $job) {
    verify_workflow_job($workflowContents, $job, $profile, $root);
    verify_weight_profile($weights, $profile, $expectedFiles);
    verify_split_inventory($splitter, $featureDirectory, $weightsFile, $profile, $expectedFiles, $root);
}

printf(
    "Feature shard verification passed: %d files represented exactly once across mysql=%d and postgresql=%d shards.\n",
    count($expectedFiles),
    FEATURE_SHARDS['mysql'],
    FEATURE_SHARDS['postgresql'],
);

/**
 * @return list<string>
 */
function feature_files(string $directory, string $root): array
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $directory,
        FilesystemIterator::SKIP_DOTS
    ));
    $files = [];

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || ! str_ends_with($file->getFilename(), 'Test.php')) {
            continue;
        }

        $files[] = relative_path($file->getPathname(), $root);
    }

    sort($files, SORT_STRING);

    if ($files === []) {
        fail('No feature test files were found.');
    }

    return $files;
}

/**
 * @return array<string, mixed>
 */
function json_file(string $path): array
{
    $decoded = json_decode(read_file($path), true);

    if (! is_array($decoded)) {
        fail("JSON file [{$path}] must contain an object.");
    }

    return $decoded;
}

function read_file(string $path): string
{
    $contents = @file_get_contents($path);

    if (! is_string($contents)) {
        fail("Unable to read [{$path}].");
    }

    return $contents;
}

function verify_workflow_job(string $workflow, string $job, string $profile, string $root): void
{
    $jobDefinition = workflow_job_definition($workflow, $job);
    $expectedMatrix = implode(', ', range(0, FEATURE_SHARDS[$profile] - 1));
    $jobRequirements = [
        'repository preflight dependency' => 'needs: preflight',
        'complete shard matrix' => "shard: [{$expectedMatrix}]",
    ];
    $execution = $jobDefinition;
    $executionRequirements = [
        'splitter shard count' => '--shards=' . FEATURE_SHARDS[$profile],
        'weight profile' => "--weight-profile={$profile}",
    ];
    // MySQL collects coverage on main only. PostgreSQL also runs on pull
    // requests, so a feature test cannot pass a PR and fail only after
    // merge (#1095).
    if ($profile === 'mysql') {
        $jobRequirements['target-branch routing'] = "github.event_name != 'pull_request'";
        $jobRequirements['pinned coverage launcher'] = 'run: bash scripts/ci/coverage-mysql-php.sh run';
        $execution = read_file($root . '/scripts/ci/coverage-mysql-php.sh');
        $executionRequirements['PCOV coverage driver'] = 'php -d pcov.enabled=1';
        $executionRequirements['per-shard Clover report'] = '--coverage-clover "build/test-results/mysql-shard-$shard-coverage.xml"';
        $executionRequirements['partial execution trace'] = '--log-events-text "build/test-results/mysql-shard-$shard-events.log"';
        $executionRequirements['dashboard bounds'] = 'php vendor/bin/phpunit tests/Unit/V2/OperatorDashboardReadBoundsTest.php --fail-on-warning';
    }

    foreach ([[$jobDefinition, $jobRequirements], [$execution, $executionRequirements]] as [$source, $requirements]) {
        foreach ($requirements as $description => $needle) {
            if (! str_contains($source, $needle)) {
                fail("Build workflow job [{$job}] is missing {$description} [{$needle}].");
            }
        }
    }
}

function verify_gate_wiring(string $workflow, string $publicBoundaryWorkflow): void
{
    $routes = [
        'regression-corpus' => [],
        'quality' => [],
        'pr-unit-contracts' => [PULL_REQUEST_CONDITION],
        'pr-tracing' => [PULL_REQUEST_CONDITION],
        'pr-feature-mysql' => [PULL_REQUEST_CONDITION],
        'feature-mysql' => ["github.event_name != 'pull_request'"],
        'feature-postgresql' => [],
        'feature-mariadb' => ["github.event_name != 'pull_request'"],
        'coverage' => ["github.event_name != 'pull_request'"],
    ];

    foreach ($routes as $job => $conditions) {
        $definition = workflow_job_definition($workflow, $job);

        if (
            ! str_contains($definition, 'needs: preflight')
            && ! str_contains($definition, "needs:\n    - preflight\n")
        ) {
            fail("Build workflow job [{$job}] does not depend on repository preflight.");
        }

        foreach ($conditions as $condition) {
            if (! str_contains($definition, $condition)) {
                fail("Build workflow job [{$job}] is not wired to its required condition [{$condition}].");
            }
        }
    }

    $build = workflow_job_definition($workflow, 'build');

    foreach (array_keys($routes) as $job) {
        if (! str_contains($build, "    - {$job}\n")) {
            fail("Final build gate does not wait for [{$job}].");
        }
    }

    $coverage = workflow_job_definition($workflow, 'coverage');
    $ratchet = explode("    - name: Enforce the v2 coverage ratchet\n", $coverage, 2)[1] ?? '';
    $ratchet = explode("\n    - name:", $ratchet, 2)[0];
    if (
        str_contains($coverage, 'shivammathur/setup-php@')
        || ! str_contains($ratchet, 'docker run --rm --init --pull=always --platform linux/amd64 --network none --read-only')
        || preg_match(
            '~\n        docker\.io/library/php:[0-9]+\.[0-9]+\.[0-9]+-cli-bookworm@sha256:[a-f0-9]{64}\n'
            . '        php scripts/ci/check-v2-coverage\.php\n~',
            $ratchet,
        ) !== 1
    ) {
        fail('Coverage aggregation requires the digest-pinned offline PHP container.');
    }
    foreach (
        [
            'feature-shard dependency' => "    - feature-mysql\n",
            'feature report download' => 'pattern: feature-timing-mysql-*',
        ] as $description => $needle
    ) {
        if (! str_contains($coverage, $needle)) {
            fail("Coverage job is missing {$description} [{$needle}].");
        }
    }
    for ($shard = 0; $shard < FEATURE_SHARDS['mysql']; $shard++) {
        $needle = "--clover=build/feature-coverage/mysql-shard-{$shard}-coverage.xml";
        if (! str_contains($coverage, $needle)) {
            fail("Coverage job is missing feature report merge input [{$needle}].");
        }
        $sonar = "          build/feature-coverage/mysql-shard-{$shard}-coverage.xml\n";
        if (! str_contains($coverage, $sonar)) {
            fail("Coverage job is missing Sonar feature report input for shard [{$shard}].");
        }
        $codecov = "./build/feature-coverage/mysql-shard-{$shard}-coverage.xml";
        if (! str_contains($coverage, $codecov)) {
            fail("Coverage job is missing Codecov feature report input for shard [{$shard}].");
        }
    }

    foreach (
        [
            'pull-request gate' => 'Check pull-request gate',
            'target-branch gate' => 'Check target-branch matrix',
            'regression corpus result' => 'needs.regression-corpus.result',
        ] as $description => $needle
    ) {
        if (! str_contains($build, $needle)) {
            fail("Final build gate is missing {$description} [{$needle}].");
        }
    }

    $preflight = workflow_job_definition($workflow, 'preflight');

    foreach (
        [
            'build routing and trust tests' => 'test-build-routing.py',
            'feature execution inventory verification' => 'verify-feature-shards.php',
            'workflow YAML syntax validation' => "yq eval-all '.' .github/workflows/*.yml",
            'public-boundary validation' => 'scripts/check-public-boundary.sh',
        ] as $description => $needle
    ) {
        if (! str_contains($preflight, $needle)) {
            fail("Repository preflight is missing {$description} [{$needle}].");
        }
    }

    if (
        ! str_contains($publicBoundaryWorkflow, "  pull_request:\n")
        || ! str_contains($publicBoundaryWorkflow, 'scripts/check-public-boundary.sh')
    ) {
        fail('Pull-request public-boundary validation is not enabled.');
    }
}

function workflow_job_definition(string $workflow, string $job): string
{
    $pattern = '/^  ' . preg_quote($job, '/') . ":\R(?<job>.*?)(?=^  [a-z0-9-]+:\R|\z)/ms";

    if (preg_match($pattern, $workflow, $matches) !== 1) {
        fail("Build workflow job [{$job}] was not found.");
    }

    return $matches['job'];
}

/**
 * @param array<string, mixed> $weights
 * @param list<string> $expectedFiles
 */
function verify_weight_profile(array $weights, string $profile, array $expectedFiles): void
{
    if (! is_array($weights[$profile] ?? null)) {
        fail("Feature timing profile [{$profile}] is missing.");
    }

    $weightedFiles = array_keys($weights[$profile]);
    sort($weightedFiles, SORT_STRING);
    $unexpected = array_values(array_diff($weightedFiles, $expectedFiles));
    $unweighted = array_values(array_diff($expectedFiles, $weightedFiles));

    // Every feature file needs its measured run time, so a slow new suite
    // rebalances the shards in its own pull request instead of timing out a
    // shard on main later.
    if ($unweighted !== []) {
        fail(sprintf(
            'Feature timing profile [%s] has no timing weight for: [%s]. Add each file\'s measured run time '
            . '(seconds, from its JUnit report on that database) to .github/feature-test-timings.json.',
            $profile,
            implode(', ', $unweighted),
        ));
    }

    if ($unexpected !== []) {
        fail(sprintf(
            'Feature timing profile [%s] contains tests outside the discovered feature inventory: [%s].',
            $profile,
            implode(', ', $unexpected),
        ));
    }
}

/**
 * @param list<string> $expectedFiles
 */
/**
 * Warn about any shard predicted over the warning budget, and fail one
 * predicted at the timeout.
 */
function verify_shard_budget(
    string $splitter,
    string $featureDirectory,
    string $weightsFile,
    string $profile,
    string $root,
): void {
    $summary = tempnam(sys_get_temp_dir(), 'feature-shard-summary-');
    [$status, , $stderr] = run([
        PHP_BINARY,
        $splitter,
        '--dir=' . relative_path($featureDirectory, $root),
        '--shard=0',
        '--shards=' . FEATURE_SHARDS[$profile],
        '--weights=' . $weightsFile,
        '--weight-profile=' . $profile,
        '--summary=' . $summary,
    ], $root);
    $rows = $status === 0 ? (string) file_get_contents($summary) : '';
    @unlink($summary);
    if ($status !== 0) {
        fail("Unable to summarize {$profile} shards: " . trim($stderr));
    }

    preg_match_all('/^shard=(\d+) files=\d+ estimated_weight=([0-9.]+)$/m', $rows, $matches, PREG_SET_ORDER);
    foreach ($matches as [, $shard, $seconds]) {
        $seconds = (float) $seconds;
        if ($seconds >= SHARD_TIMEOUT_SECONDS) {
            fail(sprintf(
                'Feature shard %s/%s is predicted at %.0f s, at or over the %d s shard timeout. Add shards to '
                . 'FEATURE_SHARDS and the workflow matrix, or split its slowest test file.',
                $profile,
                $shard,
                $seconds,
                SHARD_TIMEOUT_SECONDS,
            ));
        }
        if ($seconds > SHARD_WARNING_SECONDS) {
            printf(
                "::warning title=Feature shard budget::Feature shard %s/%s is predicted at %.0f s, over the %d s "
                . "budget that leaves room for run-to-run variance. Add shards or split its slowest test file.\n",
                $profile,
                $shard,
                $seconds,
                SHARD_WARNING_SECONDS,
            );
        }
    }
}

function verify_split_inventory(
    string $splitter,
    string $featureDirectory,
    string $weightsFile,
    string $profile,
    array $expectedFiles,
    string $root,
): void {
    $represented = [];

    for ($shard = 0; $shard < FEATURE_SHARDS[$profile]; $shard++) {
        $command = [
            PHP_BINARY,
            $splitter,
            '--dir=' . relative_path($featureDirectory, $root),
            '--shard=' . $shard,
            '--shards=' . FEATURE_SHARDS[$profile],
            '--weights=' . $weightsFile,
            '--weight-profile=' . $profile,
        ];
        [$status, $stdout, $stderr] = run($command, $root);

        if ($status !== 0) {
            fail("Unable to resolve {$profile} shard {$shard}: " . trim($stderr));
        }

        $files = array_values(array_filter(array_map('trim', explode("\n", $stdout))));

        if ($files === []) {
            fail("Feature shard {$profile}/{$shard} is empty.");
        }

        foreach ($files as $file) {
            $represented[] = relative_path($file, $root);
        }
    }

    verify_shard_budget($splitter, $featureDirectory, $weightsFile, $profile, $root);

    $counts = array_count_values($represented);
    $duplicates = array_keys(array_filter($counts, static fn (int $count): bool => $count !== 1));
    sort($represented, SORT_STRING);

    if ($represented !== $expectedFiles || $duplicates !== []) {
        report_inventory_difference("Feature shard profile [{$profile}]", $expectedFiles, $represented, $duplicates);
    }
}

/**
 * @param list<string> $expected
 * @param list<string> $actual
 * @param list<string> $duplicates
 */
function report_inventory_difference(string $subject, array $expected, array $actual, array $duplicates = []): never
{
    $missing = array_values(array_diff($expected, $actual));
    $unexpected = array_values(array_diff($actual, $expected));

    fail(sprintf(
        '%s does not represent every feature file exactly once. Missing: [%s]. Unexpected: [%s]. Duplicated: [%s].',
        $subject,
        implode(', ', $missing),
        implode(', ', $unexpected),
        implode(', ', $duplicates),
    ));
}

/**
 * @param list<string> $command
 * @return array{int, string, string}
 */
function run(array $command, string $directory): array
{
    $process = proc_open(
        $command,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $directory,
        null,
        [
            'bypass_shell' => true,
        ],
    );

    if (! is_resource($process)) {
        fail('Unable to start feature shard verification.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    return [$status, (string) $stdout, (string) $stderr];
}

function relative_path(string $path, string $root): string
{
    $normalizedPath = str_replace('\\', '/', $path);
    $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');

    return str_starts_with($normalizedPath, $normalizedRoot . '/')
        ? substr($normalizedPath, strlen($normalizedRoot) + 1)
        : $normalizedPath;
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
