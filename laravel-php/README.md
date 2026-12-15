# Filament for Laravel PHP

Filament for Laravel PHP builds admin panels with Laravel, Inertia and React. This implementation is experimental and unpublished, with no compatibility guarantees.

Start with the [installation guide](docs/01-introduction/02-installation.md) to add Filament to your own Laravel application. Then build a settings form with the [quickstart](docs/01-introduction/03-quickstart.md).

## Keeping the scope experimental

`filament/laravel` and its `Filament` namespace are development names and can change before publishing. PHP 8.4 / Laravel 13 is a development baseline, not a released support matrix.

Named schema actions support dropdowns and button groups, server callbacks, navigation, confirmation and validated input. `Action::schema()` displays content on its own. On a writing action it creates an isolated editor and passes validated data to the action in its owner's scope. Actions can check permissions, limit attempts, validate the parent without saving and run hooks and handlers in a database transaction. After success, an action can [open a sibling dialog](docs/06-actions/01-overview.md#opening-another-action-after-success) with new arguments.

Any keyed component can also own modal or slideover content with independent forms and nested editors. `lazy(false)` prepares content for request-free opening. Use lazy preparation when initialization depends on opening arguments or fresh server data. Dismissal guards protect dirty drafts and pending writes; dismissing a dialog cannot roll back server work, and no automatic transaction spans persistence and owner handoff.

Routed layers and a generic presentation registry are not implemented. Resources, tables, standalone notifications, belongs-to and many-to-many persistence, and automatic Select relationship integration are also not implemented. Passing tests does not establish production capacity or release readiness.

## Exploring the documentation

- [Panels](docs/02-panels/01-overview.md), [pages](docs/02-panels/02-pages.md) and [themes](docs/02-panels/03-themes.md) cover routing, access control and styling.
- [Schemas](docs/03-schemas/01-overview.md) cover layouts, [section headers and footers](docs/03-schemas/02-sections.md#composing-section-headers-and-footers), [text, unordered lists](docs/03-schemas/03-primes.md), [custom components](docs/03-schemas/04-custom-components.md) and [owned surfaces](docs/03-schemas/04-custom-components.md#owning-separately-mounted-content). Import `Schema` from `Filament` and components such as `Section` from `Filament\Schemas\Components`. [Actions](docs/06-actions/01-overview.md) run callbacks and open confirmations or editors. [Expressions](docs/03-schemas/05-expressions.md) update settings in the browser without a request.
- [Forms](docs/04-forms/01-overview.md), [text inputs](docs/04-forms/02-text-input.md) and [selects](docs/04-forms/03-select.md) cover filling, validation and submission. [Live updates](docs/04-forms/05-live-updates.md) run server callbacks and hooks as fields change.
- [Repeaters](docs/04-forms/04-repeater.md) cover nested item lists, editable table layouts, dynamic item fields and [editing items without a request](docs/04-forms/04-repeater.md#editing-items-without-a-request) in fixed forms.
- [Subjects](docs/04-forms/07-subjects.md) supply arrays and PHP objects to schemas, components and callbacks without saving them. [Eloquent persistence](docs/04-forms/08-persistence.md) loads and saves attributes and owned has-one/has-many relationships, including related row ordering.
- [File upload fields](docs/04-forms/10-file-upload.md) in page schemas accept single or multiple files and support image editing. Attach a reusable [upload policy](docs/04-forms/09-uploads.md) to a field or custom editor. The page handles uploads without separate routes, and each temporary reference belongs to one component. Send whole files through Laravel or directly to private S3, optionally using [S3 multipart uploads](docs/04-forms/09-uploads.md#uploading-in-chunks) for larger files. Store paths or application IDs on submission. Uploads inside action dialogs aren't supported.
- [Infolists](docs/05-infolists/01-overview.md) display read-only entries from a subject or preview form edits in the same schema. [Repeatable entries](docs/05-infolists/02-repeatable-entry.md) show a collection or Eloquent relationship as a list, grid or table.

## Trying S3 multipart uploads in the demo

The demo uses private local storage by default. To try direct PDF uploads on `/admin/file-uploads`, set `FILAMENT_DEMO_S3=true` in `demo/.env`. Configure `AWS_ENDPOINT` with the same browser- and server-accessible S3 endpoint, plus `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET`, `AWS_DEFAULT_REGION` and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Use a private bucket with [CORS, permissions and lifecycle rules](docs/04-forms/09-uploads.md#uploading-directly-to-s3). Never expose server credentials to the frontend.

PDFs up to 5 MiB use a single signed `PUT`. Larger PDFs, up to 8 MiB, use 5 MiB parts. Temporary PDF links point to S3. Photos and all saved files stay on the local disk.
