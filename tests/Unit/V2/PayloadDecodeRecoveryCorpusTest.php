<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PayloadDecodeRecoveryCorpusTest extends TestCase
{
    public function testEmbeddedFixtureMatchesThePinnedSharedCorpus(): void
    {
        $checkout = getenv('WORKFLOW_PAYLOAD_DECODE_CORPUS_CHECKOUT');
        if (! is_string($checkout) || $checkout === '') {
            self::markTestSkipped('Set WORKFLOW_PAYLOAD_DECODE_CORPUS_CHECKOUT to verify the pinned source.');
        }

        $commit = (new Process(['git', 'rev-parse', 'HEAD'], $checkout))->mustRun()->getOutput();
        self::assertSame('55eddb71adb9b493b1b622865b95315f3234ad61', trim($commit));
        $shared = file_get_contents($checkout . '/conformance/payloads/payload-decode-recovery-v1.json');
        $embedded = file_get_contents(
            dirname(__DIR__, 2) . '/Fixtures/V2/PayloadDecodeRecovery/payload-decode-recovery-v1.json',
        );
        self::assertIsString($shared);
        self::assertSame($shared, $embedded);
        $corpus = json_decode($shared, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            ['activity_result', 'signal_input', 'update_input', 'child_result', 'external_payload'],
            array_column($corpus['cases'], 'id'),
        );
    }
}
