---
title: Actions
---

## Adding actions to a schema

Use `Action` to name something the user can do. The name is the local schema key. Filament turns `viewProjects` into “View projects” unless you override `label()`. Use a unique key for each action at the same address.

```rust
use filament::Heroicon;
use filament::schemas::Action;

Action::new("viewProjects")
    .link()
    .icon(Heroicon::ArrowRight)
    .url("/admin/projects")
```

`button()` (the default), `link()` and `icon_button()` replace the appearance without changing the operation. Navigation renders a link even when it looks like a button. An icon button requires an icon and uses its label as its accessible name.

Use `icon()` on an action, group or modal with a `Heroicon` such as `Heroicon::Trash` or `Heroicon::OutlinedTrash` for the outlined version. You can also pass an icon name as a string, such as `"heroicon-trash"`, or use `Heroicon` values in an expression.

Use `color()` on a button, link or icon button to choose a semantic color such as `Color::Danger`, a Tailwind palette such as `Color::Indigo`, or a [custom stylesheet color](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces) such as `Color::named("navy")`. Call `without_color()` to restore the default for that action. Keep the label meaningful without relying on color alone.

Use `column_span()` or `column_span_full()` to set the button's width in the [parent schema](overview#spanning-columns-at-different-widths). To arrange the modal content instead, pass a `Schema` with its own columns and gap to `schema()`.

<DynamicSetting language="rust" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

### Grouping actions

Use `ActionGroup` for a dropdown. Its key prefixes each child's address. Its `schema()` accepts only actions and groups. For a mixed list, convert the first item using `ActionGroupItem::from()` and the rest using `.into()`:

```rust
use filament::Heroicon;
use filament::schemas::{Action, ActionGroup, ActionGroupItem, ActionSize, IconPosition};

let help = Action::new("help")
    .size(ActionSize::Sm)
    .outlined(true)
    .badge("New")
    .icon(Heroicon::ArrowRight)
    .icon_position(IconPosition::After)
    .labeled_from(ActionSize::Md)
    .tooltip("View team help")
    .url("/help")
    .open_url_in_new_tab(true);

let more = ActionGroup::new("more")
    .schema([Action::new("home")
        .url("/")]);

ActionGroup::new("tools")
    .label("Team tools")
    .schema([ActionGroupItem::from(help), more.into()])
```

Use `button_group(true)` for adjacent buttons instead. Set `icon()` and `color()` on the group to style the trigger. `hidden()` and `disabled()` apply to the group and its children. On individual actions, use `key_bindings(["mod+i"])` for shortcuts and `extra_attributes([("data-testid", "invite")])` for additional attributes. Use `post_to_url(true)` for a POST destination instead of following a link. Authorize the destination itself.

<DynamicSetting language="rust" methods="size() outlined() badge() icon_position() labeled_from() tooltip() open_url_in_new_tab() post_to_url() key_bindings() extra_attributes() button_group()" expressions="browser" />

## Running a server action

Use a writing method to edit a draft without submitting or validating its surrounding form. Place this action inside a form with a `title` field:

```rust
use filament::Context;
use filament::schemas::{Action, Method};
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

Use `arguments([("format", "csv")])` for public defaults. The browser sends them when opening a modal or calling the method. Read the actual arguments with `context.arguments()`. The caller can change or omit any of them. Never use them as proof of access.

Use `success_notification_title()`, `failure_notification_title()`, `success_redirect_url()` and `dispatch()` to configure browser notifications, navigation and a success event. Use trusted URLs and event names.

<DynamicSetting language="rust" methods="success_notification_title() failure_notification_title() success_redirect_url() dispatch()" expressions="browser" />

### Controlling execution

Use `authorize()` to hide an unavailable action and reject attempts to call or open it. Check the current user and record on the server, not browser state. A denied action behaves like a missing component. Use `rate_limit()` with a trusted Laravel cache key. A fixed key shares a limit across users; use a callback returning a key based on the authenticated user's ID for a per-user limit.

```rust
use filament::Context;
use filament::schemas::{Action, Method};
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

