<?php

declare(strict_types=1);

namespace Workflow\V2\Contracts;

use Workflow\Serializers\PayloadProtection;

/** Application-owned key selection for embedded callers and workers. */
interface PayloadProtectionKeys
{
    public function forNamespace(string $namespace): ?PayloadProtection;
}
