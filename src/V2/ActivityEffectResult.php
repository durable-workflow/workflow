<?php

declare(strict_types=1);

namespace Workflow\V2;

/** @experimental A committed effect admission or a decision to refuse/reconcile it. */
final readonly class ActivityEffectResult
{
    /**
     * @param 'granted'|'reconcile'|'recorded'|'conflict'|'unavailable' $status
     * @internal Decisions are produced by the engine. They carry no external-service authority.
     */
    public function __construct(
        public string $status,
        public ?ActivityEffectReceipt $receipt = null,
        public ?string $outcomeDigest = null,
    ) {
    }
}
