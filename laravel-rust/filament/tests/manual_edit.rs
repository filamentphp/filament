//! Optimistic edits through a service rather than model persistence.

use crate::common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::{Action, ActionGroup};
use filament::forms::{Form, Hidden, Repeater, TextInput};
use filament::persistence::EditConflict;
use filament::schemas::{Method, Modal, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::Application;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{METHODS, PAGE, Submission};

fn editor(project: &Arc<Mutex<Value>>) -> Form {
    let read = Arc::clone(project);
    Form::new("settings")
        .protect_against_conflicts(true)
        .subject(Subject::of::<Value>().resolve_using(move |_| {
            let project = read.lock().expect("project").clone();
            async move { Ok(project) }
        }))
        .subject_key("replaced")
        .subject_key(|context: Context| async move {
            let project = context.subject::<Value>()?.expect("project");
            Ok(format!("project.{}", project["id"]))
        })
        .fill_using(|context| async move {
            let project = context.subject::<Value>()?.expect("project");
            Ok(project["fields"].clone())
        })
        .schema([
            TextInput::new("headline"),
            TextInput::new("summary").required(true),
        ])
}

async fn draft(app: &Application) -> Value {
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let mut request = common::submit(json!({"headline":"Mine","summary":"Initial"}));
    request["editBaseline"] = page
        .prop("page.schema.0.props.editBaseline")
        .expect("baseline")
        .clone();
    request
}

#[laravel::test]
async fn manual_protection_requires_a_resolver_a_key_and_both_handlers() {
    let project = Arc::new(Mutex::new(json!({"id":7})));
    let form = editor(&project).submit_using(|_, _: Value| async { Ok(()) });
    for invalid in [
        editor(&project),
        form.clone().subject(Subject::of::<Value>()),
        form.clone().subject(json!({"id":7})),
        form.clone().without_subject_key(),
        form.clone().subject_key(" \t"),
        form.clone().submit_directly(true),
        Form::new("settings")
            .protect_against_conflicts(true)
            .subject(Subject::of::<Value>().resolve_using(|_| async { Ok(json!({"id":7})) }))
            .subject_key("project.7")
            .submit_using(|_, _: Value| async { Ok(()) }),
    ] {
        let error = common::form_app(invalid)
            .boot()
            .await
            .expect_err("invalid configuration");
        assert!(
            error.to_string().contains("protect_against_conflicts()"),
            "{error}"
        );
    }

    for invalid in [
        form.clone()
            .subject_key(|_: Context| async { Ok("  ".to_owned()) }),
        form.subject(Subject::of::<Value>().resolve_using(|_| async { Ok(Value::Null) })),
    ] {
        common::form_app(invalid).get(PAGE).await.assert_status(500);
    }
    common::form_app(
        editor(&project)
            .without_subject_key()
            .protect_against_conflicts(false),
    )
    .get(PAGE)
    .await
    .assert_ok()
    .assert_inertia()
    .missing("page.schema.0.props.editBaseline");
}

#[laravel::test]
async fn refresh_actions_address_only_protected_forms_in_their_own_surface() {
    let project = Arc::new(Mutex::new(json!({"id":7, "fields":{}})));
    let form = editor(&project).submit_using(|_, _: Value| async { Ok(()) });
    let refresh = Action::new("refresh").refresh();
    let named = Action::new("refresh").refresh_form("settings");
    for invalid in vec![
        refresh.clone(),
        named.clone().submit(),
        Action::new("quit").close().refresh_form("settings"),
        named.clone().url("/"),
        named.clone().refresh_form_only([" "]),
        named.clone().schema([TextInput::new("reason")]),
        named
            .clone()
            .schema([TextInput::new("reason")])
            .action(Method::new(|_, _: Value| async { Ok(()) })),
        refresh.clone().refresh_form("missing"),
        Action::new("open").modal(Modal::new().schema([refresh.clone().refresh_form("settings")])),
    ] {
        let page = Page::new("settings").content((form.clone(), invalid));
        let error = common::app([Panel::new("admin").pages([page])])
            .boot()
            .await
            .expect_err("invalid refresh");
        assert!(error.to_string().contains("refresh_form"), "{error}");
    }
    for invalid in [
        Form::new("settings").schema([refresh.clone()]),
        Form::new("settings").realtime(true),
    ] {
        let error = common::form_app(invalid)
            .boot()
            .await
            .expect_err("unprotected");
        assert!(
            error.to_string().contains("protect_against_conflicts()"),
            "{error}"
        );
    }

    let page = Page::new("settings").content((
        Action::new("publish")
            .refresh_form("details.settings")
            .refresh_form_only(["headline".to_owned()])
            .action(Method::write(|_, _: Value| async { Ok(()) })),
        Section::new("Details")
            .key("details")
            .schema([form.schema([ActionGroup::new("tools").actions([
                refresh
                    .refresh_form("missing")
                    .refresh_form_only(["headline"])
                    .refresh()
                    .requires_confirmation(true),
                Action::new("save")
                    .action(Method::write(|_, _: Value| async { Ok(()) }))
                    .refresh_form_only(["summary"]),
                named.without_action().key("reset").submit(),
                Action::new("rename")
                    .schema([TextInput::new("title")])
                    .action(Method::write(|_, _: Value| async { Ok(()) }))
                    .refresh(),
            ])])]),
    ));
    let app = common::app([Panel::new("admin").pages([page])]);
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    page.equals(
        "page.schema.0.props.refreshForm",
        json!({"form":"details.settings", "only":["headline"]}),
    )
    .equals("page.schema.0.props.action.writing", true);
    let tools = page
        .prop("page.schema.1.schema.0.schema.0.schema")
        .expect("actions");
    assert_eq!(tools[0]["props"]["refreshForm"], json!({"form":true}));
    assert!(tools[0]["props"]["action"].is_null());
    assert_eq!(tools[0]["surfaces"]["modal"]["action"], true);
    assert_eq!(
        tools[1]["props"]["refreshForm"],
        json!({"form":true, "only":["summary"]})
    );
    assert_eq!(tools[2]["props"]["submit"], true);
    assert!(tools[2]["props"].get("refreshForm").is_none());
    assert_eq!(tools[3]["props"]["refreshForm"], json!({"form":true}));
    app.post(METHODS)
        .json(common::call(
            "details.settings.tools.refresh",
            "action",
            json!({}),
            json!({}),
        ))
        .await
        .assert_status(404);
}

#[laravel::test]
async fn a_modal_refresh_keeps_pending_values_without_running_hooks_or_submitting() {
    let project = Arc::new(Mutex::new(
        json!({"id":7, "fields":{"headline":"Original", "summary":"Initial"}}),
    ));
    let form = editor(&project)
        .after_state_updated(|_| async { panic!("unexpected hook") })
        .submit_using::<Value, (), _, _>(|_, _| async { panic!("unexpected save") });
    let modal = Modal::new()
        .schema((Action::new("refresh").refresh(), form))
        .apply_using("settings", |_, _: Value| async { Ok(()) })
        .footer_actions([ActionGroup::new("tools").actions([Action::new("refresh").refresh()])]);
    let page = Page::new("settings").content([Action::new("open").modal(modal)]);
    let app = common::app([Panel::new("admin").pages([page])]);
    let prepared = app
        .post(METHODS)
        .json(common::call(
            "open",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    let props = &prepared["result"]["schema"][1]["props"];
    let mut request = common::call(
        "settings",
        "filament:refreshForm",
        json!({}),
        props["state"].clone(),
    );
    request["editBaseline"] = props["editBaseline"].clone();
    request["updated"] = json!(["headline"]);
    project.lock().expect("project")["fields"] =
        json!({"headline":"Published", "summary":"Revised"});
    app.post(METHODS)
        .json(common::call(
            "open",
            "readSurface",
            json!({"surface":"modal", "key":"modal", "request":request}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.state",
            json!({"headline":"Original", "summary":"Revised"}),
        )
        .assert_json_missing_path("result.submitted");
}

#[laravel::test]
async fn a_filtered_refresh_restores_protected_values_and_fills_new_manual_fields() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"fields":{"headline":"Original","stamp":"Old","status":"draft"}
    })));
    let form = editor(&project)
        .schema((
            TextInput::new("headline"),
            TextInput::new("stamp").disabled(true),
            TextInput::new("status").hidden(true),
            Section::new("Details").schema(|context: Context| async move {
                Ok(
                    if context.get("headline") == "Published" && context.get("status") == "approved"
                    {
                        vec![TextInput::new("summary")]
                    } else {
                        Vec::new()
                    },
                )
            }),
        ))
        .submit_using(|_, data: Value| async move {
            assert_eq!(data["summary"], "Edited");
            Ok(())
        });
    let app = common::form_app(form);
    let mut request = draft(&app).await;
    request["method"] = json!("filament:refreshForm");
    request["arguments"] = json!({"only":["headline"]});
    request["state"] = json!({"headline":"Original","stamp":"Forged","status":"rejected"});
    project.lock().expect("project")["fields"] = json!({
        "headline":"Published","stamp":"Current","status":"approved","summary":"Revealed"
    });
    let read = app.post(METHODS).json(request).await.assert_ok().json();
    assert_eq!(
        read["state"],
        json!({"headline":"Published","stamp":"Current","summary":"Revealed"})
    );
    let mut submit = common::submit(read["state"].clone());
    submit["editBaseline"] = read["editBaseline"].clone();
    submit["state"]["summary"] = json!("Edited");
    app.post(METHODS).json(submit).await.assert_submitted();
}

