---
title: Replicate action
---

## Replicating a record

Add `ReplicateAction` to a record page header or a table row to copy the record. The copy keeps the record's attributes, except its key and timestamps, and gets new ones when saved:

```rust
use filament::actions::ReplicateAction;
use filament::resources::pages::EditRecord;

use crate::models::Project;

EditRecord::route("/{record}/edit")
    .header_actions([ReplicateAction::<Project>::new()])
```

The action opens a modal to confirm the copy. Use `requires_confirmation(true)` to add a confirmation message.

Outside a resource, the action copies a table row or the saved model [subject](../forms/subjects) of its schema.

On a resource, Filament checks resource access, [view access](../resources/overview#checking-an-individual-record) to the record, then [create access](../resources/overview#authorizing-resource-access) and any restriction you set with [`authorize_replicate_using()`](../resources/overview#checking-replicate-access), when the modal opens and again on submit. A record the user can no longer view returns a 404.

## Excluding attributes

Use `exclude_attributes()` to leave attributes out of the copy, so the new record gets their database defaults. Pass field names or typed columns:

```rust
use filament::actions::ReplicateAction;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .exclude_attributes((Project::sponsor_id, Project::spent))
```

## Changing the copy in a form

Use `schema()` to let the user change the copy before saving it. Filament fills the form from the record and validates it on submit. The submitted values replace the copied attributes:

```rust
use filament::actions::ReplicateAction;
use filament::forms::TextInput;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .schema([
        TextInput::new(Project::name)
            .required(true),
    ])
```

Excluded attributes stay empty in the form.

### Copying related records

A relationship field in the form copies that relationship. A [relationship repeater](../forms/repeater#saving-related-records) or [section](../forms/persistence#saving-owned-relationships) shows the record's related records, and saving creates new ones for the copy, leaving the originals unchanged. A many-to-many [select](../forms/select#integrating-with-a-model-relationship) links the copy to the records it shows, checking each option again when the copy is saved.

Filament only copies the related records the form lists and the user may view, and never copies relationships recursively. A form can't edit a [linked record](../forms/persistence#saving-linked-records), such as an order's customer, because the copy keeps the same link.

```rust
use filament::actions::ReplicateAction;
use filament::forms::{Repeater, TextInput};

use crate::models::{Project, Task};

ReplicateAction::<Project>::new()
    .schema((
        TextInput::new(Project::name)
            .required(true),
        Repeater::new("tasks")
            .relationship(Project::tasks)
            .schema([
                TextInput::new(Task::title)
                    .required(true),
            ]),
    ))
```

To copy other relationships, use [`after()`](#lifecycle-hooks).

## Customizing data before filling the form

Use `mutate_record_data_using()` to change the record's data before it fills the form. The original record is `context.subject::<Project>()?` or `context.replica_source::<Project>()?`:

```rust
use filament::actions::ReplicateAction;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .mutate_record_data_using(|_, mut data| async move {
        let name = format!("{} (copy)", data["name"].as_str().unwrap_or_default());
        data.insert("name".to_owned(), name.into());
        Ok(data)
    })
```

Without a form, the callback receives the record's attributes, keyed by column, and the values it changes are saved on the copy.

## Customizing data before saving

Use `mutate_data_using()` to change the validated form data before saving. Use `set()` with a typed column for server-controlled attributes outside the form:

```rust
use filament::actions::ReplicateAction;
use laravel::OrAbort;

use crate::models::{Project, User};

ReplicateAction::<Project>::new()
    .mutate_data_using(|context, mut data| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;
        data.set(Project::owner_id, user.id)?;
        Ok(data)
    })
```

## Customizing the replication process

Use `using()` to replace the insert. The callback receives the copy's create builder, holding the record's attributes and the form's values. Return the saved copy so Filament can save related fields and pass the copy to `after()`. Use `without_using()` to restore the default insert.

```rust
use filament::actions::ReplicateAction;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .using(|_, replica| async move {
        replica.set(Project::status, "draft".to_owned()).await
    })
```

## Redirecting after replication

From a record page header, Filament opens the copy's [edit page](../resources/editing-records) if the resource has one and the user may edit the copy. Otherwise, and in tables, the user stays where they are.

Use `success_redirect_url()` to choose where the user goes. The copy is `context.subject::<Project>()?`:

```rust
use filament::Context;
use filament::actions::ReplicateAction;
use laravel::OrAbort;

use crate::models::{Project, User};

ReplicateAction::<Project>::new()
    .success_redirect_url(|context: Context| async move {
        let replica = context.subject::<Project>()?.or_abort(404)?;
        context.resource::<Project, User>("projects")?
            .url()
            .page("view")
            .record(replica.id)
            .context(&context)
            .build()
    })
```

Use `without_success_redirect_url()` to stay on the current page.

## Customizing the replicate notification

When the copy is saved, Filament shows a **Replicated** [notification](../notifications/overview), which stays open through a redirect. Use `success_notification_title()` to change its title:

```rust
use filament::Context;
use filament::actions::ReplicateAction;
use laravel::OrAbort;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .success_notification_title(|context: Context| async move {
        let replica = context.subject::<Project>()?.or_abort(404)?;
        Ok(format!("Created {}", replica.name))
    })
```

<DynamicSetting language="rust" methods="success_redirect_url() success_notification_title()" expressions="server" />

Use `success_notification()` to customize the whole notification:

```rust
use filament::Context;
use filament::actions::ReplicateAction;
use filament::notifications::Notification;
use laravel::OrAbort;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .success_notification(|context: Context| async move {
        let replica = context.subject::<Project>()?.or_abort(404)?;
        Ok(Notification::new()
            .title("Project replicated")
            .body(format!("{} is ready to edit.", replica.name)))
    })
```

Use `without_success_notification_title()` to turn the notification off.

## Lifecycle hooks

Hooks run code at points in the action's lifecycle. Before saving, `context.subject::<Project>()?` is the original record. In `after()` and success callbacks, it is the saved copy. Use `context.replica_source::<Project>()?` to read the original in either phase.

`before_replica_saved()` receives the copy's create builder and returns it, and `after()` receives the saved copy:

```rust
use filament::actions::ReplicateAction;
use laravel::OrAbort;

use crate::models::Project;

ReplicateAction::<Project>::new()
    .before(|_| async move {
        // Runs before the record is replicated.
        Ok(())
    })
    .before_replica_saved(|_, replica| async move {
        // Runs after the record is replicated, before the copy is saved.
        Ok(replica.set(Project::status, "draft".to_owned()))
    })
    .after(|context, mut replica| async move {
        let source = context.replica_source::<Project>()?.or_abort(404)?;
        replica.update()
            .name(format!("Copy of {}", source.name))
            .await?;
        Ok(())
    })
```

`before_replica_saved()` doesn't run when `using()` replaces the insert. Call `context.failure()` with a user-facing message in `after()`, or return `Err(ActionFailed.into())`, to roll back the copy and keep the modal open.

The form hooks `before_form_filled()`, `after_form_filled()`, `before_form_validated()` and `after_form_validated()` work as they do for the [create action](create#lifecycle-hooks).

### Accessing the relationship owner

For a related or nested resource action, `context.parent_subject()` remains the relationship owner, not the original record. For example, when replicating a project's task, the subject becomes the copied task after saving, while the parent remains the project:

```rust
use filament::Context;
use filament::actions::ReplicateAction;
use laravel::OrAbort;

use crate::models::{Project, Task};

ReplicateAction::<Task>::new()
    .success_notification_title(|context: Context| async move {
        let replica = context.subject::<Task>()?.or_abort(404)?;
        let source = context.replica_source::<Task>()?.or_abort(404)?;
        let project = context.parent_subject::<Project>()?.or_abort(404)?;
        Ok(format!("Copied {} to {} in {}", source.title, replica.title, project.name))
    })
```

## Halting the replication process

Return `Err(context.halt_with_message(...))` to stop before saving and keep the modal open. Return `Err(context.cancel())` instead to close it.

```rust
use filament::actions::ReplicateAction;
use laravel::OrAbort;

use crate::models::{Project, User};

ReplicateAction::<Project>::new()
    .before(|context| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;
        if !user.editor {
            return Err(context.halt_with_message("Renew your subscription to copy projects."));
        }
        Ok(())
    })
```

## Running the action without a page

Call `run_standalone()` with `record()` set to replicate a record from your own code. It validates a `serde_json::Map` against the form, runs the same hooks as the modal and returns the saved copy:

```rust
use filament::Context;
use filament::actions::ReplicateAction;
use serde_json::Map;

use crate::models::Project;

async fn replicate_project(context: &Context, project: Project) -> laravel::Result<Project> {
    ReplicateAction::<Project>::new()
        .record(project)
        .exclude_attributes([Project::sponsor_id])
        .run_standalone(context, Map::new())
        .await
}
```

Standalone actions don't inherit resource policies, so use `authorize()` to restrict who may run them. To check the resource's view, create and replicate access, register the action with `actions()` and call `replicate.run(&projects, &context, project.id, data).await?` on that definition.

Records from a [data source](../resources/data-sources) can't be replicated.
