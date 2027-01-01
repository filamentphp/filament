#!/usr/bin/env bash

# Runs the Teams browser test against one backend's test-owned browser fixture, which serves the
# frontend that `ui/tests/app` builds behind a sign-in, with users and sessions in a fresh SQLite
# database. It reads no demo. Run from the repository root with the backend's toolchain and package
# dependencies installed: PHP, Rust or Go.
set -euo pipefail

repository_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$repository_root"

case "${1:-}" in
    PHP | Rust | Go) ;;
    *) echo 'Usage: .github/scripts/test-teams.sh PHP|Rust|Go' >&2; exit 1 ;;
esac

npm ci --ignore-scripts
if [[ ${GITHUB_ACTIONS:-} == true ]]; then
    npx playwright install --with-deps chromium
else
    npx playwright install chromium
fi

build="$(mktemp -d)"
trap 'rm -rf "$build"' EXIT
database="$build/database.sqlite"
case "${1:-}" in
    PHP)
        fixture="$repository_root/laravel-php/filament/tests/Browser/server.php"
        touch "$database"
        export DB_DATABASE="$database"
        # Chromium can keep a speculative connection open while submitting the form.
        export PHP_CLI_SERVER_WORKERS=4
        migrate=(php "$fixture")
        server=(php -S 127.0.0.1:8000 -t public "$fixture") ;;
    Rust)
        (cd laravel-rust/filament && cargo build --locked --all-features --example browser)
        # `laravel-rust/.cargo/config.toml` sets this for Cargo's own commands only.
        export RUST_MIN_STACK=8388608 DATABASE_URL="sqlite://$database?mode=rwc"
        app="$repository_root/laravel-rust/target/debug/examples/browser" ;;
    Go)
        (cd laravel-go/filament && go build -o "$build/browserapp" ./internal/browserapp)
        export DATABASE_URL="sqlite:$database"
        app="$build/browserapp" ;;
esac
if [[ -n ${app:-} ]]; then
    migrate=("$app" migrate --seed --force)
    server=("$app" serve --host 127.0.0.1 --port 8000)
fi

cd ui/tests/app
npm ci --ignore-scripts
npm run postinstall
npm run build

export APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= APP_URL=http://127.0.0.1:8000
"${migrate[@]}"
"${server[@]}" &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true; wait "$server_pid" || true; rm -rf "$build"' EXIT
curl --retry 20 --retry-connrefused --retry-delay 1 --max-time 5 --fail --silent "$APP_URL/up" >/dev/null
node "$repository_root/conformance/browser/teams.mjs" "$1" "$APP_URL"
