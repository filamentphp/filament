---
title: Testing actions
---

## Calling an action in a test

Pass the action's name to `call_action()` on a [page](overview). These examples use a project page where you've already signed in as a member of the `north` organization.

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn archive_project(client: &impl MakesHttpRequests) {
    page(client, "/workspace/north/projects/7").await
        .call_action("archive").await
        .assert_action_outcome("success")
        .assert_notified("Project archived")
        .assert_redirect("/workspace/north/projects");
}
```

Some actions redirect to an absolute URL, such as [the delete action](../actions/delete#redirecting-after-deletion) when it returns to the resource's list page. Pass the full URL to `assert_redirect()` or open the page with an absolute URL to check a path on the same origin.

## Passing arguments and filling a dialog

Use `arguments()` for the values passed to the action and `call_action_with_data()` for the fields in its dialog:

```rust
use filament::testing::{TestAction, page};
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn archive_from_review(client: &impl MakesHttpRequests) {
    let archive = TestAction::new("archive")
        .arguments(json!({"source": "review"}));

    page(client, "/workspace/north/projects/7").await
        .call_action_with_data(archive, json!({"reason": "Complete"})).await
        .assert_has_no_action_errors();
}
```

## Testing an action in a section

Pass a `TestAction` instead of a name to target a specific component. Use `.schema_component(true)` to search only within forms. If multiple forms contain a section with the same key, specify the form with `.schema("project")`.

```rust
use filament::testing::{TestAction, page};
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn archive_from_details(client: &impl MakesHttpRequests) {
    let archive = TestAction::new("archive")
        .schema_component("details")
        .arguments(json!({"source": "review"}));

    page(client, "/workspace/north/projects/7").await
        .assert_action_visible(&archive)
        .call_action_with_data(archive, json!({"reason": "Complete"})).await;
}
```

## Testing nested actions

Pass an array or vector to open each parent dialog before calling the last action. Dots in a name are literal, so `"edit.archive"` targets one action.

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn archive_from_editor(client: &impl MakesHttpRequests) {
    page(client, "/workspace/north/projects/7").await
        .call_action_with_data(["edit", "archive"], json!({"reason": "Complete"})).await
        .assert_action_mounted("edit")
        .unmount_action()
        .assert_no_action_mounted();
}
```

To check a nested action's properties, open its parent first with `.mount_action("edit").await`, then use `.assert_action_visible("archive")`. With both dialogs open, `.assert_action_mounted("archive")` checks the current dialog and `.assert_action_mounted(["edit", "archive"])` checks its parent too.

## Testing dialog validation

Use `mount_action()` to open the dialog. You can then check its fields and initial values with the [page assertions](overview). Mounting an action without a dialog runs it immediately.

Pass field names or exact validation messages to `assert_has_action_errors()`:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn validate_reason(client: &impl MakesHttpRequests) {
    page(client, "/workspace/north/projects/7").await
        .mount_action("archive").await
        .assert_form_field_exists("reason")
        .assert_schema_state_set(json!({"reason": "Complete"}))
        .fill_form(json!({"reason": ""})).await
        .call_mounted_action().await
        .assert_has_action_errors(json!(["reason"]))
        .assert_has_action_errors(json!({"reason": "The reason field is required."}))
        .assert_action_mounted("archive")
        .fill_form(json!({"reason": "Complete"})).await
        .call_mounted_action().await
        .assert_has_no_action_errors();
}
```

Use `fill_form_using()` to calculate changes from the current draft. To pass additional arguments on submission, use `call_mounted_action_with_arguments()`.

## Testing submit buttons

When a button submits a form, check the form's notifications, such as `Saved`. For a dialog's primary form, check the notifications of the action that opened the dialog instead.

Direct submissions don't accept action arguments. Test buttons that use `reset_form_after_submit()` in a browser. `call_action()` fails the test before submitting these forms.

## Checking action properties

Use `assert_action_exists_using()` with a closure to check the rendered properties. Use `assert_action_does_not_exist()` when the page omits an action entirely.

```rust
use filament::testing::page;
use filament::{Color, Heroicon};
use laravel::testing::MakesHttpRequests;

async fn check_actions(client: &impl MakesHttpRequests) {
    page(client, "/workspace/north/projects/7").await
        .assert_action_exists_using("archive", |props| props["label"] == "Archive")
        .assert_action_visible("archive")
        .assert_action_enabled("archive")
        .assert_action_disabled("publish")
        .assert_action_has_label("open", "Open project")
        .assert_action_has_icon("open", Heroicon::Eye)
        .assert_action_has_color("open", Color::Primary)
        .assert_action_has_url("open", "/projects/7")
        .assert_action_should_open_url_in_new_tab("open");
}
```

## Testing access

Calling an action sends a request as the signed-in user. For example, if the page hides `archive` from a viewer and the server returns a 404:

```rust
use filament::testing::{acting_as, page};
use laravel::Application;
use serde_json::json;

use crate::models::User;

async fn check_access(app: &Application, viewer: &User) {
    let client = acting_as(app, viewer);
    page(&client, "/workspace/north/projects/7").await
        .assert_action_hidden("archive")
        .call_action_with_data("archive", json!({"reason": "Complete"})).await
        .response.assert_not_found();
}
```

## Checking outcomes and notifications

Use `assert_action_outcome()` to check a reported outcome, such as `success`, `failure`, `partialSuccess` or `unknown`. Use `assert_action_halted()` to distinguish a halt from a validation error that also leaves the dialog open.

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn check_review(client: &impl MakesHttpRequests) {
    page(client, "/workspace/north/projects/7").await
        .call_action_with_data("archive", json!({"reason": "Review"})).await
        .assert_action_halted("archive")
        .assert_no_notifications();
}
```

`assert_notified()` and `assert_not_notified()` check the last action's notifications by title or by the entire popup except its ID. Check a notification with [actions](../10-notifications/01-overview.md#adding-actions-to-notifications) by its title. Use `assert_any_notification()` or `assert_no_notifications()` to check for any or none.

```rust
use filament::notifications::Notification;
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn check_notification(client: &impl MakesHttpRequests) {
    let archived = Notification::new()
        .title("Project archived")
        .success();

    page(client, "/workspace/north/projects/7").await
        .call_action_with_data("archive", json!({"reason": "Complete"})).await
        .assert_notified(archived);
}
```
