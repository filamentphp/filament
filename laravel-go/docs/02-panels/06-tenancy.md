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

Use a unique slug for each organization. Omit `TenantSlugAttribute()` to use the model's route key. Use `WithoutTenant()` to disable tenancy on a panel without tenant pages or tenant policies.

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
	Name string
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

## Adding a tenant registration page

Use `TenantRegistration()` to let signed-in users create an organization at `/app/new`. If a user has no tenants and can register one, Filament redirects them from `/app` to this page.

Add the user to the organization in `AfterCreate()`. Filament rolls back the transaction if `CanAccessTenant()` doesn't allow the user to access the new organization:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"

	"app/models"
)

func registerOrganization(page *filament.RegisterTenant[models.Organization]) {
	page.Label("Create organization")
	page.Form.Schema([]filament.Component{
		page.Name,
		forms.NewTextInput("slug").
			Required(true).
			AlphaDash().
			NotIn([]string{"new", "login", "logout", "profile"}).
			Unique[models.Organization](),
	})
	page.Persistence.AfterCreate(func(ctx *filament.Context, data map[string]any, organization *models.Organization) error {
		return db.Table("organization_user").Insert(ctx, db.Values{
			"organization_id": organization.ID,
			"user_id": auth.User[models.User](ctx).ID,
		})
	})
}

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	TenantSlugAttribute("slug").
	TenantRegistration(registerOrganization)
```

Reserve slugs used by other panel routes, or set a [tenant route prefix](#customizing-the-tenant-url). Filament opens the new tenant after registration. To choose another destination, call `page.RedirectURL()` with a URL or a callback that reads the saved tenant using `ctx.Subject[models.Organization]()`.

## Adding a tenant profile page

Use `TenantProfile()` to let users edit the current organization at `/app/north/profile`. The user's own profile stays at `/app/profile`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func editOrganization(page *filament.EditTenantProfile[models.Organization]) {
	page.Label("Organization profile")
}

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	TenantSlugAttribute("slug").
	TenantProfile(editOrganization)
```

Both pages have a required `name` field by default. Use `page.Form.Schema()` to change the fields, `page.Content()` to replace the layout and `page.Persistence` to customize [model persistence](../forms/persistence). Calling `TenantRegistration()` or `TenantProfile()` again replaces the page. Use `WithoutTenantRegistration()` or `WithoutTenantProfile()` to remove it.

Use `panel.TenantRegistrationURL()` and `panel.TenantProfileURL(ctx, organization)` to link to these pages. When using tenant domains with a personal profile, give the tenant profile a distinct slug, for example `page.Slug("organization-profile")`.

After saving, Filament opens the profile using the saved tenant's URL and keeps the query string. To choose a different destination, use `page.RedirectURL()`. If there's no other accessible page, the panel opens the tenant profile when the user can view it.

## Authorizing tenant pages

Pass your Laravel create and update abilities to the panel. Filament checks them for menu links and on every page request, including submissions. An omitted ability allows access unless a page check denies it. A profile always requires membership.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

func updateOrganization(organization *models.Organization) auth.Ability[models.User] {
	return func(ctx context.Context, user *models.User) error {
		return auth.Allow(user.IsAdmin && organization.Slug != "archive")
	}
}

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Tenant[models.Organization]().
	AuthorizeTenantCreationUsing(func(ctx context.Context, user *models.User) error {
		return auth.Allow(user.IsAdmin)
	}).
	AuthorizeTenantUpdateUsing(updateOrganization)
```

Use `page.AuthorizeUsing(func(ctx *filament.Context) error { ... })` to restrict access further. Return `nil` to allow access or a denial such as `auth.DenyAsNotFound()` to refuse it.

## Customizing the tenant menu

The topbar shows the current tenant and lists the other tenants returned by `GetTenants()` that pass `CanAccessTenant()`. Switching from a resource opens its index for the other tenant, or the tenant's home page if there's no index.

Use `TenantMenuItems()` to add [actions](../actions/overview) that link to URLs. Use `PostToURL(true)` to send a POST request to a URL on the same origin. Hiding an item doesn't restrict access to its destination:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"

	"app/models"
)

filament.NewPanel("app").
	TenantMenuItems(
		actions.NewAction("settings").
			Icon(filament.HeroiconCog6Tooth).
			URL("/settings").
			Visible(func(ctx *filament.Context) (bool, error) {
				return auth.User[models.User](ctx).IsAdmin, nil
			}),
		actions.NewAction("lockSession").
			URL("/lock-session").
			PostToURL(true),
	)
```

### Grouping and sorting items

Pass slices of actions to separate groups with a divider. Passing individual actions appends them to the last group. Use `Sort()` to order items within each group. Negative values place items above the switcher.

By default, the profile link appears first and registration appears last. Pass `filament.TenantProfileAction()` or `filament.TenantRegistrationAction()` to `TenantMenuItems()` to customize a link or move it to a different group while keeping its URL and access checks:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewPanel("app").
	TenantMenuItems(
		[]*actions.Action{
			filament.TenantRegistrationAction().
				Label("Create organization"),
			actions.NewAction("settings").
				URL("/settings").
				Sort(1),
		},
		[]*actions.Action{
			filament.TenantProfileAction().
				Label("Edit organization").
				Sort(0),
			actions.NewAction("help").
				URL("/help"),
		},
	)
```

To replace a built-in link entirely, supply your own URL action with the key `profile` or `register`. The replacement has its own visibility rules.

### Searching and switching tenants

Filament shows a search field when there are at least 10 other tenants. Use `SearchableTenantMenu(true)` to show it for shorter lists, `SearchableTenantMenu(false)` to hide it or `WithoutSearchableTenantMenu()` to restore the default.

Use `TenantSwitcher(false)` to keep the current tenant and actions but hide the other tenants. Use `TenantMenu(false)` to hide the entire menu. You can also [replace the menu in React](../../../ui/docs/02-pages-and-schemas.md#replacing-the-tenant-menu).

<DynamicSetting language="go" methods="TenantMenu() TenantSwitcher() SearchableTenantMenu() Sort()" expressions="none" />

### Setting the tenant name, avatar and current label

Filament displays the tenant's `name` or route key and its `avatar_url` or initials. Implement these interfaces on your model to customize the plain-text name, image URL or label above the current tenant:

```go
import "github.com/filamentphp/filament-laravel-go"

type Organization struct {
	ID int64
	CompanyName string
	LogoURL string
}

var _ filament.HasName = (*Organization)(nil)
var _ filament.HasAvatar = (*Organization)(nil)
var _ filament.HasCurrentTenantLabel = (*Organization)(nil)

func (o *Organization) GetFilamentName() string { return o.CompanyName }

func (o *Organization) GetFilamentAvatarURL() string { return o.LogoURL }

func (o *Organization) GetCurrentTenantLabel() string { return "Active organization" }
```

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