#[laravel::test]
async fn refresh_fills_a_field_revealed_by_the_subject_only_when_omitted_and_not_pending() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"published":false,"fields":{"headline":"Article","summary":"First"}
    })));
    let form = editor(&project)
        .schema([
            TextInput::new("headline"),
            TextInput::new("summary")
                .default("Default")
                .hidden(|context: Context| async move {
                    Ok(context.subject::<Value>()?.expect("project")["published"] == false)
                }),
        ])
        .submit_using(|_, _: Value| async { Ok(()) });
    let app = common::form_app(form);
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let props = page.prop("page.schema.0.props").expect("form");
    assert_eq!(props["state"], json!({"headline":"Article"}));
    let mut request = common::call(
        "settings",
        "filament:refreshForm",
        json!({"only":["headline"]}),
        props["state"].clone(),
    );
    request["editBaseline"] = props["editBaseline"].clone();
    project.lock().expect("project")["published"] = json!(true);
    project.lock().expect("project")["fields"]["summary"] = json!("Latest");

    let mut pending = request.clone();
    pending["updated"] = json!(["summary"]);
    app.post(METHODS)
        .json(pending)
        .await
        .assert_ok()
        .assert_json_path("state.summary", "Default");
    let mut cleared = request.clone();
    cleared["state"]["summary"] = Value::Null;
    app.post(METHODS)
        .json(cleared)
        .await
        .assert_ok()
        .assert_json_path("state.summary", Value::Null);

    let read = app.post(METHODS).json(request).await.assert_ok().json();
    assert_eq!(read["state"]["summary"], "Latest");
    let mut submit = common::submit(read["state"].clone());
    submit["editBaseline"] = read["editBaseline"].clone();
    submit["state"]["summary"] = json!("Edited");
    app.post(METHODS).json(submit).await.assert_submitted();
}

