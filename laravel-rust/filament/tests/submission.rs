//! What a form submits: fields that aren't submitted, and hidden or disabled ones that opt in.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::Context;
use filament::expression::{state, value, when};
use filament::forms::{Form, Repeater, TextInput};
use filament::notifications::Notification;
use filament::schemas::{Component, Section};
use laravel::testing::prelude::*;
use laravel::validation::Rule;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission, Submitted};

#[laravel::test]
async fn form_notifications_default_to_saved_and_the_last_setting_wins() {
    for direct in [false, true] {
        for setting in [
            "unset",
            "without",
            "empty",
            "whitespace",
            "callback",
            "expression",
            "replaced",
            "title",
            "notification",
        ] {
            let form = Form::new("settings")
                .submit_directly(direct)
                .schema([TextInput::new("feedback").default(" \t\n")]);
            let form = match setting {
                "unset" => form,
                "without" => form
                    .success_notification_title("Replaced")
                    .without_success_notification(),
                "empty" => form
                    .success_notification_title("")
                    .failure_notification_title(""),
                "whitespace" => form
                    .success_notification_title(" \t\n")
                    .failure_notification_title(" \t\n"),
                "callback" => form
                    .success_notification_title(|context: Context| async move {
                        Ok(context.get_string("feedback").expect("initial form state"))
                    })
                    .failure_notification_title(|context: Context| async move {
                        Ok(context.get_string("feedback").expect("initial form state"))
                    }),
                "expression" => form
                    .success_notification_title(when(
                        state("feedback").is(" \t\n"),
                        " \t\n",
                        "Unexpected",
                    ))
                    .failure_notification_title(when(
                        state("feedback").is(" \t\n"),
                        " \t\n",
                        "Unexpected",
                    )),
                "replaced" => form
                    .success_notification(|_: Context| async {
                        Err::<Notification, _>(laravel::Error::msg("replaced callback ran"))
                    })
                    .success_notification_title(""),
                "title" => form
                    .success_notification(Notification::new().title("Replaced"))
                    .success_notification_title("Profile saved")
                    .failure_notification_title("Could not save your profile"),
                "notification" => form
                    .success_notification_title("Replaced")
                    .success_notification(
                        Notification::new()
                            .id("profile")
                            .title("Profile saved")
                            .body("Ada is up to date.")
                            .info()
                            .persistent(true),
                    )
                    .failure_notification(|_: Context| async {
                        Ok(Notification::new().title("Could not save your profile"))
                    }),
                _ => unreachable!(),
            };
            let app = common::form_app(form);
            let response = app.get(PAGE).await;
            let page = response.assert_ok().assert_inertia();
            let props = page.prop("page.schema.0.props").expect("form props");
            let success = match setting {
                "unset" if !direct => Some(json!({ "title": "Saved" })),
                "title" => Some(json!({ "title": "Profile saved" })),
                "notification" => Some(json!({
                    "title": "Profile saved",
                    "body": "Ada is up to date.",
                    "status": "info",
                    "id": "profile",
                    "persistent": true,
                })),
                _ => None,
            };
            assert_eq!(
                props.get("successNotification"),
                success.as_ref(),
                "{setting}, direct={direct}"
            );
            let failure = matches!(setting, "title" | "notification")
                .then(|| json!({ "title": "Could not save your profile" }));
            assert_eq!(
                props.get("failureNotification"),
                failure.as_ref(),
                "{setting}, direct={direct}"
            );
        }
    }
}

