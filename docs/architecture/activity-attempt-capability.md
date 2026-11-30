# Activity attempt capability for external effects

This proposal defines how embedded V2 activities can request admission to an external effect. Review the issuance, renewal, and replay contract before changing the engine.

## Authority and scope

An activity can ask the engine for admission to a single external effect while it owns a live attempt. The authority comes from the committed worker claim, independently of the activity’s public workflow, run, execution, and attempt identifiers. Existing getters and metadata bindings continue to work. A binding constructed from matching durable rows has no effect-admission authority.

This is an in-process capability for participating application code. Code that can alter engine state, read arbitrary worker memory, or run the legitimate persisted activity entry point already has privileged access. An admission receipt carries no identity or authorization to an external service.

The first supported path is the ordinary queued `RunActivityTask` worker. Legacy claims, fake or directly constructed activities, local activities, and claims using Server workers report capability unavailable. The same applies to an activity allowed to run after its workflow closes. Its existing lifecycle can continue independently of this proposed API.

## Issuance and delivery

Use the existing `ActivityTaskClaimer` transaction. The engine generates 32 random bytes while admitting the new attempt. It stores the domain-separated SHA-256 verifier as lowercase hex and the original lease expiry as a UTC epoch second rounded down on the attempt row. The verifier binds the namespace, instance, run, execution, physical task, attempt ID and number, owner, original expiry, and the embedded activity admission purpose. Frame variable-length inputs before hashing. A rolled-back claim yields no usable authority. Keep verifier fields out of model serialization and public read surfaces.

The queued worker’s internal claim path keeps the raw proof private until the claim commits. It then binds a non-serializable context to the resolved activity instance for the lifetime of that execution. The raw proof stays outside the serializable job, durable records, history, payloads, snapshots, exception data, logs, telemetry, process arguments, and environment. Context debug output omits it. The public claim result, `ActivityTaskClaim` constructor, `RuntimeObjectFactory::activity()`, and `Activity::bindRuntime()` have no proof-returning or proof-attachment argument. The internal worker entry point resolves the persisted activity and invokes its normal handler. Callers cannot provide a forwarding callback to capture the context.

Keep `ActivityTaskClaim::identity()` as metadata for the existing embedded lease subprocess. The subprocess can renew the ordinary lease. It receives no admission proof or verifier, including in its initial message and subsequent replies.

The activity-facing accessor supplies an opaque capability handle. Its admission operation takes a bounded effect key and canonical typed intent. It does not expose proof bytes or accept selectors to switch authority. Activity execution releases the in-process context when the handler ends.

Associate the context with the exact activity object in a worker-owned `WeakMap`. Keep proof state outside activity properties so cloning and default PHP serialization cannot copy it. Remove the mapping and invalidate escaped handles in the worker’s `finally` path. A handle must still resolve its live worker context on each admission. Refuse cloning and serialization of the handle and redact its debug representation.

## Admission transaction

Admission runs on the authoritative task connection. For an existing claim, acquire the attempt and execution through `ActivityRowLockOrder`, then the run and physical task, in the same order as heartbeat and outcome recording. Protect the current-run check in that root transaction and qualify it against run replacement. Validate the namespace scope and immutable task, workflow instance, current run, execution, attempt ID and number, and lease owner. The task must be leased for this execution. The attempt and execution must be running and the run must be eligible to perform the effect. Reuse the canonical cancellation and deadline rules, including lease, heartbeat, activity, and run expiry. Require the clock to be strictly before the original proof expiry as well as every current authority deadline. Check the persisted verifier with a constant-time comparison. Missing or mismatched identity, authority, state, or proof refuses admission.

The engine owns the root transaction for admission. Refuse ambient transactions at the framework and writer boundaries before any receipt access. V1 uses one repository-owned SQL store on the same physical writer and transaction as the claim checks, with an exact table and schema version. Refuse an alternate connection, read/write split, unsupported driver, or unavailable schema. The store returns an internal decision. Only after root commit succeeds may the engine return an actionable result. A rollback or transaction retry discards the pending decision. An uncertain commit exposes no actionable result, and a later valid attempt resolves the existing key. No provider request or application callback runs under the engine locks. The provider may receive the request after the lease expires, so use provider-side idempotency or fencing when timing matters.

