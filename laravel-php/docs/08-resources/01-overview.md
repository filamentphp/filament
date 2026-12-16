---
title: Overview
---

## Introduction

A resource lets you retrieve one record or a page of records from a model. Register it on a [panel](../panels/overview) using `resources()`:

```php
use App\Models\Project;
use Filament\Panel;
use Filament\Resources\Resource;

Panel::make('staff')
    ->resources([
        Resource::make(Project::class)
            ->attributes(['name', 'status']),
    ])
    ->register();
```

This example lets every caller read every project in the model's query. Registering a resource doesn't add a page or HTTP endpoint for that resource.

Pass all of a panel's resources to `resources()` together. Calling it again replaces the previous registrations.

## Reading a record or a list

You may use the same resource outside a page, for example in a job. Check the caller's panel access and tenant membership before each read, then pass the verified user or membership to `find()` or `paginate()`:

```php
use App\Models\User;

function projectNames(User $user): array
{
    $projects = app('filament.panels.staff')->getResource('projects');
    $project = $projects->find($user, 42);
    $page = $projects->paginate($user, page: 2);

    return [
        'selected' => $project?->attributes['name'],
        'names' => $page->pluck('attributes.name', 'key')->all(),
        'total' => $page->total(),
    ];
}
```

Each result has the model's primary `key` and the requested `attributes`. By default, only the key is returned. You may include Eloquent accessors. Hidden attributes and relationships aren't returned.

`find()` returns `null` if the record is missing or unavailable. `paginate()` returns a Laravel length-aware paginator, starting on page 1 unless you specify a page.

## Using a resource class

You may register a resource class instead of an instance. Filament infers `App\Models\Project` from `ProjectResource` and the slug `projects` from `Project`:

```php
use Filament\Panel;
use Filament\Resources\Resource;

class ProjectResource extends Resource
{
    public function getAttributes(object $access): array
    {
        return ['name', 'status'];
    }
}

Panel::make('staff')
    ->resources([ProjectResource::class])
    ->register();
```

You may override `getModel()` or `getSlug()` on the class, or use `slug('work')` on an instance. Slugs must be unique within a panel.

## Restricting records and attributes

Use `modifyQueryUsing()` to restrict every lookup and list before counting or loading records. Use `authorizeRecordUsing()` for an additional check on individual lookups, including named reads. It grants access on `true` or an allowed Laravel authorization response and doesn't filter lists.

For example, your application may pass a signed-in user and their verified organization together. Staff can see project budgets only if they have permission. Customers see only the names of open projects:

```php
use App\Models\Project;
use App\Models\User;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;

class ProjectAccess
{
    public function __construct(public User $user, public int $organizationId) {}
}

Panel::make('staff')
    ->resources([
        Resource::make(Project::class)
            ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query
                ->where('organization_id', $access->organizationId))
            ->authorizeRecordUsing(static fn (ProjectAccess $access, Project $record): bool => $access->user->can('view', $record))
            ->attributes(static fn (ProjectAccess $access): array => $access->user->can('viewBudgets', Project::class)
                ? ['name', 'status', 'budget']
                : ['name', 'status']),
    ])
    ->register();

Panel::make('customer')
    ->resources([
        Resource::make(Project::class)
            ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query
                ->where('organization_id', $access->organizationId)
                ->where('status', 'open'))
            ->attributes(['name']),
    ])
    ->register();
```

Pass the same kind of access object to every read on that resource, such as `$projects->find(new ProjectAccess($user, $organizationId), 42)`. Callbacks may request `$access`, `$query` or `$record` where available, and services from Laravel's container. Use the parameter names when the caller and record have the same type.

Add conditions to the supplied query in place. Don't use limits, offsets or unions to restrict access. The list controls ordering and pagination.

## Defining named reads

By default a resource offers one record read and one list read. `reads()` replaces both defaults. Include each unnamed read you want to keep, or pass `[]` to offer no reads.

For example, add `->reads(projectReads())` to the staff resource above:

```php
use Filament\Resources\ListRead;
use Filament\Resources\RecordRead;

function projectReads(): array
{
    return [
        RecordRead::make(),
        RecordRead::make('summary')
            ->only(['name']),
        ListRead::make(),
        ListRead::make('active')
            ->where('active', true)
            ->only(['name', 'status'])
            ->filters(['status'])
            ->sorts(['name'])
            ->defaultSort('name')
            ->paginated([10, 25]),
    ];
}
```

`only()` narrows the resource's readable attributes. `only(null)` restores the resource's selection.

`where()` limits this list to active projects. You can still retrieve an inactive project by key if the resource allows it.

## Filtering, sorting and paginating a list

Pass the name of the read and the list options when retrieving records:

```php
use Filament\Resources\Resource;

function activeProjects(Resource $projects, ProjectAccess $access): array
{
    $summary = $projects->find($access, 42, read: 'summary');
    $page = $projects->paginate(
        $access,
        read: 'active',
        filters: ['status' => 'open'],
        sort: 'name',
        direction: 'desc',
        page: 2,
        perPage: 25,
    );

    return [$summary, $page];
}
```

`filters()` allows equality comparisons with scalar values. `sorts()` lets the caller choose one column and its direction. Each column must still be readable after `attributes()` and `only()` apply. Filament rejects unknown reads, unsupported filters, sorts and page sizes with `InvalidArgumentException`.

Lists sort by primary key unless you set `defaultSort()` to a readable column. It needn't appear in `sorts()`. Ties use the primary key in the same direction. `defaultSort(null)` restores ascending primary key order.

`paginated()` replaces the available page sizes of 5, 10, 25 and 50. The default is 10 if available, otherwise the first size.
