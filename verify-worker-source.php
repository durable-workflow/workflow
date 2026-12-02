<?php

register_shutdown_function(static function (): void {
    $source = (new ReflectionClass(Workflow\V2\Jobs\RunWorkflowTask::class))->getFileName();
    if (! is_string($source) || ! str_starts_with($source, '/legacy/src/')) {
        fwrite(STDERR, "Unexpected worker source path\n");
        exit(49);
    }
    if (hash_file('sha256', $source) !== trim(file_get_contents('/legacy/worker-file.sha256'))) {
        fwrite(STDERR, "Unexpected worker source digest\n");
        exit(50);
    }
    $config = app('config');
    $legacyQueue = app('queue')->connection('redis');
    fwrite(STDOUT, 'LEGACY_CONFIG:' . json_encode([
        'prefix' => $config->get('database.redis.options.prefix'),
        'redis_db' => $config->get('database.redis.default.database'),
        'redis_host' => $config->get('database.redis.default.host'),
        'db_connection' => $config->get('database.default'),
        'db_host' => $config->get('database.connections.mysql.host'),
        'pending' => $legacyQueue->size('bounded-parent'),
    ], JSON_THROW_ON_ERROR) . "\n");
    fwrite(STDOUT, "PUBLISHED_243_WORKER_SOURCE_VERIFIED\n");
});
