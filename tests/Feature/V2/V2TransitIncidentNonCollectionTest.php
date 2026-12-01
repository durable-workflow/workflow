<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\Status;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\UnitReturnTerms;
use DurableWorkflow\Examples\ProviderStateMachines\IncidentStore;
use DurableWorkflow\Examples\ProviderStateMachines\TransitPolicy;
use LogicException;
use Tests\Support\TransitIncidentFixture;
use Tests\TestCase;
use Workflow\V2\Models\WorkflowRun;

require_once __DIR__ . '/../../../examples/provider-state-machines/bootstrap.php';

final class V2TransitIncidentNonCollectionTest extends TestCase
{
    use TransitIncidentFixture;

    public function testStorageExpiryKeepsTheOriginalCauseAndRestocksOnlyInspectedUnits(): void
    {
        [$origin, $shipment] = $this->handedOver();
        $key = $this->terms->subjectKey();
        $graph = $this->graph();
        $recovery = UnitReturnTerms::recovery(
            $graph->booking,
            IncidentStore::UNCOLLECTED_RECOVERY_KEY,
            [0, 1, 2],
            UnitReturnTerms::RECOVER_UNCOLLECTED
        );
        $restock = UnitReturnTerms::restock($recovery, [1]);
        $this->provider->plan($recovery, Status::Confirmed);
        $this->provider->plan($restock, Status::Confirmed);

        $this->hint($shipment, 'collection-delay');
        $this->current();
        $this->assertNull($this->incidentRow());
        $this->assertSame(self::DELIVERED, $this->effects());

        $this->record('non-collection');
        try {
            $this->record('delivered');
            $this->fail('The expired collection cannot turn into a recipient delivery.');
        } catch (LogicException $error) {
            $this->assertStringContainsString('does not permit this event', $error->getMessage());
        }
        $this->hint($shipment, 'carrier-storage-expired');
        $this->current();
        $recovering = [...self::DELIVERED, UnitReturnTerms::RECOVER_UNCOLLECTED];
        $this->assertSame($recovering, $this->effects(), $this->progress());
        $this->assertSame('non-collection', $shipment->fresh()->workflowOutput()['businessOutcome']);
        $this->assertSame('ready', $this->subjectState('order'));
        $this->assertSame('in-transit', $this->subjectState('shipment'));
        $this->assertSame('unsettled', WorkflowRun::query()->findOrFail($origin->runId())->workflowOutput()[
            'businessOutcome'
        ]);
        $this->assertCancellationRefused('cancel-uncollected-parcel', 'owed');
        $this->assertSame([], $this->payouts());
        $this->assertNull($this->incidentRow()?->outcome);

        $this->hintIncident('carrier-returning-parcel');
        $this->assertSame($recovering, $this->effects());
        $this->warehouse($recovery, 'received', [0, 1, 2]);
        $this->hintIncident('uncollected-warehouse-receipt');
        $this->assertSame($recovering, $this->effects());
        $this->assertNull($this->incidentRow()?->outcome);

        $this->warehouse($recovery, 'inspected', [0, 1, 2], [0, 1], [1]);
        $this->hintIncident('uncollected-warehouse-inspection');
        $this->assertSame([...$recovering, UnitReturnTerms::RESTOCK], $this->effects(), $this->progress());
        $outcome = $this->incidentOutcome();
        $this->assertSame('non-collection', $outcome['incident']);
        $this->assertSame(TransitPolicy::POLICY_PENDING, $outcome['policy']);
        $this->assertSame('non-collection-policy-pending', $outcome['resolution']);
        $this->assertSame('owed', $outcome['status']);
        $this->assertSame([0, 1, 2], $outcome['receivedUnits']);
        $this->assertSame([0, 1], $outcome['acceptedUnits']);
        $this->assertSame([1], $outcome['restockedUnits']);
        $this->assertSame($recovery->identity->key(), $outcome['recovery']);
        $this->assertNull($outcome['claim']);
        $this->assertSame([], $this->payouts());
        $this->assertSame(TransitPolicy::POLICY_PENDING, app(IncidentStore::class)->refund($key)['status']);
        $this->assertFalse($this->physicalFacts()['original_recipient_delivered']);
        $this->assertIncidentReplayQuiet($origin->runId(), $shipment->id);
    }
}
