#!/usr/bin/env bash

set -euo pipefail

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
fixture="$root/scripts/ci/embedded-release-replay"
previous_app=$(realpath "${WORKFLOW_BASELINE_APP:?Set WORKFLOW_BASELINE_APP to an installed Laravel fixture}")
candidate_app=$(realpath "${WORKFLOW_CANDIDATE_APP:?Set WORKFLOW_CANDIDATE_APP to an installed Laravel fixture}")
previous_version=${WORKFLOW_BASELINE_VERSION:?Set the immediate previous Workflow version}
candidate_version=${WORKFLOW_CANDIDATE_VERSION:?Set the candidate Workflow version}
previous_reference=${WORKFLOW_BASELINE_REFERENCE:?Set the installed previous package reference}
candidate_reference=${WORKFLOW_CANDIDATE_REFERENCE:?Set the installed candidate package reference}
evidence=${WORKFLOW_REPLAY_EVIDENCE_DIR:?Set a new evidence directory}
retained=${WORKFLOW_REPLAY_RETAINED_DIR:-}
if [[ -n "$retained" ]]; then
  retained=$(realpath "$retained")
fi

mkdir -p "$(dirname -- "$evidence")"
mkdir -- "$evidence"
evidence=$(realpath "$evidence")
scratch=$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/embedded-release-replay.XXXXXX")
cleanup() {
  rm -rf -- "$scratch"
}
trap cleanup EXIT

export APP_ENV=testing CACHE_STORE=file QUEUE_CONNECTION=database DW_V2_QUEUE=workflow-v2
export DB_CONNECTION=sqlite DB_URL=

prepare() {
  local source=$1 target=$2 version=$3 reference=$4 role=$5 archive_sha256=${6:-}
  mkdir -p "$target/app/ReleaseReplay"
  tar -C "$source" --exclude=.env --exclude=.git --exclude=bootstrap/cache/config.php --exclude='storage/logs/*.log' -cf - . |
    tar -C "$target" -xf -
  cp "$fixture"/ReleaseReplayWorkflow.php "$fixture"/ReplayActivity.php \
    "$fixture"/ReplaySecondActivity.php "$fixture"/ReplayFailedChildWorkflow.php "$target/app/ReleaseReplay/"
  cd "$target"
  cp .env.example .env
  php artisan key:generate --no-interaction --force --quiet
  php "$fixture/inspect.php" version "$version" "$reference" "${archive_sha256:-}" > "$evidence/$role-package.json"
}

worker() {
  local output=$1
  timeout 60s bash -ec '
    printf "%s\n" "$$" > "$1"
    exec php artisan queue:work database --queue=workflow-v2 --stop-when-empty \
      --sleep=1 --timeout=20 --tries=3 --no-interaction --quiet
  ' bash "$output"
}

advance_to_restart() {
  local family=$1 output=$2
  php "$fixture/inspect.php" start "$family"
  worker "$output/writer-start.pid"
  if [[ "$family" == signal-wait ]]; then
    php "$fixture/inspect.php" choose "$family"
    worker "$output/writer-signal.pid"
  fi
  if [[ "$family" == update-wait ]]; then
    php "$fixture/inspect.php" approve "$family"
    worker "$output/writer-update.pid"
  fi
  if [[ "$family" == condition-timeout ]]; then
    sleep 2
    worker "$output/writer-timeout.pid"
  fi
  php "$fixture/inspect.php" wait "$family" > "$output/checkpoint.json"
}

verify_offline() {
  local family=$1 bundle=$2 label=$3
  php artisan workflow:v2:replay-verify "$bundle" --strict-warnings --json > "$label-report.json"
  php "$fixture/inspect.php" offline "$family" "$bundle" "$label-report.json" > "$label-outcome.json"
}

capture_history() {
  local identifier=$1 output=$2
  local private_export="$scratch/export.json"
  php artisan workflow:v2:history-export "$identifier" --no-interaction --output="$private_export" > /dev/null
  if grep -Fq -- "$scratch/" "$private_export"; then
    printf 'The history export includes the local application path.\n' >&2
    return 1
  fi
  mv -- "$private_export" "$output"
}

capture_reordered_completion() {
  local database=$1 output=$2
  export DB_DATABASE="$database"
  mkdir -- "$output/controls"
  php "$fixture/inspect.php" replace-completion-result single-activity > "$output/reordered-binding.json"
  php "$fixture/inspect.php" resume single-activity
  capture_history release-replay-single-activity "$output/controls/reorder-after-restart.json"
}

verify_reordered_completion() {
  local database=$1 output=$2 status=0
  export DB_DATABASE="$database"
  php artisan migrate --force --no-interaction --quiet
  php artisan workflow:v2:replay-verify "$output/controls/reorder-after-restart.json" --strict-warnings --json \
    > "$output/reordered-offline-report.json" || status=$?
  test "$status" -eq 1
  php "$fixture/inspect.php" offline-mismatch single-activity "$output/reordered-offline-report.json" \
    "$output/reordered-binding.json" > "$output/reordered-offline.json"
  worker "$output/reordered-worker.pid"
  php "$fixture/inspect.php" live-mismatch single-activity "$output/reordered-binding.json" > "$output/reordered-live.json"
  cmp "$output/reordered-offline.json" "$output/reordered-live.json"
}

