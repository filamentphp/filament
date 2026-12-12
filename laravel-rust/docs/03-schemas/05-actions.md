---
title: Actions
---

## Adding actions to a schema

Use `Action` to name something the user can do. The name is the local schema key. Filament turns `viewProjects` into “View projects” unless you override `label()`. Use a unique key for each action at the same address.

```rust
use filament::schema::Action;

Action::new("viewProjects")
    .link()
    .icon("arrow-right")
    .url("/admin/projects")
```

`button()` (the default), `link()` and `icon_button()` replace the appearance without changing the operation. Navigation renders a link even when it looks like a button. An icon button requires an icon and uses its label as its accessible name. Supported icons are `plus`, `trash`, `copy`, `arrow-up`, `arrow-down`, `arrow-right` and `external-link`. Unknown icons fall back to visible label text.

Use `color()` on a button, link or icon button to choose a semantic color such as `Color::Danger`, a Tailwind palette such as `Color::Indigo`, or a [custom stylesheet color](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces) such as `Color::named("navy")`. Call `without_color()` to restore the default for that action. Keep the label meaningful without relying on color alone.

Use `column_span()` or `column_span_full()` to set the button's width in the [parent schema](overview#spanning-columns-at-different-widths). To arrange the modal content instead, pass a `Schema` with its own columns and gap to `schema()`.

<DynamicSetting language="rust" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

## Running a server action

Use a writing method to edit a draft without submitting or validating its surrounding form. Place this action inside a form with a `title` field:

```rust
use filament::Context;
use filament::schema::{Action, Method};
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

`action()`, `url()`, `submit()`, `submit_form()` and `close()` replace one another. `action(None)` clears the operation. An action's `schema()` opens in a modal rather than rendering alongside the button.

## Asking for confirmation

Use `requires_confirmation(true)` to ask before running an operation. You can customize the dialog directly on the action:

```rust
use filament::Color;
use filament::schema::Action;

Action::new("leaveEditor")
    .color(Color::Danger)
    .url("/admin/projects")
    .requires_confirmation(true)
    .modal_heading("Leave the editor?")
    .modal_description("Unsaved changes will be lost.")
    .modal_submit_action_label("Leave")
    .modal_cancel_action_label("Keep editing")
```

The default Confirm or Apply button inherits the opening action's color, including when the action collects form input. If you replace the footer, set the color on each footer action separately.

<DynamicSetting language="rust" methods="requires_confirmation() modal_heading() modal_description() modal_submit_action_label() modal_cancel_action_label() slide_over()" expressions="browser" />

Opening or cancelling a default confirmation sends no request. Confirming runs the operation, including navigation for a URL. Set `slide_over(true)` to display the same dialog at the end edge of the screen.

A configured modal opens by default. For a simple operation, `requires_confirmation(false)` skips the dialog without clearing its settings. To ask only for certain draft values, use an expression such as `requires_confirmation(state("title").is("Draft"))` with `filament::expression::state`. Filament ignores the condition for read-only dialogs, action schemas and modals with a body or a form handoff. These always open.

Use `modal()` for advanced settings. It replaces earlier modal settings; subsequent calls such as `modal_heading()` update that same modal. `modal(None)` clears those settings. Neither changes the confirmation condition, the action's own schema or its initial values.

Presentation callbacks run during owner rendering, not on opening. Expressions follow browser edits. Prepared text is available even when the dialog is closed, so never include secrets.

## Collecting input before running an action

Combine a fixed `schema()` with a writing method to collect and validate input in an isolated draft. Use `fill_form()` to initialize selected fields from the current browser draft:

```rust
use filament::Context;
use filament::expression::state;
use filament::forms::TextInput;
use filament::schema::{Action, Method, Modal};
use serde::Deserialize;

#[derive(Deserialize)]
struct Rename {
    title: String,
}

Action::new("editTitle")
    .fill_form([("title", state("title"))])
    .schema([TextInput::new("title")
        .required(true)])
    .modal(Modal::new()
        .lazy(false)
        .unsaved_changes_alert(true))
    .action(Method::write(|context: Context, data: Rename| async move {
        context.set("title", data.title);
        Ok(())
    }))
