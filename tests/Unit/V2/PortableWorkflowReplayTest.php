<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Fixtures\V2\TestPortableActivityCausesWorkflow;
use Tests\TestCase;
use Workflow\V2\Support\WorkflowReplayer;

final class PortableWorkflowReplayTest extends TestCase
{
    private const KEY = 'published-sdk-replay-fixture';

    public function testReplaysSignedPortableCauses(): void
    {
        TestPortableActivityCausesWorkflow::$calls = 0;
        $this->expectsDatabaseQueryCount(0);
        $state = (new WorkflowReplayer())->replayPortableExport(
            self::fixture(),
            TestPortableActivityCausesWorkflow::class,
            self::KEY,
        );

        self::assertNull($state->current);
        self::assertSame(1, TestPortableActivityCausesWorkflow::$calls);
        self::assertInstanceOf(TestPortableActivityCausesWorkflow::class, $state->workflow);
        $failure = $state->workflow->failure;
        self::assertSame('ledger.limit_exceeded', $failure['type']);
        self::assertSame('The ledger limit was exceeded', $failure['message']);
        self::assertTrue($failure['non_retryable']);
        self::assertEquals([
            'codec' => 'avro',
            'blob' => 'wwHioz3/VYAiNwQO',
        ], $failure['details']);
        self::assertEquals([
            [
                'type' => 'ledger.storage_busy',
                'message' => 'Storage busy at "café/账本".',
            ],
            [
                'type' => 'ledger.connection_reset',
                'message' => "Connection reset at worker\\pool.\nRetry later.",
            ],
        ], $failure['causes']);
    }

    public function testPortableHistoryWithoutCausesKeepsTheExistingFailureFields(): void
    {
        $bundle = self::bundle();
        $bundle->replay_body->workflow->workflow_class = 'A recorded class is metadata';
        unset($bundle->replay_body->history_events[4]->payload->exception->causes);
        unset($bundle->replay_body->history_events[6]->payload->exception->causes);

        $state = (new WorkflowReplayer())->replayPortableExport(
            self::sign($bundle, null),
            TestPortableActivityCausesWorkflow::class,
        );

        self::assertNull($state->current);
        self::assertInstanceOf(TestPortableActivityCausesWorkflow::class, $state->workflow);
        self::assertSame('ledger.limit_exceeded', $state->workflow->failure['type']);
        self::assertArrayNotHasKey('causes', $state->workflow->failure);
    }

    #[DataProvider('invalidExports')]
    public function testInvalidPortableHistoryIsRefusedBeforeTheWorkflowRuns(
        string $case,
        string $expectedMessage,
    ): void {
        TestPortableActivityCausesWorkflow::$calls = 0;
        $bundle = self::bundle();
        $key = self::KEY;
        $json = match ($case) {
            'wrong key' => self::fixture(),
            'duplicate' => str_replace(
                '"schema_version": 1',
                '"schema_version": 1, "schema_version": 1',
                self::fixture()
            ),
            'checksum' => str_replace('ledger.storage_busy', 'ledger.storage_ready', self::fixture()),
            default => self::invalidSignedBundle($bundle, $case),
        };

        if ($case === 'wrong key') {
            $key = 'different-test-key';
        }

        try {
            (new WorkflowReplayer())->replayPortableExport($json, TestPortableActivityCausesWorkflow::class, $key);
            self::fail('Portable replay unexpectedly accepted the fixture.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($expectedMessage, $error->getMessage());
            self::assertStringNotContainsString('café', $error->getMessage());
            self::assertSame(0, TestPortableActivityCausesWorkflow::$calls);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidExports(): array
    {
        return [
            'signature' => ['wrong key', 'signature'],
            'required signature' => ['unsigned', 'signature'],
            'checksum' => ['checksum', 'checksum'],
            'duplicate key' => ['duplicate', 'JSON'],
            'tracked' => ['tracked', 'turn-aware'],
            'incomplete' => ['incomplete', 'complete, unredacted'],
            'redacted' => ['redacted', 'complete, unredacted'],
            'invalid arguments' => ['invalid arguments', 'invalid Avro arguments'],
            'invalid retry flag' => ['retry flag', 'invalid activity retryability'],
            'object masquerading as list' => ['object', 'activity failure causes'],
            'unknown cause field' => ['unknown member', 'activity failure causes'],
            'nonterminal excessive bytes' => ['oversized', '16,384 bytes'],
        ];
    }

    private static function fixture(): string
    {
        $contents = file_get_contents(
            __DIR__ . '/../../Fixtures/V2/ReplayRegression/portable-signed-activity-causes.json'
        );
        self::assertIsString($contents);
        $fixture = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsString($fixture['portable_export'] ?? null);

        return $fixture['portable_export'];
    }

    private static function bundle(): stdClass
    {
        $bundle = json_decode(self::fixture(), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $bundle);

        return $bundle;
    }

    private static function invalidSignedBundle(stdClass $bundle, string $case): string
    {
        $body = $bundle->replay_body;
        $exception = $body->history_events[4]->payload->exception;

        match ($case) {
            'tracked' => $body->workflow_task_turns = [],
            'incomplete' => $body->history_complete = false,
            'redacted' => $body->redaction->applied = true,
            'invalid arguments' => $body->payloads->arguments->data = 'invalid fixture blob',
            'retry flag' => $exception->non_retryable = 'false',
            'object' => $exception->causes = (object) $exception->causes,
            'unknown member' => $exception->causes[0]->stack = 'unexpected fixture field',
            'oversized' => $exception->causes = array_fill(0, 8, (object) [
                'type' => 'example.error',
                'message' => str_repeat('é', 1024),
            ]),
            'unsigned' => null,
        };

        return self::sign($bundle, $case === 'unsigned' ? null : self::KEY);
    }

    private static function sign(stdClass $bundle, ?string $key): string
    {
        unset($bundle->integrity);
        $canonical = json_encode(self::order($bundle), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $bundle->integrity = [
            'canonicalization' => 'json-recursive-ksort-v1',
            'checksum_algorithm' => 'sha256',
            'checksum' => hash('sha256', $canonical),
        ];

        if ($key !== null) {
            $bundle->integrity['signature_algorithm'] = 'hmac-sha256';
            $bundle->integrity['signature'] = hash_hmac('sha256', $canonical, $key);
        }

        return json_encode($bundle, JSON_THROW_ON_ERROR);
    }

    private static function order(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map(self::order(...), $fields);
        }

        return is_array($value) ? array_map(self::order(...), $value) : $value;
    }
}
