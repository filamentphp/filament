//! Live fields, which render the form again when they change, and the settings that read the
//! form's state each time it renders.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use filament::Context;
use filament::expression::{state, when};
use filament::forms::{Form, InputType, Select, SelectOption, TextInput};
use filament::props::{Prop, Props};
use filament::schemas::{Component, CustomComponent, Section, Text};
use laravel::testing::prelude::*;
use serde_json::Value;

use common::{METHODS, PAGE, Submission, Submitted};

fn country() -> Select {
    Select::new("country")
        .options([("fr", "France"), ("us", "United States")])
        .live(true)
        .after_state_updated(|context: Context| async move {
            context.state().set("city", Value::Null);
            Ok(())
        })
}

fn city() -> Select {
    Select::new("city").options(|context: Context| async move { Ok(common::cities(&context)) })
}

#[laravel::test]
async fn a_live_field_renders_the_form_again_with_the_state_its_hook_set() {
    // The label reads the country only some of the time, as a callback that also depends on
    // the time or the database would, so it renders right only if every callback runs again.
    let reads_country = Arc::new(AtomicBool::new(false));
    let label_reads = Arc::clone(&reads_country);
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(country()),
            Section::new("Address")
                .schema([city().label(move |context: Context| {
                    let reads = label_reads.load(Ordering::SeqCst);
                    async move {
                        Ok(match context.state().get_string("city") {
                            _ if !reads => "City".to_owned(),
                            Some(city) => format!("City ({city})"),
                            None => format!(
                                "City in {}",
                                context.state().get_string("country").unwrap_or_default()
                            ),
                        })
                    }
                })])
                .into(),
        ]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.props.live",
            json!({ "onBlur": false, "debounce": null }),
        )
        .equals("page.schema.0.schema.1.schema.0.props.label", "City")
        .equals("page.schema.0.schema.1.schema.0.props.options", json!([]));

    reads_country.store(true, Ordering::SeqCst);

    let response = app
        .post(METHODS)
        .json(common::update(
            "country",
            &json!({ "country": "us", "city": "paris" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null)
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
        CustomComponent::new("preview", |context: Context| async move {
            Ok(json!({ "country": context.state().get("country") }))
        })
        .key("preview")
        .into()
    };
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(
                country().partially_render_components_after_state_updated(["city", "preview"]),
            ),
            Section::new("Address")
                .schema([Component::from(city()), preview()])
                .into(),
            Select::new("region")
                .live(true)
                .partially_render_after_state_updated(true)
                .helper_text(|context: Context| async move {
                    Ok(context
                        .state()
                        .get_string("region")
                        .map_or_else(String::new, |region| format!("In {region}")))
                })
                .options([("north", "North")])
                .into(),
            TextInput::new("name").into(),
        ]),
    );

    let response = app
        .post(METHODS)
        .json(common::update("country", &json!({ "country": "fr" })))
        .await
        .assert_ok()
        .json();
    let keys = common::rendered_keys(&response);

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
        .json(common::update("region", &json!({ "region": "north" })))
        .await
        .assert_ok()
        .json();
    let keys = common::rendered_keys(&response);

    assert_eq!(keys, ["settings.region"]);
    assert_eq!(
        response["nodes"]["settings.region"]["props"]["helperText"],
        "In north"
    );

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
    let keys = common::rendered_keys(&response);

    assert_eq!(
        keys,
        ["settings.city", "settings.preview", "settings.region"]
    );

    app.post(METHODS)
        .json(common::update("name", &json!({ "region": "north" })))
        .await
        .assert_ok()
        .assert_json_path("schema.0.key", "settings.country");
}

