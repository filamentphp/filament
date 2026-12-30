#!/usr/bin/env bash

# Run after the SQLite job has built this demo, in a disposable CI checkout.
set -euo pipefail

npm ci --ignore-scripts
npx playwright install --with-deps chromium

case "$1" in
    PHP)
        cd laravel-php/demo
        touch database/database.sqlite
        # Chromium can keep a speculative connection open while submitting the form.
        export PHP_CLI_SERVER_WORKERS=4
        app=(php artisan) ;;
    Rust)
        cd laravel-rust/demo
        cargo build --locked
        # Nested actions outgrow a debug build's 2 MiB worker stacks, though not a release build's.
        export RUST_MIN_STACK=8388608
        app=(../target/debug/demo) ;;
    Go) cd laravel-go/demo; go build -o app .; app=(./app) ;;
    *) exit 1 ;;
esac

export APP_URL=http://127.0.0.1:8000
if [[ ! -f .env ]]; then
    cp .env.example .env
    "${app[@]}" key:generate --no-interaction
fi
"${app[@]}" migrate --seed --no-interaction
"${app[@]}" serve --host 127.0.0.1 --port 8000 &
server=$!
trap 'kill "$server" 2>/dev/null || true; wait "$server" || true' EXIT
curl --retry 10 --retry-connrefused --retry-delay 1 --max-time 5 --fail --silent "$APP_URL/up" >/dev/null
node ../../conformance/browser/teams.mjs "$1" "$APP_URL"
