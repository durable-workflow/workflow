<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\NonDatabaseTestCase;
use Workflow\Support\WorkflowMigration;

final class WorkflowMigrationPreviewTest extends NonDatabaseTestCase
{
    #[DataProvider('lockBudgetDrivers')]
    public function testPreviewRecordsTheOperationWithoutSessionQueries(string $driver): void
    {
        $connection = new Connection(
            static fn (): never => throw new RuntimeException('A migration preview must not open a PDO connection.'),
            config: [
                'driver' => $driver,
            ],
        );
        config([
            'workflows.storage.connection' => 'schema_preview',
        ]);
        $manager = DB::getFacadeRoot();
        $this->assertInstanceOf(DatabaseManager::class, $manager);
        DB::shouldReceive('connection')->with('schema_preview')->once()->andReturn($connection);

        $migration = new class() extends WorkflowMigration {
            public function runWithLockBudget(callable $operation): mixed
            {
                return $this->withSchemaLockBudget($operation);
            }
        };
        $sql = 'ALTER TABLE activity_executions ADD COLUMN last_heartbeat_checkpoint TEXT';

        try {
            $queries = $connection->pretend(function () use ($connection, $migration, $sql): void {
                $result = $migration->runWithLockBudget(static function () use ($connection, $sql): string {
                    $connection->statement($sql);

                    return 'operation result';
                });

                $this->assertSame('operation result', $result);
            });
        } finally {
            DB::swap($manager);
        }

        $this->assertSame([$sql], array_column($queries, 'query'));
        $this->assertFalse($connection->pretending());
    }

    public static function lockBudgetDrivers(): iterable
    {
        yield 'MySQL' => ['mysql'];
        yield 'MariaDB' => ['mariadb'];
        yield 'PostgreSQL' => ['pgsql'];
    }
}
