//! Wizard settings, navigation actions and scoped validation inside a form.

use crate::common;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::Action;
use filament::expression::{state, when};
use filament::forms::{Form, InputType, Repeater, TextInput};
use filament::schemas::{Component, CustomComponent, Method, Section, Step, Wizard};
use filament::{Context, HtmlString, Page, Panel};
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::de::IgnoredAny;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

#[laravel::test]
async fn writing_methods_validate_by_ancestry_with_normalized_comparisons_but_no_submit_transforms()
{
    let transforms = Arc::new(AtomicUsize::new(0));
    let calls = Arc::clone(&transforms);
    let app = common::form_app(
        Form::new("settings").schema((
            CustomComponent::new("checker", ())
                .key("checker")
                .schema([
                    TextInput::new("confirmation")
                        .same("email")
                        .submit_using(move |_, value| {
                            calls.fetch_add(1, Ordering::SeqCst);
                            async move { Ok(value) }
                        }),
                    TextInput::new("hidden").required(true).hidden(true),
                ])
                .write_method("check", |context, _: IgnoredAny| async move {
                    context.validate_schema(".").await?;
                    context.validate_schema("settings.empty").await?;
                    Ok(true)
                })
                .write_method("unknown", |context, _: IgnoredAny| async move {
                    context.validate_schema("settings.missing").await
                })
                .method("read", |context, _: IgnoredAny| async move {
                    Ok(context.validate_schema(".").await.is_err())
                }),
            Section::new("Empty").key("empty"),
            TextInput::new("email").trim(true),
            TextInput::new("confirmation").key("other").min_length(10),
            TextInput::new("role").required(true),
        )),
    );
    let check = |method, confirmation| {
        common::call(
            "settings.checker",
            method,
            json!({}),
            json!({"email":"  ada  ", "confirmation":confirmation}),
        )
    };
    let failed = app
        .post(METHODS)
        .json(check("check", "wrong"))
        .await
        .assert_ok()
        .json();
    assert_eq!(failed["validatedPaths"], json!(["confirmation"]));
    assert_eq!(
        failed["errors"],
        json!({"confirmation":"The confirmation field must match email."})
    );
    app.post(METHODS)
        .json(check("read", "ada"))
        .await
        .assert_ok()
        .assert_json_path("result", true);
    app.post(METHODS)
        .json(check("unknown", "ada"))
        .await
        .assert_status(404);
    app.post(METHODS)
        .json(check("check", "ada"))
        .await
        .assert_ok()
        .assert_json_path("result", true)
        .assert_json_path("validatedPaths", json!(["confirmation"]));
    assert_eq!(transforms.load(Ordering::SeqCst), 0);
    app.post(METHODS)
        .json(common::submit(json!({"confirmation":"ada", "email":"ada"})))
        .await
        .assert_ok()
        .assert_errors(&["confirmation", "role"]);
    app.post(METHODS)
        .json(common::submit(
            json!({"confirmation":"ada@example.org", "email":"ada@example.org", "role":"editor"}),
        ))
        .await
        .assert_ok()
        .assert_submitted();
    assert_eq!(transforms.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn relative_validation_uses_the_writing_components_key_in_its_own_repeater_item() {
    let checker = CustomComponent::new("checker", ())
        .key("checkout")
        .schema((
            Section::new("Delivery")
                .key("delivery")
                .schema([TextInput::new("address").required(true)]),
            TextInput::new("name").required(true),
        ))
        .write_method("delivery", |context, _: IgnoredAny| async move {
            context.validate_schema("./delivery").await
        })
        .write_method("all", |context, _: IgnoredAny| async move {
            context.validate_schema(".").await
        })
        .write_method("missing", |context, _: IgnoredAny| async move {
            context.validate_schema("./missing").await
        });
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("orders").key("purchases").schema([checker])]),
    );
    let check = |method| {
        common::call(
            "settings.purchases.b.checkout",
            method,
            json!({}),
            json!({"orders":["a", "b"], "orders.b.address":"Home"}),
        )
    };
    app.post(METHODS)
        .json(check("delivery"))
        .await
        .assert_ok()
        .assert_json_path("validatedPaths", json!(["orders.b.address"]))
        .assert_json_missing_path("errors");
    app.post(METHODS)
        .json(check("all"))
        .await
        .assert_ok()
        .assert_json_path(
            "validatedPaths",
            json!(["orders.b.address", "orders.b.name"]),
        )
        .assert_errors(&["orders.b.name"]);
    app.post(METHODS)
        .json(check("missing"))
        .await
        .assert_status(404);
}

