use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::{Action, ActionFailed, EditAction, ViewAction};
use filament::expression::{state, when};
use filament::forms::{Form, RichContentRenderer, RichEditor, TextInput};
use filament::notifications::Notification;
use filament::resources::{Attribute, Resource};
use filament::schemas::{Method, Modal, Section, Step};
use filament::tables::{Table, TextColumn};
use filament::{Attributes, Context, Page, Panel, Subject};
use laravel::Enum;
use laravel::auth::Access;
use laravel::db::{self, DatabaseError, values};
use laravel::foundation::ApplicationBuilder;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::{
    Project, User, common, editor, member, scoped_projects, table_app, table_app_builder,
};

const PAGE: &str = "/studio/projects/1";

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    Name,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> filament::Attribute {
        filament::Attribute::new(Project::name).authorize_view(|context: Context| async move {
            let project = context.subject::<Project>()?;
            Ok(Access::from(
                project.is_some_and(|project| project.status == "draft"),
            ))
        })
    }
}

fn projects() -> Resource<Project, User> {
    scoped_projects()
        .record_title_attribute(Project::name)
        .form([TextInput::new(Project::name).required(true)])
        .authorize_record_using(|_: &User, project: &Project| project.active)
        .authorize_edit_using(|user: &User, project: &Project| {
            user.editor && project.status != "closed"
        })
}

fn app(resource: Resource<Project, User>, edit: &EditAction<Project>) -> Application {
    app_builder(resource, edit).create()
}

fn app_builder(resource: Resource<Project, User>, edit: &EditAction<Project>) -> ApplicationBuilder {
    let resource = resource.actions([edit]);
    let page = Page::route("/{record}").content([resource.action("edit").unwrap()]);
    table_app_builder(Panel::new("studio").resources([resource.pages([("view", page)])]))
}

async fn project(id: u64, name: &str) -> laravel::Result<Project> {
    db::table("projects")
        .insert(values! {
            id: id,
            name: name,
            status: "draft",
            organization_id: 7,
            active: true,
            budget: 20,
        })
        .await?;
    Project::find_or_fail(id).await
}

fn open() -> Value {
    common::call(
        "edit",
        "prepareSurface",
        json!({"surface":"modal"}),
        json!({}),
    )
}

async fn prepare(app: &Application, page: &str) -> Value {
    app.post(page)
        .acting_as(&editor())
        .json(open())
        .await
        .assert_ok()
        .json()["result"]
        .clone()
}

fn save(content: &Value, state: Value) -> Value {
    let mut request = common::call("form", "submit", json!({}), state);
    request["editBaseline"] = content["schema"][0]["props"]["editBaseline"].clone();
    common::call(
        "edit",
        "applySurface",
        json!({"surface":"modal", "key":"modal", "request":request}),
        json!({}),
    )
}

async fn assert_inaccessible(
    app: &Application,
    caller: &User,
    content: &Value,
    name: &str,
    status: u16,
) {
    for request in [open(), save(content, json!({"name":name}))] {
        app.post(PAGE)
            .acting_as(caller)
            .json(request)
            .await
            .assert_status(status);
    }
}

fn assert_outcome(case: &Value, fixture: &Value, body: &Value) {
    let result = &body["result"];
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
        }
        "success" => {
            assert_eq!(body["notifications"].as_array().unwrap().len(), 1);
            assert_eq!(body["notifications"][0]["title"], fixture["notification"]);
            assert_eq!(result["completion"]["close"], true);
            assert_eq!(result["actionSuccess"], json!({}));
            assert_eq!(result["submitted"], json!({"state":{}, "schema":[]}));
            assert!(result["result"].is_null());
            return;
        }
        "conflict" => assert_eq!(result["conflict"]["fields"][0]["saved"], case["concurrent"]),
        _ => panic!("unexpected case {case}"),
    }
    assert!(result.get("submitted").is_none(), "{body}");
    assert!(result.get("actionSuccess").is_none());
    assert!(body.get("notifications").is_none());
}