```

The handler now receives validated, transformed data, **not method or opening arguments**. There is no direct method that skips validation. `context.get()`, `context.set()` and the subject refer to the immediate owner. Place this example inside a form with a `title` field. A nested editor changes only its immediate parent draft; another handoff is needed to reach the original form.

Without an operation, `schema()` displays read-only content such as `Text`. Other operations, including reading methods, can't be combined with this shorthand. Don't combine the action's `schema()` with a modal's own `schema()`, `fill()` or `apply_using()`.

### Loading initial values on the server

Use `fill_form_using()` when initial values need the normal form fill conversions. Its callback receives the opening owner's context, including the untrusted opening arguments in `context.arguments()`. Authorize access before loading records. The callback returns the same data as `Form::fill_using()`:

```rust
use filament::Context;
use filament::forms::TextInput;
use filament::schema::{Action, Method};
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Rename {
    title: String,
}

Action::new("duplicateTitle")
    .fill_form_using(|context: Context| async move {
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

The form loads on opening by default. Keep the callback read-only because Filament can reconstruct the form on later requests. `fill_form_using()` and `fill_form()` replace one another without changing `schema()`. Both require an action schema and a writing method.

## Editing an isolated draft in a modal

Use `Modal::schema()` for advanced layouts, independent submissions or persistence. Fields in a modal body must belong to a form. This example targets the exact local key `editor`:

```rust
use filament::Context;
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::schema::{Action, Modal};
use serde::Deserialize;

#[derive(Deserialize)]
struct EditTitle {
    title: String,
}

Action::new("editTitle")
    .modal(Modal::new()
        .heading("Edit title")
        .fill([("editor", [("title", state("title"))])])
        .schema([Form::new("editor")
            .submit_action_label("")
            .schema([TextInput::new("title")
                .required(true)])])
        .apply_using("editor", |context: Context, data: EditTitle| async move {
            context.set("title", data.title);
            Ok(())
        }))
```

`apply_using()` submits that form, including its pending hooks, validation and optional `submit_using()` or persistence, then runs the handoff in the owner. The handoff receives the transformed data. Use `submit_result_using()` instead of `submit_using()` to return a serializable result from a mounted form. `context.submit_result()` gives you that result, or `null` without one. Keep results safe for the browser. The explicit form's own callbacks use its state and subject, not the owner's.

Return `laravel::validation::InvalidInput` with [field errors](../forms/overview#returning-validation-errors-from-the-submit-handler) to reject a submission. For repeater items, use submitted positions, not browser keys. Filament discards rejected handoff writes and subject replacements. It cannot undo in-place mutations, database writes or other side effects: there is no transaction spanning persistence and a later handoff. Authorize access before loading or writing records and enforce your application's conflict policy.

If a write succeeds but a later step fails, Filament reports that the submitted form was saved without reloading. This includes a denied handoff after saving, a result that can't be serialized to JSON, or an error rendering the owner. Reload the page before making more changes. Retrying could repeat the write. Returning `InvalidInput` to reject the handoff still shows validation errors.

### Initializing from the current owner draft

`Modal::fill()` maps local form keys (including any layout prefix) to destination field paths. `Action::fill_form()` takes just the inner bindings. Use `state()` relative to the owner's container, or `filament::expression::value()` for literal JSON, including `null`. The browser captures the draft once on opening, including when preparation is pending. Later edits do not refill the editor.

Bindings overlay browser representations after normal preparation. They do not rerun server-side fill conversions, hooks or schema callbacks. Target editable leaf fields only, including existing collection descendants. Bindings cannot create rows, replace collections, change identities or populate hidden or disabled fields. The browser rejects an overlay that protects a target. Treat these values as untrusted: submission still restores protected state and validates the input.

### Preparing content

A nonempty body or schema callback defaults to lazy preparation. The callback receives a read-only owner context, including the opening arguments in `context.arguments()`. Opening doesn't flush pending owner hooks. Capture values here for an explicit form's `fill_using()` if you need server-side transformations. Opening arguments are also available in mounted callbacks and the handoff; validate them before use. Keep schema and fill callbacks read-only because requests reconstruct the content.

Use `lazy(false)` to serialize the baseline with the owner and open without a preparation request. This also works for read-only content:

```rust
use filament::schema::{Action, Modal, Text};

Action::new("viewTerms")
    .modal(Modal::new()
        .lazy(false))
    .modal_heading("Payment terms")
    .schema([Text::new("Invoices are due within 30 days.")])
```

Serialized content is exposed while closed and has no opening arguments during rendering. Use `lazy(true)` when arguments select a record or when you need fresh server data. Opening can be request-free; live fields, searches and submissions retain their usual requests.

### Customizing the footer

The default footer offers Cancel and Confirm for confirmation, Cancel and Apply for an editor with a primary form, otherwise Close. Use `cancel_action_using()` and `submit_action_using()` to customize the default actions. Return `Some(action)` to keep the action or `None` to remove it. `extra_footer_actions()` replaces the actions between them:

```rust
use filament::schema::{Action, Modal};

Modal::new()
    .cancel_action_using(|action| Some(action.link()))
    .extra_footer_actions([
        Action::new("viewHistory")
            .url("/admin/history"),
    ])
    .submit_action_using(|action| Some(action.icon("arrow-right")))
```

On an `Action`, use `modal_cancel_action_using()`, `extra_modal_footer_actions()` and `modal_submit_action_using()` for the same settings. The default actions keep their `cancel` and `submit` keys. Use unique keys for extra actions. Calling `label()` on a default action overrides its modal label. For labels that depend on the opening action's state, use `cancel_action_label()` and `submit_action_label()` on the modal instead. Keep customization callbacks free of side effects: Filament can build the footer during schema validation and again when mounting it. Without a submit operation, the submit callback doesn't run.

`footer()` replaces the entire footer with a fixed schema, ignoring extra actions and skipping both customization callbacks regardless of call order:

```rust
use filament::schema::{Action, Modal};

Modal::new()
    .footer([
        Action::new("applyTitle")
            .requires_confirmation(true)
            .submit_form("editor"),
        Action::new("discard")
            .close(),
    ])
```

`requires_confirmation(true)` opens a second modal before submitting `editor`. Cancelling the confirmation returns to the untouched draft. Confirming submits the editor and, by default, success closes both modals. A footer action with its own `action()` instead runs independently: success closes its confirmation and leaves the editor open by default.

Use this footer with the explicit `editor` above. `submit_form()` targets the exact local form key, never an ancestor. `submit()` confirms the opening operation or submits the primary form created by `Action::schema()` with a writing method or selected by `apply_using()`. It doesn't guess which form to submit. Hide an internal Save button with `submit_action_label("")`. Ordinary body and footer actions outside a form don't share its draft.

`close()` dismisses only the current surface. `unsaved_changes_alert(true)` asks before discarding dirty drafts. Validation failures leave the draft open. Success closes it unless you set `close_after_submit(false)`. Forms using `ModelPersistence` reload saved records, including newly created related records, so another save can update the same rows. Other forms keep the normalized draft as a clean baseline without rerunning `fill_using()`.

Dismissal discards edits; reopening creates a fresh instance. Changing the modal's `key()` invalidates earlier instances. Dismissing or navigating away cannot undo server side effects.

### Cancelling parent actions

Use `cancel_parent_actions("editTitle")` on a nested action to discard drafts through the nearest ancestor whose **local action key** is `editTitle`, including that ancestor, after the nested action succeeds. If no ancestor matches, all ancestor drafts stay open. Pass `true` to cancel all ancestors or `false` to clear the setting. An empty key is invalid.

Put `cancel_parent_actions()` on the independent action that performs the work. You cannot combine it with `submit()`, `submit_form()`, `close()` or `url()`. A submit button delegates to another operation, which may still fail validation.

`cancel_parent_actions_on_close()` accepts the same targets but runs only when the user explicitly dismisses the nested modal, not when it closes after success. You can configure the two settings independently.

<Aside variant="danger">
Both settings discard the affected ancestor drafts without showing their unsaved changes alerts. Use them only when those edits should be lost.
</Aside>

You can also [customize repeater buttons](../forms/repeater#customizing-repeater-buttons) or [open a surface from a custom component](custom-components#owning-separately-mounted-content).
