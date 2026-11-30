<?php

declare(strict_types=1);

namespace Workflow\V2\Contracts;

use Throwable;

/**
 * Optional external-worker settlement role that proves workflow-task lease ownership.
 *
 * Webhook callers must use this role so the ownership check and settlement happen
 * under the same task-row lock. Existing trusted in-process bridge calls retain
 * their original contract.
 */
interface LeaseAwareWorkflowTaskBridge extends ProtocolAwareWorkflowTaskBridge
{
    /**
     * @param list<array{type: string, ...}> $commands
     * @return array{
     *     completed: bool,
     *     task_id: string,
     *     workflow_run_id: string|null,
     *     run_status: string|null,
     *     created_task_ids: list<string>,
     *     reason: string|null,
     * }
     */
    public function completeForLease(
        string $taskId,
        string $leaseOwner,
        array $commands,
        string $protocolVersion,
    ): array;

    /**
     * @param Throwable|array<string, mixed>|string $failure
     * @return array{recorded: bool, task_id: string, reason: string|null, next_task_id: string|null}
     */
    public function failForLease(
        string $taskId,
        string $leaseOwner,
        Throwable|array|string $failure,
        ?string $codec = null,
    ): array;

    /**
     * @return array{
     *     renewed: bool,
     *     task_id: string,
     *     lease_expires_at: string|null,
     *     run_status: string|null,
     *     run_closed_reason: string|null,
     *     run_closed_at: string|null,
     *     task_status: string|null,
     *     reason: string|null,
     * }
     */
    public function heartbeatForLease(string $taskId, string $leaseOwner): array;
}
