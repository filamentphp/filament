#!/usr/bin/env bash

# Writes Classic `php` / `js`, Neo `laravel_php` / `laravel_rust` / `laravel_go`, and `ui` outputs.
# Runs everything when the change set is unknown: manual runs, new branches, or a
# base commit that can no longer be fetched.

set -euo pipefail

run_everything() {
    printf 'Running every job.\n'
    printf '%s=true\n' php js ui laravel_php laravel_rust laravel_go >> "$GITHUB_OUTPUT"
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

# The Neo Laravel Rust and Laravel Go docs aren't built or tested here.
code_files="$(grep -Ev '^laravel-(rust|go)/docs/' <<< "$changed_files" || true)"

# Workflow and Node.js version changes run every job.
shared='^\.github/(workflows|scripts)/|^\.node-version$'

matches() {
    if grep -Eq "$shared|$1" <<< "$code_files"; then
        echo true
    else
        echo false
    fi
}

{
    echo "php=$(matches '^(packages|tests|bootstrap)/|^(composer\.(json|lock)|phpunit[^/]*\.xml(\.dist)?|phpstan\.neon\.dist|testbench\.yaml|package(-lock)?\.json|postcss\.config\.cjs|bin/build\.js)$')"
    echo "js=$(matches '^packages/[^/]+/resources/js/|^tests/js/|^package(-lock)?\.json$')"
    echo "laravel_php=$(matches '^(laravel-php|ui)/|^(\.agents/(toolchain|demo|setup|resume)|\.amp/services\.yaml|bin/check|pint\.json)$')"
    echo "ui=$(matches '^(ui|conformance)/|^laravel-(php|rust|go)/demo/(package(-lock)?\.json|vite\.config\.[^/]+)$|^bin/check$')"
    # The Laravel Rust and Laravel Go demos build the shared UI, and both run the shared conformance cases.
    echo "laravel_rust=$(matches '^(laravel-rust|ui|conformance)/|^(\.agents/toolchain|bin/check)$')"
    echo "laravel_go=$(matches '^(laravel-go|ui|conformance)/|^(\.agents/toolchain|bin/check)$')"
} | tee -a "$GITHUB_OUTPUT"