## Effect identity and recovery

The caller supplies one opaque effect key of 1–256 bytes for each logical effect. A unique, lowercase SHA-256 digest covers a versioned and length-framed tuple of namespace, logical workflow instance, consumer registration, run, activity execution, embedded activity admission purpose, and effect key. Resolve the consumer registration from the engine's configured consumer binding. The activity-facing operation cannot supply an arbitrary consumer identifier or switch registrations. The activity execution is the stable logical task identity. `ActivityOutcomeRecorder` and `ActivityTimeoutEnforcer` can allocate a new physical task row for the same execution. Store the issuing physical task, attempt, owner, and proof expiry as audit fields and verify them at admission where applicable. Excluding the replaced physical task and attempt from the unique key keeps the first provider operation identity through retries. A new run has its own key scope and cannot reconcile or resume an earlier run's receipt through admission.

Fingerprint the typed intent separately. Reuse the type-tagged `CommandIntent::canonical()` format after validating a closed value set. Accept null, booleans, signed 64-bit integers, finite binary64 floats, valid UTF-8 strings, explicit binary values, lists, and explicit maps with UTF-8 keys. Preserve negative zero in the float encoding. Reject duplicate map keys, the command-specific `__dw_intent` key, unsupported types, more than 16 levels of nesting, more than 1,024 values, or more than 128 KiB of canonical input. Sort map keys by bytes and preserve list order and the bytes/string distinction. Store the digest and format version. A different digest for the same effect key is a conflict with zero receipt writes.

The v1 `activity_effect_admissions` table uses the 64-character scope digest as its primary key. It stores the namespace, instance, consumer registration, run and execution IDs, purpose, original physical task and attempt IDs, original owner and proof expiry, intent digest and format version, receipt ID, provider operation identity, state, and nullable outcome digest. Application keys, raw capability bytes, and provider responses stay out of this table. Use the owning model types for referenced IDs and fixed-size lowercase hex for digests. Require unique receipt IDs and provider operation identities. A valid attempt gets the following result after root commit.

| Stored state | Same effect key and intent |
| --- | --- |
| No prior admission in an eligible run | Commit the first reservation and return its receipt and stable provider operation identity. |
| Reserved or outcome uncertain | Return the original receipt for reconciliation. A recovered reservation carries no fresh permission to independently invoke the effect. |
| Outcome recorded | Return the original receipt and recorded outcome status. |
| Retained marker after detail retirement, invalid storage, or ineligible run | Refuse admission as unavailable. |

A fresh, valid attempt can admit another effect key in the same execution. Cancellation, replacement, and expiry never erase or reopen a committed receipt. Keep unresolved receipt details while reconciliation is possible. When canonical retention removes resolved detail, keep the key as an unavailable marker wherever the original scope could still be replayed or restored. Retire the marker only when that scope is irrevocably ineligible and the reconciliation period has ended. Detail loss cannot give a previously admitted effect a fresh grant.

An admission records permission at commit time. Process loss before the provider call or before acknowledgement leads to reconciliation of the same provider operation. Outcome acknowledgement belongs to the consumer’s existing authenticated receipt compare-and-set. Match the authenticated consumer registration and the stored namespace, instance, run, execution, receipt, provider operation identity, and intent digest before recording the outcome digest. The same authorization can record a truthful late outcome after claim expiry. An identical acknowledgement is idempotent. A divergent acknowledgement conflicts and preserves the original outcome. Acknowledgement cannot create an admission. [`V2ActivityEffectOutcomeContractTest`](../../tests/Feature/V2/V2ActivityEffectOutcomeContractTest.php) exercises the test-only registered consumer’s compare-and-set against a seeded committed receipt. A production consumer needs its exact existing authorization and receipt path reviewed separately. A provider that cannot resolve uncertainty or enforce idempotency requires application recovery for that effect.

### Retention qualification

[`WorkflowRunRetentionCleanup::pruneRun()`](../../src/V2/Support/WorkflowRunRetentionCleanup.php)
retains the terminal run and sets `details_pruned_at` after deleting engine
history in its transaction. Qualify the receipt hold and the transition to
an unavailable marker on the same writer as that boundary. A failed prune
keeps the prior committed receipt or marker available to its authorized reader.

