<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use RuntimeException;

final class TestProtectedActivityFailure extends RuntimeException
{
    public function __construct(
        public readonly string $details
    ) {
        parent::__construct('Retry requested by fixture.');
    }
}
