<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\ProcessFork;
use Tests\TestCase;

final class ProcessForkTest extends TestCase
{
    public function testParentAndChildUseTheirOwnRedisConnections(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Forking needs pcntl and posix.');
        }

        $file = sys_get_temp_dir() . '/process-fork-' . getmypid();
        @unlink($file);
        $before = $this->redisClientId();
        DB::disconnect();
        $pid = ProcessFork::fork();

        if ($pid === 0) {
            file_put_contents($file, (string) $this->redisClientId());
            posix_kill(posix_getpid(), SIGKILL);
        }

        $parent = $this->redisClientId();
        pcntl_waitpid($pid, $status);
        $child = (int) file_get_contents($file);
        @unlink($file);

        $this->assertGreaterThan(0, $child);
        $this->assertNotSame($parent, $child);
        $this->assertNotSame($before, $child);
    }

    private function redisClientId(): int
    {
        return (int) Redis::connection('cache')->command('client', ['id']);
    }
}