#[laravel::test]
async fn custom_writing_methods_can_settle_pending_container_hooks_before_validation() {
    let check =
        Method::write(|context, _: IgnoredAny| async move { context.validate_schema(".").await })
            .settle_updates(true);
    let checker = CustomComponent::new("checker", ())
        .key("contact")
        .schema([
            TextInput::new("alias"),
            TextInput::new("name").required(true),
        ])
        .after_state_updated(|context| async move {
            context.set("name", context.get("alias"));
            Ok(())
        })
        .methods([("check", check)])
        .write_method("preview", |context, _: IgnoredAny| async move {
            Ok(context.get("name"))
        });
    let app = common::form_app(
        Form::new("settings").schema((checker, TextInput::new("role").required(true))),
    );
    let pending = |method| {
        json!({
            "component":"settings.contact", "method":method, "arguments":{},
            "state":{"name":"Original", "alias":""}, "updated":["alias"]
        })
    };
    app.post(METHODS)
        .json(pending("check"))
        .await
        .assert_ok()
        .assert_json_path("state.name", "")
        .assert_json_path("errors", json!({"name":"The name field is required."}))
        .assert_json_path("validatedPaths", json!(["alias", "name"]));
    app.post(METHODS)
        .json(pending("preview"))
        .await
        .assert_ok()
        .assert_json_path("result", "Original")
        .assert_json_path("state.name", "");
}

#[laravel::test]
async fn scoped_errors_preserve_draft_edits_but_not_subject_replacements_or_excess_items() {
    let checker = CustomComponent::new("checker", ())
        .key("contact")
        .schema([TextInput::new("name")
            .required(true)
            .disabled(|context: Context| async move {
                Ok(*context.subject::<Value>()?.unwrap() == "Replacement")
            })])
        .write_method("check", |context, arguments: Value| async move {
            context.replace_subject(json!("Replacement"))?;
            context.set("note", "Edited");
            if arguments["add"] == true {
                context.set("members", json!({"a":{},"b":{}}));
            }
            let result = context.validate_schema(".").await;
            context.set("note", "After validation");
            result
        });
    let app = common::form_app(
        Form::new("settings")
            .subject(json!("Original"))
            .max_items_for_processing(1)
            .schema((
                checker,
                TextInput::new("note"),
                Repeater::new("members").schema([TextInput::new("email")]),
            )),
    );
    let check = |add| {
        common::call(
            "settings.contact",
            "check",
            json!({"add":add}),
            json!({"note":"", "members":[]}),
        )
    };
    app.post(METHODS)
        .json(check(false))
        .await
        .assert_ok()
        .assert_errors(&["name"])
        .assert_json_path("state.note", "Edited")
        .assert_json_path("schema.0.schema.0.props.disabled", false);
    app.post(METHODS)
        .json(check(true))
        .await
        .assert_ok()
        .assert_errors(&["name"])
        .assert_json_missing_path("state.note")
        .assert_json_missing_path("state.members");
}

#[laravel::test]
async fn replacing_a_scoped_validation_error_returns_the_business_error_and_rolls_back() {
    let check = Method::write(|context, _: IgnoredAny| async move {
        context.set("note", "Edited");
        if context.validate_schema("settings.contact").await.is_err() {
            return Err(InvalidInput::new().with("note", "Unavailable.").into());
        }
        Ok(())
    });
    let app = common::form_app(
        Form::new("settings").schema((
            CustomComponent::new("checker", ())
                .key("contact")
                .schema([TextInput::new("name").required(true)])
                .methods([("check", check.clone())]),
            TextInput::new("note"),
            Action::new("review").action(check),
        )),
    );
    let request = |component, method| {
        common::call(
            component,
            method,
            json!({}),
            json!({"name":"", "note":"Original"}),
        )
    };
    app.post(METHODS)
        .json(request("settings.review", "action"))
        .await
        .assert_ok()
        .assert_json_path("errors", json!({"note":"Unavailable."}))
        .assert_json_missing_path("state.note");
    app.post(METHODS)
        .json(request("settings.contact", "check"))
        .await
        .assert_status(422)
        .assert_json_path("errors", json!({"note":["Unavailable."]}));
}

