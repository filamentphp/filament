---
title: Listing records
---

## Registering a list page

To display a resource's [table](../tables/overview) on its own page, register `ListRecords` as `index` in `pages()` on the resource:

```rust
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .table(|table| table.columns([TextColumn::new(Project::name)]))
    .pages([("index", ListRecords::route("/"))])
```

When you [register this resource](overview#registering-a-resource-on-a-panel) on the `admin` panel, the **Projects** navigation item opens `/admin/projects`. The path you pass to `route()` is relative to the resource slug. You don't need to register the page on the panel separately.

Filament checks [resource access](overview#authorizing-resource-access) before showing the navigation item, opening a page or handling a component request. The table uses the resource's query and tenant restrictions. If middleware supplies a verified request extension instead of the authenticated user, use `pages_from_extension()`.

If you omit `index`, Filament leaves the resource out of navigation. Resources have no pages by default. You can still read their records and [enable the API](api).

## Changing the labels and navigation

The list page title and navigation label default to the title-cased plural model label. Filament infers the singular label from the model name and pluralizes it for you. You may set either label independently:

```rust
use filament::Heroicon;
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .model_label("work item")
    .plural_model_label("work items")
    .navigation_label("Work")
    .navigation_icon(Heroicon::OutlinedFolder)
    .navigation_group("Delivery")
    .navigation_sort(2)
    .table(|table| table.columns([TextColumn::new(Project::name)]))
    .pages([("index", ListRecords::route("/"))])
```

Use `title_case_model_label(false)` to preserve your capitalization. Set `register_navigation(false)` to hide the link without restricting access.

Navigation settings on the index page override the resource defaults. Call `without_navigation_sort()` on the page to restore the resource's sort order.

## Customizing the list page

Use `title()`, `heading()` and `subheading()` as on [other pages](../panels/pages). To put actions beside the heading, use `header_actions()`:

```rust
use filament::actions::Action;
use filament::resources::pages::ListRecords;

ListRecords::route("/")
    .subheading("Projects assigned to your team")
    .header_actions([
        Action::new("help")
            .url("/help/projects"),
    ])
```

To replace the entire header, including its actions, pass a schema to `header()`. An empty header schema restores the default header. The heading remains available to screen readers.

To customize the content, pass a schema to `content()`. Place the resource's table wherever you want it in the schema:

```rust
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::schemas::Text;

use crate::models::{Project, User};

fn with_list(projects: Resource<Project, User>) -> Resource<Project, User> {
    let list = ListRecords::route("/")
        .content((
            Text::new("Projects assigned to your team."),
            projects.get_table(),
        ));

    projects.pages([("index", list)])
}
```

## Generating URLs to resource pages

Give each page a name in `pages()`. For example, a custom page can take a record key in its path:

```rust
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, Page};

use crate::models::{Project, User};

fn with_pages(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.pages([
        ("index", ListRecords::route("/")),
        ("history", Page::route("/{record}/history")
            .title("Project history")),
    ])
}
```

Static routes take precedence over paths with `{record}`. Two dynamic routes can't match the same URL.

Call `url().build()` on the registered resource to link to `index`, or specify a page name. Pass a model, resource record or key to `record()` and append query parameters with `query()`:

```rust
use filament::Panel;

use crate::models::{Project, User};

fn project_links(panel: &Panel, project_id: u64) -> laravel::Result<Vec<String>> {
    let projects = panel.resource::<Project, User>("projects")?;
    let mut links = vec![projects.url().build()?];

    if projects.has_page("history") {
        links.push(projects.url()
            .page("history")
            .record(project_id)
            .query("tab", "work")
            .build()?);
    }

    Ok(links)
}
```

`build()` returns an error if the resource doesn't offer the page. Generating a URL doesn't grant access. On a custom page, use the resource's `find()` to check access before displaying a record.

Passing a model uses its route key, so pass the primary key instead if they differ and your page calls `find()` with the route parameter.

## Linking to another panel or tenant

Pass `context(&context)` to use the current panel, tenant and request origin. If the same resource instance belongs to several panels and there is no matching current panel, specify `panel()`. On a [tenant panel](../panels/tenancy), specify `tenant()` if there is no current tenant or you want to link to a different one:

```rust
use filament::resources::Resource;

use crate::models::{Organization, Project, User};

fn workspace_projects(projects: &Resource<Project, User>, organization: &Organization) -> laravel::Result<String> {
    projects.url()
        .panel("workspace")
        .tenant(organization)
        .build()
}
```

If panels register separate resource instances, get the resource from the destination panel. URLs are absolute by default. Use `absolute(false)` for a relative URL. Tenant domains always use an absolute URL.
