//! Schema components: sections, text, and custom components.

mod common;

use common::Submission;

use filament::forms::{Form, Repeater, Select, TextInput};
use filament::schema::{Component, Section, Text};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;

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
        Component::render_using("greeting", |context: Context| async move {
            Ok(json!({ "path": context.request().path(), "name": context.state().get("name") }))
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
    let app = app(vec![Component::render_using("broken", |_| async {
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
        .equals("page.schema.0.schema.0.key", "profile")
        .equals("page.methodsUrl", "/admin/home/methods");

    app.post("/admin/home/methods")
        .json(common::submit_to("profile", json!({ "name": "" })))
        .await
        .assert_errors(&["name"]);
    app.post("/admin/home/methods")
        .json(common::submit_to("profile", json!({ "name": "Ada" })))
        .await
        .assert_saved();
}

#[laravel::test]
async fn a_section_hides_or_disables_everything_inside_it() {
    let submitted = common::Submitted::default();
    let company = |context: Context| async move { Ok(context.get_string("type").as_deref() == Some("company")) };
    let app = common::app([Panel::make("admin").pages([Page::make("settings").schema([
        Component::from(
            submitted
                .form()
                .fill_using(|_| async { Ok(json!({ "plan": "free" })) })
                .schema([
                    Component::from(
                        Select::make("type")
                            .options([("person", "Person"), ("company", "Company")])
                            .default("person"),
                    ),
                    Component::from(Section::make("Company").key("company").visible_using(company).schema([
                        Component::from(TextInput::make("vat").required()),
                        Component::from(Repeater::make("directors").required().schema([TextInput::make("name")])),
                    ])),
                    Component::from(Section::make("Billing").disabled().schema([
                        Component::from(TextInput::make("plan")),
                        Component::from(Repeater::make("seats").schema([TextInput::make("email")])),
                    ])),
                ]),
        ),
        Component::from(
            Section::make("Hidden")
                .hidden()
                .schema([Component::new("shown", json!({}))
                    .key("shown")
                    .method("show", |_: Context, _: IgnoredAny| async { Ok("shown") })]),
        ),
    ])])]);

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.1",
            json!({ "type": "section", "key": "settings.company", "hidden": true, "props": {} }),
        )
        .equals("page.schema.0.schema.2.schema.0.props.disabled", true)
        .equals("page.schema.0.schema.2.schema.1.props.disabled", true)
        .equals("page.schema.1.hidden", true);

    // Neither a hidden section's fields nor a disabled one's are validated or submitted.
    let state = json!({ "type": "person", "vat": "", "directors": [], "plan": "pro", "seats": [] });
    app.post(common::METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_saved();
    assert_eq!(submitted.get(), Some(json!({ "type": "person" })));

    app.post(common::METHODS)
        .json(common::submit(common::holding(state, json!({ "type": "company" }))))
        .await
        .assert_errors(&["vat", "directors"]);

    // Nothing inside a hidden component can be called, and a disabled one's writing methods
    // are refused.
    app.post(common::METHODS)
        .json(json!({ "component": "shown", "method": "show" }))
        .await
        .assert_not_found();
    app.post(common::METHODS)
        .json(json!({ "component": "settings.company.directors", "method": "add", "state": { "type": "person" } }))
        .await
        .assert_not_found();
    app.post(common::METHODS)
        .json(json!({ "component": "settings.seats", "method": "add", "state": { "type": "person" } }))
        .await
        .assert_status(403);
}

#[laravel::test]
async fn a_form_inside_a_disabled_component_is_disabled() {
    let submitted = common::Submitted::default();
    let app = common::app([
        Panel::make("admin").pages([
            Page::make("settings").schema([Section::make("Locked").disabled().schema([submitted
                .form()
                .fill_using(|_| async { Ok(json!({ "plan": "free" })) })
                .schema([
                    Component::from(TextInput::make("plan")),
                    Component::from(Repeater::make("seats").schema([TextInput::make("email")])),
                ])])]),
        ]),
    ]);

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.disabled", true);

    app.post(common::METHODS)
        .json(common::submit(json!({ "plan": "pro", "seats": [] })))
        .await
        .assert_saved();
    assert_eq!(submitted.get(), Some(json!({})));

    app.post(common::METHODS)
        .json(json!({ "component": "settings.seats", "method": "add", "state": { "plan": "free", "seats": [] } }))
        .await
        .assert_status(403);
}
