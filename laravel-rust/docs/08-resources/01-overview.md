---
title: Overview
---

## Introduction

A resource lets you find a model by its primary key or retrieve a page of records. Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`, then use `attributes()` to choose which values to return alongside the key:

```rust
use filament::resources::{Attribute, Resource};

use crate::models::{Project, User};

let projects = Resource::<_, User>::new(Project::query)
    .attributes([
        Attribute::new("name")
            .sortable(true),
        Attribute::new("status"),
    ]);
```

This example allows every caller to read every project in the model's query. Without `attributes()`, callers still receive each record's key.

## Finding a record and listing records

Check the caller's [access](../security/authorizing-users) before each operation, including outside a page. Pass the verified user or membership to the resource:

```rust
use filament::resources::Resource;
use serde_json::{Value, json};

use crate::models::{Project, User};

async fn project_names(projects: &Resource<Project, User>, user: &User) -> laravel::Result<Value> {
    let project = projects.find(user, 42)
        .only(["name"])
        .await?;
    let page = projects.paginate(user)
        .sort("name")
        .page(2)
        .await?;

    Ok(json!({
        "selected": project.map(|project| project.attributes["name"].clone()),
        "names": page.items().iter().map(|project| &project.attributes["name"]).collect::<Vec<_>>(),
        "total": page.total(),
    }))
}
```

`find()` returns `None` for a missing or unavailable record. Omit `only()` to receive all readable `attributes` alongside the record's `key`, or use `only([])` to receive just the key.

Use Rust field names, even when `#[column]` maps them to different database columns. Only declare attributes that Serde always publishes under their original names with their native values. Use `readable()` to restrict access. Filament can't infer those rules from Serde renames or conditional serialization.

`paginate()` returns a Laravel `Paginator`, starting on page 1. You don't need to configure a list to use it.

## Registering a resource on a panel

Use `resources()` to add resources to a [panel](../panels/overview). Filament infers the slug `projects` from `Project`:

```rust
use filament::Panel;
use filament::resources::{Attribute, Resource};

use crate::models::{Post, Project, User};

let projects = Resource::<_, User>::new(Project::query)
    .attributes([
        Attribute::new("name")
            .sortable(true),
        Attribute::new("status"),
    ]);
let posts = Resource::<_, User>::new(Post::query)
    .attributes([Attribute::new("title")]);

let panel = Panel::new("staff")
    .pages([])
    .resources([projects])
    .resources([posts]);

let projects = panel.resource::<Project, User>("projects")
    .expect("registered projects");
```

You may override the slug with `slug("work")`. Each call to `resources()` adds to the panel. Slugs must be unique within it.

`pages([])` removes the panel's default dashboard. Registering a resource or naming a list doesn't create a page, tab or HTTP endpoint.

## Restricting records

Use `modify_query_using()` to restrict both lookups and lists before Filament counts or loads records. For example, pass your application's verified `Membership` instead of a user to restrict projects to one organization and reserve financial attributes for managers:

```rust
use filament::resources::{Attribute, AttributeGroup, Resource};

use crate::models::Project;

struct Membership {
    organization_id: u64,
    manager: bool,
}

type Projects = Resource<Project, Membership>;

fn projects() -> Projects {
    Resource::new(Project::query)
        .modify_query_using(|access: &Membership, query| {
            query.filter(Project::organization_id.eq(access.organization_id))
        })
        .authorize_record_using(|access: &Membership, project: &Project| {
            access.manager || project.status != "closed"
        })
        .attributes([
            Attribute::new("name")
                .sortable(true)
                .into(),
            Attribute::new("status")
                .into(),
            AttributeGroup::new("financials")
                .readable(|access: &Membership| access.manager)
                .attributes([
                    Attribute::new("budget"),
                    Attribute::new("spent"),
                ]),
        ])
}
```

Each call to `modify_query_using()` adds a restriction. Add conditions to the supplied builder, without applying limits, offsets or unions.

