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

Pages and tables that read through a request extension don't support inline actions for the resource's model, such as `CreateAction::<Project>::new()` or `EditAction::<Project>::new()`. These actions require the authenticated user to check the resource's policies. Use `pages()` with an authenticated user, or write a [custom action](../tables/actions) that checks the verified membership before it changes a record.

If you omit `index`, Filament leaves the resource out of navigation. Resources have no pages by default. You can still read their records and [enable the API](api).

## Managing records in dialogs

For a simple resource, register `ManageRecords` as `index` instead and manage every record on that page. The [create](../actions/create), [view](../actions/view), [edit](../actions/edit) and [delete](../actions/delete) actions open dialogs:

```rust
use filament::actions::{CreateAction, DeleteAction, EditAction, ViewAction};
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::ManageRecords;
use filament::tables::TextColumn;

use crate::models::{Project, User};

fn projects() -> laravel::Result<Resource<Project, User>> {
    let delete = DeleteAction::new();
    let projects = Resource::new(Project::query)
        .form([TextInput::new(Project::name).required(true)])
        .actions([&CreateAction::new(), &ViewAction::new(), &EditAction::new(), &delete]);

    let row_actions = [
        projects.action("view")?,
        projects.action("edit")?,
        delete.for_subject(&projects)?,
    ];
    let index = ManageRecords::route("/")
        .header_actions([projects.action("create")?]);

    Ok(projects
        .table(move |table| table
            .columns([TextColumn::new(Project::name)])
            .record_actions(row_actions.clone()))
        .pages([("index", index)]))
}
```

