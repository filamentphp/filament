---
title: Overview
---

## Introduction

A resource lets you find a model by its primary key or retrieve a page of records. You can use it without a page or table.

## Defining a resource class

Create `app/Filament/Resources/Projects/ProjectResource.php`. Extend `Resource` and return the attributes to include alongside the key from `getAttributes()`:

```php
namespace App\Filament\Resources\Projects;

use Filament\Resources\Attribute;
use Filament\Resources\Resource;

class ProjectResource extends Resource
{
    public function getAttributes(object $access): array
    {
        return [
            Attribute::make('name')
                ->sortable(),
            Attribute::make('status'),
        ];
    }
}
```

Filament infers the model `App\Models\Project` from `ProjectResource` and the slug `projects` from the model. You may override `getModel()` or `getSlug()` to change these defaults.

This example allows every caller to read every project in the model's query. Without attributes, callers still receive each record's key.

## Registering a resource on a panel

Pass the class to `resources()` on a [panel](../panels/overview). Filament resolves the class through Laravel's container:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Panel;

Panel::make('staff')
    ->pages([])
    ->resources([ProjectResource::class])
    ->register();

$projects = app('filament.panels.staff')->getResource('projects');
```

`pages([])` removes the panel's default dashboard. Registering a resource or naming a list doesn't create a page, tab or HTTP endpoint.

Each call to `resources()` adds to the panel. Slugs must be unique within it.

## Finding a record and listing records

Check the caller's [access](../security/authorizing-users) before each operation, including outside a page. Pass the verified user or membership to the resource:

```php
use App\Models\User;
use Filament\Resources\Resource;

function projectNames(Resource $projects, User $user): array
{
    $project = $projects->find($user, 42, only: ['name']);
    $page = $projects->paginate($user, sort: 'name', page: 2);

    return [
        'selected' => $project?->attributes['name'],
        'names' => $page->pluck('attributes.name', 'key')->all(),
        'total' => $page->total(),
    ];
}
```

`find()` returns `null` for a missing or unavailable record. Omit `only` to receive all readable attributes. For example, Elm's record might have `key: 3` and `attributes: ['name' => 'Elm', 'status' => 'open']`.

You may include Eloquent accessors, but only use database columns for filtering and sorting. Filament leaves out hidden attributes and doesn't load relationships for you.

`paginate()` returns a Laravel length-aware paginator, starting on page 1. You don't need to configure a list to use it.

## Defining a resource inline

You may also pass a resource instance to `resources()`. For example, you can define the same resource inline:

```php
use App\Models\Project;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;

$projects = Resource::make(Project::class)
    ->attributes([
        Attribute::make('name')
            ->sortable(),
        Attribute::make('status'),
    ]);
```

The following examples configure this instance before you register it with `->resources([$projects])`. You may also configure `ProjectResource::make()` for one panel. Overridden getters take precedence over instance settings.

## Restricting records

Use `modifyQueryUsing()` to restrict both lookups and lists before Filament counts or loads records. For example, pass your application's verified `Membership` instead of a user to restrict projects to one organization:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;

class Membership
{
    public function __construct(public User $user, public int $organizationId) {}
}

function restrictProjects(Resource $projects): Resource
{
    return $projects
        ->modifyQueryUsing(static fn (Builder $query, Membership $access) => $query
            ->where('organization_id', $access->organizationId))
        ->authorizeRecordUsing(static fn (Membership $access, Project $record): bool => $access->user->can('view', $record));
}
```

`authorizeRecordUsing()` adds a check to `find()` only. It allows a record on `true` or an allowed Laravel authorization response. Put conditions that must also filter lists in `modifyQueryUsing()`.

Each query callback adds a restriction, whereas a second `authorizeRecordUsing()` replaces the previous check. Add conditions to the supplied builder, without replacing it or applying limits, offsets or unions.

Callbacks may request `$access`, `$query` or `$record` where available, and services from Laravel's container. Use parameter names when the caller and record have the same type.

## Restricting attributes

Use `readable()` on an attribute or on a group of attributes that share a rule. A group keeps its members at the same level in the result:

```php
use App\Models\Project;
use Filament\Resources\Attribute;
use Filament\Resources\AttributeGroup;
use Filament\Resources\Resource;

function projectAttributes(Resource $projects): Resource
{
    return $projects
        ->attributes([
            Attribute::make('name')
                ->sortable(),
            Attribute::make('status'),
            AttributeGroup::make('financials')
                ->readable(static fn (Membership $access): bool => $access->user->can('viewBudgets', Project::class))
                ->attributes([
                    Attribute::make('budget'),
                    Attribute::make('spent'),
                ]),
        ]);
}
```

Both the group and the attribute must allow access. Filament omits unavailable attributes and rejects filters and sorts on them. Hiding a form field doesn't restrict a resource attribute.

You may pass a callback receiving `$access` to `attributes()`, `readable()` or `sortable()`. Filament evaluates these rules for the caller independently of form state.

## Filtering and sorting a list

Override `getList()` on your resource class or use `list()` on an instance to configure the default list. `Filter` compares an attribute with a scalar value. `SelectFilter` accepts only keys from its options:

```php
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;

function projectList(Resource $projects): Resource
{
    return $projects
        ->list(RecordList::make()
            ->filters([
                SelectFilter::make('status')
                    ->options(['open' => 'Open', 'closed' => 'Closed']),
                Filter::make('cost')
                    ->attribute('budget'),
            ])
            ->defaultSort('name')
            ->paginated([10, 25]));
}
```

By default, a filter uses the attribute of the same name. In this example, `cost` filters `budget`. A record must match every supplied filter.

Callers can sort by any `sortable()` attribute. Use `sorts(['name'])` to limit those choices, `sorts([])` to offer none or `sorts(null)` to restore the inherited choices.

`defaultSort()` may use any readable column. Ties use the primary key in the same direction. Use `defaultSort(null, 'desc')` for descending key order or `defaultSort(null)` for ascending key order.

`paginated()` replaces the page sizes of 5, 10, 25 and 50. The default is 10 when available, otherwise the first size.

## Defining named lists

Override `getLists()` on your resource class or use `lists()` on an instance to name variations of the default list. For example, after calling `restrictProjects($projects)`, `projectAttributes($projects)` and `projectList($projects)`, add a list of active projects:

```php
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;

function addActiveList(Resource $projects): Resource
{
    return $projects
        ->lists([
            'active' => RecordList::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
                ->only(['name', 'status']),
        ]);
}
```

Named lists inherit the default list's query restrictions and settings. A list's query doesn't affect `find()`, so you can still look up an inactive project by key.

`only()` selects attributes by name, so several lists can share the same attribute. The `active` list still accepts the `status` filter, but excludes `budget` and its `cost` filter.

Use `only(null)` to restore the inherited selection or `only([])` to return just the key. If you exclude the default sort column, choose another or reset the order with `defaultSort(null)`.

After calling `addActiveList($projects)`, select the list by name:

```php
use Filament\Resources\Resource;
use Illuminate\Pagination\LengthAwarePaginator;

function activeProjects(Resource $projects, Membership $access): LengthAwarePaginator
{
    return $projects->paginate(
        $access,
        list: 'active',
        filters: ['status' => 'open'],
        sort: 'name',
        direction: 'desc',
        perPage: 25,
    );
}
```

To amend inherited filters, pass a callback to `filters()` that receives `array $filters` and returns the new list. Pass an array to replace them, including `[]` to remove them all.

`list(null)` removes the default list and its settings. Named lists still use the resource's restrictions. Filament throws `InvalidArgumentException` for unavailable lists, filters, sorts and page sizes.
