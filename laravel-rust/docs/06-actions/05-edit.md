---
title: Edit action
---

## Editing a record

Add `EditAction` directly to a record page. The [resource](../resources/overview) supplies the query, form and authorization checks. **Edit** links to the [edit page](../resources/editing-records). If you're already on an `EditRecord` page or haven't registered one, it opens a modal instead.

```rust
use filament::actions::EditAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::Page;

use crate::models::{Project, User};

fn projects() -> laravel::Result<Resource<Project, User>> {
    let projects = Resource::new(Project::query)
        .record_title_attribute(Project::name)
        .form([
            TextInput::new(Project::name)
                .required(true),
        ]);

    let view = Page::route("/{record}")
        .header_actions([EditAction::<Project>::new()]);

    Ok(projects.pages([("view", view)]))
}
```

You may also place the action in a schema with a saved model as its [subject](../forms/subjects). The subject takes precedence over the page's `{record}`.

Outside a resource, pass a saved model or a callback returning it to `record()`, and use `schema()` to choose the fields. For example, `EditAction::new().record(project).schema([TextInput::new(Project::name)])` can open a modal or run directly with `run_standalone(&context, data).await?`. Use `authorize()` to restrict access. A resource's policies apply only when you use that resource.

On a resource, Filament loads the record through the resource query and checks [edit access](../resources/overview#checking-edit-access) when the modal opens and again on submit. A deleted record or one the user can no longer view or edit returns a 404.

Use `schema()` on the action to supply a different fixed schema. Put dynamic fields in a section. Use `without_schema()` to restore the resource's form.

Use `steps()` instead of `schema()` to [split the form into steps](../schemas/wizards#using-a-wizard-to-create-a-record).

Filament infers model attributes from the form fields, not the table columns. An explicit resource `attributes()` list limits which attributes the form loads and updates by default.

The form uses [`protect_against_conflicts(true)`](../forms/persistence#resolving-concurrent-edits). If two people change the same field to different values, the second person chooses which value to keep before saving. Changes to different fields merge automatically.

## Customizing data before filling the form

Use `mutate_record_data_using()` to change the values mapped to form fields. You may read other attributes from `context.subject::<Project>()?`. Filament also runs this callback when checking for conflicts, so keep it free of side effects.

```rust
use filament::actions::EditAction;

use crate::models::Project;

EditAction::<Project>::new()
    .mutate_record_data_using(|_, mut data| async move {
        if let Some(name) = data.get("name").and_then(|value| value.as_str()) {
            data.insert("name".to_owned(), name.trim().into());
        }
        Ok(data)
    })
```

Use `fill_form()` instead to supply all the initial values yourself. Use `without_fill_form()` to remove this override or `without_mutate_record_data_using()` to remove the transformation.

## Customizing data before saving

Use `mutate_data_using()` to change the validated data before saving. Use `insert()` for mapped form values and `set()` with a typed column for server-controlled attributes outside the form:

```rust
use filament::actions::EditAction;

use crate::models::Project;

EditAction::<Project>::new()
    .mutate_data_using(|_, mut data| async move {
        data.set(Project::status, "draft".to_owned())?;
        Ok(data)
    })
```

## Customizing the saving process

Use `using()` to replace the update. Your callback receives the locked record and validated data. Return the same record after saving it. Filament then saves related fields and runs `after()` in the same transaction. Use `without_using()` to restore the default update.

```rust
use filament::actions::EditAction;
use laravel::OrAbort;

use crate::models::Project;

EditAction::<Project>::new()
    .using(|_, mut project, data| async move {
        project.update()
            .name(data["name"].as_str().or_abort(422)?)
            .await?;
        Ok(project)
    })
```

## Redirecting after saving

When a user saves changes in a modal from the `ListRecords` page header, Filament reloads the current URL, including its query string, to refresh the list. Use `without_success_redirect_url()` to skip the reload. Actions in the table header or rows refresh the table without redirecting.

Use `success_redirect_url()` to redirect after saving:

```rust
use filament::actions::EditAction;

use crate::models::Project;

EditAction::<Project>::new()
    .success_redirect_url("/admin/projects")
```

<DynamicSetting language="rust" methods="success_redirect_url()" expressions="server" />

## Customizing the save notification

Use `success_notification_title()` to change the **Saved** [notification](../notifications/overview):

```rust
use filament::actions::EditAction;

use crate::models::Project;

EditAction::<Project>::new()
    .success_notification_title("Project updated")
```

<DynamicSetting language="rust" methods="success_notification_title()" expressions="server" />

Use `success_notification()` to customize the whole notification. You may read the saved record from the context:

```rust
use filament::Context;
use filament::actions::EditAction;
use filament::notifications::Notification;
use laravel::OrAbort;

use crate::models::Project;

EditAction::<Project>::new()
    .success_notification(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        Ok(Notification::new()
            .title(format!("Updated {}", project.name))
            .body("Your team can see the changes now."))
    })
```

Use `without_success_notification_title()` to turn the notification off.

## Lifecycle hooks

Use `before_form_filled()` and `after_form_filled()` around filling, and `before_form_validated()` and `after_form_validated()` around validation. `before()` runs after data mutation and `after()` runs after the write, before the transaction commits.

```rust
use filament::actions::EditAction;

use crate::models::Project;

EditAction::<Project>::new()
    .after(|context, project| async move {
        if project.spent > project.budget {
            context.failure("The budget cannot be less than the amount spent.")?;
        }
        Ok(())
    })
```

Call `context.failure()` with a user-facing message in `after()`, or return `Err(ActionFailed.into())`, to roll back the write and keep the form open.

## Halting the saving process

Return `Err(context.halt_with_message(...))` to stop the save and keep the draft open. Return `Err(context.cancel())` instead to close the modal.

```rust
use filament::actions::EditAction;
use laravel::OrAbort;

use crate::models::Project;

EditAction::<Project>::new()
    .before(|context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        if project.status == "archived" {
            return Err(context.halt_with_message("Restore this project before editing it."));
        }
        Ok(())
    })
```

## Displaying the form on a page

The [edit page](../resources/editing-records) supplies its own `EditAction` unless you register one as `edit` on the resource. To display the registered action's form on a custom record page, add `edit.get_form(&projects)?` to the page's content.

Without a resource, supply `record()` and `schema()` on the action and add `edit.get_standalone_form()?` to the page's content. Filament reloads the record before filling the form and checks for conflicting changes when you save.

## Running the action without a page

With `record()` and `schema()` set on a standalone action, call `edit.run_standalone(&context, data).await?`.

Call `edit.run(&projects, &context, project.id, data).await?` on the registered definition to validate a `serde_json::Map` and update the record without rendering a form. To reject stale direct updates, configure [`read_identifier_using()`](../resources/api#rejecting-stale-records) on the resource and call `edit.run_with_read_identifier(&projects, &context, project.id, data, &identifier).await?`.
