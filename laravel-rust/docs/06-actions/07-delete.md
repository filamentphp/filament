---
title: Delete action
---

## Deleting a record

Add `DeleteAction` to a record page. Filament asks for confirmation, then locks a fresh record from the resource query and checks [delete access](../resources/overview#checking-delete-access) again before calling the model's `delete()` method.

```rust
use filament::Page;
use filament::actions::DeleteAction;
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::tables::TextColumn;

use crate::models::{Project, User};

fn projects() -> laravel::Result<Resource<Project, User>> {
    let projects = Resource::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .authorize_delete_using(|user: &User, project: &Project| {
            user.editor && project.organization_id == user.organization_id
        });

    let view = Page::route("/{record}")
        .header_actions([DeleteAction::<Project, User>::new()]);

    Ok(projects.pages([
        ("index", ListRecords::route("/")),
        ("view", view),
    ]))
}
```

You may also place the action in a schema with a saved `Project` [subject](../forms/subjects). A subject takes precedence over the page's `{record}`. Without a resource, use `DeleteAction::<_, User>::new().record(project)` and set `authorize()` to restrict deletion. Call `run_standalone(&context).await?` to delete without a confirmation dialog.

Use `requires_confirmation(false)` on the placement to skip confirmation. If the record is no longer available or a foreign key prevents deletion, the action reports a failure and leaves the user on the page.

## Redirecting after deletion

When a page header action deletes the current page's record, Filament redirects to the resource's list page or, if it has none, the panel home. A table action or an action deleting another record stays on the page. Use `success_redirect_url()` to choose a different destination.

```rust
use filament::actions::{Action, DeleteAction};
use filament::resources::Resource;

use crate::models::{Project, User};

fn delete_button(
    projects: &Resource<Project, User>,
    delete: &DeleteAction<Project, User>,
) -> laravel::Result<Action> {
    Ok(delete.for_subject(projects)?
        .success_redirect_url("/admin/dashboard"))
}
```

<DynamicSetting language="rust" methods="success_redirect_url()" expressions="browser" />

## Customizing the delete notification

Use `success_notification_title()` to replace “Deleted” or `without_success_notification_title()` to disable the notification.

```rust
use filament::actions::{Action, DeleteAction};
use filament::resources::Resource;

use crate::models::{Project, User};

fn delete_button(
    projects: &Resource<Project, User>,
    delete: &DeleteAction<Project, User>,
) -> laravel::Result<Action> {
    Ok(delete.for_subject(projects)?
        .success_notification_title("Project deleted"))
}
```

<DynamicSetting language="rust" methods="success_notification_title()" expressions="browser" />

## Customizing the deletion process

Use `using()` to replace the deletion or `without_using()` to restore the model's `delete()` method. Return `Err(ActionFailed.into())` to roll back the transaction and report a failure.

```rust
use filament::actions::{ActionFailed, DeleteAction};

use crate::models::{Project, User};

async fn delete_project(_: &User, project: Project) -> laravel::Result<()> {
    if project.status == "published" {
        return Err(ActionFailed.into());
    }

    project.delete().await
}

let delete = DeleteAction::new()
    .using(delete_project);
```

## Running code before or after deletion

Use `before()` and `after()` on `DeleteAction` to run code inside the transaction. Both take an async function receiving `&User` and `Project` and returning `laravel::Result<()>`. `after()` runs only if the deletion returns `Ok(())`.

Each callback receives its own copy of the locked model as it was before deletion. Changes to one copy don't update the next callback's model.

```rust
use filament::actions::DeleteAction;

use crate::models::{Project, User};

async fn before_delete(_user: &User, _project: Project) -> laravel::Result<()> {
    // ...
    Ok(())
}

async fn after_delete(_user: &User, _project: Project) -> laravel::Result<()> {
    // ...
    Ok(())
}

let delete = DeleteAction::new()
    .before(before_delete)
    .after(after_delete);
```

## Running the action without a page

Call `delete.run(&projects, &user, id).await?` with the registered handle, verified caller and primary key. This runs the same resource and delete policies and `DeleteAction` hooks, not the placement's UI hooks.

To require a [read identifier](overview#sharing-an-action-across-interfaces), configure `read_identifier_using()` on the resource and `requires_read_identifier(true)` on `DeleteAction`. Use `delete.run_with_read_identifier(&projects, &user, id, &identifier).await?` for direct calls.
