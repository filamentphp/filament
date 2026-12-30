---
title: Viewing records
---

## Registering a view page

Register `ViewRecord` as `view` in `pages()` on your resource. Clicking a row on the [list page](listing-records) now opens a page such as `/admin/projects/1`:

```rust
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, ViewRecord};
use filament::tables::TextColumn;

use crate::models::{Project, User};

Resource::<Project, User>::new(Project::query)
    .record_title_attribute(Project::name)
    .form([
        TextInput::new(Project::name),
        TextInput::new(Project::status),
    ])
    .table(|table| table.columns([TextColumn::new(Project::name)]))
    .pages([
        ("index", ListRecords::route("/")),
        ("view", ViewRecord::route("/{record}")),
    ])
```

Use `record_title_attribute(Project::name)` to show the project name in the title and breadcrumbs. If the name is empty or unreadable, Filament uses the model label.

Use `projects.url().context(&context).page("view").record(&project).build()?` to link to the page. If the model uses a custom route key, include it in the resource's readable attributes so Filament can link to the record.

When you enable [global search](global-search), results open the view page by default. If the user can't access it, Filament tries the [edit page](editing-records).

An explicit [row action](../tables/actions#opening-an-action-when-a-row-is-clicked) or [record URL](../tables/overview#opening-records) takes precedence. Use `without_record_url()` to disable row navigation.

## Authorizing access

Filament checks [resource access](overview#authorizing-resource-access), page access and `authorize_record_using()` when opening the page and on every component request. A record outside the resource query or its configured tenant scope, or one the user can't view, returns a 404.

## Defining an infolist

Use `infolist()` on your resource to display [entries](../infolists/overview). The page and the [view action](../actions/view) share this schema and its [attribute restrictions](../actions/view#limiting-the-displayed-attributes):

```rust
use filament::infolists::TextEntry;
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<Project, User>::new(Project::query)
    .infolist([
        TextEntry::new(Project::name),
        TextEntry::new(Project::status)
            .badge(true),
    ])
```

The infolist reads the record directly, without form state. Authorize custom actions separately.

Use `without_infolist()` to remove the infolist. Without an infolist, Filament displays the resource form with every field disabled and no submit action.

## Customizing the page content

Use `content()` to replace the resource schema on this page only. If the schema includes form fields, even inside a dynamic layout, Filament displays it as a disabled form:

```rust
use filament::infolists::TextEntry;
use filament::resources::pages::ViewRecord;

use crate::models::Project;

ViewRecord::route("/{record}")
    .content([TextEntry::new(Project::name)])
```

## Creating another view page

You may register as many view pages as you want. Give each its own name and path, and pass its entries to `content()`:

```rust
use filament::infolists::TextEntry;
use filament::resources::Resource;
use filament::resources::pages::{ListRecords, ViewRecord};

use crate::models::{Project, User};

fn with_pages(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.pages([
        ("index", ListRecords::route("/")),
        ("view", ViewRecord::route("/{record}")),
        ("view-billing", ViewRecord::route("/{record}/billing")
            .content([
                TextEntry::new(Project::budget),
                TextEntry::new(Project::spent),
            ])),
    ])
}
```

## Customizing data before filling the form

Use `mutate_form_data_before_fill()` to change the displayed form data without saving it:

```rust
use filament::resources::pages::ViewRecord;

ViewRecord::route("/{record}")
    .mutate_form_data_before_fill(|_, mut data| async move {
        if let Some(status) = data.get("status").and_then(|value| value.as_str()) {
            data.insert("status".to_owned(), status.to_uppercase().into());
        }
        Ok(data)
    })
```

The hook receives readable data only and can't restore excluded attributes. Filament reapplies the transformation when a lazy or polling component reads the form.

Use `before_fill()` and `after_fill()` to run code when the form opens. Entry-only schemas skip all form hooks.

## Adding header actions

By default, the header links to the resource's [edit page](editing-records) if it exists and the user can update the record and access the page.

Use `header_actions()` to replace the default actions. Use `success_redirect_url()` to reload the saved record, title and available actions after a change. This resets local page state:

```rust
use filament::Context;
use filament::actions::Action;
use filament::resources::pages::ViewRecord;
use filament::schemas::Method;
use laravel::OrAbort;
use serde_json::Value;

use crate::models::{Project, User};

ViewRecord::route("/{record}").header_actions([
    Action::new("approve")
        .authorize(|context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let project = context.subject::<Project>()?.or_abort(404)?;
            context.resource::<Project, User>("projects")?.can_edit(&user, &project).await
        })
        .action(Method::write(|context, _: Value| async move {
            let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();
            project.update().status("approved").await?;
            Ok(())
        }))
        .success_redirect_url(|context: Context| async move {
            Ok(context.request().full_url())
        }),
])
```

<DynamicSetting language="rust" methods="success_redirect_url()" expressions="browser" />

Pass `Schema::default()` to `header_actions()` to remove all header actions.
