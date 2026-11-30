#!/usr/bin/env bash
# Container commands expand their own variables.
# shellcheck disable=SC2016
set -euo pipefail
umask 077

root="$(cd "$(dirname "$(realpath -- "$0")")/../.." && pwd -P)"
# shellcheck source=scripts/ci/release-php-container-common.sh
source "$root/scripts/ci/release-php-container-common.sh"
guard_sha256=d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371
git_sha256=2540879925a6881e3877ff7e3330746ba3027b04edf16a3a12dccd1644c4f32d

download() {
    curl --fail --silent --show-error --proto '=https' --connect-timeout 8 --max-time 45 "$1" -o "$2"
    check_hash "$3" "$2"
}

if [[ "${0##*/}" == coverage-unit-php.sh && "${1:-}" == prepare ]]; then
    [[ "$#" == 1 ]]
    state="$(mktemp -d "${RUNNER_TEMP:?}/workflow-unit-coverage.XXXXXX")"
    mkdir "$state"/{bin,tools,extensions,work} "$state/work"/{project,home,cache,tmp}
    download https://getcomposer.org/download/2.10.3/composer.phar "$state/tools/composer.phar" "$composer_sha256"
    download https://security.debian.org/debian-security/pool/updates/main/u/unzip/unzip_6.0-28+deb12u1_amd64.deb \
        "$state/unzip.deb" "$unzip_package_sha256"
    dpkg-deb --extract "$state/unzip.deb" "$state/unzip-extract"
    install -m 0555 "$state/unzip-extract/usr/bin/unzip" "$state/tools/unzip"
    # The unit suite starts local Git repositories to verify audit and source boundaries.
    download https://deb.debian.org/debian/pool/main/g/git/git_2.39.5-0%2bdeb12u3_amd64.deb \
        "$state/git.deb" 637a85ddd6247fab13bdd0592f2f39aff04ce4dbf0655d3ab553ac359a38ce6f
    dpkg-deb --extract "$state/git.deb" "$state/git-extract"
    install -m 0555 "$state/git-extract/usr/bin/git" "$state/tools/git"
    check_hash "$git_sha256" "$state/tools/git"
    verify_tools
    chmod 0555 "$state/tools/composer.phar"
    ln -s "$(realpath -- "$0")" "$state/bin/php"
    ln -s "$(realpath -- "$0")" "$state/bin/composer"

    download https://codeload.github.com/krakjoe/pcov/tar.gz/e16c08e14da0a74fd19e2e14960382bc8f28292d \
        "$state/pcov.tar.gz" d0740c67136c8a6e3ade0db6cd69e9879d34dcadb35e3a841fb921d2ab6081a1
    download https://codeload.github.com/phpredis/phpredis/tar.gz/df4fab2de7fc327c54c94a13af2b9542e4fbd720 \
        "$state/redis.tar.gz" 79ecabd899e50a6efa56d9fc28a987a25d78deecc32fdd0fa9840b1b3d83740e
    docker image inspect "$image" >/dev/null 2>&1 || docker pull --platform linux/amd64 "$image"
    container extensions none \
        --mount "type=bind,src=$state/pcov.tar.gz,dst=/pcov.tar.gz,readonly" \
        --mount "type=bind,src=$state/redis.tar.gz,dst=/redis.tar.gz,readonly" \
        --mount "type=bind,src=$state/extensions,dst=/extensions" \
        --tmpfs /build:rw,exec,nosuid,nodev,size=128m,mode=1777 \
        --workdir /build --entrypoint /bin/bash "$image" -euc '
            for module in pcov redis; do
                mkdir "$module"
                tar -xzf "/$module.tar.gz" -C "$module" --strip-components=1 --no-same-owner
                (cd "$module"; phpize; ./configure "--enable-$module"; make -j1
                    install -m 0444 "modules/$module.so" "/extensions/$module.so")
            done
            tar -xJf /usr/src/php.tar.xz --strip-components=2 php-8.3.37/ext/pcntl
            (cd pcntl; phpize; ./configure --enable-pcntl; make -j1
                install -m 0444 modules/pcntl.so /extensions/pcntl.so)
            printf "%s\n" extension=/extensions/pcov.so extension=/extensions/redis.so \
                extension=/extensions/pcntl.so > /extensions/coverage.ini
        '
    # Distribution archives omit tests. Start from the tracked job checkout.
    git -C "$root" ls-files -z | tar -C "$root" --null -T - -cf - | tar -xf - -C "$state/work/project"
    {
        printf '%s=%s\n' WORKFLOW_COVERAGE_UNIT_PHP_STATE "$state"
        printf '%s=%s\n' COMPOSER_HOME "$state/work/home"
        printf '%s=%s\n' COMPOSER_CACHE_DIR "$state/work/cache"
        printf '%s=%s\n' TMPDIR "$state/work/tmp"
    } >> "${GITHUB_ENV:?}"
    printf '%s\n' "$state/bin" >> "${GITHUB_PATH:?}"
    exit