In a nested editor, use `context.ancestor()` to read a detached snapshot of the next outer owner. Repeat it for deeper nesting. These drafts are untrusted.

For both direct actions and action forms, Filament checks the limit after validation and returns HTTP 429 when it is exceeded. `before()` runs before your method and `after()` only after it succeeds. Return `Err(context.halt())` to stop and keep the dialog open or `Err(context.cancel())` to stop and dismiss it. Neither applies the action's draft changes or runs success effects.

With the `database` feature and a configured driver, `database_transaction(true)` wraps both hooks and the action in a Laravel transaction on the default connection. Errors, halts and cancellations roll it back. This does not undo external effects such as sending email or writes on other connections. Use Laravel's `db::after_commit()` for work that depends on a successful commit.

## Asking for confirmation

Use `requires_confirmation(true)` to ask before running an operation. You can customize the dialog directly on the action:

```rust
use filament::Color;
use filament::schemas::Action;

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

Opening a default confirmation sends no request unless you enable `validate_parent_form(true)`. Cancelling sends no request. Confirming runs the operation, including navigation for a URL. Set `slide_over(true)` to display the same dialog at the end edge of the screen.

A configured modal opens by default. For a simple operation, `requires_confirmation(false)` skips the dialog without clearing its settings. To ask only for certain draft values, use an expression such as `requires_confirmation(state("title").is("Draft"))` with `filament::expression::state`. Filament ignores the condition for read-only dialogs, action schemas and modals with a body or a form handoff. These always open.

Use `modal()` for advanced settings. It replaces earlier modal settings; subsequent calls such as `modal_heading()` update that same modal. `modal(None)` clears those settings. Neither changes the confirmation condition, the action's own schema or its initial values.

Presentation callbacks run during owner rendering, not on opening. Expressions follow browser edits. Prepared text is available even when the dialog is closed, so never include secrets.

### Configuring the dialog

```rust
use filament::{Alignment, Heroicon};
use filament::schemas::{Modal, ModalWidth, SlideOverPosition};

Modal::new()
    .width(ModalWidth::Lg)
    .alignment(Alignment::Start)
    .slide_over(true)
    .slide_over_position(SlideOverPosition::Start)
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

<DynamicSetting language="rust" methods="width() alignment() slide_over_position() sticky_header() sticky_footer() icon() eyebrow() close_button() close_by_clicking_away() close_by_escaping() autofocus() open_from_url()" expressions="browser" />

## Collecting input before running an action

Combine a fixed `schema()` with a writing method to collect and validate input in an isolated draft. Use `fill_form()` to initialize selected fields from the current browser draft:

```rust
use filament::Context;
use filament::expression::state;
use filament::forms::TextInput;
use filament::schemas::{Action, Method, Modal};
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

To [preview fields](../infolists/overview#showing-a-form-summary) alongside the inputs, pass a `Schema` with `from_state(true)` to `schema()`. Its entries read the editor's draft, not the owner's. You can also bind a [subject](../infolists/overview#reading-structured-data) to the schema to display read-only values without adding them to the submitted data.

Without an operation, `schema()` displays read-only content such as `Text` or `TextEntry`. Other operations, including reading methods, can't be combined with this shorthand. Don't combine the action's `schema()` with a modal's own `schema()`, `fill()` or `apply_using()`.

### Loading initial values on the server

Use `fill_form_using()` when initial values need the normal form fill conversions. Its callback receives the opening owner's context, including the untrusted opening arguments in `context.arguments()`. Authorize access before loading records. The callback returns the same data as `Form::fill_using()`:

```rust
use filament::Context;
use filament::forms::TextInput;
use filament::schemas::{Action, Method};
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

## Opening another action after success

Call `context.replace_action()` with a sibling action's local key and a JSON object of opening arguments. This opens the next dialog without running its handler. For example, collect an email address and replace the editor with a read-only preview:

