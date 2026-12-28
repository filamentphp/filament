---
title: Relationship actions
---

## Attaching and detaching records

Use `AttachAction` and `DetachAction` to add and remove existing records on a `BelongsToMany` relationship. Register the actions on the parent resource and add them to a record page:

```rust
use filament::actions::{AttachAction, DetachAction};
use filament::resources::Resource;
use filament::{Context, Page};
use laravel::model::{BelongsToMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    organization_id: u64,
    #[belongs_to_many]
    members: BelongsToMany<User>,
}

async fn can_attach(context: Context, member: User) -> laravel::Result<bool> {
    let editor = context.request().user::<User>().await?;
    let project = context.subject::<Project>()?;
    Ok(editor.is_some_and(|user| user.editor && user.organization_id == member.organization_id)
        && project.is_some_and(|project| project.organization_id == member.organization_id))
}

async fn can_detach(context: Context, member: User) -> laravel::Result<bool> {
    Ok(!member.editor && can_attach(context, member).await?)
}

fn projects() -> laravel::Result<Resource<Project, User>> {
    let attach = AttachAction::new()
        .relationship(Project::members, User::name)
        .authorize_option_using(can_attach);
    let detach = DetachAction::new()
        .relationship(Project::members, User::name)
        .authorize_option_using(can_detach);
    let projects = Resource::new(Project::query)
        .actions([&attach, &detach]);

    let view = Page::route("/{record}")
        .header_actions([projects.action("attach")?, projects.action("detach")?]);

    Ok(projects.pages([("view", view)]))
}
```

`relationship()` takes the relationship and the column to show in the searchable select. Instead of a typed column, you may pass the Rust field name as a string, even when the SQL column has a different name.

