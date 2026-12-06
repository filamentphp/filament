//! Live fields, which render the form again when they change, and the settings that read the
//! form's state each time it renders.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use common::{METHODS, PAGE, Submission, Submitted};
use filament::Context;
use filament::forms::{Form, Select, SelectOption, TextInput};
use filament::schema::{Component, Section};
use laravel::testing::prelude::*;
use serde_json::Value;

fn cities(context: &Context) -> Vec<SelectOption> {
    match context.state().get_string("country").as_deref() {
        Some("fr") => vec![SelectOption::new("paris", "Paris")],
        Some("us") => vec![SelectOption::new("nyc", "New York")],
        _ => Vec::new(),
    }
}

fn country() -> Select {
    Select::make("country")
        .options([("fr", "France"), ("us", "United States")])
        .live()
        .after_state_updated(|context: Context| async move {
            context.state().set("city", Value::Null);
            Ok(())
        })
}

fn city() -> Select {
    Select::make("city").options_using(|context: Context| async move { Ok(cities(&context)) })
}

/// The request that sends the change to the field at the state path `name` to the form.
fn update(name: &str, state: &Value) -> Value {
    json!({ "component": "settings", "method": "afterStateUpdated", "state": state, "updated": [name] })
}

#[laravel::test]
async fn a_live_field_renders_the_form_again_with_the_state_its_hook_set() {
    // The label reads the country only some of the time, as a callback that also depends on
    // the time or the database would, so it renders right only if every callback runs again.
    let reads_country = Arc::new(AtomicBool::new(false));
    let label_reads = Arc::clone(&reads_country);
    let app = common::form_app(
        Form::make("settings").schema([
            Component::from(country()),
            Section::make("Address")
                .schema([city().label_using(move |context: Context| {
                    let reads = label_reads.load(Ordering::SeqCst);
                    async move {
                        Ok(match context.state().get_string("city") {
                            _ if !reads => "City".to_owned(),
                            Some(city) => format!("City ({city})"),
                            None => format!("City in {}", context.state().get_string("country").unwrap_or_default()),
                        })
                    }
                })])
                .into(),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.afterStateUpdated", true)
        .equals(
            "page.schema.0.schema.0.props.live",
            json!({ "onBlur": false, "debounce": null }),
        )
        .equals("page.schema.0.schema.1.schema.0.props.label", "City")
        .equals("page.schema.0.schema.1.schema.0.props.options", json!([]));

    reads_country.store(true, Ordering::SeqCst);

    let response = app
        .post(METHODS)
        .json(update("country", &json!({ "country": "us", "city": "paris" })))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null)
        // The hook cleared the city, and the form renders with that.
        .assert_json_path("state", json!({ "city": null }))
        .assert_json_path("schema.1.schema.0.key", "settings.city")
        .assert_json_path("schema.1.schema.0.props.label", "City in us")
        .assert_json_path(
            "schema.1.schema.0.props.options",
            json!([{ "value": "nyc", "label": "New York" }]),
        )
        .json();

    assert!(response.get("nodes").is_none(), "{response}");
}

#[laravel::test]
async fn a_live_field_can_render_only_some_components_again() {
    let preview = || {
        Component::render_using("preview", |context: Context| async move {
            Ok(json!({ "country": context.state().get("country") }))
        })
        .key("preview")
    };
    let app = common::form_app(
        Form::make("settings").schema([
            Component::from(country().renders_only(["city", "preview"])),
            Section::make("Address")
                .schema([Component::from(city()), preview()])
                .into(),
            Select::make("region")
                .live()
                .renders_only_itself()
                .helper_text_using(|context: Context| async move {
                    Ok(context
                        .state()
                        .get_string("region")
                        .map_or_else(String::new, |region| format!("In {region}")))
                })
                .options([("north", "North")])
                .into(),
            TextInput::make("name").into(),
        ]),
    );

    let response = app
        .post(METHODS)
        .json(update("country", &json!({ "country": "fr" })))
        .await
        .assert_ok()
        .json();
    let keys: Vec<&String> = response["nodes"].as_object().expect("nodes").keys().collect();

    // Nodes are keyed by their absolute keys, which a section without a key doesn't change.
    assert_eq!(keys, ["settings.city", "settings.preview"]);
    assert_eq!(
        response["nodes"]["settings.city"]["props"]["options"],
        json!([{ "value": "paris", "label": "Paris" }])
    );
    assert_eq!(
        response["nodes"]["settings.preview"]["props"],
        json!({ "country": "fr" })
    );
    assert!(response.get("schema").is_none(), "{response}");

    let response = app
        .post(METHODS)
        .json(update("region", &json!({ "region": "north" })))
        .await
        .assert_ok()
        .json();
    let keys: Vec<&String> = response["nodes"].as_object().expect("nodes").keys().collect();

    assert_eq!(keys, ["settings.region"]);
    assert_eq!(response["nodes"]["settings.region"]["props"]["helperText"], "In north");

    // A request renders the keys that every field changed in it asks for, and the whole form when
    // one of them doesn't render partially.
    let response = app
        .post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "country": "fr", "region": "north" },
            "updated": ["country", "region"],
        }))
        .await
        .assert_ok()
        .json();
    let keys: Vec<&String> = response["nodes"].as_object().expect("nodes").keys().collect();

    assert_eq!(keys, ["settings.city", "settings.preview", "settings.region"]);

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "region": "north" },
            "updated": ["name"],
        }))
        .await
        .assert_ok()
        .assert_json_path("schema.0.key", "settings.country");
}