#[laravel::test]
async fn fields_can_hide_what_users_type_transform_their_value_and_stay_out_of_the_submission() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("password")
                .password()
                .submit_using(|_, value: Value| async move {
                    Ok(json!(format!(
                        "hashed:{}",
                        value.as_str().unwrap_or_default()
                    )))
                })
                // An empty password keeps the current one.
                .submitted(|context: Context| async move {
                    Ok(context.get_string("password").is_some())
                }),
            TextInput::new("confirmation")
                .password()
                .required(true)
                .submitted(false),
            Repeater::new("drafts")
                .submitted(false)
                .schema([TextInput::new("text")]),
        )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.type", "password");

    let drafts = json!({ "drafts": ["a"], "drafts.a.text": "Draft" });
    app.post(METHODS)
        .json(common::submit(common::holding(
            drafts.clone(),
            json!({ "password": "secret", "confirmation": "secret" }),
        )))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "password": "hashed:secret" }))
    );

    app.post(METHODS)
        .json(common::submit(common::holding(
            drafts,
            json!({ "password": "", "confirmation": "x" }),
        )))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({})));

    // A field that isn't submitted still validates.
    app.post(METHODS)
        .json(common::submit(
            json!({ "password": "secret", "confirmation": "" }),
        ))
        .await
        .assert_errors(&["confirmation"]);
}

#[laravel::test]
async fn disabled_fields_start_with_their_default_and_a_disabled_repeater_keeps_its_items() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "locked": [{ "name": "Ada" }] })) })
            .schema((
                Repeater::new("members").schema((
                    TextInput::new("name"),
                    TextInput::new("role").default("member").disabled(true),
                )),
                Repeater::new("locked")
                    .disabled(true)
                    .schema([TextInput::new("name")]),
            )),
    );

    // A new item's disabled field reaches the browser with its default.
    let response = app
        .post(METHODS)
        .json(common::call(
            "settings.members",
            "add",
            json!({}),
            json!({ "members": [], "locked": ["0"], "locked.0.name": "Ada" }),
        ))
        .await
        .assert_ok()
        .json();
    let added = response["state"]["members"][0]
        .as_str()
        .expect("a key")
        .to_owned();
    assert_eq!(response["state"][format!("members.{added}.role")], "member");

    // On the next request, it keeps its default whatever the browser sends, and items sent
    // for a disabled repeater don't appear.
    app.post(METHODS)
        .json(common::submit(json!({
            "members": [added.clone()],
            format!("members.{added}.name"): "Grace",
            format!("members.{added}.role"): "admin",
            "locked": ["0", "x"],
            "locked.0.name": "Changed",
            "locked.x.name": "Forged",
        })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "members": [{ "name": "Grace" }] })),
        "disabled fields aren't submitted"
    );

    let response = app
        .post(METHODS)
        .json(common::update(
            "members",
            &json!({ "members": [], "locked": ["0", "x"], "locked.0.name": "Changed", "locked.x.name": "Forged" }),
        ))
        .await
        .assert_ok()
        .json();
    assert!(response.get("state").is_none(), "{response}");
}

#[laravel::test]
async fn hundreds_of_new_items_restore_protected_defaults_with_a_bounded_schema_callback_budget() {
    let submitted = Submitted::default();
    let evaluations = Arc::new(AtomicUsize::new(0));
    let app = common::form_app(submitted.form().schema([Section::new("Members").schema(
        move |_: Context| {
            let evaluations = Arc::clone(&evaluations);
            async move {
                if evaluations.fetch_add(1, Ordering::Relaxed) >= 100 {
                    return Err(laravel::Error::msg(
                        "schema callback resource budget exceeded",
                    ));
                }

                Ok(["members", "guests"]
                    .into_iter()
                    .map(|name| {
                        Repeater::new(name)
                            .max_items_for_processing(250)
                            .schema([
                                TextInput::new("role")
                                    .default("member")
                                    .disabled(true)
                                    .submitted_when_disabled(true),
                                TextInput::new("name"),
                            ])
                            .into()
                    })
                    .collect::<Vec<Component>>())
            }
        },
    )]));
    let mut state = json!({});
    for name in ["members", "guests"] {
        state[name] = json!(
            (0..160)
                .map(|index| format!("new{index}"))
                .collect::<Vec<_>>()
        );
        for index in 0..160 {
            state[format!("{name}.new{index}.role")] = json!("forged");
            state[format!("{name}.new{index}.name")] = json!(format!("Member {index}"));
        }
    }

    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    let expected = json!(
        (0..160)
            .map(|index| json!({ "role": "member", "name": format!("Member {index}") }))
            .collect::<Vec<_>>()
    );
    assert_eq!(
        submitted.get(),
        Some(json!({ "members": expected, "guests": expected }))
    );
}

