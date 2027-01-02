---
title: Overview
---

## Adding actions to a schema

You may also [run create, edit and delete actions directly on a data source](../resources/data-sources#running-an-action-without-a-resource), without a model or a registered resource.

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

Actions in field and entry content slots and hints default to small links. The same applies to section slots before and after the label and above and below the content. Action groups in these slots default to small icon buttons. A trigger you choose in these slots, such as `button()`, stays small unless you set its size.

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

An explicit trigger or shortcut overrides the default set by `default_trigger()`, and uses the default's size unless it sets its own. Passing a new trigger replaces any earlier callbacks.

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

## Refreshing a form

Use `refresh()` inside an edit form with [conflict protection](../forms/persistence#resolving-concurrent-edits) to load the latest values without submitting the form. Filament keeps the user's unsaved edits.

```rust
use filament::actions::Action;

Action::new("refresh")
    .refresh()
```

`refresh()` uses the enclosing form or the [primary modal form](modals#editing-an-isolated-draft-in-a-modal) selected with `apply_using()`. Otherwise, pass the form's full key on the current page or modal to `refresh_form()`, including any layout prefix:

```rust
use filament::actions::Action;

Action::new("refreshContact")
    .refresh_form("details.editor")
    .refresh_form_only(["email", "phone"])
```

`refresh_form_only()` selects state paths relative to the form, including their descendants. An empty list selects none.

Use `refresh_form_only()` alone to target the same form as `refresh()`, or call it after `refresh_form()` for a named form. Calling either `refresh()` or `refresh_form()` again resets the selection to all untouched fields.

The selection applies to editable fields. Filament still restores disabled and server-hidden fields from trusted values.

### Refreshing after a server action

Combine a refresh with a [server action](#running-a-server-action) to refresh only after the handler succeeds. This action normalizes the saved post title without replacing a title you've edited in the draft:

```rust
use filament::actions::Action;
use filament::persistence::Operation;
use filament::schemas::Method;
use laravel::OrAbort;
use serde::de::IgnoredAny;

use crate::models::{Post, authorize_post};

Action::new("normalizeTitle")
    .action(Method::write(|context, _: IgnoredAny| async move {
        authorize_post(context.clone(), Operation::Update).await?;
        let mut post = (*context.subject::<Post>()?.or_abort(404)?).clone();
        let title = post.title.split_whitespace().collect::<Vec<_>>().join(" ");
        post.update().title(title).await?;
        Ok(())
    }))
    .refresh_form_only(["title"])
```

If the refresh fails, **Try again** retries only the refresh, not the action. You can't combine a refresh with `submit()`, `submit_form()`, `close()` or `url()`.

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

`action()`, `url()`, `submit()` and `close()` replace one another. Use `without_action()` to clear the operation and any form refresh.

### Passing arguments

Use `arguments()` to set default arguments. Read them using `context.arguments()`.

The browser can change or omit any argument. Validate them separately from form data and check access to each requested record.

### Sending notifications and redirecting

Use `success_notification_title()` or `failure_notification_title()` to display a notification after the action runs. To add a body or change its appearance, [pass a notification](../notifications/overview#customizing-action-feedback).

To redirect with or without a notification, pass a trusted URL to `success_redirect_url()` or `failure_redirect_url()`. Validation errors leave the form open for corrections.

<DynamicSetting language="rust" methods="success_notification_title() failure_notification_title() success_redirect_url() failure_redirect_url()" expressions="browser" />

### Authorizing and controlling execution

Use `authorize()` to hide an action and prevent unauthorized requests. Check the current user and record on the server. Hiding a trigger alone doesn't authorize the operation.

Use `requires_enabled_owner(true)` to make all server methods, including opening a modal, return `404` when the action or a component around it is disabled. This also applies to read-only methods.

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

Pass a trusted cache key and a Laravel `Limit` to `rate_limit()`. Include the authenticated user's ID in the key for a per-user limit. For guests, include `context.request().ip_network()`, which counts an IPv6 `/64` network as one address, as in Laravel's own rate limits.

### Running code before or after an action

`before()` runs after validation and rate limiting. Use `after()` to extend an action without replacing its handler. It runs whenever the handler returns `Ok`, even if it reports a failure. Both hooks require a server handler.

Return `Err(context.halt())` to stop the action and keep the modal open, or `Err(context.cancel())` to dismiss it. Neither applies changes to the draft.

### Reporting the outcome of an action

Return `Ok(())` for success. Use `context.failure()` when nothing completed, `context.partial_success()` when some work completed and the rest failed, or `context.unknown()` when you can't confirm part or all of the work.

Pass the message you want the user to see. For example, pass an async `place_order()` function that saves the order before sending the receipt. Both actions receive the same `OrderResult`, but choose different messages for the customer and the support agent:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::Method;
use serde::Deserialize;

enum OrderResult {
    NotSaved,
    ReceiptSent,
    ReceiptNotSent,
    DeliveryUnknown,
}

#[derive(Deserialize)]
struct Recipient {
    email: String,
}

#[derive(Deserialize)]
struct Customer {
    customer_email: String,
}

fn order_actions<F>(place_order: fn(String) -> F) -> [Action; 2]
where
    F: Future<Output = OrderResult> + Send + 'static,
{
    [
        Action::new("checkout")
            .schema([TextInput::new("email")
                .required(true)])
            .action(Method::write(move |context, data: Recipient| async move {
                match place_order(data.email).await {
                    OrderResult::NotSaved => context.failure("Order not saved."),
                    OrderResult::ReceiptSent => context.success(),
                    OrderResult::ReceiptNotSent => context.partial_success("Order saved. Receipt not sent."),
                    OrderResult::DeliveryUnknown => context.unknown("Order saved. Receipt delivery unknown."),
                }
            })),
        Action::new("placeForCustomer")
            .schema([TextInput::new("customer_email")
                .required(true)])
            .action(Method::write(move |context, data: Customer| async move {
                match place_order(data.customer_email).await {
                    OrderResult::NotSaved => context.failure("No order was created for this customer."),
                    OrderResult::ReceiptSent => context.success(),
                    OrderResult::ReceiptNotSent => context.partial_success("Order saved. Contact the customer about their receipt."),
                    OrderResult::DeliveryUnknown => context.unknown("Order saved. Check the delivery log before contacting the customer."),
                }
            })),
    ]
}
```

Reporting an outcome doesn't stop the action or roll back its transaction. Filament uses the last outcome reported across `before()`, the handler and `after()`. Call `context.success()` to clear an earlier report.

If a callback returns `Err`, Filament handles the error instead. Otherwise, a final failure, partial success or unknown outcome shows the message in a [notification](../notifications/overview) and skips draft changes, configured notifications, redirects and action replacements.

If an outer transaction is still open, Filament replaces partial or uncertain feedback with a warning that the transaction hasn't committed yet.

Enable Filament's `database` feature to detect an outer Laravel transaction even when the action doesn't start its own.

After a direct writing action succeeds, Filament reports an unknown outcome if a form hook or an after-commit callback fails, or if Filament can't build the response.

Users can correct a failure. After partial success, an unknown outcome or a lost response to a write, Filament blocks the action until the page reloads.

When a built-in action, such as create, edit or attach, fails to write, Filament reports the error with `laravel::report()` and shows the action's failure message. In debug mode, the request fails instead, so you see the error. A data or constraint error from the database still shows the message, and a bulk action still shows each record's outcome.

### Associating errors with inputs

Return an `InvalidInput` to let the user correct the action's modal form or, for a direct writing action, the surrounding form. In the action, map an application error to one or more field state paths:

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

To mark a group, use the section's key relative to the form, such as `"delivery"` for `Section::new("Delivery").key("delivery")`. Choose a key that isn't a field state path.

For a message in the form summary alone, use a key such as `"order"` that doesn't match any field or group. Filament shows the first message for each field and lists each distinct message once in the summary.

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

To require someone else's decision before an action runs, see [approvals](approvals). Approval never replaces confirmation.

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

### Comparing choices in a modal

Use [radio cards](../forms/radio#displaying-options-as-cards) to compare two options. This action changes only the project's visibility in the surrounding draft. Canceling leaves the draft untouched.

```rust
use filament::actions::Action;
use filament::forms::Radio;
use filament::schemas::{Method, Modal};
use serde::Deserialize;

#[derive(Deserialize)]
struct Choice {
    visibility: String,
}

Action::new("chooseVisibility")
    .modal(Modal::new().submit_action_label("Apply"))
    .schema([Radio::new("visibility")
        .options([("team", "Team"), ("company", "Company")])
        .descriptions([
            ("team", "Only project members can read the brief."),
            ("company", "Everyone in your company can read the brief."),
        ])
        .cards(true)
        .required(true)])
    .action(Method::write(|context, data: Choice| async move {
        context.set("visibility", data.visibility);
        Ok(())
    }))
```

### Filling the form on the server

Pass a callback to `fill_form()` to supply trusted initial values. Filament applies the form's normal fill transformations:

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

Action::new("suggestTitle")
    .fill_form(|_: Context| async move {
        Ok(json!({"title": format!("Annual report {}", laravel::now().year())}))
    })
    .schema([TextInput::new("title")
        .required(true)])
    .action(Method::write(|context, data: Rename| async move {
        context.set("title", data.title);
        Ok(())
    }))
```

Keep the callback read-only since it may run again on later requests. Authorize access before loading records.

Don't return opening arguments or values from the surrounding draft in this callback. Use [a state expression](#collecting-input-before-running-an-action) to copy a draft value or [`fill_form_from_argument()`](#filling-a-form-from-an-argument) for browser input.

If the handler adds repeater items, check the parent's item limit **before writing to the database**. Filament checks the limit after the transaction ends, so retrying a rejected edit could repeat the write.

Without an operation, `schema()` displays [read-only content](modals#showing-read-only-content). For multiple forms or persistence, [define the forms on the modal](modals#editing-an-isolated-draft-in-a-modal) instead of combining the two schemas.

### Filling a form from an argument

Use `fill_form_from_argument()` when the browser supplies an object of initial values, such as a [custom block's settings](../forms/rich-editor#using-custom-blocks). It requires an action with its own `schema()` and a writing handler. You can't use it on create, edit or view record forms.

Pass the argument name, not its value:

```rust
use filament::actions::Action;
use filament::forms::TextInput;
use filament::schemas::Method;
use serde_json::Value;

Action::new("editBanner")
    .fill_form_from_argument("config")
    .schema([TextInput::new("heading")
        .required(true)])
    .action(Method::write(|_, data: Value| async move { Ok(data) }))
```

Filament treats the values as edits, including nested repeater rows. Server-hidden and disabled fields keep their server values. The form validates the edits on submit.

`fill_form_from_argument()` and `fill_form()` replace each other. Use `without_fill_form()` to clear the prefill.

## Sharing an action across interfaces

To reuse a project rename in a modal and an import, pass an async function to `handler()` and register the action on the [resource](../resources/overview). For a button that only opens a dialog, keep the action in the page schema.

Use the `User` type configured for your application's Laravel guard. This example assumes it has a verified `organization_id` and an `editor` flag:

```rust
use std::sync::Arc;

use filament::Subject;
use filament::actions::Action;
use filament::forms::TextInput;
use filament::resources::Resource;
use filament::schemas::Modal;
use laravel::validation::InvalidInput;
use serde::Deserialize;

use crate::models::{Project, User};

#[derive(Deserialize)]
struct Rename {
    name: String,
}

async fn rename_project(
    user: &User,
    mut project: Project,
    input: Rename,
) -> laravel::Result<Project> {
    if !user.editor {
        return Err(laravel::abort(403));
    }

    let name = input.name.trim();
    if name.is_empty() || name.chars().count() > 80 || name.eq_ignore_ascii_case("admin") {
        return Err(InvalidInput::new()
            .with("name", "Choose another name.")
            .into());
    }

    project.update().name(name).await?;
    Ok(project)
}

let rename = Action::new("rename")
    .schema([TextInput::new("name")
        .required(true)
        .max_length(80)])
    .handler(rename_project);

let projects = Arc::new(Resource::new(Project::query)
    .modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
    .actions([&rename]));

let rename_link = |subject: Subject| -> laravel::Result<Action> {
    Ok(rename.for_subject(&projects)?
        .subject(subject)
        .link()
        .modal(Modal::new()
            .heading("Rename project")))
};

let rename_from_row = async |user: &User, id: u64, display_name: String| {
    let input = Rename { name: display_name };

    rename.run(&projects, user, id, input).await
};
```

Keep the typed handle returned by `handler()`. Another handle with the same name won't match the registration. Filament loads a fresh model through the [resource query](../resources/overview#restricting-records) on every call.

Authorize the write and enforce application rules in the handler. List filters, read policies and readable attributes apply to reads, and the button's `authorize()` only applies to that interface.

### Placing a shared action in a schema

Use `rename.for_subject(&projects)?.link()` to place a copy in a schema with a `Project` [subject](../forms/subjects). The copy takes the record key from the subject, the signed-in user from the request and its input from the validated modal form.

`for_subject()` requires an `Arc` of the registered resource and an `Authenticatable` caller. You may pass the same `Arc` to `Panel::resources()`.

You may replace `schema()`, `modal()` or the trigger on each copy. For two copies in the same container, give the second a different key, such as `rename.for_subject(&projects)?.key("quickRename").link()`. This doesn't change the registered name.

For this rename, keep the `name` field. If the handler needs no input, use `without_schema()` and `without_fill_form()` to remove the form and its initial values. Without a form, Filament decodes an empty object as input, never the browser arguments.

Filament doesn't send the returned model to the browser.

Looking up a typed action by name copies only its settings. Filament rejects that copy in a schema unless you replace the operation. Use `rename.for_subject(&projects)?` to keep the handler.

For a different caller type or to [report an outcome](#reporting-the-outcome-of-an-action) based on the result, use `projects.action("rename")?.action(Method::write(...))` and call `run()` inside the callback.

You may also register an ordinary UI action alongside a typed handler with `actions([&rename, &preview])`. In that case, `projects.action("preview")?` keeps the UI callback.

`Method::write()` sends its return value to the browser. Return `Ok(())` instead of returning a private result.

### Running an action without a page

After validating an import row, pass the resource, verified caller, record key and mapped input to `run()`, as in `rename_from_row` above. In a job, verify the caller's access when the job runs.

`run()` returns the handler's result without running the modal schema, UI hooks, rate limit or UI transaction. Registration doesn't create a route unless you [expose the record action](../resources/api#exposing-a-record-action).

To [reject stale records](../resources/api#rejecting-stale-records), pass the record's `read_identifier` to `rename.run_with_read_identifier(&projects, user, id, input, identifier).await`. Read the record in the same caller, panel and tenant scope as the action. Outside a panel request, use an identifier issued outside a panel request.

The call returns the handler's native result. Check `error.is::<filament::actions::StaleRecord>()` for a stale identifier or a call to `run()` when the action requires an identifier. Unlike `protect_against_conflicts(true)`, this check doesn't merge drafts.

Direct calls don't run panel middleware or check [`can_access_panel()`](../panels/authentication). Enforce permissions that apply to every caller in the handler.

From a form's `submit_using()` callback, map the validated data in the same way and [map validation errors](#associating-errors-with-inputs) back to the form fields. For ordinary model edits, use [model persistence](../forms/persistence) instead.

### Retrying an action safely

If a caller loses the response to a refund, it can check the original result without issuing a second refund. Enable the `database` feature and run this optional application migration on the default connection before enabling retries:

```rust
use filament::actions::ActionReceipts;
use laravel::db::Transaction;

pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
    ActionReceipts::migrate(transaction).await
}
```

Use `retryable(true)` on a registered resource action and `authorize_result_using()` to check permission to read the result without running the handler. Filament separately rechecks any [approval requirement](approvals) on each attempt and result lookup:

```rust
use filament::actions::{Action, ResultContext};
use filament::resources::{Attribute, Resource};
use serde_json::{Map, json};

use crate::models::{Project, User};

async fn archive_project(user: &User, mut project: Project) -> laravel::Result<Project> {
    if !user.editor || project.status != "approved" {
        return Err(laravel::abort(403));
    }

    project.update().active(false).await?;
    Ok(project)
}

let archive = Action::new("archive")
    .retryable(true)
    .record_handler(archive_project)
    .authorize_result_using(|user: &User, context: ResultContext<'_, Project>| {
        user.editor && context.record.is_some_and(|project| project.status == "approved")
    })
    .result_data_using(|project| Map::from_iter([("active".to_owned(), json!(project.active))]));

let projects = Resource::new(Project::query)
    .modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
    .attributes([Attribute::new(Project::active)])
    .actions([&archive]);

let attempt = async |user: &User, id: u64, request_id: &str| {
    archive.attempt(&projects, user, id, request_id).await
};

let check = async |user: &User, request_id: &str| {
    archive.result(&projects, user, request_id).await
};
```

Keep authorization and application rules in the handler too. The guard receives the original `key`, the current scoped `record`, the `request_id` and the mapped `data` (the original `meta.input` for an [API attempt](../resources/api#checking-a-retryable-action), `None` for a result lookup). If the record is gone, the guard must explicitly allow access to return even the status.

`result_data_using()` selects the original values to save. For records, only attributes declared on the resource and still readable by the caller are returned. Omit it to save just the outcome.

Put correctable checks in the form or the side-effect-free guard, before Filament claims the request. Filament saves and replays `halt()` and `cancel()` only when returned from `before()`.

A stale read rejected before the handler starts leaves a `failure` receipt. Errors in the handler or `after()` leave the receipt `unknown`, since an external service may already have processed the request.

### Checking the original result

Generate a unique request ID **before** sending the request. Call `attempt()` with the same verified user, ID, target and input to retry, or `result()` to check the outcome without starting a write. For a handler with input, pass the mapped `Serialize` value immediately before the request ID.

Call `attempt()` outside a transaction. To check freshness, call `attempt_with_read_identifier()` with the original read identifier after the request ID. Filament checks freshness only for a new write.

Concurrent callers may see `unknown` until the first request finishes. Changing the action, target, input or read identifier requires a new ID. `run()` doesn't deduplicate requests.

Keep `authorize_result_using()` when you turn retries off with `retryable(false)` so callers can still check existing receipts. Registering a retryable handler without this guard panics. `is_retryable()` reports the flag alone.

The browser checks the receipt after losing a response to a retryable action. It never automatically repeats the write. Receipts don't expire. Deleting one allows the same request to run again.

Retry or read the result in the same panel and verified tenant context as the original request. Direct calls outside a panel have a separate scope, so reusing a panel request ID there can run the action again.

Receipts require a model-backed user. Keep user and tenant model table names, their identifiers and the panel ID stable across deployments. Changing them can make an old request look new.

### Preventing duplicate external effects

Only opt in if the external service can also prevent duplicates. Inside the handler, use `filament::actions::ActionReceipt::receipt_id()` as the provider's idempotency key on every delivery attempt. It returns `None` outside a claimed operation.

Save the server-issued receipt ID in a trusted, durable record **before** sending the request to the provider, outside any transaction that could roll back. The `id` returned to the caller is their request ID, not the provider key.

A database rollback can't undo an external refund. After verifying the provider's response, use the server-issued receipt ID and a confirmation reference to resolve an `unknown` outcome:

```rust
use filament::actions::ActionReceipts;

async fn confirm_refund(receipt_id: &str, reference: &str) -> laravel::Result<bool> {
    ActionReceipts::resolve(receipt_id, "success", reference).await
}
```

`resolve()` accepts `success`, `failure` or `partialSuccess` and returns `false` if the receipt is no longer unknown. Use `resolve_with_data()` with a fourth argument containing the verified result values to publish. Only call these methods from trusted server code.

### Running a record action without input

Use `Action::new("archive").record_handler(archive_project)` for a function taking `(&User, Project)`. With `handler()`, the second argument of a two-argument function is application input, not a model loaded by key.

Register both actions with `actions([&rename, &archive])`. Use `archive.for_subject(&projects)?` in a schema or `archive.run(&projects, &user, id).await?` without a page.

### Running an action on selected records

Use `select_records()` to choose records by key across pages. To select every matching record except a few, use `select_all_records()` with `except()` instead. Both accept the same `list()` and `filter()` calls as [resource pagination](../resources/overview).

```rust
use filament::actions::Action;
use filament::resources::filters::TextFilter;
use filament::resources::{Attribute, RecordList, Resource};

use crate::models::{Project, User};

async fn archive_project(user: &User, mut project: Project) -> laravel::Result<()> {
    if !user.editor {
        return Err(laravel::abort(403));
    }
    project.update().status("archived").await?;
    Ok(())
}

let archive = Action::new("archive")
    .record_handler(archive_project);
let projects = Resource::new(Project::query)
    .modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
    .attributes([Attribute::new(Project::status)])
    .list(RecordList::new()
        .filters([TextFilter::new(Project::status)]))
    .actions([&archive]);

let archive_projects = async |user: &User| {
    let selection = projects.select_records(user, [1, 8])
        .filter(Project::status, "open")
        .await?;

    archive.run_bulk(&projects, user, &selection).await
};
```

To archive all open projects except 3 and 5, use `projects.select_all_records(user).filter(Project::status, "open").except([3, 5]).await?` instead.

The selection holds the permitted keys in memory for the current `Authenticatable` caller, panel, tenant and resource instance. Filament doesn't persist it across requests. Never rebuild it on refresh, since that could include new matches.

If your interface applies new filters, clear the selection. Pass the current filters using `filter()` on `run_bulk()`, or `without_filters()` if they're empty, to reject a mismatch before writing.

Filament rechecks the list, record access and any required read identifier before calling your handler for each key. Enforce the permission to archive in the handler. For a handler with input, pass a `Clone` value as the fourth argument to `run_bulk()`.

#### Continuing after a failure

Each record runs in its own transaction in string key order. Call `run_bulk()` outside a transaction. By default, processing continues after a rejection and stops on a failure or uncertain outcome. To continue after a known failure too, chain `continue_using(|result| result.status != BulkStatus::Unknown)` before `.await`.

Each result contains a string `key` and a `status` from `filament::actions::BulkStatus`:

| Status | Meaning |
| --- | --- |
| `Completed` | The handler returned normally and the transaction committed. |
| `Rejected` | The record left the scope or failed an access, validation or freshness check. |
| `Failed` | The handler returned `Err(filament::actions::ActionFailed.into())` to signal a known failure and the transaction rolled back. |
| `Unknown` | Filament couldn't confirm the outcome, for example after losing a response from another service. |
| `Unattempted` | Processing stopped before reaching this record. |

Outside `run_bulk()`, an unhandled `ActionFailed` causes a server error on a page or in the API. Use `context.failure()` for page feedback without rolling back.

Stopping leaves earlier commits intact. A database rollback can't undo external effects. Check an unknown outcome before retrying.

#### Running one handler for the whole selection

Use `bulk_handler()` on a custom resource action to process up to 250 selected records in one database transaction. Filament passes the locked models to the handler once, as a `Vec`:

```rust
use filament::Context;
use filament::actions::{Action, ActionFailed};
use filament::resources::Resource;

use crate::models::{Project, User};

async fn settle_projects(_: &User, records: Vec<Project>) -> laravel::Result<()> {
    for mut project in records {
        if project.status != "paid" {
            return Err(ActionFailed.into());
        }

        project.update().status("settled").await?;
    }

    Ok(())
}

let settle = Action::new("settle")
    .authorize(|context: Context| async move {
        let user = context.request().user::<User>().await?;
        let project = context.subject::<Project>()?;

        Ok(user.zip(project).is_some_and(|(user, project)| {
            user.can_change_totals && user.organization_id == project.organization_id
        }))
    })
    .bulk_handler(settle_projects);
let projects = Resource::new(Project::query)
    .actions([&settle]);

let settle_selected = async |user: &User| {
    let selection = projects.select_records(user, [1, 8]).await?;

    settle.run_bulk(&projects, user, &selection).await
};
```

For every record, Filament checks the registered action's `authorize()` permission, record access, selection rules and any configured freshness or [approval](approvals#approving-an-action-on-selected-records) requirements. If one record fails a check, every key is `Rejected` and the handler doesn't run.

The handler may take shared input as a third argument. Return `Err(ActionFailed.into())` to roll back the whole selection and mark every key `Failed`. An uncertain outcome is `Unknown` for every key.

Call `run_bulk()` outside a transaction, without `continue_using()`. To keep a single-record handler, call `record_handler()` or `handler()` before `bulk_handler()`. Use `without_bulk_handler()` before registration to restore per-record processing.

### Registering an action without a record

Omit the model argument to receive the caller and optional input. You may register these actions on a resource or directly on a panel. For example, use your application's `async fn sync_catalogue(user: &User) -> laravel::Result<u64>` to authorize the user and return the number of updated products:

```rust
use filament::{Page, Panel};
use filament::actions::Action;

use crate::models::{User, sync_catalogue};

let sync = Action::new("sync")
    .handler(sync_catalogue);
let panel = Panel::new("staff")
    .actions([&sync]);

let catalogue = || -> laravel::Result<Page> {
    Ok(Page::new("catalogue")
        .content([sync.for_user(&panel)?]))
};

let sync_products = async |user: &User| sync.run(&panel, user).await;
```

For a handler that accepts input, use `sync.run(&panel, user, input).await?`. If you register `sync` on a resource instead, pass an `Arc` of that resource to `sync.for_user(&projects)?`. Both placements use the signed-in user and keep the result on the server.

Each call to `actions()` replaces the previous registration. Use unique, nonblank names. A button bound to a panel handler only runs on panels where that handler is still registered.

## Starting background work

Use `Action::accept()` inside a registered resource handler to return a receipt while a Laravel job finishes the work. Run the [receipt migration](#retrying-an-action-safely), configure a Laravel queue other than `sync` and start a worker. Bulk actions can't accept work, so `run_bulk()` reports a record whose handler calls `Action::accept()` as `BulkStatus::Unknown`.

```rust
use filament::actions::{Action, ActionReceipt, ResultContext};

use crate::models::{Project, User};

async fn start_project_sync(user: &User, project: Project) -> laravel::Result<ActionReceipt> {
    if !user.editor || project.organization_id != user.organization_id {
        return Err(laravel::abort(403));
    }

    let receipt = Action::accept().await?;
    SyncProject { receipt_id: receipt.id.clone() }.dispatch().await?;

    Ok(receipt)
}

let sync = Action::new("sync")
    .record_handler(start_project_sync)
    .authorize_result_using(|user: &User, context: ResultContext<'_, Project>| {
        context.record.is_some_and(|project| project.organization_id == user.organization_id)
    });
```

A popup says the work was accepted, instead of running success notifications or redirects. **Check status** reads the receipt without submitting the action again and shows the outcome in a popup. Laravel defers dispatch until the transaction commits. Accepting work doesn't enable retries.

### Reporting the result from a job

Call `accepted_identity()` with the job's receipt ID. It returns `None` once the work is no longer accepted. Reload the requester and check their current access before processing records. This example serves the `staff` panel without tenancy. For a tenant-aware panel, verify membership and scope the project lookup to `tenant_type` and `tenant_id`.

```rust
use filament::actions::ActionReceipts;
use laravel::queue::{Queueable, job};
use serde_json::{Map, json};

use crate::models::{Project, User};

#[derive(Queueable)]
struct SyncProject {
    receipt_id: String,
}

#[job(tries = 1)]
impl SyncProject {
    async fn handle(self) -> laravel::Result<()> {
        let id = &self.receipt_id;
        let Some(identity) = ActionReceipts::accepted_identity(id).await? else {
            return Ok(());
        };

        if identity.panel.as_deref() == Some("staff")
            && identity.tenant_id.is_none()
            && identity.requester_type == "users"
            && let Ok(requester) = identity.requester_id.parse::<u64>()
            && let Some(key) = identity.target.as_deref().and_then(|key| key.parse::<u64>().ok())
            && let Some(user) = User::find(requester).await?
            && let Some(project) = Project::find(key).await?
            && user.editor
            && user.organization_id == project.organization_id
        {
            // Synchronize the project here.

            let data = Map::from_iter([("name".to_owned(), json!(project.name))]);
            ActionReceipts::complete_with_data(id, &data).await?;
        } else {
            ActionReceipts::fail(id).await?;
        }

        Ok(())
    }

    async fn failed(self, _error: &laravel::Error) {
        if let Err(error) = ActionReceipts::unknown(&self.receipt_id).await {
            laravel::report(error);
        }
    }
}
```

Use `partial_success()` when some work committed and some failed. Each outcome has a `_with_data()` variant that publishes result values. For large imports, store counts and a reference to a private report instead of every row. Check access again before serving the file.

Only the first update to an accepted receipt returns `true`, which protects the result but not the job's side effects. Don't repeat uncertain work unless the operation itself is safe to retry. If you record history, identify the process separately from the person who requested the work.

To tell the requester when the work finishes, [send a database notification](../notifications/database-notifications#sending-notifications-from-a-background-job) after an update returns `true`.

### Checking background work

The page or modal receives `outcome: "accepted"`, `requestId` and a null `result`. The built-in **Check status** button calls `actionResult` with that `requestId` without resubmitting the action.

From Rust, keep the ID returned by `sync.run(&projects, &user, project_id).await?`. For a [retryable action](#retrying-an-action-safely), call `attempt()` instead. Repeating the same request doesn't dispatch a second job. The caller keeps its original request ID, while the job receives the server-issued ID from `Action::accept()`.

Call `sync.result(&projects, &user, request_id).await?` in the original requester's scope. Each read checks `authorize_result_using()` and current attribute access. [API callers](../resources/api#checking-background-work) can check the same receipt over HTTP.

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
