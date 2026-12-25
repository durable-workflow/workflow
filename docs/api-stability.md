# API Stability

This document describes the v2 public API stability contract of the
`durable-workflow/workflow` package.

The SDK neutrality manifest describes SDK ownership and conformance posture.
Go, PHP, Python, Rust, and TypeScript are first-party SDKs with published
conformance scenarios. The manifest lists the embedded Laravel engine in its
own entry.
[SDK Neutrality Contract](architecture/sdk-neutrality.md)

The [domain entity reference API](entity-references.md) is experimental. Its
adapter/resolver registrations apply only to top-level arguments of in-process
queued PHP activities. The optional `entity_reference_positions` in
an activity snapshot identifies arguments adapted to portable `{type,id,version}`
maps; absence preserves ordinary argument behavior. History recovery and export
retain this discriminator. It does not advertise a service-mode capability.

## Relationship to the platform compatibility authority

This document is the per-package stability contract for the PHP workflow
package. It is **downstream** of the platform-wide canonical compatibility
and release-authority page:

- <https://durable-workflow.com/docs/compatibility/>
- machine-readable mirror:
  <https://durable-workflow.com/compatibility-contract.json>, schema
  `durable-workflow.v2.surface-stability.contract`, version `11`.
- in-process source: `Workflow\V2\Support\SurfaceStabilityContract`, which
  loads the same bytes from `resources/compatibility-contract.json`. The
  native Server does not re-export the contract from `GET /api/cluster/info`.

The companion platform-wide normative protocol-spec catalog — *which*
surface has *which* machine-readable spec, *what format* the spec uses,
*who owns* it, and *where consumers resolve it* — is published at:

- <https://durable-workflow.com/docs/platform-protocol-specs/>
- machine-readable catalog:
  <https://durable-workflow.github.io/platform-protocol-specs.json>, schema
  `durable-workflow.v2.platform-protocol-specs.catalog`, version `24`.
- in-process source: `Workflow\V2\Support\PlatformProtocolSpecs`. The
  native Server does not re-export the catalog from `GET /api/cluster/info`.

The platform authority defines stability levels (`frozen`, `stable`,
`prerelease`, `experimental`), the patch/minor/major change rules, the
diagnostic-vs-guaranteed-field rule, and the surface family table that
covers the server API, worker protocol, CLI JSON, Waterline API, official
SDKs, and history-event wire formats. This
document adds workflow-package-specific detail under those rules; it must
not contradict the platform authority. When this document and the
platform authority disagree, the platform authority wins, and the
disagreement is a bug here.

Version 2 added the Rust SDK per-package authority and the worker-protocol
negotiation rule. Version 3 assigns the PHP SDK authority to the
framework-neutral `durable-workflow/sdk` package and keeps Workflow as the
embedded-engine authority. A worker request is compatible when it uses the
server's advertised major and a minor no greater than the advertised minor.
Missing, malformed, different-major, and future-minor headers fail closed.

The `history_event_wire_formats` platform surface family owns the frozen-event
tables below. The Laravel authoring and server-facing `Support\*` APIs are the
Workflow package's embedded-engine surface and follow this per-package
stability contract.

## Relationship to the platform conformance suite

This document declares *what* the per-package contract is. The platform
conformance suite — specified in
[`docs/architecture/platform-conformance-suite.md`](architecture/platform-conformance-suite.md)
and mirrored by `Workflow\V2\Support\PlatformConformanceSuite` — defines
*how* an implementation proves it follows the contract: the target
matrix, the fixture catalog, the pass / fail rules, and the release
gates. The PHP workflow package runs the embedded-engine replay and persistence
fixtures. Standalone control-plane and worker-protocol conformance is owned by
the `durable-workflow/sdk` and `durable-workflow/server` public-artifact
harnesses, not by this Laravel package.

## Relationship to the feature mapping contract

The v1 -> v2 feature parity and durable-home mapping is documented in
[`docs/workflow/plan.md`](workflow/plan.md). That document names the
feature-level home for activities, timers, signals, queries, updates,
child workflows, continue-as-new, schedules, search attributes, memo,
message streams, cross-namespace service calls, worker deployments,
sticky execution, embedded v2 history import, replay-debug tooling,
Waterline projections, and the explicit v2.0 support boundaries. This
stability document freezes the
public API and event payload rules those mapped features rely on.

## Schedule system-field visibility queries

`Workflow\V2\Support\ScheduleVisibilityQuery` supplies the schedule-only
equality/AND parser and a fresh namespace-bound Eloquent query. `parse($query)`
returns typed field/column/literal predicates. `query($namespace, $query)`
applies them to non-deleted schedules before callers count, order or paginate.
The namespace is a separate required argument and cannot be selected through
query text. Literal values remain SQL bindings. The planner resolves
`workflows.v2.schedule_model` and uses Core’s exact namespace identity predicate
on its configured table and connection, including case/space-folding databases.

The supported fields are `ScheduleId`, `Status`, `WorkflowType`, `TaskQueue`
and `Note`. Use quoted strings; status is `active` or `paused`. Single-quoted
strings support escaped quotes/backslashes; double-quoted strings use JSON
escaping. Whitespace-delimited `AND` is case-insensitive outside strings.
Queries are limited to 2048 UTF-8 characters after native-compatible request
edge normalization (Unicode whitespace, BOM, zero-width space and left-to-right
mark). Characters inside quoted literals are preserved. Unsupported fields/operators,
invalid types, malformed strings and unavailable attribute queries throw
`ScheduleVisibilityQueryException` with a typed `reason`. They never become
unfiltered or fabricated empty results.

This helper does not implement workflow-run DQL, registered attribute queries,
list counters or a continuation-token protocol. Embedded callers retain their
existing pagination; a Server schedule cursor has its own namespace/filter
identity contract. Portable system-field vectors live under
`tests/Fixtures/ScheduleVisibilityQuery/`. Consumers must check that the helper
is present in their actual installed package before enabling query controls.

## Scope

The workflow package is consumed by three distinct audiences:

1. **Workflow authors** — application code that defines workflows and
   activities.
2. **Host integrators** — applications that embed the queue runner, service
   provider, and background sweeps (the "embedded" deployment mode).
3. **External components** — most notably the standalone `workflow-server`
   HTTP service, the `cli`, and managed `cloud` control plane. These call
   into the workflow package as a library but do not author workflows.

The semver guarantee below covers all three surfaces. Breaking changes to
anything marked `@api` require a major version bump, except surfaces explicitly
marked `@experimental` as described below.

## Compensation scopes

From the release that first ships this promotion (after 2.32.0; see the CHANGELOG)
exactly the members below are stable `@api` and follow the semver guarantee in this
document.
`tests/Unit/V2/Compensation/CompensationPublicSurfaceTest.php` pins their signatures.
Nothing else in the `Workflow\V2\Compensation` namespace is stable.

**Authoring**

- `DurableScope`: `__construct(Workflow $workflow, ScopeIdentity $identity, string $principal)`,
  `execute(Obligation, ?ActivityOptions = null): array`, `register(Obligation): RegisteredObligation`,
  `participate(string $key, ScopeIdentity $child): void`, `verifyCompensation(): array`.
  `verifyCompensation()` returns `['scopeId' => string, 'status' => 'verified']`. It does not return
  while any obligation is unresolved; its recorded activity fails instead.
- `RegisteredObligation`: `execute(?ActivityOptions = null): array`, `compensate(?ActivityOptions = null): void`.
- `Definition\Obligation`: `__construct(string $key, string $handlerType, string $handlerVersion, array $input)`
  and its four readonly properties.
- `Definition\ScopeIdentity`: `__construct(string $application, ?string $namespace, string $key, string $generation)`,
  its four readonly properties, `id()`, and `toArray()`/`fromArray()`, its public portable version-1 form.

**Handler contract**

- `Execution\ScopedOperation`: `assertInput(array)`, `execute(OperationContext): ForwardResult`,
  `compensate(OperationContext): Resolution`.
- `Execution\OperationContext`: readonly properties `scope`, `obligation`, `operationId`, `originalRunId`,
  `activityId`, `attemptId`, `reconcileBeforeForward`, `forwardActivityId`, `forwardAttemptId` and
  `forwardOutcomeUnconfirmed`.
- `Execution\ForwardResult`: `observed(array $value, array $evidence)`, `unknown(string $reason)`,
  `rejected(string $reason, array $evidence = [])`; constants `OBSERVED`, `UNKNOWN`, `REJECTED`; readonly
  properties `outcome`, `observed`, `value`, `evidence`, `reason`.
- `Execution\Resolution`: `verified(array $evidence)`, `unknown(string $reason)`,
  `failed(string $reason, array $evidence = [])`; constants `VERIFIED`, `UNKNOWN`, `FAILED`; readonly
  properties `outcome`, `verified`, `reason`, `evidence`. A second boolean argument to `verified()`, the
  `forwardSettled` flag of earlier releases, is deprecated: `true` is ignored with an `E_USER_DEPRECATED`
  notice, and `false` returns `unknown('late-forward-possible')`.
- `Execution\HandlerContractViolation`, thrown by the `ForwardResult` and `Resolution` factories for an
  invalid reason, evidence or value. When a handler throws it, or an observed value exceeds the forward
  value limit, the outcome is recorded as unknown and the activity fails with non-retryable
  `scope_handler_contract_violation` followed by its message. It is never reported as an unknown
  provider outcome.
- `Execution\HandlerRegistry`: `__construct(array $handlers = [])` as `[type => [version => ScopedOperation]]`,
  and `RESERVED_PREFIX` (`dw.`).

**Host**

- `Security\ScopeAuthorization::assertAllowed(ScopeIdentity, string $principal, string $operation): string`.
  It is called with `register`, `forward`, `compensate`, `participate`, `request`, `release` and
  `inspect`. Implementations must refuse unknown operation names.
- `Security\ScopeAuthorizationRefused`: the only exception that means a permanent refusal. Any other
  exception from `assertAllowed()` is transient and retried, and automatic recovery stays on.
- `Recovery\ScopeRecovery`: `request()` and `describe()`. Resolve it from the container
  (`app(ScopeRecovery::class)`). Their exact result keys and value sets are documented on the methods
  and use the `ScopeStatus`, `RecoveryRoute`, `NextAction`, `AutomaticRecovery` and `ObligationStatus`
  enums. Unlike `Workflow\V2\Enums`, these five enums may gain cases in a minor release. Callers must
  handle values they do not recognize with a default branch (for example `tryFrom()` returning null, or a
  `default` arm in `match`). Existing cases and their values do not change.
- `Recovery\ScopeRetention::release(ScopeIdentity, string $principal): void`, resolved from the container.
- `Support\ActivityOptions` and `StartOptions` as used in these signatures. Their constructors,
  readonly properties and `with*()` methods are `@api`.

**Identifiers and limits**

- `application`, `key`, `generation`, obligation `key` and `handlerVersion`: 1 to 128 characters from
  `A-Z a-z 0-9 . _ : / -`, starting with a letter or digit. `namespace` is a native namespace, or null
  for the default namespace; null is never replaced by an alias.
- `handlerType`: 1 to 128 characters from `a-z 0-9 . _ -`, starting with a lowercase letter. Types
  starting with `dw.` are reserved for the engine: workflows that record the
  `dw.compensation.registration-checks` patch cannot register them. A `HandlerRegistry` may still map a
  `dw.` type an earlier history registered, so those obligations stay compensable.
- Obligation `input`: at most 15,360 bytes as JSON, 500 values and depth 7.
- Forward result `value`: at most 11,264 bytes, 400 values and depth 7. The limit applies to workflows
  that record the `dw.compensation.registration-checks` patch; runs recorded before it keep the envelope
  limit.
