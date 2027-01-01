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

check 'teams=["PHP"] laravel_php=true laravel_php_demo=true laravel_go=false laravel_rust=false laravel_go_demo=false' laravel-php/filament/src/Forms/Components/Repeater.php
check 'teams=["Go"] laravel_go=true laravel_php=false laravel_rust=false' laravel-go/filament/forms/repeater.go
check 'teams=["Rust"] laravel_rust=true laravel_php=false laravel_go=false' laravel-rust/filament/src/forms/repeater.rs
check 'laravel_php=true examples_only=false' bin/sync-neo-translations.php
check 'laravel_php=true laravel_go=true examples_only=false' laravel-go/filament/internal/localization/lang/ar.json
check 'laravel_php=true laravel_rust=true examples_only=false' laravel-rust/filament/src/browser.json
check 'teams=["PHP","Rust","Go"] ui=true laravel_php=false laravel_go=false laravel_rust=false laravel_php_demo=true laravel_go_demo=true laravel_rust_demo=true' ui/react/local-items.ts
check 'teams=[] docs=true examples_only=true laravel_go_demo=false neo_databases=["sqlite"]' laravel-go/docs/04-forms/04-repeater.md
check 'teams=["PHP"] examples_only=false laravel_go=true laravel_php=true' laravel-go/docs/04-forms/04-repeater.md laravel-php/filament/src/Forms/LocalItems.php
check 'teams=[] php=true ui=false' packages/forms/src/Components/Repeater.php
check 'laravel_php=true laravel_go=true laravel_rust=true laravel_php_demo=true laravel_go_demo=true laravel_rust_demo=true ui=true neo_databases=["sqlite","mysql","mariadb","pgsql"]' conformance/cases/repeater/example.json
check 'laravel_php=true laravel_go=true laravel_rust=true examples_only=false neo_databases=["sqlite","mysql","mariadb","pgsql"]' conformance/reads.json
check 'laravel_php=true laravel_go=true laravel_rust=true examples_only=false neo_databases=["sqlite","mysql","mariadb","pgsql"]' conformance/tenancy.json
# Demo changes check only their demo, and the framework jobs never read a demo.
check 'teams=[] laravel_rust=false laravel_rust_demo=true laravel_php_demo=false laravel_go_demo=false ui=false neo_databases=["sqlite","mysql","mariadb","pgsql"]' laravel-rust/demo/src/filament/admin/pages/teams.rs
check 'laravel_go=false laravel_go_demo=true ui=false examples_only=false' laravel-go/demo/resources/css/filament/admin/theme.css
check 'laravel_php=false laravel_php_demo=true laravel_rust_demo=false ui=false' laravel-php/demo/composer.json
check 'laravel_php=false laravel_php_demo=true' .agents/demo
check 'laravel_rust=true laravel_rust_demo=true laravel_go=false laravel_go_demo=false' laravel-rust/filament/src/lib.rs
check 'ui=true laravel_php=false laravel_php_demo=false laravel_rust_demo=false laravel_go_demo=false' ui/tests/app/package.json
check 'laravel_php=false laravel_php_demo=true docs=false ui=false examples_only=false' laravel-php/demo/README.md
check 'teams=["Go"] laravel_go=true laravel_go_demo=true laravel_php=false' laravel-go/filament/internal/browserapp/teams.go
check 'teams=["PHP","Rust","Go"] ui=true laravel_php=false laravel_php_demo=false' ui/tests/app/vite.config.ts
check 'laravel_php=true' ui/core/english.ts
check 'teams=["PHP"] laravel_php=true' laravel-php/filament/src/Panel.php
check 'teams=[] laravel_php=true laravel_php_demo=true laravel_rust=false laravel_go=false' laravel-php/spatie-laravel-tags-plugin/src/Forms/Components/SpatieTagsInput.php
check 'teams=["Rust"] laravel_rust=true' laravel-rust/filament/Cargo.lock
check 'teams=["Go"] laravel_go=true' laravel-go/filament/go.sum
check 'docs=true laravel_go_demo=false' laravel-go/docs/demo/example.md
