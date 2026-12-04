#!/usr/bin/env bash

set -euo pipefail

fixture="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/embedded-worker-lifecycle" && pwd)"
installed_app="$(realpath "${WORKFLOW_LIFECYCLE_APP:?Set the installed Laravel application}")"
version=${WORKFLOW_LIFECYCLE_VERSION:?Set the installed Workflow version}
reference=${WORKFLOW_LIFECYCLE_REFERENCE:?Set the installed Workflow reference}
evidence=${WORKFLOW_LIFECYCLE_EVIDENCE_DIR:?Set a new lifecycle evidence directory}
workflow_archive=${WORKFLOW_LIFECYCLE_WORKFLOW_ARCHIVE_SHA256:?Set the installed Workflow archive SHA-256}
laravel_archive=${WORKFLOW_LIFECYCLE_LARAVEL_ARCHIVE_SHA256:?Set the installed Laravel archive SHA-256}
[[ "$workflow_archive" =~ ^[0-9a-f]{64}$ && "$laravel_archive" =~ ^[0-9a-f]{64}$ ]]
mkdir -p -- "$(dirname -- "$evidence")"
mkdir -- "$evidence"
evidence="$(realpath "$evidence")"
scratch="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/workflow-lifecycle.XXXXXX")"
worker_pid=
cleanup() {
    if [[ -n "$worker_pid" ]]; then
        kill -KILL "$worker_pid" 2>/dev/null || true
        wait "$worker_pid" 2>/dev/null || true
    fi
    rm -rf -- "$scratch"
}
trap cleanup EXIT

export APP_ENV=testing CACHE_STORE=file QUEUE_CONNECTION=database DW_V2_QUEUE=workflow-v2
export DB_CONNECTION=sqlite DB_URL=
mkdir -p "$scratch/app/EmbeddedLifecycle"
tar -C "$installed_app" --exclude=.env --exclude=.git --exclude=bootstrap/cache/config.php --exclude='storage/logs/*.log' -cf - . |
    tar -C "$scratch" -xf -
cp "$fixture"/Probe{Activity,Workflow}.php "$scratch/app/EmbeddedLifecycle/"
cd "$scratch"
cp .env.example .env
php artisan key:generate --no-interaction --force --quiet
php "$fixture/inspect.php" version "$version" "$reference" > "$evidence/package.json"
if php -r 'exit(version_compare($argv[1], "2.49.0", ">=") ? 0 : 1);' "$version"; then
    export WORKFLOW_LIFECYCLE_REQUIRE_PUBLIC_OBSERVATION=1
fi
if [[ "${WORKFLOW_LIFECYCLE_REQUIRE_PUBLIC_OBSERVATION:-0}" == 1 ]]; then
    php -r 'require "vendor/autoload.php"; if (! class_exists(Workflow\V2\ActivityCancellationObservation::class)) { fwrite(STDERR, "The installed package must expose the public activity cancellation observation.\n"); exit(1); }'
fi

monotonic_ns() {
    php -r 'echo hrtime(true);'
}

seed_activity() {
    php artisan queue:work database --queue=workflow-v2 --once --sleep=1 \
        --timeout=25 --tries=1 --no-interaction --quiet
}

prepare_case() {
    local case=$1
    local case_evidence="$evidence/$case"
    mkdir "$case_evidence"
    export DB_DATABASE="$scratch/$case.sqlite"
    export WORKFLOW_LIFECYCLE_PROBE_DIR="$case_evidence"
    touch "$DB_DATABASE"
    php artisan migrate --force --no-interaction --quiet
    php "$fixture/inspect.php" start "$case"
}

start_worker() {
    local case_evidence=$1
    php artisan queue:work database --queue=workflow-v2 --sleep=1 --timeout=25 --tries=1 \
        --no-interaction --quiet > "$case_evidence/worker.log" 2>&1 &
    worker_pid=$!
}

await_callback() {
    local case_evidence=$1 phase=$2 attempts=0
    until grep -q "\"phase\":\"$phase\"" "$case_evidence/callback.jsonl" 2>/dev/null; do
        kill -0 "$worker_pid"
        if (( ++attempts >= 200 )); then
            printf '%s\n' 'The worker did not reach the callback checkpoint.' >&2
            return 1
        fi
        sleep 0.05
    done
}

await_worker_exit() {
    local attempts=0
    while kill -0 "$worker_pid" 2>/dev/null; do
        if (( ++attempts >= 300 )); then
            printf '%s\n' 'The worker did not exit within the drain window.' >&2
            return 1
        fi
        sleep 0.1
    done
}

