#!/usr/bin/env bash

set -euo pipefail
umask 077

root=$(cd -- "$(dirname -- "$(realpath -- "$0")")/../.." && pwd -P)
# shellcheck source=release-php-container-common.sh
source "$root/scripts/ci/release-php-container-common.sh"

state="${WORKFLOW_PUBLISHED_UPGRADE_PHP_STATE:?}"
[[ "$state" == "${RUNNER_TEMP:?}"/workflow-published-upgrade.* && -d "$state" && -O "$state" && ! -L "$state" ]]
[[ "$(cat "$state/php-minor")" == 8.3 && "$(cat "$state/upgrade-mode")" == laravel ]]
verify_tools
check_hash d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371 "$state/tools/verify-composer.php"
bundle="${COMPOSER_CAFILE:?}"
roots="${COMPOSER_CAPATH:?}"
check_hash "${DW_CI_CA_SHA256:?}" "$bundle"
[[ "${COMPOSER_HOME:?}" == "$state/work/home" && "${COMPOSER_CACHE_DIR:?}" == "$state/work/cache" \
    && "${TMPDIR:?}" == "$state/work/tmp" ]]

stable='^2\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'
[[ "${WORKFLOW_BASELINE_VERSION:?}" =~ $stable && "${WORKFLOW_CANDIDATE_VERSION:?}" =~ $stable ]]
[[ "${WORKFLOW_BASELINE_REFERENCE:?}" =~ ^[0-9a-f]{40}$ && "${WORKFLOW_CANDIDATE_REFERENCE:?}" =~ ^[0-9a-f]{40}$ ]]
[[ "${LARAVEL_VERSION:?}" =~ ^(12|13)\.\*$ ]]
[[ -f "$state/work/replay-candidate.zip" && -f "$state/work/replay-candidate-composer.json" ]]
retained=()
if [[ -d "$state/work/replay-predecessor" ]]; then
    retained=(--env "WORKFLOW_REPLAY_RETAINED_DIR=$state/work/replay-predecessor")
fi

# Both installations and their isolated copies may share a memory-backed workspace.
container replay bridge \
    --memory 1g --memory-swap 1g \
    --mount "type=bind,src=$root,dst=/source,readonly" \
    --mount "type=bind,src=$state/work,dst=$state/work" \
    --mount "type=bind,src=$bundle,dst=$bundle,readonly" \
    --mount "type=bind,src=$roots,dst=$roots,readonly" \
    --env "HOME=$COMPOSER_HOME" --env COMPOSER_HOME --env COMPOSER_CACHE_DIR --env TMPDIR \
    --env "RUNNER_TEMP=$state/work" --env DW_CI_CA_SHA256 --env SSL_CERT_FILE --env CURL_CA_BUNDLE \
    --env GIT_SSL_CAINFO --env COMPOSER_CAFILE --env SSL_CERT_DIR --env GIT_SSL_CAPATH --env COMPOSER_CAPATH \
    --env WORKFLOW_BASELINE_VERSION --env WORKFLOW_BASELINE_REFERENCE \
    --env WORKFLOW_CANDIDATE_VERSION --env WORKFLOW_CANDIDATE_REFERENCE --env LARAVEL_VERSION \
    --env "WORKFLOW_CANDIDATE_ARCHIVE=$state/work/replay-candidate.zip" \
    --env "WORKFLOW_CANDIDATE_MANIFEST=$state/work/replay-candidate-composer.json" \
    --env "WORKFLOW_REPLAY_EVIDENCE_DIR=$state/work/release-replay-evidence" "${retained[@]}" \
    --workdir /source --entrypoint /bin/bash "$image" -euc '
        composer() {
            php /tools/verify-composer.php /tools/composer.phar "$PWD" >/dev/null || return
            /tools/composer "$@"
        }
        export -f composer
        exec /bin/bash /source/scripts/ci/install-embedded-release-replay.sh
    '
