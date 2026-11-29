<?php

declare(strict_types=1);

// Run against a disposable Native Server and its database. Set DW_TEST_VISIBILITY_SERVER_URL,
// DW_AUTH_TOKEN and the DW_TEST_VISIBILITY_* database variables used by WorkflowVisibilityQueryTest.
$fixture = json_decode(file_get_contents(__DIR__ . '/system-and-typed.json'), true, flags: JSON_THROW_ON_ERROR);
$serverUrl = rtrim(getenv('DW_TEST_VISIBILITY_SERVER_URL') ?: '', '/');
$token = getenv('DW_AUTH_TOKEN');
$driver = getenv('DW_TEST_VISIBILITY_DRIVER');
if ($serverUrl === '' || $token === false || $token === '' || ! in_array($driver, ['mysql', 'pgsql'], true)) {
    throw new RuntimeException('Set the test Server URL, its bearer token and a mysql or pgsql fixture connection.');
}

$request = static function (
    string $method,
    string $path,
    ?string $namespace = null,
    ?array $body = null,
) use ($serverUrl, $token): array {
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
        'X-Durable-Workflow-Control-Plane-Version: 2',
    ];
    if ($namespace !== null) {
        $headers[] = 'X-Namespace: ' . $namespace;
    }
    $request = curl_init($serverUrl . $path);
    curl_setopt_array($request, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($request, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $response = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);

    return [$status, is_string($response) ? json_decode($response, true) : null];
};

for ($attempt = 1; $attempt <= 30; $attempt++) {
    if ($request('GET', '/api/ready')[0] === 200) {
        break;
    }
    if ($attempt === 30) {
        throw new RuntimeException('The disposable Native Server did not become ready.');
    }
    usleep(500_000);
}
foreach (array_unique(array_column($fixture['runs'], 'namespace')) as $namespace) {
    if ($request('POST', '/api/namespaces', body: [
        'name' => $namespace,
        'retention_days' => 30,
    ])[0] !== 201) {
        throw new RuntimeException("Could not register the fixture namespace {$namespace}.");
    }
}
foreach ($fixture['definitions'] as $name => $type) {
    if ($request('POST', '/api/search-attributes', $fixture['namespace'], [
        'name' => $name,
        'type' => $type,
    ])[0] !== 201) {
        throw new RuntimeException("Could not register fixture search attribute {$name}.");
    }
}

$host = getenv('DW_TEST_VISIBILITY_HOST') ?: '127.0.0.1';
$port = getenv('DW_TEST_VISIBILITY_PORT') ?: ($driver === 'mysql' ? '3306' : '5432');
$database = getenv('DW_TEST_VISIBILITY_DATABASE');
$pdo = new PDO(
    "{$driver}:host={$host};port={$port};dbname={$database}",
    getenv('DW_TEST_VISIBILITY_USERNAME'),
    getenv('DW_TEST_VISIBILITY_PASSWORD'),
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ],
);
$pdo->beginTransaction();
$instance = $pdo->prepare(
    'INSERT INTO workflow_instances (id, workflow_class, workflow_type, namespace, business_key, current_run_id, run_count) VALUES (?, ?, ?, ?, ?, ?, 1)'
);
$run = $pdo->prepare(
    'INSERT INTO workflow_runs (id, workflow_instance_id, run_number, workflow_class, workflow_type, namespace, status, business_key, queue, started_at, closed_at) VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$key = $driver === 'mysql' ? '`key`' : '"key"';
$defaults = $fixture['run_defaults'];
$workflowType = $defaults['workflow_type'];
foreach ($fixture['runs'] as $row) {
    $id = $row['id'];
    $workflow = 'orders-' . $id;
    $business = 'customer-' . $id;
    $namespace = $row['namespace'];
    $status = $row['status'];
    $instance->execute([$workflow, $workflowType, $workflowType, $namespace, $business, $id]);
    $closed = in_array($status, ['pending', 'running', 'waiting'], true) ? null : $defaults['closed_at'];
    $run->execute(
        [
            $id,
            $workflow,
            $workflowType,
            $workflowType,
            $namespace,
            $status,
            $business,
            $defaults['queue'],
            $defaults['started_at'],
            $closed,
        ]
    );

    $values = [
        'Region' => ['keyword', 'value_keyword', $row['region']],
        'Archived' => ['bool', 'value_bool', $row['archived'] ? 1 : 0],
    ];
    if ($row['amount'] !== null) {
        $values['Amount'] = ['int', 'value_int', $row['amount']];
    }
    if (isset($row['tags'])) {
        $values['Tags'] = ['keyword_list', 'value_keyword_list', json_encode($row['tags'], JSON_THROW_ON_ERROR)];
    }
    foreach ($values as $name => [$type, $column, $value]) {
        $insert = $pdo->prepare(
            "INSERT INTO workflow_search_attributes (workflow_run_id, workflow_instance_id, {$key}, type, upserted_at_sequence, {$column}) VALUES (?, ?, ?, ?, 0, ?)"
        );
        $insert->execute([$id, $workflow, $name, $type, $value]);
    }
}
$pdo->commit();

$namespace = $fixture['namespace'];
foreach ($fixture['matches'] as $query => $expected) {
    [$status, $result] = $request('GET', '/api/workflows?' . http_build_query([
        'query' => $query,
    ]), $namespace);
    $actual = array_column($result['workflows'] ?? [], 'run_id');
    sort($actual, SORT_STRING);
    if ($status !== 200 || $actual !== $expected) {
        throw new RuntimeException(sprintf(
            'Query [%s] expected %s, got HTTP %d and %s.',
            $query,
            json_encode($expected),
            $status,
            json_encode($actual)
        ));
    }
}
foreach ($fixture['invalid'] as $query => $expected) {
    [$status, $result] = $request('GET', '/api/workflows?' . http_build_query([
        'query' => $query,
    ]), $namespace);
    if ($status !== 422 || ($result['errors']['query'] ?? null) !== [$expected]) {
        throw new RuntimeException(sprintf(
            'Query [%s] did not return HTTP 422 and the expected validation error [%s].',
            $query,
            $expected
        ));
    }
}
printf(
    "%s: %d matching queries and %d matching validation errors.\n",
    $driver,
    count($fixture['matches']),
    count($fixture['invalid'])
);