/// A contact field whose settings follow the contact method.
fn contact() -> TextInput {
    TextInput::make("contact")
        .live_on_blur()
        .label_using(|context: Context| async move {
            Ok(match context.state().get_string("method").as_deref() {
                Some("email") => "Email address".to_owned(),
                _ => "Phone number".to_owned(),
            })
        })
        .email_using(
            |context: Context| async move { Ok(context.state().get_string("method").as_deref() == Some("email")) },
        )
        .required_using(|context: Context| async move { Ok(context.state().get_string("method").is_some()) })
        .placeholder_using(
            |context: Context| async move { Ok(context.state().get_string("method").unwrap_or_default()) },
        )
        .prefix_using(|context: Context| async move {
            Ok(if context.state().get_string("method").as_deref() == Some("phone") {
                "+"
            } else {
                ""
            }
            .to_owned())
        })
        .suffix_using(|_| async { Ok(String::new()) })
        .max_length_using(|context: Context| async move {
            Ok(if context.state().get_string("method").as_deref() == Some("phone") {
                5
            } else {
                0
            })
        })
}

#[laravel::test]
async fn a_fields_settings_can_read_the_forms_state() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "method": "email" })) })
            .schema([
                Component::from(
                    Select::make("method")
                        .options([("email", "Email"), ("phone", "Phone")])
                        .live_debounce(std::time::Duration::from_millis(500))
                        .placeholder_using(|_| async { Ok("Choose".to_owned()) }),
                ),
                contact().into(),
                TextInput::make("vat_number")
                    .required()
                    .visible_using(|context: Context| async move {
                        Ok(context.state().get_string("method").as_deref() == Some("phone"))
                    })
                    .into(),
            ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.live",
            json!({ "onBlur": false, "debounce": 500 }),
        )
        .equals("page.schema.0.schema.0.props.placeholder", "Choose")
        .equals(
            "page.schema.0.schema.1.props",
            json!({
                "name": "contact",
                "label": "Email address",
                "type": "email",
                "placeholder": "email",
                "helperText": null,
                "prefix": null,
                "suffix": null,
                "required": true,
                "disabled": false,
                "maxLength": null,
                "afterStateUpdated": false,
                "live": { "onBlur": true, "debounce": null },
            }),
        )
        // A hidden field keeps its place, without props.
        .equals(
            "page.schema.0.schema.2",
            json!({ "type": "text-input", "key": "settings.vat_number", "hidden": true, "props": {} }),
        );

    // Email validation follows the method, and the hidden VAT number isn't required or submitted.
    app.post(METHODS)
        .json(common::submit(
            json!({ "method": "email", "contact": "12345", "vat_number": "ignored" }),
        ))
        .await
        .assert_errors(&["contact"])
        .assert_no_errors(&["vat_number"]);
    app.post(METHODS)
        .json(common::submit(
            json!({ "method": "email", "contact": "dan@example.com", "vat_number": "ignored" }),
        ))
        .await
        .assert_saved();
    assert_eq!(
        submitted.get(),
        Some(json!({ "method": "email", "contact": "dan@example.com" }))
    );

    // A phone number has a limit, and shows the VAT number, which is then required.
    app.post(METHODS)
        .json(common::submit(json!({ "method": "phone", "contact": "123456" })))
        .await
        .assert_errors(&["contact", "vat_number"]);

    // Without a method, the contact isn't required.
    app.post(METHODS)
        .json(common::submit(json!({ "method": null, "contact": "" })))
        .await
        .assert_saved();

    app.post(METHODS)
        .json(update("method", &json!({ "method": "phone" })))
        .await
        .assert_ok()
        .assert_json_path("schema.1.props.label", "Phone number")
        .assert_json_path("schema.1.props.type", "text")
        .assert_json_path("schema.1.props.prefix", "+")
        .assert_json_path("schema.1.props.maxLength", 5)
        .assert_json_path("schema.2.props.name", "vat_number")
        .assert_json_path("schema.2.props.required", true);
}

