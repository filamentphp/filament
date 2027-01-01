---
title: Managing relationships
---

## Creating a relation manager

A relation manager displays a [table](../tables/overview) of related records below a resource's [edit](editing-records) and [view](viewing-records) pages. For example, if your `Project` model has a `tasks()` relationship, define a manager for it:

```php
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TasksRelationManager extends RelationManager
{
    protected string $relationship = 'tasks';

    public function configureTable(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->sortable(),
            ]);
    }
}
```

## Registering a relation manager

Return the manager from `getRelations()` on your project resource. Filament displays multiple managers as tabs and uses their array keys in the URL, such as `?relation=tasks`:

```php
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

public function getRelations(): array
{
    return [
        'tasks' => TasksRelationManager::class,
        'members' => RelationManager::make('members')
            ->table(Table::make()
                ->columns([TextColumn::make('name')])),
    ];
}
```

On a resource instance, pass the same array to `relations()`. To choose the managers for one page, override `getRelationManagers()` or use `relationManagers()` on the page. Pass `[]` to hide them all or `null` to use the resource's managers again.

Filament checks access to the owner on every request, including lazy loads and table actions. The related model's `viewAny()` policy controls access to the manager.

Filament checks `view()` before opening a record or running a row action. A record that fails this check still appears in the table and counts toward the total. To hide records, restrict the query.

## Reusing a resource's table

Pass a resource registered on the same panel to `relatedResource()` to reuse its table and model labels. Use `modifyQueryUsing()` to narrow the results further:

```php
use App\Models\Task;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

$tasks = Resource::make(Task::class)
    ->table(Table::make()
        ->columns([TextColumn::make('name')]));

RelationManager::make('tasks')
    ->relatedResource($tasks)
    ->table(static fn (Table $table): Table => $table
        ->modifyQueryUsing(static fn (Builder $query) => $query->whereNull('completed_at')));
```

The manager only lists records that belong to the owner and match the related resource's query and tenant scope. Pass `relatedResource(null)` to define the table independently.

## Accessing the owner record

Use `$this->getOwnerRecord()` inside a manager or request `$ownerRecord` in a callback. For example, hide the manager for archived projects:

```php
use App\Models\Project;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

RelationManager::make('tasks')
    ->table(Table::make()
        ->columns([TextColumn::make('name')]))
    ->visible(static fn (Project $ownerRecord): bool => ! $ownerRecord->getAttribute('archived'));
```

On a manager class, override `canViewForRecord()` to check the owner and page class.

## Grouping relation managers

Use `RelationGroup` to display several tables in one tab. Filament hides the tab when none of its managers are visible:

```php
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

RelationGroup::make('Work', [
    TasksRelationManager::class,
    RelationManager::make('members')
        ->table(Table::make()
            ->columns([TextColumn::make('name')])),
])
    ->tab(static fn (Tab $tab): Tab => $tab
        ->icon('heroicon-o-briefcase')
        ->badge('New'));
```

Use `title()` to set a manager's tab label and default table heading. An explicit `heading()` takes precedence, and a group uses its own tab label.

Use `tab()` on a manager or group to customize its [tab](../schemas/tabs), including its badge, color and tooltip. To defer a badge query, pass a closure to `badge()` and call `lazyLoadedBadge()` on the tab.

## Combining tabs with the form or infolist

If only one manager or group is visible, Filament displays its tables without a tab bar unless you combine the tabs with the page content.

Use `combinedRelationManagerTabsWithContent()` to put the page content in the first tab. Use `contentTabPosition()` to move it to the end:

```php
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Enums\ContentTabPosition;

EditRecord::route('/{record}/edit')
    ->combinedRelationManagerTabsWithContent()
    ->contentTabPosition(ContentTabPosition::After);
```

<DynamicSetting language="php" methods="combinedRelationManagerTabsWithContent()" expressions="none" />

Override `getContentTabComponent()` to customize the content tab. To arrange the tabs yourself, override `getTabComponents()`. Use `''` for the content tab and `getRelationManagerTabComponents(except: ['tasks'])` to include the other managers.

## Customizing the tab URL

