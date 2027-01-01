//! Action tests through the page test client.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::actions::{Action, ActionGroup};
use filament::expression::state;
use filament::forms::{Form, TextInput};
use filament::notifications::Notification;
use filament::schemas::{Method, Modal, Section};
use filament::testing::{TestAction, acting_as, page};
use filament::{Color, Context, Heroicon, Page, Panel};
use laravel::Application;
use laravel::auth;
use laravel::hash::PasswordHash;
use laravel::testing::prelude::*;
use serde::de::IgnoredAny;
use serde_json::Value;

use crate::common::PAGE;

#[derive(Clone, Default, auth::Authenticatable)]
struct User {
    id: u64,
    manager: bool,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

fn archive_app(saved: Arc<Mutex<Vec<Value>>>) -> Application {
    let archive = Action::new("archive")
        .authorize(|context: Context| async move {
            let manager = context
                .request()
                .user::<User>()
                .await?
                .is_some_and(|user| user.manager);
            if !manager && context.request().method() == "POST" {
                let request: Value = context.request().json()?;
                assert_eq!(request["method"], "prepareSurface");
                assert_eq!(
                    request["arguments"],
                    json!({"surface":"modal", "key":"modal", "mount":{"source":"viewer"}})
                );
            }
            Ok(manager)
        })
        .arguments([("source", "default")])
        .fill_form(
            |context: Context| async move { Ok(json!({"reason":context.arguments()["source"]})) },
        )
        .schema([TextInput::new("reason").required(true)])
        .action(Method::write(move |context, data: Value| {
            let saved = saved.clone();
            async move {
                assert_eq!(
                    context.request().full_url(),
                    format!("https://example.com{PAGE}?project=7")
                );
                match data["reason"].as_str().unwrap() {
                    "Locked" => context.failure("Project locked")?,
                    "Offline" => context.partial_success("Archived without email")?,
                    "Timeout" => context.unknown("Check the archive")?,
                    "Failed without a message" => context.failure("")?,
                    "Partial without a message" => context.partial_success("")?,
                    "Unknown without a message" => context.unknown("")?,
                    "Review" => return Err(context.halt()),
                    reason => saved
                        .lock()
                        .unwrap()
                        .push(json!([reason, context.arguments()["source"]])),
                }
                Ok(false)
            }
        }))
        .success_notification_title("Project archived")
        .success_redirect_url("https://example.com/admin");
    common::app([Panel::new("admin").pages([Page::new("settings").header_actions([archive])])])
}

#[laravel::test]
async fn notification_assertions_use_the_language_of_the_rendered_page() {
    let archive =
        Action::new("archive").action(Method::write(|context, _: IgnoredAny| async move {
            context.failure("")
        }));
    let app = common::configure([
        Panel::new("admin").pages([Page::new("settings").header_actions([archive])])
    ])
    .with_env("APP_LOCALE", "ar")
    .create();
    page(&app, PAGE)
        .await
        .call_action("archive")
        .await
        .assert_notified("فشل الإجراء.");
}

#[laravel::test]
async fn a_header_action_reports_its_outcome_as_the_current_user() {
    let archived = Arc::new(Mutex::new(Vec::new()));
    let app = archive_app(archived.clone());
    let manager = User {
        id: 1,
        manager: true,
        ..User::default()
    };
    let client = acting_as(&app, &manager);
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/testing-actions.json")).unwrap();
    for case in cases {
        archived.lock().unwrap().clear();
        let archive = TestAction::new("archive").arguments(json!({"source":"header"}));
        let result = page(&client, format!("https://example.com{PAGE}?project=7"))
            .await
            .assert_action_visible("archive")
            .assert_action_does_not_exist(TestAction::new("archive").schema_component(true))
            .mount_action(&archive)
            .await
            .assert_action_mounted(&archive)
            .assert_action_mounted(
                TestAction::new("archive")
                    .arguments_using(|arguments| arguments["source"] == "header"),
            )
            .assert_schema_state_set(json!({"reason":"header"}))
            .fill_form(json!({"reason":""}))
            .await
            .call_mounted_action()
            .await
            .assert_has_action_errors(json!(["reason"]))
            .assert_has_action_errors(json!({"reason":"The reason field is required."}))
            .assert_has_no_action_errors_for(json!(["other"]))
            .assert_has_form_errors(json!(["reason"]))
            .assert_no_notifications()
            .fill_form_using(|state| {
                assert_eq!(state["reason"], "");
                json!({"reason":case["reason"]})
            })
            .await
            .call_mounted_action()
            .await
            .assert_has_no_action_errors()
            .assert_action_outcome(case["outcome"].as_str().unwrap());
        let result = if let Some(title) = case["notification"].as_str() {
            result.assert_any_notification().assert_notified(title)
        } else {
            result
                .assert_action_halted("archive")
                .assert_no_notifications()
        };
        if case["outcome"] == "success" {
            result
                .assert_no_action_mounted()
                .assert_redirect("/admin")
                .assert_notified(Notification::new().title("Project archived").success());
            assert_eq!(*archived.lock().unwrap(), [json!(["Complete", "header"])]);
        } else {
            result
                .assert_action_mounted("archive")
                .assert_not_notified("Project archived");
            assert!(archived.lock().unwrap().is_empty());
        }
    }
}

fn redirect_app() -> Application {
    let archive = Action::new("archive")
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))
        .success_redirect_url("https://example.com/admin");
    common::app([Panel::new("admin").pages([Page::new("settings").header_actions([archive])])])
}

