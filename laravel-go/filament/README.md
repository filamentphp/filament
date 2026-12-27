# Filament for Laravel Go

> [!WARNING]
> Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees.

Filament for Laravel Go builds admin panels for [Laravel Go](https://laravel.com/go) applications. You describe each page in Go, and Filament renders it with React through [Inertia](https://inertiajs.com). The `github.com/filamentphp/filament-laravel-go` module's root package is `filament`, with components in `schemas`, `forms`, `infolists`, `actions` and `tables`, and resource filters in `filters`.

## Getting started

Follow the [installation guide](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/01-introduction/02-installation.md) to add Filament to your application, then build a settings page with the [quickstart](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/01-introduction/03-quickstart.md).

## What's included

- [Panels](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/01-overview.md), [pages](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/02-pages.md), [navigation](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/04-navigation.md) and [themes](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/03-themes.md)
- [Authentication](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/05-authentication.md) with customizable login, registration, password reset, email verification and profile pages
- [Tenancy](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/06-tenancy.md) with membership checks, tenant routes, scoped model queries, resource-specific reads and tenant association through model persistence or a `Creating()` hook
- [Plugins](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/07-plugins.md) that bundle a module's resources, pages and components for the panels that use them
- [Schemas](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/01-overview.md) with [sections](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/03-sections.md), [empty states](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/07-empty-states.md), [callouts](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/09-callouts.md), [text, icons, images and lists](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/04-primes.md), [custom components](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/05-custom-components.md) and [expressions](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/06-expressions.md)
- [Forms](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/01-overview.md) with [text inputs](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/02-text-input.md), [textareas](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/15-textarea.md), [checkboxes](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/01-overview.md#adding-a-checkbox), [toggles](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/03-toggle.md), [selects](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/03-select.md), [repeaters](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/04-repeater.md), [key-value fields](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/04-key-value.md), [file uploads](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/10-file-upload.md), [custom fields](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/06-custom-fields.md) and [live updates](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/05-live-updates.md)
- [Subjects](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/07-subjects.md) and [model persistence](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/08-persistence.md) for records, owned has-one and has-many relationships and [links to existing records](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/04-forms/03-select.md#integrating-with-a-model-relationship)
- [Real-time updates](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/07-realtime.md) for read-only components and protected edit forms bound to models or explicitly keyed subjects
- [Polling](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/08-polling.md) for timed read-only component refreshes
- [Inbox](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/09-inbox.md) for outstanding work by person or group
- [Timelines](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/09-timeline.md) for activity from independently authorized sources
- [Record history](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/11-record-history.md) for committed changes to selected model attributes
- [Lazy loading](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/01-overview.md#lazy-loading-a-child-schema) for child schemas, read-only components and [entry values](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/05-infolists/01-overview.md#loading-entry-state-lazily), individually or in groups
- [Presence](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/09-presence.md) for other participants on a page or record and the fields they have in focus
- [Discussions](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/10-discussions.md) for conversations on pages and records
- [Collaboration center](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/03-schemas/11-collaboration-center.md) for joined and followed discussions, unread messages and mentions
- [Infolists](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/05-infolists/01-overview.md) with text entries, [key-value entries](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/05-infolists/05-key-value-entry.md) and [repeatable entries](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/05-infolists/03-repeatable-entry.md)
- [Actions](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/01-overview.md), [modals](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/02-modals.md), [action groups](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/03-grouping-actions.md), a [create action](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/04-create.md) and a [delete action](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/07-delete.md)
- [Resources](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/08-resources/01-overview.md) with [list pages](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/08-resources/03-listing-records.md), scoped lookups, readable attributes, named lists, filtering, sorting and pagination
- [Shared actions](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/01-overview.md#sharing-an-action-across-interfaces) on panels and resources, callable from a schema or without a page
- [Bulk actions](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/01-overview.md#running-an-action-on-selected-records) for selected resource records with a separate transaction and result for each key
- [Approvals](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/06-actions/09-approvals.md) that bind a reviewer's decision to one execution of a shared record action, including cross-panel reviews, bulk actions and edits applied by the reviewer
- An opt-in [resource API](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/08-resources/02-api.md) for declared record attributes, searchable lists and shared record actions, with an optional OpenAPI 3.1 document
- [Panel inspection](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/02-panels/08-inspection.md) of which interfaces expose each read and action, and the restrictions each applies
- Opt-in [data sources](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/08-resources/04-data-sources.md) that answer records, lists and options for views built in the browser
- [Tables](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/09-tables/01-overview.md) with resource lists, model queries or custom records, text and custom columns, [filters](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/09-tables/02-filters.md), a [query builder](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/09-tables/03-query-builder.md) and record URLs
- [Database notifications](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/10-notifications/02-database-notifications.md) with unread counts and optional pop-ups
- [Testing pages and forms](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/11-testing/01-overview.md) with `filamenttest.Page()` and Laravel's HTTP test client

See [notifications](https://github.com/filamentphp/filament/blob/5.x/laravel-go/docs/10-notifications/01-overview.md) for popup messages and action feedback.

Create, view and edit resource pages, widgets, and belongs-to and many-to-many persistence aren't available yet.

## Contributing

Please open issues and pull requests in the [Filament monorepo](https://github.com/filamentphp/filament).