By default, selecting a tab updates `?relation=` without adding a browser history entry. Use `relationManagerTabsInQueryString()` to change the parameter and let users move between tabs with Back and Forward:

```php
use Filament\Resources\Pages\EditRecord;

EditRecord::route('/{record}/edit')
    ->relationManagerTabsInQueryString('tab', history: true);
```

Pass `null` instead of the parameter name to keep the selected tab out of the URL.

## Disabling lazy loading

Filament only loads a manager's records when the table becomes visible. Use `lazyLoaded(false)` on a manager to load its records with the page.

## Customizing the loading placeholder

Override `getLoadingPlaceholder()` on a manager or pass a Blade view or trusted HTML to `loadingPlaceholder()`. Return `null` to use the default loading indicator.

<DynamicSetting language="php" methods="loadingPlaceholder()" expressions="none" />

## Disabling read-only mode

On view pages, relation managers hide write actions and disable inline editing and reordering. Filament treats a closure passed to `action()` as a write, so use `Method::make()` for a [read-only action](../actions/overview#running-a-server-action).

Use `readOnly(false)` on a manager or `readOnlyRelationManagersOnResourceViewPagesByDefault(false)` on the panel to allow writes subject to authorization. Use `readOnly(null)` to restore the panel default.

On a manager or relation page, `CreateAction`, `EditAction` and `DeleteAction` inherit the `HasMany` or `BelongsToMany` relationship and its owner unless you [configure the parent](../actions/relationships) on the action or related resource.

<DynamicSetting language="php" methods="visible() title() lazyLoaded() readOnly() readOnlyRelationManagersOnResourceViewPagesByDefault()" expressions="none" />

## Remembering filters for each owner

Use `persistFiltersInSession()` on the table to remember applied filters separately for each owner. Column preferences are already separate for each owner.

## Allowing duplicate records

If a `BelongsToMany` relationship can contain the same record more than once, give the pivot table an `id` primary key and call `allowDuplicates()` on the table. If the key has a different name, set `$primaryKey` on your custom pivot model.

Filament uses the pivot key to distinguish links when sorting and paginating. [Table summaries](../tables/summaries) count each link separately. Record actions still receive the related model.

Record selection, bulk actions and reordering are unavailable when duplicate links are enabled.

<DynamicSetting language="php" methods="persistFiltersInSession() allowDuplicates()" expressions="none" />

## Listing with pivot attributes

Use `fromPivotAttribute()` to show a value stored on the link to the owner, such as the [role attribute](../actions/relationships#attaching-with-pivot-attributes) of a project's member:

```php
use App\Enums\MembershipAttribute;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

RelationManager::make('members')
    ->table(Table::make()
        ->columns([
            TextColumn::make('name'),
            TextColumn::fromPivotAttribute(MembershipAttribute::Role)
                ->sortable()
                ->searchable(),
        ]));
```

If the caller can't view the role, the column is hidden for every row and the table can't be sorted or searched by it. To change it, use an [edit action](../actions/relationships#editing-with-pivot-attributes).

If the table [allows duplicate records](#allowing-duplicate-records), each row shows the value from its own link. When a user is linked to the project more than once, the table shows the first link's role if `withPivot()` lists the pivot table's `id`.

## Using a relation page

To display the table on its own page, register `ManageRelatedRecords` in `getPages()` on the owner resource. You don't need to register a relation manager as well:

```php
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

public function getPages(): array
{
    return [
        'view' => ViewRecord::route('/{record}'),
        'tasks' => ManageRelatedRecords::route('/{record}/tasks')
            ->relationship('tasks')
            ->table(Table::make()
                ->columns([TextColumn::make('name')])),
    ];
}
```

Like a [custom record page](custom-pages#using-a-resource-record), a relation page requires permission to view the owner. Use [`authorizeAccess()`](custom-pages#authorizing-access) to add a check that receives the owner on every request.

The page doesn't inherit a manager's visibility, query restrictions or read-only mode. Apply the same `relatedResource()` and query restrictions where needed, and authorize write actions separately.

Use `$projects->getUrl('tasks', ['record' => $project])` to link to the page from a [header action](viewing-records). Show the link only when `$projects->canAccessRecordPage('tasks', $project)` returns `true`.
