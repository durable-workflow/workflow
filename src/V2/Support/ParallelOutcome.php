<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Throwable;

/** One result from an all() group using the settle failure policy. */
final class ParallelOutcome
{
    public function __construct(
        public readonly mixed $value,
        public readonly ?Throwable $failure = null,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->failure === null;
    }

    public function result(): mixed
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->value;
    }
}
