---
title: Overview
---

## Introduction

A `Table` displays a [resource list](../resources/overview) or [records you supply](#supplying-your-own-records). Add it to a page's schema where you want it to appear.

Use `table()` on the resource to define its columns and list defaults. This example uses the `Project` model and signed-in `User` from the [resources guide](../resources/overview#defining-a-resource):

```rust
use filament::resources::filters::SelectFilter;
use filament::resources::{RecordList, Resource};
use filament::tables::{Table, TextColumn};

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .table(Table::new()
            .columns((
                TextColumn::new(Project::name)
                    .sortable(true),
                TextColumn::new(Project::status),
            ))
            .filters([SelectFilter::new(Project::status)
                .options([("open", "Open"), ("closed", "Closed")])
                .into()])
            .default_sort(Project::name)
            .paginated([10, 25]))
        .lists([("active", RecordList::new()
            .filter(Project::active.eq(true))
            .default_pagination_page_option(25))])
}
```

This example lets every caller read all projects. [Restrict the resource](../resources/overview#restricting-records) to the records the caller may see.

## Displaying a resource table

Register the resource and the page on the same panel. Pass the model and caller types to `resource()` and use `list()` to select a named list instead of the default:

```rust
use filament::resources::Resource;
use filament::tables::Table;
use filament::{Page, Panel};
use laravel::auth::Authenticate;

use crate::models::{Project, User};

fn panel(projects: Resource<Project, User>) -> Panel {
    Panel::new("admin")
        .middleware(Authenticate)
        .resources([projects])
        .pages([Page::new("projects")
            .content([Table::new()
                .resource::<Project, User>("projects")
                .list("active")])])
}
```

If middleware provides a [verified membership](../resources/overview#reading-records-with-a-verified-membership), use `resource_from_extension::<Project, Membership>("projects")` instead. Filament reads the signed-in user or membership again on each request.

The table's key defaults to the resource slug, or `table` for a standalone table. Use `key("recent")` to distinguish tables on the same page.

Use the schema's [visibility settings](../schemas/overview#hiding-components) and [column spans](../schemas/layouts#grid-column-spans) on the mounted table. Set `id()` and `extra_attributes()` to customize its outer element.

### Inferring resource attributes and lists

`TextColumn::new("name")` and `TextColumn::new(Project::name)` display the same attribute. Unless you declare [attributes](../resources/overview#restricting-attributes), the resource's bound columns supply the readable attributes for both `find()` and `paginate()`.

The bound column names also supply the list's default `only()` selection. Calling `columns()` on the page replaces the displayed columns without declaring new resource attributes. Filament omits bound columns outside the list's readable selection.

### Filtering and sorting records

`Filter` displays a text input and `SelectFilter` displays a select. The controls keep their state separate from a surrounding form. Configure [filters, sorting](../resources/overview#filtering-and-sorting-a-list) and [page sizes](../resources/overview#setting-the-page-size) on the resource, not the page.

Users can open **Filters** and choose **Apply filters** to update the table. They can remove an applied filter from the toolbar or choose **Reset** to clear all filters.

With inferred attributes, `sortable(true)` allows sorting by a bound column. With explicit attributes, the attribute must allow sorting. Use `sortable(false)` on a column to disable sorting in the table without changing that attribute's permissions for other readers.

## Customizing headings

Use `label()` to change a column heading and `empty_state_heading()` to replace “No records”:

```rust
use filament::tables::{Table, TextColumn};

fn projects<A>() -> Table<A> {
    Table::new()
        .columns([TextColumn::new("name")
            .label("Project")])
        .empty_state_heading("No projects found")
}
```

<DynamicSetting language="rust" methods="label() empty_state_heading()" expressions="server" />

## Customizing the empty state

Use `empty_state()` to customize the [empty state](../schemas/empty-states) shown when the table has no records. The callback receives `Context` and the table's default `EmptyState`, including the heading set by `empty_state_heading()`:

```rust
use filament::schemas::EmptyState;
use filament::tables::Table;

use crate::models::{Project, User};

Table::new()
    .resource::<Project, User>("projects")
    .empty_state(|_, empty_state: EmptyState| async move {
        Ok(empty_state
            .heading("No matching projects")
            .description("Try changing the filters."))
    })
```

To replace the empty state, return another schema component from the callback or pass it directly:

```rust
use filament::schemas::Text;
use filament::tables::Table;

use crate::models::{Project, User};

Table::new()
    .resource::<Project, User>("projects")
    .empty_state(Text::new("No matching projects."))
```

If the table is inside a form, use an action with a modal form to collect input. The empty state can't contain a nested form or fields bound to the surrounding form.

Use `without_empty_state()` to remove a customization and restore the resource or table default.

## Formatting a column

Use `format_state_using()` to change the displayed value without changing the underlying attribute, sort order or filters:

```rust
use filament::tables::TextColumn;
use serde_json::json;

fn status() -> TextColumn {
    TextColumn::new("status")
        .format_state_using(|_, state| async move {
            Ok(if state == "open" { json!("In progress") } else { state })
        })
}
```

## Calculating column state

Use `state()` to replace the binding with a fixed value or a callback on the projected record. Return a string, number, boolean or `null`:

```rust
use filament::Context;
use filament::resources::Record;
use filament::tables::TextColumn;
use serde_json::json;

fn reference() -> TextColumn {
    TextColumn::new("reference")
        .state(|_: Context, record: Record<String>| async move {
            Ok(json!(format!("Project {}", record.key)))
        })
}
```

A calculated column doesn't declare an attribute. To read an additional attribute in a callback, include it in both the resource's `attributes()` and the list's `only()`.

Callbacks receive the original integers. Filament sends integers outside JavaScript's safe range to the renderer as decimal strings.

## Opening records

Use `record_url()` to make the rows clickable. Filament reloads the selected page and checks resource record access before passing the projected row to the callback:

```rust
use filament::tables::Table;

fn link_projects<A>(table: Table<A>) -> Table<A> {
    table.record_url(|_, record| async move {
        Ok(format!("/projects/{}", record.key))
    })
}
```

The key is a string, including for numeric model keys. Validate untrusted destinations and authorize the destination independently.

## Supplying your own records

`records()` works without the `database` feature. Return a `Vec<Record<String>>` with unique, stable, nonempty keys. Filament calls the provider again when opening a record:

```rust
use filament::resources::Record;
use filament::tables::{Table, TextColumn};

Table::new()
    .key("recent")
    .columns([TextColumn::new("name")])
    .records(|_, _| async {
        Ok(vec![Record {
            key: "p7".to_owned(),
            attributes: [("name".to_owned(), "Oak".into())].into_iter().collect(),
        }])
    })
```

The callback receives `Context` and `filament::tables::ListOptions`. Restrict the records to the current caller on every request and apply `filters`, `sort` and `direction` before paginating.

With `paginated([10, 25])`, use `page` and `per_page` to load the requested page. Return `laravel::pagination::Paginator::new(rows, total, options.per_page, options.page)` with the count of all matching records.

## Creating a custom column

Use `Column::custom()` with the type of your [React renderer](../../../ui/docs/11-custom-columns.md). `column_builders!` gives your column the same setters as `TextColumn`:

```rust
use filament::resources::AttributeName;
use filament::tables::Column;

struct StatusColumn<A> {
    column: Column<A>,
}

impl<A> StatusColumn<A> {
    fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            column: Column::custom(name, "status-column"),
        }
    }
}

filament::column_builders!(StatusColumn);
```

Replace `TextColumn::new(Project::status)` with `StatusColumn::new(Project::status)`. The renderer receives the cell's `state`. Use `Column::props()` with an asynchronous callback receiving `Context` and the formatted state to supply additional props as a JSON object.