- Evidence: at most 32 references of at most 128 bytes per outcome.
- Envelope overhead is reserved above these limits, so they never shrink.
- 256 obligations per scope, including at most 16 child participants and one nesting level.
- 128 requests per scope. Host requests and engine requests share this budget: a parent issues one child
  request per run that compensates it, and automatic recovery reuses the primary request.

**Recorded identities, replay and storage**

Recorded compensation histories replay on every later 2.x release, and new behavior
arrives only behind a new recorded marker. Ledger migrations only add. A schema
rollback refuses while the ledger holds any scope, released tombstones are permanent,
and nothing expires automatically. These recorded identities are covered:

- The `dw.compensation.*.v1` activity types and the `dw.compensation.recovery.v1` workflow type.
- The `dw.compensation.scope-activities` and `dw.compensation.recovery-activities` version markers.
- The `dw.compensation.recovery-lease-repair-retry` and `dw.compensation.registration-checks` patch markers.
- Version-1 envelopes, and version-2 envelopes for `rejected` and `failed` outcomes.
- `ScopeIdentity::id()` is the lowercase hex SHA-256 of the canonical JSON of `toArray()`. The canonical
  recovery workflow instance is `dw-compensation-` followed by that ID.

These remain `@experimental` and may change in a minor release:

- `DurableScope::reserveChild()`, which depends on the experimental `StateMachine\Binding` types;
- original root admission (`Admission\*`);
- parallel compensation and deeper nesting.

Members marked `@internal`, including the `ScopeRecovery` and `ScopeRetention` constructors,
`Obligation::fromStored()`, `HandlerRegistry::resolve()`, `ScopeIdentity::recoveryInstanceId()`,
`ForwardResult::assertValueWithinLimits()` and the ledger envelope codecs (`fromArray()`/`toArray()` on
`ForwardResult`, `Resolution` and `Obligation`), are implementation details. See
[durable compensation scopes](compensation-scopes.md). Existing run-local Saga and its stability contract
are unchanged.

## State machines

The business state-machine API is **experimental**. It is not covered by the
semver guarantee in this document. Every public class, interface and enum in
`Workflow\V2\StateMachine` is marked `@experimental`, and so are native child
start (`Workflow::startChild()`, the `Workflow\V2\startChild()` function and the
`StartedChildWorkflow` receipt) and `DurableScope::reserveChild()`. These may
change incompatibly in a minor release. A patch release does not change them
incompatibly. That is stricter than the platform `experimental` level, which
allows a change in any release, so it does not contradict the platform
authority. Release notes call out every change.

They first shipped in these steps:

- **2.23.0:** the transition contract (`Transition\*`, `Execution\ExecutionReceipt`,
  `ExecutionReference`, `TransitionResult`, `TransitionStatus`, `TransitionRuntime`,
  `ActivityTransitionRuntime`), `Persistence\CommitResult`, `Rules\Decision`,
  `Rules\Verdict`, `Definition\PolicyProfile`, `Definition\TransitionDefinition`
  and `TransitionRunner`.
- **2.29.0:** shared machine definitions (`MachineDefinition`, `MachineState`,
  `ChildSlot`), conditions and registered rules (`ConditionDefinition`,
  `RuleReference`, `Rules\ConditionRule`, `RuleRegistry`, `RecordedFacts`,
  `RuleEvaluation`, `ConditionEvaluation`, `MachineAssessment`), budgets
  (`DefinitionLimits`, `ExecutionLimits`, `Execution\ResourceLimitExceeded`),
  child bindings (`Binding\*`) and native child start.
- **2.41.0:** the child binding catalog (`Definition\MachineCatalog`,
  `Definition\InvalidMachineCatalog`), the `child_depth` dimension of
  `Execution\ResourceLimitExceeded`, transition diagnostics
  (`Execution\TransitionStage`, `TransitionResult::explain()` and its
  `stage`, `snapshotId` and `phase` properties) and
  `Inspection\MachineInspection`.

Members marked `@internal`, such as `Execution\ExecutionBudget`, are
implementation details. Recorded histories of state-machine runs replay under
the general replay contract. The API defines no migration of an in-flight
execution to a new definition, profile, rule or handler version. It also defines
no recursive or shared child machines. See
[business state machines](business-state-machines.md).

## Durable signal-external

Durable signal-external lets embedded workflow code signal another workflow in
its namespace. It is **experimental**: the
`Workflow\V2\signalExternalWorkflow()` function, the
`Workflow::signalExternalWorkflow()` facade method,
`ChildWorkflowHandle::signalDurably()`, `ExternalSignalResult`,
`Enums\ExternalSignalOutcome`, `Exceptions\InvalidExternalSignalException` and
`Exceptions\ExternalSignalRefusedException` are marked `@experimental` and may
change incompatibly in a minor release, never in a patch release. They are not
part of the stable facade list above.

They are experimental, not stable, because the embedded surface is new while
the contract it implements is not. The command, its history events, the
`workflow-signal:` key and its outcomes follow the shipped Server 3.15.0
contract (`docs/contracts/signal-external-workflow.md` in the server
repository) and the published PHP, Python and Rust SDKs. The PHP authoring
names and result type first shipped in Workflow 2.35.0.

Only embedded workers deliver. The worker-protocol runner
(`WorkflowFiberRunner`, used by external PHP workers) replays recorded
outcomes, but it refuses a new command, and a request still waiting for its
outcome, with `UnsupportedWorkflowYieldException`, so a mixed fleet fails that
workflow task visibly instead of waiting on a delivery it cannot make. Embedded
does not advertise `signal_external_workflow`.

Delivery is an outbox, as on the Server and in Temporal:

- The sending workflow task records `ExternalSignalRequested` and commits. It
  locks only the sender's rows, and workflow code waits for the outcome as it
  waits for an activity result.
- After that commit, delivery admits an ordinary signal on the target in the
  target's own transaction, keyed `workflow-signal:<sender run id>:<sequence>`
  and attributed to the sender through `CommandContext::workflow()`. It then
  locks the sender's run on its own, appends exactly one
  `ExternalSignalDelivered` or `ExternalSignalFailed` at the request's
  sequence, and gives the sender a workflow task. A repeated delivery returns
  the target's retained receipt (`retained: true`) instead of signalling
  twice.
- While a request is pending, the sender keeps one delayed workflow task that
  replays to the request and delivers it again, so a process that dies
  between the sender's commit and the delivery is recovered by the ordinary
  task repair. The same row carries every re-attempt; its delay doubles per
  failed attempt, up to a minute.
- A deadlock, lock wait timeout or lost connection is transient: it is
  retried without limit and never fails the sender. Any other delivery error
  counts toward `workflows.v2.external_signal.max_delivery_failures`
  (`DW_V2_EXTERNAL_SIGNAL_MAX_DELIVERY_FAILURES`, default 10). At that limit
  the request is recorded as `ExternalSignalFailed` with outcome `rejected`
  and the embedded-only reason `delivery_failed`, and the sender resumes.
- While delivery waits or retries, the run summary reports `wait_kind:
  external_signal` with liveness `waiting_for_external_signal_delivery`, or
  `external_signal_delivery_retrying` with the attempt count, the last error
  and the next attempt time.
- A sender that is terminated or cancelled while its request is pending gains
  no outcome event; its history ends with the request, like an activity
  scheduled before termination. A delivery already admitting the signal at
  that moment can still reach the target, as an HTTP signal sent at that
  moment can: delivery to the target is at least once in that race.
- While a run cleans up after a cancellation request, the command throws
  `ExternalSignalRefusedException` (`cancellation_cleanup_command_not_available`)
  in workflow code and records nothing, as the Server refuses every command
  but activities, timers and side effects then.

