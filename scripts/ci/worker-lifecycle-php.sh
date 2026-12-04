#!/usr/bin/env bash

set -euo pipefail
umask 077

root=$(cd -- "$(dirname -- "$(realpath -- "$0")")/../.." && pwd -P)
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
[[ "${WORKFLOW_LIFECYCLE_VERSION:?}" =~ ^2\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
[[ "${WORKFLOW_LIFECYCLE_REFERENCE:?}" =~ ^[0-9a-f]{40}$ ]]
[[ "${WORKFLOW_LIFECYCLE_LARAVEL_VERSION:?}" =~ ^12\.[0-9]+\.[0-9]+$ ]]

mkdir "$state/extensions"
container lifecycle-extensions none \
    --mount "type=bind,src=$state/extensions,dst=/extensions" \
    --tmpfs /build:rw,exec,nosuid,nodev,size=128m,mode=1777 \
    --workdir /build --entrypoint /bin/bash "$image" -euc '
        tar -xJf /usr/src/php.tar.xz --strip-components=2 --wildcards "php-*/ext/pcntl/*"
        cd pcntl
        phpize
        ./configure --enable-pcntl
        make -j1
        install -m 0444 modules/pcntl.so /extensions/pcntl.so
        printf "%s\n" extension=/extensions/pcntl.so > /extensions/lifecycle.ini
    '
container worker-lifecycle bridge \
    --mount "type=bind,src=$root,dst=/source,readonly" \
    --mount "type=bind,src=$state/work,dst=$state/work" \
    --mount "type=bind,src=$state/extensions,dst=/extensions,readonly" \
    --mount "type=bind,src=$bundle,dst=$bundle,readonly" \
    --mount "type=bind,src=$roots,dst=$roots,readonly" \
    --env "HOME=$COMPOSER_HOME" --env COMPOSER_HOME --env COMPOSER_CACHE_DIR --env TMPDIR \
    --env PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/extensions --env "RUNNER_TEMP=$state/work" \
    --env DW_CI_CA_SHA256 --env SSL_CERT_FILE --env CURL_CA_BUNDLE --env GIT_SSL_CAINFO \
    --env COMPOSER_CAFILE --env SSL_CERT_DIR --env GIT_SSL_CAPATH --env COMPOSER_CAPATH \
    --env WORKFLOW_LIFECYCLE_VERSION --env WORKFLOW_LIFECYCLE_REFERENCE --env WORKFLOW_LIFECYCLE_LARAVEL_VERSION \
    --env WORKFLOW_LIFECYCLE_REQUIRE_PUBLIC_OBSERVATION \
    --env "WORKFLOW_LIFECYCLE_EVIDENCE_DIR=$state/work/worker-lifecycle-evidence" \
    --workdir /source --entrypoint /bin/bash "$image" -euc '
        composer() {
            php /tools/verify-composer.php /tools/composer.phar "$PWD" >/dev/null || return
            /tools/composer "$@"
        }
        export -f composer
        exec /bin/bash /source/scripts/ci/install-embedded-worker-lifecycle.sh
    '
