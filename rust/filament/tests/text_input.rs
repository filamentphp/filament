//! Text inputs: their props, rules, and submitted values.

mod common;

use common::{METHODS, PAGE, Submission, Submitted};
use filament::forms::{Form, TextInput};
use filament::schema::Component;
use laravel::testing::prelude::*;

#[laravel::test]
async fn a_text_input_sends_its_props() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(
                TextInput::new("website")
                    .label("Website")
                    .placeholder("example.com")
                    .helper_text("Your homepage.")
                    .prefix("https://")
                    .suffix("/")
                    .required()
                    .max_length(255),
            ),
            TextInput::new("siteName")
                .email()
                .placeholder("")
                .max_length(0)
                .disabled()
                .into(),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0",
            json!({
                "type": "text-input",
                "key": "settings.website",
                "props": {
                    "name": "website",
                    "label": "Website",
                    "type": "text",
                    "placeholder": "example.com",
                    "helperText": "Your homepage.",
                    "prefix": "https://",
                    "suffix": "/",
                    "required": true,
                    "disabled": false,
                    "maxLength": 255,
                    "afterStateUpdated": false,
                "live": null,
                },
            }),
        )
        .equals(
            "page.schema.0.schema.1.props",
            json!({
                "name": "siteName",
                "label": "Site name",
                "type": "email",
                "placeholder": null,
                "helperText": null,
                "prefix": null,
                "suffix": null,
                "required": false,
                "disabled": true,
                "maxLength": null,
                "afterStateUpdated": false,
                "live": null,
            }),
        );
}

#[laravel::test]
async fn a_required_text_input_rejects_empty_whitespace_and_null_values() {
    let app = common::form_app(Form::new("settings").schema([TextInput::new("name").label("Site URL").required()]));

    for value in [json!(""), json!("   "), json!(null)] {
        app.post(METHODS)
            .json(common::submit(json!({ "name": value })))
            .await
            .assert_ok()
            .assert_json_path("errors.name", "The site URL field is required.");
    }

    app.post(METHODS)
        .json(common::submit(json!({})))
        .await
        .assert_errors(&["name"]);
    app.post(METHODS)
        .json(common::submit(json!({ "name": "Acme" })))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn a_text_input_accepts_only_strings() {
    let app = common::form_app(Form::new("settings").schema([TextInput::new("support_email")]));

    for value in [json!(5), json!(true), json!(["a"]), json!({ "a": 1 })] {
        app.post(METHODS)
            .json(common::submit(json!({ "support_email": value })))
            .await
            .assert_ok()
            .assert_json_path("errors.support_email", "The support email field must be a string.");
    }
}

#[laravel::test]
async fn a_text_input_limits_its_length_in_characters() {
    let app = common::form_app(Form::new("settings").schema([TextInput::new("code").max_length(3)]));

    app.post(METHODS)
        .json(common::submit(json!({ "code": "äöü" })))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({ "code": "abcd" })))
        .await
        .assert_ok()
        .assert_json_path("errors.code", "The code field must not be greater than 3 characters.");
}

#[laravel::test]
async fn an_email_text_input_accepts_only_email_addresses() {
    let app = common::form_app(Form::new("settings").schema([TextInput::new("contact.email").email()]));

    for value in [
        "not-an-email",
        "a b@example.com",
        "a@b@example.com",
        "@example.com",
        "taylor\u{0}@example.com",
        "taylor\n@example.com",
        "a(b)@example.com",
        "a..b@example.com",
        "a@.com",
        "a@example.com.",
    ] {
        let response = app
            .post(METHODS)
            .json(common::submit(json!({ "contact.email": value })))
            .await;
        response.assert_ok();
        assert_eq!(
            response.json()["errors"],
            json!({ "contact.email": "The email field must be a valid email address." }),
            "{value:?} is rejected"
        );
    }

    for value in ["ada@example.com", "a@b", "josé@example.com", ""] {
        app.post(METHODS)
            .json(common::submit(json!({ "contact.email": value })))
            .await
            .assert_submitted();
    }
}

#[laravel::test]
async fn an_empty_text_input_submits_null() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Component::from(TextInput::new("name")), TextInput::new("bio").into()]),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "name": "Ada", "bio": "" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "name": "Ada", "bio": null })));
}

#[laravel::test]
async fn a_disabled_text_input_is_left_out_of_the_submitted_values() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "slug": "acme" })) })
            .schema([
                Component::from(TextInput::new("name")),
                TextInput::new("slug").required().disabled().into(),
            ]),
    );

    app.post(METHODS)
        .json(common::submit(
            json!({ "name": "Ada", "slug": "forged", "is_admin": true }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "name": "Ada" })));
}
