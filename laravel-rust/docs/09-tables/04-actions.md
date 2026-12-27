---
title: Actions
---

## Running bulk actions

Use `toolbar_actions()` to place a `BulkAction` on a [resource table](overview#displaying-a-resource-table). Pass the [record action](../actions/overview#running-an-action-on-selected-records) registered on the resource to `BulkAction::new()`:

```rust
use filament::actions::{Action, BulkAction};
use filament::resources::Resource;
use filament::tables::{Table, TextColumn};

use crate::models::{Project, User};

async fn archive_project(user: &User, mut project: Project) -> laravel::Result<()> {
    if !user.editor {
        return Err(laravel::abort(403));
    }
    project.update().status("archived").await?;
    Ok(())
}

let archive = Action::new("archive")
    .record_handler(archive_project);
let projects = Resource::new(Project::query)
    .modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
    .actions([&archive])
    .table(move |table: Table<User>| table
        .columns((
            TextColumn::new(Project::name),
            TextColumn::new(Project::status),
        ))
        .toolbar_actions([BulkAction::new(&archive)]));
```

The action appears when the user selects records. Filament calls the handler once per record and shows each result, including records it couldn't process. Authorize the operation in the handler.

Configure the confirmation and form on the bulk action itself. The user's input applies to every selected record.

Users can select individual rows, the current page or every matching record, then uncheck exceptions. Filament stores the selected keys in Laravel's cache for one hour. Use a cache shared by all application servers. New matches don't join the selection.

### Grouping bulk actions

Pass an `ActionGroup` to `toolbar_actions()` to display several bulk actions in a dropdown:

```rust
use filament::actions::{ActionGroup, BulkAction};
use filament::tables::Table;

fn with_actions<A>(table: Table<A>, archive: BulkAction, restore: BulkAction) -> Table<A> {
    table.toolbar_actions([
        ActionGroup::new("bulk")
            .actions([archive, restore]),
    ])
}
```

### Disabling bulk actions for some rows

Use `check_if_record_is_selectable_using()` to decide which rows users may select. The callback receives the record's readable table attributes. Filament checks it again before running the action:

```rust
use filament::resources::Record;
use filament::tables::Table;
use serde_json::json;

Table::new()
    .check_if_record_is_selectable_using(|_, record: Record<String>| async move {
        Ok(record.attributes.get("status") == Some(&json!("open")))
    })
```

### Limiting the number of selectable records

Use `max_selectable_records()` to set a limit across pages. With a limit of `1`, selecting a different record replaces the previous selection:

```rust
use filament::tables::Table;

Table::new()
    .max_selectable_records(10)
```

<DynamicSetting language="rust" methods="max_selectable_records()" expressions="none" />

Selecting all matching records checks each record and caches every selected key. On large tables, set a limit so Filament can stop as soon as the selection exceeds it.

### Selecting records on the current page only

By default, users can select records across pages. Use `select_current_page_only(true)` to clear the selection when the page or page size changes:

```rust
use filament::tables::Table;

Table::new()
    .select_current_page_only(true)
```

<DynamicSetting language="rust" methods="select_current_page_only()" expressions="none" />

### Keeping selected records when filtering

Applying different filters clears the selection by default. To keep the same records, including those outside the new results, use `deselect_all_records_when_filtered(false)`:

```rust
use filament::tables::Table;

Table::new()
    .deselect_all_records_when_filtered(false)
```

<DynamicSetting language="rust" methods="deselect_all_records_when_filtered()" expressions="none" />

If you also use `select_current_page_only(true)`, only records still on the displayed page stay selected. Switching list tabs always clears the selection.

### Keeping selected records after a bulk action

Filament clears the selection after a bulk action finishes, even if some records failed. To keep it, use `deselect_records_after_completion(false)`:

```rust
use filament::actions::BulkAction;

fn keep_selection(action: BulkAction) -> BulkAction {
    action.deselect_records_after_completion(false)
}
```

<DynamicSetting language="rust" methods="deselect_records_after_completion()" expressions="none" />
