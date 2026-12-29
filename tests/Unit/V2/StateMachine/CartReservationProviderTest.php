<?php

declare(strict_types=1);

namespace Tests\Unit\V2\StateMachine;

use Closure;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\CartInventory;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\CartReservationDescriptor;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\CartReservationTerms;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\Identity;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\IncomingPaymentDescriptor;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\IncomingPaymentJournal;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\IncomingPaymentReceipt;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\Journal;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\LostAcknowledgement;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\Observation;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\Request;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\ShipmentDescriptor;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\ShipmentTerms;
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\Status;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workflow\V2\Compensation\Definition\PortableDescriptor;

require_once __DIR__ . '/../../../../examples/configured-state-machines/providers/bootstrap.php';

final class CartReservationProviderTest extends TestCase
{
    private PDO $db;

    private Journal $provider;

    private CartInventory $stock;

    private int $now = 1000;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->provider = new Journal($this->db, 'shop-a', fn (): int => $this->now);
        $this->provider->install();
        $this->stock = $this->provider->cartInventory();
        $this->stock->install();
    }

    public function testAnUnavailableSkuIsNotKnownZeroStockOrAnAvailabilityPromise(): void
    {
        $cart = $this->cart();
        $before = $this->stock->inspect($cart);
        $this->assertFalse($before['inventoryKnown']);
        $this->assertNull($before['availableQuantity']);
        $this->assertFalse($before['eligibleForFulfillment']);
        $this->provider->plan($cart->reserve, Status::Confirmed);
        $this->assertSame(Status::NotExecuted, $this->provider->attempt($cart->reserve)->status);
        $this->stock->receive('sku-a', 'known-empty', 0);
        $this->provider->plan($cart->reserve, Status::Confirmed);
        $this->assertSame(Status::Refused, $this->provider->attempt($cart->reserve)->status);
        $after = $this->stock->inspect($cart);
        $this->assertTrue($after['inventoryKnown']);
        $this->assertSame(0, $after['availableQuantity']);
        $this->assertSame(0, $this->effects());
    }

    public function testWarehouseReceiptReplayCannotCreateMoreStockOrChangeItsSku(): void
    {
        $this->stock->receive('sku-a', 'receipt-1', 2);
        $this->stock->receive('sku-a', 'receipt-1', 2);
        $this->assertSame(2, $this->stock->inspect($this->cart())['availableQuantity']);
        $this->refuses(fn () => $this->stock->receive('sku-b', 'receipt-1', 2));
        $this->refuses(fn () => $this->stock->receive('sku-a', 'receipt-1', 3));
        $this->assertSame(
            1,
            (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_stock_receipts')
                ->fetchColumn()
        );
    }

    public function testReceiptOverflowRollsBackWithoutLeavingAReplayMarker(): void
    {
        $this->stock->receive('sku-a', 'maximum', PHP_INT_MAX);
        $this->refuses(fn () => $this->stock->receive('sku-a', 'overflow', 1));
        $this->assertSame(PHP_INT_MAX, $this->stock->inspect($this->cart())['availableQuantity']);
        $this->assertSame(
            1,
            (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_stock_receipts')
                ->fetchColumn()
        );
    }

    public function testLostAcknowledgementsAndRepeatedCommandsKeepOneHoldAndOneRelease(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        foreach ([$cart->reserve, $cart->release] as $request) {
            $this->provider->plan($request, Status::Confirmed, true);
            try {
                $this->provider->attempt($request);
                $this->fail('The committed provider acknowledgement must be lost.');
            } catch (LostAcknowledgement) {
                $this->assertSame(Status::Confirmed, $this->provider->lookup($request)->status);
            }
            $this->assertSame(Status::Confirmed, $this->provider->attempt($request)->status);
            $this->assertSame($request === $cart->reserve ? 0 : 2, $this->stock->inspect($cart)['availableQuantity']);
        }
        $this->assertSame(2, $this->effects());
        $this->assertTrue($this->stock->inspect($cart)['released']);
        $this->assertFalse($this->stock->inspect($cart)['eligibleForFulfillment']);
    }

    public function testExpiryPermanentlyClosesNewAdmissionEvenIfTheClockMovesBack(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->now = 1060;
        $this->provider->plan($cart->reserve, Status::Confirmed);
        $this->assertSame(Status::NotExecuted, $this->provider->attempt($cart->reserve)->status);
        $this->now = 1000;
        $this->provider->plan($cart->reserve, Status::Confirmed);
        $this->assertSame(Status::NotExecuted, $this->provider->attempt($cart->reserve)->status);
        $this->assertTrue($this->stock->inspect($cart)['admissionClosed']);
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame(0, $this->effects());
    }

    public function testAnAdmittedUnknownHoldCannotBeReleasedUntilItsActualLateOutcome(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->provider->plan($cart->reserve, Status::Unknown);
        $this->assertSame(Status::Unknown, $this->provider->attempt($cart->reserve)->status);
        $this->provider->closeAdmission($cart->reserve);
        $this->now = 2000;
        $this->provider->plan($cart->release, Status::Confirmed);
        $this->assertSame(Status::Unknown, $this->provider->attempt($cart->release)->status);
        $this->refuses(fn (): Observation => $this->provider->resolve($cart->release, Status::Confirmed));
        $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame(Status::Confirmed, $this->provider->resolve($cart->reserve, Status::Confirmed)->status);
        $this->assertFalse($this->stock->inspect($cart)['eligibleForFulfillment']);
        $this->assertSame(Status::Confirmed, $this->provider->resolve($cart->release, Status::Confirmed)->status);
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame(2, $this->effects());
    }

    public function testDefinitiveNonExecutionReturnsTentativeStockWithoutInventingAnEffect(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->provider->plan($cart->reserve, Status::Processing);
        $this->provider->attempt($cart->reserve);
        $this->provider->closeAdmission($cart->reserve);
        $this->assertSame(Status::NotExecuted, $this->provider->resolve($cart->reserve, Status::NotExecuted)->status);
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame(0, $this->effects());
        $this->refuses(fn (): Observation => $this->provider->resolve($cart->reserve, Status::Confirmed));
    }

    public function testAnUncertainReleaseRetainsStockUntilConfirmedOnce(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->plan($cart->release, Status::Processing);
        $this->provider->attempt($cart->release);
        $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertFalse($this->stock->inspect($cart)['eligibleForFulfillment']);
        $this->provider->resolve($cart->release, Status::Confirmed);
        $this->provider->attempt($cart->release);
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame(2, $this->effects());
    }

    public function testExpiryAloneCannotAdmitADistinctLateReservation(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 4);
        $this->confirm($cart->reserve);
        $this->now = 1060;
        $next = $this->cart('cart-a', 'purchase-a', 'g1', 'late', 1060, 1120, $cart->reserve->identity);
        $this->provider->plan($next->reserve, Status::Confirmed);
        $this->assertSame(Status::NotExecuted, $this->provider->attempt($next->reserve)->status);
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
        $this->confirm($cart->release);
        $this->confirm($next->reserve);
        $this->assertNotSame($cart->reserve->identity->key(), $next->reserve->identity->key());
        $this->assertTrue($this->stock->inspect($next)['eligibleForFulfillment']);
        $this->assertSame(2, $this->stock->inspect($next)['availableQuantity']);
        $this->assertSame(1060, $cart->terms->expiresAt);
        $this->assertFalse($this->stock->inspect($cart)['eligibleForFulfillment']);
    }

    public function testAClosedNeverAdmittedLeaseAllowsOneDeclaredSuccessor(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->assertSame(Status::NotExecuted, $this->provider->closeAdmission($cart->reserve)->status);
        $this->now = 1060;
        $next = $this->cart('cart-a', 'purchase-a', 'g1', 'late', 1060, 1120, $cart->reserve->identity);
        $this->confirm($next->reserve);
        $other = $this->cart('cart-a', 'purchase-a', 'g1', 'other', 1060, 1120, $cart->reserve->identity);
        $this->provider->plan($other->reserve, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($other->reserve));
        $this->assertSame(Status::Unknown, $this->provider->lookup($other->reserve)->status);
        $this->assertSame(1, $this->effects());
    }

    public function testAStaleAvailabilityReadCannotOversellStockToTheLateReservation(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->now = 1060;
        $this->confirm($cart->release);
        $next = $this->cart('cart-a', 'purchase-a', 'g1', 'late', 1060, 1120, $cart->reserve->identity);
        $this->assertSame(2, $this->stock->inspect($next)['availableQuantity']);
        $competitor = $this->cart('cart-b', 'purchase-b', 'g1', 'original', 1060, 1120);
        $this->confirm($competitor->reserve);
        $this->provider->plan($next->reserve, Status::Confirmed);
        $this->assertSame(Status::Refused, $this->provider->attempt($next->reserve)->status);
        $this->assertSame(0, $this->stock->inspect($next)['availableQuantity']);
        $this->assertFalse($this->stock->inspect($next)['eligibleForFulfillment']);
        $this->assertSame(3, $this->effects());
    }

    public function testTheOriginalCartCannotBeTransferredToAnotherPurchaseOrGeneration(): void
    {
        $this->stock->receive('sku-a', 'receipt', 2);
        $cart = $this->cart();
        $this->confirm($cart->reserve);
        foreach ([['purchase-b', 'g1'], ['purchase-a', 'g2']] as [$subject, $generation]) {
            $foreign = $this->cart('cart-a', $subject, $generation);
            $this->provider->plan($foreign->reserve, Status::Confirmed);
            $this->refuses(fn (): Observation => $this->provider->attempt($foreign->reserve));
        }
        $this->assertSame(1, $this->effects());
        $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
    }

    public function testAReleaseCannotReplaceTheOriginalLeaseTerms(): void
    {
        $cart = $this->cart();
        $terms = new CartReservationTerms('cart-a', 'sku-a', 2, 1000, 1061, 'original-release');
        $changed = new Request($cart->release->identity, 'release', $terms->toArray(), $cart->reserve->identity);
        $this->expectException(InvalidArgumentException::class);
        new CartReservationDescriptor($cart->reserve, $changed);
    }

    public function testRetryCannotExtendTheOriginalDeadline(): void
    {
        $cart = $this->cart();
        $this->provider->plan($cart->reserve, Status::NotExecuted);
        $this->provider->attempt($cart->reserve);
        $changed = $this->cart('cart-a', 'purchase-a', 'g1', 'original', 1000, 1120);
        $this->refuses(fn () => $this->provider->plan($changed->reserve, Status::Confirmed));
        $this->assertSame(1060, $this->stock->inspect($cart)['original']['reserve']['terms']['expiresAt']);
    }

    public function testLostOriginalEvidenceCannotBeRebuiltToAllocateStockAgain(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 4);
        $this->confirm($cart->reserve);
        $this->db->exec('DELETE FROM provider_operations');
        $this->db->exec('DELETE FROM provider_cart_reservations');
        $this->provider->plan($cart->reserve, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($cart->reserve));
        $this->assertSame(2, (int) $this->db->query('SELECT available FROM provider_cart_stock')->fetchColumn());
    }

    public function testIndependentEffectEvidencePreventsRecreatingALostOriginalCartRoot(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 4);
        $this->confirm($cart->reserve);
        $this->db->exec('DELETE FROM provider_operations');
        $this->db->exec('DELETE FROM provider_cart_reservations');
        $this->db->exec('DELETE FROM provider_cart_roots');
        $this->provider->plan($cart->reserve, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($cart->reserve));
        $this->assertSame(2, (int) $this->db->query('SELECT available FROM provider_cart_stock')->fetchColumn());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_roots')->fetchColumn());
    }

    public function testAnAdmittedSuccessorCannotRebuildItsLostEvidence(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 4);
        $this->confirm($cart->reserve);
        $this->now = 1060;
        $this->confirm($cart->release);
        $next = $this->cart('cart-a', 'purchase-a', 'g1', 'late', 1060, 1120, $cart->reserve->identity);
        $this->confirm($next->reserve);
        foreach (['provider_operations', 'provider_cart_reservations'] as $table) {
            $statement = $this->db->prepare('DELETE FROM ' . $table . ' WHERE id = ?');
            $statement->execute([$next->reserve->identity->key()]);
        }
        $this->provider->plan($next->reserve, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($next->reserve));
        $this->assertSame(2, (int) $this->db->query('SELECT available FROM provider_cart_stock')->fetchColumn());
    }

    public function testARehashedForeignOperationCannotBecomeCartInspectionEvidence(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $foreign = $this->cart('cart-b', 'purchase-b')
->reserve;
        $payload = PortableDescriptor::encode($foreign->toArray());
        $statement = $this->db->prepare('UPDATE provider_operations SET request = ?, fingerprint = ? WHERE id = ?');
        $statement->execute([$payload, hash('sha256', $payload), $cart->reserve->identity->key()]);
        $this->refuses(fn (): array => $this->stock->inspect($cart));
    }

    public function testMissingEffectEvidenceCannotAuthorizeFulfillmentOrAReleaseReplay(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->db->exec('DELETE FROM provider_effects');
        $this->refuses(fn (): array => $this->stock->inspect($cart));
        $this->refuses(fn (): Observation => $this->provider->lookup($cart->reserve));
        $this->refuses(fn (): Observation => $this->provider->attempt($cart->reserve));
        $this->provider->plan($cart->release, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($cart->release));
        $this->assertSame(0, (int) $this->db->query('SELECT available FROM provider_cart_stock')->fetchColumn());
    }

    public static function physicalStatuses(): array
    {
        return [[Status::Confirmed], [Status::Processing], [Status::Unknown]];
    }

    #[DataProvider('physicalStatuses')]
    public function testAnAdmittedPhysicalDeductionCannotBecomeSaleableStockOnLeaseRelease(Status $status): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $id = static fn (string $operation): Identity => new Identity('shop-a', 'purchase-a', 'g1', $operation);
        $terms = (new ShipmentTerms('sku-a', 2, 'carrier'))->toArray();
        $booking = $id('booking');
        $return = $id('return');
        $shipment = new ShipmentDescriptor(
            new Request($booking, 'ship-book', $terms),
            new Request($id('cancel-booking'), 'ship-cancel-booking', $terms, $booking),
            new Request($return, 'request-return', $terms, $booking),
            new Request($id('restock'), 'restock', $terms, $return),
            new Request($id('deduct'), 'deduct-stock', $terms, $booking)
        );
        $this->provider->shipments()
            ->install();
        $this->provider->shipments()
            ->register($shipment);
        $this->confirm($shipment->booking);
        $this->provider->shipments()
            ->record($shipment, 'carrier-handover', 'handed-over', 2);
        $this->provider->plan($shipment->deduction, $status);
        $this->assertSame($status, $this->provider->attempt($shipment->deduction)->status);
        $this->provider->plan($cart->release, Status::Confirmed);
        $this->assertSame(Status::Unknown, $this->provider->attempt($cart->release)->status);
        $this->refuses(fn (): Observation => $this->provider->resolve($cart->release, Status::Confirmed));
        $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertFalse($this->stock->inspect($cart)['released']);
    }

    public function testClientIsolationPrecedesAnInventoryObservation(): void
    {
        $foreign = new CartInventory($this->db, 'shop-b');
        $this->refuses(fn (): array => $foreign->inspect($this->cart()));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_reservations')->fetchColumn());
    }

    public function testARehashedSuccessorCannotReplaceTheOriginalLeaseAndAdmitAThirdReservation(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->now = 1060;
        $this->confirm($cart->release);
        $next = $this->cart('cart-a', 'purchase-a', 'g1', 'late', 1060, 1120, $cart->reserve->identity);
        $this->confirm($next->reserve);
        $this->now = 1120;
        $this->confirm($next->release);
        $payload = PortableDescriptor::encode($next->reserve->toArray());
        $statement = $this->db->prepare('UPDATE provider_operations SET request = ?, fingerprint = ? WHERE id = ?');
        $statement->execute([$payload, hash('sha256', $payload), $cart->reserve->identity->key()]);
        $third = $this->cart('cart-a', 'purchase-a', 'g1', 'third', 1120, 1180, $cart->reserve->identity);
        $this->provider->plan($third->reserve, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($third->reserve));
        $this->assertSame(2, (int) $this->db->query('SELECT available FROM provider_cart_stock')->fetchColumn());
        $this->assertSame(Status::Unknown, $this->provider->lookup($third->reserve)->status);
    }

    public function testCheckoutPinsOnePhysicalGraphBeforeAnyBookingOrHandover(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->shipments()
            ->install();
        $shipment = $this->shipment();
        $this->stock->bindFulfillment($cart, $shipment);
        $this->stock->bindFulfillment($cart, $shipment);
        $this->assertSame($shipment->booking->identity->key(), $this->stock->inspect($cart)['fulfillmentBooking']);
        $this->assertFalse($this->stock->inspect($cart)['eligibleForFulfillment']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_fulfillments')->fetchColumn());
        $this->refuses(fn () => $this->stock->bindFulfillment($cart, $this->shipment('replacement')));
        $this->assertSame(1, $this->effects());
        $this->now = 2000;
        $this->stock->bindFulfillment($cart, $shipment);
        $this->assertSame(1, $this->effects());
    }

    public function testCheckoutCannotBindAfterExpiryOrAfterTheOriginalBookingStarted(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->shipments()
            ->install();
        $shipment = $this->shipment();
        $this->now = 1060;
        $this->refuses(fn () => $this->stock->bindFulfillment($cart, $shipment));
        $this->now = 1000;
        $this->provider->shipments()
            ->register($shipment);
        $this->confirm($shipment->booking);
        $this->refuses(fn () => $this->stock->bindFulfillment($cart, $shipment));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_fulfillments')->fetchColumn());
    }

    public static function checkoutPaymentReceipts(): array
    {
        return [
            'timely full payment' => [[[1059, 1499]], 'held', true],
            'timely split payment' => [[[1058, 700], [1059, 799]], 'held', true],
            'timely partial payment' => [[[1059, 1498]], 'held', false],
            'payment at expiry' => [[[1060, 1499]], 'held', false],
            'late payment' => [[[1061, 1499]], 'held', false],
            'released original lease' => [[[1059, 1499]], 'released', false],
            'closed original admission' => [[[1059, 1499]], 'closed', false],
        ];
    }

    #[DataProvider('checkoutPaymentReceipts')]
    public function testOnlyActualTimelyMoneyCanAdoptAStillHeldOriginalLeaseAfterExpiry(
        array $receipts,
        string $disposition,
        bool $allowed
    ): void {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->shipments()
            ->install();
        $money = new IncomingPaymentJournal($this->db, 'shop-a', fn (): int => $this->now);
        $money->install();
        $payment = new IncomingPaymentDescriptor(new Identity(
            'shop-a',
            'purchase-a',
            'g1',
            'incoming'
        ), 'bank-ref', 1499, 'USD', 2000);
        $money->register($payment);
        $this->now = 1061;
        foreach ($receipts as $index => [$receivedAt, $amount]) {
            $money->record(
                $payment,
                new IncomingPaymentReceipt($payment->identity->key(), 'transfer-' . $index, $amount, 'USD', $receivedAt)
            );
        }
        if ($disposition === 'released') {
            $this->confirm($cart->release);
        } elseif ($disposition === 'closed') {
            $this->provider->closeAdmission($cart->reserve);
        }
        $bind = fn () => $this->stock->bindFulfillment($cart, $this->shipment(), $payment);
        if ($allowed) {
            $bind();
            $bind();
        } else {
            $this->refuses($bind);
        }
        $this->assertSame(
            $allowed ? 1 : 0,
            (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_fulfillments')
                ->fetchColumn()
        );
        $this->assertSame($disposition === 'released' ? 2 : 0, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame($disposition === 'released' ? 2 : 1, $this->effects());
    }

    public function testForeignPaymentOwnershipIsRefusedBeforeItsReferenceIsRead(): void
    {
        $cart = $this->cart();
        foreach ([['another-purchase', 'g1'], ['purchase-a', 'another-generation']] as [$subject, $generation]) {
            $payment = new IncomingPaymentDescriptor(new Identity(
                'shop-a',
                $subject,
                $generation,
                'incoming'
            ), 'foreign-ref', 1499, 'USD', 2000);
            try {
                $this->stock->bindFulfillment($cart, $this->shipment(), $payment);
                $this->fail('A foreign payment cannot authorize the original cart.');
            } catch (LogicException $error) {
                $this->assertSame('Checkout payment belongs to another original cart purchase.', $error->getMessage());
            }
        }
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_fulfillments')->fetchColumn());
        $this->assertSame(0, $this->effects());
    }

    public static function fulfillmentSubstitutions(): array
    {
        return [
            ['another-purchase', 'g1', 'sku-a', 2],
            ['purchase-a', 'another-generation', 'sku-a', 2],
            ['purchase-a', 'g1', 'another-sku', 2],
            ['purchase-a', 'g1', 'sku-a', 1],
        ];
    }

    #[DataProvider('fulfillmentSubstitutions')]
    public function testCheckoutRefusesForeignPhysicalOwnerAndStockBeforeRegistration(
        string $subject,
        string $generation,
        string $sku,
        int $quantity
    ): void {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->shipments()
            ->install();
        $foreign = $this->shipment('shipment', $subject, $generation, $sku, $quantity);
        $this->refuses(fn () => $this->stock->bindFulfillment($cart, $foreign));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM provider_shipments')->fetchColumn());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM provider_cart_fulfillments')->fetchColumn());
        $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
    }

    public function testBeforeHandoverReleaseAtomicallyClosesNewCarrierHandover(): void
    {
        $cart = $this->cart();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->shipments()
            ->install();
        $shipment = $this->shipment();
        $this->stock->bindFulfillment($cart, $shipment);
        $this->confirm($shipment->booking);
        $this->confirm($cart->release);
        $this->refuses(fn (): array => $this->provider->shipments()->record($shipment, 'too-late', 'handed-over', 2));
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
    }

    public function testReturnedGoodsBecomeSaleableOnlyAfterOriginalInspectionAndOneConfirmedRestock(): void
    {
        [$cart, $shipment] = $this->dispatched();
        $this->provider->plan($cart->release, Status::Confirmed);
        $this->assertSame(Status::Unknown, $this->provider->attempt($cart->release)->status);
        $this->confirm($shipment->return);
        $this->provider->shipments()
            ->record($shipment, 'receipt', 'received', 2);
        $this->refuses(fn (): Observation => $this->provider->resolve($cart->release, Status::Confirmed));
        $this->provider->shipments()
            ->record($shipment, 'inspection', 'inspected', 2, 2, 2);
        $this->refuses(fn (): Observation => $this->provider->resolve($cart->release, Status::Confirmed));
        $this->provider->plan($shipment->restock, Status::Confirmed, true);
        try {
            $this->provider->attempt($shipment->restock);
            $this->fail('The original restock acknowledgement must be lost.');
        } catch (LostAcknowledgement) {
            $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
        }
        $this->provider->resolve($cart->release, Status::Confirmed);
        $this->provider->attempt($cart->release);
        $this->provider->attempt($shipment->restock);
        $this->assertSame(2, $this->stock->inspect($cart)['availableQuantity']);
        $this->assertSame(6, $this->effects());
        $this->db->exec('DELETE FROM provider_cart_fulfillments');
        $this->refuses(fn (): Observation => $this->provider->lookup($cart->release));
        $this->refuses(fn (): Observation => $this->provider->lookup($cart->reserve));
    }

    public function testReceivedDamagedGoodsCannotBecomeSaleableByReleasingTheCart(): void
    {
        [$cart, $shipment] = $this->dispatched();
        $this->confirm($shipment->return);
        $this->provider->shipments()
            ->record($shipment, 'receipt', 'received', 2);
        $this->provider->shipments()
            ->record($shipment, 'damage', 'inspected', 2, 2, 1);
        $this->provider->plan($shipment->restock, Status::Confirmed);
        $this->assertSame(Status::Refused, $this->provider->attempt($shipment->restock)->status);
        $this->provider->plan($cart->release, Status::Confirmed);
        $this->assertSame(Status::Unknown, $this->provider->attempt($cart->release)->status);
        $this->assertSame(0, $this->stock->inspect($cart)['availableQuantity']);
    }

    public function testLostFulfillmentBindingIsNotAbsenceOfPhysicalDispatch(): void
    {
        [$cart] = $this->dispatched();
        $this->db->exec('DELETE FROM provider_cart_fulfillments');
        $this->provider->plan($cart->release, Status::Confirmed);
        $this->refuses(fn (): Observation => $this->provider->attempt($cart->release));
        $this->refuses(fn (): array => $this->stock->inspect($cart));
        $this->assertSame(0, (int) $this->db->query('SELECT available FROM provider_cart_stock')->fetchColumn());
    }

    public function testLegacyReserveFixturesNeedNoCartSchemaAndKeepTheirWire(): void
    {
        $db = new PDO('sqlite::memory:');
        $provider = new Journal($db, 'shop-a');
        $provider->install();
        $request = new Request(new Identity('shop-a', 'purchase-a', 'g1', 'reserve'), 'reserve', [
            'sku' => 'sku-a',
        ]);
        $provider->plan($request, Status::Confirmed);
        $this->assertSame(Status::Confirmed, $provider->attempt($request)->status);
        $this->assertSame([
            'sku' => 'sku-a',
        ], $request->terms);
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
            ->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(4, $tables);
    }

    private function cart(
        string $cartId = 'cart-a',
        string $subject = 'purchase-a',
        string $generation = 'g1',
        string $step = 'original',
        int $createdAt = 1000,
        int $expiresAt = 1060,
        ?Identity $previous = null,
    ): CartReservationDescriptor {
        $reserve = new Identity('shop-a', $subject, $generation, $step . '-reserve');
        $release = new Identity('shop-a', $subject, $generation, $step . '-release');
        $terms = (new CartReservationTerms($cartId, 'sku-a', 2, $createdAt, $expiresAt, $release->operation, $previous))
            ->toArray();
        return new CartReservationDescriptor(new Request($reserve, 'reserve', $terms), new Request(
            $release,
            'release',
            $terms,
            $reserve
        ));
    }

    private function confirm(Request $request): void
    {
        $this->provider->plan($request, Status::Confirmed);
        $this->assertSame(Status::Confirmed, $this->provider->attempt($request)->status);
    }

    private function shipment(
        string $prefix = 'shipment',
        string $subject = 'purchase-a',
        string $generation = 'g1',
        string $sku = 'sku-a',
        int $quantity = 2
    ): ShipmentDescriptor {
        $id = static fn (string $name): Identity => new Identity(
            'shop-a',
            $subject,
            $generation,
            $prefix . '.' . $name
        );
        $terms = (new ShipmentTerms($sku, $quantity, 'carrier'))->toArray();
        $booking = $id('book');
        $return = $id('return');
        return new ShipmentDescriptor(
            new Request($booking, 'ship-book', $terms),
            new Request($id('cancel'), 'ship-cancel-booking', $terms, $booking),
            new Request($return, 'request-return', $terms, $booking),
            new Request($id('restock'), 'restock', $terms, $return),
            new Request($id('deduct'), 'deduct-stock', $terms, $booking)
        );
    }

    private function dispatched(): array
    {
        $cart = $this->cart();
        $shipment = $this->shipment();
        $this->stock->receive('sku-a', 'receipt', 2);
        $this->confirm($cart->reserve);
        $this->provider->shipments()
            ->install();
        $this->stock->bindFulfillment($cart, $shipment);
        $this->confirm($shipment->booking);
        $this->provider->shipments()
            ->record($shipment, 'handover', 'handed-over', 2);
        $this->confirm($shipment->deduction);
        return [$cart, $shipment];
    }

    private function effects(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM provider_effects')
            ->fetchColumn();
    }

    private function refuses(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Missing or substituted original evidence must be refused.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }
}
