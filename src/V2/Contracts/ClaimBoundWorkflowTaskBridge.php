<?php

declare(strict_types=1);

namespace Workflow\V2\Contracts;

/**
 * Optional role for a custom workflow-task bridge that serves remote workers
 * through V2 webhooks. A lease owner is visible in run views and history, so
 * remote settlement must prove the claim with the opaque token issued to the
 * successful claimant. The default bridge's tokens are issued and checked by
 * the webhooks. A custom bridge that stores tasks elsewhere issues and checks
 * its own; without this role its remote claim and settlement routes fail closed.
 */
interface ClaimBoundWorkflowTaskBridge extends LeaseAwareWorkflowTaskBridge
{
    /**
     * The settlement token for the claim that just succeeded, or null.
     */
    public function issueClaimToken(string $taskId): ?string;

    /**
     * Whether $claimToken proves the task's current claim.
     */
    public function verifiesClaim(string $taskId, string $claimToken): bool;
}
