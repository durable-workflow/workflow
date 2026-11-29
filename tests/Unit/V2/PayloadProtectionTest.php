<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\PayloadProtection;
use Workflow\Serializers\PayloadProtectionContext;
use Workflow\Serializers\PayloadProtectionException;

#[RequiresPhpExtension('sodium')]
final class PayloadProtectionTest extends TestCase
{
    private const KEY = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    public function testOpensPublishedVectorAfterKeyRotation(): void
    {
        $rotated = new PayloadProtection([
            'vector-key-1' => self::KEY,
            'new-key' => str_repeat('n', 32),
        ], 'new-key');
        $context = new PayloadProtectionContext('tenant-a', 'workflow_input');

        self::assertSame([
            'i' => PHP_INT_MIN,
            'm' => [
                'k' => 'v',
            ],
            'n' => null,
            'u' => 'Iñtërnâtiônàlizætiøn ☃ 𐍈',
        ], $rotated->open(self::vector(), $context));

        $value = [AvroBinaryValue::fromBytes("\x00\xff"), 7, 7.0, 'result'];
        $sealed = $rotated->protect($value, $context);

        self::assertTrue(PayloadProtection::hasFrame($sealed));
        self::assertNotSame($sealed, $rotated->protect($value, $context));
        self::assertEquals($value, (new PayloadProtection([
            'new-key' => str_repeat('n', 32),
        ]))->open($sealed, $context));
    }

    #[DataProvider('invalidContexts')]
    public function testAuthenticatesNamespaceAndBoundary(string $namespace, string $boundary): void
    {
        $transform = new PayloadProtection([
            'vector-key-1' => self::KEY,
        ]);

        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_authentication_failed');

        $transform->open(self::vector(), new PayloadProtectionContext($namespace, $boundary));
    }

    public static function invalidContexts(): iterable
    {
        yield 'another namespace' => ['tenant-b', 'workflow_input'];
        yield 'another field' => ['tenant-a', 'workflow_result'];
    }

    public function testMissingKeyCannotOpenProtectedValue(): void
    {
        $transform = new PayloadProtection([]);

        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_key_unavailable');

        $transform->open(self::vector(), new PayloadProtectionContext('tenant-a', 'workflow_input'));
    }

    public function testDegradedConnectionCannotWritePlaintext(): void
    {
        $transform = new PayloadProtection([
            'vector-key-1' => self::KEY,
        ]);
        self::assertFalse($transform->canWrite());

        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_key_unavailable');

        $transform->protect(['secret'], new PayloadProtectionContext('tenant-a', 'workflow_input'));
    }

    public function testPlaintextReadsRequireAnExplicitSetting(): void
    {
        $context = new PayloadProtectionContext('tenant-a', 'workflow_input');
        $plaintext = Avro::serialize(['old run']);

        self::assertSame(['old run'], (new PayloadProtection([], allowPlaintext: true))->open($plaintext, $context));

        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage('payload_protection_required');

        (new PayloadProtection([]))->open($plaintext, $context);
    }

    #[DataProvider('invalidFrames')]
    public function testRejectsCorruptFrames(string $blob, string $reason): void
    {
        $transform = new PayloadProtection([
            'vector-key-1' => self::KEY,
        ]);

        $this->expectException(PayloadProtectionException::class);
        $this->expectExceptionMessage($reason);

        $transform->open($blob, new PayloadProtectionContext('tenant-a', 'workflow_input'));
    }

    public static function invalidFrames(): iterable
    {
        $frame = (string) base64_decode(self::vector(), true);
        $tampered = substr($frame, 0, -1) . (substr($frame, -1) ^ "\x01");

        yield 'tampered ciphertext' => [base64_encode($tampered), 'payload_authentication_failed'];
        yield 'truncated ciphertext' => [base64_encode(substr($frame, 0, -1)), 'payload_envelope_unsupported'];
        yield 'trailing byte' => [base64_encode($frame . "\x00"), 'payload_envelope_unsupported'];
        yield 'noncanonical base64' => [self::vector() . "\n", 'payload_envelope_unsupported'];
    }

    private static function vector(): string
    {
        // Published ProtectedValue v1 workflow-input-unicode-boundaries vector.
        $fixture = json_decode((string) file_get_contents(
            __DIR__ . '/../../Fixtures/V2/CodecRegression/avro-protected-value-requires-authenticated-reader.json',
        ), true, flags: JSON_THROW_ON_ERROR);

        return $fixture['framing']['wire_base64'];
    }
}
