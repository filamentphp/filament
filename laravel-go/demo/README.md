# Filament demo for Laravel Go

A Laravel Go application demonstrating Filament panels, forms, custom fields and model persistence. It uses the Go module in `../filament` and the shared frontend in `../../ui`. The feature tests in `tests/feature/` show how to test panels over HTTP.

> [!WARNING]
> The login page displays the shared demo credentials. Use disposable data only. Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees.

## Running the demo

In an Amp orb, run this command from the monorepo root:

```bash
.agents/demo start laravel-go
```

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md).

## Trying authentication

Sign in at `/admin` with `admin@example.com` and `password`. The orb seeds this verified administrator on startup. Outside an orb, run `go run . db:seed admin` after migrating.

All three panels share one session. Only administrators can open `/admin`. The `/app` panel uses Laravel's `Authenticate` middleware and accepts any signed-in user. The `/account` panel requires a verified email address.

Sign out and open `/account/register` to try [registration](../docs/02-panels/05-authentication.md). Open the verification link from the application log in the same browser. To try password reset, sign out and request a link at `/account/login`. The orb processes mail immediately. With the default database queue outside an orb, run `go run . queue:work`.

## Trying direct uploads

By default, `/admin/file-uploads` sends whole photos and PDFs through the panel. To send PDFs directly to private S3 storage, set `FILAMENT_DEMO_S3=true` in the demo's `.env` before starting the app. Set `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`. For a path-style S3-compatible service set `AWS_ENDPOINT` to its HTTPS URL and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Leave `AWS_URL` unset. Use an endpoint on a separate origin reachable by the browser and the app. Allow the panel origin in bucket CORS for `PUT` and `GET`, and configure [temporary file and incomplete upload cleanup](../docs/04-forms/11-upload-policies.md#cleaning-up-files).

PDFs over 5 MiB and up to 8 MiB use native S3 multipart upload with 5 MiB parts. Smaller PDFs use one signed `PUT`. Photos and all permanent files stay on `local`.
