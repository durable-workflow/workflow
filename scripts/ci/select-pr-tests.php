<?php

declare(strict_types=1);

$options = getopt('', ['config:', 'weights:', 'weight-profile:', 'output-dir:', 'changed-files::']);

$configPath = parse_path_option($options, 'config');
$weightsPath = parse_path_option($options, 'weights');
$weightProfile = parse_string_option($options, 'weight-profile');
$outputDir = normalize_path(parse_path_option($options, 'output-dir'));
$changedFilesPath = isset($options['changed-files']) && is_scalar($options['changed-files'])
    ? (string) $options['changed-files']
    : null;

$config = decode_json_object($configPath);
$weightsDocument = decode_json_object($weightsPath);
$weights = $weightsDocument[$weightProfile] ?? null;

if (! is_array($weights)) {
    fail("Weights file [{$weightsPath}] does not contain profile [{$weightProfile}].");
}

$budget = positive_number($config, 'changed_feature_budget_seconds');
$unknownWeight = positive_number($config, 'unknown_feature_weight_seconds');
$unitContracts = string_list($config, 'unit_contracts');
$smokeTests = smoke_tests($config);

foreach ($unitContracts as $file) {
    assert_test_file($file, 'tests/Unit/');

    $contents = (string) file_get_contents($file);

    if (
        ! str_contains($contents, 'use PHPUnit\\Framework\\TestCase;')
        || str_contains($contents, 'use Tests\\TestCase;')
    ) {
        fail("Unit contract [{$file}] must extend PHPUnit's database-independent TestCase directly.");
    }
}

$requiredBehaviors = [
    'durable-dispatch',
    'signal-update-order',
    'query-replay',
    'persisted-payload',
];
$actualBehaviors = array_column($smokeTests, 'behavior');
sort($actualBehaviors, SORT_STRING);
$sortedRequiredBehaviors = $requiredBehaviors;
sort($sortedRequiredBehaviors, SORT_STRING);

if ($actualBehaviors !== $sortedRequiredBehaviors) {
    fail('The MySQL smoke selection must contain each required behavior exactly once.');
}

$fallbackFiles = [];
$fallbackTests = [];

foreach ($smokeTests as $smokeTest) {
    assert_test_file($smokeTest['file'], 'tests/Feature/');

    if (! preg_match('/^test[A-Za-z0-9_]+$/', $smokeTest['test'])) {
        fail("Invalid PHPUnit test method [{$smokeTest['test']}].");
    }

    $contents = (string) file_get_contents($smokeTest['file']);

    if (! preg_match('/function\s+' . preg_quote($smokeTest['test'], '/') . '\s*\(/', $contents)) {
        fail("Smoke method [{$smokeTest['test']}] does not exist in [{$smokeTest['file']}].");
    }

    $fallbackFiles[$smokeTest['file']] = true;
    $fallbackTests[] = $smokeTest['test'];
}

$changedFiles = changed_files($changedFilesPath);
$affected = affected_feature_files($changedFiles);
$candidates = [];

foreach ($affected['files'] as $file => $reason) {
    $weight = $weights[$file] ?? $unknownWeight;

    if ((! is_int($weight) && ! is_float($weight)) || $weight <= 0) {
        fail("Weight for [{$file}] must be a positive number.");
    }

    $candidates[] = [
        'file' => $file,
        'weight' => (float) $weight,
        'profiled' => array_key_exists($file, $weights),
        'rank' => $reason['rank'],
        'distance' => $reason['distance'],
        'via' => $reason['via'],
    ];
}

// Changed test code outranks changed product code, and a closer reference
// outranks a transitive one. Within one tier the cheapest files go first, so
// the budget covers as many affected files as possible.
usort(
    $candidates,
    static fn (array $a, array $b): int => ($a['rank'] <=> $b['rank'])
        ?: ($a['distance'] <=> $b['distance'])
        ?: ($a['weight'] <=> $b['weight'])
        ?: strcmp($a['file'], $b['file'])
);

$selected = [];
$omitted = [];
$selectedWeight = 0.0;

foreach ($candidates as $candidate) {
    if ($selectedWeight + $candidate['weight'] <= $budget) {
        $selected[] = $candidate;
        $selectedWeight += $candidate['weight'];

        continue;
    }

    $omitted[] = $candidate;
}

