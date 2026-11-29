<?php

declare(strict_types=1);

namespace Workflow\Serializers;

use RuntimeException;

/** A payload could not be protected or opened at its authoritative boundary. */
final class PayloadProtectionException extends RuntimeException
{
    public function isRetryable(): bool
    {
        return in_array($this->getMessage(), ['payload_key_unavailable', 'payload_protection_unavailable'], true);
    }
}
