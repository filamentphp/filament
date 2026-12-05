# Filament for Go

- `filament/` is the `github.com/filamentphp/filament-go` module, package `filament`. `demo/` is a Laravel Go app that uses it through a `replace` directive.
- The `toolchain` line in `filament/go.mod` pins Go; install it with `.agents/toolchain go`. `tools/go.mod` pins golangci-lint and govulncheck.
- In `filament/` or `demo/`, check changes with `go tool -modfile=../tools/go.mod golangci-lint run ./...`, `go test -race ./...`, and `go tool -modfile=../tools/go.mod govulncheck ./...`.
- Format with `go tool -modfile=../tools/go.mod golangci-lint fmt`. CI commits formatting on 5.x, so it doesn't fail on it.
- Apps keep their Filament code in `filament/`, one definition per file. With one panel, `filament/panel.go` defines it (`Panel()`) and its pages live in package `filament/pages`. With several, as in `demo/`, each panel is a package (`filament/admin`, `Panel()` in `panel.go`) with its pages in `filament/admin/pages` (`settings.go` with `Settings()`), and code shared by panels, such as custom components, gets its own package under `filament/`. Themes go in `resources/css/filament/<panel>/theme.css`.
- In `filament/`, each component has its own file in package `filament` (such as `select.go`, `text_input.go` and `section.go`), named after the type it defines. Apps' custom components follow the same rule.
- Panels have no access control of their own; apps protect them with `WithMiddleware()`, as `demo/`'s `app` panel does with `auth.Authenticate{}`. `Register` returns an error for fields that can't work as configured, so mistakes fail at startup. Components that hold others implement `Container`, so forms find and render the fields inside them.
