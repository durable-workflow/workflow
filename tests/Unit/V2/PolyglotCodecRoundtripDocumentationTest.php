<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use PHPUnit\Framework\TestCase;

/**
 * Pins the language columns, the TypeScript fail-closed codes and the shared
 * decode limits in the polyglot codec round-trip contract. Prose between the
 * tables is not parsed, so editorial changes do not need test changes.
 */
final class PolyglotCodecRoundtripDocumentationTest extends TestCase
{
    private const DOCUMENT = 'docs/architecture/polyglot-codec-roundtrip.md';

    public function testCleanRoundTripTableListsEveryLanguageInReaderOrder(): void
    {
        $this->assertStringContainsString(
            '| Wire shape | Go type | PHP type | Python type | Rust type | TypeScript type |',
            $this->document(),
        );

        foreach ([
            '`null`',
            '`boolean`',
            '`integer`',
            '`double`',
            '`string`',
            '`bytes`',
            '`ArrayValue`',
            '`MapValue`',
        ] as $shape) {
            $row = $this->row('| ' . $shape . ' |');
            $this->assertCount(6, $this->cells($row), $shape . ' must have a cell for every language.');
        }
    }

    public function testTypeScriptRefusalCodesAreDocumented(): void
    {
        foreach ([
            'integer_overflow' => 'A `bigint` outside the signed 64-bit range',
            'non_finite_float' => '`NaN` or either infinity',
            'invalid_utf8_string' => 'A string or map key containing a lone surrogate',
            'invalid_map_key' => 'A `Map` with a key that is not a string',
            'cyclic_value' => 'A value that contains itself',
            'sparse_array' => 'An array with a hole',
            'unsupported_value_type' => 'A class instance (with or without `toJSON`)',
            'unsafe_integer' => 'Decoding a `LongValue` outside',
        ] as $code => $input) {
            $row = $this->row('| ' . $input);
            $this->assertStringEndsWith('| `' . $code . '` |', $row, $code);
        }
    }

    public function testLongValueDecodingNeverSwitchesTypeByMagnitude(): void
    {
        $document = $this->document();

        $this->assertStringContainsString('#### TypeScript `LongValue` decoding', $document);
        $this->assertStringContainsString('Untyped decoding always yields a `number` for `LongValue`.', $document);
        $this->assertStringContainsString('must not decode `LongValue` into a `number | bigint` union', $document);
    }

    public function testDecodeLimitsMatchAcrossSdks(): void
    {
        $this->assertSame(
            ['1,048,576', '1,048,576', '1,048,576', '1,048,576', '1,048,576'],
            array_slice($this->cells($this->row('| Binary Avro values per payload (default) |')), 1),
        );
        $this->assertSame(
            ['1,024', '1,024', '1,024', '1,024', '1,024'],
            array_slice($this->cells($this->row('| Binary Avro nesting depth')), 1),
        );
        $this->assertSame(
            array_fill(0, 5, '64 and 16,384'),
            array_slice($this->cells($this->row('| Avro JSON nesting depth and values')), 1),
        );

        foreach (['avro_value_limit_exceeded', 'avro_block_count_exceeds_input', 'invalid_payload_framing'] as $code) {
            $this->assertStringContainsString('| `' . $code . '` |', $this->document());
        }
    }

    public function testFrameBoundariesRefuseLeftoverBytes(): void
    {
        $document = $this->document();

        $this->assertStringContainsString('## Frame boundaries', $document);
        $this->assertStringContainsString('A binary payload holds exactly one Value.', $document);
        $this->assertStringContainsString('A decoder never returns the part of a frame it could read.', $document);
        $this->assertStringContainsString(
            'https://github.com/durable-workflow/.github/blob/main/conformance/payloads/avro-value-framing-v1.json',
            $document,
        );
    }

    private function document(): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . self::DOCUMENT);
        $this->assertIsString($contents);

        return $contents;
    }

    private function row(string $prefix): string
    {
        $rows = array_values(array_filter(
            explode("\n", $this->document()),
            static fn (string $line): bool => str_starts_with($line, $prefix),
        ));
        $this->assertCount(1, $rows, 'Expected one table row starting with ' . $prefix);

        return $rows[0];
    }

    /**
     * @return list<string>
     */
    private function cells(string $row): array
    {
        $cells = preg_split('/(?<!\\\\)\|/', trim($row, '|'));
        $this->assertIsArray($cells);

        return array_map(static fn (string $cell): string => trim($cell), $cells);
    }
}
