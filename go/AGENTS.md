# Filament for Go

- `filament/` is the `github.com/filamentphp/filament-go` module, package `filament`. `demo/` is a Laravel Go app that uses it through a `replace` directive, following the laravel/go skeleton with deliberate cuts (`demo/.skeleton`; sync it with the `syncing-rust-go-demo-skeletons` skill when asked).
- Install the pinned toolchain with `.agents/toolchain go`. `tools/go.mod` pins golangci-lint and govulncheck.
- Check changes in `filament/` or `demo/` with `go tool -modfile=../tools/go.mod golangci-lint run ./...`, `go test -race ./...` and `go tool -modfile=../tools/go.mod govulncheck ./...`. CI commits formatting on 5.x.
- Each component has its own file in package `filament`, named after its type. The request pipeline is in `form.go` (values in `form_values.go`, hooks in `form_hooks.go`), and `tree.go` resolves the schema per request.
- Fields embed `FieldBase[Self]` and components `ComponentBase[Self]`, built-in and custom alike. Never special-case a field type; add shared behaviour to a base or a defaulted `Field` method. `custom_field_test.go` keeps that true. A custom field asserts `var _ filament.Field = (*T)(nil)`, since a wrong method signature silently makes it a plain component.
- Public API rules, shared with Rust, are in the `designing-rust-go-apis` skill. Internal style is in `STYLE.md`; the demo's Filament frontend files follow `../ui/STYLE.md`.
- Test behaviour over HTTP in `filament/`, package `filament_test`, one file per area, with `newClient()` / `newPage()` from `helpers_test.go`. Behaviour the browser sees that Rust must share is a case in `../conformance/cases/` instead (`go test -run TestEveryConformanceCasePasses`).
- Tests use in-memory SQLite unless `DATABASE_URL` is set. For another database in an orb, run `.agents/database start mysql|mariadb|pgsql`, then `DATABASE_URL=mysql://root@127.0.0.1:3306/testing go test -race ./...`. The demo's tests need `DATABASE_URL=sqlite:storage/database.sqlite`.
- Update `docs/` in the same commit as an API or behaviour change, with the `writing-rust-go-ui-docs` skill.
- Review security, when asked, with the `reviewing-rust-go-ui-security` skill.
