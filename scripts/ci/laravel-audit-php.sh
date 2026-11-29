#!/usr/bin/env bash
set -euo pipefail
umask 077

image=docker.io/library/php:8.4.28-cli-bookworm@sha256:93a0fed307238c5645ccff9d4b87625bd5b96fdfa987e243dab531fd6140bac8
composer_sha256=7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6
verifier_sha256=d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371

check_hash() {
    printf '%s  %s\n' "$1" "$2" | sha256sum --check --strict --status
}

if [[ "${0##*/}" == laravel-audit-php.sh ]]; then
    [[ $# == 1 && "$1" == setup ]] || exit 2
    state="$(mktemp -d "${RUNNER_TEMP:?}/workflow-laravel-audit.XXXXXX")"
    tools="$state/tools"
    mkdir "$tools" "$state/bin"
    curl --fail --silent --show-error --proto '=https' --max-time 45 \
        https://getcomposer.org/download/2.10.3/composer.phar -o "$tools/composer.phar"
    check_hash "$composer_sha256" "$tools/composer.phar"
    chmod 0555 "$tools/composer.phar"
    ln -s composer.phar "$tools/composer"
    ln -s ../tools/composer.phar "$state/bin/composer"
    ln -s "$(realpath -- "$0")" "$state/bin/php"
    docker image inspect "$image" >/dev/null 2>&1 || docker pull --platform linux/amd64 "$image"
    printf 'WORKFLOW_LARAVEL_AUDIT_STATE=%s\n' "$state" >> "${GITHUB_ENV:?}"
    printf '%s\n' "$state/bin" >> "${GITHUB_PATH:?}"
    exit
fi

[[ "${0##*/}" == php ]] || exit 2
state="${WORKFLOW_LARAVEL_AUDIT_STATE:?}"
tools="$state/tools"
bundle="${COMPOSER_CAFILE:?}"
extra_roots="${COMPOSER_CAPATH:?}"
check_hash "$composer_sha256" "$tools/composer.phar"
check_hash "${DW_CI_CA_SHA256:?}" "$bundle"
mounts=()
network=none
case "${1:-}" in
    "${GITHUB_ACTION_PATH:-/unused}/verify.php")
        [[ "$#" == 3 && "$2" == "$state/bin/composer" && "$3" == . ]] || exit 2
        check_hash "$verifier_sha256" "$1"
        mounts+=(--mount "type=bind,src=$1,dst=/verify.php,readonly")
        set -- /verify.php /tools/composer.phar /work
        ;;
    scripts/ci/check-laravel-dependency-security.php)
        if [[ "$#" == 1 ]]; then
            network=bridge
        else
            [[ "$#" == 2 && "$2" == --policy-only ]] || exit 2
        fi
        ;;
    *) exit 2 ;;
esac

docker run --rm --init --pull=never --platform linux/amd64 --network "$network" \
    --name "general-laravel-dependency-audit-$BASHPID" \
    --read-only --tmpfs /tmp:rw,nosuid,nodev,size=128m --cap-drop ALL \
    --security-opt=no-new-privileges --user "$(id -u):$(id -g)" \
    --memory 512m --cpus 1 --pids-limit 96 \
    --mount "type=bind,src=${GITHUB_WORKSPACE:?},dst=/work,readonly" \
    --mount "type=bind,src=$tools,dst=/tools,readonly" \
    --mount "type=bind,src=$bundle,dst=/trusted-ca.pem,readonly" \
    --mount "type=bind,src=$extra_roots,dst=/no-extra-roots,readonly" \
    --env DW_CI_CA_SHA256 --env HOME=/tmp --env COMPOSER_HOME=/tmp/composer \
    --env PHPRC=/usr/local/etc/php/php.ini-production \
    --env PATH=/tools:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    --env SSL_CERT_FILE=/trusted-ca.pem --env CURL_CA_BUNDLE=/trusted-ca.pem \
    --env GIT_SSL_CAINFO=/trusted-ca.pem --env COMPOSER_CAFILE=/trusted-ca.pem \
    --env SSL_CERT_DIR=/no-extra-roots --env GIT_SSL_CAPATH=/no-extra-roots \
    --env COMPOSER_CAPATH=/no-extra-roots --workdir /work "${mounts[@]}" "$image" \
    sh -eu -c 'php -r '\''exit(PHP_VERSION === "8.4.28" ? 0 : 1);'\''; exec php "$@"' php "$@"