if (! is_dir($outputDir) && ! mkdir($outputDir, 0777, true) && ! is_dir($outputDir)) {
    fail("Unable to create output directory [{$outputDir}].");
}

write_lines("{$outputDir}/unit-files.txt", $unitContracts);
write_lines("{$outputDir}/mysql-fallback-files.txt", array_keys($fallbackFiles));
write_lines("{$outputDir}/mysql-changed-files.txt", array_column($selected, 'file'));
write_lines(
    "{$outputDir}/mysql-fallback-filter.txt",
    [
        '/(?:^|::)(?:'
        . implode('|', array_map(static fn (string $test): string => preg_quote($test, '/'), $fallbackTests))
        . ')(?: with data set .*)?$/',
    ]
);

$summary = [
    'selection=high-signal-fallback+bounded-changed-feature-tests',
    sprintf('unit_contract_files=%d', count($unitContracts)),
    sprintf('changed_class_seeds=%d', $affected['seeds']),
    sprintf('reference_files_scanned=%d', $affected['scanned']),
    sprintf('changed_feature_budget_seconds=%.3f', $budget),
    sprintf('changed_feature_selected_seconds=%.3f', $selectedWeight),
    sprintf('changed_feature_candidates=%d', count($candidates)),
    sprintf('changed_feature_selected=%d', count($selected)),
    sprintf('changed_feature_omitted=%d', count($omitted)),
    'fallback:',
];

foreach ($smokeTests as $smokeTest) {
    $summary[] = sprintf(
        '  %s %s::%s',
        $smokeTest['behavior'],
        $smokeTest['file'],
        $smokeTest['test']
    );
}

$summary[] = 'changed-feature-selected:';

foreach ($selected as $candidate) {
    $summary[] = candidate_summary($candidate);
}

$summary[] = 'changed-feature-omitted:';

foreach ($omitted as $candidate) {
    $summary[] = candidate_summary($candidate);
}

write_lines("{$outputDir}/summary.txt", $summary);

/**
 * @param array<string, mixed> $options
 */
function parse_path_option(array $options, string $name): string
{
    $value = parse_string_option($options, $name);

    if ($value === '') {
        fail("--{$name} must not be empty.");
    }

    return $value;
}

/**
 * @param array<string, mixed> $options
 */
function parse_string_option(array $options, string $name): string
{
    if (! isset($options[$name]) || ! is_scalar($options[$name])) {
        fail("--{$name} is required.");
    }

    return (string) $options[$name];
}

/**
 * @return array<string, mixed>
 */
function decode_json_object(string $path): array
{
    if (! is_file($path)) {
        fail("JSON file [{$path}] does not exist.");
    }

    try {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail("Unable to decode JSON file [{$path}]: {$exception->getMessage()}");
    }

    if (! is_array($decoded) || array_is_list($decoded)) {
        fail("JSON file [{$path}] must contain an object.");
    }

    return $decoded;
}

/**
 * @param array<string, mixed> $config
 */
function positive_number(array $config, string $key): float
{
    $value = $config[$key] ?? null;

    if ((! is_int($value) && ! is_float($value)) || $value <= 0) {
        fail("Configuration value [{$key}] must be a positive number.");
    }

    return (float) $value;
}

/**
 * @param array<string, mixed> $config
 * @return list<string>
 */
function string_list(array $config, string $key): array
{
    $value = $config[$key] ?? null;

    if (! is_array($value) || $value === []) {
        fail("Configuration value [{$key}] must be a non-empty list.");
    }

    foreach ($value as $item) {
        if (! is_string($item) || $item === '') {
            fail("Configuration value [{$key}] must contain only non-empty strings.");
        }
    }

    return array_values(array_unique($value));
}

/**
 * @param array<string, mixed> $config
 * @return list<array{behavior: string, file: string, test: string}>
 */
function smoke_tests(array $config): array
{
    $value = $config['mysql_smoke'] ?? null;

    if (! is_array($value) || $value === []) {
        fail('Configuration value [mysql_smoke] must be a non-empty list.');
    }

    $tests = [];

    foreach ($value as $item) {
        if (! is_array($item)) {
            fail('Each MySQL smoke entry must be an object.');
        }

        $behavior = $item['behavior'] ?? null;
        $file = $item['file'] ?? null;
        $test = $item['test'] ?? null;

        if (! is_string($behavior) || ! is_string($file) || ! is_string($test)) {
            fail('Each MySQL smoke entry must contain string behavior, file, and test values.');
        }

        $tests[] = compact('behavior', 'file', 'test');
    }

    return $tests;
}