/// A callback that disables a field unless the plan is paid.
async fn unpaid(context: Context) -> laravel::Result<bool> {
    Ok(context.state().get_string("plan").as_deref() != Some("paid"))
}

#[laravel::test]
async fn a_field_disabled_or_hidden_by_the_state_keeps_its_value_and_skips_its_hook() {
    let note = |text: &'static str| {
        move |context: Context| async move {
            context.state().set("note", text);
            Ok(())
        }
    };
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "price": "10" })) })
            .schema([
                Component::from(Select::make("plan").options([("free", "Free"), ("paid", "Paid")])),
                TextInput::make("price")
                    .disabled_using(unpaid)
                    .after_state_updated(note("price"))
                    .into(),
                TextInput::make("coupon")
                    .hidden_using(unpaid)
                    .after_state_updated(note("coupon"))
                    .into(),
                TextInput::make("note").into(),
                // Hooks that disable and enable the price as they set it.
                TextInput::make("downgrade")
                    .after_state_updated(|context: Context| async move {
                        context.state().set("plan", "free");
                        context.state().set("price", "0");
                        Ok(())
                    })
                    .into(),
                TextInput::make("upgrade")
                    .after_state_updated(|context: Context| async move {
                        context.state().set("plan", "paid");
                        context.state().set("price", "25");
                        Ok(())
                    })
                    .into(),
            ]),
    );

    let update_holding = |name: &str, state: &Value| {
        let all = json!({ "plan": "free", "price": "", "coupon": "", "note": "", "downgrade": "", "upgrade": "" });
        update(name, &common::holding(all, state.clone()))
    };

    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "free", "price": "0", "coupon": "FREE" }),
        ))
        .await
        .assert_saved();
    let values = submitted.get().expect("submitted");
    assert_eq!(values.get("price"), None);
    assert_eq!(values.get("coupon"), None);

    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "paid", "price": "0", "coupon": "FREE" }),
        ))
        .await
        .assert_saved();
    let values = submitted.get().expect("submitted");
    assert_eq!(
        (values.get("price"), values.get("coupon")),
        (Some(&json!("0")), Some(&json!("FREE")))
    );

    // The hooks of a disabled or hidden field don't run, but its change still reaches the server.
    for name in ["price", "coupon"] {
        let response = app
            .post(METHODS)
            .json(update_holding(name, &json!({ "plan": "free" })))
            .await
            .assert_ok()
            .json();
        assert!(response.get("state").is_none(), "{response}");
    }

    app.post(METHODS)
        .json(update_holding("price", &json!({ "plan": "paid" })))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "note": "price" }));

    // A value set on a field that a hook disables is dropped, since submitting keeps its initial
    // value, and one set on a field that a hook enables is kept.
    app.post(METHODS)
        .json(update_holding("downgrade", &json!({ "plan": "paid", "price": "30" })))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "plan": "free" }));
    app.post(METHODS)
        .json(update_holding("upgrade", &json!({ "plan": "free" })))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "plan": "paid", "price": "25" }));
}

