<?php

declare(strict_types=1);

namespace Workflow\V2\Contracts;

use Workflow\V2\Models\WorkflowRun;

interface TrackedHistoryExportRepository
{
    /**
     * @return array<string, mixed>
     */
    public function runTrackedHistoryExport(
        WorkflowRun $run,
        HistoryExportRedactor|callable|null $redactor = null,
    ): array;
}
