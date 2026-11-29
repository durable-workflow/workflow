<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Container\Container;
use SensitiveParameter;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\PayloadProtection;
use Workflow\Serializers\PayloadProtectionContext;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Contracts\PayloadProtectionKeys;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Models\WorkflowRun;

/** @internal */
final class RunPayloadProtection
{
    public const VERSION = 1;

    public static function version(?WorkflowRun $run): ?int
    {
        $version = $run?->getAttributes()['payload_protection_version'] ?? null;

        return $version === null ? null : (int) $version;
    }

    /**
     * @return array{'$type': 'protected', version: int}|null
     */
    public static function operatorPreview(?int $version, mixed $payload): ?array
    {
        return $version === null || $payload === null ? null : [
            '$type' => 'protected',
            'version' => $version,
        ];
    }

    public static function commandInputVersion(?int $runVersion, ?string $commandType): ?int
    {
        return match ($commandType) {
            CommandType::Start->value, CommandType::Signal->value, CommandType::Update->value => $runVersion,
            default => null,
        };
    }

    public static function seal(
        ?int $version,
        ?string $namespace,
        string $codec,
        string $boundary,
        #[SensitiveParameter] mixed $value,
    ): string {
        if ($version === null) {
            return Serializer::serializeWithCodec($codec, $value);
        }

        $context = self::context($version, $namespace, $codec, $boundary);

        return self::keys($context->namespace)->protect($value, $context);
    }

    public static function open(
        ?int $version,
        ?string $namespace,
        string $codec,
        string $boundary,
        #[SensitiveParameter] string $bytes,
    ): mixed {
        if ($version === null) {
            return Serializer::unserializeWithCodec($codec, $bytes);
        }

        $context = self::context($version, $namespace, $codec, $boundary);

        return self::keys($context->namespace)->openProtected($bytes, $context);
    }

    /**
     * @return array{key_id: string, digest: string}
     */
    public static function commandIntent(
        int $version,
        ?string $namespace,
        string $codec,
        string $boundary,
        #[SensitiveParameter] string $canonicalDigest,
        ?string $keyId = null,
    ): array {
        $context = self::context($version, $namespace, $codec, $boundary);
        $intent = self::keys($context->namespace)->authenticateCommandIntent($canonicalDigest, $context, $keyId);
        $intent['digest'] = CommandIntent::VERSION . ':' . $intent['digest'];

        return $intent;
    }

    public static function signalValue(int $version, ?string $namespace, string $codec, mixed $payload): mixed
    {
        $arguments = self::signalArguments($version, $namespace, $codec, $payload);

        return match (count($arguments)) {
            0 => true,
            1 => $arguments[0],
            default => $arguments,
        };
    }

    /**
     * @return list<mixed>
     */
    public static function signalArguments(
        int $version,
        ?string $namespace,
        string $codec,
        mixed $payload,
    ): array {
        return self::inputArguments($version, $namespace, $codec, 'signal_input', $payload);
    }

    /**
     * @return list<mixed>
     */
    public static function inputArguments(
        int $version,
        ?string $namespace,
        string $codec,
        string $boundary,
        mixed $payload,
    ): array {
        $bytes = ExternalPayloads::payloadBlob($payload, $codec, $namespace);
        $arguments = self::open(
            $version,
            $namespace,
            $codec,
            $boundary,
            $bytes ?? throw new PayloadProtectionException('payload_protection_required'),
        );
        if (! is_array($arguments) || ! array_is_list($arguments)) {
            throw new PayloadProtectionException('payload_plaintext_invalid');
        }

        return $arguments;
    }

    public static function assertWritable(WorkflowRun $run): void
    {
        $version = self::version($run);
        if ($version === null) {
            return;
        }

        $context = self::context($version, $run->namespace, $run->payload_codec ?? 'avro', 'workflow_result');
        if (! self::keys($context->namespace)->canWrite()) {
            throw new PayloadProtectionException('payload_key_unavailable');
        }
    }

    public static function refuseUnsupported(?WorkflowRun $run): void
    {
        if (self::version($run) !== null) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }
    }

    private static function context(
        int $version,
        ?string $namespace,
        string $codec,
        string $boundary
    ): PayloadProtectionContext {
        if ($version !== self::VERSION || CodecRegistry::canonicalize($codec) !== 'avro') {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }

        if ($namespace === null || $namespace === '') {
            throw new PayloadProtectionException('payload_namespace_unavailable');
        }

        return new PayloadProtectionContext($namespace, $boundary);
    }

    private static function keys(string $namespace): PayloadProtection
    {
        $app = Container::getInstance();
        $keys = $app->bound(PayloadProtectionKeys::class)
            ? $app->make(PayloadProtectionKeys::class)->forNamespace($namespace)
            : null;

        return $keys ?? throw new PayloadProtectionException('payload_key_unavailable');
    }
}
