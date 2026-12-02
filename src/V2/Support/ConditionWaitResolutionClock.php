<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;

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
        return self::markedOpenings()
            ->where('workflow_run_id', $run->id)
            ->exists();
    }

    /**
     * @return Builder<WorkflowHistoryEvent>
     */
    public static function markedOpenings(): Builder
    {
        return ConfiguredV2Models::query('history_event_model', WorkflowHistoryEvent::class)
            ->where('event_type', HistoryEventType::ConditionWaitOpened->value)
            ->where('payload->' . self::POLICY_FIELD, self::POLICY);
    }
}