#[laravel::test]
async fn a_submission_leaves_out_what_isnt_submitted_wherever_it_is() {
    let cases: Vec<(&str, Vec<Component>, Value, Value)> = vec![
        (
            // Fields may share a state path, and the value is submitted when any of them submits it.
            "a shared state path that one field submits",
            vec![
                TextInput::new("x").submitted(false).into(),
                TextInput::new("x").key("copy").into(),
            ],
            json!({ "x": "kept" }),
            json!({ "x": "kept" }),
        ),
        (
            "dotted names that aren't submitted",
            vec![
                TextInput::new("title").into(),
                TextInput::new("config.max").disabled(true).into(),
                TextInput::new("config.moderated").submitted(false).into(),
            ],
            json!({ "title": "Title", "config.max": "50", "config.moderated": "yes", "config": "forged" }),
            json!({ "title": "Title" }),
        ),
        (
            // A section's state path doesn't save an empty object.
            "a section whose fields aren't submitted",
            vec![
                TextInput::new("title").into(),
                Section::new("Config")
                    .state_path("config")
                    .schema((
                        TextInput::new("max").disabled(true),
                        TextInput::new("moderated").hidden(true),
                    ))
                    .into(),
            ],
            json!({ "title": "Title", "config.max": "50", "config.moderated": "yes" }),
            json!({ "title": "Title" }),
        ),
        (
            // Inside an item, fields read relative to it, and a field that isn't submitted or is
            // hidden is left out.
            "the fields of a repeater's items",
            vec![
                TextInput::new("title").into(),
                Repeater::new("members")
                    .schema((
                        TextInput::new("name").submit_using(
                            |context: Context, _: Value| async move {
                                Ok(json!(format!(
                                    "{} at {}",
                                    context.get_string("name").unwrap_or_default(),
                                    context.get_string("../../title").unwrap_or_default()
                                )))
                            },
                        ),
                        TextInput::new("secret").submitted(false),
                        TextInput::new("gone").hidden(true),
                    ))
                    .into(),
            ],
            json!({ "title": "Acme", "members": ["a"], "members.a.name": "Ada", "members.a.secret": "s", "members.a.gone": "g" }),
            json!({ "title": "Acme", "members": [{ "name": "Ada at Acme" }] }),
        ),
    ];

    for (name, schema, state, want) in cases {
        let submitted = Submitted::default();
        let app = common::form_app(submitted.form().schema(schema));

        app.post(METHODS)
            .json(common::submit(state))
            .await
            .assert_submitted();
        assert_eq!(submitted.get(), Some(want), "{name}");
    }
}

#[laravel::test]
async fn derived_item_values_use_protected_siblings_and_hook_edits_before_validation() {
    let submitted = Submitted::default();
    let unused = |_| async { Err::<Value, _>(laravel::Error::msg("inactive derivation ran")) };
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("region")
                .disabled(true)
                .default("UK")
                .derive_using(unused),
            TextInput::new("name")
                .disabled(true)
                .submitted_when_disabled(true)
                .default("Sam")
                .derive_using(unused)
                .without_derive_using(),
            Repeater::new("lines").default_items(0).schema((
                TextInput::new("code")
                    .disabled(true)
                    .submitted_when_disabled(true)
                    .derive_using(unused)
                    .derive_using(|context| async move {
                        let region = context.get_string("/region").unwrap_or_default();
                        assert_eq!(region, "UK");
                        let number = context.get_string("number").unwrap_or_default();
                        context.set("number", "isolated");
                        Ok(format!("{region}-{number}"))
                    })
                    .rule(Rule::max_length(5))
                    .submit_using(|_, value| async move {
                        Ok(json!(value.as_str().unwrap().to_lowercase()))
                    }),
                TextInput::new("number")
                    .submitted_when_disabled(true)
                    .derive_using(unused)
                    .after_state_updated(|context| async move {
                        context.set("code", "hook");
                        context.set("number", "81");
                        Ok(())
                    }),
                TextInput::new("copy")
                    .disabled(true)
                    .submitted_when_disabled(true)
                    .default(|context: Context| async move {
                        Ok(context.get_string("code").unwrap_or_default())
                    }),
                TextInput::new("price")
                    .default("safe")
                    .disabled(state("code").is("UK-81"))
                    .submitted_when_disabled(true),
            )),
        )),
    );
    let mut request = common::submit(json!({
        "region": "US", "name": "Eve", "lines": ["new"], "lines.new.code": "bad",
        "lines.new.number": "512", "lines.new.copy": "bad", "lines.new.price": "forged",
    }));
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_errors(&["lines.new.code"]);
    assert_eq!(submitted.get(), None);

    request["updated"] = json!(["lines.new.number"]);
    app.post(METHODS).json(request).await.assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "name": "Sam",
            "lines": [{"code": "uk-81", "number": "81", "copy": "UK-81", "price": "safe"}],
        }))
    );
}

