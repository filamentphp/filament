---
title: Tenancy
---

## Setting up tenancy

Use `tenant()` to let users work in one organization at a time. For example, a user can open `/app/north/dashboard` and `/app/south/dashboard` in different tabs:

```rust
use filament::Panel;
use filament::resources::Resource;

use crate::models::{Organization, Project, User};

pub fn panel() -> Panel<User, Organization> {
    Panel::new("app")
        .login::<User>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([Resource::<_, User>::new(Project::query)])
}
```

Enable Filament's `database` feature and configure [panel authentication](authentication). Choose your tenant type before configuring a resolver, scoped models or resources. Use `without_tenant()` to remove tenancy before registering scoped resources. This clears the model bindings and resolver but keeps the route prefix, domain and tenant middleware for when you enable tenancy again.

Use a unique slug for each organization. You may pass `"slug"` instead of `Organization::slug`. Omit `tenant_slug_attribute()` to use the model's route key.

Implement `HasTenants` on your user model. For example, if each organization belongs to one user:

```rust
use filament::HasTenants;

use crate::models::{Organization, User};

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _panel: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .filter(Organization::user_id.eq(self.id))
            .order_by(Organization::slug.asc())
            .get()
            .await
    }

    async fn can_access_tenant(&self, tenant: &Organization) -> laravel::Result<bool> {
        Ok(tenant.user_id == self.id)
    }
}
```

Filament checks `can_access_tenant()` on every tenant page request, including submissions and component calls. A missing or inaccessible organization returns a `404`. Account pages don't require a tenant.

## Setting the default tenant

When users visit `/app`, Filament opens the first tenant returned by `get_tenants()`. To choose another default, implement `async fn get_default_tenant(&self, panel: &str) -> laravel::Result<Option<Organization>>` in `HasTenants`. Both methods receive the panel ID. Returning `Ok(None)` uses the first tenant.

## Adding a tenant registration page

Use `tenant_registration()` to let signed-in users create an organization at `/app/new`. If a user has no tenants and can register one, Filament redirects them from `/app` to this page.

Give the user access to the organization before the transaction commits. For example, set the owner and generate a stable slug on the server:

```rust
use filament::pages::tenancy::RegisterTenant;
use filament::{Context, Panel};
use laravel::{OrAbort, str};

use crate::models::{Organization, User};

let register_team = RegisterTenant::new(Organization::name)
    .label("Create organization")
    .persistence(|persistence| {
        persistence
            .value(Organization::user_id, |context: Context| async move {
                Ok(context.request().user::<User>().await?.or_abort(401)?.id)
            })
            .value(Organization::slug, |_| async { Ok(str::ulid().to_string()) })
    });

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .tenant_slug_attribute(Organization::slug)
    .tenant_registration(register_team)
```

For a separate membership table, insert the membership in `after_create()` on the [model persistence](../forms/persistence) mapping. Filament rolls back registration if `can_access_tenant()` denies access to the new organization.

