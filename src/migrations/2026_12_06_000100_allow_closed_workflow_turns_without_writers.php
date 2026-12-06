<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Workflow\Support\WorkflowMigration;
use Workflow\V2\Support\WorkflowTaskTurns;

return new class() extends WorkflowMigration {
    public $withinTransaction = false;

    public function up(): void
    {
        $schema = DB::connection($this->getConnection())->getSchemaBuilder();
        $this->withSchemaLockBudget(static fn () => $schema->table(
            WorkflowTaskTurns::TABLE,
            static fn (Blueprint $table) => $table->string('writing_task_id', 26)
                ->nullable()
                ->change()
        ));
    }

    public function rollbackRefusal(Connection $connection): ?string
    {
        if (! $connection->getSchemaBuilder()->hasTable(WorkflowTaskTurns::TABLE)) {
            return null;
        }

        return $connection->table(WorkflowTaskTurns::TABLE)->whereNull('writing_task_id')->exists()
            ? 'Rolling back would discard closed workflow turns restored without a physical task writer.'
            : null;
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection());
        $refusal = $this->rollbackRefusal($connection);
        if ($refusal !== null) {
            throw new LogicException($refusal);
        }

        $this->withSchemaLockBudget(static fn () => $connection->getSchemaBuilder()->table(
            WorkflowTaskTurns::TABLE,
            static fn (Blueprint $table) => $table->string('writing_task_id', 26)
                ->nullable(false)
                ->change()
        ));
    }
};
