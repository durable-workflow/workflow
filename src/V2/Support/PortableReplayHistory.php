<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use InvalidArgumentException;
use JsonException;
use stdClass;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\Serializer;
use Workflow\V2\Enums\HistoryEventType;

/** @internal */
final class PortableReplayHistory
{
    private const SCHEMA = 'durable-workflow.portable.history-export';

    /**
     * @return array<string, mixed>
     */
    public static function read(string $json, ?string $signingKey): array
    {
        try {
            $envelope = UniqueJson::decode($json);

            if (! $envelope instanceof stdClass || count(get_object_vars($envelope)) !== 4
                || ($envelope->schema ?? null) !== self::SCHEMA || ($envelope->schema_version ?? null) !== 1
                || ! ($envelope->integrity ?? null) instanceof stdClass
                || ! ($envelope->replay_body ?? null) instanceof stdClass) {
                throw new InvalidArgumentException('Expected a revision-1 portable history export.');
            }

            $integrity = $envelope->integrity;
            unset($envelope->integrity);
            $canonical = json_encode(
                self::order($envelope),
                JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            );
            self::verify($integrity, $canonical, $signingKey);
            self::validateBody($envelope->replay_body);

            return json_decode($canonical, true, 512, JSON_THROW_ON_ERROR)['replay_body'];
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid portable history JSON.');
        }
    }

    /**
     * @param list<array{type: string, message: string}> $causes
     */
    private static function checkCauseBytes(array $causes): void
    {
        $encoded = json_encode(
            $causes,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        if (strlen($encoded) > 16_384) {
            throw new InvalidArgumentException('Recorded activity failure causes exceed 16,384 bytes.');
        }
    }

    private static function verify(stdClass $integrity, string $canonical, ?string $key): void
    {
        $checksum = $integrity->checksum ?? null;

        if (($integrity->canonicalization ?? null) !== 'json-recursive-ksort-v1'
            || ($integrity->checksum_algorithm ?? null) !== 'sha256'
            || ! is_string($checksum) || ! hash_equals(hash('sha256', $canonical), $checksum)) {
            throw new InvalidArgumentException('Portable history checksum verification failed.');
        }

        if (property_exists($integrity, 'key_id')) {
            self::requiredText($integrity->key_id);
        }

        if (! property_exists($integrity, 'signature_algorithm') && ! property_exists($integrity, 'signature')
            && $key === null) {
            return;
        }

        $signature = $integrity->signature ?? null;

        if (($integrity->signature_algorithm ?? null) !== 'hmac-sha256' || ! is_string($signature)
            || $key === null || $key === '' || ! hash_equals(hash_hmac('sha256', $canonical, $key), $signature)) {
            throw new InvalidArgumentException('Portable history signature verification failed.');
        }
    }

    private static function validateBody(stdClass $body): void
    {
        foreach (['workflow_task_turns', 'workflow_task_turn_inputs', 'workflow_task_open_turn'] as $field) {
            if (property_exists($body, $field)) {
                throw new InvalidArgumentException('Portable tracked history requires a turn-aware replayer.');
            }
        }

        foreach (['schema', 'schema_version', 'integrity'] as $field) {
            if (property_exists($body, $field)) {
                throw new InvalidArgumentException('Portable replay requires an unframed replay body.');
            }
        }

        $workflow = $body->workflow ?? null;
        $redaction = $body->redaction ?? null;

        if (! $workflow instanceof stdClass || ($body->history_complete ?? null) !== true
            || ($workflow->details_state ?? null) === 'pruned'
            || ($redaction !== null && (! $redaction instanceof stdClass
                || ($redaction->applied ?? false) !== false || ($redaction->paths ?? []) !== []))) {
            throw new InvalidArgumentException('Portable replay requires complete, unredacted history.');
        }

        foreach (['workflow_type', 'instance_id', 'run_id'] as $field) {
            self::requiredText($workflow->{$field} ?? null);
        }

        $events = $body->history_events ?? null;

        if (! is_array($events) || $events === [] || ($workflow->last_history_sequence ?? null) !== count($events)) {
            throw new InvalidArgumentException('Portable replay requires a complete ordered event stream.');
        }

        foreach ($events as $index => $event) {
            self::validateEvent($event, $index + 1);
        }

        $payloads = $body->payloads ?? null;
        $arguments = $payloads instanceof stdClass ? ($payloads->arguments ?? null) : null;
        $data = $arguments instanceof stdClass ? ($arguments->data ?? null) : null;

        if (! $payloads instanceof stdClass || ($payloads->codec ?? null) !== 'avro'
            || ! $arguments instanceof stdClass || ($arguments->available ?? null) !== true) {
            throw new InvalidArgumentException('Portable replay requires recorded Avro arguments.');
        }

        if ($data instanceof stdClass && ($data->codec ?? null) === 'avro') {
            $data = $data->blob ?? null;
        }

        if (! is_string($data) || $data === '') {
            throw new InvalidArgumentException('Portable replay requires inline Avro arguments.');
        }

        try {
            $input = Serializer::unserializeWithCodec('avro', $data);
        } catch (CodecDecodeException) {
            throw new InvalidArgumentException('Portable replay contains invalid Avro arguments.');
        }

        if (! is_array($input) || ! array_is_list($input)) {
            throw new InvalidArgumentException('Portable replay requires a list of workflow arguments.');
        }
    }

    private static function validateEvent(mixed $event, int $sequence): void
    {
        if (! $event instanceof stdClass || ($event->sequence ?? null) !== $sequence
            || ! ($event->payload ?? null) instanceof stdClass
            || property_exists($event, 'type') === property_exists($event, 'event_type')) {
            throw new InvalidArgumentException('Portable replay requires ordered event objects.');
        }

        $type = self::requiredText($event->type ?? $event->event_type ?? null);

        if (HistoryEventType::tryFrom($type) === null) {
            throw new InvalidArgumentException('Portable replay contains an unsupported event type.');
        }

        if ($type !== HistoryEventType::ActivityFailed->value && $type !== HistoryEventType::ActivityRetryScheduled->value) {
            return;
        }

        $exception = $event->payload->exception ?? null;

        foreach ([$event->payload, $exception] as $container) {
            if ($container instanceof stdClass && property_exists($container, 'non_retryable')
                && ! is_bool($container->non_retryable)) {
                throw new InvalidArgumentException('Portable replay contains invalid activity retryability.');
            }
        }

        if (! $exception instanceof stdClass || ! property_exists($exception, 'causes')) {
            return;
        }

        $records = $exception->causes;

        if (! is_array($records) || $records === [] || count($records) > 8) {
            throw new InvalidArgumentException('Invalid recorded activity failure causes.');
        }

        $causes = [];

        foreach ($records as $cause) {
            if (! $cause instanceof stdClass || count(get_object_vars($cause)) !== 2
                || ! is_string($cause->type ?? null) || $cause->type === '' || strlen($cause->type) > 128
                || ! is_string($cause->message ?? null) || $cause->message === '' || strlen($cause->message) > 2048) {
                throw new InvalidArgumentException('Invalid recorded activity failure causes.');
            }

            $causes[] = [
                'type' => $cause->type,
                'message' => $cause->message,
            ];
        }

        self::checkCauseBytes($causes);
    }

    private static function requiredText(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Portable history is missing required text metadata.');
        }

        return $value;
    }

    private static function order(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map(self::order(...), $fields);
        }

        return is_array($value) ? array_map(self::order(...), $value) : $value;
    }
}
