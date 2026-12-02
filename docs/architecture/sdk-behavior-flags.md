# Durable SDK behavior flags

This proposed contract lets an SDK change its execution semantics while
preserving decisions in histories written by older workers. A flag ID names a
specific behavior in an SDK-owned namespace. Once written, an ID keeps that
meaning for the lifetime of every history that contains it.

## Activation boundary

An eligible worker can propose new flag IDs in a workflow task completion.
The producer commits the additions and the logical task boundary atomically
with that completion. A rejected completion contributes no flags. A flag is
recorded once per run and applies to each logical task after the task that
recorded it. Continue-as-new starts a fresh run with its own flag history.

The emitting task uses the set inherited at its start. Every attempt of that
task uses the same set, including work after a retained checkpoint. A new
physical task ID or a resumed continuation within the same logical task does
not advance the activation boundary. The next logical task sees the new set,
including when its claim is carried in the completion response.

| Turn | Effective set when it executes or replays |
| --- | --- |
| A task before the emitting task | Flags committed by earlier logical tasks. |
| The emitting task, including its retries and checkpoints | The set at that task's start. |
| The following task and later tasks of that run | The previous set plus the committed additions. |

Persist activation as a new history event that identifies the logical task
boundary. Replay and export/import use that boundary to reconstruct the
effective set. Worker configuration, current time, and current SDK defaults
have no effect on a recorded turn. Existing histories without an activation
use the legacy path. Read-only replay does not author flags.

## Compatibility during rollout

Expose reader and authoring support through the worker protocol. Operators
deploy readers before enabling authors. An envelope-aware reader that lacks a
recorded ID gives up the current claim with a recoverable unsupported-flag
result. The producer keeps the logical task pending for a compatible worker
and preserves the run and its committed history. If no compatible worker is
live, report why the task is pending.

The matching role protects readers that predate the activation envelope by
filtering them before delivery of a flag-bearing task. Apply this rule to
ordinary and carried claims and to read paths that replay run history, such
as queries and validation. Offline replay reports the unsupported flag when
it cannot reconstruct the behavior. A flag-aware reader keeps support for a
recorded ID as long as it may be asked to replay histories containing it.

## Required conformance cases

| Setup and action | Expected outcome |
| --- | --- |
| Propose a new flag in a completion that the producer refuses. | The flag is absent on the retry and the next task. |
| Resume the emitting task after a retained checkpoint or as a new physical attempt. | Both resumes use the inherited set. A successful completion records the flag exactly once. |
| Commit an activation and receive an ordinary or carried next claim. | The next task sees the new set in either delivery path. |
| Replay the emitting and following tasks from an exported bundle. | Offline replay and a supported import reconstruct the same task boundaries and flag sets. |
| Roll back to a reader that understands the envelope but lacks the recorded flag. | It releases the claim through the unsupported-flag result. A compatible worker resumes the same logical work and the run remains open until it executes. |
| Poll for a flagged run with a reader that predates this capability. | The flagged task remains available to compatible pollers. Ordinary legacy work can still proceed. |
| Continue as new after recording a flag. | The predecessor still replays its flag. The successor derives its own set from its own history. |
