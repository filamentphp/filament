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

## Managing records in dialogs

For a simple resource, register `ManageRecords` as `index` instead and manage every record on that page. The [create](../actions/create), [view](../actions/view), [edit](../actions/edit) and [delete](../actions/delete) actions open dialogs:

```php
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

public function getActions(): array
{
    return [
        CreateAction::make(),
        ViewAction::make(),
        EditAction::make(),
        DeleteAction::make(),
    ];
}

public function configureTable(Table $table): Table
{
    return $table
        ->columns([TextColumn::make('name')])
        ->recordActions([
            $this->getAction('view'),
            $this->getAction('edit'),
            $this->getAction('delete'),
        ]);
}

public function getPages(): array
{
    return [
        'index' => ManageRecords::route('/')
            ->headerActions([$this->getAction('create')]),
    ];
}
```

`ManageRecords` is a list page without breadcrumbs. Dialogs use the same authorization, hooks, notifications and [conflict protection](overview#protecting-editors-against-conflicts) as the resource's [create](creating-records) and [edit](editing-records) pages. After a save, Filament refreshes the table and keeps its tab, filters, sort order and page.

You may register any of those pages alongside `ManageRecords`, for example a full `edit` page with a view dialog. On any resource list page, clicking a row opens its `view` action, or its `edit` action when it has no `view` action, unless the table has a record URL or `recordAction()`, or a `view` page links the row. Use [`recordAction()`](../tables/actions#opening-an-action-when-a-row-is-clicked) to choose another action, or `recordAction(null)` to turn this off.

### Linking to a record's dialog

Link to a row action's dialog with `tableAction` and `tableActionRecord`, or to a header action's dialog with `action`:

```php
use App\Models\Project;
use Filament\Resources\Resource;

function projectDialogLinks(Resource $projects, Project $project): array
{
    return [
        'edit' => $projects->getUrl(parameters: ['tableAction' => 'edit', 'tableActionRecord' => $project->getKey()]),
        'create' => $projects->getUrl(parameters: ['action' => 'create']),
    ];
}
```

The dialog opens even when the record is on another page of the table, as long as its default tab and filters include the record. The link only opens it, and Filament checks access to the record and action first. To stop an action opening from a URL, use [`openFromUrl(false)`](../actions/modals#opening-an-action-from-a-url).

## Using tabs to filter the records

Override `getTabs()` on a `ListRecords` page to display tabs above the table. Use `list()` to select a [named list](overview#defining-named-lists), or `modifyQueryUsing()` to narrow the query:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;
use Illuminate\Database\Eloquent\Builder;

class ListProjects extends ListRecords
{
    public function getTabs(): array
    {
        return [
            'all' => ListTab::make('All projects'),
            'active' => ListTab::make()
                ->list('active'),
            'archived' => ListTab::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->whereNotNull('archived_at')),
        ];
    }
}
```

Register `ListProjects::route('/')` in `getPages()`. Without `list()`, a tab uses the default list. You may combine both methods to narrow a named list. Add conditions to the supplied builder.

Records and counts respect resource access and tenant restrictions. Opening a row checks that it still belongs to the active tab.

Filament uses the array keys in the URL, so you can link directly to `/admin/projects?tab=active`. Unknown tab keys return a 404 response. Switching tabs returns to the first page and keeps compatible searches, filters and sorting.

### Customizing a tab's label and icon

Filament generates the label from the key. Pass a label to `make()` or `label()` to change it. Use `icon()` to display an icon before the label, or `iconPosition()` to move it after the label:

```php
use Filament\Heroicon;
use Filament\IconPosition;
use Filament\Resources\Pages\ListTab;

ListTab::make('Current projects')
    ->list('active')
    ->icon(Heroicon::OutlinedFolder)
    ->iconPosition(IconPosition::After)
    ->extraAttributes(['data-testid' => 'active-projects']);
```

<DynamicSetting language="php" methods="label() icon() iconPosition()" expressions="server" />

Use `extraAttributes()` to add HTML attributes to the tab button.

<DynamicSetting language="php" methods="extraAttributes()" expressions="none" />

### Adding a count badge to a tab

Call `badge()` to count the records in a tab before applying table searches and filters. Filament loads the count separately from the table and displays zero for an empty tab.

```php
use Filament\Resources\Pages\ListTab;

ListTab::make()
    ->list('active')
    ->badge();
```

Each badge runs a count query, even with simple or cursor pagination. Omit `badge()` or pass `false` to skip the count.

<DynamicSetting language="php" methods="badge()" expressions="none" />

When the table uses [`realtime()`](../tables/overview#refreshing-live-lists) or [`poll()`](../schemas/polling), the counts refresh for each viewer.

### Setting the default active tab

Filament selects the first tab when the URL doesn't specify one. Override `getDefaultActiveTab()` to select another:

```php
use Filament\Resources\Pages\ListRecords;

class ListProjects extends ListRecords
{
    // ...

    public function getDefaultActiveTab(): string | int | null
    {
        return 'active';
    }
}
```

On a page instance, use `tabs()` and `defaultActiveTab()`:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;

ListRecords::route('/')
    ->tabs([
        'all' => ListTab::make(),
        'active' => ListTab::make()
            ->list('active'),
    ])
    ->defaultActiveTab('active');
```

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
            $this->getTable(),
        ]);
    }
}
```

## Showing stats for the listed records

Use `$context->getPageTableQuery()` in a [stat](../schemas/stats) on the list page to read the records its table lists. The query covers every matching record, not just the current page, with the table's active tab, filters, searches, and resource access and tenant restrictions. It isn't sorted:

```php
use Filament\Context;
use Filament\Resources\Pages\ListRecords;
use Filament\Schema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Stat;

class ListOrders extends ListRecords
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['md' => 3])->schema([
                Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
                Stat::make('Open orders', static fn (Context $context): int => $context->getPageTableQuery()
                    ->whereIn('status', ['new', 'processing'])
                    ->count()),
                Stat::make('Average order value', static fn (Context $context): ?float => $context->getPageTableQuery()->avg('total_price'))
                    ->money('USD'),
            ]),
            $this->getTable(),
        ]);
    }
}
```

The query doesn't check each record's `view()` policy.

Read the page table in a stat's value, description or chart, not in `visible()` or `hidden()`. A stat takes its key from a fixed label, so give a stat with a dynamic label its own `key()`. Hide the stats whenever you hide the table, since reading a hidden table fails with a 404.

### Reading one of several tables

When the page has several tables, pass the key of the one to read:

```php
use Filament\Context;
use Filament\Schemas\Components\Stat;

Stat::make('Open invoices', static fn (Context $context): int => $context->getPageTableQuery('invoices')->count());
```

## Generating URLs to resource pages

Give each page a name in `getPages()`. For example, a [record page](custom-pages#using-a-resource-record) takes a record key in its path:

```php
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\RecordPage;

public function getPages(): array
{
    return [
        'index' => ListRecords::route('/'),
        'history' => RecordPage::route('/{record}/history')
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

`getUrl()` throws if the resource doesn't offer the page. Generating a URL doesn't grant access.

Passing a model uses its route key. If a plain `Page` calls `find()` with the route parameter instead, pass the primary key when they differ.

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
