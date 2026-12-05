# Filament for Go

- `filament/` is the `github.com/filamentphp/filament-go` module, package `filament`. `demo/` is a Laravel Go app that uses it through a `replace` directive.
- The `toolchain` line in `filament/go.mod` pins Go; install it with `.agents/toolchain go`. `tools/go.mod` pins golangci-lint and govulncheck.
- In `filament/` or `demo/`, check changes with `go tool -modfile=../tools/go.mod golangci-lint run ./...`, `go test -race ./...`, and `go tool -modfile=../tools/go.mod govulncheck ./...`.
- Format with `go tool -modfile=../tools/go.mod golangci-lint fmt`. CI commits formatting on 5.x, so it doesn't fail on it.
- Apps keep their Filament code in `filament/`, one definition per file. With one panel, `filament/panel.go` defines it (`Panel()`) and its pages live in package `filament/pages`. With several, as in `demo/`, each panel is a package (`filament/admin`, `Panel()` in `panel.go`) with its pages in `filament/admin/pages` (`settings.go` with `Settings()`), and code shared by panels, such as custom components, gets its own package under `filament/`. Themes go in `resources/css/filament/<panel>/theme.css`.
- In `filament/`, each component has its own file in package `filament` (such as `select.go`, `text_input.go` and `section.go`), named after the type it defines. Apps' custom components follow the same rule.
- Panels have no access control of their own; apps protect them with `WithMiddleware()`, as `demo/`'s `app` panel does with `auth.Authenticate{}`. `Register` returns `errors.Join()` of every configuration problem, listed once in definition order, each starting with its location (`panel "admin", page "settings", form "settings", field "owner": ...`) and without a `filament:` prefix, which laravel-go adds. Components that hold others implement `Container`, so forms find and render the fields inside them.
- API rules, shared with Rust (`rust/AGENTS.md`):
  - Constructors are `NewX(...)`. Setters are `WithX(...)`; flag setters take no argument (`Required()`, `Disabled()`, `Multiple()`, `Searchable()`), and there's no conditional form for now.
  - Builders `slices.Clone` the variadic slices they keep. `WithMaxLength(0)` means no limit. A disabled option is `DisabledOption(value, label)`. `DependsOn(names ...string)` adds to earlier calls.
  - Props are unexported structs whose JSON tags match `ui/core/contract.ts`, with fields in key order. Optional text is `null` when empty, and lists and maps are never `null`.
  - Callbacks take `ctx` first, then `FormState`, which each gets its own copy of. Pass `ctx` as an argument; never store it in a struct.
  - Custom components implement `Component` (`Node()`) for static output, or also `Renderer` (`Render(ctx, state)`) to render per request. Only Filament's own fields submit and validate for now.
- Test Filament's behaviour over HTTP in `filament/`, in package `filament_test`, one file per area, with `newClient()` / `newPage()` from `helpers_test.go`; test startup checks with `laravel.New`. `demo/tests/` tests only the demo's own behaviour.
- CI also runs the demo's tests on MySQL, MariaDB (`mariadb://…:3307`) and PostgreSQL (`postgres://postgres@127.0.0.1:5432/testing?sslmode=disable`). To run them in an orb, start one with `.agents/database start mysql|mariadb|pgsql`, then run `DATABASE_URL=mysql://root@127.0.0.1:3306/testing go test -race ./...` in `demo/`.
