---
title: Tenancy
---

## Setting up tenancy

Use `Tenant()` to let users work in one organization at a time. For example, a user can open `/app/north/dashboard` and `/app/south/dashboard` in different tabs:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	Tenant[models.Organization]().
	TenantSlugAttribute("slug").
	Resources(filament.NewResource[models.Project]())
```

Use a unique slug for each organization. Omit `TenantSlugAttribute()` to use the model's route key. To disable tenancy on a configured panel, use `WithoutTenant()`.

Use your application's [authenticated user type](authentication) with `Login()` or `CanAccessPanel[models.User]()`. Account pages such as `/app/login` stay outside tenancy.

Implement `HasTenants` on your user model. For example, if users belong to many organizations through an `organization_user` table:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"
)

type Organization struct {
	ID   int64
	Slug string
}

type User struct {
	ID            int64
	Organizations []Organization `model:"belongs_to_many"`
	// Your other user fields...
}

var _ filament.HasTenants[Organization] = (*User)(nil)

func (u *User) GetTenants(ctx context.Context, panel *filament.Panel) ([]Organization, error) {
	return model.Related[Organization](u, "organizations").
		OrderBy("slug").
		Get(ctx)
}

func (u *User) CanAccessTenant(ctx context.Context, tenant *Organization) (bool, error) {
	return model.Related[Organization](u, "organizations").
		WhereEq("id", tenant.ID).
		Exists(ctx)
}
```

Filament checks `CanAccessTenant()` on every tenant page request, including submissions and component calls. A missing or inaccessible organization returns a `404`.

[Protected edits](../forms/persistence#resolving-concurrent-edits) and [real-time updates](../schemas/realtime) stay bound to the original user and tenant, even if another tenant takes the same slug.

## Setting the default tenant

When users visit `/app`, Filament opens the first tenant returned by `GetTenants()`. Implement `filament.HasDefaultTenant[Organization]` on your user model and return a tenant from `GetDefaultTenant(ctx context.Context, panel *filament.Panel) (*Organization, error)` to choose another default. Returning `nil, nil` uses the first tenant.

## Customizing the tenant URL

Use `TenantRoutePrefix()` to add a prefix before the tenant, for example `/app/organizations/north/dashboard`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	TenantSlugAttribute("slug").
	TenantRoutePrefix("organizations")
```

To use `north.example.com/app/dashboard` instead, place the tenant in the domain:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	TenantDomain("{tenant:slug}.example.com")
```

Use `TenantDomain("{tenant:domain}")` if each organization has its own domain stored in a `domain` column. Configure Laravel's trusted hosts and authentication cookies for the domains you serve.

Use `WithoutTenantDomain()` to return to path-based URLs, `WithoutTenantRoutePrefix()` to remove a prefix, or `WithoutTenantSlugAttribute()` to restore the domain's binding field or the model's route key.

## Customizing tenant resolution

Use `ResolveTenantUsing()` to look up the tenant yourself, or `WithoutResolveTenantUsing()` to restore Laravel's route binding. Filament still checks `CanAccessTenant()` on the result:

```go
import (
	"context"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	TenantSlugAttribute("slug").
	ResolveTenantUsing(func(ctx context.Context, key string) (*models.Organization, error) {
		tenant, err := model.Query[models.Organization]().
			WhereEq("slug", strings.ToLower(key)).
			First(ctx)

		return &tenant, err
	})
```

## Accessing the current tenant

Use `filament.Tenant()` to access the current tenant in a callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewText(func(ctx *filament.Context) (string, error) {
	return filament.Tenant[models.Organization](ctx).Slug, nil
})
```

Use `TenantMiddleware()` to run middleware after Filament checks membership. The middleware may access the tenant using `filament.Tenant[models.Organization](r)`.

## Scoping models to the current tenant

Registering a tenant-scoped resource on a panel also scopes its model. To scope a model without a resource, use `ScopeModelToTenant()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	ScopeModelToTenant[models.Project]()
```

By default, Filament uses the `Organization` relationship on `Project`. To use a different relationship for queries, association and resource reads, use `ScopeModelToTenantOwnershipRelationship()` instead:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	ScopeModelToTenantOwnershipRelationship[models.Project]("Sponsor")
```

Call `ScopeModelToTenant[models.Project]()` to restore the panel default. Use `TenantOwnershipRelationship("Owner")` to change the default for the whole panel.

## Querying models for the current tenant

Use `NewQuery()` in a callback to start a model query for the current tenant. Before Filament checks membership, outside a tenant request or for a model the panel doesn't scope, it returns the model's normal query:

```go
import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewText(func(ctx *filament.Context) (string, error) {
	query, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return "", err
	}
	count, err := query.Count(ctx)

	return strconv.Itoa(count), err
})
```

`NewQuery()` and `NewQueryForTenant()` add a filter to a Laravel model builder. Put `OrWhere()` conditions inside `WhereGroup()` so they can't match another tenant's records.

Filament doesn't add global scopes to `model.Query()`, `model.Find()` or the `Unique()` and `Exists()` validation rules. Scope those reads yourself, or use [`ScopedUnique()`](../forms/validation#unique) and [`ScopedExists()`](../forms/validation#exists), which query through `NewQuery()`.

## Eager loading relationships

Laravel loads `tasks` in a separate query. If your panel scopes both `Project` and `Task` to the tenant, pass the callback from `TenantScope()` to `WithWhere()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func projectsWithTasks(ctx *filament.Context) ([]models.Project, error) {
	projects, err := ctx.NewQuery[models.Project]()
	if err != nil {
		return nil, err
	}
	tasks, err := ctx.TenantScope[models.Task]()
	if err != nil {
		return nil, err
	}

	return projects.WithWhere("tasks", tasks).
		Get(ctx)
}
```

Use `TenantScope()` for each tenant-scoped relationship you load. It leaves the query unchanged for shared models and requests without a verified tenant.

Apply any additional filters or sorting in the same callback. A second `WithWhere()` for the same relationship can replace the tenant filter.

## Scoping resource reads

Filament scopes individual lookups, lists, [resource tables](../tables/overview#displaying-a-resource-table) and the [resource API](../resources/api) to the tenant before counting or loading records. The query passed to `ModifyQueryUsing()` already uses the resource's tenant relationship.

Pass the request context to `Find()`, `Paginate()` and [shared record actions](../actions/overview#sharing-an-action-across-interfaces). A scoped resource registered on a tenant panel requires a verified tenant from that panel.

A resource may use a different relationship without affecting other resources or standalone forms for the same model:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	Slug("sponsored-projects").
	TenantOwnershipRelationshipName("Sponsor")
```

Use `WithoutTenantOwnershipRelationshipName()` on the resource or `WithoutTenantOwnershipRelationship()` on the panel to remove an override.

To share a resource across organizations, use `ScopeToTenant(false)`. Call `ScopeToTenant(true)` to restore scoping:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.ProjectTemplate]().
	ScopeToTenant(false)
```

Keep your [resource access rules](../resources/overview) in place for shared records. If another resource or `ScopeModelToTenant()` scopes the same model, only this resource's reads are shared.

## Saving records for the current tenant

For a scoped model, [model persistence](../forms/persistence) checks ownership before filling or changing records and associates new records with the current tenant. Keep `AuthorizeUsing()` to decide what the user may do within that tenant:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewForm("project").
	Persistence(filament.NewModelPersistence[models.Project]().
		AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
			return auth.Allow(auth.User[models.User](ctx).IsAdmin)
		})).
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
	})
