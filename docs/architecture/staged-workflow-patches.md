# Staged workflow patches

This contract describes proposed behavior for embedded and service workers.

Staging lets operators deploy workflow code that understands a patch before
any run chooses its new branch. A staged decision uses the existing
[`record_version_marker` command](../api-stability.md#versionmarkerrecorded)
with the change ID, the supported range `[-1, 1]`, and version `-1` for the
legacy branch or `1` for the patched branch.

## Readiness and activation

Stage a change ID for a namespace and task queue. A workflow-task poller with
the `staged_workflow_patches` capability reports the exact change IDs its
deployed definitions can replay in `supported_patch_ids`. A pre-capability
registration contributes an empty set. Readiness requires at least one live
workflow-task poller and explicit support from every live workflow-task poller
on that queue. A live poller with an absent support declaration keeps the patch
unready. A busy workflow-task poller counts until its registration expires or
it leaves the queue. Exclude activity-only pollers. If a runtime cannot
account for all pollers that can take workflow work, keep the patch unready.

Native starts use logical turns when `DW_WORKFLOW_TURN_ENROLLMENT` is
enabled, at least one live workflow-task poller serves the queue, and every
live workflow-task poller advertises `workflow_task_turns`. Starts on empty
or mixed queues use the legacy replay format for the life of the run. A
worker can run that format with a staged patch unready and without writing a
staged marker. A pre-capability worker that rejoins can take ordinary work
started while the queue is mixed. Enrolled runs continue to require a
turn-aware worker. Patch readiness still requires the separate change-ID
declaration.

Enrollment defaults off. A Native node with enrollment disabled still serves
existing logical turns. It lists staged changes and refuses stage and
activation requests with `workflow_turn_enrollment_disabled`. Upgrade the
schema and all serving Native nodes before connecting turn-aware workers.
Pausing enrollment on the updated nodes leaves recorded patch decisions
available for replay.

The producer freezes the decision state when it creates an ordinary or
carried claim for the worker's authenticated namespace and actual queue.
For a change ID configured for staged rollout, missing state means unready.
A retained turn and an exact poll retry keep the original claim's state. A
new claim can use current state for an uncommitted decision.

### Registration and claim fields

The `staged_workflow_patches` capability requires the negotiated
`workflow_task_turns` capability. Use their existing discovery, registration
and acknowledgement flow at worker protocol 1.24. A registration that offers
staged patches includes a top-level `supported_patch_ids` array of unique
change IDs. An explicit empty array declares no supported patches. IDs are
nonempty and compare verbatim. Exclude the leading or trailing spaces,
tabs, line breaks, vertical tabs and NUL characters that the marker command
would trim.

A negotiated claim for a tracked run includes
`staged_workflow_patch_state`, containing the current open
`turn_sequence` and a `states` object keyed by configured change ID.
The values are `unready`, `inactive` and `active`. An empty object means
there is no ready staged decision for that claim. An omitted key gives
no authority to write a staged marker. The producer loads the state under
the same authority as the claim and keeps the original snapshot through
retention and an exact poll retry. A worker refuses a snapshot whose
ordinal differs from the claim or that reports readiness for a change ID
it did not declare. A worker does not use a snapshot attached to any other
task or a snapshot received without registration acknowledgement.
The [claim schema](../../resources/protocol/workflow-task-turn-v1.schema.json)
defines the snapshot shape under `stagedPatchState`.

| State when making the first decision | Result of `Patched` | Durable action |
| --- | --- | --- |
| Unready | `false` | No marker. The next command uses the same sequence slot. |
| Ready, inactive | `false` | Record `-1` once. |
| Ready, active | `true` | Record `1` once. |

Activation is an operator operation scoped to the staged change ID,
namespace, and queue. Attribute it to the authenticated principal. The
rollout authority refuses activation while the queue is unready. Activation
becomes available to new claims after it commits, separately from any
build-ID rollout. Activation is permanent for a staged change ID. If a
worker rollback makes the queue unready, a fresh decision follows the
unready row while the activation stays in force for future ready claims.
The authority serializes both activation and first-marker commits with changes
that can alter the live cohort, including a stale poller becoming live again.
It checks readiness within the transaction that accepts the activation,
completion or checkpoint. It validates a first marker against the state
bound to the claim. If readiness was lost, it rejects the write without
committing the marker or its dependent commands. Activity continuation uses
ordinary claims until it can carry the same state and apply the same check.
Existing `Patched` calls for change IDs outside staged rollout retain their
defined behavior.

Native's qualification control plane stages a patch with
`POST /api/task-queues/{queue}/staged-workflow-patches` and activates it with
`POST /api/task-queues/{queue}/staged-workflow-patches/activate`. Both commands
take a JSON object with `change_id`. They use the existing operator or admin
role and the request's resolved namespace. `GET` on the staging route lists
the queue's patches with the current `state`, the permanent `active` flag,
and the authenticated actor and time for staging and activation.

The activation route returns `staged_workflow_patch_not_found` for an
unstaged ID and `staged_workflow_patch_unready` if no workflow poller is live
or any live workflow poller lacks the change ID. Repeating a committed stage
or activation returns its original attribution. A later worker rejoin can
make a patch unready while its permanent activation remains recorded.

## Replay and rollback

A producer adds `staged_workflow_patch: true` to the stored
`VersionMarkerRecorded` payload when it accepts a staged decision. The
producer derives this field from the claim and the rollout authority. The
worker submits the standard version marker command. Preserve the field when
exporting and importing the event so dispatch and claim release can identify
the recorded staged decision. Legacy markers may omit the field.

Query claims for a staged-capable registration carry the logical turns and
committed input applications through the query's history cutoff. An observed
timer or activity outcome awaiting its applying turn leaves the query at the
last committed observation. A query release uses the query task ID,
`query_task_attempt`, lease owner, and registration token with the same
structured incompatibility details. The query stays pending for a
compatible registration.

Pre-admission update validation for a tracked run carries an inline replay
snapshot with `history_events`, `workflow_task_turns`, and
`workflow_task_turn_inputs` at the validation claim's history cut. A retry
of the same live claim returns the same snapshot if new history has arrived.
The validator uses the committed input applications and returns its verdict
with `update_validation_attempt`, `lease_owner`, and `registration_token`.
To release the claim, send the structured incompatibility report to the
validation reject route. A release keeps the same update pending for another
compatible worker and leaves the run's history unchanged. The next claim
gets a new attempt and a fresh snapshot.

A committed marker determines the result at its recorded position. Repeated
calls for the same change ID use that decision. A committed historical turn
that took the unmarked legacy branch replays that branch without a marker or a
sequence advance. Matching the last recorded command does not finish a
committed logical turn. A patch call at the tail of that turn still records
its legacy decision only in the replay worker's state. The worker retains
that decision when it reaches live work in the same run. A patch site reached
for the first time on an uncommitted turn uses the policy for the current
claim. History export and import must preserve the logical turn boundary
during cold replay. The proposed
[workflow task turn format](workflow-task-turns.md) carries the boundary.

If a worker understands staged patches but lacks support for a recorded patch,
it reports a claim release and leaves the workflow task pending. The release
carries `reason: "unsupported_workflow_patch"`, the recorded `change_id`, and
its integer `recorded_version`. It uses the task ID,
`lease_owner` and `workflow_task_attempt` of the active claim, along with
the active worker registration's `registration_token`. Verify the recorded
change and version against the claim's history snapshot and the token against
the claiming incarnation. A release keeps the task ready and excludes that
incarnation from taking it again.

Dispatch this structured reason to the claim-release path before generic
workflow-task failure handling. A transport that requires `type` and `message`
uses type `worker_incompatibility` and message `Worker lacks support for this patch.`
Keep patch details in the structured fields. The reason and text must leave
Native's `blocks_replay` classifier false. In particular,
`version_marker_incompatible_range` remains a replay fault for a known patch
with an incompatible range. A genuine history mismatch uses the established
replay-fault and repair path.

The release preserves the run, committed history and pending input. The
matching role offers the same logical task to a compatible poller. A later
registration that reports support for the missing patch can become eligible.
If no worker qualifies, the task stays pending and exposes the reason to
operators. Apply the capability guard whenever a claim can replay a run with a
staged marker. It covers ordinary, carried, sticky and affinity dispatch, and
replaying query and update tasks. A cached suffix or worker affinity gives no
exception to the guard.

Use version usage to find open runs still using the legacy branch before
deprecating it. Workers need to replay existing `-1` and `1` decisions through
the rollout and any rollback.

## Required conformance cases

| Setup and action | Expected outcome |
| --- | --- |
| Keep an old poller and a staged-capable poller on one queue. Run workflows across the patch site and attempt activation. | Both pollers can complete compatible work. The staged worker returns `false`, history contains no marker, and activation is refused. |
| Drain the old poller. Pass the site on a new run while the patch is inactive, then activate and cold replay that run. | The run records one `-1` marker and continues on the legacy branch during cold replay. Repeated calls create no further markers. |
| After activation, cold replay a run whose committed unmarked turn first reaches the patch site after matching its last recorded command. Revisit the same site on that run's live suffix and reach it from a fresh run. | The historical call and the revisit both return `false` without consuming a sequence slot. Only the fresh run records a `1` marker. |
| Let an unsupported poller join or become live again after a claim but before the marker-bearing completion or checkpoint commits. | The write is refused atomically. A new attempt can take the unready branch. |
| Activate after an inactive claim, retry the exact poll or retain its turn, and take a fresh claim. | The original claim retains the inactive decision. The fresh claim sees activation. |
| Roll back to a worker that understands the protocol but lacks the change ID. Poll with it again, then register a compatible worker. | The rollback worker reports `unsupported_workflow_patch` with the recorded change ID and version. Its next polls leave the same logical work pending. The compatible worker completes it using the recorded decision. The run stays open until ordinary workflow completion and receives no replay-repair or blocked-replay marker. |
| Poll with a worker that predates the staged-patch protocol when both marked and ordinary runs have ready work. | The old worker can still take compatible work. The marked run remains available to compatible pollers. |
| Let a pre-capability worker that holds a sticky or affinity entry become non-live. Record a staged marker, then let that worker rejoin. | The cached worker cannot claim the marked run. A compatible poller gets the task and no replay-repair marker is written. |
| Submit a replaying query to a marked run with a pre-capability worker and a compatible worker available. | The compatible worker handles the query. A worker that receives the query but lacks the patch releases it without a replay fault. |
| Submit a replaying update to a marked run with a pre-capability worker and a compatible worker available. | The update reaches the compatible worker. An incompatibility release leaves the update pending and produces no replay-repair marker. |
| Replay an actual command mismatch with a worker that knows the patch. | The existing replay fault requires repair. The task is never reclassified as worker incompatibility. |
| Export each committed history and replay it offline. | The offline replayer produces the same decisions and command sequence. |
