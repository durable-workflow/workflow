<?php

declare(strict_types=1);

namespace Workflow\Serializers;

use RuntimeException;

/** A payload could not be protected or opened at its authoritative boundary. */
final class PayloadProtectionException extends RuntimeException
{
}