#[laravel::test]
async fn refresh_restores_the_latest_value_when_a_dynamic_field_reappears() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"fields":{"headline":"Published","summary":"First","company":"Acme"}
    })));
    let form = editor(&project)
        .schema((
            TextInput::new("headline").after_state_updated(|context: Context| async move {
                if context.get("headline") == "Publish now" {
                    context.set("headline", "Published");
                    context.set("company", Value::Null);
                }
                Ok(())
            }),
            Section::new("Details").schema(|context: Context| async move {
                Ok(if context.get("headline") == "Published" {
                    vec![TextInput::new("summary")]
                } else {
                    Vec::new()
                })
            }),
            Section::new("Company").schema(|context: Context| async move {
                Ok(if context.get("summary") == "First" {
                    vec![TextInput::new("company").default("Default")]
                } else {
                    Vec::new()
                })
            }),
        ))
        .submit_using(|_, data: Value| async move {
            if data["summary"] == "First" {
                assert_eq!(data["company"], "Acme");
            }
            Ok(())
        });
    let app = common::form_app(form);
    let mut request = draft(&app).await;
    request["method"] = json!("filament:refreshForm");
    request["state"] = project.lock().expect("project")["fields"].clone();
    project.lock().expect("project")["fields"]["headline"] = json!("Draft");
    let hidden = app
        .post(METHODS)
        .json(request.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(hidden["state"], json!({"headline":"Draft"}));

    project.lock().expect("project")["fields"]["headline"] = json!("Published");
    let mut publish = common::update("headline", &json!({"headline":"Publish now"}));
    publish["editBaseline"] = hidden["editBaseline"].clone();
    let hooked = app.post(METHODS).json(publish).await.assert_ok().json();
    assert_eq!(
        hooked["state"],
        json!({"headline":"Published","summary":"First","company":null})
    );

    let mut update = common::update("headline", &json!({"headline":"Published"}));
    update["editBaseline"] = hidden["editBaseline"].clone();
    let revealed = app.post(METHODS).json(update).await.assert_ok().json();
    assert_eq!(revealed["state"]["summary"], "First");
    assert_eq!(revealed["state"]["company"], "Acme");
    let mut submit = common::submit(revealed["state"].clone());
    submit["state"]["headline"] = json!("Published");
    submit["editBaseline"] = hidden["editBaseline"].clone();
    app.post(METHODS).json(submit).await.assert_submitted();

    project.lock().expect("project")["fields"] = json!({"headline":"Published","summary":"Latest"});
    request["state"] = hidden["state"].clone();
    request["editBaseline"] = hidden["editBaseline"].clone();
    let read = app.post(METHODS).json(request).await.assert_ok().json();
    assert_eq!(
        read["state"],
        json!({"headline":"Published","summary":"Latest"})
    );
    let mut submit = common::submit(read["state"].clone());
    submit["editBaseline"] = read["editBaseline"].clone();
    submit["state"]["summary"] = json!("Edited");
    app.post(METHODS).json(submit).await.assert_submitted();
}

