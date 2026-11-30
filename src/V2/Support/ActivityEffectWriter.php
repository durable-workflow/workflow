<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Connection;
use LogicException;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

/** @internal */
final class ActivityEffectWriter
{
    public const TABLE = 'activity_effect_admissions';

    public const SCHEMA_VERSION = 1;

    public static function consumer(): ?string
    {
        $registration = config('workflows.v2.activity_effect_consumer');

        return is_string($registration) && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $registration) === 1
            ? $registration
            : null;
    }

    public static function root(): ?Connection
    {
        $writer = ConfiguredV2Models::connection();
        $instance = ConfiguredV2Models::query('instance_model', WorkflowInstance::class)->getModel();
        $configured = config('database.connections.' . $writer->getName());
        if (! in_array($writer->getDriverName(), ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)
            || $writer->transactionLevel() !== 0
            || $writer->getRawReadPdo() !== null
            || (is_array($configured) && (array_key_exists('read', $configured) || array_key_exists(
                'write',
                $configured
            )))) {
            return null;
        }
        foreach ([
            new WorkflowTask(),
            new WorkflowRun(),
            new ActivityAttempt(),
            new ActivityExecution(),
            $instance,
        ] as $model) {
            if ($model->getConnection() !== $writer) {
                return null;
            }
        }

        return $writer->getPdo()
            ->inTransaction() ? null : $writer;
    }

    public static function hasSchema(Connection $writer): bool
    {
        $schema = $writer->getSchemaBuilder();

        $hasColumns = $schema->hasColumns(
            'activity_attempts',
            ['effect_capability_verifier', 'effect_capability_expires_at']
        )
            && $schema->hasColumns(self::TABLE, [
                'scope_digest',
                'schema_version',
                'namespace',
                'workflow_instance_id',
                'consumer_registration',
                'workflow_run_id',
                'activity_execution_id',
                'purpose',
                'workflow_task_id',
                'activity_attempt_id',
                'attempt_number',
                'lease_owner',
                'proof_expires_at',
                'intent_digest',
                'intent_version',
                'receipt_id',
                'provider_operation_id',
                'state',
                'outcome_digest',
            ]);
        if (! $hasColumns) {
            return false;
        }

        $requiredIndexes = [
            'scope_digest' => true,
            'receipt_id' => true,
            'provider_operation_id' => true,
        ];
        foreach ($schema->getIndexes(self::TABLE) as $index) {
            if ($index['unique'] && count($index['columns']) === 1
                && ($index['columns'][0] !== 'scope_digest' || $index['primary'])) {
                unset($requiredIndexes[$index['columns'][0]]);
            }
        }

        return $requiredIndexes === [];
    }

    /**
     * Canonical pruning owns the locked terminal run's transaction.
     */
    public static function retireResolvedReceipts(WorkflowRun $run): void
    {
        $writer = $run->getConnection();
        if (! $writer->getSchemaBuilder()->hasTable(self::TABLE)) {
            return;
        }
        if (! $run->status->isTerminal() || $writer->transactionLevel() === 0 || ! self::hasSchema($writer)) {
            throw new LogicException(
                'Activity effect receipt retirement requires the canonical terminal-run transaction.'
            );
        }

        // Unresolved details remain available to the authenticated consumer
        // even after activity and history rows are pruned.
        $writer->table(self::TABLE)->where('workflow_run_id', $run->id)
            ->where('schema_version', self::SCHEMA_VERSION)
            ->where('state', 'recorded')
            ->update([
                'state' => 'unavailable',
                'namespace' => null,
                'workflow_instance_id' => null,
                'consumer_registration' => null,
                'activity_execution_id' => null,
                'purpose' => null,
                'workflow_task_id' => null,
                'activity_attempt_id' => null,
                'attempt_number' => null,
                'lease_owner' => null,
                'proof_expires_at' => null,
                'intent_digest' => null,
                'intent_version' => null,
                'receipt_id' => null,
                'provider_operation_id' => null,
                'outcome_digest' => null,
            ]);
    }
}
