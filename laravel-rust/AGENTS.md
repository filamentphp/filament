# Filament for Laravel Rust

- This implementation is unreleased and experimental, with no compatibility guarantees. Classic is the separate Livewire implementation in `../packages/`.
- `filament/` is the `filament-laravel` crate, imported as `filament`. `demo/` depends on `filament-laravel = { path = "../filament" }` without an alias, following the laravel/rust skeleton with deliberate cuts (`demo/.skeleton`; sync it with the `syncing-neo-demo-skeletons` skill when asked).
- Install the pinned toolchain and `cargo-deny` with `.agents/toolchain laravel-rust`.
- Check everything CI checks with `bin/check laravel-rust` from the repository root (`--db mysql|mariadb|pgsql` after `.agents/database start <db>` for another database). CI formats with `cargo fmt` after merge, so formatting never fails a PR.
- Give each component its own file: layout and content in `src/schemas/`, forms and fields in `src/forms/`, read-only entries in `src/infolists/`. Keep `Schema` re-exported at the crate root.
- The request pipeline is in `src/forms/form.rs` (values in `src/forms/form/values.rs`, hooks in `src/forms/form/hooks.rs`), and `src/tree.rs` resolves the schema per request.
- `src/subject.rs` defines request-local subjects. Binding a subject never fills or persists form state. `src/persistence/` owns opt-in root + owned has-one/has-many mappings (`database` feature plus a Laravel driver). Each Form owns its root independently, including same-model siblings. Keep `fill_using()` / `submit_using()` usable for data-only and manual forms; do not infer persistence from subjects, state paths or component nesting.
- Built-in and custom components use the same public APIs: `CustomComponent` for layout and content, `Entry::custom` and `entry_builders!` for entries, `Field`, `FieldBase` and `field_builders!` for fields. Never special-case a field type; add shared behaviour to `FieldBase` or a defaulted `Field` method. `tests/custom_field.rs` keeps that true.
- Item identity goes through `Field::item_identity()`, not browser item keys. Use `Repeater::record_identity(true)` with mapped collections; it preserves untrusted selectors, never grants record access or saves by itself.
- Public API rules, shared with Laravel PHP and Laravel Go, are in the `designing-neo-apis` skill. Internal style is in `STYLE.md`; the demo's Filament frontend files follow `../ui/STYLE.md`.
- For UI SDK work in the demo frontend, load the project-local `ui-sdk` skill and follow `../ui/AGENTS.md`. Version-matched SDK docs are in `demo/node_modules/@ui-sdk/react/docs/`; `npm ci` in `demo/` installs them.
- Panel CSS loads through `vite_theme()` and the root view, not React imports. Keep each demo panel's overrides and custom component CSS in its theme; shared design tokens and Tailwind `@apply` styles belong in `../ui/` and follow its cascade rules. The Filament Vite plugin includes the Tailwind compiler.
- Test behaviour over HTTP in `filament/tests/`, one file per area, with the app from `tests/common/mod.rs`. Behaviour shared by Laravel PHP, Laravel Rust and Laravel Go belongs in `../conformance/cases/` instead (`cargo test --all-features --test conformance`). Update the fixtures in all three implementations together.
- Update `docs/` in the same commit as an API or behaviour change, with the `writing-neo-docs` skill.
- Review security, when asked, with the `reviewing-neo-security` skill.
