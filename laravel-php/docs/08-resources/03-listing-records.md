---
title: Listing records
---

## Registering a list page

To display a resource's [table](../tables/overview) on its own page, register `ListRecords` as `index` in `getPages()` on the resource:

```php
use Filament\Resources\Pages\ListRecords;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
    ];
}
```

On the `admin` panel, the `projects` resource now has a **Projects** navigation item that opens `/admin/projects`. The path you pass to `route()` is relative to the resource slug. You don't need to register the page on the panel separately.

Filament checks [resource access](overview#authorizing-resource-access) before showing the navigation item, opening a page or handling a component request. The table uses the resource's query and tenant restrictions.

If you omit `index`, Filament leaves the resource out of navigation. Resources have no pages by default. You can still read their records and [enable the API](api).

## Changing the labels and navigation

The page title and navigation label default to the title-cased plural model label. Filament infers the singular label from the model name and pluralizes it for you. You may set either label independently:

```php
use App\Models\Project;
use Filament\Heroicon;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

Resource::make(Project::class)
    ->modelLabel('work item')
    ->pluralModelLabel('work items')
    ->navigationLabel('Work')
    ->navigationIcon(Heroicon::OutlinedFolder)
    ->navigationGroup('Delivery')
    ->navigationSort(2)
    ->table(Table::make()->columns([TextColumn::make('name')]))
    ->pages([
        'index' => ListRecords::route('/'),
    ]);
```

On a resource class, override `getModelLabel()`, `getPluralModelLabel()` or the corresponding navigation getters. Use `titleCaseModelLabel(false)` to preserve your capitalization. Set `registerNavigation(false)` to hide the link without restricting access.

Navigation settings on the index page override the resource defaults. Call `navigationSort(null)` on the page to restore the resource's sort order.

## Customizing the list page

Use `title()`, `heading()` and `subheading()` as on [other pages](../panels/pages). To put actions beside the heading, use `headerActions()`:

```php
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

ListRecords::route('/')
    ->subheading('Projects assigned to your team')
    ->headerActions([
        Action::make('help')
            ->url('/help/projects'),
    ]);
```

To replace the entire header, including its actions, pass a schema to `header()` or override `configureHeader()`. An empty header schema restores the default header. The heading remains available to screen readers.

To customize the content, extend `ListRecords` and register `ListProjects::route('/')` instead. Place the resource's table wherever you want it in the schema:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Schema;
use Filament\Schemas\Components\Text;

class ListProjects extends ListRecords
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('Projects assigned to your team.'),
            $this->getResource()->getTable(),
        ]);
    }
}
```

## Generating URLs to resource pages

Give each page a name in `getPages()`. For example, a custom page can take a record key in its path:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'history' => Page::route('/{record}/history')
            ->title('Project history'),
    ];
}
```

Static routes take precedence over paths with `{record}`. Two dynamic routes can't match the same URL.

Call `getUrl()` on the registered resource to link to `index`, or pass a page name. For `{record}`, pass a model, a resource record or its key. Extra parameters become query parameters.

```php
use Filament\Panel;

function projectLinks(Panel $panel, int $projectId): array
{
    $projects = $panel->getResource('projects');

    $links = ['index' => $projects->getUrl()];

    if ($projects->hasPage('history')) {
        $links['history'] = $projects->getUrl('history', ['record' => $projectId, 'tab' => 'work']);
    }

    return $links;
}
```

`getUrl()` throws if the resource doesn't offer the page. Generating a URL doesn't grant access. On a custom page, check access before displaying record data.

Passing a model uses its route key, so pass the primary key instead if they differ and your page calls `find()` with the route parameter.

## Linking to another panel or tenant

If the same resource instance belongs to several panels, `getUrl()` uses the current one. Outside those panels, specify `panel`. On a [tenant panel](../panels/tenancy), specify `tenant` if there is no current tenant or you want to link to a different one:

```php
use App\Models\Organization;
use Filament\Resources\Resource;

function workspaceProjects(Resource $projects, Organization $organization): string
{
    return $projects->getUrl(panel: 'workspace', tenant: $organization);
}
```

If panels register separate resource instances, get the resource from the destination panel. Use the slug when the same resource class is registered twice on that panel.

URLs are absolute by default. Pass `isAbsolute: false` for a relative URL. Tenant domains always use an absolute URL.
