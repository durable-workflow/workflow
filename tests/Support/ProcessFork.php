<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Redis\RedisManager;

/**
 * Forks a test process without sharing its Redis sockets.
 *
 * A child that inherits an open Redis socket writes to it together with its
 * parent. One of them can then read both replies, and the other waits for its
 * own until default_socket_timeout (60 s), while holding its database locks.
 * Database connections stay with the caller, because each test chooses which
 * sessions to keep.
 */
final class ProcessFork
{
    public static function fork(): int
    {
        $app = app();

        if ($app->bound('redis') && $app->resolved('redis')) {
            $redis = $app->make('redis');

            if ($redis instanceof RedisManager) {
                // Both processes connect again when they next use Redis.
                foreach (array_keys($redis->connections() ?? []) as $name) {
                    $redis->purge($name);
                }
            }
        }

        return pcntl_fork();
    }
}
