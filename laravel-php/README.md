# Filament for Laravel PHP

Filament for Laravel PHP builds admin panels with Laravel, Inertia and React. This implementation is experimental and unpublished, with no compatibility guarantees.

Start with the [installation guide](docs/01-introduction/02-installation.md) to add Filament to your own Laravel application. Then build a settings form with the [quickstart](docs/01-introduction/03-quickstart.md).

## Keeping the scope experimental

`filament/laravel` and its `Filament` namespace are development names and can change before publishing. PHP 8.4 / Laravel 13 is a development baseline, not a released support matrix.

Named schema actions support dropdowns and button groups, server callbacks, navigation, confirmation and validated input. `Action::schema()` displays content on its own. On a writing action it creates an isolated editor and passes validated data to the action in its owner's scope. Actions can check permissions, limit attempts, validate the parent without saving and run hooks and handlers in a database transaction. After success, an action can [open a sibling dialog](docs/03-schemas/03-actions.md#opening-another-action-after-success) with new arguments.

Any keyed component can also own modal or slideover content with independent forms and nested editors. `lazy(false)` prepares content for request-free opening. Use lazy preparation when initialization depends on opening arguments or fresh server data. Dismissal guards protect dirty drafts and pending writes; dismissing a dialog cannot roll back server work, and no automatic transaction spans persistence and owner handoff.

Routed layers and a generic presentation registry are not implemented. Resources, tables, standalone notifications, belongs-to and many-to-many persistence, and automatic Select relationship integration are also not implemented. Passing tests does not establish production capacity or release readiness.

## Exploring the documentation

- [Panels](docs/02-panels/01-overview.md), [pages](docs/02-panels/02-pages.md) and [themes](docs/02-panels/03-themes.md) cover routing, access control and styling.
- [Schemas](docs/03-schemas/01-overview.md) cover layouts, section headers and footers, text, unordered lists, custom components and owned surfaces. Import `Schema` from `Filament` and components such as `Section` from `Filament\Schemas\Components`. [Actions](docs/03-schemas/03-actions.md) run callbacks and open confirmations or editors. [Expressions](docs/03-schemas/02-expressions.md) update settings in the browser without a request.
- [Forms](docs/04-forms/01-overview.md), [text inputs](docs/04-forms/02-text-input.md) and [selects](docs/04-forms/03-select.md) cover filling, validation and submission. [Live updates](docs/04-forms/05-live-updates.md) run server callbacks and hooks as fields change.
- [Repeaters](docs/04-forms/04-repeater.md) cover nested item lists, editable table layouts, dynamic item fields and [editing items without a request](docs/04-forms/04-repeater.md#editing-items-without-a-request) in fixed forms.
- [Subjects](docs/04-forms/06-subjects.md) supply arrays and PHP objects to schemas, components and callbacks without saving them. [Eloquent persistence](docs/04-forms/07-persistence.md) loads and saves attributes and owned has-one/has-many relationships, including related row ordering.
- [Infolists](docs/05-infolists/01-overview.md) display read-only entries from a subject or preview form edits in the same schema. [Repeatable entries](docs/05-infolists/02-repeatable-entry.md) show a collection or Eloquent relationship as a list, grid or table.
