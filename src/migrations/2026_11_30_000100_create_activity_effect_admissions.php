<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Workflow\Support\WorkflowMigration;

return new class() extends WorkflowMigration {
    private const ATTEMPTS = 'activity_attempts';

    private const ADMISSIONS = 'activity_effect_admissions';

    private const VERIFIER = 'effect_capability_verifier';

    private const EXPIRES_AT = 'effect_capability_expires_at';

    public $withinTransaction = false;

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $this->withSchemaLockBudget(static function () use ($schema): void {
            if (! $schema->hasColumn(self::ATTEMPTS, self::VERIFIER)) {
                $schema->table(
                    self::ATTEMPTS,
                    static fn (Blueprint $table) => $table->string(self::VERIFIER, 64)->nullable(),
                );
            }
            if (! $schema->hasColumn(self::ATTEMPTS, self::EXPIRES_AT)) {
                $schema->table(
                    self::ATTEMPTS,
                    static fn (Blueprint $table) => $table->bigInteger(self::EXPIRES_AT)->nullable(),
                );
            }
            if ($schema->hasTable(self::ADMISSIONS)) {
                return;
            }

            $schema->create(self::ADMISSIONS, static function (Blueprint $table): void {
                $table->string('scope_digest', 64)
                    ->primary();
                $table->unsignedSmallInteger('schema_version');
                $table->string('namespace')
                    ->nullable();
                $table->string('workflow_instance_id', 26)
                    ->nullable();
                $table->string('consumer_registration', 128)
                    ->nullable();
                $table->string('workflow_run_id', 26)
                    ->index('activity_effect_admissions_run');
                $table->string('activity_execution_id', 26)
                    ->nullable();
                $table->string('purpose', 40)
                    ->nullable();
                $table->string('workflow_task_id', 26)
                    ->nullable();
                $table->string('activity_attempt_id', 26)
                    ->nullable();
                $table->unsignedInteger('attempt_number')
                    ->nullable();
                $table->string('lease_owner')
                    ->nullable();
                $table->bigInteger('proof_expires_at')
                    ->nullable();
                $table->string('intent_digest', 64)
                    ->nullable();
                $table->string('intent_version', 16)
                    ->nullable();
                $table->string('receipt_id', 26)
                    ->nullable()
                    ->unique('activity_effect_admissions_receipt');
                $table->string('provider_operation_id', 64)
                    ->nullable()
                    ->unique('activity_effect_admissions_operation');
                $table->string('state', 24);
                $table->string('outcome_digest', 64)
                    ->nullable();
            });
        });
    }

    public function rollbackRefusal(Connection $connection): ?string
    {
        if ($connection->getSchemaBuilder()->hasTable(self::ADMISSIONS)
            && $connection->table(self::ADMISSIONS)->useWritePdo()->exists()) {
            return 'Rolling back activity effect admission would discard receipts or retained markers.';
        }

        $message = 'Rolling back activity effect admission would discard issued attempt proof bindings.';
        return self::populatedColumnRefusal($connection, self::ATTEMPTS, self::VERIFIER, $message)
            ?? self::populatedColumnRefusal($connection, self::ATTEMPTS, self::EXPIRES_AT, $message);
    }

    public function down(): void
    {
        $this->refuseRetainedRollback();
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists(self::ADMISSIONS);
        foreach ([self::EXPIRES_AT, self::VERIFIER] as $column) {
            if ($schema->hasColumn(self::ATTEMPTS, $column)) {
                $schema->table(self::ATTEMPTS, static fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
