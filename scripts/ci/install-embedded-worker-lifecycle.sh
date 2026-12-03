#!/usr/bin/env bash

set -euo pipefail

source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
: "${WORKFLOW_LIFECYCLE_VERSION:?Set the published Workflow version}"
: "${WORKFLOW_LIFECYCLE_REFERENCE:?Set the published Workflow commit}"
: "${WORKFLOW_LIFECYCLE_LARAVEL_VERSION:?Set the Laravel framework version}"
: "${WORKFLOW_LIFECYCLE_EVIDENCE_DIR:?Set a new lifecycle evidence directory}"

php -r 'exit(extension_loaded("pcntl") && extension_loaded("pdo_sqlite") ? 0 : 1);'
work=$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/workflow-lifecycle-install.XXXXXX")
trap 'rm -rf -- "$work"' EXIT
export COMPOSER_CACHE_DIR="$work/cache"

composer create-project 'laravel/laravel:12.*' "$work/app" \
    --no-install --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
cd "$work/app"
composer require "laravel/framework:=$WORKFLOW_LIFECYCLE_LARAVEL_VERSION" \
    "durable-workflow/workflow:=$WORKFLOW_LIFECYCLE_VERSION" \
    --update-no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
composer check-platform-reqs --no-dev

archive_digest() {
    local archives=("$COMPOSER_CACHE_DIR/files/$1/"*.zip)
    if [[ "${#archives[@]}" != 1 || ! -f "${archives[0]}" ]]; then
        printf 'Expected one installed distribution archive for %s.\n' "$1" >&2
        return 1
    fi
    sha256sum -- "${archives[0]}" | cut -d ' ' -f 1
}

WORKFLOW_LIFECYCLE_WORKFLOW_ARCHIVE_SHA256=$(archive_digest durable-workflow/workflow)
WORKFLOW_LIFECYCLE_LARAVEL_ARCHIVE_SHA256=$(archive_digest laravel/framework)
export WORKFLOW_LIFECYCLE_WORKFLOW_ARCHIVE_SHA256 WORKFLOW_LIFECYCLE_LARAVEL_ARCHIVE_SHA256
export WORKFLOW_LIFECYCLE_APP="$work/app"
bash "$source_dir/embedded-worker-lifecycle-smoke.sh"
