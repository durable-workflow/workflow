<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

    private const SCHEMA = 'durable-workflow.condition-wait-resolution-clock/v1';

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
        return self::capabilityHistory()
            ->where('workflow_run_id', $run->id)
            ->exists();
    }

    /**
     * Embedded history can already carry the clock without a service-authored
     * opening. A worker must also preserve that clock when replaying an import.
     * @return Builder<WorkflowHistoryEvent>
     */
    public static function capabilityHistory(): Builder
    {
        return ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where(static function (Builder $history): void {
                $history->where(self::markOpening(...))
                    ->orWhere(static fn (Builder $resolution) => $resolution
                        ->where('event_type', HistoryEventType::ConditionWaitSatisfied->value)
                        ->where('payload->' . self::CLOCK_FIELD . '->schema', self::SCHEMA));
            });
    }

    public static function hasPendingSignalWait(WorkflowRun $run, WorkflowTask $task): bool
    {
        $payload = $task->payload;
        if (($payload[self::AUTHORING_FIELD] ?? null) !== true
            || ($payload['resume_source_kind'] ?? null) !== 'workflow_signal') {
            return false;
        }

        $openWaitIds = [];
        foreach (ConditionWaits::forRun($run) as $wait) {
            if ($wait['status'] === 'open' && $wait['source_status'] !== 'timeout_fired') {
                $openWaitIds[] = $wait['condition_wait_id'];
            }
        }

        return $openWaitIds !== [] && self::markedOpenings()
            ->where('workflow_run_id', $run->id)
            ->whereIn('payload->condition_wait_id', $openWaitIds)
            ->exists();
    }

    /**
     * @return Builder<WorkflowHistoryEvent>
     */
    private static function markedOpenings(): Builder
    {
        return self::markOpening(ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class));
    }

    /**
     * @param Builder<WorkflowHistoryEvent> $history
     * @return Builder<WorkflowHistoryEvent>
     */
    private static function markOpening(Builder $history): Builder
    {
        return $history->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->where('payload->' . self::POLICY_FIELD, self::POLICY);
    }
}
