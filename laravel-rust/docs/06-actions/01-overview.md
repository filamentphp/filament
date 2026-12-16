---
title: Overview
---

## Adding actions to a schema

You may add an action to a schema to open a URL, run a server method or display a [modal](modals). Give each action a unique name within its container:

```rust
use filament::Heroicon;
use filament::actions::Action;

Action::new("viewProjects")
    .link()
    .icon(Heroicon::ArrowRight)
    .url("/admin/projects")
```

Filament uses the name to generate a label, such as “View projects” for `viewProjects`. You may customize it using `label()`.

## Choosing a trigger style

Actions appear as buttons by default. You may use `button()`, `link()`, `icon_button()` or `badge()` to choose a different style.

Actions in field and entry content slots and hints default to small links. The same applies to section slots before and after the label and above and below the content. Action groups in these slots default to small icon buttons.

To customize the trigger, pass a `Button`, `Link`, `IconButton` or `Badge` to `trigger()`. You may also pass a callback to customize the current trigger:

```rust
use filament::actions::Action;
use filament::schemas::{IconButton, Trigger};
use filament::{Color, Heroicon, Size};

Action::new("delete")
    .icon(Heroicon::Trash)
    .color(Color::Danger)
    .trigger(IconButton::new()
        .size(Size::Small)
        .tooltip("Delete this post"));

Action::new("archive")
    .link()
    .trigger(|trigger: Trigger| trigger.tooltip("Archive this post"));
```

An explicit trigger or shortcut overrides the default set by `default_trigger()`. Passing a new trigger replaces any earlier callbacks.

In a [dropdown](grouping-actions), the callback always receives a `DropdownItem`. Use `Trigger` for a callback that accepts any trigger.

### Setting an icon

Use `icon()` to display an [icon](../../../ui/docs/icons) beside the label, such as `Heroicon::Trash`. An icon button requires an icon and uses the label as its accessible name.

### Setting a color

