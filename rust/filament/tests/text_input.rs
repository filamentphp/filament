//! Text inputs: their props, rules, and submitted values.

mod common;

use common::{FORM, PAGE, Submitted};
use filament::forms::{Form, TextInput};
use filament::schema::Component;
use laravel::testing::prelude::*;

#[laravel::test]
async fn a_text_input_sends_its_props() {
    let app = common::form_app(
        Form::make("settings").schema([
            Component::from(
                TextInput::make("website")
                    .label("Website")
                    .placeholder("example.com")
                    .helper_text("Your homepage.")
                    .prefix("https://")
                    .suffix("/")
                    .required()
                    .max_length(255),
            ),
            TextInput::make("siteName")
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
                "key": "website",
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
    let app = common::form_app(Form::make("settings").schema([TextInput::make("name").label("Site URL").required()]));

    for value in [json!(""), json!("   "), json!(null)] {
        app.post(FORM)
            .json(json!({ "name": value }))
            .await
            .assert_status(422)
            .assert_json_path("errors.name.0", "The site URL field is required.");
    }

    app.post(FORM).json(json!({})).await.assert_invalid(&["name"]);
    app.post(FORM).json(json!({ "name": "Acme" })).await.assert_redirect();
}

#[laravel::test]
async fn a_text_input_accepts_only_strings() {
    let app = common::form_app(Form::make("settings").schema([TextInput::make("support_email")]));

    for value in [json!(5), json!(true), json!(["a"]), json!({ "a": 1 })] {
        app.post(FORM)
            .json(json!({ "support_email": value }))
            .await
            .assert_status(422)
            .assert_json_path("errors.support_email.0", "The support email field must be a string.");
    }
}

#[laravel::test]
async fn a_text_input_limits_its_length_in_characters() {
    let app = common::form_app(Form::make("settings").schema([TextInput::make("code").max_length(3)]));

    app.post(FORM).json(json!({ "code": "äöü" })).await.assert_redirect();
    app.post(FORM)
        .json(json!({ "code": "abcd" }))
        .await
        .assert_status(422)
        .assert_json_path("errors.code.0", "The code field must not be greater than 3 characters.");
}

#[laravel::test]
async fn an_email_text_input_accepts_only_email_addresses() {
    let app = common::form_app(Form::make("settings").schema([TextInput::make("contact.email").email()]));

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
        let response = app.post(FORM).json(json!({ "contact.email": value })).await;
        response.assert_status(422);
        assert_eq!(
            response.json()["errors"],
            json!({ "contact.email": ["The email field must be a valid email address."] }),
            "{value:?} is rejected"
        );
    }

    for value in ["ada@example.com", "a@b", "josé@example.com", ""] {
        app.post(FORM)
            .json(json!({ "contact.email": value }))
            .await
            .assert_redirect();
    }
}

#[laravel::test]
async fn an_empty_text_input_submits_null() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Component::from(TextInput::make("name")), TextInput::make("bio").into()]),
    );

    app.post(FORM)
        .json(json!({ "name": "Ada", "bio": "" }))
        .await
        .assert_redirect();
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
                Component::from(TextInput::make("name")),
                TextInput::make("slug").required().disabled().into(),
            ]),
    );

    app.post(FORM)
        .json(json!({ "name": "Ada", "slug": "forged", "is_admin": true }))
        .await
        .assert_redirect();
    assert_eq!(submitted.get(), Some(json!({ "name": "Ada" })));
}
