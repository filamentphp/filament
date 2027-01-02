---
title: Wizards
---

## Introduction

Use a `Wizard` to divide a [form](../forms/overview) into steps. **Next** validates the current step. **Previous** takes the user back without validating or clearing their changes:

```rust
use filament::forms::{Form, TextInput};
use filament::schemas::{Step, Wizard};

Form::new("order")
    .schema([Wizard::new([
        Step::new("Order")
            .schema([
                TextInput::new("reference")
                    .required(true),
            ]),
        Step::new("Delivery")
            .schema([
                TextInput::new("address")
                    .required(true),
            ]),
        Step::new("Billing")
            .schema([
                TextInput::new("billing_email")
                    .email()
                    .required(true),
            ]),
    ])])
```

Use a regular form, since [direct submission](../panels/pages#submitting-a-form-directly) disables the **Next** action. Pressing Enter in a text field activates **Next** or the last step's submit button.

Submitting validates all steps together. [Authorize the write](../security/authorizing-users) in your submit handler.

For an [action modal](#rendering-a-wizard-in-a-modal) or a [create page](#using-a-wizard-to-create-a-record), set `steps()` on the action instead.

## Rendering a submit button on the last step

Use `submit_action()` to show a [submit action](../actions/overview) on the last step. You can also use `cancel_action()` to show an action on the first step:

```rust
use filament::actions::Action;
use filament::forms::{Form, TextInput};
use filament::schemas::{Step, Wizard};

Form::new("order")
    .schema([Wizard::new([
        Step::new("Order")
            .schema([TextInput::new("reference")]),
        Step::new("Delivery")
            .schema([TextInput::new("address")]),
    ])
        .cancel_action(Action::new("cancel")
            .url("/admin/orders"))
        .submit_action(Action::new("placeOrder")
            .label("Place order")
            .submit())])
```

By default, the form's submit button is available on every step. Both methods also accept text, `HtmlString` or a schema. Text alone replaces the button without providing a way to submit. Use `without_submit_action()` or `without_cancel_action()` to remove the content.

## Setting a step icon

Use `icon()` to replace the step number with an [icon](primes#showing-an-icon):

```rust
use filament::Heroicon;
use filament::schemas::Step;

Step::new("Order")
    .icon(Heroicon::ShoppingBag)
```

<DynamicSetting language="rust" methods="icon()" expressions="browser" />

## Customizing the icon for completed steps

Use `completed_icon()` to replace the check mark:

```rust
use filament::Heroicon;
use filament::schemas::Step;

Step::new("Order")
    .completed_icon(Heroicon::HandThumbUp)
```

<DynamicSetting language="rust" methods="completed_icon()" expressions="browser" />

## Adding descriptions to steps

Use `description()` to add text below the step label:

```rust
use filament::schemas::Step;

Step::new("Order")
    .description("Review your basket")
```

Use `label()` to change a step's label or `hidden_label(true)` to hide it visually.

<DynamicSetting language="rust" methods="description() label() hidden_label()" expressions="browser" />

## Setting the default active step

Use `start_on_step()` to choose the initial step, counting visible steps from 1:

```rust
use filament::schemas::{Step, Wizard};

Wizard::new([Step::new("Order"), Step::new("Delivery")])
    .start_on_step(2)
```

<DynamicSetting language="rust" methods="start_on_step()" expressions="browser" />

## Allowing steps to be skipped

Use `skippable(true)` to let users move freely between steps. This also skips validation and step hooks on **Next**, but not validation on submit:

```rust
use filament::schemas::{Step, Wizard};

Wizard::new([Step::new("Order"), Step::new("Delivery")])
    .skippable(true)
```

<DynamicSetting language="rust" methods="skippable()" expressions="browser" />

## Persisting the current step in the URL's query string

Use `persist_step_in_query_string()` to store the current step's [absolute key](overview#setting-component-keys) in the `step` query parameter. To use a different parameter, call `persist_step_in_query_string_key()` instead:

```rust
use filament::schemas::{Step, Wizard};

Wizard::new([
    Step::new("Order").key("order"),
    Step::new("Delivery").key("delivery"),
])
    .key("checkout")
    .persist_step_in_query_string_key("stage")
```

Give each wizard its own parameter. Use explicit `key()` values if labels repeat or may change. Use `without_step_in_query_string()` to turn persistence off.

<DynamicSetting language="rust" methods="persist_step_in_query_string_key()" expressions="browser" />

## Step lifecycle hooks

Use `before_validation()` to run code just before **Next** validates a step. `after_validation()` runs only when the step passes:

```rust
use filament::forms::TextInput;
use filament::schemas::Step;

Step::new("Order")
    .schema([TextInput::new("reference")
        .required(true)])
    .before_validation(|context| async move {
        if let Some(reference) = context.get_string("reference") {
            context.set("reference", reference.trim());
        }
        Ok(())
    })
    .after_validation(|context| async move {
        if let Some(reference) = context.get_string("reference") {
            context.set("reference", reference.to_uppercase());
        }
        Ok(())
    })
```

Calling either method again replaces the hook. Use `without_before_validation()` or `without_after_validation()` to remove it.

Before validating the step, Filament converts values set by `before_validation()`, restores protected values and fills defaults for new fields.

You may also [validate part of a form from a custom writing method](custom-components#validating-part-of-a-form).

### Preventing the next step from being loaded

Return `Err(context.halt())` from either hook to keep the user on the current step:

```rust
use filament::schemas::Step;

Step::new("Order")
    .after_validation(|context| async move {
        if context.get("status") == "paused" {
            return Err(context.halt());
        }
        Ok(())
    })
```

## Using grid columns within a step

Use `columns()` to customize the [grid](layouts#grid-system) inside a step:

```rust
use filament::forms::TextInput;
use filament::schemas::Step;

Step::new("Delivery")
    .columns(2)
    .schema([TextInput::new("city"), TextInput::new("postcode")])
```

## Customizing the wizard header

Use `label()` to name the list of steps, `hidden_header(true)` to hide it or `contained(false)` to remove the surrounding card:

```rust
use filament::schemas::{Step, Wizard};

Wizard::new([Step::new("Order"), Step::new("Delivery")])
    .label("Checkout")
    .contained(false)
```

<DynamicSetting language="rust" methods="label() hidden_header() contained()" expressions="browser" />

## Customizing the wizard action objects

Use `next_action()` and `previous_action()` to customize the default [actions](../actions/overview):

```rust
use filament::actions::Action;
use filament::schemas::{Step, Wizard};

Wizard::new([Step::new("Order"), Step::new("Delivery")])
    .next_action(|action: Action| action.label("Continue to delivery"))
    .previous_action(|action: Action| action.label("Back to order"))
```

An async callback receives `Context` first, then `Action`. Use `without_next_action()` or `without_previous_action()` to restore the defaults.

## Changing the steps dynamically

`Wizard::new()` and `steps()` accept a callback that returns the steps for the current draft. Use `visible()` on a step to [show it conditionally](overview#hiding-components) without rebuilding the list:

```rust
use filament::Context;
use filament::forms::{TextInput, Toggle};
use filament::schemas::{Step, Wizard};

Wizard::new(|context: Context| async move {
    let mut steps = vec![Step::new("Order")
        .schema([Toggle::new("delivery")
            .live(true)])];

    if context.get("delivery") == true {
        steps.push(Step::new("Delivery")
            .schema([TextInput::new("address")
                .required(true)]));
    }

    steps.push(Step::new("Billing")
        .schema([TextInput::new("billing_email")]));
    Ok(steps)
})
```

## Lazy loading step content

Pass a [lazy-loaded schema](overview#lazy-loading-a-child-schema) to `schema()` to delay rendering the step content until the user reaches it:

```rust
use filament::Schema;
use filament::forms::TextInput;
use filament::schemas::Step;

Step::new("Delivery")
    .key("delivery")
    .schema(Schema::new([TextInput::new("address")])
        .lazy_loaded(true))
```

## Rendering a wizard in a modal

Use `steps()` instead of `schema()` on a [writing action](../actions/modals). The modal supplies the cancel and submit actions, and shows the submit action only on the last step:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::{Method, Step};
use serde::Deserialize;

#[derive(Deserialize)]
struct Invitation {
    email: String,
    role: String,
}

Action::new("invite")
    .steps([
        Step::new("Contact")
            .schema([TextInput::new("email")
                .email()
                .required(true)]),
        Step::new("Access")
            .schema([TextInput::new("role")
                .required(true)]),
    ])
    .modify_wizard_using(|wizard| wizard.label("Invitation"))
    .action(Method::write(|_, data: Invitation| async move {
        // Check permission to assign `data.role` before inviting `data.email`.
        Ok(())
    }))
```

Use `without_modify_wizard_using()` to remove the customization. Calling `schema()` after `steps()` replaces the wizard.

<DynamicSetting language="rust" methods="start_on_step() skippable_steps()" expressions="browser" />

Callbacks for `steps()`, `start_on_step()` and `skippable_steps()` receive a `Context` for the modal's draft.

## Using a wizard to create a record

Set `steps()` on the resource's [create action](../actions/create). Register a [create page](../resources/creating-records) to open the wizard on its own page instead of in a modal:

```rust
use filament::actions::CreateAction;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::resources::pages::CreateRecord;
use filament::schemas::Step;

use crate::models::{Project, User};

fn projects() -> Resource<Project, User> {
    let steps = [
        Step::new("Project")
            .schema([TextInput::new(Project::name)
                .required(true)]),
        Step::new("Publishing")
            .schema([TextInput::new(Project::status)
                .default("draft")]),
    ];
    let create = CreateAction::new()
        .steps(steps);

    Resource::new(Project::query)
        .actions([&create])
        .pages([("create", CreateRecord::route("/create"))])
}
```

To create only one record when the same submission arrives twice, make the create action [retryable](../resources/creating-records#retrying-a-submission-safely).

You may also use `steps()` on an [edit action](../actions/edit). Use `without_schema()` on either action to restore the resource's form.
