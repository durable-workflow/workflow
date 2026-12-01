<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use InvalidArgumentException;

/** @internal Refuses an import whose target state was decided under the import's locks. */
final class EmbeddedV2ImportTargetRefusal extends InvalidArgumentException
{
    public function __construct(
        public readonly string $rule,
        string $message,
    ) {
        parent::__construct($message);
    }
}
