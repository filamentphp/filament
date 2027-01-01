//! Related lists on verified record pages.
#![cfg(feature = "database")]

use crate::common;
#[path = "relation_managers/regressions.rs"]
mod regressions;

use std::sync::atomic::{AtomicBool, Ordering};

use filament::actions::{Action, ActionFailed, EditAction};
use filament::forms::{Select, TextInput};
use filament::infolists::TextEntry;
use filament::resources::filters::TextFilter;
use filament::resources::pages::{ContentTabPosition, ManageRelatedRecords, ViewRecord};
use filament::resources::relation_managers::{RelationGroup, RelationManager};
use filament::resources::{RecordList, Resource};
use filament::schemas::{Method, Tab};
use filament::tables::summarizers::{Count, Summarizer};
use filament::tables::{PaginationMode, Table, TextColumn};
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::auth::{self, Access};
use laravel::db::{self, Builder, col, values};
use laravel::hash::PasswordHash;
use laravel::model::{
    BelongsToMany, HasMany, HasOne, MorphKey, MorphToMany, Users, join_row, model, morph,
};
use laravel::testing::prelude::*;
use laravel::validation::Rule;
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/relation_managers");

const PAGE: &str = "/admin/projects/1";
const RELATED: &str = "/admin/projects/1/tasks";

