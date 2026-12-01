<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Workflow;

/**
 * Reads portable and legacy Workflow time around root signal waits (.github#215).
 */
final class TestSignalReplayClockWorkflow extends Workflow
{
    public function handle(bool $select = true): array
    {
        $reads = [
            'entry' => self::read(),
        ];

        if ($select) {
            Workflow::select([
                'first' => static fn () => Workflow::activity('golden.activity-one'),
                'second' => static fn () => Workflow::activity('golden.activity-two'),
            ]);
            $reads['selected'] = self::read();
        }

        $signal = Workflow::awaitSignal('approve');
        $reads['signaled'] = self::read();

        // The first execution persists its post-wait read as activity input.
        // A one-member group gives the timeout wait an available prior value.
        $signaledRead = $reads['signaled'];
        [$echo] = Workflow::all([
            static fn () => Workflow::activity('golden.echo', $signaledRead),
        ]);
        $reads['echoed'] = self::read();

        $late = Workflow::await('approve', 5);
        $reads['timeout'] = self::read();

        return [
            'signal' => $signal,
            'late' => $late,
            'echo' => $echo,
            'reads' => $reads,
        ];
    }

    /**
     * @return array{portable: string|null, legacy: string}
     */
    private static function read(): array
    {
        return [
            'portable' => WorkflowFiberContext::replayClockV1()?->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
            'legacy' => Workflow::now()->utc()->format('Y-m-d\\TH:i:s.u\\Z'),
        ];
    }
}
