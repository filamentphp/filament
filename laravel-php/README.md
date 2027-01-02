# Filament for Laravel PHP

> [!WARNING]
> Filament for Laravel PHP is unreleased and experimental, with no compatibility guarantees.

Filament for Laravel PHP builds admin panels for [Laravel](https://laravel.com) applications. You describe each page in PHP, and Filament renders it with React through [Inertia](https://inertiajs.com). The `filament/laravel` package uses the `Filament` namespace.

## Getting started

Follow the [installation guide](docs/01-introduction/02-installation.md) to add Filament to your application, then build a settings page with the [quickstart](docs/01-introduction/03-quickstart.md).

## What's included

- [Panels](docs/02-panels/01-overview.md), [pages](docs/02-panels/02-pages.md), [navigation](docs/02-panels/04-navigation.md) and [themes](docs/02-panels/03-themes.md)
- [Authentication](docs/02-panels/05-authentication.md) with customizable login, registration, profile, password reset and email verification pages
- [Multi-factor authentication](docs/02-panels/09-multi-factor-authentication.md) with authenticator apps, recovery codes and application-provided email codes
- [Tenancy](docs/02-panels/06-tenancy.md) with membership checks and tenant-scoped model queries
- [Plugins](docs/02-panels/07-plugins.md) that bundle a package's resources, pages and components for the panels that enable them
- [Schemas](docs/03-schemas/01-overview.md) with [sections](docs/03-schemas/03-sections.md), [tabs](docs/03-schemas/04-tabs.md), [empty states](docs/03-schemas/07-empty-states.md), [callouts](docs/03-schemas/09-callouts.md), [text, icons, images and lists](docs/03-schemas/04-primes.md), [custom components](docs/03-schemas/05-custom-components.md) and [expressions](docs/03-schemas/06-expressions.md)
- [Forms](docs/04-forms/01-overview.md) with [text inputs](docs/04-forms/02-text-input.md), [textareas](docs/04-forms/15-textarea.md), [rich editors](docs/04-forms/16-rich-editor.md), [checkboxes](docs/04-forms/01-overview.md#adding-a-checkbox), [checkbox lists](docs/04-forms/03-checkbox-list.md), [toggles](docs/04-forms/03-toggle.md), [radio groups](docs/04-forms/03-radio.md), [toggle buttons](docs/04-forms/03-toggle-buttons.md), [color pickers](docs/04-forms/17-color-picker.md), [selects](docs/04-forms/03-select.md), [repeaters](docs/04-forms/04-repeater.md), [builders](docs/04-forms/13-builder.md), [key-value fields](docs/04-forms/04-key-value.md), [file uploads](docs/04-forms/10-file-upload.md), [custom fields](docs/04-forms/06-custom-fields.md) and [live updates](docs/04-forms/05-live-updates.md)
- [Date and time pickers](docs/04-forms/08-date-time-picker.md) and [date range pickers](docs/04-forms/09-date-range-picker.md) with presets
- [Subjects](docs/04-forms/07-subjects.md) and [Eloquent persistence](docs/04-forms/08-persistence.md) for records, owned relationships and linked records
- [Real-time updates](docs/03-schemas/07-realtime.md) for read-only components and protected edit forms bound to models or explicitly keyed subjects
- [Polling](docs/03-schemas/08-polling.md) for timed read-only component refreshes
- [Inbox](docs/03-schemas/09-inbox.md) for outstanding work by person or group, including review requests and delegated tasks waiting for an answer
- [Lazy loading](docs/03-schemas/01-overview.md#lazy-loading-a-child-schema) for child schemas, read-only components and [entry values](docs/05-infolists/01-overview.md#loading-entry-state-lazily), individually or in groups
- [Timelines](docs/03-schemas/09-timeline.md) for activity from independently authorized sources
- [Presence](docs/03-schemas/09-presence.md) for participants on a page or record and the fields they have in focus
- [Discussions](docs/03-schemas/10-discussions.md) for conversations on pages and records
- [Agents](docs/02-panels/10-agents.md) for conversations and delegated tasks with your Laravel AI SDK agent, reversible draft edits and suggestions for drafts and tables
- [Collaboration center](docs/03-schemas/11-collaboration-center.md) for joined and followed discussions, unread messages and mentions
- [Record history](docs/03-schemas/11-record-history.md) for tracking changes and optionally restoring retained previous values through a shared action
- [Infolists](docs/05-infolists/01-overview.md) with text entries, [icon entries](docs/05-infolists/06-icon-entry.md), [color entries](docs/05-infolists/07-color-entry.md), [image entries](docs/05-infolists/08-image-entry.md), [key-value entries](docs/05-infolists/05-key-value-entry.md) and [repeatable entries](docs/05-infolists/03-repeatable-entry.md)
- [Actions](docs/06-actions/01-overview.md), [modals](docs/06-actions/02-modals.md), [action groups](docs/06-actions/03-grouping-actions.md), and prebuilt [create](docs/06-actions/04-create.md), [edit](docs/06-actions/05-edit.md), [view](docs/06-actions/06-view.md), [delete, restore and force delete](docs/06-actions/07-delete.md) and [replicate](docs/06-actions/10-replicate.md) actions
- [Shared actions](docs/06-actions/01-overview.md#sharing-an-action-across-interfaces) on panels and resources, callable from a schema or without a page
- [Bulk actions](docs/06-actions/01-overview.md#running-an-action-on-selected-records) for selected resource records with a separate transaction and result for each key
- [CSV imports](docs/06-actions/11-import.md) with column matching, background validation and private failed-row downloads
- [Exports](docs/06-actions/12-export.md) of filtered or selected records to private CSV and XLSX files
- [Approvals](docs/06-actions/09-approvals.md) that bind a reviewer's decision to one execution of a shared action, including bulk actions, actions without a record, changes the reviewer edits and applies, and standalone decisions
- [Resources](docs/08-resources/01-overview.md) with [list pages](docs/08-resources/03-listing-records.md), [create pages](docs/08-resources/04-creating-records.md), [edit pages](docs/08-resources/05-editing-records.md), [view pages](docs/08-resources/05-viewing-records.md), [custom record pages](docs/08-resources/07-custom-pages.md) with [record sub-navigation](docs/08-resources/01-overview.md#resource-sub-navigation), scoped lookups, readable attributes, named lists, search, filters, sorting and pagination
- [Relation managers and relation pages](docs/08-resources/07-managing-relationships.md) for listing a record's related records
- An opt-in [resource API](docs/08-resources/02-api.md) for reading, creating, updating and deleting records, with searchable lists and an optional OpenAPI 3.1 document for reads and shared record actions
- [Panel inspection](docs/02-panels/08-inspection.md) of which interfaces expose each read and action, and the restrictions each applies
- [Localization](docs/02-panels/09-localization.md) with English and Arabic translations and right-to-left layouts
- [Data sources](docs/08-resources/04-data-sources.md) for browser reads and resources that list, read and optionally write records without a model
- [Tables](docs/09-tables/01-overview.md) with resource lists, Eloquent queries or application records, text, icon, color, [image](docs/09-tables/11-image-column.md) and custom columns, [responsive layouts](docs/09-tables/07-layout.md), [global and individual search](docs/09-tables/01-overview.md#searching-records), [filters](docs/09-tables/02-filters.md), a [query builder](docs/09-tables/03-query-builder.md), [grouping](docs/09-tables/06-grouping.md), record links and [bulk actions](docs/09-tables/04-actions.md)
- [Database notifications](docs/10-notifications/02-database-notifications.md) with an unread count and optional pop-ups
- [Broadcast notifications](docs/10-notifications/03-broadcast-notifications.md) for live pop-ups and updates to the unread count and open list
- An optional [Spatie tags plugin](spatie-laravel-tags-plugin/README.md) with a tags input, table column and infolist entry for [`spatie/laravel-tags`](https://spatie.be/docs/laravel-tags)
- An optional [Spatie media library plugin](spatie-laravel-media-library-plugin/README.md) with a file upload, rich editor attachments, image column and image entry for [`spatie/laravel-medialibrary`](https://spatie.be/docs/laravel-medialibrary)
- Testing [pages and forms](docs/11-testing/01-overview.md), [tables](docs/11-testing/03-testing-tables.md) and [actions](docs/11-testing/05-testing-actions.md) with Laravel HTTP tests

See [notifications](docs/10-notifications/01-overview.md) for popup messages and action feedback.

Standard view pages, widgets, and belongs-to and many-to-many persistence aren't available yet.

## Contributing

Please open issues and pull requests in the [Filament monorepo](https://github.com/filamentphp/filament).
