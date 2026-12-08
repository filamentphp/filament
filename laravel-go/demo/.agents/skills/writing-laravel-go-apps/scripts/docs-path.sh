#!/usr/bin/env sh
set -eu

go list -m -f '{{.Dir}}/docs' go.laravel.com
