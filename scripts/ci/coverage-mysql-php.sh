#!/usr/bin/env bash
# Container commands expand their own variables.
# shellcheck disable=SC2016
set -euo pipefail
umask 077

root="$(cd "$(dirname "$(realpath -- "$0")")/../.." && pwd -P)"
# shellcheck source=scripts/ci/release-php-container-common.sh
source "$root/scripts/ci/release-php-container-common.sh"
guard_sha256=d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371

if [[ "$#" == 1 && "$1" == prepare ]]; then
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
    exit
fi

[[ "$#" == 1 && "$1" == run ]]
state="${WORKFLOW_COVERAGE_UNIT_PHP_STATE:?}"
[[ "$state" == "${RUNNER_TEMP:?}"/workflow-unit-coverage.* && -d "$state" && -O "$state" && ! -L "$state" ]]
verify_tools
bundle="${COMPOSER_CAFILE:?}"
check_hash "${DW_CI_CA_SHA256:?}" "$bundle"
roots="${COMPOSER_CAPATH:?}"
[[ "${COMPOSER_HOME:?}" == "$state/work/home" && "${COMPOSER_CACHE_DIR:?}" == "$state/work/cache" \
    && "${TMPDIR:?}" == "$state/work/tmp" ]]
network="${WORKFLOW_MYSQL_NETWORK:?}"
[[ "$network" == "${WORKFLOW_REDIS_NETWORK:?}" && "$network" =~ ^(github_network_[a-f0-9]{32}|[a-f0-9]{64})$ ]]
[[ "${WORKFLOW_MYSQL_SHARD:?}" =~ ^([0-9]|[12][0-9])$ ]]
check_hash "$guard_sha256" "$state/tools/verify-composer.php"

feature_container() {
    local purpose="$1" service_network="$2"
    shift 2
    docker run --rm --init --pull=never --platform linux/amd64 --read-only \
        --name "${WORKFLOW_RELEASE_PHP_CONTAINER_PREFIX:-workflow-mysql-coverage}-$purpose-$BASHPID" \
        --cpus 2 --memory 2g --pids-limit 256 --network "$service_network" --cap-drop ALL \
        --security-opt no-new-privileges --user "$(id -u):$(id -g)" --shm-size 512m \
        --tmpfs /tmp:rw,nosuid,nodev,size=128m \
        --mount "type=bind,src=$state/tools,dst=/tools,readonly" \
        --mount "type=bind,src=$state/extensions,dst=/extensions,readonly" \
        --mount "type=bind,src=$state/work,dst=$state/work" \
        --mount "type=bind,src=$state/work/project,dst=$root" \
        --mount "type=bind,src=$bundle,dst=$bundle,readonly" \
        --mount "type=bind,src=$roots,dst=$roots,readonly" \
        --env PHPRC=/usr/local/etc/php/php.ini-production \
        --env PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/extensions \
        --env PATH=/tools:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
        --env "HOME=$COMPOSER_HOME" --env COMPOSER_HOME --env COMPOSER_CACHE_DIR --env TMPDIR \
        --env DW_CI_CA_SHA256 --env SSL_CERT_FILE --env CURL_CA_BUNDLE --env GIT_SSL_CAINFO \
        --env COMPOSER_CAFILE --env SSL_CERT_DIR --env GIT_SSL_CAPATH --env COMPOSER_CAPATH \
        --workdir "$root" "$@"
}

feature_container install bridge --entrypoint /bin/bash "$image" -euc '
    php /tools/verify-composer.php /tools/composer.phar .
    exec php /tools/composer.phar install --prefer-dist --no-progress
'
feature_container tests "$network" \
    --env WORKFLOW_MYSQL_SHARD --env APP_KEY --env DB_PASSWORD \
    --env DB_CONNECTION=mysql --env DB_HOST=mysql --env DB_PORT=3306 --env DB_DATABASE=testbench --env DB_USERNAME=root \
    --env REDIS_HOST=redis --env REDIS_PORT=6379 --env REDIS_PASSWORD= \
    --env CACHE_DRIVER=redis --env CACHE_STORE=redis --env QUEUE_CONNECTION=redis --env QUEUE_FAILED_DRIVER=null --env XDEBUG_MODE=off \
    --entrypoint /bin/bash "$image" -euc '
        php -r '\''printf("PHP %s / PCOV %s / Redis %s\n", PHP_VERSION, phpversion("pcov"), phpversion("redis"));
            exit(extension_loaded("pdo_mysql") && phpversion("pcov") === "1.0.12" && phpversion("redis") === "6.3.0" ? 0 : 1);'\''
        php -r '\''$database = new PDO("mysql:host=mysql;port=3306", "root", getenv("DB_PASSWORD"));
            $database->exec("SET GLOBAL innodb_flush_log_at_trx_commit=2");
            $database->exec("SET GLOBAL sync_binlog=0");
            $database->exec("SET GLOBAL max_connections=500");
            $database->exec("CREATE DATABASE testbench");'\''
        shard=$WORKFLOW_MYSQL_SHARD
        mkdir -p build/test-results
        php scripts/ci/split-feature-tests.php --dir=tests/Feature --shard="$shard" --shards=30 \
            --weights=.github/feature-test-timings.json --weight-profile=mysql \
            --summary="build/test-results/mysql-shard-$shard-summary.txt" > /tmp/mysql-shard-files
        cat /tmp/mysql-shard-files
        cp /tmp/mysql-shard-files "build/test-results/mysql-shard-$shard-files.txt"
        started_at=$(date +%s)
        status=0
        timeout --foreground --kill-after=10s 20m xargs -a /tmp/mysql-shard-files \
            php -d pcov.enabled=1 -d "pcov.directory=$PWD/src" vendor/bin/phpunit \
            --configuration phpunit.feature-coverage.xml --testdox --testsuite feature \
            --coverage-clover "build/test-results/mysql-shard-$shard-coverage.xml" \
            --log-events-text "build/test-results/mysql-shard-$shard-events.log" \
            --log-events-verbose-text "build/test-results/mysql-shard-$shard-events-timed.log" \
            --with-telemetry --log-junit "build/test-results/mysql-shard-$shard.xml" || status=$?
        printf "mysql shard=%s exit=%s elapsed_seconds=%s\n" "$shard" "$status" "$(( $(date +%s) - started_at ))" \
            | tee "build/test-results/mysql-shard-$shard-elapsed.txt"
        if [ -f "build/test-results/mysql-shard-$shard.xml" ]; then
            php scripts/ci/summarize-junit-times.php --input="build/test-results/mysql-shard-$shard.xml" \
                --output="build/test-results/mysql-shard-$shard-timing.md" --csv="build/test-results/mysql-shard-$shard-timing.csv"
        fi
        if [ "$status" -ne 0 ]; then exit "$status"; fi
        if [ "$shard" -eq 0 ]; then
            exec php vendor/bin/phpunit tests/Unit/V2/OperatorDashboardReadBoundsTest.php --fail-on-warning
        fi
    '
