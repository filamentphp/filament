---
title: Editing records
---

## Registering an edit page

Define your fields in `form()` and add `EditRecord` to `pages()`. The `{record}` route parameter identifies the project to edit:

```rust
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{EditRecord, ListRecords};
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .record_title_attribute(Project::name)
    .form([
        TextInput::new(Project::name)
            .required(true),
    ])
    .table(|table| table.columns([TextColumn::new(Project::name)]))
    .pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit")),
    ])
```

`EditRecord` uses the resource form without a separate action registration. If you register an [edit action](../actions/edit) named `edit`, the page reuses its schema, hooks and settings.

Use `projects.url().context(&context).page("edit").record(&project).build()?` to link to the page. Filament uses the model's route key, which defaults to its primary key. For example, with `#[model(route_key = "slug")]`, pass the project or its slug.

Set `record_title_attribute(Project::name)` on the resource to show the project's name in the heading and browser title. If the title is empty or the attribute isn't readable, Filament uses the model label.

## Authorizing access

Filament resolves the record through the [resource query](overview#restricting-records) and [tenant scope](../panels/tenancy) on every request. Opening the page, running a header action and saving all require resource access, permission to view and [update the record](overview#checking-edit-access), and authorization to run the edit action.

Use `pages()` rather than `pages_from_extension()` because the edit form requires a signed-in user. You may further restrict access with `authorize()` on `EditAction` or `authorize_access()` on the page.

<DynamicSetting language="rust" methods="authorize()" expressions="server" />

## Customizing the saving process

Configure the `EditAction` registered in `actions()`, not the button that opens the page, to [change data before filling](../actions/edit#customizing-data-before-filling-the-form) or [saving](../actions/edit#customizing-data-before-saving), [replace the write](../actions/edit#customizing-the-saving-process), [run code after saving](../actions/edit#lifecycle-hooks) or [halt the save](../actions/edit#halting-the-saving-process).

**Save changes** (Ctrl+S or ⌘S) checks for [concurrent edits](../forms/persistence#resolving-concurrent-edits) before writing. If another user changed the same field, you can review both values before saving again.

## Redirecting after saving

By default, saving keeps the edit page open and shows a **Saved** notification. If the save changes the record's route key, Filament opens the new edit URL. If the user can no longer edit the saved record, Filament returns to the list when it's accessible. **Cancel** also returns to the list.

When saving only a section, Filament asks the user to reload instead of redirecting if the edit URL changes or the user loses access. This keeps unsaved changes in other sections on screen.

Use `success_redirect_url()` to redirect after saving, or `without_success_redirect_url()` to remove the redirect:

```rust
use filament::actions::EditAction;

use crate::models::Project;

EditAction::<Project>::new()
    .success_redirect_url("/admin/projects")
```

<DynamicSetting language="rust" methods="success_redirect_url()" expressions="server" />

You may also [customize or disable the notification](../actions/edit#customizing-the-save-notification).

## Adding header actions

Page actions receive the current record through `context.subject::<Project>()?`. Use `refresh_form("edit")` to reload untouched fields without replacing the user's edits:

```rust
use filament::actions::Action;
use filament::resources::pages::EditRecord;

EditRecord::route("/{record}/edit")
    .header_actions([
        Action::new("refresh")
            .label("Refresh")
            .refresh_form("edit"),
    ])
```

## Warning about unsaved changes

When the panel enables [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes), leaving the page with unsaved edits asks the user to confirm first. To turn this off for the page, use `unsaved_data_changes_alert(false)`:

```rust
use filament::resources::pages::EditRecord;

EditRecord::route("/{record}/edit")
    .unsaved_data_changes_alert(false)
```

## Customizing the page content

Use `get_edit_form_content_component()` to place the edit form alongside other components in `content()`:

```rust
use filament::resources::Resource;
use filament::resources::pages::{EditRecord, Page};
use filament::schemas::Text;

use crate::models::{Project, User};

fn edit_project(projects: &Resource<Project, User>) -> Page {
    EditRecord::route("/{record}/edit")
        .content((
            Text::new("The project name is visible to the whole team."),
            projects.get_edit_form_content_component(),
        ))
}
```

## Creating another edit page

One edit page may not be enough space for many fields. You may register as many edit pages as you want. Give each its own name and path, and pass its fields to `form()`:

```rust
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{EditRecord, ListRecords};

use crate::models::{Project, User};

fn with_pages(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.pages([
        ("index", ListRecords::route("/")),
        ("edit", EditRecord::route("/{record}/edit")),
        ("edit-billing", EditRecord::route("/{record}/edit/billing")
            .form([
                TextInput::new(Project::budget),
                TextInput::new(Project::spent),
            ])),
    ])
}
```

Saving the page writes only its own fields, using the same edit action, [authorization](#authorizing-access) and conflict checks as the main edit page. Without `form()`, or after `without_form()`, the page uses the edit action's form. A page with `form()` can't also set `content()`, so to place other components beside its fields, pass them to `schema()` on [`get_edit_form_content_component()`](#customizing-the-page-content) in `content()` instead.

Use `authorize_access()` to add a check for one page, such as a separate policy for billing details. It receives the record, as on [custom record pages](custom-pages#authorizing-access).
