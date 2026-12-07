//! Schema components: sections, text, and custom components.

mod common;

use filament::expr::{state, when};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::schema::{Component, Section, Text};
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::Map;

use common::{METHODS, PAGE, Submission, Submitted};

fn app(schema: Vec<Component>) -> Application {
    common::app([Panel::new("admin").pages([Page::new("home").schema(schema)])])
}

#[laravel::test]
async fn a_section_and_text_render_with_their_props() {
    let app = app(vec![
        Section::new("Welcome")
            .description("Start here.")
            .schema([Text::new("Hello")])
            .into(),
        Section::new("Empty").description("").into(),
    ]);

    app.get("/admin/home").await.assert_ok().assert_inertia().equals(
        "page.schema",
        json!([
            {
                "type": "section",
                "props": { "heading": "Welcome", "description": "Start here." },
                "schema": [{ "type": "text", "props": { "content": "Hello" } }],
            },
            { "type": "section", "props": { "heading": "Empty", "description": null } },
        ]),
    );
}

#[laravel::test]
async fn a_forms_own_condition_reads_a_repeater_as_its_item_keys() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "members": { "k1": {} } })) })
            .submit_label(when(state("members").one_of(["k1"]), "Save k1", "Save"))
            .schema([Component::from(Repeater::new("members"))]),
    );

    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.submitLabel", json!("Save k1"));
}

#[laravel::test]
async fn layout_and_button_labels_can_come_from_callbacks() {
    let plan = |context: Context| context.get_string("plan").unwrap_or_default();
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "plan": "pro", "members": [{}] })) })
            .submit_label(move |context: Context| async move { Ok(format!("Save {}", plan(context))) })
            .schema([
                Component::from(TextInput::new("plan").live(true)),
                Section::new("Plan")
                    .heading(move |context: Context| async move { Ok(format!("The {} plan", plan(context))) })
                    .description(|_| async { Ok(String::new()) })
                    .schema([Text::new("")
                        .content(move |context: Context| async move { Ok(format!("You're on {}.", plan(context))) })])
                    .into(),
                Repeater::new("members")
                    .add_label(|context: Context| async move {
                        let count = context.get("members").as_object().map_or(0, Map::len);
                        Ok(format!("Add member {}", count + 1))
                    })
                    .into(),
                // Empty text leaves the label it has by default.
                Repeater::new("guests").add_label("").into(),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.submitLabel", json!("Save pro"))
        .equals(
            "page.schema.0.schema.1.props",
            json!({ "heading": "The pro plan", "description": null }),
        )
        .equals("page.schema.0.schema.1.schema.0.props.content", json!("You're on pro."))
        .equals("page.schema.0.schema.2.props.addLabel", json!("Add member 2"))
        .equals("page.schema.0.schema.3.props.addLabel", json!("Add to guests"));

    let response = app
        .post(METHODS)
        .json(common::update("plan", &json!({ "plan": "team", "members": ["0"] })))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["schema"][1]["props"]["heading"], json!("The team plan"));
    assert_eq!(
        response["schema"][1]["schema"][0]["props"]["content"],
        json!("You're on team.")
    );
}

#[laravel::test]
async fn a_custom_component_renders_its_props_and_children() {
    let app = app(vec![
        Component::new("card", json!({ "tone": "info" })).schema([Text::new("Inside")]),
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
        Form::new("profile")
            .fill_using(|_| async { Ok(json!({ "name": "Ada" })) })
            .schema([TextInput::new("name").into(), greeting()])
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
        Component::new("card", json!({}))
            .schema([Form::new("profile").schema([TextInput::new("name").required(true)])]),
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
        .assert_submitted();
}

#[laravel::test]
async fn a_section_hides_or_disables_everything_inside_it() {
    let submitted = Submitted::default();
    let company = |context: Context| async move { Ok(context.get_string("type").as_deref() == Some("company")) };
    let app = common::app([Panel::new("admin").pages([Page::new("settings").schema([
        Component::from(
            submitted
                .form()
                .fill_using(|_| async { Ok(json!({ "plan": "free" })) })
                .schema([
                    Component::from(
                        Select::new("type")
                            .options([("person", "Person"), ("company", "Company")])
                            .default("person"),
                    ),
                    Component::from(
                        Section::new("Company").key("company").visible(company).schema([
                            Component::from(TextInput::new("vat").required(true)),
                            Component::from(
                                Repeater::new("directors")
                                    .required(true)
                                    .schema([TextInput::new("name")]),
                            ),
                        ]),
                    ),
                    Component::from(Section::new("Billing").disabled(true).schema([
                        Component::from(TextInput::new("plan")),
                        Component::from(Repeater::new("seats").schema([TextInput::new("email")])),
                    ])),
                ]),
        ),
        Component::from(
            Section::new("Hidden")
                .hidden(true)
                .schema([Component::new("shown", json!({}))
                    .key("shown")
                    .method("show", |_: Context, _: IgnoredAny| async { Ok("shown") })]),
        ),
    ])])]);

    app.get(PAGE)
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
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "type": "person" })));

    app.post(METHODS)
        .json(common::submit(common::holding(state, json!({ "type": "company" }))))
        .await
        .assert_errors(&["vat", "directors"]);

    // Nothing inside a hidden component can be called, and a disabled one's writing methods
    // are refused.
    app.post(METHODS)
        .json(json!({ "component": "shown", "method": "show" }))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(json!({ "component": "settings.company.directors", "method": "add", "state": { "type": "person" } }))
        .await
        .assert_not_found();
    app.post(METHODS)
        .json(json!({ "component": "settings.seats", "method": "add", "state": { "type": "person" } }))
        .await
        .assert_status(403);
}

#[laravel::test]
async fn a_form_inside_a_disabled_component_is_disabled() {
    let submitted = Submitted::default();
    let app = common::app([
        Panel::new("admin").pages([
            Page::new("settings").schema([Section::new("Locked").disabled(true).schema([submitted
                .form()
                .fill_using(|_| async { Ok(json!({ "plan": "free" })) })
                .schema([
                    Component::from(TextInput::new("plan")),
                    Component::from(Repeater::new("seats").schema([TextInput::new("email")])),
                ])])]),
        ]),
    ]);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.disabled", true);

    // It can't save, which would pass its handler none of its fields, or send changes.
    for method in ["submit", "afterStateUpdated"] {
        app.post(METHODS)
            .json(json!({ "component": "settings", "method": method, "state": { "plan": "pro", "seats": [] } }))
            .await
            .assert_status(403)
            .assert_see("This component is disabled.");
    }
    assert_eq!(submitted.get(), None);

    app.post(METHODS)
        .json(json!({ "component": "settings.seats", "method": "add", "state": { "plan": "free", "seats": [] } }))
        .await
        .assert_status(403);
}