#[laravel::test]
async fn a_write_revealing_a_manual_field_restores_its_fill_unless_the_handler_wrote_it() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"fields":{"title":"Published","summary":"First","company":"Acme"}
    })));
    let publishing = Arc::clone(&project);
    let form = editor(&project)
        .schema((
            TextInput::new("title"),
            TextInput::new("company"),
            Section::new("Details").schema(|context: Context| async move {
                Ok(if context.get("title") == "Published" {
                    vec![TextInput::new("summary").default("Default")]
                } else {
                    Vec::new()
                })
            }),
            Action::new("publish")
                .action(Method::write(move |context, data: Value| {
                    let project = Arc::clone(&publishing);
                    async move {
                        context.set("title", "Published");
                        if let Some(summary) = data.get("summary") {
                            context.set("summary", summary.clone());
                        }
                        if data["save"] == true {
                            let mut project = project.lock().expect("project");
                            project["fields"]["title"] = json!("Published");
                            context.replace_subject(project.clone())?;
                        }
                        Ok(())
                    }
                }))
                .refresh(),
        ))
        .submit_using(|_, data: Value| async move {
            assert_eq!(data["summary"], "First");
            Ok(())
        });
    let app = common::form_app(form);
    let mut refresh = draft(&app).await;
    refresh["method"] = json!("filament:refreshForm");
    refresh["state"] = project.lock().expect("project")["fields"].clone();
    project.lock().expect("project")["fields"]["title"] = json!("Draft");
    let hidden = app
        .post(METHODS)
        .json(refresh.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(hidden["state"], json!({"title":"Draft","company":"Acme"}));

    let mut action = common::call(
        "settings.publish",
        "action",
        json!({"save":true}),
        hidden["state"].clone(),
    );
    action["editBaseline"] = hidden["editBaseline"].clone();
    let result = app
        .post(METHODS)
        .json(action.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(result["state"]["summary"], "First");
    refresh["state"]["summary"] = result["state"]["summary"].clone();
    refresh["editBaseline"] = hidden["editBaseline"].clone();
    refresh["arguments"] = json!({"only":["summary"]});
    project.lock().expect("project")["fields"]["company"] = json!("Changed");
    let read = app.post(METHODS).json(refresh).await.assert_ok().json();
    assert_eq!(read["state"]["summary"], "First");
    assert_eq!(read["state"]["company"], "Acme");
    let mut submit = common::submit(read["state"].clone());
    submit["editBaseline"] = read["editBaseline"].clone();
    app.post(METHODS).json(submit).await.assert_submitted();

    for summary in [Value::Null, json!("Default"), json!("Edited")] {
        action["arguments"]["summary"] = summary.clone();
        let result = app
            .post(METHODS)
            .json(action.clone())
            .await
            .assert_ok()
            .json();
        assert_eq!(result["state"].get("summary"), Some(&summary));
    }
    project.lock().expect("project")["fields"]["title"] = json!("Draft");
    action["arguments"] = json!({});
    app.post(METHODS)
        .json(action)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");
}

#[laravel::test]
async fn restoring_a_hidden_driver_keeps_submitted_values_dropped_from_the_first_projection() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"published":false,"fields":{"summary":"First","company":"Acme"}
    })));
    let form = editor(&project)
        .schema((
            TextInput::new("summary").hidden(|context: Context| async move {
                Ok(context.subject::<Value>()?.expect("project")["published"] == false)
            }),
            Section::new("Details").schema(|context: Context| async move {
                Ok(if context.get("summary") == "First" {
                    vec![TextInput::new("company").default("Default")]
                } else {
                    Vec::new()
                })
            }),
        ))
        .submit_using(|_, data: Value| async move {
            assert_eq!(data, json!({"summary":"First","company":"Draft"}));
            Ok(())
        });
    let app = common::form_app(form);
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let props = page.prop("page.schema.0.props").expect("form");
    assert_eq!(props["state"], json!({"company":"Acme"}));
    project.lock().expect("project")["published"] = json!(true);

    for company in [json!("Acme"), json!("Draft"), Value::Null] {
        let mut request = common::update("company", &json!({"company":company}));
        request["editBaseline"] = props["editBaseline"].clone();
        let changed = app
            .post(METHODS)
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        assert_eq!(changed["state"], json!({"summary":"First"}));
        request["method"] = json!("filament:refreshForm");
        let read = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(read["state"], json!({"summary":"First","company":company}));
    }
    let mut submit = common::submit(json!({"company":"Draft"}));
    submit["editBaseline"] = props["editBaseline"].clone();
    app.post(METHODS).json(submit).await.assert_submitted();
}

#[laravel::test]
async fn a_changed_subject_key_blocks_the_write_even_when_the_fields_match() {
    let project = Arc::new(Mutex::new(
        json!({"id":7,"fields":{"headline":"Original","summary":"Initial"}}),
    ));
    let app = common::form_app(
        editor(&project).submit_using::<Value, (), _, _>(|_, _| async { panic!("wrong subject") }),
    );
    let request = draft(&app).await;
    project.lock().expect("project")["id"] = json!(8);
    app.post(METHODS)
        .json(request)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "reload");
}

