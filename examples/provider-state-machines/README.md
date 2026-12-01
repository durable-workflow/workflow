# Provider-backed Order, Payment and Shipment machines

Work in progress for [#1069](https://github.com/durable-workflow/workflow/issues/1069).
The recorded SQL host, workflow composition and initial native tests are
implemented. The original reservation-first policy, failed-child-recovery
routing correction and controlled-clock fixture passed the complete source
backend cycle in #1161. The common checkout policies below are a subsequent
source increment. This directory remains experimental
source, not an installed-package guide.
The retained-scope and StateMachine APIs it uses first ship, experimentally, in Workflow 2.29.0.

The opt-in [original root entry](original-root.md) retains the original business
intent before native admission and defines startup cancellation for the original
reservation-first recipe. Other recipes keep their existing entry contracts.

## Original unit money on the common checkout

The existing `reserve-first-common` and `payment-first` recipes can opt into
explicit charged-unit amounts through trusted bootstrap, without changing the
Order, Payment or booking-only Shipment workflow classes:

```php
$authority = new Authority($businessDb, $workerPrincipal, [$terms->subjectKey()], [
    $terms->subjectKey() => Catalogue::PAYMENT_FIRST,
], unitAmounts: [$terms->subjectKey() => [500, 500, 499]]);
$refunds = new UnitRefundGateway($independentProviderPdo, $terms->client);
$refunds->install(); // Disposable provider fixture schema, outside business/DW storage.
$store = MachineStore::configure($app, $authority, $provider, unitRefunds: $refunds);
$store->seed($terms); // This example requires quantity 3 and original amount 1499.
```

The quote must cover every original requested unit and sum to the original
capture amount. It becomes part of the immutable business grant. Changing a
unit amount, principal, subject or generation cannot substitute another policy
for an existing execution. The provider journal and refund gateway must share
their original independent connection and client. Keep the original bootstrap
grant and handler available to replacement/recovery workers.

The genuine Payment child registers `provider.unit-payment` in its own retained
scope before capture dispatch. Its host checks the original business grant,
native actor, scope, operation ID and complete descriptor before provider I/O.
Cancellation then confirms the original booking cancellation, settles the
original remaining unit money and only afterward releases the reservation.
An admitted unknown refund keeps the child and parent unsettled. An explicit
later observation/recovery uses those original identities and receipts; it does
not rewrite the completed Payment history. The existing proof-only finalizer
publishes business cancellation after genuine retained recovery verifies.

The native source controls include a prior provider repayment of 499 followed
by the remaining 1000 refund, payment-first and reservation-first common routes,
unknown-result recovery, callback-free replay and ownership substitution. The
prior repayment is a provider fixture control; native partial-stock selection is
described in the next section. Partial customer returns are described under
[Partial customer return after delivery](#partial-customer-return-after-delivery).
The full fault/installed/publication criteria still need their own integration. The legacy `reserve-first` recipe
and other payment families retain their original contracts; this opt-in does
not silently reinterpret them.

```shell
vendor/bin/phpunit tests/Feature/V2/V2CommonUnitPaymentTest.php
```

## Partial stock on the common payment-first checkout

The `payment-first` recipe with original unit money can also opt into one
explicit partial-availability policy through trusted bootstrap. The Order,
Payment and booking-only Shipment workflow classes are unchanged:

```php
$authority = new Authority($businessDb, $workerPrincipal, [$terms->subjectKey()], [
    $terms->subjectKey() => Catalogue::PAYMENT_FIRST,
], unitAmounts: [$terms->subjectKey() => [500, 500, 499]], stockPolicies: [
    $terms->subjectKey() => StockAllocation::PARTIAL, // or WAIT, CANCEL
]);
$warehouse = new StockWarehouse($independentProviderPdo);
$warehouse->install(); // Disposable provider fixture schema, outside business/DW storage.
$store = MachineStore::configure($app, $authority, $provider, unitRefunds: $refunds, warehouse: $warehouse);
```

The policy is part of the immutable business grant. Workflow arguments and
signals cannot select or replace it. `wait-complete` requires the original
`fulfillmentDeadline`; a missing deadline is refused at `seed()`. Other recipes
refuse a stock policy instead of silently reinterpreting their route.
`reserve-first-common` accepts only `wait-complete` or `cancel-all`; see
[Stock lost before payment or before handover](#stock-lost-before-payment-or-before-handover).

The original reservation is registered as `provider.stock`. After the original
reservation command confirms, the same native activity records the physical
warehouse allocation. Units stay distinct: held, unavailable, damaged or missing.
A retry or uncertain replay never holds stock twice. Inside the one admitted
`prepare` execution, a recorded `stock-plan` boundary reads the allocation and
applies the selected policy. The first final plan is stored with the Order
assignment and never changes. A wait observation is not stored.

| Policy | Two of three paid units available |
| --- | --- |
| `fulfill-partial` | Repay the unavailable unit with a registered `provider.unit-refund` obligation, then book only units 0 and 1. Booking waits for confirmed repayment. Processing, Unknown and refused repayments stay outstanding. |
| `wait-complete` | Do not book. A goods receipt plus `reconcile-stock` allocates new stock to the original unavailable units. At the original deadline the plan becomes a recorded full cancellation. Neither replay nor worker replacement extends that deadline. |
| `cancel-all` | Record a cancellation plan and request business cancellation. Native compensation repays every original unit and then releases only the suitable held units. |

Damaged or missing reserved units cancel under every policy; only the suitable
held units return to saleable stock. Cancellation that starts before a plan
exists wins; no fulfilment plan, shortage repayment or booking follows. Both are
native cases in `V2PartialStockSelectionTest`.
A later cancellation of a partially fulfilled Order cancels the booking. It then
repays only the original units not already repaid (1000 after an earlier 499)
and releases the held reservation. The shortage repayment is monotonic: its
compensation verifies or fences it and never reverses customer money.

The recorded plan keeps the requested quantity and the fulfilled, unavailable,
refunded and released unit ordinals. Booking-only Shipment books exactly the
fulfilled ordinals. Physical stock deduction, partial customer returns and a
real warehouse remain outside this booking-only source example.

```shell
vendor/bin/phpunit tests/Feature/V2/V2PartialStockSelectionTest.php
```

### Stock lost before payment or before handover

`reserve-first-common` with unit money can opt into `wait-complete` or
`cancel-all` the same way. Its stock plan runs right after the confirmed
reservation and before capture. A plan that cancels there records no refund
units, starts no Payment child and releases only the suitable held units.
With two of three units held, `wait-complete` waits before capture: a goods
receipt plus `reconcile-stock` then captures and books all three units, and the
original deadline cancels with nothing captured. `cancel-all` cancels before
capture. `fulfill-partial` is refused at the trusted grant: fulfilling part of an unpaid
Order would need a capture smaller than the original quote, and no policy
defines one.

| Where the loss is found (STK-03) | Outcome |
| --- | --- |
| Damaged or missing unit at allocation, before capture (`reserve-first-common`) | Recorded cancel plan under both policies. Effects `reserve`, `release`; no capture, repayment or booking. |
| Damaged or missing unit at allocation, after capture (`payment-first`) | Recorded cancel plan, even under `fulfill-partial`; 1499 repaid, then release (`V2PartialStockSelectionTest`). |
| Unit lost while `wait-complete` waits for the rest (`payment-first`) | The next allocation observation records a cancel plan, even though a goods receipt has completed the quantity. 1499 repaid, then release. |
| Unit lost after booking, before handover (`payment-first`) | The recorded plan stays final; no policy re-plans a booked Order to fewer units. The warehouse observation alone changes nothing, so the host requests business cancellation. Compensation cancels the booking, repays every unit not already repaid (1000 after an earlier 499, or 1499) and then releases. |

In every case the warehouse closes the original reservation with one receipt.
Only suitable held units return to saleable stock; damaged and missing units keep
their own counters. The Order ends `cancelled` and never completes with a booked
outcome. Replay makes no provider calls. A real worker killed after the
reservation release commits, before DW records it, is recovered by a fresh
process on both the before-payment and after-booking routes without releasing
stock again.

```shell
vendor/bin/phpunit tests/Feature/V2/V2StockLossMachineTest.php
```

## Authorization and physical fulfillment

The authorization recipes use one Order route (`received -> ready -> fulfilled`),
one Payment route (`received -> authorized -> captured`) and one full Shipment
route (`received -> booked -> in-transit -> delivered`). They are experimental
source and require complete qualification before publication. The original
immediate-capture profiles and booking-only child remain available.

For `authorization-after-stock`, the original reservation permits capture before
Order becomes ready. For `authorization-after-delivery`, ready requires the
original reservation and valid authorization; it does not imply captured money.
The trusted application requests fulfillment with the Order's `fulfill` signal.
That request provides no stock, financial or delivery evidence.

Full Shipment registers its original owner and whole physical obligation before
provider access. It confirms booking, observes actual carrier handover, records
the separate original stock-deduction effect, then observes recipient delivery.
Booking and technical child completion cannot substitute for those facts. Order
can observe the protected delivery publication while Shipment is still open.
The delivery-capture policy then records a protected instruction to the same
original Payment and waits for its captured business publication. Neither child
waits for the other's technical completion.

The complete runnable assignment supplies an absolute `fulfillmentDeadline`
independently of authorization expiry. The original deadline bounds fulfillment
requests and physical waits; replay and worker replacement do not restart it.
An older financial-preparation assignment without that field cannot dispatch
full fulfillment. Notifications use stable original publication/target keys and
request authenticated rereads. Signal payloads provide no authority.

After handover, cancellation or a permitted full return keeps the original
Shipment responsibility outstanding until actual warehouse receipt, suitable
acceptance and required original restocking confirm. Only then may the parent
settle the original captured Payment and release its original reservation.
Historical delivery remains visible. Unknown outcomes and missing original
reservation receipts never establish successful settlement or permission to
create another stock deduction.

The source cases are `V2AuthorizedPaymentMachineTest`,
`V2PhysicalShipmentMachineTest` and `V2DeliveryCaptureMachineTest`. They are
synthetic recorded-task fixtures, not installed-package, real-provider or full
33-scenario acceptance. [Payment worker loss](#payment-worker-loss) covers
authorization, both capture policies and void under real worker loss. The
remaining payment, subscription, partial-stock, return/replacement, race and
installed/publication criteria remain open.

`FinancialInspectionActivity` requires an explicitly bound
`FinancialInspectionStore`. Its mandatory host callback must authorize the
original native actor, business generation, financial graph and paired retained
obligations before provider SQL. The store persists the first observation by
original activity identity. An acknowledgement retry returns that observation
after reauthorization; it does not refresh its time or extend authorization
expiry. A later inspection has a distinct recorded identity. Raw unknown,
processing and refused observations remain available alongside confirmed facts.
These observations grant no authority to execute a capture and do not replace
the live protected business admission check.

The authorization and capture obligations are registered before provider
inspection. `RegisteredObligation::compensate()` invokes the existing native
scope request and verified compensation activity, so a transition can resolve
these predeclared owners before its `compensate()` returns. The original
automatic Saga callbacks remain present and observe the same verified rows.
Reverse ordering and unknown-result refusal still apply; the handle introduces
no separate compensation executor.

The first selected policy uses an original stock reservation, immediate full
payment capture and carrier booking before handover. Payment is a distinct
machine with its own capture transition; booking is a distinct Shipment
boundary. A booked parcel has not been delivered. All three machines use the
same transition protocol, immutable recorded facts and protected commits.
The existing configured-machine profiles and fingerprints remain unchanged.

The required compensation sequence is confirmed cancellation of the original
booking, confirmed refund of the original capture, then confirmed release of
the original reservation. A cancellation request or processing refund is not
settlement. The independent synthetic provider journal distinguishes request
attempts from effects and remains separate from DW history.

`OrderTerms` is an application assignment persisted before execution. Original
client, subject, business generation, integer amount, currency and quantities
remain pinned. Provider operation keys do not depend on task/attempt IDs.
`BindingPlan` binds each state entry, native owner, child policy, input and
retained scope pair together; a trusted live ownership callback is still
mandatory before native storage. Portable descriptors alone grant no authority.

### Cancellation after handover

Business cancellation after the original carrier handover cannot settle until
the parcel is back in the warehouse and inspected. This is the intended outcome
of the full-parcel policy, both while the parcel is in transit and after
delivery. The original runs do not wait for the return; retained recovery
settles it afterwards.

1. While the Order and FullShipment runs are open, `CancellationStore::request()`
   returns `requested` with the `origin` route. FullShipment requests the
   full-parcel return (`request-return`). Its `shipment.fulfillment` obligation
   stays `unknown` with reason `shipment-physical-return-unsettled`, and the
   Order's shipment obligation stays `unknown` with `reserved-child-unresolved`.
   The captured Payment is not refunded and the reservation is not released.
   Both native runs fail with `scope_compensation_unknown`. The Order keeps its
   business state (`ready` in transit) and never reports `cancelled`. For a
   delivered Order whose runs have closed, the request routes directly to
   recovery, which stays unsettled in the same way.
2. The task watchdog routes the accepted request to retained recovery (#1205).
   That recovery retries for one bounded window, then fails while the parcel is
   still out. A warehouse receipt alone is not settlement: nothing is restocked
   or refunded.
3. `ScopeRecovery::describe()` for the Order's root scope then reports
   `submit_fresh_authorized_request`. The Shipment's child scope lists
   `shipment.fulfillment` with `shipment-physical-return-unsettled`. Once the
   warehouse has recorded the receipt and an inspection that accepts the full
   quantity as saleable, submit one fresh authorized cancellation request key.
   Recovery confirms the return, restocks the inspected units once, refunds the
   original capture and releases the original reservation, in that order.
4. With `CancellationFinalizer` registered, the Order commits `cancelled` when
   that recovery completes. Without it, call `CancellationStore::finish()`.

A partial, damaged or missing return keeps the scope unresolved and needs its
own settlement decision. Recovery does not change the original Order or
Shipment histories. `V2PhysicalInTransitCancellationTest` covers the in-transit
case end to end. `V2PhysicalShipmentMachineTest` covers the delivered parcel.

## Partial customer return after delivery

The `authorization-after-stock` recipe can opt into the same explicit unit
money through trusted bootstrap. The full physical route, its Order and its
FullShipment classes are unchanged; the authorized Payment only registers a
different handler at the same `payment.capture` position when the opted-in
initialization names it. Legacy initializations, other authorization recipes
and `authorization-after-delivery` keep their exact descriptors and commands.

```php
$authority = new Authority($businessDb, $workerPrincipal, [$terms->subjectKey()], [
    $terms->subjectKey() => FinancialCatalogue::AFTER_STOCK,
], unitAmounts: [$terms->subjectKey() => [500, 500, 499]]);
$refunds = new UnitRefundGateway($independentProviderPdo, $terms->client);
$refunds->install();
$store = MachineStore::configure($app, $authority, $provider, unitRefunds: $refunds);
// Install return-schema.php after schema.php; ReturnStore is bound by configure().
$store->seed($terms);
// ... after the Order is fulfilled and the original Shipment delivered:
app(ReturnStore::class)->request($terms->subjectKey(), 'rma-1', [2]);
```

The quote is pinned in the independent payment service before the original
`capture-authorized` admission. A full-amount `refund-authorized` of a quoted
capture is refused. Cancellation of the captured payment repays only original
units that no earlier confirmed repayment of the same capture already covered.

`ReturnStore::request()` persists one immutable return assignment for an
original fulfilled and delivered Order generation: an explicit return key and
explicit delivered unit ordinals. Repeating the same key and units returns the
original native run; changed units, an earlier delivery stage, a cancelled
Order or a unit already in another return are refused before provider access.
The separate `UnitReturn` workflow owns its own retained scope. Its provider
identities derive from the original booking owner and the return key, never
from tasks or attempts:

1. `provider.return.request` requests the return of the named units. The
   provider admits it only after original delivery. It is not receipt,
   acceptance or settlement.
2. A recorded observation waits, with `return-milestone` hints, for warehouse
   receipt and then inspection of that return. Receipt alone keeps waiting.
   The first inspection-based plan is stored and never changes.
3. `provider.return.restock` restocks only accepted saleable units under a
   separate restock identity, after the original stock deduction.
4. `provider.return.refund` repays exactly those units' original amounts
   through the unit gateway, with a return-specific request key.
5. A recorded, immutable outcome lists the requested, received, accepted,
   saleable, discrepancy, restocked and refunded units and the refunded amount.

Selected example policy: rejected units and accepted units that are unsuitable
for sale are neither restocked nor refunded; the outcome records them as
discrepancies for a separate decision. The return request and restocking are
monotonic physical facts and the refund is a monotonic customer repayment, so
compensation of the return scope fences or verifies and never reverses them.
The Order stays `fulfilled`, the Shipment stays `delivered`, the original
delivery evidence stays historical and the Order and Shipment histories are
not rewritten. Every handler checks the native return run, its scope, the
exact registered obligation and the assignment before provider I/O.

A unit can belong to only one return. Once a unit return exists, a later
business cancellation of that Order cannot use the full-parcel return: the
provider refuses the full return, nothing is restocked or refunded again, and
the cancellation stays unsettled rather than reporting `cancelled`. Settling the
remaining units of such an Order, return expiry/windows, carrier return labels
and a real warehouse remain outside this synthetic source example; a replacement for another size is the separate
[same-price exchange](#same-price-exchange-for-another-size).
`V2PartialReturnMachineTest` and `V2PartialReturnCancellationTest` cover the delivered three-unit return,
discrepancies, early and substituted requests, later returns and cancellation;
`V2PartialReturnProcessLossTest` kills a real worker after the return request,
restock and refund commit. They are synthetic recorded-task fixtures, not
installed-package or real-provider qualification.

```shell
vendor/bin/phpunit tests/Feature/V2/V2PartialReturnMachineTest.php
vendor/bin/phpunit tests/Feature/V2/V2PartialReturnCancellationTest.php
```

## Same-price exchange for another size

The same opted-in delivered Order (authorization-after-stock with explicit
unit money) can exchange one delivered unit for another SKU at the same price.
Install `exchange-schema.php` after `return-schema.php`; `ExchangeStore` is
bound by `configure()` next to `ReturnStore`, so no new grant field is needed
and legacy recipes, initializations and histories are unchanged:

```php
app(ExchangeStore::class)->request($terms->subjectKey(), 'swap-1', 2, 'sku-1-size-l', 499);
```

Selected example decision: the replacement stays linked to the original Order
generation instead of a new Order. A separate native `UnitExchange` workflow
owns its own retained scope; the Order stays `fulfilled`, the original
Shipment stays `delivered` and neither history is rewritten. The request pins
one immutable assignment: the exchange key, one original unit ordinal, the
replacement SKU and a price that must equal the original unit amount. A price
difference, the original SKU, an unknown unit, a unit already in a return or
another exchange, an undelivered or cancelled Order and changed terms for the
same key are refused before provider access; repeating the same request
returns the original native run. Customer returns cannot use the reserved
`exchange.` return-key prefix.

1. `provider.exchange.request` requests the return of the original unit under
   the return key `exchange.<key>`, through the same provider unit-return
   ledger as `UnitReturn`. It is not receipt or acceptance.
2. A recorded observation waits with `exchange-milestone` hints for warehouse
   receipt and inspection. The first inspection-based plan is stored and never
   changes; an accepted original pins the replacement shipment graph at the
   provider before any replacement effect.
3. `provider.exchange.restock` restocks the original unit only if it was
   accepted and saleable.
4. `provider.exchange.reserve` confirms availability with an authoritative
   provider reservation of one replacement unit (`exchange.<key>.reserve`, with
   its own `release`). It is not a stock lookup.
5. `provider.exchange.book` books the replacement through the full-shipment
   handler with its own graph (`exchange.<key>.book`, `cancel`, `return`,
   `restock`). A recorded observation then waits for the replacement's carrier
   handover and recipient delivery. Replacement stock deduction is not modelled;
   the confirmed reservation is the replacement's stock hold.
6. A recorded, immutable outcome keeps the original booking, the return and the
   replacement reservation and booking as four distinct identities, plus the
   received, accepted, saleable, discrepancy and restocked units.

| Branch | Selected outcome |
| --- | --- |
| Replacement delivered | `settled` / `replaced`. No money moves. |
| Original rejected at inspection | `settled` / `original-rejected`. No restock, reservation, replacement or refund; the unit is a discrepancy. |
| Replacement reservation refused | `settled` / `refunded-replacement-unavailable`. `provider.exchange.refund` repays exactly the original unit amount through the unit gateway with request key `unit-exchange-<key>`. |
| Replacement booking refused | `compensated` / `replacement-dispatch-refused`. The exchange compensates its own scope: it fences the replacement booking and releases the replacement reservation. The returned original stays returned. The outcome records the unit amount as `refundOwedMinor`; it is not paid. |
| Unknown reservation or booking outcome | The same operation is reconciled by native recovery (lookup of the same identity). It is never treated as a refusal. |

Handlers check the native exchange run, its scope, the exact registered
obligation and the stored assignment and plan before provider I/O. A booking
requires the recorded confirmed reservation, and a refund requires the
recorded refusal. Substituted keys, units, SKUs, bookings, owners and runs
are refused. The exchange and the original Order compensate disjoint graphs.
A later business cancellation of the original Order cannot cancel, return,
restock or refund the replacement. The provider also refuses an original-owner
cancellation that names the replacement booking, and the exchanged unit cannot
enter a customer return.

`V2ExchangeMachineTest` and `V2ExchangeCompensationTest` cover each branch, the old-compensation boundary,
substitution and idempotent requests. `V2ExchangeProcessLossTest` kills a real
worker after the exchange return request, replacement reservation, replacement
booking and fallback refund commit; a fresh process recovers each effect
exactly once. These are synthetic recorded-task fixtures, not installed-package,
real-carrier or real-warehouse qualification. Price-difference exchanges,
paying the owed amount after a refused booking, a lost or damaged replacement,
exchange windows/deadlines, replacement stock deduction, exchanging several
units at once and replacement returns remain open policy. The exchange has no
admission deadline, so no deadline can restart.

```shell
vendor/bin/phpunit tests/Feature/V2/V2ExchangeMachineTest.php
vendor/bin/phpunit tests/Feature/V2/V2ExchangeCompensationTest.php
```

## Carrier loss or transport damage before handover

The same authorization-after-stock recipe with explicit unit money can opt into
one customer remedy for an original parcel that the carrier confirms lost or
damaged after handover and before recipient delivery. The policy is part of
the immutable business grant; workflow arguments and signals cannot select or
replace it. Install `incident-schema.php` after `return-schema.php`:

```php
$authority = new Authority($businessDb, $workerPrincipal, [$terms->subjectKey()], [
    $terms->subjectKey() => FinancialCatalogue::AFTER_STOCK,
], unitAmounts: [$terms->subjectKey() => [500, 500, 499]], transitPolicies: [
    $terms->subjectKey() => TransitPolicy::REFUND, // or TransitPolicy::REPLACE
]);
```

Only opted-in grants use a versioned Order definition with one more state,
`remedied` (`ready -> remedied`, transition `remedy`). Legacy grants keep the
original Order, Payment and Shipment definitions, initializations and recorded
waits. While the original full Shipment waits for recipient delivery, a
recorded boundary checks the carrier's own `lost` or `damaged` event. A
tracking delay (no event) changes nothing; the original deadline still applies.
A confirmed incident admits one separate native `TransitIncident` for the Order
generation and ends the Shipment run with business outcome `lost` or `damaged`.
The Shipment state stays `in-transit`, and the handover and stock-deduction
evidence stays historical. The Order leaves its delivery wait and waits,
without the fulfillment deadline, for the incident's recorded remedy decision.
A settled remedy commits `remedied`. An owed remedy (below) leaves the Order
`ready`, with business outcome `unsettled` and a pending `remedy` transition,
instead of failing the run. It is never `delivered` or `cancelled`.

| Policy | Selected remedy |
| --- | --- |
| `refund` | `provider.incident.refund` repays every original unit (request key `transit-<incident>`) through the unit gateway. Lost goods are never restocked or awaited. |
| `replace` | `provider.incident.reserve` reserves the original SKU and quantity (`transit.<incident>.reserve`), `provider.incident.book` books it on its own graph and the remedy settles at the replacement's recipient delivery. A definitively refused reservation refunds instead (`refunded-replacement-unavailable`). An unknown reservation is reconciled, never treated as unavailability. |

Every remedy ends with one explicit, immutable decision (`settlement`), and
the incident waits for it with recorded observations:

| Situation | Decision |
| --- | --- |
| Refund processing | The incident keeps waiting for the gateway outcome, within the bounded recorded wait. The claim is filed only after the decision. |
| Refund still processing when the bounded wait ends | A final check reads the same refund: confirmed by then, `settled`, `refunded`. Otherwise `owed`, `refund-unresolved`, and nothing more is paid automatically. |
| Refund refused or not executed | `owed`, `refund-refused`. Nothing is paid, and the customer is explicitly owed an operator decision. |
| Replacement booking refused | `provider.incident.release` releases the unused reservation (`transit.<incident>.release`). Then every original unit is refunded: `settled`, `refunded-replacement-failed`, `replacementFailure` `booking-refused`. |
| Replacement confirmed lost, damaged or not collected by the carrier | Every original unit is refunded: `settled`, `refunded-replacement-failed`, `replacementFailure` names the carrier event. The reservation is not released, because the stock left with the replacement parcel. |
| Replacement neither delivered nor failed within the bounded recorded wait | `owed`, `replacement-unresolved`. Nothing is refunded automatically, because the parcel may still arrive. |

A fallback refund uses the same refund identity. The gateway's repayment
accounting pays each unit at most once. A provider confirmation that arrives
after `refund-unresolved` pays that same refund once. `IncidentStore::refund()`
shows it to an operator: the request key, provider status, confirmed units and
payout. A retry of the same identity pays nothing more, and the decided
incident outcome does not change.

The replacement delivery wait and the remedy decision wait are bounded by
recorded wakes, not by time. Each wake is one `incident-milestone` signal from
the host, followed by one recorded boundary check. The host signals when
provider or carrier state changes. `Authority` takes `transitWakes:` (default
and maximum 32). Each incident records the bound once at initialization, so a
later configuration change never alters a running incident. Histories recorded
before the setting keep 32. An exhausted wait never fails the incident or the
Order; it ends with one of the explicit `owed` decisions above.

After the customer remedy is decided, the incident files `provider.incident.claim`:
a carrier claim with its own identity (`shipment.full.carrier-claim.<incident>`).
The provider admits it only for the confirmed incident. The carrier's later
decision is a separate provider fact (`IncidentStore::claim()`). Neither a
refused claim nor its settlement gates or changes the customer outcome.
For damage, `provider.incident.recover` then asks the carrier to return the
damaged units (`recover-damaged-units`). The provider refuses it after a loss
or delivery. A recorded wait needs the warehouse receipt and then its
inspection; receipt alone keeps waiting. `provider.incident.restock` restocks
only accepted saleable units. The recovery also blocks a later full-parcel
return, so nothing is restocked twice. The immutable incident outcome keeps the
original booking, carrier event, refund or replacement identities, claim,
recovery, received, accepted, saleable and restocked units.

Handlers check the native incident run, its scope, the exact registered
obligation and the stored assignment before provider I/O. A booking requires
the recorded confirmed reservation. A release requires that reservation and
the recorded refused booking. A replacement-policy refund requires a refused
reservation, a released refused booking, or the carrier's confirmed
replacement failure. The incident has no admission deadline, so no deadline
can restart.

**Cancellation after an incident is refused.** Once an incident is admitted,
`CancellationStore::request()` returns `status` `refused`, reason
`transit_incident_owns_remedy` and `remedy` `pending`, `settled` or `owed`.
It records no intent, no fence and no compensation request, so it can neither
wedge nor fail the Order. Incident admission and the cancellation request
serialize on the Order lock. A cancellation that commits first keeps its own
route, and the incident is never admitted. Settling the cancellation after the
remedy is not offered. The Order's cancellation compensation is defined over
the original parcel: a full-parcel return and restock, then a refund of the
captured payment. A lost or damaged parcel cannot be returned that way, and
the payment refund cannot see a delivered replacement. Accepting the
cancellation would either leave compensation unknown or pay a second remedy.
The refusal keeps every payout single. A customer who no longer wants a
delivered replacement needs a separate return policy.

`V2TransitIncidentMachineTest`, `V2TransitIncidentCancellationTest`,
`V2TransitIncidentDamageReplacementTest` and `V2TransitIncidentFallbackTest`
cover (split so each fits one CI shard):
- both loss policies, unavailable replacement, and damage with recovery;
- damage with a delivered replacement, a separate rejected claim and an
  inspected recovery restocking only saleable units;
- a tracking delay and a refused claim;
- cancellation refused during a pending loss or damage replacement, during a
  processing refund, during a pending damage recovery and after settlement;
- a refused replacement booking and a failed replacement delivery;
- the unresolved-replacement and refused-refund owed outcomes;
- a refund still processing when the bounded wait ends (`refund-unresolved`),
  its later provider confirmation paying once, and a confirmation at the bound
  settling the same refund;
- replay and substitution.

`V2TransitIncidentProcessLossTest` kills real workers after each of these
commits: the refund, claim, recovery, restock, replacement reservation and
replacement booking, the damage replacement booking, recovery and restock, and
the release and fallback refund after a refused booking. A fresh process
recovers each effect exactly once.

These are synthetic recorded-task fixtures, not installed-package,
real-carrier or real-warehouse qualification. Open policy:
- partial loss of some units;
- recovery or claim of a failed replacement parcel;
- claim proceeds accounting and customer-facing claim deadlines;
- replacement stock deduction;
- returning a delivered replacement.

```shell
vendor/bin/phpunit tests/Feature/V2/V2TransitIncidentMachineTest.php
vendor/bin/phpunit tests/Feature/V2/V2TransitIncidentCancellationTest.php
vendor/bin/phpunit tests/Feature/V2/V2TransitIncidentDamageReplacementTest.php
vendor/bin/phpunit tests/Feature/V2/V2TransitIncidentFallbackTest.php
```

### Non-collection after the carrier's storage period

A confirmed carrier `non-collection` event ends the original Shipment's
delivery wait with that recorded cause. The original Order returns
`unsettled` with `non-collection-policy-pending` on the incident. Refund timing
and delivery-cost allocation require an explicit business decision.

The incident tracks one carrier recovery for the original units under
`recover-uncollected-units`. A warehouse receipt records which units came
back. A separate inspection determines which are accepted and saleable, and
only those units can be restocked. The original booking, handover and stock
deduction stay in the record. `V2TransitIncidentNonCollectionTest` exercises
the path and replays it against the synthetic provider.

## Disposable application assembly

Load `bootstrap.php` in the Laravel client and worker bootstrap, and include
`provider-machines` in the application's native namespace allowlist. In a fresh
disposable database, install `../business-state-machines/schema.php` followed by
this directory's `schema.php`. They create example application tables, not DW
package migrations. Keep the synthetic provider's SQLite file separate from the
application and DW connection.

The application supplies the principal and allowed original business keys from
trusted configuration. Workflow arguments select none of those permissions.
Configure the same original handler and policy versions in every replacement
worker. `configure()` assembles this example's registries; use a disposable
application configured for this example rather than replacing another live
application's handlers.

```php
use DurableWorkflow\Examples\ConfiguredStateMachines\Providers\{Journal, Request, Status};
use DurableWorkflow\Examples\ProviderStateMachines\{Authority, Catalogue, MachineStore, Order, OrderTerms};
use Illuminate\Support\Facades\DB;
use Workflow\V2\WorkflowStub;

$terms = new OrderTerms('shop-a', 'purchase-1', 'business-generation-1', 1499, 'USD', 'sku-1', 2);
$provider = new Journal(new PDO('sqlite:/owned/disposable/provider.sqlite'), 'shop-a');
$provider->install(); // Once, when creating the fresh provider fixture.
foreach (['order', 'payment', 'shipment'] as $role) {
    foreach ($terms->descriptor($role) as $command) {
        $provider->plan(Request::fromArray($command), Status::Confirmed);
    }
}
$host = MachineStore::configure(app(), new Authority(DB::connection(), 'provider-worker', [$terms->subjectKey()]), $provider);
$host->seed($terms); // Once, before admitting this original business generation.
$order = WorkflowStub::make(Order::class, 'provider-order-' . $terms->subjectKey(), Catalogue::NAMESPACE);
$order->start($terms->subjectKey());
```

Use the application's ordinary native workers to execute the recorded tasks.
The Order remains open after the confirmed booking so that the first example
can request business cancellation before handover. The `finish` signal closes
that booking-only orchestration; it does not assert physical handover or delivery.

`CancellationStore::request()` atomically persists the business intent and fences
the original Order and child commit rows, then requests native retained recovery.
Its acknowledgement is not settlement. A processing or unknown refund keeps
reservation release blocked. After the original scope is verified, a closed
Order can use `CancellationStore::finish()` to start the separate proof-only
finalizer. That workflow owns no provider effect or new compensation scope and
cannot take over original forward work. Original Order and child histories and
provider operation keys remain unchanged.

Child recovery executes independently of its parent's compensation activity.
If the child's ledger is still unresolved when that activity exhausts its
finite in-origin attempts, the original native run can fail before the child
finishes. The parent scope stays requested and earlier compensation remains
blocked. On its next pass the task watchdog routes the accepted request to the
parent's canonical recovery run (#1205), re-authorizing the original principal.
That run waits long enough for one crashed child attempt to be repaired, and
the child's verification wakes it. No operator request is needed. Submit a
fresh authorized cancellation request key only when `ScopeRecovery::describe()`
reports `recovery_authorization_failed`, or when a recovery run itself failed:
for example, a refund that stayed unknown through all its attempts. Reusing a
failed request key does not select a new recovery route. The finalizer still
requires the original parent scope to be verified; a completed child recovery
alone cannot settle the Order. `CancellationStore::finish()` remains the
application's step after verification.

**Recommended: finalize automatically.** DW settles compensation. The business
`cancelled` commit is the application's decision. Register
`CancellationFinalizer::register($events, $authority, $cancellations)` in the
worker application. When a canonical recovery run completes for an Order's root
scope, it calls `CancellationStore::finish()` with the earliest original request,
so the Order reaches `cancelled` with no operator step. `finish()` refuses an
unverified scope and is idempotent, so a repeated or early call changes nothing.
`V2CheckoutProcessLossTest` runs its replacement worker with the finalizer
registered. The cuts that lose a closed child's compensation worker end
`cancelled` without any operator request.

If the native root closes before genuine recorded owner registration, a missing
scope stays unresolved. A host lookup, cancellation flag or terminal technical
status never manufactures an empty scope or proves non-execution.

The source fixture is `tests/Feature/V2/V2ProviderStateMachineExampleTest.php`.
Run it through the repository's documented `composer feature` command in a
disposable source test environment. The provider's committed-effect journal
proves ordering and duplicate-effect counts independently of DW history; replay
must perform no provider I/O. The fixture controls native time explicitly so
database latency does not change the ordinary-ordering scenarios. A separate
case deliberately leaves child recovery queued until the parent's finite
attempts expire, then verifies blocked earlier work and fresh retained recovery.
These are synthetic source tests, not elapsed-time,
installed-package, real financial or physical-inventory qualification.

### Process loss during retained compensation

`V2AdvanceBalanceColdRecoveryTest` stops a fresh PHP process at two cuts: after
the original bank refund is durably verified, and after the provider commits it
but loses the acknowledgement before verification. The remaining Payment and
Order compensation is still outstanding. A second fresh process uses the same
application database and independent provider journal to finish the original
cancellation. Both cuts require the original scope, obligation and refund
identities, unchanged history prefix, and one committed bank-refund effect.
Verified refunds must not receive another command; an unacknowledged result may
be retried or reconciled through the same original operation.

This cut uses the advance-before-handover policy before Shipment dispatch. The
fixture kills the first process with `SIGKILL`, carries its controlled native
clock into the replacement, and runs the existing native test-task driver. It
requires POSIX signals and declares a skip when they are unavailable. It is a
source process-loss control; ordinary queue-worker execution, installed
recovery, and the other interruption points in the consumer matrix still need
their own qualification.

This first full-refund, pre-handover policy does not implement the remaining
payment, subscription, partial-stock, physical return or replacement variants in
the [consumer acceptance matrix](https://github.com/durable-workflow/workflow/issues/1069#issuecomment-6889952106).
Those requirements remain open. These source fixtures do not qualify a release,
installed upgrade, rollback, real provider operation or production readiness.

### Worker loss on the common payment-first checkout

`V2CheckoutProcessLossTest` covers TECH-01, TECH-03 and TECH-06 on the
payment-first checkout with unit money and the partial-stock policy. A real
worker process stops with `SIGKILL` inside the selected native operation, after
its provider effect commits and before DW records the outcome. Cuts:

- capture, warehouse allocation, shortage repayment or carrier booking committed
  during forward work;
- cancellation requested while the capture or booking worker is lost;
- booking cancellation, remaining repayment or reservation release committed
  during compensation.

A new process starts after the abandoned activity lease expires. The production
`TaskWatchdog` repairs the lease and the original operation reconciles through
its uncertain-forward lookup or idempotent compensation.

Losing the worker during a closed child's retained compensation (booking
cancellation or remaining repayment) behaves differently. The child's native
recovery run retries after the lease repair, but the Order's finite
compensation attempts expire first. The Order's technical run closes unsettled:
its business state stays `booked`, its root scope stays `requested`, and the
reservation is not released. A fresh authorized recovery request
(`CancellationStore::request()` with a new recovery key) then resumes the same
obligations, and `CancellationStore::finish()` starts the proof-only finalizer.
Replay of that original root reproduces its recorded compensation failure.

A worker can also die after DW admitted the capture attempt and before the
provider was called. The provider then has no operation for that capture. The
remaining native attempts only look it up. A missing operation is unknown, not
success and not proof of non-execution, so the forward stays unresolved, the
Order stays `received`, and its technical run fails. The example operations
never re-send an uncertain forward command. Business cancellation, with
`CancellationStore::finish()`, settles the Order through the retained recovery
route. Compensation closes provider admission for the capture and verifies the
fenced non-execution. No capture or refund exists, and a delayed capture
command arriving after the fence creates no effect.

Every case ends in verified business cancellation of the same original
obligation. Each provider effect is committed once, and repayments total the
original 1499: 499 + 1000, or a single 1499 refund when the capture race closes
forward work first. Both warehouse units return to stock. Request attempts may
repeat across processes; effects do not. Replay of the root performs no
provider I/O.

These are source process-loss controls on synthetic providers. They need a
shared application database and POSIX signals, and skip otherwise. Installed
queue workers, host loss and real providers still need their own qualification.

## One checkout route, two prerequisite policies

These common checkout policies are experimental source, not installed-package
or complete consumer-matrix acceptance. The original version-1 profile and Order
class remain available with their original fingerprints and recorded commands.
Select a new recipe only for a fresh original business generation.

`COMMON_RESERVE_FIRST` and `PAYMENT_FIRST` use the same version-2 Order definition,
states, child slots and route: `received -> ready -> booked`, with a proof-only
cancellation edge from each of those states. `ready` means that both original
payment and stock prerequisites are confirmed. While it is `received`, the
original Payment publication and provider observations expose the financial
facts; that state never implies that no money was captured.

The `prepare` transition pins a different policy action. One recipe reserves
stock before capture; the other confirms capture before trying stock. Both run
through `CheckoutOrder` and the same four-operation transition protocol. The
application selects the recipe from trusted subject grants, never workflow
arguments:

```php
use DurableWorkflow\Examples\ProviderStateMachines\CheckoutOrder;

$authority = new Authority(DB::connection(), 'provider-worker', [$terms->subjectKey()], [
    $terms->subjectKey() => Catalogue::PAYMENT_FIRST,
]);
$host = MachineStore::configure(app(), $authority, $provider);
$host->seed($terms);
$order = WorkflowStub::make(CheckoutOrder::class, 'provider-order-' . $terms->subjectKey(), Catalogue::NAMESPACE);
$order->start($terms->subjectKey());
```

The original grant binds the selected profile and joint child policy before
protected terms decode. Replacing the worker with another recipe refuses that
generation. Payment and booking keep their existing child policies and pinned
original ownership; the new common Order definition changes no historical one.

`DurableScope::register()` records an obligation and its native compensation
callback before dispatch. Its `RegisteredObligation::execute()` method later
uses the existing engine-validated forward activity. Registration performs no
provider operation. The existing `DurableScope::execute()` still records the
same registration then forward commands. Checkout registers stock before
Payment in both recipes, so compensation remains booking cancellation, refund,
then reservation release even when capture preceded the stock command.

A known processing reservation waits inside the original admitted `Execute`
operation for `reconcile-stock`. Each observation is a recorded activity;
repeated signals neither re-admit that transition nor repeat the reservation or
charge. Unknown outcomes use the original uncertain native activity and
provider identity. They never become stock refusal merely because of a missing
lookup or expired retry budget.

A definitive stock refusal closes that original provider admission and records
a fixed original-run/operation receipt. Payment-first cancellation remains
financially unsettled until the original captured payment is verifiably
refunded. It creates neither a booking nor a fictitious reservation release.
The protected cancellation publication carries that stock-refusal receipt;
a technical cancellation result alone is insufficient. A later confirmed
refund resumes the original retained scope: either a recovery run still
waiting retries it, or a fresh authorized request routes recovery after an
earlier run failed. The existing proof-only finalizer then settles the Order.

The focused source cases are `V2PaymentFirstProviderMachineTest.php` and
`V2CommonReserveFirstProviderMachineTest.php`; the original seven cases remain
in `V2ProviderStateMachineExampleTest.php`. These use synthetic providers and
controlled native time. All remaining customer policy variants and installed,
upgrade, rollback and publication gates remain open.

## Refund outcomes and retained recovery

A confirmed refund is financial evidence; processing, Unknown and definitive
refusal are distinct outstanding outcomes. They keep the original Payment
obligation unresolved, block stock release and prevent cancellation publication.
The original capture remains a historical fact.

`V2ProviderRefundOutcomeTest.php` exercises Unknown and refused refunds in the
payment-first checkout. An authoritative late confirmation can settle the
original Unknown refund through fresh authorized recovery. A fresh recovery
request cannot turn a definitive refusal into a successful refund. This
example's refusal policy leaves the obligation outstanding for authorized
handling; it does not select a different refund identity or silently replan the
provider result.

The simulator's same-key idempotency permits repeated request attempts while
returning the original outcome. The cases count those requests separately from
committed effects and preserve both closed Order and original Payment histories.
They are synthetic source controls, not a claim about a real provider's retry
contract or installed-package acceptance.

## Incoming bank-payment observations

`IncomingPaymentJournal` is a separate synthetic bank-side receipt journal. It
keeps the original receivable, individual transfer identities, integer amounts,
currency and fixed deadline. Partial payment, overpayment and late receipts
remain distinct facts. An empty lookup or an expired deadline does not establish
that money cannot arrive later.

`IncomingPaymentInspectionActivity` records those facts for the original native
owner. Its host-supplied authorization must relate the run, retained money duty,
business grant and exact receivable before protected storage or provider access.
Reusing the same activity returns its first persisted observation after current
authorization; a new activity can observe later receipts. Replay uses recorded
activity results.

`V2IncomingPaymentInspectionTest.php` exercises this observation boundary. Its
technical workflow can complete while the original incoming-payment duty remains
registered and unresolved. These controls do not implement bank refunds, close
future incoming admission, admit fulfillment or complete the common Payment
route. Those business integration and recovery requirements remain necessary;
an incoming transfer must never be presented as a card authorization or capture.


## Retained incoming-money cancellation

`IncomingPaymentProvider` keeps optional bank setup and its receipt journal
separate from the existing command engine, on the same provider-owned connection.
Install the original command journal before installing this optional support.

`IncomingPaymentOperation` registers the original receivable through a native
retained activity. The host must authorize the complete original business
assignment, run, scope and obligation before provider storage. Register the
obligation before executing it. Establishing a reference is not a payment
confirmation and must not admit fulfillment.

The provider contract is pinned when the reference is first registered. The
default `incoming-unfenced-v1` contract keeps accepting original transfers after
the business deadline. Cancellation can refund known incoming money but remains
unresolved while further transfers are possible. Expiry and an empty lookup do
not close that obligation.

The optional `synthetic-incoming-atomic-close-v1` contract is an explicit
simulator capability. Its close command atomically rejects new transfers,
including a never-opened original reference, and retains the exact admitted
receipt inventory. Repeated confirmation of an already admitted transfer remains
idempotent. A reference created with the unfenced contract cannot acquire this
capability during cancellation. A real bank adapter may use this branch only
when its original provider contract proves the same complete admission boundary.

Cancellation reconciles each original transfer and uses a stable refund key
from its original scope, obligation and transfer identity. Processing, unknown,
not-executed and refused refunds remain unsettled. The simulator's same-key
idempotency permits recovery after a lost acknowledgement without another
committed refund. Verified settlement requires both the provider fence and
confirmed refunds for the complete receipt inventory; it preserves gross
incoming receipts as historical facts. Other previously admitted partial refunds
can make the full-transfer refund refuse rather than reimburse money twice;
partial-return allocation remains unfinished.

`V2IncomingPaymentRetentionTest.php` runs the native registered-obligation and
closed-origin recovery paths. The replacement-provider case reopens the same
provider database in the same test process; it is not a cold-process or installed
qualification. The common route below adds native bank prepayment integration;
expired cart reservations, installed qualification and the complete customer
acceptance matrix remain unfinished.

## Fixed Cart leases before a formal Order

`CartCheckout` is an opt-in bank-funded purchase route using the same Order,
Payment and Shipment definitions. A purchase can hold stock before its formal
Order exists. `CartPlan` pins the original Cart, purchase owner, stock, initial
creation/expiry times, distinct late reservation and payment observation deadline.
The expiry does not reset when a worker restarts or an Order is created.

Install `cart-schema.php` alongside the host schemas, and install the provider's
Cart inventory and physical Shipment schemas on the same separate provider
connection as its original incoming-payment journal. Explicitly grant Cart mode
for the purchase key; input data cannot select this mode for another purchase:

```php
$authority = new Authority($host, 'provider-worker', [$key], [$key => FundingCatalogue::BANK], [$key]);
$store = MachineStore::configure($app, $authority, $provider, $incoming);
$store->seed($terms, $cartPlan); // The terms and immutable CartPlan must have the same original owner.
$purchase = WorkflowStub::make(CartCheckout::class, 'provider-order-' . $key, Catalogue::NAMESPACE);
$purchase->start($key);
```

The host purchase projection is not a formal Order. Only confirmed original
payment plus a factual stock hold permit a `provider_cart_orders` association.
That write shares the original cancellation lock and retains the original
purchase/run, scope, Payment child, reservation and future Order reference.
The same transaction pins the complete original Order receipt on the purchase.
Reads require that pin and the original paid publication. They do not close
child admission or reconstruct missing evidence.
The Cart's initial and late stock duties are registered before Payment so reverse
compensation refunds money before releasing paid stock.

Unpaid initial expiry releases only the original lease, leaving its distinct
payment observation window open. A full authoritative receipt before expiry
preserves that lease even if the Payment publication is delayed. Formal Order
creation still waits for the original protected publication. A partial receipt
does not extend the original reservation. Late confirmed money requires a new reservation
after positive original release; a prior availability observation is no promise.
Definitive refusal requests the original refund without creating an Order.
Unknown outcomes remain uncertain and wait for `reconcile-stock` or the original
payment milestone. Reconciliation observes the same provider key and native duty;
it cannot substitute a new purchase, move compensation ownership or invent a
refund. The fixed payment deadline still bounds forward admission.

Before handover, release also fences late carrier handover. After handover,
physical return, receipt, saleable inspection and one confirmed restock are
required before those goods become available again. A missing/damaged return is
not a stock receipt. `CartReservationProviderTest.php` covers provider fences and
physical stock facts; `V2Cart*MachineTest.php` exercises the native routes with a
controlled fixture clock and explicit native task driver. Full backend,
cold-process, installed and complete customer-matrix qualification remain
separate requirements; this is not a published Cart integration.

`V2CartOrderAssociationConcurrencyTest.php` exercises both cancellation/Order
association orderings on PostgreSQL. It observes the losing process waiting on
the original purchase row lock, then verifies retained identity and factual
refund-before-stock-release compensation. These are source host-boundary races,
not installed-worker qualification.

## Common funding and physical fulfillment

`FundingCheckout` and `FundingPayment` use one new definition per machine type
across the four base recipes in `FundingCatalogue::baseRecipes()`: immediate direct capture,
authorization with capture after stock reservation, authorization with capture
after recipient delivery, and incoming bank prepayment. Historical definitions
and profiles above remain available for their original executions.

The Order route is `received -> ready -> fulfilled`, with verified cancellation
available from each state. Payment uses `received -> ready -> collected -> paid`.
Readiness is the selected financial prerequisite, collection is the original
payer payment, and paid is confirmed merchant receipt. The synthetic direct
acquirer confirms merchant receipt with its original capture effect; the bank
recipe receives directly into the merchant account. Neither contract implements
carrier collection or subsequent COD remittance.

For bank prepayment, include the original `IncomingPaymentDescriptor` and
explicit admission contract in `OrderTerms`. Assemble one
`IncomingPaymentProvider`, install its optional tables after its
`commands->install()`, and pass that exact `commands` object and provider as the
third and fourth arguments to `MachineStore::configure()`. Configure Shipment
support on the same command journal. Give `Authority` the selected recipe for
the original subject key, seed its terms, and start `FundingCheckout` with that
key. Workflow inputs and signals cannot choose the recipe or grant ownership.

The Payment child registers its complete retained money graph before opening
the bank reference or reading provider facts. `incoming-observed` is a wakeup
hint; the recorded activity must read the original provider receipts. Partial
payment cannot reserve stock or admit fulfillment. The fixed original bank
deadline applies to incoming confirmation; worker restart cannot extend it.
Gross receipts remain historical after refunds, while the live business and
retained-scope fences prevent cancelled money from admitting forward work.

Order observes original protected Payment publications instead of waiting for a
mutually dependent terminal child. The delivery-capture recipe coordinates the
actual Shipment delivery publication, original capture instruction and final
Payment publication. The selected Shipment is the same full physical route for
all four recipes. Its original return, warehouse acceptance and deduction
responsibilities remain ahead of refund and reservation release.

Run the native source scenarios with
`vendor/bin/phpunit tests/Feature/V2/V2CommonFundingMachineTest.php tests/Feature/V2/V2BankFundingMachineTest.php`. They do not
substitute for the complete customer matrix, cold-process failures, installed
upgrade/recovery/rollback checks or a published release.

## COD collection and merchant remittance

`CodFundingPolicy::BEFORE` and `CodFundingPolicy::AFTER` extend those same Order,
Payment and full Shipment definitions and routes. The first requires complete
on-time payer collection before recipient handover; the second requires actual
recipient handover before collection. A distinct `CodFundingPayment` workflow
type declares `cod-observed` without changing historical Payment signal schemas.
No COD transition authorizes or manufactures a card capture.

The original `OrderTerms` pins a `CodDescriptor`, its complete original Shipment
graph, collection point, exact money, collection deadline, remittance deadline
and handover policy. Configure `CodPaymentProvider` with `physicalContract: true`
on the provider-owned connection. Install `commands`, Shipment support, then COD
support on a fresh provider database, and pass that exact command journal and
`cod: $cod` to `MachineStore::configure()`. The host refuses another provider
assembly or a recipe whose handover policy differs from the original terms.

Payment registers owner, merchant-settlement and payer-reimbursement duties
before opening collection. Carrier readiness permits stock reservation and
physical fulfillment; it does not prove payer payment. The provider serializes
collection and recipient handover under the original carrier contract.
`cod-observed` is only a wakeup: a recorded, authorized inspection rereads the
complete original receipt and carrier-order inventory. Partial or spoofed
payment cannot advance collection. Actual payer collection permits `collected`,
while `paid` and Order fulfillment require the distinct merchant remittance.

Passing the original remittance deadline preserves the carrier/merchant debt
and waits for another original observation. It does not reset the deadline,
invent a refund or claim settlement. The optional original
`CodJournal::CLOSABLE` simulator contract can atomically fence future payer
collection. The default open contract cannot acquire that capability during
cancellation. Original known collections use stable payer-refund keys;
processing, refusal, uncertainty and lost acknowledgements remain explicit.
Even confirmed customer refunds do not erase gross collection history or prove
the independent merchant/carrier balance settled. Those outstanding duties keep
dependent parent compensation blocked. Once the original collection inventory is
atomically fenced, verified remittance of every actually collected amount can
settle the separate merchant duty. Partial remittance or an open collection
reference remains unresolved, even when all currently known receipts were paid.
Physical return still requires original warehouse receipt, suitable inspection
and restocking before money recovery.

Run `vendor/bin/phpunit tests/Feature/V2/V2CodFundingMachineTest.php tests/Feature/V2/V2CodMerchantSettlementTest.php` and
`vendor/bin/phpunit tests/Unit/V2/StateMachine/RetainedCodPaymentOperationTest.php`
for the native route and direct retained-operation controls. These are synthetic
source fixtures, not real carrier integrations, installed proofs, full
33-scenario acceptance or release qualification. Carrier registration, closure
and payer refund under real worker loss are in
[Payment worker loss](#payment-worker-loss).

### Bank advance and carrier-collected balance

`AdvanceBalancePolicy::BEFORE` and `AdvanceBalancePolicy::AFTER` keep the same
Order, Payment and Shipment definitions and routes as the other funding
profiles. The original `AdvanceBalanceTerms` binds two distinct amounts and
payment identities to one purchase: a bank advance and a carrier-collected
balance. Their sum must equal the original purchase amount, with matching
currency, owner, generation and Shipment. Neither portion can be replaced by
another payment mode or reconstructed from a reduced Order assignment.

Configure the original command journal, incoming-payment provider and
physical-contract COD provider from the same `AdvanceBalanceProvider` instance.
Payment registers the merchant, bank-refund and payer-refund duties before
opening either payment reference. A separate native Payment type declares both
observation signals, preserving the existing funding types and signal schemas.
Signals only request recorded inspections of the original provider receipts.

In these two profiles, the full original bank advance permits stock reservation
and Shipment preparation. A smaller advance does not. Carrier collection obeys
the original before/after-handover contract and moves Payment to `collected`
only when the required balance is collected. Order fulfillment and Payment
`paid` additionally require the carrier's separate merchant remittance. Partial
remittance and an expired remittance deadline preserve the outstanding debt.
Neither a finished Shipment nor a payment notification proves that debt paid.

The advance, collection and remittance deadlines remain separate fixed values.
Passing the advance deadline after its timely receipt does not expire the later
balance stage. Cancellation targets each original receipt with its own stable
refund identity; carrier balance and bank advance are reconciled separately.
An original closable reference can fence later receipts. An open reference or
an unknown refund outcome retains the unresolved obligation instead of claiming
that no later payment is possible.

Run `vendor/bin/phpunit tests/Feature/V2/V2AdvanceBalanceMachineTest.php tests/Feature/V2/V2AdvanceBalanceRefundTest.php` for the
native staged-payment routes and cancellation, and
`vendor/bin/phpunit tests/Unit/V2/StateMachine/AdvanceBalanceProviderTest.php`
for original portion and refund controls. Real worker loss on the bank-advance
refund is in `V2AdvanceBalanceColdRecoveryTest`, and on the carrier balance in
[Payment worker loss](#payment-worker-loss). These synthetic source cases do not
complete PAY-05, its concurrency coverage, the full customer matrix, installed
recovery/upgrade acceptance or publication qualification.

### Payment worker loss

`V2AuthorizedPaymentProcessLossTest`, `V2CodProcessLossTest` and
`V2AdvanceBalanceProcessLossTest` apply TECH-01 to PAY-02, PAY-04 and the
carrier-balance side of PAY-05. A real worker process stops with `SIGKILL`
inside the native payment operation, after the provider commits and before DW
records the outcome. A new process starts after the abandoned lease expires and
recovers the same obligation through the production `TaskWatchdog`. Cuts:

- PAY-02: authorization; capture after stock; capture requested by the Order's
  delivery-capture instruction; void during cancellation before capture;
- PAY-04 (before-handover policy): collection reference registered; collection
  closed during cancellation before payer collection; payer refund after
  collection;
- PAY-05 (before-handover policy): balance reference registered; balance
  collection closed and payer refunded during cancellation.

Each effect commits once while request attempts may repeat. The obligation
keeps its original identity, and payment waits keep their fixed original
deadlines. Forward cuts reach `captured`/`ready` or `fulfilled`, or the full
collection and remittance with `paid` and `fulfilled`. Cancellation cuts follow
the closed-child pattern [described above](#worker-loss-on-the-common-payment-first-checkout).
The Order's in-origin compensation attempts expire while the payment worker is
lost, so it closes unsettled without a false cancellation. The replacement
worker's watchdog routes the accepted request to recovery, and the worker's
`CancellationFinalizer` commits the cancellation. A collected payer's refund
also recovers, but the carrier's outstanding merchant debt keeps the Order
unsettled until it is remitted; an authorized recovery request and the
proof-only finalizer then settle it. Replay performs no provider I/O. Like the other process-loss controls, these need a shared
application database and POSIX signals, and skip otherwise.

### Subscription periods

`BillingPeriod` pins one original subscription generation, period, amount,
currency, start, end and payment deadline. A service-only period has no Order
or Shipment. Where the application has a genuine Order for the period, its
`OrderTerms` must retain the same client, period generation and money. The
association is part of the immutable assignment fingerprint; it does not by
itself prove native admission. This initial period
profile selects immediate capture. An associated Order cannot substitute an
authorization, incoming transfer, COD or split-payment policy.

The original period produces distinct capture and refund identities. A later
period cannot refund an earlier period's charge, and changing the charge terms
cannot reuse a committed provider key. These are business identities; retries,
native attempts and worker replacement do not select new ones.

`BillingPeriod::graceDeadline($startsAt)` fixes the example interval at ten
elapsed UTC days. Configure a different positive integer interval explicitly
before assignment. The cutoff is exclusive: confirmation exactly at the
deadline is late. Access during grace is an explicit policy option. This
example requires a separate decision for late-payment reactivation and never
automatically enables an expired period. Access ends at the fixed period end.
Payment-first never grants unpaid grace access. `BillingPeriodPolicy` preserves
the common `provider.payment` definition and its `received`, `ready`,
`collected` and `paid` factual meanings for both associations.

`ServicePeriodPayment` implements the service-only association through recorded
activities, the common Payment state machine, native retained obligations and
protected SQL commits. It creates neither Order nor Shipment. `BillingPeriodStore`
requires explicit trusted typed assignments, pins the original native admission
receipt atomically with the period row, and refuses foreign runs or changed
policy/money/generation. Repeated admission returns the original run even after
technical completion, rather than creating a new charge.

For a disposable service-billing application, load `bootstrap.php`, allow the
`provider-periods` namespace, and install `../business-state-machines/schema.php`
followed by `billing-schema.php`. Use a separate fresh provider file with the
timing capability below. Configure `BillingPeriodStore` with the native SQL
connection, authenticated principal, explicit `BillingPeriod` grant list and
that provider; call `BillingPeriodStore::configure($app, $store)` in both client
and worker bootstrap. Seed each fixed assignment once, then use
`$store->admit($period->subjectKey())`. A non-null Order assignment is refused
by this service-only adapter; use the genuine Order adapter below instead.

For an Order-per-period application, install the business, provider and billing
schemas and allow the existing `provider-machines` namespace. Construct each
period with its genuine `OrderTerms`, selecting the common IMMEDIATE funding
recipe and a separate physical `fulfillmentDeadline` later than its payment
deadline. Give `Authority` the original Order subject keys, their IMMEDIATE
recipes and the explicit `orderPeriods: [$period, ...]` list. Configure
`MachineStore` normally in both client and worker bootstrap. It automatically
assembles `OrderBillingPeriodStore` and pins the immutable period policy in
the existing subject authority, so a replacement cannot omit that policy and
still load the protected Order. Seed the genuine Order with
`$machineStore->seed($period->order)`, then obtain the period adapter from the
container and call `admit($period->subjectKey())`.

The Order adapter requires the provider's original effect-time capability and
its actual schema during bootstrap, before native admission or money dispatch.
`Journal::requireEffectTimeSupport()` checks that metadata without recording a
provider request or observing a payment. Existing journal operations and default
four-table installations retain their original behavior.

This admission atomically records the original period receipt and starts the
existing `FundingCheckout`; its actual `FundingPayment` and `FullShipment`
children retain the common routes, reservations and verified scope ownership.
The adapter uses that genuine Order's capture and refund descriptor directly.
The existing `BillingPeriod::paymentDescriptor()` service identity remains
unchanged and is not used to charge an associated Order. No second service
charge is created. Repeated
admission returns the original Order run rather than adopting a foreign run.

`OrderBillingPeriodStore::access()` projects service entitlement separately
from the physical Order. Grace access does not reserve stock or authorize
Shipment. Only the original authoritative on-time provider capture can admit
those forward effects; protected `paid` publication additionally gates paid
access. A charge first dispatched at or after the original payment cutoff is
refused. Inspection of an already uncertain charge still reconciles that
original provider outcome. An on-time commit acknowledged after the cutoff
keeps its original time; genuinely late money remains factual paid money but
cannot reactivate access or start fulfillment. Physical fulfillment of an
on-time paid Order retains its separate original budget after the payment
cutoff.

The Order adapter shares subscription/future-cancellation metadata with the
service-only adapter. `cancelFuture()` fences affected later periods without
refunding the paid current Order. `cancel()` addresses the original actual
Order's retained recovery, not a fabricated period scope. Cancellation before
genuine root initialization preserves the existing unresolved boundary until
that recorded owner initializes. These example adapters do not establish the
full customer matrix or installed-process/release qualification.

The original owner and Payment duties are registered before provider dispatch.
`payment-observed` is only a wake-up: recorded provider inspection determines
whether the same original charge confirmed. Independent provider commit time,
not acknowledgement time or a signal payload, determines whether payment was
on time. Live `access()` rechecks the fixed deadline, protected paid publication,
original receipt and cancellation even while a worker is stopped. At period end,
an unresolved payment remains unsettled; technical completion is not settlement.

`cancelFuture()` records an absolute subscription cutoff and blocks admission
of affected later periods. It leaves admitted current periods and their charges
alone. `cancel()` fences the selected original period and requests its retained
native refund. An uncertain provider outcome remains unresolved. Cancellation
before genuine owner initialization records the business fence but cannot
invent the missing root scope; it stays unresolved until the recorded owner
actually initializes. Recovery for an older period preserves the next period's
separate charge, native owner and access.

Run `vendor/bin/phpunit tests/Feature/V2/V2ServiceBillingPeriodTest.php tests/Feature/V2/V2OrderBillingPeriodTest.php tests/Feature/V2/V2OrderBillingPeriodLateTest.php`
for the native service-only and Order source scenarios, and
`vendor/bin/phpunit tests/Unit/V2/StateMachine/BillingPeriodTest.php tests/Unit/V2/StateMachine/BillingPeriodReceiptTest.php`
for contract and provider-receipt controls. These are synthetic source tests.
Worker loss during a period charge or refund, and its races with cancellation
and admission, are covered below. The rest of the race matrix, installed
recovery, upgrade/rollback and publication acceptance remain unfinished. This source increment does not complete PAY-06, SUB-01
through SUB-04 or the full matrix.

For period adapters, a fresh synthetic `Journal` can explicitly select
`captureEffectTimes: true` before `install()`. The optional capability stores
each original effect time atomically with the provider effect, before a lost
acknowledgement can occur. `timedLookup()` returns a typed receipt bound to the
complete original request. Retry, later lookup and admission closure preserve
that time. A later refund has its own timestamp and never changes the original
capture fact. The default four-table provider and existing observations remain
unchanged.

Unavailable timing support, a missing original timestamp and a foreign receipt
are refusals. They cannot become an unpaid/empty result, acquire a timestamp at
recovery or satisfy another subscription period. This capability does not
retroactively migrate old provider databases. The simulator's independent
provider clock is a business-fixture input; it is not installed elapsed-time
or SDK/Server timer qualification. The native service adapter consumes these receipts only through its recorded,
authorized host boundary described above.

#### Subscription worker loss

`V2ServiceBillingProcessLossTest` and `V2OrderBillingProcessLossTest` apply
TECH-01 to both period associations. A real worker process stops with `SIGKILL`
inside the native period operation, after the provider commits and before DW
records the outcome. A new process recovers the same obligation through the
production `TaskWatchdog`, using the same immutable period grants. Cuts:

- service period, payment-first: the charge committed;
- service period, ten-day grace: the charge committed on time, and the
  replacement worker starts only after the fixed payment deadline;
- service period: the refund committed after cancelling a paid period;
- genuine period Order, grace: the Order's capture committed on time, and the
  replacement starts only after the deadline.

The same controls cover PAY-06 races while the charge's worker is lost after the
provider committed:

- `cancel()` of the service period: recovery reconciles that original charge
  through the compensation admission fence and refunds it once;
- `cancel()` of the genuine period Order: the same capture is refunded once,
  and no stock is reserved;
- `cancelFuture()`: the paid current period keeps its charge and access, and
  the next period cannot be admitted;
- repeated admission and a duplicate `payment-observed` signal, with the next
  period admitted before recovery: re-admission returns the original run,
  and each period has exactly one charge of its own.

If the worker dies after DW admitted the service charge and before the provider
was called, recovery leaves the charge unresolved and the period run fails
without access. `cancel()` then settles it through the provider admission fence,
with no charge or refund.

Each effect commits once, and the period keeps its original native run,
obligation, deadline and provider commit time. While no worker is alive, live
access still applies the fixed deadline. Recovery of an on-time charge then
grants paid access, and its Order reserves stock without a second charge.
Recovery neither charges nor admits the next period. Replay performs no provider I/O.

These are source process-loss controls on synthetic providers. They need a
shared application database and POSIX signals, and skip otherwise. Installed
queue workers, host loss and real providers still need their own qualification.
