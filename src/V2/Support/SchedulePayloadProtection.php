<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use InvalidArgumentException;
use Workflow\Serializers\PayloadProtection;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\CommandContext;
use Workflow\V2\Models\WorkflowSchedule;
use Workflow\V2\Workflow;

/** @internal Protected application-owned schedule action inputs. */
final class SchedulePayloadProtection
{
    private const VERSION = 'payload_protection_version';

    private const INPUT = 'protected_input';

    public static function marked(array $action): bool
    {
        return array_key_exists(self::VERSION, $action) || array_key_exists(self::INPUT, $action);
    }

    public static function prepare(
        array $action,
        string $namespace,
        bool $protect,
        ?CommandContext $context,
        array $current = [],
    ): array {
        if (self::marked($action)
            || (($protect || self::marked($current)) && $context?->supportsProtectedPayloads() === false)) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }
        if (! $protect) {
            if (self::marked($current)) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            return $action;
        }
        $workflowClass = $action['workflow_class'] ?? null;
        if (! is_string($workflowClass) || ! is_subclass_of($workflowClass, Workflow::class)) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }
        $arguments = $action['input'] ?? [];
        if (! is_array($arguments) || ! array_is_list($arguments)) {
            throw new PayloadProtectionException('payload_plaintext_invalid');
        }
        unset($action['input']);
        $version = RunPayloadProtection::VERSION;
        $stored = null;
        if (self::marked($current)) {
            [$previous] = self::validateStoredInput($current);
            $previousArguments = RunPayloadProtection::inputArguments(
                $version,
                $namespace,
                'avro',
                'workflow_input',
                $previous
            );
            if (Serializer::serializeWithCodec('avro', $previousArguments) === Serializer::serializeWithCodec(
                'avro',
                $arguments
            )) {
                $stored = $previous;
            }
        }
        if ($stored === null) {
            $sealed = RunPayloadProtection::seal($version, $namespace, 'avro', 'workflow_input', $arguments);
            StructuralLimits::guardPayloadSize($sealed);
            $stored = ExternalPayloads::externalizeForNamespace($sealed, 'avro', $namespace);
            StructuralLimits::guardPayloadSize($stored);
        }

        $prepared = $action + [
            self::VERSION => $version,
            self::INPUT => $stored,
        ];
        $sorted = $prepared;
        $previous = $current;
        ksort($sorted);
        ksort($previous);

        return $sorted === $previous ? $current : $prepared;
    }

    public static function storedInput(WorkflowSchedule $schedule): string
    {
        [$stored, $bytes] = self::validateStoredInput(is_array($schedule->action) ? $schedule->action : []);
        StructuralLimits::guardPayloadSizeBytes($bytes);

        return $stored;
    }

    public static function operatorAction(array $action): array
    {
        if (self::marked($action)) {
            $version = $action[self::VERSION] ?? null;
            $action['input'] = [
                '$type' => 'protected',
                ...(is_int($version) ? [
                    'version' => $version,
                ] : []),
            ];
            unset($action[self::INPUT]);
        }

        return $action;
    }

    /**
     * @return array{string, int}
     */
    private static function validateStoredInput(array $action): array
    {
        if (($action[self::VERSION] ?? null) !== RunPayloadProtection::VERSION) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }
        $stored = $action[self::INPUT] ?? null;
        if (array_key_exists('input', $action) || ! is_string($stored) || $stored === '') {
            throw new PayloadProtectionException('payload_protection_required');
        }
        if (ExternalPayloads::isStoredReference($stored)) {
            try {
                $envelope = ExternalPayloads::storedEnvelope($stored);
            } catch (InvalidArgumentException $exception) {
                throw new PayloadProtectionException('payload_envelope_unsupported', previous: $exception);
            }
            if (($envelope['codec'] ?? null) !== 'avro') {
                throw new PayloadProtectionException('payload_envelope_unsupported');
            }

            return [$stored, $envelope['external_storage']['size_bytes']];
        }
        if (! PayloadProtection::hasFrame($stored)) {
            throw new PayloadProtectionException('payload_protection_required');
        }

        return [$stored, strlen($stored)];
    }
}
