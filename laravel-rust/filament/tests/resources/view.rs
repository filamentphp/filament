use std::time::Duration;

use filament::actions::{Action, ActionGroup, EditAction, ViewAction};
use filament::forms::{Form, Repeater, Select, TextInput};
use filament::infolists::{KeyValueEntry, TextEntry};
use filament::persistence::{ModelPersistence, Operation};
use filament::resources::pages::{ListRecords, ViewRecord};
use filament::resources::{Attribute, AttributeGroup, Resource};
use filament::schemas::{Method, Modal, Section, Text};
use filament::tables::TextColumn;
use filament::{Attributes, Context, Page, Panel, Schema, Subject};
use laravel::Enum;
use laravel::auth::Access;
use laravel::db::{self, values};
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{BelongsTo, BelongsToMany, HasMany, HasOne, model};
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{User, common, editor, member, table_app};

const PAGE: &str = "/studio/details";

#[model(table = "view_projects")]
#[derive(Default)]
struct Project {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    name: String,
    notes: String,
    cost: String,
    owner_id: u64,
    #[belongs_to]
    owner: BelongsTo<Owner>,
    #[has_one(foreign_key = "project_id", filter = Details::visible.eq(true))]
    details: HasOne<Details>,
    #[has_many(foreign_key = "project_id", filter = Details::visible.eq(true))]
    updates: HasMany<Details>,
    #[belongs_to_many(table = "view_owner_project")]
    reviewers: BelongsToMany<Owner>,
}

#[model(table = "view_details")]
struct Details {
    id: u64,
    #[serde(skip)]
    project_id: u64,
    summary: String,
    visible: bool,
}

#[model(table = "view_owners")]
struct Owner {
    id: u64,
    name: String,
}

#[model(table = "view_documents")]
struct Document {
    id: String,
    name: String,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    Cost,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> filament::Attribute {
        filament::Attribute::new(Project::cost).authorize_view(|context: Context| async move {
            let project = context.subject::<Project>()?.unwrap();
            Ok(Access::from(project.name != "Atlas"))
        })
    }
}

fn projects() -> Resource<Project, User> {
    Resource::new(Project::query)
        .modify_query_using(|user: &User, query| {
            query.filter(Project::organization_id.eq(user.organization_id))
        })
        .authorize_record_using(|_: &User, project: &Project| project.name != "Restricted")
        .record_title_attribute(Project::name)
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .form((
            TextInput::new(Project::name)
                .disabled(false)
                .submitted_when_disabled(true),
            Section::new("Details").schema([TextInput::new(Project::notes).disabled(false)]),
            TextInput::from_attribute(ProjectAttribute::Cost),
        ))
}

fn stale() -> Subject {
    Subject::of::<Project>().resolve_using(|_| async {
        Ok(Project {
            id: 1,
            organization_id: 7,
            name: "Stale".to_owned(),
            notes: "Out of date".to_owned(),
            cost: "Stale cost".to_owned(),
            ..Project::default()
        })
    })
}

async fn seed() -> laravel::Result<Value> {
    let fixture: Value =
        serde_json::from_str(include_str!("../../../../conformance/view-action.json"))?;
    db::default_connection()?
        .schema()
        .create("view_projects", |table| {
            table.id();
            table.big_integer("organization_id");
            table.string("name");
            table.string("notes");
            table.string("cost");
            table.big_integer("owner_id");
        })
        .await?;
    let project = &fixture["project"];
    db::table("view_projects")
        .insert(values! {
            id: project["id"].as_u64().unwrap(),
            organization_id: 7_i64,
            name: project["name"].as_str().unwrap(),
            notes: project["notes"].as_str().unwrap(),
            cost: project["cost"].as_str().unwrap(),
            owner_id: 42_u64,
        })
        .await?;
    Ok(fixture)
}

async fn create_details() -> laravel::Result<()> {
    db::default_connection()?
        .schema()
        .create("view_details", |table| {
            table.id();
            table.big_integer("project_id");
            table.string("summary");
            table.boolean("visible");
        })
        .await?;
    Ok(())
}

async fn create_owners() -> laravel::Result<()> {
    db::default_connection()?
        .schema()
        .create("view_owners", |table| {
            table.id();
            table.string("name");
        })
        .await?;
    Ok(())
}

fn open(key: &str) -> Value {
    common::call(key, "prepareSurface", json!({"surface":"modal"}), json!({}))
}

async fn prepare(app: &Application, user: &User, key: &str) -> Value {
    app.post(PAGE)
        .acting_as(user)
        .json(open(key))
        .await
        .assert_ok()
        .json()
}

#[middleware]
async fn locale(request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(locale) = request.header("x-locale") {
        laravel::lang::set_locale(locale);
    }
    Ok(next.run(request).await)
}

fn view_page_app() -> Application {
    let approve = Action::new("approve")
        .action(Method::write(|context, _: Value| async move {
            let mut record = (*context.subject::<Project>()?.unwrap()).clone();
            record.update().notes("Approved").await?;
            Ok(())
        }))
        .success_redirect_url(|context: Context| async move { Ok(context.request().url()) });
    let page = ViewRecord::route("/{record}")
        .authorize_access(|context: Context| async move {
            Ok(Access::from(
                context.request().user::<User>().await?.unwrap().id != 4,
            ))
        })
        .before_fill(|_| async { panic!("filled an infolist") })
        .mutate_form_data_before_fill(|_, _| async { panic!("mutated an infolist") })
        .after_fill(|_| async { panic!("filled an infolist") })
        .header_actions([
            Action::new("summary").action(Method::new(|context, _: Value| async move {
                Ok(context.subject::<Project>()?.unwrap().notes.clone())
            })),
        ]);
    let projects = projects()
        .authorize_resource_using(|user: &User| user.id != 3)
        .infolist((
            TextEntry::new(Project::notes),
            TextEntry::from_attribute(ProjectAttribute::Cost),
            approve,
        ))
        .pages([("index", ListRecords::route("/")), ("view", page)]);
    table_app(
        Panel::new("studio")
            .middleware(locale)
            .resources([projects]),
    )
}

