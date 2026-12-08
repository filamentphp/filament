# Filament for Rust

- `filament/` is the `filament-rust` crate, imported as `filament`. `demo/` is a Laravel Rust app that uses it through a path dependency, following the laravel/rust skeleton with deliberate cuts (`demo/.skeleton`; sync it with the `syncing-rust-go-demo-skeletons` skill when asked).
- Install the pinned toolchain and `cargo-deny` with `.agents/toolchain rust`.
- Check everything CI checks with `bin/check rust` from the repository root (`--db mysql|mariadb|pgsql` after `.agents/database start <db>` for another database). CI formats with `cargo fmt` after merge, so formatting never fails a PR.
- Each component has its own file: schema components in `src/schema/`, fields and forms in `src/forms/`. The request pipeline is in `src/forms/form.rs` (values in `form/values.rs`, hooks in `form/hooks.rs`), and `src/tree.rs` resolves the schema per request.
- Built-in fields use only the public API custom fields use (`Field`, `FieldBase`, `field_builders!`; components `CustomComponent`). Never special-case a field type; add shared behaviour to `FieldBase` or a defaulted `Field` method. `tests/custom_field.rs` keeps that true.
- Public API rules, shared with Go, are in the `designing-rust-go-apis` skill. Internal style is in `STYLE.md`; the demo's Filament frontend files follow `../ui/STYLE.md`.
- For UI SDK work in the demo frontend, load the project-local `ui-sdk` skill and follow `../ui/AGENTS.md`. Version-matched SDK docs are in `demo/node_modules/@ui-sdk/react/docs/`; `npm ci` in `demo/` installs them.
- Panel CSS loads through `vite_theme()` and the root view, not React imports. Keep each demo panel's overrides and custom component CSS in its theme; shared design tokens and Tailwind `@apply` styles belong in `../ui/` and follow its cascade rules. The Filament Vite plugin includes the Tailwind compiler.
- Test behaviour over HTTP in `filament/tests/`, one file per area, with the app from `tests/common/mod.rs`. Behaviour the browser sees that Go must share is a case in `../conformance/cases/` instead (`cargo test --test conformance`).
- Update `docs/` in the same commit as an API or behaviour change, with the `writing-rust-go-ui-docs` skill.
- Review security, when asked, with the `reviewing-rust-go-ui-security` skill.
