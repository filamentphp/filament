---
title: Custom pages
---

## Registering a custom page

You may add your own pages to a resource. Register each one in `pages()` with a name and a path relative to the resource's URL:

```rust
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, Page};
use filament::schemas::Text;

use crate::models::{Project, User};

fn with_pages(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.pages([
        ("index", ListRecords::route("/")),
        ("sort", Page::route("/sort")
            .content([
                Text::new("Drag projects into the order you want."),
            ])),
    ])
}
```

Static paths take precedence over paths with `{record}`. Two paths with `{record}` can't match the same URL. Only `index` appears in the navigation.

## Using a resource record

Use `RecordPage` for a page about one record, with `{record}` in its path. Filament resolves the record through the [resource query](overview#restricting-records) and [tenant scope](../panels/tenancy) on every request. If the record is missing or can't be viewed, the page returns a 404:

```rust
use filament::Context;
use filament::resources::pages::RecordPage;
use filament::schemas::Text;
use laravel::OrAbort;

use crate::models::Project;

RecordPage::route("/{record}/report")
    .content([
        Text::new(|context: Context| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;

            Ok(format!("Report for {}", project.name))
        }),
    ])
```

Components, header actions and page callbacks receive the record through `context.subject::<Project>()?`. If the resource has a `record_title_attribute()`, the breadcrumbs show the record title before the page title.

Link to the page with `projects.url().context(&context).page("report").record(&project).build()?`, as described in [generating URLs to resource pages](listing-records#generating-urls-to-resource-pages).

## Authorizing access

Opening the page and calling its components requires resource access and permission to view the record. Use `authorize_access()` to add your own check, which receives the record. Filament runs it again on every component call:

```rust
use filament::Context;
use filament::resources::pages::RecordPage;
use laravel::OrAbort;
use laravel::auth::Access;

use crate::models::Project;

RecordPage::route("/{record}/report")
    .authorize_access(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;

        Ok(Access::from(project.status != "archived"))
    })
```

You may also pass a fixed `Access`, or use `without_authorize_access()` to remove the check.

To add another page that saves part of the record, [create another edit page](editing-records#creating-another-edit-page).
