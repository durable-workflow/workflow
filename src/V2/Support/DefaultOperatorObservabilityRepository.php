<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Workflow\V2\Contracts\HistoryExportRedactor;
use Workflow\V2\Contracts\OperatorObservabilityRepository;
use Workflow\V2\Contracts\TrackedHistoryExportRepository;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;

final class DefaultOperatorObservabilityRepository implements OperatorObservabilityRepository, TrackedHistoryExportRepository
{
    /**
     * @return array<string, mixed>
     */
    public function runDetail(WorkflowRun $run, ?int $timelineLimit = null): array
    {
        return RunDetailView::forRun($run, $timelineLimit);
    }

    /**
     * @return array<string, mixed>
     */
    public function runObservation(WorkflowRun $run, ?CarbonInterface $now = null): array
    {
        return RunObservation::forRun($run, $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function runRecentFailures(WorkflowRun $run, int $limit = 10): array
    {
        return RunRecentFailures::forRun($run, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function runHistoryPage(
        WorkflowRun $run,
        int $limit = 200,
        int $afterSequence = 0,
        ?int $throughSequence = null,
    ): array {
        return RunHistoryPage::forRun($run, $limit, $afterSequence, $throughSequence);
    }

    /**
     * @return array<string, mixed>
     */
    public function runCurrentWaits(WorkflowRun $run, int $limit = 50, ?CarbonInterface $now = null): array
    {
        return RunCurrentWaits::forRun($run, $limit, $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function runRelationshipsPage(
        WorkflowRun $run,
        string $direction = 'children',
        int $limit = 50,
        string $afterLinkId = '',
        ?string $throughLinkId = null,
    ): array {
        return RunRelationshipsPage::forRun($run, $direction, $limit, $afterLinkId, $throughLinkId);
    }

    /**
     * @return array<string, mixed>
     */
    public function listItem(WorkflowRunSummary $summary): array
    {
        return RunListItemView::fromSummary($summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function runHistoryExport(
        WorkflowRun $run,
        ?CarbonInterface $exportedAt = null,
        HistoryExportRedactor|callable|null $redactor = null,
    ): array {
        return HistoryExport::forRun($run, $exportedAt, $redactor);
    }

    public function runTrackedHistoryExport(
        WorkflowRun $run,
        HistoryExportRedactor|callable|null $redactor = null,
    ): array {
        return HistoryExport::forRun($run, redactor: $redactor, schemaVersion: HistoryExport::TRACKED_SCHEMA_VERSION);
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboardSummary(?CarbonInterface $now = null, ?string $namespace = null): array
    {
        return OperatorDashboardSummary::snapshot($now, $namespace);
    }

    /**
     * Dashboard reads omit the fleet-wide history audit. Audit-derived counts
     * stay unknown; the ordinary metrics method retains its complete audit.
     *
     * @return array<string, mixed>
     */
    public function boundedDashboardSummary(?CarbonInterface $now = null, ?string $namespace = null): array
    {
        return OperatorDashboardSummary::snapshot($now, $namespace, includeHistoryAudits: false);
    }

    /**
     * Filter workflow volume in SQL while retaining namespace-wide operational
     * metrics. An empty type list means no matching workflows.
     *
     * @param list<string> $workflowTypes
     * @return array<string, mixed>
     */
    public function workflowTypeDashboardSummary(
        array $workflowTypes,
        ?CarbonInterface $now = null,
        ?string $namespace = null,
    ): array {
        return OperatorDashboardSummary::snapshot(
            $now,
            $namespace,
            includeHistoryAudits: false,
            workflowTypes: $workflowTypes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function metrics(?CarbonInterface $now = null, ?string $namespace = null): array
    {
        return OperatorMetrics::snapshot($now, $namespace);
    }
}
