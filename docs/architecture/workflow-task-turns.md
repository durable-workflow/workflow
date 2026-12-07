# Workflow task turns

The SDK behavior flag and staged patch contracts use the same run-local turn
record. `workflow_task_turn` identifies the turn in a live workflow-task claim.
`workflow_task_turns` is the ordered record of turns in replay history and
exports. A claim and a history response for that claim use the same turn
identity. The following is a closed turn.

```json
{"turn_sequence": 7, "history_start_sequence": 31, "history_end_sequence": 35}
```

| Field | Meaning |
| --- | --- |
| `turn_sequence` | Positive run-local ordinal. New tracked runs start at 1. An advancing completion permits the next ordinal. Continue-as-new restarts numbering in its new run. |
| `history_start_sequence` | Inclusive run history cut at the first claim of this turn. Zero identifies an empty history. The cut is stable across a replacement attempt and retained delivery. |
| `history_end_sequence` | Inclusive run history cut at the successful advancing completion. It is `null` while the turn is open. The producer records the integer cut in the same transaction as the completion. |

Complete projections are ordered by consecutive ordinals and have at most one
open turn at the tail. The end of a closed turn is greater than or equal to its
start. The next start is greater than or equal to the previous end. Inputs can
append history between turns. A completion without a history write can close
a turn at its start, and the successor can start at that same position. Neither
the history cut nor the command cursor identifies the turn by itself.

## Producer authority

Create or resume the open turn under the same run and lease authority as the
claim. Serialize claims that can advance the same tracked run. An update can
be admitted or validated while a turn is open. Its execution waits if it
would advance a different turn. A retained checkpoint can write history while
leaving the open turn unchanged. A replacement physical task carries the same
logical turn even when the replaced row is marked complete. A rejected
completion, a lease loss and an incompatibility release leave the turn open.
A read-only query does not create or advance a turn. A successful completion
that advances the workflow
closes exactly one turn, even if no command or event was written. A terminal
workflow completion closes its turn without creating a successor.

Materialize a carried successor after the emitting turn closes, in the same
transaction. An exact completion retry returns the original receipt and
successor projection even if the successor has since advanced. Replaying that
projection grants no lease. Deliver or re-deliver the carried lease only while
it remains valid under the existing lease checks. An admitted exact poll retry
returns the original claim projection. A new attempt for the same turn can
have a later physical claim snapshot. Its original start cut still sets the
inherited flag state. Staged patch readiness follows the separate claim and
commit rules in the [staged patch contract](staged-workflow-patches.md).

An accepted input may appear inside a turn's history range before any turn
applies it. Bind each durable replay-visible application to its applying
`turn_sequence`. `workflow_task_turn_inputs` carries the associations ordered
by `history_sequence`, for example `{ "history_sequence": 4, "turn_sequence": 2 }`.
The history sequence
references the existing portable application event when it exists, or the
input outcome that the workflow applied when the application has no separate
event. The referenced event and turn must exist in the same run. An outcome
may precede its applying turn's start. It must not follow that turn's committed
end. Each reference appears once, even when several turns can see that event.
A producer records the association atomically with the application, including
applications committed by retained checkpoints. History projections and
integrity-protected exports preserve this association alongside the turn
records. Claim metadata for an unapplied input remains separate from the
recorded association.

An executing claim may supply `workflow_task_pending_input` with
`history_sequence` and the current `turn_sequence`. It identifies the
existing outcome or receipt supplying the resume input for that claim.
The reference must be within the claim's history cut and must identify
that input in the same run. The worker may use it to resume the matching
wait in the open turn. A pending reference is carried with its original
claim and is never counted as a committed application. When the history
snapshot already contains the application, the producer sends only the
recorded association. Cold replay uses only the recorded associations.

For a sequential remote activity, the first accepted checkpoint or advancing
completion of the resuming turn binds its terminal outcome. The reference
names the original completion, terminal failure, or timeout event. A retry
that schedules another activity attempt has yet to produce that outcome.
Receiving the resuming claim leaves the input unapplied, and later checkpoints
and completion reuse the recorded association.

A worker stays in the logical turn after it consumes the final recorded
command and only advances at the replay boundary for that turn. A live claim
gives the current turn explicitly. An offline reader selects turns by ordinal
and dispatches recorded applications to their associated turns, including
across empty command ranges. A reader refuses missing or inconsistent
application evidence when a history requires it.

Paginated history for a claim pins the recorded turn view to the same run and
claim history snapshot used for the events. Turn pagination progresses by
ordinal or an equivalent bounded cursor across equal history cuts and pages
with no events. A retained checkpoint can supply a new snapshot for the same
open turn. A page must not include a successor from a later claim's view.

Each continuation page echoes the `task_id`, `workflow_task_attempt`, and
`last_history_sequence` of its snapshot. Every tracked page has
`workflow_task_turns` and `workflow_task_turn_inputs` arrays, including empty
arrays when a stream has no records on that page. `next_history_page_token`
continues until all three streams are exhausted. The reader assembles the
streams before checking references, since a turn or event can arrive on a
different page from its input association. A refresh token starts a new
snapshot for the same attempt. Earlier page tokens keep their original view
while that lease remains valid.

