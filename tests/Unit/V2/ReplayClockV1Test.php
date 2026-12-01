<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use PHPUnit\Framework\TestCase;
use Workflow\V2\Support\ReplayClockV1;
use Workflow\V2\Support\WorkflowFiberRunner;

final class ReplayClockV1Test extends TestCase
{
    public function testWorkerReplayRefusesAnUnrecordedGroupClockWithoutChangingTheLegacyResult(): void
    {
        $fixture = json_decode((string) file_get_contents(
            dirname(__DIR__, 2) . '/Fixtures/V2/ReplayRegression/grouped-child-canonical-replay-clock.json'
        ), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($fixture);
        $expected = $fixture['expected']['result'];

        $this->assertSame($expected, $this->replay($fixture));
        $this->assertSame($expected, $this->replay($fixture));

        unset($fixture['history'][array_key_last($fixture['history'])]['recorded_at']);
        $expected[1]['portable'] = null;
        $this->assertSame($expected, $this->replay($fixture));
    }

    public function testCanonicalRoundingOnBothSidesOfTheEpoch(): void
    {
        $times = [
            1 => ReplayClockV1::recordedTime('1970-01-01T01:00:00.000499+01:00'),
            0 => ReplayClockV1::recordedTime('1969-12-31T23:59:59.999501Z'),
        ];
        $this->assertSame($times[0], ReplayClockV1::latestGroupMember($times));

        $times[0] = ReplayClockV1::recordedTime('1969-12-31T23:59:59.999500Z');
        $this->assertSame($times[1], ReplayClockV1::latestGroupMember($times));

        $times[1] = ReplayClockV1::recordedTime('1970-01-01T00:00:00.000500Z');
        $times[0] = ReplayClockV1::recordedTime('1970-01-01T00:00:00.000499Z');
        $this->assertSame($times[1], ReplayClockV1::latestGroupMember($times));
        $this->assertNull(ReplayClockV1::recordedTime('now'));
        $this->assertNull(ReplayClockV1::recordedTime('2026-02-30T00:00:00Z'));
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function replay(array $fixture): array
    {
        $workflow = $fixture['workflow'];
        $step = WorkflowFiberRunner::forClass(
            $workflow['type'],
            'conformance-replay-clock-grouped-child',
            'conformance-replay-clock-grouped-child-run',
            $workflow['arguments'],
            $workflow['payload_codec'],
            $fixture['history'],
        )->step();

        $this->assertTrue($step->completed);
        $this->assertIsArray($step->result);

        return $step->result;
    }
}
