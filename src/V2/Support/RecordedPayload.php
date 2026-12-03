<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use ReflectionMethod;
use TypeError;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Exceptions\ExternalPayloadIntegrityException;
use Workflow\V2\Exceptions\RecordedPayloadDecodeException;
use Workflow\V2\Exceptions\WorkflowEntryArgumentsMismatchException;
use Workflow\V2\Exceptions\WorkflowPayloadDecodeException;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Workflow;

/** @internal */
final class RecordedPayload
{
    /**
     * @template T
     * @param callable(): T $read
     * @return T
     */
    public static function read(
        ?WorkflowHistoryEvent $event,
        callable $read,
        ?WorkflowRun $run = null,
        ?WorkflowHistoryEvent $payloadEvent = null,
    ): mixed {
        try {
            return $read();
        } catch (CodecDecodeException | ExternalPayloadIntegrityException | WorkflowEntryArgumentsMismatchException $error) {
            $sequence = (int) $event?->sequence;
            if ($event === null || $sequence < 1 || ! ($event->event_type instanceof HistoryEventType)) {
                throw $error;
            }

            $sourceCodecError = $error instanceof ExternalPayloadIntegrityException
                && $error->codecError === ExternalPayloadIntegrityException::SIZE_MISMATCH ? $error->codecError : null;
            $codecError = match (true) {
                $error instanceof CodecDecodeException => 'invalid_avro_payload',
                $error instanceof ExternalPayloadIntegrityException
                    && $error->codecError === ExternalPayloadIntegrityException::SHA256_MISMATCH => $error->codecError,
                $error instanceof WorkflowEntryArgumentsMismatchException && $error->bindingReason === 'argument_type_mismatch'
                    => 'value_kind_mismatch',
                default => null,
            };
            if ($codecError === null && $sourceCodecError === null) {
                throw $error;
            }

            // An applied signal can store a separately encoded value.
            // Its receipt identifies the input, and this position locates its failed copy.
            $payloadSequence = (int) $payloadEvent?->sequence;
            $payloadSequence = $payloadSequence > $sequence ? $payloadSequence : null;
            $payloadSha256 = $payloadSequence !== null && $error instanceof ExternalPayloadIntegrityException
                ? $error->referenceSha256 : null;
            $context = array_filter([
                'workflow_id' => $run?->workflow_instance_id,
                'run_id' => $run?->id ?? $event->workflow_run_id,
                'event_id' => $event->id,
                'signal_name' => $event->payload['signal_name'] ?? null,
                'update_name' => $event->payload['update_name'] ?? null,
                'codec' => $event->payload['payload_codec'] ?? $run?->payload_codec ?? 'avro',
                'exception_type' => $error::class,
                'history_sequence' => $sequence,
                'codec_error' => $codecError,
                'source_codec_error' => $sourceCodecError,
                'payload_sequence' => $payloadSequence,
                'payload_sha256' => $payloadSha256,
            ], static fn (mixed $value): bool => $value !== null);
            if (Log::getFacadeRoot() !== null) {
                Log::warning('Workflow payload decode failed.', $context);
            }

            throw new RecordedPayloadDecodeException(
                $sequence,
                $event->event_type,
                $codecError,
                $context,
                $sourceCodecError,
                $payloadSequence,
                $payloadSha256,
            );
        }
    }

    /**
     * @template T
     * @param callable(): T $read
     * @return T
     */
    public static function readSignal(WorkflowHistoryEvent $event, callable $read, ?WorkflowRun $run): mixed
    {
        try {
            return self::read(self::signalSource($event, $run), $read, $run, $event);
        } catch (CodecDecodeException | InvalidArgumentException | TypeError $error) {
            $code = str_starts_with($error->getMessage(), 'unsupported_payload_codec:')
                ? 'unsupported_payload_codec' : 'invalid_avro_payload';
            $context = array_filter([
                'workflow_id' => $run?->workflow_instance_id,
                'run_id' => $run?->id ?? $event->workflow_run_id,
                'event_id' => $event->id,
                'signal_name' => $event->payload['signal_name'] ?? null,
                'codec' => $event->payload['payload_codec'] ?? $run?->payload_codec ?? 'avro',
                'exception_type' => $error::class,
                'history_sequence' => $event->sequence,
                'codec_error' => $code,
            ], static fn (mixed $value): bool => $value !== null);
            if (Log::getFacadeRoot() !== null) {
                Log::warning('Workflow payload decode failed.', $context);
            }

            throw new WorkflowPayloadDecodeException(
                $context,
                null,
                'Failed to decode a workflow signal payload (' . $code . ').'
            );
        }
    }

