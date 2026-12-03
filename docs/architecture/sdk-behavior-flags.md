# Durable SDK behavior flags

This proposed contract lets an SDK change its execution semantics while
preserving decisions in histories written by older workers. A flag ID names a
specific behavior in an SDK-owned namespace. Once written, an ID keeps that
meaning for the lifetime of every history that contains it.

## Activation boundary

An eligible worker proposes new flag IDs in a completion that closes and
advances its logical task. The producer commits the additions and the logical
task boundary atomically with that completion. Rejected and retained
completions contribute no flags. A flag is recorded once per run and applies
to each logical task after the task that recorded it. Continue-as-new starts
a fresh run with its own flag history.

The emitting task uses the set inherited at its start. A retained checkpoint
can append history while the claim still uses the original task's flag set
and boundary. A new physical attempt or reconstructed claim for the same
logical task uses that original boundary too. The producer commits activation
before materializing a successor claim. The next logical task sees the new
set, including when its claim is carried in the completion response or its
command cursor matches the emitter's. An exact retry after a lost response
recovers the original activation, carried claim and effective set.

| Turn | Effective set when it executes or replays |
| --- | --- |
| A task before the emitting task | Flags committed by earlier logical tasks. |
| The emitting task, including its retries and checkpoints | The set at that task's start. |
| The following task and later tasks of that run | The previous set plus the committed additions. |

Persist activation as a versioned history event that identifies the emitting
logical task and the effective position in history. The proposed
[workflow task turn format](workflow-task-turns.md) carries the boundary.
A cold reader uses that
position even when the original task row and retry chain are unavailable.
Export and supported import preserve the activation event and each affected
logical turn's history start position. The cold reader applies the additions
at the first successor whose start includes the effective position. An
activation accepted by a terminal completion is ordered before the terminal
event. A target that cannot interpret the event refuses a live import before
it creates runnable work. Worker configuration, current time, and current SDK
defaults have no effect on a recorded turn. Existing histories without an
activation use the legacy path. Read-only replay does not author flags.

## Compatibility during rollout

Expose reader and authoring support through the worker protocol. Operators
deploy readers before enabling authors. An envelope-aware reader checks for
unknown IDs before executing the first logical task where they are effective.
It can still replay a history prefix through the emitting task under the
inherited set. An incompatible reader gives up the claim with a recoverable
unsupported-flag result scoped to that task and ID. Under the lease lock,
the producer verifies that the flag is effective for that work and that the
report comes from the registration incarnation that claimed it. The producer
keeps the logical task pending for a compatible worker and excludes that
incarnation for that work. The release preserves the run, committed history
and application retry budget. If no compatible worker is live, report why the
task is pending.

The matching role protects readers that predate the activation envelope by
filtering them before delivery of a flag-bearing task. Apply this rule to
ordinary and carried claims and to read paths that replay run history, such
as queries and validation. An activity continuation running from sticky state
needs the same flag projection and eligibility check. Use ordinary claims for
work that can observe or author flags until the activity continuation path
implements those checks. Offline replay reports the unsupported flag and
logical boundary before executing the first affected turn. Missing or
inconsistent boundary evidence in flag-aware history is a history validity
failure. A flag-aware reader keeps support for a recorded ID as long as it
may be asked to replay histories containing it.

## Required conformance cases

| Setup and action | Expected outcome |
| --- | --- |
| Propose a new flag in a refused completion, then successfully retry without that proposal. | The flag is absent on the retry and the next task. |
| Resume the emitting task after a retained checkpoint or as a new physical attempt. | Both resumes use the inherited set. A successful completion records the flag exactly once. |
| Commit an activation and receive an ordinary or carried next claim. | The next task sees the new set in either delivery path. |
| Flag-aware work reaches an activity continuation that lacks the projection. | The ordinary claim path applies the flag and eligibility rules. |
| Commit activation with a carried claim, lose the response, then retry the exact completion. | The retry returns the original activation and carried claim. The emitting turn still replays under its inherited set. |
| Replay the emitting and following tasks from an exported bundle. | Offline replay and a supported import reconstruct the same task boundaries and flag sets. |
| Replay adjacent turns with the same command cursor and an unknown flag activated between them. | The emitter-only prefix succeeds. A prefix containing the successor reports the flag before invoking workflow code. |
| Roll back to a reader that understands the envelope but lacks the recorded flag. | The reader can replay the prefix through the emitting task. At the first effective task it releases the claim without consuming the run's retries. A compatible worker resumes the same logical work. |
| Attempt an incompatibility release from a different incarnation of the claiming worker ID. | The producer refuses the stale release. The valid claim and its eligibility stay intact. |
| Poll for a flagged run with a reader that predates this capability. | The flagged task remains available to compatible pollers. Ordinary legacy work can still proceed. |
| Continue as new after recording a flag. | The predecessor still replays its flag. The successor derives its own set from its own history. |
