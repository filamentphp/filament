use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};

use filament::actions::exports::{ExportColumn, Exporter};
use filament::actions::{
    Action, ActionGroup, ActionReceipts, BulkAction, CreateAction, EditAction, ExportBulkAction,
    ResultContext,
};
use filament::forms::{Form, TextInput};
use filament::query_builder::TextConstraint;
use filament::resources::filters::QueryBuilder;
use filament::resources::pages::{EditRecord, ListTab, ManageRelatedRecords, ViewRecord};
use filament::resources::relation_managers::{RelationGroup, RelationManager};
use filament::resources::{Record, RecordList};
use filament::schemas::{Method, Modal};
use filament::tables::{CheckboxColumn, Table, TextColumn};
use filament::{Context, HtmlString, Panel};
use laravel::db;
use laravel::model::Users;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{
    Editor, PAGE, Project, RELATED, Task, app, common, editor, migrations, panel_app, projects,
    row_action, seed, tasks,
};

#[laravel::test]
async fn inline_actions_inherit_the_verified_parent_with_or_without_a_related_resource()
-> laravel::Result<()> {
    for reuse in [false, true] {
        let tasks = tasks().form([TextInput::new(Task::name)]);
        let mut page = ManageRelatedRecords::<Editor>::route("/{record}/tasks")
            .relationship(Project::tasks)
            .table(move |table| {
                let create = CreateAction::<Task>::new().authorize(|context: Context| async move {
                    Ok(context.subject::<Task>()?.is_none()
                        && context
                            .parent_subject::<Project>()?
                            .is_some_and(|project| project.id == 1))
                });
                let edit = EditAction::<Task>::new().authorize(|context: Context| async move {
                    Ok(context.subject::<Task>()?.is_some_and(|task| task.id == 11)
                        && context
                            .parent_subject::<Project>()?
                            .is_some_and(|project| project.id == 1))
                });
                let (create, edit) = if reuse {
                    (create, edit)
                } else {
                    (
                        create.schema([TextInput::new(Task::name)]),
                        edit.schema([TextInput::new(Task::name)]),
                    )
                };
                table
                    .columns([TextColumn::new(Task::name)])
                    .header_actions([
                        create,
                        CreateAction::<Task>::new()
                            .key("other")
                            .schema([TextInput::new(Task::name)])
                            .relationship(Project::tasks, |_| async {
                                Project::find_or_fail(2).await
                            }),
                    ])
                    .record_actions([edit])
            });
        let mut panel = Panel::new("admin");
        if reuse {
            page = page.related_resource(&tasks);
            panel = panel.resources([tasks]);
        }
        let app = panel_app(panel.resources([projects().pages([("tasks", page.into())])]));
        let table = if reuse { "tasks" } else { "table" };
        app.scope(async || {
            seed().await?;
            let post = |body| app.post(RELATED).acting_as(&editor()).json(body);
            for (action, project) in [("create", 1), ("other", 2)] {
                let form = common::call("form", "submit", json!({}), json!({"name":action}));
                let mut request = common::call(
                    &format!("{table}.headerActions.{action}"),
                    "applySurface",
                    json!({"surface":"modal","key":"modal","request":form}),
                    json!({}),
                );
                request["table"] = json!({"component":table});
                let response = post(request).await.assert_ok().json();
                assert!(
                    response["result"]["actionSuccess"].is_object(),
                    "{table}.{action}: {response}"
                );
                let saved = Task::query()
                    .filter(Task::name.eq(action))
                    .first_or_fail()
                    .await?;
                assert_eq!(saved.project_id, project);
            }
            let open = |key| {
                let mut request = row_action(table, key, "edit");
                request["method"] = json!("prepareSurface");
                request["arguments"] = json!({"surface":"modal"});
                post(request)
            };
            open("11")
                .await
                .assert_ok()
                .assert_json_path("result.schema.0.props.state.name", "Review");
            open("12").await.assert_not_found();
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn table_tab_badges_count_filtered_owner_records_and_duplicate_links() -> laravel::Result<()>
{
    let tasks = tasks();
    let configure = |table: Table<Editor>| {
        table
            .columns([TextColumn::new(Task::name)])
            .filter(Task::name.ne("Draft"))
            .allow_duplicates(true)
            .list_tabs(
                [
                    ("all", ListTab::new().badge()),
                    (
                        "private",
                        ListTab::new().filter(Task::name.eq("Private")).badge(),
                    ),
                ],
                "all",
            )
    };
    let projects = projects()
        .relations([(
            "work",
            RelationGroup::new(
                "Work",
                [
                    RelationManager::new(Project::tasks).table(configure),
                    RelationManager::new(Project::tasks)
                        .related_resource(&tasks)
                        .table(configure),
                    RelationManager::new(Project::links)
                        .related_resource(&tasks)
                        .table(configure),
                ],
            ),
        )])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    for (table, all, private) in [
        ("relation-work-0.table", "3", "1"),
        ("relation-work-1.tasks", "2", "1"),
        ("relation-work-2.tasks", "3", "0"),
    ] {
        app.post(PAGE)
            .acting_as(&editor())
            .json(common::call(table, "getTabBadges", json!({}), json!({})))
            .await
            .assert_ok()
            .assert_json_path("result", json!({"all":all,"private":private}));
    }
    Ok(())
}

#[laravel::test]
async fn only_deferred_managers_resolve_the_current_owners_loading_placeholder()
-> laravel::Result<()> {
    let tasks = tasks();
    let manager = || RelationManager::new(Project::tasks).related_resource(&tasks);
    let group = RelationGroup::new(
        "Work",
        [
            manager()
                .lazy_loaded(|context: Context| async move {
                    Ok(context.request().header("X-Eager").is_none())
                })
                .loading_placeholder(HtmlString::new("Replaced"))
                .loading_placeholder(|context: Context| async move {
                    assert!(context.request().header("X-Eager").is_none());
                    let project = context.owner_record::<Project>()?;
                    Ok((project.id == 1).then(|| HtmlString::new("<span>Atlas tasks</span>")))
                }),
            manager().loading_placeholder(HtmlString::new("<span>Tasks</span>")),
            manager()
                .loading_placeholder(|_: Context| async { panic!("cleared placeholder") })
                .without_loading_placeholder(),
        ],
    );
    let projects = projects()
        .relations([("work", group)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let visit = |path| {
        app.get(path)
            .acting_as(&editor())
            .header("X-Inertia", "true")
    };
    let page = visit(PAGE)
        .await
        .assert_ok()
        .assert_dont_see("Review")
        .json();
    let schema = &page["props"]["page"]["schema"];
    assert_eq!(
        schema[1]["lazyLoaded"]["placeholder"],
        "<span>Atlas tasks</span>"
    );
    assert_eq!(schema[2]["lazyLoaded"]["placeholder"], "<span>Tasks</span>");
    assert_eq!(schema[3]["lazyLoaded"], json!({"target":"schema"}));
    visit("/admin/projects/2")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.1.lazyLoaded", json!({"target":"schema"}));
    let eager = visit(PAGE)
        .header("X-Eager", "1")
        .await
        .assert_ok()
        .assert_see("Review")
        .json();
    assert!(
        eager["props"]["page"]["schema"][1]
            .get("lazyLoaded")
            .is_none()
    );
    Ok(())
}

#[laravel::test]
async fn custom_record_urls_without_actions_check_only_the_requested_page() -> laravel::Result<()> {
    static CHECKS: AtomicUsize = AtomicUsize::new(0);
    let tasks = tasks().authorize_record_using(|_: &Editor, task: &Task| {
        CHECKS.fetch_add(1, Ordering::Relaxed);
        task.name != "Private"
    });
    let page = ManageRelatedRecords::route("/{record}/tasks")
        .relationship(Project::tasks)
        .related_resource(&tasks)
        .table(|table| {
            table
                .without_record_actions()
                .record_url("/tasks")
                .paginated([1])
        });
    let app = app(projects().pages([("tasks", page.into())]), tasks);
    app.scope(seed).await?;
    let call = |method, arguments| {
        app.post(RELATED).acting_as(&editor()).json(common::call(
            "tasks",
            method,
            arguments,
            json!({}),
        ))
    };
    let page = call("getRecords", json!({"page":3}))
        .await
        .assert_ok()
        .assert_json_path("result.total", 3)
        .assert_json_path("result.records.0.key", "14")
        .assert_json_path("result.hasRecordUrl", false)
        .json();
    assert!(page["result"]["records"][0].get("hasRecordUrl").is_none());
    assert_eq!(CHECKS.load(Ordering::Relaxed), 1);
    call("openRecord", json!({"page":3, "key":"14"}))
        .await
        .assert_not_found();
    call("openRecord", json!({"page":1, "key":"11"}))
        .await
        .assert_ok()
        .assert_json_path("result", "/tasks");
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each action and column on both duplicate links"
)]
async fn duplicate_links_route_actions_separately_but_share_the_child_record_url_and_column_state()
-> laravel::Result<()> {
    static VIEW_DRAFT: AtomicBool = AtomicBool::new(true);
    let tasks = tasks().authorize_record_using(|_: &Editor, task: &Task| {
        task.id != 13 || VIEW_DRAFT.load(Ordering::Relaxed)
    });
    let manager = RelationManager::new(Project::links)
        .related_resource(&tasks)
        .lazy_loaded(false)
        .table(|table| {
            table
                .allow_duplicates(true)
                .filter(Task::id.eq(13))
                .columns([
                    TextColumn::new(Task::name),
                    TextColumn::new("task_key")
                        .state(|_, record: Record<String>| async move { Ok(json!(record.key)) }),
                ])
                .record_url(|_, record: Record<String>| async move {
                    Ok(format!("/tasks/{}", record.key))
                })
        });
    let projects = projects()
        .relations([("links", manager)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let table = "relation-links.tasks";
    let post = |body: Value| app.post(PAGE).acting_as(&editor()).json(body);
    let page = post(common::call(table, "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_json_path("result.total", 2)
        .json();
    let open = |key: &str| {
        post(common::call(
            table,
            "openRecord",
            json!({"key":key}),
            json!({}),
        ))
    };
    for (index, key) in ["21", "23"].into_iter().enumerate() {
        let row = &page["result"]["records"][index];
        assert_eq!(row["key"], key);
        assert_eq!(row["cells"][1]["props"]["state"], "13");
        assert_eq!(row["hasRecordUrl"], true);
        assert_eq!(
            row["recordActions"][0]["key"],
            common::record_action_component(table, key, "inspect")
        );
        post(row_action(table, key, "inspect"))
            .await
            .assert_ok()
            .assert_see("Draft");
        open(key)
            .await
            .assert_ok()
            .assert_json_path("result", "/tasks/13");
    }
    open("13").await.assert_not_found();

    let linked = |method, key| {
        post(common::call(
            table,
            method,
            json!({"key":key, "linked":true}),
            json!({}),
        ))
    };
    linked("openRecord", "23")
        .await
        .assert_ok()
        .assert_json_path("result", "/tasks/13");
    linked("getRecord", "23")
        .await
        .assert_ok()
        .assert_json_path("result.record.key", "23")
        .assert_see("inspect")
        .assert_dont_see("change");
    linked("getRecord", "25")
        .await
        .assert_ok()
        .assert_json_path("result.record", Value::Null);
    VIEW_DRAFT.store(false, Ordering::Relaxed);
    linked("getRecord", "23")
        .await
        .assert_ok()
        .assert_json_path("result.record", Value::Null);
    let denied = post(common::call(table, "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_json_path("result.total", 2)
        .assert_json_path("result.hasRecordUrl", false)
        .json();
    for (index, key) in ["21", "23"].into_iter().enumerate() {
        let row = &denied["result"]["records"][index];
        assert_eq!(row["key"], key);
        assert_eq!(row["cells"][1]["props"]["state"], "13");
        assert!(row.get("recordActions").is_none());
        assert!(row.get("hasRecordUrl").is_none());
        open(key).await.assert_not_found();
        post(row_action(table, key, "inspect"))
            .await
            .assert_not_found();
    }
    Ok(())
}

#[laravel::test]
async fn duplicate_row_receipts_use_the_verified_task_and_never_recover_by_link_id()
-> laravel::Result<()> {
    static CALLS: AtomicUsize = AtomicUsize::new(0);
    let archive = Action::new("archive")
        .retryable(true)
        .record_handler(async |_: &Editor, task: Task| {
            assert_eq!(task.id, 11);
            CALLS.fetch_add(1, Ordering::SeqCst);
            Ok::<_, laravel::Error>(())
        })
        .authorize_result_using(|_: &Editor, result: ResultContext<'_, Task>| result.key == 11);
    let tasks = Arc::new(tasks().actions([&archive]));
    let archive = archive.for_subject(&tasks)?;
    let configure = move |table: Table<Editor>| {
        table
            .allow_duplicates(true)
            .record_actions([archive.clone()])
    };
    let links = ManageRelatedRecords::route("/{record}/links")
        .relationship(Project::links)
        .related_resource(&tasks)
        .table(configure.clone());
    let related = ManageRelatedRecords::route("/{record}/tasks")
        .relationship(Project::tasks)
        .related_resource(&tasks)
        .table(configure);
    let projects = projects().pages([("links", links.into()), ("tasks", related.into())]);
    let panel = Panel::new("admin").resources([projects]).resources([tasks]);
    let app = common::without_test_transaction([panel])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        db::default_connection()?
            .transaction(ActionReceipts::migrate)
            .await?;
        seed().await?;
        let call = |url, key, method| {
            let mut request = row_action("tasks", key, "archive");
            request["method"] = json!(method);
            request["arguments"] = json!({"requestId":"archive-task"});
            app.post(url).acting_as(&editor()).json(request)
        };
        let links = "/admin/projects/1/links";
        for _ in 0..2 {
            call(links, "31", "action").await.assert_ok();
        }
        assert_eq!(CALLS.load(Ordering::SeqCst), 1);
        call(links, "31", "actionResult")
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "success");
        call(links, "21", "actionResult").await.assert_not_found();
        db::table("links").delete().await?;
        Task::find_or_fail(11).await?.delete().await?;
        call(links, "11", "actionResult").await.assert_not_found();
        call(RELATED, "11", "actionResult")
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "success");
        Ok::<_, laravel::Error>(())
    })
    .await
}

struct TaskExporter;

impl Exporter<Task> for TaskExporter {
    fn columns(&self) -> Vec<ExportColumn> {
        vec![ExportColumn::new(Task::name)]
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test compares each table setting with and without link keys"
)]
async fn only_tables_using_link_keys_disable_selection_bulk_actions_and_reordering()
-> laravel::Result<()> {
    let archive = Action::new("archive")
        .record_handler(async |_: &Editor, task: Task| Ok::<_, laravel::Error>(task.id));
    let export = ExportBulkAction::new().exporter(TaskExporter);
    let tasks = tasks()
        .list(RecordList::new().only(["name", "approved"]))
        .actions([&archive, &export]);
    let export = tasks.action("exportSelected")?;
    let archive = BulkAction::new(&archive);
    let configure = move |table: Table<Editor>| {
        table
            .columns((
                TextColumn::new(Task::name),
                CheckboxColumn::new(Task::approved),
            ))
            .allow_duplicates(|context: Context| async move {
                Ok(context.owner_record::<Project>()?.id == 1)
            })
            .reorderable(Task::project_id)
            .toolbar_actions([ActionGroup::new("tools").actions([archive.clone()])])
            .push_toolbar_actions([export.clone()])
    };
    let links = ManageRelatedRecords::route("/{record}/links")
        .relationship(Project::links)
        .related_resource(&tasks)
        .table(configure.clone());
    let related = ManageRelatedRecords::route("/{record}/tasks")
        .relationship(Project::tasks)
        .related_resource(&tasks)
        .table(configure);
    let projects = projects().pages([("links", links.into()), ("tasks", related.into())]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let visit = |url| {
        app.get(url)
            .acting_as(&editor())
            .header("X-Inertia", "true")
    };
    let post = |url, body: Value| app.post(url).acting_as(&editor()).json(body);
    let links = "/admin/projects/1/links";
    let normal = "/admin/projects/2/links";
    let page = visit(links)
        .await
        .assert_ok()
        .assert_see("inspect")
        .assert_dont_see("tasks.toolbarActions.tools.archive")
        .assert_dont_see("tasks.toolbarActions.exportSelected")
        .json();
    let table = &page["props"]["page"]["schema"][0]["props"];
    assert!(table.get("reorderRecordsTriggerAction").is_none());
    assert!(table.get("recordSelection").is_none());
    assert!(table["records"][0].get("selectable").is_none());
    assert_eq!(table["records"][2]["cells"][1]["props"]["state"], false);
    post(links, row_action("tasks", "31", "inspect"))
        .await
        .assert_ok()
        .assert_json_path("result", "Review");
    let read = |arguments| common::call("tasks", "getRecords", arguments, json!({}));
    let edit = common::call(
        "tasks",
        "updateTableColumnState",
        json!({"key":"31", "column":"approved", "input":true}),
        json!({}),
    );
    post(links, edit)
        .await
        .assert_ok()
        .assert_json_path("result.reload", true)
        .assert_json_path("result.record.key", "31");
    let response = post(links, read(json!({"selectAll":true, "reordering":true})))
        .await
        .assert_ok()
        .json();
    let result = &response["result"];
    assert_eq!(result["records"][0]["key"], "25");
    assert_eq!(result["records"][0]["cells"][1]["props"]["state"], true);
    assert!(result.get("recordSelection").is_none());
    assert!(result["records"][0].get("selectable").is_none());
    assert!(result.get("reorderToken").is_none());
    let reorder = common::call("tasks", "reorderTable", json!({}), json!({}));
    post(links, reorder).await.assert_not_found();

    for url in [normal, RELATED] {
        visit(url)
            .await
            .assert_ok()
            .assert_see("tasks.toolbarActions.tools.archive")
            .assert_see("tasks.toolbarActions.exportSelected")
            .assert_json_path(
                "props.page.schema.0.props.reorderRecordsTriggerAction.type",
                "button",
            )
            .assert_json_path("props.page.schema.0.props.records.0.selectable", true);
    }
    post(RELATED, read(json!({"selectAll":true})))
        .await
        .assert_ok()
        .assert_json_path("result.total", 3)
        .assert_json_path("result.records.2.key", "14")
        .assert_json_path("result.records.2.selectable", false)
        .assert_json_path("result.recordSelection.count", 2);
    let selected = post(normal, read(json!({"selectAll":true})))
        .await
        .assert_ok()
        .assert_json_path("result.recordSelection.count", 1)
        .json();
    let table =
        json!({"component":"tasks", "selection":selected["result"]["recordSelection"]["token"]});
    let bulk =
        json!({"component":"tasks.toolbarActions.tools.archive", "method":"action", "table":table});
    post(links, bulk.clone()).await.assert_not_found();
    let prepare = json!({
        "component":"tasks.toolbarActions.exportSelected", "method":"prepareSurface",
        "arguments":{"surface":"modal", "key":"modal"}, "table":table,
    });
    post(links, prepare).await.assert_not_found();
    post(normal, bulk)
        .await
        .assert_ok()
        .assert_json_path("result.bulkResults.0.status", "completed");
    Ok(())
}

#[laravel::test]
async fn view_managers_keep_modal_reads_but_reject_nested_writes() -> laravel::Result<()> {
    let tasks = tasks();
    let manager = RelationManager::new(Project::tasks)
        .related_resource(&tasks)
        .table(|table| {
            let preview = Modal::new().schema((
                Action::new("inspect").action(Method::new(|_, _: Value| async { Ok("Details") })),
                Action::new("send").action(Method::write(|_, _: Value| async { Ok("Sent") })),
                Form::new("summary")
                    .disabled(true)
                    .submit_action(false)
                    .schema([TextInput::new("description")]),
            ));
            table.record_actions([Action::new("preview").modal(preview)])
        });
    let projects = projects()
        .relations([("tasks", manager)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let invoke = |method: &str, request: Value| {
        let mut body = row_action("relation-tasks.tasks", "11", "preview");
        body["method"] = json!(method);
        body["arguments"] = json!({"surface":"modal", "key":"modal", "request":request});
        app.post(PAGE).acting_as(&editor()).json(body)
    };
    invoke("prepareSurface", Value::Null)
        .await
        .assert_ok()
        .assert_see("inspect")
        .assert_see("description")
        .assert_dont_see("send");
    let action = |key| common::call(key, "action", json!({}), json!({}));
    invoke("surface", action("inspect"))
        .await
        .assert_ok()
        .assert_json_path("result.result", "Details");
    invoke("surface", action("send")).await.assert_not_found();
    invoke(
        "surface",
        common::call("summary", "submit", json!({}), json!({})),
    )
    .await
    .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn separate_relation_tabs_can_keep_the_selected_tab_out_of_the_url() -> laravel::Result<()> {
    let tasks = tasks();
    let projects = projects()
        .relations([
            (
                "tasks",
                RelationManager::new(Project::tasks).related_resource(&tasks),
            ),
            (
                "links",
                RelationManager::new(Project::links).related_resource(&tasks),
            ),
        ])
        .pages([
            ("view", ViewRecord::route("/{record}")),
            (
                "other",
                ViewRecord::route("/{record}/other")
                    .relation_manager_tabs_in_query_string("tab", true)
                    .without_relation_manager_tabs_in_query_string(),
            ),
        ]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    for (url, key) in [(PAGE, Some("relation")), ("/admin/projects/1/other", None)] {
        let page = app
            .get(url)
            .acting_as(&editor())
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json();
        let bar = &page["props"]["page"]["schema"][1];
        assert_eq!(bar["key"], "relationManagerTabs");
        assert_eq!(
            bar["props"].get("tabQueryStringKey"),
            key.map(Value::from).as_ref()
        );
        assert!(bar["props"].get("tabQueryStringHistory").is_none());
    }
    Ok(())
}

#[laravel::test]
async fn combined_tabs_keep_the_header_refresh_action_bound_to_the_edit_form() -> laravel::Result<()>
{
    let tasks = tasks();
    let projects = projects()
        .form([TextInput::new(Project::name)])
        .actions([&EditAction::new()])
        .relations([(
            "tasks",
            RelationManager::new(Project::tasks).related_resource(&tasks),
        )])
        .pages([(
            "edit",
            EditRecord::route("/{record}/edit")
                .combined_relation_manager_tabs_with_content(true)
                .header_actions([Action::new("refresh").refresh_form("edit")]),
        )]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let response = app
        .get("/admin/projects/1/edit")
        .acting_as(&editor())
        .header("X-Inertia", "true")
        .await;
    let page = &response.assert_ok().json()["props"]["page"];
    let bar = &page["schema"][0]["props"];
    assert_eq!(bar["tabQueryStringKey"], "relation");
    assert!(bar.get("tabQueryStringHistory").is_none());
    let form = &page["schema"][0]["schema"][0]["schema"][0];
    let target = &page["headerActions"][0]["props"]["refreshForm"]["form"];
    assert_eq!(form["key"], "edit");
    assert_eq!(target, "edit");
    let mut refresh = common::call(
        target.as_str().unwrap(),
        "filament:refreshForm",
        json!({}),
        form["props"]["state"].clone(),
    );
    refresh["editBaseline"] = form["props"]["editBaseline"].clone();
    app.post(page["methodsUrl"].as_str().unwrap())
        .acting_as(&editor())
        .json(refresh)
        .await
        .assert_ok()
        .assert_json_path("state.name", "Atlas");
    Ok(())
}

#[laravel::test]
async fn revisiting_a_manager_restores_applied_query_builder_rules() -> laravel::Result<()> {
    let tasks = tasks();
    let manager = RelationManager::new(Project::tasks)
        .related_resource(&tasks)
        .lazy_loaded(false)
        .table(|table| {
            table.filters([QueryBuilder::new().constraints([TextConstraint::new(Task::name)])])
        });
    let projects = projects()
        .relations([("tasks", manager)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app(projects, tasks);
    app.scope(seed).await?;
    let filters = json!({"queryBuilder":{"boolean":"and","rules":[
        {"constraint":"name","operator":"equals","settings":{"text":"Review"}}
    ]}});
    let session = app
        .post(PAGE)
        .acting_as(&editor())
        .json(common::call(
            "relation-tasks.tasks",
            "getRecords",
            json!({"filters":filters}),
            json!({}),
        ))
        .await;
    session.assert_ok().assert_json_path("result.total", 1);
    app.get(PAGE)
        .acting_as(&editor())
        .with_cookies_from(&session)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .assert_json_path("props.page.schema.1.schema.0.props.total", 1)
        .assert_json_path("props.page.schema.1.schema.0.props.appliedFilters", filters);
    Ok(())
}