```rust
use filament::{Context, Heroicon};
use filament::forms::TextInput;
use filament::schemas::{Action, ActionGroup, Method, Modal, Text};
use serde::Deserialize;
use serde_json::{Value, json};

#[derive(Deserialize)]
struct Invitation {
    email: String,
}

ActionGroup::new("tools")
    .schema([
        Action::new("invite")
            .schema([TextInput::new("email")
                .email()
                .required(true)])
            .action(Method::write(|context: Context, data: Invitation| async move {
                context.replace_action("review", json!({"email": data.email}))?;
                Ok(())
            })),
        Action::new("review")
            .trigger(false)
            .modal(Modal::new()
                .heading("Invitation preview")
                .icon(Heroicon::Envelope)
                .schema(|context: Context| async move {
                    let email = context.arguments().get("email").and_then(Value::as_str).unwrap_or_default();
                    Ok(vec![Text::new(format!("Prepared for {email}")).into()])
                })),
    ])
```

Unlike `hidden(true)`, `trigger(false)` removes only the dialog's button. Use `trigger(true)` to restore it. Keep the preview lazy so its schema can read `context.arguments()` when it opens. These arguments pass through the browser, even when they came from validated data. Authorize the next action independently and check any record identifiers before loading data.

You can request a replacement in the handler or its `before()` or `after()` hook. Pass `json!({})` for no arguments. The last request applies only to that invocation. It doesn't change the result, skip hooks or interrupt a transaction. Errors, `halt()` and `cancel()` prevent replacement. A submitter with `create_another()` resets the editor instead of opening the next dialog.

## Editing an isolated draft in a modal

Use `Modal::schema()` for advanced layouts, independent submissions or persistence. Fields in a modal body must belong to a form. This example targets the exact local key `editor`:

```rust
use filament::Context;
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::schemas::{Action, Modal};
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

A nonempty body or schema callback defaults to lazy preparation. The callback receives a read-only owner context, including the opening arguments in `context.arguments()`. Opening doesn't flush pending owner hooks unless you enable `validate_parent_form(true)`. Capture values here for an explicit form's `fill_using()` if you need server-side transformations. Opening arguments are also available in mounted callbacks and the handoff; validate them before use. Keep schema and fill callbacks read-only because requests reconstruct the content.

Use `lazy(false)` to serialize the baseline with the owner and open without a preparation request. This also works for read-only content:

```rust
use filament::schemas::{Action, Modal, Text};

Action::new("viewTerms")
    .modal(Modal::new()
        .lazy(false))
    .modal_heading("Payment terms")
    .schema([Text::new("Invoices are due within 30 days.")])
```

Serialized content is exposed while closed and has no opening arguments during rendering. Use `lazy(true)` when arguments select a record or when you need fresh server data. Opening can be request-free; live fields, searches and submissions retain their usual requests.

### Customizing the footer

The default footer reserves the `submit` key for the primary action, even if you remove it. Give extra actions distinct keys so pressing Enter never triggers an alternative submission.

The default footer offers Cancel and Confirm for confirmation, Cancel and Apply for an editor with a primary form, otherwise Close. Use `cancel_action_using()` and `submit_action_using()` to customize the default actions. Return `Some(action)` to keep the action or `None` to remove it. `extra_footer_actions()` replaces the actions between them:

```rust
use filament::Heroicon;
use filament::schemas::{Action, Modal};

Modal::new()
    .cancel_action_using(|action| Some(action.link()))
    .extra_footer_actions([
        Action::new("viewHistory")
            .url("/admin/history"),
    ])
    .submit_action_using(|action| Some(action.icon(Heroicon::ArrowRight)))
```

On an `Action`, use `modal_cancel_action_using()`, `extra_modal_footer_actions()` and `modal_submit_action_using()` for the same settings. The default actions keep their `cancel` and `submit` keys. Use unique keys for extra actions. Calling `label()` on a default action overrides its modal label. For labels that depend on the opening action's state, use `cancel_action_label()` and `submit_action_label()` on the modal instead. Keep customization callbacks free of side effects: Filament can build the footer during schema validation and again when mounting it. Without a submit operation, the submit callback doesn't run.

`footer()` replaces the entire footer with a fixed schema, ignoring extra actions and skipping both customization callbacks regardless of call order:

```rust
use filament::schemas::{Action, Modal};