function assert_test_file(string $file, string $prefix): void
{
    $normalized = normalize_path($file);

    if ($normalized !== $file || ! str_starts_with($file, $prefix) || ! str_ends_with($file, 'Test.php')) {
        fail("Test file [{$file}] is outside the expected [{$prefix}] test surface.");
    }

    if (! is_file($file)) {
        fail("Test file [{$file}] does not exist.");
    }
}

/**
 * @return list<string>
 */
function changed_files(?string $path): array
{
    if ($path === null || $path === '' || ! is_file($path)) {
        return [];
    }

    $files = [];

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $file) {
        $file = normalize_path(trim($file));

        if ($file !== '') {
            $files[$file] = true;
        }
    }

    $files = array_keys($files);
    sort($files, SORT_STRING);

    return $files;
}

/**
 * PSR-4 roots whose classes can change what a feature test exercises. Test
 * code (rank 0) outranks product code (rank 1) when the budget is short.
 *
 * @return array<string, array{namespace: string, rank: int}>
 */
function class_roots(): array
{
    return [
        'tests/' => ['namespace' => 'Tests\\', 'rank' => 0],
        'workbench/app/' => ['namespace' => 'Workbench\\App\\', 'rank' => 0],
        'src/' => ['namespace' => 'Workflow\\', 'rank' => 1],
    ];
}

function is_feature_test_file(string $file): bool
{
    return str_starts_with($file, 'tests/Feature/') && str_ends_with($file, 'Test.php');
}

/**
 * @return array{class: string, rank: int}|null
 */
function class_for_file(string $file): ?array
{
    foreach (class_roots() as $prefix => $root) {
        if (! str_starts_with($file, $prefix) || ! str_ends_with($file, '.php')) {
            continue;
        }

        $segments = explode('/', substr($file, strlen($prefix), -4));

        foreach ($segments as $segment) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
                return null;
            }
        }

        return [
            'class' => $root['namespace'] . implode('\\', $segments),
            'rank' => $root['rank'],
        ];
    }

    return null;
}

/**
 * Select feature tests affected by the changed files.
 *
 * A changed feature test selects itself. A changed class under tests/,
 * workbench/app/, or src/ selects every feature test that references it,
 * directly or through other test-support classes. References propagate only
 * through test code, never through src/, so one product change cannot expand
 * into the whole product dependency graph. The search reads each test-support
 * file once and visits each class at most once, so it is bounded by the size
 * of the test tree. The caller's time budget bounds what actually runs.
 *
 * @param list<string> $changedFiles
 * @return array{
 *     files: array<string, array{rank: int, distance: int, via: string}>,
 *     seeds: int,
 *     scanned: int
 * }
 */
function affected_feature_files(array $changedFiles): array
{
    $files = [];
    $seeds = [];

    foreach ($changedFiles as $file) {
        if (is_feature_test_file($file) && is_file($file)) {
            $files[$file] = ['rank' => 0, 'distance' => 0, 'via' => $file];
        }

        $class = class_for_file($file);

        if ($class !== null) {
            $seeds[$class['rank']][$class['class']] = $file;
        }
    }

    if ($seeds === []) {
        return ['files' => $files, 'seeds' => 0, 'scanned' => 0];
    }

    ksort($seeds);
    $index = reference_index();
    $visited = [];

    // Breadth-first search per rank, lowest rank first, gives every feature
    // test its best (rank, distance) without revisiting a class.
    foreach ($seeds as $rank => $rankSeeds) {
        ksort($rankSeeds, SORT_STRING);
        $queue = [];

        foreach ($rankSeeds as $class => $via) {
            if (! isset($visited[$class])) {
                $visited[$class] = true;
                $queue[] = [$class, 0, $via];
            }
        }

        for ($position = 0; $position < count($queue); $position++) {
            [$class, $distance, $via] = $queue[$position];

            foreach ($index['referrers'][$class] ?? [] as $referrer) {
                if (is_feature_test_file($referrer) && ! isset($files[$referrer])) {
                    $files[$referrer] = ['rank' => $rank, 'distance' => $distance + 1, 'via' => $via];
                }

                $referrerClass = $index['classes'][$referrer] ?? null;

                if ($referrerClass !== null && ! isset($visited[$referrerClass])) {
                    $visited[$referrerClass] = true;
                    $queue[] = [$referrerClass, $distance + 1, $via];
                }
            }
        }
    }

    ksort($files, SORT_STRING);

    return [
        'files' => $files,
        'seeds' => array_sum(array_map('count', $seeds)),
        'scanned' => count($index['classes']),
    ];
}