#[laravel::test]
async fn derived_values_are_normalized_before_dependent_defaults_and_protection_settle() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted.form().schema((
            TextInput::new("name"),
            TextInput::new("label").default(|context: Context| async move {
                Ok(format!(
                    "size:{}",
                    context.get_string("size").unwrap_or_default()
                ))
            }),
            TextInput::new("size")
                .disabled(true)
                .submitted_when_disabled(true)
                .derive_using(|context| async move {
                    Ok(context.get_string("name").unwrap_or_default().len())
                }),
            TextInput::new("locked")
                .default("safe")
                .disabled(state("size").is("3"))
                .submitted_when_disabled(true),
        )),
    );
    app.get(PAGE)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.state.size", "0");
    app.post(METHODS)
        .json(common::submit(
            json!({"name": "Sam", "size": "0", "locked": "forged"}),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "name": "Sam", "size": "3", "label": "size:3", "locked": "safe",
        }))
    );
}

#[laravel::test]
async fn hidden_or_disabled_fields_that_opt_in_are_submitted() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async {
                Ok(json!({ "locked": "server", "token": "t0", "items": [{ "name": "Ada" }] }))
            })
            .schema((
                // A disabled field submits the server's value, whatever the browser sends.
                TextInput::new("locked")
                    .disabled(true)
                    .submitted_when_disabled(true),
                // A field an `Expression` hides submits the browser's value, validated.
                TextInput::new("secret")
                    .required(true)
                    .hidden(state("locked").is_filled())
                    .submitted_when_hidden(true),
                // One a fixed value hides submits the server's value, as a disabled one does.
                TextInput::new("token")
                    .hidden(true)
                    .submitted_when_hidden(true),
                // One that's both needs both.
                TextInput::new("both")
                    .hidden(true)
                    .disabled(true)
                    .submitted_when_hidden(true),
                // A field with items that opts in covers the fields inside it.
                Repeater::new("items")
                    .disabled(true)
                    .submitted_when_disabled(true)
                    .schema([TextInput::new("name")]),
                Repeater::new("notes")
                    .hidden(state("locked").is_filled())
                    .submitted_when_hidden(|context: Context| async move {
                        Ok(context.get_string("secret").as_deref() != Some("skip"))
                    })
                    .schema([TextInput::new("text")]),
            )),
    );

    let state = |secret: &str| {
        json!({
            "locked": "forged",
            "secret": secret,
            "token": "forged",
            "both": "b",
            "items": ["0"],
            "items.0.name": "Forged",
            "notes": ["n"],
            "notes.n.text": "Note",
        })
    };

    app.post(METHODS)
        .json(common::submit(state("s")))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({
            "locked": "server",
            "secret": "s",
            "token": "t0",
            "items": [{ "name": "Ada" }],
            "notes": [{ "text": "Note" }],
        }))
    );

    app.post(METHODS)
        .json(common::submit(state("skip")))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(
            json!({ "locked": "server", "secret": "skip", "token": "t0", "items": [{ "name": "Ada" }] })
        )
    );

    app.post(METHODS)
        .json(common::submit(state("")))
        .await
        .assert_errors(&["secret"]);
}

