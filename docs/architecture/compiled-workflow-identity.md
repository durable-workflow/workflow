# Definition and condition identity for compiled SDKs

This proposed contract gives a compiled SDK an authored identity that stays
stable across equivalent rebuilds. It uses the existing registration and
history fields.

## Workflow definitions

An SDK that uses authored revisions supplies `revision:v1:<revision>` in
`workflow_definition_fingerprints` for the workflow type it registers.
`<revision>` is one to 128 case-sensitive ASCII letters, digits, dots,
underscores, or hyphens. Its first character is a letter or digit. Its scope
is the workflow type. The same definition supplies the same identity for
offline replay. Equivalent rebuilds and moves keep the revision. An authored
change to the workflow's replay contract uses a new revision. Existing
fingerprint formats, including embedded `sha256:` and `sha256-tokens:`, retain
their meaning.

The server treats the value as an opaque string for matching. A start can
record the eligible cohort's agreed fingerprint in `WorkflowStarted` with
`workflow_definition_fingerprint_source: worker`. A disagreeing cohort leaves
the start without a definition pin.
For a worker-pinned run, a live matching poller takes precedence. If no
eligible match is live, an eligible replacement that can validate entry
arguments may claim and attempt replay. History still determines replay
compatibility. Register a changed revision with a new `worker_id` while the
previous registration is active.

Native's history export preserves the recorded fingerprint for native starts
and runs imported from supported embedded V2 bundles. Use Native 3.34.0 or
later to claim an imported task. A Native export is the artifact for
inspection and SDK offline replay. Live import takes an embedded V2 bundle.

## Condition waits

The worker supplies three independent identities:

| Field | Meaning |
| --- | --- |
| `condition_key` | An authored label for the condition in the workflow definition. Use one to 191 characters. |
| `condition_definition_fingerprint` | The condition predicate revision. An authored revision can use the same `revision:v1:<revision>` spelling, scoped to this condition and within the 191-character wire limit. Update it when the predicate changes. |
| `condition_wait_occurrence_id` | The SDK's deterministic identity for one logical call in this run. Use a stable encoding of the logical branch path and the branch-local ordinal across all condition waits. |

The root branch has a fixed path. For each nested parallel group, extend the
parent path with that group's logical occurrence and the child's authored
position. Allocate the condition ordinal once at first entry to the logical
call. Repeated loop passes get different ordinals. Sibling branches get
different paths. Lease attempts, task IDs and runtime scheduling have no role
in the encoding. The predicate revision and condition key have no role either.

At a historical occurrence, the SDK compares both the recorded condition key
and predicate revision before issuing a new open. A difference is a replay
mismatch for that occurrence. Use the SDK check for every reopen, including
the ordinary reopen without a deadline policy. Native's negotiated occurrence
deadline adds a producer-side check for the same fields. A false wake or an
uncommitted attempt reuses the logical occurrence. A reopen keeps the original
deadline semantics and sends the remaining timeout when required. The
producer's `condition_wait_id` continues to identify its physical wait. Keep existing occurrence bytes when
replaying old histories. Histories that lack the field retain their existing
per-open semantics.

See the [Native occurrence contract](https://github.com/durable-workflow/server/blob/main/docs/contracts/condition-wait-occurrences.md)
for producer behavior on an idempotent open or a false wake. The compiled SDK
fixture checks occurrence identity on sibling branches with the same label.
Native qualification exercises its supported wait shapes.

## Required conformance cases

| Setup and action | Expected outcome |
| --- | --- |
| Register and start a workflow before and after an equivalent rebuild. | Both builds advertise the same revision. The start and export preserve it. |
| Register a deliberate revision alongside the original worker, then remove the matching worker. | A pinned run prefers the original while it is live. An eligible entry-validating replacement can attempt replay after it leaves. A start with a disagreeing cohort has no definition pin. |
| Import an embedded V2 bundle into Native 3.34.0 or later, claim the restored task, and export the run through Native. | The claim uses the existing pinning rules. The revision remains intact in the claim and the Native export. |
| Repeat a condition in a loop and use the same label on parallel branches in the compiled SDK fixture. | Each logical wait has a separate occurrence. Cold and offline replay reconstruct those occurrences. |
| Reopen after a false wake or replay after retrying a task. | The occurrence and original deadline are preserved. |
| Change the predicate or label at a recorded occurrence. | Replay reports the mismatch at that occurrence. |
