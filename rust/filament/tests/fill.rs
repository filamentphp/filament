//! Filling a form's initial values.

mod common;

use common::{METHODS, PAGE, Submission, Submitted};
use filament::forms::{Form, Select, TextInput};
use filament::schema::Component;
use laravel::testing::prelude::*;
use serde::Serialize;

#[laravel::test]
async fn fields_without_a_filled_value_use_their_defaults() {
    let app = common::form_app(Form::make("settings").schema([
        Component::from(TextInput::make("name")),
        TextInput::make("site").default("Acme").into(),
        Select::make("country").options([("fr", "France")]).default("fr").into(),
        Select::make("city").options([("paris", "Paris")]).into(),
        Select::make("tags").multiple().options([("news", "News")]).into(),
    ]));

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "name": "", "site": "Acme", "country": "fr", "city": null, "tags": [] }),
    );
}

#[laravel::test]
async fn a_null_fill_uses_the_defaults_and_a_null_value_stays_null_except_for_a_multiple_select() {
    let app = common::app([filament::Panel::make("admin").pages([
        filament::Page::make("settings").schema([Form::make("settings")
            .fill_using(|_| async { Ok(json!(null)) })
            .schema([TextInput::make("site").default("Acme")])]),
        filament::Page::make("profile").schema([Form::make("profile")
            .fill_using(|_| async { Ok(json!({ "site": null, "tags": null, "other": 1 })) })
            .schema([
                Component::from(TextInput::make("site").default("Acme")),
                Select::make("tags").multiple().options([("news", "News")]).into(),
            ])]),
    ])]);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state", json!({ "site": "Acme" }));
    app.get("/admin/profile")
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state", json!({ "site": null, "tags": [] }));

    // A multiple select filled with `null` starts empty, so the unchanged values submit.
    app.post("/admin/profile/methods")
        .json(common::submit_to("profile", json!({ "site": null, "tags": [] })))
        .await
        .assert_saved();
}

#[laravel::test]
async fn a_fill_that_isnt_an_object_fails_the_page() {
    let app = common::form_app(
        Form::make("settings")
            .fill_using(|_| async { Ok(json!(["Acme"])) })
            .schema([TextInput::make("site")]),
    );

    app.get(PAGE).await.assert_internal_server_error();
}

#[laravel::test]
async fn filled_numbers_and_booleans_become_the_strings_the_browser_sends() {
    let app = common::form_app(
        Form::make("settings")
            .fill_using(|_| async {
                Ok(json!({
                    "age": 42,
                    "public": true,
                    "flag": true,
                    "ids": [1, "2", false],
                    "shape": { "nested": 1 },
                }))
            })
            .schema([
                Component::from(TextInput::make("age")),
                TextInput::make("public").into(),
                Select::make("flag").options([("true", "Yes")]).into(),
                Select::make("ids").multiple().into(),
                Select::make("shape").into(),
            ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({
            "age": "42",
            "public": true,
            "flag": "true",
            "ids": ["1", "2", "false"],
            "shape": { "nested": 1 },
        }),
    );
}

#[derive(Serialize)]
struct Project {
    owner: i64,
}

#[laravel::test]
async fn a_select_filled_with_an_integer_id_shows_its_label_and_submits_unchanged() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async {
                Ok(Project {
                    owner: 9_007_199_254_740_993,
                })
            })
            .schema([Select::make("owner")
                .required()
                .options([("9007199254740993", "Ada Lovelace"), ("2", "Alan Turing")])]),
    );

    let page = app.get(PAGE).await.assert_inertia();
    page.equals("page.schema.0.props.state", json!({ "owner": "9007199254740993" }))
        .equals(
            "page.schema.0.schema.0.props.optionLabels",
            json!({ "9007199254740993": "Ada Lovelace" }),
        );

    let state = page.prop("page.schema.0.props.state").expect("state").clone();
    app.post(METHODS).json(common::submit(state)).await.assert_saved();
    assert_eq!(submitted.get(), Some(json!({ "owner": "9007199254740993" })));
}