#[laravel::test]
async fn an_opted_in_field_inside_a_repeater_that_isnt_submitted_isnt_submitted_or_validated() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .schema([Repeater::new("items")
                .hidden(true)
                .schema([TextInput::new("name")
                    .required(true)
                    .submitted_when_hidden(true)])]),
    );

    app.post(METHODS)
        .json(common::submit(
            json!({ "items": ["k1"], "items.k1.name": "" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({})));
}

#[laravel::test]
async fn a_disabled_field_that_opts_in_validates_a_value_a_field_that_isnt_disabled_shares() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "code": "abc" })) })
            .schema((
                // The browser holds the value of a path that a field it can show again, hidden by
                // an `Expression`, shares, so a disabled field that opts in validates it.
                TextInput::new("code")
                    .key("a")
                    .hidden(value(true).is_true())
                    .max_length(3),
                TextInput::new("code")
                    .key("b")
                    .hidden(true)
                    .disabled(true)
                    .max_length(3)
                    .submitted_when_hidden(true)
                    .submitted_when_disabled(true),
            )),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "code": "xyz" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "code": "xyz" })));

    app.post(METHODS)
        .json(common::submit(json!({ "code": "too-long" })))
        .await
        .assert_errors(&["code"]);
}

#[laravel::test]
async fn a_field_hidden_by_a_fixed_value_or_a_closure_keeps_its_initial_value_for_expressions_and_callbacks()
 {
    let hidden_by: [(&str, Component); 3] = [
        (
            "a fixed value",
            TextInput::new("approved").hidden(true).into(),
        ),
        (
            "a closure",
            TextInput::new("approved")
                .hidden(|_: Context| async { Ok(true) })
                .into(),
        ),
        (
            "a section",
            Section::new("Review")
                .hidden(true)
                .schema([TextInput::new("approved")])
                .into(),
        ),
    ];

    for (name, approved) in hidden_by {
        let submitted = Submitted::default();
        let app = common::form_app(
            submitted
                .form()
                .fill_using(|_| async { Ok(json!({ "approved": "", "payout": "safe" })) })
                .schema((
                    approved,
                    TextInput::new("payout")
                        .disabled(state("approved").is_blank())
                        .submitted_when_disabled(true),
                    TextInput::new("seen").submit_using(|context: Context, _| async move {
                        Ok(context.get("approved"))
                    }),
                )),
        );

        app.post(METHODS)
            .json(common::submit(
                json!({ "approved": "yes", "payout": "evil", "seen": "" }),
            ))
            .await
            .assert_submitted();
        assert_eq!(
            submitted.get(),
            Some(json!({ "payout": "safe", "seen": "" })),
            "{name}"
        );
    }

    // A field an `Expression` hides shows again as the user changes the form, so it keeps the
    // browser's value.
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "approved": "", "payout": "safe" })) })
            .schema((
                TextInput::new("approved").hidden(state("payout").is_filled()),
                TextInput::new("payout").disabled(state("approved").is_blank()),
            )),
    );

    app.post(METHODS)
        .json(common::submit(
            json!({ "approved": "yes", "payout": "chosen" }),
        ))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "payout": "chosen" })));
}

