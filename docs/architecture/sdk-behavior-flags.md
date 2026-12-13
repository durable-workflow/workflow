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

### Introduce, enable, and retire a flag

1. Assign a stable ID in the SDK's namespace. Select the behavior from the
   current logical turn's effective set. An embedded engine derives that set
   from its local history and retained turns, using the same boundaries as
   Server. Cover legacy replay, the emitting task, and the first successor
   with fixtures for both the live worker and offline reader.
2. Ship and qualify readers before enabling proposals. Verify that older
   workers can still take ordinary work on a mixed queue and that an
   incompatible reader can release an affected claim for a compatible one.
   In service mode, use the producer's authoring permission to decide when to
   propose the ID. An embedded producer uses its own qualified authoring
   mode and commits the activation with the logical turn.

   **When Native accepts proposals.** Native release builds through 3.56.0
   persist, replay, export and import flags but refuse every proposal. Later
   releases advertise `sdk_behavior_flags_authoring` in discovery
   `worker_protocol.server_capabilities`, separately from the reader, and
   repeat it in a registration response only next to the
   `sdk_behavior_flags_reader` acknowledgement. Propose an ID only while that
   registration's response carries it. Native records a proposal only on an
   advancing completion of a logical turn claimed by the live registration
   that acknowledged the reader. Any other claim gets `409`
   `sdk_behavior_flags_reader_required` and nothing is written.
   Upgrade every worker on the queue to a reader release first: Go SDK
   v0.18.0, PHP SDK 3.54.0, Python SDK 2.46.0, Rust SDK 5.14.0 or later.
3. Retire authoring by stopping proposals for the ID. Keep both replay
   behaviors while supported histories can select either one. Reusing the ID
   would change the meaning of retained activations. Removing a replay branch
   requires verifying that the supported history and rollback window no
   longer reaches it.

### Reader negotiation

The proposed `sdk_behavior_flags_reader` capability requires negotiated
`workflow_task_turns` and worker protocol 1.24 or later. The SDK offers the
reader capability in its registration `capability_manifest`.

```json
{
  "capability_manifest": {
    "sdk_behavior_flags_reader": {
      "supported": true,
      "minimum_protocol_version": "1.24"
    }
  }
}
```

A producer advertises reader negotiation in discovery
`worker_protocol.server_capabilities` and acknowledges an accepted offer in the
registration response `server_capabilities`. It binds the acknowledgement to
that live registration incarnation. Delivery of a snapshot containing an
activation requires the acknowledged capability and a request at the
negotiated version. A replacement registration negotiates independently, even
when it reuses the worker ID.

The acknowledgement means the SDK can parse the activation and the logical turn
boundary, and can report an unsupported effective ID before invoking workflow
code. Authoring retains its separate permission and qualification. The
existing Go v0.17.0 fixture verifies the reader behavior with a timer wake and
a recoverable task failure. Production advertisement requires separate
qualification of registration negotiation and the proposed incompatibility
release below.

### Replay admission

Check the exact history snapshot each delivery can replay. A snapshot that
includes a flag activation requires an acknowledged reader even if the
activation is still ineffective for the emitting turn. The reader derives
which behavior to apply from the recorded logical turn and history start.
For example, a snapshot through the emitter can contain the new event without
requiring the behavior it names. A snapshot starting the successor at that
same history cut applies the new set.

The producer checks eligibility before committing an ordinary or carried
claim, a query assignment, or a validation assignment. The check uses the
same snapshot and registration that the response uses. A paged or recovered
delivery keeps that snapshot and its eligibility requirements. The producer
keeps workers without the acknowledgement eligible for histories without
an activation on the same queue. An activity continuation uses an ordinary
claim while the continuation path lacks this projection and eligibility check.

### Unsupported effective flags

An envelope-aware reader reports an unsupported effective flag before
executing that task's workflow code. On the existing workflow task failure
route, send `sdk_behavior_flag_incompatibility` with the original
`lease_owner`, `workflow_task_attempt`, and `registration_token`. Use the
token returned by the registration that claimed the attempt.

```json
{
  "lease_owner": "go-worker-1",
  "workflow_task_attempt": 2,
  "registration_token": "<claiming registration token>",
  "sdk_behavior_flag_incompatibility": {
    "flag_id": "go.timer-ceil-v1",
    "turn_sequence": 3
  }
}
```

The producer validates the report against the original task attempt and the
live claiming incarnation under the lease lock. It checks that the reported
turn is the claim's logical turn and that the flag is effective for that task.
A mismatched or stale report returns a conflict before changing the claim.

An accepted report ends the delivery, preserves the pending logical task and
its committed history, and leaves the application retry budget intact. The
producer excludes the reporting incarnation for the pending work. Another
eligible reader can resume it. If no compatible reader is live, surface the
capability requirement with the pending work. Query and validation readers
refuse unsupported effective flags before invoking workflow code or admitting
an update. Their refusal leaves the workflow execution lease and retry budget
unchanged.

Offline replay reports the unsupported ID and logical boundary before
executing the first affected turn. Missing or inconsistent boundary evidence
in flag-aware history is a history validity failure. A flag-aware reader keeps
support for a recorded ID as long as it may be asked to replay histories
containing it.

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
| Poll for an activated history with a worker that negotiated turns but omitted the flag reader capability. | Ordinary and carried flagged work stays available to acknowledged readers. The same worker can still take legacy work. |
| Assign a query or validation with a prefix containing the activation, including an emitter-only prefix. | Only acknowledged readers are eligible. The emitter-only reader uses the inherited set without the new ID. |
| Replace a worker registration with one that omits the reader offer, then poll or recover a flagged delivery. | Eligibility is evaluated against the new registration. The previous acknowledgement grants it no flagged work. |
| Refuse a flagged task through the recoverable outcome, then poll again with the same registration. | The reporting incarnation skips that work. A compatible reader reaches the same logical turn with its original application retry budget. |
| Continue as new after recording a flag. | The predecessor still replays its flag. The successor derives its own set from its own history. |