Reserve slugs used by other panel routes, or set a [tenant route prefix](#customizing-the-tenant-url). Filament opens the new tenant after registration. To choose another destination, call `redirect_url()` with a URL or a callback that reads the saved organization from `context.subject::<Organization>()?`.

## Adding a tenant profile page

Use `tenant_profile()` to let users edit the current organization at `/app/north/profile`. The user's own profile stays at `/app/profile`:

```rust
use filament::pages::tenancy::EditTenantProfile;
use filament::Panel;

use crate::models::{Organization, User};

let edit_team = EditTenantProfile::new(Organization::name)
    .label("Organization profile")
    .form(|fields| fields.name(|name| name.label("Organization name")));

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .tenant_slug_attribute(Organization::slug)
    .tenant_profile(edit_team)
```

Pass the column that stores the organization's name to `new()`. Both pages have a required `name` field by default. Use `form()` to replace the fields, `title()`, `submit_action_label()`, `form_content_component()` and `content()` to customize the page, and `persistence()` to customize how it saves.

Use `panel.tenant_registration_url()` and `panel.tenant_profile_url(&context, &organization)` to link to these pages. When using tenant domains with a personal profile, give the tenant profile a distinct slug with `slug("organization-profile")`.

Saving returns to the profile at the organization's updated URL with the original query string. Set `redirect_url()` to choose a different destination.

If no other page is available, Filament opens the tenant profile when the user may edit it. This also works when you remove the dashboard with `pages([])`.

Use `without_tenant_registration()` or `without_tenant_profile()` to remove a page and its menu item.

## Authorizing tenant pages

Pass the tenant policy's `create` and `update` methods to `authorize_tenant_creation_using()` and `authorize_tenant_update_using()`. Filament checks them on every visit and submission, even if you replace the page. Omitting a policy method allows that operation.

Use `authorize_using()` on a page to restrict access further, or `without_authorize_using()` to remove this extra check without changing the policy. Return a Laravel `Access` decision:

```rust
use filament::pages::tenancy::EditTenantProfile;
use filament::Panel;
use laravel::auth::Access;
use laravel::OrAbort;

use crate::models::{Organization, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .authorize_tenant_creation_using(|user: &User| user.editor)
    .authorize_tenant_update_using(|user: &User, tenant: &Organization| tenant.user_id == user.id)
    .tenant_profile(EditTenantProfile::new(Organization::name)
        .authorize_using(|context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            Ok(if user.editor {
                Access::allow()
            } else {
                Access::deny("Only editors can change the organization profile.")
            })
        }))
```

## Customizing the tenant menu

The topbar lists other tenants returned by `get_tenants()` that pass `can_access_tenant()`. Switching from a resource opens its index for the other tenant, or the tenant's home page if there's no index.

Use `tenant_menu_items()` to add [actions](../actions/overview) that link to URLs. Use `post_to_url(true)` to send a POST request to a URL on the same origin. Hiding an item doesn't restrict access to its destination:

```rust
use filament::actions::Action;
use filament::{Context, Heroicon, Panel};
use laravel::OrAbort;

use crate::models::{Organization, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .tenant_menu_items([
        Action::new("settings")
            .icon(Heroicon::Cog6Tooth)
            .url("/settings")
            .visible(|context: Context| async move {
                Ok(context.request().user::<User>().await?.or_abort(401)?.editor)
            }),
        Action::new("lockSession")
            .url("/lock-session")
            .post_to_url(true),
    ])
```

### Grouping and sorting items

Pass a list of groups to separate them with a divider. A flat list appends to the last group. Use `sort()` to order items within a group. Negative values place items above the switcher.

The profile link appears first and registration appears last when their pages are available. Use `Action::tenant_profile()` and `Action::tenant_registration()` to customize these links or move them to another group while keeping their URLs and access checks:

```rust
use filament::actions::Action;
use filament::Panel;

use crate::models::{Organization, User};

fn menu(panel: Panel<User, Organization>) -> Panel<User, Organization> {
    panel
        .tenant_menu_items([
            vec![Action::tenant_registration()
                .label("Create organization")],
            vec![
                Action::tenant_profile()
                    .sort(1),
                Action::new("help")
                    .url("/help")
                    .open_url_in_new_tab(true),
            ],
        ])
}
```

To replace a built-in link entirely, supply your own URL action with the key `profile` or `register`. The replacement has its own visibility rules.

### Searching and switching tenants

Filament shows a search field when there are at least 10 other tenants. Use `searchable_tenant_menu(true)` to show it for shorter lists, `searchable_tenant_menu(false)` to hide it or `without_searchable_tenant_menu()` to restore the default.

Use `tenant_switcher(false)` to keep the current tenant and actions but hide the other tenants. Use `tenant_menu(false)` to hide the entire menu. You can also [replace the menu in React](../../../ui/docs/02-pages-and-schemas.md#replacing-the-tenant-menu).

<DynamicSetting language="rust" methods="tenant_menu() tenant_switcher() searchable_tenant_menu() sort()" expressions="server" />

### Setting the tenant name, avatar and current label

Filament displays the tenant's plain-text `name` or its route key, and its `avatar_url` or local initials. Override `get_tenant_name(&self, tenant: &Organization)`, `get_tenant_avatar_url(&self, tenant: &Organization)` or `get_current_tenant_label(&self, tenant: &Organization)` in `HasTenants` to return an `Option<String>` for each value.

## Customizing the tenant URL

Use `tenant_route_prefix()` to add a prefix before the tenant, for example `/app/organizations/north/dashboard`:

```rust
use filament::Panel;

use crate::models::{Organization, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .tenant_slug_attribute(Organization::slug)
    .tenant_route_prefix("organizations")
```

To use `north.example.com/app/dashboard` instead, place the tenant in the domain:

```rust
use filament::Panel;

use crate::models::{Organization, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .tenant_domain("{tenant:slug}.example.com")
```

Use `tenant_domain("{tenant:domain}")` if each organization has its own domain stored in a `domain` field. Configure your application's routes and authentication cookies for the domains you serve.

An explicit `tenant_slug_attribute()` takes precedence over the domain's binding field. Use `without_tenant_slug_attribute()` to restore the binding field, `without_tenant_domain()` to return to path-based routing or `without_tenant_route_prefix()` to remove a prefix.

## Customizing tenant resolution

Use `resolve_tenant_using()` to look up the tenant yourself. The callback receives the Laravel request and the tenant key before Filament creates the page context. Filament still checks `can_access_tenant()` on the result:

```rust
use filament::Panel;

use crate::models::{Organization, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .tenant_slug_attribute(Organization::slug)
    .resolve_tenant_using(|_request, key| async move {
        Organization::query()
            .filter(Organization::slug.eq(key.to_lowercase()))
            .first()
            .await
    })
```

Use `without_resolve_tenant_using()` to restore Laravel's route model binding.

## Accessing the current tenant

Use `context.tenant()` to access the current tenant in a callback:

```rust
use filament::Context;
use filament::schemas::Text;

use crate::models::Organization;

Text::new(|context: Context| async move {
    Ok(context.tenant::<Organization>()?.slug.clone())
})
```

Use `tenant_middleware()` to run middleware after Filament checks membership. The middleware may access the tenant using `request.extension::<Organization>()`.

## Scoping models to the current tenant

Registering a tenant-scoped resource on a panel also scopes its model. To scope a model without a resource, use `scope_model_to_tenant()`:

```rust
use filament::Panel;

use crate::models::{Organization, Project, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .scope_model_to_tenant::<Project>()
```

By default, Filament uses the `organization` relationship on `Project`, defined with `#[belongs_to]`. To scope a model using a different relationship for both persistence and resource reads, use `scope_model_to_tenant_ownership_relationship()` instead:

```rust
use filament::Panel;

use crate::models::{Organization, Project, User};

Panel::new("app")
    .login::<User>()
    .can_access_panel(true)
    .tenant::<Organization>()
    .scope_model_to_tenant_ownership_relationship::<Project>("sponsor")
```

If several relationships to the same tenant model share a foreign key, you may only use the first one declared on the model for ownership.

Call `scope_model_to_tenant::<Project>()` to restore the panel default. Use `tenant_ownership_relationship("owner")` to change the default for the whole panel or `without_tenant_ownership_relationship()` to restore the inferred relationship.

## Querying models for the current tenant

Use `new_query()` in a callback to start a model query for the current tenant. Before tenant identification, outside a tenant request or for a model the panel doesn't scope, it returns the model's normal query:

```rust
use filament::Context;
use filament::schemas::Text;

use crate::models::Project;

Text::new(|context: Context| async move {
    let count = context.new_query::<Project>()?
        .count()
        .await?;

    Ok(count.to_string())
})
```

Filament doesn't add global scopes to your models. Scope `Project::query()` and raw queries yourself. Laravel Rust's `unique` and `exists` validation rules don't use `new_query()`, so validate fields with [`scoped_unique()`](../forms/validation#unique) and [`scoped_exists()`](../forms/validation#exists) instead.

## Eager loading relationships

Laravel loads `tasks` in a separate query. If your panel scopes both `Project` and `Task` to the tenant, pass `tenant_scope()` to the relationship's `query()` method:

```rust
use filament::Context;
use laravel::model::Relation;

use crate::models::Project;

async fn projects_with_tasks(context: &Context) -> laravel::Result<Vec<Project>> {
    context.new_query::<Project>()?
        .with(Project::tasks.query(context.tenant_scope()?))
        .get()
        .await
}
```

Use `tenant_scope()` for each tenant-scoped relationship you load. It leaves the query unchanged for shared models and requests without a verified tenant.

Apply any additional filters or sorting in the same callback. A second `query()` for the same relationship can replace the tenant filter.

## Scoping resource reads

Filament scopes individual lookups, lists, [resource tables](../tables/overview#displaying-a-resource-table) and the [resource API](../resources/api) to the tenant before counting or loading records. The query passed to `modify_query_using()` already uses the resource's tenant relationship.

A resource may use a different relationship without affecting other resources or standalone forms for the same model:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .slug("sponsored-projects")
    .tenant_ownership_relationship_name("sponsor")
```

Use `without_tenant_ownership_relationship_name()` to restore the model's relationship.

To share a resource across organizations, use `scope_to_tenant(false)`. Pass `true` to restore tenant scoping:

```rust
use filament::resources::Resource;

use crate::models::{Post, User};

Resource::<_, User>::new(Post::query)
    .scope_to_tenant(false)
```

Keep your [resource access rules](../resources/overview) in place for shared records. Read scoped resources through `panel.resource()` on a tenant request.

## Saving records for the current tenant

For a scoped model, [model persistence](../forms/persistence) checks ownership before filling or changing records and associates new records with the current tenant. Keep `authorize_using()` to decide what the user may do within that tenant:

```rust
use filament::Context;
use filament::forms::{Form, TextInput};
use filament::persistence::ModelPersistence;

use crate::models::{Project, ProjectPolicy};

Form::new("project")
    .persistence(ModelPersistence::<Project>::new()
        .authorize_using(|context: Context, _| async move {
            context.request().authorize(ProjectPolicy::create, ()).await
        }))
    .schema([TextInput::new(Project::name)
        .required(true)])
```

If you use `save_using()`, Filament rolls back the save if the returned record doesn't belong to the tenant. For unscoped models, your application handles ownership.

## Associating records created directly

If you use `create!` in a custom action or `save_using()` callback, call `filament::associate_with_tenant()` in the model's `creating()` hook. It replaces any supplied foreign key with the verified tenant's key before insertion:

```rust
use laravel::model::{BelongsTo, Draft, Hooks, model};

use crate::models::Organization;

#[model(hooks)]
pub struct Project {
    pub id: u64,
    pub organization_id: Option<u64>,
    pub name: String,
    #[belongs_to]
    pub organization: BelongsTo<Option<Organization>>,
}

impl Hooks for Project {
    async fn creating(project: &mut Draft<Self>) -> laravel::Result<()> {
        filament::associate_with_tenant(project, Self::organization_id, Organization::id)
    }
}
```

Pass the foreign key and owner key from the model's `#[belongs_to]` relationship. Filament checks the foreign key, but you must match the owner column yourself. For example, pass `Organization::slug` for `owner_key = "slug"`.

You may omit even a required foreign key in `create!` when the hook supplies it. Without a verified tenant or for an unscoped model, the hook leaves the record unchanged, so supply any required key yourself.

Raw inserts don't run model hooks. Automatic model persistence doesn't require this hook.

## Reading a project in a queued job

Use `new_query_for_tenant()` on the configured panel to filter a query by a specific organization without checking membership or changing the current tenant. It uses the model's ownership relationship or the panel default, even if the model isn't registered.

Pass the original user, organization and project IDs to your job. When it runs, reload the user and organization and check access again. For example, if your panel checks `ProjectPolicy::access_app`:

```rust
use filament::{HasTenants, Panel};
use laravel::auth::Authorizable;

use crate::models::{Organization, Project, ProjectPolicy, User};

async fn project_for_export(
    panel: &Panel<User, Organization>,
    user_id: u64,
    organization_id: u64,
    project_id: u64,
) -> laravel::Result<Project> {
    let user = User::find_or_fail(user_id).await?;
    user.authorize(ProjectPolicy::access_app, ()).await?;

    let tenant = Organization::find_or_fail(organization_id).await?;
    if !user.can_access_tenant(&tenant).await? {
        return Err(laravel::abort(404));
    }

    let project = panel.new_query_for_tenant::<Project>(&tenant)?
        .find_or_fail(project_id)
        .await?;
    user.authorize(ProjectPolicy::view, &project).await?;

    Ok(project)
}
```

Only export attributes the user may read. The job runs outside the panel, so its model query doesn't apply the resource's record or field permissions.
