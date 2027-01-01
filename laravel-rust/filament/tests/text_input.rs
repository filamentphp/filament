//! Text inputs: their props, rules, and submitted values.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::expression::{state, when};
use filament::forms::{Form, InputType, Mask, TextInput};
use filament::{Color, Context, Heroicon, Schema};
use laravel::testing::prelude::*;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn a_text_input_sends_its_props() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("website")
                .label("Website")
                .placeholder("example.com")
                .helper_text("Your homepage.")
                .prefix("https://")
                .suffix("/")
                .suffix_icon(Heroicon::GlobeAlt)
                .suffix_icon_color(Color::Success)
                .inline_suffix(true)
                .required(true)
                .max_length(255)
                .datalist(["example.com", "example.org"]),
            TextInput::new("siteName")
                .email()
                .placeholder("")
                .max_length(0)
                .disabled(true),
        )),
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
                    "mask": null,
                    "placeholder": "example.com",
                    "helperText": "Your homepage.",
                    "prefix": "https://",
                    "suffix": "/",
                    "prefixIcon": null,
                    "suffixIcon": "heroicon-globe-alt",
                    "prefixIconColor": "gray",
                    "suffixIconColor": "success",
                    "inlinePrefix": false,
                    "inlineSuffix": true,
                    "required": true,
                    "disabled": false,
                    "maxLength": 255,
                    "minLength": null, "inputMode": null, "autocomplete": null,
                    "autocapitalize": null, "readOnly": false,
                    "datalist": ["example.com", "example.org"],
                    "revealable": false,
                    "copyable": false,
                    "copyMessage": "Copied",
                    "minValue": null,
                    "maxValue": null,
                    "step": null,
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
                "mask": null,
                "placeholder": null,
                "helperText": null,
                "prefix": null,
                "suffix": null,
                "prefixIcon": null,
                "suffixIcon": null,
                "prefixIconColor": "gray",
                "suffixIconColor": "gray",
                "inlinePrefix": false,
                "inlineSuffix": false,
                "required": false,
                "disabled": true,
                "maxLength": null,
                "minLength": null, "inputMode": null, "autocomplete": null,
                "autocapitalize": null, "readOnly": false,
                "datalist": [],
                "revealable": false,
                "copyable": false,
                "copyMessage": "Copied",
                "minValue": null,
                "maxValue": null,
                "step": null,
                "live": null,
            }),
        );
}

#[laravel::test]
async fn a_mask_takes_a_pattern_or_a_mask_and_the_last_call_replaces_it() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("phone")
                .mask(Mask::new("phone"))
                .mask("(999) 999-9999"),
            TextInput::new("card")
                .mask(|_: Context| async {
                    Err::<Mask, _>(laravel::Error::msg("replaced mask callback ran"))
                })
                .mask(Mask::new("cardNumber")),
            TextInput::new("code").mask("99").mask(""),
            TextInput::new("amount").mask(
                Mask::money()
                    .money_thousands_separator(" ")
                    .money_decimal_separator(","),
            ),
        )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.mask", json!("(999) 999-9999"))
        .equals(
            "page.schema.0.schema.1.props.mask",
            json!({ "name": "cardNumber" }),
        )
        .equals("page.schema.0.schema.2.props.mask", json!(null))
        .equals(
            "page.schema.0.schema.3.props.mask",
            json!({
                "name": "money",
                "arguments": { "decimalSeparator": ",", "thousandsSeparator": " " },
            }),
        );
}

