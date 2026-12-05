//! Schema components: sections, text, and custom components.

mod common;

use filament::forms::{Form, FormState, TextInput};
use filament::schema::{Component, Section, Text};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;

fn app(schema: Vec<Component>) -> Application {
    common::app([Panel::make("admin").pages([Page::make("home").schema(schema)])])
}

#[laravel::test]
async fn a_section_and_text_render_with_their_props() {
    let app = app(vec![
        Section::make("Welcome")
            .description("Start here.")
            .schema([Text::make("Hello")])
            .into(),
        Section::make("Empty").description("").into(),
    ]);

    app.get("/admin/home").await.assert_ok().assert_inertia().equals(
        "page.schema",
        json!([
            {
                "type": "section",
                "props": { "heading": "Welcome", "description": "Start here." },
                "schema": [{ "type": "text", "props": { "content": "Hello" } }],
            },
            { "type": "section", "props": { "heading": "Empty" } },
        ]),
    );
}

#[laravel::test]
async fn a_custom_component_renders_its_props_and_children() {
    let app = app(vec![
        Component::new("card", json!({ "tone": "info" })).schema([Text::make("Inside")]),
    ]);

    app.get("/admin/home").await.assert_inertia().equals(
        "page.schema.0",
        json!({
            "type": "card",
            "props": { "tone": "info" },
            "schema": [{ "type": "text", "props": { "content": "Inside" } }],
        }),
    );
}

#[laravel::test]
async fn a_custom_component_renders_its_props_for_each_request_and_form() {
    let greeting = || {
        Component::render_using("greeting", |context: Context, state: FormState| async move {
            Ok(json!({ "path": context.request().path(), "name": state.get("name") }))
        })
    };
    let app = app(vec![
        greeting(),
        Form::make("profile")
            .fill_using(|_| async { Ok(json!({ "name": "Ada" })) })
            .schema([TextInput::make("name").into(), greeting()])
            .into(),
    ]);

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0",
            json!({ "type": "greeting", "props": { "path": "/admin/home", "name": null } }),
        )
        .equals(
            "page.schema.1.schema.1.props",
            json!({ "path": "/admin/home", "name": "Ada" }),
        );
}

#[laravel::test]
async fn a_failing_custom_component_fails_the_page() {
    let app = app(vec![Component::render_using("broken", |_, _| async {
        Err::<(), _>(laravel::abort(503))
    })]);

    app.get("/admin/home").await.assert_status(503);
}

#[laravel::test]
async fn a_form_inside_a_custom_component_renders_and_submits() {
    let app = app(vec![
        Component::new("card", json!({})).schema([Form::make("profile").schema([TextInput::make("name").required()])]),
    ]);

    app.get("/admin/home")
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.type", "form")
        .equals("page.schema.0.schema.0.props.action", "/admin/home/forms/profile")
        .equals(
            "page.schema.0.schema.0.props.optionsUrl",
            "/admin/home/forms/profile/options",
        );

    app.post("/admin/home/forms/profile")
        .json(json!({ "name": "" }))
        .await
        .assert_invalid(&["name"]);
    app.post("/admin/home/forms/profile")
        .json(json!({ "name": "Ada" }))
        .await
        .assert_redirect();
}