#[laravel::test]
async fn whether_a_field_is_live_and_what_it_renders_can_come_from_callbacks() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("mode")),
            TextInput::new("title")
                .live(|context: Context| async move {
                    Ok(context.get_string("mode").as_deref() != Some("off"))
                })
                .live_on_blur(|context: Context| async move {
                    Ok(matches!(
                        context.get_string("mode").as_deref(),
                        Some("blur" | "slow")
                    ))
                })
                .live_debounce(|context: Context| async move {
                    Ok(match context.get_string("mode").as_deref() {
                        Some("slow") => Duration::from_millis(900),
                        _ => Duration::ZERO,
                    })
                })
                .partially_render_components_after_state_updated(|context: Context| async move {
                    Ok(if context.get_string("title").as_deref() == Some("all") {
                        Vec::new()
                    } else {
                        vec!["slug".to_owned()]
                    })
                })
                .into(),
            TextInput::new("slug").into(),
        ]),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.schema.1.props.live",
        json!({ "onBlur": false, "debounce": null }),
    );

    for (mode, live) in [
        ("blur", json!({ "onBlur": true, "debounce": null })),
        ("slow", json!({ "onBlur": true, "debounce": 900 })),
        ("off", Value::Null),
    ] {
        let response = app
            .post(METHODS)
            .json(common::update(
                "mode",
                &json!({ "mode": mode, "title": "", "slug": "" }),
            ))
            .await
            .assert_ok()
            .json();
        assert_eq!(response["schema"][1]["props"]["live"], live, "{mode}");
    }

    // The keys follow the state after the request's hooks.
    let response = app
        .post(METHODS)
        .json(common::update(
            "title",
            &json!({ "mode": "", "title": "one", "slug": "" }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["nodes"]
            .as_object()
            .map(|nodes| nodes.keys().cloned().collect::<Vec<_>>()),
        Some(vec!["settings.slug".to_owned()])
    );
    assert!(response.get("schema").is_none(), "{response}");

    let response = app
        .post(METHODS)
        .json(common::update(
            "title",
            &json!({ "mode": "", "title": "all", "slug": "" }),
        ))
        .await
        .assert_ok()
        .json();
    assert!(
        response.get("nodes").is_none() && response.get("schema").is_some(),
        "{response}"
    );
}

#[laravel::test]
async fn live_rejects_positive_submillisecond_delays_from_values_and_callbacks() {
    for debounce in [Duration::from_nanos(1), Duration::from_micros(999)] {
        for dynamic in [false, true] {
            let field = TextInput::new("title");
            let field = if dynamic {
                field.live_debounce(move |_: Context| async move { Ok(debounce) })
            } else {
                field.live_debounce(debounce)
            };
            let app = common::form_app(Form::new("settings").schema([field]));

            app.get(PAGE).await.assert_status(500);
        }
    }
}

#[laravel::test]
async fn one_setter_takes_each_form_of_live_and_its_keys() {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("off").live(false)),
            TextInput::new("blur").live_on_blur(true).into(),
            // The setter replaces what a shortcut set.
            TextInput::new("reset")
                .live_on_blur(true)
                .live(false)
                .into(),
            TextInput::new("title")
                .live(true)
                .partially_render_after_state_updated(true)
                .partially_render_components_after_state_updated(when(
                    state("title").is("wide"),
                    vec!["slug".to_owned(), "summary".to_owned()],
                    vec!["slug".to_owned()],
                ))
                .into(),
            TextInput::new("slug").into(),
            TextInput::new("summary").into(),
        ]),
    );

    let page = app.get(PAGE).await;
    for (index, live) in [
        Value::Null,
        json!({ "onBlur": true, "debounce": null }),
        Value::Null,
        json!({ "onBlur": false, "debounce": null }),
    ]
    .into_iter()
    .enumerate()
    {
        page.assert_inertia()
            .equals(&format!("page.schema.0.schema.{index}.props.live"), live);
    }

    // `partially_render_after_state_updated()` combines with keys that an expression works out on the server.
    for (title, keys) in [
        ("one", vec!["settings.slug", "settings.title"]),
        (
            "wide",
            vec!["settings.slug", "settings.summary", "settings.title"],
        ),
    ] {
        let response = app
            .post(METHODS)
            .json(common::update(
                "title",
                &json!({ "off": "", "blur": "", "reset": "", "title": title, "slug": "", "summary": "" }),
            ))
            .await
            .assert_ok()
            .json();
        let mut rendered = common::rendered_keys(&response);
        rendered.sort();
        assert_eq!(rendered, keys, "{title}");
    }
}

#[laravel::test]
async fn partially_render_after_state_updated_takes_false_or_a_closure_that_reads_the_state_after_the_hooks()
 {
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(
                TextInput::new("off")
                    .live(true)
                    .partially_render_after_state_updated(false),
            ),
            TextInput::new("title")
                .live(true)
                .after_state_updated(|context: Context| async move {
                    if context.get_string("title").as_deref() == Some("wide") {
                        context.set("mode", "wide");
                    }
                    Ok(())
                })
                .partially_render_after_state_updated(|context: Context| async move {
                    Ok(context.get_string("mode").as_deref() != Some("wide"))
                })
                .into(),
            TextInput::new("mode").into(),
        ]),
    );
    let state = |title: &str| json!({ "off": "", "title": title, "mode": "" });

    let response = app
        .post(METHODS)
        .json(common::update("off", &state("")))
        .await
        .assert_ok()
        .json();
    assert!(
        response.get("schema").is_some() && response.get("nodes").is_none(),
        "{response}"
    );

    let response = app
        .post(METHODS)
        .json(common::update("title", &state("one")))
        .await
        .assert_ok()
        .json();
    assert_eq!(common::rendered_keys(&response), ["settings.title"]);

    // The hook sets `mode`, so the closure renders the whole form.
    let response = app
        .post(METHODS)
        .json(common::update("title", &state("wide")))
        .await
        .assert_ok()
        .json();
    assert!(
        response.get("schema").is_some() && response.get("nodes").is_none(),
        "{response}"
    );
}

