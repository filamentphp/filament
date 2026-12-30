---
title: Modals
---

## Introduction

An action can open a modal to ask for confirmation, display content or edit a draft. Pass a `Modal` to `modal()` to customize it:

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

To edit data in a modal, give a [writing action](overview#collecting-input-before-running-an-action) a `schema()`. For multiple forms or persistence, [define the forms on the modal](#editing-an-isolated-draft-in-a-modal) instead.

## Rendering a wizard in a modal

Use [`steps()`](../schemas/wizards#rendering-a-wizard-in-a-modal) instead of `schema()` to split the action form into steps and show the submit action only on the last one.

## Customizing a modal

Pass a callback to `modal()` to change the current modal without replacing its other settings. The callback runs when you configure the action:

```rust
use filament::expression::state;
use filament::actions::Action;
use filament::schemas::Modal;

Action::new("leaveEditor")
    .url("/admin/projects")
    .requires_confirmation(state("status").is("draft"))
    .modal(|modal: Modal| modal.heading("Leave this draft?"))
```

Passing a new modal replaces the previous one. Use `without_modal()` to clear the customization without removing the action's confirmation condition or form.

The browser receives the heading, description and labels even when the modal is closed. Don't include sensitive information in them.

<DynamicSetting language="rust" methods="requires_confirmation() heading() description() submit_action_label() cancel_action_label()" expressions="browser" />

### Changing the modal layout

Confirmations default to `md` and other modals to `4xl`. Confirmations and `xs` or `sm` modals center the heading and footer actions by default.

Use `width()` and `alignment()` to change the width and alignment. You may add an icon or text above the heading using `icon()` or `eyebrow()`.

For long content, use `sticky_header(true)` and `sticky_footer(true)` to keep the header and footer visible while scrolling.

```rust
use filament::{Alignment, Width};
use filament::schemas::Modal;

Modal::new()
    .width(Width::FiveExtraLarge)
    .alignment(Alignment::Start)
    .sticky_header(true)
    .sticky_footer(true)
```

<DynamicSetting language="rust" methods="width() alignment() sticky_header() sticky_footer() icon() eyebrow()" expressions="browser" />

### Closing the modal

Use `close_button(false)`, `close_by_clicking_away(false)` or `close_by_escaping(false)` to disable a dismissal method. Always provide a keyboard-accessible way to close the modal.

By default, the modal focuses the first input or the cancel action in a confirmation. Use `autofocus(false)` to focus the dialog instead.

<DynamicSetting language="rust" methods="close_button() close_by_clicking_away() close_by_escaping() autofocus()" expressions="browser" />

### Opening an action from a URL

Use `open_from_url(true)` on the action to open its modal by its name or full key, such as `?action=invite` or `?action=tools.invite`. To open a table row's action, pass its name and the record's key, such as `?tableAction=edit&tableActionRecord=42`. The link only opens the modal, and Filament checks access to the record and action first. Never put sensitive values in the URL.

The built-in create, edit and view actions open from a URL by default. To turn this off, call `open_from_url(false)` on the action you place, such as `projects.action("edit")?.open_from_url(false)`.

<DynamicSetting language="rust" methods="open_from_url()" expressions="browser" />

## Adding content to a confirmation

Use `schema()` on the modal to display read-only content before running the action. Filament loads the content when the modal opens unless you [preload it](#preloading-modal-content):

```rust
use filament::{Alignment, Context};
use filament::schemas::{Method, Modal, Text};
use filament::actions::Action;
use serde::de::IgnoredAny;

Action::new("resetTitle")
    .action(Method::write(|context, _: IgnoredAny| async move {
        context.set("title", "Untitled");
        Ok(())
    }))
    .modal(Modal::new()
        .heading("Reset the title?")
        .alignment(Alignment::Center)
        .lazy(false)
        .schema([Text::new("Your other unsaved fields will remain unchanged.")])
        .footer_actions([
            Action::new("resetTitle")
                .submit(),
            Action::new("keepTitle")
                .close(),
        ]))
```

In a confirmation footer, `submit()` runs the original action. In an editor, it submits the primary form.

## Editing an isolated draft in a modal

Use `schema()` on the modal to add one or more independent forms. Give each form a unique key and place its fields inside it.

To copy a form's validated data back to the surrounding draft, use `apply_using()` with the form's key instead of setting an operation on the opening action:

```rust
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
            .submit_action(false)
            .schema([TextInput::new("title")
                .required(true)])])
        .apply_using("editor", |context, data: EditTitle| async move {
            context.set("title", data.title);
            Ok(())
        }))
```

Place this action inside a form with a `title` field. The `editor` form has its own state and subject. Its callbacks can't read the surrounding form's fields directly.

Keep schema and fill callbacks read-only, since they may run again on later requests. Authorize access before loading records and validate opening arguments from the browser.

### Applying a form's data

Filament validates the selected form and runs its `submit_using()` callback or [model persistence](../forms/persistence) before calling `apply_using()`. The callback updates only the immediate parent draft, without submitting it.

You may return a serializable result from `submit_using()` instead of `()`, then read it using `context.submit_result()`. Return only results that are safe to send to the browser.

To reject a draft with [field errors](../forms/overview#returning-validation-errors-from-the-submit-handler), return `laravel::validation::InvalidInput` before saving it.

**Saving the form and applying its data are separate operations.** If applying the data fails after a successful save, reload the page instead of repeating the write.

### Keeping the modal open

Use `close_after_submit(false)` to keep the modal open after submission. If you select a primary form using `apply_using()`, submitting another form always leaves the modal open.

With model persistence, Filament reloads the saved record and its relationships. Otherwise, it keeps the submitted draft without running `fill_using()` again.

Closing the modal discards its draft, and changing the modal's `key()` replaces open instances.

### Asking before discarding edits

Use `unsaved_changes_alert(true)` to ask before closing the modal or leaving the page discards its edits:

```rust
use filament::actions::Action;
use filament::schemas::Modal;

Action::new("editTitle")
    .modal(Modal::new()
        .unsaved_changes_alert(true))
```

Without it, an open modal asks only before the user leaves the page, and only when [the panel enables unsaved changes alerts](../panels/overview#warning-about-unsaved-changes). Use `unsaved_changes_alert(false)` to never ask for this modal.

### Initializing from the current owner draft

Use `fill()` on the modal to copy values from the surrounding draft when the modal opens. Specify the form's full local key and map its field paths to expressions or literal values, as in the `editor` example above.

Expressions read the surrounding draft once, relative to the action's container. Pass values in the format the fields use in the browser. Filament doesn't rerun server-side fill transformations.

Target existing, editable fields only. Bindings can't create repeater items, replace collections or change item keys. A binding that hides or disables a target prevents the modal from opening.

## Customizing the footer

The default footer shows Confirm and Cancel for a confirmation, Submit and Cancel for a primary form, or Close for read-only content. Use `submit_action_label()` and `cancel_action_label()` to change the labels.

Define the primary action first. Filament reverses the row when you align it to the end, so the primary action stays at the outer edge.

Use `cancel_action()` and `submit_action()` to customize the buttons, or pass `false` to remove one. `extra_footer_actions()` inserts actions between them:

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

Each callback receives a fresh action. Setting `label()` on the action overrides the modal's label. The default footer reserves the `submit` key, even if you remove the submit button.

### Resetting the form after submission

Use `reset_form_after_submit()` on a submit action to restore the form's initial values after a successful submission. You may specify fields to retain, such as the selected role:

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

When the form opens for creation, resetting it lets you create another record. When it opens to edit an existing record with [conflict protection](../forms/persistence#resolving-concurrent-edits), Filament keeps the saved values instead of restoring the opening values.

The submit action's `arguments()` override matching opening arguments for that submission. Treat them as untrusted input, separate from validated form data.

### Replacing the footer

Use `footer_actions()` to replace the entire footer, including any extra actions. The default action callbacks no longer run:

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

`submit_form("editor")` targets the form named `editor` in this modal. Cancelling the confirmation leaves the draft open. `close()` dismisses only the current modal.

If you remove the form's Save button with `submit_action(false)`, give the replacement submit action the key `submit` so pressing Enter submits that form.

### Working with the parent draft

Actions and groups in the footer can edit the primary form's draft without submitting it. Use `validate_parent_form(true)` if the action requires valid input:

```rust
use filament::schemas::Method;
use filament::actions::Action;
use serde::de::IgnoredAny;

Action::new("capitalize")
    .requires_confirmation(true)
    .validate_parent_form(true)
    .action(Method::write(|context, _: IgnoredAny| async move {
        let title = context.get_string("title").unwrap_or_default();
        context.set("title", title.to_uppercase());
        Ok(())
    }))
```

Use `parent_form("details.editor")` to select another form by its full local key, including any layout prefix. Use `parent_form(false)` to run independently or `parent_form(true)` to restore the default.

For a group, select the form on the group itself. Without a primary form, footer actions are independent unless you select one. Reserve the `modalFooter` key in forms with footer actions.

### Cancelling parent actions

Use `cancel_parent_actions(true)` on a nested action to close all parent modals after it succeeds. **This discards their drafts without asking for confirmation**, even when unsaved changes alerts are enabled.

To stop at a particular parent, pass its local action key instead. Filament closes parents up to and including the nearest match. If the key doesn't match, all parents stay open.

Use `cancel_parent_actions_on_close(true)` to cancel parents only when the user dismisses the nested modal. Set these options on the action that performs the work, rather than a submit, close or URL button.

## Showing read-only content

Use `schema()` on an action without an operation to open a read-only modal with a Close button:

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

Use `lazy(false)` to load the content with the page instead of requesting it when the modal opens. The browser can read preloaded content even while the modal is closed.

Keep lazy loading enabled if you need fresh data or opening arguments. Preloading doesn't skip parent validation, live updates or submission requests.

## Presenting a slideover

Use `slide_over(true)` to slide the modal in from the right in left-to-right layouts or the left in right-to-left layouts. Its header and footer stay in view while the content scrolls, unless you pass `false` to `sticky_header()` or `sticky_footer()`. Use `slide_over_position(SlideOverPosition::Start)` to open it from the opposite side:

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

<DynamicSetting language="rust" methods="slide_over() slide_over_position()" expressions="browser" />

You may also [open a modal or slideover from a custom component](../schemas/custom-components#owning-separately-mounted-content).
