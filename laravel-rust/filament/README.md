# Filament for Laravel Rust

> [!WARNING]
> Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees.

Filament for Laravel Rust builds admin panels for [Laravel Rust](https://laravel.com/rust) applications. You describe each page in Rust, and Filament renders it with React through [Inertia](https://inertiajs.com). The `filament-laravel` crate is imported as `filament`.

## Getting started

Follow the [installation guide](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/01-introduction/02-installation.md) to add Filament to your application, then build a settings page with the [quickstart](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/01-introduction/03-quickstart.md).

## What's included

- [Panels](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/01-overview.md), [pages](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/02-pages.md), [navigation](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/04-navigation.md) and [themes](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/03-themes.md)
- [Authentication](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/05-authentication.md) with customizable login, registration, password reset, email verification and profile pages
- [Tenancy](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/06-tenancy.md) with registration and profile pages, a searchable tenant menu, tenant paths or domains, membership checks, scoped model queries and resource reads, model hooks and model persistence
- [Plugins](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/07-plugins.md) that bundle a crate's resources, pages and components for the panels that use them
- [Schemas](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/01-overview.md) with [sections](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/03-sections.md), [empty states](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/07-empty-states.md), [callouts](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/09-callouts.md), [text, icons, images and lists](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/04-primes.md), [custom components](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/05-custom-components.md) and [expressions](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/06-expressions.md)
- [Forms](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/01-overview.md) with [text inputs](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/02-text-input.md), [textareas](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/15-textarea.md), [checkboxes](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/01-overview.md#adding-a-checkbox), [toggles](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/03-toggle.md), [radio groups](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/03-radio.md), [selects](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/03-select.md), [repeaters](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/04-repeater.md), [key-value fields](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/04-key-value.md), [file uploads](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/10-file-upload.md), [hidden fields](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/12-hidden.md), [custom fields](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/06-custom-fields.md) and [live updates](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/05-live-updates.md)
- [Subjects](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/07-subjects.md) and [model persistence](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/04-forms/08-persistence.md) for records, owned has-one and has-many relationships, and links to existing records through relationship selects
- [Real-time updates](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/07-realtime.md) for read-only components and protected edit forms bound to models or explicitly keyed subjects
- [Polling](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/08-polling.md) for timed read-only component refreshes
- [Inbox](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/09-inbox.md) for outstanding work by person or group
- [Timelines](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/09-timeline.md) for activity from independently authorized sources
- [Record history](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/11-record-history.md) for committed changes to selected model attributes
- [Lazy loading](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/01-overview.md#lazy-loading-a-child-schema) for child schemas, read-only components and [entry values](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/05-infolists/01-overview.md#loading-entry-state-lazily), individually or in groups
- [Presence](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/09-presence.md) for showing who's on a page or working on a record and which fields they have in focus
- [Discussions](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/10-discussions.md) for conversations on pages and records
- [Collaboration center](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/03-schemas/11-collaboration-center.md) for joined and followed discussions, unread messages and mentions
- [Infolists](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/05-infolists/01-overview.md) with text entries, [key-value entries](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/05-infolists/05-key-value-entry.md) and [repeatable entries](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/05-infolists/03-repeatable-entry.md)
- [Actions](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/01-overview.md), [modals](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/02-modals.md), [action groups](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/03-grouping-actions.md), a [create action](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/04-create.md) and a [delete action](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/07-delete.md)
- [Shared actions](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/01-overview.md#sharing-an-action-across-interfaces) for typed handlers on panels and resources, with or without a page
- [Bulk actions](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/01-overview.md#running-an-action-on-selected-records) for selected resource records with a separate transaction and result for each key
- [Approvals](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/06-actions/09-approvals.md) for requester-run actions, including bulk actions, and record changes that a reviewer edits and applies
- [Resources](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/08-resources/01-overview.md) for scoped record lookups, [list pages](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/08-resources/03-listing-records.md) and paginated lists with caller-dependent attributes, filters, sorting and named lists that inherit defaults
- An opt-in [resource API](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/08-resources/02-api.md) for declared record attributes, searchable lists and shared record actions, with an optional OpenAPI 3.1 document
- [Panel inspection](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/02-panels/08-inspection.md) of which interfaces expose each read and action, and the restrictions each applies
- Opt-in [data sources](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/08-resources/04-data-sources.md) that answer records, lists and options for views built in the browser
- [Tables](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/09-tables/01-overview.md) with resource lists, model queries or application-supplied records, text and custom columns, [filters](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/09-tables/02-filters.md) and a [query builder](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/09-tables/03-query-builder.md)
- [Database notifications](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/10-notifications/02-database-notifications.md) with an unread count and optional pop-ups
- [Testing pages and forms](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/11-testing/01-overview.md) with Laravel's HTTP test client

Model-backed sessions need a Laravel database driver such as `database-sqlite`. Model persistence, registration, profiles, tenancy, resources, table queries, presence, discussions, the collaboration center and model change observers also need Filament's `database` feature. Direct uploads to S3 need its `s3` feature.

See [notifications](https://github.com/filamentphp/filament/blob/5.x/laravel-rust/docs/10-notifications/01-overview.md) for popup messages and action feedback.

Widgets and belongs-to and many-to-many persistence aren't available yet.

## Contributing

Please open issues and pull requests in the [Filament monorepo](https://github.com/filamentphp/filament).