```

If you use `SaveUsing()`, Filament rolls back the save if the returned record doesn't belong to the tenant. For unscoped models, your application handles ownership.

## Associating new models with the current tenant

`ModelPersistence` associates new records automatically without a model hook. If you call `model.Create(ctx, &project)` directly in a custom action or `SaveUsing()` callback, use `filament.AssociateWithTenant()` in the model's `Creating()` hook:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"
)

type Organization struct {
	ID   int64
	Slug string
}

type Project struct {
	ID             int64
	Name           string
	Owner          string
	OrganizationID int64
	Organization   *Organization `model:"belongs_to"`
}

var _ model.CreatingHook = (*Project)(nil)

func (project *Project) Creating(ctx context.Context) error {
	return filament.AssociateWithTenant(ctx, project)
}
```

Pass the request context to `model.Create()` so the hook replaces any supplied `OrganizationID` with the verified tenant's ID. Without a verified tenant or for an unscoped model, the hook leaves the record unchanged.

`AssociateWithTenant()` supports `belongs_to` and `morph_to`. For relationships that require an insert first, such as `belongs_to_many`, it returns an error. Omit the hook and use `ModelPersistence` or attach the tenant yourself in the same transaction.

## Reading a project in a queued job

Use `NewQueryForTenant()` on the configured panel to filter a query by a specific organization without changing the current tenant. It uses the model's ownership relationship or the panel default, even for a model the panel doesn't scope. It doesn't check membership.

Pass the original user, organization and project IDs to your job. When it runs, reload the user and organization and check access again. For example, if only administrators can enter the panel and they can export only their own projects:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

func projectForExport(ctx context.Context, panel *filament.Panel, userID, organizationID, projectID int64) (*models.Project, error) {
	user, err := model.Find[models.User](ctx, userID)
	if err != nil {
		return nil, err
	}
	if err := auth.Allow(user.IsAdmin); err != nil {
		return nil, err
	}
	ctx = auth.WithUser(ctx, &user)
	organization, err := model.Find[models.Organization](ctx, organizationID)
	if err != nil {
		return nil, err
	}
	allowed, err := user.CanAccessTenant(ctx, &organization)
	if err != nil {
		return nil, err
	}
	if !allowed {
		return nil, auth.DenyAsNotFound()
	}

	query, err := panel.NewQueryForTenant[models.Project](&organization)
	if err != nil {
		return nil, err
	}
	project, err := query.Find(ctx, projectID)
	if err != nil {
		return nil, err
	}
	if err := auth.Allow(project.Owner == auth.ID(ctx)); err != nil {
		return nil, err
	}

	return &project, nil
}
```

Only export attributes the user may read. The job runs outside the panel, so its model query doesn't apply the resource's record or field permissions.
