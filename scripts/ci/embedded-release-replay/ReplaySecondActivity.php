<?php

declare(strict_types=1);

namespace App\ReleaseReplay;

use Workflow\V2\Activity;

final class ReplaySecondActivity extends Activity
{
    public function handle(string $value): string
    {
        return "second:{$value}";
    }
}
