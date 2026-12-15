---
title: Overview
---

## Adding actions to a schema

Use `Action` to name something the user can do. The name is the local schema key. Filament turns `viewProjects` into “View projects” unless you override `label()`. Use a unique key for each action at the same address.

```rust
use filament::Heroicon;
use filament::actions::Action;

Action::new("viewProjects")
    .link()
    .icon(Heroicon::ArrowRight)
    .url("/admin/projects")
```

An action draws its trigger as a button by default. `button()`, `link()`, `icon_button()` and `badge()` switch it to another kind without changing the operation. A direct link to a URL can look like a button. An icon button requires an icon and uses its label as its accessible name.

Settings that also present the action's modal, such as `label()`, `color()` and `icon()`, belong to the action. Settings that only change how the trigger is drawn belong to the trigger: pass a `Button`, `Link`, `IconButton` or `Badge` from `filament::schemas` to `trigger()`, or a closure that customizes the trigger the action ends up with. A closure can take any `Trigger`, or one kind such as `Link`, which fails the render if the action ends up with another:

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

An explicit trigger or shortcut wins over the default a slot, such as a field's hint, gives its actions, whatever order you call them in. Trigger callbacks run on whichever trigger wins, so they also customize that default. Passing a trigger to `trigger()` drops earlier callbacks. Inside an action group's dropdown, every action is drawn as a `DropdownItem`, and its callbacks receive that item.

Use `icon()` on an action, group or modal with a `Heroicon` such as `Heroicon::Trash` or `Heroicon::OutlinedTrash` for the outlined version. You can also pass an icon name as a string, such as `"heroicon-trash"`, or use `Heroicon` values in an expression.

Use `color()` on a button, link or icon button to choose a semantic color such as `Color::Danger`, a Tailwind palette such as `Color::Indigo`, or a [custom stylesheet color](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces) such as `Color::named("navy")`. Call `without_color()` to restore the default for that action. Keep the label meaningful without relying on color alone.

Use `column_span()` or `column_span_full()` to set the button's width in the [parent schema](../schemas/layouts#grid-column-spans). To arrange the modal content instead, pass a `Schema` with its own columns and gap to `schema()`.

<DynamicSetting language="rust" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

## Running a server action

Use a writing method to edit a draft without submitting or validating its surrounding form. Place this action inside a form with a `title` field:

```rust
use filament::Context;
use filament::schemas::Method;
use filament::actions::Action;
use serde::de::IgnoredAny;

Action::new("resetTitle")
    .requires_confirmation(true)
    .action(Method::write(|context: Context, _: IgnoredAny| async move {
        context.set("title", "Untitled");
        Ok(())
    }))
```

Writing methods run after pending field hooks. Outside a form there is no owner draft or implicit rerender of other components. `Method::new()` creates a reading method instead: state changes are discarded and hooks stay pending. Without an action form, the second parameter receives the method arguments deserialized into your type. Treat them as untrusted. Use `IgnoredAny` when you don't need them.

Authorize each operation on the server. Visibility and confirmation are not permission checks. A successful result, including `false`, is application data, not an automatic notification, redirect or rejection.

`action()`, `url()`, `submit()`, `submit_form()` and `close()` replace one another. `without_action()` clears the operation. An action's `schema()` opens in a modal rather than rendering alongside the button.

Use `arguments([("format", "csv")])` for public defaults. The browser sends them when opening a modal or calling the method. Read the actual arguments with `context.arguments()`. The caller can change or omit any of them. Never use them as proof of access.

To show notifications, set `success_notification_title()` or `failure_notification_title()`. To redirect after success, pass a trusted URL to `success_redirect_url()`. `failure_redirect_url()` redirects after a failure, but not after invalid input, so the user can correct it.

<DynamicSetting language="rust" methods="success_notification_title() failure_notification_title() success_redirect_url() failure_redirect_url()" expressions="browser" />

### Authorizing and controlling execution

Use `authorize()` to hide an unavailable action and reject attempts to call or open it. Check the current user and record on the server, not browser state. A denied action behaves like a missing component. Use `rate_limit()` with a trusted Laravel cache key. A fixed key shares a limit across users; use a callback returning a key based on the authenticated user's ID for a per-user limit.

