---
title: Overview
---

## Introduction

A resource describes which records and attributes a caller may read on a panel. For example, staff and customers can use the same `Project` model, while only staff see project budgets.

To manage records from another service without an Eloquent model, [use a data source](data-sources#using-a-source-as-a-resource).

## Defining a resource class

For an existing `App\Models\Project` model with `name` and `status` columns, create `app/Filament/Resources/Projects/ProjectResource.php`. Extend `Resource` and return the attributes to include alongside the primary key from `getAttributes()`:

```php
namespace App\Filament\Resources\Projects;

use Filament\Resources\Attribute;
use Filament\Resources\Resource;

class ProjectResource extends Resource
{
    public function getAttributes(): array
    {
        return [
            Attribute::make('name')
                ->sortable(),
            Attribute::make('status'),
        ];
    }
}
```

Filament infers the model `App\Models\Project` from `ProjectResource` and the slug `projects` from the model. To change these defaults, set `protected ?string $model` or override `getModel()` or `getSlug()`.

This example lists every project in the model's query for users who can access the resource. Without explicit attributes, `find()` and `paginate()` use the resource's [table columns](../tables/overview#inferring-resource-attributes-and-lists). Without either, callers receive just the key. The [HTTP API](api) requires explicit attributes.

To share an operation such as renaming a project between a modal and an import, define it in [`getActions()`](../actions/overview#sharing-an-action-across-interfaces).

Define the resource form in `configureForm()` to use it on [create](creating-records) and [edit](editing-records) pages. These pages don't require you to register shared actions in `getActions()`.

## Registering a resource on a panel

Add the resource class to `resources()` on your [panel](../panels/overview). For example, on a panel with the [quickstart](../introduction/quickstart) page:

```php
use App\Filament\Pages\Settings;
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Panel;

Panel::make('admin')
    ->middleware(['auth'])
    ->pages([Settings::class])
    ->resources([ProjectResource::class])
    ->register();
```

Filament resolves resource classes through Laravel's container. Each call to `resources()` adds to the panel. Slugs must be unique within it and stay the same after registration.

To add a navigation item and display the resource's table, [register a list page](listing-records). You may omit pages entirely with `pages([])`. To expose records and shared actions over HTTP, [enable the resource API](api).

Signed-in users with access to the panel and resource can [embed the default table](../schemas/embedding) even without a list page or API. To opt out, call `embeddable(false)` on the table.

## Reusing fields when creating, editing and viewing

To vary the same fields between operations, return them from a method that takes the operation. Pass `'edit'` for the resource form, `'view'` for the infolist and `'create'` for the create action's schema. Here, a project's name can only be set when creating it, and viewing a project leaves out its status:

```php
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schema;

class ProjectResource extends Resource
{
    public function configureForm(Schema $schema): Schema
    {
        return $schema->components($this->getFields('edit'));
    }

    public function configureInfolist(Schema $schema): Schema
    {
        return $schema->components($this->getFields('view'));
    }

    public function getActions(): array
    {
        return [
            CreateAction::make()
                ->schema($this->getFields('create')),
            EditAction::make(),
        ];
    }

    protected function getFields(string $operation): array
    {
        return [
            TextInput::make('name')
                ->disabled($operation !== 'create'),
            TextInput::make('status')
                ->hidden($operation === 'view'),
        ];
    }
}
```

The [create](creating-records), [edit](editing-records) and [view](viewing-records) pages and dialogs use these schemas, and viewing disables every field. Without an infolist, viewing uses the resource form with its `'edit'` fields.

Hiding or disabling a field for an operation only changes these forms. To keep users from reading or changing an attribute, [restrict it](attributes#restricting-access-to-an-attribute).

## Configuring error notifications

Use the [page error notification methods](../panels/overview#configuring-a-pages-error-notifications) on a resource to override the panel's defaults for its pages. A page may still override `errorNotifications()` or the notification for an individual status code:

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->errorNotifications()
    ->registerErrorNotification('Project not found', statusCode: 404)
    ->hiddenErrorNotification(403);
```

On a resource class, you may also register notifications in `setUpErrorNotifications()`.

## Protecting editors against conflicts

Use `protectAgainstConflicts()` to check for [concurrent edits](../forms/persistence#resolving-concurrent-edits) by default on the resource's pages, including in modals. This applies to forms editing existing records with `ModelPersistence` and [manual editors](../forms/subjects#protecting-manual-edits) with a subject resolver, a subject key and both fill and submit callbacks:

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->protectAgainstConflicts();
```

Direct submissions don't inherit protection. An explicit `protectAgainstConflicts(false)` or `protectAgainstConflicts()` on a form overrides the resource.

## Authorizing resource access

Direct calls to a resource don't run panel middleware or check [`canAccessPanel()`](../panels/authentication). Check the caller's access before reading records outside the panel.

Filament checks `viewAny()` on the [model policy](https://laravel.com/docs/authorization#creating-policies) before running either query. If access is denied, `find()` returns `null` and `paginate()` throws Laravel's `AuthorizationException` with the policy's message and status.

Use `canViewAny()` to check access, `authorizeViewAny()` to throw on denial or `getViewAnyAuthorizationResponse()` to inspect or customize the decision. If a policy or policy method is missing, Filament allows the operation unless a `Gate::before()` callback denies it.

## Restricting records

Override `getEloquentQuery()` on `ProjectResource` to restrict both individual lookups and lists before Filament counts or loads records. For example, if projects belong to an organization, have your middleware verify the user's membership on each request and set `organization_id` on the request's attributes:

```php
use Illuminate\Database\Eloquent\Builder;

protected function getEloquentQuery(): Builder
{
    $organizationId = request()->attributes->get('organization_id');
    abort_if($organizationId === null, 403);

    return parent::getEloquentQuery()
        ->where('organization_id', $organizationId);
}
```

Panel admission alone doesn't establish membership. Use the verified organization, never a value taken directly from form state or the URL.

If you alias the model table in `getEloquentQuery()`, include its primary key in the selection.

### Checking an individual record

After finding a project in the resource query, `find()` also checks the policy's `view()` method. A denial returns `null`, just like a missing project.

The [edit action](../actions/edit) also requires view access. This check doesn't grant update or delete access. Restrict the [resource query](#restricting-records) to hide records from both lookups and lists.

To add a restriction on `ProjectResource`, override `getViewAuthorizationResponse()`. Keep any denial returned by the parent:

```php
use Filament\Resources\Record;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

public function getViewAuthorizationResponse(Model | Record $record): Response
{
    $response = parent::getViewAuthorizationResponse($record);

    if ($response->denied()) {
        return $response;
    }

    return $record instanceof Model && $record->getAttribute('status') === 'archived' ? Response::denyAsNotFound() : $response;
}
```

For a model already in scope, `canView($record)` returns a boolean. `authorizeView($record)` throws Laravel's `AuthorizationException` on denial, preserving the message and status. Neither method checks resource access or runs the resource query.

### Checking edit access

For a record already in scope, `canEdit($record)` checks the model policy's `update()` method. A missing policy or method allows updates unless `Gate::before()` denies them. Use `authorizeEdit($record)` to throw on denial or `getEditAuthorizationResponse($record)` to inspect the decision.

Use `authorizeEditUsing()` to restrict editing further. The callback can't override a policy denial.

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->authorizeEditUsing(static fn (Project $record): bool => $record->getAttribute('status') !== 'archived');
```

### Checking delete access

For a record already in scope, `canDelete($record)` checks the model policy's `delete()` method. A missing policy or method allows deletion unless `Gate::before()` denies it. Use `authorizeDelete($record)` to throw on denial or `getDeleteAuthorizationResponse($record)` to inspect the decision.

Use `authorizeDeleteUsing()` to restrict deletion further. The callback can't override a policy denial.

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->authorizeDeleteUsing(static fn (Project $record): bool => $record->getAttribute('status') === 'draft');
```

### Checking restore and force delete access

For models that use `SoftDeletes`, define `restore()` and `forceDelete()` separately on the model policy. As with `delete()`, a missing policy method allows the operation unless `Gate::before()` or a resource check denies it.

Use `authorizeRestoreUsing()` and `authorizeForceDeleteUsing()` to restrict access further:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->authorizeRestoreUsing(static fn (User $user): bool => $user->can('manageProjects'))
    ->authorizeForceDeleteUsing(static fn (User $user): bool => $user->can('administerProjects'));
```

For a record already in scope, call `canRestore()` or `canForceDelete()` with the record. Use `authorizeRestore()` or `authorizeForceDelete()` to throw on denial, or `getRestoreAuthorizationResponse()` or `getForceDeleteAuthorizationResponse()` to inspect the decision.

### Checking replicate access

For a record already in scope, `canReplicate($record)` checks the model policy's `replicate()` method. A missing policy or method allows the copy unless `Gate::before()` denies it. The [replicate action](../actions/replicate) also requires view access to the record and create access. Use `authorizeReplicate($record)` to throw on denial or `getReplicateAuthorizationResponse($record)` to inspect the decision.

Use `authorizeReplicateUsing()` to restrict copies further. The callback can't override a policy denial.

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->authorizeReplicateUsing(static fn (Project $record): bool => $record->getAttribute('status') !== 'archived');
```

### Opening deleted records

By default, Eloquent excludes deleted records from queries, searches and relationships. To offer [restore and force delete actions](../actions/delete#handling-soft-deletes) on a record page, remove `SoftDeletingScope` from the record route query only:

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

public function getRecordRouteBindingEloquentQuery(): Builder
{
    return parent::getRecordRouteBindingEloquentQuery()
        ->withoutGlobalScope(SoftDeletingScope::class);
}
```

`resolveRecordRouteBinding()` returns a deleted record only if the user can view it and may either restore or permanently delete it. Use the [trashed filter](../tables/filters#filtering-soft-deletable-records) to include deleted records in a list.

## Restricting attributes

To use every case of a [record attributes enum](attributes#using-attributes-on-a-resource), set `$attributes` on the resource class instead of overriding `getAttributes()`:

```php
namespace App\Filament\Resources\Orders;

use App\Enums\OrderAttribute;
use Closure;
use Filament\Resources\Resource;

class OrderResource extends Resource
{
    protected string | array | Closure | null $attributes = OrderAttribute::class;
}
```

You may also call `OrderResource::make()->attributes(OrderAttribute::class)` when registering the resource. An override of `getAttributes()` takes precedence over both settings.

Use `readable()` on an attribute or on a group of attributes that share a rule. For example, add this group to `getAttributes()` if your model has `budget` and `spent` columns:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Resources\Attribute;
use Filament\Resources\AttributeGroup;

AttributeGroup::make('financials')
    ->readable(static fn (User $user): bool => $user->can('viewBudgets', Project::class))
    ->attributes([
        Attribute::make('budget'),
        Attribute::make('spent'),
    ]);
```

Filament injects Laravel's current `$user` when the callback runs. Use `?User $user` if your rule accepts guests.

Both the group and the attribute must allow access. The group keeps its attributes at the same level in the result. Filament omits unavailable attributes and rejects filters and sorts on them.

You may include Eloquent accessors and aggregate attributes. For example, call `withCount('tasks')` in `getEloquentQuery()` and add `Attribute::make('tasks_count')` to `getAttributes()`.

If an accessor needs a relationship, eager load it in `getEloquentQuery()` with `with('organization')`, for example. Only use database columns for filtering, sorting and searching.

Filament omits hidden model attributes. Hiding a form field doesn't restrict a resource attribute.

## Filtering and sorting a list

Filament passes the resource's default list to `configureList()`. Use `TextFilter` to match a scalar value or `SelectFilter` to accept only keys from a set of options:

```php
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;

public function configureList(RecordList $list): RecordList
{
    return $list
        ->filters([
            SelectFilter::make('status')
                ->options(['open' => 'Open', 'closed' => 'Closed']),
            TextFilter::make('cost')
                ->attribute('budget'),
        ])
        ->defaultSort('name');
}
```

By default, `TextFilter` and `SelectFilter` use the attribute of the same name. In this example, `cost` filters `budget`. A record must match every supplied filter. To choose several options or related records, see [select filters](../tables/select-filters). For a named condition or several fields, use [a custom filter](../tables/filters).

Tables label each filter from its name. Use `label()` to change it, such as `SelectFilter::make('status')->label('Stage')`. For true, false and all choices, use a [ternary filter](../tables/ternary-filters).

For free-form filters on numeric columns, tables and the API check the value against the database column type. For example, if `budget` is an integer, `filter[cost]=abc` returns `400` from the API. Use a `SelectFilter` for a fixed set of choices to avoid a column lookup.

You may also pass a collection of labels keyed by value or an enum class to `options()`. To load options when a caller uses the filter, a table displays it or Filament generates an OpenAPI document, pass a callback such as `static fn () => Status::pluck('name', 'id')` for a `Status` model.

Callers can sort by any `sortable()` attribute or named sort. Use `sorts(['name'])` to limit those choices, `sorts([])` to offer none or `sorts(null)` to restore the inherited choices.

`defaultSort()` may use any readable column or named sort. Ties use the primary key in the same direction. Use `defaultSort(null, 'desc')` for descending key order or `defaultSort(null)` for ascending key order.

`options()` and both arguments to `defaultSort()` accept callbacks that can request the current `$user` and container services. The column callback may also request `$direction`.

### Defining a named sort

Use `sort()` to give an ordering a name. For example, you may sort projects by status and then by name without adding an attribute to the resource:

```php
use Filament\Resources\RecordList;
use Illuminate\Database\Eloquent\Builder;

public function configureList(RecordList $list): RecordList
{
    return $list
        ->sort('status_then_name', query: static fn (Builder $query, string $direction) => $query
            ->orderBy('status', $direction)
            ->orderBy('name', $direction))
        ->defaultSort('status_then_name', 'desc');
}
```

Only change the ordering of the filtered query. Offer the sort only to callers who may infer the values it uses.

Cursor pagination supports a single database column plus the primary key. It excludes named sorts, custom queries and multi-column sorts and rejects them as defaults.

## Setting the page size

By default, callers can request 5, 10, 25 or 50 records per page. Use `paginated()` to replace those choices and `defaultPaginationPageOption()` to select one of them:

```php
use Filament\Resources\RecordList;

RecordList::make()
    ->paginated([10, 25])
    ->defaultPaginationPageOption(25);
```

`paginationPageOptions()` sets the same choices as `paginated()`. Pass `null` to `paginationPageOptions()` or `defaultPaginationPageOption()` to restore the inherited setting. Without an explicit default, Filament uses 10 if available or the first size otherwise.

All three methods accept callbacks that can request the current `$user` and container services. Returning `null` restores the inherited setting.

In a `RecordList` subclass, override `getConfiguredDefaultPaginationPageOption()` to choose a default that named lists inherit. `getDefaultPaginationPageOption()` returns the size Filament will use for that list.

## Choosing a pagination mode

To skip the count on a list, use `PaginationMode::Simple` for numbered requests or `PaginationMode::Cursor` to read from a position in the sort order:

```php
use Filament\Resources\RecordList;
use Filament\Tables\Enums\PaginationMode;

RecordList::make()
    ->paginationMode(PaginationMode::Cursor);
```

<DynamicSetting language="php" methods="paginationMode()" expressions="none" />

Pass `PaginationMode::Default` to count matching records or `null` to restore the inherited mode. Named lists inherit the default list's mode. The [HTTP API](api#reading-a-list) ignores modes set only on the table.

## Defining named lists

Override `getLists()` to name variations of the default list. For example, to list only projects with an `active` flag:

```php
use Filament\Resources\RecordList;
use Illuminate\Database\Eloquent\Builder;

public function getLists(): array
{
    return [
        'active' => RecordList::make()
            ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
            ->only(['name', 'status']),
    ];
}
```

Named lists inherit the default list's query restrictions and settings. If you remove an explicitly selected default page size from a named list's choices, set a new default for that list.

A list's query doesn't affect individual lookups, so you can still look up an inactive project by key.

`only()` selects attributes by name, so several lists can share the same attribute. The `active` list still accepts the `status` filter, but excludes `budget` and its `cost` filter.

Use `only(null)` to restore the inherited selection or `only([])` to return just the key. If you exclude the default sort column, choose another or reset the order with `defaultSort(null)`.

To amend inherited filters, pass a callback to `filters()` that receives `array $filters` and returns the new list. Pass an array to replace them, including `[]` to remove them all.

To offer only named lists, declare `configureList(RecordList $list): ?RecordList` and return `null`. The resource's query restrictions still apply.

## Defining a resource inline

You may also pass a resource instance to `resources()`. For example, to show only open projects on a customer panel:

```php
use App\Models\Project;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;

$projects = Resource::make(Project::class)
    ->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'open'))
    ->attributes([Attribute::make('name')]);
```

Each `modifyQueryUsing()` adds a restriction. Add conditions to the supplied builder, without replacing it or applying limits, offsets or unions. To keep a resource class's existing restrictions, start with `ProjectResource::make()`.

Use `slug('work')` to change the inferred slug or `slug(null)` to restore it.

Use `list()` for the default list and `lists()` for named lists. On a resource class, `configureList()` receives a copy of the list you pass to `list()`. Use `list(null)` to disable the default list and skip `configureList()`.

Use `authorizeResourceUsing()` to further restrict resource access or `authorizeRecordUsing()` to restrict individual lookups. Each callback runs after its policy check passes. Calling the same method again replaces the previous callback, keeping the policy check.

Return a boolean or a Laravel authorization response. Name the parameters `$user` and `$record` when both have the same type.

Use `attributes(null)` to remove the declaration and restore table inference for direct reads. This also removes the resource's HTTP read routes. Pass `attributes([])` to keep the routes and return keys alone.

Callbacks for `attributes()`, `readable()`, `searchable()` and `sortable()` can request the current `$user` and services from Laravel's container.

## Finding a record and listing records

To use the resource independently of a page, retrieve the instance registered on your panel. For example, after configuring the `active` list above:

```php
use Filament\Panel;

function projectNames(Panel $panel): array
{
    $projects = $panel->getResource('projects');

    $project = $projects->find(42, only: ['name']);
    $page = $projects->paginate(
        list: 'active',
        filters: ['status' => 'open'],
        sort: 'name',
        direction: 'desc',
        perPage: 25,
    );

    return [
        'selected' => $project?->attributes['name'],
        'names' => $page->pluck('attributes.name', 'key')->all(),
    ];
}
```

Pass `app('filament.panels.admin')` to `projectNames()` after [checking access](../security/authorizing-users). Outside a request, establish the trusted user and any required membership for the duration of the operation.

`find()` returns a `Record` containing the model's `key` and readable `attributes`, or `null` for a missing or unavailable record. Omit `only` to receive all readable attributes.

By default, `paginate()` returns a Laravel length-aware paginator of records, starting on page 1. Omit `list` to use the default list. Filament throws `InvalidArgumentException` for unavailable lists, filters, searches, sorts, page sizes and cursors.

With simple pagination, use `$page->hasMorePages()` instead of `$page->total()`. With cursor pagination, pass `$page->nextCursor()?->encode()` or `$page->previousCursor()?->encode()` as `cursor:` instead of `page:`. A `null` cursor means there's no page in that direction.

To apply the [searches configured on the list](api#choosing-which-attributes-to-search), pass `search` and `columnSearches`, for example `$orders->paginate(search: 'London', columnSearches: ['number' => '123'])`.

## Resource sub-navigation

Sub-navigation lets users switch between a record's pages, such as a project's view page, two edit pages and a page managing its members. List the pages by name with `recordSubNavigation()`, and each record page links to them for the same record:

```php
use App\Models\Project;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->pages([
        'index' => ListRecords::route('/'),
        'view' => ViewRecord::route('/{record}'),
        'edit' => EditRecord::route('/{record}/edit'),
        'settings' => EditRecord::route('/{record}/settings')
            ->navigationLabel('Settings'),
        'members' => ManageRelatedRecords::route('/{record}/members')
            ->relationship('members'),
    ])
    ->recordSubNavigation(['view', 'edit', 'settings', 'members']);
```

Edit and view pages are labelled "Edit" and "View" by default, and relation pages use their relationship's title. Give a second page of the same type its own `navigationLabel()`, as `settings` does.

The sub-navigation lists only pages the user can open for the record and the current tenant, and Filament checks them on every request. It's hidden when fewer than two entries remain. Hiding an entry doesn't prevent direct visits, so [authorize the page](custom-pages#authorizing-access) as well.

Each entry uses the page's [navigation label, icon, badge, sort and group](../panels/navigation), set on the page:

```php
use App\Models\Project;
use Filament\Heroicon;
use Filament\Resources\Pages\EditRecord;

EditRecord::route('/{record}/settings')
    ->navigationLabel('Settings')
    ->navigationIcon(Heroicon::OutlinedCog6Tooth)
    ->navigationBadge(static fn (Project $record): ?string => $record->status === 'blocked' ? '!' : null);
```

To hide a page from the sub-navigation for some records, pass a callback to `registerNavigation()`, which receives the record.

You may also list `NavigationItem` links, or pass a callback that receives the record:

```php
use App\Models\Project;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->recordSubNavigation(static fn (Project $record): array => [
        'view',
        'edit',
        ...($record->status === 'active' ? ['members'] : []),
        NavigationItem::make('Repository')
            ->url("https://github.com/acme/{$record->name}", shouldOpenInNewTab: true),
    ]);
```

In a resource class, override `getRecordSubNavigation()` instead:

```php
use Filament\Resources\Pages\RecordPage;

public function getRecordSubNavigation(RecordPage $page): array
{
    return ['view', 'edit', 'settings', 'members'];
}
```

### Setting the sub-navigation position for a resource

The sub-navigation appears at the start of the page by default. On small screens, it's a menu above the page header. To change the position for every page of the resource, use `subNavigationPosition()`. Use `SubNavigationPosition::End`, or `SubNavigationPosition::Top` to show it as tabs above the content:

```php
use App\Models\Project;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->subNavigationPosition(SubNavigationPosition::Top);
```

To change it for one page, call `subNavigationPosition()` on the page. You may also set it [for the whole panel](../panels/navigation#setting-the-sub-navigation-position).
