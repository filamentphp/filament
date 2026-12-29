#!/usr/bin/env bash
set -euo pipefail

export EVENT_NAME=push PUSH_BEFORE=base REF_TYPE=branch
GITHUB_OUTPUT=$(mktemp)
export GITHUB_OUTPUT
trap 'rm -f "$GITHUB_OUTPUT"' EXIT

# Supply changed paths without fetching a branch or modifying the checkout.
git() {
    case "$1" in
        fetch) return 0 ;;
        diff) printf '%s\0' "${paths[@]}" ;;
        *) return 1 ;;
    esac
}

check() {
    local expected=$1
    shift
    local paths=("$@")
    : > "$GITHUB_OUTPUT"
    (source .github/scripts/changed-paths.sh) >/dev/null
    for output in $expected; do
        if ! grep -Fxq "$output" "$GITHUB_OUTPUT"; then
            echo "Expected $output for ${paths[*]}, got:" >&2
            cat "$GITHUB_OUTPUT" >&2
            exit 1
        fi
    done
}

check 'teams=true laravel_php=true laravel_go=false laravel_rust=false' laravel-php/filament/src/Forms/Components/Repeater.php
check 'teams=true laravel_go=true laravel_php=false laravel_rust=false' laravel-go/filament/forms/repeater.go
check 'teams=true laravel_rust=true laravel_php=false laravel_go=false' laravel-rust/filament/src/forms/repeater.rs
check 'laravel_php=true examples_only=false' bin/sync-neo-translations.php
check 'laravel_php=true laravel_go=true examples_only=false' laravel-go/filament/internal/localization/lang/ar.json
check 'laravel_php=true laravel_rust=true examples_only=false' laravel-rust/filament/src/browser.json
check 'teams=true laravel_php=true laravel_go=true laravel_rust=true ui=true' ui/react/local-items.ts
check 'teams=false docs=true examples_only=true neo_databases=["sqlite"]' laravel-go/docs/04-forms/04-repeater.md
check 'teams=true examples_only=false laravel_go=true laravel_php=true' laravel-go/docs/04-forms/04-repeater.md laravel-php/filament/src/Forms/LocalItems.php
check 'teams=false php=true ui=false' packages/forms/src/Components/Repeater.php
check 'laravel_php=true laravel_go=true laravel_rust=true ui=true neo_databases=["sqlite","mysql","mariadb","pgsql"]' conformance/cases/repeater/example.json
check 'laravel_php=true laravel_go=true laravel_rust=true examples_only=false neo_databases=["sqlite","mysql","mariadb","pgsql"]' conformance/reads.json
check 'laravel_php=true laravel_go=true laravel_rust=true examples_only=false neo_databases=["sqlite","mysql","mariadb","pgsql"]' conformance/tenancy.json