Modal::new()
    .footer([
        Action::new("applyTitle")
            .requires_confirmation(true)
            .submit_form("editor"),
        Action::new("discard")
            .close(),
    ])
```

`requires_confirmation(true)` opens a second modal before submitting `editor`. Cancelling the confirmation returns to the untouched draft. Confirming submits the editor and, by default, success closes both modals. A footer action with its own `action()` doesn't submit the editor: success closes its confirmation and leaves the editor open by default.

Use this footer with the explicit `editor` above. `submit_form()` targets the exact local form key, never an ancestor. `submit()` confirms the opening operation or submits the primary form created by `Action::schema()` with a writing method or selected by `apply_using()`. It doesn't guess which form to submit. Hide an internal Save button with `submit_action_label("")`.

`close()` dismisses only the current surface. `unsaved_changes_alert(true)` asks before discarding dirty drafts. Validation failures leave the draft open. Success closes it unless you set `close_after_submit(false)`. Forms using `ModelPersistence` reload saved records, including newly created related records, so another save can update the same rows. Other forms keep the normalized draft as a clean baseline without rerunning `fill_using()`.

Dismissal discards edits; reopening creates a fresh instance. Changing the modal's `key()` invalidates earlier instances. Dismissing or navigating away cannot undo server side effects.

### Using a modal draft in footer actions

Actions and groups placed directly in `extra_footer_actions()` or `footer()` share the modal's primary form. This doesn't automatically validate or submit it. For example, add this action to the title editor to validate the draft before asking for confirmation, then capitalize the title without submitting:

```rust
use filament::Context;
use filament::schemas::{Action, Method};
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

Use `parent_form("details.editor")` to choose a different form by its exact local key, including any layout prefix. Without a primary form, footer actions stay independent unless you name a form, even when the modal contains just one. Use `parent_form(false)` to opt out or `parent_form(true)` to restore inheritance. Set this on the outer `ActionGroup` for the entire group, not on its children. For a mix of actions and groups in `extra_footer_actions()`, use `ActionGroupItem` as in [grouping actions](#grouping-actions).

`submit()`, `submit_form()` and `close()` don't inherit a draft. Neither do actions placed outside a form in the modal body. Reserve the `modalFooter` key in forms that own footer actions. The action above has the key `editor.modalFooter.capitalize` in the explicit editor but reads and writes `title` without a prefix.

### Submitting another entry

Put `create_another()` on a submitter to reset the editor to opening values after success, retaining only the listed field paths. Pass `[]` to retain nothing. The submitter arguments override opening arguments for that submission. They remain separate from validated fields.

```rust
use filament::schemas::{Action, Modal};

Modal::new()
    .extra_footer_actions([Action::new("another")
        .label("Invite and add another")
        .submit()
        .create_another(["role"])
        .arguments([("another", true)])])
```

### Cancelling parent actions

Use `cancel_parent_actions("editTitle")` on a nested action to discard drafts through the nearest ancestor whose **local action key** is `editTitle`, including that ancestor, after the nested action succeeds. If no ancestor matches, all ancestor drafts stay open. Pass `true` to cancel all ancestors or `false` to clear the setting. An empty key is invalid.

Put `cancel_parent_actions()` on the independent action that performs the work. You cannot combine it with `submit()`, `submit_form()`, `close()` or `url()`. A submit button delegates to another operation, which may still fail validation.

`cancel_parent_actions_on_close()` accepts the same targets but runs only when the user explicitly dismisses the nested modal, not when it closes after success. You can configure the two settings independently.

<Aside variant="danger">
Both settings discard the affected ancestor drafts without showing their unsaved changes alerts. Use them only when those edits should be lost.
</Aside>

You can also [customize repeater buttons](../forms/repeater#customizing-repeater-buttons) or [open a surface from a custom component](custom-components#owning-separately-mounted-content).
