<?php

declare(strict_types=1);

namespace Tests\Unit\Serializers;

use Illuminate\Container\Container;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\AvroMapValue;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\Serializer;
use Workflow\V2\Exceptions\WorkflowPayloadDecodeException;
use Workflow\V2\Support\WorkflowPayloadDecoder;

final class AvroValueProtocolTest extends TestCase
{
    public function testCanonicalSchemaFingerprintAndGoldenBytes(): void
    {
        self::assertSame(
            trim(
                (string) file_get_contents(
                    __DIR__ . '/../../../resources/protocol/durable_workflow.protocol.Value.v1.avsc'
                )
            ),
            Avro::valueSchemaJson(),
        );
        self::assertSame('e2a33dff55802237', Avro::valueSchemaFingerprint());

        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../resources/protocol/avro-value-v1-golden.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $golden = array_column($fixture['cases'], 'wire_base64', 'name');
        $cases = [
            'null' => null,
            'boolean_false' => false,
            'boolean_true' => true,
            'long_min' => PHP_INT_MIN,
            'long_max' => PHP_INT_MAX,
            'long_7' => 7,
            'double_7' => 7.0,
            'negative_zero' => -0.0,
            'bytes_00ff' => AvroBinaryValue::fromBytes("\x00\xFF"),
            'string_utf8' => 'héllo',
            'array' => [null, true, 7, 7.0, AvroBinaryValue::fromBytes("\x00\xFF"), 'text'],
            'map' => [
                'a' => 1,
                'b' => [false],
            ],
            'map_empty' => AvroMapValue::fromPairs([]),
            'map_key_0' => AvroMapValue::fromPairs([['0', 'zero']]),
            'map_keys_0_1' => AvroMapValue::fromPairs([['0', 'zero'], ['1', 'one']]),
            'nested' => [
                'items' => [[
                    'enabled' => true,
                ], AvroBinaryValue::fromBytes('bytes'), -2.5],
            ],
        ];

        foreach ($cases as $name => $value) {
            $blob = Avro::serialize($value);
            self::assertSame($golden[$name], $blob, $name);
            $decoded = Avro::unserialize($blob);
            self::assertEquals($value, $decoded, $name);
            self::assertSame($blob, Avro::serialize($decoded), $name);
        }
    }

    public function testPhpArrayValuesCrossTheFixedValueBoundary(): void
    {
        $value = [
            'order_id' => 42,
            'items' => ['book', 'pen'],
            'paid' => true,
        ];

        $blob = Serializer::serializeWithCodec('avro', $value);

        self::assertSame($value, Serializer::unserializeWithCodec('avro', $blob));
    }

    public function testExplicitAvroMapPreservesNumericStringKeysWithoutCoercion(): void
    {
        $map = AvroMapValue::fromPairs([['0', 'zero'], ['1', 'one']]);

        self::assertSame([['0', 'zero'], ['1', 'one']], $map->pairs);
        self::assertEquals($map, Avro::unserialize(Avro::serialize($map)));
    }