qualify() {
  local direction=$1 writer=$2 reader=$3 family=$4
  local output="$evidence/$direction/$family"
  local handoff="$scratch/$direction-$family.sqlite"
  local control="$scratch/$direction-$family-control.sqlite"
  local reordered="$scratch/$direction-$family-reordered.sqlite"
  mkdir -p "$output"
  touch "$handoff"
  export DB_DATABASE="$handoff"
  cd "$writer"
  php artisan migrate --force --no-interaction --quiet
  advance_to_restart "$family" "$output"

  # Both readers start from the same persisted, quiescent workflow prefix.
  php -r '$pdo = new PDO("sqlite:" . getenv("DB_DATABASE")); $pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetchAll();'
  cp "$handoff" "$control"
  if [[ "$family" == single-activity ]]; then
    cp "$handoff" "$reordered"
    capture_reordered_completion "$reordered" "$output"
  fi
  export DB_DATABASE="$control"
  php "$fixture/inspect.php" resume "$family"
  worker "$output/writer-finish.pid"
  php "$fixture/inspect.php" finish "$family" > "$output/writer-live.json"
  capture_history "release-replay-$family" "$output/history.json"
  php "$fixture/project.php" "$output/history.json" "$output/checkpoint.json" > "$output/writer-portable.json"
  verify_offline "$family" "$output/history.json" "$output/writer-offline"

  cd "$reader"
  verify_offline "$family" "$output/history.json" "$output/reader-offline"
  cmp "$output/writer-offline-outcome.json" "$output/reader-offline-outcome.json"

  export DB_DATABASE="$handoff"
  php artisan migrate --force --no-interaction --quiet
  php "$fixture/inspect.php" wait "$family" > "$output/reader-checkpoint.json"
  cmp "$output/checkpoint.json" "$output/reader-checkpoint.json"
  php "$fixture/inspect.php" resume "$family"
  worker "$output/replacement.pid"
  php "$fixture/inspect.php" finish "$family" > "$output/reader-live.json"
  cmp "$output/writer-live.json" "$output/reader-live.json"
  capture_history "release-replay-$family" "$output/reader-history.json"
  php "$fixture/project.php" "$output/reader-history.json" "$output/reader-checkpoint.json" > "$output/reader-portable.json"
  cmp "$output/writer-portable.json" "$output/reader-portable.json"
  test "$(cat "$output/writer-start.pid")" != "$(cat "$output/replacement.pid")"
  if [[ "$family" == single-activity ]]; then
    verify_reordered_completion "$reordered" "$output"
  fi
  printf '%s %s passed offline and restarted-worker replay\n' "$direction" "$family"
}

prepare "$previous_app" "$scratch/previous" "$previous_version" "$previous_reference" previous "${WORKFLOW_BASELINE_ARCHIVE_SHA256:-}"
prepare "$candidate_app" "$scratch/candidate" "$candidate_version" "$candidate_reference" candidate "${WORKFLOW_CANDIDATE_ARCHIVE_SHA256:-}"

families=(single-activity signal-wait condition-timeout update-wait version-marker saga-compensation)
for family in "${families[@]}"; do
  qualify previous-to-candidate "$scratch/previous" "$scratch/candidate" "$family"
  qualify candidate-to-previous "$scratch/candidate" "$scratch/previous" "$family"
done
if [[ -n "$retained" || -n "${WORKFLOW_BASELINE_ARCHIVE_SHA256:-}" || -n "${WORKFLOW_CANDIDATE_ARCHIVE_SHA256:-}" ]]; then
  php "$fixture/retain.php" "$evidence" "$retained"
fi
if [[ -n "$retained" ]]; then
  cd "$scratch/candidate"
  mkdir -- "$evidence/retained-predecessor"
  for family in "${families[@]}"; do
    verify_offline "$family" "$retained/$family.json" "$evidence/retained-predecessor/$family"
  done
  status=0
  php artisan workflow:v2:replay-verify "$retained/controls/reorder-after-restart.json" --strict-warnings --json \
    > "$evidence/retained-predecessor/reordered-offline-report.json" || status=$?
  test "$status" -eq 1
  php "$fixture/inspect.php" offline-mismatch single-activity "$evidence/retained-predecessor/reordered-offline-report.json" \
    "$evidence/previous-to-candidate/single-activity/reordered-binding.json" > "$evidence/retained-predecessor/reordered-offline.json"
  cmp "$evidence/retained-predecessor/reordered-offline.json" "$evidence/previous-to-candidate/single-activity/reordered-offline.json"
fi
(
  cd "$evidence"
  find . -type f -name '*.json' -print0 | sort -z | xargs -0 -r sha256sum > SHA256SUMS
)
