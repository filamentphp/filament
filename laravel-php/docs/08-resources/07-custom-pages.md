---
title: Custom pages
---

## Registering a custom page

You may add your own pages to a resource. Register each one in `getPages()` with a name and a path relative to the resource's URL:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Text;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'sort' => Page::route('/sort')
            ->content([
                Text::make('Drag projects into the order you want.'),
            ]),
    ];
}
```

Static paths take precedence over paths with `{record}`. Two paths with `{record}` can't match the same URL. Only `index` appears in the navigation.

To define the page in a class, extend `Page`, override `configureContent()` as on [panel pages](../panels/pages#defining-a-page-class), and register `SortProjects::route('/sort')`.

## Using a resource record

Use `RecordPage` for a page about one record, with `{record}` in its path. Filament resolves the record through the [resource query](overview#restricting-records) and [tenant scope](../panels/tenancy) on every request. If the record is missing, deleted or can't be viewed, the page returns a 404:

```php
use App\Models\Project;
use Filament\Resources\Pages\RecordPage;
use Filament\Schemas\Components\Text;

RecordPage::route('/{record}/report')
    ->content([
        Text::make(static fn (Project $record): string => "Report for {$record->name}"),
    ]);
```

Components, header actions and page callbacks receive the record as `$record`. In a page class, call `getRecord()` or `getRecordTitle()` from a callback. If the resource has a `recordTitleAttribute()`, the breadcrumbs show the record title before the page title.

Link to the page with `$projects->getUrl('report', ['record' => $project])`, as described in [generating URLs to resource pages](listing-records#generating-urls-to-resource-pages).

## Authorizing access

Opening the page and calling its components requires resource access and permission to view the record. Use `authorizeAccess()` to add your own check, which receives the record. Filament runs it again on every component call:

```php
use App\Models\Project;
use Filament\Resources\Pages\RecordPage;
use Illuminate\Auth\Access\Response;

RecordPage::route('/{record}/report')
    ->authorizeAccess(static fn (Project $record): Response => $record->status === 'archived' ? Response::deny() : Response::allow());
```

You may also pass a fixed `Response`, or `null` to remove the check.

To add another page that saves part of the record, [create another edit page](editing-records#creating-another-edit-page).
