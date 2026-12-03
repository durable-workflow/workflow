#!/usr/bin/env bash
set -euo pipefail
umask 077

root="$(cd "$(dirname "$(realpath -- "$0")")/../.." && pwd -P)"
source "$root/scripts/ci/release-php-container-common.sh"
guard_sha256=d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371

select_image() {
    case "$1" in
        8.2) image=docker.io/library/php:8.2.36-cli-bookworm@sha256:0a5ed0098915c11e1db8729b81bdb9a1bf12a998cc5e5b2f9a640afb6104dbe1 ;;
        8.3) ;; # The published-package runtime from the common launcher.
        8.4) image=docker.io/library/php:8.4.28-cli-bookworm@sha256:85da896b3eeb8bcd83fe612e51a529b7d5983a1fab92ef5f63c7ac6e2842fc46 ;;
        *) echo 'Unsupported PHP minor in the upgrade matrix.' >&2; exit 2 ;;
    esac
}

download() {
    curl --fail --silent --show-error --proto '=https' --connect-timeout 8 --max-time 45 "$1" -o "$2"
    check_hash "$3" "$2"
}

database_driver() {
    case "$1" in
        laravel|laravel-source|compensation|compensation-source|release-replay) ;;
        state-machine|state-machine-mysql) printf 'mysql\n' ;;
        state-machine-pgsql) printf 'pgsql\n' ;;
        *) echo 'Unsupported upgrade mode.' >&2; return 2 ;;
    esac
}

stage_libpq() {
    local pool=https://security.debian.org/debian-security/pool/updates/main/p/postgresql-15
    download "$pool/libpq-dev_15.20-0+deb12u1_amd64.deb" "$state/libpq-dev.deb" \
        7b30c074c9372fda5aa822de5d8d9a31c527c8f24c96d5ed5fc2983e065fcd9d
    download "$pool/libpq5_15.20-0+deb12u1_amd64.deb" "$state/libpq5.deb" \
        ac8a72cc33453f75ac605b4f6b8f9febae303b9d9a61255a042a87a7f69ac5c7
    dpkg-deb --extract "$state/libpq-dev.deb" "$state/libpq-packages"
    dpkg-deb --extract "$state/libpq5.deb" "$state/libpq-packages"
    mkdir -p "$state/libpq/lib"
    cp -R "$state/libpq-packages/usr/include/postgresql" "$state/libpq/include"
    install -m 0444 "$state/libpq-packages/usr/lib/x86_64-linux-gnu/libpq.so.5" "$state/libpq/lib/libpq.so.5"
    ln -s libpq.so.5 "$state/libpq/lib/libpq.so"
}

build_state_machine_extensions() {
    local redis_commit=df4fab2de7fc327c54c94a13af2b9542e4fbd720
    local redis_sha256=79ecabd899e50a6efa56d9fc28a987a25d78deecc32fdd0fa9840b1b3d83740e
    local -a database_mount=()
    if [[ "$driver" == pgsql ]]; then
        stage_libpq
        database_mount=(--mount "type=bind,src=$state/libpq,dst=/libpq,readonly")
    fi
    download "https://codeload.github.com/phpredis/phpredis/tar.gz/$redis_commit" "$state/phpredis.tar.gz" "$redis_sha256"
    mkdir "$state/extensions"
    container extensions none "${database_mount[@]}" \
        --mount "type=bind,src=$state/phpredis.tar.gz,dst=/phpredis.tar.gz,readonly" \
        --mount "type=bind,src=$state/extensions,dst=/extensions" \
        --tmpfs /build:rw,exec,nosuid,nodev,size=128m,mode=1777 \
        --workdir /build --entrypoint /bin/bash "$image" -euc '
            extension=pdo_$1
            case "$1" in
                mysql) configure=--with-pdo-mysql=mysqlnd ;;
                pgsql) configure=--with-pdo-pgsql=/libpq ;;
                *) exit 2 ;;
            esac
            mkdir "$extension" redis
            tar -xJf /usr/src/php.tar.xz -C "$extension" --strip-components=3 --wildcards "php-*/ext/$extension/*"
            tar -xzf /phpredis.tar.gz -C redis --strip-components=1 --no-same-owner
            (
                cd "$extension"
                phpize
                ./configure "$configure"
                make -j1
                install -m 0444 "modules/$extension.so" "/extensions/$extension.so"
            )
            (
                cd redis
                phpize
                ./configure --enable-redis
                make -j1
                install -m 0444 modules/redis.so /extensions/redis.so
            )
            printf "%s\n" "extension=/extensions/$extension.so" "extension=/extensions/redis.so" > /extensions/state-machine.ini
        ' bash "$driver"
}