#[laravel::test]
async fn a_successful_save_cannot_refill_from_another_subject() {
    for replace in [false, true] {
        let project = Arc::new(Mutex::new(
            json!({"id":7,"fields":{"headline":"Original","summary":"Initial"}}),
        ));
        let evaluations = Arc::new(AtomicUsize::new(0));
        let keys = Arc::clone(&evaluations);
        let form = editor(&project)
            .subject_key(move |context: Context| {
                keys.fetch_add(1, Ordering::SeqCst);
                async move {
                    let project = context.subject::<Value>()?.expect("project");
                    Ok(format!("project.{}", project["id"]))
                }
            })
            .submit_using(move |context, _: Value| {
                if !replace {
                    project.lock().expect("project")["id"] = json!(8);
                }
                async move {
                    if replace {
                        context.replace_subject(json!({"id":8,"fields":{"headline":"Other"}}))?;
                    }
                    Ok(())
                }
            });
        let app = common::form_app(form);
        let request = draft(&app).await;
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_exact_json(json!({"result":null,"savedWithoutReload":true}));
        assert_eq!(evaluations.load(Ordering::SeqCst), 3);
    }
}

#[laravel::test]
async fn a_rejected_write_compares_the_original_draft_again_without_replaying_the_handler() {
    for concurrent in ["Original", "Theirs"] {
        let project = Arc::new(Mutex::new(
            json!({"id":7,"fields":{"headline":"Original","summary":"Initial"}}),
        ));
        let attempts = Arc::new(AtomicUsize::new(0));
        let saves = Arc::clone(&attempts);
        let service = Arc::clone(&project);
        let app = common::form_app(editor(&project).submit_using(move |context, data: Value| {
            saves.fetch_add(1, Ordering::SeqCst);
            assert_eq!(data, json!({"headline":"Mine","summary":"Second"}));
            *service.lock().expect("project") =
                json!({"id":7,"version":3,"fields":{"headline":concurrent,"summary":"Third"}});
            async move {
                let subject = context.subject::<Value>()?.expect("project");
                assert_eq!(subject["version"], 2);
                context.replace_subject(json!({"id":999}))?;
                Err::<(), _>(EditConflict.into())
            }
        }));
        let request = draft(&app).await;
        *project.lock().expect("project") =
            json!({"id":7,"version":2,"fields":{"headline":"Original","summary":"Second"}});
        let response = app.post(METHODS).json(request).await.assert_ok().json();
        assert_eq!(attempts.load(Ordering::SeqCst), 1);
        assert!(response.get("submitted").is_none());
        if concurrent == "Original" {
            assert_eq!(response["conflict"], json!({"fields":[]}));
        } else {
            let fields = response["conflict"]["fields"].as_array().expect("fields");
            assert_eq!(fields.len(), 1);
            assert_eq!(fields[0]["path"], "headline");
            assert_eq!(fields[0]["saved"], concurrent);
            assert_eq!(fields[0]["draft"], "Mine");
            assert!(fields[0]["token"].is_string());
        }
    }
}

#[laravel::test]
async fn merged_values_are_validated_and_unrelated_errors_are_not_conflicts() {
    let project = Arc::new(Mutex::new(
        json!({"id":7,"fields":{"headline":"Original","summary":"Initial"}}),
    ));
    let app = common::form_app(
        editor(&project).submit_using(|_, _: Value| async { Err::<(), _>(laravel::abort(503)) }),
    );
    let request = draft(&app).await;
    project.lock().expect("project")["fields"]["summary"] = json!("");
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_errors(&["summary"]);
    project.lock().expect("project")["fields"]["summary"] = json!("Valid");
    app.post(METHODS).json(request).await.assert_status(503);
}

#[laravel::test]
async fn manual_fields_need_both_the_original_and_the_current_fill() {
    for (original, current) in [("hidden", "shown"), ("shown", "hidden")] {
        let project = Arc::new(Mutex::new(
            json!({"id":7,"fields":{"mode":original,"headline":"Original"}}),
        ));
        let app = common::form_app(
            editor(&project)
                .schema((
                    TextInput::new("mode").live(true),
                    Section::new("Details").schema(|context: Context| async move {
                        if context.get_string("mode").as_deref() == Some("shown") {
                            return Ok(vec![TextInput::new("headline")]);
                        }
                        Ok(Vec::new())
                    }),
                ))
                .submit_using::<Value, (), _, _>(|_, _| async { panic!("unchecked field") }),
        );
        let mut request = draft(&app).await;
        project.lock().expect("project")["fields"]["mode"] = json!(current);
        request["state"] = json!({"mode":"shown","headline":"Mine"});
        let mut update = common::update("mode", &request["state"]);
        update["editBaseline"] = request["editBaseline"].clone();
        let response = app.post(METHODS).json(update).await.assert_ok().json();
        assert!(response.get("editBaseline").is_none());
        app.post(METHODS)
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
    }
}

