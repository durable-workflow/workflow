<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use WeakMap;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

/** @internal */
final class ConditionWaitResolutionClock
{
    public const POLICY = 'task_start_v1';

    public const POLICY_FIELD = 'condition_wait_resolution_clock_policy';

    public const AUTHORING_FIELD = 'condition_wait_resolution_clock_authoring';

    public const CLOCK_FIELD = 'condition_wait_resolution_clock';

    public const CLAIM_WAIT_FIELD = 'condition_wait_resolution_clock_wait_id';

    public const REQUIRED_COLUMN = 'condition_wait_resolution_clock_required';

    private const SCHEMA = 'durable-workflow.condition-wait-resolution-clock/v1';

    /**
     * @var WeakMap<Connection, array<string, true>>|null
     */
    private static ?WeakMap $storage = null;

    /**
     * @return array{schema: string, resolved_at: string}
     */
    public static function at(CarbonInterface $instant): array
    {
        return [
            'schema' => self::SCHEMA,
            'resolved_at' => $instant->copy()
                ->utc()
                ->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    public static function read(mixed $value): ?CarbonInterface
    {
        if (! is_array($value) || ($value['schema'] ?? null) !== self::SCHEMA) {
            return null;
        }

        $instant = ReplayClockV1::recordedTime($value['resolved_at'] ?? null);

        return $instant !== null && self::at($instant)['resolved_at'] === $value['resolved_at'] ? $instant : null;
    }

    public static function requiredForRun(WorkflowRun $run): bool
    {
        return self::hasLoadedStorage($run) && $run->getAttribute(self::REQUIRED_COLUMN) === true;
    }

    public static function hasLoadedStorage(WorkflowRun $run): bool
    {
        return array_key_exists(self::REQUIRED_COLUMN, $run->getAttributes());
    }

    public static function storageAvailable(WorkflowRun $model): bool
    {
        $connection = $model->getConnection();
        $table = $model->getTable();
        self::$storage ??= new WeakMap();
        if (isset(self::$storage[$connection][$table])) {
            return true;
        }
        if (! $connection->getSchemaBuilder()->hasColumn($table, self::REQUIRED_COLUMN)) {
            return false;
        }

        self::$storage[$connection] = [
            ...(self::$storage[$connection] ?? []),
            $table => true,
        ];

        return true;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function eventRequiresClock(HistoryEventType $eventType, array $payload): bool
    {
        return match ($eventType) {
            HistoryEventType::ConditionWaitOpened => ($payload[self::POLICY_FIELD] ?? null) === self::POLICY,
            HistoryEventType::ConditionWaitSatisfied => self::read($payload[self::CLOCK_FIELD] ?? null) !== null,
            default => false,
        };
    }

    public static function hasPendingSignalWait(WorkflowRun $run, WorkflowTask $task): bool
    {
        $payload = $task->payload;
        if (($payload[self::AUTHORING_FIELD] ?? null) !== true
            || ($payload['resume_source_kind'] ?? null) !== 'workflow_signal') {
            return false;
        }

        return self::openMarkedWait($run) !== null;
    }

    public static function openMarkedWait(WorkflowRun $run): ?WorkflowHistoryEvent
    {
        if (! self::requiredForRun($run)) {
            return null;
        }

        $marked = ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('workflow_run_id', $run->id)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->where('payload->' . self::POLICY_FIELD, self::POLICY)
            ->get()
            ->keyBy(
                static fn (WorkflowHistoryEvent $opening): string => (string) ($opening->payload['condition_wait_id'] ?? '')
            );
        if ($marked->isEmpty()) {
            return null;
        }

        // A completion may have recorded an opening after hydrating the run.
        $current = clone $run;
        $current->unsetRelation('historyEvents');

        $opening = null;
        foreach (ConditionWaits::forRun($current) as $wait) {
            if ($wait['status'] === 'open' && $wait['source_status'] !== 'timeout_fired'
                && $marked->has($wait['condition_wait_id'])) {
                if ($opening !== null) {
                    return null;
                }
                $opening = $marked->get($wait['condition_wait_id']);
            }
        }

        return $opening;
    }
}
