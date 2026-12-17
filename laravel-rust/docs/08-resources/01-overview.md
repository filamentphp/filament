---
title: Overview
---

## Introduction

A resource defines which records and attributes a caller may read. Each result is a `Record` with a primary `key` and an `attributes` map, not a model instance.

Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`. Your model must implement Laravel's `Model` and Serde's `Serialize`, as a Laravel `#[model]` does by default.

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
                .sortable(true),
            Attribute::new(Project::status),
        ])
}
```

This example allows every caller to read every project in the model's query. Without `attributes()`, callers still receive each record's key.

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

Registering a resource or naming a list doesn't create a page, tab or HTTP endpoint.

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

`authorize_record_using()` accepts a synchronous or asynchronous Laravel policy method for `find()` only. Calling it again replaces the previous check. Put conditions that must also filter lists in `modify_query_using()`.

## Restricting attributes

Use `readable()` on an attribute or on an `AttributeGroup` whose members share a rule. Both the group and the attribute must allow access.

Filament omits unavailable attributes and rejects filters and sorts on them. Hiding a form field doesn't restrict a resource attribute.

You may pass a callback receiving `&User` to `attributes()`, `readable()` or `sortable()`. Filament evaluates these rules for the caller independently of form state.

## Filtering and sorting a list

Use `list()` to configure the default list, for example `projects().list(project_list())`. This example assumes `Project` also has a `budget: i64` field.

`Filter` compares an attribute with a string, number or boolean. `SelectFilter` accepts only the string or integer keys of its options:

```rust
use filament::resources::RecordList;
use filament::resources::filters::{Filter, SelectFilter};

use crate::models::Project;

fn project_list<A>() -> RecordList<A> {
    RecordList::new()
        .filters([
            SelectFilter::new(Project::status)
                .options([("open", "Open"), ("closed", "Closed")])
                .into(),
            Filter::new("cost")
                .attribute(Project::budget),
        ])
        .sorts([Project::name])
        .default_sort(Project::name)
        .paginated([10, 25])
}
```

By default, both filters use the attribute of the same name. Passing a model column instead of a string to `new()` or `attribute()` also tells Filament how to interpret the filter value. For example, on PostgreSQL, `Filter::new(Invoice::organization_id)` binds a UUID instead of text if `organization_id` is a UUID.

For a typed `SelectFilter`, option keys must deserialize to the column's type. Use `Filter` for booleans.

Use `attribute()` to target another attribute. Here, callers can filter by `cost` when the resource makes `budget` readable. Use `without_attribute()` to restore the attribute and type inferred by `new()`.

After `paginate()`, request a declared filter by name, such as `.filter(Project::status, "open")` or `.filter("status", "open")`. For a filter with a different name, use that name, such as `.filter("cost", 100)`. Records must match every supplied filter. To filter by primary key, declare it as a readable attribute too.

Callers can sort by any `sortable(true)` attribute. Use `sorts()` to limit those choices, `sorts([])` to offer none or `without_sorts()` to restore the inherited choices.

`default_sort()` may use any readable field. Ties use the primary key in the same direction.

Call `default_sort_direction(Direction::Desc)` after `default_sort()` for descending order. On its own, `default_sort_direction()` orders by primary key instead of inheriting a sort field. Use `without_default_sort()` to restore ascending primary key order.

`paginated()` replaces the page sizes of 5, 10, 25 and 50. The default is 10 when available, otherwise the first size.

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

To amend inherited filters, pass a callback to `filters()` that receives the caller and a `Vec<Filter>` and returns the new list. Use `filter.name()` to identify each filter and `SelectFilter::try_from(filter)` to change a select filter's options without losing its attribute mapping.

Pass an array to replace the inherited filters, including `[]` to remove them all.

`without_list()` removes the default list and its settings. Named lists still use the resource's restrictions.

## Finding a record and listing records

In a component callback, read the [signed-in user](../security/authorizing-users#reading-the-user-from-the-request) from `context.request()` and pass `&user` to each read. Capture a clone of the panel in the callback and look up the resource using the same model and caller types you registered:

```rust
use filament::{Context, Panel};
use filament::resources::Record;
use laravel::OrAbort;
use laravel::pagination::Paginator;

use crate::models::{Project, User};

async fn read_projects(
    context: &Context,
    panel: &Panel,
) -> laravel::Result<(Option<Record<u64>>, Paginator<Record<u64>>)> {
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let projects = panel.resource::<Project, User>("projects")?;
    let project = projects.find(&user, 42).await?;
    let page = projects.paginate(&user).await?;

    Ok((project, page))
}
```

`find()` returns `None` for a missing or unavailable record. Use `find(&user, 42).only([Project::name])` to narrow the readable attributes or `only([])` to return just the key.

`paginate()` returns a Laravel `Paginator` starting on page 1, even without a configured list. Use `page.items()` for the records and `page.total()` for the number of matching records across all pages.

On a read/write split, `paginate()` uses the model connection's read routing. To read from the writer for both operations, use Laravel's `use_write_connection_when_reading(true)` on the connection for that scope. A builder's `use_write_connection()` doesn't carry over to pagination.

## Reading records with a verified membership

If a read depends on an organization, have middleware verify the signed-in user's membership on each request and store it with `request.extensions_mut().insert(verified)`. In a component callback, use `context.request().extension::<Membership>().or_abort(403)?` to retrieve it. In a job, verify the caller's access when the job runs.

For a `Project` with `organization_id: u64`, `budget: i64` and `spent: i64`, register `organization_panel(project_list(), active_list())` instead of `staff_panel(projects())`. Use `Membership` for both registration and lookup:

```rust
use filament::Panel;
use filament::resources::{Attribute, AttributeGroup, Record, RecordList, Resource};
use laravel::auth::Authenticate;
use laravel::db::Direction;
use laravel::pagination::Paginator;

use crate::models::Project;

#[derive(Clone)]
struct Membership {
    organization_id: u64,
    manager: bool,
}

fn organization_panel(default: RecordList<Membership>, active: RecordList<Membership>) -> Panel {
    let projects = Resource::new(Project::query)
        .modify_query_using(|membership: &Membership, query| {
            query.filter(Project::organization_id.eq(membership.organization_id))
        })
        .authorize_record_using(|membership: &Membership, project: &Project| {
            membership.manager || project.status != "closed"
        })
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
) -> laravel::Result<Paginator<Record<u64>>> {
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
