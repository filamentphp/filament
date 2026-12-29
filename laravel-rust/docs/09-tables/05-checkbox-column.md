---
title: Checkbox column
---

## Introduction

A checkbox column saves a boolean attribute as soon as you check or uncheck it. Filament refreshes just that row, keeping your page, sort order and filters:

```rust
use filament::tables::{CheckboxColumn, Table, TextColumn};

use crate::models::Project;

fn projects<A>(table: Table<A>) -> Table<A> {
    table.columns((
        TextColumn::new(Project::name),
        CheckboxColumn::new(Project::active),
    ))
}
```

Pass the model's typed column to save changes automatically. If you pass a string name instead, [provide a save callback](#customizing-how-the-value-is-saved).

Resource tables check the resource's edit permission for each record. On a [standalone query](overview#displaying-records-from-a-query), use `authorize()` to check who may update the model.

## Authorizing updates

Use `authorize()` to require additional permission. Filament disables the checkbox when access is denied and checks again before saving:

```rust
use filament::Context;
use filament::tables::CheckboxColumn;
use laravel::auth::Access;
use laravel::OrAbort;

use crate::models::{Project, User};

fn active<A>() -> CheckboxColumn<A> {
    CheckboxColumn::new(Project::active)
        .authorize(|context: Context| async move {
            let user = context.request().user::<User>().await?;

            Ok(Access::from(user.is_some_and(|user| user.editor)))
        })
        .disabled(|context: Context| async move {
            Ok(context.subject::<Project>()?.or_abort(404)?.status == "archived")
        })
}
```

You may also pass a fixed `bool` or `Access`. `without_authorize()` removes only the additional check. Sharing a resource's records across tenants doesn't bypass the panel's ownership checks for writes.

<DynamicSetting language="rust" methods="disabled()" expressions="server" />

## Building a column from an attribute

Use `CheckboxColumn::from_attribute()` to retain an [attribute's](../resources/attributes) label, fixed sorting setting, validation rules and view and update checks:

```rust
use filament::tables::CheckboxColumn;
use filament::{Attribute, Attributes, Context};
use laravel::auth::Access;
use laravel::OrAbort;

use crate::models::Project;

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum ProjectAttribute {
    Active,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new(Project::active)
            .label("Active project")
            .authorize_update(|context: Context| async move {
                let project = context.subject::<Project>()?.or_abort(404)?;

                Ok(Access::from(project.status != "archived"))
            })
    }
}

fn active<A>() -> CheckboxColumn<A> {
    CheckboxColumn::from_attribute(ProjectAttribute::Active)
}
```

`new()` does not inherit an attribute's authorization by name. With `from_attribute()`, a denied view check without a record hides the column. A denial for one record hides only its value. Both prevent updates.

## Validating changes

The checkbox uses the [checkbox field's](../forms/checkbox) boolean validation. Each `rules()` call adds to the existing [validation rules](../forms/validation):

```rust
use filament::tables::CheckboxColumn;
use laravel::validation::Rule;

use crate::models::Project;

fn active<A>() -> CheckboxColumn<A> {
    CheckboxColumn::new(Project::active)
        .rules([Rule::accepted().message("Keep the project active.")])
        .validation_attribute("project status")
        .validation_messages([("boolean", "Check the :attribute.")])
}
```

<DynamicSetting language="rust" methods="rules()" expressions="none" />

<DynamicSetting language="rust" methods="validation_attribute() validation_messages()" expressions="server" />

`without_validation_attribute()` restores the column label. Use `validation_messages()` for built-in checks and `Rule::message()` for rules you add.

## Customizing how the value is saved

Use `update_state_using()` to replace the default write. For a string name, calculated value, relationship, aggregate, [custom records](overview#supplying-your-own-records) or a query on a different database connection, provide this callback to enable editing and authorize any related writes yourself:

```rust
use filament::tables::CheckboxColumn;
use laravel::OrAbort;

use crate::models::Project;

fn active<A>() -> CheckboxColumn<A> {
    CheckboxColumn::new(Project::active)
        .update_state_using(|context, state| async move {
            let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();
            project.update().active(state).await
        })
}
```

For custom records, use `context.subject::<Record<String>>()` to access the row. Save the change in your data source so the refreshed row shows it, or return a `laravel::validation::InvalidInput` error to reject the change with a message.

`without_update_state_using()` restores the default behavior.

## Running code before and after saving

`before_state_updated()` runs after validation. `after_state_updated()` runs only if the save succeeds. Both receive the new boolean value:

```rust
use filament::tables::CheckboxColumn;
use laravel::OrAbort;

use crate::models::Project;

fn active<A>() -> CheckboxColumn<A> {
    CheckboxColumn::new(Project::active)
        .before_state_updated(|context, state| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            println!("Changing {} from {} to {state}", project.name, project.active);

            Ok(())
        })
        .after_state_updated(|context, state| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            println!("Saved {}: {state}", project.name);

            Ok(())
        })
}
```

Each hook replaces its previous callback. Use `without_before_state_updated()` or `without_after_state_updated()` to remove it.

## Adding a tooltip and HTML attributes

Use `tooltip()` to display a hint, `extra_attributes()` for the wrapper and `extra_input_attributes()` for the checkbox itself:

```rust
use filament::Context;
use filament::tables::CheckboxColumn;

use crate::models::Project;

fn active<A>() -> CheckboxColumn<A> {
    CheckboxColumn::new(Project::active)
        .tooltip(|context: Context| async move {
            Ok(if context.column_state() == true { "Deactivate" } else { "Activate" }.to_owned())
        })
        .extra_attributes([("class", "project-status")])
        .extra_input_attributes([("data-control", "active")])
}
```

<DynamicSetting language="rust" methods="tooltip() extra_attributes() extra_input_attributes() merge_extra_attributes() merge_extra_input_attributes()" expressions="server" />

Use `without_tooltip()` to remove the hint. Use `merge_extra_attributes()` or `merge_extra_input_attributes()` to add to previously configured attributes instead of replacing them.
