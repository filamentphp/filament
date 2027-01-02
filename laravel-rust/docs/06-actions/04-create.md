---
title: Create action
---

## Creating a record

Add `CreateAction` to the list page header. The [resource](../resources/overview) supplies the form and checks access. **New project** opens the [create page](../resources/creating-records) if you defined one, or a modal otherwise.

```rust
use filament::actions::CreateAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::ListRecords;
use filament::tables::TextColumn;

use crate::models::{Project, User};

fn projects() -> laravel::Result<Resource<Project, User>> {
    let projects = Resource::new(Project::query)
        .form([
            TextInput::new(Project::name)
                .required(true),
            TextInput::new(Project::status)
                .default("draft"),
        ])
        .table(|table| table.columns([TextColumn::new(Project::name)]));

    let index = ListRecords::route("/")
        .header_actions([CreateAction::<Project>::new()]);

    Ok(projects.pages([("index", index)]))
}
```

Filament checks resource access and the create policy when opening the modal and again on submit. A missing create policy allows creation. Use `authorize_create_using()` on the resource to restrict it, for example `.authorize_create_using(|user: &User| user.editor)`.

Use `schema()` on the action to supply a different fixed schema. Put dynamic fields in a section and use `fill_form()` to set initial values. Use `key()` to register a second create action under a different name.

