# Filament for Rust

- `filament/` is the `filament-rust` crate, imported as `filament`. `demo/` is a Laravel Rust app that uses it through a path dependency.
- `rust-toolchain.toml` pins the toolchain; install it and `cargo-deny` with `.agents/toolchain rust`.
- In `filament/`, check changes with `cargo clippy --all-targets -- -D warnings`, `cargo test`, `RUSTDOCFLAGS='-D warnings' cargo doc --no-deps`, and `cargo deny check`. CI also lints and tests `demo/`.
- Format with `cargo fmt`. CI commits formatting on 5.x, so it doesn't fail on it.
