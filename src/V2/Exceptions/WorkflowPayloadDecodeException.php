<?php

declare(strict_types=1);

namespace Workflow\V2\Exceptions;

use RuntimeException;
use Throwable;

class WorkflowPayloadDecodeException extends RuntimeException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly array $context,
        ?Throwable $previous,
        ?string $message = null,
    ) {
        $receiver = $context['signal_name'] ?? $context['update_name'] ?? $context['receiver_name'] ?? 'payload';
        $codec = $context['codec'] ?? 'unknown';

        parent::__construct(
            $message ?? sprintf(
                'Failed to decode workflow %s payload with codec [%s]: %s',
                $receiver,
                $codec,
                $previous?->getMessage() ?? 'Unknown decode error.',
            ),
            0,
            $previous,
        );
    }
}