    public static function activityResult(WorkflowHistoryEvent $event, ?WorkflowRun $run): mixed
    {
        return self::read($event, static function () use ($event, $run): mixed {
            $eventCodec = $event->payload['payload_codec'] ?? null;
            $codec = is_string($eventCodec) && $eventCodec !== '' ? $eventCodec : $run?->payload_codec;
            $serialized = ExternalPayloads::payloadBlob($event->payload['result'] ?? null, $codec, $run?->namespace);
            $version = RunPayloadProtection::version($run);

            if ($version !== null) {
                return RunPayloadProtection::open(
                    $version,
                    $run->namespace,
                    $codec ?? 'avro',
                    'activity_result',
                    $serialized ?? throw new PayloadProtectionException('payload_protection_required'),
                );
            }

            return $serialized === null ? null : Serializer::unserializeWithCodec($codec, $serialized);
        }, $run);
    }

    /**
     * @return array<int|string, mixed>
     */
    public static function updateParameters(
        WorkflowRun $run,
        WorkflowHistoryEvent $event,
        ?WorkflowCommand $command,
        Workflow $workflow,
        string $method,
    ): array {
        $accepted = ConditionWaitInputOrder::appliedUpdateAcceptedEvent($run, $event);
        $acceptedArguments = $accepted->payload['arguments'] ?? null;
        $appliedArguments = $event->payload['arguments'] ?? null;
        $source = $acceptedArguments === null ? $event : $accepted;
        if ($acceptedArguments !== null && $appliedArguments !== null && $acceptedArguments !== $appliedArguments) {
            // Older retained histories may carry a separate application copy.
            // Check the committed input before replaying that application.
            self::read(
                $accepted,
                static fn (): mixed => self::updateArguments($run, $acceptedArguments, $command),
                $run
            );
            $source = $event;
        }

        return self::read($source, static function () use ($run, $source, $command, $workflow, $method): array {
            $arguments = self::updateArguments($run, $source->payload['arguments'] ?? null, $command);
            $target = new ReflectionMethod($workflow, $method);
            $parameters = $workflow->resolveMethodDependencies(
                is_array($arguments) ? array_values($arguments) : [],
                $target,
            );
            try {
                WorkflowEntryArguments::assertInvocation($workflow, $target, $parameters);
            } catch (WorkflowEntryArgumentsMismatchException $mismatch) {
                if ($mismatch->bindingReason === 'argument_type_mismatch') {
                    throw $mismatch;
                }
            }

            return $parameters;
        }, $run);
    }

    private static function signalSource(WorkflowHistoryEvent $event, ?WorkflowRun $run): WorkflowHistoryEvent
    {
        if ($run === null || $event->event_type !== HistoryEventType::SignalApplied) {
            return $event;
        }

        $commandId = $event->workflow_command_id ?? $event->payload['workflow_command_id'] ?? null;
        $signalId = $event->payload['signal_id'] ?? null;
        if ($commandId === null && $signalId === null) {
            return $event;
        }

        return $run->historyEvents->first(
            static fn (WorkflowHistoryEvent $received): bool => $received->event_type === HistoryEventType::SignalReceived
                && $received->sequence < $event->sequence
                && (
                    ($commandId !== null && $received->workflow_command_id === $commandId)
                    || ($signalId !== null && ($received->payload['signal_id'] ?? null) === $signalId)
                ),
        ) ?? $event;
    }

    private static function updateArguments(WorkflowRun $run, mixed $stored, ?WorkflowCommand $command): mixed
    {
        $codec = $run->payload_codec ?? 'avro';
        $version = RunPayloadProtection::version($run);
        if ($version !== null) {
            return RunPayloadProtection::inputArguments(
                $version,
                $run->namespace,
                $codec,
                'update_input',
                $stored,
            );
        }

        $blob = ExternalPayloads::payloadBlob($stored, $codec, $run->namespace);

        return $blob === null
            ? $command?->payloadArguments()
            : Serializer::unserializeWithCodec($codec, $blob);
    }
}
