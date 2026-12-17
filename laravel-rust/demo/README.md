# Filament demo for Laravel Rust

A [Laravel Rust](https://laravel.com/rust) application demonstrating Filament panels, forms, custom fields and model persistence. It uses the `filament-laravel` crate in `../filament` and the shared frontend in `../../ui`.

> [!WARNING]
> The login page displays the shared demo credentials. Use disposable data only. Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees.

## Running the demo

From the monorepo root in an Amp orb, run:

```bash
.agents/demo start laravel-rust
```

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md). The demo's `tests/` directory shows how to test its panels over HTTP.

## Trying authentication

Sign in at `/admin` with `admin@example.com` and `password`. The orb seeds this verified administrator on startup. Outside an orb, run `cargo run -- db:seed admin` after migrating.

All three panels share one session. Only administrators can open `/admin`. The `/app` panel uses Laravel's `Authenticate` middleware and accepts any signed-in user. The `/account` panel requires a verified email address.

Sign out and open `/account/register` to try [registration](../docs/02-panels/05-authentication.md). Open the verification link from the application log in the same browser. To try password reset, sign out and request a link at `/account/login`. The orb processes mail immediately. With the default database queue outside an orb, run `cargo run -- queue:work`.

## Trying direct uploads to private S3

The **File uploads** page uses the private `local` disk by default. To send PDFs directly to a disposable private bucket, set `FILAMENT_DEMO_S3=true` and configure Laravel Rust's `s3` disk with `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`. For path-style S3-compatible storage set `AWS_ENDPOINT` to an origin both the app and browser can reach and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Leave `AWS_URL` unset. Configure [bucket access, CORS and cleanup](../docs/04-forms/11-upload-policies.md#using-private-s3-storage), including a lifecycle rule to abort incomplete multipart uploads. Don't expose this public demo with production credentials or data.

Restart the application after changing its environment. PDFs up to 5 MiB use one signed PUT. Larger PDFs up to 8 MiB use native multipart uploads with 5 MiB parts. Photos and all permanent files stay local.