#[laravel::test]
async fn next_settles_pending_ancestor_hooks_before_rechecking_access_and_validating_the_step() {
    let app = common::form_app(
        Form::new("settings").schema([Wizard::new([
            Step::new("Contact")
                .key("contact")
                .schema([
                    TextInput::new("alias"),
                    TextInput::new("name").required(true),
                ])
                .after_state_updated(|context| async move {
                    context.set("name", context.get("alias"));
                    Ok(())
                }),
            Step::new("Access").schema([TextInput::new("role").required(true)]),
        ])
        .next_action(|action: Action| action.disabled(state("name").is("Locked")))]),
    );
    let next = |alias| {
        json!({
            "component":"settings.wizard.nextAction.next", "method":"action",
            "arguments":{"currentStepKey":"settings.wizard.contact", "currentStepIndex":0},
            "state":{"name":"Original", "alias":alias}, "updated":["alias"]
        })
    };
    app.post(METHODS)
        .json(next(""))
        .await
        .assert_ok()
        .assert_json_path("state.name", "")
        .assert_json_path("errors", json!({"name":"The name field is required."}))
        .assert_json_path("validatedPaths", json!(["alias", "name"]));
    app.post(METHODS)
        .json(next("Locked"))
        .await
        .assert_forbidden();
    app.post(METHODS)
        .json(next("Ada"))
        .await
        .assert_ok()
        .assert_json_path("result", true)
        .assert_json_path("state.name", "Ada");
}

#[laravel::test]
async fn scoped_validation_and_after_hooks_read_converted_defaulted_and_protected_values() {
    let details = CustomComponent::new("checker", ())
        .key("details")
        .schema(|context: Context| async move {
            let mut fields = vec![
                TextInput::new("mode"),
                TextInput::new("owner").default("Ada").disabled(true),
            ];
            if context.get("mode") == "7" {
                fields.push(TextInput::new("region").default("West").required(true));
            }
            Ok(fields)
        })
        .write_method("check", |context, _: IgnoredAny| async move {
            context.set("mode", 7);
            context.set("owner", "Changed");
            context.validate_schema(".").await?;
            Ok(json!([
                context.get("mode"),
                context.get("region"),
                context.get("owner")
            ]))
        });
    let wizard = Wizard::new([
        Step::new("Contact")
            .key("contact")
            .schema([details])
            .before_validation(|context| async move {
                context.set("mode", 7);
                context.set("owner", "Changed");
                Ok(())
            })
            .after_validation(|context| async move {
                assert_eq!(context.get("mode"), "7");
                assert_eq!(context.get("owner"), "Ada");
                context.set("confirmed", context.get("region"));
                Ok(())
            }),
        Step::new("Review").schema([TextInput::new("confirmed")]),
    ]);
    let app = common::form_app(Form::new("settings").schema([wizard]));
    let draft = json!({"mode":"verify", "owner":"Ada"});
    app.post(METHODS)
        .json(common::call(
            "settings.wizard.contact.details",
            "check",
            json!({}),
            draft.clone(),
        ))
        .await
        .assert_ok()
        .assert_json_path("validatedPaths", json!(["mode", "owner", "region"]))
        .assert_json_path("result", json!(["7", "West", "Ada"]))
        .assert_json_path("state.mode", "7")
        .assert_json_path("state.region", "West")
        .assert_json_missing_path("state.owner");
    app.post(METHODS)
        .json(common::call(
            "settings.wizard.nextAction.next",
            "action",
            json!({"currentStepKey":"settings.wizard.contact", "currentStepIndex":0}),
            draft,
        ))
        .await
        .assert_ok()
        .assert_json_path("result", true)
        .assert_json_path("validatedPaths", json!(["mode", "owner", "region"]))
        .assert_json_path("state.confirmed", "West")
        .assert_json_path("state.mode", "7")
        .assert_json_path("state.region", "West")
        .assert_json_missing_path("state.owner");
}