#[laravel::test]
async fn integral_browser_numbers_are_unchanged_in_scalar_and_nested_values() {
    let project = Arc::new(Mutex::new(json!({
        "id":7, "fields":{"amount":10.0,"prices":[{"value":10.0}]}
    })));
    let app = common::form_app(
        editor(&project)
            .schema((TextInput::new("amount").numeric(), Hidden::new("prices")))
            .submit_using(|_, data: Value| async move {
                assert_eq!(data, json!({"amount":"12.5","prices":[{"value":11.5}]}));
                Ok(())
            }),
    );
    let mut request = draft(&app).await;
    request["state"] = json!({"amount":10,"prices":[{"value":10}]});
    project.lock().expect("project")["fields"] = json!({"amount":12.5,"prices":[{"value":11.5}]});
    app.post(METHODS).json(request).await.assert_submitted();
}

#[laravel::test]
async fn manual_lists_compare_nested_values_without_browser_keys_but_keep_order_and_object_keys() {
    let project = Arc::new(Mutex::new(json!({
        "id":7, "fields":{"groups":[
            {"tasks":[{"details":{"name":"A"}}]},
            {"tasks":[{"details":{"name":"B"}},{"details":{"name":"C"}},{"details":{"name":"D"}}]}
        ]}
    })));
    let app = common::form_app(
        editor(&project)
            .schema([Repeater::new("groups")
                .schema([Repeater::new("tasks").schema([Hidden::new("details")])])])
            .submit_using(|_, _: Value| async { Ok(()) }),
    );
    let mut request = draft(&app).await;
    request["state"] = json!({
        "groups":["1"],"groups.1.tasks":["1","2"],
        "groups.1.tasks.1.details":{"name":"C"},"groups.1.tasks.2.details":{"name":"D"}
    });
    project.lock().expect("project")["fields"]["groups"] = json!([
        {"tasks":[{"details":{"name":"C"}},{"details":{"name":"D"}}]}
    ]);
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_submitted();

    for (path, value) in [
        ("groups.1.tasks", json!(["2", "1"])),
        ("groups.1.tasks.1.details", json!({"label":"C"})),
    ] {
        let mut different = request.clone();
        different["state"][path] = value;
        app.post(METHODS)
            .json(different)
            .await
            .assert_ok()
            .assert_json_path("conflict.reason", "structure");
    }
}

fn authors() -> Repeater {
    Repeater::new("authors").schema([
        TextInput::new("name"),
        TextInput::new("role")
            .default("Default")
            .hidden(|context: Context| async move {
                Ok(context.subject::<Value>()?.expect("project")["showRoles"] == false)
            }),
    ])
}

#[laravel::test]
async fn a_revealed_child_of_a_manual_list_never_overwrites_a_saved_value_with_a_default() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"showRoles":false,
        "fields":{"authors":[{"name":"Ada","role":"Writer"}],"notes":"Original"}
    })));
    let saved = Arc::clone(&project);
    let form = editor(&project)
        .schema((authors(), TextInput::new("notes")))
        .submit_using(move |_, data: Value| {
            assert_eq!(data["notes"], "Edited");
            assert_eq!(data["authors"][0], json!({"name":"Ada","role":"Writer"}));
            saved.lock().expect("project")["fields"] = data;
            async { Ok(()) }
        });
    let app = common::form_app(form);
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let props = page.prop("page.schema.0.props").expect("form");
    assert_eq!(
        props["state"],
        json!({"authors":["0"],"authors.0.name":"Ada","notes":"Original"})
    );
    let mut request = common::submit(props["state"].clone());
    request["state"]["notes"] = json!("Edited");
    request["editBaseline"] = props["editBaseline"].clone();
    project.lock().expect("project")["showRoles"] = json!(true);

    for method in ["submit", "filament:refreshForm"] {
        request["method"] = json!(method);
        let mut dirty = request.clone();
        dirty["state"]["authors.0.name"] = json!("Edited");
        let mut pending = request.clone();
        pending["updated"] = json!(["authors.0.name"]);
        for unsafe_list in [dirty, pending] {
            app.post(METHODS)
                .json(unsafe_list)
                .await
                .assert_ok()
                .assert_json_path("conflict.reason", "structure");
        }
    }

    request["method"] = json!("submit");
    app.post(METHODS)
        .json(request.clone())
        .await
        .assert_submitted();
    request["method"] = json!("filament:refreshForm");
    let mut filtered = request.clone();
    filtered["arguments"] = json!({"only":["notes"]});
    app.post(METHODS)
        .json(filtered)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");
    let read = app.post(METHODS).json(request).await.assert_ok().json();
    assert_eq!(read["state"]["authors.0.role"], "Writer");
    let mut submit = common::submit(read["state"].clone());
    submit["editBaseline"] = read["editBaseline"].clone();
    app.post(METHODS)
        .json(submit.clone())
        .await
        .assert_submitted();

    submit["state"]["authors"] = json!(["0", "new"]);
    submit["state"]["authors.new.name"] = json!("Grace");
    app.post(METHODS).json(submit).await.assert_submitted();
    assert_eq!(
        project.lock().expect("project")["fields"]["authors"][1],
        json!({"name":"Grace","role":"Default"})
    );
}

