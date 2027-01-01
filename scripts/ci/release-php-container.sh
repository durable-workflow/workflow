#!/usr/bin/env bash
set -euo pipefail
umask 077

root="$(cd "$(dirname "$(realpath -- "$0")")/../.." && pwd -P)"
source "$root/scripts/ci/release-php-container-common.sh"
guard_sha256=d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371

download() {
    curl --fail --silent --show-error --proto '=https' --connect-timeout 8 --max-time 45 "$1" -o "$2"
    check_hash "$3" "$2"
}

case "${0##*/}" in
    release-php-container.sh)
        [[ "${1:-}" == setup ]] || exit 2
        state="$(dirname "${COMPOSER_HOME:?}")/php-runtime"
        mkdir "$state" "$state/tools" "$state/bin"
        download https://getcomposer.org/download/2.10.3/composer.phar \
            "$state/tools/composer.phar" "$composer_sha256"
        download https://security.debian.org/debian-security/pool/updates/main/u/unzip/unzip_6.0-28+deb12u1_amd64.deb \
            "$state/unzip.deb" "$unzip_package_sha256"
        dpkg-deb --extract "$state/unzip.deb" "$state/unzip-extract"
        install -m 0555 "$state/unzip-extract/usr/bin/unzip" "$state/tools/unzip"
        verify_tools
        chmod 0555 "$state/tools/composer.phar"
        ln -s composer.phar "$state/tools/composer"
        ln -s "$root/scripts/ci/release-php-container.sh" "$state/bin/php"
        ln -s "$root/scripts/ci/release-php-container.sh" "$state/bin/composer"
        docker image inspect "$image" >/dev/null 2>&1 || docker pull --platform linux/amd64 "$image"
        printf 'WORKFLOW_RELEASE_PHP_STATE=%s\n' "$state" >> "${GITHUB_ENV:?}"
        printf '%s\n' "$state/bin" >> "${GITHUB_PATH:?}"
        exit
        ;;
    php|composer) program="${0##*/}" ;;
    *) exit 2 ;;
esac

state="${WORKFLOW_RELEASE_PHP_STATE:?}"
verify_tools
bundle="${COMPOSER_CAFILE:?}"
roots="${COMPOSER_CAPATH:?}"
: "${DW_CI_CA_SHA256:?}"
network=none
mounts=()
if [[ "$program" == composer ]]; then
    network=bridge
elif [[ "${1:-}" == "${GITHUB_ACTION_PATH:-/unused}/verify.php" || \
        "${1:-}" == "$root/.qualification-control/.github/actions/verify-composer-trust/verify.php" ]]; then
    [[ "$#" -eq 3 && "$2" == "$state/bin/composer" ]]
    check_hash "$guard_sha256" "$1"
    mounts=(--mount "type=bind,src=$1,dst=/verify-composer.php,readonly")
    set -- /verify-composer.php /tools/composer.phar "$3"
fi

trust=()
for variable in DW_CI_CA_SHA256 SSL_CERT_FILE CURL_CA_BUNDLE GIT_SSL_CAINFO COMPOSER_CAFILE \
    SSL_CERT_DIR GIT_SSL_CAPATH COMPOSER_CAPATH REQUESTS_CA_BUNDLE PIP_CERT; do
    if [[ -v "$variable" ]]; then
        trust+=(--env "$variable")
    fi
done

container "$program" "$network" \
    --mount "type=bind,src=$root,dst=$root,readonly" \
    --mount "type=bind,src=$bundle,dst=$bundle,readonly" \
    --mount "type=bind,src=$roots,dst=$roots,readonly" \
    --mount "type=bind,src=${COMPOSER_HOME:?},dst=$COMPOSER_HOME" \
    --mount "type=bind,src=${COMPOSER_CACHE_DIR:?},dst=$COMPOSER_CACHE_DIR" \
    --mount "type=bind,src=${TMPDIR:?},dst=$TMPDIR" \
    --env "HOME=$COMPOSER_HOME" --env COMPOSER_HOME --env COMPOSER_CACHE_DIR --env TMPDIR \
    --env WORKFLOW_AUDIT_AUTOLOAD --env WORKFLOW_AUDIT_EXPECTED_VERSION \
    --env WORKFLOW_AUDIT_OUTPUT --env WORKFLOW_AUDIT_INSTALL_PATH_OUTPUT \
    --workdir "$(pwd -P)" "${mounts[@]}" "${trust[@]}" \
    --entrypoint "$program" "$image" "$@"
