<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Support\Facades\Log;
use Throwable;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Exceptions\WorkflowPayloadDecodeException;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowUpdate;

final class WorkflowPayloadDecoder
{
    /**
     * @param array<string, mixed> $context
     */
    public static function unserializeWithRun(string $serialized, ?WorkflowRun $run, array $context): mixed
    {
        try {
            $codec = CodecRegistry::canonicalize(self::stringValue($run?->payload_codec));
        } catch (Throwable $throwable) {
            throw self::failure($throwable, $context, self::stringValue($run?->payload_codec));
        }
        try {
            $payload = ExternalPayloads::resolveStoredPayload(
                $serialized,
                $codec,
                is_string($run?->namespace) ? $run->namespace : null,
            );

            return Serializer::unserializeWithCodec($codec, $payload);
        } catch (Throwable $throwable) {
            throw self::failure($throwable, $context, $codec);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int, mixed>
     */
    public static function commandArguments(WorkflowCommand $command, array $context): array
    {
        try {
            return $command->payloadArguments();
        } catch (Throwable $throwable) {
            throw self::failure(
                $throwable,
                $context + [
                    'workflow_command_id' => $command->id,
                    'workflow_id' => $command->workflow_instance_id,
                    'run_id' => $command->workflow_run_id,
                ],
                self::stringValue($command->payload_codec),
            );
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function commandTargetName(WorkflowCommand $command, array $context): ?string
    {
        try {
            return $command->targetName();
        } catch (Throwable $throwable) {
            throw self::failure(
                $throwable,
                $context + [
                    'workflow_command_id' => $command->id,
                    'workflow_id' => $command->workflow_instance_id,
                    'run_id' => $command->workflow_run_id,
                ],
                self::stringValue($command->payload_codec),
            );
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int, mixed>
     */
    public static function updateArguments(WorkflowUpdate $update, array $context): array
    {
        try {
            return $update->updateArguments();
        } catch (Throwable $throwable) {
            throw self::failure(
                $throwable,
                $context + [
                    'update_id' => $update->id,
                    'workflow_command_id' => $update->workflow_command_id,
                    'workflow_id' => $update->workflow_instance_id,
                    'run_id' => $update->workflow_run_id,
                    'update_name' => $update->update_name,
                ],
                self::stringValue($update->payload_codec),
            );
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function failure(
        Throwable $throwable,
        array $context,
        ?string $codec,
    ): WorkflowPayloadDecodeException {
        $code = self::errorCode($throwable);
        $diagnostics = array_filter(array_intersect_key($context, array_flip([
            'workflow_id', 'run_id', 'event_id', 'workflow_command_id', 'update_id',
            'signal_name', 'update_name', 'receiver_name', 'history_sequence',
        ])) + [
            'codec' => $codec,
            'exception_type' => $throwable::class,
            'codec_error' => $code,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        Log::warning('Workflow payload decode failed.', $diagnostics);

        $receiver = $diagnostics['signal_name'] ?? $diagnostics['update_name'] ?? $diagnostics['receiver_name'] ?? 'command';

        // A decoder exception's message or cause can contain application data.
        return new WorkflowPayloadDecodeException(
            $diagnostics,
            null,
            sprintf('Failed to decode workflow %s payload (%s).', $receiver, $code),
        );
    }

    private static function errorCode(Throwable $throwable): string
    {
        if ($throwable instanceof CodecDecodeException) {
            return 'invalid_avro_payload';
        }
        if ($throwable instanceof PayloadProtectionException) {
            return 'protected_payload_decode_failed';
        }
        if (str_starts_with($throwable->getMessage(), 'unsupported_payload_codec:')) {
            return 'unsupported_payload_codec';
        }

        return 'payload_decode_failed';
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }
}