fi

state="${WORKFLOW_COVERAGE_UNIT_PHP_STATE:?}"
[[ "$state" == "${RUNNER_TEMP:?}"/workflow-unit-coverage.* && -d "$state" && -O "$state" && ! -L "$state" ]]
verify_tools
check_hash "$git_sha256" "$state/tools/git"
bundle="${COMPOSER_CAFILE:?}"
check_hash "${DW_CI_CA_SHA256:?}" "$bundle"
roots="${COMPOSER_CAPATH:?}"
[[ "${COMPOSER_HOME:?}" == "$state/work/home" && "${COMPOSER_CACHE_DIR:?}" == "$state/work/cache" \
    && "${TMPDIR:?}" == "$state/work/tmp" ]]
guard="$state/tools/verify-composer.php"

coverage_container() {
    local purpose="$1" network="$2"
    shift 2
    docker run --rm --init --pull=never --platform linux/amd64 --read-only \
        --name "${WORKFLOW_RELEASE_PHP_CONTAINER_PREFIX:-workflow-unit-coverage}-$purpose-$BASHPID" \
        --cpus 2 --memory 2g --pids-limit 256 --network "$network" --cap-drop ALL \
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

if [[ "${0##*/}" == php ]]; then
    [[ "$#" == 3 && "$1" == "${GITHUB_ACTION_PATH:?}/verify.php" && "$2" == "$state/bin/composer" && "$3" == . ]]
    check_hash "$guard_sha256" "$1"
    install -m 0444 "$1" "$guard"
    coverage_container verify none --entrypoint php "$image" /tools/verify-composer.php /tools/composer.phar .
    exit
fi

[[ "${0##*/}" == coverage-unit-php.sh && "$#" == 1 && "$1" == run ]]
network="${WORKFLOW_REDIS_NETWORK:?}"
[[ "$network" =~ ^(github_network_[a-f0-9]{32}|[a-f0-9]{64})$ ]]
check_hash "$guard_sha256" "$guard"
coverage_container install bridge --entrypoint /bin/bash "$image" -euc '
    php /tools/verify-composer.php /tools/composer.phar .
    exec php /tools/composer.phar install --prefer-dist --no-progress
'
touch "${GITHUB_STEP_SUMMARY:?}"
coverage_container unit "$network" \
    --mount "type=bind,src=$GITHUB_STEP_SUMMARY,dst=/step-summary" \
    --env GITHUB_STEP_SUMMARY=/step-summary --env COVERAGE_COMMIT --env APP_KEY \
    --env REDIS_HOST=redis --env REDIS_PORT=6379 --env REDIS_PASSWORD= \
    --env DB_CONNECTION=sqlite --env DB_DATABASE=/dev/shm/workflow-coverage.sqlite \
    --env QUEUE_CONNECTION=sync --env QUEUE_FAILED_DRIVER=null --env XDEBUG_MODE=off \
    --entrypoint /bin/bash "$image" -euc '
        git --version
        php -r '\''printf("PHP %s / PCOV %s / Redis %s\n", PHP_VERSION, phpversion("pcov"), phpversion("redis"));
            exit(extension_loaded("pdo_sqlite") && function_exists("pcntl_alarm") && function_exists("posix_kill")
                && phpversion("pcov") === "1.0.12" && phpversion("redis") === "6.3.0" ? 0 : 1);'\''
        touch "$DB_DATABASE"
        export TMPDIR=/dev/shm
        php scripts/ci/run-with-resource-metrics.php --output=build/test-results/coverage-resource-metrics.md \
            -- php -d pcov.enabled=1 -d "pcov.directory=$PWD/src" vendor/bin/phpunit --testdox \
            --coverage-clover=coverage.xml --testsuite unit
        exec php scripts/ci/check-v2-coverage.php --contract=resources/v2-unit-coverage-contract.json \
            --output=build/coverage/unit-coverage-summary.json
    '
