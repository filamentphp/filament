---
title: Actions
---

## Introduction

Use `record_actions()` to add [actions](../actions/overview) to each row. You can pass an [edit action](../actions/edit) directly to a resource table. The resource supplies the form and authorization checks, and the table supplies the current record:

```rust
use filament::actions::EditAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .form([TextInput::new(Project::name).required(true)])
    .table(|table| table
        .columns([TextColumn::new(Project::name)])
        .record_actions([EditAction::<Project>::new()]))
```

**Edit** opens the `edit` page if you defined one, or a modal otherwise. Use `url()` or `modal()` to choose explicitly. On a standalone query table, supply the form with `schema()` and restrict access with `authorize()`.

For a custom action on a resource or query table, use `context.subject()` to access the row's model:

```rust
use filament::Context;
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::Method;
use filament::tables::{Table, TextColumn};
use laravel::OrAbort;
use serde::Deserialize;
use serde_json::json;

use crate::models::{Project, User};

#[derive(Deserialize)]
struct Rename {
    name: String,
}

Table::new()
    .query(|context: Context| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;

        Ok(Project::query()
            .filter(Project::organization_id.eq(user.organization_id)))
    })
    .columns([TextColumn::new(Project::name)])
    .record_actions([Action::new("edit")
        .authorize(|context: Context| async move {
            Ok(context.request().user::<User>().await?.is_some_and(|user| user.editor))
        })
        .disabled(|context: Context| async move {
            Ok(context.subject::<Project>()?.or_abort(404)?.status == "archived")
        })
        .fill_form(|context: Context| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;

            Ok(json!({ "name": project.name }))
        })
        .schema([TextInput::new("name")
            .required(true)])
        .action(Method::write(|context, data: Rename| async move {
            let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();

            project.update().name(data.name).await?;

            Ok(())
        }))
        .success_notification_title("Project updated")])
```

Scope the table's source to records the user may see. On resource tables, actions are available only for records the user may view individually.

The row's record takes precedence over any `subject()` set on the action or its group.

When loading a [modal](../actions/modals) from the server or running an action, Filament looks up the record by key on the current page of the search results and checks access and the action's rules again.

Registered record actions require the table and resource to use the same database connection. If only the table uses `Project::query().connection("archive")`, use a custom action that updates the row's model.

After a successful write, Filament refreshes the table and any tab counts. It keeps the active tab, searches, sort order, applied filters, unfinished filter edits and, where possible, the current page.

Use `push_record_actions()` to append actions. Calling `record_actions()` again replaces the previous actions. Use `without_record_actions()` to remove them all.

## Grouping actions

Use an [action group](../actions/grouping-actions) to put less common actions in a dropdown. Bind the [delete action registered on the resource](../actions/delete) to the row with `delete.for_subject(projects)?`:

```rust
use filament::actions::{Action, ActionGroup, ActionGroupItem, DeleteAction};
use filament::resources::Resource;
use filament::tables::Table;

use crate::models::{Project, User};

fn project_table(
    projects: &Resource<Project, User>,
    edit: Action,
    archive: Action,
    delete: &DeleteAction<Project, User>,
) -> laravel::Result<Table<User>> {
    Ok(projects.get_table()
        .record_actions([
            ActionGroupItem::from(edit),
            ActionGroup::new("more")
                .actions([
                    archive.requires_confirmation(true),
                    delete.for_subject(projects)?,
                ])
                .into(),
        ]))
}
```

When mixing actions and groups in one array, convert them to `ActionGroupItem`. After the first explicit conversion, Rust can infer the type for `.into()`.

## Positioning actions

Actions appear after the columns by default. Use `record_actions_position()` to place them before the columns, `record_actions_column_label()` to set a heading and `record_actions_alignment()` to align the controls:

```rust
use filament::Alignment;
use filament::tables::{RecordActionsPosition, Table};

Table::new()
    .record_actions_position(RecordActionsPosition::BeforeColumns)
    .record_actions_column_label("Actions")
    .record_actions_alignment(Alignment::Start)
```

