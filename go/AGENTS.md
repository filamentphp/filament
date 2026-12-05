# Filament for Go

- `filament/` is the `github.com/filamentphp/filament-go` module, package `filament`. `demo/` is a Laravel Go app that uses it through a `replace` directive.
- The `toolchain` line in `filament/go.mod` pins Go; install it with `.agents/toolchain go`. `tools/go.mod` pins golangci-lint and govulncheck.
- In `filament/` or `demo/`, check changes with `go tool -modfile=../tools/go.mod golangci-lint run ./...`, `go test -race ./...`, and `go tool -modfile=../tools/go.mod govulncheck ./...`.
- Format with `go tool -modfile=../tools/go.mod golangci-lint fmt`. CI commits formatting on 5.x, so it doesn't fail on it.
- In `demo/`, each panel is a package in `panels/` (such as `panels/admin` with `Panel()` in `panel.go`), and each of its pages has its own file there (such as `settings.go` with `Settings()`). Follow this for new panels, pages, and other Filament definitions.
