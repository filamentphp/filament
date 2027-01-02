---
title: Testing pages and forms
---

## Opening a page

Use `page()` in a `#[laravel::test]` feature test. Pass the test client and the page URL, including the panel and [tenant](../panels/tenancy). These examples assume you've created a member of the `north` organization.

```rust
use filament::testing::{acting_as, page};
use laravel::testing::prelude::*;

use crate::models::User;

#[laravel::test]
async fn saves_a_project(app: Application) -> laravel::Result<()> {
    let member = User::query().filter(User::email.eq("member@example.com")).first_or_fail().await?;

    page(&acting_as(&app, &member), "/workspace/north/projects").await
        .assert_ok()
        .fill_form(json!({"name": "Launch", "brief.summary": "Open the pier"})).await
        .submit_form().await
        .assert_has_no_form_errors();

    app.assert_database_has("projects", json!({"name": "Launch"})).await;
    Ok(())
}
```

Filament uses Laravel's HTTP test client, so middleware, access checks and request limits still apply. Pass `&app` to visit as a guest, or use `acting_as()` to sign in for every request. Use `response` for Laravel assertions on the last request:

```rust
use filament::testing::{acting_as, page};
use laravel::Application;

use crate::models::User;

async fn check_access(app: &Application, member: &User) {
    let client = acting_as(app, member);
    page(&client, "/workspace/south/projects").await.response.assert_not_found();
}
```

If a request fails with a server error, the test fails at that step with the error's message.

## Filling a form

Use field names, including dotted paths for nested fields. `fill_form()` runs live updates as you fill editable fields. You can't fill hidden, disabled or read-only fields, file uploads or entire repeaters directly.

To calculate new values from the current state, use `fill_form_using()`. This example assumes the project is named `Launch`:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn rename_project(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .assert_schema_exists("project")
        .fill_form_using(|state| json!({"name": format!("{} II", state["name"].as_str().unwrap())})).await
        .assert_schema_state_set(json!({"name": "Launch II"}));
}
```

If the page has multiple forms, select one by key with `.form("project")` before filling or submitting it.

## Testing validation and redirects

Pass field names or exact validation messages to `assert_has_form_errors()`. Pass `json!([])` to check for any errors, or use `assert_has_no_form_errors()` to check for none and `assert_has_no_form_errors_for()` to check particular fields:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn validate_project(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .fill_form(json!({"name": "", "brief.summary": "Open the pier"})).await
        .submit_form().await
        .assert_has_form_errors(json!(["name"]))
        .assert_has_form_errors(json!({"name": "The project name field is required."}))
        .assert_has_no_form_errors_for(json!(["brief.summary"]));
}
```

For a form that redirects, chain `.assert_redirect("/admin")` after `.submit_form().await`. Use `.visit("/admin").await` to open another page in the same session.

## Testing fields and entries

Use a field's name or a component's `key()` to check its visibility and state. Closures passed to `assert_form_field_exists_using()` and `assert_schema_component_exists_using()` receive the rendered properties. For example:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;

async fn check_project(member: &impl MakesHttpRequests) {
    page(member, "/workspace/north/projects").await
        .assert_form_field_exists_using("name", |props| props["required"] == true)
        .assert_form_field_visible("name")
        .assert_form_field_enabled("name")
        .assert_form_field_disabled("owner")
        .assert_form_field_read_only("reference")
        .assert_form_field_hidden("internal_notes")
        .assert_schema_component_visible("details")
        .assert_schema_component_state_set("status", "Draft");
}
```

Use `assert_schema_component_hidden()` for a hidden component. If the server omits it entirely, use `assert_schema_component_does_not_exist()` or `assert_form_field_does_not_exist()` instead.

## Testing repeaters

Use zero-based positions in the current order. Positions shift when you remove an item. The project form starts with one task:

```rust
use filament::testing::page;
use laravel::testing::MakesHttpRequests;
use serde_json::json;

async fn edit_tasks(admin: &impl MakesHttpRequests) {
    page(admin, "/admin/projects").await
        .add_repeater_item("tasks").await
        .fill_form(json!({"tasks.1.name": "Review"})).await
        .remove_repeater_item("tasks", 0).await
        .assert_schema_state_set(json!({"tasks.0.name": "Review"}))
        .assert_form_field_does_not_exist("tasks.1.name");
}
```
