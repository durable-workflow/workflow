#!/usr/bin/env bash

set -euo pipefail

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
: "${WORKFLOW_BASELINE_VERSION:?Set the previously released Workflow version}"
: "${WORKFLOW_CANDIDATE_VERSION:?Set the Workflow candidate version}"
: "${WORKFLOW_CANDIDATE_REFERENCE:?Set the Workflow candidate commit}"
: "${LARAVEL_VERSION:?Set the Laravel version constraint}"
work=$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/workflow-replay-install.XXXXXX")
cleanup() {
  rm -rf -- "$work"
}
trap cleanup EXIT

installed_archive_sha256() {
  local cache
  cache=$(composer config cache-files-dir --absolute)
  local archives=("$cache"/durable-workflow/workflow/*.zip)
  test "${#archives[@]}" -eq 1 && test -f "${archives[0]}" || return 1
  sha256sum "${archives[0]}" | cut -d ' ' -f 1
}

export COMPOSER_CACHE_DIR="$work/previous-cache"
composer create-project "laravel/laravel:$LARAVEL_VERSION" "$work/previous" \
  --no-install --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress

cd "$work/previous"
composer require "laravel/framework:$LARAVEL_VERSION" "durable-workflow/workflow:=$WORKFLOW_BASELINE_VERSION" \
  --update-no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
composer check-platform-reqs --no-dev
WORKFLOW_BASELINE_ARCHIVE_SHA256=$(installed_archive_sha256)
laravel_version=$(php -r '
  require "vendor/autoload.php";
  echo Composer\InstalledVersions::getPrettyVersion("laravel/framework");
')

cp -a "$work/previous" "$work/candidate"
cd "$work/candidate"
export COMPOSER_CACHE_DIR="$work/candidate-cache"
if [[ -n "${WORKFLOW_CANDIDATE_ARCHIVE:-}" ]]; then
  archive=$(realpath "$WORKFLOW_CANDIDATE_ARCHIVE")
  repository=$(php -r '
    [$script, $manifest, $archive, $version, $reference] = $argv;
    $package = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    if (($package["name"] ?? null) !== "durable-workflow/workflow"
        || ($package["extra"]["durable-workflow"]["product-train"] ?? null) !== $version) {
        throw new LogicException("The candidate manifest does not identify the selected Workflow product train.");
    }
    $package["version"] = $version;
    $package["dist"] = [
        "type" => "zip",
        "url" => "file://" . $archive,
        "reference" => $reference,
        "shasum" => sha1_file($archive),
    ];
    echo json_encode(["type" => "package", "package" => $package], JSON_THROW_ON_ERROR);
  ' "${WORKFLOW_CANDIDATE_MANIFEST:?Set the archived candidate composer.json}" "$archive" \
    "$WORKFLOW_CANDIDATE_VERSION" "$WORKFLOW_CANDIDATE_REFERENCE")
  composer config repositories.release-replay-candidate "$repository"
fi

composer require "laravel/framework:=$laravel_version" "durable-workflow/workflow:=$WORKFLOW_CANDIDATE_VERSION" \
  --update-no-dev --no-plugins --no-scripts --prefer-dist --no-interaction --no-progress
composer check-platform-reqs --no-dev
WORKFLOW_CANDIDATE_ARCHIVE_SHA256=$(installed_archive_sha256)
if [[ -n "${archive:-}" ]]; then
  test "$WORKFLOW_CANDIDATE_ARCHIVE_SHA256" = "$(sha256sum "$archive" | cut -d ' ' -f 1)"
fi
actual_laravel_version=$(php -r '
  require "vendor/autoload.php";
  echo Composer\InstalledVersions::getPrettyVersion("laravel/framework");
')
test "$actual_laravel_version" = "$laravel_version"

export WORKFLOW_BASELINE_APP="$work/previous" WORKFLOW_CANDIDATE_APP="$work/candidate"
export WORKFLOW_BASELINE_ARCHIVE_SHA256 WORKFLOW_CANDIDATE_ARCHIVE_SHA256
bash "$script_dir/embedded-release-replay-smoke.sh"
