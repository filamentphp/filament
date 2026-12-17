//! Optimistic edits through a service rather than model persistence.

mod common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::forms::{Form, Hidden, Repeater, TextInput};
use filament::persistence::EditConflict;
use filament::schemas::{Modal, Section};
use filament::{Context, Page, Panel, Subject};
use laravel::Application;
use laravel::testing::prelude::*;
use serde_json::Value;

use common::{METHODS, PAGE, Submission};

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
