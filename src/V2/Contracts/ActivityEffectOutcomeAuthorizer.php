<?php

declare(strict_types=1);

namespace Workflow\V2\Contracts;

use Workflow\V2\ActivityEffectReceipt;

/** @experimental Bind to the application's authenticated consumer boundary. */
interface ActivityEffectOutcomeAuthorizer
{
    /**
     * @param 'lookup'|'acknowledge' $operation
     */
    public function allows(ActivityEffectReceipt $receipt, string $operation): bool;
}