Use `without_record_actions_position()`, `without_record_actions_column_label()` or `without_record_actions_alignment()` to restore the corresponding default.

<DynamicSetting language="rust" methods="record_actions_position()" expressions="none" />

<DynamicSetting language="rust" methods="record_actions_column_label() record_actions_alignment()" expressions="server" />

## Customizing ungrouped actions

Ungrouped actions appear as small links by default. Call `modify_ungrouped_record_actions_using()` before adding actions to customize them together:

```rust
use filament::tables::Table;

Table::new()
    .modify_ungrouped_record_actions_using(|action| action.button())
```

Use `without_modify_ungrouped_record_actions_using()` to stop customizing subsequently added actions.

## Opening an action when a row is clicked

Pass the name of a record action to `record_action()` to run it when the user clicks the row or presses Enter on its button. A [record URL](overview#opening-records) takes precedence, so remove an inherited URL first:

```rust
use filament::actions::Action;
use filament::tables::Table;

fn project_table(table: Table, edit: Action) -> Table {
    table
        .without_record_url()
        .record_actions([edit])
        .record_action("edit")
}
```

The action may be inside a group. To choose an action for each record, pass a callback and return `None` for rows that shouldn't open an action:

```rust
use filament::Context;
use filament::tables::Table;
use laravel::OrAbort;

use crate::models::Project;

Table::new()
    .record_action(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;

        Ok((project.status != "archived").then(|| "edit".to_owned()))
    })
```

Use `without_record_action()` to remove the setting, including a [resource list page's default](../resources/listing-records#managing-records-in-dialogs). Action keyboard shortcuts apply only to the row with focus.

<DynamicSetting language="rust" methods="record_action()" expressions="server" />

## Using custom records

When you [supply your own records](overview#supplying-your-own-records), use stable keys and request a `Record<String>` instead of a model:

```rust
use filament::Context;
use filament::actions::Action;
use filament::resources::Record;
use filament::tables::Table;
use laravel::OrAbort;

Table::new()
    .record_actions([Action::new("view")
        .url(|context: Context| async move {
            let record = context.subject::<Record<String>>()?.or_abort(404)?;

            Ok(format!("/projects/{}", record.key))
        })])
```

Authorize the destination independently.

## Adding actions to the header

Use `header_actions()` to put actions or [action groups](#grouping-actions) beside the [table heading](overview#adding-a-heading-and-description). These actions run without a row. After a successful write, Filament refreshes the current page with its sort order and applied filters.

```rust
use filament::Context;
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::Method;
use filament::tables::Table;
use laravel::OrAbort;
use serde::Deserialize;

use crate::models::{Project, User};

#[derive(Deserialize)]
struct NewProject {
    name: String,
}

Table::new()
    .heading("Projects")
    .header_actions([Action::new("create")
        .label("New project")
        .authorize(|context: Context| async move {
            Ok(context.request().user::<User>().await?.is_some_and(|user| user.editor))
        })
        .schema([TextInput::new("name")
            .required(true)])
        .action(Method::write(|context, data: NewProject| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;

            Project::create()
                .organization_id(user.organization_id)
                .name(data.name)
                .await?;

            Ok(())
        }))])
```

On narrow tables, actions wrap below the heading. Use `header_actions_position()` to keep them below it at every width:

```rust
use filament::tables::{HeaderActionsPosition, Table};

Table::new()
    .header_actions_position(HeaderActionsPosition::Bottom)
```

<DynamicSetting language="rust" methods="header_actions_position()" expressions="none" />

Use `without_header_actions_position()` to restore `HeaderActionsPosition::Adaptive`.

## Adding actions to the toolbar

Use `toolbar_actions()` to put actions or groups alongside the table controls. To use the validated, applied filters in an action that runs without a record or selection, call `access_table_filters(true)` and read `context.table_filters()`. Unapplied edits don't affect the action:

```rust
use filament::actions::Action;
use filament::schemas::Method;
use filament::tables::Table;
use laravel::cache;
use serde::de::IgnoredAny;
use serde_json::Value;

Table::new()
    .toolbar_actions([Action::new("refreshTotals")
        .access_table_filters(true)
        .action(Method::write(|context, _: IgnoredAny| async move {
            let status = context.table_filters()
                .and_then(|filters| filters.get("status"))
                .and_then(Value::as_str)
                .unwrap_or("all");
            cache::forget(&format!("project-totals:{status}")).await?;

            Ok(())
        }))])
```

<DynamicSetting language="rust" methods="access_table_filters()" expressions="none" />

Calling `header_actions()` or `toolbar_actions()` again replaces that list. Use `push_header_actions()` or `push_toolbar_actions()` to append actions instead. Use `without_header_actions()` or `without_toolbar_actions()` to remove the corresponding list.

## Running bulk actions

Use `toolbar_actions()` or `header_actions()` to place a `BulkAction` on a query or resource table. `BulkAction::inline()` calls your callback once with the selected models and validated form input:

```rust
use filament::actions::BulkAction;
use filament::tables::{Table, TextColumn};
use filament::Context;
use laravel::OrAbort;
use serde_json::Value;
use crate::models::{Project, User};

let archive = BulkAction::inline("archive", |_, records: Vec<Project>, _: Value| async move {
    for mut project in records {
        project.update().status("archived").await?;
    }
    Ok(())
})
    .authorize(|context: Context| async move {
        Ok(context.request().user::<User>().await?.is_some_and(|user| user.editor))
    });

Table::new()
    .query(|context: Context| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;
        Ok(Project::query().filter(Project::organization_id.eq(user.organization_id)))
    })
    .columns([TextColumn::new(Project::name)])
    .toolbar_actions([archive])
```

Restrict the query to records the caller may access and authorize the operation in the callback, or with [`authorize_individual_records()`](#authorizing-each-selected-record). Filament reloads the selection and skips records that no longer match the query or selection rules. If no records remain, the callback doesn't run.

To delete the selected records, use the [prebuilt bulk action](../actions/delete#deleting-selected-records).

On a resource table, give the inline bulk action a key that isn't already registered on the resource.

### Authorizing each selected record

Use `authorize_individual_records()` to check each selected record with a callback that returns a `bool` or `Access`. It receives the resource's caller on a resource table, or the authenticated user. Records the user may not act on are reported as rejected and left out of the callback's records:

```rust
use filament::actions::BulkAction;
use serde_json::Value;

use crate::models::{Project, User};

let archive = BulkAction::inline("archive", |_, records: Vec<Project>, _: Value| async move {
    for mut project in records {
        project.update().status("archived").await?;
    }
    Ok(())
})
    .authorize_individual_records(|user: &User, project: &Project| {
        user.editor && project.status != "archived"
    });
```

### Improving the performance of bulk actions

By default, Filament loads every selected record before calling the callback. Use `chunk_selected_records()` to load them a few at a time and call the callback once for each chunk:

```rust
use filament::actions::BulkAction;
use serde_json::Value;

use crate::models::Project;

let archive = BulkAction::inline("archive", |_, records: Vec<Project>, _: Value| async move {
    for mut project in records {
        project.update().status("archived").await?;
    }
    Ok(())
})
    .chunk_selected_records(250);
```

If a chunk's callback fails, its records are reported with that result. Records the callback doesn't reach after an unknown outcome are reported as unattempted.

### Running a registered action for each record

On a [resource table](overview#displaying-a-resource-table), pass the [record action](../actions/overview#running-an-action-on-selected-records) registered on the resource to `BulkAction::new()`:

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

The action appears when the user selects records. By default, Filament calls the handler once per record and shows each result, including records it couldn't process. Authorize the operation in the handler.

To process the selection in one transaction, register a [whole-selection handler](../actions/overview#running-one-handler-for-the-whole-selection) on the resource instead. Use [`max_selectable_records()`](#limiting-the-number-of-selectable-records) to limit the table selection to 250 records or fewer.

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

Changing the applied filters, global search or an individual column search clears the selection by default. To keep the same records, including those outside the new results, use `deselect_all_records_when_filtered(false)`:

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
