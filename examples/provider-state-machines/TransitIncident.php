<?php

declare(strict_types=1);

namespace DurableWorkflow\Examples\ProviderStateMachines;

use LogicException;
use Workflow\V2\Attributes\Signal;
use Workflow\V2\Attributes\Type;
use Workflow\V2\Compensation\Definition\Obligation;
use Workflow\V2\Compensation\Definition\ScopeIdentity;
use Workflow\V2\Compensation\DurableScope;
use Workflow\V2\Workflow;

/**
 * Separate native incident process for a parcel the carrier could not deliver. The process owns its
 * recovery operations and records the customer remedy decision from the trusted policy.
 */
#[Type('example.provider.incident.transit.v1')]
#[Signal('incident-milestone')]
final class TransitIncident extends Workflow
{
    public function handle(string $key): array
    {
        $initial = self::activity(IncidentBoundaryActivity::class, 'initialize', [
            'arguments' => [$key],
        ]);
        if ($initial['nativeRun'] !== $this->runId() || $initial['key'] !== $key) {
            throw new LogicException('The recorded incident initialization belongs to another original incident.');
        }
        $scope = new DurableScope($this, ScopeIdentity::fromArray($initial['scope']), $initial['principal']);
        $execute = static fn (array $obligation): array => $scope->register(Obligation::fromArray($obligation))
            ->execute();
        $obligations = $initial['obligations'];
        if ($initial['policy'] === TransitPolicy::POLICY_PENDING) {
            self::activity(IncidentBoundaryActivity::class, 'settle', []);
            $this->recover($execute, $obligations['recover']);
            return self::activity(IncidentBoundaryActivity::class, 'publish', []);
        }
        // The recorded wake bound of the trusted grant; histories recorded without one keep the original bound.
        $wakes = $initial['wakes'] ?? IncidentWait::WAKES;
        if ($initial['policy'] === TransitPolicy::REPLACE) {
            // An unknown reservation outcome is reconciled by the same operation; only refusal is unavailability.
            $reserved = $execute($obligations['reserve']);
            if ($reserved['status'] === 'confirmed') {
                $this->replace($execute, $obligations, $wakes);
            } elseif ($reserved['status'] === 'refused') {
                // Selected policy: a definitively unavailable replacement refunds every original unit instead.
                $execute($obligations['refund']);
            }
        } else {
            $execute($obligations['refund']);
        }
        // Every remedy ends explicitly: settled, or owed after a refused refund, an unresolved replacement or a
        // refund still processing when the bounded wait ends.
        IncidentWait::settlement($wakes);
        // The carrier claim and damaged-goods recovery follow the customer remedy and never gate it.
        $execute($obligations['claim']);
        if (isset($obligations['recover'])) {
            $this->recover($execute, $obligations['recover']);
        }
        return self::activity(IncidentBoundaryActivity::class, 'publish', []);
    }

    private function recover(callable $execute, array $recovery): void
    {
        if ($execute($recovery)['status'] === 'confirmed') {
            $plan = IncidentWait::inspection();
            if ($plan['restock'] !== null) {
                $execute($plan['restock']);
            }
        }
    }

    /**
     * Books the reserved replacement and waits for its carrier outcome. A refused booking releases the unused
     * reservation, and a carrier-confirmed replacement failure keeps the shipped stock; both refund instead.
     */
    private function replace(callable $execute, array $obligations, int $wakes): void
    {
        $booked = $execute($obligations['book']);
        if ($booked['status'] === 'refused') {
            $execute($obligations['release']);
            $execute($obligations['refund']);
            return;
        }
        if ($booked['status'] !== 'confirmed') {
            return;
        }
        $delivery = IncidentWait::delivery($wakes);
        if ($delivery['action'] === 'failed') {
            $execute($obligations['refund']);
        } elseif ($delivery['action'] === 'unresolved') {
            // It may still arrive, so nothing is refunded automatically; the customer is explicitly owed.
            self::activity(IncidentBoundaryActivity::class, 'unresolved', []);
        }
    }
}