The history events are frozen like every other event (see the table below):
once a run records them, every later release of this package must replay them,
which is the promise of the embedded engine, not of the Server and the SDKs. The command
takes one workflow sequence. Replay, query replay and cold replay read the
recorded outcome and never send again; a request without an outcome waits. A
changed target, run, signal name or arguments at a recorded sequence, or
malformed resolution history, is a `HistoryEventShapeMismatchException`. A
failed outcome (`target_not_found`, `target_closed` or `rejected`, with the
Server's reasons) is a returned value, not an exception.

Callers cannot use the `workflow-signal:` request-id prefix for a signal or
signal-with-start. Embedded calls throw `InvalidCommandRequestIdException` with
`reason()` `request_id_reserved`. Control-plane signals and embedded signal
webhooks return the Server's 422 body: `reason: "request_id_reserved"`,
`outcome: "rejected_request_id_reserved"`, `accepted: false` and its message.
Nothing is read or written for the refused request.

## What is covered

A class, interface, method, constant, or property is part of the public API
surface if **any** of the following is true:

- The class/interface is in `Workflow\V2\Contracts` and is not marked
  `@internal`.
- The class has an `@api` annotation in its docblock.
- The class is in `Workflow\V2\Enums` (all enum cases are stable).
- The class is in `Workflow\V2\Models` and is documented as a persisted
  Eloquent model (schema changes go through migrations, not code rename).
- The method or constant is marked `@api` individually.

Everything else — including most helpers under `Workflow\V2\Support\*` that
are not explicitly marked — is internal and may change in a minor release.

## Server-facing `Support\*` stability list

The following classes carry an `@api` annotation because the standalone
`workflow-server` uses them directly rather than through a contract. They
are covered by the semver guarantee until their server-facing method surface
is either promoted to a `Contracts\*` interface or removed:

- `Workflow\V2\Support\ActivityTimeoutEnforcer`
- `Workflow\V2\Support\BundleIntegrityVerifier`
- `Workflow\V2\Support\CompiledWorkflowDefinition`
- `Workflow\V2\Support\ConfiguredV2Models`
- `Workflow\V2\Support\EmbeddedV2HistoryImport`
- `Workflow\V2\Support\EmbeddedV2ImportContract`
- `Workflow\V2\Support\HistoryPayloadCompression`
- `Workflow\V2\Support\NamespaceIdentity`
- `Workflow\V2\Support\OperatorQueueVisibility`
- `Workflow\V2\Support\PayloadEnvelopeResolver`
- `Workflow\V2\Support\PlatformProtocolSpecs`
- `Workflow\V2\Support\ReplayDiff`
- `Workflow\V2\Support\ReplaySimulation`
- `Workflow\V2\Support\ReplayState`
- `Workflow\V2\Support\ReplayVerification`
- `Workflow\V2\Support\ScheduleManager`
- `Workflow\V2\Support\ScheduleStartResult`
- `Workflow\V2\Support\ServerlessWorkflowCompiler`
- `Workflow\V2\Support\ServiceExecutionContract`
- `Workflow\V2\Support\StandaloneActivityStartService`
- `Workflow\V2\Support\StructuralLimits`
- `Workflow\V2\Support\SurfaceStabilityContract`
- `Workflow\V2\Support\TaskQueuePriorityFairnessContract`
- `Workflow\V2\Support\TaskRepairCandidates`
- `Workflow\V2\Support\TaskRepairPolicy`
- `Workflow\V2\Support\WorkerCompatibilityFleet`
- `Workflow\V2\Support\WorkerHeartbeatTelemetry`
- `Workflow\V2\Support\WorkerHistoryPayloadContract`
- `Workflow\V2\Support\WorkerProtocolVersion`
- `Workflow\V2\Support\WorkflowCommandNormalizer`
- `Workflow\V2\Support\WorkflowDefinitionVersionSelector`
- `Workflow\V2\Support\WorkflowReplayer`
- `Workflow\V2\Support\WorkflowRunRetentionCleanup`
- `Workflow\V2\Support\WorkflowTaskLease`
- `Workflow\V2\Support\WorkflowTaskOwnership`
- `Workflow\V2\TaskWatchdog`

For these classes the semver guarantee is:

- The class name, namespace, and `final` / non-`final` disposition are
  stable.
- Public constructor and public static/instance method signatures
  (parameter names, types, return types, thrown exception types) are
  stable.
- Public constants (name, value, type) are stable.
- Public readonly properties on value objects are stable.

Additive changes — new public methods, new optional parameters with
defaults, new constants — are minor-version changes and do not require a
major bump.

### Retained-run pruning state

The persisted `Workflow\V2\Models\WorkflowRun` read surface exposes nullable
`details_pruned_at`. `WorkflowRunRetentionCleanup::pruneRun()` sets it in the
same storage transaction that deletes run details and preserves the terminal
run and instance. A non-null value means that cleanup committed. A repeated
successful call preserves the original timestamp. Rejected or rolled-back
cleanup leaves it null.

Null does not prove that detail is retained. A run may genuinely have no
history or failure rows, and runs pruned before this field was introduced are
not backfilled from empty tables. Hosts with older prunes need their own
authoritative marker for those records. Consumers should use this field to
label retained-detail state while preserving the run's original terminal
status; they must not treat retained row counts as lifetime counts.

Run-summary drift and missing-summary age exclude runs with a non-null
`details_pruned_at`; the retained run still contributes to the total run count.
`workflow:v2:rebuild-projections` skips these runs in every mode, including
explicit run or instance selection, so maintenance does not recreate their
deleted projections. An unmarked legacy run is still checked for missing
summaries: empty detail tables alone do not establish intentional pruning.
Confirm older cleanup from an authoritative retention record before choosing
remediation. Do not use a projection rebuild to recover deleted history; restore
an appropriate backup if that history is required.

`HistoryExport::forRun()` reads the same marker. Every bundle's `workflow`
object carries `details_state` (`retained` or `pruned`) and
`details_pruned_at` (the marker as a UTC timestamp, or null). For a pruned run
the bundle sets `history_complete` to `false` even though the run is terminal,
keeps the run's terminal `status`, and has an empty `history_events` list.
Pruning does not change the run's history sequence or progress time, so a
pruned run's `dedupe_key` appends `:details-pruned:{details_pruned_at}` to the
key its full export used; a post-prune export never shares a dedupe key or
checksum with the export taken before cleanup. A run that was never pruned
keeps its existing key and `history_complete` value. These fields are additive:
readers that ignore unknown keys are unaffected.

`BundleIntegrityVerifier` reports a pruned bundle as a `history.details_pruned`
error, so `workflow:v2:replay-verify` fails it without attempting replay.
History import rejects it as `workflow.terminal_history_incomplete`, because a
terminal run import requires `history_complete: true`. An export taken before
this change marked a pruned run complete and carried no marker; it cannot be
told apart from the bundle alone, so compare it with an export recorded before
cleanup.

The package migration adds the nullable column to `workflow_runs`. Hosts that
replace the configured run model's table must add the same column in their
own migration before invoking retention cleanup. The run and its configured
detail models must use the same workflow storage connection for the deletion
and marker to be atomic.

### Offline replay of portable history

`WorkflowReplayer::replayPortableExport($json, $workflowClass, $signingKey)`
replays complete, unredacted revision-1 portable exports with inline Avro
arguments. Pass the original JSON and choose the workflow class from your
installed application. Supply the transfer's signing key for a signed
export. When you supply a key, the export must carry a valid HMAC.

An activity failure exposes its recorded cause list in
`RestoredWorkflowException::failurePayload()['causes']` when the list is
present. The list preserves the order and text of the portable `type` and
`message` pairs. The top-level `non_retryable` field retains the recorded
retry decision.

This entry point is for untracked histories. It rejects tracked histories
before running workflow code because they require turn-aware replay.

### Replay of a failed run

A run that failed because workflow code threw replays to that exception.
`ReplayDiff` compares it with the run's recorded `WorkflowFailed` failure. When
the exception class and message match, the report is `status: replayed` and
`reason: none`. `replay.recorded_failure` names the class and message, and
`replay.sequence` is null because the workflow ended by throwing.
`workflow:v2:replay-verify` then reports `ok`. Only the class is compared when
the bundle's `redaction.applied` is true, because a redactor may rewrite the
recorded message.

Any other exception is still `status: failed` and `reason: replay_error`. When
the run recorded a failure, `error.recorded_failure` names it so the report
shows both exceptions. A run whose history did not fail reports the exception
as before. These fields are additive, and the replay-diff reason set is
unchanged.

### Locate an authored replay mismatch

When a suspended workflow call disagrees with history, the replay verifier
reports its function or method, source filename, and exact line. Inspect this
location alongside the workflow sequence and the recorded event types.

```bash
php artisan workflow:v2:replay-verify history.json --json \
  | jq '.replay_diff.divergence.workflow_source // empty'
```

For example, `ApproveOrder::reserve (ApproveOrder.php:42)` identifies the
authored operation to inspect. A replay-blocked embedded task carries the
same location in its failure message. Reports expose the filename without
its directory. The location is optional and appears when a suspended authored
call can be identified.

### Workflow command grammar ownership

`Workflow\V2\Support\WorkflowCommandNormalizer` is the single source of
truth for worker completion commands. HTTP hosts that validate commands
before resolving task ownership use `parallelMetadataValidationRules()` to
retain the transport fields and `preflightParallelMetadata()` to validate and
canonicalize their semantics. Hosts must not maintain their own parallel field
list, command-kind map, generated identity prefixes, path rules, or structural
size checks; compatible grammar evolution belongs in the Workflow package and
is consumed through those methods.

### Durable service-operation scheduling

Worker protocol `1.21` adds the `ServiceOperationScheduled` history event for a
workflow-authored service call whose effect will run after the completion
transaction commits. Its payload uses the same service-call identity, address,
codec and result-surface fields as `ServiceCallStarted`, plus the required
boolean `workflow_resume_on_admission`. A `false` value is durable evidence that
the workflow remains blocked for a terminal service-call event even though the
scheduler's internal handler wait is `accepted`.

Hosts must not synthesize `ServiceCallStarted` before a handler attempt is
claimed. They must version-gate the new scheduled-event behavior at
`WorkerProtocolVersion::DURABLE_SERVICE_OPERATION_SCHEDULER_MINIMUM_PROTOCOL_VERSION`
and keep workers below that floor away from histories that require the event.
The original `start_service_operation` command remains available from its 1.13
floor; the scheduled execution semantics require 1.21.

The stable two-argument `WorkflowTaskBridge::complete()` method remains
unchanged. External hosts that offer workflow-task completion must require an
authenticated, supported worker protocol and use the optional
`LeaseAwareWorkflowTaskBridge::completeForLease()` role. This role extends
`ProtocolAwareWorkflowTaskBridge` and requires the non-empty lease owner from
the successful claim, which the bridge compares while holding the task row
lock. External failure and heartbeat paths use the same role. Hosts must check
that the configured bridge implements it before advertising remote settlement
support. Missing lease ownership, malformed, noncanonical, different-major,
and future-minor versions fail closed. Supported protocols below 1.21 retain
the pre-1.21 inline service-operation path and therefore cannot create
`ServiceOperationScheduled`. The built-in `WorkflowExecutor` runs at the
package's current protocol and supplies scheduler authority explicitly.

Terminal service-call result envelopes remain intact in workflow history so
inline results replay through the same Avro payload contract as scheduled results.

Caller workflow identity on a direct `ServiceControlPlane::execute()` request
does not activate the workflow-task scheduler. In particular, an idempotency
transaction plus `caller_workflow_run_id` must continue to honor the requested
HTTP wait surface: `wait_for=completed` returns the terminal result or typed
failure. Scheduling requires private evidence supplied by the version-gated
workflow-task completion path.

`WorkflowServiceCallDispatch` is a documented persisted model. Its table and
state/attempt/claim/revision/repair fields are additive schema and observability
surface. `ServiceCallScheduler`, `ServiceCallAttemptClaim`, and the
`RunServiceCall` job are internal execution helpers: their PHP method and
constructor signatures are not covered by the public semver guarantee. The
machine-readable durable-record and scheduling rules are published by
`ServiceExecutionContract`.

## Activity attempt authority

An activity task's authority ends at its current lease expiry or an applicable
execution deadline. New completion, failure and heartbeat renewal recheck these
bounds under the runtime's mutation locks. Matching identifiers and an
unreclaimed row do not grant extra time. Outcome preparation does not extend
authority, so the runtime checks again after preparing its payload.

Embedded PHP and the activity-task bridge refuse heartbeat progress and renewal
after an execution deadline. An attached task lease cannot be revived after its
expiry. A heartbeat accepted while authority is live can renew the lease and
heartbeat deadline. Timeout enforcement rechecks the latest durable state under
locks, so a stale scanner candidate cannot undo that valid renewal. Timeout and
repair remain responsible for recovering work after refused late outcomes.

## Embedded activity cancellation observation

`Workflow\V2\ActivityCancellationObservation::current($this)` gives a running
queued embedded activity an immutable, read-only observation of its original
attempt. It exposes `cancelRequested`, `canContinue`, and `reason`.

The reason is `null` while the attempt can continue, `cancelled` after canonical
cancellation, `lease_lost` after the attempt loses authority, and `unavailable`
outside a running queued callback, including direct and inline activity calls.
An otherwise active attempt remains eligible while its cancellation request is
pending. Keep using `heartbeat()` to report progress and renew the application
heartbeat within its existing limits.

## Embedded activity heartbeat checkpoints

A queued embedded V2 activity can call `$this->heartbeatCheckpoint($details)`
with a JSON-compatible PHP array. A successful return acknowledges a durable
write tied to the original activity execution. The same call renews the
application heartbeat within the existing lease and deadline limits. Ordinary
`heartbeat()` calls still report operator progress independently.

`$this->lastHeartbeatCheckpoint()` gives the attempt's immutable received
snapshot. It returns `null` on a supported claim without a prior checkpoint.
`ActivityHeartbeatResumeUnavailable` distinguishes activity contexts without
the contract. `heartbeatResumeVersion()` returns version 1 for supported
claims and `null` otherwise. Version 1 supplies the original acknowledgement
time and typed details. The version identifies the contract.

Checkpoint writes require the current attempt and a workflow storage
transaction that can commit before the method returns. An expired or replaced
attempt cannot write a checkpoint. If a process stops during the call, the
replacement reads whichever checkpoint storage committed before the stop.
The snapshot held by the running attempt stays fixed. The package migration
adds the durable field to the activity execution, so existing executions
start with empty checkpoint state.

A heartbeat acknowledgement does not commit an external effect atomically.
Use stable provider idempotency keys and reconcile external outcomes before
repeating work.

## Cooperative workflow-task bridge

`Workflow\V2\Contracts\CooperativeWorkflowTaskBridge` extends
`WorkflowTaskBridge` with `deliverCancellation()`. Adapters check whether their
bound bridge implements this optional interface before using it. Existing
`WorkflowTaskBridge` implementations do not acquire a new required method.

Delivery names the original cancellation request, an eligible authored call
sequence and its kind. It requires an active workflow-task lease and preserves
that lease for cleanup. Repeated delivery returns the same persisted marker.
Changing the request, kind, sequence or operation range is refused. Results
recorded before the request replay normally. Cleanup completion, failure or
continue-as-new ends the run with the original cancellation outcome.

The engine adds optional range fields to `CooperativeCancellationDelivered`.
`sequence_span` defaults to one and reserves
the interrupted parallel call's durable positions. A selection handle uses
`operation_sequence` and `operation_sequence_span` to identify its previously
opened operation. The operation span defaults to one. These fields do not
change existing scalar markers.

The interface is an engine integration surface. The existing worker protocol
does not expose its delivery operation. Service adapters must also provide
request admission, observation, worker capability checks, compatible replay
and a versioned wire specification before advertising cooperative cancellation
to service workers.

## Prepared local activity bridge

The candidate protocol 1.20 `PreparedLocalActivityTaskBridge` is a separate
optional role for local preparation, prefix checkpointing, outcome, recovery,
supervisor control, application heartbeat and joined-stop persistence. Check
the actual bound bridge before advertising it. Ordinary and cooperative-only
bridges retain their existing interfaces, and protocol 1.19 keeps its published
local execution path. The role is not yet a published capability contract.

Prepared cleanup requires canonical request and delivery identities and a
later authored sequence. Its immutable root budget comes from recorded
cancellation history. Supervisor renewal changes both leases without an
application heartbeat. Application heartbeat records progress and updates
only its heartbeat timeout. Neither can move the original total or cleanup
deadline, revive expired authority or establish physical callback stop.

## Activity lease renewal

`Workflow\V2\Contracts\ActivityLeaseRenewal` is an optional runtime integration
role. Check the actual bound activity bridge before using `renewLease()`;
existing custom `ActivityTaskBridge` implementations gain no required method.
The caller must supply the original attempt ID and lease owner. Successful
receipts preserve those identities and include `lease_renewed`, `server_time`
and the current `lease_expires_at`. A refusal does not renew ownership, restore
an expired attempt, or acknowledge that its callback stopped.

Runtime renewal changes only the original attempt and task lease expiry. It
does not add history, update application heartbeat progress, or advance the
authored heartbeat, start-to-close or schedule-to-close deadlines. Read-only
status remains read-only. Adapters must preserve their original run, namespace,
task, owner and attempt-generation authority checks before invoking the role.
This Core role alone does not advertise a service-worker capability.

`ActivityLease::seconds()` resolves `workflows.v2.activity_task_lease_seconds`,
published as `DW_V2_ACTIVITY_TASK_LEASE_SECONDS` for embedded applications.
Integer values from 1 through 86400 seconds are accepted; invalid, fractional,
boolean and out-of-range values fall back to the existing 300-second default.
The matching-role snapshot reports the effective value. Runtime renewal allows
a longer activity to retain a short worker-loss recovery interval without
requiring business progress heartbeats. Actual worker integration is required
before an adapter can claim automatic renewal.

## Remote activity-attempt settlement

A successful `POST {webhooks}/activity-tasks/{taskId}/claim` returns an opaque
`claim_token` with the new `activity_attempt_id` and a `private, no-store`
cache policy. Only the successful claim response
carries it. Status, history, poll and refusal responses never include it, and
it is not stored. The token is derived from the attempt ID with a key derived
from the application key, so each claim gets a distinct token. Rotating
`APP_KEY` invalidates the tokens of in-flight remote attempts.

`POST {webhooks}/activity-attempts/{attemptId}/complete`, `/fail` and
`/heartbeat` require that `claim_token` in the request body. A missing or
malformed token is a 422 validation error. A token that does not belong to the
attempt returns 409 with reason `claim_mismatch`. The refusal is the same
whether or not the attempt exists, carries no attempt, run, task or owner
detail, and records no outcome, heartbeat, lease renewal or audit history.
The webhooks use the optional `Workflow\V2\Contracts\ClaimBoundActivityTaskBridge`
role, which verifies the token inside the locked outcome or heartbeat mutation.
A bound activity bridge that does not implement the role answers these routes
and the claim route with 501. An unusable application key makes the claim route
return 503. Both configuration failures leave the activity available for claim.
Trusted in-process `ActivityTaskBridge` calls keep their original
contract. The lease owner is a worker label, not a settlement credential.

## Remote workflow-task settlement

A successful `POST {webhooks}/workflow-tasks/{taskId}/claim` also returns an
opaque `claim_token` with a `private, no-store` cache policy. Only the
successful claim response carries it, and it is not stored. It is derived from
the task ID and the claimed attempt number with a key derived from the
application key, so each claim of a task gets a distinct token. Rotating
`APP_KEY` invalidates the tokens of in-flight remote workflow tasks.

`POST {webhooks}/workflow-tasks/{taskId}/complete`, `/fail` and `/heartbeat`
require that `claim_token` in the request body. A task that is not leased is
refused with 409 and reason `task_not_leased` before the bridge runs. For a
leased task, a missing or malformed token is a 422 validation error, and a
token for another task or an earlier attempt returns 409 with reason
`claim_token_mismatch`. Neither refusal changes anything. The token is checked
against the task's current attempt, then the bridge applies its own
lease-owner and expiry checks. `POST {webhooks}/workflow-tasks/{taskId}/execute`
runs a ready task in this process. It runs a leased task only for a request
that carries that claim's token. The lease owner appears in run views and
history exports, so it is a worker label, not a settlement credential.

Remote claim and settlement are claim-bound through the default workflow-task
bridge. With another bound `WorkflowTaskBridge`, the claim and settlement
routes answer 501 with reason `claim_bound_workflow_bridge_unavailable`.
Trusted in-process `WorkflowTaskBridge` calls keep their original contract.

Claim tokens are credentials. Exclude `claim_token` from request and response
logging, for example with Telescope's hidden request and response parameters.
Worker routes and client command routes share the webhook authentication
method. Any caller that passes it can claim a ready task. Give webhook
credentials only to trusted callers.

## Webhook authentication and route policy

Webhook routes fail closed. Until `workflows.webhook_auth.method`
(`DW_WEBHOOKS_AUTH_METHOD`) names `token`, `signature`, `custom` or `none`, every
webhook request is refused with 503 and an error is logged. `none` accepts
unauthenticated requests and must be chosen explicitly.

Every route that `V2\Webhooks::routes()` registers passes a shared guard. The
guard refuses a route that has no row in the reviewed
`Workflow\V2\Support\WebhookRoutePolicy` inventory. The inventory records which
routes require a workflow-task or activity-attempt claim token. A test
enumerates the registered routes, requires each handler to authenticate, and
fails when a route and the inventory disagree.

An adapter holding the original worker-registration incarnation fence may call
`ActivityTimeoutEnforcer::revokeWorkerLease(taskId, namespace, leaseOwner)` at
deregistration. The runtime rechecks the original task, attempt generation,
owner and namespace under canonical locks. It settles that attempt through its
recorded retry/backoff policy instead of silently redispatching it. Contested
locks fail without committing the registration receipt or activity settlement.

An explicit revocation before the grant expires records
`failure_reason=worker_deregistered`, the original `lease_expires_at` and optional
`lease_revoked_at` in `ActivityRetryScheduled` or `ActivityFailed`. An already
expired lease retains `lease_expired`; an elapsed business timeout keeps its
own timeout outcome. These fields do not prove physical callback stop. SDK
shutdown must retain its physical callback ownership and late-result fences.

## Workflow service operation caller API

PHP workflow code can initiate a durable Nexus service operation from inside
the workflow context with:

- `Workflow\V2\Workflow::serviceOperation(string $endpointName, string $serviceName, string $operationName, mixed $requestPayload = null, ?Workflow\V2\Support\ServiceOperationOptions $options = null): mixed`
- `Workflow\V2\serviceOperation(string $endpointName, string $serviceName, string $operationName, mixed $requestPayload = null, ?Workflow\V2\Support\ServiceOperationOptions $options = null): mixed`

The workflow-visible return value is
`Workflow\V2\Support\ServiceOperationResult`. Terminal failed/cancelled service
calls are replayed into workflow code as restored typed failures rather than as
transport errors. Accepted async/admission-only calls return a
`ServiceOperationResult` that carries the durable `service_call_id` so workflow
code can persist or expose the reference deterministically.

`Workflow\V2\Support\ServiceOperationOptions` is the stable option object for
target namespace, idempotency, stable service-call ids, async/admission wait
mode, payload codec, routing, principal context, and metadata. Metadata is
propagated to the control plane and service-call history so conformance and
observability can record caller workflow ids, SDK language, service SDK
language, artifact tuple, and published-artifact worker execution fields.

Out-of-workflow callers use `DurableWorkflow\Client` from
`durable-workflow/sdk` to reach a standalone server.

## Server-facing standalone activity stability list

The standalone-activity start contract is the server-facing stable API
for creating the durable host run, activity execution, and ready activity
task that represent a top-level activity execution. Its in-process
entrypoint and host-marker helper are:

- `Workflow\V2\Support\StandaloneActivityStartService`
- `Workflow\V2\StandaloneActivity\StandaloneActivityHostType`

For `StandaloneActivityStartService`, the public `start()` signature, the
documented option keys, and the documented result keys are stable. For
`StandaloneActivityHostType`, the `WORKFLOW_TYPE` constant value
`dw.standalone_activity` is the stable wire identifier for standalone
activity host runs, and the `isHostRun()` method signature is stable. Host
rows are created with that identifier in both `workflow_type` and
`workflow_class`, and `isHostRun()` treats either persisted identifier as
host identity. The server uses the identifier to detect runs that have no
PHP workflow code behind them, so terminal activity outcome and timeout
paths close the host run instead of scheduling a workflow-task resume row.

## Standalone PHP SDK boundary

The framework-neutral PHP SDK exposes the standalone control-plane client and
remote-worker APIs. Its public contract lives with `durable-workflow/sdk`, not
in this package.

This package does not expose an HTTP client, authentication layer, transport,
or remote-worker loop. Framework-neutral PHP applications and workers install
`durable-workflow/sdk` and use `DurableWorkflow\Client` and
`DurableWorkflow\Worker`.

The removed 2.0-alpha `Workflow\V2\Client\*` and
`Workflow\V2\Worker\*` namespaces have no aliases or compatibility wrappers.
Replace them with the SDK APIs when moving a PHP process to the standalone
server. Engine-side Laravel models, migrations, queues, replay persistence,
service-provider bindings, workflow/activity authoring APIs, and the internal
contracts hosted by `durable-workflow/server` remain in this package.

## `Workflow\V2\Workflow` authoring facade

The abstract base class `Workflow\V2\Workflow` is the stable authoring API
for v2 workflows. Its definition boundary is specified by
[`docs/architecture/authoring-definition-boundary.md`](architecture/authoring-definition-boundary.md).
It exposes two surfaces, both covered by the semver guarantee:

- **Instance members** applications rely on inside a `handle()` method:
  `workflowId()`, `runId()`, `scheduleOrigin()`, `lastChild()`,
  `children()`, `historyLength()`, `historySize()`,
  `historyFanOut()`, `shouldContinueAsNew()`, `historyBudgetPressure()`,
  `messages()`, `inbox()`, `outbox()`, `logger()`, `replayState()`,
  `isReplaying()`,
  `addCompensation()`, `setParallelCompensation()`,
  `setContinueWithError()`, `compensate()`, and the public properties
  `$run`, `$connection`, `$queue`.
- **Static method facade** wrapping the helpers in
  `Workflow\V2\functions.php` plus Temporal-style aliases: `activity`,
  `executeActivity`, `localActivity`, `executeLocalActivity`, `child`,
  `executeChildWorkflow`, `workerSession`,
  `async`, `all`, `parallel`, `await`, `now`,
  `awaitWithTimeout`, `awaitSignal`, `timer`, `sideEffect`, `uuid4`,
  `uuid7`, `continueAsNew`, `getVersion`, `patched`, `deprecatePatch`,
  `upsertMemo`, `upsertSearchAttributes`, and the timer sugar
  `seconds`/`minutes`/`hours`/`days`/`weeks`/`months`/`years`.

The namespaced helper functions under `Workflow\V2\*` remain the primary
straight-line authoring surface and are equally stable: `activity`,
`localActivity`, `workerSession`, `child`, `async`, `all`, `parallel`,
`await`, `signal`, `timer`,
`sideEffect`, `uuid4`, `uuid7`, `continueAsNew`, `getVersion`, `patched`,
`deprecatePatch`, `upsertMemo`, `upsertSearchAttributes`, `now`, and the
timer sugar `seconds`/`minutes`/`hours`/`days`/`weeks`/`months`/`years`.
Choosing between the static facade and the namespaced helpers is a style
preference; both produce identical `Support\*` Call value objects or
deterministic workflow-time values, and both route metadata upserts through
the same command path.

The embedded helpers `Workflow\V2\all()` and `Workflow\V2\parallel()` raise a
member failure as soon as it is recorded. With the default behavior, open
siblings keep running under their existing cancellation and run-close policies.
Replay uses the earliest recorded failure timestamp in milliseconds and breaks
ties by leaf index when the argument is omitted. Keep it omitted on code paths
that replay groups originally recorded without a policy.

Set `failurePolicy` on every nested `all()` or `parallel()` frame to the same
value. The engine records the policy with each frame.

- `'propagate'` raises the first member failure in durable history order and
  leaves open siblings running.
- `'cancel_remaining'` raises the first member failure in durable history
  order. The same transaction cancels open activities, timers and waits and
  requests cooperative cancellation for children configured with `TryCancel`.
  Children with `Abandon` keep running. Use one of these two child policies
  when authoring this group. Activities that already ran can have external
  effects even when their outcomes are later fenced by cancellation.
- `'settle'` waits for every member and returns a `ParallelOutcome` for each
  leaf in authored order with the same nested shape as the calls. Use
  `succeeded()` to distinguish a value, including `null`, from a failure.

Durable calls in `try`/`finally` follow normal workflow control flow: cleanup
can suspend for activities, timers, and memo writes after success or a handled
failure, and those commands are reconstructed from history on replay. Disposing
a suspended local Fiber at a task boundary does not schedule that cleanup or
complete the workflow. PHP still unwinds local `finally` code during disposal;
keep external effects in activities, not directly in the workflow body.

This is not an unconditional cleanup guarantee. Embedded run-level `cancel()`
records cancellation and stops the run; activities can observe cancellation,
but the workflow is not resumed to run a cleanup block. `terminate()` stops the
run without a cleanup opportunity. Process death cannot execute PHP cleanup
either. For business cancellation that must finish compensating work, signal
the workflow and let it execute the cleanup before completing.

Adding new static methods to the facade is an additive (non-breaking)
change. Removing or renaming a documented method is a major change.

`logger()` returns `Workflow\V2\Support\WorkflowLogger`, a PSR-3
`LoggerInterface` that writes only while `replayState()` is
`Workflow\V2\Enums\WorkflowReplayState::Executing`. The enum's cases and
string values (`replaying`, `executing`, `unavailable`) and the identity
context keys the logger adds (`workflow_instance_id`, `workflow_run_id`,
`workflow_type`, `namespace`) are part of the v2 authoring API. Replay state is
an observation for logging and diagnostics; durable commands must not branch on
it.

Local-activity authoring uses stable support value objects:
`Workflow\V2\Support\LocalActivityCall` and
`Workflow\V2\Support\LocalActivityOptions`. Their public constructor
signatures, public readonly property names and types, and
`LocalActivityOptions::toSnapshot()` field names are part of the v2
authoring API.

Worker-session authoring uses stable support value objects:
`Workflow\V2\Support\WorkerSession` and
`Workflow\V2\Support\WorkerSessionOptions`. Their public constructor
signatures, public methods, readonly property names and types, and
`WorkerSessionOptions::toSnapshot()` field names are part of the v2
authoring API.

## Workflow and run identity for app projections

V2 exposes stable workflow and run identifiers for application-owned
read models. The identity vocabulary is:

- `workflow_id` / `workflowId()` - the stable logical workflow id,
  backed by `workflow_instance_id`, and stable across continue-as-new.
- `run_id` / `runId()` - the execution-generation id, backed by
  `workflow_run_id`, and bound to one run.

The stable public identity accessors are:

- `Workflow\V2\Workflow::workflowId()` and `::runId()` inside workflow
  authoring code.
- `Workflow\V2\WorkflowStub::workflowId()` and `::runId()` on app-side
  workflow handles.
- `Workflow\V2\CommandResult::workflowId()` and `::runId()`, inherited
  by `StartResult`, `SignalWithStartResult`, `UpdateResult`, and the
  signal, cancel, terminate, repair, and archive command results.
- `Workflow\V2\ChildWorkflowHandle::workflowId()` and `::runId()` when
  parent workflows need to reference child workflows in app projections.

`instanceId()` remains a compatibility name for the logical workflow id
on surfaces that already exposed it. New app projection code should
prefer `workflowId()` beside `runId()` so product read models use the
same vocabulary as workflow authoring code.

These identifiers are correlation and idempotency surfaces; they do not
make workflow runtime state the source of truth for business dashboards.
Applications that need product, support, analytics, or finance read
models should update app-owned projections at domain milestones and store
`workflow_id` plus `run_id` beside those business rows. See
[`docs/architecture/business-reporting-read-models.md`](architecture/business-reporting-read-models.md).

<a id="update-request-identity"></a>

## Signal and update command identity

In unreleased Core source, a caller key identifies a retained command within
one logical workflow instance and command type, across command names and runs.
A same-intent retry returns the original admission and lifecycle, including
after closure or continue-as-new while its receipt remains retained. Omitted
keys admit independent operations. A signal and an update have separate key
spaces. Embedded webhook callers retain their existing `X-Request-Id` contract.
This embedded contract does not advertise retry safety for a Server release.
Native service support requires separate published runtime and SDK/CLI
qualification.

Intent comparison includes the command name, typed arguments and target scope,
including an explicitly requested run. Reusing a key for different intent
returns `request_id_conflict` without recording another command, consuming a
sequence or changing the retained outcome. Integer, float and string values
remain distinct. A retained legacy receipt whose original intent cannot be
decoded returns `intent_verified: false`; it never authorizes a fresh command
or claims that the new intent matches. Once a receipt is pruned, its key no
longer provides duplicate protection. Activity effects still require their own
application or provider idempotency.

Caller keys must be valid UTF-8 strings containing 1..255 code points, with no
normalization or truncation. Case and canonically equivalent Unicode spellings
remain distinct. Explicit null clears an inherited key; an omitted control-plane
option preserves it. Explicit empty, non-string, malformed and oversized keys
are refused before admission. Embedded calls throw
`InvalidCommandRequestIdException`; control-plane signal/update returns a
nonrecorded 422 result with validation errors and no command identity.

The logical key is available through `WorkflowCommand::requestId()` and command
context. New signal/update rows store bounded `signal-v1:` / `update-v1:` lookup
tokens in `workflow_commands.request_id`. Consumers must not interpret that
internal indexed value as caller text. Exact logical comparison preserves
opaque keys regardless of database collation. Legacy Server body keys remain
readable from `context.server.metadata.request_id`, even when the old indexed
column contains a proxy header. Proxy correlation is not a command key. The
earliest retained receipt wins if old code admitted several for one caller key.

Before upgrading writers, apply the additive migration that creates nullable
`workflow_commands.intent_digest`. It performs no backfill or row rewrite;
legacy intent is compared on read when recoverable. Drain and upgrade every
process that writes directly to the workflow database together before admitting
new keyed signals or updates. Mixed old/new writers and rollback to an old
writer after admission are unsupported. Existing callers that reused a key for
different intent must allocate a new key for a new operation; oversized keys
must also be replaced before upgrade. Remote SDK clients do not write these
columns. Native takeover must qualify the new representation separately.

Update intake limits are checked before requiring a local executable workflow
definition. A rejected update remains inspectable with
`structural_limit_exceeded`, `structural_limit_kind`,
`structural_limit_value` and `structural_limit_configured`. The run stays active
with its original deadlines. A retry using the rejected command's caller key
returns that rejection without admitting another update.

## Durable Message Stream Contract

The v2 durable message service is the stable lower-level contract backing
signals, updates, workflow-to-workflow messages, and repeated human-input
flows:

- `MessageService::sendMessage()` creates paired outbound and inbound
  `workflow_messages` rows with one reserved instance sequence.
- `MessageService::peekMessages()` and `receiveMessages()` read every pending
  inbound message of the stream, in sequence order, whatever the run cursor
  says. The cursor is shared with signals, updates and other streams, so it
  doesn't decide what a stream has left. They are intentionally read-only:
  they do not mark messages consumed and do not advance the cursor.
- `MessageService::consumeMessage()` and `consumeMessages()` are the only
  message-service APIs that mark messages consumed and advance the cursor.
  Batch consumption is same-stream only; mixed-stream batches are rejected so
  each `MessageCursorAdvanced` event names exactly one `stream_key`.
- `MessageService::transferMessagesToContinuedRun()` moves pending inbound
  messages and the cursor position from the closing run to the continued run.
  Consumed messages stay attached to the original run as historical record.

## Continue-As-New Interleaving Contract

Continue-as-new keeps one logical workflow instance while closing one run
and creating the next run. Commands that target the logical instance keep
their ordering and lifecycle across that boundary:

- Signals are ordered by the instance message stream. A signal accepted
  before the continue-as-new transition commits remains pending until the
  current or continued run consumes it. Received instance-scoped signals
  transfer with accepted updates in command order, retaining their signal
  and command IDs, arguments and receipt time. The successor records its
  start before these messages. Cursor transfer is durable and monotonic.
- Instance-scoped updates accepted before the transition but not yet
  applied are carried to the continued run. The update id remains stable,
  `inspectUpdate()` follows the same lifecycle row, and the continued run
  records the `UpdateApplied` / `UpdateCompleted` history for the update.
- Run-targeted commands are bound to their selected run. They are not
  retargeted to a continued run; callers that need logical-workflow
  behavior should use the instance-scoped command surface.
- Queries are non-durable reads. A query resolves the current run at the
  time the query executes; if the continue-as-new transaction has already
  committed, the query reads the continued run, otherwise it reads the
  still-current closing run. Queries are not buffered or replayed.

This contract is intentionally instance-first so external server, CLI,
and SDK callers can reason about a stable logical workflow id without
having to retry around the brief run handoff window.

### Signals at terminal task boundaries

`signal_received` acknowledges durable admission, not business processing.
A successful remote workflow task cannot close or continue the run while an
eligible signal delivery remains pending. Its nonterminal commands commit,
its task completes, and the existing ordered message-task path delivers the
signal before the workflow makes a fresh terminal decision. The original
execution deadline stays unchanged. A task-completion receipt acknowledges
that task; `run_status` and the run history determine whether the run closed.
An acceptance receipt alone does not establish a signal handler. Missing legacy
declarations remain unknown and an explicit empty declaration remains empty;
neither grants delivery or application authority. Signals that cannot be applied
retain the terminal disposition below. Ordinary waiting keeps its existing
delivery contract.

Buffered signals an embedded workflow never awaits can carry across
continue-as-new when they target the instance and the original command contract
declares their handler. Unknown legacy declarations do not authorize that
handoff; those signals close explicitly on the predecessor. Run-targeted signals never
move to another run. When a run closes with received signals it cannot apply,
including failure, cancellation or timeout, those signals become `rejected`
with `run_closed_before_signal_applied`, a closed timestamp and a linked
`SignalRejected` event. The original admission receipt remains accepted;
the later signal disposition is separate. `RunSignalView`, run detail and
history expose it even when no `SignalApplied` was recorded. Continuing
cannot recover a signal already rejected by a prior terminal close.

`SignalRejected` extends the stored history enum. Upgrade direct database
readers, including embedded workers and Waterline installations sharing that
database, before allowing the new runtime to record it. Older Core readers
cannot parse this event. Drain old readers during the upgrade; mixed-version
direct-database operation and rollback to an older reader are not qualified.

## Pre-existing `Contracts\*` interfaces

Interfaces under `Workflow\V2\Contracts\*` are the preferred extension
point for external components. Implementations of these interfaces are
expected to track the interface as it evolves; adding a method to a
contract is a major-version change.

## Frozen history-event wire formats

History events are the durable protocol of a run. An open run goes on after
the Server and its SDK are upgraded to the next minor version, so every
official SDK reads what the previous minor version recorded. A run that began
two minor versions earlier may stop with an error. See
[Workflows that wait for months](https://durable-workflow.com/docs/deployment#long-waits).

How a published event may change, regardless of whether the PHP class that
produced it is `@internal`:

- **Adding a field** is compatible in any release. Readers ignore fields that
  they don't know.
- **Removing a field** is possible in a minor release if the SDKs that this
  Server version requires no longer read it and the release notes name it.
- **Changing what a field means** is always a protocol break. The new meaning
  needs a new name.

Every stable event schema must name both its frozen payload keys and at
least one replay or projection consumer. Frequently replayed event
families are enumerated first because they sit on the hot path for
cross-SDK replay:

### Failure payload visibility

Activity, workflow, update, and child failure events expose two kinds of
failure data:

- Language-neutral fields: `activity_type` or equivalent source identity,
  `failure_category`, `exception_type`, `message`, `code`, `non_retryable`,
  and codec-tagged `exception.details` with `details_payload_codec`.
- Runtime diagnostics: `exception_class`, `exception.class`, `exception.file`,
  `exception.line`, `exception.trace`, `exception.properties`, and stack
  traces. These fields are diagnostic and replay-repair aids for runtimes
  that opted into recording them; they are not required for cross-language
  workflow code to catch or branch on a failure.

SDKs that expose an `ActivityFailed.exception_payload`-style object should
default to the language-neutral fields. Runtime diagnostics may be surfaced
only inside an explicit diagnostics envelope such as `diagnostics` or
`runtime_diagnostics`; SDKs must not require another language's exception
class, source file path, or stack trace to replay or handle a failure.

| event | frozen payload keys | primary replay / projection consumers |
| --- | --- | --- |
| `StartAccepted` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `workflow_class`, `workflow_type`, `business_key`, `visibility_labels`, `memo`, `search_attributes`, `outcome`, `rejection_reason` | `HistoryTimeline`, `HistoryExport`, `RunCommandContract`, operator command projections |
| `StartRejected` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `workflow_class`, `workflow_type`, `business_key`, `visibility_labels`, `memo`, `search_attributes`, `outcome`, `rejection_reason` | `HistoryTimeline`, `HistoryExport`, `RunCommandContract`, operator command projections |
| `WorkflowStarted` | `workflow_class`, `workflow_type`, `workflow_instance_id`, `workflow_run_id`, `workflow_command_id`, `business_key`, `visibility_labels`, `memo`, `search_attributes`, `execution_timeout_seconds`, `run_timeout_seconds`, `execution_deadline_at`, `run_deadline_at`, `workflow_definition_fingerprint`, `definition_changed_from`, `declared_queries`, `declared_query_contracts`, `declared_signals`, `declared_signal_contracts`, `declared_updates`, `declared_update_contracts`, `declared_entry_method`, `declared_entry_mode`, `declared_entry_declaring_class`, `parent_workflow_instance_id`, `parent_workflow_run_id`, `parent_sequence`, `workflow_link_id`, `child_call_id`, `retry_policy`, `timeout_policy`, `continued_from_run_id`, `retry_attempt`, `retry_of_child_workflow_run_id`, `timeout_cleanup` (experimental: `allowance_seconds` and the derived `work_deadlines` per timeout kind) | `WorkflowDefinitionFingerprint`, `RunLineageView`, worker history payload consumers |
| `WorkflowContinuedAsNew` | `sequence`, `continued_to_run_id`, `continued_to_run_number`, `workflow_link_id`, `closed_reason`, `abandoned_activities` | `WorkflowStepHistory`, `RunLineageView`, `HistoryTimeline`, operator detail projections |
| `CooperativeCancellationRequested` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `command_type`, `reason`, `cleanup_deadline_at` | workflow cancellation delivery, cleanup deadline enforcement, history export |
| `WorkflowTimeoutCleanupStarted` | `workflow_command_id`, `timeout_kind` (`execution` or `run`), `work_deadline_at`, `cleanup_deadline_at`, `hard_deadline_at`, `detected_at` | `HistoryTimeline`, timeout cleanup outcome (experimental) |
| `CooperativeCancellationDelivered` | `workflow_command_id`, `workflow_run_id`, `sequence`, `call_kind`, `sequence_span`, `operation_sequence`, `operation_sequence_span` | `WorkflowFiberRunner`, `WorkflowStepHistory`, cooperative task bridges, history export |
| `ActivityScheduled` | `activity_execution_id`, `activity_class`, `activity_type`, `sequence`, `execution_mode`, `local_activity`, `workflow_task_id`, `activity`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `ActivityRecovery`, `ParallelChildGroup` |
| `ActivityStarted` | `activity_execution_id`, `activity_attempt_id`, `activity_class`, `activity_type`, `sequence`, `attempt_number`, `execution_mode`, `local_activity`, `workflow_task_id`, `lease_expires_at`, `activity`, `activity_attempt`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `ActivitySnapshot`, `ActivityAttemptSnapshots`, `HistoryTimeline`, `RunActivityView`, `ParallelChildGroup` |
| `ActivityHeartbeatRecorded` | `activity_execution_id`, `activity_attempt_id`, `activity_class`, `activity_type`, `sequence`, `attempt_number`, `heartbeat_at`, `lease_expires_at`, `execution_mode`, `local_activity`, `workflow_task_id`, `activity`, `activity_attempt`, `progress` | `ActivitySnapshot`, `ActivityAttemptSnapshots`, `HistoryTimeline`, `RunActivityView` |
| `ActivityRetryScheduled` | `activity_execution_id`, `activity_attempt_id`, `activity_class`, `activity_type`, `sequence`, `retry_task_id`, `retry_of_task_id`, `retry_available_at`, `retry_backoff_seconds`, `retry_after_attempt_id`, `retry_after_attempt`, `retry_reason`, `max_attempts`, `retry_policy`, `timeout_kind`, `failure_reason`, `lease_expires_at`, `lease_revoked_at`, `lease_owner`, `execution_mode`, `local_activity`, `workflow_task_id`, `exception_type`, `exception_class`, `message`, `code`, `exception`, `activity`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `ActivitySnapshot`, `ActivityAttemptSnapshots`, `HistoryTimeline`, `RunTaskView`, `ParallelChildGroup` |
| `ActivityCompleted` | `activity_execution_id`, `activity_attempt_id`, `activity_class`, `activity_type`, `sequence`, `attempt_number`, `result`, `payload_codec`, `execution_mode`, `local_activity`, `workflow_task_id`, `activity`, `activity_attempt`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `WorkflowExecutor`, `QueryStateReplayer`, `ParallelChildGroup`, `ActivityRecovery` |
| `ActivityFailed` | `activity_execution_id`, `activity_attempt_id`, `activity_class`, `activity_type`, `sequence`, `attempt_number`, `failure_id`, `failure_category`, `non_retryable`, `exception_type`, `exception_class`, `message`, `code`, `exception`, `failure_reason`, `lease_expires_at`, `lease_revoked_at`, `lease_owner`, `execution_mode`, `local_activity`, `workflow_task_id`, `activity`, `activity_attempt`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path`, `structural_limit_kind`, `structural_limit_value`, `structural_limit_configured` | `ActivitySnapshot`, `FailureSnapshots`, `HistoryTimeline`, `ParallelFailureSelector`, `ParallelChildGroup` |
| `ActivityCancelled` | `workflow_command_id`, `activity_execution_id`, `activity_attempt_id`, `worker_attempt_id`, `activity_class`, `activity_type`, `sequence`, `attempt_number`, `cancelled_at`, `execution_mode`, `local_activity`, `workflow_task_id`, `activity`, `activity_attempt`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path`, `cancellation_reason` (`run_closed` when the run's own close cancelled it) | `ActivitySnapshot`, `ActivityAttemptSnapshots`, `HistoryTimeline`, cancellation repair projections |
| `ActivityTimedOut` | `activity_execution_id`, `activity_attempt_id`, `activity_class`, `activity_type`, `sequence`, `attempt_number`, `failure_id`, `failure_category`, `timeout_kind`, `message`, `exception_class`, `schedule_deadline_at`, `close_deadline_at`, `schedule_to_close_deadline_at`, `heartbeat_deadline_at`, `execution_mode`, `local_activity`, `workflow_task_id`, `activity`, `activity_attempt`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `ActivitySnapshot`, `FailureSnapshots`, `HistoryTimeline`, `ParallelChildGroup`, timeout repair projections |
| `TimerScheduled` | `timer_id`, `sequence`, `delay_seconds`, `fire_at`, `timer_kind`, `condition_wait_id`, `condition_key`, `condition_definition_fingerprint`, `signal_wait_id`, `signal_name` | `WorkflowStepHistory`, `QueryStateReplayer`, `RunTimerView`, `ConditionWaits`, `SignalWaits` |
| `TimerFired` | `timer_id`, `sequence`, `delay_seconds`, `fire_at`, `fired_at`, `timer_kind`, `condition_wait_id`, `condition_key`, `condition_definition_fingerprint`, `signal_wait_id`, `signal_name`, `cancellation_scope_id` (candidate 1.20), `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `QueryStateReplayer`, `WorkflowFiberRunner`, `RunTimerView`, `ConditionWaits`, `SignalWaits`, `RedriveReplayClock` |
| `TimerCancelled` | `timer_id`, `sequence`, `delay_seconds`, `fire_at`, `timer_kind`, `condition_wait_id`, `condition_key`, `condition_definition_fingerprint`, `signal_wait_id`, `signal_name`, `cancelled_at` | `WorkflowStepHistory`, `RunTimerView`, `ConditionWaits`, `SignalWaits`, `HistoryTimeline` |
| `SignalReceived` | `workflow_command_id`, `signal_id`, `workflow_instance_id`, `workflow_run_id`, `signal_name`, `signal_wait_id`, `arguments`, `payload_codec`, `reused_from_run_id`, `reused_recorded_at` | `SignalWaits`, `RunSignalView`, public and worker history payload consumers, `RedriveReplayClock` |
| `SignalApplied` | `workflow_command_id`, `signal_id`, `signal_name`, `signal_wait_id`, `sequence`, `value`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `SignalWaits`, `RunSignalView`, `QueryStateReplayer`, `WorkflowExecutor`, `WorkflowFiberRunner`, `RedriveReplayClock` |
| `SignalRejected` | `workflow_command_id`, `signal_id`, `signal_name`, `signal_wait_id`, `command_sequence`, `rejection_reason`, `terminal_reason` | `PendingSignalCloser`, `RunSignalView`, `HistoryTimeline` |
| `SignalWaitOpened` | `signal_name`, `signal_wait_id`, `sequence`, `timeout_seconds`, `cancellation_scope_id` (candidate 1.20), `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `SignalWaits`, `RunSignalView`, `HistoryTimeline` |
| `SignalWaitCancelled` (candidate 1.20) | `signal_name`, `signal_wait_id`, `sequence`, `timeout_seconds`, `timer_id`, `cancelled_at`, `cancellation_scope` | `ScopedWaitCancellation`, `SignalWaits`, `HistoryTimeline`, scope delivery and worker history consumers |
| `UpdateAccepted` | `workflow_command_id`, `update_id`, `workflow_instance_id`, `workflow_run_id`, `update_name`, `arguments`, `ordering_state`, `queued_behind_command_id`, `queued_behind_command_sequence`, `queued_behind_command_type`, `reused_from_run_id`, `reused_recorded_at` | `RunUpdateView`, worker history payload consumers |
| `UpdateRejected` | `workflow_command_id`, `update_id`, `workflow_instance_id`, `workflow_run_id`, `update_name`, `arguments`, `validation_errors` | `RunUpdateView`, `HistoryTimeline`, command-contract projections |
| `UpdateApplied` | `workflow_command_id`, `update_id`, `workflow_instance_id`, `workflow_run_id`, `update_name`, `arguments`, `sequence`, `message_receives`, `reused_from_run_id`, `reused_recorded_at` | `QueryStateReplayer`, `RunUpdateView`, worker history payload consumers |
| `UpdateCompleted` | `workflow_command_id`, `update_id`, `workflow_instance_id`, `workflow_run_id`, `update_name`, `sequence`, `result`, `failure_id`, `failure_category`, `non_retryable`, `exception_type`, `exception_class`, `message`, `code`, `exception`, `terminal_reason`, `reused_from_run_id`, `reused_recorded_at` | `RunUpdateView`, worker history payload consumers |
| `ConditionWaitOpened` | `condition_wait_id`, `condition_key`, `condition_definition_fingerprint`, `sequence`, `timeout_seconds`, `cancellation_scope_id` (candidate 1.20) | `WorkflowStepHistory`, `ConditionWaits`, worker history payload consumers |
| `ConditionWaitSatisfied` | `condition_wait_id`, `condition_key`, `condition_definition_fingerprint`, `sequence`, `timer_id`, `timeout_seconds`, `workflow_signal_id`, `signal_name`, `signal_wait_id` | `WorkflowStepHistory`, `ConditionWaits`, `QueryStateReplayer`, `HistoryTimeline` |
| `ConditionWaitTimedOut` | `condition_wait_id`, `condition_key`, `condition_definition_fingerprint`, `sequence`, `timer_id`, `timeout_seconds` | `WorkflowStepHistory`, `ConditionWaits`, `QueryStateReplayer`, `HistoryTimeline` |
| `ConditionWaitCancelled` (candidate 1.20) | `condition_wait_id`, `condition_wait_occurrence_id`, `condition_key`, `condition_definition_fingerprint`, `sequence`, `timer_id`, `timeout_seconds`, `cancelled_at`, `cancellation_scope` | `ScopedWaitCancellation`, `ConditionWaits`, `HistoryTimeline`, scope delivery and worker history consumers |
| `SideEffectRecorded` | `sequence`, `result`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `RedriveReplayClock` |
| `ExternalSignalRequested` | `sequence`, `target_workflow_instance_id`, `target_workflow_run_id`, `signal_name`, `arguments`, `payload_codec`, `request_id` | `ExternalSignalHistory`, `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `HistoryTimeline` |
| `ExternalSignalDelivered` | `sequence`, `target_workflow_instance_id`, `target_workflow_run_id`, `signal_name`, `request_id`, `outcome`, `target_command_id`, `target_signal_id`, `retained` | `ExternalSignalHistory`, `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `HistoryTimeline` |
| `ExternalSignalFailed` | `sequence`, `target_workflow_instance_id`, `target_workflow_run_id`, `signal_name`, `request_id`, `outcome`, `reason`, `message`, `target_command_id` | `ExternalSignalHistory`, `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `HistoryTimeline` |
| `VersionMarkerRecorded` | `sequence`, `change_id`, `version`, `min_supported`, `max_supported`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `RedriveReplayClock` |
| `ChildWorkflowScheduled` | `sequence`, `requested_child_id`, `workflow_link_id`, `child_call_id`, `child_workflow_instance_id`, `child_workflow_run_id`, `child_workflow_class`, `child_workflow_type`, `child_run_number`, `parent_close_policy`, `retry_policy`, `timeout_policy`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `ChildRunHistory`, `ParallelChildGroup`, `RunLineageView`, `FailedRunRedrivePlan` |
| `ChildRunStarted` | `sequence`, `workflow_link_id`, `child_call_id`, `child_workflow_instance_id`, `child_workflow_run_id`, `child_workflow_class`, `child_workflow_type`, `child_run_number`, `child_status`, `parent_close_policy`, `retry_policy`, `timeout_policy`, `execution_timeout_seconds`, `run_timeout_seconds`, `execution_deadline_at`, `run_deadline_at`, `retry_attempt`, `retry_of_child_workflow_run_id`, `retry_backoff_seconds`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path`, `reused_from_run_id`, `reused_recorded_at` | `ChildRunHistory`, `ParallelChildGroup`, `RunLineageView`, worker history payload consumers, `FailedRunRedrivePlan` |
| `ChildRunCompleted` | `sequence`, `workflow_link_id`, `child_call_id`, `child_workflow_instance_id`, `child_workflow_run_id`, `child_workflow_class`, `child_workflow_type`, `child_run_number`, `child_status`, `closed_reason`, `closed_at`, `output`, `result`, `payload_codec`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `ChildRunHistory`, `ParallelChildGroup`, `RunLineageView`, `RedriveReplayClock` |
| `ChildRunFailed` | `sequence`, `workflow_link_id`, `child_call_id`, `child_workflow_instance_id`, `child_workflow_run_id`, `child_workflow_class`, `child_workflow_type`, `child_run_number`, `child_status`, `closed_reason`, `closed_at`, `failure_id`, `failure_category`, `exception_type`, `exception_class`, `message`, `exception`, `code`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `ChildRunHistory`, `FailureSnapshots`, `ParallelChildGroup`, `ParallelFailureSelector`, `RunLineageView` |
| `ChildRunCancelled` | `sequence`, `workflow_link_id`, `child_call_id`, `child_workflow_instance_id`, `child_workflow_run_id`, `child_workflow_class`, `child_workflow_type`, `child_run_number`, `child_status`, `closed_reason`, `closed_at`, `failure_id`, `failure_category`, `exception_class`, `message`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `ChildRunHistory`, `FailureSnapshots`, `ParallelChildGroup`, `RunLineageView`, parent-close projections |
| `ChildRunTerminated` | `sequence`, `workflow_link_id`, `child_call_id`, `child_workflow_instance_id`, `child_workflow_run_id`, `child_workflow_class`, `child_workflow_type`, `child_run_number`, `child_status`, `closed_reason`, `closed_at`, `failure_id`, `failure_category`, `exception_class`, `message`, `parallel_group_id`, `parallel_group_kind`, `parallel_group_base_sequence`, `parallel_group_size`, `parallel_group_index`, `parallel_group_path` | `ChildRunHistory`, `FailureSnapshots`, `ParallelChildGroup`, `RunLineageView`, parent-close projections |
| `ServiceCallStarted` | `sequence`, `service_call_id`, `workflow_instance_id`, `workflow_run_id`, `caller_workflow_instance_id`, `caller_workflow_run_id`, `caller_sdk_language`, `endpoint_name`, `service_name`, `operation_name`, `service_sdk_language`, `request_payload`, `response_payload`, `payload_codec`, `operation_mode`, `wait_for`, `status`, `outcome`, `resolved_binding_kind`, `resolved_target_reference`, `linked_workflow_instance_id`, `linked_workflow_run_id`, `linked_workflow_update_id`, `service_call`, `response_or_failure_surface` | `WorkflowStepHistory`, `WorkflowExecutor`, `WorkflowFiberRunner`, `QueryStateReplayer`, Nexus observability |
| `ServiceCallCompleted` | `sequence`, `service_call_id`, `workflow_instance_id`, `workflow_run_id`, `caller_workflow_instance_id`, `caller_workflow_run_id`, `caller_sdk_language`, `endpoint_name`, `service_name`, `operation_name`, `service_sdk_language`, `request_payload`, `response_payload`, `payload_codec`, `operation_mode`, `wait_for`, `status`, `outcome`, `resolved_binding_kind`, `resolved_target_reference`, `linked_workflow_instance_id`, `linked_workflow_run_id`, `linked_workflow_update_id`, `service_call`, `response_or_failure_surface` | `WorkflowStepHistory`, `WorkflowExecutor`, `WorkflowFiberRunner`, `QueryStateReplayer`, Nexus observability |
| `ServiceCallFailed` | `sequence`, `service_call_id`, `workflow_instance_id`, `workflow_run_id`, `caller_workflow_instance_id`, `caller_workflow_run_id`, `caller_sdk_language`, `endpoint_name`, `service_name`, `operation_name`, `service_sdk_language`, `request_payload`, `response_payload`, `payload_codec`, `operation_mode`, `wait_for`, `status`, `outcome`, `resolved_binding_kind`, `resolved_target_reference`, `linked_workflow_instance_id`, `linked_workflow_run_id`, `linked_workflow_update_id`, `service_call`, `response_or_failure_surface`, `exception_type`, `exception_class`, `message`, `code`, `exception` | `WorkflowStepHistory`, `WorkflowExecutor`, `WorkflowFiberRunner`, `QueryStateReplayer`, typed service failure propagation |
| `ServiceCallCancelled` | `sequence`, `service_call_id`, `workflow_instance_id`, `workflow_run_id`, `caller_workflow_instance_id`, `caller_workflow_run_id`, `caller_sdk_language`, `endpoint_name`, `service_name`, `operation_name`, `service_sdk_language`, `request_payload`, `response_payload`, `payload_codec`, `operation_mode`, `wait_for`, `status`, `outcome`, `resolved_binding_kind`, `resolved_target_reference`, `linked_workflow_instance_id`, `linked_workflow_run_id`, `linked_workflow_update_id`, `service_call`, `response_or_failure_surface`, `exception_type`, `exception_class`, `message`, `code`, `exception` | `WorkflowStepHistory`, `WorkflowExecutor`, `WorkflowFiberRunner`, `QueryStateReplayer`, typed service failure propagation |
| `SearchAttributesUpserted` | `sequence`, `attributes`, `attribute_types`, `merged`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `HistoryTimeline`, visibility/search projections, history export, `RedriveReplayClock` |
| `MemoUpserted` | `sequence`, `entries`, `merged`, `reused_from_run_id`, `reused_recorded_at` | `WorkflowStepHistory`, `WorkflowExecutor`, `QueryStateReplayer`, `WorkflowFiberRunner`, `HistoryTimeline`, run detail projections, history export, `RedriveReplayClock` |
| `RepairRequested` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `command_type`, `outcome`, `liveness_state`, `wait_kind`, `task_id`, `task_type` | `HistoryTimeline`, `RunCommandContract`, repair diagnostics, operator detail projections |
| `CancelRequested` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `command_type`, `reason` | `HistoryTimeline`, `RunCommandContract`, cancellation projections |
| `WorkflowCancelled` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `failure_id`, `failure_category`, `closed_reason`, `exception_class`, `message`, `reason`, `cancellation_cleanup`, `timeout_cleanup` (experimental; the deadline-triggered cleanup outcome) | `HistoryTimeline`, `FailureSnapshots`, `ChildRunHistory`, cancellation projections |
| `TerminateRequested` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `command_type`, `reason` | `HistoryTimeline`, `RunCommandContract`, termination projections |
| `WorkflowTerminated` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `failure_id`, `failure_category`, `closed_reason`, `exception_class`, `message`, `reason`, `timeout_cleanup` (experimental; the deadline-triggered cleanup outcome) | `HistoryTimeline`, `FailureSnapshots`, `ChildRunHistory`, termination projections |
| `ArchiveRequested` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `command_type`, `outcome`, `reason` | `HistoryTimeline`, `RunCommandContract`, archive/export projections |
| `WorkflowArchived` | `workflow_command_id`, `workflow_instance_id`, `workflow_run_id`, `archive_command_id`, `reason` | `HistoryTimeline`, archive/export projections, operator detail projections |
| `WorkflowTimedOut` | `failure_id`, `timeout_kind`, `failure_category`, `message`, `exception_class`, `execution_deadline_at`, `run_deadline_at`, `timeout_cleanup` (experimental; the deadline-triggered cleanup outcome), `abandoned_activities`, `cancellation_cleanup` (preempted by the hard timeout) | `FailureSnapshots`, `HistoryTimeline`, `ChildRunHistory`, timeout repair projections |
| `WorkflowCompleted` | `output`, `payload_codec`, `abandoned_activities` | `ChildRunHistory`, `HistoryTimeline`, history export, parent resume projections |
| `WorkflowFailed` | `failure_id`, `source_kind`, `source_id`, `failure_category`, `non_retryable`, `exception_type`, `exception_class`, `message`, `exception`, `structural_limit_kind`, `structural_limit_value`, `structural_limit_configured`, `structural_limit_name`, `failed_step_sequence`, `failed_step_kind` (`activity`, `workflow_code` or `structural_limit`), `abandoned_activities` | `FailureSnapshots`, `HistoryTimeline`, `ChildRunHistory`, failure repair projections, `FailedRunRedrivePlan` |
| `FailureHandled` | `failure_id`, `sequence`, `failure_category`, `source_kind`, `source_id`, `propagation_kind`, `exception_class`, `exception_type`, `message`, `handled` | `FailureSnapshots`, `HistoryTimeline`, `QueryStateReplayer`, operator detail projections |
| `ParentClosePolicyApplied` | `child_instance_id`, `child_run_id`, `policy`, `reason` | `HistoryTimeline`, parent-close diagnostics, history export |
| `ParentClosePolicyFailed` | `child_instance_id`, `child_run_id`, `policy`, `reason`, `error` | `HistoryTimeline`, parent-close diagnostics, history export |
| `MessageCursorAdvanced` | `stream_key`, `previous_position`, `new_position` | `MessageStreamCursor`, `HistoryTimeline`, signal/update interleave diagnostics |
| `ScheduleCreated` | `spec`, `action`, `overlap_policy`, `next_fire_at`, `command_context` | `WorkflowScheduleHistoryEvent`, schedule audit views, history export |
| `SchedulePaused` | `reason`, `paused_at`, `command_context` | `WorkflowScheduleHistoryEvent`, schedule audit views, history export |
| `ScheduleResumed` | `next_fire_at`, `command_context` | `WorkflowScheduleHistoryEvent`, schedule audit views, history export |
| `ScheduleUpdated` | `changed_fields`, `spec`, `action`, `overlap_policy`, `next_fire_at`, `command_context` | `WorkflowScheduleHistoryEvent`, schedule audit views, history export |
| `ScheduleTriggered` | `workflow_instance_id`, `workflow_run_id`, `schedule_id`, `schedule_ulid`, `cron_expression`, `timezone`, `overlap_policy`, `outcome`, `effective_overlap_policy`, `trigger_number`, `occurrence_time`, `command_context` | `WorkflowScheduleHistoryEvent`, workflow run history, schedule audit views |
| `ScheduleDeleted` | `reason`, `deleted_at`, `command_context` | `WorkflowScheduleHistoryEvent`, schedule audit views, history export |
| `ScheduleTriggerSkipped` | `reason`, `skipped_trigger_count`, `last_skipped_at`, `occurrence_time`, `command_context` | `WorkflowScheduleHistoryEvent`, schedule audit views, history export |

The key list is a wire-format list, not a promise that every event row
contains every key. Some keys are optional because older rows predate a
projection, a branch does not have that attribute, or `array_filter`
omitted a null value. Consumers must continue to accept missing optional
keys indefinitely. Producers must not rename, remove, or change the type
or meaning of an existing key.

Payload-bearing history keys such as `arguments`, `result`, and `output` may
carry either the inline serialized string used by older rows or a codec
envelope. Envelopes are shaped as `{codec, blob}` for inline bytes or
`{codec, external_storage}` for externally stored payload references. Worker
bridge responses keep the legacy `arguments` field as `string|null` and expose
the structured codec payload in the additive `arguments_envelope` field. Worker
webhook responses project that envelope into the public `arguments` field so
HTTP clients always receive a codec-tagged payload object.

## Durable Message Stream Authoring API

The first-class v2 inbox/outbox surface is `Workflow\V2\MessageStream`, opened
from `Workflow::messages()`, `Workflow::inbox()`, `Workflow::outbox()`, or
`MessageService::stream()`.

Stable methods:

- `key(): string`
- `cursor(): int`
- `hasPending(): bool`
- `pendingCount(): int`
- `peek(int $limit = 100): Collection`
- `receive(int $limit = 1, ?int $consumedBySequence = null): Collection`
- `receiveOne(?int $consumedBySequence = null): ?WorkflowMessage`
- `sendReference(string $targetInstanceId, ?string $payloadReference = null, MessageChannel|string $channel = MessageChannel::WorkflowMessage, ?string $correlationId = null, ?string $idempotencyKey = null, array $metadata = [], ?DateTimeInterface $expiresAt = null): WorkflowMessage`

`peek()` is non-mutating. `receive()` and `receiveOne()` consume pending inbound
messages and advance the durable cursor; they must be associated with a
positive workflow history sequence, either from the workflow base class or an
explicit runtime/control-plane caller. `sendReference()` stores a payload
reference and routing metadata only; inline payload storage is not part of the
stable contract.

### `VersionMarkerRecorded`

This marker records the result of `Workflow::getVersion()`, `Workflow::patched()`,
or `Workflow::deprecatePatch()` (PHP) and `workflow.get_version()`,
`workflow.patched()`, or `workflow.deprecate_patch()` (Python SDK). The Server and the SDKs
read it by the [rules for every recorded event](#frozen-history-event-wire-formats).
See PHP `Workflow\V2\Support\DefaultWorkflowTaskBridge::applyRecordVersionMarker()`
and Python `durable_workflow.workflow._workflow_state` for the
authoritative emission and replay sites.

`patched(change_id)` and `deprecatePatch(change_id)` / `deprecate_patch(change_id)`
are additive sugar over this same frozen shape. They do not introduce a new
event type: patched markers use `min_supported = -1`, `max_supported = 1`,
and `version = 1`; replaying version `-1` means the workflow reached the patch
site before the patch marker existed.

**Payload shape — frozen:**

| key             | type    | meaning                                   |
| --------------- | ------- | ----------------------------------------- |
| `sequence`      | integer | 1-indexed command sequence inside the task |
| `change_id`     | string  | workflow author's identifier for the versioning point |
| `version`       | integer | version recorded for this `change_id`     |
| `min_supported` | integer | minimum version the author commits to replay |
| `max_supported` | integer | maximum version supported at record time  |

**Matching command wire format (`record_version_marker`) — frozen:**

| key             | type    | meaning                                   |
| --------------- | ------- | ----------------------------------------- |
| `type`          | string  | constant `"record_version_marker"`        |
| `change_id`     | string  | — same semantics as above —               |
| `version`       | integer |                                           |
| `min_supported` | integer |                                           |
| `max_supported` | integer |                                           |

**Evolution rules:**

The numeric version is frozen once per change ID across all three helpers.
Each invocation validates its own supported range and returns its integer,
boolean or void projection. Consistent historical duplicate markers keep
their physical positions and recorded clocks. Their bounds may differ from
each other and from current code, provided each recorded range contains the
same frozen version. Canonical markers require both integer bounds;
inverted ranges, versions outside those bounds and malformed fields are
invalid history rather than supported version decisions.

An existing recorded version, or the legacy default for a pre-marker run,
outside the current authored supported range is a replay compatibility fault.
The embedded engine blocks the affected workflow task with
`version_marker_incompatible_range`; it keeps the original run non-terminal
and preserves its history, version decision and completed work. Restore a
compatible definition, then explicitly repair that run to resume its original
logical task with a new fenced attempt. Repair does not rewrite markers or
resurrect already closed runs. Ordinary application exceptions still produce
their normal application outcome.

The engine's range exception remains catchable as
`Workflow\Exceptions\VersionNotSupportedException`. Its message preserves the
recorded version, change ID and supported bounds. The blocked task retains
those values and the workflow sequence as diagnostic metadata; they do not
extend the frozen marker or command payload above.

- Adding a field is compatible as long as the version decision doesn't
  depend on it: a replayer that doesn't know the field ignores it. A new
  way to decide needs a **second, parallel primitive** with a new
  command/event type name.
- Removing a field follows the
  [rule for every recorded event](#frozen-history-event-wire-formats).
- Changing a field's type (e.g. integer → string) or its semantic
  meaning is a protocol break even if the JSON shape decodes.
- The set of SDKs that read this shape is not limited to the SDKs in
  `repos/*`. Any third-party SDK may be replaying historic runs; the
  wire format is a public protocol, not a private contract between the
  packages in this fleet.

Parity between PHP and Python emission/replay sites is pinned by
`tests/Unit/V2/VersionMarkerWireFormatTest.php` (PHP, in this repo)
and by the canonical fixture it snapshots. Any change to the PHP emit
site that shifts keys, types, or emission order must update the test
and the Python replay site (`repos/sdk-python/src/durable_workflow/workflow.py`)
in the same change.

**Broader history-event taxonomy.** The same freeze-at-stable rule
applies to every `HistoryEventType` case, including schedule audit
events stored in `workflow_schedule_history_events`. Representative PHP
emit-site guards currently cover the replay-critical subset above; until
every producer is source-guarded, treat each documented table row as the
minimum stable wire-format contract and treat
`Workflow\V2\Models\WorkflowHistoryEvent` /
`Workflow\V2\Models\WorkflowScheduleHistoryEvent` rows as the
authoritative persisted shape.

## Signal And Update Payload Decode Failures

Signal and update payload decode failures are operational failures, not
silent replay skips. When v2 decodes a persisted signal/update history
payload or a queued signal/update command payload, the worker logs a
`Workflow payload decode failed.` warning with workflow-scoped context:
`workflow_id`, `run_id`, `event_id` or `workflow_command_id`,
`signal_name` or `update_name`, `codec`, `exception_type`, a fixed
`codec_error`, and the history sequence when known. Decode diagnostics
omit payload bytes and the decoder's original message and cause.

The default policy is fail-visible: replay surfaces
`Workflow\V2\Exceptions\WorkflowPayloadDecodeException`, and worker
execution records the failure through the normal workflow/update failure
path rather than dropping the signal or update. Hosts that need a
drop-or-DLQ policy should implement that outside the replay decoder so the
durable history still records that the payload was malformed.

## Changing this list

Any pull request that removes a class from the list, changes a signature
on a class in the list, or narrows a return type must either be shipped
in a major version, or promote the class to a `Contracts\*` interface in
the same change. Reviewers should treat unmotivated removals from this
list as a breaking change.

### Occurrence deadlines (worker protocol 1.22)

A runtime advertising `condition_wait_occurrence_deadline` accepts the optional
`deadline_policy: "occurrence"` and
`condition_wait_timeout_budget_seconds` fields on `open_condition_wait`.
The original budget is distinct from the physical open's remaining
`timeout_seconds`; every open of one run/occurrence/key/fingerprint chain keeps
the same policy and original budget. The first open's remaining timeout equals
its full budget. The runtime owns the anchor A, records
`occurrence_deadline_at`, and uses the first timer's exact stored `fire_at` for
every reopen, including an already-due A. It does not fire inline or stamp a
fictitious earlier dispatch time.

Protocol 1.22 describes this additive command/history metadata. Existing request
versions retain their support; this extension adds no new request-version floor
above occurrence identity's 1.17 floor. Writers must observe the runtime
capability before opting in. A recorded legacy chain stays legacy, and a
recorded anchored chain keeps its policy even if the current advertisement
changes. This does not opt grouped waits into the feature. The embedded runner
continues its existing waiting behavior; the opt-in changes command application
for callers that explicitly request this runtime capability.

The entire completion rolls back on `condition_wait_occurrence_mismatch`,
`condition_wait_occurrence_timed_out` or `condition_wait_anchor_unavailable`,
including earlier sibling commands and signal application. Unknown or malformed
policy metadata refuses validation. A missing anchor never starts a fresh
budget. Commands without the policy keep their existing per-open semantics.
