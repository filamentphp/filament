# Filament Neo for Laravel Go

- Neo is unreleased and experimental, with no compatibility guarantees. Classic is the separate Livewire implementation in `../packages/`.
- `filament/` is the `github.com/filamentphp/filament-laravel-go` module, package `filament`. `demo/` is a Laravel Go app that uses it through a `replace` directive, following the laravel/go skeleton with deliberate cuts (`demo/.skeleton`; sync it with the `syncing-neo-demo-skeletons` skill when asked).
- Install the pinned toolchain with `.agents/toolchain laravel-go`. `tools/go.mod` pins golangci-lint and govulncheck.
- Check everything CI checks with `bin/check laravel-go` from the repository root (`--db mysql|mariadb|pgsql` after `.agents/database start <db>` for another database). CI formats with `golangci-lint fmt` after merge, so formatting never fails a PR.
- Each component has its own file in package `filament`, named after its type. The request pipeline is in `form.go` (values in `form_values.go`, hooks in `form_hooks.go`), and `tree.go` resolves the schema per request.
- `binding.go` owns passive, request-local model/record scopes; binding never fills or persists state. `persistence.go` owns opt-in root + owned has-one/has-many mappings. Each Form owns its root independently, including same-model siblings. Keep `FillUsing()` / `SubmitUsing()` usable for data-only and manual forms; do not infer persistence from binding, state paths or component nesting.
- Panel CSS loads through `ViteTheme()` and the root view, not React imports. Keep each demo panel's overrides and custom component CSS in its theme; shared design tokens and Tailwind `@apply` styles belong in `../ui/` and follow its cascade rules. The Filament Vite plugin includes the Tailwind compiler.
- Fields embed `FieldBase[Self]` and components `ComponentBase[Self]`, built-in and custom alike. Never special-case a field type; add shared behaviour to a base or a defaulted `Field` method. `custom_field_test.go` keeps that true. A custom field asserts `var _ filament.Field = (*T)(nil)`, since a wrong method signature silently makes it a plain component.
- Item identity goes through `Field.ItemIdentity()`, not browser item keys. Use `Repeater.RecordIdentity(true)` with mapped collections; it preserves untrusted selectors, never grants record access or saves by itself.
- Public API rules, shared with Laravel Rust, are in the `designing-neo-apis` skill. Internal style is in `STYLE.md`; the demo's Filament frontend files follow `../ui/STYLE.md`.
- For UI SDK work in the demo frontend, load the project-local `ui-sdk` skill and follow `../ui/AGENTS.md`. Version-matched SDK docs are in `demo/node_modules/@ui-sdk/react/docs/`; `npm ci` in `demo/` installs them.
- Test behaviour over HTTP in `filament/`, package `filament_test`, one file per area, with `newClient()` / `newPage()` from `helpers_test.go`. Behaviour the browser sees that Laravel Rust must share is a case in `../conformance/cases/` instead (`go test -run TestEveryConformanceCasePasses`).
- Update `docs/` in the same commit as an API or behaviour change, with the `writing-neo-docs` skill.
- Review security, when asked, with the `reviewing-neo-security` skill.
