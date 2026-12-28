#!/usr/bin/env bash

# Writes Classic, Neo, documentation and Neo database-matrix outputs.
# Runs everything for tags or when the change set is unknown: manual runs, new branches, or a
# base commit that can no longer be fetched.

set -euo pipefail

run_everything() {
    printf 'Running every job.\n'
    {
        printf '%s=true\n' php js ui laravel_php laravel_rust laravel_go docs teams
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

php=false js=false ui=false docs=false teams=false
laravel_php=false laravel_rust=false laravel_go=false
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

    # Each backend builds its demo. All three run the shared HTTP and database cases.
    case "$path" in
        laravel-php/*|.agents/demo|.agents/setup|.agents/resume|.amp/services.yaml|pint.json) laravel_php=true ;;
        laravel-rust/*) laravel_rust=true ;;
        laravel-go/*) laravel_go=true ;;
        ui/core/*|ui/react/*|ui/vite-plugin/*|ui/package*.json|conformance/cases/*|conformance/shared-actions.json|conformance/reads.json|conformance/tenancy.json|conformance/contract*|conformance/browser/*|.github/scripts/test-teams.sh|bin/check|.agents/toolchain)
            laravel_php=true laravel_rust=true laravel_go=true ;;
    esac
    # The PHP check compares each host's catalogues with the shared language files.
    case "$path" in
        bin/sync-neo-translations.php|laravel-go/filament/internal/localization/*.json|laravel-rust/filament/src/lang/*.json|laravel-rust/filament/src/browser.json) laravel_php=true ;;
    esac
    case "$path" in
        conformance/browser/*|.github/scripts/test-teams.sh|laravel-*/demo/*/[Tt]eams.*) teams=true ;;
        ui/react/local-items.ts|ui/react/repeater*|ui/react/modal*|ui/react/select*) teams=true ;;
        laravel-php/filament/src/Forms/Components/Repeater.php|laravel-php/filament/src/Forms/LocalItems.php) teams=true ;;
        laravel-rust/filament/src/forms/repeater.rs|laravel-rust/filament/src/forms/form/local_items.rs) teams=true ;;
        laravel-go/filament/forms/repeater.go|laravel-go/filament/local_items.go) teams=true ;;
    esac

    # Backend guides and source comments can contain TypeScript examples.
    case "$path" in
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
        laravel-*/demo/resources/css/*|laravel-*/demo/resources/js/*|laravel-*/demo/package*.json|laravel-*/demo/vite.config.*|laravel-*/demo/tsconfig*.json) ui=true ;;
        laravel-rust/*|laravel-go/*|ui/core/contract.ts|conformance/cases/*|conformance/shared-actions.json|conformance/reads.json|conformance/tenancy.json|conformance/contract*|.agents/toolchain|bin/check)
            databases='["sqlite","mysql","mariadb","pgsql"]' ;;
    esac
done <<< "$changed_files"

{
    echo "php=$php"
    echo "js=$js"
    echo "ui=$ui"
    echo "docs=$docs"
    echo "laravel_php=$laravel_php"
    echo "laravel_rust=$laravel_rust"
    echo "laravel_go=$laravel_go"
    echo "teams=$teams"
    echo "examples_only=$examples_only"
    echo "neo_databases=$databases"
} | tee -a "$GITHUB_OUTPUT"
