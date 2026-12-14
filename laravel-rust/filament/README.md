# Filament for Laravel Rust

> [!WARNING]
> Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees.

Build admin panels for [Laravel Rust](https://laravel.com/rust) applications with Rust schemas and an Inertia + React frontend. The `filament-laravel` crate is imported as `filament`.

Get started with the [installation guide](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/01-introduction/02-installation.md) and [quickstart](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/01-introduction/03-quickstart.md). Filament provides panels, pages, sections, text, actions, modal editors, forms, text inputs, selects, [file uploads](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/10-file-upload.md) and repeaters. Import `Schema` from `filament` and components such as `Section` and `Action` from `filament::schemas`. Build [infolists](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/05-infolists/01-overview.md) by adding `TextEntry` for read-only values and `RepeatableEntry` for collections from `filament::infolists` directly to a page or form schema. You may also build custom components, fields and entries, or opt into model and owned-relationship persistence.

Attach a reusable [upload policy](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/09-uploads.md) directly to `FileUpload`, custom fields or editors in the page schema, not modal forms. The page handles uploads and metadata lookups with per-policy rate limits. Authorize each operation, receive files on a private local or S3 disk and choose whether to submit references, stored paths or application IDs. Enable the `s3` feature for direct uploads to private S3, including native multipart transfers with signed PUTs for up to 1,000 parts.

Please open issues and pull requests in the [Filament monorepo](https://github.com/filamentphp/filament).
