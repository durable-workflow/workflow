<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Workflow\Support\WorkflowMigration;
use Workflow\V2\Support\WorkflowTaskTurns;

return new class() extends WorkflowMigration {
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasTable(WorkflowTaskTurns::INPUTS_TABLE)) {
            $schema->create(WorkflowTaskTurns::INPUTS_TABLE, static function (Blueprint $table): void {
                $table->string('workflow_run_id', 26);
                $table->unsignedBigInteger('history_sequence');
                $table->unsignedBigInteger('turn_sequence');
                $table->primary(['workflow_run_id', 'history_sequence']);
            });
        }
    }

    public function rollbackRefusal(Connection $connection): ?string
    {
        if ($connection->getSchemaBuilder()->hasTable(WorkflowTaskTurns::INPUTS_TABLE)
            && $connection->table(WorkflowTaskTurns::INPUTS_TABLE)->useWritePdo()->exists()) {
            return 'Rolling back workflow task turn inputs would discard recorded input applications.';
        }

        return null;
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $refusal = $this->rollbackRefusal($schema->getConnection());
        if ($refusal !== null) {
            throw new LogicException($refusal);
        }

        $schema->dropIfExists(WorkflowTaskTurns::INPUTS_TABLE);
    }
};