fn contact_wizard() -> Wizard {
    Wizard::new(|context: Context| async move {
        let mut steps = Vec::new();
        if context.get("stage") != "review" {
            steps.push(
                Step::new("Contact")
                    .key("contact")
                    .hidden(state("stage").is("hidden"))
                    .schema(|context: Context| async move {
                        let mut fields: Vec<Component> = vec![
                            TextInput::new("name")
                                .required(|context: Context| async move {
                                    Ok(context.get("stage") != "review"
                                        || context.get("owner") == "Original")
                                })
                                .submitted_when_hidden(true)
                                .into(),
                        ];
                        if context.get("destination") == "review" {
                            fields.push(
                                TextInput::new("amount")
                                    .input_type(|context: Context| async move {
                                        Ok(if context.get("mode") == "7" {
                                            InputType::Numeric
                                        } else {
                                            InputType::Text
                                        })
                                    })
                                    .into(),
                            );
                            fields.push(TextInput::new("mode").into());
                            fields.push(
                                Repeater::new("phones")
                                    .schema([TextInput::new("number")])
                                    .into(),
                            );
                        }
                        if context.get("stage") == "verify" {
                            fields.push(TextInput::new("code").required(true).into());
                        }
                        Ok(fields)
                    })
                    .before_validation(|context| async move {
                        context.set("name", context.get("alias"));
                        if context.get("destination") == "review" {
                            context.set("amount", 42);
                            context.set("mode", 7);
                            context.set("owner", "Changed");
                            context.set("phones.home.number", 7);
                        }
                        context.set("stage", context.get("destination"));
                        if context.get("stage") == "paused" {
                            return Err(context.halt());
                        }
                        Ok(())
                    })
                    .after_validation(|context| async move {
                        assert_eq!(context.get("owner"), "Original");
                        if context.get("stage") == "review" {
                            assert_eq!(context.get("unrelated"), Value::Null);
                            assert_eq!(context.get("amount"), 42);
                            assert_eq!(context.get("mode"), "7");
                            assert_eq!(context.get("phones.home.number"), "7");
                        }
                        context.set("confirmed", context.get("name"));
                        Ok(())
                    }),
            );
        }
        let mut review = vec![TextInput::new("confirmed").required(true)];
        if context.get("stage") != "review" {
            review.push(TextInput::new("unrelated").default("Discarded"));
        }
        steps.push(Step::new("Review").schema(review));
        Ok(steps)
    })
    .skippable(|context: Context| async move {
        context.set("alias", "ignored");
        Ok(false)
    })
}

