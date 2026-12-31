---
title: View action
---

## Viewing a record

Add `ViewAction` to a [resource](../resources/overview) record page. **View** links to the resource's `view` page. If you're already on a `ViewRecord` page or haven't registered one, Filament loads the record through the resource query, checks view access again and opens a modal.

```rust
use filament::Page;
use filament::actions::ViewAction;
use filament::forms::TextInput;
use filament::resources::Resource;

use crate::models::{Project, User};

fn projects() -> laravel::Result<Resource<Project, User>> {
    let projects = Resource::new(Project::query)
        .record_title_attribute(Project::name)
        .form([
            TextInput::new(Project::name),
            TextInput::new(Project::status),
        ]);

    let details = Page::route("/{record}")
        .header_actions([ViewAction::new()]);

    Ok(projects.pages([("details", details)]))
}
```

You may also use a [table row](../tables/actions) or a saved [subject](../forms/subjects) instead of the page's `{record}`.

Without a resource, use `ViewAction::new().record(project).schema([TextInput::new(Project::name)])`. You may also pass a callback returning a saved project to `record()`. Use `authorize()` to restrict access.

The modal displays the resource's infolist without form state. Actions in the infolist keep their own authorization.

If the infolist is empty, Filament displays the resource form with every field disabled. It never submits the form.

## Limiting the displayed attributes

Filament reads the attributes used by the schema, even when the table doesn't show them. An explicit `attributes()` list limits those reads. Model visibility and `readable()` still apply.

To apply an [attribute case's view permission](../resources/attributes#restricting-access-to-an-attribute), use `from_attribute()` on the field, entry or resource attribute. A matching name alone doesn't apply the case's permissions.

Allow related records with `relationships()`. If you set `attributes()`, include the related fields you want to display, such as `tasks.name` for a repeater or `tags.id` for a multiple select.

## Defining an infolist

Use `infolist()` on the resource to display [entries](../infolists/overview) instead of fields:

```rust
use filament::infolists::TextEntry;
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<Project, User>::new(Project::query)
    .infolist([
        TextEntry::new("name"),
        TextEntry::new("status")
            .badge(true),
    ])
```

Use `without_infolist()` to return to the resource form.

## Customizing the schema

Use `schema()` to override the resource schema for one action or `without_schema()` to restore it:

```rust
use filament::actions::ViewAction;
use filament::infolists::TextEntry;

ViewAction::new()
    .schema([
        TextEntry::new("name"),
        TextEntry::new("notes"),
    ])
```

<DynamicSetting language="rust" methods="schema()" expressions="none" />

Pass fields directly, without a separate `Form` component. If the schema contains fields, Filament disables the form and its actions.

## Customizing the data before displaying it

Use `mutate_record_data_using()` to change the displayed values without updating the record:

```rust
use filament::actions::ViewAction;

ViewAction::new()
    .mutate_record_data_using(|_, mut data| async move {
        if let Some(status) = data.get("status").and_then(|value| value.as_str()) {
            data.insert("status".to_owned(), status.to_uppercase().into());
        }
        Ok(data)
    })
```

Use `without_mutate_record_data_using()` to remove the callback. You may use `fill_form()` instead to supply the values yourself, or `without_fill_form()` to restore the normal fill.

Without an explicit `attributes()` list, you may add computed values under new keys such as `summary`. Neither method can restore excluded attributes.

## Offering an edit action

Register the [edit action](edit) as `edit` on the same resource to show it in the default modal footer. Filament checks the resource's [edit access](../resources/overview#checking-edit-access) before showing the action and again when opening it.

```rust
use filament::actions::{EditAction, ViewAction};
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<Project, User>::new(Project::query)
    .actions([&ViewAction::new(), &EditAction::new()])
```

On the resource list, **Edit** links to the [edit page](../resources/editing-records) if you registered one. Filament hides the link if the user can't access the page.

Without an edit page, **Edit** opens a second modal. Saving closes both dialogs. Cancelling **Edit** returns to **View**.

For a custom link, [customize the modal footer](modals#customizing-the-footer) and authorize the update at the destination too.
