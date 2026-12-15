#!/usr/bin/env bash

# Writes Classic, Neo, documentation and Neo database-matrix outputs.
# Runs everything for tags or when the change set is unknown: manual runs, new branches, or a
# base commit that can no longer be fetched.

set -euo pipefail

run_everything() {
    printf 'Running every job.\n'
    printf '%s=true\n' php js ui laravel_php laravel_rust laravel_go docs settings >> "$GITHUB_OUTPUT"
    echo 'neo_databases=["sqlite","mysql","mariadb","pgsql"]' >> "$GITHUB_OUTPUT"
    exit 0
}

if [[ "${REF_TYPE:-}" == tag ]]; then
    run_everything
fi

case "$EVENT_NAME" in
    pull_request) base="$PULL_REQUEST_BASE" ;;
    push) base="$PUSH_BEFORE" ;;
    *) run_everything ;;
esac

if [[ -z "$base" || "$base" =~ ^0+$ ]] || ! git fetch --quiet --depth=1 origin "$base"; then
    run_everything
fi

# Check both sides of moves between packages. Git's quoted filenames also hide
# the directory prefix from the selectors, for example for a non-ASCII title.
changed_files="$(git diff --no-renames --name-only -z "$base" HEAD | tr '\0' '\n')"
printf 'Changed files:\n%s\n' "$changed_files"

# Documentation examples need the owning checks, but not extra database services.
code_files="$(grep -Ev '^(laravel-(php|rust|go)|ui)/docs/|/README\.md$' <<< "$changed_files" || true)"

# Workflow and Node.js version changes run every job.
shared='^\.github/(workflows|scripts)/|^\.node-version$'
examples='^\.agents/skills/writing-neo-docs/(scripts|fixtures)/'

matches() {
    if grep -Eq "$shared|$1" <<< "${2-$changed_files}"; then
        echo true
    else
        echo false
    fi
}

{
    echo "php=$(matches '^(packages|tests|bootstrap)/|^(composer\.(json|lock)|phpunit[^/]*\.xml(\.dist)?|phpstan\.neon\.dist|testbench\.yaml|package(-lock)?\.json|postcss\.config\.cjs|bin/build\.js)$')"
    echo "js=$(matches '^packages/[^/]+/resources/js/|^tests/js/|^package(-lock)?\.json$')"
    echo "docs=$(matches '^(laravel-(php|rust|go)|ui)/docs/|^(laravel-(php|rust|go)|ui)/([^/]+/)?README\.md$|^bin/docs/|^bin/check$')"
    echo "settings=$(matches '^laravel-(php|rust|go)/filament/|^laravel-rust/rust-toolchain\.toml$|^bin/docs/settings\.py$|^bin/check$')"
    echo "laravel_php=$(matches "$examples|"'^(laravel-php|ui|conformance)/|^(\.agents/(toolchain|demo|setup|resume)|\.amp/services\.yaml|bin/check|pint\.json)$')"
    echo "ui=$(matches "$examples|"'^(ui|conformance)/|^laravel-(php|rust|go)/(docs/|([^/]+/)?README\.md$|filament/.*\.(php|rs|go)$)|^laravel-(php|rust|go)/demo/resources/(css|js)/|^laravel-(php|rust|go)/demo/(package(-lock)?\.json|vite\.config\.[^/]+)$|^(bin/check|package(-lock)?\.json)$')"
    # All three Neo backends run the shared conformance cases and build the shared UI.
    echo "laravel_rust=$(matches "$examples|"'^(laravel-rust|ui|conformance)/|^(\.agents/toolchain|bin/check)$')"
    echo "laravel_go=$(matches "$examples|"'^(laravel-go|ui|conformance)/|^(\.agents/toolchain|bin/check)$')"
    if [[ "$(matches '^(laravel-(rust|go)|ui|conformance)/|^(\.agents/toolchain|bin/check)$' "$code_files")" == true ]]; then
        echo 'neo_databases=["sqlite","mysql","mariadb","pgsql"]'
    else
        echo 'neo_databases=["sqlite"]'
    fi
} | tee -a "$GITHUB_OUTPUT"
