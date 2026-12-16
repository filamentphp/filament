# Filament demo for Laravel PHP

A Laravel application with three Filament panels: `/admin` is public, `/app` uses Laravel's `auth` middleware, and `/account` includes login, registration, password reset and email verification. It uses the `filament/laravel` package in `../filament` and the shared frontend in `../../ui`. The feature tests in `tests/` show how to test panels over HTTP.

> [!WARNING]
> The demo includes a public panel for trying features. Add authentication and application authorization before using its examples with private data. Filament for Laravel PHP is unreleased and experimental, with no compatibility guarantees.

## Running the demo

In an Amp orb, run this command from the monorepo root:

```bash
.agents/demo start laravel-php
```

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md).

## Trying authentication

Open `/account/register` and create a test account. With Laravel's `log` mailer, open the verification link in `storage/logs/laravel.log` in the same browser. After signing out, use the password reset link on `/account/login` to request another email.

## Trying direct uploads to private S3

The **File uploads** page at `/admin/file-uploads` uses private local storage by default. To send PDFs directly to private S3, set `FILAMENT_DEMO_S3=true` in `.env`. Set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET` and `AWS_DEFAULT_REGION`. For path-style S3-compatible storage, set `AWS_ENDPOINT` to an endpoint both the app and the browser can reach, and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Configure the bucket's [CORS, permissions and lifecycle rules](../docs/04-forms/11-upload-policies.md#uploading-directly-to-s3). Never expose server credentials to the frontend.

PDFs up to 5 MiB use one signed `PUT`. Larger PDFs, up to 8 MiB, use multipart uploads with 5 MiB parts. Photos and all saved files stay on the local disk.
