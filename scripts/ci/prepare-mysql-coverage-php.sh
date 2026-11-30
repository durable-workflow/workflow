#!/usr/bin/env bash
# Container commands expand their own variables.
# shellcheck disable=SC2016
set -euo pipefail
umask 077

root="$(cd "$(dirname "$(realpath -- "$0")")/../.." && pwd -P)"
# shellcheck source=scripts/ci/release-php-container-common.sh
source "$root/scripts/ci/release-php-container-common.sh"

[[ "$#" == 0 ]]
staged_environment=$(mktemp "${RUNNER_TEMP:?}/workflow-mysql-coverage-environment.XXXXXX")
trap 'unlink "$staged_environment"' EXIT
# Both coverage producers use the same pinned PHP, tools, PCOV and phpredis.
GITHUB_ENV="$staged_environment" bash "$root/scripts/ci/coverage-unit-php.sh" prepare
state=$(sed -n 's/^WORKFLOW_COVERAGE_UNIT_PHP_STATE=//p' "$staged_environment")
[[ "$state" == "$RUNNER_TEMP"/workflow-unit-coverage.* && -d "$state" && -O "$state" && ! -L "$state" ]]
container mysql-extension none \
    --mount "type=bind,src=$state/extensions,dst=/extensions" \
    --tmpfs /build:rw,exec,nosuid,nodev,size=72m,mode=1777 \
    --workdir /build --entrypoint /bin/bash "$image" -euc '
        tar -xJf /usr/src/php.tar.xz --strip-components=3 --wildcards "php-*/ext/pdo_mysql/*"
        phpize
        ./configure --with-pdo-mysql=mysqlnd
        make -j1
        install -m 0444 modules/pdo_mysql.so /extensions/pdo_mysql.so
        printf "%s\n" extension=/extensions/pdo_mysql.so > /extensions/mysql.ini
    '
cat "$staged_environment" >> "${GITHUB_ENV:?}"
