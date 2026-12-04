# Embedded activity leases

A lease records which attempt owns an activity. It is separate from the activity's
start-to-close, schedule-to-close and heartbeat timeouts, and from workflow run
and execution timeouts.

For committed activities on persistent storage, the runtime starts an independent
PHP metadata process before invoking the activity. The callback stays in its
original PHP process, with its Laravel services, captured state and connections.
The helper renews only that original attempt and stops when its owner exits.
It is joined before the callback outcome is recorded.

The helper uses the original database connection settings, including its TLS and
authentication configuration. Automatic maintenance needs `proc_open` and an
available PHP CLI executable. Laravel's existing Symfony executable finder locates the CLI binary
when the activity is invoked from another PHP SAPI. No activity arguments,
results or exception payloads are sent to the helper.

SQLite maintenance uses the database's current journal mode. Opening the helper
does not replay a journal-mode setting that the running application has changed.

If process creation or a PHP CLI binary is unavailable, the callback keeps its
original captured lease and deadline. Short activities retain their previous
behavior, but automatic renewal is unavailable and grants no additional time.

Runtime renewal records no heartbeat event and supplies no application progress.
Activities with a heartbeat timeout must still call `heartbeat()` with genuine
progress. Renewal cannot extend a recorded business deadline, revive an expired
grant, transfer the attempt to another worker, or authorize a late result.
Brief database contention retries only inside the last confirmed grant. Loss of
authority fences the outcome; it cannot interrupt arbitrary blocking PHP code or
undo an external side effect.

`DW_V2_ACTIVITY_TASK_LEASE_SECONDS` configures the ownership lease, with a default
of 300 seconds and valid values from 1 through 86400. Increasing it also increases
how long recovery may wait after an unannounced worker death. It is not an
activity execution timeout. Keep the usual worker, repair and timeout processing
running so expired attempts receive a durable recovery outcome.

In-memory databases, uncommitted outer transactions, mocked activities and a
frozen application test clock have no independently observable live grant. They
retain the captured lease without an independent helper. Use persistent storage
and a real clock when qualifying long-running queue workers. Custom database
connectors must be available to the fresh metadata process; application-specific
connector bootstraps are not qualified by the built-in driver tests.

Legacy activity jobs that start after their workflow has completed or failed
retain the original captured lease and outcome handling. They receive no new
renewal authority. An activity retained by the runtime's explicit abandon policy
can renew only within that policy's original recorded deadlines.

## Observe cancellation during a queued callback

Read the captured attempt between bounded units of work in a queued embedded
V2 activity. Return from the callback when `canContinue` becomes false, after any
application-local cleanup. The runtime decides which outcome can be recorded.

```php
use Workflow\V2\ActivityCancellationObservation;

public function handle(array $batches): void
{
    foreach ($batches as $batch) {
        if (! ActivityCancellationObservation::current($this)->canContinue) {
            return;
        }

        $this->processBatch($batch);
    }
}
```

`cancelRequested` records canonical cancellation of the current attempt.
`reason` distinguishes cancellation, loss of authority, and unavailable
observation. Direct and inline activities have unavailable observation. Keep
reporting application progress through the existing heartbeat API as needed.

## Activity effect admission

Embedded V2 applications can opt in to experimental effect admission after
running the activity effect migration. Set `DW_V2_ACTIVITY_EFFECT_CONSUMER` to
the application's stable consumer registration. The registration can contain
up to 128 ASCII letters, digits, periods, underscores, colons or hyphens.

The queued activity's `effectCapability()` returns a handle during its real
handler invocation. The handle's `admit($key, $intent)` method checks the
live claim in its own storage transaction and returns a committed decision.
An activity's identifier getters describe the attempt. Only the handle
provides effect-admission authority. The handle expires at the original
proof deadline even when heartbeat renewal extends the ordinary lease.

- `granted` returns the reservation and provider operation identity. Use that
  identity with the provider's idempotency or fencing mechanism.
- `reconcile` returns the original receipt. Check the same operation's
  outcome before deciding whether the provider can safely retry it.
- `recorded` returns the original receipt and the recorded outcome digest.
- `conflict` means the key was already reserved with a different intent.
- `unavailable` means the engine could not establish authority for admission.

Use the same effect key and typed intent across retries of the original
activity. Keys contain 1 to 256 bytes. For composite intents, use PHP lists
and explicit `AvroMapValue` maps. Use `AvroBinaryValue` for bytes.

The application's authenticated consumer can call
`ActivityEffectOutcomes::lookup($receipt)` and
`ActivityEffectOutcomes::acknowledge($receipt, $outcomeDigest)` after binding
its `ActivityEffectOutcomeAuthorizer`. The binding must authorize the exact
consumer and receipt scope. Acknowledgement accepts a lowercase SHA-256
outcome digest. An identical acknowledgement returns the recorded outcome,
and a divergent acknowledgement leaves the original outcome in place.

Canonical pruning retains unresolved receipts for reconciliation and
replaces resolved receipt details with a marker. A restored run can recover
an existing receipt from its original scope. Its imported workflow history
alone cannot establish that an absent receipt is safe to admit.

[Activity attempt capability contract](../architecture/activity-attempt-capability.md)
