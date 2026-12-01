<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\UpdateMethod;
use Workflow\V2\Support\WorkflowFiberContext;
use Workflow\V2\Workflow;

/**
 * Reads portable and legacy Workflow time around root condition waits (.github#215).
 */
final class TestConditionReplayClockWorkflow extends Workflow
{
    private bool $approved = false;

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

        $satisfied = Workflow::await(fn (): bool => $this->approved, null, 'approved');
        $reads['satisfied'] = self::read();

        // The first execution persists its post-wait read as activity input.
        // A one-member group gives the timeout wait an available prior value.
        $satisfiedRead = $reads['satisfied'];
        [$echo] = Workflow::all([
            static fn () => Workflow::activity('golden.echo', $satisfiedRead),
        ]);
        $reads['echoed'] = self::read();

        $timedOut = ! Workflow::await(static fn (): bool => false, 5, 'deadline');
        $reads['timeout'] = self::read();

        // Neither wait records history, so both stay after the last recorded command.
        Workflow::await(static fn (): bool => true, null, 'immediate');
        $reads['immediate'] = self::read();

        $zero = Workflow::await(static fn (): bool => false, 0, 'zero');
        $reads['zero'] = self::read();

        return [
            'satisfied' => $satisfied,
            'zero' => $zero,
            'timed_out' => $timedOut,
            'echo' => $echo,
            'reads' => $reads,
        ];
    }

    #[UpdateMethod]
    public function approve(): bool
    {
        $this->approved = true;

        return true;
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
