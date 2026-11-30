<?php

declare(strict_types=1);

namespace Workflow\V2;

/** @experimental Immutable receipt identity. Data alone does not authorize reconciliation. */
final readonly class ActivityEffectReceipt
{
    public function __construct(
        public string $namespace,
        public string $instanceId,
        public string $consumer,
        public string $runId,
        public string $executionId,
        public string $receiptId,
        public string $providerOperationId,
        public string $intentDigest,
    ) {
    }
}
