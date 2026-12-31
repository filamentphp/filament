---
title: Global search
---

## Enabling global search

Use `globallySearchable()` on each resource you want users to search from the topbar. By default, Filament searches [attributes](attributes) marked `searchable()` and uses `recordTitleAttribute()` for each result's title, falling back to the record key:

```php
use App\Models\Project;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schema;

Resource::make(Project::class)
    ->globallySearchable()
    ->recordTitleAttribute('name')
    ->attributes([
        Attribute::make('name')
            ->searchable(),
        Attribute::make('status'),
    ])
    ->infolist(Schema::make()
        ->components([TextEntry::make('name')]))
    ->pages(['view' => ViewRecord::route('/{record}')]);
```

Filament checks the resource's scope, tenant and read permissions. It opens the record's [view page](viewing-records), then tries the [edit page](editing-records) if the user can edit the record. Without either page, it opens the record's view or edit [dialog on the list](listing-records#managing-records-in-dialogs) when the resource's table has that row action. Filament omits results without an accessible destination.

If the model uses a custom route key, include it in the resource's readable attributes.

On a resource class, you may override `getGloballySearchableAttributes()`, `getGlobalSearchResultTitle()`, `getGlobalSearchResultDetails()` and `getGlobalSearchResultUrl()`.

## Choosing which attributes to search

Use `globallySearchableAttributes()` to replace the default search fields. To search a related value, allow the relationship and include its attribute using dot notation:

```php
use App\Models\Project;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->globallySearchable()
    ->relationships(['organization'])
    ->attributes([
        Attribute::make('name'),
        Attribute::make('organization.name'),
    ])
    ->globallySearchableAttributes(['name', 'organization.name']);
```

<DynamicSetting language="php" methods="globallySearchableAttributes()" expressions="none" />

Filament searches a collection such as `tasks.title` without loading the tasks. Scope the relationship query to tasks the user may read. Result callbacks and details receive single values, not collections.

## Disabling search term splitting

Each word may match a different attribute. Users can quote a phrase to keep the words together. Use `splitGlobalSearchTerms(false)` to search the entire input as one phrase.

## Customizing result titles and details

Pass an array of labels and readable attribute names to `globalSearchResultDetails()`. Result callbacks receive a `Record` containing only the attributes the user may view. A details callback returns labels and display values instead of attribute names:

```php
use App\Models\Project;
use Filament\Resources\Record;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->globalSearchResultTitle(static fn (Record $record): string => "Project #{$record->key}")
    ->globalSearchResultDetails(['Status' => 'status']);
```

<DynamicSetting language="php" methods="globalSearchResultTitle() globalSearchResultDetails()" expressions="none" />

## Customizing result URLs

Use `globalSearchResultUrl()` to open another page. A link to a registered record page must target the same resource and record. Return `null` to omit the result.

For a nested record, supply the parent in the URL. This example assumes the resource scope already checks access to the parent and destination, and that the `organization` relationship and `organization.id` attribute are readable, including in any `only()` selection on the default list:

```php
use App\Models\Project;
use Filament\Resources\Record;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->globalSearchResultUrl(static fn (Record $record): ?string => isset($record->attributes['organization.id'])
        ? route('organizations.projects.show', [$record->attributes['organization.id'], $record->key])
        : null);
```

<DynamicSetting language="php" methods="globalSearchResultUrl()" expressions="none" />

## Limiting results

Filament fetches up to 50 matches per resource in ascending record key order before checking individual records. Use `globalSearchResultsLimit()` to change the limit:

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->globalSearchResultsLimit(10);
```

## Ordering resource groups

Use `globalSearchSort(-1)` to show a resource before those with the default order of zero. Resources with the same sort order appear in registration order.

## Configuring keyboard shortcuts

Use `globalSearchKeyBindings()` on the panel to focus search with a shortcut:

```php
use Filament\Panel;

Panel::make('admin')
    ->globalSearchKeyBindings(['command+k', 'ctrl+k']);
```

## Configuring the search delay

Filament waits 500 milliseconds after the user stops typing. Use `globalSearchDebounce(250)` on the panel to reduce the delay to 250 milliseconds.

<DynamicSetting language="php" methods="globalSearchDebounce()" expressions="none" />

## Disabling global search

Use `globallySearchable(false)` on a resource or `globalSearch(false)` on the whole panel.