#[laravel::test]
async fn the_browser_never_gets_the_value_of_a_field_hidden_by_a_fixed_value_or_a_closure() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .fill_using(|_| async {
                Ok(json!({
                    "note": "s3cret-fixed",
                    "cost": "s3cret-closure",
                    "audit": [{ "by": "s3cret-item" }],
                    "shown_later": "s3cret-expression",
                    "locked": "visible",
                }))
            })
            .schema((
                TextInput::new("name"),
                TextInput::new("note").hidden(true),
                TextInput::new("cost").hidden(|_: Context| async { Ok(true) }),
                Repeater::new("audit")
                    .hidden(true)
                    .schema([TextInput::new("by")]),
                // The browser shows a field an `Expression` hides again, and a disabled one, so it
                // needs their values.
                TextInput::new("shown_later").hidden(state("name").is_blank()),
                TextInput::new("locked").disabled(true),
            )),
    );

    app.get(PAGE).await.assert_inertia().equals(
        "page.schema.0.props.state",
        json!({ "name": "", "shown_later": "s3cret-expression", "locked": "visible" }),
    );

    // Neither does a method's response, which sends the values the browser has none for.
    let response = app
        .post(METHODS)
        .json(common::update("name", &json!({ "name": "x" })))
        .await
        .assert_ok()
        .json();
    assert_eq!(
        response["state"],
        json!({ "shown_later": "", "locked": "visible" })
    );

    let response = app
        .post(METHODS)
        .json(common::submit(json!({ "name": "x" })))
        .await
        .assert_submitted()
        .json();
    assert!(!response.to_string().contains("s3cret-fixed"), "{response}");
    assert!(
        !response.to_string().contains("s3cret-closure"),
        "{response}"
    );
    assert!(!response.to_string().contains("s3cret-item"), "{response}");
}

#[laravel::test]
async fn a_field_locked_by_a_value_the_browser_sent_unlocks_once_the_server_value_replaces_it() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "plan": "pro", "nickname": "old" })) })
            .schema((
                TextInput::new("plan").hidden(true),
                TextInput::new("nickname").disabled(|context: Context| async move {
                    Ok(context.get_string("plan").as_deref() != Some("pro"))
                }),
            )),
    );

    // The browser has no `plan`, which locks `nickname` until `plan` holds the server's "pro".
    app.post(METHODS)
        .json(common::submit(json!({ "nickname": "new" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "nickname": "new" })));
}

#[laravel::test]
async fn a_hidden_field_that_opts_in_doesnt_validate_the_server_value_a_shown_disabled_field_holds()
{
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "code": "abcd" })) })
            .schema((
                // The shown field is disabled, so the path holds the server's value, which the
                // user can't change, whatever the hidden one's rules say.
                TextInput::new("code")
                    .key("a")
                    .hidden(value(true).is_true())
                    .max_length(3)
                    .submitted_when_hidden(true),
                TextInput::new("code").key("b").disabled(true),
            )),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "code": "xy" })))
        .await
        .assert_submitted();
    assert_eq!(submitted.get(), Some(json!({ "code": "abcd" })));
}

#[laravel::test]
async fn a_field_that_appears_in_a_locked_repeaters_item_gets_its_default_not_the_browsers_value() {
    let submitted = Submitted::default();
    let extra = Section::new("Extra").schema(|context: Context| async move {
        Ok(if context.get_string("/mode").as_deref() == Some("extra") {
            vec![TextInput::new("secret")]
        } else {
            Vec::new()
        })
    });
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "items": [{ "name": "Ada" }] })) })
            .schema((
                TextInput::new("mode"),
                Repeater::new("items")
                    .disabled(true)
                    .submitted_when_disabled(true)
                    .schema((TextInput::new("name"), extra)),
            )),
    );

    // `secret` wasn't there when the form filled, so it starts with its default.
    app.post(METHODS)
        .json(common::submit(json!({
            "mode": "extra",
            "items": ["0"],
            "items.0.name": "Forged",
            "items.0.secret": "forged",
        })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "mode": "extra", "items": [{ "name": "Ada", "secret": null }] }))
    );
}

#[laravel::test]
async fn an_expression_reads_a_field_hidden_by_a_fixed_value_as_null_as_the_browser_does() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({ "secret": "x" })) })
            .schema((
                TextInput::new("secret").hidden(true),
                // The browser never gets `secret`, so it shows `shown`, and so does the server.
                TextInput::new("shown").hidden(state("secret").is_filled()),
                // A closure still reads the value the server holds.
                TextInput::new("seen")
                    .submit_using(|context: Context, _| async move { Ok(context.get("secret")) }),
            )),
    );

    app.post(METHODS)
        .json(common::submit(json!({ "shown": "typed", "seen": "" })))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({ "shown": "typed", "seen": "x" }))
    );
}
