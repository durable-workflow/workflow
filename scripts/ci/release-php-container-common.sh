#!/usr/bin/env bash

image=docker.io/library/php:8.3.37-cli-bookworm@sha256:ab657f49471efd8ec265ce14ee20a855e19aee3f3ed3c55910528dab9fa3ffd8
composer_sha256=7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6
unzip_package_sha256=1c27c879f4f7f056499c5393d422fd6c77ff6fbfa450c3f91f2f205ca788cc36
unzip_sha256=fa4b862a50784b6630259e50d5c4fd85d59006aa2190b23e840d2747e46f0484

check_hash() {
    printf '%s  %s\n' "$1" "$2" | sha256sum --check --strict --status
}

container() {
    local purpose="$1" network="$2"
    shift 2
    docker run --rm --init --pull=never --platform linux/amd64 --read-only --tmpfs /tmp:rw,nosuid,nodev,size=64m \
        --name "${WORKFLOW_RELEASE_PHP_CONTAINER_PREFIX:-workflow-release-php}-$purpose-$BASHPID" \
        --cpus 1 --memory 512m --pids-limit 96 --network "$network" --cap-drop ALL \
        --security-opt no-new-privileges --user "$(id -u):$(id -g)" \
        --mount "type=bind,src=$state/tools,dst=/tools,readonly" \
        --env PHPRC=/usr/local/etc/php/php.ini-production \
        --env PATH=/tools:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
        "$@"
}

verify_tools() {
    check_hash "$composer_sha256" "$state/tools/composer.phar"
    check_hash "$unzip_sha256" "$state/tools/unzip"
}
