---
title: Modals
---

## Introduction

Pass a `Modal` to an action's `modal()` method to customize the dialog it opens before running:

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

A modal can also hold its own forms and [edit an isolated draft](#editing-an-isolated-draft-in-a-modal).

## Customizing a modal

Each `modal()` closure runs once, immediately as you build the action. It receives the current `Modal`, or a default one if none is configured. Repeated calls run in order: return the supplied modal with your changes to preserve other settings, or return a new `Modal` to replace it.

Passing a `Modal` directly also replaces the entire dialog. `without_modal()` clears it. Neither replacement nor clearing changes the action's operation, confirmation condition, schema or initial values. For example, `without_modal()` after `requires_confirmation(true)` restores the default confirmation.

On `Modal`, use `width()`, `alignment()`, `icon()` and `eyebrow()` to customize the presentation. Use `sticky_header()` or `sticky_footer()` for long content. `close_button()`, `close_by_clicking_away()`, `close_by_escaping()` and `autofocus()` control dismissal and initial focus:

```rust
use filament::{Alignment, Heroicon};
use filament::schemas::{Modal, ModalWidth};

Modal::new()
    .width(ModalWidth::Lg)
    .alignment(Alignment::Start)
    .sticky_header(true)
    .sticky_footer(true)
    .icon(Heroicon::Plus)
    .eyebrow("Team access")
    .heading("Invite member")
    .close_button(true)
    .close_by_clicking_away(false)
    .close_by_escaping(true)
    .autofocus(true)
```

Keep an accessible way to dismiss the dialog if you disable the close button, outside clicks or Escape. To allow a direct link, set `open_from_url(true)` on the opening action and use its absolute key, for example `?action=tools.invite`. Never put sensitive values in the URL.

<DynamicSetting language="rust" methods="width() alignment() sticky_header() sticky_footer() icon() eyebrow() close_button() close_by_clicking_away() close_by_escaping() autofocus() open_from_url()" expressions="browser" />

## Adding content to a confirmation

Use `Modal::schema()` to add read-only content before running the original operation. A modal with a body normally loads it when opened. Use `lazy(false)` to [preload the content](#preloading-modal-content) instead. A modal without a body opens without a preparation request unless you set `lazy(true)`.

```rust
use filament::{Alignment, Context};
use filament::schemas::{Method, Modal, Text};
use filament::actions::Action;
use serde::de::IgnoredAny;

Action::new("resetTitle")
    .action(Method::write(|context: Context, _: IgnoredAny| async move {
        context.set("title", "Untitled");
        Ok(())
    }))
    .modal(Modal::new()
        .heading("Reset the title?")
        .alignment(Alignment::Center)
        .lazy(false)
        .schema([Text::new("Your other unsaved fields will remain unchanged.")])
        .footer_actions([
            Action::new("keepTitle")
                .close(),
            Action::new("resetTitle")
                .submit(),
        ]))
```

In the body of a form, `submit()` submits the enclosing form. In a modal footer, `submit()` confirms the opening operation or submits the primary form created by `Action::schema()` with a writing method or selected by `apply_using()`. It never guesses which of several forms to submit.

## Editing an isolated draft in a modal

Use `Modal::schema()` for a dynamic layout, independent submissions or persistence. Unlike `Action::schema()`, it doesn't create a form for you. Wrap fields in an explicit `Form` and give each form its own key.

To pass a form's validated data back to the owner, use `Modal::apply_using()` instead of `Action::action()`. You can't configure both on the same action. This example targets the exact local key `editor`:

```rust
use filament::Context;
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::actions::Action;
use filament::schemas::Modal;
use serde::Deserialize;

#[derive(Deserialize)]
struct EditTitle {
    title: String,
}

Action::new("editTitle")
    .modal(Modal::new()
        .heading("Edit title")
        .fill("editor", [("title", state("title"))])
        .schema([Form::new("editor")
            .submit_action_label("")
            .schema([TextInput::new("title")
                .required(true)])])
        .apply_using("editor", |context: Context, data: EditTitle| async move {
            context.set("title", data.title);
            Ok(())
        }))
```

A nonempty body or schema callback defaults to lazy preparation. The callback receives a read-only owner context, including the opening arguments in `context.arguments()`. Opening doesn't flush pending owner hooks unless you enable `validate_parent_form(true)`. Capture values here for an explicit form's `fill_using()` if you need server-side transformations. Opening arguments are also available in mounted callbacks and the handoff; validate them before use. Keep schema and fill callbacks read-only because requests reconstruct the content.

`apply_using()` submits that form, including its pending hooks, validation and optional `submit_using()` or persistence, then runs the handoff in the owner. The handoff receives the transformed data. Use `submit_result_using()` instead of `submit_using()` to return a serializable result from a mounted form. `context.submit_result()` gives you that result, or `null` without one. Keep results safe for the browser. The explicit form's own callbacks use its state and subject, not the owner's.

Return `laravel::validation::InvalidInput` with [field errors](../forms/overview#returning-validation-errors-from-the-submit-handler) to reject a submission. For repeater items, use submitted positions, not browser keys. If the form only edits a draft, the handoff can return these errors so the user can correct the draft and try again. Filament discards the rejected changes to the owner's draft and any subject replacements.

There is no transaction spanning the form's save and the handoff. Filament cannot undo database writes, in-place mutations or other side effects. Authorize access before loading or writing records and enforce your application's conflict policy.

Once persistence, `submit_using()` or `submit_result_using()` succeeds, a rejected handoff reports the submitted form as saved without reloading. This applies even if the handoff returns `InvalidInput`, `halt()` or `cancel()`. A result that can't be serialized to JSON or an error rendering the owner after a successful write also requires a reload. Reload the page instead of retrying the submission, which could repeat the write.

`close()` dismisses only the current surface. `unsaved_changes_alert(true)` asks before discarding dirty drafts. Validation failures leave the draft open. A successful submission closes the modal unless you set `close_after_submit(false)`. If `apply_using()` selects a primary form, submitting any other form always leaves the modal open.

Forms using `ModelPersistence` reload saved records, including newly created related records, so another save can update the same rows. Other forms keep the normalized draft as a clean baseline without rerunning `fill_using()`.

Dismissal discards edits; reopening creates a fresh instance. Changing the modal's `key()` invalidates earlier instances. Dismissing or navigating away cannot undo server side effects.

### Customizing the footer

The default footer reserves the `submit` key for the primary action, even if you remove it. Give extra actions unique keys so pressing Enter never triggers an alternative submission.

The default footer offers Cancel and Confirm for confirmation, Cancel and Submit for an editor with a primary form, otherwise Close. On `Modal`, `submit_action_label()` and `cancel_action_label()` customize these labels in the opening action's state scope.

Use `cancel_action()` and `submit_action()` to customize the default actions. `extra_footer_actions()` replaces the actions between them:

```rust
use filament::Heroicon;
use filament::actions::Action;
use filament::schemas::Modal;

Modal::new()
    .cancel_action(|action: Action| action.link())
    .extra_footer_actions([
        Action::new("viewHistory")
            .url("/admin/history"),
    ])
    .submit_action(|action: Action| action.icon(Heroicon::ArrowRight))
```

Each callback receives a fresh `Action` and returns it or a replacement `Action`. The keys stay `cancel` and `submit`. Calling `label()` on a default action overrides its modal label. Pass `false` to remove the action. Keep the footer callbacks free of side effects: Filament can build the footer during schema validation and again when mounting it. Without a submit operation, the submit callback doesn't run.

To keep an editor open for another submission, call `reset_form_after_submit()` on a submit action. After success the browser restores the form's opening state. Pass the state paths to retain, or `[]` to reset every field.

Use `arguments()` on the submit action to pass options to the [form's submit handler](../forms/overview#submitting-a-form). Read them with `context.arguments()`. They override matching opening arguments for that submission and remain separate from validated fields. Treat them as untrusted input.

```rust
use filament::actions::Action;
use filament::schemas::Modal;

Modal::new()
    .extra_footer_actions([Action::new("another")
        .label("Invite and add another")
        .submit()
        .reset_form_after_submit(["role"])
        .arguments([("another", true)])])
```

`footer_actions()` replaces the entire footer with a fixed schema, ignoring extra actions and skipping both customization callbacks regardless of call order:

```rust
use filament::actions::Action;
use filament::schemas::Modal;

Modal::new()
    .footer_actions([
        Action::new("submit")
            .label("Apply title")
            .requires_confirmation(true)
            .submit_form("editor"),
        Action::new("discard")
            .close(),
    ])
```

`requires_confirmation(true)` opens a second modal before submitting `editor`. Cancelling the confirmation returns to the untouched draft. Confirming submits the editor and, by default, success closes both modals. A footer action with its own `action()` doesn't submit the editor: success closes its confirmation and leaves the editor open by default.

Use this footer with the explicit `editor` above. `submit_form()` targets the exact local form key, never an ancestor.

If you hide the form's built-in Save button with `submit_action_label("")`, give a submit action directly in the replacement footer the key `submit` to make it the Enter key target for that form. Filament doesn't infer an Enter target from other action names.

### Working with the parent draft

Actions and groups placed directly in `extra_footer_actions()` or `footer_actions()` share the modal's primary form. This doesn't automatically validate or submit it. For example, add this action to the title editor to validate the draft before asking for confirmation, then capitalize the title without submitting:

```rust
use filament::Context;
use filament::schemas::Method;
use filament::actions::Action;
use serde::de::IgnoredAny;

Action::new("capitalize")
    .requires_confirmation(true)
    .validate_parent_form(true)
    .action(Method::write(|context: Context, _: IgnoredAny| async move {
        let title = context.get_string("title").unwrap_or_default();
        context.set("title", title.to_uppercase());
        Ok(())
    }))
```

Use `parent_form("details.editor")` to choose a different form by its exact local key, including any layout prefix. Without a primary form, footer actions stay independent unless you name a form, even when the modal contains just one. Use `parent_form(false)` to opt out or `parent_form(true)` to restore inheritance. Set this on the outer `ActionGroup` for the entire group, not on its children. For a mix of actions and groups in `extra_footer_actions()`, use `ActionGroupItem` as in [grouping actions](grouping-actions).

`submit()`, `submit_form()` and `close()` don't inherit a draft. Neither do actions placed outside a form in the modal body. Reserve the `modalFooter` key in forms that own footer actions. The action above has the key `editor.modalFooter.capitalize` in the explicit editor but reads and writes `title` without a prefix.

### Cancelling parent actions

Use `cancel_parent_actions("editTitle")` on a nested action to discard drafts through the nearest ancestor whose **local action key** is `editTitle`, including that ancestor, after the nested action succeeds. If no ancestor matches, all ancestor drafts stay open. Pass `true` to cancel all ancestors or `false` to clear the setting. An empty key is invalid.

Put `cancel_parent_actions()` on the independent action that performs the work. You cannot combine it with `submit()`, `submit_form()`, `close()` or `url()`. A submit button delegates to another operation, which may still fail validation.

`cancel_parent_actions_on_close()` accepts the same targets but runs only when the user explicitly dismisses the nested modal, not when it closes after success. You can configure the two settings independently.

<Aside variant="danger">
Both settings discard the affected ancestor drafts without showing their unsaved changes alerts. Use them only when those edits should be lost.
</Aside>

### Showing read-only content

With no operation, `schema()` opens a read-only modal without a submit action:

```rust
use filament::schemas::{Modal, Text};
use filament::actions::Action;

Action::new("viewTerms")
    .modal(Modal::new()
        .heading("Payment terms")
        .lazy(false))
    .schema([Text::new("Invoices are due within 30 days.")])
```

### Preloading modal content

Use `lazy(false)` to serialize the baseline with the owner and open without a preparation request, as in the example above. This works for read-only content and editors alike.

Serialized content is exposed while closed and has no opening arguments during rendering. Use `lazy(true)` when arguments select a record or when you need fresh server data. Opening can be request-free; live fields, searches and submissions retain their usual requests.

### Initializing from the current owner draft

`Modal::fill()` takes a local form key (including any layout prefix), then its destination field paths. Call it once per form. `Action::fill_form()` takes just the field bindings. Use `state()` relative to the owner's container, or `filament::expression::value()` for literal JSON, including `null`. The browser captures the draft once on opening, including when preparation is pending. Later edits do not refill the editor.

Bindings overlay browser representations after normal preparation. They do not rerun server-side fill conversions, hooks or schema callbacks. Target editable leaf fields only, including existing collection descendants. Bindings cannot create rows, replace collections, change identities or populate hidden or disabled fields. The browser rejects an overlay that protects a target. Treat these values as untrusted: submission still restores protected state and validates the input.

### Presenting a slideover

Use `slide_over(true)` on `Modal` to open the dialog at the end edge of the screen: on the right in left-to-right layouts and on the left in right-to-left layouts. To slide in from the start edge instead, set `slide_over_position()`:

```rust
use filament::SlideOverPosition;
use filament::schemas::{Modal, Text};
use filament::actions::Action;

Action::new("deliveryDetails")
    .label("View delivery details")
    .modal(Modal::new()
        .slide_over(true)
        .slide_over_position(SlideOverPosition::Start)
        .heading("Delivery details"))
    .schema([Text::new("Delivery takes 3–5 working days.")])
```

A slideover works with the same confirmations, action forms and nested actions as a centered modal. Pass `false` to restore the centered presentation.

<DynamicSetting language="rust" methods="slide_over() slide_over_position()" expressions="browser" />