#[laravel::test]
#[should_panic(expected = "unexpected action redirect")]
async fn a_redirect_path_cannot_match_another_origin() {
    page(&redirect_app(), format!("https://other.example.com{PAGE}"))
        .await
        .call_action("archive")
        .await
        .assert_redirect("/admin");
}

#[laravel::test]
#[should_panic(expected = "unexpected action redirect")]
async fn a_relative_page_requires_the_full_absolute_redirect() {
    page(&redirect_app(), PAGE)
        .await
        .call_action("archive")
        .await
        .assert_redirect("/admin");
}

#[laravel::test]
async fn a_redacted_dialog_is_authorized_before_filling_it() {
    let archived = Arc::new(Mutex::new(Vec::new()));
    let app = archive_app(archived.clone());
    let viewer = User {
        id: 2,
        ..User::default()
    };
    page(&acting_as(&app, &viewer), PAGE)
        .await
        .assert_action_hidden("archive")
        .call_action_with_data(
            TestAction::new("archive").arguments(json!({"source":"viewer"})),
            json!({"reason":"Complete"}),
        )
        .await
        .response
        .assert_not_found();
    assert!(archived.lock().unwrap().is_empty());
}

#[laravel::test]
async fn a_nested_dialog_uses_live_edits_and_applies_changes_to_its_parent_draft() {
    let rename = Action::new("rename")
        .schema([
            TextInput::new("name")
                .live(true)
                .after_state_updated(|context: Context| async move {
                    context.set("copy", context.get_string("name").unwrap().to_uppercase());
                    Ok(())
                }),
            TextInput::new("copy"),
        ])
        .action(Method::write(|context, data: Value| async move {
            let request: Value = context.request().json()?;
            assert_eq!(request["form"], "project");
            assert!(request["arguments"]["request"].get("form").is_none());
            let prefix = context.arguments()["prefix"].as_str().unwrap();
            context.set(
                "title",
                format!("{prefix}{}", data["copy"].as_str().unwrap()),
            );
            Notification::new()
                .title("Renamed")
                .info()
                .send(context.request())
                .await
        }));
    let edit = Action::new("edit")
        .modal(Modal::new().lazy(false))
        .fill_form([("title", state("title"))])
        .schema((TextInput::new("title"), rename))
        .action(Method::write(|context, data: Value| async move {
            context.set("title", data["title"].clone());
            Ok(())
        }));
    let project = Form::new("project").schema((
        TextInput::new("title").default("Page"),
        Section::new("Details").key("details").schema([edit]),
    ));
    let app = common::app([Panel::new("admin")
        .pages([Page::new("settings").content((Action::new("edit").url("/projects"), project))])]);
    let edit = TestAction::new("edit")
        .schema_component("details")
        .schema("project");
    let child = TestAction::new("rename").arguments(json!({"prefix":"New "}));
    page(&app, PAGE)
        .await
        .fill_form(json!({"title":"Draft"}))
        .await
        .mount_action(&edit)
        .await
        .assert_action_mounted(TestAction::new("edit").schema_component(true))
        .assert_action_exists("rename")
        .assert_schema_state_set(json!({"title":"Draft"}))
        .unmount_action()
        .assert_no_action_mounted()
        .call_action_with_data([&edit, &child], json!({"name":"title"}))
        .await
        .assert_action_outcome("success")
        .assert_notified(Notification::new().title("Renamed").info())
        .assert_action_mounted(&edit)
        .assert_schema_state_set(json!({"title":"New TITLE"}))
        .call_mounted_action()
        .await
        .assert_no_action_mounted()
        .assert_schema_state_set(json!({"title":"New TITLE"}));
}

