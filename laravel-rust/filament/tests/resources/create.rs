use std::sync::Arc;

use filament::actions::{
    Action, ActionFailed, ActionReceipts, CreateAction, EditAction, ResultContext, ViewAction,
};
use filament::expression::{state, value};
use filament::forms::{Form, Repeater, RichEditor, TextInput};
use filament::notifications::Notification;
use filament::resources::Resource;
use filament::schemas::{Method, Modal, Step};
use filament::{Context, Page, Panel};
use laravel::db;
use laravel::model::{CreateBuilder, Users};
use laravel::rate_limit::Limit;
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

use super::{Project, User, common, editor, member, migrations, table_app};

const LIST: &str = "/studio/projects";
const PAGE: &str = "/studio/new";

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query).form([
        TextInput::new(Project::name).required(true),
        TextInput::new(Project::status).default("draft"),
    ])
}

async fn insert(context: Context, builder: CreateBuilder<Project>) -> laravel::Result<Project> {
    let user = context.request().user::<User>().await?.unwrap();
    builder
        .set(Project::organization_id, user.organization_id)
        .set(Project::active, true)
        .set(Project::budget, 10_i64)
        .await
}

fn app(resource: Resource<Project, User>, create: &CreateAction<Project>) -> Application {
    let resource = resource.actions([create]);
    let button = resource.action("create").unwrap();
    let form = create.get_form(&resource).unwrap();
    table_app(Panel::new("studio").resources([resource]).pages([
        Page::new("projects").content([button]),
        Page::new("new").content([form]),
    ]))
}

