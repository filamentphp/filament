#!/usr/bin/env bash
# Sends one component-method request to a running Neo Laravel PHP, Rust or Go demo, with a session and CSRF token.
#
# Usage: probe.sh PORT JSON|@FILE [PAGE]
#   PORT   the demo's port (`amp orb service status laravel-php-demo|laravel-rust-demo|laravel-go-demo`)
#   JSON   the request body, or @path to read it from a file
#   PAGE   the page path, default `admin/settings`; `app/dashboard` probes the authenticated panel
# Prints the status, the time taken and the first LIMIT (default 800) bytes of the body.
# Safe to run in parallel once one run has created the session. The session lives in /tmp/probe-jar.PORT; delete it to start a fresh one.

set -euo pipefail

if [[ $# -lt 2 || "$1" == "--help" ]]; then
    sed -n '2,9p' "$0"
    exit 1
fi

port="$1"
body="$2"
page="${3:-admin/settings}"
jar="/tmp/probe-jar.$port"
out=$(mktemp)
trap 'rm -f "$out"' EXIT

if [[ ! -f "$jar" ]]; then
    # A panel that needs a login still sets the XSRF cookie on its 401.
    curl -sS -c "$jar" -o /dev/null "http://127.0.0.1:$port/$page" || {
        rm -f "$jar"
        echo "Nothing answers on port $port; check \`amp orb service status laravel-php-demo\`, \`laravel-rust-demo\` or \`laravel-go-demo\`." >&2
        exit 1
    }
fi

token=$(awk '$6 == "XSRF-TOKEN" { print $7 }' "$jar" | python3 -c 'import sys, urllib.parse; print(urllib.parse.unquote(sys.stdin.read().strip()))')
if [[ -z "$token" ]]; then
    echo "No XSRF-TOKEN cookie from /$page; check the port and page, or delete $jar." >&2
    exit 1
fi

curl -sS -b "$jar" -o "$out" -w '%{http_code} %{time_total}s\n' \
    -X POST "http://127.0.0.1:$port/$page" \
    -H 'content-type: application/json' -H 'accept: application/json' \
    -H "x-xsrf-token: $token" --data-binary "$body"
head -c "${LIMIT:-800}" "$out"
echo
