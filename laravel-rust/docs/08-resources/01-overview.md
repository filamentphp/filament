---
title: Overview
---

## Introduction

A resource lets you retrieve one record or a page of records from a model. Enable Filament's `database` feature and a Laravel database driver, such as `database-sqlite`, then register the resource on a [panel](../panels/overview) using `resources()`:

```rust
use filament::Panel;
use filament::resources::Resource;

use crate::models::{Project, User};

Panel::new("staff")
    .resources([
        Resource::<_, User>::new(Project::query)
            .attributes(["name", "status"]),
    ])
```

This example lets every caller read every project in the model's query. Registering a resource doesn't add a page or HTTP endpoint for that resource.

Filament infers the slug `projects` from `Project`. You may override it with `slug("work")`. Slugs must be unique within a panel.

## Registering multiple resources

`resources()` replaces the panel's registrations. To register different model types together, convert each resource to a `RegisteredResource`:

```rust
use filament::Panel;
use filament::resources::{RegisteredResource, Resource};

use crate::models::{Post, Project, User};

let projects = Resource::<_, User>::new(Project::query)
    .attributes(["name"]);
let posts = Resource::<_, User>::new(Post::query)
    .attributes(["title"]);

Panel::new("staff")
    .resources([RegisteredResource::from(projects), posts.into()])
```

## Reading a record or a list

You may use the same resource outside a page, for example in a job. Check the caller's panel access and tenant membership before each read, then pass the verified user or membership to `find()` or `paginate()`:

```rust
use filament::Panel;
use serde_json::{Value, json};

use crate::models::{Project, User};

async fn project_names(panel: &Panel, user: &User) -> laravel::Result<Value> {
    let projects = panel.resource::<Project, User>("projects")?;
    let project = projects.find(user, 42).await?;
    let page = projects.paginate(user)
        .page(2)
        .await?;

    Ok(json!({
        "selected": project.map(|project| project.attributes["name"].clone()),
        "names": page.items().iter().map(|project| &project.attributes["name"]).collect::<Vec<_>>(),
        "total": page.total(),
    }))
}
```

Each result has the model's primary `key` and the requested `attributes`. Without `attributes()`, only the key is returned.

Use Rust field names, even when `#[column]` maps them to different database columns. Choose fields that Serde always publishes under their original names with their native values. Don't use renamed, skipped or conditionally serialized fields for filtering or sorting.

`find()` returns `None` if the record is missing or unavailable. `paginate()` returns a Laravel `Paginator`, starting on page 1 unless you specify a page.

## Restricting records and attributes

Use `modify_query_using()` to restrict every lookup and list before counting or loading records. `authorize_record_using()` accepts a synchronous or asynchronous Laravel policy method for individual lookups, including named reads. It doesn't filter lists.

For example, your application may pass a verified organization membership to each read. Only managers can retrieve closed projects by key or read budgets:

```rust
use filament::resources::Resource;

use crate::models::Project;

struct Membership {
    organization_id: u64,
    manager: bool,
}

Resource::new(Project::query)
    .modify_query_using(|access: &Membership, query| {
        query.filter(Project::organization_id.eq(access.organization_id))
    })
    .authorize_record_using(|access: &Membership, project: &Project| {
        access.manager || project.status != "closed"
    })
    .attributes(|access: &Membership| {
        if access.manager {
            vec!["name", "status", "budget"]
        } else {
            vec!["name", "status"]
        }
    })
```

Pass the same access type to every read on that resource. In this example, Rust infers `Membership` from the callback.

Add conditions to the supplied query. Don't use limits, offsets or unions to restrict access. The list controls ordering and pagination.

## Defining named reads

By default a resource offers one record read and one list read. `reads()` replaces both defaults. Include each unnamed read you want to keep, or pass `[]` to offer no reads.

For example, add `.reads(project_reads())` to the staff resource above:

```rust
use filament::resources::{ListRead, Read, RecordRead};

use crate::models::Project;

fn project_reads() -> Vec<Read> {
    vec![
        RecordRead::default().into(),
        RecordRead::new("summary")
            .only(["name"])
            .into(),
        ListRead::default().into(),
        ListRead::new("active")
            .filter(Project::active.eq(true))
            .only(["name", "status"])
            .filters(["status"])
            .sorts(["name"])
            .default_sort("name")
            .paginated([10, 25])
            .into(),
    ]
}
```

`only()` narrows the resource's readable attributes. `without_only()` restores the resource's selection.

The `filter()` on this list limits it to active projects. You can still retrieve an inactive project by key if the resource allows it.

## Filtering, sorting and paginating a list

Pass the name of the read and the list options when retrieving records:

```rust
use filament::resources::{Record, Resource};
use laravel::db::Direction;
use laravel::pagination::Paginator;

use crate::models::Project;

async fn active_projects<A: Sync>(
    projects: &Resource<Project, A>,
    access: &A,
) -> laravel::Result<(Option<Record<u64>>, Paginator<Record<u64>>)> {
    let summary = projects.find(access, 42)
        .read("summary")
        .await?;
    let page = projects.paginate(access)
        .read("active")
        .filter("status", "open")
        .sort("name")
        .direction(Direction::Desc)
        .page(2)
        .per_page(25)
        .await?;

    Ok((summary, page))
}
```

`filters()` allows equality comparisons with strings, numbers and booleans. Choose a matching database type, such as a string for a text column. `sorts()` lets the caller choose one field and its direction. Each field must still be readable after `attributes()` and `only()` apply. Unknown reads, unsupported filters, sorts and page sizes return an error.

Lists sort by primary key unless you set `default_sort()` to a readable field. It needn't appear in `sorts()`. Ties use the primary key in the same direction.

To sort descending by default, use `default_sort_direction(Direction::Desc)`. `without_default_sort()` restores ascending primary key order.

`paginated()` replaces the available page sizes of 5, 10, 25 and 50. The default is 10 if available, otherwise the first size.