Use `Project::query` as the source and put record restrictions in `modify_query_using()`. On a read/write split, `paginate()` uses the model connection's read routing. If both operations must read from the writer, use Laravel's `use_write_connection_when_reading(true)` on the connection for that scope. A builder's `use_write_connection()` doesn't carry over to pagination.

`authorize_record_using()` accepts a synchronous or asynchronous Laravel policy method for `find()` only. Calling it again replaces the previous check. Put conditions that must also filter lists in `modify_query_using()`.

## Restricting attributes

Use `readable()` on an attribute or on a group of attributes that share a rule. The `financials` group above keeps `budget` and `spent` at the same level as `name` and `status` in the result.

Both the group and the attribute must allow access. Filament omits unavailable attributes and rejects filters and sorts on them. Hiding a form field doesn't restrict a resource attribute.

You may pass a callback receiving `&Membership` to `attributes()`, `readable()` or `sortable()`. Filament evaluates these rules for the caller independently of form state.

## Filtering and sorting a list

Use `list()` to configure the default list. `Filter` compares an attribute with a string, number or boolean. `SelectFilter` accepts only keys from its options:

```rust
use filament::resources::RecordList;
use filament::resources::filters::{Filter, SelectFilter};

fn project_list<A>() -> RecordList<A> {
    RecordList::new()
        .filters([
            SelectFilter::new("status")
                .options([("open", "Open"), ("closed", "Closed")])
                .into(),
            Filter::new("cost")
                .attribute("budget"),
        ])
        .default_sort("name")
        .paginated([10, 25])
}
```

By default, a filter uses the attribute of the same name. In this example, `cost` filters `budget`. A record must match every supplied filter.

Callers can sort by any `sortable(true)` attribute. Use `sorts(["name"])` to limit those choices, or `sorts([])` to offer none.

`default_sort()` may use any readable field. Ties use the primary key in the same direction. Use `default_sort_direction(Direction::Desc)` for descending order, or `without_default_sort()` to restore ascending key order.

`paginated()` replaces the page sizes of 5, 10, 25 and 50. The default is 10 when available, otherwise the first size.

## Defining named lists

Use `lists()` to name variations of the default list. For example, after configuring `projects().list(project_list())`, add a list of active projects:

```rust
use filament::resources::{RecordList, Resource};

use crate::models::Project;

fn project_lists<A>(projects: Resource<Project, A>) -> Resource<Project, A> {
    projects.lists([
        ("active", RecordList::new()
            .filter(Project::active.eq(true))
            .only(["name", "status"])),
    ])
}
```

Named lists inherit the default list's query restrictions and settings. Each `filter()` adds a condition and may accept a callback such as `|access: &Membership| Project::organization_id.eq(access.organization_id)`. List conditions don't affect `find()`, so you can still look up an inactive project by key.

`only()` selects attributes by name, so several lists can share the same attribute. The `active` list still accepts the `status` filter, but excludes `budget` and its `cost` filter.

If `only()` excludes the inherited default sort field, choose another with `default_sort()` or clear it with `without_default_sort()`.

```rust
use filament::resources::{Record, Resource};
use laravel::db::Direction;
use laravel::pagination::Paginator;

use crate::models::Project;

async fn active_projects<A: Sync>(
    projects: &Resource<Project, A>,
    access: &A,
) -> laravel::Result<Paginator<Record<u64>>> {
    projects.paginate(access)
        .list("active")
        .filter("status", "open")
        .sort("name")
        .direction(Direction::Desc)
        .per_page(25)
        .await
}
```

To amend inherited filters, pass a callback to `filters()` that receives the caller and a `Vec<Filter>` and returns the new list. Use `filter.name()` to identify each filter and `SelectFilter::try_from(filter)` to change a select filter's options without losing its attribute mapping.

Pass an array to replace the inherited filters, including `[]` to remove them all.

`without_list()` removes the default list and its settings. Named lists still use the resource's restrictions. Filament returns an error for unavailable lists, filters, sorts and page sizes.