if [[ "${0##*/}" == upgrade-php.sh && "${1:-}" == prepare ]]; then
    [[ "$#" == 3 ]]
    select_image "$2"
    driver="$(database_driver "$3")"
    state="$(mktemp -d "${RUNNER_TEMP:?}/workflow-published-upgrade.XXXXXX")"
    mkdir "$state/bin" "$state/tools" "$state/work" "$state/work/home" "$state/work/cache" "$state/work/tmp"
    printf '%s\n' "$2" > "$state/php-minor"
    printf '%s\n' "$3" > "$state/upgrade-mode"
    download https://getcomposer.org/download/2.10.3/composer.phar "$state/tools/composer.phar" "$composer_sha256"
    download https://security.debian.org/debian-security/pool/updates/main/u/unzip/unzip_6.0-28+deb12u1_amd64.deb \
        "$state/unzip.deb" "$unzip_package_sha256"
    dpkg-deb --extract "$state/unzip.deb" "$state/unzip-extract"
    install -m 0555 "$state/unzip-extract/usr/bin/unzip" "$state/tools/unzip"
    verify_tools
    chmod 0555 "$state/tools/composer.phar"
    ln -s composer.phar "$state/tools/composer"
    ln -s "$(realpath -- "$0")" "$state/bin/php"
    ln -s "$(realpath -- "$0")" "$state/bin/composer"
    docker image inspect "$image" >/dev/null 2>&1 || docker pull --platform linux/amd64 "$image"
    if [[ -n "$driver" ]]; then
        build_state_machine_extensions
    fi
    {
        printf '%s=%s\n' WORKFLOW_PUBLISHED_UPGRADE_PHP_STATE "$state"
        printf '%s=%s\n' COMPOSER_HOME "$state/work/home"
        printf '%s=%s\n' COMPOSER_CACHE_DIR "$state/work/cache"
        printf '%s=%s\n' TMPDIR "$state/work/tmp"
    } >> "${GITHUB_ENV:?}"
    printf '%s\n' "$state/bin" >> "${GITHUB_PATH:?}"
    exit
fi

state="${WORKFLOW_PUBLISHED_UPGRADE_PHP_STATE:?}"
[[ "$state" == "${RUNNER_TEMP:?}"/workflow-published-upgrade.* && -d "$state" && -O "$state" && ! -L "$state" ]]
select_image "$(cat "$state/php-minor")"
mode="$(cat "$state/upgrade-mode")"
driver="$(database_driver "$mode")"
verify_tools
bundle="${COMPOSER_CAFILE:?}"
check_hash "${DW_CI_CA_SHA256:?}" "$bundle"
roots="${COMPOSER_CAPATH:?}"
[[ "${COMPOSER_HOME:?}" == "$state/work/home" && "${COMPOSER_CACHE_DIR:?}" == "$state/work/cache" \
    && "${TMPDIR:?}" == "$state/work/tmp" ]]
mounts=(--mount "type=bind,src=$root,dst=/source,readonly"
    --mount "type=bind,src=$state/work,dst=$state/work"
    --mount "type=bind,src=$bundle,dst=$bundle,readonly"
    --mount "type=bind,src=$roots,dst=$roots,readonly"
    --env "HOME=$COMPOSER_HOME" --env COMPOSER_HOME --env COMPOSER_CACHE_DIR --env TMPDIR
    --env "RUNNER_TEMP=$state/work" --env DW_CI_CA_SHA256 --env SSL_CERT_FILE --env CURL_CA_BUNDLE
    --env GIT_SSL_CAINFO --env COMPOSER_CAFILE --env SSL_CERT_DIR --env GIT_SSL_CAPATH --env COMPOSER_CAPATH)

if [[ -n "$driver" ]]; then
    [[ -d "$state/extensions" ]]
    mounts+=(--mount "type=bind,src=$state/extensions,dst=/extensions,readonly"
        --env PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/extensions)
fi
if [[ "$driver" == pgsql ]]; then
    mounts+=(--mount "type=bind,src=$state/libpq,dst=/libpq,readonly" --env LD_LIBRARY_PATH=/libpq/lib)
fi

