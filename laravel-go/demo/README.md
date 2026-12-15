# Filament demo for Laravel Go

A Laravel Go app with two Filament panels: `/admin` is public, and `/app` requires a logged-in user. It uses the Go module in `../filament` and the shared frontend in `../../ui`. The feature tests show how to test panels over HTTP.

## Starting the demo

In an Amp orb, run this command from the monorepo root:

```bash
.agents/demo start laravel-go
```

> [!WARNING]
> The demo includes a public panel for trying features. Add authentication and application authorization before using its examples with private data.

## Trying direct uploads

By default, `/admin/file-uploads` sends whole photos and PDFs through the panel. To send PDFs directly to private S3 storage, set `FILAMENT_DEMO_S3=true` in the demo's `.env` before starting the app. Set `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`. For a path-style S3-compatible service set `AWS_ENDPOINT` to its HTTPS URL and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Leave `AWS_URL` unset. Use an endpoint on a separate origin reachable by the browser and the app. Allow the panel origin in bucket CORS for `PUT` and `GET`, and configure [temporary file and incomplete upload cleanup](../docs/04-forms/11-upload-policies.md#cleaning-up-files).

PDFs over 5 MiB and up to 8 MiB use native S3 multipart upload with 5 MiB parts. Smaller PDFs use one signed `PUT`. Photos and all permanent files stay on `local`.
