---
title: Testing tables
---

## Testing which records a table shows

Open the [page](overview) as the user you're testing. Pass record keys to `assert_can_see_table_records()` and `assert_can_not_see_table_records()` to check the current page. For model-backed tables, pass the primary key, not the model or its route key.

For example, if projects 11 and 13 belong to North and project 12 belongs to South:

```rust
use filament::testing::{acting_as, page};
use laravel::testing::prelude::*;

use crate::models::User;

#[laravel::test]
async fn only_shows_projects_in_the_current_organization(app: Application) -> laravel::Result<()> {
    let member = User::query().filter(User::email.eq("member@example.com")).first_or_fail().await?;

    page(&acting_as(&app, &member), "/workspace/north/projects").await
        .assert_ok()
        .assert_can_see_table_records([11, 13])
        .assert_can_not_see_table_records([12])
        .assert_count_table_records(2);

    Ok(())
}
```

`assert_count_table_records()` checks the total across all pages. You can only use it if the table returns a total.

## Changing pages

Use `go_to_table_page()` to open a numbered page. With simple or cursor pagination, use `next_table_page()` and `previous_table_page()` instead:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn change_pages(admin: &impl MakesHttpRequests) {
    page(admin, "/admin/projects").await
        .go_to_table_page(2).await
        .assert_can_see_table_records([21])
        .previous_table_page().await
        .assert_can_not_see_table_records([21])
        .next_table_page().await
        .assert_can_see_table_records([21]);
}
```

## Testing columns

Use `assert_table_column_state_set()` and `assert_table_column_state_not_set()` to check the value the table displays after formatting. For a text column that displays a list, pass the displayed values in order. A [color column](../tables/color-column) keeps `null` in place of each blank swatch.

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn check_columns(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .assert_table_column_exists_using("name", |props| props["sortable"] == true)
        .assert_table_column_visible("status")
        .assert_table_column_state_set("status", "Open", 11)
        .assert_table_column_state_not_set("status", "Closed", 11)
        .assert_table_column_state_set("tags", ["Design", "Review"], 11)
        .assert_table_column_does_not_exist("budget");
}
```

The table omits columns the user can't read. Use `assert_table_column_does_not_exist()` to check that a column is absent.

## Selecting a table

If the page has several tables, select one by its component key before using the table helpers:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn check_dashboard(admin: &impl MakesHttpRequests) {
    page(admin, "/admin/dashboard").await
        .table("open")
        .assert_can_see_table_records([11])
        .table("closed")
        .assert_can_not_see_table_records([11]);
}
```

## Testing sorting

Use `assert_can_see_table_records_in_order()` to check that the records appear in the order you expect. This example assumes the two projects are named `Launch` and `Review`, respectively:

```rust
use filament::tables::Direction;
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn sort_projects(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .sort_table("name").await
        .assert_can_see_table_records_in_order([11, 13])
        .sort_table_by_direction("name", Direction::Desc).await
        .assert_can_see_table_records_in_order([13, 11]);
}
```

Pass a sortable column or a [named sort](../resources/overview#defining-a-named-sort) to `sort_table()`. Calling `sort_table("name")` repeatedly cycles through ascending, descending and the default order. Use `reset_table_sort()` to return to the default order directly.

## Testing searches

Use `search_table()` to search the table and `search_table_columns()` to search [individual columns](../tables/overview#searching-records). Here, the table search includes `name`, `status` has its own search field, and only the `Launch` project is open:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn search_projects(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .search_table("Launch").await
        .search_table_columns([("status", "open")]).await
        .assert_can_see_table_records([11])
        .search_table_columns([("status", "closed")]).await
        .assert_count_table_records(0)
        .search_table("").await
        .assert_can_see_table_records([13]);
}
```

Use `search_table("")` to clear the table search. Each call to `search_table_columns()` replaces the column searches, so pass `[]` to clear them all.

To mix typed columns and string names, pass a tuple such as `search_table_columns(((Project::name, "Launch"), ("status", "open")))`.

## Testing filters

Pass the filter's name and value to `filter_table()`. For a checkbox or toggle, pass `true` to turn it on. For a filter with a form, pass a JSON object of field values.

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn filter_by_status(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .assert_table_filter_exists("status")
        .assert_table_filter_visible("status")
        .filter_table("status", "open").await
        .assert_can_see_table_records([11])
        .assert_can_not_see_table_records([13])
        .remove_table_filter("status").await
        .assert_can_see_table_records([11, 13]);
}
```

Use `assert_table_filter_hidden()` to check a hidden filter. Pass a closure to `assert_table_filter_exists_using()` to check the rendered properties:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn filter_by_cost(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .assert_table_filter_exists_using("active", |props| props["label"] == "Active")
        .filter_table("active", true).await
        .filter_table("cost", json!({"from": 100, "until": 500})).await
        .remove_table_filter_field("cost", "from").await;
}
```

Use `remove_table_filters()` to clear both searches and all removable filters. Use `reset_table_filters()` to restore the default filters without changing either search.

## Testing record actions

Pass the record key to `table()` on a [test action](testing-actions). The record must be on the current page:

```rust
use filament::testing::{TestAction, page};
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn edit_project(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .call_action_with_data(TestAction::new("edit").table(11), json!({"name": "Launch"})).await
        .assert_action_outcome("success")
        .assert_table_column_state_set("name", "Launch", 11);
}
```

## Testing header and toolbar actions

Call `on_table()` to target a [header or toolbar action](../tables/actions#adding-actions-to-the-header) without a record, including actions in a [custom header or footer](../tables/overview#replacing-the-header-and-footer):

```rust
use filament::testing::{TestAction, page};
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn create_project(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .call_action_with_data(TestAction::new("create").on_table(), json!({"name": "Launch"})).await
        .assert_action_outcome("success");
}
```

## Testing bulk actions

Use `select_table_records()` to select records on the current page, then [call the action](testing-actions) with `bulk()`:

```rust
use filament::testing::{TestAction, page};
use laravel::testing::MakesHttpRequests;

async fn archive_projects(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .select_table_records([11, 13]).await
        .call_action(TestAction::new("archive").bulk()).await
        .assert_action_outcome("success");
}
```

If the table allows selection across pages, you can change pages and call `select_table_records()` again to add records. Pass an empty collection such as `Vec::<u64>::new()` to clear the selection.
