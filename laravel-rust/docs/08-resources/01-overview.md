---
title: Overview
---

## Introduction

A resource defines which records and attributes a caller may read. Each result is a `Record` with a primary `key` and an `attributes` map, not a model instance.

Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`. For records from an external service, [use a data source instead of a model](data-sources#using-a-source-as-a-resource). A model must implement Laravel's `Model` and Serde's `Serialize`, as a Laravel `#[model]` does by default.

## Defining a resource

These examples use a `Project` model with a `u64` primary key and `name` and `status` strings. `User` is the `Authenticatable` type configured for your Laravel session guard.

Pass the model's query function to `Resource::new()` and choose the attributes to return alongside the key. With `Resource<Project, User>`, callbacks receive `&User`:

```rust
use filament::resources::{Attribute, Resource};

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .attributes([
            Attribute::new(Project::name)
                .searchable(true)
                .sortable(true),
            Attribute::new(Project::status),
        ])
}
```

This example allows every caller to read every project in the model's query. Without `attributes()` or a [table](../tables/overview), direct reads return only each record's key. The [resource API](api) requires an explicit `attributes()` declaration for reads.

### Registering an attribute enum

If you [define record attributes](attributes#using-attributes-on-a-resource) in a cloneable enum, import `laravel::Enum` and call `.attributes(ProjectAttribute::VARIANTS)` to use every variant in declaration order.

The resource uses each variant's [view decision](attributes#restricting-access-to-an-attribute), `sortable()` setting and `searchable()` setting for [list searches](api#searching-and-sorting-by-attribute). The API also uses `description()` and fixed options in [OpenAPI](api#describing-an-attribute).

## Inferring attributes from a table

When you omit `attributes()` on a model resource, `table()` makes the attributes bound to its columns available to `find()` and `paginate()`. Calling `attributes()` replaces that selection, even when the list is empty or a callback returns no attributes.

Use `.attributes(Vec::<Attribute<_>>::new())` to return keys alone. On a model resource, `without_attributes()` restores table inference for direct reads and removes the API read routes. On a [resource backed by a data source](data-sources#using-a-source-as-a-resource), it restores the source's attributes and their access rules.

[Related values and aggregates](../tables/overview#displaying-data-from-relationships) and extra inputs declared with `requires()` don't become resource attributes. Filament decodes complete models for Serde and access checks before passing only the selected values to the display.

For `paginate()`, the table also supplies the default list's `only()` selection, filters, sort order and page sizes. Settings on `list()` override those defaults individually, and named lists inherit the result. `without_list()` removes those defaults from named lists without changing the resource's attributes.

The [API](api#updating-existing-resources) doesn't use table settings.

## Choosing attributes

Wherever you specify an attribute, you may pass a column from the resource's model or a Rust field name. `Attribute::new(Project::name)` and `Attribute::new("name")` both select the `name` field, even when `#[column]` maps it to a different database column.

Each attribute must map to one column and Serde must always publish it under its original name with its native value. If several fields map to the same column, pass the field name as a string. Use `readable()` to restrict access, not Serde renames or conditional serialization.

## Registering a resource on a panel

Use `resources()` to add resources to a [panel](../panels/overview). For example, register `staff_panel(projects())` as a service provider:

```rust
use filament::Panel;
use filament::resources::Resource;
use laravel::auth::Authenticate;

use crate::models::{Project, User};

fn staff_panel(projects: Resource<Project, User>) -> Panel {
    Panel::new("staff")
        .middleware(Authenticate)
        .resources([projects])
}
```

Filament infers the slug `projects` from `Project`. Use `slug("work")` to override it or `without_slug()` to restore it. Each call to `resources()` adds to the panel, and slugs must be unique within it.

Filament uses Laravel's plural forms, so `Feedback` gets the slug `feedback`. Use `slug("feedbacks")` to serve it at `feedbacks` instead.

To display records in the panel, [register a list page](listing-records). To expose records and shared actions over HTTP, [enable the resource API](api).

Signed-in users with access to the panel and resource can [embed the default table](../schemas/embedding) even without a list page or API. To opt out, call `embeddable(false)` on the table.

If you use [panel authentication](../panels/authentication) with `login::<User>()` or `can_access_panel::<User>()` instead of `middleware(Authenticate)`, return `Panel<User>` from `staff_panel()` and pass `&Panel<User>` to functions that read from it.

For a [tenant panel](../panels/tenancy#scoping-resource-reads), use `Panel<User, Organization>`. By default, its registered resources require a verified tenant request for lookups, lists and [record actions](../actions/overview#sharing-an-action-across-interfaces).

Register the same `Arc` you pass to `for_subject()` on the tenant panel. Use a separate resource instance for a panel without tenancy unless the resource uses `scope_to_tenant(false)`.

## Reusing fields when creating, editing and viewing

To vary the same fields between operations, return them from a function that takes the operation. Pass `"edit"` for the resource form, `"view"` for the infolist and `"create"` for the create action's schema. Here, a project's name can only be set when creating it, and viewing a project leaves out its status:

```rust
use filament::Schema;
use filament::actions::{CreateAction, EditAction};
use filament::forms::TextInput;
use filament::resources::Resource;

use crate::models::{Project, User};

fn fields(operation: &str) -> Schema {
    Schema::new([
        TextInput::new(Project::name)
            .disabled(operation != "create"),
        TextInput::new(Project::status)
            .hidden(operation == "view"),
    ])
}

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .form(fields("edit"))
        .infolist(fields("view"))
        .actions([
            &CreateAction::new()
                .schema(fields("create")),
            &EditAction::new(),
        ])
}
```

The [create](creating-records), [edit](editing-records) and [view](viewing-records) pages and dialogs use these schemas, and viewing disables every field. Without an infolist, viewing uses the resource form with its `"edit"` fields.

Hiding or disabling a field for an operation only changes these forms. To keep users from reading or changing an attribute, [restrict it](attributes#restricting-access-to-an-attribute).

## Configuring error notifications

Use the [page error notification methods](../panels/overview#configuring-a-pages-error-notifications) on a resource to override the panel's defaults for its pages. A page may still override `error_notifications()` or the notification for an individual status code:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .error_notifications(true)
    .register_error_notification_for(404, "Project not found", "")
    .hidden_error_notification(403)
```

## Protecting editors against conflicts

Use `protect_against_conflicts(true)` to check for [concurrent edits](../forms/persistence#resolving-concurrent-edits) by default on the resource's pages, including in modals. This applies to forms editing existing records with `ModelPersistence` and [manual editors](../forms/subjects#protecting-manual-edits) with a subject resolver, a subject key and both fill and submit callbacks:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .protect_against_conflicts(true)
```

Direct submissions don't inherit protection. An explicit `protect_against_conflicts(false)` or `protect_against_conflicts(true)` on a form overrides the resource.

## Authorizing resource access

Direct calls to a resource don't run panel middleware or check `can_access_panel()`. Check the caller's access before reading records outside the panel.

Use `authorize_resource_using()` to check a Laravel policy before either query. On denial, `find()` returns `None` and `paginate()` returns the policy's error with its original status or message.

The policy's first parameter must match the resource's caller type. For example, use `&User` for `Resource<Project, User>` or `&Membership` for the [verified membership example](#reading-records-with-a-verified-membership) below.

Use `projects.can_view_any(&user).await?` to check access, `projects.authorize_view_any(&user).await?` to enforce it or `projects.view_any_authorization_response(&user).await?` to inspect Laravel's `Access` decision.

Both resource and record checks accept synchronous or asynchronous policy methods. Each allows access unless configured, and calling the same setter again replaces its check.

Errors evaluating a policy propagate instead of counting as denials.

## Restricting records

Use `modify_query_using()` to restrict both lookups and lists before Filament counts or loads records. For example, if your `Post` model has `user_id` and `title` fields, you can restrict users to their own posts:

```rust
use filament::resources::{Attribute, Resource};

use crate::models::{Post, User};

fn posts() -> Resource<Post, User> {
    Resource::new(Post::query)
        .modify_query_using(|user: &User, query| {
            query.filter(Post::user_id.eq(user.id))
        })
        .attributes([Attribute::new("title")])
}
```

Each call to `modify_query_using()` adds a restriction. Add conditions to the supplied builder, without applying limits, offsets or unions.

### Checking an individual record

Use `authorize_record_using()` to check a record after `find()` loads it. A denial returns `None`.

The edit action also requires view access, but view access doesn't grant permission to update or delete records. This check doesn't filter lists. Put restrictions that apply to both reads in `modify_query_using()`.

For a loaded model, use `can_view(&user, &project).await?`, `authorize_view(&user, &project).await?` or `view_authorization_response(&user, &project).await?` on the resource. These methods check the record policy independently of resource access and query restrictions.

### Checking edit access

Use `authorize_edit_using()` to restrict the [edit action](../actions/edit). Without an update policy, anyone who can view a record through the resource query can edit it.

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::new(Project::query)
    .authorize_edit_using(|user: &User, project: &Project| {
        user.editor && project.status != "archived"
    })
```

For a loaded model, use `can_edit(&user, &project).await?`, `authorize_edit(&user, &project).await?` or `edit_authorization_response(&user, &project).await?` to check, enforce or inspect the update policy independently of resource access and visibility.

### Checking delete access

Use `authorize_delete_using()` to restrict the [delete action](../actions/delete). Without a delete policy, anyone with resource access can delete a record in the resource query.

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::new(Project::query)
    .authorize_delete_using(|user: &User, project: &Project| {
        user.editor && project.organization_id == user.organization_id
    })
```

For a loaded model, use `can_delete(&user, &project).await?`, `authorize_delete(&user, &project).await?` or `delete_authorization_response(&user, &project).await?` to check, enforce or inspect the delete policy independently of resource access.

### Checking replicate access

For a loaded model, `can_replicate(&user, &project).await?` checks the replicate policy independently of resource access. Without a policy, it allows the copy. The [replicate action](../actions/replicate) also requires view access to the record and create access. Use `authorize_replicate(&user, &project).await?` to return an error on denial or `replicate_authorization_response(&user, &project).await?` to inspect the decision.

Use `authorize_replicate_using()` to restrict copies:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::new(Project::query)
    .authorize_replicate_using(|user: &User, project: &Project| {
        user.editor && project.status != "archived"
    })
```

## Restricting attributes

Use `readable()` on an attribute or on an `AttributeGroup` whose members share a rule. Both the group and the attribute must allow access.

Filament omits unavailable attributes and excludes them from search, exact-match filters and sorting. Hiding a form field doesn't restrict a resource attribute.

You may pass a callback receiving `&User` to `attributes()`, `readable()`, `searchable()` or `sortable()`. Filament evaluates these rules for the caller independently of form state.

## Filtering and sorting a list

Use `list()` to configure the default list, for example `projects().list(project_list())`. This example assumes `Project` also has a `budget: i64` field.

`TextFilter` compares an attribute with a string, number or boolean. `SelectFilter` accepts only the string or integer keys of its options. To apply a [named condition or a custom filter form](../tables/filters), use `Filter` instead:

```rust
use filament::resources::RecordList;
use filament::resources::filters::{SelectFilter, TextFilter};

use crate::models::Project;

fn project_list<A>() -> RecordList<A> {
    RecordList::new()
        .filters((
            SelectFilter::new(Project::status)
                .options([("open", "Open"), ("closed", "Closed")]),
            TextFilter::new("cost")
                .attribute(Project::budget),
        ))
        .sorts([Project::name])
        .default_sort(Project::name)
}
```

Pass an array for filters of one type or a tuple to mix them, as above. Use the [query builder](../tables/query-builder) to let users combine rules on readable attributes.

By default, both filters use the attribute of the same name. To choose several options or related records, see [select filters](../tables/select-filters). Passing a model column instead of a string to `new()` or `attribute()` also tells Filament how to interpret the filter value. For example, on PostgreSQL, `TextFilter::new(Invoice::organization_id)` binds a UUID instead of text if `organization_id` is a UUID.

To use [an enum's labels and descriptions](enums#using-an-enum-for-options), pass its variants to `options()`, such as `.options(ShippingStatus::VARIANTS)`.

For a typed `SelectFilter`, option keys must deserialize to the column's type. Use `TextFilter` for exact boolean matches. Typed numeric and boolean columns accept text from filter controls, while text columns preserve codes such as `"010"`.

Use `attribute()` to target another attribute. Here, callers can filter by `cost` when the resource makes `budget` readable. Use `without_attribute()` to restore the attribute and type inferred by `new()`.

Tables label each filter from its name. Use `label()` to change it, such as `SelectFilter::new(Project::status).label("Stage")`. For true, false and all choices, use a [ternary filter](../tables/ternary-filters).

After `paginate()`, request a declared filter by name, such as `.filter(Project::status, "open")` or `.filter("status", "open")`. For a filter with a different name, use that name, such as `.filter("cost", 100)`. Records must match every supplied filter. To filter by primary key, declare it as a readable attribute too.

Callers can sort by any `sortable(true)` attribute or named sort. Use `sorts()` to limit those choices, `sorts([])` to offer none or `without_sorts()` to restore the inherited choices.

`default_sort()` may use any readable field or named sort. It replaces the previous or inherited sort and starts in ascending order. Ties use the primary key in the same direction.

Call `default_sort_direction(Direction::Desc)` after `default_sort()` for descending order. On its own, `default_sort_direction()` orders by primary key instead of inheriting a sort field. Use `without_default_sort()` to restore ascending primary key order.

`options()`, `default_sort()` and `default_sort_direction()` also accept callbacks receiving the caller. Returning `None` from a `default_sort()` callback orders by primary key alone, without requiring a key attribute.

For example, with the [verified membership](#reading-records-with-a-verified-membership) below, use `.default_sort(|membership: &Membership| membership.manager.then_some(Project::budget))` on a list where managers can read the budget.

### Defining a named sort

Use `sort_query()` to give an ordering a name. For example, you may sort projects by status and then by name without adding an attribute to the resource:

```rust
use filament::resources::RecordList;
use laravel::db::{Builder, Direction};

use crate::models::Project;

fn project_list<A>() -> RecordList<A> {
    RecordList::new()
        .sort_query("status_then_name", |_, query: Builder<Project>, direction| {
            query
                .order_by(Project::status.expr().order(direction))
                .order_by(Project::name.expr().order(direction))
        })
        .default_sort("status_then_name")
        .default_sort_direction(Direction::Desc)
}
```

The callback receives the caller, the query after searches and filters, and the direction. Only change the ordering and offer the sort only to callers who may infer the values it uses.

Cursor pagination supports a single database column plus the primary key. It excludes named sorts, custom queries and multi-column sorts and rejects them as defaults.

## Setting the page size

By default, callers can request 5, 10, 25 or 50 records per page. Use `paginated()` to replace those choices and `default_pagination_page_option()` to select one of them:

```rust
use filament::resources::RecordList;

fn paginated_projects<A>(list: RecordList<A>) -> RecordList<A> {
    list.paginated([10, 25])
        .default_pagination_page_option(25)
}
```

`pagination_page_options()` sets the same choices as `paginated()`. All three setters also accept callbacks receiving the caller.

Use `without_pagination_page_options()` or `without_default_pagination_page_option()` to restore each inherited setting independently. The default must be among the list's permitted sizes even when the caller requests a different size with `per_page()`.

Without an explicit default, Filament uses 10 if available or the first size otherwise.

## Choosing a pagination mode

To skip the count on a list, use `PaginationMode::Simple` for numbered requests or `PaginationMode::Cursor` to read from a position in the sort order:

```rust
use filament::resources::RecordList;
use filament::tables::PaginationMode;

fn cursor_project_list<A>() -> RecordList<A> {
    RecordList::new()
        .pagination_mode(PaginationMode::Cursor)
}
```

<DynamicSetting language="rust" methods="pagination_mode()" expressions="none" />

Pass `PaginationMode::Default` to `pagination_mode()` to count matching records or use `without_pagination_mode()` to restore the inherited mode. Named lists inherit the default list's mode. The [HTTP API](api#reading-a-list) ignores modes set only on the table.

## Defining named lists

Use `lists()` to name variations of the default list. For example, if `Project` has a boolean `active` field, add `.lists([("active", active_list())])` to the resource:

```rust
use filament::resources::RecordList;

use crate::models::Project;

fn active_list<A>() -> RecordList<A> {
    RecordList::new()
        .filter(Project::active.eq(true))
        .only([Project::name, Project::status])
}
```

Named lists inherit the default list's query restrictions and settings. Each `filter()` adds a condition and may accept a callback receiving the caller. List conditions don't affect `find()`, so you can still look up an inactive project by key.

The `active` list still accepts the `status` filter, but excludes `budget` and its `cost` filter. To mix column types or combine columns and strings in `only()` or `sorts()`, use a tuple, such as `.only((Project::name, Project::budget, "status"))`.

Tuples and arrays of model columns accept up to 12 items. For longer selections, use a `Vec` of columns of the same type or convert mixed items to `filament::resources::AttributeName` with `.into()`.

Use `only([])` to return just the key or `without_only()` to restore the inherited selection. If `only()` excludes the inherited default sort field, choose another with `default_sort()` or clear it with `without_default_sort()`.

To amend inherited filters on a `RecordList<User>`, pass a callback to `filters()` that receives `&User` and `Vec<BaseFilter<User>>` and returns the new list. Use `name()` to identify each filter, and match `BaseFilter::Filter`, `BaseFilter::QueryBuilder`, `BaseFilter::Text` or `BaseFilter::Select` to change it without losing its attribute mapping:

```rust
use filament::resources::RecordList;
use filament::resources::filters::BaseFilter;

use crate::models::User;

fn open_only(list: RecordList<User>) -> RecordList<User> {
    list.filters(|_: &User, filters: Vec<BaseFilter<User>>| {
        filters.into_iter().map(|filter| match filter {
            BaseFilter::Select(status) if status.name() == "status" => status
                .options([("open", "Open")])
                .into(),
            filter => filter,
        })
    })
}
```

Pass an array or tuple to replace the inherited filters, or `Vec::new()` to remove them all.

`without_list()` removes the default list and its settings. Named lists still use the resource's restrictions.

## Finding a record and listing records

In a component callback, read the [signed-in user](../security/authorizing-users#reading-the-user-from-the-request) from `context.request()` and pass `&user` to each read. Capture a clone of the panel in the callback and look up the resource using the same model and caller types you registered:

```rust
use filament::{Context, Panel};
use filament::resources::{Record, RecordPage};
use laravel::OrAbort;

use crate::models::{Project, User};

async fn read_projects(
    context: &Context,
    panel: &Panel,
) -> laravel::Result<(Option<Record<u64>>, RecordPage<u64>)> {
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let projects = panel.resource::<Project, User>("projects")?;
    let project = projects.find(&user, 42).await?;
    let page = projects.paginate(&user).await?;

    Ok((project, page))
}
```

`find()` returns `None` for a missing or unavailable record. Use `find(&user, 42).only([Project::name])` to narrow the readable attributes or `only([])` to return just the key.

`paginate()` returns a `RecordPage` starting at the beginning of the list. Use `page.items()` for the records and `page.has_more_pages()` to check for a next page. Only counted pages return `Some(total)` from `page.total()`.

With cursor pagination, `page.current_page()` returns `None`. Pass a value from `page.next_cursor()` or `page.previous_cursor()` to `projects.paginate(&user).cursor(cursor).await?` with the same list, global and individual searches, filters, sort and page size. Omit `cursor()` to start again.

To apply the [searches configured on the list](api#choosing-which-attributes-to-search), use `search()` and `column_search()`, for example `orders.paginate(&user).search("London").column_search("number", "123").await?`. `column_search()` also accepts a model column.

On a read/write split, `paginate()` uses the model connection's read routing. To read from the writer for both operations, use Laravel's `use_write_connection_when_reading(true)` on the connection for that scope. A builder's `use_write_connection()` doesn't carry over to pagination.

## Reading records with a verified membership

If a read depends on an organization, have middleware verify the signed-in user's membership on each request and store it with `request.extensions_mut().insert(verified)`. In a component callback, use `context.request().extension::<Membership>().or_abort(403)?` to retrieve it. In a job, verify the caller's access when the job runs.

For a `Project` with `organization_id: u64`, `budget: i64` and `spent: i64`, register `organization_panel(project_list(), active_list())` instead of `staff_panel(projects())`. Use `Membership` for both registration and lookup:

```rust
use filament::Panel;
use filament::resources::{Attribute, AttributeGroup, RecordList, RecordPage, Resource};
use laravel::auth::{Authenticate, policy};
use laravel::db::Direction;

use crate::models::Project;

#[derive(Clone)]
struct Membership {
    organization_id: u64,
    can_read_projects: bool,
    manager: bool,
}

struct ProjectPolicy;

#[policy]
impl ProjectPolicy {
    fn view_any(membership: &Membership) -> bool {
        membership.can_read_projects
    }

    fn view(membership: &Membership, project: &Project) -> bool {
        membership.manager || project.status != "closed"
    }
}

fn organization_panel(default: RecordList<Membership>, active: RecordList<Membership>) -> Panel {
    let projects = Resource::new(Project::query)
        .authorize_resource_using(ProjectPolicy::view_any)
        .modify_query_using(|membership: &Membership, query| {
            query.filter(Project::organization_id.eq(membership.organization_id))
        })
        .authorize_record_using(ProjectPolicy::view)
        .attributes([
            Attribute::new("name")
                .sortable(true)
                .into(),
            Attribute::new("status")
                .into(),
            AttributeGroup::new("financials")
                .readable(|membership: &Membership| membership.manager)
                .attributes([
                    Attribute::new("budget"),
                    Attribute::new("spent"),
                ]),
        ])
        .list(default)
        .lists([("active", active)]);

    Panel::new("staff")
        .middleware(Authenticate)
        .resources([projects])
}

async fn active_projects(
    panel: &Panel,
    membership: &Membership,
) -> laravel::Result<RecordPage<u64>> {
    let projects = panel.resource::<Project, Membership>("projects")?;

    projects.paginate(membership)
        .list("active")
        .filter(Project::status, "open")
        .sort(Project::name)
        .direction(Direction::Desc)
        .page(2)
        .per_page(25)
        .await
}
```

On the default list, managers receive `budget` and `spent` alongside `name` and `status`. The `active` list returns only `name` and `status`, even for managers.

`direction()` applies to a requested `sort()` only. Filament returns an error for unavailable lists, filters, sorts and page sizes.

## Resource sub-navigation

Sub-navigation lets users switch between a record's pages, such as a project's view page, two edit pages and a page managing its tasks. List the pages by name with `record_sub_navigation()`, and each record page links to them for the same record:

```rust
use filament::resources::Resource;
use filament::resources::pages::{EditRecord, ListRecords, ManageRelatedRecords, ViewRecord};

use crate::models::{Project, User};

fn with_sub_navigation(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects
        .pages([
            ("index", ListRecords::route("/")),
            ("view", ViewRecord::route("/{record}")),
            ("edit", EditRecord::route("/{record}/edit")),
            ("settings", EditRecord::route("/{record}/settings").navigation_label("Settings")),
            ("tasks", ManageRelatedRecords::<User>::route("/{record}/tasks")
                .relationship(Project::tasks)
                .into()),
        ])
        .record_sub_navigation(["view", "edit", "settings", "tasks"])
}
```

Edit and view pages are labelled "Edit" and "View" by default, and relation pages use their relationship's title. Give a second page of the same type its own `navigation_label()`, as `settings` does.

The sub-navigation lists only pages the user can open for the record and the current tenant, and Filament checks them on every request. It's hidden when fewer than two entries remain. Hiding an entry doesn't prevent direct visits, so [authorize the page](custom-pages#authorizing-access) as well.

Each entry uses the page's [navigation label, icon, badge, sort and group](../panels/navigation), set on the page:

```rust
use filament::{Context, Heroicon};
use filament::resources::pages::EditRecord;
use laravel::OrAbort;

use crate::models::Project;

EditRecord::route("/{record}/settings")
    .navigation_label("Settings")
    .navigation_icon(Heroicon::OutlinedCog6Tooth)
    .navigation_badge(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;

        Ok(if project.status == "blocked" { "!".to_owned() } else { String::new() })
    })
```

To hide a page from the sub-navigation for some records, pass a callback to `register_navigation()`, which receives the record.

You may also list `NavigationItem` links, or pass a callback that receives the record:

```rust
use filament::Context;
use filament::navigation::NavigationItem;
use filament::resources::Resource;
use laravel::OrAbort;

use crate::models::{Project, User};

fn with_sub_navigation(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.record_sub_navigation(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        let mut entries = vec!["view".into(), "edit".into()];
        if project.status == "active" {
            entries.push("tasks".into());
        }
        entries.push(
            NavigationItem::new("Repository")
                .url(format!("https://github.com/acme/{}", project.name))
                .open_url_in_new_tab(true)
                .into(),
        );

        Ok(entries)
    })
}
```

### Setting the sub-navigation position for a resource

The sub-navigation appears at the start of the page by default. On small screens, it's a menu above the page header. To change the position for every page of the resource, use `sub_navigation_position()`. Use `SubNavigationPosition::End`, or `SubNavigationPosition::Top` to show it as tabs above the content:

```rust
use filament::pages::SubNavigationPosition;
use filament::resources::Resource;

use crate::models::{Project, User};

fn with_position(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.sub_navigation_position(SubNavigationPosition::Top)
}
```

To change it for one page, call `sub_navigation_position()` on the page. You may also set it [for the whole panel](../panels/navigation#setting-the-sub-navigation-position).
