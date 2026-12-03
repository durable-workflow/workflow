#!/usr/bin/env bash

set -euo pipefail

fixture="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/embedded-worker-lifecycle" && pwd)"
installed_app="$(realpath "${WORKFLOW_LIFECYCLE_APP:?Set the installed Laravel application}")"
version=${WORKFLOW_LIFECYCLE_VERSION:?Set the installed Workflow version}
reference=${WORKFLOW_LIFECYCLE_REFERENCE:?Set the installed Workflow reference}
evidence=${WORKFLOW_LIFECYCLE_EVIDENCE_DIR:?Set a new lifecycle evidence directory}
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

monotonic_ns() {
    php -r 'echo hrtime(true);'
}

seed_activity() {
    php artisan queue:work database --queue=workflow-v2 --once --sleep=1 \
        --timeout=25 --tries=1 --no-interaction --quiet
}

run_drain() {
    local case=$1 phase=$2 sent exited status=0 attempts=0
    local case_evidence="$evidence/$case"
    mkdir "$case_evidence"
    export DB_DATABASE="$scratch/$case.sqlite"
    export WORKFLOW_LIFECYCLE_PROBE_DIR="$case_evidence"
    touch "$DB_DATABASE"
    php artisan migrate --force --no-interaction --quiet
    php "$fixture/inspect.php" start "$case"
    php "$fixture/inspect.php" start after-drain
    seed_activity
    seed_activity
    php "$fixture/inspect.php" queue > "$case_evidence/queued-before-drain.json"

    php artisan queue:work database --queue=workflow-v2 --sleep=1 --timeout=25 --tries=1 \
        --no-interaction --quiet > "$case_evidence/worker.log" 2>&1 &
    worker_pid=$!
    until grep -q "\"phase\":\"$phase\"" "$case_evidence/callback.jsonl" 2>/dev/null; do
        kill -0 "$worker_pid"
        if (( ++attempts >= 200 )); then
            printf '%s\n' 'The worker did not reach the callback checkpoint.' >&2
            return 1
        fi
        sleep 0.05
    done

    sent="$(monotonic_ns)"
    kill -TERM "$worker_pid"
    touch "$case_evidence/release-$case"
    attempts=0
    while kill -0 "$worker_pid" 2>/dev/null; do
        if (( ++attempts >= 300 )); then
            printf '%s\n' 'The worker did not exit within the drain window.' >&2
            return 1
        fi
        sleep 0.1
    done
    wait "$worker_pid" || status=$?
    exited="$(monotonic_ns)"
    worker_pid=

    php "$fixture/inspect.php" snapshot "$case" > "$case_evidence/active.json"
    php "$fixture/inspect.php" snapshot after-drain > "$case_evidence/waiting.json"
    php "$fixture/inspect.php" queue > "$case_evidence/queued-after-drain.json"
    php "$fixture/verify-drain.php" "$case_evidence" "$case" "$sent" "$exited" "$status" \
        > "$case_evidence/result.json"
}

run_drain sigterm-drain started
run_drain terminal-report classified_failure
