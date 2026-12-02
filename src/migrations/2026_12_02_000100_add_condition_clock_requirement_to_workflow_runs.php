<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Workflow\Support\WorkflowMigration;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Support\ConfiguredV2Models;

return new class() extends WorkflowMigration {
    private const COLUMN = 'condition_wait_resolution_clock_required';

    public $withinTransaction = false;

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        foreach ($this->runTables() as $table) {
            if ($schema->hasTable($table) && ! $schema->hasColumn($table, self::COLUMN)) {
                $this->withSchemaLockBudget(static fn () => $schema->table(
                    $table,
                    static fn (Blueprint $blueprint) => $blueprint->boolean(self::COLUMN)->nullable(),
                ));
            }
        }
    }

    public function rollbackRefusal(Connection $connection): ?string
    {
        foreach ($this->runTables() as $table) {
            $refusal = self::populatedColumnRefusal(
                $connection,
                $table,
                self::COLUMN,
                'Rolling back the condition resolution clock would discard retained workflow replay requirements.',
            );
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        foreach ($this->runTables() as $table) {
            if ($schema->hasColumn($table, self::COLUMN)) {
                $this->dropColumnUnlessRetained($table, self::COLUMN);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function runTables(): array
    {
        $model = ConfiguredV2Models::resolve('run_model', WorkflowRun::class);

        return array_values(array_unique(['workflow_runs', (new $model())->getTable()]));
    }
};
