---
title: Tenancy
---

## Setting up tenancy

Use `tenant()` to let users work in one organization at a time. For example, a user can open `/app/north/dashboard` and `/app/south/dashboard` in different tabs:

```php
use App\Models\Organization;
use App\Models\Project;
use Filament\Panel;
use Filament\Resources\Resource;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->tenant(Organization::class, slugAttribute: 'slug')
    ->resources([
        Resource::make(Project::class),
    ])
    ->register();
```

Use a unique slug for each organization. Omit `slugAttribute` to use the model's route key.

Implement `HasTenants` on your user model. For example, if users belong to many organizations through an `organization_user` table:

```php
use App\Models\Organization;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;

class User extends Authenticatable implements HasTenants
{
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class);
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->organizations()->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->organizations()->whereKey($tenant)->exists();
    }
}
```

Filament checks `canAccessTenant()` on every tenant page request, including submissions and component calls. A missing or inaccessible organization returns a `404`.

[Protected edits](../forms/persistence#resolving-concurrent-edits) and [real-time updates](../schemas/realtime) stay bound to the original user and tenant, even if another tenant takes the same slug.

## Setting the default tenant

When users visit `/app`, Filament opens the first tenant returned by `getTenants()`. Implement `Filament\Models\Contracts\HasDefaultTenant` on your user model and return a tenant from `getDefaultTenant(Panel $panel)` to choose another default. Returning `null` uses the first tenant.

## Customizing the tenant URL

Use `tenantRoutePrefix()` to add a prefix before the tenant, for example `/app/organizations/north/dashboard`:

```php
use App\Models\Organization;
use Filament\Panel;

Panel::make('app')
    ->tenant(Organization::class, slugAttribute: 'slug')
    ->tenantRoutePrefix('organizations');
```

To use `north.example.com/app/dashboard` instead, place the tenant in the domain:

```php
use App\Models\Organization;
use Filament\Panel;

Panel::make('app')
    ->tenant(Organization::class)
    ->tenantDomain('{tenant:slug}.example.com');
```

Use `tenantDomain('{tenant:domain}')` if each organization has its own domain stored in a `domain` column. Configure your application's routes and authentication cookies for the domains you serve.

## Customizing tenant resolution

Use `resolveTenantUsing()` to look up the tenant yourself. Filament still checks `canAccessTenant()` on the result:

```php
use App\Models\Organization;
use Filament\Panel;

Panel::make('app')
    ->tenant(Organization::class, slugAttribute: 'slug')
    ->resolveTenantUsing(static fn (string $key): ?Organization => Organization::query()
        ->where('slug', strtolower($key))
        ->first());
```

## Accessing the current tenant

Use Laravel's `RouteParameter` attribute to access the current tenant in a callback:

```php
use App\Models\Organization;
use Filament\Schemas\Components\Text;
use Illuminate\Container\Attributes\RouteParameter;

Text::make(static fn (#[RouteParameter] Organization $tenant): string => $tenant->getAttribute('name'));
```

Use `tenantMiddleware()` to run middleware after Filament checks membership. The middleware may access the tenant using `$request->route('tenant')`.

## Scoping models to the current tenant

Registering a tenant-scoped resource on a panel also scopes its model. To scope a model without a resource, use `scopeModelToTenant()`:

```php
use App\Models\Organization;
use App\Models\Project;
use Filament\Panel;

Panel::make('app')
    ->tenant(Organization::class)
    ->scopeModelToTenant(Project::class);
```

By default, Filament uses the `organization()` relationship on `Project`. To change it for one model, use `scopeModelToTenant(Project::class, ownershipRelationship: 'owner')`. To change the default for the whole panel, pass `ownershipRelationship: 'owner'` to `tenant()`.

Once Filament checks membership, an Eloquent global scope limits `Project::query()->get()` to the current organization's projects. Scope queries yourself before tenant identification and outside the panel. `DB::table()` and Laravel's `unique` and `exists` validation rules don't use Eloquent global scopes.

## Querying models for the current tenant

Use `newQuery()` in a callback to start an Eloquent query for the current tenant. Before tenant identification, outside a tenant request or for a model the panel doesn't scope, it returns the model's normal query:

```php
use App\Models\Project;
use Filament\Context;
use Filament\Schemas\Components\Text;

Text::make(static fn (Context $context): string => (string) $context->newQuery(Project::class)->count());
```

Calling `withoutGlobalScopes()` removes the tenant scope too. If you need to remove another scope, name it in `withoutGlobalScope()`.

## Eager loading relationships

Eloquent loads `tasks` in a separate query. If your panel scopes both `Project` and `Task` to the tenant, Eloquent applies the tenant scope to both queries automatically:

```php
use App\Models\Project;
use Filament\Context;
use Illuminate\Database\Eloquent\Collection;

function projectsWithTasks(Context $context): Collection
{
    return $context->newQuery(Project::class)
        ->with('tasks')
        ->get();
}
```

## Scoping resource reads

Filament scopes individual lookups, lists, [resource tables](../tables/overview#displaying-a-resource-table) and the [resource API](../resources/api) to the tenant before counting or loading records. The query passed to `modifyQueryUsing()` already uses the resource's tenant relationship.

A resource may use a different relationship without affecting other resources or standalone forms for the same model:

```php
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->slug('sponsored-projects')
    ->tenantOwnershipRelationshipName('sponsor');
```

To share a resource across organizations, use `scopeToTenant(false)`:

```php
use App\Models\Category;
use Filament\Resources\Resource;

Resource::make(Category::class)
    ->scopeToTenant(false);
```

Keep your [resource access rules](../resources/overview) in place for shared records. If another resource or `scopeModelToTenant()` scopes the same model, only this resource's reads are shared.

## Saving records for the current tenant

For a scoped model, [model persistence](../forms/persistence) checks ownership before filling or changing records and associates new records with the current tenant. Keep `authorizeUsing()` to decide what the user may do within that tenant:

```php
use App\Models\Project;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Persistence\ModelPersistence;
use Illuminate\Support\Facades\Gate;

Form::make('project')
    ->subject(Project::class)
    ->persistence(ModelPersistence::make()
        ->authorizeUsing(static fn () => Gate::authorize('create', Project::class)))
    ->schema([
        TextInput::make('name')
            ->required(),
    ]);
```

If you use `saveUsing()`, Filament rolls back the save if the returned record doesn't belong to the tenant. For unscoped models, your application handles ownership.

## Associating new models with the current tenant

Filament listens for Eloquent's `creating` and `created` events, so `Project::create()` associates a scoped project with the current organization, even in a custom action. Bulk inserts and writes without model events don't associate records automatically.

For a many-to-many relationship, use `Project::create()` directly. Calling `$organization->projects()->create()` or `save()` would attach the same pivot row twice. For a through relationship, create the intermediate records yourself.

## Reading a project in a queued job

Use `newQueryForTenant()` on the configured panel to scope a query to a specific organization without changing the current tenant. It uses the model's ownership relationship or the panel default, even if the model isn't registered. It doesn't check membership.

Pass the original user, organization and project IDs to your job. When it runs, reload the user and organization and check access again. For example, if your panel uses the `access-app` ability:

```php
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Support\Facades\Gate;

function projectForExport(Panel $panel, int $userId, int $organizationId, int $projectId): Project
{
    $user = User::query()->findOrFail($userId);
    $gate = Gate::forUser($user);
    $gate->authorize('access-app');

    $tenant = Organization::query()->findOrFail($organizationId);
    abort_unless($user instanceof HasTenants && $user->canAccessTenant($tenant), 404);

    $project = $panel->newQueryForTenant(Project::class, $tenant)
        ->findOrFail($projectId);
    $gate->authorize('view', $project);

    return $project;
}
```

For the `app` panel, pass `app('filament.panels.app')` to `projectForExport()` when the job runs. Only export attributes the user may read. The Eloquent query doesn't apply the resource's record or field permissions.