/**
 * Map each class name to the test-code files that mention it.
 *
 * @return array{referrers: array<string, list<string>>, classes: array<string, string>}
 */
function reference_index(): array
{
    $referrers = [];
    $classes = [];

    foreach (['tests', 'workbench/app'] as $directory) {
        foreach (php_files($directory) as $file) {
            $class = class_for_file($file);

            if ($class === null) {
                continue;
            }

            $classes[$file] = $class['class'];

            foreach (referenced_classes((string) file_get_contents($file)) as $referenced) {
                $referrers[$referenced][] = $file;
            }
        }
    }

    return ['referrers' => $referrers, 'classes' => $classes];
}

/**
 * @return list<string>
 */
function php_files(string $directory): array
{
    if (! is_dir($directory)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $entry) {
        if ($entry instanceof SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
            $files[] = normalize_path($entry->getPathname());
        }
    }

    sort($files, SORT_STRING);

    return $files;
}

/**
 * A conservative textual reading of the class names a PHP file can refer to:
 * qualified names (imports and fully qualified uses), group imports, and
 * unqualified names resolved against the file's own namespace. Extra names
 * only widen the candidate set, which the time budget still bounds.
 *
 * @return list<string>
 */
function referenced_classes(string $contents): array
{
    $identifier = '[A-Za-z_][A-Za-z0-9_]*';
    $names = [];

    preg_match_all(
        '/(?<![A-Za-z0-9_\\\\$])\\\\?(' . $identifier . '(?:\\\\' . $identifier . ')+)(?![A-Za-z0-9_\\\\])/',
        $contents,
        $qualified
    );

    foreach ($qualified[1] as $name) {
        $names[$name] = true;
    }

    preg_match_all(
        '/^\s*use\s+\\\\?(' . $identifier . '(?:\\\\' . $identifier . ')*)\\\\\{([^}]*)\}/m',
        $contents,
        $groups,
        PREG_SET_ORDER
    );

    foreach ($groups as $group) {
        foreach (explode(',', $group[2]) as $member) {
            if (preg_match('/^\s*(' . $identifier . '(?:\\\\' . $identifier . ')*)/', $member, $match)) {
                $names[$group[1] . '\\' . $match[1]] = true;
            }
        }
    }

    if (preg_match('/^\s*namespace\s+(' . $identifier . '(?:\\\\' . $identifier . ')*)\s*;/m', $contents, $namespace)) {
        preg_match_all(
            '/(?<![A-Za-z0-9_\\\\$>:])([A-Z][A-Za-z0-9_]*)(?![A-Za-z0-9_\\\\])/',
            $contents,
            $unqualified
        );

        foreach ($unqualified[1] as $name) {
            $names[$namespace[1] . '\\' . $name] = true;
        }
    }

    return array_keys($names);
}

/**
 * @param array{file: string, weight: float, profiled: bool, rank: int, distance: int, via: string} $candidate
 */
function candidate_summary(array $candidate): string
{
    $reason = $candidate['distance'] === 0
        ? ''
        : sprintf(
            ' (via %s, %d %s)',
            $candidate['via'],
            $candidate['distance'],
            $candidate['distance'] === 1 ? 'hop' : 'hops'
        );

    return sprintf(
        '  %.3f%s %s%s',
        $candidate['weight'],
        $candidate['profiled'] ? '' : ' (conservative-default)',
        $candidate['file'],
        $reason
    );
}

function normalize_path(string $path): string
{
    return str_replace('\\', '/', $path);
}

/**
 * @param list<string> $lines
 */
function write_lines(string $path, array $lines): void
{
    $contents = $lines === [] ? '' : implode(PHP_EOL, $lines) . PHP_EOL;

    if (file_put_contents($path, $contents) === false) {
        fail("Unable to write [{$path}].");
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);

    exit(1);
}
