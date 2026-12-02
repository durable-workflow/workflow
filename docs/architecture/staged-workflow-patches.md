# Staged workflow patches

This contract describes proposed behavior for embedded and service workers.

Staging lets operators deploy workflow code that understands a patch before
any run chooses its new branch. A staged decision uses the existing
[`record_version_marker` command](../api-stability.md#versionmarkerrecorded)
with the change ID, the supported range `[-1, 1]`, and version `-1` for the
legacy branch or `1` for the patched branch.

## Readiness and activation

Stage a change ID for a namespace and task queue. A workflow-task poller reports
the change IDs its deployed definitions can replay. Readiness requires at least
one live workflow-task poller and explicit support from every live workflow-task
poller on that queue. A live poller with an absent support declaration keeps the
patch unready. A busy workflow-task poller counts until its registration
expires or it leaves the queue. Exclude activity-only pollers. If a runtime
cannot account for all pollers that can take workflow work, keep the patch
unready.

The producer freezes the decision state when it creates an ordinary or
carried claim for the worker's authenticated namespace and actual queue.
For a change ID configured for staged rollout, missing state means unready.
A retained turn and an exact poll retry keep the original claim's state. A
new claim can use current state for an uncommitted decision.

| State when making the first decision | Result of `Patched` | Durable action |
| --- | --- | --- |
| Unready | `false` | No marker. The next command uses the same sequence slot. |
| Ready, inactive | `false` | Record `-1` once. |
| Ready, active | `true` | Record `1` once. |

Activation is an operator operation scoped to the staged change ID,
namespace, and queue. Attribute it to the authenticated principal. The
rollout authority refuses activation while the queue is unready. Activation
becomes available to new claims after it commits, separately from any
build-ID rollout.
The authority serializes both activation and first-marker commits with changes
that can alter the live cohort, including a stale poller becoming live again.
It checks readiness within the transaction that accepts the activation,
completion or checkpoint. It validates a first marker against the state
bound to the claim. If readiness was lost, it rejects the write without
committing the marker or its dependent commands. Activity continuation uses
ordinary claims until it can carry the same state and apply the same check.
Existing `Patched` calls for change IDs outside staged rollout retain their
defined behavior.

## Replay and rollback

A committed marker determines the result at its recorded position. Repeated
calls for the same change ID use that decision. A committed historical turn
that took the unmarked legacy branch replays that branch without a marker or a
sequence advance. Matching the last recorded command does not finish a
committed logical turn. A patch call at the tail of that turn still records
its legacy decision only in the replay worker's state. The worker retains
that decision when it reaches live work in the same run. A patch site reached
for the first time on an uncommitted turn uses the policy for the current
claim. History export and import must preserve the logical turn boundary
during cold replay.

If a worker understands staged patches but lacks support for a marker in the
run, it releases the claim with a distinct worker-incompatibility reason that
identifies the recorded patch and the leased attempt. Verify the patch and
the claiming registration incarnation under the lease fence. The release
preserves the run, committed history and pending input. The matching role
offers the same logical task to a compatible poller. A later registration
that reports support for the missing patch can become eligible. If no worker
qualifies, the task stays pending and exposes the reason to operators.
The matching role skips pollers that cannot report staged-patch incompatibility
when assigning tasks whose histories already contain a staged marker. A genuine
history mismatch uses the established replay-fault and repair path.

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
| Roll back to a worker that understands the protocol but lacks the change ID. Poll with it again, then register a compatible worker. | The rollback worker releases the claim. Its next polls leave the same logical work pending. The compatible worker completes it using the recorded decision, and no run is failed. |
| Poll with a worker that predates the staged-patch protocol when both marked and ordinary runs have ready work. | The old worker can still take compatible work. The marked run remains available to compatible pollers. |
| Replay an actual command mismatch with a worker that knows the patch. | The existing replay fault requires repair. The task is never reclassified as worker incompatibility. |
| Export each committed history and replay it offline. | The offline replayer produces the same decisions and command sequence. |