async fn prepare(app: &Application) -> Value {
    app.post(LIST)
        .acting_as(&editor())
        .json(common::call(
            "create",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json()
}

fn submit(name: &str, another: bool) -> Value {
    let request = common::call(
        "form",
        "submit",
        json!({"another":another}),
        json!({"name":name,"status":"North","organization_id":99,"budget":999}),
    );
    common::call(
        "create",
        "applySurface",
        json!({"surface":"modal","key":"modal","request":request}),
        json!({}),
    )
}

fn assert_outcome(case: &Value, fixture: &Value, body: &Value) {
    let result = &body["result"];
    let name = case["name"].as_str().unwrap();
    match case["outcome"].as_str().unwrap() {
        "validation" => assert!(result["errors"]["name"].is_string(), "{body}"),
        "halt" | "failure" => {
            let message = if case["outcome"] == "halt" {
                &case["message"]
            } else {
                &fixture["failure"]
            };
            assert_eq!(result["outcome"], case["outcome"], "{body}");
            assert_eq!(&result["message"], message);
            assert!(result.get("submitted").is_none());
            assert!(body.get("notifications").is_none(), "{body}");
        }
        "success" => {
            let success = &result["actionSuccess"];
            assert_eq!(
                body["notifications"][0]["title"], fixture["notification"],
                "{body}"
            );
            assert_eq!(body["notifications"][0]["status"], "success");
            assert_eq!(result["submitted"]["state"]["status"], "draft");
            if case["another"] == true {
                assert_eq!(success["preserve"], json!({"status":"North"}));
                assert!(success.get("redirectUrl").is_none());
            } else {
                assert_eq!(success["redirectUrl"], format!("{LIST}?created={name}"));
            }
        }
        _ => panic!("unexpected case {case}"),
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared case checks every dialog outcome in one app"
)]
async fn create_uses_the_shared_dialog_and_rolls_back_rejected_writes() {
    let fixture: Value =
        serde_json::from_str(include_str!("../../../../conformance/create-action.json")).unwrap();
    let create = CreateAction::new()
        .before(|context| async move {
            if context.get("name") == "Paused" {
                return Err(context.halt_with_message("Check your plan."));
            }
            Ok(())
        })
        .mutate_data_using(|_, mut data| async move {
            data.insert("status".to_owned(), "saved".into());
            Ok(data)
        })
        .using(insert)
        .after(|_, record| async move {
            if record.name == "Rollback" {
                return Err(ActionFailed.into());
            }
            Ok(())
        })
        .preserve_form_data_when_creating_another(|_, data: Map<String, Value>| async move {
            Ok(Map::from_iter([(
                "status".to_owned(),
                data["status"].clone(),
            )]))
        })
        .success_redirect_url(|context: Context| async move {
            let project = context.subject::<Project>()?.unwrap();
            Ok(format!("{LIST}?created={}", project.name))
        });
    let app = app(projects(), &create);
    let user = editor();
    app.scope(async || {
        let page = app
            .get(LIST)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        page.equals("page.schema.0.props.label", &fixture["label"]);
        let modal = page.prop("page.schema.0.surfaces.modal").unwrap();
        assert_eq!(modal["props"]["heading"], fixture["heading"]);
        assert_eq!(modal["props"]["submitActionLabel"], fixture["submit"]);
        let open = common::call(
            "create",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        );
        let content = app
            .post(LIST)
            .acting_as(&user)
            .json(open)
            .await
            .assert_ok()
            .json();
        assert!(
            content["result"]["schema"][0]["props"]
                .get("successNotification")
                .is_none()
        );
        let footer = content["result"]["schema"][1]["schema"].as_array().unwrap();
        assert_eq!(footer.len(), 3);
        assert_eq!(footer[0]["key"], "footer.submit");
        assert_eq!(footer[0]["props"]["submit"], true);
        assert_eq!(footer[2]["key"], "footer.cancel");
        assert_eq!(footer[2]["props"]["close"], true);
        let another = &footer[1]["props"];
        assert_eq!(another["label"], fixture["another"], "{content}");
        assert_eq!(another["color"], "gray", "{content}");

        for case in fixture["cases"].as_array().unwrap() {
            let name = case["name"].as_str().unwrap();
            let another = case["another"] == true;
            let body = app
                .post(LIST)
                .acting_as(&user)
                .json(submit(name, another))
                .await
                .assert_ok()
                .json();
            assert_outcome(case, &fixture, &body);
            assert_eq!(json!(Project::query().count().await?), case["count"]);
        }
        // A delayed retry must not fall through to an ordinary write.
        let count = Project::query().count().await?;
        let mut retry = submit("Retried", false);
        retry["arguments"]["mount"] = json!({"requestId":"create-project-1"});
        app.post(LIST)
            .acting_as(&user)
            .json(retry)
            .await
            .assert_status(409);
        assert_eq!(Project::query().count().await?, count);
        for record in Project::query().get().await? {
            assert_eq!(record.organization_id, 7);
            assert_eq!(record.budget, 10);
            assert_eq!(record.status, "saved");
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_retryable_dialog_creates_once_per_request_id_and_reports_the_receipt() {
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor)
        .using(insert);
    let resource = projects().actions([&create]);
    let error = create.get_form(&resource).unwrap_err().to_string();
    assert_eq!(
        error,
        "retryable create actions require a modal, slide-over or create page"
    );
    let button = resource.action("create").unwrap();
    let panel = Panel::new("studio")
        .resources([resource])
        .pages([Page::new("projects").content([button])]);
    let app = common::without_test_transaction([panel])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        db::default_connection()?
            .transaction(ActionReceipts::migrate)
            .await?;
        let user = editor();
        app.get(LIST)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.retryable", true);
        let send = async |body: Value| app.post(LIST).acting_as(&user).json(body).await;
        send(submit("Atlas", false)).await.assert_status(422);
        let mut request = submit("Atlas", false);
        request["arguments"]["mount"] = json!({"requestId":"create-project-1"});
        send(request.clone())
            .await
            .assert_ok()
            .assert_json_path("notifications.0.title", "Created");
        let replay = send(request.clone()).await.assert_ok().json();
        assert!(replay["result"]["submitted"].is_object(), "{replay}");
        assert!(replay["result"].get("actionSuccess").is_none(), "{replay}");
        assert!(replay.get("notifications").is_none(), "{replay}");
        request["arguments"]["request"]["state"]["name"] = json!("Beacon");
        send(request).await.assert_status(409);
        send(common::call(
            "create",
            "actionResult",
            json!({"requestId":"create-project-1"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.outcome", "success");
        assert_eq!(Project::query().count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn success_overrides_belong_to_the_placement_and_resolve_only_after_creation() {
    let create = CreateAction::new()
        .using(insert)
        .success_redirect_url("/original");
    let resource = projects().actions([&create]);
    let button = resource.action("create").unwrap();
    let custom = button
        .clone()
        .success_notification(Notification::new().title("Project added").info())
        .success_redirect_url(|context: Context| async move {
            let project = context.subject::<Project>()?.unwrap();
            Ok(format!("{LIST}/{}", project.name))
        });
    let silent = button.clone().without_success_notification_title();
    let app = table_app(Panel::new("studio").resources([resource]).pages([
        Page::new("projects").content([custom]),
        Page::new("silent").content([silent]),
        Page::new("original").content([button]),
    ]));
    let user = editor();
    let page = app
        .get(LIST)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    assert!(
        page.prop("page.schema.0.props.successNotificationTitle")
            .is_none()
    );
    assert!(
        page.prop("page.schema.0.props.successRedirectUrl")
            .is_none()
    );
    for (path, name, notification, redirect) in [
        (
            LIST,
            "Atlas",
            Some(json!({"title":"Project added", "status":"info"})),
            "/studio/projects/Atlas",
        ),
        ("/studio/silent", "Beacon", None, "/original"),
        (
            "/studio/original",
            "Delta",
            Some(json!({"title":"Created", "status":"success"})),
            "/original",
        ),
    ] {
        let body = app
            .post(path)
            .acting_as(&user)
            .json(submit(name, false))
            .await
            .assert_ok()
            .assert_json_path("result.actionSuccess", json!({"redirectUrl": redirect}))
            .json();
        let sent = body["notifications"].as_array().map(|sent| {
            let mut sent = sent[0].clone();
            sent.as_object_mut().unwrap().remove("id");
            sent
        });
        assert_eq!(sent, notification, "{body}");
    }
}

#[laravel::test]
async fn create_prefills_read_the_opening_parent_for_browser_bindings_and_server_loaders() {
    let create = CreateAction::new()
        .using(insert)
        .fill_form([("name", state("title"))]);
    let resource = projects().actions([&create]);
    let button = resource.action("create").unwrap();
    let eager = button.clone().modal(Modal::new().lazy(false));
    let lazy = button
        .fill_form(|context: Context| async move { Ok(json!({"name": context.get("title")})) });
    let owner = |action| Form::new("settings").schema((TextInput::new("title"), action));
    let app = table_app(Panel::new("studio").resources([resource]).pages([
        Page::new("projects").content([owner(eager)]),
        Page::new("lazy").content([owner(lazy)]),
    ]));
    let user = editor();
    app.get(LIST)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.schema.1.surfaces.modal.content.fill.form.name",
            json!({"state":"title"}),
        );
    app.post("/studio/lazy")
        .acting_as(&user)
        .json(common::call(
            "settings.create",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({"title":"Live draft"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.state.name", "Live draft");
}

#[laravel::test]
async fn record_forms_reject_opening_argument_fills_at_startup() {
    let resource =
        projects().actions([&CreateAction::new(), &EditAction::new(), &ViewAction::new()]);
    for name in ["create", "edit", "view"] {
        let action = resource
            .action(name)
            .unwrap()
            .fill_form_from_argument("config");
        let app =
            common::app([Panel::new("studio").pages([Page::new("projects").content([action])])]);
        let error = app.boot().await.expect_err("unsupported record prefill");
        assert!(
            error.to_string().contains("fill_form_from_argument()"),
            "{name}: {error}"
        );
    }
}

#[laravel::test]
async fn create_placements_reject_hooks_and_conflicting_modal_handlers_at_startup() {
    let create = CreateAction::new().using(insert);
    let resource = projects().actions([&create]);
    let button = resource.action("create").unwrap();
    for action in [
        button
            .clone()
            .before(|context| async move { Err(context.halt()) }),
        button
            .clone()
            .after(|context| async move { Err(context.halt()) }),
        button
            .clone()
            .modal(Modal::new().schema([TextInput::new("other")])),
        button.modal(Modal::new().apply_using("form", |_, _: Value| async { Ok(()) })),
    ] {
        let app =
            common::app([Panel::new("studio").pages([Page::new("projects").content([action])])]);
        let error = app.boot().await.expect_err("invalid create placement");
        assert!(
            error
                .to_string()
                .contains("on CreateAction before registration"),
            "{error}"
        );
    }
    let confirmed = resource
        .action("create")
        .unwrap()
        .requires_confirmation(true);
    let app =
        common::app([Panel::new("studio").pages([Page::new("projects").content([confirmed])])]);
    let error = app.boot().await.expect_err("confirmed create placement");
    assert!(
        error.to_string().contains("cannot require confirmation"),
        "{error}"
    );
}

#[laravel::test]
async fn create_placement_limits_apply_after_validation_and_before_persistence() {
    let create = CreateAction::new().using(insert);
    let resource = projects().actions([&create]);
    let button = resource
        .action("create")
        .unwrap()
        .rate_limit("create-project", Limit::per_minute(1));
    let app = table_app(
        Panel::new("studio")
            .resources([resource])
            .pages([Page::new("projects").content([button])]),
    );
    let user = editor();
    let send = |name: &str| app.post(LIST).acting_as(&user).json(submit(name, false));
    let invalid = send("").await.assert_ok().json();
    assert!(invalid["result"]["errors"]["name"].is_string());
    send("Accepted")
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", "Created");
    send("Limited").await.assert_status(429);
    app.scope(async || assert_eq!(Project::query().count().await.unwrap(), 1))
        .await;
}

#[laravel::test]
async fn resource_and_create_policies_apply_to_open_and_submit_in_both_placements() {
    let fixture: Value =
        serde_json::from_str(include_str!("../../../../conformance/create-action.json")).unwrap();
    let denied = u16::try_from(fixture["denied"].as_u64().unwrap()).unwrap();
    let create = CreateAction::new().using(insert).create_another(false);
    let app = app(
        projects()
            .authorize_resource_using(|user: &User| user.id != 3)
            .authorize_create_using(|user: &User| user.editor),
        &create,
    );
    let open = common::call(
        "create",
        "prepareSurface",
        json!({"surface":"modal"}),
        json!({}),
    );
    app.post(LIST)
        .acting_as(&editor())
        .json(&open)
        .await
        .assert_ok();
    for user in [member(2, 7), User { id: 3, ..editor() }] {
        app.post(LIST)
            .acting_as(&user)
            .json(&open)
            .await
            .assert_status(denied);
        app.post(LIST)
            .acting_as(&user)
            .json(submit("Denied", false))
            .await
            .assert_status(denied);
        app.post(PAGE)
            .acting_as(&user)
            .json(common::submit_to("create", json!({"name":"Denied"})))
            .await
            .assert_status(denied);
    }
    app.post(LIST)
        .acting_as(&editor())
        .json(submit("Forged", true))
        .await
        .assert_forbidden();
    app.scope(async || assert_eq!(Project::query().count().await.unwrap(), 0))
        .await;
}

#[laravel::test]
async fn a_slide_over_can_override_the_schema_and_use_the_default_insert() {
    let create = CreateAction::new()
        .schema(vec![
            TextInput::new(Project::name),
            TextInput::new(Project::status),
            TextInput::new("password").password(),
            TextInput::new("secret").hidden(true),
        ])
        .fill_form([("secret", "private"), ("status", "pending")])
        .mutate_data_using(|_, mut data| async move {
            assert!(!data.contains_key("budget"));
            data.set(Project::budget, 21)?;
            data.set(Project::organization_id, 7)?;
            data.set(Project::active, true)?;
            Ok(data)
        })
        .preserve_form_data_when_creating_another(|_, mut data: Map<String, Value>| async move {
            assert_eq!(data["password"], "sensitive");
            data.insert("secret".into(), "private".into());
            data.insert("other".into(), "unmapped".into());
            Ok(data)
        })
        .success_notification_title(|context: Context| async move {
            Ok(format!(
                "Saved {}",
                context.subject::<Project>()?.unwrap().name
            ))
        });
    let resource = projects().actions([&create]);
    let button = resource
        .action("create")
        .unwrap()
        .modal(Modal::new().slide_over(true));
    let app = table_app(
        Panel::new("studio")
            .resources([resource])
            .pages([Page::new("projects").content([button])]),
    );
    let user = editor();
    app.get(LIST)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.surfaces.modal.props.slideOver", true);
    let mut request = submit("Delta", true);
    request["arguments"]["request"]["state"]["password"] = "sensitive".into();
    app.post(LIST)
        .acting_as(&user)
        .json(request)
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", "Saved Delta")
        .assert_json_path("result.submitted.state.status", "pending")
        .assert_json_path(
            "result.actionSuccess.preserve",
            json!({"name":"Delta", "status":"North"}),
        );
    app.scope(async || {
        let project = Project::query().first_or_fail().await.unwrap();
        assert_eq!(project.budget, 21);
        assert_eq!(project.organization_id, 7);
        assert!(project.active);
    })
    .await;
}

#[laravel::test]
async fn a_dotted_rich_editor_fill_takes_precedence_over_a_dynamic_repeater_default() {
    let html = r#"<div data-type="customBlock" data-id="archived"></div>"#;
    let create = CreateAction::new()
        .schema([Repeater::new("items")
            .default(move |_: Context| async move { Ok(json!([{"summary":html}])) })
            .schema([RichEditor::new("body"), RichEditor::new("summary")])])
        .fill_form(move |_: Context| async move { Ok(json!({"items.0.body":html})) });
    let app = app(projects(), &create);
    let content = prepare(&app).await;
    let state = &content["result"]["schema"][0]["props"]["state"];
    assert!(state["items.0.body"]["document"].is_string());
    assert_eq!(state["items.0.body"], state["items.0.summary"]);
    let mut request = submit("Atlas", false);
    request["arguments"]["request"]["state"] = state.clone();
    let response = app.post(LIST).acting_as(&editor()).json(request).await;
    let errors = &response.assert_ok().json()["result"]["errors"];
    assert!(errors.get("items.0.body").is_none(), "{errors}");
    assert_eq!(
        errors["items.0.summary"],
        "You can't add or change this block."
    );
}

#[laravel::test]
async fn a_wizard_prefills_existing_repeater_fields_without_replacing_sibling_rows() {
    let create = CreateAction::new()
        .steps([
            Step::new("Team").schema([Repeater::new("members")
                .default_items(2)
                .schema([TextInput::new("name").default("Guest")])]),
            Step::new("Review"),
        ])
        .start_on_step(|context: Context| async move {
            Ok(if context.get("members.0.name") == "Atlas" {
                2
            } else {
                1
            })
        })
        .fill_form([
            ("members.0.name", value("Atlas")),
            ("members.1.name", state("manager")),
        ]);
    let app = app(projects(), &create);
    let content = prepare(&app).await;
    let page = app
        .get(PAGE)
        .acting_as(&editor())
        .await
        .assert_ok()
        .assert_inertia();
    for form in [
        &content["result"]["schema"][0],
        page.prop("page.schema.0").unwrap(),
    ] {
        assert_eq!(form["props"]["state"]["members"], json!(["0", "1"]));
        assert_eq!(form["props"]["state"]["members.0.name"], "Atlas");
        assert_eq!(form["props"]["state"]["members.1.name"], "Guest");
        assert_eq!(form["schema"][0]["props"]["startStep"], 2);
    }
    assert_eq!(
        content["result"]["fill"]["form"]["members.1.name"],
        json!({"state":"manager"})
    );
}

#[laravel::test]
async fn a_registered_wizard_shares_its_draft_settings_and_create_policy_across_placements() {
    let create = CreateAction::new()
        .start_on_step(|context: Context| async move {
            Ok(if context.get("name") == "Atlas" { 2 } else { 1 })
        })
        .skippable_steps(state("name").is("Atlas"))
        .steps(|context: Context| async move {
            Ok([
                Step::new("Project")
                    .key("project")
                    .description(context.get_string("name").unwrap_or_default())
                    .schema([TextInput::new(Project::name).required(true)]),
                Step::new("Status")
                    .key("status")
                    .schema([TextInput::new(Project::status).required(true)]),
            ])
        })
        .fill_form(|_: Context| async { Ok(json!({"name":"Atlas"})) })
        .modify_wizard_using(|wizard| wizard.hidden_header(true))
        .using(insert);
    let app = app(
        projects().authorize_create_using(|user: &User| user.editor),
        &create,
    );
    let user = editor();
    let page = app
        .get(PAGE)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    let content = prepare(&app).await;
    let page_schema = page.prop("page.schema.0.schema").unwrap();
    let dialog_schema = &content["result"]["schema"];
    for schema in [page_schema, dialog_schema] {
        assert!(schema.to_string().contains("createAnother"));
    }
    for wizard in [&page_schema[0], &dialog_schema[0]["schema"][0]] {
        assert_eq!(wizard["type"], "wizard", "{wizard}");
        assert_eq!(wizard["schema"][2]["props"]["description"], "Atlas");
        assert_eq!(
            wizard["props"],
            json!({"startStep":2, "skippable":true, "hiddenHeader":true, "contained":false, "usesFormActions":true})
        );
    }
    let next = common::call(
        "create.wizard.nextAction.next",
        "action",
        json!({"currentStepKey":"create.wizard.project", "currentStepIndex":0}),
        json!({"name":"Page"}),
    );
    app.post(PAGE)
        .acting_as(&user)
        .json(next)
        .await
        .assert_ok()
        .assert_json_path("validatedPaths", json!(["name"]))
        .assert_json_path("result", true);
    app.post(PAGE)
        .acting_as(&user)
        .json(common::submit_to("create", json!({"name":"Atlas"})))
        .await
        .assert_ok()
        .assert_json_path("errors.status", "The status field is required.");
    app.post(LIST)
        .acting_as(&user)
        .json(submit("", false))
        .await
        .assert_ok()
        .assert_json_path("result.errors.name", "The name field is required.");
    app.scope(async || assert_eq!(Project::query().count().await.unwrap(), 0))
        .await;

    let page_submit = common::submit_to("create", json!({"name":"Page", "status":"draft"}));
    app.post(PAGE)
        .acting_as(&user)
        .json(&page_submit)
        .await
        .assert_ok();
    app.post(LIST)
        .acting_as(&user)
        .json(submit("Dialog", false))
        .await
        .assert_ok();
    let denied = member(2, 7);
    app.post(PAGE)
        .acting_as(&denied)
        .json(page_submit)
        .await
        .assert_status(404);
    app.post(LIST)
        .acting_as(&denied)
        .json(submit("Denied", false))
        .await
        .assert_status(404);
    app.scope(async || assert_eq!(Project::query().count().await.unwrap(), 2))
        .await;
}

#[laravel::test]
async fn full_page_and_direct_creation_share_validation_and_the_registered_write() {
    let create = CreateAction::new()
        .using(insert)
        .without_success_notification_title()
        .preserve_form_data_when_creating_another([Project::status]);
    assert!(create.get_form(&projects()).is_err());
    let projects = Arc::new(projects().actions([&create]));
    let form = create.get_form(&projects).unwrap();
    let owner = Arc::clone(&projects);
    let direct =
        Action::new("direct").action(Method::write(move |context, input: Map<String, Value>| {
            let owner = Arc::clone(&owner);
            let create = create.clone();
            async move { Ok(create.run(&owner, &context, input).await?.name) }
        }));
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("new").content((form, direct))]),
    );
    let user = editor();
    let page = app
        .get(PAGE)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    assert!(
        page.prop("page.schema.0.props.successNotification")
            .is_none()
    );
    app.post(PAGE)
        .acting_as(&user)
        .json(common::submit_to(
            "create",
            json!({"name":"Page","status":"draft"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("actionSuccess", json!({}))
        .assert_json_missing_path("result.id");
    let send = |name: &str| {
        app.post(PAGE).acting_as(&user).json(common::call(
            "direct",
            "action",
            json!({"name":name,"status":"draft"}),
            json!({}),
        ))
    };
    send("")
        .await
        .assert_status(422)
        .assert_json_path("errors.name.0", "The name field is required.");
    send("Direct")
        .await
        .assert_ok()
        .assert_json_path("result", "Direct");
    app.post(PAGE)
        .acting_as(&user)
        .json(common::call(
            "create",
            "submit",
            json!({"another":true}),
            json!({"name":"Again","status":"pending"}),
        ))
        .await
        .assert_ok()
        .assert_json_path("actionSuccess.preserve", json!({"status":"pending"}));
    app.scope(async || assert_eq!(Project::query().count().await.unwrap(), 3))
        .await;
}

#[laravel::test]
async fn a_failure_reported_after_creating_rolls_back_the_record() {
    let create = CreateAction::new()
        .using(insert)
        .after(|context, _| async move { context.failure("Over quota.") });
    let app = app(projects(), &create);
    app.post(LIST)
        .acting_as(&editor())
        .json(submit("Atlas", false))
        .await
        .assert_ok()
        .assert_json_path("result.outcome", "failure")
        .assert_json_path("result.message", "Over quota.");
    app.scope(async || assert_eq!(Project::query().count().await.unwrap(), 0))
        .await;
}
