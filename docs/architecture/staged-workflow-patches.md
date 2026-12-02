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
patch unready.

| State when making the first decision | Result of `Patched` | Durable action |
| --- | --- | --- |
| Unready | `false` | No marker. The next command uses the same sequence slot. |
| Ready, inactive | `false` | Record `-1` once. |
| Ready, active | `true` | Record `1` once. |

Activation is an explicit operation on the staged change ID. The rollout
authority refuses activation while the queue is unready. Activation becomes
available to new claims after it commits, separately from any build-ID rollout.
The authority also validates readiness before accepting a first marker in a
completion or checkpoint. If readiness was lost, it rejects the write without
committing the marker or its dependent commands. A new attempt can decide based
on its own admission. Existing `Patched` calls for change IDs outside staged
rollout retain their defined behavior.

## Replay and rollback

A committed marker determines the result at its recorded position. Repeated
calls for the same change ID use that decision. A committed historical turn
that took the unmarked legacy branch replays that branch without a marker or a
sequence advance. The worker retains that decision for the run. A patch site
reached for the first time at the live edge uses the policy for the current
claim. History export and import must preserve the evidence needed to make
this distinction during cold replay.

If a worker understands staged patches but lacks support for a marker in the
run, it releases the claim with a distinct worker-incompatibility reason. The
matching role offers the same logical task to a compatible poller. A poller
that released the task becomes eligible again when it reports support for the
missing patch. The run stays nonterminal and the recorded history is preserved.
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
| Cold replay the first case after activation, and start another run that reaches the site for the first time. | The old history retains its unmarked commands and sequence. The new run records one `1` marker. |
| Lose readiness after a claim but before the marker-bearing completion or checkpoint commits. | The write is refused atomically. A new attempt can take the unready branch. |
| Roll back to a worker that understands the protocol but lacks the change ID, then poll with a compatible worker. | The rollback worker releases the same logical task as a worker incompatibility. The compatible worker completes it using the recorded decision, and no run is failed. |
| Poll with a worker that predates the staged-patch protocol when both marked and ordinary runs have ready work. | The old worker can still take compatible work. The marked run remains available to compatible pollers. |
| Export each committed history and replay it offline. | The offline replayer produces the same decisions and command sequence. |