#[laravel::test]
async fn a_write_revealing_a_manual_list_child_restores_only_an_unchanged_list() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"showRoles":false,"fields":{"authors":[{"name":"Ada","role":"Writer"}]}
    })));
    let form = editor(&project)
        .schema((
            authors(),
            Action::new("reveal").action(Method::write(|context, _: Value| async move {
                let mut project = (*context.subject::<Value>()?.expect("project")).clone();
                project["showRoles"] = json!(true);
                context.replace_subject(project)?;
                Ok(())
            })),
        ))
        .submit_using(|_, _: Value| async { Ok(()) });
    let app = common::form_app(form);
    let mut action = common::call(
        "settings.reveal",
        "action",
        json!({}),
        json!({"authors":["0"],"authors.0.name":"Ada"}),
    );
    action["editBaseline"] = draft(&app).await["editBaseline"].clone();
    let result = app
        .post(METHODS)
        .json(action.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(result["state"]["authors.0.role"], "Writer");

    let mut dirty = action.clone();
    dirty["state"]["authors.0.name"] = json!("Edited");
    app.post(METHODS)
        .json(dirty)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");
    project.lock().expect("project")["fields"]["authors"][0]["role"] = json!("Changed");
    app.post(METHODS)
        .json(action.clone())
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");

    // The action supplied the saved role without replacing the proof that hid it.
    let mut refresh = common::call(
        "settings",
        "filament:refreshForm",
        json!({}),
        action["state"].clone(),
    );
    refresh["state"]["authors.0.role"] = result["state"]["authors.0.role"].clone();
    refresh["editBaseline"] = action["editBaseline"].clone();
    *project.lock().expect("project") = json!({
        "id":7,"showRoles":true,"fields":{"authors":[{"name":"Grace","role":"Writer"}]}
    });
    let mut edited = refresh.clone();
    edited["state"]["authors.0.role"] = json!("Editor");
    let kept = app.post(METHODS).json(edited).await.assert_ok().json();
    assert_eq!(kept["state"]["authors.0.name"], "Ada");
    assert_eq!(kept["state"]["authors.0.role"], "Editor");
    let mut submit = common::submit(kept["state"].clone());
    submit["editBaseline"] = kept["editBaseline"].clone();
    app.post(METHODS)
        .json(submit)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");
    let adopted = app.post(METHODS).json(refresh).await.assert_ok().json();
    assert_eq!(adopted["state"]["authors.0.name"], "Grace");
}

