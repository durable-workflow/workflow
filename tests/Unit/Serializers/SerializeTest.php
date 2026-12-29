<?php

declare(strict_types=1);

namespace Tests\Unit\Serializers;

use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use Tests\Fixtures\TestEnum;
use Tests\TestCase;
use Throwable;
use Workbench\App\Models\User;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\AvroMapValue;
use Workflow\Serializers\Base64;
use Workflow\Serializers\Serializer;
use Workflow\Serializers\Y;

final class SerializeTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('dataProvider')]
    public function testSerialize($data): void
    {
        $this->testSerializeUnserialize($data, Y::class, Y::class);
        $this->testSerializeUnserialize($data, Base64::class, Base64::class);
        $this->testSerializeUnserialize($data, Y::class, Base64::class);
        $this->testSerializeUnserialize($data, Base64::class, Y::class);
    }

    public static function dataProvider(): array
    {
        return [
            'array []' => [[]],
            'array [[]]' => [[[]]],
            'array assoc' => [
                [
                    'key' => 'value',
                ],
            ],
            'bool true' => [true],
            'bool false' => [false],
            'enum' => [TestEnum::First],
            'enum[]' => [[TestEnum::First]],
            'int(PHP_INT_MIN)' => [PHP_INT_MIN],
            'int(PHP_INT_MAX)' => [PHP_INT_MAX],
            'int(-1)' => [-1],
            'int(0)' => [0],
            'int(1)' => [1],
            'exception' => [new \Exception('test')],
            'float PHP_FLOAT_EPSILON' => [PHP_FLOAT_EPSILON],
            'float PHP_FLOAT_MIN' => [PHP_FLOAT_MIN],
            'float -PHP_FLOAT_MIN' => [-PHP_FLOAT_MIN],
            'float PHP_FLOAT_MAX' => [PHP_FLOAT_MAX],
            'float(-1.123456789)' => [-1.123456789],
            'float(0.0)' => [0.0],
            'float(1.123456789)' => [1.123456789],
            'null' => [null],
            'string empty' => [''],
            'string foo' => ['foo'],
            'string bytes' => [random_bytes(4096)],
        ];
    }

    public function testSerializableReturnsFalseForClosure(): void
    {
        $this->assertFalse(Serializer::serializable(static function () {
            return 'test';
        }));
    }

    public function testLegacyUnserializeSniffsAvroPayload(): void
    {
        config([
            'workflows.serializer' => 'avro',
        ]);

        $serialized = Serializer::serialize([
            'message' => 'hello',
            'count' => 2,
        ]);

        config([
            'workflows.serializer' => Y::class,
        ]);

        $this->assertSame([
            'message' => 'hello',
            'count' => 2,
        ], Serializer::unserialize($serialized));
    }

    public function testLegacyYPayloadStillWinsOverAvroDefault(): void
    {
        config([
            'workflows.serializer' => Y::class,
        ]);

        $serialized = Serializer::serialize([
            'legacy' => true,
        ]);

        config([
            'workflows.serializer' => 'avro',
        ]);

        $this->assertSame([
            'legacy' => true,
        ], Serializer::unserialize($serialized));
    }

    public function testLegacySerializeKeepsPhpOnlyValuesOnPhpSerializerWhenAvroIsConfigured(): void
    {
        config([
            'workflows.serializer' => 'avro',
        ]);

        $serialized = Serializer::serialize([
            new SerializableClosure(static fn (): string => 'ok'),
        ]);

        $unserialized = Serializer::unserialize($serialized);

        $this->assertInstanceOf(SerializableClosure::class, $unserialized[0]);
        $this->assertSame('ok', $unserialized[0]->getClosure()());
    }

    public function testV2CodecSelectionNeverFallsBackFromAvro(): void
    {
        $value = AvroMapValue::fromPairs([
            ['nested', AvroMapValue::fromPairs([['bytes', AvroBinaryValue::fromBytes("\x00\xFF")]])],
        ]);

        $this->assertSame('avro', Serializer::chooseCodecForData('avro', $value));
        $this->assertSame(
            'avro',
            Serializer::chooseCodecForData(
                'avro',
                AvroMapValue::fromPairs([
                    ['callback', new SerializableClosure(static fn (): string => 'php-only')],
                ]),
            ),
        );
    }

    public function testV2AvroRejectsUnadaptedSerializableClosures(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unsupported_value_type');

        Serializer::serializeWithCodec('avro', [new SerializableClosure(static fn (): string => 'php-only')]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('eloquentValues')]
    public function testV2AvroNamesEloquentModelsInsteadOfModelIdentifier(callable $value, string $expected): void
    {
        try {
            Serializer::serializeWithCodec('avro', $value());
            $this->fail('Eloquent values must not encode as V2 payloads.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($expected, $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{callable, string}>
     */
    public static function eloquentValues(): iterable
    {
        $model = 'unsupported_value_type: Eloquent model ' . User::class
            . ' cannot cross a V2 payload boundary. Pass its key and load the model inside the activity.';

        yield 'top-level model' => [
            static fn (): User => new User(),
            $model,
        ];
        yield 'model in argument list' => [
            static fn (): array => ['first', new User()],
            $model,
        ];
        yield 'model in map' => [
            static fn (): array => [
                'user' => new User(),
            ],
            $model,
        ];
        yield 'model identifier' => [
            static fn (): array => [new ModelIdentifier(User::class, 7, [], null)],
            $model,
        ];
        yield 'model collection' => [
            static fn (): array => [new EloquentCollection([new User()])],
            'unsupported_value_type: Eloquent collection of ' . User::class
                . ' cannot cross a V2 payload boundary. Pass its keys and load the models inside the activity.',
        ];
        yield 'empty model collection' => [
            static fn (): array => [new EloquentCollection()],
            'unsupported_value_type: Eloquent collection cannot cross a V2 payload boundary.'
                . ' Pass its keys and load the models inside the activity.',
        ];
    }

    public function testV2AvroStillNormalizesTopLevelThrowable(): void
    {
        $blob = Serializer::serializeWithCodec('avro', new InvalidArgumentException('boom', 3));
        $decoded = Serializer::unserializeWithCodec('avro', $blob);

        $this->assertSame(InvalidArgumentException::class, $decoded['class']);
        $this->assertSame('boom', $decoded['message']);
        $this->assertSame(3, $decoded['code']);
    }

    private function testSerializeUnserialize($data, $serializer, $unserializer): void
    {
        config([
            'workflows.serializer' => $serializer,
        ]);
        $serialized = Serializer::serialize($data);
        config([
            'workflows.serializer' => $unserializer,
        ]);
        $unserialized = Serializer::unserialize($serialized);
        if (is_object($data)) {
            if ($data instanceof Throwable) {
                $this->assertEquals([
                    'class' => get_class($data),
                    'message' => $data->getMessage(),
                    'code' => $data->getCode(),
                    'line' => $data->getLine(),
                    'file' => $data->getFile(),
                    'trace' => collect($data->getTrace())
                        ->filter(static fn ($trace): bool => Serializer::serializable($trace))
                        ->toArray(),
                ], $unserialized);
            } else {
                $this->assertEqualsCanonicalizing($data, $unserialized);
            }
        } else {
            $this->assertSame($data, $unserialized);
        }
    }
}
