#!/usr/bin/env bash

# Writes `php`, `js`, `ui`, `rust`, and `go` outputs saying which CI jobs need to run.
# Runs everything when the change set is unknown: manual runs, new branches, or a
# base commit that can no longer be fetched.

set -euo pipefail

run_everything() {
    printf 'Running every job.\n'
    printf '%s=true\n' php js ui rust go >> "$GITHUB_OUTPUT"
    exit 0
}

case "$EVENT_NAME" in
    pull_request) base="$PULL_REQUEST_BASE" ;;
    push) base="$PUSH_BEFORE" ;;
    *) run_everything ;;
esac

if [[ -z "$base" || "$base" =~ ^0+$ ]] || ! git fetch --quiet --depth=1 origin "$base"; then
    run_everything
fi

changed_files="$(git diff --name-only "$base" HEAD)"
printf 'Changed files:\n%s\n' "$changed_files"

# Workflow changes run every job.
shared='^\.github/(workflows|scripts)/'

matches() {
    if grep -Eq "$shared|$1" <<< "$changed_files"; then
        echo true
    else
        echo false
    fi
}

{
    echo "php=$(matches '^(packages|tests|bootstrap)/|^(composer\.(json|lock)|phpunit[^/]*\.xml(\.dist)?|phpstan\.neon\.dist|testbench\.yaml|package(-lock)?\.json|postcss\.config\.cjs|bin/build\.js)$')"
    echo "js=$(matches '^packages/[^/]+/resources/js/|^tests/js/|^package(-lock)?\.json$')"
    echo "ui=$(matches '^(ui|conformance)/')"
    # The Rust and Go demos build the shared UI, and both run the shared conformance cases.
    echo "rust=$(matches '^(rust|ui|conformance)/')"
    echo "go=$(matches '^(go|ui|conformance)/')"
} | tee -a "$GITHUB_OUTPUT"
