#!/usr/bin/env bash

# Writes Classic, Neo, Neo demo, documentation and Neo database-matrix outputs.
# Runs everything for tags or when the change set is unknown: manual runs, new branches, or a
# base commit that can no longer be fetched.

set -euo pipefail

run_everything() {
    printf 'Running every job.\n'
    {
        printf '%s=true\n' php js ui laravel_php laravel_rust laravel_go laravel_php_demo laravel_rust_demo laravel_go_demo docs
        echo 'teams=["PHP","Rust","Go"]'
        echo 'examples_only=false'
        echo 'neo_databases=["sqlite","mysql","mariadb","pgsql"]'
    } >> "$GITHUB_OUTPUT"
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

php=false js=false ui=false docs=false
teams_php=false teams_rust=false teams_go=false
laravel_php=false laravel_rust=false laravel_go=false
laravel_php_demo=false laravel_rust_demo=false laravel_go_demo=false
examples_only=true
databases='["sqlite"]'

while IFS= read -r path; do
    case "$path" in
        .github/workflows/ci.yml|.github/scripts/changed-paths.sh|.node-version) run_everything ;;
        packages/*/docs/*.md) continue ;;
        packages/*/resources/js/*|tests/js/*|bin/build.js) php=true js=true ;;
        package.json|package-lock.json) php=true js=true ui=true ;;
        packages/*|tests/*|bootstrap/*|composer.json|composer.lock|phpunit*.xml*|phpstan.neon.dist|testbench.yaml|postcss.config.cjs|bin/patch-pest-browser) php=true ;;
    esac

    # All three backends run the shared HTTP and database cases. Demo changes check only their demo.
    case "$path" in
        laravel-php/demo/*|.agents/demo|.amp/services.yaml) laravel_php_demo=true ;;
        laravel-rust/demo/*) laravel_rust_demo=true ;;
        laravel-go/demo/*) laravel_go_demo=true ;;
        laravel-php/*|.agents/setup|.agents/resume|pint.json) laravel_php=true ;;
        laravel-rust/*) laravel_rust=true ;;
        laravel-go/*) laravel_go=true ;;
        ui/core/contract.ts|conformance/cases/*|conformance/shared-actions.json|conformance/reads.json|conformance/tenancy.json|conformance/contract*|bin/check|.agents/toolchain)
            laravel_php=true laravel_rust=true laravel_go=true ;;
    esac
    # The demos build the shared frontend.
    case "$path" in
        ui/core/*|ui/react/*|ui/vite-plugin/*|ui/package*.json|ui/stylelint.config.js|ui/lint.config.ts)
            laravel_php_demo=true laravel_rust_demo=true laravel_go_demo=true ;;
    esac
    # The PHP check compares each host's catalogues with the shared language files.
    case "$path" in
        bin/sync-neo-translations.php|ui/core/english.ts|laravel-go/filament/internal/localization/*.json|laravel-rust/filament/src/lang/*.json|laravel-rust/filament/src/browser.json) laravel_php=true ;;
    esac
    # The Teams browser test runs against each backend's browser fixture.
    case "$path" in
        conformance/browser/*|.github/scripts/test-teams.sh|ui/tests/app/*|ui/react/local-items.ts|ui/react/repeater*|ui/react/modal*|ui/react/select*)
            teams_php=true teams_rust=true teams_go=true ;;
        # Only this job runs the PHP fixture, so any package change checks it still works.
        laravel-php/filament/src/*|laravel-php/filament/composer.*|laravel-php/filament/tests/Browser/*) teams_php=true ;;
        laravel-rust/filament/Cargo.*|laravel-rust/filament/src/forms/repeater.rs|laravel-rust/filament/src/forms/form/local_items.rs|laravel-rust/filament/examples/browser/*) teams_rust=true ;;
        laravel-go/filament/go.*|laravel-go/filament/forms/repeater.go|laravel-go/filament/local_items.go|laravel-go/filament/internal/browserapp/*) teams_go=true ;;
    esac

    # Backend guides and source comments can contain TypeScript examples. The demos have no checked
    # examples, and the UI check doesn't read them.
    case "$path" in
        laravel-php/demo/*|laravel-rust/demo/*|laravel-go/demo/*) ;;
        ui/docs/08-themes.md) docs=true ui=true ;; # Also run the CSS token check.
        laravel-*/docs/*|ui/docs/*|laravel-*/README.md|ui/README.md|ui/*/README.md) docs=true ui=true; continue ;;
        bin/docs/check-*-examples.py|bin/docs/examples.py|bin/docs/fixtures/*)
            docs=true ui=true laravel_php=true laravel_rust=true laravel_go=true; continue ;;
        bin/docs/*) docs=true; continue ;;
        bin/check) docs=true ui=true ;;
        conformance/browser/*) ;;
        ui/*|conformance/*|laravel-*/filament/*.php|laravel-*/filament/*.go|laravel-*/filament/*.rs) ui=true ;;
    esac
    examples_only=false

    case "$path" in
        laravel-rust/*|laravel-go/*|ui/core/contract.ts|conformance/cases/*|conformance/shared-actions.json|conformance/reads.json|conformance/tenancy.json|conformance/contract*|.agents/toolchain|bin/check)
            databases='["sqlite","mysql","mariadb","pgsql"]' ;;
    esac
done <<< "$changed_files"

implementations=()
if $teams_php; then implementations+=('"PHP"'); fi
if $teams_rust; then implementations+=('"Rust"'); fi
if $teams_go; then implementations+=('"Go"'); fi
teams="[$(IFS=,; echo "${implementations[*]}")]"

# A framework check also checks the demo built on it, unless it checks only documentation examples.
if ! $examples_only; then
    if $laravel_php; then laravel_php_demo=true; fi
    if $laravel_rust; then laravel_rust_demo=true; fi
    if $laravel_go; then laravel_go_demo=true; fi
fi

{
    echo "php=$php"
    echo "js=$js"
    echo "ui=$ui"
    echo "docs=$docs"
    echo "laravel_php=$laravel_php"
    echo "laravel_rust=$laravel_rust"
    echo "laravel_go=$laravel_go"
    echo "laravel_php_demo=$laravel_php_demo"
    echo "laravel_rust_demo=$laravel_rust_demo"
    echo "laravel_go_demo=$laravel_go_demo"
    echo "teams=$teams"
    echo "examples_only=$examples_only"
    echo "neo_databases=$databases"
} | tee -a "$GITHUB_OUTPUT"
