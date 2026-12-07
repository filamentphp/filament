# Filament for Go

- `filament/` is the `github.com/filamentphp/filament-go` module, package `filament`. `demo/` is a Laravel Go app that uses it through a `replace` directive, following the laravel/go skeleton with deliberate cuts (`demo/.skeleton`; sync it with the `syncing-rust-go-demo-skeletons` skill when asked).
- Install the pinned toolchain with `.agents/toolchain go`. `tools/go.mod` pins golangci-lint and govulncheck.
- Check everything CI checks with `bin/check go` from the repository root (`--db mysql|mariadb|pgsql` after `.agents/database start <db>` for another database). CI formats with `golangci-lint fmt` after merge, so formatting never fails a PR.
- Each component has its own file in package `filament`, named after its type. The request pipeline is in `form.go` (values in `form_values.go`, hooks in `form_hooks.go`), and `tree.go` resolves the schema per request.
- Fields embed `FieldBase[Self]` and components `ComponentBase[Self]`, built-in and custom alike. Never special-case a field type; add shared behaviour to a base or a defaulted `Field` method. `custom_field_test.go` keeps that true. A custom field asserts `var _ filament.Field = (*T)(nil)`, since a wrong method signature silently makes it a plain component.
- Public API rules, shared with Rust, are in the `designing-rust-go-apis` skill. Internal style is in `STYLE.md`; the demo's Filament frontend files follow `../ui/STYLE.md`.
- Callbacks, expressions and the submit handler read the initial (filled or default) value of a field the user can't change: one disabled, or hidden by a fixed value or callback, itself or by a component around it; `SubmittedWhenHidden` submits that value too. Only a field hidden by an expression keeps the browser's value. `MaxItems` (a field's or the form's) never reads the form state, which comes from the browser.
- A request's cost relies on Laravel Go's input limit (`SERVER_MAX_INPUT_VARS`, 1,000 JSON values by default, a 413), which covers the methods endpoint's body; Filament has no value limit of its own beyond `MaxItems`.
- Test behaviour over HTTP in `filament/`, package `filament_test`, one file per area, with `newClient()` / `newPage()` from `helpers_test.go`. Behaviour the browser sees that Rust must share is a case in `../conformance/cases/` instead (`go test -run TestEveryConformanceCasePasses`).
- Update `docs/` in the same commit as an API or behaviour change, with the `writing-rust-go-ui-docs` skill.
- Review security, when asked, with the `reviewing-rust-go-ui-security` skill.
