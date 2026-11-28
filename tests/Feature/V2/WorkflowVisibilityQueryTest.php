<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Orchestra\Testbench\TestCase;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Support\WorkflowVisibilityQuery;

final class WorkflowVisibilityQueryTest extends TestCase
{
    public function testSameQueriesAsNativeServer(): void
    {
        $source = file_get_contents(__DIR__ . '/../../Fixtures/WorkflowVisibilityQuery/system-and-typed.json');
        $this->assertIsString($source);
        $fixture = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixture['runs'] as $run) {
            $this->createRun(
                $run['id'],
                $run['namespace'],
                RunStatus::from($run['status']),
                $run['amount'],
                $run['region'],
                archived: $run['archived'],
                tags: $run['tags'] ?? [],
                runDefaults: $fixture['run_defaults'],
            );
        }

        $query = new WorkflowVisibilityQuery();
        foreach ($fixture['matches'] as $filter => $expected) {
            $this->assertSame($expected, $query->query($fixture['namespace'], $filter, $fixture['definitions'])
                ->orderBy('id')
                ->pluck('id')
                ->all(), $filter);
        }
        foreach ($fixture['invalid'] as $filter => $message) {
            try {
                $query->query($fixture['namespace'], $filter, $fixture['definitions'])
                    ->count();
                $this->fail('Expected a validation error for ' . $filter);
            } catch (ValidationException $exception) {
                $this->assertSame([$message], $exception->errors()['query'], $filter);
            }
        }
    }

    public function testVisibilityQueryUsesServerPrecedenceAndTypedValuesBeforePaging(): void
    {
        $this->createRun('closed-expensive', 'ops', RunStatus::Failed, 1800, 'EU');
        $this->createRun('closed-cheap', 'ops', RunStatus::Failed, 10, 'EU');
        $this->createRun('open-order', 'ops', RunStatus::Running, 2000, 'US', tags: ['ready', 'verified']);
        $this->createRun('elsewhere', 'other', RunStatus::Failed, 9999, 'EU');
        $this->createRun('case-neighbor', 'Ops', RunStatus::Failed, 9999, 'EU');
        $this->createRun('space-neighbor', 'ops ', RunStatus::Failed, 9999, 'EU');

        $query = new WorkflowVisibilityQuery();
        $filter = 'Status = Failed AND CloseTime >= "2026-11-28T23:45:00.123456+01:00" AND Amount > 1000 OR Region IN (US, "NA") AND NOT Archived';
        $list = $query->query('ops', $filter)
            ->orderBy('id');
        $this->assertSame(2, $list->count());
        $this->assertSame(['space-neighbor'], $query->query('ops ', 'Amount > 1000')->pluck('id')->all());
        $this->assertSame(['closed-expensive'], (clone $list)->limit(1)->pluck('id')->all());
        $this->assertSame(['open-order'], (clone $list)->offset(1)->limit(1)->pluck('id')->all());
        $this->assertSame(['closed-cheap', 'closed-expensive'], $query->query('ops', 'NOT Region IN ("US")')
            ->orderBy('id')
            ->pluck('id')
            ->all());
        $this->assertSame(['closed-expensive'], $query->query('ops', 'customer-closed-expensive')->pluck('id')->all());
        $this->assertSame(['open-order'], $query->query('ops', 'Tags IN (missing, ready)')->pluck('id')->all());
    }

    public function testUnknownFieldsAndInvalidTypedLiteralsReturnQueryValidationErrors(): void
    {
        $this->createRun('open-order', 'ops', RunStatus::Failed, 1800, 'EU', tags: ['ready']);
        $this->createRun('outside', 'other', RunStatus::Failed, 1800, 'EU', 'PrivateOnly');
        $this->createRun('lowercase', 'ops', RunStatus::Failed, 1800, 'EU', 'region');
        $query = new WorkflowVisibilityQuery();

        $this->assertSame(['open-order'], $query->query('ops', 'Region = EU')->pluck('id')->all());
        $this->assertSame(['lowercase'], $query->query('ops', 'region = EU')->pluck('id')->all());

        $cases = [
            'PrivateOnly = EU' => 'Search attribute [PrivateOnly] is not defined in namespace [ops].',
            'Amount > "1000"' => '[Amount] must be compared with an integer literal.',
            'CloseTime > "tomorrow"' => '[CloseTime] must be compared with a datetime literal.',
            'CloseTime = "2026-02-30"' => '[CloseTime] must be compared with a datetime literal.',
            'Status IN (Failed, Running)' => '[Status] must be compared with a string literal.',
            'NOT Tags IN (ready)' => 'keyword_list search attributes do not support NOT IN comparisons.',
        ];
        foreach ($cases as $filter => $message) {
            try {
                $query->query('ops', $filter)
                    ->count();
                $this->fail('Expected a validation error for ' . $filter);
            } catch (ValidationException $exception) {
                $this->assertSame([
                    'query' => [$message],
                ], $exception->errors(), $filter);
            }
        }

        $this->assertSame(0, $query->query('empty', 'Amount > 1000', [
            'Amount' => 'int',
        ])->count());
    }

    public function testDeclaredTypeHandlesOlderNumericStorageAndPreservesMissingValueSemantics(): void
    {
        $this->createRun('int-value', 'ops', RunStatus::Failed, 1800, 'EU');
        $this->createRun('float-value', 'ops', RunStatus::Failed, 5.25, 'EU');
        $this->createRun('no-value', 'ops', RunStatus::Failed, null, 'EU');
        $query = new WorkflowVisibilityQuery();

        $this->assertSame(['int-value'], $query->query('ops', 'NOT Amount IN (5.25)', [
            'Amount' => 'double',
        ])
            ->pluck('id')
            ->all());
        $this->assertSame(['float-value'], $query->query('ops', 'Amount < 6.0', [
            'Amount' => 'double',
        ])
            ->pluck('id')
            ->all());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Search attribute [Amount] has multiple stored types in namespace [ops].');
        $query->query('ops', 'Amount > 1')
            ->count();
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'workflow_visibility');
        $app['config']->set('database.connections.workflow_visibility', [
            'driver' => getenv('DW_TEST_VISIBILITY_DRIVER') ?: 'sqlite',
            'host' => getenv('DW_TEST_VISIBILITY_HOST') ?: 'localhost',
            'database' => getenv('DW_TEST_VISIBILITY_DATABASE') ?: ':memory:',
            'username' => getenv('DW_TEST_VISIBILITY_USERNAME') ?: '',
            'password' => getenv('DW_TEST_VISIBILITY_PASSWORD') ?: '',
            'prefix' => '',
            'charset' => getenv('DW_TEST_VISIBILITY_CHARSET') ?: 'utf8',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $directory = __DIR__ . '/../../../src/migrations/';
        $files = [
            '2026_04_05_000101_create_workflow_runs_table.php',
            '2026_04_05_000106_create_workflow_run_summaries_table.php',
            '2026_04_15_000150_create_workflow_search_attributes_table.php',
            '2026_05_20_000100_add_keyword_list_to_workflow_search_attributes.php',
        ];
        $migrations = [];
        foreach ($files as $file) {
            $migration = require $directory . $file;
            $migration->up();
            $migrations[] = $migration;
        }

        $this->beforeApplicationDestroyed(static function () use ($migrations): void {
            foreach (array_reverse($migrations) as $migration) {
                $migration->down();
            }
        });
    }

    /**
     * @param list<string> $tags
     * @param array{workflow_type?:string,queue?:string,started_at?:string,closed_at?:string} $runDefaults
     */
    private function createRun(
        string $id,
        string $namespace,
        RunStatus $status,
        int|float|null $amount,
        string $region,
        string $regionKey = 'Region',
        bool $archived = false,
        array $tags = [],
        array $runDefaults = [],
    ): void {
        $identity = [
            'id' => $id,
            'workflow_instance_id' => 'orders-' . $id,
            'run_number' => 1,
            'workflow_type' => $runDefaults['workflow_type'] ?? 'orders',
            'queue' => $runDefaults['queue'] ?? 'test',
            'namespace' => $namespace,
            'business_key' => 'customer-' . $id,
            'status' => $status->value,
            'started_at' => $runDefaults['started_at'] ?? '2026-11-28 22:30:00.000000',
            'closed_at' => $status->isTerminal() ? ($runDefaults['closed_at'] ?? '2026-11-28 22:45:00.123456') : null,
        ];
        DB::table('workflow_runs')->insert($identity + [
            'workflow_class' => self::class,
        ]);
        $bucket = $status->statusBucket();
        DB::table('workflow_run_summaries')->insert($identity + [
            'class' => self::class,
            'status_bucket' => $bucket->value,
        ]);

        $this->attribute($id, $regionKey, 'keyword', 'value_keyword', $region);
        $this->attribute($id, 'Archived', 'bool', 'value_bool', $archived);
        if ($amount !== null) {
            $this->attribute(
                $id,
                'Amount',
                is_int($amount) ? 'int' : 'float',
                is_int($amount) ? 'value_int' : 'value_float',
                $amount
            );
        }
        if ($tags !== []) {
            $this->attribute(
                $id,
                'Tags',
                'keyword_list',
                'value_keyword_list',
                json_encode($tags, JSON_THROW_ON_ERROR)
            );
        }
    }

    private function attribute(string $id, string $key, string $type, string $column, mixed $value): void
    {
        DB::table('workflow_search_attributes')->insert([
            'workflow_run_id' => $id,
            'workflow_instance_id' => 'orders-' . $id,
            'key' => $key,
            'type' => $type,
            'upserted_at_sequence' => 0,
            $column => $value,
        ]);
    }
}
