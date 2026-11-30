<?php

declare(strict_types=1);

namespace Workflow\V2;

use Illuminate\Database\Connection;
use stdClass;
use Workflow\V2\Contracts\ActivityEffectOutcomeAuthorizer;
use Workflow\V2\Support\ActivityEffectAttempt;
use Workflow\V2\Support\ActivityEffectWriter;
use Workflow\V2\Support\CommandIntent;
use Workflow\V2\Support\NamespaceScope;
use Workflow\V2\Support\SqliteTransaction;

/** @experimental Authenticated lookup and outcome acknowledgement for an existing effect receipt. */
final class ActivityEffectOutcomes
{
    public static function lookup(ActivityEffectReceipt $receipt): ActivityEffectResult
    {
        return self::access($receipt, null);
    }

    public static function acknowledge(ActivityEffectReceipt $receipt, string $outcomeDigest): ActivityEffectResult
    {
        if (! self::isDigest($outcomeDigest)) {
            return new ActivityEffectResult('unavailable');
        }

        return self::access($receipt, $outcomeDigest);
    }

    private static function access(ActivityEffectReceipt $receipt, ?string $outcomeDigest): ActivityEffectResult
    {
        $writer = ActivityEffectWriter::root();
        if ($writer === null || ! self::isInScope($receipt)
            || ! app()
                ->bound(ActivityEffectOutcomeAuthorizer::class)) {
            return new ActivityEffectResult('unavailable');
        }

        $authorizer = app(ActivityEffectOutcomeAuthorizer::class);
        $operation = $outcomeDigest === null ? 'lookup' : 'acknowledge';
        if (! $authorizer->allows($receipt, $operation) || ActivityEffectWriter::root() !== $writer
            || ! self::isInScope($receipt) || ! ActivityEffectWriter::hasSchema($writer)) {
            return new ActivityEffectResult('unavailable');
        }

        $decision = SqliteTransaction::run(
            static function (Connection $transaction) use ($writer, $receipt, $outcomeDigest): array {
                if ($transaction !== $writer || $transaction->transactionLevel() !== 1) {
                    return ['unavailable', null];
                }

                return self::readOrSettle($transaction, $receipt, $outcomeDigest);
            },
            attempts: 3,
            connection: $writer,
        );

        return new ActivityEffectResult(
            $decision[0],
            in_array($decision[0], ['recorded', 'reconcile'], true) ? $receipt : null,
            $decision[1],
        );
    }

    /**
     * @return array{0: 'recorded'|'reconcile'|'unavailable'|'conflict', 1: string|null}
     */
    private static function readOrSettle(Connection $writer, ActivityEffectReceipt $receipt, ?string $digest): array
    {
        $query = $writer->table(ActivityEffectWriter::TABLE)->where('receipt_id', $receipt->receiptId);
        $row = $query->lockForUpdate()
            ->first();
        if ($row === null || ! self::matches($row, $receipt)) {
            return ['unavailable', null];
        }
        if ($row->state === 'recorded' && self::isDigest($row->outcome_digest)) {
            return $digest === null || hash_equals($row->outcome_digest, $digest)
                ? ['recorded', $row->outcome_digest]
                : ['conflict', null];
        }
        if (! in_array($row->state, ['reserved', 'indeterminate'], true) || $row->outcome_digest !== null) {
            return ['unavailable', null];
        }
        if ($digest === null) {
            return ['reconcile', null];
        }

        $updated = $query->where('scope_digest', $row->scope_digest)
            ->whereIn('state', ['reserved', 'indeterminate'])
            ->whereNull('outcome_digest')
            ->update([
                'state' => 'recorded',
                'outcome_digest' => $digest,
            ]);

        return $updated === 1 ? ['recorded', $digest] : ['unavailable', null];
    }

    private static function matches(stdClass $row, ActivityEffectReceipt $receipt): bool
    {
        return (string) $row->schema_version === (string) ActivityEffectWriter::SCHEMA_VERSION
            && $row->purpose === ActivityEffectAttempt::PURPOSE && $row->intent_version === CommandIntent::VERSION
            && $row->namespace === $receipt->namespace && $row->workflow_instance_id === $receipt->instanceId
            && $row->consumer_registration === $receipt->consumer && $row->workflow_run_id === $receipt->runId
            && $row->activity_execution_id === $receipt->executionId && $row->receipt_id === $receipt->receiptId
            && $row->provider_operation_id === $receipt->providerOperationId && $row->intent_digest === $receipt->intentDigest;
    }

    private static function isInScope(ActivityEffectReceipt $receipt): bool
    {
        return ActivityEffectWriter::consumer() === $receipt->consumer
            && NamespaceScope::configured()->allows($receipt->namespace)
            && strlen($receipt->receiptId) === 26
            && self::isDigest($receipt->providerOperationId) && self::isDigest($receipt->intentDigest);
    }

    private static function isDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
    }
}