#[laravel::test]
async fn next_validates_the_updated_draft_even_when_the_before_hook_removes_its_own_step() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("stage"),
            TextInput::new("destination"),
            TextInput::new("alias"),
            contact_wizard(),
            TextInput::new("owner")
                .default("Original")
                .disabled(state("stage").is("review")),
        )),
    );
    let next = |alias, destination| {
        let mut draft =
            json!({"name":"Original", "alias":alias, "destination":destination, "stage":"contact"});
        if destination == "review" {
            draft["phones"] = json!(["home"]);
            draft["phones.home.number"] = json!("Old");
        }
        common::call(
            "settings.wizard.nextAction.next",
            "action",
            json!({"currentStepKey":"settings.wizard.contact", "currentStepIndex":0}),
            draft,
        )
    };
    let review_paths = json!(["name", "amount", "mode", "phones", "phones.home.number"]);
    for (destination, paths) in [
        ("review", review_paths.clone()),
        ("hidden", json!(["name"])),
    ] {
        app.post(METHODS)
            .json(next("", destination))
            .await
            .assert_ok()
            .assert_json_missing_path("state.stage")
            .assert_json_missing_path("state.name")
            .assert_json_path("validatedPaths", paths)
            .assert_json_path("errors", json!({"name":"The name field is required."}));
    }
    app.post(METHODS)
        .json(next("Ada", "paused"))
        .await
        .assert_ok()
        .assert_json_path("outcome", "halt")
        .assert_json_missing_path("state.stage")
        .assert_json_missing_path("state.name");
    app.post(METHODS)
        .json(next("Ada", "review"))
        .await
        .assert_ok()
        .assert_json_path("result", true)
        .assert_json_path("validatedPaths", review_paths)
        .assert_json_path("state.stage", "review")
        .assert_json_path("state.confirmed", "Ada");
    let mut unchanged = next("Ada", "review");
    unchanged["state"]["phones"] = json!(["home", "work"]);
    unchanged["state"]["phones.work.number"] = json!(8);
    app.post(METHODS)
        .json(unchanged)
        .await
        .assert_ok()
        .assert_json_path(
            "errors",
            json!({"phones.work.number":"The number field must be a string."}),
        );
    let mut request = next("Ada", "verify");
    let response = app
        .post(METHODS)
        .json(request.clone())
        .await
        .assert_ok()
        .assert_json_path("validatedPaths", json!(["name", "code"]))
        .assert_json_path("errors", json!({"code":"The code field is required."}))
        .assert_json_path("state.stage", "verify")
        .assert_json_path("state.name", "Ada")
        .assert_json_path("schema.3.schema.2.schema.1.props.name", "code")
        .assert_json_path("schema.3.schema.2.schema.1.props.required", true)
        .assert_json_path("schema.3.schema.2.schema.1.props.disabled", false)
        .assert_json_path("schema.3.schema.2.schema.1.props.readOnly", false)
        .json();
    request["state"]
        .as_object_mut()
        .unwrap()
        .extend(response["state"].as_object().unwrap().clone());
    request["state"]["code"] = json!("1234");
    app.post(METHODS)
        .json(request)
        .await
        .assert_ok()
        .assert_json_path("result", true)
        .assert_json_path("validatedPaths", json!(["name", "code"]))
        .assert_json_path("state.confirmed", "Ada");
}

#[laravel::test]
async fn nested_wizards_validate_only_the_addressed_row_and_resolve_new_steps_after_hooks() {
    let app = common::form_app(
        Form::new("settings").schema([Repeater::new("members").schema([Wizard::new([
            Step::new("Profile").key("profile").schema([Wizard::new(
                |context: Context| async move {
                    let mut steps = vec![
                        Step::new("Hidden").hidden(true),
                        Step::new("Contact")
                            .key("contact")
                            .schema([TextInput::new("name").required(true)])
                            .after_validation(|context| async move {
                                context.set("checked", context.item_key().unwrap());
                                Ok(())
                            }),
                    ];
                    if context.get("checked") == "ada" {
                        steps.push(
                            Step::new("Added")
                                .key("added")
                                .schema([TextInput::new("role").default("reader")]),
                        );
                    }
                    steps.push(
                        Step::new("Review")
                            .key("review")
                            .schema([TextInput::new("checked")]),
                    );
                    Ok(steps)
                },
            )
            .key("details")]),
            Step::new("Review"),
        ])
        .key("onboard")])]),
    );
    let next = |row, current, index: Value| {
        common::call(
            &format!("settings.members.{row}.onboard.profile.details.nextAction.next"),
            "action",
            json!({"currentStepKey":format!("settings.members.{current}.onboard.profile.details.contact"), "currentStepIndex":index}),
            json!({"members":["ada", "sam"], "members.ada.name":"Ada", "members.sam.name":""}),
        )
    };
    for request in [
        next("ada", "sam", json!(0)),
        next("ada", "ada", json!("0")),
        next("ada", "ada", json!(-1)),
        next("ada", "ada", json!(1)),
    ] {
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result", false);
    }
    app.post(METHODS)
        .json(next("sam", "sam", json!(0)))
        .await
        .assert_ok()
        .assert_errors(&["members.sam.name"]);
    let response = app
        .post(METHODS)
        .json(next("ada", "ada", json!(0)))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["validatedPaths"], json!(["members.ada.name"]));
    assert_eq!(response["state"]["members.ada.checked"], "ada");
    assert_eq!(response["state"]["members.ada.role"], "reader");
}

