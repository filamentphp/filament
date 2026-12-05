//! The routes' request bodies, and the route that loads a select's options.

mod common;

use common::{FORM, OPTIONS};
use filament::forms::{Form, FormState, Select, SelectOption, TextInput};
use filament::schema::Component;
use laravel::testing::prelude::*;

fn app() -> Application {
    common::form_app(
        Form::make("settings").schema([
            Component::from(
                Select::make("country")
                    .required()
                    .options([("fr", "France"), ("us", "United States")]),
            ),
            Select::make("city")
                .depends_on("country")
                .options_using(|_, state: FormState| async move {
                    Ok(match state.get_str("country") {
                        Some(country) => vec![SelectOption::new(format!("{country}-capital"), "Capital")],
                        None => vec![SelectOption::new("none", "Choose a country first")],
                    })
                })
                .into(),
            Select::make("owner")
                .search_using(|_, state: FormState, search: String| async move {
                    Ok(vec![SelectOption::new(
                        "1",
                        format!("{search} in {}", state.get_str("country").unwrap_or("-")),
                    )])
                })
                .option_label_using(|_, _, value: String| async move { Ok(Some(value)) })
                .into(),
            TextInput::make("name").into(),
        ]),
    )
}

#[laravel::test]
async fn a_select_loads_its_options_for_the_submitted_state() {
    let app = app();

    app.post(OPTIONS)
        .json(json!({ "field": "city", "state": { "country": "us" } }))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "options": [{ "value": "us-capital", "label": "Capital" }] }));
    app.post(OPTIONS)
        .json(json!({ "field": "country", "search": null }))
        .await
        .assert_ok()
        .assert_json_path("options.1", json!({ "value": "us", "label": "United States" }));
}

#[laravel::test]
async fn a_select_that_searches_the_server_returns_its_search_results() {
    let app = app();

    app.post(OPTIONS)
        .json(json!({ "field": "owner", "search": "Ada", "state": { "country": "fr" } }))
        .await
        .assert_ok()
        .assert_json_path("options", json!([{ "value": "1", "label": "Ada in fr" }]));
}

#[laravel::test]
async fn a_null_or_missing_state_uses_the_defaults() {
    let app = app();

    for body in [json!({ "field": "city", "state": null }), json!({ "field": "city" })] {
        app.post(OPTIONS)
            .json(body)
            .await
            .assert_ok()
            .assert_json_path("options.0.value", "none");
    }
}

#[laravel::test]
async fn an_unknown_field_or_a_field_that_isnt_a_select_has_no_options() {
    let app = app();

    app.post(OPTIONS)
        .json(json!({ "field": "nope" }))
        .await
        .assert_not_found();
    app.post(OPTIONS)
        .json(json!({ "field": "name" }))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn an_options_body_of_the_wrong_shape_names_the_field() {
    let app = app();

    app.post(OPTIONS)
        .json(json!({}))
        .await
        .assert_status(422)
        .assert_invalid(&["field"]);
    app.post(OPTIONS)
        .json(json!({ "field": 1 }))
        .await
        .assert_status(422)
        .assert_invalid(&["field"]);
    app.post(OPTIONS)
        .json(json!({ "field": "city", "search": 1 }))
        .await
        .assert_status(422)
        .assert_invalid(&["search"]);
    app.post(OPTIONS)
        .json(json!({ "field": "city", "state": ["us"] }))
        .await
        .assert_status(422)
        .assert_invalid(&["state"]);
}

#[laravel::test]
async fn a_body_that_isnt_a_json_object_is_no_input() {
    let app = app();

    for body in ["null", "[1]", "\"x\"", ""] {
        app.post(OPTIONS)
            .header("content-type", "application/json")
            .header("accept", "application/json")
            .body(body)
            .await
            .assert_status(422)
            .assert_invalid(&["field"]);
        app.post(FORM)
            .header("content-type", "application/json")
            .header("accept", "application/json")
            .body(body)
            .await
            .assert_status(422)
            .assert_invalid(&["country"])
            .assert_valid(&["city", "name"]);
    }
}

#[laravel::test]
async fn a_body_must_be_json() {
    let app = app();

    for route in [FORM, OPTIONS] {
        app.post(route)
            .header("accept", "application/json")
            .form([("field", "city"), ("country", "fr")])
            .await
            .assert_status(415)
            .assert_json_path("message", "The request body must be JSON.");
        app.post(route)
            .header("accept", "application/json")
            .await
            .assert_status(415);
        app.post(route)
            .header("content-type", "application/json")
            .header("accept", "application/json")
            .body("{")
            .await
            .assert_bad_request();
    }
}
