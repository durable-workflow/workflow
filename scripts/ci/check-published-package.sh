#!/usr/bin/env sh

# Installs the released package from Packagist into an empty project and checks its version.

set -eu

version="${WORKFLOW_PACKAGE_VERSION:-${GITHUB_REF_NAME:-}}"
version="${version#v}"
composer_trust_verifier="${WORKFLOW_COMPOSER_TRUST_VERIFIER:-}"

if [ -z "$version" ]; then
    echo "WORKFLOW_PACKAGE_VERSION or GITHUB_REF_NAME must name the published version." >&2
    exit 2
fi

project="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/workflow-published-package.XXXXXX")"
trap 'rm -rf "$project"' EXIT HUP INT TERM

verify_project_composer_trust() {
    if [ -n "$composer_trust_verifier" ]; then
        php "$composer_trust_verifier" "$(command -v composer)" "$project"
    fi
}

verify_project_composer_trust
composer --working-dir="$project" init --name=durable-workflow/published-package --no-interaction
verify_project_composer_trust
composer --working-dir="$project" require --no-interaction --no-progress --prefer-dist \
    "durable-workflow/workflow:$version"

PACKAGE_AUTOLOAD="$project/vendor/autoload.php" PACKAGE_VERSION="$version" php -r '
    require getenv("PACKAGE_AUTOLOAD");
    $installed = Composer\InstalledVersions::getPrettyVersion("durable-workflow/workflow");
    if (ltrim((string) $installed, "v") !== getenv("PACKAGE_VERSION")) {
        fwrite(STDERR, "Installed {$installed} instead of ".getenv("PACKAGE_VERSION").".\n");
        exit(1);
    }
    echo "Installed durable-workflow/workflow {$installed}.\n";
'
