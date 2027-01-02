---
title: Creating records
---

## Registering a create page

Register `CreateRecord` as `create` and place the resource's [create action](../actions/create) in the [list page](listing-records) header. **New project** now opens the resource form at `/admin/projects/create` instead of in a modal:

```rust
use filament::actions::CreateAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{CreateRecord, ListRecords};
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

    Ok(projects.pages([
        ("index", index),
        ("create", CreateRecord::route("/create")),
    ]))
}
```

`CreateRecord` uses the resource form without a separate action registration. If you register a [create action](../actions/create) named `create`, the page reuses its schema, hooks and settings. Use `pages()` because the form requires a signed-in user.

## Authorizing access

Filament checks the signed-in user's [resource access](overview#authorizing-resource-access) and `authorize_create_using()` before showing the link, opening the page or handling any component request, including submission. For [tenant-scoped resources](../panels/tenancy), Filament associates the new record with the current tenant.

## Customizing the creation process

Configure the action in `actions()` to [change validated data](../actions/create#customizing-data-before-saving), [replace the write](../actions/create#customizing-the-creation-process) or [run code after saving](../actions/create#lifecycle-hooks). To keep the draft open, [halt the action with a message](../actions/create#halting-the-creation-process).

Create pages don't support actions that require [approval](../actions/approvals).

## Retrying a submission safely

**Create** is disabled while a submission is in progress, so clicking it twice creates one record. To also create only one record when the same submission reaches the server twice, such as after a lost response, make the registered action `retryable(true)` and authorize reading its result:

```rust
use filament::actions::{CreateAction, ResultContext};

use crate::models::{Project, User};

CreateAction::<Project>::new()
    .retryable(true)
    .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor)
```

Add the [action receipt migration](../actions/overview#retrying-an-action-safely) and run `laravel migrate` first. The receipt must commit before the save, so don't wrap the request in a database transaction. In tests, use `db::migrate().await?` on a fresh database instead of `refresh_database()`. Resources that [write through a data source](data-sources#writing-through-a-source) can't use receipts.

## Redirecting after creation

By default, **Create** opens the new record's [edit page](editing-records) if it's registered as `edit` and the user can access it. Otherwise, **Create** returns to the list, as does **Cancel**, if the user can access the list page. Use `success_redirect_url()` on the registered action to choose another destination:

```rust
use filament::Context;
use filament::actions::CreateAction;
use laravel::OrAbort;

use crate::models::Project;

CreateAction::<Project>::new()
    .success_redirect_url(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        Ok(format!("/projects/{}", project.id))
    })
```

<DynamicSetting language="rust" methods="success_redirect_url()" expressions="server" />

Use `without_success_redirect_url()` to stay on the create page. The **Created** notification follows the redirect to a [same-origin page that renders Filament notifications](../../../ui/docs/notifications#navigating-between-pages). You may [customize or disable it](../actions/create#customizing-the-save-notification).

## Creating another record

**Create & create another** saves the record and resets the form without redirecting. Use `preserve_form_data_when_creating_another()` to carry values into the next draft:

```rust
use filament::actions::CreateAction;

use crate::models::Project;

CreateAction::<Project>::new()
    .preserve_form_data_when_creating_another([Project::status])
```

You may also [customize or disable the button](../actions/create#creating-another-record).

## Warning about unsaved changes

When the panel enables [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes), leaving the page with unsaved edits asks the user to confirm first. To turn this off for the page, use `unsaved_data_changes_alert(false)`:

```rust
use filament::resources::pages::CreateRecord;

CreateRecord::route("/create")
    .unsaved_data_changes_alert(false)
```

## Customizing the page content

Use `get_create_form_content_component()` to place the create form alongside other components in `content()`. A [retryable](#retrying-a-submission-safely) form requires a request ID, so it doesn't support `submit_directly()`:

```rust
use filament::resources::Resource;
use filament::resources::pages::{CreateRecord, Page};
use filament::schemas::Text;

use crate::models::{Project, User};

fn create_project(projects: &Resource<Project, User>) -> Page {
    CreateRecord::route("/create")
        .content((
            Text::new("You can invite your team after creating the project."),
            projects.get_create_form_content_component(),
        ))
}
```