Use `steps()` instead of `schema()` to [split the form into steps](../schemas/wizards#using-a-wizard-to-create-a-record).

## Customizing data before saving

Use `mutate_data_using()` to change validated data before the action saves it. Use `insert()` for mapped form values and `set()` with a typed column for server-controlled attributes outside the form:

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .mutate_data_using(|_, mut data| async move {
        data.insert("status".to_owned(), "draft".into());
        data.set(Project::active, true)?;
        Ok(data)
    })
```

## Customizing the creation process

Use `using()` to replace the insert. The callback receives the populated create builder. Return the saved model so Filament can save related fields and pass the record to `after()`. Use `without_using()` to restore the default insert.

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .using(|_, builder| async move {
        builder.set(Project::active, true).await
    })
```

## Redirecting after creation

When a user creates a record in a modal from the `ListRecords` page header, Filament reloads the current URL, including its query string, to refresh the list. Use `without_success_redirect_url()` to skip the reload. Actions in the table header or rows refresh the table without redirecting.

Use `success_redirect_url()` to redirect after creating a record, such as to one of the resource's [record pages](../resources/listing-records#generating-urls-to-resource-pages). **Create & create another** skips the redirect.

```rust
use filament::Context;
use filament::actions::CreateAction;
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, Page};
use laravel::OrAbort;

use crate::models::{Project, User};

fn projects() -> laravel::Result<Resource<Project, User>> {
    let projects = Resource::new(Project::query)
        .actions([&CreateAction::new()]);

    let create = projects.action("create")?
        .success_redirect_url(|context: Context| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            context.resource::<Project, User>("projects")?
                .url()
                .page("history")
                .record(project.id)
                .context(&context)
                .build()
        });

    Ok(projects.pages([
        ("index", ListRecords::route("/").header_actions([create])),
        ("history", Page::route("/{record}/history")),
    ]))
}
```

## Customizing the save notification

When the record is created, Filament shows a **Created** [notification](../notifications/overview), which stays open through a redirect. Use `success_notification_title()` to change its title:

```rust
use filament::Context;
use filament::actions::CreateAction;
use laravel::OrAbort;

use crate::models::Project;

CreateAction::<Project>::new()
    .success_notification_title(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        Ok(format!("Created {}", project.name))
    })
```

<DynamicSetting language="rust" methods="success_redirect_url() success_notification_title()" expressions="server" />

Use `success_notification()` to customize the whole notification:

```rust
use filament::Context;
use filament::actions::CreateAction;
use filament::notifications::Notification;
use laravel::OrAbort;

use crate::models::Project;

CreateAction::<Project>::new()
    .success_notification(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        Ok(Notification::new()
            .title(format!("Created {}", project.name))
            .body("Invite your team to start planning."))
    })
```

Use `without_success_notification_title()` to turn the notification off. You may set any of these on `CreateAction` or on an individual button returned by `projects.action("create")?`.

## Lifecycle hooks

Hooks run code at points in the action's lifecycle. Configure them on `CreateAction` before registering it, not on the button returned by `projects.action("create")?`:

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .before_form_filled(|_| async move {
        // Runs before the form fields are populated with their default values.
        Ok(())
    })
    .after_form_filled(|_| async move {
        // Runs after the form fields are populated with their default values.
        Ok(())
    })
    .before_form_validated(|_| async move {
        // Runs before the form fields are validated when the form is submitted.
        Ok(())
    })
    .after_form_validated(|_| async move {
        // Runs after the form fields are validated when the form is submitted.
        Ok(())
    })
    .before(|_| async move {
        // Runs before the form fields are saved to the database.
        Ok(())
    })
    .after(|_, _project| async move {
        // Runs after the form fields are saved to the database, inside the transaction.
        Ok(())
    })
```

Call `context.failure()` with a user-facing message in `after()`, or return `Err(ActionFailed.into())`, to roll back the write and keep the form open.

## Halting the creation process

Return `Err(context.halt_with_message(...))` to stop before saving and keep the draft open. Use `context.cancel()` instead to close the modal.

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .before(|context| async move {
        if context.get("status") == "published" {
            return Err(context.halt_with_message("Save a draft before publishing."));
        }
        Ok(())
    })
```

## Creating another record

**Create & create another** saves the record, then leaves the form open and resets it to its initial values.

### Modifying the create another action

Use `create_another_action()` to customize the button:

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .create_another_action(|action| action.label("Save and add another"))
```

### Disabling create another

Pass `false` to `create_another()` to remove the button:

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .create_another(false)
```

<DynamicSetting language="rust" methods="create_another()" expressions="browser" />

### Preserving data when creating another

Pass field names to `preserve_form_data_when_creating_another()` to keep their values in the next draft. A repeater keeps its rows:

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .preserve_form_data_when_creating_another([Project::status])
```

You may also pass a callback that receives the context and the submitted data, and returns the values to keep:

```rust
use filament::actions::CreateAction;
use serde_json::{Map, Value};

use crate::models::Project;

CreateAction::<Project>::new()
    .preserve_form_data_when_creating_another(|_, data: Map<String, Value>| async move {
        Ok(data.into_iter().filter(|(path, _)| path == "status").collect())
    })
```

Filament never preserves hidden fields or passwords.

## Using a slide-over

To open a [slide-over](modals) instead of a dialog, configure the modal on the action:

```rust
use filament::actions::CreateAction;
use filament::schemas::Modal;

use crate::models::Project;

CreateAction::<Project>::new()
    .modal(Modal::new().slide_over(true))
```

## Displaying the form on a page

Register a [create page](../resources/creating-records) to open the form from the list page instead of in a modal. The page supplies its own `CreateAction` unless you register one as `create` on the resource.

To create only one record when the same submission reaches the server twice, in the modal or on the page, make the registered action [`retryable(true)`](../resources/creating-records#retrying-a-submission-safely).

To embed the registered action's form in a custom page, add `create.get_form(&projects)?` to the page's content. An embedded form doesn't support `retryable(true)`. You can apply `rate_limit()` to the button returned by `projects.action("create")?` to limit valid modal submissions before they write a record.

Without a resource, supply the model and schema on the action and add `create.get_standalone_form()?` to a custom page's content.

## Running the action without a page

Call `run_standalone()` to validate a `serde_json::Map` and return the saved model:

```rust
use filament::Context;
use filament::actions::CreateAction;
use filament::forms::TextInput;
use serde_json::{Map, Value};

use crate::models::{Project, User};

async fn create_project(context: &Context, data: Map<String, Value>) -> laravel::Result<Project> {
    CreateAction::<Project>::new()
        .authorize(|context: Context| async move {
            Ok(context.request().user::<User>().await?.is_some_and(|user| user.editor))
        })
        .schema([TextInput::new(Project::name).required(true)])
        .run_standalone(context, data)
        .await
}
```

Use `authorize()` to restrict who may run the action, since standalone actions don't inherit resource policies. For tenant-owned projects, [scope the model](../panels/tenancy#scoping-models-to-the-current-tenant) with `scope_model_to_tenant::<Project>()` and run the action in a verified tenant request.

To share an action across interfaces, register it with `actions()` and call `create.run(&projects, &context, data).await?` on that definition.