| Starting state and action | Required result |
| --- | --- |
| A terminal run has a reserved or indeterminate receipt. Invoke canonical pruning after the attempt expires. | The run retains the receipt details and authenticated reconciliation still works. The expired attempt has no new admission authority. |
| An already resolved receipt reaches detail retirement while its original scope can still be restored. | The transaction retains an unavailable marker for the exact scope digest. Repeating the same key in that scope returns unavailable. |
| Canonical pruning has retired a run and its resolved receipt details. Retry the original key and then a different key against that run. | Both requests are unavailable. The retained run has `details_pruned_at`. A receipt marker can be removed only after the original scope is irrevocably ineligible and reconciliation has ended. |
| Restore the original scope from a retained export while its receipt detail is unavailable. | The original receipt binding or its unavailable marker carries forward. If neither can be established, admission for the restored scope remains unavailable. |
| Start a redrive successor or a new logical instance and submit the same key from its own valid claim. | The new run or instance has its own scope. Its admission cannot return the original scope's receipt. |

## Renewal and rollout

A heartbeat or maintenance renewal can extend normal activity execution. It leaves the original proof expiry fixed. V1 issues a proof through the queued claim path only, so a same-owner renewal may keep the activity running after that proof can no longer admit effects. An owner change, replacement, cancellation, or closed attempt invalidates the old verifier under the canonical locks and cannot restore it later. A replacement claim mints fresh proof bytes and leaves existing receipts attached to the original logical execution and effect keys. A restart uses the normal retry and claim path without recovering the original proof.

Use additive nullable `effect_capability_verifier` and `effect_capability_expires_at` attempt columns and the additive admission table. Unmigrated workers and attempts with either field null stay unqualified for this API. Existing activities run as before. Advertise the new capability only after the migration and worker path are in place. Do not apply a verifier retroactively to a pre-existing claim.

## Qualification

Exercise effect admission with a metadata-only binding in the negative control. It can supply valid identifiers through the activity getters. Admission still refuses it.

| Boundary | Required result |
| --- | --- |
| Commit and delivery | A real queued activity receives authority after the claim commits. Rolled-back, constructed, cloned, deserialized, fake, and legacy contexts cannot admit an effect. Reject an ambient writer transaction before receipt access. A forced rollback, failed commit, and retried root closure expose no pending grant. |
| Identity and liveness | Refuse each changed namespace, instance/current run, run, task, execution, attempt, attempt number, owner, and expiry. Cover cancellation and business deadlines, including their races with admission. |
| Concurrent use | Concurrent claims leave one authority. Concurrent calls for the same key commit one grant. A different key can be granted in the same live attempt. |
| Renewal and restart | Same-owner renewal preserves a live claim and leaves the proof expiry fixed. Check just before and at that expiry after the lease is renewed. Refuse an old proof after replacement or owner change. Kill a worker before and after admission commit and verify the result from a cold retry. |
| Receipt identity and retention | A retry with a different physical task and attempt recovers the same receipt and provider identity. A changed intent writes nothing. A different run has a separate key scope. A consumer cannot reconcile another registration's receipt. A retained marker and deliberate detail retirement both refuse a fresh grant. |
| Canonical encoding | Map order produces one digest. List reordering, bytes versus strings, booleans versus integers, integers versus floats, and positive versus negative zero produce different digests. Reject duplicate keys, invalid UTF-8, nonfinite floats, the reserved command key, and each exceeded bound before any receipt write. |
| External outcome | A provider-side fixture covers process loss before and after an effect and before application receipt storage. Recovery reconciles the same logical operation. An authenticated duplicate acknowledgement is idempotent, a divergent one leaves the original intact, and an unauthenticated one writes nothing. |
| Rollout and redaction | Verify old rows and mixed workers, deliberate absence of the schema, and omission of the raw proof from all serialization and diagnostics. |

Run these controls through the normal worker and activity API on SQLite, MySQL, and PostgreSQL. Repeat the real-claim, stale-claim, and restart cases from the installed published package before treating the API as supported.
