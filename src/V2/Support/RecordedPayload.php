<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use ReflectionMethod;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Exceptions\ExternalPayloadIntegrityException;
use Workflow\V2\Exceptions\RecordedPayloadDecodeException;
use Workflow\V2\Exceptions\WorkflowEntryArgumentsMismatchException;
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
    public static function read(?WorkflowHistoryEvent $event, callable $read): mixed
    {
        try {
            return $read();
        } catch (CodecDecodeException | ExternalPayloadIntegrityException | WorkflowEntryArgumentsMismatchException $error) {
            $sequence = (int) $event?->sequence;
            if ($event === null || $sequence < 1) {
                throw $error;
            }

            $codecError = match (true) {
                $error instanceof CodecDecodeException => 'invalid_avro_payload',
                $error instanceof ExternalPayloadIntegrityException => $error->codecError,
                $error instanceof WorkflowEntryArgumentsMismatchException && $error->bindingReason === 'argument_type_mismatch'
                    => 'value_kind_mismatch',
                default => null,
            };
            if ($codecError === null) {
                throw $error;
            }

            throw new RecordedPayloadDecodeException($sequence, $event->event_type, $codecError);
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
        });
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
        $source = ($accepted->payload['arguments'] ?? null) === null ? $event : $accepted;

        return self::read($source, static function () use ($run, $source, $command, $workflow, $method): array {
            $stored = $source->payload['arguments'] ?? null;
            $codec = $run->payload_codec ?? 'avro';
            $version = RunPayloadProtection::version($run);

            if ($version !== null) {
                $arguments = RunPayloadProtection::inputArguments(
                    $version,
                    $run->namespace,
                    $codec,
                    'update_input',
                    $stored,
                );
            } else {
                $blob = ExternalPayloads::payloadBlob($stored, $codec, $run->namespace);
                $arguments = $blob === null
                    ? $command?->payloadArguments()
                    : Serializer::unserializeWithCodec($codec, $blob);
            }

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
        });
    }
}