run_drain() {
    local case=$1 phase=$2 sent draining exited status=0
    local case_evidence="$evidence/$case"
    prepare_case "$case"
    php "$fixture/inspect.php" start after-drain
    seed_activity
    seed_activity
    php "$fixture/inspect.php" queue > "$case_evidence/queued-before-drain.json"

    start_worker "$case_evidence"
    await_callback "$case_evidence" "$phase"

    sent="$(monotonic_ns)"
    kill -TERM "$worker_pid"
    draining="$(monotonic_ns)"
    touch "$case_evidence/release-$case"
    await_worker_exit
    wait "$worker_pid" || status=$?
    exited="$(monotonic_ns)"
    worker_pid=

    php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/active.json"
    php "$fixture/inspect.php" snapshot after-drain > "$case_evidence/waiting.json"
    php "$fixture/inspect.php" queue > "$case_evidence/queued-after-drain.json"
    php "$fixture/verify-drain.php" "$case_evidence" "$case" "$sent" "$draining" "$exited" "$status" \
        > "$case_evidence/result.json"
}

run_recovery() {
    local case=$1 attempts=0 run_id
    local case_evidence="$evidence/$case" maintenance_pid extra
    export DW_V2_ACTIVITY_TASK_LEASE_SECONDS=3 DW_V2_MATCHING_ROLE_QUEUE_WAKE=false
    prepare_case "$case"
    seed_activity
    start_worker "$case_evidence"
    await_callback "$case_evidence" started

    if [[ "$case" == stale-report ]]; then
        # Keep the original callback alive while ending only its metadata
        # renewal child. The dedicated scheduler must observe natural expiry.
        read -r maintenance_pid extra < "/proc/$worker_pid/task/$worker_pid/children" || [[ -n "$maintenance_pid" ]]
        [[ "$maintenance_pid" =~ ^[0-9]+$ && -z "$extra" ]]
        kill -TERM "$maintenance_pid"
        kill -TERM "$worker_pid"
    else
        kill -KILL "$worker_pid"
        wait "$worker_pid" 2>/dev/null || [[ $? -eq 137 ]]
        worker_pid=
    fi

    php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/after-loss.json"
    run_id="$(php -r 'echo json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["run_id"];' "$case_evidence/after-loss.json")"
    until grep -q '"retry_reason":"lease_expired"' "$case_evidence/after-loss.json"; do
        if (( ++attempts >= 30 )); then
            printf '%s\n' 'The matching role did not repair the expired claim.' >&2
            return 1
        fi
        php artisan workflow:v2:repair-pass --run-id="$run_id" --connection=database --queue=workflow-v2 --json \
            > "$case_evidence/matching.json"
        php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/after-loss.json"
        sleep 0.2
    done

    timeout 25s php artisan queue:work database --queue=workflow-v2 --stop-when-empty --sleep=1 \
        --timeout=20 --tries=1 --no-interaction --quiet > "$case_evidence/replacement.log" 2>&1
    if [[ "$case" == stale-report ]]; then
        php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/before-stale-report.json"
        touch "$case_evidence/release-$case"
        await_worker_exit
        wait "$worker_pid"
        worker_pid=
    fi
    php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/recovered.json"
    php "$fixture/verify-recovery.php" "$case_evidence" "$case" > "$case_evidence/result.json"
}

run_cancellation() {
    local case=cancel-observation case_evidence="$evidence/cancel-observation"
    export DW_V2_ACTIVITY_TASK_LEASE_SECONDS=300 DW_V2_MATCHING_ROLE_QUEUE_WAKE=false
    prepare_case "$case"
    cp "$fixture/observation-budget.json" "$case_evidence/"
    seed_activity
    start_worker "$case_evidence"
    await_callback "$case_evidence" started
    php "$fixture/inspect.php" cancel "$case" > "$case_evidence/request.json"
    await_callback "$case_evidence" request_observed
    kill -TERM "$worker_pid"
    seed_activity
    await_worker_exit
    wait "$worker_pid"
    worker_pid=
    php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/cancelled.json"
    php "$fixture/verify-cancellation.php" "$case_evidence" > "$case_evidence/result.json"
}

run_drain sigterm-drain started
run_drain terminal-report classified_failure
run_recovery expiry
run_recovery stale-report
run_cancellation
php "$fixture/write-receipts.php" "$evidence" "$workflow_archive" "$laravel_archive" > "$evidence/receipt.json"
