<?php

declare(strict_types=1);

namespace Workflow\V2\Exceptions;

use Workflow\V2\Enums\HistoryEventType;

/** @internal */
final class RecordedPayloadDecodeException extends WorkflowPayloadDecodeException
{
    public const REASON = 'payload_type_mismatch';

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly int $sequence,
        public readonly HistoryEventType $eventType,
        public readonly string $codecError,
        array $context,
        public readonly ?string $sourceCodecError = null,
    ) {
        parent::__construct($context, null, sprintf(
            'Cannot read %s at history sequence %d (%s). Restore a compatible worker or the original external payload, then repair this run.',
            $eventType->value,
            $sequence,
            $codecError,
        ));
    }

    /**
     * @return array{reason: string, sequence: int, event_type: string, codec_error: string, source_codec_error?: string}
     */
    public function failure(): array
    {
        return [
            'reason' => self::REASON,
            'sequence' => $this->sequence,
            'event_type' => $this->eventType->value,
            'codec_error' => $this->codecError,
            ...($this->sourceCodecError === null ? [] : [
                'source_codec_error' => $this->sourceCodecError,
            ]),
        ];
    }
}
