//! Filling a form's initial values.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::forms::{Form, Repeater, Select, TextInput};
use filament::schemas::Component;
use filament::{Context, Page, Panel};
use laravel::testing::prelude::*;
use serde::Serialize;

use common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn fields_without_a_filled_value_use_their_defaults() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("name")),
            TextInput::new("site").default("Acme").into(),
            Select::new("country")
                .options([("fr", "France")])
                .default("fr")
                .into(),
            Select::new("city").options([("paris", "Paris")]).into(),
            Select::new("tags")
                .multiple(true)
                .options([("news", "News")])
                .into(),
        ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "name": "", "site": "Acme", "country": "fr", "city": null, "tags": [] }),
    );
}

#[laravel::test]
async fn a_null_fill_uses_the_defaults_and_a_null_value_stays_null_except_for_a_multiple_select() {
    let app = common::app([Panel::new("admin").pages([
        Page::new("settings").content([Form::new("settings")
            .fill_using(|_| async { Ok(json!(null)) })
            .schema([TextInput::new("site").default("Acme")])]),
        Page::new("profile").content([Form::new("profile")
            .fill_using(|_| async { Ok(json!({ "site": null, "tags": null, "other": 1 })) })
            .schema([
                Component::from(TextInput::new("site").default("Acme")),
                Select::new("tags")
                    .multiple(true)
                    .options([("news", "News")])
                    .into(),
            ])]),
    ])]);

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state", json!({ "site": "Acme" }));
    app.get("/admin/profile").await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "site": null, "tags": [] }),
    );

    // A multiple select filled with `null` starts empty, so the unchanged values submit.
    app.post("/admin/profile")
        .json(common::submit_to(
            "profile",
            json!({ "site": null, "tags": [] }),
        ))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn a_fill_that_isnt_an_object_fails_the_page() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!(["Acme"])) })
            .schema([TextInput::new("site")]),
    );

    app.get(PAGE).await.assert_internal_server_error();
}

#[laravel::test]
async fn filled_numbers_and_booleans_become_the_strings_the_browser_sends() {
    let app = common::form_app(
        Form::new("settings")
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
                Component::from(TextInput::new("age")),
                TextInput::new("public").into(),
                Select::new("flag").options([("true", "Yes")]).into(),
                Select::new("ids").multiple(true).into(),
                Select::new("shape").into(),
            ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({
            "age": "42",
            "public": "true",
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
            .schema([Select::new("owner")
                .required(true)
                .options([("9007199254740993", "Ada Lovelace"), ("2", "Alan Turing")])]),
    );

    let page = app.get(PAGE).await.assert_inertia();
    page.equals(
        "page.schema.0.props.state",
        json!({ "owner": "9007199254740993" }),
    )
    .equals(
        "page.schema.0.schema.0.props.optionLabels",
        json!({ "9007199254740993": "Ada Lovelace" }),
    );

    let state = page
        .prop("page.schema.0.props.state")
        .expect("state")
        .clone();
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "owner": "9007199254740993" }))
    );
}

#[laravel::test]
async fn a_request_fills_the_form_once_however_many_times_it_needs_the_initial_values() {
    let fills = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&fills);
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(move |_| {
                counted.fetch_add(1, Ordering::SeqCst);
                async { Ok(json!({ "locked": "kept" })) }
            })
            .schema([
                Component::from(
                    TextInput::new("title")
                        .live(true)
                        .after_state_updated(|_| async { Ok(()) }),
                ),
                Component::from(TextInput::new("locked").disabled(true)),
            ]),
    );

    app.post(METHODS)
        .json(common::update(
            "title",
            &json!({ "title": "Hi", "locked": "changed" }),
        ))
        .await
        .assert_ok();
    assert_eq!(fills.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn a_protected_default_reads_editable_defaults_from_restored_values_not_forged_ones() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "real" })) })
            .schema([
                Component::from(
                    TextInput::new("plan")
                        .hidden(true)
                        .submitted_when_hidden(true),
                ),
                Repeater::new("items")
                    .schema([
                        Component::from(TextInput::new("label").default(
                            |context: Context| async move {
                                Ok(format!(
                                    "label-{}",
                                    context.get_string("../../plan").unwrap_or_default()
                                ))
                            },
                        )),
                        TextInput::new("code")
                            .disabled(true)
                            .submitted_when_disabled(true)
                            .default(|context: Context| async move {
                                Ok(format!(
                                    "code-{}",
                                    context.get_string("label").unwrap_or_default()
                                ))
                            })
                            .into(),
                    ])
                    .into(),
                TextInput::new("trigger")
                    .after_state_updated(|context: Context| async move {
                        context.set(
                            "seen",
                            context.get_string("items.n1.code").unwrap_or_default(),
                        );
                        Ok(())
                    })
                    .into(),
                TextInput::new("seen").into(),
            ]),
    );
    // The browser forges `plan` and omits `label`, so the pass's first `label` default reads the forgery.
    let forged = json!({ "plan": "forged", "items": ["n1"], "trigger": "go" });

    let response = app
        .post(METHODS)
        .json(common::update("trigger", &forged))
        .await;
    assert_eq!(
        response.assert_ok().json()["state"]["seen"],
        "code-label-real"
    );
    app.post(METHODS)
        .json(common::submit(forged))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().expect("submitted")["items"][0]["code"],
        "code-label-real"
    );
}

#[laravel::test]
async fn filled_numbers_booleans_and_repeats_become_what_the_browser_submits_unchanged() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async {
                Ok(json!({
                    "active": true,
                    "price": 1000.0,
                    "ratio": 1.5,
                    "huge": 1e21,
                    "tiny": 1e-7,
                    "count": 7,
                    "plan": 1000.0,
                    "tags": [1, 1, 2],
                }))
            })
            .schema([
                Component::from(TextInput::new("active")),
                Component::from(TextInput::new("price")),
                Component::from(TextInput::new("ratio")),
                Component::from(TextInput::new("huge")),
                Component::from(TextInput::new("tiny")),
                Component::from(TextInput::new("count")),
                Component::from(Select::new("plan").options([("1000", "Pro")])),
                Component::from(
                    Select::new("tags")
                        .multiple(true)
                        .options([("1", "One"), ("2", "Two")]),
                ),
            ]),
    );
    let held = json!({
        "active": "true",
        "price": "1000",
        "ratio": "1.5",
        "huge": "1e+21",
        "tiny": "1e-7",
        "count": "7",
        "plan": "1000",
        "tags": ["1", "2"],
    });

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state", held.clone());
    app.post(METHODS)
        .json(common::submit(held.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(held));

    // A value the browser sends repeated is still invalid.
    app.post(METHODS)
        .json(common::submit(json!({ "tags": ["1", "1"] })))
        .await
        .assert_errors(&["tags"]);
}

#[laravel::test]
async fn a_filled_multiple_select_drops_only_repeated_text() {
    let app = common::form_app(
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "tags": [1, null, "1", null, { "a": 1 }, 2] })) })
            .schema([Select::new("tags").multiple(true)]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state.tags",
        json!(["1", null, null, { "a": 1 }, "2"]),
    );
}