When the worker also negotiates sticky history suffixes, the claim can omit
events through its previously acknowledged cache boundary. Turn records and
input associations still cover the whole claim snapshot. The worker joins
its cached event prefix to the suffix before checking the input references.
A refresh starts with the full event stream so the worker can recover from a
cache miss.

## SDK behavior flags

The negotiated completion proposal is `sdk_behavior_flags`. A successful
advancing completion that adds flags appends one `SdkBehaviorFlagsActivated`
event. Its payload carries `schema_version` (`1`), `turn_sequence`,
`effective_history_sequence`, and `added_sdk_behavior_flags`. The effective
position is the activation event's own run history sequence. It may precede
the turn's end, for example when a terminal event follows it. An accepted
activation belongs to the emitting turn. A replay of that turn uses the flag
set inherited at its start. A successor uses additions committed by earlier
turns whose effective positions are at or before its start. The live claim's
`effective_sdk_behavior_flags` carries that same set. A retained or refused
completion adds no flags. The proposed
[specific reader capability](sdk-behavior-flags.md#reader-negotiation)
is negotiated in addition to logical turns before a flag-bearing snapshot can
be delivered to a worker.

## Negotiation and compatibility

The candidate capability is `workflow_task_turns`, with minimum worker
protocol `1.24`. A qualified producer advertises the capability in cluster
discovery under `worker_protocol.server_capabilities`. A worker offers it in
its registration's `capability_manifest` using `supported: true` and
`minimum_protocol_version: "1.24"`. It uses the existing registration protocol
to make the offer. The producer acknowledges it in the registration response's
`server_capabilities` and selects protocol `1.24` in that response. An
acknowledged worker requests `1.24` for the workflow claim and its history
pages. Claim routing checks the registered capability and the request version
before leasing work that requires turns.

A capable worker can still receive a legacy run. A tracked run's executing
claims carry the open `workflow_task_turn` and its recorded projection. A
read-only replay receives the applicable projection without creating a turn.
Enable tracked assignment only when every workflow claim route, including
carried, sticky and affinity claims, and replaying query and update routes can
honor that distinction. Flag authoring and staged patch rollout retain their
independent capability and readiness checks.

An absent turn projection in a legacy history carries no ordinal evidence.
Never synthesize ordinals from physical task rows, task IDs, event count or
command count. Begin with runs tracked from their first claim. Existing runs
retain legacy behavior until a compatible upgrade path can prove the required
boundary history. If a history requires turns, a missing or inconsistent
projection is invalid. An older reader must be fenced out before receiving
work that depends on the projection.

A client requests the tracked history export with `?schema_version=3`.
It uses the `durable-workflow.v2.history-export` schema name with
`schema_version: 3`. Both `workflow_task_turns` and
`workflow_task_turn_inputs` are arrays covered by bundle integrity, including
when a tracked run has yet to open its first turn. Version 2 remains the
default for untracked runs. An export request for a revision that cannot
represent the selected run returns a conflict.

For a tracked embedded run, use `workflow:v2:history-export RUN_ID --run
--schema-version=3`. The exporter reads the run, history and turn ledger
together. The embedded runtime still requires staged rollout qualification
before enabling new staged decisions.

Export reads the events and both projections from the same snapshot and
preserves gaps in partial or pruned history. If the export has an open turn,
`workflow_task_open_turn` carries its `turn_sequence`, `workflow_task_id`,
and `staged_patch_states`. Bundle integrity and the deduplication key bind
this record together with both projection arrays.

The embedded importer accepts a complete revision 3 history for a terminal
embedded run with closed turns. It copies the turn boundaries and input
applications with the retained history and derives no physical writer for
a closed turn. The restored run can be inspected and exported again.
Embedded execution and redrive of the restored history require a
turn-aware embedded replayer.

On a Native server in qualification mode, an authenticated administrator
can send the revision 3 bundle to `POST /api/workflows/import/history`.
The source must release live leases first. The target checks that the
bundle contains every original event through its history head and restores
the turn ordinals, committed input references, and staged marker provenance
in one transaction. A ready continuation binds to the original open
ordinal and receives a new lease. A staged decision frozen by the source
still requires matching readiness and activation on the destination before
the first marker can commit there. An unsupported target refuses the
revision before creating runnable work. The proposed
[record schema](../../resources/protocol/workflow-task-turn-v1.schema.json) and
[vectors](../../resources/protocol/workflow-task-turn-v1-vectors.json) describe
the candidate format independently of the producer's storage layout.

## Failed-run redrive

Native redrive of a tracked run copies the replayable prefix up to the
failed step. It retains the original command and outcome events needed to
replay that prefix. The successor has its own history sequence numbers.
Rebase the retained turn boundaries and applied input references onto those
numbers and open the turn that authored the failed step. Early inputs that
were already applied in that turn remain applied. After replaying the
prefix, the worker retries the failed step with the turn's original staged
decision state.

The redrive successor preserves the original entry clock in
`WorkflowStarted.replayed_started_at` and advertises that clock through
`replay_clock` with source `redrive_replayed_started_at`. A copied outcome
uses `reused_recorded_at` as its replay time and names the immediate
predecessor in `reused_from_run_id`. A repeated redrive preserves the
original replay times. Readers apply these rules during both live and
offline replay.

A redrive preserves the recorded staged marker and its routing requirement.
Only a worker that can replay the retained history can receive the
successor's task.