#[laravel::test]
async fn writing_a_child_of_a_reopened_manual_list_keeps_the_browser_rows_unless_replaced() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"fields":{"headline":"Published","authors":[{"name":"Ada"},{"name":"Grace"}]}
    })));
    let form = editor(&project)
        .schema((
            TextInput::new("headline"),
            Section::new("Credits").schema(|context: Context| async move {
                Ok(if context.get("headline") == "Published" {
                    vec![Repeater::new("authors").schema([TextInput::new("name")])]
                } else {
                    Vec::new()
                })
            }),
            Action::new("publish").action(Method::write(|context, data: Value| async move {
                context.set("headline", "Published");
                if let Some(authors) = data.get("authors") {
                    context.set("authors", authors.clone());
                } else {
                    context.set("authors.0.name", "Editor");
                }
                Ok(())
            })),
        ))
        .submit_using(|_, _: Value| async { Ok(()) });
    let app = common::form_app(form);
    let mut action = common::call(
        "settings.publish",
        "action",
        json!({}),
        json!({"headline":"Draft","authors":["1","0"],"authors.0.name":"Ada","authors.1.name":"Edited"}),
    );
    action["editBaseline"] = draft(&app).await["editBaseline"].clone();
    let result = app
        .post(METHODS)
        .json(action.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(
        result["state"],
        json!({"headline":"Published","authors.0.name":"Editor"})
    );

    let mut removed = action.clone();
    removed["state"] = json!({"headline":"Draft","authors":["1"],"authors.1.name":"Edited"});
    app.post(METHODS)
        .json(removed)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");

    action["arguments"]["authors"] = json!({"new":{"name":"Replacement"}});
    let replaced = app
        .post(METHODS)
        .json(action.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(replaced["state"]["authors"], json!(["new"]));
    assert_eq!(replaced["state"]["authors.new.name"], "Replacement");
    action["arguments"]["authors"] = Value::Null;
    let cleared = app.post(METHODS).json(action).await.assert_ok().json();
    assert_eq!(cleared["state"]["authors"], json!([]));
}

#[laravel::test]
async fn manual_writes_restore_omitted_values_before_hooks_actions_and_validation() {
    let project = Arc::new(Mutex::new(json!({
        "id":7,"showRoles":false,
        "fields":{"authors":[{"name":"Ada","role":"Writer"}],"summary":"Saved","notes":"Original"}
    })));
    let fills = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&fills);
    let form = editor(&project)
        .fill_using(move |context| {
            count.fetch_add(1, Ordering::SeqCst);
            async move { Ok(context.subject::<Value>()?.expect("project")["fields"].clone()) }
        })
        .schema((
            authors(),
            TextInput::new("summary")
                .default("Default")
                .hidden(|context: Context| async move {
                    Ok(context.subject::<Value>()?.expect("project")["showRoles"] == false)
                }),
            TextInput::new("notes").required(true).after_state_updated(
                |context: Context| async move {
                    assert_eq!(context.get("authors.0.role"), "Writer");
                    context.set("authors.0.role", "Editor");
                    Ok(())
                },
            ),
            Action::new("inspect")
                .action(Method::write(|context, _: Value| async move {
                    assert_eq!(context.get("summary"), "Saved");
                    Ok(context.get("authors.0.role"))
                }))
                .refresh(),
        ))
        .submit_using(|_, data: Value| async move {
            assert_eq!(data["authors"][0]["role"], "Editor");
            Ok(())
        });
    let app = common::form_app(form);
    let response = app.get(PAGE).await;
    let page = response.assert_ok().assert_inertia();
    let props = page.prop("page.schema.0.props").expect("form");
    let mut action = common::call(
        "settings.inspect",
        "action",
        json!({}),
        props["state"].clone(),
    );
    action["editBaseline"] = props["editBaseline"].clone();
    project.lock().expect("project")["showRoles"] = json!(true);
    let read = app
        .post(METHODS)
        .json(action.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(read["result"], "Writer");
    assert_eq!(read["state"]["authors.0.role"], "Writer");
    assert_eq!(read["state"]["summary"], "Saved");

    let mut complete = action.clone();
    complete["state"]["authors.0.role"] = json!("Writer");
    complete["state"]["summary"] = json!("Saved");
    let before = fills.load(Ordering::SeqCst);
    app.post(METHODS)
        .json(complete)
        .await
        .assert_ok()
        .assert_json_path("result", "Writer");
    assert_eq!(fills.load(Ordering::SeqCst), before);

    let mut submit = common::submit(props["state"].clone());
    submit["editBaseline"] = props["editBaseline"].clone();
    submit["state"]["notes"] = Value::Null;
    let invalid = app
        .post(METHODS)
        .json(submit.clone())
        .await
        .assert_errors(&["notes"])
        .json();
    assert_eq!(invalid["state"]["authors.0.role"], "Writer");
    assert_eq!(invalid["state"]["summary"], "Saved");
    submit["updated"] = json!(["notes"]);
    submit["state"]["notes"] = json!("Edited");
    app.post(METHODS).json(submit).await.assert_submitted();

    project.lock().expect("project")["fields"]["authors"][0]["role"] = json!("Changed");
    app.post(METHODS)
        .json(action)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");
}

#[laravel::test]
async fn concurrent_changes_to_unmapped_rows_are_not_merged_by_position() {
    let project = Arc::new(Mutex::new(
        json!({"id":7,"fields":{"tasks":[{"name":"Original"}]}}),
    ));
    let app = common::form_app(
        editor(&project)
            .schema([Repeater::new("tasks").schema([TextInput::new("name")])])
            .submit_using::<Value, (), _, _>(|_, _| async { panic!("ambiguous rows") }),
    );
    let mut request = draft(&app).await;
    request["state"] = json!({"tasks":["0"],"tasks.0.name":"Mine"});
    project.lock().expect("project")["fields"]["tasks"] = json!([]);
    app.post(METHODS)
        .json(request)
        .await
        .assert_ok()
        .assert_json_path("conflict.reason", "structure");
}

#[laravel::test]
async fn a_mounted_editor_refills_from_the_saved_subject_or_its_explicit_replacement() {
    for replace in [false, true] {
        let project = Arc::new(Mutex::new(
            json!({"id":7,"fields":{"headline":"Original","summary":"Initial"}}),
        ));
        let form = editor(&project).submit_using(move |context, mut data: Value| {
            data["headline"] = json!("Normalized");
            let saved = json!({"id":7,"fields":data});
            if !replace {
                *project.lock().expect("project") = saved.clone();
            }
            async move {
                if replace {
                    context.replace_subject(saved)?;
                }
                Ok(())
            }
        });
        let action =
            Action::new("edit").modal(Modal::new().close_after_submit(false).schema([form]));
        let app =
            common::app([Panel::new("admin").pages([Page::new("settings").content([action])])]);
        let prepared = app
            .post(METHODS)
            .json(common::call(
                "edit",
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let mut request = common::call(
            "settings",
            "submit",
            json!({}),
            json!({"headline":"Mine","summary":"Initial"}),
        );
        request["editBaseline"] = prepared["result"]["schema"][0]["props"]["editBaseline"].clone();
        let response = app
            .post(METHODS)
            .json(common::call(
                "edit",
                "surface",
                json!({"surface":"modal","key":"modal","request":request}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let submitted = &response["result"]["submitted"];
        assert_eq!(submitted["state"]["headline"], "Normalized");
        assert!(submitted["editBaseline"].is_string());
    }
}
