# Installed embedded worker lifecycle

The build workflow installs the published Workflow and Laravel packages, starts
a real Laravel database queue worker, and validates the emitted receipts with
`conformance/lifecycle/check_receipts.py` from durable-workflow/.github at
`fe82fd46f1c8b10652d28a1e067d2f2a67995631`. Use the workflow's
`embedded_worker_lifecycle` dispatch input to reproduce the CI job. The
artifact contains the receipt, installed package identities, exact distribution
archive digests, SQLite and queue settings, and the individual case observations.

| Shared case | Embedded evidence |
| --- | --- |
| `sigterm_drain` | The original callback commits once and a second ready job keeps its unreserved state. The fixture uses the observed worker exit as an upper bound for the committed report time. |
| `stale_report` | The first callback returns after automatic expiry and a replacement succeeds. Its return leaves the durable state identical, with the replacement's attempt as the only terminal outcome. |
| `cancellation_latency` | The fixture callback polls the public activity cancellation observation when the installed package exposes it. Earlier packages use the embedded activity operator view. The receipt measures the interval from first observed durable delivery to callback stop. |
| `shutdown_expiry` | An embedded supplement kills an already-running callback and proves natural expiry and replacement. The shared case holds a poll reply before the callback starts. |
| `shutdown_deregistration`, `fenced_worker_release` | The Laravel queue has no Native authenticated deregistration or `worker_lost` report. |
| `terminal_report` | An embedded supplement proves drain preserves the recorded exception class and non-retryable flag. The shared case requires a wrapped portable exception code. |

The cancellation callback uses the fixture's `observation-budget.json` on a
dedicated SQLite observation connection. The interval is 50 ms and the
observation request is bounded to 250 ms. The fixture returns inline with zero
additional cleanup allowance. These settings govern the fixture's observation
loop. Workflow's queue connection keeps its installed configuration.

Qualify a release that supplies the public API with
`WORKFLOW_LIFECYCLE_REQUIRE_PUBLIC_OBSERVATION=1` when running
`scripts/ci/install-embedded-worker-lifecycle.sh` for its exact package version.
The cancellation case records the active attempt during a pending request and
its stop after delivery. In `stale_report`, the replacement observes active
authority and the original observes `lease_lost`. The durable outcome remains
the replacement's result.
