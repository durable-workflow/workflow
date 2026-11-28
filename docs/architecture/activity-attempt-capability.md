# Activity attempt capability for external effects

This proposal defines the embedded V2 contract in [Workflow #935](https://github.com/durable-workflow/workflow/issues/935). Review the issuance, renewal, and replay contract before changing the engine.

## Authority and scope

An activity can ask the engine for admission to a single external effect while it owns a live attempt. The authority comes from the committed worker claim, independently of the activity’s public workflow, run, execution, and attempt identifiers. Existing getters and metadata bindings continue to work. A binding constructed from matching durable rows has no effect-admission authority.

This is an in-process capability for participating application code. Code that can alter engine state, read arbitrary worker memory, or run the legitimate persisted activity entry point already has privileged access. An admission receipt carries no identity or authorization to an external service.

The first supported path is the ordinary queued `RunActivityTask` worker. Legacy claims, fake or directly constructed activities, local activities, and claims using Server workers report capability unavailable. The same applies to an activity allowed to run after its workflow closes. Its existing lifecycle can continue independently of this proposed API.

## Issuance and delivery

Use the existing `ActivityTaskClaimer` transaction. The engine generates 32 random bytes while admitting the new attempt and persists only their SHA-256 verifier on the new `activity_attempts` row. A rolled-back claim yields no usable authority. Keep verifier fields out of model serialization and public read surfaces.

The queued worker’s internal claim path keeps the raw proof private until the claim commits. It then binds a non-serializable context to the resolved activity instance for the lifetime of that execution. The raw proof stays outside the serializable job, durable records, history, payloads, snapshots, exception data, logs, telemetry, process arguments, and environment. Context debug output omits it. The public claim result, `ActivityTaskClaim` constructor, `RuntimeObjectFactory::activity()`, and `Activity::bindRuntime()` have no proof-returning or proof-attachment argument. The internal worker entry point resolves the persisted activity and invokes its normal handler. Callers cannot provide a forwarding callback to capture the context.

The activity-facing accessor supplies an opaque capability handle. The only proposed operation on the handle is `admit(string $effectKey)`. It does not expose proof bytes or accept selectors to switch authority. Activity execution releases the in-process context when the handler ends.

## Admission transaction

Admission runs on the authoritative task connection. Reuse the engine’s task, execution, run, and attempt lock order and protect the current-run check in the same transaction. Validate the namespace scope and immutable task, workflow instance, current run, execution, attempt ID and number, and lease owner. The task must be leased for this execution. The attempt and execution must be running and the run must be eligible to perform the effect. Reuse the canonical cancellation and deadline rules, including lease, heartbeat, activity, and run expiry. Check the persisted verifier with a constant-time comparison. Missing or mismatched identity, authority, state, or proof refuses admission.

The initial implementation requires an engine-owned root transaction for `admit()`. An application transaction already open on that connection refuses admission. A caller receives a grant only after the admission commits. No provider request or application callback runs under the engine locks. The provider may receive the request after the lease expires, so use provider-side idempotency or fencing when timing matters.

## Effect identity and recovery

The caller supplies a stable key for each logical effect in this activity execution. The key is an opaque string. Store its fixed-length digest so identity comparison is independent of database collation. Different keys let a single attempt perform multiple effects. Each grant is unique within its namespace, run, execution, and key digest. The durable record includes the issuing attempt and the identity of the admission receipt.

A fresh, valid attempt can receive one of two results.

- **Granted.** This transaction committed the first admission. The activity can proceed with the effect using its stable provider operation key.
- **Previously admitted.** The engine returns the existing receipt identity. A duplicate, including a call from a valid replacement attempt, receives no second grant. It can consult the application’s durable receipt or the provider’s operation-status API before deciding what happened.

A replacement attempt can admit a different effect with its own live claim. An expired or replaced attempt cannot retrieve a prior receipt through this API. Use the same effect key across retries of that logical effect. Applications that must deduplicate across workflow runs also need a business identity that they retain across those runs. Keep admission receipts for as long as the engine can retry the corresponding execution. Tie cleanup to the existing retention boundary for that execution.

An admission records permission at commit time. A process may die between that commit and the provider call, or after the provider acted and before the application recorded its receipt. Both cases lead to reconciliation of the same provider operation. The application should use a stable provider idempotency key and persist the outcome through its own receipt or compare-and-set mechanism. If the provider cannot resolve uncertainty or enforce idempotency, stop that effect for operator or application recovery. A heartbeat checkpoint and an engine grant do not commit an external business effect.

## Renewal and rollout

A successful heartbeat or maintenance renewal can extend the existing claim only while the exact, still-live attempt and owner remain authoritative under the same row locks. Admission always checks the current stored expiry. Renewal creates no proof and cannot revive a timed-out, cancelled, or displaced attempt. A replacement claim mints new proof bytes and leaves earlier unresolved effect records attached to their original execution and effect keys. Restart cannot recover raw proof from the database. It uses the normal retry and claim path.

Use an additive nullable verifier and an additive admission table. Unmigrated workers and attempts with a null verifier stay unqualified for this API. Existing activities run as before. Advertise the new capability only after the migration and worker path are in place. Do not apply a verifier retroactively to a pre-existing claim.

## Qualification

Use the recorded consumer counterfactual on #935 as the negative control for metadata-only binding. The implementation must exercise the effective admission, rather than substitute a check of the object’s getters.

| Boundary | Required result |
| --- | --- |
| Commit and delivery | A real queued activity receives authority after the claim commits. Rolled-back, constructed, cloned, deserialized, fake, and legacy contexts cannot admit an effect. |
| Identity and liveness | Refuse each changed namespace, instance/current run, run, task, execution, attempt, attempt number, owner, and expiry. Cover cancellation and business deadlines, including their races with admission. |
| Concurrent use | Concurrent claims leave one authority. Concurrent calls for the same key commit one grant. A different key can be granted in the same live attempt. |
| Renewal and restart | Same-owner renewal preserves a live claim. Refuse an old proof after replacement, owner change, or expiry. Kill a worker before and after admission commit and verify that a cold retry receives the correct grant or previous receipt without recovering raw proof. |
| External outcome | A provider-side fixture covers process loss before and after an effect and before application receipt storage. Recovery reconciles the same logical operation, while duplicate admission cannot authorize another one. |
| Rollout and redaction | Verify old rows and mixed workers, deliberate absence of the schema, root-transaction refusal, and omission of the raw proof from all serialization and diagnostics. |

Run these controls through the normal worker and activity API on SQLite, MySQL, and PostgreSQL. Repeat the real-claim, stale-claim, and restart cases from the installed published package before treating the API as supported.
