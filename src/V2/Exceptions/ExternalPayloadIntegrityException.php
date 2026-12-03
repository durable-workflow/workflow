<?php

declare(strict_types=1);

namespace Workflow\V2\Exceptions;

use RuntimeException;

final class ExternalPayloadIntegrityException extends RuntimeException
{
    public const SIZE_MISMATCH = 'external_payload_size_mismatch';

    public const SHA256_MISMATCH = 'external_payload_sha256_mismatch';

    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $codecError = null,
        public readonly ?string $referenceSha256 = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
