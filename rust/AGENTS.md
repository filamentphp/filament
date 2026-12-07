# Filament for Rust

- `filament/` is the `filament-rust` crate, imported as `filament`. `demo/` is a Laravel Rust app that uses it through a path dependency, following the laravel/rust skeleton with deliberate cuts (`demo/.skeleton`; sync it with the `syncing-rust-go-demo-skeletons` skill when asked).
- Install the pinned toolchain and `cargo-deny` with `.agents/toolchain rust`.
- Check changes in `filament/` with `cargo clippy --all-targets -- -D warnings`, `cargo test`, `RUSTDOCFLAGS='-D warnings' cargo doc --no-deps` and `cargo deny check`, and in `demo/` with clippy and `cargo test`. CI commits `cargo fmt` formatting on 5.x.
- Each component has its own file: schema components in `src/schema/`, fields and forms in `src/forms/`. The request pipeline is in `src/forms/form.rs` (values in `form/values.rs`, hooks in `form/hooks.rs`), and `src/tree.rs` resolves the schema per request.
- Built-in fields use only the public API custom fields use (`Field`, `FieldBase`, `field_builders!`). Never special-case a field type; add shared behaviour to `FieldBase` or a defaulted `Field` method. `tests/custom_field.rs` keeps that true.
- Public API rules, shared with Go, are in the `designing-rust-go-apis` skill. Internal style is in `STYLE.md`; the demo's Filament frontend files follow `../ui/STYLE.md`.
- Test behaviour over HTTP in `filament/tests/`, one file per area, with the app from `tests/common/mod.rs`. Behaviour the browser sees that Go must share is a case in `../conformance/cases/` instead (`cargo test --test conformance`).
- Tests use in-memory SQLite unless `DATABASE_URL` is set. For another database in an orb, run `.agents/database start mysql|mariadb|pgsql`, then `DB_CONNECTION=mysql DATABASE_URL=mysql://root@127.0.0.1:3306/testing cargo test`. The demo's tests need `DB_CONNECTION=sqlite DATABASE_URL='sqlite://storage/app/database.sqlite?mode=rwc'`.
- Update `docs/` in the same commit as an API or behaviour change, with the `writing-rust-go-ui-docs` skill.
- Review security, when asked, with the `reviewing-rust-go-ui-security` skill.