#[laravel::test]
async fn record_actions_check_the_resource_before_filling_a_query_row_modal() {
    let projects = projects().actions([&EditAction::new(), &ViewAction::new()]);
    let table = Table::new()
        .query(Project::query())
        .columns([TextColumn::new(Project::name)])
        .record_actions([
            projects.action("edit").unwrap(),
            projects.action("view").unwrap(),
        ]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([Page::new("settings").content([table])]),
    );
    app.scope(async || {
        let mut record = project(1, "Atlas").await?;
        let requests = ["edit", "view"].map(|action| {
            let mut request = open();
            request["component"] = json!(common::record_action_component("table", "1", action));
            request["table"] = json!({"component":"table", "key":"1"});
            request
        });
        for request in &requests {
            app.post(common::PAGE)
                .acting_as(&editor())
                .json(request.clone())
                .await
                .assert_ok()
                .assert_json_path("result.schema.0.props.state.name", "Atlas");
        }
        record.update().organization_id(9).await?;
        for request in requests {
            app.post(common::PAGE)
                .acting_as(&editor())
                .json(request)
                .await
                .assert_not_found();
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the conformance cases run in order on one project across the debug and production apps"
)]
async fn editing_the_page_record_rechecks_access_and_confirms_only_committed_saves() {
    let fixture: Value =
        serde_json::from_str(include_str!("../../../../conformance/edit-action.json")).unwrap();
    let edit = EditAction::new()
        .modal(Modal::new().lazy(false))
        .before(|context| async move {
            if context.get("name") == "Paused" {
                return Err(context.halt_with_message("Check your plan."));
            }
            Ok(())
        })
        .after(|_, project: Project| async move {
            if project.name == "Rollback" {
                return Err(ActionFailed.into());
            }
            Ok(())
        });
    let reports = Arc::new(AtomicUsize::new(0));
    let counting = |debug: &str| {
        let reports = Arc::clone(&reports);
        app_builder(projects(), &edit)
            // MySQL commits the test transaction at the unique index's DDL.
            .with_env("DATABASE_URL", "sqlite::memory:")
            .with_env("APP_DEBUG", debug)
            .with_errors(move |errors, _| {
                errors.report(move |_: &DatabaseError| {
                    reports.fetch_add(1, Ordering::Relaxed);
                });
            })
            .create()
    };
    let debug = counting("true");
    let app = counting("false");
    let user = editor();
    let mut stored = &fixture["initial"];
    for app in [&app, &debug] {
        app.scope(async || {
            project(1, stored.as_str().unwrap()).await?;
            project(2, "Taken").await?;
            db::default_connection()?
                .query("CREATE UNIQUE INDEX projects_name ON projects (name)")
                .statement()
                .await
        })
        .await
        .unwrap();
    }
    app.scope(async || {
        let page = app
            .get(PAGE)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        page.equals("page.schema.0.props.label", &fixture["label"]);
        let modal = page.prop("page.schema.0.surfaces.modal").unwrap();
        assert!(modal.get("content").is_none());
        assert_eq!(modal["props"]["heading"], fixture["heading"]);
        assert_eq!(modal["props"]["submitActionLabel"], fixture["submit"]);
        for case in fixture["cases"].as_array().unwrap() {
            let app = if case["debug"] == true { &debug } else { &app };
            app.scope(async || {
                // The other app's database may be behind the cases it didn't run.
                let mut saved = Project::find_or_fail(1).await?;
                if saved.name != stored.as_str().unwrap() {
                    saved.update().name(stored.as_str().unwrap()).await?;
                }
                let content = prepare(app, PAGE).await;
                assert_eq!(
                    content["heading"],
                    format!("Edit {}", stored.as_str().unwrap())
                );
                let props = &content["schema"][0]["props"];
                assert_eq!(&props["state"]["name"], stored);
                assert!(props["editBaseline"].is_string());
                assert!(props.get("successNotification").is_none());
                let footer = content["schema"][1]["schema"].as_array().unwrap();
                assert_eq!(footer.len(), 2);
                assert_eq!(footer[0]["key"], "footer.submit");
                assert_eq!(footer[0]["props"]["submit"], true);
                assert_eq!(footer[1]["key"], "footer.cancel");
                assert_eq!(footer[1]["props"]["close"], true);
                if let Some(name) = case["concurrent"].as_str() {
                    saved.update().name(name).await?;
                }
                let request = save(&content, json!({"name":case["name"], "budget":900}));
                let before = reports.load(Ordering::Relaxed);
                let response = app.post(PAGE).acting_as(&user).json(request).await;
                if case["outcome"] == "error" {
                    response
                        .assert_server_error()
                        .assert_error::<DatabaseError>();
                } else {
                    assert_outcome(case, &fixture, &response.assert_ok().json());
                }
                if case["reported"] == true {
                    response.assert_reported::<DatabaseError>();
                    assert_eq!(reports.load(Ordering::Relaxed) - before, 1, "{case}");
                } else {
                    response.assert_nothing_reported();
                }
                let saved = Project::find_or_fail(1).await?;
                assert_eq!(&saved.name, &case["stored"]);
                assert_eq!(saved.budget, 20);
                Ok::<_, laravel::Error>(())
            })
            .await?;
            stored = &case["stored"];
        }
        Project::find_or_fail(2).await?.delete().await?;
        let content = prepare(&app, PAGE).await;
        let denied = u16::try_from(fixture["denied"].as_u64().unwrap()).unwrap();
        let deleted = u16::try_from(fixture["deleted"].as_u64().unwrap()).unwrap();
        let mut saved = Project::find_or_fail(1).await?;
        for (active, status, organization, caller) in [
            (true, "draft", 7, member(2, 7)),
            (true, "closed", 7, editor()),
            (false, "draft", 7, editor()),
            (true, "draft", 9, editor()),
        ] {
            saved
                .update()
                .active(active)
                .status(status)
                .organization_id(organization)
                .await?;
            assert_inaccessible(&app, &caller, &content, "Denied", denied).await;
        }
        assert_eq!(&Project::find_or_fail(1).await?.name, stored);
        saved.delete().await?;
        assert_inaccessible(&app, &user, &content, "Deleted", deleted).await;
        assert_eq!(Project::query().count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_section_save_in_an_edit_modal_runs_the_edit_hooks_without_closing() {
    let edit = EditAction::new()
        .success_notification_title(|_: Context| async { panic!("whole-form notification") })
        .success_redirect_url(|_: Context| async { panic!("whole-form redirect") })
        .schema((
            Section::new("Details")
                .key("details")
                .schema([TextInput::new(Project::name).required(true)])
                .footer(Action::new("save").save_form_component_only("details")),
            TextInput::new(Project::status).required(true),
        ))
        .mutate_data_using(|_, mut data| async move {
            assert_eq!(data.len(), 1);
            let name = data["name"].as_str().unwrap().to_uppercase();
            data.insert("name".to_owned(), name.into());
            Ok(data)
        })
        .after(|_, project: Project| async move {
            if project.name == "ROLLBACK" {
                return Err(ActionFailed.into());
            }
            Ok(())
        });
    let app = app(projects(), &edit);
    app.scope(async || {
        let mut record = project(1, "Atlas").await?;
        let content = prepare(&app, PAGE).await;
        let mut request = save(&content, json!({"name":"Rollback", "status":""}));
        request["method"] = json!("surface");
        request["arguments"]["request"]["component"] = json!("form.details.footer.save");
        request["arguments"]["request"]["method"] = json!("action");
        let post = async |request: &Value| {
            app.post(PAGE)
                .acting_as(&editor())
                .json(request.clone())
                .await
                .assert_ok()
                .json()["result"]
                .clone()
        };
        let failed = post(&request).await;
        assert_eq!(failed["outcome"], "failure");
        assert!(failed.get("savedPaths").is_none());
        assert_eq!(Project::find_or_fail(1).await?.name, "Atlas");

        record.update().name("Other").await?;
        request["arguments"]["request"]["state"]["name"] = json!("Meridian");
        let conflict = post(&request).await;
        let field = &conflict["conflict"]["fields"][0];
        assert_eq!(field["saved"], "Other");
        request["arguments"]["request"]["resolutions"] =
            json!({"name":{"choice":"draft", "token":field["token"]}});
        let saved = post(&request).await;
        assert_eq!(saved["savedPaths"], json!(["name"]));
        assert_eq!(saved["state"]["name"], "MERIDIAN");
        assert!(saved.get("submitted").is_none());
        assert!(saved.get("completion").is_none());
        let stored = Project::find_or_fail(1).await?;
        assert_eq!(stored.name, "MERIDIAN");
        assert_eq!(stored.status, "draft");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_page_form_refills_only_attributes_still_visible_after_saving() {
    let edit = EditAction::new()
        .schema([TextInput::new(Project::budget)])
        .without_schema()
        .mutate_record_data_using(|_, _| async { panic!("removed mutation") })
        .without_mutate_record_data_using()
        .fill_form([("name", "Override")])
        .without_fill_form();
    let projects = projects()
        .attributes([
            Attribute::from_attribute(ProjectAttribute::Name),
            Attribute::new(Project::status),
        ])
        .form([
            TextInput::new(Project::name),
            TextInput::new(Project::status),
        ])
        .actions([&edit]);
    let page = Page::route("/{record}").content([edit.get_form(&projects).unwrap()]);
    let app = table_app(Panel::new("studio").resources([projects.pages([("view", page)])]));
    app.scope(async || {
        project(1, "Private").await?;
        let page = app
            .get(PAGE)
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia();
        let props = page.prop("page.schema.0.props").unwrap();
        assert_eq!(props["state"]["name"], "Private");
        let mut request = common::submit_to("edit", json!({"name":"Private", "status":"pending"}));
        request["editBaseline"] = props["editBaseline"].clone();
        let body = app
            .post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok()
            .json();
        assert_eq!(body["submitted"]["state"]["status"], "pending", "{body}");
        assert!(body["submitted"]["editBaseline"].is_string());
        assert!(!body.to_string().contains("Private"));
        assert_eq!(Project::find_or_fail(1).await?.name, "Private");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_committed_edit_can_leave_the_record_read_only() {
    let edit = EditAction::new().modal(Modal::new().lazy(false));
    let app = app(
        projects().authorize_edit_using(|_: &User, project: &Project| project.name != "Locked"),
        &edit,
    );
    app.scope(async || {
        project(1, "Atlas").await?;
        let request = save(&prepare(&app, PAGE).await, json!({"name":"Locked"}));
        let body = app
            .post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok()
            .json();
        assert_eq!(body["result"]["completion"]["close"], true);
        assert_eq!(
            body["result"]["submitted"],
            json!({"state":{}, "schema":[]})
        );
        assert_eq!(body["notifications"][0]["title"], "Saved");
        assert_eq!(Project::find_or_fail(1).await?.name, "Locked");
        app.post(PAGE)
            .acting_as(&editor())
            .json(open())
            .await
            .assert_status(404);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_bound_subject_supplies_only_the_key_and_the_owner_heading_is_fresh_on_reopen() {
    let edit = EditAction::new().modal(Modal::new().heading(|context: Context| async move {
        Ok(format!(
            "Rename {}",
            context.subject::<Project>()?.unwrap().name
        ))
    }));
    let projects = projects().actions([&edit]);
    let button = projects
        .action("edit")
        .unwrap()
        .subject(Subject::of::<Project>().resolve_using(|_| async {
            let mut stale = Project::find_or_fail(2).await?;
            stale.name = "Stale".to_owned();
            Ok(stale)
        }));
    let page = Page::route("/{record}").content([button]);
    let app = table_app(Panel::new("studio").resources([projects.pages([("view", page)])]));
    app.scope(async || {
        project(1, "Page").await?;
        let mut other = project(2, "Atlas").await?;
        let content = prepare(&app, PAGE).await;
        assert_eq!(content["heading"], "Rename Atlas");
        assert_eq!(content["schema"][0]["props"]["state"]["name"], "Atlas");
        let request = save(&content, json!({"name":"Beacon"}));
        app.post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok();
        assert_eq!(Project::find_or_fail(1).await?.name, "Page");
        let content = prepare(&app, PAGE).await;
        assert_eq!(content["heading"], "Rename Beacon");
        assert_eq!(content["schema"][0]["props"]["state"]["name"], "Beacon");
        other.update().organization_id(9).await?;
        for request in [open(), save(&content, json!({"name":"Denied"}))] {
            app.post(PAGE)
                .acting_as(&editor())
                .json(request)
                .await
                .assert_status(404);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn preparing_does_not_replace_fixed_or_browser_headings() {
    for modal in [
        Modal::new().heading("Rename"),
        Modal::new().heading(when(state("name").is_filled(), "Rename", "Edit")),
    ] {
        let app = app(projects(), &EditAction::new().modal(modal));
        app.scope(async || {
            project(1, "Atlas").await?;
            assert!(prepare(&app, PAGE).await.get("heading").is_none());
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn fill_gets_mapped_data_and_custom_feedback_gets_the_saved_record() {
    let edit = EditAction::new()
        .mutate_record_data_using(|context, mut data| async move {
            let project = context.subject::<Project>()?.unwrap();
            assert_eq!(
                data,
                json!({"name":project.name}).as_object().unwrap().clone()
            );
            data.insert(
                "name".to_owned(),
                format!("{}: {}", project.status, project.name).into(),
            );
            Ok(data)
        })
        .mutate_data_using(|_, mut data| async move {
            let name = data["name"].as_str().unwrap().to_uppercase();
            data.insert("name".to_owned(), name.into());
            Ok(data)
        })
        .before(|context| async move {
            assert_eq!(context.get("name"), "NEW");
            Ok(())
        })
        .using(|_, mut project: Project, data| async move {
            assert_eq!(project.name, "Atlas");
            project
                .update()
                .name(format!("{}!", data["name"].as_str().unwrap()))
                .await?;
            Ok(project)
        })
        .after(|context, project: Project| async move {
            assert_eq!(project.name, "NEW!");
            assert_eq!(context.subject::<Project>()?.unwrap().name, project.name);
            Ok(())
        })
        .success_notification(|context: Context| async move {
            let project = context.subject::<Project>()?.unwrap();
            Ok(Notification::new().title(format!("Updated {}", project.name)))
        })
        .success_redirect_url(|context: Context| async move {
            Ok(format!(
                "/studio/{}",
                context.subject::<Project>()?.unwrap().id
            ))
        });
    let app = app(projects(), &edit);
    app.scope(async || {
        project(1, "Atlas").await?;
        let content = prepare(&app, PAGE).await;
        assert_eq!(
            content["schema"][0]["props"]["state"]["name"],
            "draft: Atlas"
        );
        let request = save(&content, json!({"name":"New"}));
        let body = app
            .post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok()
            .json();
        assert_eq!(body["notifications"][0]["title"], "Updated NEW!");
        assert_eq!(body["result"]["actionSuccess"]["redirectUrl"], "/studio/1");
        assert_eq!(Project::find_or_fail(1).await?.name, "NEW!");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn the_schema_can_read_beyond_the_table_but_not_hidden_or_restricted_columns() {
    let edit = EditAction::new()
        .schema(vec![
            TextInput::new(Project::name),
            TextInput::new(Project::status),
            TextInput::new(Project::organization_id).integer(),
            TextInput::new(Project::budget).integer(),
        ])
        .without_success_notification_title();
    for restricted in [false, true] {
        let mut resource =
            projects().table(|table| table.columns([TextColumn::new(Project::name)]));
        if restricted {
            resource = resource.attributes([
                Attribute::new(Project::name).readable(false),
                Attribute::new(Project::status),
            ]);
        }
        let app = app(resource, &edit);
        app.scope(async || {
            let mut atlas = project(1, "Atlas").await?;
            let content = prepare(&app, PAGE).await;
            let state = &content["schema"][0]["props"]["state"];
            assert_eq!(state["status"], "draft");
            assert!(state["organization_id"].is_null());
            if restricted {
                assert_eq!(content["heading"], "Edit Project");
                assert_eq!(state["name"], "");
                assert!(state["budget"].is_null());
            } else {
                assert_eq!(state["name"], "Atlas");
                assert_eq!(state["budget"], 20);
            }
            atlas.update().status("pending").await?;
            let request = save(
                &content,
                json!({"name":"New", "status":"draft", "organization_id":9, "budget":900}),
            );
            let body = app
                .post(PAGE)
                .acting_as(&editor())
                .json(request)
                .await
                .assert_ok()
                .json();
            assert_eq!(body["result"]["completion"]["close"], true, "{body}");
            assert!(body.get("notifications").is_none());
            let saved = Project::find_or_fail(1).await?;
            assert_eq!(saved.status, "pending");
            assert_eq!(saved.organization_id, 7);
            assert_eq!(saved.name, if restricted { "Atlas" } else { "New" });
            assert_eq!(saved.budget, if restricted { 20 } else { 900 });
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn a_registered_edit_wizard_fills_steps_and_protects_against_conflicts() {
    let edit = EditAction::new()
        .schema([TextInput::new(Project::budget)])
        .steps([
            Step::new("Project").schema([TextInput::new(Project::name)]),
            Step::new("Publishing").schema([TextInput::new(Project::status)]),
        ])
        .start_on_step(2);
    let app = app(projects(), &edit);
    app.scope(async || {
        let mut atlas = project(1, "Atlas").await?;
        let content = prepare(&app, PAGE).await;
        let form = &content["schema"][0];
        assert_eq!(form["schema"][0]["props"]["startStep"], 2);
        assert_eq!(form["props"]["state"]["status"], "draft");

        atlas.update().status("pending").await?;
        let request = save(&content, json!({"name":"Atlas", "status":"published"}));
        app.post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result.conflict.fields.0.saved", "pending");
        assert_eq!(Project::find_or_fail(1).await?.status, "pending");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn only_a_matching_baseline_and_an_explicit_resolution_allow_overwriting_a_change() {
    let app = app(projects(), &EditAction::new());
    app.scope(async || {
        let mut atlas = project(1, "Atlas").await?;
        project(2, "Beacon").await?;
        let content = prepare(&app, PAGE).await;
        let mut request = save(&content, json!({"name":"Draft"}));
        let mut missing = request.clone();
        missing["arguments"]["request"]
            .as_object_mut()
            .unwrap()
            .remove("editBaseline");
        app.post(PAGE)
            .acting_as(&editor())
            .json(missing)
            .await
            .assert_ok()
            .assert_json_path("result.conflict.reason", "reload");
        app.post("/studio/projects/2")
            .acting_as(&editor())
            .json(request.clone())
            .await
            .assert_ok()
            .assert_json_missing_path("result.submitted");
        assert_eq!(Project::find_or_fail(2).await?.name, "Beacon");
        atlas.update().name("Concurrent").await?;
        let body = app
            .post(PAGE)
            .acting_as(&editor())
            .json(request.clone())
            .await
            .assert_ok()
            .json();
        let comparison = &body["result"]["conflict"]["fields"][0];
        assert_eq!(comparison["saved"], "Concurrent");
        request["arguments"]["request"]["resolutions"] =
            json!({"name":{"choice":"draft", "token":comparison["token"]}});
        app.post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result.completion.close", true);
        assert_eq!(Project::find_or_fail(1).await?.name, "Draft");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_rich_editor_compares_against_the_record_and_not_an_owner_binding() {
    let edit = EditAction::new()
        .schema((
            Section::new("Details").schema(|context: Context| async move {
                Ok(if context.get("status") == "draft" {
                    vec![RichEditor::new(Project::name)]
                } else {
                    Vec::new()
                })
            }),
            TextInput::new(Project::status),
        ))
        .fill_form([("name", state("title"))]);
    let projects = projects().actions([&edit]);
    let button = projects.action("edit").unwrap().subject(
        Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(1).await }),
    );
    let page = Page::route("/{record}")
        .content([Form::new("settings").schema((TextInput::new("title"), button))]);
    let app = table_app(Panel::new("studio").resources([projects.pages([("view", page)])]));
    app.scope(async || {
        let stored = r#"<div data-type="customBlock" data-id="archived"></div>"#;
        let draft = r#"<div data-type="customBlock" data-id="other"></div>"#;
        project(1, stored).await?;
        let post = |mut request: Value| {
            request["component"] = json!("settings.edit");
            request["state"] = json!({"title":draft});
            app.post(PAGE).acting_as(&editor()).json(request)
        };
        let opening = post(open()).await;
        let content = &opening.assert_ok().json()["result"];
        assert_eq!(content["fill"]["form"]["name"], json!({"state":"title"}));
        let save_name = |html: &str| {
            save(
                content,
                json!({
                    "status":"draft",
                    "name":{"document":RichContentRenderer::new(html).to_array().to_string()}
                }),
            )
        };
        post(save_name(draft))
            .await
            .assert_ok()
            .assert_json_path("result.errors.name", "You can't add or change this block.");
        assert_eq!(Project::find_or_fail(1).await?.name, stored);
        post(save_name(stored))
            .await
            .assert_ok()
            .assert_json_path("result.completion.close", true);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn overriding_the_fill_keeps_conflict_protection_and_cancel_does_not_save() {
    let edit = EditAction::new()
        .mutate_record_data_using(|_, _| async { panic!("fill_form overrides the mutation") })
        .fill_form([("name", "Suggestion")])
        .before(|context| async move { Err(context.cancel()) });
    let app = app(projects(), &edit);
    app.scope(async || {
        project(1, "Atlas").await?;
        let content = prepare(&app, PAGE).await;
        assert_eq!(content["schema"][0]["props"]["state"]["name"], "Suggestion");
        let request = save(&content, json!({"name":"Unsaved"}));
        app.post(PAGE)
            .acting_as(&editor())
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "cancel")
            .assert_json_missing_path("notifications");
        assert_eq!(Project::find_or_fail(1).await?.name, "Atlas");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn direct_edits_require_registration_and_validate_only_the_schema_on_a_locked_model() {
    let edit = EditAction::new();
    assert!(edit.get_form(&projects()).is_err());
    let projects = Arc::new(projects().actions([&edit]));
    let owner = Arc::clone(&projects);
    let direct =
        Action::new("direct").action(Method::write(move |context, data: Map<String, Value>| {
            let owner = Arc::clone(&owner);
            let edit = edit.clone();
            async move { Ok(edit.run(&owner, &context, 1, data).await?.name) }
        }));
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("update").content([direct])]),
    );
    app.scope(async || {
        project(1, "Atlas").await?;
        let send = |name: &str| {
            common::call(
                "direct",
                "action",
                json!({"name":name,"budget":900}),
                json!({}),
            )
        };
        app.post("/studio/update")
            .acting_as(&editor())
            .json(send(""))
            .await
            .assert_status(422);
        app.post("/studio/update")
            .acting_as(&editor())
            .json(send("New"))
            .await
            .assert_ok()
            .assert_json_path("result", "New");
        app.post("/studio/update")
            .acting_as(&member(2, 7))
            .json(send("Denied"))
            .await
            .assert_status(403);
        let saved = Project::find_or_fail(1).await?;
        assert_eq!(saved.name, "New");
        assert_eq!(saved.budget, 20);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
