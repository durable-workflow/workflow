#!/usr/bin/env bash
set -euo pipefail

source "$(dirname "${BASH_SOURCE[0]}")/release-php-container-common.sh"
state="${WORKFLOW_RELEASE_PHP_STATE:?}"
verify_tools
image_id="$(docker image inspect "$image" --format '{{.Id}}')"
container identity none --entrypoint php "$image" -r '
    if (PHP_VERSION !== "8.3.37" || php_ini_loaded_file() !== "/usr/local/etc/php/php.ini-production") {
        throw new RuntimeException("Unexpected release PHP version or INI.");
    }
    foreach (["curl", "openssl", "phar", "mbstring", "dom"] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException("Missing release PHP extension: ".$extension);
        }
    }
    echo json_encode([
        "image" => $argv[1],
        "runtime_id" => $argv[2],
        "php" => PHP_VERSION,
        "binary_sha256" => hash_file("sha256", PHP_BINARY),
        "ini_sha256" => hash_file("sha256", php_ini_loaded_file()),
        "composer_sha256" => hash_file("sha256", "/tools/composer.phar"),
        "unzip_sha256" => hash_file("sha256", "/tools/unzip"),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
' "$image" "$image_id"
