# Filament demo for Laravel Rust

A [Laravel Rust](https://laravel.com/rust) application demonstrating Filament panels, forms, custom fields and model persistence. It uses the `filament-laravel` crate in `../filament` and the shared frontend in `../../ui`.

> [!WARNING]
> This development demo is not a production access-control template. The `/admin` panel is public; `/app` requires a signed-in user. Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees.

## Running the demo

From the monorepo root in an Amp orb, run:

```bash
.agents/demo start laravel-rust
```

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md). The demo's `tests/` directory shows how to test its panels over HTTP.
