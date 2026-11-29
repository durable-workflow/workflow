<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use Workflow\V2\Activity;

final class TestNullResultActivity extends Activity
{
    public function handle(): mixed
    {
        return null;
    }
}
