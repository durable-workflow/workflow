<?php

declare(strict_types=1);

namespace App\ReleaseReplay;

use Workflow\V2\Activity;

final class ReplayActivity extends Activity
{
    public function handle(string $value): string
    {
        return "recorded:{$value}";
    }
}