/// A contact field whose settings follow the contact method.
fn contact() -> TextInput {
    TextInput::new("contact")
        .live_on_blur(true)
        .label(|context: Context| async move {
            Ok(match context.state().get_string("method").as_deref() {
                Some("email") => "Email address".to_owned(),
                _ => "Phone number".to_owned(),
            })
        })
        .input_type(|context: Context| async move {
            Ok(
                if context.state().get_string("method").as_deref() == Some("email") {
                    InputType::Email
                } else {
                    InputType::Text
                },
            )
        })
        .required(
            |context: Context| async move { Ok(context.state().get_string("method").is_some()) },
        )
        .placeholder(|context: Context| async move {
            Ok(context.state().get_string("method").unwrap_or_default())
        })
        .prefix(|context: Context| async move {
            Ok(
                if context.state().get_string("method").as_deref() == Some("phone") {
                    "+"
                } else {
                    ""
                }
                .to_owned(),
            )
        })
        .suffix(|_| async { Ok(String::new()) })
        .max_length(|context: Context| async move {
            Ok(
                if context.state().get_string("method").as_deref() == Some("phone") {
                    5
                } else {
                    0
                },
            )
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
                    Select::new("method")
                        .options([("email", "Email"), ("phone", "Phone")])
                        .live_debounce(Duration::from_millis(500))
                        .placeholder(|_| async { Ok("Choose".to_owned()) }),
                ),
                contact().into(),
                TextInput::new("vat_number")
                    .required(true)
                    .visible(|context: Context| async move {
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
                "prefixIcon": null, "suffixIcon": null, "prefixIconColor": "gray",
                "suffixIconColor": "gray", "inlinePrefix": false, "inlineSuffix": false,
                "required": true,
                "disabled": false,
                "maxLength": null,
                "minLength": null, "inputMode": null, "autocomplete": null,
                "autocapitalize": null, "readOnly": false,
                "datalist": [],
                "revealable": false,
                "copyable": false,
                "copyMessage": "Copied",
                "copyMessageDuration": 2000.0,
                "minValue": null,
                "maxValue": null,
                "step": null,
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
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "method": "email", "contact": "dan@example.com" }))
    );

    // A phone number has a limit, and shows the VAT number, which is then required.
    app.post(METHODS)
        .json(common::submit(
            json!({ "method": "phone", "contact": "123456" }),
        ))
        .await
        .assert_errors(&["contact", "vat_number"]);

    // Without a method, the contact isn't required.
    app.post(METHODS)
        .json(common::submit(json!({ "method": null, "contact": "" })))
        .await
        .assert_submitted();

    app.post(METHODS)
        .json(common::update("method", &json!({ "method": "phone" })))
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
                Component::from(Select::new("plan").options([("free", "Free"), ("paid", "Paid")])),
                TextInput::new("price")
                    .disabled(unpaid)
                    .after_state_updated(note("price"))
                    .into(),
                TextInput::new("coupon")
                    .hidden(unpaid)
                    .after_state_updated(note("coupon"))
                    .into(),
                TextInput::new("note").into(),
                // Hooks that disable and enable the price as they set it.
                TextInput::new("downgrade")
                    .after_state_updated(|context: Context| async move {
                        context.state().set("plan", "free");
                        context.state().set("price", "0");
                        Ok(())
                    })
                    .into(),
                TextInput::new("upgrade")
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
        common::update(name, &common::holding(all, state.clone()))
    };

    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "free", "price": "0", "coupon": "FREE" }),
        ))
        .await
        .assert_submitted();
    let values = submitted.get().expect("submitted");
    assert_eq!(values.get("price"), None);
    assert_eq!(values.get("coupon"), None);

    app.post(METHODS)
        .json(common::submit(
            json!({ "plan": "paid", "price": "0", "coupon": "FREE" }),
        ))
        .await
        .assert_submitted();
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
        .json(update_holding(
            "downgrade",
            &json!({ "plan": "paid", "price": "30" }),
        ))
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
        Form::new("settings")
            .fill_using(|_| async { Ok(json!({ "plan": "free", "price": "10" })) })
            .schema([
                Component::from(
                    Select::new("plan")
                        .options([("free", "Free"), ("paid", "Paid")])
                        .disabled(true),
                ),
                TextInput::new("price").disabled(unpaid).into(),
                Select::new("owner")
                    .get_search_results_using(|context: Context, _: String| async move {
                        Ok(vec![SelectOption::new(
                            "1",
                            context.state().get_string("price").unwrap_or_default(),
                        )])
                    })
                    .get_option_labels_using(|_, _| async { Ok(Vec::new()) })
                    .into(),
            ]),
    );

    // The request claims the paid plan, which would enable the price, but the plan is disabled, so
    // it's free and the price keeps its value too.
    app.post(METHODS)
        .json(common::call(
            "settings.owner",
            "search",
            json!({ "search": "x" }),
            json!({ "plan": "paid", "price": "0" }),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.0.label", "10");
}

#[laravel::test]
async fn a_hook_gets_its_fields_old_value() {
    let slug = |title: &str| title.to_lowercase().replace(' ', "-");
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("title").after_state_updated(
                move |context: Context| async move {
                    let state = context.state();
                    let old = context.old().as_str().unwrap_or_default().to_owned();

                    // A slug the user edited keeps its value.
                    if state.get_string("slug").unwrap_or_default() == slug(&old) {
                        state.set("slug", slug(&state.get_string("title").unwrap_or_default()));
                    }

                    Ok(())
                },
            )),
            TextInput::new("slug").into(),
            // Echoes its old value, in the type its own values have.
            TextInput::new("code")
                .after_state_updated(|context: Context| async move {
                    context.state().set("echo", context.old().clone());
                    Ok(())
                })
                .into(),
            TextInput::new("echo").into(),
            // Describes its old value as text.
            Select::new("tags")
                .multiple(true)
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
        .json(send(
            json!({ "code": "6", "echo": "x" }),
            json!(["code"]),
            json!({}),
        ))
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

#[laravel::test]
async fn a_selects_old_number_is_the_text_it_holds() {
    let app = common::form_app(
        Form::new("settings").schema([
            Select::new("status")
                .options([("5", "Five"), ("6", "Six")])
                .after_state_updated(|context: Context| async move {
                    context
                        .state()
                        .set("echo", (context.old() == &json!("5")).to_string());
                    Ok(())
                })
                .into(),
            Component::from(TextInput::new("echo")),
        ]),
    );

    app.post(METHODS)
        .json(json!({
            "component": "settings",
            "method": "afterStateUpdated",
            "state": { "status": "6", "echo": "" },
            "updated": ["status"],
            "old": { "status": 5 },
        }))
        .await
        .assert_ok()
        .assert_json_path("state", json!({ "echo": "true" }));
}

#[laravel::test]
async fn expressions_read_numbers_a_hook_set_and_custom_components_send_them() {
    let label: Prop<String> = Prop::from(when(state("tags").is_in([1]), "one", "other"));
    let app = common::form_app(
        Form::new("settings").schema([
            Component::from(TextInput::new("trigger").live(true).after_state_updated(
                |context: Context| async move {
                    // JSON numbers, which expressions compare as the browser's, inside a list.
                    context.set("tags", json!([1, 2]));
                    Ok(())
                },
            )),
            Component::from(TextInput::new("tags")),
            Component::from(Text::new("").content(when(state("tags").is_in([1]), "yes", "no"))),
            CustomComponent::new("badge", move |context: Context| {
                let label = label.clone();
                async move { Props::new().prop("label", &label, &context).await }
            })
            .into(),
        ]),
    );

    let response = app
        .post(METHODS)
        .json(common::update(
            "trigger",
            &json!({ "trigger": "go", "tags": null }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["schema"][2]["props"]["content"], "yes");
    assert_eq!(response["schema"][3]["props"]["label"], "one");
    assert_eq!(
        response["schema"][3]["expressions"]["label"]["if"][0]["in"][0]["state"],
        "tags"
    );

    // The component keeps its setting, so the next render works it out again.
    let response = app
        .post(METHODS)
        .json(common::update(
            "tags",
            &json!({ "trigger": "", "tags": "3" }),
        ))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["schema"][3]["props"]["label"], "other");
}

#[laravel::test]
async fn expressions_read_a_number_too_large_for_a_float_as_infinity() {
    let app = common::form_app(Form::new("settings").schema([
        Component::from(TextInput::new("amount").live(true)),
        Component::from(Text::new("").content(when(
            state("amount").is_greater_than(0.0),
            "positive",
            "not positive",
        ))),
        Component::from(Text::new("").content(when(
            state("amount").is_less_than(0.0),
            "negative",
            "not negative",
        ))),
    ]));
    let huge = format!("1{}", "0".repeat(399));

    for (amount, positive, negative) in [
        (huge.clone(), "positive", "not negative"),
        (format!("-{huge}"), "not positive", "negative"),
    ] {
        let response = app
            .post(METHODS)
            .json(common::update("amount", &json!({ "amount": amount })))
            .await
            .assert_ok()
            .json();
        assert_eq!(response["schema"][1]["props"]["content"], positive);
        assert_eq!(response["schema"][2]["props"]["content"], negative);
    }
}
