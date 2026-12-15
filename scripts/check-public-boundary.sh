#!/usr/bin/env bash
set -euo pipefail

root="${1:-.}"
cd "$root"

status=0

pattern_from_hex() {
  local hex="$1"
  local output=""
  local byte

  while [[ -n "$hex" ]]; do
    byte="${hex:0:2}"
    hex="${hex:2}"
    output+=$(printf '%b' "\\x$byte")
  done

  printf '%s' "$output"
}

file_patterns=(
  "$(pattern_from_hex 7a6f72706f726174696f6e2f)"
  "$(pattern_from_hex 2f686f6d652f7673636f6465)"
  "$(pattern_from_hex 2f686f6d652f6c61622f776f726b73706163652d6871)"
  "$(pattern_from_hex 5b63726f73732d7265706f2066726f6d20)"
)

metadata_patterns=(
  "${file_patterns[@]}"
  "$(pattern_from_hex 4c6f6f702d49443a)"
  "$(pattern_from_hex 2e746d702f6c6f6f70732f)"
  "$(pattern_from_hex 6c6f6f702d72756e6e6572)"
  "$(pattern_from_hex 4064757261626c652d776f726b666c6f772e6c6f63616c)"
)

pathspec=(
  .
  ':!.git'
  ':!vendor'
  ':!node_modules'
  ':!build'
  ':!dist'
  ':!coverage'
  ':!storage'
  ':!bootstrap/cache'
  ':!public/build'
  ':!var'
)

# Claude project-local settings are personal configuration and must never be
# tracked (durable-workflow/.github#355). Only the path is printed; the file is
# never read.
if git ls-files -z | tr '\0' '\n' | grep -E '(^|/)\.claude/settings\.local\.json$' >&2; then
  printf 'public-boundary: refused tracked .claude/settings.local.json\n' >&2
  status=1
fi

for pattern in "${file_patterns[@]}"; do
  while IFS=: read -r file line _; do
    [[ -n "${file:-}" ]] || continue
    printf 'public-boundary: forbidden file content at %s:%s\n' "$file" "$line" >&2
    status=1
  done < <(git grep -n -I -F -e "$pattern" -- "${pathspec[@]}" || true)
done

# Bare cross-tracker issue references like "#NNN" in customer-facing
# architecture docs and their pinning tests will auto-link to the public
# workflow repo on github.com, exposing internal roadmap numbering and
# producing broken cross-links. Architecture contracts must reason in
# product-facing names (Phase numbers, contract titles) rather than
# private tracker numbers.
issue_link_pathspec=(
  'docs/'
  'tests/Unit/V2/*DocumentationTest.php'
  ':!.git'
)

while IFS=: read -r file line _; do
  [[ -n "${file:-}" ]] || continue
  printf 'public-boundary: forbidden cross-tracker issue reference at %s:%s\n' "$file" "$line" >&2
  status=1
done < <(git grep -n -I -E '#[0-9]{2,4}([^0-9]|$)' -- "${issue_link_pathspec[@]}" || true)

# --- CI image registry guard (begin) ---------------------------------------
# Our CI and automation pull Durable Workflow images from GHCR
# (ghcr.io/durable-workflow/<name>), so Docker Hub pull counts reflect outside
# users and CI is not rate-limited. Docker Hub stays the documented public
# address. Any Docker Hub reference to an image GHCR also publishes fails here
# unless its file is allow-listed below: release push and Docker Hub
# verification paths, and reader-facing files that CI overrides through an
# image variable. Waterline is not on GHCR yet, so it is not matched.
dockerhub_ci_image='(^|[^A-Za-z0-9._/])((docker|index\.docker|registry-1\.docker)\.io/)?durableworkflow/(server|sample-app-devcontainer)([^A-Za-z0-9_-]|$)'
dockerhub_ci_scope=(
  .github
  scripts
  ':(glob)**/*compose*.yml'
  ':(glob)**/*compose*.yaml'
  ':(glob)**/Dockerfile*'
  ':(exclude,glob)**/*.md'
)
dockerhub_ci_allow=()
while IFS=: read -r file line _; do
  [[ -n "${file:-}" ]] || continue
  printf 'public-boundary: CI pulls Durable Workflow images from ghcr.io/durable-workflow, not Docker Hub, at %s:%s\n' "$file" "$line" >&2
  status=1
done < <(git grep -n -I -E -e "$dockerhub_ci_image" -- "${dockerhub_ci_scope[@]}" "${dockerhub_ci_allow[@]}" || true)
# --- CI image registry guard (end) -----------------------------------------

if [[ -n "${PUBLIC_BOUNDARY_GIT_RANGE:-}" ]]; then
  read -r -a rev_args <<< "$PUBLIC_BOUNDARY_GIT_RANGE"
else
  rev_args=(-1 HEAD)
fi

baseline_args=()
if [[ -n "${PUBLIC_BOUNDARY_GIT_BASELINE:-}" ]]; then
  read -r -a baseline_refs <<< "$PUBLIC_BOUNDARY_GIT_BASELINE"

  # Baseline refs represent already-public target history. Commit metadata
  # checks should reject only candidate commits that are not reachable there.
  for baseline_ref in "${baseline_refs[@]}"; do
    baseline_args+=(--not "$baseline_ref")
  done
fi

if mapfile -t commits < <(git rev-list "${rev_args[@]}" "${baseline_args[@]}" 2>/dev/null); then
  for commit in "${commits[@]}"; do
    metadata="$(git show -s --format='%an <%ae>%n%s%n%b' "$commit")"

    for pattern in "${metadata_patterns[@]}"; do
      if grep -Fq -- "$pattern" <<< "$metadata"; then
        printf 'public-boundary: forbidden commit metadata at %s\n' "${commit:0:12}" >&2
        status=1
        break
      fi
    done
  done
else
  printf 'public-boundary: unable to inspect commit metadata range: %s\n' "${PUBLIC_BOUNDARY_GIT_RANGE:-HEAD}" >&2
  status=1
fi

exit "$status"