Use `color()` on the action to set the color of its trigger and the default modal submit button. You may use a semantic color like `Color::Danger`, a palette like `Color::Indigo` or a [custom color](../../../ui/docs/colors#defining-stylesheet-values-and-surfaces).

Use `without_color()` to restore the default.

### Registering keybindings

Use `key_bindings(["alt+h"])` on the action to assign a keyboard shortcut. Avoid shortcuts used by browsers and assistive technology.

### Opening a URL

Use `open_url_in_new_tab(true)` with `url()` to open a new tab. To send a POST request to a URL on the same origin, use `post_to_url(true)`.

Use trusted URLs and authorize the destination route. Protect the route against cross-site request forgery.

<DynamicSetting language="rust" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

## Running a server action

Use `action()` with `Method::write()` to update a draft without submitting the surrounding form. For example, place this action inside a form with a `title` field:

```rust
use filament::schemas::Method;
use filament::actions::Action;
use serde::de::IgnoredAny;

Action::new("resetTitle")
    .requires_confirmation(true)
    .action(Method::write(|context, _: IgnoredAny| async move {
        context.set("title", "Untitled");
        Ok(())
    }))
```

Filament runs pending field hooks before a writing action. Use `Method::new()` for a read-only operation instead.

`action()`, `url()`, `submit()` and `close()` replace one another. Use `without_action()` to clear the operation.

### Passing arguments

Use `arguments()` to set default arguments. Read them using `context.arguments()`.

The browser can change or omit any argument. Validate them separately from form data and check access to each requested record.

### Sending notifications and redirecting

Use `success_notification_title()` or `failure_notification_title()` to display a notification after the action runs.

To redirect instead, pass a trusted URL to `success_redirect_url()` or `failure_redirect_url()`. Validation errors leave the form open for corrections.

<DynamicSetting language="rust" methods="success_notification_title() failure_notification_title() success_redirect_url() failure_redirect_url()" expressions="browser" />

### Authorizing and controlling execution

Use `authorize()` to hide an action and prevent unauthorized requests. Check the current user and record on the server. Hiding a trigger alone doesn't authorize the operation.

```rust
use crate::models::User;
use filament::Context;
use filament::schemas::Method;
use filament::actions::Action;
use laravel::rate_limit::Limit;
use serde::de::IgnoredAny;

Action::new("preview")
    .authorize(|context: Context| async move {
        Ok(context.request().user::<User>().await?.is_some())
    })
    .validate_parent_form(true)
    .rate_limit("reports:preview", Limit::per_minute(30))
    .before(|context| async move {
        if context.get("status") == "archived" {
            return Err(context.halt());
        }
        Ok(())
    })
    .action(Method::write(|context, _: IgnoredAny| async move {
        Ok(context.parent_data().cloned())
    }))
    .after(|context| async move {
        context.set("status", "previewed");
        Ok(())
    })
```

### Rate limiting actions

Pass a trusted cache key and a Laravel `Limit` to `rate_limit()`. Include the authenticated user's ID in the key for a per-user limit.

### Running code before or after an action

`before()` runs after validation and rate limiting. `after()` runs when the handler succeeds. Both hooks require a server handler set with `action()`.

Return `Err(context.halt())` to stop the action and keep the modal open, or `Err(context.cancel())` to dismiss it. Neither applies changes to the draft.

### Reporting the outcome of an action

Return `Ok(())` for success. Use `context.failure()` when nothing completed, `context.partial_success()` when some work completed and the rest failed, or `context.unknown()` when you can't confirm what happened.

Keep the result in your application and choose the message in each action. For example, pass an async `place_order()` function that saves the order before sending the receipt. A customer and a support agent can use the same operation:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::Method;
use serde::Deserialize;

enum PlaceOrderResult {
    NotSaved,
    ReceiptSent,
    ReceiptNotSent,
    DeliveryUnknown,
}

#[derive(Deserialize)]
struct Recipient {
    email: String,
}

fn order_actions<F>(place_order: fn(String) -> F) -> [Action; 2]
where
    F: Future<Output = PlaceOrderResult> + Send + 'static,
{
    [
        Action::new("checkout")
            .schema([TextInput::new("email")
                .required(true)])
            .action(Method::write(move |context, data: Recipient| async move {
                match place_order(data.email).await {
                    PlaceOrderResult::NotSaved => context.failure("Order not saved."),
                    PlaceOrderResult::ReceiptSent => context.success(),
                    PlaceOrderResult::ReceiptNotSent => context.partial_success("Order saved. Receipt not sent."),
                    PlaceOrderResult::DeliveryUnknown => context.unknown("Order saved. Receipt delivery unknown."),
                }
            })),
        Action::new("placeForCustomer")
            .schema([TextInput::new("email")
                .label("Customer email")
                .required(true)])
            .action(Method::write(move |context, data: Recipient| async move {
                match place_order(data.email).await {
                    PlaceOrderResult::NotSaved => context.failure("No order was created for this customer."),
                    PlaceOrderResult::ReceiptSent => context.success(),
                    PlaceOrderResult::ReceiptNotSent => context.partial_success("Order saved. Contact the customer about their receipt."),
                    PlaceOrderResult::DeliveryUnknown => context.unknown("Order saved. Check the delivery log before contacting the customer."),
                }
            })),
    ]
}
```

The last call in a handler or hook wins. `context.success()` clears earlier feedback. When the callback returns with a non-success outcome, Filament shows the message instead of running later hooks, applying draft changes, sending the configured notification, redirecting or replacing the action.

`failure()` rolls back the action's `database_transaction(true)` and allows corrections. `partial_success()` and `unknown()` commit that transaction and block the action until the page reloads.

Enable Filament's `database` feature if your application wraps the request in a Laravel transaction. While that transaction is open, Filament replaces partial or uncertain feedback with a warning that the transaction hasn't committed yet, even if the action doesn't start its own transaction.

### Associating errors with inputs

Return an `InvalidInput` to let the user correct the action's modal form or, for a direct writing action, the surrounding form. Use field state paths for individual inputs, a section's key relative to the form for a group, or an unmatched key for a message in the form summary alone:

```rust
use filament::actions::Action;
use filament::schemas::Method;
use laravel::validation::InvalidInput;
use serde::de::IgnoredAny;

Action::new("checkDelivery")
    .validate_parent_form(true)
    .action(Method::write(|context, _: IgnoredAny| async move {
        let data = context.parent_data().unwrap();
        let starts_at = data["starts_at"].as_str().unwrap_or_default();
        let ends_at = data["ends_at"].as_str().unwrap_or_default();
        if starts_at >= ends_at {
            return Err(InvalidInput::new()
                .with("starts_at", "Check the delivery window.")
                .with("ends_at", "Check the delivery window.")
                .into());
        }
        Ok(())
    }))
```

Use `"delivery"` to mark `Section::new("Delivery").key("delivery")` instead. Filament takes the first message for each field and removes duplicate messages from the summary.

For a repeater, use the draft item key in a direct action (`"items.abc.email"`) and the submitted index in a modal form (`"items.0.email"`).

### Using a database transaction

Use `database_transaction(true)` to wrap the handler and both hooks in a transaction. Enable the `database` feature and configure a driver. Errors, halting and cancelling roll back the transaction.

The transaction doesn't cover parent field hooks, a modal form's own persistence or external effects like sending email.

### Validating the parent form

Use `validate_parent_form(true)` on a writing action to validate the surrounding form without saving it. Filament validates before opening a modal and again when the action runs.

Read the validated, transformed values using `context.parent_data()`. For nested actions, `context.ancestor_drafts()` returns **unvalidated drafts** of earlier owners, outermost first.

## Asking for confirmation

Use `requires_confirmation(true)` to ask for confirmation before running an action:

```rust
use filament::actions::Action;

Action::new("leaveEditor")
    .url("/admin/projects")
    .requires_confirmation(true)
```

You may pass a condition to skip a simple confirmation. A modal with content or a form still opens. See [customizing a modal](modals#customizing-a-modal) to change the heading or buttons.

## Collecting input before running an action

Use `schema()` on a writing action to collect input in a modal. Filament creates the form and passes the validated data to the handler.

For example, use `fill_form()` to copy the current title from the surrounding form when the modal opens:

```rust
use filament::expression::state;
use filament::forms::TextInput;
use filament::schemas::Method;
use filament::actions::Action;
use serde::Deserialize;

#[derive(Deserialize)]
struct Rename {
    title: String,
}

Action::new("editTitle")
    .fill_form([("title", state("title"))])
    .schema([TextInput::new("title")
        .required(true)])
    .action(Method::write(|context, data: Rename| async move {
        context.set("title", data.title);
        Ok(())
    }))
```

`context.get()` and `context.set()` read and write the surrounding draft. To [preview fields](../infolists/overview#showing-entries-alongside-fields) in the editor, pass a schema with `from_state(true)` to `schema()`.

<DynamicSetting language="rust" methods="schema()" expressions="none" />

### Filling the form on the server

Pass a callback to `fill_form()` to apply the form's normal fill transformations instead of [copying browser values](modals#initializing-from-the-current-owner-draft):

```rust
use filament::Context;
use filament::forms::TextInput;
use filament::schemas::Method;
use filament::actions::Action;
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Rename {
    title: String,
}

Action::new("duplicateTitle")
    .fill_form(|context: Context| async move {
        let title = context.get_string("title").unwrap_or_default();
        Ok(json!({"title": format!("Copy of {title}")}))
    })
    .schema([TextInput::new("title")
        .required(true)])
    .action(Method::write(|context, data: Rename| async move {
        context.set("title", data.title);
        Ok(())
    }))
```

Keep the callback read-only since it may run again on later requests. Authorize access before loading records.

If the handler adds repeater items, check the parent's item limit **before writing to the database**. Filament checks the limit after the transaction ends, so retrying a rejected edit could repeat the write.

Without an operation, `schema()` displays [read-only content](modals#showing-read-only-content). For multiple forms or persistence, [define the forms on the modal](modals#editing-an-isolated-draft-in-a-modal) instead of combining the two schemas.

## Opening another action after success

Use `context.replace_action()` with a sibling action's key and opening arguments to open its modal without running its handler:

```rust
use filament::{Context, Heroicon};
use filament::forms::TextInput;
use filament::schemas::{Method, Modal};
use filament::actions::{Action, ActionGroup};
use serde::Deserialize;
use serde_json::{Value, json};

#[derive(Deserialize)]
struct Invitation {
    email: String,
}

ActionGroup::new("tools")
    .actions([
        Action::new("invite")
            .schema([TextInput::new("email")
                .email()
                .required(true)])
            .action(Method::write(|context, data: Invitation| async move {
                context.replace_action("review", json!({"email": data.email}))?;
                Ok(())
            })),
        Action::new("review")
            .hidden_trigger(true)
            .modal(Modal::new()
                .heading("Invitation preview")
                .icon(Heroicon::Envelope))
            .schema(|context: Context| async move {
                let email = context.arguments().get("email").and_then(Value::as_str).unwrap_or_default();
                Ok([format!("Prepared for {email}")])
            }),
    ])
```

Unlike `hidden(true)`, `hidden_trigger(true)` hides only the trigger. Keep the preview lazy so it can read the opening arguments. These pass through the browser, so authorize the next action independently.

You may request a replacement in the handler or either hook. Failure, halting or cancelling prevents replacement. `reset_form_after_submit()` takes precedence over a replacement.

## Customizing repeater buttons

The [repeater's action callbacks](../forms/repeater#customizing-the-repeater-item-actions) receive an action with its operation already configured:

```rust
use filament::Heroicon;
use filament::actions::Action;
use filament::schemas::Modal;
use filament::forms::{Repeater, TextInput};

Repeater::new("members")
    .add_action(|action: Action| {
        action
            .label("Invite member")
            .icon(Heroicon::Plus)
            .modal(Modal::new().heading("Add a member to this draft?"))
    })
    .move_up_action(|action: Action| action.icon_button().icon(Heroicon::ArrowUp))
    .schema([TextInput::new("name")])
```

Replacing the action or its handler also replaces the default operation. Pass `true` to restore the default.

Item callbacks run in the item's scope. The add action runs in the repeater's scope. Validate the final collection when submitting the form, since users can also change it without running the action.