#[laravel::test]
async fn dotted_names_are_literal_and_confirmation_arguments_reach_the_real_method() {
    let links = ActionGroup::new("links").actions([Action::new("project.open")
        .label("Open project")
        .icon(Heroicon::Eye)
        .color(Color::Primary)
        .url("/projects/7")
        .open_url_in_new_tab(true)]);
    let send = Action::new("send")
        .requires_confirmation(true)
        .action(Method::write(|context, _: IgnoredAny| async move {
            Notification::new()
                .title(context.arguments()["title"].as_str().unwrap())
                .info()
                .send(context.request())
                .await?;
            Ok(json!({"outcome":"failure"}))
        }));
    let app =
        common::app([Panel::new("admin").pages([Page::new("settings").content((links, send))])]);
    page(&app, PAGE)
        .await
        .assert_action_exists_using("project.open", |props| props["label"] == "Open project")
        .assert_action_does_not_exist("missing")
        .assert_action_does_not_exist_using("send", |props| props["disabled"] == true)
        .assert_action_has_label("project.open", "Open project")
        .assert_action_has_icon("project.open", Heroicon::Eye)
        .assert_action_has_color("project.open", Color::Primary)
        .assert_action_has_url("project.open", "/projects/7")
        .assert_action_should_open_url_in_new_tab("project.open")
        .assert_action_does_not_have_label("project.open", "Send")
        .assert_action_does_not_have_icon("project.open", "heroicon-pencil")
        .assert_action_does_not_have_color("project.open", Color::Warning)
        .assert_action_does_not_have_url("project.open", "/projects/8")
        .assert_action_should_not_open_url_in_new_tab("send")
        .assert_action_enabled("send")
        .mount_action("send")
        .await
        .call_mounted_action_with_arguments(json!({"title":"Sent"}))
        .await
        .assert_action_outcome("success")
        .assert_notified(Notification::new().title("Sent").id("different").info())
        .assert_not_notified(Notification::new().title("Sent").success());
}

#[laravel::test]
async fn a_replacement_keeps_its_arguments_and_cancels_only_the_named_parent() {
    let invite = Action::new("invite")
        .requires_confirmation(true)
        .action(Method::write(|context, _: IgnoredAny| async move {
            context.replace_action("review", json!({"id":context.arguments()["id"]}))
        }));
    let done = Action::new("done")
        .cancel_parent_actions("review")
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let review = Action::new("review")
        .hidden_trigger(true)
        .schema([done])
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let edit = Action::new("edit")
        .schema([invite, review])
        .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }));
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([edit])])]);
    page(&app, PAGE)
        .await
        .call_action([
            TestAction::new("edit"),
            TestAction::new("invite").arguments(json!({"id":42})),
        ])
        .await
        .assert_action_mounted([
            TestAction::new("edit"),
            TestAction::new("review").arguments_using(|arguments| arguments["id"] == 42),
        ])
        .assert_action_not_mounted([
            TestAction::new("edit"),
            TestAction::new("review").arguments(json!({"id":"42"})),
        ])
        .call_action("done")
        .await
        .assert_action_mounted("edit")
        .unmount_action()
        .assert_no_action_mounted();
}

#[laravel::test]
async fn opening_a_dialog_validates_the_parent_and_resolves_expressions_from_its_draft() {
    let confirm = Action::new("confirm")
        .validate_parent_form(true)
        .disabled(state("name").is("Locked"))
        .schema([TextInput::new("reason")])
        .action(Method::write(|context, _: IgnoredAny| async move {
            assert_eq!(context.parent_data().unwrap()["name"], "Draft");
            context.failure("")
        }))
        .failure_notification(
            Notification::new()
                .title("Not ready")
                .body("Check the draft."),
        );
    let app = common::form_app(
        Form::new("project").schema((TextInput::new("name").required(true), confirm)),
    );
    page(&app, PAGE)
        .await
        .mount_action("confirm")
        .await
        .assert_has_action_errors(json!(["name"]))
        .assert_no_action_mounted()
        .fill_form(json!({"name":"Locked"}))
        .await
        .assert_action_disabled("confirm")
        .fill_form(json!({"name":"Draft"}))
        .await
        .assert_action_enabled("confirm")
        .call_action("confirm")
        .await
        .assert_action_outcome("failure")
        .assert_notified(
            Notification::new()
                .title("Not ready")
                .body("Check the draft.")
                .danger(),
        );
}

