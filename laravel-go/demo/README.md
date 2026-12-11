# Filament demo for Laravel Go

A Laravel Go app with two Filament panels: `/admin` is public, and `/app` requires a logged-in user. It uses the Go module in `../filament` and the shared frontend in `../../ui`. The feature tests show how to test panels over HTTP.

## Starting the demo

In an Amp orb, run this command from the monorepo root:

```bash
.agents/demo start laravel-go
```

> [!WARNING]
> The demo includes a public panel for trying features. Add authentication and application authorization before using its examples with private data.
