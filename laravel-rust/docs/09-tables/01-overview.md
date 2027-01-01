---
title: Overview
---

## Introduction

A `Table` displays a [resource list](../resources/overview), [records from a query](#displaying-records-from-a-query) or [records you supply](#supplying-your-own-records). Add it to a page's schema where you want it to appear.

To share a provider with the API or browser views, [build a resource from a data source](../resources/data-sources#using-a-source-as-a-resource). Configure the supported searches, filters, sorts and pagination on the source before adding the table's columns.

Use [`record_actions()`](actions) to add actions to each row, such as editing a project in a modal.

When the table or its surrounding layout refreshes, Filament keeps the current position, page size, searches, sort, applied filters and unfinished filter edits. If the current page disappears, Filament loads the last remaining page with counted pagination or the first page with simple or cursor pagination. If the server rejects the table settings, Filament restores the initial settings.

Use `table()` on the resource to configure its columns and list defaults. The callback receives a table without columns. This example uses the `Project` model and signed-in `User` from the [resources guide](../resources/overview#defining-a-resource), with an additional `active: bool` field on `Project`:

```rust
use filament::resources::filters::SelectFilter;
use filament::resources::{RecordList, Resource};
use filament::tables::{Table, TextColumn};

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .table(|table: Table<User>| table
            .columns((
                TextColumn::new(Project::name)
                    .searchable(true)
                    .sortable(true),
                TextColumn::new(Project::status),
            ))
            .filters([SelectFilter::new(Project::status)
                .options([("open", "Open"), ("closed", "Closed")])])
            .default_sort(Project::name)
            .paginated([10, 25]))
        .lists([("active", RecordList::new()
            .filter(Project::active.eq(true))
            .default_pagination_page_option(25))])
}
```

This example lets every caller read all projects. [Restrict the resource](../resources/overview#restricting-records) to the records the caller may see.

Use a [text column](text-column) to format values, an [icon column](icon-column) to show a status or boolean as an icon, a [color column](color-column) to show color swatches, and an [image column](image-column) to show avatars and thumbnails. To let users change values directly in the table, use a [checkbox column](checkbox-column) for a boolean or a [select column](select-column) to choose from options.

## Displaying a resource table

To display the table on its own [list page](../resources/listing-records), configure `pages()` on the resource before registering it on the panel.

To place the table on another [page](../panels/pages), add `get_table()` to its content. To display a [named list](../resources/overview#defining-named-lists), use `get_table_for_list()`:

```rust
use filament::resources::Resource;
use filament::{Page, Panel};

use crate::models::{Project, User};

fn panel(projects: Resource<Project, User>) -> Panel<User> {
    let overview = Page::new("overview")
        .content([projects.get_table_for_list("active")]);

    Panel::new("admin")
        .login::<User>()
        .resources([projects])
        .pages([overview])
}
```

The resource fills the table's `query()` with the list's records from the resource registered on the current panel, so that panel's restrictions and tenancy apply. If the panel has no resource with the same slug, model and caller types, the read fails.

If middleware provides a [verified membership](../resources/overview#reading-records-with-a-verified-membership), use `get_table_from_extension()` or `get_table_for_list_from_extension()` instead. Filament reads the signed-in user or membership again on each request. These extension-backed tables support [custom actions](actions), but not inline actions for the resource's model, such as `EditAction::<Project>::new()`.

Naming a list doesn't add a page or tab. The default list's table uses the resource slug as its key, and a named list's table adds a colon and the list name, such as `projects:active`. Use `key("active-projects")` to set another key, such as to show the same list twice on one page.

Use `projects.get_table().lazy_loaded(true)` to [defer loading records](../schemas/overview#lazy-loading-a-read-only-component) until the table enters the viewport.

The returned table is an ordinary table, so a page may change any of its settings. Replacing its `query()` replaces the resource's records.

Use the schema's [visibility settings](../schemas/overview#hiding-components) and [column spans](../schemas/layouts#grid-column-spans) on the mounted table. Set `id()` and `extra_attributes()` to customize its outer element.

### Inferring resource attributes and lists

`TextColumn::new("name")` and `TextColumn::new(Project::name)` display the same attribute. Unless you declare [attributes](../resources/overview#restricting-attributes), the resource's bound columns supply the readable attributes for both `find()` and `paginate()`. An explicit declaration, even an empty list or a callback, replaces that inference.

The [resource API and OpenAPI document](../resources/api#updating-existing-resources) don't use table settings. Declare attributes on the resource to publish reads.

The bound column names also supply the list's default `only()` selection. If you declare `budget` for individual lookups but leave it out of the table, add it to `only()` to include it in a list.

### Displaying data from relationships

Declare the direct relationships the resource may read with `relationships()`. Use dot notation to display a single value from a `BelongsTo` or `HasOne` relationship, or a list of values from a `HasMany` or `BelongsToMany` relationship:

```rust
use filament::resources::Resource;
use filament::tables::TextColumn;

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .relationships((Project::organization, Project::tasks))
        .table(|table| table
            .columns([
                TextColumn::new(Project::name),
                TextColumn::new("organization.slug"),
                TextColumn::new("tasks.title"),
                TextColumn::new("tasks_count")
                    .counts(Project::tasks),
            ]))
}
```

A list holds one value per related record, including blank ones, so a [`state()` callback](#loading-attributes-for-a-calculation) can pair fields of the same record. `TextColumn` leaves blank items out.

Restrict each relationship to records the caller may read. Filament applies the panel's tenant scope for each related model, not the policies of another resource.

Only direct relationships are supported. For tenant-scoped related models, use a direct relationship without `of_many`, `latest_of_many` or `oldest_of_many`, since Laravel picks the record before applying the tenant filter.

You may pass a callback receiving the caller to `relationships()` or clear the selection with `without_relationships()`.

On a [query table](#displaying-records-from-a-query), declare the relationships on the table instead:

```rust
use filament::tables::{Table, TextColumn};
use crate::models::Project;

Table::new()
    .query(Project::query())
    .relationships((Project::organization, Project::tasks))
    .columns([
        TextColumn::new("organization.slug"),
        TextColumn::new("tasks.title"),
        TextColumn::new("tasks_count")
            .counts(Project::tasks),
    ])
```

On a resource table, only the resource's `relationships()` applies. Undeclared relationships leave their columns blank. If you set `attributes()` explicitly, include `organization.slug`, `tasks.title` and `tasks_count` in the allowed attributes.

To display related fields, the relationship and its fields must serialize under their original names. `find()` and `paginate()` omit related columns and aggregates.

The HTTP API ignores dotted names and reads `tasks_count` from the model independently of the table. If it's only a table aggregate, exclude it from lists and lookups with the [API's `only()`](../resources/api#choosing-attributes-and-lists).

Use `.api(Api::new().only([Project::name]))` to limit both record and list reads. To choose different fields for each, use `Api::record_only()` for lookups and `RecordList::only()` on each published list.

#### Querying relationships without per-record Serde checks

By default, Filament loads related records on the page to check Serde visibility, even for a count. Searching or sorting checks the entire query in batches and rejects the request if Serde hides the relationship or requested field on any record.

Use `queryable_relationships()` to skip those checks for searches, sorts and aggregates. Only include relationships whose fields the caller may query even when Serde hides them:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .relationships((Project::organization, Project::tasks))
        .queryable_relationships([Project::tasks])
}
```

Filament still applies `relationships()`, tenant scopes and attribute permissions. Displaying `tasks.title` still respects Serde.

You may pass a callback receiving the caller to `queryable_relationships()`. Use `without_queryable_relationships()` to restore all Serde checks.

#### Counting relationships

`counts(Project::tasks)` counts tasks. To count only open tasks, add filters with `counts_where()`:

```rust
use filament::tables::TextColumn;

use crate::models::{Project, Task};

fn open_tasks<A>() -> TextColumn<A> {
    TextColumn::new("open_tasks_count")
        .counts_where(Project::tasks, |_context, query| query.filter(Task::open.eq(true)))
}
```

`exists_where()`, `sum_where()`, `avg_where()`, `min_where()` and `max_where()` also take the callback last. Its conditions apply in addition to the relationship's own filters and the tenant scope.

#### Determining relationship existence

Use `exists(Project::tasks)` to check whether the project has any tasks.

#### Aggregating relationships

`sum()`, `avg()`, `min()` and `max()` take a field name or a typed column on the related model. To display the total hours logged on a project's tasks:

```rust
use filament::tables::TextColumn;

use crate::models::{Project, Task};

fn total_hours<A>() -> TextColumn<A> {
    TextColumn::new("tasks_sum_hours")
        .sum(Project::tasks, Task::hours)
}
```

You may use `sum(Project::tasks, "hours")` to select the same field by name.

Each column displays one aggregate. The last aggregate replaces the previous one. Use `without_aggregate()` to restore the column's ordinary binding.

You can grant access to a total without declaring the underlying field. If you do declare `tasks.hours`, denying access to it or setting an `authorize_view()` callback also excludes its summaries from table values, exports, sorting and searching.

### Filtering and sorting records

Use [`Filter`](filters) for a checkbox, toggle or custom filter form, or the [query builder](query-builder) to let users combine rules. A [`SelectFilter`](select-filters) displays a select and `TextFilter` displays a text input. The controls keep their state separate from a surrounding form.

The resource's table settings also define its [filters, sorting](../resources/overview#filtering-and-sorting-a-list) and [page sizes](../resources/overview#setting-the-page-size) for `paginate()`. Changing them on a page's table affects only that table.

By default, users open **Filters** and choose **Apply filters** to update the table. You may [change the layout](filters#positioning-filters) or [apply changes immediately](filters#applying-filters-as-users-edit).

`sortable(true)` makes the column sortable in the table. Use `sortable(false)` on the column to hide sorting in the table.

### Sorting by related values

Use `sortable(true)` to order records by a related value or an aggregate:

```rust
use filament::tables::{Table, TextColumn};

use crate::models::Project;

Table::new()
    .columns([
        TextColumn::new("organization.name")
            .sortable(true),
        TextColumn::new("tasks_count")
            .counts(Project::tasks)
            .sortable(true),
    ])
    .default_sort("tasks_count")
```

For a list such as `tasks.title`, Filament sorts by the lowest readable value in both directions. Related sorts apply only to tables and their exports, not to `paginate()` or the HTTP API. Use counted or simple pagination.

Any `authorize_view()` callback on the related attribute disables built-in sorting and searching for it, even if the callback doesn't inspect the record.

Searching and sorting, including a default sort, apply [Serde checks](#querying-relationships-without-per-record-serde-checks) to the entire query by default.

### Customizing how a column sorts

Pass an array to `sortable()` to sort by several model fields in order:

```rust
use filament::tables::TextColumn;

use crate::models::{Project, User};

TextColumn::<User>::new(Project::status)
    .sortable([Project::status, Project::name])
```

You may also pass field names such as `["status", "name"]`. To mix names and typed columns or use columns of different types, pass a tuple such as `(Project::status, "budget")`.

Use `sortable_query()` to customize the order of records matching the searches and filters. To make it conditional, call `sortable()` with a condition first:

```rust
use filament::tables::TextColumn;
use laravel::db::Builder;

use crate::models::{Project, User};

TextColumn::<User>::new(Project::status)
    .sortable(|user: &User| user.editor)
    .sortable_query(|_, query: Builder<Project>, direction| {
        query
            .order_by(Project::status.expr().order(direction))
            .order_by(Project::name)
    })
```

Calling `sortable()` again replaces the previous fields or query.

To reuse an ordering, define a [named sort](../resources/overview#defining-a-named-sort) with `sort_query()` on the resource list or the table. A matching column uses it unless you give the column its own sort fields or query. If no column matches, users can choose it from **Sort by**.

Use `.default_sort("status_then_name").default_sort_direction(Direction::Desc)` on the table to apply that ordering until the user selects another sort.

With cursor pagination, you may map a column to one stored model field, such as `sortable([Project::name])`. For multiple fields, custom queries or named sorts, use counted or simple pagination instead.

### Using simple pagination

By default, Filament counts the matching records and displays numbered pages. Use `PaginationMode::Simple` to skip the count and show **Previous** and **Next** instead:

```rust
use filament::tables::{PaginationMode, Table};

fn simple_table<A>(table: Table<A>) -> Table<A> {
    table.pagination_mode(PaginationMode::Simple)
}
```

### Using cursor pagination

Simple pagination still skips the records on earlier pages. To start at the last record you saw, use `PaginationMode::Cursor` and index the sort column and primary key together:

```rust
use filament::tables::{PaginationMode, Table};

fn cursor_table<A>(table: Table<A>) -> Table<A> {
    table.pagination_mode(PaginationMode::Cursor)
}
```

<DynamicSetting language="rust" methods="pagination_mode()" expressions="none" />

Pass `PaginationMode::Default` to `pagination_mode()` to count records or use `without_pagination_mode()` to clear the current setting and restore the [inherited mode](../resources/overview#choosing-a-pagination-mode).

## Reordering records

Use `reorderable()` to let signed-in users drag records into order. Pass an integer field name or model column to store the position. To display that order outside reordering mode, use `default_sort()`:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([TextColumn::new("sort"), TextColumn::new("name")])
    .reorderable("sort")
    .default_sort("sort")
```

Choose **Reorder records** to start. Drag a handle or click it to move a record up or down. With a handle focused, press Space to pick up the record, use the arrow keys to move it, then press Space to drop it or Escape to cancel.

Each move saves immediately. **Finish reordering records** restores the previous sort and grouping.

Filament numbers the full list from 1. Use `reorderable_direction(Direction::Desc)` to put the highest position first, or `without_reordering()` to remove reordering. Like `default_sort()`, the field and direction can be callbacks that receive `&A`.

### Authorizing reordering

Use `authorize_reorder_using()` on the resource to check a policy method. You can also set a condition with `reorderable_condition()` or restrict access with `authorize_reorder()` on the table:

```rust
use filament::resources::Resource;
use filament::tables::TextColumn;
use laravel::model::model;

use crate::models::User;

#[model]
struct Task {
    id: u64,
    name: String,
    position: i64,
}

fn tasks() -> Resource<Task, User> {
    Resource::new(Task::query)
        .authorize_reorder_using(|user: &User| user.is_admin)
        .table(|table| table
            .columns([TextColumn::new(Task::position), TextColumn::new(Task::name)])
            .reorderable(Task::position)
            .default_sort(Task::position))
}
```

<DynamicSetting language="rust" methods="reorderable_condition() authorize_reorder()" expressions="none" />

Use `reorderable_condition(true)` to remove the condition without changing the authorization checks.

Filament reloads the records in the current scope before saving. It rejects the entire move if the order has changed or a resource's view or edit policy denies any record in it. For a standalone `query()`, restrict the query to records the user may change.

### Enabling pagination while reordering

By default, reordering shows all matching records. Use `paginated_while_reordering(true)` to restrict moves to the current page. Cursor pagination switches to simple pagination while reordering:

```rust
use filament::tables::Table;

Table::new()
    .reorderable("sort")
    .paginated_while_reordering(true)
```

<DynamicSetting language="rust" methods="paginated_while_reordering()" expressions="none" />

Filters, searches and tabs stay active. When reordering a subset, Filament reuses its positions and leaves other records alone. For example, dragging a record from position 12 to the top of a filtered list with positions 4, 8 and 12 leaves position 6 unchanged. Give each record a distinct integer position.

### Customizing the reorder trigger action

Use `reorder_records_trigger_action()` to customize the button that starts and finishes reordering:

```rust
use filament::tables::Table;

Table::new()
    .reorderable("sort")
    .reorder_records_trigger_action(|_context, action, is_reordering| action
        .button()
        .label(if is_reordering { "Done" } else { "Prioritize" }))
```

Use `without_reorder_records_trigger_action()` to restore the default button.

### Customizing how the order is saved

To replace the default update, register a [shared action without a record](../actions/overview#registering-an-action-without-a-record). This example uses your application's `async fn save_priorities(user: &User, input: ProjectOrder) -> laravel::Result<()>`:

```rust
use std::sync::Arc;

use filament::actions::Action;
use filament::resources::Resource;
use filament::tables::TextColumn;
use filament::{Page, Panel};

use crate::models::{Project, User, save_priorities};

fn panel() -> laravel::Result<Panel<User>> {
    let prioritize = Action::new("prioritize")
        .handler(save_priorities);
    let projects = Arc::new(Resource::<_, User>::new(Project::query)
        .actions([&prioritize]));
    let table = projects
        .get_table()
        .columns([TextColumn::new(Project::name)])
        .reorderable("sort")
        .reorder_records_using(prioritize.for_user(&projects)?);

    Ok(Panel::new("admin")
        .login::<User>()
        .resources([projects])
        .pages([Page::new("priorities").content([table])]))
}
```

Derive `Deserialize` on `ProjectOrder`. It receives the displayed keys in `order: Vec<String>` and their new integer positions at the same indexes in `positions: Vec<i64>`. You can call the same action outside the table with `prioritize.run(&projects, user, input).await?`. Authorize and validate the input in the handler for callers outside the table.

Use `before_reordering()` and `after_reordering()` to run code around either save. Both async callbacks receive `Context` and the new list of keys as `Vec<String>` and return `laravel::Result<()>`. For model queries, an error in either hook rolls back the transaction.

Remove either hook with `without_before_reordering()` or `without_after_reordering()`. Use `without_reorder_records_using()` to restore the default model update without removing the hooks.

With [custom records](#supplying-your-own-records), supply a save action and restrict the records to those the user can change. When `options.is_reordering` is `true`, return records in the requested order, including their positions for partial lists.

When `options.is_paginated` is `true`, return a paginator using `options.page` and `options.per_page` from your `records()` callback. Otherwise, return all matches.

## Arranging columns

Use a [responsive layout](layout) to stack values on mobile, arrange columns side by side or collapse extra details.

## Searching records

Use `searchable(true)` on a column to include it in the table search. Use `searchable_is_individual(true)` to add a search field below its heading and `searchable_is_global(false)` to search that column only from its own field:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("number")
            .searchable(true)
            .searchable_is_individual(true),
        TextColumn::new("city")
            .searchable(true),
        TextColumn::new("status")
            .searchable(true)
            .searchable_is_individual(true)
            .searchable_is_global(false),
    ])
```

<DynamicSetting language="rust" methods="searchable()" expressions="none" />

Each search must match, along with any filters. Changing a search returns to the first page in the current order. The table keeps searches when it refreshes. Users can remove each search separately in the toolbar.

Configure [API searches](../resources/api#searching-and-sorting-by-attribute) separately. To prevent searches from revealing a hidden value, [deny access to its attribute](../resources/attributes#restricting-access-to-an-attribute) without a record too.

### Searching related values

Use `searchable(true)` on a [related column](#displaying-data-from-relationships) to match any readable value in a list or the result of an aggregate:

```rust
use filament::tables::{Table, TextColumn};

use crate::models::Project;

Table::new()
    .columns([
        TextColumn::new("tasks.title")
            .searchable(true),
        TextColumn::new("tasks_count")
            .counts(Project::tasks)
            .searchable_is_individual(true)
            .searchable_is_global(false),
    ])
```

Scope the relationship to records the caller may search. The same [authorization restrictions as for sorting](#sorting-by-related-values) apply.

On `organization.name`, `searchable("email")` and `sortable(["email"])` refer to `organization.email`. You can also pass the related model's typed column. Allow both paths in `attributes()` and `only()` if you use them. An explicit search path such as `tasks.title` and the table's own `searchable()` fields start at the resource model.

### Searching other database columns

Pass a column name, typed model column or list to the column's `searchable()` method to search different values from the one displayed. Pass a list to the table's `searchable()` method to include additional columns without displaying them:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("name")
            .searchable(["first_name", "last_name"]),
    ])
    .searchable(["email"])
```

Use `searchable(false)` on the table to disable the general search while keeping individual searches. Calling `searchable()` again on a column replaces its search targets, query and individual and global flags.

### Searching for a phrase

Each word must match at least one of the searchable values. Users may quote a phrase, such as `"New York"`. `%` and `_` match literally. Each field accepts up to 1,000 characters. With more than 50 words, Filament matches the entire search as one phrase.

Use `split_search_terms(false)` to always match the whole phrase. Individual searches inherit this setting unless you use `split_individual_search_terms()` on the column:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("name")
            .searchable(true)
            .searchable_is_individual(true)
            .split_individual_search_terms(true),
    ])
    .split_search_terms(false)
```

Use `without_split_individual_search_terms()` to restore the table's setting.

<DynamicSetting language="rust" methods="split_search_terms() split_individual_search_terms()" expressions="none" />

### Customizing the search query

Use `searchable_query()` to match each word differently for one column. On the table, `searchable_query()` adds another way to match each word alongside the searchable fields:

```rust
use filament::tables::{Table, TextColumn};
use laravel::db::Builder;

use crate::models::Project;

Table::new()
    .columns([
        TextColumn::new(Project::name)
            .searchable_query(|_, query: Builder<Project>, search| query.filter(Project::name.eq(search))),
    ])
    .searchable_query(|_, query: Builder<Project>, search| query.filter(Project::status.eq(search)))
```

Return the query unchanged to skip that alternative for a word.

To replace the entire general search, use `search_using()`. It receives the unsplit search, leaving individual searches and filters in place:

```rust
use filament::tables::Table;
use laravel::db::Builder;

use crate::models::Project;

Table::new()
    .searchable(true)
    .search_using(|_, query: Builder<Project>, search| query.filter(Project::name.contains(search)))
```

Only search values the user may access in your custom query. Use `without_search_using()` to restore the built-in query.

### Customizing the search input

Use `search_placeholder()` to change the general search placeholder. `search_debounce()` changes the delay after typing from 500 milliseconds:

```rust
use std::time::Duration;

use filament::tables::Table;

Table::new()
    .search_placeholder("Search orders")
    .search_debounce(Duration::from_millis(750))
```

Use a whole number of milliseconds, including zero. Use `without_search_placeholder()` and `without_search_debounce()` to restore `Search` and 500 milliseconds.

Use `search_on_blur(true)` to wait until the user leaves a field instead. Pressing Enter searches immediately.

<DynamicSetting language="rust" methods="search_placeholder() search_debounce() search_on_blur()" expressions="none" />

## Refreshing live lists

[Observe the resource model](../schemas/realtime#observing-model-changes) and enable `realtime(true)` on each table that should refresh. This example assumes the resource defines `open` and `closed` lists filtered by status. When a project closes, both lists refresh their records and counts, even if the project was on another page or the closed list was empty:

```rust
use filament::resources::Resource;
use filament::tables::Table;

use crate::models::{Project, User};

fn project_lists(projects: &Resource<Project, User>) -> [Table<User>; 2] {
    [
        projects.get_table_for_list("open")
            .realtime(true),
        projects.get_table_for_list("closed")
            .realtime(true),
    ]
}
```

Filament rechecks access to the resource list on subscription and refresh. Subscribers can tell when the model changes within their tenant, even for records they can't see. Shared resources expose model-wide activity.

Automatic tenant routing requires a direct relationship to the tenant's primary key. Load the tenant key before transferring a record. Delete a freshly loaded model without changing its tenant key.

For [custom records](#supplying-your-own-records), include the tenant ID in the application-wide subject key. Use `subject_key("shipments.7")` if everyone with access to the page may know when tenant 7's shipments change.

Otherwise, check access in `subject_key()`. In either case, return only authorized records from `records()`:

```rust
use filament::Context;
use filament::resources::Record;
use filament::tables::{ListOptions, Table, TextColumn};
use laravel::OrAbort;

use crate::models::User;

fn shipments<Fut>(load_shipments: impl Fn(Context, ListOptions) -> Fut + Send + Sync + 'static) -> Table
where
    Fut: Future<Output = laravel::Result<Vec<Record<String>>>> + Send + 'static,
{
    Table::new()
        .key("shipments")
        .columns([TextColumn::new("status")])
        .records(load_shipments)
        .subject_key(|context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            if user.organization_id != 7 {
                return Err(laravel::abort(403));
            }

            Ok("shipments.7".to_owned())
        })
        .realtime(true)
}
```

Once the changes are available, call `realtime::broadcast_change_for_key("shipments.7").await` [with the same key](../schemas/realtime#refreshing-data-from-an-api). A separate count or summary can listen to the same key. For sources without change notifications, use [polling](../schemas/polling) instead.

Filament combines nearby changes and refreshes on reconnect. If the connection drops or a refresh fails temporarily, users see an [out-of-date notice](../schemas/realtime#recovering-missed-updates) and can choose **Try again** without losing the previous results. Filament removes the list if access is refused.

## Adding a heading and description

Use `heading()` to name the table and `description()` to add supporting text. The heading defaults to an `h2`. If the table sits inside a section with an `h2`, use `heading_level()` to make it an `h3`:

```rust
use filament::schemas::HeadingLevel;
use filament::tables::Table;

Table::new()
    .heading("Open tasks")
    .description("Tasks awaiting review.")
    .heading_level(HeadingLevel::H3)
```

<DynamicSetting language="rust" methods="heading() description() heading_level()" expressions="browser" />

Use `without_heading()` or `without_description()` to remove the corresponding setting.

You may also add [actions to the header or toolbar](actions#adding-actions-to-the-header).

## Replacing the header and footer

Use `header()` to replace everything above the records, or `footer()` to replace the pagination area below them. Each accepts a schema of ordinary components and table controls. Use `Toolbar` to arrange controls in a row:

```rust
use filament::actions::Action;
use filament::schemas::Text;
use filament::tables::{HeaderActions, Heading, Pagination, Search, Table, Toolbar};

Table::new()
    .heading("Open tasks")
    .searchable(["name"])
    .header_actions([Action::new("create")
        .url("/tasks/create")])
    .header([
        Toolbar::new((
            Heading::new(),
            HeaderActions::new(),
        ))
            .align_between(),
        Toolbar::new([Search::new()]),
    ])
    .footer((
        Text::new("Only open tasks are listed."),
        Pagination::new(),
    ))
```

<DynamicSetting language="rust" methods="header() footer()" expressions="none" />

If the table is inside a form, use an action with a modal form to collect input. The header and footer can't contain a nested form or fields bound to the surrounding form.

`Heading` includes the description. You may also place `ToolbarActions`, `SelectionIndicator`, `ReorderRecordsTrigger`, `ReorderingIndicator`, `Grouping`, `Sorting`, [`Filters`](filters#displaying-filters-in-multiple-places), `FilterIndicators` and `ColumnManager` from `filament::tables`. Each control appears only when the table can use it. Pass `filament::Schema::default()` to hide an area or call `without_header()` or `without_footer()` to restore its default layout.

## Customizing headings

Filament generates each column heading from its name. For example, `tasks_count` becomes “Tasks count” and `owner.name` uses the relationship name, “Owner”.

Use `label()` to change a column heading and `empty_state_heading()` to replace the empty state's heading. It defaults to “No records”, or “No” followed by the resource's plural model label, such as “No projects”:

```rust
use filament::tables::{Table, TextColumn};

fn projects() -> Table {
    Table::new()
        .columns([TextColumn::new("name")
            .label("Project")])
        .empty_state_heading("No projects found")
}
```

<DynamicSetting language="rust" methods="label() empty_state_heading()" expressions="server" />

## Adding a header tooltip

Use `header_tooltip()` to explain a column heading on hover and keyboard focus:

```rust
use filament::tables::TextColumn;

fn risk<A>() -> TextColumn<A> {
    TextColumn::new("risk")
        .header_tooltip("From 0 (safe) to 100 (likely to default)")
}
```

<DynamicSetting language="rust" methods="header_tooltip()" expressions="server" />

## Aligning column content

### Horizontally aligning column content

Use `align_start()`, `align_center()` or `align_end()` to align a column's heading and cells. Start and end follow the reading direction, so `align_end()` aligns right in English and left in Arabic:

```rust
use filament::tables::TextColumn;

fn total<A>() -> TextColumn<A> {
    TextColumn::new("total")
        .money("EUR")
        .align_end()
}
```

You may also pass an `Alignment` to `alignment()`. `align_left()`, `align_right()`, `align_justify()` and `align_between()` are available too. The shortcuts take no argument, so use `alignment()` for a callback or expression:

```rust
use filament::Alignment;
use filament::tables::TextColumn;

fn total<A>() -> TextColumn<A> {
    TextColumn::new("total")
        .alignment(Alignment::End)
}
```

<DynamicSetting language="rust" methods="alignment()" expressions="server" />

The alignment applies to the whole column, so a callback receives the table's context but not a record.

### Vertically aligning column content

Cells are vertically centered by default. Use `vertically_align_start()` or `vertically_align_end()` to align them to the top or bottom of their row, or pass a `VerticalAlignment` to `vertical_alignment()`:

```rust
use filament::tables::TextColumn;

fn name<A>() -> TextColumn<A> {
    TextColumn::new("name")
        .vertically_align_start()
}
```

<DynamicSetting language="rust" methods="vertical_alignment()" expressions="server" />

## Allowing column headings to wrap

Headings stay on one line by default. Use `wrap_header(true)` to let a long heading wrap onto several lines:

```rust
use filament::tables::TextColumn;

fn risk<A>() -> TextColumn<A> {
    TextColumn::new("risk")
        .label("Default risk score")
        .wrap_header(true)
}
```

<DynamicSetting language="rust" methods="wrap_header()" expressions="server" />

## Controlling the width of columns

Columns take as much space as they need by default. Use `grow(true)` to let a column take the table's spare width:

```rust
use filament::tables::TextColumn;

fn notes<A>() -> TextColumn<A> {
    TextColumn::new("notes")
        .grow(true)
}
```

You may also set a column's width with any CSS length. An integer is in pixels:

```rust
use filament::tables::TextColumn;

fn status<A>() -> TextColumn<A> {
    TextColumn::new("status")
        .width("1%")
}
```

<DynamicSetting language="rust" methods="width()" expressions="server" />

<DynamicSetting language="rust" methods="grow()" expressions="none" />

A column with a width doesn't grow, and `width("")` removes the width. Like the alignment, `width()`, `grow()`, `wrap_header()` and `header_tooltip()` apply to the whole column here, so their callbacks receive no record.

## Grouping columns

Use a `ColumnGroup` to show several adjacent columns under one heading. Pass the group's heading to `new()` and its columns to `columns()`:

```rust
use filament::tables::{ColumnGroup, Table, TextColumn};

fn invoices() -> Table {
    Table::new()
        .columns((
            TextColumn::new("number"),
            ColumnGroup::new("Amounts")
                .columns([
                    TextColumn::new("subtotal")
                        .money("EUR"),
                    TextColumn::new("tax")
                        .money("EUR"),
                    TextColumn::new("total")
                        .money("EUR"),
                ]),
            TextColumn::new("status"),
        ))
}
```

When users hide some of a group's columns, the heading spans the rest, and it disappears when none are shown.

You may also align the group's heading and let it wrap:

```rust
use filament::tables::{ColumnGroup, TextColumn};

fn amounts<A>() -> ColumnGroup<A> {
    ColumnGroup::new("Amounts")
        .columns([
            TextColumn::new("subtotal"),
            TextColumn::new("total"),
        ])
        .align_center()
        .wrap_header(true)
}
```

<DynamicSetting language="rust" methods="label() alignment() wrap_header()" expressions="server" />

A [responsive layout](layout) and a table [stacked on mobile](layout#stacking-columns-on-mobile) have no headings there, so they list a group's columns without the group and ignore column alignment, widths, heading wrapping and header tooltips.

## Allowing users to manage columns

### Toggling column visibility

Use `toggleable(true)` to let users show or hide a column from the **Columns** menu. Columns with a blank label don't appear in the menu:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("status")
            .toggleable(true),
    ])
```

Hiding a column doesn't restrict access to its data. If users hide the column they're sorting by, they can still change or clear that sort.

#### Making toggleable columns hidden by default

To hide the column by default, call `toggled_hidden_by_default(true)` after `toggleable(true)`:

```rust
use filament::tables::{Table, TextColumn};

Table::new()
    .columns([
        TextColumn::new("created_at")
            .toggleable(true)
            .toggled_hidden_by_default(true),
    ])
```

<DynamicSetting language="rust" methods="toggleable() toggled_hidden_by_default()" expressions="server" />

### Reordering columns

Use `reorderable_columns(true)` to let users drag columns or move them with the up and down buttons. A [column group](#grouping-columns) moves as one, and its columns move only within it. Each column needs a label, including columns users can't hide:

```rust
use filament::tables::Table;

Table::new()
    .reorderable_columns(true)
```

<DynamicSetting language="rust" methods="reorderable_columns()" expressions="server" />

### Live column manager

By default, users confirm their changes with **Apply columns**. Use `defer_column_manager(false)` to apply each change immediately:

```rust
use filament::tables::Table;

Table::new()
    .reorderable_columns(true)
    .defer_column_manager(false)
```

**Reset** always restores the default visibility and order immediately. Use `column_manager(false)` to hide the menu or `auto_column_manager()` to let Filament show it automatically for toggleable or reorderable columns.

<DynamicSetting language="rust" methods="defer_column_manager() column_manager()" expressions="server" />

### Disabling column persistence in the user's session

Filament remembers each user's applied changes for that table in their session. To keep changes only for the current visit, use `persist_columns_in_session(false)`:

```rust
use filament::tables::Table;

Table::new()
    .reorderable_columns(true)
    .persist_columns_in_session(false)
```

<DynamicSetting language="rust" methods="persist_columns_in_session()" expressions="server" />

## Customizing the empty state

Use `empty_state()` to customize the [empty state](../schemas/empty-states) shown when the table has no records. The callback receives `Context` and the table's default `EmptyState`, including the heading set by `empty_state_heading()`:

```rust
use filament::resources::Resource;
use filament::schemas::EmptyState;
use filament::tables::Table;

use crate::models::{Project, User};

fn projects_table(projects: &Resource<Project, User>) -> Table<User> {
    projects
        .get_table()
        .empty_state(|_, empty_state: EmptyState| async move {
            Ok(empty_state
                .heading("No matching projects")
                .description("Try changing the filters."))
        })
}
```

To replace the empty state, return another schema component from the callback or pass it directly:

```rust
use filament::resources::Resource;
use filament::schemas::Text;
use filament::tables::Table;

use crate::models::{Project, User};

fn projects_table(projects: &Resource<Project, User>) -> Table<User> {
    projects
        .get_table()
        .empty_state(Text::new("No matching projects."))
}
```

If the table is inside a form, use an action with a modal form to collect input. The empty state can't contain a nested form or fields bound to the surrounding form.

Use `without_empty_state()` to remove a customization and restore the default.

## Formatting a column

A [text column](text-column) formats dates, numbers and money, shows badges, icons, descriptions and placeholders, limits long text and lets users copy values:

```rust
use filament::tables::TextColumn;

fn price<A>() -> TextColumn<A> {
    TextColumn::new("price")
        .money("EUR")
        .money_divide_by(100)
}
```

Formatting changes only what the cell displays. Sorting, searching and filtering still use the stored value.

## Calculating column state

Use `state()` to replace the binding with a fixed value or a callback on the projected record. Return a string, number, boolean, `null` or a list of values:

```rust
use filament::Context;
use filament::resources::Record;
use filament::tables::TextColumn;
use serde_json::json;

fn reference<A>() -> TextColumn<A> {
    TextColumn::new("reference")
        .state(|_: Context, record: Record<String>| async move {
            Ok(json!(format!("Project {}", record.key)))
        })
}
```

Callbacks receive the original integers. Filament sends integers outside JavaScript's safe range to the renderer as decimal strings.

### Loading attributes for a calculation

Use `requires()` to read extra attributes in one column without adding them to the table or the resource's response:

```rust
use filament::resources::Record;
use filament::tables::TextColumn;
use serde_json::json;

use crate::models::Project;

fn over_budget<A>() -> TextColumn<A> {
    TextColumn::new("over_budget")
        .requires([Project::budget, Project::spent])
        .state(|_, record: Record<String>| async move {
            let budget = record.attributes.get("budget").and_then(|value| value.as_i64());
            let spent = record.attributes.get("spent").and_then(|value| value.as_i64());

            Ok(json!(budget.zip(spent).map(|(budget, spent)| spent > budget)))
        })
}
```

<DynamicSetting language="rust" methods="requires()" expressions="none" />

Filament omits attributes excluded by Serde, the resource's read rules or an explicit `only()` on the list. Use `without_requires()` to clear the selection.

## Opening records

By default, a resource row opens its [view page](../resources/viewing-records) if the user can view the record. An explicit row action or URL takes precedence.

Use `record_url("/projects")` to open the same URL for every row, or pass a callback to choose a URL for each record. Filament checks that the record still belongs to the selected page before passing the projected row to the callback:

```rust
use filament::resources::Record;
use filament::tables::Table;

fn link_projects<A>(table: Table<A>) -> Table<A> {
    table.record_url(|_, record: Record<String>| async move {
        Ok(format!("/projects/{}", record.key))
    })
}
```

<DynamicSetting language="rust" methods="record_url()" expressions="none" />

The key is a string, including for numeric model keys. Validate untrusted destinations and authorize the destination independently.

Use `without_record_url()` on a page's table to disable a link inherited from the resource.

## Making cells clickable

When a cell is clicked, you may open a URL or run an action for its record. A cell's URL or action replaces the row's for that cell only.

### Opening a URL from a cell

To open a URL, use the `url()` method. Filament resolves the URL again when the user clicks the cell, after checking that the record is still in the table and the column is still shown. Return `None` to leave a record's cell without a link:

```rust
use filament::resources::Record;
use filament::tables::TextColumn;

use crate::models::Project;

fn organization<A>() -> TextColumn<A> {
    TextColumn::new("organization.slug")
        .requires([Project::organization_id])
        .url(|_, record: Record<String>| async move {
            Ok(record
                .attributes
                .get("organization_id")
                .and_then(|value| value.as_u64())
                .map(|organization| format!("/admin/organizations/{organization}/edit")))
        })
}
```

Authorize the destination independently. Filament only opens relative and HTTP(S) URLs, but validate destinations that come from user input.

<DynamicSetting language="rust" methods="url() open_url_in_new_tab()" expressions="none" />

You may also open the URL in a new tab:

```rust
use filament::resources::Record;
use filament::tables::TextColumn;

fn website<A>() -> TextColumn<A> {
    TextColumn::new("website")
        .url(|_, record: Record<String>| async move {
            Ok(record
                .attributes
                .get("website")
                .and_then(|value| value.as_str())
                .map(ToOwned::to_owned))
        })
        .open_url_in_new_tab(true)
}
```

### Running an action from a cell

To run an [action](../actions/overview) when a cell is clicked, pass it to the `action()` method. It runs for the cell's record, with the same authorization and modals as [record actions](actions). A `url()` takes precedence:

```rust
use filament::Context;
use filament::actions::Action;
use filament::forms::Select;
use filament::schemas::Method;
use filament::tables::TextColumn;
use laravel::OrAbort;
use serde::Deserialize;
use serde_json::json;

use crate::models::Project;

#[derive(Deserialize)]
struct StatusChange {
    status: String,
}

fn status<A>() -> TextColumn<A> {
    TextColumn::new(Project::status)
        .action(Action::new("changeStatus")
            .fill_form(|context: Context| async move {
                let project = context.subject::<Project>()?.or_abort(404)?;

                Ok(json!({ "status": project.status }))
            })
            .schema([Select::new("status")
                .options([("open", "Open"), ("closed", "Closed")])
                .required(true)])
            .action(Method::write(|context, data: StatusChange| async move {
                let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();

                project.update().status(data.status).await?;

                Ok(())
            }))
            .success_notification_title("Status updated"))
}
```

Give each cell action a name that differs from the table's other actions.

### Preventing cells from being clicked

You may prevent a cell from being clicked by using the `disabled_click()` method. The cell then opens neither its own URL or action nor the row's:

```rust
use filament::tables::TextColumn;

fn notes<A>() -> TextColumn<A> {
    TextColumn::new("notes")
        .disabled_click(true)
}
```

<DynamicSetting language="rust" methods="disabled_click()" expressions="none" />

Editable columns, such as the [checkbox column](checkbox-column) and [select column](select-column), keep their own click and don't accept `url()`, `action()` or `disabled_click()`.

## Styling table rows

The callbacks in this section receive the record's table attributes, including those of hidden and [toggled-off](#toggling-column-visibility) columns.

### Striped table rows

To enable striped table rows, you can use the `striped()` method:

```rust
use filament::tables::Table;

Table::new()
    .striped(true)
```

<DynamicSetting language="rust" methods="striped()" expressions="none" />

### Coloring rows

You may tint a row with one of the panel's [colors](../../../ui/docs/09-colors.md) using the `record_color()` method. Return `None` to leave a row unstyled:

```rust
use filament::Color;
use filament::resources::Record;
use filament::tables::Table;
use serde_json::Value;

Table::new()
    .record_color(|_, record: Record<String>| async move {
        let status = record.attributes.get("status").and_then(Value::as_str);

        Ok((status == Some("overdue")).then_some(Color::Danger))
    })
```

Color alone doesn't tell every user why a row stands out, so pair it with visible text, such as a badge column, and a [description](#describing-highlighted-rows).

<DynamicSetting language="rust" methods="record_color()" expressions="none" />

Use `without_record_color()` on a page's table to remove a color inherited from the resource.

### Describing highlighted rows

Use `record_description()` to give a row a description that screen readers announce with it:

```rust
use filament::resources::Record;
use filament::tables::Table;
use serde_json::Value;

Table::new()
    .record_description(|_, record: Record<String>| async move {
        let status = record.attributes.get("status").and_then(Value::as_str);

        Ok((status == Some("overdue")).then(|| "Overdue".to_owned()))
    })
```

<DynamicSetting language="rust" methods="record_description()" expressions="none" />

Use `without_record_description()` on a page's table to remove descriptions inherited from the resource.

### Custom row classes

You may want to conditionally style rows based on the record data. This can be achieved by specifying a class, a list of classes, or classes paired with whether each applies, such as `[("task-row", true), ("task-archived", archived)]`, using the `record_classes()` method:

```rust
use filament::resources::Record;
use filament::tables::Table;
use serde_json::Value;

Table::new()
    .record_classes(|_, record: Record<String>| async move {
        Ok(match record.attributes.get("status").and_then(Value::as_str) {
            Some("draft") => Some("draft-post-table-row"),
            Some("reviewing") => Some("reviewing-post-table-row"),
            Some("published") => Some("published-post-table-row"),
            _ => None,
        })
    })
```

<DynamicSetting language="rust" methods="record_classes()" expressions="none" />

Use `without_record_classes()` on a page's table to remove classes inherited from the resource.

### Adding extra HTML attributes to rows

You may pass extra HTML attributes to each row using the `extra_record_attributes()` method. The row's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```rust
use filament::resources::Record;
use filament::tables::Table;
use serde_json::Value;

Table::new()
    .extra_record_attributes(|_, record: Record<String>| async move {
        let status = record.attributes.get("status").cloned().unwrap_or(Value::Null);

        Ok([("data-status".to_owned(), status)])
    })
```

Calling `extra_record_attributes()` again replaces the previous attributes. Use `merge_extra_record_attributes()` to add to them instead.

<DynamicSetting language="rust" methods="extra_record_attributes() merge_extra_record_attributes()" expressions="none" />

## Displaying records from a query

With the `database` feature and a Laravel database driver, pass a model builder to `query()` to display records without registering a resource. Restrict the query to records the caller may see. Filament applies the table's searches, filters, sorting and pagination to that selection:

```rust
use filament::resources::filters::TextFilter;
use filament::tables::{Table, TextColumn};
use laravel::model::model;

#[model]
struct Task {
    id: u64,
    name: String,
    status: String,
    is_public: bool,
}

Table::new()
    .query(Task::query()
        .filter(Task::is_public.eq(true)))
    .columns([
        TextColumn::new(Task::name)
            .sortable(true),
        TextColumn::new(Task::status),
    ])
    .filters([TextFilter::new(Task::status)])
    .default_sort(Task::name)
    .paginated([10, 25])
```

<DynamicSetting language="rust" methods="query()" expressions="none" />

If the panel scopes the model to a tenant, Filament applies the current tenant's restriction to the query on every request.

For request-specific restrictions, pass a callback. For example, if your middleware verifies project access and stores the current project ID in the session:

```rust
use filament::Context;
use filament::tables::{Table, TextColumn};
use laravel::model::model;

#[model]
struct Task {
    id: u64,
    project_id: u64,
    name: String,
}

Table::new()
    .query(|context: Context| async move {
        let project_id = context.request().session()?.get::<u64>("project-id");

        Ok(Task::query()
            .filter(Task::project_id.is_in(project_id)))
    })
    .columns([TextColumn::new(Task::name)])
```

Use `default_sort()` instead of ordering the query. Leave limits and offsets to the table and use `records()` for unions or custom pagination.

Calling `query()` again replaces the previous query. Use `without_query()` before switching to `records()`.

### Adding tabs to a query table

Use `list_tabs()` to split the table's query into tabs. Pass the default tab key as the second argument. Use `badge()` to show a count before the user applies filters or searches:

```rust
use filament::resources::pages::ListTab;
use filament::tables::{Table, TextColumn};
use crate::models::Project;

Table::new()
    .query(Project::query())
    .columns([TextColumn::new(Project::name)])
    .list_tabs([
        ("all", ListTab::new().badge()),
        ("open", ListTab::new()
            .filter(Project::status.eq("open"))
            .badge()),
    ], "all")
```

Each `filter()` narrows the table query. To use named lists, [define tabs on a resource's list page](../resources/listing-records) instead.

## Supplying your own records

`records()` works without the `database` feature. Return a `Vec<Record<String>>` with unique, stable, nonempty keys. Filament calls the provider again when opening a record:

```rust
use filament::resources::Record;
use filament::tables::{Table, TextColumn};

Table::new()
    .key("recent")
    .columns([TextColumn::new("name")])
    .records(|_, _| async {
        Ok(vec![Record::new("p7".to_owned(), [("name", "Oak".into())])])
    })
```

The callback receives `Context` and `filament::tables::ListOptions`. Restrict the records to the current caller on every request and apply `filters`, `sort` and `direction` before paginating.

For example, `.sort("status_then_name")` passes `status_then_name` in `options.sort` when selected. Filament doesn't run sort queries for `records()`.

If you enable search, apply it before paginating too. Use `options.search` and `options.column_searches` for the trimmed inputs, or `options.search_words` and `options.column_search_words` for the terms after splitting. `column_searches` and `column_search_words` use the column names as keys. `search_columns` lists the general search's named targets.

With `paginated([10, 25])`, use `page` and `per_page` to load the requested page. Return `laravel::pagination::Paginator::new(rows, total, options.per_page, options.page)` with the count of all matching records.

If the mode varies, check `options.pagination_mode` in `records()`. For simple pagination, return `filament::tables::Records::simple(rows, has_more)` or a Laravel `SimplePaginator`.

For cursor pagination, use `options.cursor` (`None` on the first request) and return `Records::cursor(rows, previous, next)`. With the `database` feature, you may also return a Laravel `CursorPaginator`. Use `None` for a missing position. Filament protects your positions before sending them to the browser.

Use `without_records()` to remove a custom provider before switching to `query()`.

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

To build the column from a [record attribute](../resources/attributes), use `Column::custom_from_attribute(OrderAttribute::Total, "status-column")` instead. The column gets the attribute's label and sortability as `TextColumn::from_attribute()` does, and `attribute_case()` returns the attribute.