#[laravel::test]
async fn mounted_and_halted_checks_match_the_current_action_with_optional_ancestors() {
    let archive =
        Action::new("archive")
            .schema([TextInput::new("reason")])
            .action(Method::write::<_, (), _, _>(
                |context, _: IgnoredAny| async move {
                    Err(context.halt_with_message("Check the draft."))
                },
            ));
    let app =
        common::form_app(Form::new("project").schema([Action::new("edit").schema([archive])]));
    let path = vec!["edit", "archive"];
    page(&app, PAGE)
        .await
        .mount_action(path)
        .await
        .assert_action_mounted("archive")
        .assert_action_mounted(["edit", "archive"])
        .assert_action_not_mounted("edit")
        .assert_action_not_mounted(["wrong", "archive"])
        .assert_action_not_mounted(["extra", "edit", "archive"])
        .call_mounted_action()
        .await
        .assert_action_halted("archive")
        .assert_action_halted(["edit", "archive"])
        .assert_no_notifications()
        .unmount_action_with_parents("wrong")
        .assert_action_mounted("edit");
}

#[laravel::test]
async fn page_submitters_use_the_enclosing_or_named_form_and_pass_their_arguments() {
    let form = |key: &'static str| {
        Form::new(key)
            .schema((
                TextInput::new("name"),
                Action::new("save")
                    .submit()
                    .arguments([("source", "inline")]),
            ))
            .submit_using(move |context, data: Value| async move {
                assert_eq!(data["name"], key);
                Notification::new()
                    .title(context.arguments()["source"].as_str().unwrap())
                    .send(context.request())
                    .await
            })
    };
    let confirm = Action::new("saveTeam")
        .requires_confirmation(true)
        .submit_form("team")
        .success_notification_title("Button saved")
        .arguments([("source", "confirm")]);
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content((
        form("project"),
        form("team").without_success_notification(),
        confirm,
    ))])]);
    page(&app, PAGE)
        .await
        .call_action_with_data("project.save", json!({"name":"project"}))
        .await
        .assert_notified("inline")
        .assert_notified(Notification::new().title("Saved").success())
        .call_action_with_data("saveTeam", json!({"name":"team"}))
        .await
        .assert_no_action_mounted()
        .assert_not_notified("Saved")
        .assert_not_notified("Button saved")
        .assert_notified("confirm");
}

#[laravel::test]
#[should_panic(expected = "test form resets in a browser")]
async fn reset_submitters_are_rejected_before_writing() {
    let app = common::form_app(
        Form::new("project")
            .schema([Action::new("save").submit().reset_form_after_submit([])])
            .submit_using::<Value, (), _, _>(|_, _| async { panic!("unexpected submission") }),
    );
    page(&app, PAGE).await.call_action("save").await;
}

#[laravel::test]
#[should_panic(expected = "direct forms do not support action arguments")]
async fn direct_submissions_reject_button_arguments() {
    let app = common::form_app(
        Form::new("project")
            .submit_directly(true)
            .schema([Action::new("save")
                .submit()
                .arguments([("source", "inline")])])
            .submit_using::<Value, (), _, _>(|_, _| async { panic!("unexpected submission") }),
    );
    page(&app, PAGE).await.call_action("save").await;
}