`ManageRecords` is a list page without breadcrumbs. Dialogs use the same authorization, hooks, notifications and [conflict protection](overview#protecting-editors-against-conflicts) as the resource's [create](creating-records) and [edit](editing-records) pages. After a save, Filament refreshes the table and keeps its tab, filters, sort order and page.

You may register any of those pages alongside `ManageRecords`, for example a full `edit` page with a view dialog. On any resource list page, clicking a row opens its `view` action, or its `edit` action when it has no `view` action, unless the table has a record URL or `record_action()`, or a `view` page links the row. Use [`record_action()`](../tables/actions#opening-an-action-when-a-row-is-clicked) to choose another action, or `without_record_action()` to turn this off.

### Linking to a record's dialog

Link to a row action's dialog with `tableAction` and `tableActionRecord`, or to a header action's dialog with `action`:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

fn project_dialog_links(projects: &Resource<Project, User>, project: &Project) -> laravel::Result<[String; 2]> {
    Ok([
        projects.url()
            .query("tableAction", "edit")
            .query("tableActionRecord", project.id)
            .build()?,
        projects.url()
            .query("action", "create")
            .build()?,
    ])
}
```

The dialog opens even when the record is on another page of the table, as long as its default tab and filters include the record. The link only opens it, and Filament checks access to the record and action first. To stop an action opening from a URL, call [`open_from_url(false)`](../actions/modals#opening-an-action-from-a-url) where you place it, such as `projects.action("edit")?.open_from_url(false)`.

## Using tabs to filter the records

Call `tabs()` on a `ListRecords` page to display tabs above the table. Use `list()` to select a [named list](overview#defining-named-lists), or `filter()` to narrow the query:

```rust
use filament::resources::pages::{ListRecords, ListTab};

use crate::models::Project;

ListRecords::route("/")
    .tabs([
        ("all", ListTab::new()
            .label("All projects")),
        ("active", ListTab::new()
            .list("active")),
        ("archived", ListTab::new()
            .filter(Project::status.eq("archived"))),
    ])
```

Without `list()`, a tab uses the default list. You may combine both methods to narrow a named list. Calling `filter()` again replaces the tab's previous condition.

Records and counts respect resource access and tenant restrictions. Opening a row checks that it still belongs to the active tab.

Filament uses the tab keys in the URL, so you can link directly to `/admin/projects?tab=active`. Unknown tab keys return a 404 response. Switching tabs returns to the first page and keeps compatible searches, filters and sorting.

<DynamicSetting language="rust" methods="filter()" expressions="none" />

### Customizing a tab's label and icon

Filament generates the label from the key. Use `label()` to change it and `icon()` to display an icon before the label, or `icon_position()` to move it after the label:

```rust
use filament::resources::pages::ListTab;
use filament::{Heroicon, IconPosition};

ListTab::new()
    .label("Current projects")
    .list("active")
    .icon(Heroicon::OutlinedFolder)
    .icon_position(IconPosition::After)
    .extra_attributes([("data-testid", "active-projects")])
```

<DynamicSetting language="rust" methods="label() icon() icon_position()" expressions="server" />

Use `extra_attributes()` to add HTML attributes to the tab button.

<DynamicSetting language="rust" methods="extra_attributes()" expressions="none" />

### Adding a count badge to a tab

Call `badge()` to count the records in a tab before applying table searches and filters. Filament loads the count separately from the table and displays zero for an empty tab.

```rust
use filament::resources::pages::ListTab;

ListTab::new()
    .list("active")
    .badge()
```

Each badge runs a count query, even with simple or cursor pagination. Use `badge_when()` to count records conditionally, or omit `badge()` to skip the count.

<DynamicSetting language="rust" methods="badge_when()" expressions="server" />

When the table uses [`realtime(true)`](../tables/overview#refreshing-live-lists) or [`poll()`](../schemas/polling), the counts refresh for each viewer.

### Setting the default active tab

Filament selects the first tab when the URL doesn't specify one. Use `default_active_tab()` to select another:

```rust
use filament::resources::pages::{ListRecords, ListTab};

ListRecords::route("/")
    .tabs([
        ("all", ListTab::new()),
        ("active", ListTab::new()
            .list("active")),
    ])
    .default_active_tab("active")
```

Call `without_default_active_tab()` to restore the first tab as the default.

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

To customize the content, pass a schema to `content()`. Call `get_table()` on the list page after configuring its tabs to place the table and tabs together in the schema:

```rust
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, ListTab};
use filament::schemas::Text;

use crate::models::{Project, User};

fn with_list(projects: Resource<Project, User>) -> Resource<Project, User> {
    let list = ListRecords::route("/")
        .tabs([
            ("all", ListTab::new()),
            ("active", ListTab::new()
                .filter(Project::active.eq(true))),
        ]);
    let table = list.get_table(&projects);
    let list = list.content((
        Text::new("Projects assigned to your team."),
        table,
    ));

    projects.pages([("index", list)])
}
```

For pages registered with `pages_from_extension()`, use `get_table_from_extension()` instead.

## Showing stats for the listed records

Use `context.page_table_query()` in a [stat](../schemas/stats) on the list page to read the records its table lists. The query covers every matching record, not just the current page, with the table's active tab, filters, searches, and resource access and tenant restrictions. It isn't sorted:

```rust
use filament::Context;
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::schemas::{Breakpoint, Grid, Stat};
use laravel::model::model;

use crate::models::User;

#[model]
struct Order {
    id: u64,
    status: String,
    total_price: i64,
}

fn with_list(orders: Resource<Order, User>) -> Resource<Order, User> {
    let list = ListRecords::route("/");
    let table = list.get_table(&orders);
    let list = list.content((
        Grid::new()
            .columns([(Breakpoint::Md, 3)])
            .schema([
                Stat::new("Orders", |context: Context| async move {
                    context.page_table_query::<Order>().await?.count().await
                }),
                Stat::new("Open orders", |context: Context| async move {
                    context.page_table_query::<Order>().await?
                        .filter(Order::status.is_in(["new", "processing"]))
                        .count()
                        .await
                }),
                Stat::new("Average order value", |context: Context| async move {
                    context.page_table_query::<Order>().await?
                        .avg(Order::total_price)
                        .await
                })
                    .money("USD"),
            ]),
        table,
    ));

    orders.pages([("index", list)])
}
```

The query doesn't check each record's `view()` policy.

Read the page table in a stat's value, description or chart, not in schema callbacks, `visible()` or `hidden()`. A stat with a dynamic value takes its key from a fixed label; otherwise, give it its own `key()`. Hide the stats whenever you hide the table, since reading a hidden table fails with a 404.

### Reading one of several tables

When the page has several tables, use `context.page_table_query_for()` with the key of the one to read:

```rust
use filament::Context;
use filament::schemas::Stat;

use crate::models::Order;

Stat::new("Open orders", |context: Context| async move {
    context.page_table_query_for::<Order>("orders").await?.count().await
})
```

## Generating URLs to resource pages

Give each page a name in `pages()`. For example, a [record page](custom-pages#using-a-resource-record) takes a record key in its path:

```rust
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, RecordPage};

use crate::models::{Project, User};

fn with_pages(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.pages([
        ("index", ListRecords::route("/")),
        ("history", RecordPage::route("/{record}/history")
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

`build()` returns an error if the resource doesn't offer the page. Generating a URL doesn't grant access.

Passing a model uses its route key. If a plain `Page` calls `find()` with the route parameter instead, pass the primary key when they differ.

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