#[laravel::test]
async fn numeric_bounds_accept_plain_callbacks_and_optional_or_integer_expressions() {
    let trial = state("plan").is("trial");
    let app = common::form_app(Submitted::default().form().schema(vec![
            TextInput::new("plan"),
            TextInput::new("quantity")
                .integer()
                .min_value(|_| async { Ok(1.0) })
                .max_value(when(trial.clone(), 10, 100)),
            TextInput::new("weight")
                .numeric()
                .min_value(0)
                .max_value(when(trial.clone(), 1.5, 3.5)),
            TextInput::new("price")
                .numeric()
                .min_value(when(trial, Some(2.0), None))
                .max_value(|_| async { Ok(50.0) }),
        ]));

    for (quantity, price, weight) in [(0, 51, -1), (11, 1, 2)] {
        app.post(METHODS)
            .json(common::submit(json!({
                "plan": "trial", "quantity": quantity, "price": price, "weight": weight,
            })))
            .await
            .assert_errors(&["quantity", "price", "weight"]);
    }
    app.post(METHODS)
        .json(common::submit(json!({
            "plan": "paid", "quantity": 11, "price": 1, "weight": 2,
        })))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn numeric_bounds_can_be_set_and_removed_by_callbacks() {
    let app = common::form_app(
        Submitted::default().form().schema([
            TextInput::new("plan"),
            TextInput::new("quantity")
                .integer()
                .min_value(|context: Context| async move {
                    Ok((context.get_string("plan").as_deref() == Some("trial")).then_some(1.0))
                })
                .max_value(|context: Context| async move {
                    Ok((context.get_string("plan").as_deref() == Some("trial")).then_some(10.0))
                }),
        ]),
    );

    for quantity in [0, 11] {
        app.post(METHODS)
            .json(common::submit(
                json!({ "plan": "trial", "quantity": quantity }),
            ))
            .await
            .assert_errors(&["quantity"]);
        app.post(METHODS)
            .json(common::submit(
                json!({ "plan": "paid", "quantity": quantity }),
            ))
            .await
            .assert_submitted();
    }

    app.post(METHODS)
        .json(common::submit(json!({ "plan": "trial", "quantity": 5 })))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn a_required_text_input_rejects_empty_whitespace_and_null_values() {
    let app = common::form_app(
        Form::new("settings").schema([TextInput::new("name").label("Site URL").required(true)]),
    );

    for value in [json!(""), json!("   "), json!(null)] {
        app.post(METHODS)
            .json(common::submit(json!({ "name": value })))
            .await
            .assert_ok()
            .assert_json_path("errors.name", "The site URL field is required.");
    }

    // A label that starts with an acronym keeps its case.
    let acronym = common::form_app(
        Form::new("settings").schema([TextInput::new("name").label("URL slug").required(true)]),
    );
    acronym
        .post(METHODS)
        .json(common::submit(json!({ "name": "" })))
        .await
        .assert_ok()
        .assert_json_path("errors.name", "The URL slug field is required.");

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
            .assert_json_path(
                "errors.support_email",
                "The support email field must be a string.",
            );
    }
}

#[laravel::test]
async fn a_text_input_limits_its_length_in_characters() {
    let app =
        common::form_app(Form::new("settings").schema([TextInput::new("code").max_length(3)]));

    app.post(METHODS)
        .json(common::submit(json!({ "code": "äöü" })))
        .await
        .assert_submitted();
    app.post(METHODS)
        .json(common::submit(json!({ "code": "abcd" })))
        .await
        .assert_ok()
        .assert_json_path(
            "errors.code",
            "The code field must not be greater than 3 characters.",
        );
}

#[laravel::test]
async fn a_number_input_limits_its_length_in_digits() {
    let app = common::form_app(Form::new("settings").schema((
        TextInput::new("pin").integer().length(4),
        TextInput::new("amount").numeric().max_length(3),
        TextInput::new("count").integer().min_length(2),
    )));

    app.post(METHODS)
        .json(common::submit(
            json!({ "pin": 1234, "amount": 999, "count": 10 }),
        ))
        .await
        .assert_submitted();

    let response = app
        .post(METHODS)
        .json(common::submit(
            json!({ "pin": 123, "amount": 1.5, "count": -12 }),
        ))
        .await;
    response.assert_ok();
    assert_eq!(
        response.json()["errors"],
        json!({
            "pin": "The pin field must be 4 digits.",
            "amount": "The amount field must not have more than 3 digits.",
            "count": "The count field must have at least 2 digits.",
        }),
    );
}

#[laravel::test]
async fn cleanup_runs_once_on_defaults_and_hook_writes_without_changing_the_raw_state() {
    let submitted = Submitted::default();
    let calls = Arc::new(AtomicUsize::new(0));
    let counted = Arc::clone(&calls);
    let app = common::form_app(submitted.form().schema(vec![
            TextInput::new("mode")
                .live(true)
                .after_state_updated(|context| async move {
                    context.set("name", "# Ada #");
                    Ok(())
                }),
            TextInput::new("name")
                .strip_characters("Ada")
                .strip_characters(move |context: Context| {
                    counted.fetch_add(1, Ordering::SeqCst);
                    async move {
                        Ok(vec![
                            if context.get("mode") == "on" {
                                "#"
                            } else {
                                "-"
                            }
                            .to_owned(),
                        ])
                    }
                })
                .trim(|context: Context| async move { Ok(context.get("mode") == "on") })
                .length(3)
                .regex("^Ada$")
                .submit_using(
                    |context, value| async move { Ok(json!([value, context.get("name")])) },
                ),
            TextInput::new("code")
                .default("U-SD AB-CD U-SD")
                .trim(true)
                .strip_characters(["-", "USD"])
                .length(4),
            TextInput::new("literal")
                .default(" # ")
                .trim(true)
                .trim(false)
                .strip_characters(|_: Context| async {
                    Err(laravel::Error::msg("replaced callback ran"))
                })
                .without_strip_characters()
                .length(1)
                .length(0),
            TextInput::new("untouched").trim(|_: Context| async { Ok(false) }),
        ]));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.1.props.hasStateCleanup", true)
        .equals("page.schema.0.schema.2.props.hasStateCleanup", true)
        .missing("page.schema.0.schema.3.props.hasStateCleanup")
        .equals("page.schema.0.schema.4.props.hasStateCleanup", true);
    app.post(METHODS)
        .json(json!({
            "component": "settings", "method": "submit", "state": {"mode": "on", "untouched": " x "},
            "updated": ["mode"], "old": {"mode": "off"},
        }))
        .await
        .assert_submitted()
        .assert_json_path("state.name", "# Ada #");
    assert_eq!(
        submitted.get(),
        Some(json!({
            "mode": "on", "name": ["Ada", "# Ada #"], "code": "ABCD", "literal": " # ", "untouched": " x "
        }))
    );
    assert_eq!(calls.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn formatted_numbers_keep_their_text_until_validation_and_never_round_into_range() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema([
            TextInput::new("price")
                .numeric()
                .default("0019.90")
                .strip_characters(["$", ","])
                .step(0.01),
            TextInput::new("count")
                .integer()
                .strip_characters(",".to_owned())
                .max_value(1200),
            TextInput::new("empty").numeric().strip_characters("$"),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.price", "0019.90");
    app.post(METHODS)
        .json(common::submit(json!({"count": "1,200", "empty": "$"})))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({"price": "19.9", "count": 1200, "empty": null}))
    );

    for (price, count) in [
        ("$1,200.001", "1,201"),
        ("$19.90000000000000001", "1,200.00000000000001"),
    ] {
        app.post(METHODS)
            .json(common::submit(json!({"price": price, "count": count})))
            .await
            .assert_errors(&["price", "count"]);
    }
}

#[laravel::test]
async fn invalid_phone_patterns_from_callbacks_fail_the_request_even_for_empty_values() {
    let phone = TextInput::new("phone")
        .tel()
        .tel_regex(|_: Context| async { Ok("(".to_owned()) });
    let app = common::form_app(Form::new("settings").schema([phone.clone()]));
    app.get(PAGE).await.assert_ok();
    app.post(METHODS)
        .json(common::submit(json!({})))
        .await
        .assert_server_error();

    let reset = common::form_app(Form::new("settings").schema([phone.tel_regex("")]));
    reset
        .post(METHODS)
        .json(common::submit(json!({"phone": "abc"})))
        .await
        .assert_errors(&["phone"]);
    reset
        .post(METHODS)
        .json(common::submit(json!({"phone": "+44 20"})))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn an_email_text_input_accepts_only_email_addresses() {
    let app =
        common::form_app(Form::new("settings").schema([TextInput::new("contact.email").email()]));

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
async fn tel_and_url_text_inputs_send_their_type_and_validate_their_values() {
    let app = common::form_app(Form::new("settings").schema((
        TextInput::new("phone").tel(),
        TextInput::new("website").url(),
        TextInput::new("secret").password().revealable(true),
    )));

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.type", json!("tel"))
        .equals("page.schema.0.schema.1.props.type", json!("url"))
        .equals("page.schema.0.schema.2.props.type", json!("password"))
        .equals("page.schema.0.schema.2.props.revealable", json!(true));

    for (phone, website) in [
        ("call me", "example.com"),
        ("12a34", "ftp://example.com"),
        ("+44\u{a0}20 7946", "example.com"),
    ] {
        let response = app
            .post(METHODS)
            .json(common::submit(
                json!({ "phone": phone, "website": website, "secret": "x" }),
            ))
            .await;
        assert_eq!(
            response.assert_ok().json()["errors"],
            json!({
                "phone": "The phone field must be a valid phone number.",
                "website": "The website field must be a valid URL.",
            }),
            "{phone:?} and {website:?} are rejected"
        );
    }

    for (phone, website) in [
        ("+44 20 7946-0958", "https://example.com/a?b=c"),
        ("(020) 7946.0958", "http://example.com"),
        ("", ""),
    ] {
        app.post(METHODS)
            .json(common::submit(
                json!({ "phone": phone, "website": website, "secret": "" }),
            ))
            .await
            .assert_submitted();
    }
}

#[laravel::test]
async fn a_text_inputs_type_and_default_can_come_from_a_callback() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("method"),
            TextInput::new("contact")
                .default(|context: Context| async move {
                    Ok(format!("from {}", context.request().path()))
                })
                .input_type(|context: Context| async move {
                    Ok(match context.get_string("method").as_deref() {
                        Some("email") => InputType::Email,
                        Some("phone") => InputType::Tel,
                        _ => InputType::Text,
                    })
                }),
        )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.state.contact",
            json!("from /admin/settings"),
        )
        .equals("page.schema.0.schema.1.props.type", json!("text"));

    app.post(METHODS)
        .json(common::submit(
            json!({ "method": "email", "contact": "0123" }),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "errors.contact",
            "The contact field must be a valid email address.",
        );
    app.post(METHODS)
        .json(common::submit(
            json!({ "method": "phone", "contact": "0123" }),
        ))
        .await
        .assert_submitted();
}

#[laravel::test]
async fn an_empty_text_input_submits_null() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema((TextInput::new("name"), TextInput::new("bio"))),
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
            .schema((
                TextInput::new("name"),
                TextInput::new("slug").required(true).disabled(true),
            )),
    );

    app.post(METHODS)
        .json(common::submit(
            json!({ "name": "Ada", "slug": "forged", "is_admin": true }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "name": "Ada" })));
}

#[laravel::test]
async fn a_field_without_wrapper_settings_sends_none_of_their_props() {
    let app = common::form_app(
        Form::new("settings").schema(
            Schema::new([
                TextInput::new("name").inline_label(false),
                TextInput::new("code")
                    .inline_label(false)
                    .after_label("Removed")
                    .without_after_label(),
            ])
            .inline_label(true),
        ),
    );

    let response = app.get(PAGE).await;
    let page = response.assert_inertia();
    let fields = page.prop("page.schema.0.schema").unwrap();

    for field in fields.as_array().expect("fields") {
        for prop in [
            "hint",
            "hintIcon",
            "hintIconTooltip",
            "hintColor",
            "hiddenLabel",
            "inlineLabel",
            "autofocus",
            "markedAsRequired",
            "extraAttributes",
            "extraFieldWrapperAttributes",
        ] {
            assert!(field["props"].get(prop).is_none(), "{prop} is sent");
        }
        assert!(field.get("schema").is_none());
    }
}
