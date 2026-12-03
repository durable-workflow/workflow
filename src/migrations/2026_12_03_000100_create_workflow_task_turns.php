<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Workflow\Support\WorkflowMigration;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\WorkflowTaskTurns;

return new class() extends WorkflowMigration {
    public $withinTransaction = false;

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasTable(WorkflowTaskTurns::TABLE)) {
            $schema->create(WorkflowTaskTurns::TABLE, static function (Blueprint $table): void {
                $table->string('workflow_run_id', 26);
                $table->unsignedBigInteger('turn_sequence');
                $table->unsignedBigInteger('history_start_sequence');
                $table->unsignedBigInteger('history_end_sequence')
                    ->nullable();
                $table->string('writing_task_id', 26);
                $table->primary(['workflow_run_id', 'turn_sequence']);
            });
        }

        foreach ($this->runTables() as $table) {
            if ($schema->hasTable($table) && ! $schema->hasColumn($table, WorkflowTaskTurns::TRACKING_COLUMN)) {
                $this->withSchemaLockBudget(static fn () => $schema->table(
                    $table,
                    static fn (Blueprint $blueprint) => $blueprint->boolean(
                        WorkflowTaskTurns::TRACKING_COLUMN
                    )->nullable(),
                ));
            }
        }
    }

    public function rollbackRefusal(Connection $connection): ?string
    {
        $message = 'Rolling back workflow task turns would discard recorded workflow replay boundaries.';
        if ($connection->getSchemaBuilder()->hasTable(WorkflowTaskTurns::TABLE)
            && $connection->table(WorkflowTaskTurns::TABLE)->useWritePdo()->exists()) {
            return $message;
        }

        foreach ($this->runTables() as $table) {
            $refusal = self::populatedColumnRefusal($connection, $table, WorkflowTaskTurns::TRACKING_COLUMN, $message);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    public function down(): void
    {
        $this->refuseRetainedRollback();
        foreach ($this->runTables() as $table) {
            $this->dropColumnUnlessRetained($table, WorkflowTaskTurns::TRACKING_COLUMN);
        }
        Schema::connection($this->getConnection())->dropIfExists(WorkflowTaskTurns::TABLE);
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
