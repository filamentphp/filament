# Filament for Rust

- `filament/` is the `filament-rust` crate, imported as `filament`. `demo/` is a Laravel Rust app that uses it through a path dependency.
- `rust-toolchain.toml` pins the toolchain; install it and `cargo-deny` with `.agents/toolchain rust`.
- In `filament/`, check changes with `cargo clippy --all-targets -- -D warnings`, `cargo test`, `RUSTDOCFLAGS='-D warnings' cargo doc --no-deps`, and `cargo deny check`. CI also lints and tests `demo/`.
- Format with `cargo fmt`. CI commits formatting on 5.x, so it doesn't fail on it.
- In `demo/`, each panel has its own file in `src/panels/` (such as `admin.rs` with `pub fn panel()`), and each of its pages its own file beside it (such as `admin/settings.rs` with `pub fn page()`). Follow this for new panels, pages, and other Filament definitions.