guard="$state/tools/verify-composer.php"
case "${0##*/}" in
    php)
        [[ "$#" == 3 && "$1" == "${GITHUB_ACTION_PATH:?}/verify.php" && "$2" == "$state/bin/composer" && "$3" == . ]]
        check_hash "$guard_sha256" "$1"
        install -m 0444 "$1" "$guard"
        container verify none "${mounts[@]}" --workdir /source --entrypoint php "$image" \
            /tools/verify-composer.php /tools/composer.phar /source
        ;;
    upgrade-php.sh)
        [[ "$#" == 1 && "$1" == "$mode" && "${LARAVEL_VERSION:?}" =~ ^(12|13)\.\*$ ]]
        case "$mode" in
            laravel-source) candidate_environment=(--env WORKFLOW_V2_PATH=/source) ;;
            compensation-source|state-machine-mysql|state-machine-pgsql)
                candidate_environment=(--env WORKFLOW_CANDIDATE_PATH=/source) ;;
            release-replay)
                [[ "${WORKFLOW_BASELINE_VERSION:?}" =~ ^2\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
                [[ "${WORKFLOW_CANDIDATE_VERSION:?}" =~ ^2\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
                [[ "${WORKFLOW_BASELINE_REFERENCE:?}" =~ ^[0-9a-f]{40}$ ]]
                [[ "${WORKFLOW_CANDIDATE_REFERENCE:?}" =~ ^[0-9a-f]{40}$ ]]
                [[ -f "$state/work/replay-candidate.zip" && -f "$state/work/replay-candidate-composer.json" ]]
                candidate_environment=(
                    --env WORKFLOW_BASELINE_VERSION --env WORKFLOW_BASELINE_REFERENCE
                    --env WORKFLOW_CANDIDATE_VERSION --env WORKFLOW_CANDIDATE_REFERENCE
                    --env "WORKFLOW_CANDIDATE_ARCHIVE=$state/work/replay-candidate.zip"
                    --env "WORKFLOW_CANDIDATE_MANIFEST=$state/work/replay-candidate-composer.json"
                    --env "WORKFLOW_REPLAY_EVIDENCE_DIR=$state/work/release-replay-evidence"
                )
                if [[ -d "$state/work/replay-predecessor" ]]; then
                    candidate_environment+=(--env "WORKFLOW_REPLAY_RETAINED_DIR=$state/work/replay-predecessor")
                fi
                ;;
            *)
                [[ "${RELEASE_TAG:?}" =~ ^2\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
                candidate_environment=(--env RELEASE_TAG) ;;
        esac
        network=bridge
        service_environment=()
        if [[ -n "$driver" ]]; then
            network="${WORKFLOW_DATABASE_NETWORK:?}"
            if [[ "$network" != "${WORKFLOW_REDIS_NETWORK:?}" \
                || ! "$network" =~ ^(github_network_[a-f0-9]{32}|[a-f0-9]{64})$ ]]; then
                echo 'State machine qualification requires one job service network.' >&2
                exit 2
            fi
            database_host=mysql
            if [[ "$driver" == pgsql ]]; then
                database_host=postgres
            fi
            service_environment=(--env "DB_CONNECTION=$driver" --env "DB_HOST=$database_host" --env REDIS_HOST=redis)
        fi
        timer_qualification="${WORKFLOW_SQLITE_TIMER_QUALIFICATION:-0}"
        [[ "$timer_qualification" == 0 || "$timer_qualification" == 1 ]]
        check_hash "$guard_sha256" "$guard"
        container journey "$network" "${mounts[@]}" "${service_environment[@]}" "${candidate_environment[@]}" --env LARAVEL_VERSION \
            --env "WORKFLOW_SQLITE_TIMER_QUALIFICATION=$timer_qualification" \
            --env "WORKFLOW_QUEUE_QUALIFICATION_EVIDENCE=$state/work/sqlite-queue-qualification.json" \
            --workdir /source --entrypoint /bin/bash "$image" -euc '
                php -r '\''printf("PHP %s\n", PHP_VERSION);'\''
                composer() {
                    php /tools/verify-composer.php /tools/composer.phar "$PWD" >/dev/null || return
                    /tools/composer "$@"
                }
                export -f composer
                if [ "$1" = release-replay ]; then
                    exec /bin/bash /source/scripts/ci/install-embedded-release-replay.sh
                fi
                if [ "$1" = compensation ] || [ "$1" = compensation-source ]; then
                    if [ "$1" = compensation ]; then
                        if php -r '\''exit(version_compare(getenv("RELEASE_TAG"), "2.30.1", "<") ? 0 : 1);'\''; then
                            printf "Release %s predates the whole-rollback preflight; nothing to qualify.\n" "$RELEASE_TAG"
                            exit
                        fi
                        export WORKFLOW_CANDIDATE_VERSION="$RELEASE_TAG"
                    fi
                    exec /bin/bash /source/scripts/ci/compensation-scope-upgrade-smoke.sh
                fi
                if [ "$1" = state-machine ]; then
                    if php -r '\''exit(version_compare(getenv("RELEASE_TAG"), "2.33.0", "<=") ? 0 : 1);'\''; then
                        printf "Release %s is not newer than the 2.33.0 baseline; nothing to qualify.\n" "$RELEASE_TAG"
                        exit
                    fi
                    export WORKFLOW_CANDIDATE_VERSION="$RELEASE_TAG"
                fi
                if [ -n "${DB_CONNECTION:-}" ]; then
                    php -r '\''if (!in_array(getenv("DB_CONNECTION"), PDO::getAvailableDrivers(), true) || phpversion("redis") !== "6.3.0") exit(1);'\''
                    exec /bin/bash /source/scripts/ci/state-machine-upgrade-smoke.sh
                fi
                if [ "$1" = laravel ]; then
                    export WORKFLOW_V2_VERSION="$RELEASE_TAG"
                fi
                exec /bin/bash /source/scripts/ci/laravel-embedded-upgrade-smoke.sh
            ' bash "$1"
        ;;
    *) exit 2 ;;
esac