#[laravel::test]
async fn a_field_disabled_by_another_disabled_field_keeps_its_value() {
    let app = common::form_app(
        Form::make("settings")
            .fill_using(|_| async { Ok(json!({ "plan": "free", "price": "10" })) })
            .schema([
                Component::from(
                    Select::make("plan")
                        .options([("free", "Free"), ("paid", "Paid")])
                        .disabled(),
                ),
                TextInput::make("price").disabled_using(unpaid).into(),
                Select::make("owner")
                    .search_using(|context: Context, _: String| async move {
                        Ok(vec![SelectOption::new(
                            "1",
                            context.state().get_string("price").unwrap_or_default(),
                        )])
                    })
                    .option_label_using(|_, _| async { Ok(None) })
                    .into(),
            ]),
    );

    // The request claims the paid plan, which would enable the price, but the plan is disabled, so
    // it's free and the price keeps its value too.
    app.post(METHODS)
        .json(json!({
            "component": "settings.owner",
            "method": "search",
            "arguments": { "search": "x" },
            "state": { "plan": "paid", "price": "0" },
        }))
        .await
        .assert_ok()
        .assert_json_path("result.0.label", "10");
}

#[laravel::test]
async fn a_hook_gets_its_fields_old_value() {
    let slug = |title: &str| title.to_lowercase().replace(' ', "-");
    let app = common::form_app(
        Form::make("settings").schema([
            Component::from(
                TextInput::make("title").after_state_updated(move |context: Context| async move {
                    let state = context.state();
                    let old = context.old().as_str().unwrap_or_default().to_owned();

                    // A slug the user edited keeps its value.
                    if state.get_string("slug").unwrap_or_default() == slug(&old) {
                        state.set("slug", slug(&state.get_string("title").unwrap_or_default()));
                    }

                    Ok(())
                }),
            ),
            TextInput::make("slug").into(),
            // Echoes its old value, in the type its own values have.
            TextInput::make("code")
                .after_state_updated(|context: Context| async move {
                    context.state().set("echo", context.old().clone());
                    Ok(())
                })
                .into(),
            TextInput::make("echo").into(),
            // Describes its old value as text.
            Select::make("tags")
                .multiple()
                .options([("a", "A"), ("b", "B")])
                .after_state_updated(|context: Context| async move {
                    context.state().set("echo", context.old().to_string());
                    Ok(())
                })
                .into(),
        ]),
    );
    let send = |state: Value, updated: Value, old: Value| {
        let all = json!({ "title": "", "slug": "", "code": "", "echo": "", "tags": [] });
        json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": common::holding(all, state),
            "updated": updated,
            "old": old,
        })
    };

    app.post(METHODS)
        .json(send(
            json!({ "title": "Hi there", "slug": "hello-world" }),
            json!(["title"]),
            json!({ "title": "Hello World" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "slug": "hi-there" }));

    let response = app
        .post(METHODS)
        .json(send(
            json!({ "title": "Hi there", "slug": "custom" }),
            json!(["title"]),
            json!({ "title": "Hello World" }),
        ))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");

    // Each hook gets its own field's old value, a number as the text a text input holds, and
    // `null` without one.
    app.post(METHODS)
        .json(send(
            json!({ "code": "6" }),
            json!(["code"]),
            json!({ "code": 5, "title": "x" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "echo": "5" }));
    app.post(METHODS)
        .json(send(json!({ "code": "6", "echo": "x" }), json!(["code"]), json!({})))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "echo": null }));

    // A multiple select's old value is its list, and `null` without one, not an empty list.
    for (old, echo) in [
        (json!({ "tags": ["a"] }), r#"["a"]"#),
        (json!({}), "null"),
        (json!({ "tags": null }), "null"),
    ] {
        app.post(METHODS)
            .json(send(json!({ "tags": ["a", "b"] }), json!(["tags"]), old))
            .await
            .assert_ok()
            .assert_json_path("state", json!({ "echo": echo }));
    }
}
