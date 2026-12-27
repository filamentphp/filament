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

## Adding a tenant registration page

Use `tenantRegistration()` to let signed-in users create an organization at `/app/new`. If a user has no tenants and can register one, Filament redirects them from `/app` to this page.

Extend `RegisterTenant` and add the user to the organization in `handleRegistration()`. Filament rolls back the transaction if `canAccessTenant()` doesn't allow the user to access the new organization:

```php
use App\Models\Organization;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Panel;
use Filament\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class RegisterOrganization extends RegisterTenant
{
    public function getLabel(): string
    {
        return 'Create organization';
    }

    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required(),
            TextInput::make('slug')
                ->required()
                ->alphaDash()
                ->notIn(['new', 'login', 'logout', 'profile'])
                ->unique(),
        ]);
    }

    protected function handleRegistration(array $data): Model
    {
        $organization = parent::handleRegistration($data);

        DB::table('organization_user')->insert([
            'organization_id' => $organization->getKey(),
            'user_id' => Auth::id(),
        ]);

        return $organization;
    }
}

Panel::make('app')
    ->tenant(Organization::class, slugAttribute: 'slug')
    ->tenantRegistration(RegisterOrganization::class);
```

Reserve slugs used by other panel routes, or set a [tenant route prefix](#customizing-the-tenant-url). Filament opens the new tenant after registration. To choose another destination, pass a page instance and call `redirectUrl()` with a URL or a callback that receives the saved `$tenant`.

## Adding a tenant profile page

Use `tenantProfile()` to let users edit the current organization at `/app/north/profile`. The user's own profile stays at `/app/profile`:

```php
use App\Models\Organization;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Panel;

Panel::make('app')
    ->tenant(Organization::class, slugAttribute: 'slug')
    ->tenantProfile(EditTenantProfile::make()
        ->label('Organization profile'));
```

Both pages have a required `name` field by default. Pass a page class to `tenantProfile()` and override `configureForm()` to change the fields. Use `configurePersistence()` to customize [model persistence](../forms/persistence) on either page.

Saving a profile redirects to the saved tenant's profile and keeps the query string. Use `redirectUrl()` on either page to change the destination. If no other page is available, the panel opens the tenant profile when the user may edit it.

Use `tenantRegistration(null)` or `tenantProfile(null)` to remove a page.

Use `getTenantRegistrationUrl()` and `getTenantProfileUrl()` on the panel to link to these pages. When using tenant domains with a personal profile, give the tenant profile a distinct slug, for example `EditTenantProfile::make('organization-profile')`.

## Authorizing tenant pages

Filament checks the tenant model policy's `create()` method for registration and `update()` for the current tenant's profile, including on submission. A missing policy or method allows access unless a `Gate::before()` callback or the page's `authorizeUsing()` check denies it.

Use `authorizeUsing()` on a page instance to restrict access further. The callback may return a boolean or a Laravel authorization response:

```php
use App\Models\Organization;
use App\Models\User;
use Filament\Pages\Tenancy\EditTenantProfile;

EditTenantProfile::make()
    ->authorizeUsing(static fn (User $user, Organization $tenant): bool => $user->can('manage-settings', $tenant));
```

## Customizing the tenant menu

The topbar shows the current tenant and lists the other tenants returned by `getTenants()` that pass `canAccessTenant()`. Switching from a resource opens its index for the other tenant, or the tenant's home page if there's no index.

Use `tenantMenuItems()` to add [actions](../actions/overview) that link to URLs. Use `postToUrl()` to send a POST request to a URL on the same origin. Hiding an item doesn't restrict access to its destination:

```php
use App\Models\User;
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Panel;
use Illuminate\Container\Attributes\CurrentUser;

Panel::make('app')
    ->tenantMenuItems([
        Action::make('settings')
            ->icon(Heroicon::Cog6Tooth)
            ->url('/settings')
            ->visible(static fn (#[CurrentUser] User $user): bool => $user->can('manage-settings')),
        Action::make('lockSession')
            ->url('/lock-session')
            ->postToUrl(),
    ]);
```

### Grouping and sorting items

Pass an array of arrays to separate groups with a divider. Use `sort()` to order items within each group. Negative values place items above the switcher.

By default, the profile link appears first and registration appears last. Use the `profile` and `register` keys to customize these actions or put them in a different group:

```php
use Filament\Actions\Action;
use Filament\Panel;

Panel::make('app')
    ->tenantMenuItems([
        [
            'profile' => static fn (Action $action): Action => $action->label('Edit organization'),
            Action::make('settings')
                ->url('/settings')
                ->sort(-1),
        ],
        [
            Action::make('help')
                ->url('/help'),
            'register' => static fn (Action $action): Action => $action->label('Create organization'),
        ],
    ]);
```

To replace a built-in link entirely, pass `Action::make('profile')` or `Action::make('register')` with its own URL. The replacement uses its own visibility rules.

### Searching and switching tenants

Filament shows a search field when there are at least 10 other tenants. Use `searchableTenantMenu()` to show it for shorter lists, `searchableTenantMenu(false)` to hide it or `searchableTenantMenu(null)` to restore the default.

Use `tenantSwitcher(false)` to keep the current tenant and actions but hide the other tenants. Use `tenantMenu(false)` to hide the entire menu. You can also [replace the menu in React](../../../ui/docs/02-pages-and-schemas.md#replacing-the-tenant-menu).

<DynamicSetting language="php" methods="tenantMenu() tenantSwitcher() searchableTenantMenu() sort()" expressions="none" />

### Setting the tenant name, avatar and current label

Filament displays the tenant's `name` or route key and its `avatar_url` or initials. Implement these contracts on your model to customize the plain-text name, image URL or label above the current tenant:

```php
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasCurrentTenantLabel;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Model;

class Organization extends Model implements HasName, HasAvatar, HasCurrentTenantLabel
{
    public function getFilamentName(): string
    {
        return $this->getAttribute('company_name');
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->getAttribute('logo_url');
    }

    public function getCurrentTenantLabel(): string
    {
        return 'Active organization';
    }
}
```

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