#[laravel::test]
async fn view_pages_only_open_authorized_rows() -> laravel::Result<()> {
    let app = view_page_app();
    app.scope(async || {
        seed().await?;
        db::table("view_projects")
            .insert(values! {
                id: 2_u64, name: "Restricted", organization_id: 7_i64,
                owner_id: 42_u64, notes: "Other", cost: "Private",
            })
            .await?;
        let user = editor();
        let index = "/studio/projects";
        let path = "/studio/projects/1";
        let rows = app
            .get(index)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        let records = rows
            .prop("page.schema.0.props.records")
            .unwrap()
            .as_array()
            .unwrap();
        let row = |key: &str| records.iter().find(|record| record["key"] == key).unwrap();
        assert_eq!(row("1")["hasRecordUrl"], true);
        assert!(row("2").get("hasRecordUrl").is_none());
        let open = |id| common::call("projects", "openRecord", json!({"key":id}), json!({}));
        let url = app
            .post(index)
            .acting_as(&user)
            .json(open("1"))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            url::Url::parse(url["result"].as_str().unwrap())?.path(),
            path
        );
        app.post(index)
            .acting_as(&user)
            .json(open("2"))
            .await
            .assert_not_found();
        app.post(index)
            .acting_as(&member(4, 7))
            .json(open("1"))
            .await
            .assert_not_found();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn view_pages_recheck_access_for_every_action() -> laravel::Result<()> {
    let case: Value = serde_json::from_str(include_str!("../../../../conformance/view-page.json"))?;
    let app = view_page_app();
    app.scope(async || {
        assert_eq!(seed().await?["project"], case["project"]);
        let user = editor();
        let path = "/studio/projects/1";
        let page = app
            .get(path)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        page.equals("page.title", &case["title"])
            .equals("page.breadcrumbs.1.label", &case["project"]["name"])
            .equals("page.breadcrumbs.2.label", &case["breadcrumb"])
            .equals("page.schema.0.props.state", &case["project"]["notes"]);
        let redirect = page.prop("page.schema.2.props.successRedirectUrl").unwrap();
        assert_eq!(url::Url::parse(redirect.as_str().unwrap())?.path(), path);
        let props = page.prop("page").unwrap().to_string();
        assert!(!props.contains(case["project"]["cost"].as_str().unwrap()));
        assert!(!props.contains(r#""type":"form""#));
        let action = |name| common::call(name, "action", json!({"record":2}), json!({}));
        app.post(path)
            .acting_as(&user)
            .json(action("approve"))
            .await
            .assert_ok();
        app.post(path)
            .acting_as(&user)
            .json(action("headerActions.summary"))
            .await
            .assert_ok()
            .assert_json_path("result", &case["saved"]);
        app.get(path)
            .acting_as(&user)
            .header("x-locale", "ar")
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.title", &case["arabicTitle"])
            .equals("page.schema.0.props.state", &case["saved"]);
        for denied in [member(3, 7), member(4, 7)] {
            app.get(path).acting_as(&denied).await.assert_forbidden();
            app.post(path)
                .acting_as(&denied)
                .json(action("approve"))
                .await
                .assert_forbidden();
        }
        app.post(path)
            .acting_as(&member(2, 8))
            .json(action("approve"))
            .await
            .assert_not_found();
        Project::find_or_fail(1)
            .await?
            .update()
            .name("Restricted")
            .await?;
        let denied = u16::try_from(case["denied"].as_u64().unwrap())?;
        app.post(path)
            .acting_as(&user)
            .json(action("approve"))
            .await
            .assert_status(denied);
        app.get(path).acting_as(&user).await.assert_not_found();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn view_pages_respect_explicit_row_urls_actions_and_opt_out() -> laravel::Result<()> {
    let projects = projects().pages([("view", ViewRecord::route("/{record}"))]);
    let page = Page::new("details").content(vec![
        projects.get_table().key("linked").record_url("/elsewhere"),
        projects.get_table().key("disabled").without_record_url(),
        projects
            .get_table()
            .key("action")
            .record_actions([Action::new("inspect").url("/inspect")])
            .record_action("inspect"),
    ]);
    let app = table_app(Panel::new("studio").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    let page = app
        .get(PAGE)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    page.equals("page.schema.0.props.hasRecordUrl", true)
        .equals("page.schema.1.props.hasRecordUrl", false)
        .equals(
            "page.schema.2.props.records.0.recordAction",
            "action.recordActions-31.inspect",
        );
    for table in 0..3 {
        assert!(
            page.prop(&format!("page.schema.{table}.props.records.0.hasRecordUrl"))
                .is_none()
        );
    }
    let open = |name| {
        app.post(PAGE).acting_as(&user).json(common::call(
            name,
            "openRecord",
            json!({"key":"1"}),
            json!({}),
        ))
    };
    open("linked")
        .await
        .assert_ok()
        .assert_json_path("result", "/elsewhere");
    open("disabled").await.assert_not_found();
    open("action").await.assert_not_found();
    Ok(())
}

#[laravel::test]
async fn view_pages_check_the_destination_get_for_default_urls_only() -> laravel::Result<()> {
    let view = ViewRecord::route("/{record}").authorize_access(|context: Context| async move {
        let request = context.request();
        let key = request.route("record").unwrap_or_default();
        Ok(Access::from(
            context.resource_page_name() == Some("view")
                && request.method() == "GET"
                && request.uri().path() == format!("/studio/documents/{key}")
                && request.uri().query().is_none()
                // Row links pass the row's record to the page's own check.
                && context
                    .subject::<Document>()?
                    .is_some_and(|document| document.id == key && document.name != "denied"),
        ))
    });
    let documents = Resource::<_, User>::new(Document::query)
        .table(|table| table.columns([TextColumn::new(Document::name)]))
        .pages([("view", view), ("history", Page::route("/history"))]);
    let page = Page::new("details").content([
        documents.get_table().key("default"),
        documents.get_table().key("explicit").record_url("/details"),
    ]);
    let app = table_app(Panel::new("studio").resources([documents]).pages([page]));
    app.scope(async || {
        db::default_connection()?
            .schema()
            .create("view_documents", |table| {
                table.string("id");
                table.string("name");
            })
            .await?;
        let unavailable = ["..", "2026/Atlas", "history", "denied"];
        for key in unavailable.into_iter().chain(["Atlas"]) {
            db::table("view_documents")
                .insert(values! { id: key, name: key })
                .await?;
        }
        let user = editor();
        let path = "/studio/details?from=list";
        let page = app
            .get(path)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        let rows = page
            .prop("page.schema.0.props.records")
            .unwrap()
            .as_array()
            .unwrap();
        let row = |key: &str| rows.iter().find(|row| row["key"] == key).unwrap();
        assert_eq!(row("Atlas")["hasRecordUrl"], true);
        let open =
            |table, key: &str| common::call(table, "openRecord", json!({"key":key}), json!({}));
        app.post(path)
            .acting_as(&user)
            .json(open("default", "Atlas"))
            .await
            .assert_ok();
        app.get("/studio/documents/Atlas")
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.title", "View Document")
            .equals("page.breadcrumbs.1.label", "View");
        for key in unavailable {
            assert!(row(key).get("hasRecordUrl").is_none());
            app.post(path)
                .acting_as(&user)
                .json(open("default", key))
                .await
                .assert_not_found();
            app.post(path)
                .acting_as(&user)
                .json(open("explicit", key))
                .await
                .assert_ok()
                .assert_json_path("result", "/details");
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn view_pages_check_the_edit_destination_without_a_registered_action() -> laravel::Result<()>
{
    let projects = projects().authorize_edit_using(|user: &User, _: &Project| user.editor);
    let view = ViewRecord::route("/{record}");
    let edit = Page::route("/{record}/change").authorize_access(|context: Context| async move {
        let request = context.request();
        let key = request.route("record").unwrap_or_default();
        Ok(Access::from(
            context.resource_page_name() == Some("edit")
                && request.method() == "GET"
                && request.uri().path() == format!("/studio/projects/{key}/change")
                && request.uri().query().is_none()
                && key != "2",
        ))
    });
    let projects = projects.pages([
        ("view", view),
        ("edit", edit),
        ("history", Page::route("/3/change")),
    ]);
    let app = table_app(Panel::new("studio").resources([projects]));
    app.scope(async || {
        seed().await?;
        for id in [2_u64, 3] {
            db::table("view_projects")
                .insert(values! {
                    id: id, name: "Beacon", organization_id: 7_i64,
                    owner_id: 42_u64, notes: "Other", cost: "Private",
                })
                .await?;
        }
        for (id, user, permitted) in [
            (1, editor(), true),
            (1, member(2, 7), false),
            (2, editor(), false),
            (3, editor(), false),
        ] {
            let page = app
                .get(format!("/studio/projects/{id}?from=view"))
                .acting_as(&user)
                .await
                .assert_ok()
                .assert_inertia();
            let edit = page.prop("page.headerActions.0").unwrap();
            if permitted {
                let url = edit["props"]["url"].as_str().unwrap();
                assert_eq!(url::Url::parse(url)?.path(), "/studio/projects/1/change");
            } else {
                assert_eq!(edit["hidden"], true);
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn view_pages_reload_after_a_registered_edit_and_bind_dynamic_content_to_the_route()
-> laravel::Result<()> {
    let page = ViewRecord::route("/{record}").content(
        Schema::new([
            Section::new("Project").schema(|context: Context| async move {
                Ok(if context.request().user::<User>().await?.unwrap().editor {
                    Schema::new([TextInput::new(Project::name)])
                } else {
                    Schema::new([TextEntry::new(Project::name)])
                })
            }),
        ])
        .columns(2)
        .subject(stale()),
    );
    let projects = projects()
        .authorize_edit_using(|user: &User, _: &Project| user.editor)
        .actions([&EditAction::new().schema([TextInput::new(Project::name)])]);
    let edit = projects
        .action("edit")?
        .key("rename")
        .label("Rename")
        .modal(Modal::new())
        .success_redirect_url(|context: Context| async move { Ok(context.request().full_url()) });
    let page = page.header_actions([
        ActionGroup::new("tools").actions([ActionGroup::new("more").actions([edit])])
    ]);
    let projects = projects.pages([("view", page), ("edit", Page::route("/{record}/change"))]);
    let app = table_app(Panel::new("studio").resources([projects]));
    app.scope(seed).await?;
    let path = "/studio/projects/1";
    let user = editor();
    let page = app
        .get(path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    assert!(page.prop("page.schemaLayout").is_none());
    page.equals("page.schema.0.schemaLayout.columns.lg", 2)
        .equals("page.schema.0.props.state.name", "Atlas")
        .equals("page.schema.0.schema.0.schema.0.props.disabled", true)
        .equals(
            "page.headerActions.0.schema.0.schema.0.props.label",
            "Rename",
        );
    let action = "headerActions.tools.more.rename";
    let modal = app
        .post(path)
        .acting_as(&user)
        .json(open(action))
        .await
        .assert_ok()
        .json();
    let form = &modal["result"]["schema"][0]["props"];
    assert_eq!(form["state"]["name"], "Atlas");
    let mut save = common::call("form", "submit", json!({}), json!({"name":"Beacon"}));
    save["editBaseline"] = form["editBaseline"].clone();
    let submit = common::call(
        action,
        "applySurface",
        json!({"surface":"modal", "key":"modal", "request":save}),
        json!({}),
    );
    let saved = app
        .post(path)
        .acting_as(&user)
        .json(submit)
        .await
        .assert_ok()
        .json();
    let redirect = saved["result"]["actionSuccess"]["redirectUrl"]
        .as_str()
        .unwrap();
    assert_eq!(url::Url::parse(redirect)?.path(), path);
    app.get(path)
        .acting_as(&member(2, 7))
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.title", "View Beacon")
        .equals("page.schemaLayout.columns.lg", 2)
        .equals("page.schema.0.schema.0.props.state", "Beacon");
    Ok(())
}

#[laravel::test]
async fn view_pages_keep_form_values_masked_when_polling_without_repeating_fill_hooks()
-> laravel::Result<()> {
    let page = ViewRecord::route("/{record}")
        .before_fill(|context| async move {
            assert_eq!(context.request().method(), "GET");
            Ok(())
        })
        .mutate_form_data_before_fill(|_, mut data| async move {
            data.insert("notes".to_owned(), "Masked".into());
            Ok(data)
        })
        .after_fill(|context| async move {
            assert_eq!(context.request().method(), "GET");
            assert_eq!(context.get("notes"), "Masked");
            Ok(())
        });
    let projects = projects()
        .form((
            TextInput::new(Project::notes),
            Text::new(|context: Context| async move {
                Ok(context.get_string("notes").unwrap_or_default())
            })
            .key("summary")
            .poll(Duration::from_secs(1)),
        ))
        .pages([("view", page)]);
    let app = table_app(Panel::new("studio").resources([projects]));
    app.scope(seed).await?;
    let path = "/studio/projects/1";
    let user = editor();
    let page = app
        .get(path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    page.equals("page.schema.0.props.state.notes", "Masked")
        .equals("page.schema.0.schema.1.props.content", "Masked");
    let state = page.prop("page.schema.0.props.state").unwrap();
    for state in [state.clone(), json!({"notes":"Forged"})] {
        app.post(path)
            .acting_as(&user)
            .json(common::call(
                "form.summary",
                "filament:refresh",
                json!({}),
                state,
            ))
            .await
            .assert_ok()
            .assert_json_path("result.props.content", "Masked");
    }
    Ok(())
}

#[laravel::test]
async fn view_pages_keep_an_entry_only_fallback_form_masked_on_poll() -> laravel::Result<()> {
    let page =
        ViewRecord::route("/{record}").mutate_form_data_before_fill(|_, mut data| async move {
            data.insert("notes".to_owned(), "Masked".into());
            Ok(data)
        });
    let projects = projects()
        .form([TextEntry::new(Project::notes)
            .key("summary")
            .poll(Duration::from_secs(1))])
        .pages([("view", page)]);
    let app = table_app(Panel::new("studio").resources([projects]));
    app.scope(seed).await?;
    let path = "/studio/projects/1";
    let user = editor();
    app.get(path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state", "Masked");
    app.post(path)
        .acting_as(&user)
        .json(common::call(
            "form.summary",
            "filament:refresh",
            json!({}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.props.state", "Masked");
    Ok(())
}

#[laravel::test]
async fn view_pages_limit_the_title_and_disabled_form_and_only_link_to_an_authorized_editor()
-> laravel::Result<()> {
    let page = ViewRecord::route("/{record}")
        .heading("Details")
        .footer([TextEntry::new(Project::name)])
        .before_fill(|context| async move {
            assert_eq!(context.subject::<Project>()?.unwrap().name, "Atlas");
            Ok(())
        })
        .mutate_form_data_before_fill(|_, mut data| async move {
            assert_eq!(
                data,
                json!({"notes":"Ready for review"})
                    .as_object()
                    .unwrap()
                    .clone()
            );
            data.insert("name".to_owned(), "Restored".into());
            data.insert(
                "notes".to_owned(),
                data["notes"].as_str().unwrap().to_uppercase().into(),
            );
            Ok(data)
        })
        .after_fill(|context| async move {
            assert_eq!(context.get("notes"), "READY FOR REVIEW");
            context.set("notes", "Filled");
            Ok(())
        });
    let projects = projects()
        .attributes([Attribute::new(Project::notes)])
        .authorize_edit_using(|user: &User, _: &Project| user.editor)
        .actions([&EditAction::new()])
        .pages([("view", page), ("edit", Page::route("/{record}/change"))]);
    let app = table_app(Panel::new("studio").resources([projects]));
    app.scope(async || {
        seed().await?;
        let path = "/studio/projects/1";
        let page = app
            .get(path)
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia();
        page.equals("page.title", "View Project")
            .equals("page.heading", "Details")
            .equals("page.schema.0.props.state.notes", "Filled")
            .equals("page.schema.0.schema.0.props.disabled", true);
        let props = page.prop("page").unwrap();
        assert!(!props.to_string().contains("Atlas"));
        assert!(!props.to_string().contains("Restored"));
        let edit = &props["headerActions"][0];
        assert!(edit.get("surfaces").is_none());
        assert_eq!(
            url::Url::parse(edit["props"]["url"].as_str().unwrap())?.path(),
            "/studio/projects/1/change"
        );
        app.get(path)
            .acting_as(&member(2, 7))
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.headerActions.0.hidden", true);
        app.post(path)
            .acting_as(&editor())
            .json(common::submit_to("form", json!({"name":"Forged"})))
            .await
            .assert_forbidden();
        assert_eq!(Project::find_or_fail(1).await?.name, "Atlas");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_view_reloads_its_subject_disables_the_entire_form_and_never_submits() {
    let view = ViewAction::new().modal(Modal::new().lazy(false));
    let projects = projects().actions([&view]);
    let button = view.for_subject(&projects).unwrap().subject(stale());
    let app = table_app(
        Panel::new("studio")
            .middleware(locale)
            .resources([projects])
            .pages([Page::new("details").content([button])]),
    );
    app.scope(async || {
        let fixture = seed().await?;
        let project = &fixture["project"];
        let user = editor();
        app.get(PAGE)
            .acting_as(&user)
            .header("x-locale", "ar")
            .await
            .assert_inertia()
            .equals("page.schema.0.props.label", "عرض");
        app.post(PAGE)
            .acting_as(&user)
            .header("x-locale", "ar")
            .json(open("view"))
            .await
            .assert_ok()
            .assert_json_path("result.heading", "عرض Atlas")
            .assert_json_path("result.schema.1.schema.0.props.label", "إغلاق");
        let page = app
            .get(PAGE)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        page.equals("page.schema.0.props.label", &fixture["label"]);
        page.equals("page.schema.0.props.color", "gray");
        let modal = page.prop("page.schema.0.surfaces.modal").unwrap();
        assert_eq!(modal["props"]["heading"], fixture["heading"]);
        assert!(modal.get("unsavedChangesAlert").is_none());
        assert_eq!(modal["action"], false);
        assert!(modal["applyForm"].is_null());
        assert!(modal.get("content").is_none());

        let body = app
            .post(PAGE)
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_ok()
            .json();
        let form = &body["result"]["schema"][0];
        assert_eq!(
            form["props"]["state"],
            json!({"name":project["name"],"notes":project["notes"]}),
            "{body}"
        );
        assert_eq!(form["schema"][0]["props"]["disabled"], true);
        assert_eq!(form["schema"][1]["schema"][0]["props"]["disabled"], true);
        assert!(!body.to_string().contains(project["cost"].as_str().unwrap()));
        let footer = body["result"]["schema"][1]["schema"].as_array().unwrap();
        assert_eq!(footer.len(), 1);
        assert_eq!(footer[0]["props"]["label"], fixture["close"]);

        let request = common::call("form", "submit", json!({}), json!({"name":"Forged"}));
        for method in ["applySurface", "surface", "readSurface"] {
            app.post(PAGE)
                .acting_as(&user)
                .json(common::call(
                    "view",
                    method,
                    json!({"surface":"modal","key":"modal","request": request}),
                    json!({}),
                ))
                .await
                .assert_forbidden();
        }
        let mut saved = Project::find_or_fail(1).await?;
        assert_eq!(saved.name, project["name"]);
        saved.update().name("Restricted").await?;
        let denied = u16::try_from(fixture["denied"].as_u64().unwrap())?;
        app.post(PAGE)
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_status(denied);
        saved.update().name("Moved").organization_id(8).await?;
        app.post(PAGE)
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_status(denied);
        saved.delete().await?;
        app.post(PAGE)
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_status(denied);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_mutated_view_keeps_related_reads_and_checks_select_options_on_the_native_record() {
    let view = ViewAction::new().mutate_record_data_using(|_, data| async move { Ok(data) });
    let projects = projects()
        .relationships([Project::owner])
        .form((
            TextEntry::new("owner.name"),
            Section::new(|context: Context| async move {
                Ok(context.subject::<Project>()?.unwrap().name.clone())
            })
            .schema([Select::new("owner_id")
                .relationship(Project::owner, Owner::name)
                .authorize_option_using(|context: Context, owner: Owner| async move {
                    assert_eq!(context.subject::<Project>()?.unwrap().owner_id, owner.id);
                    Ok(context.request().user::<User>().await?.unwrap().editor)
                })]),
        ))
        .actions([&view]);
    let button = projects.action("view").unwrap().subject(stale());
    let supplied = button
        .clone()
        .key("supplied")
        .fill_form([("name", "Only name")]);
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button, supplied])]),
    );
    app.scope(async || {
        seed().await?;
        create_owners().await?;
        db::table("view_owners")
            .insert(values! {id: 42_u64, name: "Oak"})
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    for user in [editor(), member(2, 7)] {
        let body = app
            .post(PAGE)
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_ok()
            .json();
        let form = &body["result"]["schema"][0];
        assert_eq!(form["schema"][0]["props"]["state"], "Oak", "{body}");
        assert_eq!(form["schema"][1]["props"]["heading"], "Atlas", "{body}");
        if user.editor {
            assert_eq!(form["props"]["state"]["owner_id"], "42", "{body}");
        } else {
            assert!(!form["props"]["state"].to_string().contains("42"), "{body}");
        }
    }
    let body = app
        .post(PAGE)
        .acting_as(&editor())
        .json(open("supplied"))
        .await
        .assert_ok()
        .json();
    let entry = &body["result"]["schema"][0]["schema"][0];
    assert_eq!(entry["type"], "text-entry", "{body}");
    assert!(entry["props"]["state"].is_null(), "{body}");
}

#[laravel::test]
async fn a_view_binds_only_permitted_relationship_records_to_layout_children() {
    let projects = projects()
        .relationships(|user: &User| user.editor.then_some(Project::details))
        .attributes([Attribute::new("details.summary")])
        .form([Section::new("Details")
            .relationship(Project::details)
            .relationship_persistence(ModelPersistence::<Details>::new().authorize_using(
                |_, operation| async move {
                    assert_eq!(operation, Operation::Read);
                    Ok(())
                },
            ))
            .schema((
                TextInput::new(Details::summary).label(|context: Context| async move {
                    let Some(details) = context.subject::<Details>()? else {
                        return Ok("Missing".to_owned());
                    };
                    assert_eq!(
                        details.project_id,
                        context.parent_subject::<Project>()?.unwrap().id
                    );
                    Ok(details.summary.clone())
                }),
                TextInput::new(Details::id),
                TextEntry::new("summary"),
                TextEntry::new("id"),
            ))])
        .actions([&ViewAction::new()]);
    let button = projects.action("view").unwrap().subject(stale());
    let entries = button
        .clone()
        .key("entries")
        .schema([Section::new("Details")
            .relationship(Project::details)
            .schema(|context: Context| async move {
                let details = context.subject::<Details>()?.unwrap();
                assert_eq!(details.summary, "Current");
                Ok([TextEntry::new("summary"), TextEntry::new("id")])
            })]);
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button, entries])]),
    );
    app.scope(async || {
        seed().await?;
        // A denied relationship must not even query the missing table.
        let body = prepare(&app, &member(2, 7), "view").await;
        let form = &body["result"]["schema"][0];
        assert_eq!(
            form["schema"][0]["schema"][0]["props"]["label"], "Missing",
            "{body}"
        );

        create_details().await?;
        for (visible, summary, label, state) in [
            (false, "Filtered", "Missing", ""),
            (true, "Current", "Current", "Current"),
        ] {
            db::table("view_details")
                .insert(values! {project_id: 1_u64, summary: summary, visible: visible})
                .await?;
            let body = prepare(&app, &editor(), "view").await;
            let form = &body["result"]["schema"][0];
            assert_eq!(
                form["schema"][0]["schema"][0]["props"]["label"], label,
                "{body}"
            );
            assert_eq!(
                form["props"]["state"],
                json!({"details.summary": state, "details.id": ""}),
                "{body}"
            );
            let children = &form["schema"][0]["schema"];
            assert_eq!(
                children[2]["props"]["state"],
                json!(visible.then_some(summary)),
                "{body}"
            );
            assert!(children[3]["props"]["state"].is_null(), "{body}");
            assert!(!body.to_string().contains("Filtered"), "{body}");
        }
        let body = prepare(&app, &editor(), "entries").await;
        let entries = &body["result"]["schema"][0]["schema"];
        assert_eq!(entries[0]["props"]["state"], "Current", "{body}");
        assert!(entries[1]["props"]["state"].is_null(), "{body}");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_view_displays_permitted_rows_and_linked_options_without_record_selectors() {
    let projects = projects()
        .relationships((Project::updates, Project::reviewers))
        .attributes([
            Attribute::new("updates.summary").readable(|user: &User| user.editor),
            Attribute::new("updates.project_id").readable(|user: &User| user.editor),
            Attribute::new("updates.id").readable(false),
            Attribute::new("reviewers.id").readable(|user: &User| user.editor),
        ])
        .form((
            Repeater::new("changes")
                .relationship(Project::updates)
                .relationship_persistence(ModelPersistence::<Details>::new().authorize_using(
                    |_, operation| async move {
                        assert_eq!(operation, Operation::Read);
                        Ok(())
                    },
                ))
                .schema([
                    TextInput::new(Details::summary).label(|context: Context| async move {
                        let details = context.subject::<Details>()?.unwrap();
                        Ok(format!("Update: {}", details.summary))
                    }),
                    TextInput::new(Details::project_id),
                    TextInput::new(Details::id),
                ]),
            Select::new("people")
                .relationship(Project::reviewers, Owner::name)
                .authorize_option_using(
                    |_, owner: Owner| async move { Ok(owner.name != "Denied") },
                ),
        ))
        .actions([&ViewAction::new()]);
    let button = projects.action("view").unwrap().subject(stale());
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button])]),
    );
    app.scope(async || {
        seed().await?;
        let body = prepare(&app, &member(2, 7), "view").await;
        assert_eq!(
            body["result"]["schema"][0]["props"]["state"],
            json!({"changes":[],"people":[]}),
            "{body}"
        );
        create_details().await?;
        for (id, summary, visible) in [
            (87121_u64, "First", true),
            (87122, "Filtered", false),
            (87123, "Second", true),
        ] {
            db::table("view_details")
                .insert(values! {id: id, project_id: 1_u64, summary: summary, visible: visible})
                .await?;
        }
        create_owners().await?;
        db::default_connection()?
            .schema()
            .create("view_owner_project", |table| {
                table.big_integer("project_id");
                table.big_integer("owner_id");
            })
            .await?;
        for (id, name) in [(42_u64, "Oak"), (43, "Denied"), (44, "Unlinked")] {
            db::table("view_owners")
                .insert(values! {id: id, name: name})
                .await?;
            if id != 44 {
                db::table("view_owner_project")
                    .insert(values! {project_id: 1_u64, owner_id: id})
                    .await?;
            }
        }
        let body = prepare(&app, &editor(), "view").await;
        let state = &body["result"]["schema"][0]["props"]["state"];
        assert_eq!(state["changes"], json!(["0", "1"]), "{body}");
        assert_eq!(state["changes.0.summary"], "First", "{body}");
        assert_eq!(state["changes.1.summary"], "Second", "{body}");
        assert_eq!(state["changes.0.project_id"], "", "{body}");
        assert_eq!(state["changes.0.id"], "", "{body}");
        assert!(!state.to_string().contains("_record"), "{body}");
        assert_eq!(state["people"], json!(["42"]), "{body}");
        assert!(body.to_string().contains("Update: Second"), "{body}");
        for secret in ["87121", "87123", "Filtered", "Denied", "Unlinked"] {
            assert!(!body.to_string().contains(secret), "{body}");
        }
        let forged = common::call("form", "submit", json!({}), json!({
            "changes":["0"], "changes.0._record":87121, "changes.0.summary":"Forged", "people":["44"]
        }));
        app.post(PAGE).acting_as(&editor()).json(common::call(
            "view", "surface", json!({"surface":"modal","key":"modal","request":forged}), json!({}),
        )).await.assert_status(422);
        assert_eq!(Details::find_or_fail(87121).await?.summary, "First");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn the_infolist_displays_mutated_values_without_adding_an_unrelated_action_named_edit() {
    let view = ViewAction::new()
        .schema([TextInput::new("unused")])
        .without_schema()
        .mutate_record_data_using(|context, mut data| async move {
            assert_eq!(context.subject::<Project>()?.unwrap().name, "Atlas");
            assert!(!data.contains_key("organization_id"));
            data.insert(
                "summary".to_owned(),
                format!("Project: {}", data["name"].as_str().unwrap()).into(),
            );
            data.insert("organization_id".to_owned(), "Restored".into());
            data.insert("owner.name".to_owned(), "Restored".into());
            data.insert("owner".to_owned(), json!({"name":"Restored"}));
            data.insert("tags".to_owned(), json!(["Operations", "Support"]));
            data.insert("meta".to_owned(), json!({"Status": "Ready"}));
            data.insert("name".to_owned(), "Changed".into());
            data.insert(
                "notes".to_owned(),
                data["notes"].as_str().unwrap().to_uppercase().into(),
            );
            Ok(data)
        });
    let edit = Action::new("edit").url("/editor/1");
    let projects = projects()
        .infolist((
            TextEntry::new("notes").label(|context: Context| async move {
                Ok(context.subject::<Project>()?.unwrap().name.clone())
            }),
            TextEntry::new("summary"),
            Action::new("history").url(|context: Context| async move {
                Ok(format!(
                    "/history/{}",
                    context.subject::<Project>()?.unwrap().id
                ))
            }),
            TextEntry::new("tags"),
            KeyValueEntry::new("meta"),
            TextEntry::new("organization_id"),
            TextEntry::new("owner.name"),
            TextEntry::from_attribute(ProjectAttribute::Cost),
        ))
        .actions([&view, &edit]);
    let button = projects.action("view").unwrap();
    let route = Page::route("/{record}").content([button]);
    let app = table_app(Panel::new("studio").resources([projects.pages([("details", route)])]));
    let fixture = app.scope(async || seed().await).await.unwrap();
    for user in [editor(), member(2, 7)] {
        let body = app
            .post("/studio/projects/1")
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_ok()
            .json();
        let schema = &body["result"]["schema"];
        assert_eq!(schema[0]["type"], "text-entry", "{body}");
        assert_eq!(schema[0]["props"]["label"], "Atlas", "{body}");
        assert_eq!(
            schema[0]["props"]["state"],
            fixture["project"]["notes"].as_str().unwrap().to_uppercase()
        );
        assert_eq!(schema[1]["props"]["state"], "Project: Atlas", "{body}");
        assert_eq!(schema[2]["props"]["url"], "/history/1", "{body}");
        assert_ne!(schema[2]["props"]["disabled"], true, "{body}");
        assert!(!body.to_string().contains("Restored"));
        assert!(!body.to_string().contains(r#""type":"form""#));
        assert!(
            !body
                .to_string()
                .contains(fixture["project"]["cost"].as_str().unwrap())
        );
        assert_eq!(schema[3]["props"]["items"][1]["text"], "Support", "{body}");
        assert_eq!(
            schema[4]["props"]["rows"],
            json!([{"key":"Status","value":"Ready"}]),
            "{body}"
        );
        assert!(!body.to_string().contains("/editor/"));
    }
    app.post("/studio/projects/1")
        .acting_as(&member(3, 8))
        .json(open("view"))
        .await
        .assert_not_found();
}

#[laravel::test]
async fn a_nested_callback_schema_disables_fields_but_not_an_entry_only_infolist() {
    let schema = Schema::new([
        Section::new("Outer").schema([Section::new("Inner").schema(
            |context: Context| async move {
                assert_eq!(context.subject::<Project>()?.unwrap().name, "Atlas");
                Ok(if context.request().user::<User>().await?.unwrap().editor {
                    Schema::new([TextInput::new(Project::name)])
                } else {
                    Schema::new([TextEntry::new("name")])
                })
            },
        )]),
        Section::new("Hidden")
            .hidden(true)
            .schema(|_: Context| async {
                Err::<Schema, _>(laravel::Error::msg("unexpected hidden schema"))
            }),
        Section::new("Local").schema(
            Schema::new([Text::new(|context: Context| async move {
                Ok(context.subject::<String>()?.unwrap().as_ref().clone())
            })])
            .subject(Subject::of::<String>().resolve_using(|_| async { Ok("Nested".to_owned()) })),
        ),
    ])
    .subject(stale());
    let view = ViewAction::new().schema(schema);
    let projects = projects().actions([&view]);
    let button = projects.action("view").unwrap().subject(stale());
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button])]),
    );
    app.scope(async || seed().await).await.unwrap();
    for user in [editor(), member(2, 7)] {
        let body = app
            .post(PAGE)
            .acting_as(&user)
            .json(open("view"))
            .await
            .assert_ok()
            .json();
        let first = &body["result"]["schema"][0];
        if user.editor {
            assert_eq!(first["type"], "form", "{body}");
            assert_eq!(first["props"]["state"]["name"], "Atlas", "{body}");
            assert_eq!(
                first["schema"][2]["schema"][0]["props"]["content"], "Nested",
                "{body}"
            );
            assert_eq!(
                first["schema"][0]["schema"][0]["schema"][0]["props"]["disabled"], true,
                "{body}"
            );
        } else {
            let entry = &first["schema"][0]["schema"][0];
            assert_eq!(entry["type"], "text-entry", "{body}");
            assert_eq!(entry["props"]["state"], "Atlas", "{body}");
        }
    }
}

#[laravel::test]
async fn an_entry_override_renders_supplied_values_without_a_form() {
    let view = ViewAction::new()
        .schema(|_: Context| async { Ok([TextEntry::new("summary"), TextEntry::new("notes")]) })
        .fill_form([("summary", "Draft")]);
    let projects = projects().actions([&view]);
    let button = projects.action("view").unwrap().subject(stale());
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button])]),
    );
    app.scope(async || seed().await).await.unwrap();
    let body = app
        .post(PAGE)
        .acting_as(&editor())
        .json(open("view"))
        .await
        .assert_ok()
        .json();
    let schema = &body["result"]["schema"];
    assert_eq!(schema[0]["type"], "text-entry", "{body}");
    assert_eq!(schema[0]["props"]["state"], "Draft", "{body}");
    assert!(schema[1]["props"]["state"].is_null(), "{body}");
}

#[laravel::test]
async fn a_custom_view_schema_cannot_exceed_the_readable_attributes_or_restore_denied_data() {
    let view = ViewAction::new()
        .key("preview")
        .schema(|context: Context| async move {
            assert_eq!(context.subject::<Project>()?.unwrap().name, "Atlas");
            Ok(vec![
                TextInput::new("name"),
                TextInput::new("description").attribute(Project::notes),
                TextInput::new("cost"),
                TextInput::new("id"),
                TextInput::new("summary"),
            ])
        })
        .mutate_record_data_using(|_, mut data| async move {
            assert_eq!(data.len(), 1);
            assert_eq!(data["notes"], "Ready for review");
            for name in ["name", "cost", "id", "notes", "summary"] {
                data.insert(name.to_owned(), "Modified".into());
            }
            Ok(data)
        });
    let projects = projects()
        .attributes([
            Attribute::new(Project::notes).into(),
            Attribute::new(Project::name).readable(false).into(),
            Attribute::from_attribute(ProjectAttribute::Cost).into(),
            AttributeGroup::new("identity")
                .readable(false)
                .attributes([Attribute::new(Project::id)]),
        ])
        .infolist([TextEntry::new("name")])
        .actions([&view]);
    let changed = view.clone().without_mutate_record_data_using();
    assert!(changed.for_subject(&projects).is_err());
    let button = projects.action("preview").unwrap().subject(stale());
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button])]),
    );
    app.scope(async || seed().await).await.unwrap();
    app.get(PAGE)
        .acting_as(&editor())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.surfaces.modal.props.heading", "View Project");
    let body = app
        .post(PAGE)
        .acting_as(&editor())
        .json(open("preview"))
        .await
        .assert_ok()
        .json();
    let state = &body["result"]["schema"][0]["props"]["state"];
    assert_eq!(state["description"], "Modified", "{body}");
    for name in ["name", "cost", "id", "summary"] {
        assert_eq!(state[name], "", "{body}");
    }
}

#[laravel::test]
async fn a_fill_replaces_the_mutation_until_removed_and_cannot_restore_hidden_data() {
    let view = ViewAction::new()
        .mutate_record_data_using(|_, mut data| async move {
            data.insert("notes".to_owned(), "Mutated".into());
            Ok(data)
        })
        .fill_form(|context: Context| async move {
            assert_eq!(context.subject::<Project>()?.unwrap().name, "Atlas");
            Ok(json!({"name":"Excluded", "notes":"Supplied"}))
        });
    let original = view
        .clone()
        .key("original")
        .without_fill_form()
        .without_mutate_record_data_using();
    let projects = projects()
        .attributes([Attribute::new(Project::notes)])
        .infolist([TextEntry::new("notes")])
        .without_infolist()
        .actions([&view, &original]);
    let button = projects.action("view").unwrap().subject(stale());
    let page = Page::new("details").content([
        button.clone(),
        button.clone().key("fixed").fill_form([("notes", "Fixed")]),
        button.key("mutated").without_fill_form(),
        projects.action("original").unwrap().subject(stale()),
    ]);
    let app = table_app(Panel::new("studio").resources([projects]).pages([page]));
    app.scope(async || seed().await).await.unwrap();
    for (key, notes) in [
        ("view", "Supplied"),
        ("fixed", "Fixed"),
        ("mutated", "Mutated"),
        ("original", "Ready for review"),
    ] {
        let body = app
            .post(PAGE)
            .acting_as(&editor())
            .json(open(key))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            body["result"]["schema"][0]["props"]["state"],
            json!({"name":"", "notes":notes}),
            "{body}"
        );
    }
}

#[laravel::test]
async fn only_an_authorized_registered_edit_opens_from_view_with_a_fresh_heading() {
    let projects = projects()
        .authorize_edit_using(|user: &User, project: &Project| {
            user.editor && project.name != "Locked"
        })
        .form([TextInput::new(Project::name)])
        .infolist([TextEntry::new("name")])
        .actions([&ViewAction::new(), &EditAction::new()]);
    let button = projects
        .action("view")
        .unwrap()
        .key("preview")
        .subject(stale());
    let app = table_app(
        Panel::new("studio")
            .resources([projects])
            .pages([Page::new("details").content([button])]),
    );
    app.scope(async || {
        seed().await?;
        let user = editor();
        let body = app
            .post(PAGE)
            .acting_as(&user)
            .json(open("preview"))
            .await
            .assert_ok()
            .json();
        assert_eq!(body["result"]["heading"], "View Atlas", "{body}");
        let edit = body["result"]["schema"][1]["schema"]
            .as_array()
            .unwrap()
            .iter()
            .find(|action| action["key"] == "footer.edit")
            .unwrap();
        assert_eq!(edit["props"]["cancelParentActions"], "preview", "{body}");
        assert!(edit["props"].get("cancelParentActionsOnClose").is_none());
        let nested = common::call(
            "preview",
            "readSurface",
            json!({
                "surface": "modal", "key": "modal", "request": open("footer.edit")
            }),
            json!({}),
        );
        let mut project = Project::find_or_fail(1).await?;
        project.update().name("Beacon").await?;
        let body = app
            .post(PAGE)
            .acting_as(&user)
            .json(nested.clone())
            .await
            .assert_ok()
            .json();
        let prepared = &body["result"]["result"];
        assert_eq!(prepared["heading"], "Edit Beacon", "{body}");
        assert_eq!(
            prepared["schema"][0]["props"]["state"]["name"], "Beacon",
            "{body}"
        );
        let body = app
            .post(PAGE)
            .acting_as(&user)
            .json(open("preview"))
            .await
            .assert_ok()
            .json();
        assert_eq!(body["result"]["heading"], "View Beacon", "{body}");
        for user in [member(2, 7), editor()] {
            if user.editor {
                project.update().name("Locked").await?;
            }
            let body = app
                .post(PAGE)
                .acting_as(&user)
                .json(open("preview"))
                .await
                .assert_ok()
                .json();
            let footer = body["result"]["schema"][1]["schema"].as_array().unwrap();
            let edit = footer
                .iter()
                .find(|action| action["key"] == "footer.edit")
                .unwrap();
            assert_eq!(edit["hidden"], true, "{body}");
            assert!(edit.get("surfaces").is_none(), "{body}");
            app.post(PAGE)
                .acting_as(&user)
                .json(nested.clone())
                .await
                .assert_not_found();
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn view_placements_reject_operations_and_modal_submit_handlers() {
    let projects = projects().actions([&ViewAction::new()]);
    let view = projects.action("view").unwrap();
    for button in [
        view.clone().schema([Section::new("Embedded")
            .schema([Form::new("writable").schema([TextInput::new("name")])])]),
        view.clone()
            .action(Method::write(|_, _: Value| async { Ok(()) })),
        view.modal(Modal::new().apply_using("form", |_, _: Value| async { Ok(()) })),
    ] {
        let app =
            common::app([Panel::new("studio").pages([Page::new("details").content([button])])]);
        let error = app.boot().await.expect_err("invalid view placement");
        assert!(error.to_string().contains("view action"), "{error}");
    }
}