```rust
use filament::Context;
use filament::schemas::Method;
use filament::actions::Action;
use laravel::rate_limit::Limit;
use serde::de::IgnoredAny;

Action::new("preview")
    .validate_parent_form(true)
    .rate_limit("reports:preview", Limit::per_minute(30))
    .before(|context: Context| async move {
        if context.get("status") == "archived" {
            return Err(context.halt());
        }
        Ok(())
    })
    .action(Method::write(|context: Context, _: IgnoredAny| async move {
        Ok(context.parent_data().cloned())
    }))
    .after(|context: Context| async move {
        context.set("status", "previewed");
        Ok(())
    })
```

Use `validate_parent_form(true)` only on a writing action (`Method::write()`) inside a form. Filament runs pending field hooks and fills defaults for any fields they reveal. It then validates and transforms the submission without saving or calling the form's submit handler. Invalid input halts the action and returns field errors to the owning form. Successful validation clears those errors. `context.parent_data()` contains the resulting data. `context.get()` still reads the draft.

If the action opens a confirmation or an editor, Filament runs pending field hooks and validates the owner **before opening**. Invalid input keeps you on the owning form. This check doesn't run the action, its `before()` or `after()` hooks, or consume its rate limit. Filament validates the current draft again when the action runs.

For nested actions, `context.ancestor_drafts()` returns snapshots of earlier surface owners, outermost first, excluding the current owner. These are **unvalidated drafts**, not submitted data. Use `context.get()` for the immediate owner.

For both direct actions and action forms, Filament checks the limit after validation and returns HTTP 429 when it is exceeded. `before()` runs before your method and `after()` only after it succeeds. Both hooks require an action handler. Put them on the action that runs the method, not on a button that only submits a form, opens a dialog, navigates or closes a dialog.

Return `Err(context.halt())` to stop and keep the dialog open or `Err(context.cancel())` to stop and dismiss it. Neither applies the action's draft changes or runs success effects.

With the `database` feature and a configured driver, `database_transaction(true)` wraps both hooks and the action in a Laravel transaction on the default connection. Errors, halts and cancellations roll it back. This does not undo external effects such as sending email or writes on other connections. Use Laravel's `db::after_commit()` for work that depends on a successful commit.

## Asking for confirmation

Use `requires_confirmation(true)` to ask before running an operation:

```rust
use filament::actions::Action;

Action::new("leaveEditor")
    .url("/admin/projects")
    .requires_confirmation(true)
```

Confirming follows the URL. Opening the default dialog sends no request unless you enable `validate_parent_form(true)` on a writing action. Cancelling sends no request. Confirmation doesn't replace server-side authorization.

To customize the dialog, pass a `Modal` to `modal()`. A configured modal opens by default, so you don't need `requires_confirmation(true)`:

```rust
use filament::Color;
use filament::actions::Action;
use filament::schemas::Modal;

Action::new("leaveEditor")
    .color(Color::Danger)
    .url("/admin/projects")
    .modal(Modal::new()
        .heading("Leave the editor?")
        .description("Unsaved changes will be lost.")
        .submit_action_label("Leave")
        .cancel_action_label("Keep editing"))
```

The default Confirm or Submit button inherits the opening action's color, including when the action collects form input. If you replace the footer, set the color on each footer action separately.

To ask only in certain cases, pass a condition to `requires_confirmation()`. You can customize the current dialog without replacing it by passing a closure to `modal()`. For example, inside a form with a `status` field:

```rust
use filament::expression::state;
use filament::actions::Action;
use filament::schemas::Modal;

Action::new("leaveEditor")
    .url("/admin/projects")
    .requires_confirmation(state("status").is("draft"))
    .modal(|modal: Modal| modal.heading("Leave this draft?"))
```

When the condition is false, the operation runs directly. `requires_confirmation(false)` skips confirmation without clearing the dialog settings. The condition only applies to simple operations. Read-only dialogs, action schemas and modals with a body or a form handoff always open.

<DynamicSetting language="rust" methods="requires_confirmation() heading() description() submit_action_label() cancel_action_label()" expressions="browser" />

Filament evaluates callbacks for these settings when rendering the owner, not when opening the dialog. Expressions follow browser edits. Prepared text is available even when the dialog is closed, so never include secrets.

## Collecting input before running an action

Give `Action::schema()` a fixed set of fields and use `Method::write()` to handle the submission. Filament creates an isolated form and opens it in a modal. You don't need to create a `Form` or `Modal` yourself.

Place this action inside a form with a `title` field. `fill_form()` copies the current title from the browser draft when the editor opens:

```rust
use filament::Context;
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
    .action(Method::write(|context: Context, data: Rename| async move {
        context.set("title", data.title);
        Ok(())
    }))
```

