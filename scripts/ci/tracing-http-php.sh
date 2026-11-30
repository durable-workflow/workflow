#!/usr/bin/env bash
set -euo pipefail
umask 077

root="$(cd "$(dirname "$(realpath -- "$0")")/../.." && pwd -P)"
# shellcheck source=scripts/ci/release-php-container-common.sh
source "$root/scripts/ci/release-php-container-common.sh"
image=docker.io/library/php:8.5.13-cli-bookworm@sha256:52ac934e669d8cea13ef07210b68ac79c234889d925753626e7a5ec2b04641b4
otel_commit=273e09e15524ac3fa4f45120c0c2e7674e83ba2d
otel_sha256=70633d40fc27eeaed8e09e30a856dde7ae65e05de56de2dc6b9b0dc68c382156
guard_sha256=d7eea290e04e4eef382cc977584a736b1781b18994c5f462f600c0c47e8c5371

download() {
    curl --fail --silent --show-error --proto '=https' --connect-timeout 8 --max-time 45 "$1" -o "$2"
    check_hash "$3" "$2"
}

if [[ "${0##*/}" == tracing-http-php.sh && "${1:-}" == prepare ]]; then
    [[ "$#" == 1 ]]
    state="$(mktemp -d "${RUNNER_TEMP:?}/workflow-tracing-http.XXXXXX")"
    mkdir "$state"/{bin,tools,extensions,work} "$state/work"/{project,home,cache,tmp}
    download https://getcomposer.org/download/2.10.3/composer.phar "$state/tools/composer.phar" "$composer_sha256"
    download https://security.debian.org/debian-security/pool/updates/main/u/unzip/unzip_6.0-28+deb12u1_amd64.deb \
        "$state/unzip.deb" "$unzip_package_sha256"
    dpkg-deb --extract "$state/unzip.deb" "$state/unzip-extract"
    install -m 0555 "$state/unzip-extract/usr/bin/unzip" "$state/tools/unzip"
    verify_tools
    chmod 0555 "$state/tools/composer.phar"
    ln -s "$(realpath -- "$0")" "$state/bin/php"
    ln -s "$(realpath -- "$0")" "$state/bin/composer"

    download "https://codeload.github.com/open-telemetry/opentelemetry-php-instrumentation/tar.gz/$otel_commit" \
        "$state/opentelemetry.tar.gz" "$otel_sha256"
    docker image inspect "$image" >/dev/null 2>&1 || docker pull --platform linux/amd64 "$image"
    container extensions none \
        --mount "type=bind,src=$state/opentelemetry.tar.gz,dst=/opentelemetry.tar.gz,readonly" \
        --mount "type=bind,src=$state/extensions,dst=/extensions" \
        --tmpfs /build:rw,exec,nosuid,nodev,size=64m,mode=1777 \
        --workdir /build --entrypoint /bin/bash "$image" -euc '
            tar -xzf /opentelemetry.tar.gz --strip-components=2 --no-same-owner --wildcards "*/ext/*"
            phpize
            ./configure --enable-opentelemetry
            make -j1
            install -m 0444 modules/opentelemetry.so /extensions/opentelemetry.so
            printf "%s\n" extension=/extensions/opentelemetry.so > /extensions/opentelemetry.ini
        '
    # Distribution archives omit tests. Copy the tracked checkout for this test job.
    git -C "$root" ls-files -z | tar -C "$root" --null -T - -cf - | tar -xf - -C "$state/work/project"
    {
        printf '%s=%s\n' WORKFLOW_TRACING_HTTP_STATE "$state"
        printf '%s=%s\n' COMPOSER_HOME "$state/work/home"
        printf '%s=%s\n' COMPOSER_CACHE_DIR "$state/work/cache"
        printf '%s=%s\n' TMPDIR "$state/work/tmp"
    } >> "${GITHUB_ENV:?}"
    printf '%s\n' "$state/bin" >> "${GITHUB_PATH:?}"
    exit
fi

state="${WORKFLOW_TRACING_HTTP_STATE:?}"
[[ "$state" == "${RUNNER_TEMP:?}"/workflow-tracing-http.* && -d "$state" && -O "$state" && ! -L "$state" ]]
verify_tools
bundle="${COMPOSER_CAFILE:?}"
check_hash "${DW_CI_CA_SHA256:?}" "$bundle"
roots="${COMPOSER_CAPATH:?}"
[[ "${COMPOSER_HOME:?}" == "$state/work/home" && "${COMPOSER_CACHE_DIR:?}" == "$state/work/cache" \
    && "${TMPDIR:?}" == "$state/work/tmp" ]]
mounts=(--mount "type=bind,src=$state/work,dst=$state/work"
    --mount "type=bind,src=$state/extensions,dst=/extensions,readonly"
    --mount "type=bind,src=$bundle,dst=$bundle,readonly"
    --mount "type=bind,src=$roots,dst=$roots,readonly"
    --workdir "$state/work/project"
    --env PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/extensions --env OTEL_PHP_FIBERS_ENABLED
    --env "HOME=$COMPOSER_HOME" --env COMPOSER_HOME --env COMPOSER_CACHE_DIR --env TMPDIR
    --env DW_CI_CA_SHA256 --env SSL_CERT_FILE --env CURL_CA_BUNDLE --env GIT_SSL_CAINFO
    --env COMPOSER_CAFILE --env SSL_CERT_DIR --env GIT_SSL_CAPATH --env COMPOSER_CAPATH)
guard="$state/tools/verify-composer.php"

if [[ "${0##*/}" == php ]]; then
    [[ "$#" == 3 && "$1" == "${GITHUB_ACTION_PATH:?}/verify.php" && "$2" == "$state/bin/composer" && "$3" == . ]]
    check_hash "$guard_sha256" "$1"
    install -m 0444 "$1" "$guard"
    container verify none "${mounts[@]}" --entrypoint php "$image" /tools/verify-composer.php /tools/composer.phar .
    exit
fi

[[ "${0##*/}" == tracing-http-php.sh && "$#" == 1 && "$1" == qualify ]]
check_hash "$guard_sha256" "$guard"
container install bridge "${mounts[@]}" --entrypoint /bin/bash "$image" -euc '
    php /tools/verify-composer.php /tools/composer.phar .
    php /tools/composer.phar install --prefer-dist --no-progress
    cd .github/tracing-http
    php /tools/verify-composer.php /tools/composer.phar .
    php /tools/composer.phar install --prefer-dist --no-progress --no-plugins --no-scripts
    php /tools/verify-composer.php /tools/composer.phar .
    php /tools/composer.phar audit
'
container test none "${mounts[@]}" --entrypoint /bin/bash "$image" -euc '
    php -r '\''printf("PHP %s / OpenTelemetry %s\n", PHP_VERSION, phpversion("opentelemetry"));
        exit(PHP_VERSION === "8.5.13" && extension_loaded("pdo_sqlite") && phpversion("opentelemetry") === "1.4.2" ? 0 : 1);'\''
    exec php vendor/bin/phpunit --no-configuration --bootstrap .github/tracing-http/bootstrap.php \
        --do-not-record-test-run-history --fail-on-warning --fail-on-skipped \
        tests/Unit/V2/HttpExecutionTracingTest.php tests/Unit/V2/ExporterExecutionTracingTest.php
'
