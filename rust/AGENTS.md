# Filament for Rust

- `filament/` is the `filament-rust` crate, imported as `filament`. `demo/` is a Laravel Rust app that uses it through a path dependency.
- `rust-toolchain.toml` pins the toolchain; install it and `cargo-deny` with `.agents/toolchain rust`.
- In `filament/`, check changes with `cargo clippy --all-targets -- -D warnings`, `cargo test`, `RUSTDOCFLAGS='-D warnings' cargo doc --no-deps`, and `cargo deny check`. CI also lints and tests `demo/`.
- Format with `cargo fmt`. CI commits formatting on 5.x, so it doesn't fail on it.
- Apps keep their Filament code in `src/filament/`, one definition per file. With one panel, `src/filament.rs` defines it (`pub fn panel()`) and its pages live in `src/filament/pages/`. With several, as in `demo/`, each panel has a module (`src/filament/admin.rs`) with its pages in `src/filament/admin/pages/` (`settings.rs` with `pub fn page()`), and code shared by panels, such as custom components, sits directly in `src/filament/`. Refer to it as `crate::filament` so it isn't confused with the `filament` crate. Themes go in `resources/css/filament/<panel>/theme.css`.
- In `filament/`, each component has its own file: schema components in `src/schema/` (such as `section.rs`) and fields and forms in `src/forms/` (such as `select.rs`), with the parent module only declaring and re-exporting them. Apps' custom components follow the same rule.
- Panels have no access control of their own; apps protect them with `Panel::middleware()`, as `demo/`'s `app` panel does with `Authenticate`. Validate fields' setup in `Panel::register` so mistakes fail at startup, not with a panic during a request.