The handler receives validated, transformed data, **not method or opening arguments**. There is no direct method that skips validation. `context.get()`, `context.set()` and the subject refer to the immediate owner. A nested editor changes only its immediate parent draft; another handoff is needed to reach the original form.

If your handler adds repeater items to the owner, check the owner's item limit **before** writing to the database. Filament checks that limit after the action transaction ends. If the change exceeds the limit, the user can retry the edit and repeat the write. Alternatively, save in an explicit form's `submit_using()` and use `apply_using()` only to update the draft.

You can still use `modal()` to customize the dialog and its footer. Keep the form definition in one place: don't combine `Action::schema()` with `Modal::schema()`, `Modal::fill()` or `Modal::apply_using()`. Use an [explicit form](modals#editing-an-isolated-draft-in-a-modal) instead if you need persistence or multiple forms.

To [preview fields](../infolists/overview#showing-entries-alongside-fields) alongside the inputs, pass a `Schema` with `from_state(true)` to `schema()`. Its entries read the editor's draft, not the owner's. You can also bind a [subject](../infolists/overview#reading-a-subject-and-related-data) to the schema to display read-only values without adding them to the submitted data.

To load initial values on the server instead, pass a callback to `fill_form()`. Its result goes through the normal form fill conversions. The callback receives the opening owner's context, including the untrusted opening arguments in `context.arguments()`. Authorize access before loading records. The callback returns the same data as `Form::fill_using()`:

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
    .action(Method::write(|context: Context, data: Rename| async move {
        context.set("title", data.title);
        Ok(())
    }))
```

The form loads on opening by default. Keep the callback read-only because Filament can reconstruct the form on later requests. Each `fill_form()` call replaces the earlier bindings or callback without changing `schema()`. It requires an action schema and a writing method.

Without an operation, `Action::schema()` displays [read-only content](modals#showing-read-only-content) such as `Text` or `TextEntry`. Other operations, including reading methods, can't be combined with this shorthand.

## Opening another action after success

Call `context.replace_action()` with a sibling action's local key and a JSON object of opening arguments. This opens the next dialog without running its handler. For example, collect an email address and replace the editor with a read-only preview:

```rust
use filament::{Context, Heroicon};
use filament::forms::TextInput;
use filament::schemas::{Method, Modal, Text};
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
            .action(Method::write(|context: Context, data: Invitation| async move {
                context.replace_action("review", json!({"email": data.email}))?;
                Ok(())
            })),
        Action::new("review")
            .hidden_trigger(true)
            .modal(Modal::new()
                .heading("Invitation preview")
                .icon(Heroicon::Envelope)
                .schema(|context: Context| async move {
                    let email = context.arguments().get("email").and_then(Value::as_str).unwrap_or_default();
                    Ok(vec![Text::new(format!("Prepared for {email}")).into()])
                })),
    ])
```

Unlike `hidden(true)`, `hidden_trigger(true)` hides only the dialog's button. Use `hidden_trigger(false)` to restore it. Keep the preview lazy so its schema can read `context.arguments()` when it opens. These arguments pass through the browser, even when they came from validated data. Authorize the next action independently and check any record identifiers before loading data.

You can request a replacement in the handler or its `before()` or `after()` hook. Pass `json!({})` for no arguments. The last request applies only to that invocation. It doesn't change the result, skip hooks or interrupt a transaction. Errors, `halt()` and `cancel()` prevent replacement. A submitter with `reset_form_after_submit()` resets the editor instead of opening the next dialog.

You can also [open a surface from a custom component](../schemas/custom-components#owning-separately-mounted-content).

## Customizing repeater buttons

Each customization callback receives a fresh `Action` with the repeater operation already configured. A required action form validates that invocation only. Users can still change the draft in other ways, so enforce rules about the final collection when validating or persisting the surrounding form.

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

The available callbacks are `add_action()`, `add_between_action()`, `move_up_action()`, `move_down_action()`, `clone_action()` and `delete_action()`. All defaults use `Action`; item toolbar buttons use its `link()` presentation. Return the supplied action, or pass an async closure that also receives the `Context` to read item context or return another schema component. Replacing the component or its operation also replaces its default operation.

Calling a customization method again replaces its callback; passing `true` restores its default. Item callbacks run inside the item's state scope, while the add callback runs inside the repeater's scope. The repeater's capability settings still control which buttons appear, and its default operations recheck those settings and processing limits on the server. See [customizing the repeater item actions](../forms/repeater#customizing-the-repeater-item-actions) for reading item context in the callbacks.
