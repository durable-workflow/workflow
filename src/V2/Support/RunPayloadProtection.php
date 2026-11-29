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
