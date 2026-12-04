<?php

declare(strict_types=1);

namespace Workflow\V2\Contracts;

use Throwable;

/**
 * Optional external-worker settlement role that proves activity-attempt claim ownership.
 *
 * Webhook callers must use this role. The bridge verifies the opaque claim token
 * issued with the successful claim inside the same locked mutation that records
 * the outcome or renews the lease. Existing trusted in-process bridge calls
 * retain their original contract.
 */
interface ClaimBoundActivityTaskBridge extends ActivityTaskBridge
{
    /**
     * @return array{recorded: bool, task_id: string, reason: string|null, next_task_id: string|null}
     */
    public function completeForClaim(
        string $attemptId,
        string $claimToken,
        mixed $result,
        ?string $codec = null,
    ): array;

    /**
     * @param Throwable|array<string, mixed>|string $failure
     * @return array{recorded: bool, task_id: string, reason: string|null, next_task_id: string|null}
     */
    public function failForClaim(
        string $attemptId,
        string $claimToken,
        Throwable|array|string $failure,
        ?string $codec = null,
    ): array;

    /**
     * @param array<string, mixed> $progress
     * @return array<string, mixed>
     */
    public function heartbeatForClaim(string $attemptId, string $claimToken, array $progress = []): array;
}