#[laravel::test]
async fn next_checks_action_access_and_cleared_hooks_do_not_run_for_an_empty_step() {
    let app = common::form_app(
        Form::new("settings").schema((
            TextInput::new("mode"),
            Wizard::default()
                .steps([
                    Step::new("Intro")
                        .before_validation(|context| async move { Err(context.halt()) })
                        .without_before_validation()
                        .after_validation(|context| async move { Err(context.halt()) })
                        .without_after_validation(),
                    Step::new("Review"),
                ])
                .next_action(|context: Context, action: Action| async move {
                    Ok(action
                        .disabled(context.get("mode") == "locked")
                        .authorize(context.get("mode") != "denied"))
                }),
        )),
    );
    let next = |mode| {
        common::call(
            "settings.wizard.nextAction.next",
            "action",
            json!({"currentStepKey":"settings.wizard.intro::wizard-step", "currentStepIndex":0}),
            json!({"mode":mode}),
        )
    };
    app.post(METHODS)
        .json(next("locked"))
        .await
        .assert_forbidden();
    app.post(METHODS)
        .json(next("denied"))
        .await
        .assert_status(404);
    app.post(METHODS)
        .json(next("edit"))
        .await
        .assert_ok()
        .assert_json_path("result", true)
        .assert_json_path("validatedPaths", json!([]));
}

#[laravel::test]
async fn wizard_settings_reset_independently_and_keys_follow_fixed_titles_and_state_paths() {
    let app = common::form_app(
        Form::new("settings").schema([Wizard::new([Step::new("Replaced")])
            .steps([
                Step::new("Project name")
                    .state_path("details")
                    .label(HtmlString::new("<b>New</b>"))
                    .hidden_label(true)
                    .hidden_label(false)
                    .icon("check")
                    .icon(""),
                Step::new("Review"),
            ])
            .label("New project")
            .state_path("draft")
            .skippable(true)
            .skippable(false)
            .contained(false)
            .contained(true)
            .hidden_header(true)
            .hidden_header(false)
            .start_on_step(2)
            .start_on_step(1)
            .persist_step_in_query_string()
            .without_step_in_query_string()
            .cancel_action("Cancel")
            .without_cancel_action()
            .submit_action(Action::new("save").submit())
            .without_submit_action()
            .previous_action(|action: Action| action.label("Back"))
            .without_previous_action()
            .next_action(|action: Action| action.label("Continue"))
            .without_next_action()]),
    );
    let page = app.get(PAGE).await.assert_ok().assert_inertia();
    let wizard = page.prop("page.schema.0.schema.0").unwrap();
    assert_eq!(wizard["key"], "settings.new-project::draft::wizard");
    assert_eq!(wizard["props"], json!({"label":"New project"}));
    let children = &wizard["schema"];
    assert_eq!(children[0]["schema"][0]["props"]["label"], "Previous");
    assert_eq!(children[1]["schema"][0]["props"]["label"], "Next");
    assert_eq!(
        children[2]["key"],
        "settings.new-project::draft::wizard.project-name::details::wizard-step"
    );
    assert_eq!(children[2]["props"], json!({"label":"New"}));
}

#[laravel::test]
async fn an_action_resolves_wizard_settings_from_the_draft_and_schema_replaces_steps() {
    let invite = Action::new("invite")
        .modify_wizard_using(|wizard| wizard.contained(true))
        .without_modify_wizard_using()
        .steps([
            Step::new("Contact").schema([TextInput::new("email")]),
            Step::new("Access"),
        ])
        .start_on_step(when(state("email").is("ada@example.org"), 2_usize, 1_usize))
        .skippable_steps(
            |context: Context| async move { Ok(context.get("email") == "ada@example.org") },
        )
        .fill_form(|_| async { Ok(json!({"email":"ada@example.org"})) })
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let plain = invite
        .clone()
        .key("plain")
        .schema([TextInput::new("email")]);
    let app =
        common::app([Panel::new("admin").pages([Page::new("settings").content([invite, plain])])]);
    let open = |action| {
        common::call(
            action,
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        )
    };
    let response = app
        .post(METHODS)
        .json(open("invite"))
        .await
        .assert_ok()
        .json();
    let props = &response["result"]["schema"][0]["schema"][0]["props"];
    assert_eq!(
        props,
        &json!({"startStep":2,"skippable":true,"contained":false,"usesFormActions":true})
    );
    app.post(METHODS)
        .json(open("plain"))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.schema.0.type", "text-input");
}