#[model]
#[derive(Default, auth::Authenticatable)]
struct Editor {
    id: u64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

#[model]
struct Project {
    id: u64,
    name: String,
    #[has_many]
    tasks: HasMany<Task>,
    #[belongs_to_many]
    links: BelongsToMany<Task, Assignment>,
}

#[join_row(table = "links")]
struct Assignment {
    id: u64,
    role: Option<String>,
}

#[model]
struct Task {
    id: u64,
    project_id: u64,
    name: String,
    #[default]
    approved: bool,
    #[has_one(local_key = "project_id", foreign_key = "id")]
    project: HasOne<Project>,
}

fn fixture() -> Value {
    serde_json::from_str(include_str!("../../../conformance/relation-managers.json")).unwrap()
}

async fn seed() -> laravel::Result<()> {
    let case = fixture();
    for project in case["projects"].as_array().unwrap() {
        db::table("projects")
            .insert(values! {
                id: project["id"].as_u64().unwrap(), name: project["name"].as_str().unwrap()
            })
            .await?;
    }
    for task in case["tasks"].as_array().unwrap() {
        db::table("tasks")
            .insert(values! {
                id: task["id"].as_u64().unwrap(), project_id: task["project_id"].as_u64().unwrap(),
                name: task["name"].as_str().unwrap()
            })
            .await?;
    }
    for link in case["links"].as_array().unwrap() {
        db::table("links")
            .insert(values! {
                id: link["id"].as_u64().unwrap(), project_id: link["project_id"].as_u64().unwrap(),
                task_id: link["task_id"].as_u64().unwrap()
            })
            .await?;
    }
    Ok(())
}

fn editor() -> Editor {
    Editor {
        id: 1,
        ..Editor::default()
    }
}

fn app(projects: Resource<Project, Editor>, tasks: Resource<Task, Editor>) -> Application {
    panel_app(Panel::new("admin").resources([projects]).resources([tasks]))
}

fn panel_app(panel: Panel) -> Application {
    common::configure([panel.middleware(common::request_locale)])
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_migrations(migrations())
        .create()
}

fn tasks() -> Resource<Task, Editor> {
    Resource::new(Task::query)
        .authorize_record_using(|_: &Editor, task: &Task| task.name != "Private")
        .modify_query_using(|_, query| query.filter(Task::name.ne("Excluded")))
        .table(|table| {
            table
                .columns([TextColumn::new(Task::name).sortable(true)])
                .filters([TextFilter::new(Task::name)])
                .persist_filters_in_session(true)
                .record_actions([
                    Action::new("change").action(Method::write(|_, _: Value| async { Ok(()) })),
                    Action::new("inspect").action(Method::new(
                        |context: Context, _: Value| async move {
                            Ok(context.subject::<Task>()?.unwrap().name.clone())
                        },
                    )),
                ])
        })
}

fn projects() -> Resource<Project, Editor> {
    Resource::new(Project::query)
        .record_title_attribute(Project::name)
        .infolist([TextEntry::new(Project::name)])
}

fn row_action(table: &str, key: &str, action: &str) -> Value {
    json!({
        "component": common::record_action_component(table, key, action),
        "method": "action", "table": {"component": table, "key": key}, "arguments": {}
    })
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each policy on each page"
)]
async fn lazy_managers_recheck_both_policies_and_only_offer_reads_on_view() -> laravel::Result<()> {
    static OWNER: AtomicBool = AtomicBool::new(true);
    static CHILD: AtomicBool = AtomicBool::new(true);

    let case = fixture();
    let tasks = tasks().authorize_resource_using(|_: &Editor| CHILD.load(Ordering::SeqCst));
    let manager = RelationManager::new(Project::tasks)
        .related_resource(&tasks)
        .table(|table| table.filter(Task::name.eq("Review") | Task::name.eq("Release")));
    let projects = projects()
        .authorize_record_using(|_: &Editor, _: &Project| OWNER.load(Ordering::SeqCst))
        .relations([
            (
                "work",
                RelationGroup::new("Work", [manager])
                    .tab(|tab| tab.icon("heroicon-o-briefcase"))
                    .tab(|tab| tab.badge("New").lazy_loaded_badge(true)),
            ),
            (
                "empty",
                RelationGroup::new(
                    "Empty",
                    [RelationManager::new(Project::links).visible(false)],
                ),
            ),
            (
                "7",
                RelationManager::new(Project::links)
                    .related_resource(&tasks)
                    .title("Links")
                    .tab(|tab| tab.badge("Linked").lazy_loaded_badge(true))
                    .into(),
            ),
        ])
        .pages([
            (
                "view",
                ViewRecord::route("/{record}")
                    .combined_relation_manager_tabs_with_content(true)
                    .relation_manager_tabs_in_query_string("tab", true),
            ),
            (
                "tasks",
                ManageRelatedRecords::route("/{record}/tasks")
                    .relationship(Project::tasks)
                    .related_resource(&tasks)
                    .into(),
            ),
        ]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    for (locale, label) in [("en", "viewTab"), ("ar", "arabicViewTab")] {
        let response = app
            .get(PAGE)
            .acting_as(&editor())
            .header("X-Locale", locale)
            .header("X-Inertia", "true")
            .await;
        let page = response.assert_ok().assert_dont_see("Review").json();
        let bar = &page["props"]["page"]["schema"][0];
        assert_eq!(bar["props"]["tabQueryStringKey"], "tab");
        assert_eq!(bar["props"]["tabQueryStringHistory"], true);
        let tabs = &bar["schema"];
        assert_eq!(tabs.as_array().unwrap().len(), 3);
        assert_eq!(tabs[0]["props"]["label"], case[label]);
        assert!(tabs[1]["props"].get("icon").is_none());
        assert_eq!(tabs[2]["props"]["label"], "Links");
        for index in [1, 2] {
            assert_eq!(tabs[index]["props"]["lazyLoadedBadge"], true);
            assert!(tabs[index]["props"].get("badge").is_none());
        }
    }
    let badge = |key| {
        app.post(PAGE).acting_as(&editor()).json(common::call(
            &format!("relationManagerTabs.{key}"),
            "getBadge",
            json!({}),
            json!({}),
        ))
    };
    for (key, value) in [("work", "New"), ("7", "Linked")] {
        badge(key)
            .await
            .assert_ok()
            .assert_json_path("result.props.badge", value);
    }
    let key = "relationManagerTabs.work.relation-work-0";
    let request = common::call(key, "filament:load", json!({}), json!({}));
    let load = || app.post(PAGE).acting_as(&editor()).json(request.clone());
    load()
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.total", 1)
        .assert_see("Review")
        .assert_see("inspect")
        .assert_dont_see("change")
        .assert_dont_see("Release");
    let action = |id, name| {
        app.post(PAGE)
            .acting_as(&editor())
            .json(row_action(&format!("{key}.tasks"), id, name))
    };
    action("11", "inspect")
        .await
        .assert_ok()
        .assert_see("Review");
    action("11", "change").await.assert_not_found();
    for id in ["12", "13", "14", "15"] {
        action(id, "inspect").await.assert_not_found();
    }
    CHILD.store(false, Ordering::SeqCst);
    load().await.assert_not_found();
    badge("work").await.assert_not_found();
    app.get(RELATED)
        .acting_as(&editor())
        .await
        .assert_forbidden();
    CHILD.store(true, Ordering::SeqCst);
    OWNER.store(false, Ordering::SeqCst);
    badge("7").await.assert_not_found();
    load()
        .await
        .assert_status(u16::try_from(case["denied"].as_u64().unwrap()).unwrap());
    app.get(RELATED)
        .acting_as(&editor())
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each owner's filters on each page"
)]
async fn filters_are_private_to_each_owner_and_related_pages_use_the_same_scope()
-> laravel::Result<()> {
    let case = fixture();
    let tasks = tasks()
        .infolist([TextEntry::new(Task::name)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let projects = projects()
        .relations([(
            "tasks",
            RelationManager::new(Project::tasks)
                .related_resource(&tasks)
                .lazy_loaded(false),
        )])
        .pages([
            ("view", ViewRecord::route("/{record}")),
            (
                "tasks",
                ManageRelatedRecords::route("/{record}/tasks")
                    .relationship(Project::tasks)
                    .related_resource(&tasks)
                    .into(),
            ),
        ]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let session = app
        .post(PAGE)
        .acting_as(&editor())
        .json(common::call(
            "relation-tasks.tasks",
            "getRecords",
            json!({"filters":{"name":"Review"}}),
            json!({}),
        ))
        .await;
    session.assert_ok().assert_json_path("result.total", 1);
    let visit = |url| {
        app.get(url)
            .acting_as(&editor())
            .with_cookies_from(&session)
            .header("X-Inertia", "true")
    };
    visit("/admin/projects/2")
        .await
        .assert_ok()
        .assert_see("Release")
        .assert_dont_see("Review");
    visit(PAGE)
        .await
        .assert_ok()
        .assert_see("Review")
        .assert_json_path("props.page.schema.1.schema.0.props.total", 1);
    let reset = app
        .post(PAGE)
        .acting_as(&editor())
        .with_cookies_from(&session)
        .json(common::call(
            "relation-tasks.tasks",
            "getRecords",
            json!({"page":1}),
            json!({}),
        ))
        .await;
    reset.assert_ok().assert_json_path("result.total", 3);
    app.get(PAGE)
        .acting_as(&editor())
        .with_cookies_from(&reset)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.1.schema.0.props.total", 3);
    for (locale, title) in [("en", "pageTitle"), ("ar", "arabicPageTitle")] {
        let page = visit(RELATED)
            .header("X-Locale", locale)
            .await
            .assert_ok()
            .assert_see("change")
            .json();
        let page = &page["props"]["page"];
        assert_eq!(page["title"], case[title]);
        let table = &page["schema"][0]["props"];
        assert_eq!(table["total"], 3);
        assert_eq!(json!(keys(table)), case["visibleKeys"]);
        assert_eq!(table["hasRecordUrl"], false);
        assert_eq!(table["records"][0]["hasRecordUrl"], true);
        let denied = &table["records"][2];
        assert_eq!(denied["cells"][0]["props"]["state"], "Private");
        assert!(denied.get("recordActions").is_none());
        assert!(denied.get("hasRecordUrl").is_none());
    }
    let post = |body| app.post(RELATED).acting_as(&editor()).json(body);
    let open = |key| {
        post(common::call(
            "tasks",
            "openRecord",
            json!({"key":key}),
            json!({}),
        ))
    };
    let url = open("11").await.assert_ok().json();
    assert_eq!(
        url::Url::parse(url["result"].as_str().unwrap())?.path(),
        "/admin/tasks/11"
    );
    open("14").await.assert_not_found();
    for action in ["inspect", "change"] {
        post(row_action("tasks", "11", action)).await.assert_ok();
        post(row_action("tasks", "14", action))
            .await
            .assert_not_found();
    }
    Ok(())
}

fn keys(table: &Value) -> Vec<String> {
    table["records"]
        .as_array()
        .unwrap()
        .iter()
        .map(|row| row["key"].as_str().unwrap().to_owned())
        .collect()
}

#[laravel::test]
async fn page_managers_can_use_the_owner_and_filter_children_without_a_resource()
-> laravel::Result<()> {
    let manager = RelationManager::<Editor>::new(Project::tasks)
        .visible(|context: Context| async move {
            Ok(context.owner_record::<Project>()?.name == "Atlas")
        })
        .read_only(false)
        .lazy_loaded(false)
        .table(|table| {
            table
                .filter(Task::name.eq("Review"))
                .columns([TextColumn::new(Task::name)])
                .record_actions([Action::new("change").action(Method::write(
                    |context: Context, _: Value| async move {
                        Ok(format!(
                            "{}: {}",
                            context.owner_record::<Project>()?.name,
                            context.subject::<Task>()?.unwrap().name
                        ))
                    },
                ))])
        });
    let projects = projects().pages([(
        "view",
        ViewRecord::route("/{record}")
            .relation_managers([("7", manager)])
            .combined_relation_manager_tabs_with_content(true)
            .content_tab_position(ContentTabPosition::After)
            .content_tab(Tab::new("Details"))
            .tab_components(|_, mut tabs| {
                tabs.insert(1, ("help".to_owned(), Tab::new("Help")));
                tabs
            }),
    )]);
    let app = panel_app(Panel::new("admin").resources([projects]));
    app.scope(seed).await?;
    let response = app
        .get(PAGE)
        .acting_as(&editor())
        .header("X-Inertia", "true")
        .await;
    let page = response
        .assert_ok()
        .assert_see("change")
        .assert_dont_see("Private")
        .json();
    let tabs = &page["props"]["page"]["schema"][0]["schema"];
    assert_eq!(tabs[0]["props"]["label"], "Tasks");
    assert_eq!(tabs[1]["props"]["label"], "Help");
    assert_eq!(tabs[2]["props"]["label"], "Details");
    assert_eq!(tabs[0]["schema"][0]["schema"][0]["props"]["total"], 1);
    let table = "relationManagerTabs.7.relation-7.table";
    app.post(PAGE)
        .acting_as(&editor())
        .json(row_action(table, "11", "change"))
        .await
        .assert_ok()
        .assert_see("Atlas: Review");
    app.post(PAGE)
        .acting_as(&editor())
        .json(row_action(table, "14", "change"))
        .await
        .assert_not_found();
    app.get("/admin/projects/2")
        .acting_as(&editor())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.schema.0.props.label", "Details")
        .assert_json_path("props.page.schema.0.schema.1.props.label", "Help")
        .assert_dont_see("relation-7");
    Ok(())
}

#[laravel::test]
async fn combined_tabs_can_add_custom_content_without_configured_managers() -> laravel::Result<()> {
    let page = ViewRecord::route("/{record}")
        .combined_relation_manager_tabs_with_content(true)
        .content_tab(Tab::new("Overview"))
        .tab_components(|_, mut tabs| {
            tabs.push((
                "preferences".to_owned(),
                Tab::new("Preferences").schema([TextEntry::new(Project::id)]),
            ));
            tabs
        });
    let app = app(projects().pages([("view", page)]), tasks());
    app.scope(seed).await?;
    app.get(PAGE)
        .acting_as(&editor())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.schema.0.props.label", "Overview")
        .assert_json_path("props.page.schema.0.schema.1.props.label", "Preferences")
        .assert_see("Atlas");
    Ok(())
}

#[laravel::test]
async fn replacing_a_page_relationship_preserves_the_resource_and_owner_customization()
-> laravel::Result<()> {
    let tasks = tasks().plural_model_label("Jobs");
    let page = ManageRelatedRecords::route("/{record}/tasks")
        .table(|table| table.filter(Task::name.ne("Review")))
        .related_resource(&tasks)
        .relationship(Project::links)
        .table_using(|context, table| {
            let project = context.owner_record::<Project>()?;
            Ok(table.heading(format!("Work for {}", project.name)))
        })
        .relationship(Project::tasks);
    let app = app(projects().pages([("tasks", page.into())]), tasks);
    app.scope(seed).await?;
    let visit = |url| {
        app.get(url)
            .acting_as(&editor())
            .header("X-Inertia", "true")
    };
    visit(RELATED)
        .await
        .assert_ok()
        .assert_json_path("props.page.title", "Manage Atlas Jobs")
        .assert_json_path("props.page.schema.0.props.heading", "Work for Atlas")
        .assert_json_path("props.page.schema.0.props.total", 3)
        .assert_see("Review")
        .assert_see("Private")
        .assert_dont_see("Excluded");
    visit("/admin/projects/2/tasks")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.0.props.heading", "Work for Orion")
        .assert_see("Release")
        .assert_dont_see("Review");
    Ok(())
}

fn task_columns(table: Table<Editor>) -> Table<Editor> {
    table.columns([TextColumn::new(Task::name)])
}

#[laravel::test]
async fn removing_the_related_resource_restores_the_standalone_scope_and_label()
-> laravel::Result<()> {
    let tasks = tasks()
        .plural_model_label("Jobs")
        .authorize_resource_using(|_: &Editor| false);
    let manager = RelationManager::new(Project::tasks)
        .related_resource(&tasks)
        .table_using(|_, table| Ok(table.heading("Replaced")))
        .table(task_columns)
        .without_related_resource()
        .lazy_loaded(false);
    let page = ManageRelatedRecords::route("/{record}/tasks")
        .table(task_columns)
        .related_resource(&tasks)
        .without_related_resource()
        .relationship(Project::tasks);
    let projects = projects().relations([("tasks", manager)]).pages([
        ("view", ViewRecord::route("/{record}")),
        ("tasks", page.into()),
    ]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    for (url, path) in [(PAGE, "1.schema.0"), (RELATED, "0")] {
        app.get(url)
            .acting_as(&editor())
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .assert_json_path(&format!("props.page.schema.{path}.props.heading"), "Tasks")
            .assert_json_path(&format!("props.page.schema.{path}.props.total"), 4)
            .assert_see("Private")
            .assert_see("Excluded");
    }
    Ok(())
}

#[laravel::test]
async fn view_pages_can_restore_inherited_managers_and_the_owner_specific_read_only_default()
-> laravel::Result<()> {
    let tasks = tasks();
    let manager = RelationManager::new(Project::tasks)
        .related_resource(&tasks)
        .read_only(false)
        .without_read_only()
        .lazy_loaded(false)
        .title("Work")
        .table_using(|context, table| {
            let project = context.owner_record::<Project>()?;
            Ok(table.heading(format!("Work for {}", project.name)))
        });
    let projects = projects().relations([("tasks", manager)]).pages([
        (
            "view",
            ViewRecord::route("/{record}")
                .relation_managers([("links", RelationManager::<Editor>::new(Project::links))])
                .without_relation_managers(),
        ),
        (
            "summary",
            ViewRecord::route("/{record}/summary")
                .relation_managers(Vec::<(&str, RelationManager<Editor>)>::new()),
        ),
    ]);
    let panel = Panel::new("admin")
        .read_only_relation_managers_on_resource_view_pages_by_default(
            |context: Context| async move {
                Ok(context.owner_record::<Project>()?.name == "Atlas")
            },
        )
        .resources([projects])
        .resources([tasks]);
    let app = panel_app(panel);
    app.scope(seed).await?;
    let visit = |url| {
        app.get(url)
            .acting_as(&editor())
            .header("X-Inertia", "true")
    };
    visit(PAGE)
        .await
        .assert_ok()
        .assert_json_path(
            "props.page.schema.1.schema.0.props.heading",
            "Work for Atlas",
        )
        .assert_dont_see("relationManagerTabs");
    visit("/admin/projects/2")
        .await
        .assert_ok()
        .assert_json_path(
            "props.page.schema.1.schema.0.props.heading",
            "Work for Orion",
        );
    let change = |url, key| {
        app.post(url)
            .acting_as(&editor())
            .json(row_action("relation-tasks.tasks", key, "change"))
    };
    change(PAGE, "11").await.assert_not_found();
    change("/admin/projects/2", "12").await.assert_ok();
    visit("/admin/projects/1/summary")
        .await
        .assert_ok()
        .assert_see("Atlas")
        .assert_dont_see("relation-tasks")
        .assert_dont_see("Review");
    Ok(())
}

#[laravel::test]
async fn view_pages_leave_out_writing_cell_actions_without_shifting_the_others()
-> laravel::Result<()> {
    let tasks = tasks();
    let manager = RelationManager::new(Project::tasks)
        .related_resource(&tasks)
        .lazy_loaded(false)
        .table(|table| {
            table.columns([
                TextColumn::new(Task::name).action(
                    Action::new("rename").action(Method::write(|_, _: Value| async { Ok(()) })),
                ),
                TextColumn::new("summary")
                    .state("Summary")
                    .action(Action::new("peek").action(Method::new(
                        |context: Context, _: Value| async move {
                            Ok(format!("Peek {}", context.subject::<Task>()?.unwrap().name))
                        },
                    ))),
            ])
        });
    let projects = projects()
        .relations([("tasks", manager)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let table = "relation-tasks.tasks";
    let records = app
        .post(PAGE)
        .acting_as(&editor())
        .json(common::call(table, "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .json();
    let targets = &records["result"]["records"][0]["cellTargets"];
    assert!(targets.get("name").is_none(), "{targets}");
    assert_eq!(
        targets["summary"]["action"]["key"],
        common::record_action_component(table, "11", "peek")
    );
    let run = |action| {
        app.post(PAGE)
            .acting_as(&editor())
            .json(row_action(table, "11", action))
    };
    run("peek")
        .await
        .assert_ok()
        .assert_json_path("result", "Peek Review");
    run("rename").await.assert_not_found();
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test pages through the duplicate links in both directions"
)]
async fn duplicate_links_have_stable_keys_forward_and_backward_and_keep_the_child_subject()
-> laravel::Result<()> {
    for mode in [
        PaginationMode::Default,
        PaginationMode::Simple,
        PaginationMode::Cursor,
    ] {
        let tasks = tasks().list(
            RecordList::new()
                .summarize(Task::name, Count::new())
                .summaries_all_table_condition(true),
        );
        let page = ManageRelatedRecords::route("/{record}/tasks")
            .relationship(Project::links)
            .related_resource(&tasks)
            .table(move |table| {
                table
                    .allow_duplicates(true)
                    .pagination_mode(mode)
                    .paginated([2])
            });
        let app = app(projects().pages([("tasks", page.into())]), tasks);
        app.scope(seed).await?;
        for direction in ["desc", "asc"] {
            let read = async |page: u64, cursor: &Value| {
                let mut input = json!({"sort":"name", "direction":direction, "perPage":2});
                if mode == PaginationMode::Cursor {
                    input["cursor"] = cursor.clone();
                } else {
                    input["page"] = json!(page);
                }
                app.post(RELATED)
                    .acting_as(&editor())
                    .json(common::call("tasks", "getRecords", input, json!({})))
                    .await
                    .assert_ok()
                    .json()["result"]
                    .clone()
            };
            let first = read(1, &Value::Null).await;
            let second = read(2, &first["nextCursor"]).await;
            let third = read(3, &second["nextCursor"]).await;
            for (page, count) in [(&first, "2"), (&second, "2"), (&third, "1")] {
                let summaries = &page["summaries"];
                assert_eq!(summaries["all"]["columns"]["name"][0]["state"], "5");
                assert_eq!(summaries["page"]["columns"]["name"][0]["state"], count);
            }
            let mut expected: Vec<String> =
                serde_json::from_value(fixture()["descendingLinks"].clone())?;
            if direction == "asc" {
                expected.reverse();
            }
            assert_eq!(
                [keys(&first), keys(&second), keys(&third)].concat(),
                expected
            );
            assert_eq!(
                keys(&read(2, &third["previousCursor"]).await),
                keys(&second)
            );
            assert_eq!(
                keys(&read(1, &second["previousCursor"]).await),
                keys(&first)
            );
        }
        let get_record = |key, linked| {
            app.post(RELATED).acting_as(&editor()).json(common::call(
                "tasks",
                "getRecord",
                json!({"key":key, "linked":linked, "sort":"name", "direction":"asc", "perPage":2}),
                json!({}),
            ))
        };
        get_record("31", false)
            .await
            .assert_ok()
            .assert_json_path("result.record", Value::Null);
        get_record("31", true)
            .await
            .assert_ok()
            .assert_json_path("result.record.key", "31")
            .assert_json_path("result.record.cells.0.props.state", "Review");
        for key in ["11", "27"] {
            get_record(key, true)
                .await
                .assert_ok()
                .assert_json_path("result.record", Value::Null);
        }
        let mut linked = row_action("tasks", "31", "inspect");
        linked["table"]["linked"] = json!(true);
        app.post(RELATED)
            .acting_as(&editor())
            .json(linked)
            .await
            .assert_ok()
            .assert_json_path("result", "Review");
        app.post(RELATED)
            .acting_as(&editor())
            .json(row_action("tasks", "25", "inspect"))
            .await
            .assert_ok()
            .assert_see("Review");
        app.post(RELATED)
            .acting_as(&editor())
            .json(row_action("tasks", "27", "inspect"))
            .await
            .assert_not_found();
    }
    Ok(())
}

#[laravel::test]
async fn duplicate_link_groups_use_model_keys_and_wait_for_the_last_link() -> laravel::Result<()> {
    for groups_only in [false, true] {
        let tasks =
            tasks().list(RecordList::new().groups([Task::name]).summarize(
                Task::name,
                (
                    Count::new(),
                    Summarizer::new().id("reviews").using(
                        |_, query: Builder<Task>, _| async move {
                            query.filter(Task::id.eq(11)).count().await
                        },
                    ),
                ),
            ));
        let page = ManageRelatedRecords::route("/{record}/tasks")
            .relationship(Project::links)
            .related_resource(&tasks)
            .table(move |table| {
                table
                    .allow_duplicates(true)
                    .paginated([2])
                    .groups_only(groups_only)
            });
        let app = app(projects().pages([("tasks", page.into())]), tasks);
        app.scope(seed).await?;
        let read = async |page: u64| {
            let input =
                json!({"grouping":"name", "groupingDirection":"desc", "perPage":2, "page":page});
            app.post(RELATED)
                .acting_as(&editor())
                .json(common::call("tasks", "getRecords", input, json!({})))
                .await
                .assert_ok()
                .json()["result"]["groupSummaries"]
                .clone()
        };
        let first = read(1).await;
        let groups = if groups_only {
            assert_eq!(first[0]["heading"], "Review");
            assert_eq!(first[1]["heading"], "Draft");
            assert_eq!(first[1]["columns"]["name"][0]["state"], "2");
            assert_eq!(first[1]["columns"]["name"][1]["state"], "0");
            first
        } else {
            assert_eq!(first, json!([]));
            let second = read(2).await;
            assert_eq!(second.as_array().unwrap().len(), 1);
            second
        };
        assert_eq!(groups[0]["key"], "Review");
        assert_eq!(groups[0]["columns"]["name"][0]["state"], "3");
        assert_eq!(groups[0]["columns"]["name"][1]["state"], "3");
    }
    Ok(())
}

#[laravel::test]
async fn every_duplicate_link_shows_related_columns_aggregates_and_group_headings()
-> laravel::Result<()> {
    let tasks = tasks()
        .relationships([Task::project])
        .list(RecordList::new().groups(["project.name"]))
        .table(|table| {
            table.columns([
                TextColumn::new(Task::name).sortable(true),
                TextColumn::new("project.name"),
                TextColumn::new("project_count").counts(Task::project),
            ])
        });
    let page = ManageRelatedRecords::route("/{record}/tasks")
        .relationship(Project::links)
        .related_resource(&tasks)
        .table(|table| table.allow_duplicates(true).paginated([2]));
    let app = app(projects().pages([("tasks", page.into())]), tasks);
    app.scope(seed).await?;
    let input = json!({"grouping":"project.name", "sort":"name", "direction":"desc", "perPage":2});
    let response = app
        .post(RELATED)
        .acting_as(&editor())
        .json(common::call("tasks", "getRecords", input, json!({})))
        .await
        .assert_ok()
        .json();
    let result = &response["result"];
    assert_eq!(keys(result), ["31", "29"]);
    for record in result["records"].as_array().unwrap() {
        assert_eq!(record["cells"][1]["props"]["state"], "Atlas");
        assert_eq!(record["cells"][2]["props"]["state"], 1);
        assert_eq!(record["group"]["title"], "Atlas");
    }
    Ok(())
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum AssignmentAttribute {
    Role,
}

impl Attributes for AssignmentAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("role")
            .rules([Rule::required()])
            .options([("manager", "Manager"), ("contributor", "Contributor")])
            .authorize_view(|context: Context| async move {
                let project = context.subject::<Project>()?;
                Ok(Access::from(project.is_some_and(|project| project.id == 1)))
            })
    }
}

async fn seed_roles() -> laravel::Result<()> {
    seed().await?;
    for (link, role) in fixture()["roles"].as_object().unwrap() {
        db::table("links")
            .filter(col("id").eq(link.parse::<u64>().unwrap()))
            .update(values! {role: role.as_str().unwrap()})
            .await?;
    }
    Ok(())
}

fn role_page(duplicates: bool) -> ManageRelatedRecords<Editor> {
    ManageRelatedRecords::route("/{record}/tasks")
        .relationship(Project::links)
        .table(move |table| {
            let role = TextColumn::from_pivot_attribute(AssignmentAttribute::Role);
            let role = if duplicates {
                role.sortable(true).searchable(true)
            } else {
                role
            };
            table
                .allow_duplicates(duplicates)
                .columns((TextColumn::new(Task::name), role))
        })
}

fn roles(records: &Value) -> Vec<(String, Value)> {
    records
        .as_array()
        .unwrap()
        .iter()
        .map(|record| {
            let key = record["key"].as_str().unwrap().to_owned();
            (key, record["cells"][1]["props"]["state"].clone())
        })
        .collect()
}

#[laravel::test]
async fn each_links_role_shows_only_when_the_owner_allows_it() -> laravel::Result<()> {
    let tasks = tasks();
    let page = role_page(true).related_resource(&tasks);
    let app = app(projects().pages([("tasks", page.into())]), tasks);
    app.scope(seed_roles).await?;
    let case = fixture();
    let read = async |project: u64, arguments: Value| {
        app.post(format!("/admin/projects/{project}/tasks"))
            .acting_as(&editor())
            .json(common::call("tasks", "getRecords", arguments, json!({})))
            .await
    };
    let page = app
        .get(RELATED)
        .acting_as(&editor())
        .await
        .assert_ok()
        .assert_inertia();
    let table = page.prop("page.schema.0.props").unwrap();
    let names: Vec<_> = table["columns"]
        .as_array()
        .unwrap()
        .iter()
        .map(|column| column["name"].clone())
        .collect();
    assert_eq!(names, [json!("name"), json!("pivot.role")]);
    for (key, role) in roles(&table["records"]) {
        assert_eq!(role, case["roles"][&key], "{key}");
    }
    let sorted = read(1, json!({"sort":"pivot.role", "direction":"desc"}))
        .await
        .assert_ok()
        .json();
    let sorted = roles(&sorted["result"]["records"]);
    assert_eq!(sorted.len(), 5);
    let sorted_roles: Vec<_> = sorted.iter().map(|(_, role)| role.clone()).collect();
    assert_eq!(
        sorted_roles,
        [
            "manager",
            "manager",
            "manager",
            "contributor",
            "contributor"
        ]
    );
    let searched = read(1, json!({"search":"contrib"}))
        .await
        .assert_ok()
        .json();
    let mut searched: Vec<_> = roles(&searched["result"]["records"])
        .into_iter()
        .map(|(key, _)| key)
        .collect();
    searched.sort();
    assert_eq!(searched, ["21", "25"]);
    let orion = app
        .get("/admin/projects/2/tasks")
        .acting_as(&editor())
        .await
        .assert_ok()
        .assert_dont_see("ontributor")
        .assert_inertia();
    let table = orion.prop("page.schema.0.props").unwrap();
    assert_eq!(table["columns"].as_array().unwrap().len(), 1);
    assert_eq!(table["columns"][0]["name"], "name");
    assert_eq!(table["records"][0]["cells"].as_array().unwrap().len(), 1);
    read(2, json!({"sort":"pivot.role"}))
        .await
        .assert_status(422);
    read(2, json!({"search":"contrib"}))
        .await
        .assert_status(422);
    Ok(())
}

#[laravel::test]
async fn a_task_that_appears_once_shows_its_first_links_role() -> laravel::Result<()> {
    let tasks = tasks();
    let page = role_page(false).related_resource(&tasks);
    let app = app(projects().pages([("tasks", page.into())]), tasks);
    app.scope(seed_roles).await?;
    let roles_by_link = &fixture()["roles"];
    let page = app
        .get(RELATED)
        .acting_as(&editor())
        .await
        .assert_ok()
        .assert_inertia();
    let mut shown = roles(page.prop("page.schema.0.props.records").unwrap());
    shown.sort_by(|first, second| first.0.cmp(&second.0));
    assert_eq!(
        shown,
        [
            ("11".to_owned(), roles_by_link["25"].clone()),
            ("13".to_owned(), roles_by_link["21"].clone()),
        ]
    );
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test edits each duplicate link in turn"
)]
async fn a_duplicate_row_edits_its_own_links_role_and_an_ambiguous_link_is_refused()
-> laravel::Result<()> {
    let edit = EditAction::<Task>::new()
        .allow_pivot_attributes([AssignmentAttribute::Role])
        .schema((
            TextInput::new(Task::name).required(true),
            Select::from_pivot_attribute(AssignmentAttribute::Role),
        ));
    let tasks = tasks();
    let page = ManageRelatedRecords::route("/{record}/tasks")
        .relationship(Project::links)
        .related_resource(&tasks)
        .table(move |table| table.allow_duplicates(true).record_actions([edit.clone()]));
    let run = Action::new("run").action(Method::write(|context, _: Value| async move {
        let standalone = EditAction::<Task>::new()
            .relationship(Project::links, |_| async { Project::find_or_fail(1).await })
            .record(|_| async { Task::find_or_fail(11).await })
            .allow_pivot_attributes([AssignmentAttribute::Role])
            .schema([TextInput::new(Task::name)]);
        let input = |value: Value| value.as_object().unwrap().clone();
        let ambiguous = standalone
            .clone()
            .run_standalone(
                &context,
                input(json!({"name":"Ambiguous", "pivot.role":"manager"})),
            )
            .await;
        assert!(ambiguous.unwrap_err().is::<ActionFailed>());
        assert_eq!(Task::find_or_fail(11).await?.name, "Reviewed");
        standalone
            .run_standalone(&context, input(json!({"name":"Renamed"})))
            .await
    }));
    let panel = Panel::new("admin")
        .resources([projects().pages([("tasks", page.into())])])
        .resources([tasks])
        .pages([Page::new("direct").content([run])]);
    let app = panel_app(panel);
    app.scope(seed_roles).await?;
    let request = |method: &str, arguments: Value| {
        let mut request = row_action("tasks", "29", "edit");
        request["method"] = json!(method);
        request["arguments"] = arguments;
        request["arguments"]["surface"] = json!("modal");
        request
    };
    let opened = app
        .post(RELATED)
        .acting_as(&editor())
        .json(request("prepareSurface", json!({})))
        .await
        .assert_ok()
        .json();
    let props = &opened["result"]["schema"][0]["props"];
    assert_eq!(
        props["state"],
        json!({"name":"Review", "pivot.role":fixture()["roles"]["29"]}),
        "{opened}"
    );
    let form = common::call(
        "form",
        "submit",
        json!({}),
        json!({"name":"Reviewed", "pivot.role":"contributor"}),
    );
    let mut form = form;
    form["editBaseline"] = props["editBaseline"].clone();
    app.post(RELATED)
        .acting_as(&editor())
        .json(request(
            "applySurface",
            json!({"key":"modal", "request":form}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.completion.close", true);
    let roles = async || {
        app.scope(async || {
            let rows = || {
                db::table("links")
                    .filter(col("task_id").eq(11))
                    .order_by(col("id").asc())
            };
            let links = rows().pluck::<u64>("id").await?;
            let roles = rows().pluck::<String>("role").await?;
            Ok::<_, laravel::Error>(links.into_iter().zip(roles).collect::<Vec<_>>())
        })
        .await
    };
    let expected = [
        (25, "contributor"),
        (27, "contributor"),
        (29, "contributor"),
        (31, "manager"),
    ]
    .map(|(link, role)| (link, role.to_owned()));
    assert_eq!(roles().await?, expected);
    app.scope(async || {
        assert_eq!(Task::find_or_fail(11).await?.name, "Reviewed");
        Ok::<_, laravel::Error>(())
    })
    .await?;
    app.post("/admin/direct")
        .acting_as(&editor())
        .json(common::call("run", "action", json!({}), json!({})))
        .await
        .assert_ok();
    app.scope(async || {
        assert_eq!(Task::find_or_fail(11).await?.name, "Renamed");
        Ok::<_, laravel::Error>(())
    })
    .await?;
    assert_eq!(roles().await?, expected);
    Ok(())
}

#[morph]
enum Taggable {
    Post(Post),
    Video(Video),
}

#[join_row(table = "taggables")]
struct Tagging {
    taggable: MorphKey<Taggable>,
    note: Option<String>,
}

#[model(morph = "post")]
struct Post {
    id: u64,
    name: String,
    #[morph_to_many(Tagging::taggable)]
    tags: MorphToMany<Tag, Tagging>,
}

#[model(morph = "video")]
struct Video {
    id: u64,
    name: String,
    #[morph_to_many(Tagging::taggable)]
    tags: MorphToMany<Tag, Tagging>,
}

#[model]
struct Tag {
    id: u64,
    name: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum TaggingAttribute {
    Note,
}

impl Attributes for TaggingAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("note")
    }
}

#[laravel::test]
async fn a_polymorphic_owner_shows_sorts_and_searches_only_its_own_links() -> laravel::Result<()> {
    let tags = Resource::<Tag, Editor>::new(Tag::query);
    let page = ManageRelatedRecords::route("/{record}/tags")
        .relationship(Post::tags)
        .related_resource(&tags)
        .table(|table| {
            table.columns((
                TextColumn::new(Tag::name),
                TextColumn::from_pivot_attribute(TaggingAttribute::Note)
                    .sortable(true)
                    .searchable(true),
            ))
        });
    let posts = Resource::<Post, Editor>::new(Post::query).pages([("tags", page.into())]);
    let app = panel_app(Panel::new("admin").resources([posts]).resources([tags]));
    app.scope(async || {
        for owners in ["posts", "videos"] {
            db::table(owners)
                .insert(values! {id: 1, name: owners})
                .await?;
        }
        for (id, name) in [(5, "Five"), (6, "Six")] {
            db::table("tags")
                .insert(values! {id: id, name: name})
                .await?;
        }
        // Video #1's links come first, so a query that ignored the owner type would read them.
        for (taggable_type, tag_id, note) in [
            ("video", 5, "a video"),
            ("video", 6, "b video"),
            ("post", 5, "b post"),
            ("post", 6, "a post"),
        ] {
            db::table("taggables")
                .insert(values! {
                    tag_id: tag_id, taggable_type: taggable_type, taggable_id: 1, note: note
                })
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let read = async |arguments: Value| {
        let response = app
            .post("/admin/posts/1/tags")
            .acting_as(&editor())
            .json(common::call("tags", "getRecords", arguments, json!({})))
            .await
            .assert_ok()
            .json();
        roles(&response["result"]["records"])
    };
    let note = |tag: &str, note: &str| (tag.to_owned(), json!(note));
    let page = app
        .get("/admin/posts/1/tags")
        .acting_as(&editor())
        .await
        .assert_ok()
        .assert_dont_see("video")
        .assert_inertia();
    let mut shown = roles(page.prop("page.schema.0.props.records").unwrap());
    shown.sort_by(|first, second| first.0.cmp(&second.0));
    assert_eq!(shown, [note("5", "b post"), note("6", "a post")]);
    let sorted = read(json!({"sort":"pivot.note", "direction":"asc"})).await;
    assert_eq!(sorted, [note("6", "a post"), note("5", "b post")]);
    assert_eq!(read(json!({"search":"video"})).await, []);
    assert_eq!(
        read(json!({"search":"b post"})).await,
        [note("5", "b post")]
    );
    Ok(())
}