#[laravel::test]
async fn confirmed_secondary_submitters_never_apply_or_close_the_primary_draft() {
    let preview = Form::new("previewForm")
        .schema([TextInput::new("title").required(true)])
        .success_notification_title("Preview saved")
        .failure_notification_title("Preview invalid")
        .submit_using(|context, data: Value| async move {
            assert_eq!(data["title"], "Preview");
            assert_eq!(context.arguments()["source"], "preview");
            Notification::new()
                .title("Previewed")
                .send(context.request())
                .await
        });
    let editor = Form::new("editor").schema([TextInput::new("title")]);
    let edit = Action::new("edit")
        .success_notification_title("Applied")
        .modal(
            Modal::new()
                .schema([editor, preview])
                .apply_using("editor", |context, data: Value| async move {
                    assert_eq!(context.arguments()["source"], "save");
                    context.set("title", data["title"].clone());
                    Ok(())
                })
                .footer_actions([
                    Action::new("preview")
                        .requires_confirmation(true)
                        .submit_form("previewForm")
                        .arguments([("source", "preview")]),
                    Action::new("save")
                        .submit_form("editor")
                        .arguments([("source", "save")]),
                ]),
        );
    let app = common::form_app(Form::new("project").schema((TextInput::new("title"), edit)));
    page(&app, PAGE)
        .await
        .mount_action("edit")
        .await
        .fill_form(json!({"title":"Draft"}))
        .await
        .call_action("preview")
        .await
        .assert_has_action_errors(json!(["title"]))
        .assert_notified(Notification::new().title("Preview invalid").danger())
        .assert_action_mounted("edit")
        .call_action_with_data("preview", json!({"title":"Preview"}))
        .await
        .assert_notified("Previewed")
        .assert_notified("Preview saved")
        .assert_not_notified("Applied")
        .assert_action_mounted("edit")
        .assert_schema_state_set(json!({"title":"Draft"}))
        .call_action("save")
        .await
        .assert_notified("Applied")
        .assert_not_notified("Saved")
        .assert_no_action_mounted()
        .assert_schema_state_set(json!({"title":"Draft"}));
}

#[laravel::test]
async fn hidden_and_disabled_writes_are_refused_over_http_at_every_depth() {
    let actions = || {
        [
            Action::new("secret")
                .hidden(true)
                .action(Method::write(|_, _: IgnoredAny| async { Ok(()) })),
            Action::new("locked")
                .disabled(true)
                .action(Method::write(|_, _: IgnoredAny| async { Ok(()) })),
        ]
    };
    let [secret, locked] = actions();
    let app = common::form_app(Form::new("project").schema([
        secret,
        locked,
        Action::new("edit").schema(actions()),
    ]));
    for nested in [false, true] {
        let visit = async || {
            let visit = page(&app, PAGE).await;
            if nested {
                visit.mount_action("edit").await
            } else {
                visit
            }
        };
        visit()
            .await
            .assert_action_hidden("secret")
            .call_action("secret")
            .await
            .response
            .assert_not_found();
        visit()
            .await
            .assert_action_disabled("locked")
            .call_action("locked")
            .await
            .response
            .assert_forbidden();
    }
}

#[laravel::test]
#[should_panic(expected = "unexpected action outcome")]
async fn validation_does_not_imply_a_successful_outcome() {
    let app = common::form_app(
        Form::new("project").schema([Action::new("edit")
            .schema([TextInput::new("name").required(true)])
            .action(Method::write(|_, _: IgnoredAny| async { Ok(()) }))]),
    );
    page(&app, PAGE)
        .await
        .call_action("edit")
        .await
        .assert_has_action_errors(json!(["name"]))
        .assert_action_outcome("success");
}

#[laravel::test]
#[should_panic(expected = "reload the page before repeating this action")]
async fn a_partial_success_cannot_be_resubmitted_from_the_open_dialog() {
    let app = common::form_app(
        Form::new("project").schema([Action::new("archive")
            .schema([TextInput::new("reason")])
            .action(Method::write(|context, _: IgnoredAny| async move {
                context.partial_success("Check mail")
            }))]),
    );
    page(&app, PAGE)
        .await
        .call_action("archive")
        .await
        .assert_action_outcome("partialSuccess")
        .assert_action_mounted("archive")
        .call_mounted_action()
        .await;
}

#[laravel::test]
#[should_panic(expected = "reload the page before repeating this action")]
async fn an_unknown_outcome_stays_blocked_when_the_parent_is_reopened() {
    let archive =
        Action::new("archive").action(Method::write(|context, _: IgnoredAny| async move {
            context.unknown("Check the archive")
        }));
    let app =
        common::form_app(Form::new("project").schema([Action::new("edit").schema([archive])]));
    page(&app, PAGE)
        .await
        .call_action(["edit", "archive"])
        .await
        .assert_action_outcome("unknown")
        .unmount_action()
        .call_action(["edit", "archive"])
        .await;
}