Filament uses the relationship name to build the modal heading. To translate the name or use a different label, [customize the modal](modals#customizing-a-modal) with `heading()`.

The caller must be able to view the project. Use `authorize_option_using()` on each action to decide which users they may attach or detach.

Filament checks each option before showing it and checks every selected record again when the action runs, including [shared actions](overview#sharing-an-action-across-interfaces) called outside the panel.

A tenant-scoped resource requires a verified tenant. If a change would remove the current tenant's ownership of the parent or a selected record, Filament rolls it back.

Detaching removes only the link. It doesn't require permission to delete the user. If the user no longer belongs to the project, the action reports that the record is no longer related.

## Associating and dissociating records

Use `AssociateAction` and `DissociateAction` for a `HasMany` relationship. Associating sets the foreign key on the related record. Dissociating sets it to `None`, so the column must be nullable:

```rust
use filament::Context;
use filament::actions::{AssociateAction, DissociateAction};
use laravel::model::{HasMany, model};

use crate::models::User;

#[model]
struct Project {
    id: u64,
    #[has_many]
    tasks: HasMany<Task>,
}

#[model]
struct Task {
    id: u64,
    project_id: Option<u64>,
    title: String,
    completed: bool,
}

async fn can_assign(context: Context, task: Task) -> laravel::Result<bool> {
    let user = context.request().user::<User>().await?;
    Ok(user.is_some_and(|user| user.editor) && !task.completed)
}

let associate = AssociateAction::new()
    .relationship(Project::tasks, Task::title)
    .authorize_option_using(can_assign);

let dissociate = DissociateAction::new()
    .relationship(Project::tasks, Task::title)
    .authorize_option_using(can_assign);
```

A task may already belong to another project. Check whether the user may move it in `authorize_option_using()`.

## Selecting multiple records

Use `multiple(true)` to attach or associate several records at once. If any selection is invalid or a write fails, Filament rolls back the whole batch:

```rust
use filament::Context;
use filament::actions::AttachAction;

use crate::models::{Post, Tag, User};

async fn can_attach(context: Context, tag: Tag) -> laravel::Result<bool> {
    let user = context.request().user::<User>().await?;
    Ok(user.is_some_and(|user| user.editor) && tag.active)
}

AttachAction::new()
    .relationship(Post::tags, Tag::name)
    .authorize_option_using(can_attach)
    .multiple(true)
```

<DynamicSetting language="rust" methods="multiple()" expressions="browser" />

## Preloading the record select

By default, the select loads results when the user searches. Call `preload_record_select(true)` on an attach or associate action to load the first page when the select opens.

<DynamicSetting language="rust" methods="preload_record_select()" expressions="server" />

## Scoping the options

If a `BelongsToMany` filter includes join table columns, use qualified column equalities joined with `&`. For example, `col("project_user.role").eq("editor") & User::active.eq(true)` limits the choices to active users and sets the role on attachment.

Use `record_select_options_query()` to restrict the records available to attach or associate. The callback receives `Context`, the query and an `Option<String>` search term. Filament passes `None` when resolving selected labels and checking a submission:

```rust
use filament::actions::AttachAction;

use crate::models::{Post, Tag};

fn active_tags(attach: AttachAction<Post, Tag>) -> AttachAction<Post, Tag> {
    attach
        .record_select_options_query(|_, query, _| async move {
            Ok(query.filter(Tag::active.eq(true)))
        })
        .preload_record_select(true)
}
```

## Searching multiple columns

By default, Filament searches the title column. Use `record_select_search_columns()` to search other columns. Pass `false` to `force_search_case_insensitive()` to use the database's normal `LIKE` behavior:

```rust
use filament::actions::AttachAction;

use crate::models::{Project, User};

fn search_members(attach: AttachAction<Project, User>) -> AttachAction<Project, User> {
    attach
        .record_select_search_columns([User::name, User::email])
        .force_search_case_insensitive(false)
}
```

<DynamicSetting language="rust" methods="record_select_search_columns()" expressions="none" />

<DynamicSetting language="rust" methods="force_search_case_insensitive()" expressions="server" />

## Customizing the record select

Use `record_title_attribute()` to replace the column passed to `relationship()` for labeling, sorting and searching. Use `record_title()` to change only the labels, with a fixed string or a callback that receives the `Context` and related record.

<DynamicSetting language="rust" methods="record_title_attribute() record_title()" expressions="none" />

Use `record_select()` to configure the [select](../forms/select). When supplying your own `schema()`, include `action.get_record_select()` in it:

```rust
use filament::actions::AttachAction;

use crate::models::{Project, User};

fn member_picker(attach: AttachAction<Project, User>) -> AttachAction<Project, User> {
    let action = attach
        .record_title(|_, user: User| async move {
            Ok(format!("{} ({})", user.name, user.email))
        })
        .record_select(|select| select.options_limit(20));

    let picker = action.get_record_select();
    action.schema([picker])
}
```

## Allowing duplicates

By default, you can't attach the same record twice. To allow duplicates, call `allow_duplicates(true)` on both actions and give the join table a unique numeric `id` column. The detach action shows the title and `#id` and uses the join row's ID to remove only the selected link.

<DynamicSetting language="rust" methods="allow_duplicates()" expressions="server" />

## Disabling the option to link another record

Use `attach_another(false)` or `associate_another(false)` to hide the button that saves the selection and resets the form for another submission.

<DynamicSetting language="rust" methods="attach_another() associate_another()" expressions="browser" />

## Customizing the write

Use `using()` to replace the write for each authorized record. The callback receives `Context` and the related model. Get the parent with `context.subject::<Project>()?`. Return `Ok(false)` or an error to reject the batch.

Reporting `context.failure()`, `context.partial_success()` or `context.unknown()` doesn't roll back the write. The last report wins, including one from `after()`. Use `context.success()` to clear an earlier report.

## Running a relationship action outside the panel

Pass the registered resource, authenticated caller, parent key and form data to `run()`. Set `recordId` to the related key as a string, or to an array of strings for `multiple(true)`:

```rust
use filament::actions::AttachAction;
use filament::resources::Resource;
use serde_json::{Map, json};

use crate::models::{Project, User};

async fn attach_members(
    projects: &Resource<Project, User>,
    attach: &AttachAction<Project, User>,
    editor: &User,
    project_id: u64,
    members: Vec<String>,
) -> laravel::Result<bool> {
    let data = Map::from_iter([("recordId".to_owned(), json!(members))]);
    attach.run(projects, editor, project_id, data).await
}
```

`run()` and `run_with_read_identifier()` return `Ok(true)` on success or `Ok(false)` for a reported failure, partial success or unknown outcome. A rejected batch returns an error.

To [expose the action through the resource API](../resources/api#exposing-a-record-action), call `api(true)` on both the action and the resource. Send the same key or array in `meta.input.recordId`. An `ActionApi::result_using()` callback receives `&bool`, which is `true` only for a successful outcome.