    public function testExplicitAvroMapRejectsNonStringAndDuplicateKeys(): void
    {
        foreach ([
            [
                'pairs' => [[0, 'zero']],
                'reason' => 'invalid_map_key',
            ],
            [
                'pairs' => [['0', 'first'], ['0', 'second']],
                'reason' => 'duplicate_map_key',
            ],
        ] as $case) {
            try {
                AvroMapValue::fromPairs($case['pairs']);
                self::fail('Expected invalid explicit Avro map entries to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($case['reason'], $exception->getMessage());
            }
        }
    }

    public function testPhpObjectsMustBeAdaptedBeforeEncode(): void
    {
        $value = new \stdClass();
        $value->order_id = 42;

        try {
            Serializer::serializeWithCodec('avro', $value);
            self::fail('Expected an unadapted PHP object to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('unsupported_value_type', $exception->getMessage());
            self::assertStringContainsString('stdClass', $exception->getMessage());
        }
    }

    public function testSharedMalformedFramesUseCanonicalBase64AndFailAsDeclared(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../resources/protocol/avro-value-v1-golden.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ($fixture['malformed_frames'] as $case) {
            $wire = $case['wire_base64'];
            $bytes = base64_decode($wire, true);
            self::assertIsString($bytes, "{$case['name']} must use valid Base64.");
            self::assertSame($wire, base64_encode($bytes), "{$case['name']} must use canonical Base64.");

            if ($case['name'] === 'decoded_non_magic_bytes') {
                self::assertSame('%%%', $bytes, 'JSUl is valid Base64 containing invalid Avro framing bytes.');
            }

            try {
                Avro::unserialize($wire);
                self::fail("Expected {$case['name']} Avro frame to fail.");
            } catch (CodecDecodeException $exception) {
                self::assertStringContainsString($case['error'], $exception->getMessage());

                if ($case['name'] === 'decoded_non_magic_bytes') {
                    self::assertStringContainsString(
                        'expected Avro single-object magic c301',
                        $exception->detail,
                        'JSUl must reach Avro framing validation after Base64 decoding.',
                    );
                }
            }
        }
    }

    public function testSharedFramingVectorsAcceptOnlyOneDatumInCanonicalBase64(): void
    {
        // A byte-identical copy of
        // https://github.com/durable-workflow/.github/blob/main/conformance/payloads/avro-value-framing-v1.json
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../Fixtures/V2/AvroFraming/avro-value-framing-v1.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame('durable-workflow.avro-value-framing/v1', $fixture['fixture_schema']);

        foreach ($fixture['valid'] as $case) {
            self::assertSame(
                $case['wire_base64'],
                Avro::serialize(Avro::unserialize($case['wire_base64'])),
                $case['id']
            );
        }
        $causes = [];
        foreach ($fixture['invalid'] as $case) {
            $causes[$case['cause']] = true;
            try {
                Avro::unserialize($case['wire_base64']);
                self::fail("Expected {$case['id']} to fail.");
            } catch (CodecDecodeException $exception) {
                self::assertStringStartsWith($case['error'] . ':', $exception->detail, $case['id']);
            }
        }
        self::assertSame(['trailing_bytes', 'truncated', 'base64_text'], array_keys($causes));
    }

    public function testSharedAlternateMapOrdersDecodeToTheSameNestedValue(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../resources/protocol/avro-value-v1-golden.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $expected = [
            'outer' => [[
                'left' => 1,
                'right' => AvroBinaryValue::fromBytes('x'),
            ]],
            'tail' => 'done',
        ];

        foreach ($fixture['alternate_map_orders'][0]['wire_base64'] as $blob) {
            $decoded = Avro::unserialize($blob);
            self::assertEquals($expected, $decoded);
            self::assertEquals($expected, Avro::unserialize(Avro::serialize($decoded)));
        }
    }

    public function testCheckedInCodecRegressionCorpusUsesTheOfficialBinding(): void
    {
        $paths = glob(__DIR__ . '/../../Fixtures/V2/CodecRegression/*.json') ?: [];
        sort($paths);
        self::assertNotSame([], $paths);

        foreach ($paths as $path) {
            $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertCodecFixtureUsesOfficialBinding($fixture, $path);
        }
    }

    public function testEncodeRejectExecutionDoesNotReadOptionalWire(): void
    {
        $fixture = [
            'fixture_schema' => 'durable-workflow.codec-regression/v1',
            'id' => 'non-finite-double',
            'protocol' => [
                'codec' => 'avro',
                'fingerprint' => Avro::valueSchemaFingerprint(),
            ],
            'bindings' => ['php'],
            'value' => [
                'type' => 'double',
                'value' => '1e309',
            ],
            'framing' => [
                'encoding' => 'base64',
            ],
            'failure_policy' => [
                'operation' => 'encode_reject',
                'error' => 'non_finite_float',
            ],
        ];

        foreach ([null, 'AA==', 'AQ=='] as $wire) {
            if ($wire === null) {
                unset($fixture['framing']['wire_base64']);
            } else {
                $fixture['framing']['wire_base64'] = $wire;
            }

            self::assertCodecFixtureUsesOfficialBinding($fixture, $wire ?? 'absent wire');
        }
    }

    public function testRejectsPolicyViolations(): void
    {
        foreach (
            [
                'invalid_map_key' => [
                    1 => 'one',
                ],
                'non_finite_float' => INF,
                'invalid_utf8_string' => "\xFF",
            ] as $reason => $value
        ) {
            try {
                Avro::serialize($value);
                self::fail("Expected {$reason}.");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($reason, $exception->getMessage());
            }
        }
    }

    public function testRejectsUnknownFingerprintAndLegacyWrapper(): void
    {
        $bytes = base64_decode(Avro::serialize(null), true);
        $bytes[2] = chr(ord($bytes[2]) ^ 0xFF);

        try {
            Avro::unserialize(base64_encode($bytes));
            self::fail('Expected unknown fingerprint failure.');
        } catch (CodecDecodeException $exception) {
            self::assertStringContainsString('unsupported_payload_schema', $exception->getMessage());
        }

        $this->expectException(CodecDecodeException::class);
        $this->expectExceptionMessage('invalid_payload_framing');
        Avro::unserialize(base64_encode("\x00legacy-wrapper"));
    }

    public function testRecursiveReaderEmitsNoWarnings(): void
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            $value = [
                'nested' => [[
                    'value' => true,
                ]],
            ];
            self::assertSame($value, Avro::unserialize(Avro::serialize($value)));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private static function assertCodecFixtureUsesOfficialBinding(array $fixture, string $context): void
    {
        self::assertSame('durable-workflow.codec-regression/v1', $fixture['fixture_schema'] ?? null);
        self::assertContains('php', $fixture['bindings'] ?? []);

        if (($fixture['protocol']['codec'] ?? null) === 'json') {
            self::assertSame('decode_reject', $fixture['failure_policy']['operation'] ?? null);
            self::assertSame('unsupported_payload_codec', $fixture['failure_policy']['error'] ?? null);

            try {
                CodecRegistry::canonicalize('json');
                self::fail('Expected json-tagged payload codec to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('unsupported_payload_codec', $exception->getMessage());
                self::assertStringContainsString('HTTP document transport', $exception->getMessage());
            }

            return;
        }

        self::assertSame('avro', $fixture['protocol']['codec'] ?? null);
        self::assertSame(Avro::valueSchemaFingerprint(), $fixture['protocol']['fingerprint'] ?? null);

        $expected = self::taggedValue($fixture['value']);
        $value = self::observedCodecValue($fixture, $expected);
        $wire = $fixture['framing']['wire_base64'] ?? null;
        $operation = $fixture['failure_policy']['operation'] ?? null;
        $error = $fixture['failure_policy']['error'] ?? null;
        if (($fixture['framing']['encoding'] ?? null) === 'utf8-blob-text') {
            // The wire bytes are the blob text exactly as received, such as a
            // non-canonical base64 spelling that the corpus can't hold directly.
            self::assertSame('decode_reject', $operation, $fixture['id']);
            $wire = base64_decode((string) $wire, true);
        }

        if ($operation === 'round_trip') {
            self::assertIsString($wire);
            self::assertSame($wire, Avro::serialize($value), $fixture['id']);
            $decoded = Avro::unserialize($wire);
            self::assertEquals($value, $decoded, $fixture['id']);
            self::assertSame($wire, Avro::serialize($decoded), $fixture['id']);
            return;
        }

        try {
            if ($operation === 'decode_reject') {
                self::assertIsString($wire);
                Avro::unserialize($wire);
            } elseif ($operation === 'encode_reject') {
                Avro::serialize($value);
            } else {
                self::fail("Unsupported failure policy in {$context}.");
            }
            self::fail("Expected {$fixture['id']} to be rejected.");
        } catch (InvalidArgumentException|CodecDecodeException $exception) {
            self::assertIsString($error);
            self::assertStringContainsString($error, $exception->getMessage());

            if ($operation === 'decode_reject' && is_string($expected) && $expected !== '') {
                // A rejected payload's application value must not reach the diagnostic (#1405).
                self::assertStringNotContainsString($expected, $exception->getMessage(), $fixture['id']);
                self::assertStringNotContainsString(substr($expected, 0, 8), $exception->getMessage(), $fixture['id']);
                self::assertWorkflowDecoderRejectsWithoutPayloadBytes($wire, $expected, $fixture['id']);
            }
        }
    }

    /**
     * The workflow decoder wraps this codec rejection for replay and its warning.
     */
    private static function assertWorkflowDecoderRejectsWithoutPayloadBytes(
        string $wire,
        string $expected,
        string $id,
    ): void {
        $logger = new class() {
            /**
             * @var list<array{message: string, context: array<string, mixed>}>
             */
            public array $warnings = [];

            /**
             * @param array<string, mixed> $context
             */
            public function warning(string $message, array $context = []): void
            {
                $this->warnings[] = [
                    'message' => $message,
                    'context' => $context,
                ];
            }
        };
        $container = new Container();
        $container->instance('log', $logger);
        $previousApplication = Facade::getFacadeApplication();
        Facade::clearResolvedInstance('log');
        Facade::setFacadeApplication($container);

        try {
            WorkflowPayloadDecoder::unserializeWithRun($wire, null, [
                'receiver_name' => 'codec fixture',
            ]);
            self::fail("Expected the workflow decoder to reject {$id}.");
        } catch (WorkflowPayloadDecodeException $exception) {
            self::assertNull($exception->getPrevious(), $id);
            self::assertSame('invalid_avro_payload', $exception->context['codec_error'] ?? null, $id);
            self::assertArrayNotHasKey('payload_head', $exception->context, $id);
            self::assertCount(1, $logger->warnings, $id);
            self::assertSame($exception->context, $logger->warnings[0]['context'], $id);

            $diagnostics = $exception->getMessage() . json_encode($exception->context, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString(substr($wire, 0, 16), $diagnostics, $id);
            self::assertStringNotContainsString(substr($expected, 0, 8), $diagnostics, $id);
        } finally {
            Facade::clearResolvedInstance('log');
            Facade::setFacadeApplication($previousApplication);
        }
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function taggedValue(array $value): mixed
    {
        return match ($value['type'] ?? null) {
            'null' => null,
            'boolean' => (bool) $value['value'],
            'long' => (int) $value['value'],
            'double' => (float) $value['value'],
            'bytes' => AvroBinaryValue::fromBytes((string) base64_decode((string) $value['base64'], true)),
            'string' => (string) $value['value'],
            'array' => array_map(self::taggedValue(...), is_array($value['items'] ?? null) ? $value['items'] : []),
            'map' => AvroMapValue::fromPairs(array_map(
                static fn (array $entry): array => [(string) $entry['key'], self::taggedValue($entry['value'])],
                is_array($value['entries'] ?? null) ? $value['entries'] : [],
            )),
            default => throw new InvalidArgumentException('Unsupported tagged corpus value.'),
        };
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private static function observedCodecValue(array $fixture, mixed $expected): mixed
    {
        if (($fixture['id'] ?? null) === 'avro-eloquent-model-identifier-named') {
            // #997: a V2 argument holding a model reached the codec as Laravel's
            // ModelIdentifier. The PHP binding encodes that value and must name
            // the user's model class instead of the internal identifier type.
            self::assertInstanceOf(AvroMapValue::class, $expected);
            $model = array_column($expected->pairs, 1, 0);

            return [new ModelIdentifier($model['model_class'], $model['model_key'], [], null)];
        }

        if (($fixture['id'] ?? null) !== 'avro-throwable-trace-object-argument') {
            return $expected;
        }

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $argument = new \stdClass();
            $throwable = self::throwableWithObjectArgumentForCorpus($argument);
            self::assertSame($argument, $throwable->getTrace()[0]['args'][0]);

            $decoded = Serializer::unserializeWithCodec(
                'avro',
                Serializer::serializeWithCodec('avro', $throwable),
            );
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $frame = null;
        foreach ($decoded['trace'] ?? [] as $candidate) {
            if (($candidate['function'] ?? null) === 'throwableWithObjectArgumentForCorpus') {
                $frame = $candidate;
                break;
            }
        }

        self::assertIsArray($frame);
        self::assertInstanceOf(AvroMapValue::class, $expected);
        $observed = [
            'frame_class' => $frame['class'] ?? null,
            'frame_function' => $frame['function'] ?? null,
            'object_argument_omitted' => ! array_key_exists('args', $frame),
        ];
        self::assertSame(
            $expected->pairs,
            array_map(
                static fn (string $key, mixed $value): array => [$key, $value],
                array_keys($observed),
                array_values($observed),
            ),
        );

        return $observed;
    }

    private static function throwableWithObjectArgumentForCorpus(object $argument): \RuntimeException
    {
        return new \RuntimeException('codec regression corpus');
    }
}
