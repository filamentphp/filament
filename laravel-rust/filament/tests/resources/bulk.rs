use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU8, AtomicU64, Ordering};
use std::time::Duration;

use filament::actions::{
    Action, ActionFailed, ActionGroup, ActionGroupItem, BulkAction, BulkStatus,
};
use filament::forms::{Form, TextInput};
use filament::query_builder::TextConstraint;
use filament::resources::filters::{BaseFilter, Filter, QueryBuilder, SelectFilter, TextFilter};
use filament::resources::{Attribute, Record, RecordList, Resource};
use filament::schemas::{Method, Modal, Trigger};
use filament::tables::{PaginationMode, Table, TextColumn, Toolbar, ToolbarActions};
use filament::testing::{TestAction, acting_as, page};
use filament::{Context, Page, Panel};
use laravel::cache::{self, MemoryStore, Store};
use laravel::db::{self, Builder, values};
use laravel::rate_limit::Limit;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{
    Project, User, archive_project, common, editor, migrations, scoped_projects, table_app,
};

async fn seed() -> laravel::Result<Value> {
    let case: Value =
        serde_json::from_str(include_str!("../../../../conformance/bulk-actions.json"))?;
    for status in ["open", "closed"] {
        for key in case[status].as_array().unwrap() {
            db::table("projects")
                .insert(values! {
                    id: key.as_u64().unwrap(), organization_id: 7, active: true,
                    name: "Launch", status: status, budget: 1,
                })
                .await?;
        }
    }
    Ok(case)
}

fn projects(case: &Value) -> Resource<Project, User> {
    scoped_projects()
        .attributes([Attribute::new(Project::status)])
        .list(
            RecordList::new()
                .filters([TextFilter::new(Project::status)])
                .paginated([case["pageSize"].as_u64().unwrap()]),
        )
        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])
}

async fn archive(_: &User, mut project: Project, status: String) -> laravel::Result<()> {
    assert!(db::in_transaction()?);
    if project.id == 4 {
        return Err(laravel::abort(403));
    }
    project.update().status(status).await?;
    match project.id {
        5 => Err(ActionFailed.into()),
        7 => Err(laravel::Error::msg("lost the archive service response")),
        _ => Ok(()),
    }
}

async fn archive_selected(user: &User, project: Project) -> laravel::Result<()> {
    if project.id == 2 {
        return Err(laravel::abort(403));
    }
    archive(user, project, "archived".to_owned()).await
}

async fn review(user: &User, project: Project, data: Value) -> laravel::Result<()> {
    archive(user, project, data["status"].as_str().unwrap().to_owned()).await
}

async fn settle(user: &User, records: Vec<Project>) -> laravel::Result<()> {
    assert!(db::in_transaction()?);
    assert!(user.editor);
    let keys: Vec<_> = records.iter().map(|record| record.id).collect();
    let case: Value =
        serde_json::from_str(include_str!("../../../../conformance/bulk-actions.json"))?;
    assert_eq!(json!(keys), case["wholeSelection"]["records"]);
    for mut project in records {
        assert_eq!(project.status, "open");
        project.update().status("settled").await?;
    }
    Ok(())
}

#[laravel::test]
async fn a_bulk_handler_runs_once_on_the_frozen_selection_and_preserves_the_record_handler()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let whole = &case["wholeSelection"];
        let user = editor();
        let action = Action::new("settle")
            .record_handler(archive_project)
            .bulk_handler(settle);
        let per_record = Action::new("archive")
            .record_handler(archive_project)
            .bulk_handler(settle)
            .without_bulk_handler();
        let projects = projects(&case).actions([&action, &per_record]);
        let except: Vec<u64> = serde_json::from_value(whole["except"].clone())?;
        let selection = projects
            .select_all_records(&user)
            .filter(Project::status, "open")
            .except(except)
            .await?;
        Project::find_or_fail(9)
            .await?
            .update()
            .status("open")
            .await?;
        assert!(!action.run(&projects, &user, 6).await?.active);
        let empty = projects.select_records(&user, []).await?;
        assert!(action.run_bulk(&projects, &user, &empty).await?.is_empty());
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .continue_using(|_| true)
                .await
                .is_err()
        );
        assert_eq!(
            json!(action.run_bulk(&projects, &user, &selection).await?),
            whole["completed"]
        );
        let settled = Project::query()
            .filter(Project::status.eq("settled"))
            .order_by(Project::id.asc())
            .pluck(Project::id)
            .await?;
        assert_eq!(json!(settled), whole["records"]);
        let other = projects.select_records(&user, [9]).await?;
        assert_eq!(
            per_record.run_bulk(&projects, &user, &other).await?[0].status,
            BulkStatus::Completed
        );
        assert!(!Project::find_or_fail(9).await?.active);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_denial_or_stale_read_rejects_the_whole_selection_before_calling_the_handler()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let whole = &case["wholeSelection"];
        let user = editor();
        for reason in ["action", "view", "filter", "stale", "missing"] {
            let action = Action::new("settle")
                .authorize(move |context: Context| async move {
                    assert!(db::in_transaction()?);
                    assert!(context.request().user::<User>().await?.unwrap().editor);
                    Ok(reason != "action" || context.subject::<Project>()?.unwrap().id != 3)
                })
                .bulk_handler(settle);
            let projects = projects(&case)
                .authorize_record_using(|user: &User, project: &Project| {
                    user.editor || project.id != 3
                })
                .read_identifier_using(|project| project.budget)
                .actions([&action]);
            let records: Vec<u64> = serde_json::from_value(whole["records"].clone())?;
            let selection = projects
                .select_records(&user, records)
                .filter(Project::status, "open")
                .await?;
            let mut caller = user.clone();
            let mut project = Project::find_or_fail(3).await?;
            match reason {
                "view" => caller.editor = false,
                "filter" => {
                    project.update().status("closed").await?;
                }
                "stale" => {
                    project.update().budget(2).await?;
                }
                "missing" => {
                    project.delete().await?;
                }
                _ => {}
            }
            assert_eq!(
                json!(action.run_bulk(&projects, &caller, &selection).await?),
                whole["rejected"],
                "{reason}"
            );
            assert_eq!(Project::find_or_fail(1).await?.status, "open");
            if reason == "filter" {
                Project::find_or_fail(3)
                    .await?
                    .update()
                    .status("open")
                    .await?;
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_table_bulk_handler_rechecks_search_and_selectability_for_every_record()
-> laravel::Result<()> {
    let action = Action::new("settle").bulk_handler(settle);
    let projects = scoped_projects().actions([&action]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status).searchable(true)])
            .check_if_record_is_selectable_using(|_, record| async move {
                Ok(record.key != "3" || !db::in_transaction()?)
            })
            .toolbar_actions([BulkAction::new(&action).authorize(true)])
    });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(async || {
        let case = seed().await?;
        let user = editor();
        let selection = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                "projects",
                "getRecords",
                json!({"select":["1","3"],"search":"open"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let token = &selection["result"]["recordSelection"]["token"];
        for status in ["closed", "open"] {
            Project::find_or_fail(3)
                .await?
                .update()
                .status(status)
                .await?;
            app.post(common::PAGE)
                .acting_as(&user)
                .json(json!({
                    "component":"projects.toolbarActions.settle", "method":"action", "arguments":{},
                    "table":{"component":"projects", "selection":token, "search":"open"}
                }))
                .await
                .assert_ok()
                .assert_json_path(
                    "result.bulkResults",
                    case["wholeSelection"]["rejected"].clone(),
                );
        }
        assert_eq!(Project::find_or_fail(1).await?.status, "open");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_handler_limits_records_and_never_reports_a_failed_commit_as_a_rollback()
-> laravel::Result<()> {
    async fn publish(_: &User, records: Vec<Project>) -> laravel::Result<()> {
        assert_eq!(records.len(), 250);
        for mut record in records {
            record.update().status("published").await?;
        }
        db::after_commit(|| async { Err(ActionFailed.into()) }).await
    }
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        for key in 10..=251 {
            db::table("projects")
                .insert(values! {
                    id: key, organization_id: 7, active: true, name: "New", status: "open", budget: 1,
                })
                .await?;
        }
        let user = editor();
        let action = Action::new("publish").bulk_handler(publish);
        let projects = projects(&case).actions([&action]);
        let all = projects.select_all_records(&user).await?;
        let error = action.run_bulk(&projects, &user, &all).await.unwrap_err();
        assert!(error.is::<laravel::validation::InvalidInput>());
        let selection = projects.select_all_records(&user).except([251]).await?;
        let results = action.run_bulk(&projects, &user, &selection).await?;
        assert_eq!(results.len(), 250);
        assert!(results.iter().all(|result| result.status == BulkStatus::Unknown));
        assert_eq!(Project::query().filter(Project::status.eq("published")).count().await?, 250);
        Ok(())
    }).await
}

#[laravel::test]
async fn inline_bulk_callbacks_get_only_current_matches_and_validated_form_data()
-> laravel::Result<()> {
    let called = Arc::new(AtomicBool::new(false));
    let seen = called.clone();
    let review = BulkAction::inline("review", move |_, records: Vec<Project>, data: Value| {
        let seen = seen.clone();
        async move {
            assert!(!seen.swap(true, Ordering::Relaxed));
            assert_eq!(data, json!({"status":"reviewed"}));
            assert_eq!(
                records.iter().map(|project| project.id).collect::<Vec<_>>(),
                [1, 5]
            );
            Ok(())
        }
    })
    .schema([TextInput::new("status").required(true)]);
    let table = Table::new()
        .query(|context: Context| async move {
            let limit = if context.request().header("limit").is_some() {
                5
            } else {
                9
            };
            Ok(Project::query().filter(Project::id.le(limit)))
        })
        .columns([TextColumn::new(Project::status).searchable(true)])
        .paginated([2])
        .check_if_record_is_selectable_using(|context, record| async move {
            Ok(context.request().header("lock") != Some(record.key.as_str()))
        })
        .toolbar_actions([ActionGroup::new("tools").actions([review])]);
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(async || {
        seed().await?;
        let user = editor();
        let selected = app.post(common::PAGE).acting_as(&user).header("lock", "2")
            .json(common::call("table", "getRecords", json!({"search":"open","selectAll":true}), json!({})))
            .await.assert_ok().assert_json_path("result.recordSelection.count", 7).json();
        Project::find_or_fail(3).await?.update().status("closed").await?;
        Project::find_or_fail(9).await?.update().status("open").await?;
        let run = |search, status| app.post(common::PAGE).acting_as(&user).header("limit", "5").header("lock", "4").json(json!({
            "component":"table.toolbarActions.tools.review", "method":"applySurface",
            "table":{"component":"table", "selection":selected["result"]["recordSelection"]["token"], "search":search},
            "arguments":{"surface":"modal", "key":"modal", "request":common::call("form", "submit", json!({}), json!({"status":status, "records":[2,9]}))}
        }));
        let invalid = run("open", "").await.assert_ok().json();
        assert!(invalid["result"]["errors"].get("status").is_some());
        run("closed", "reviewed").await.assert_status(409);
        run("open", "reviewed").await.assert_ok().assert_json_path("result.result.bulkResults", json!([
            {"key":"1","status":"completed"}, {"key":"3","status":"rejected"}, {"key":"4","status":"rejected"},
            {"key":"5","status":"completed"}, {"key":"6","status":"rejected"}, {"key":"7","status":"rejected"}, {"key":"8","status":"rejected"}
        ]));
        assert!(called.load(Ordering::Relaxed));
        Ok(())
    }).await
}

#[laravel::test]
async fn inline_bulk_callbacks_keep_resource_policy_and_read_identifiers() -> laravel::Result<()> {
    let projects = scoped_projects()
        .authorize_record_using(|_: &User, project: &Project| project.id != 1)
        .read_identifier_using(|project| project.budget)
        .table(|table| table.columns([TextColumn::new(Project::status)]));
    let table = projects.get_table().toolbar_actions([BulkAction::inline(
        "review",
        |_, records: Vec<Project>, _: Value| async move {
            assert_eq!(
                records.iter().map(|project| project.id).collect::<Vec<_>>(),
                [3]
            );
            Ok(())
        },
    )]);
    let app = table_app(
        Panel::new("admin")
            .resources([projects])
            .pages([Page::new("settings").content([table])]),
    );
    app.scope(async || {
        seed().await?;
        let user = editor();
        let response = app.post(common::PAGE).acting_as(&user)
            .json(common::call("projects", "getRecords", json!({"select":["2","3"]}), json!({})))
            .await.assert_ok().assert_json_path("result.records.0.selectable", false).json();
        Project::find_or_fail(2).await?.update().budget(2).await?;
        app.post(common::PAGE).acting_as(&user).json(json!({
            "component":"projects.toolbarActions.review", "method":"action",
            "table":{"component":"projects", "selection":response["result"]["recordSelection"]["token"]}
        })).await.assert_ok().assert_json_path("result.bulkResults", json!([{"key":"2","status":"rejected"}, {"key":"3","status":"completed"}]));
        Ok(())
    }).await
}

#[laravel::test]
async fn page_tests_call_grouped_bulk_actions_on_records_selected_across_pages()
-> laravel::Result<()> {
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        let bulk = BulkAction::new(&archive);
        table
            .columns([TextColumn::new(Project::status)
                .searchable(true)
                .searchable_is_individual(true)])
            .filters([TextFilter::new(Project::status)])
            .paginated([2])
            .record_actions([Action::new("inspect").action(Method::write(
                |context, _: Value| async move { Ok(context.subject::<Project>()?.unwrap().id) },
            ))])
            .header(move |_: Context| {
                let bulk = bulk.clone();
                async move {
                    Ok([Toolbar::new((
                        ActionGroup::new("bulk").actions([bulk]),
                        ToolbarActions::new(),
                    ))])
                }
            })
            .toolbar_actions([Action::new("refresh").access_table_filters(true).action(
                Method::write(|context, _: Value| async move {
                    assert_eq!(context.table_filters().unwrap()["status"], "open");
                    assert!(context.subject::<Project>()?.is_none());
                    Ok(())
                }),
            )])
    });
    let settings =
        Page::new("settings").content([projects.get_table(), projects.get_table().key("other")]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(seed).await?;

    let archive = TestAction::new("archive").bulk();
    let user = editor();
    let client = acting_as(&app, &user);
    let projects = page(&client, common::PAGE)
        .await
        .table("projects")
        .assert_action_exists(&archive)
        .assert_action_hidden(&archive)
        .assert_action_does_not_exist("archive")
        .filter_table(Project::status, "open")
        .await
        .search_table("op")
        .await
        .next_table_page()
        .await
        .select_table_records([3])
        .await
        .search_table_columns([(Project::status, "en")])
        .await
        .assert_action_hidden(&archive)
        .select_table_records([1])
        .await
        .next_table_page()
        .await
        .call_action(TestAction::new("inspect").table(3))
        .await
        .assert_action_outcome("success")
        .assert_action_visible(&archive)
        .call_action(TestAction::new("refresh").on_table())
        .await
        .assert_action_outcome("success")
        .assert_action_visible(&archive)
        .select_table_records([4])
        .await
        .assert_action_visible(&archive)
        .call_action(&archive)
        .await
        .assert_action_outcome("partialSuccess")
        .assert_notified(
            "1 of 2 records completed. Review the results by record before continuing.",
        )
        .assert_action_hidden(&archive)
        .assert_count_table_records(7)
        .assert_can_see_table_records([4]);
    projects.response.assert_json_path(
        "result.bulkResults",
        json!([
            {"key":"1","status":"completed"}, {"key":"4","status":"rejected"}
        ]),
    );
    projects
        .previous_table_page()
        .await
        .select_table_records([3])
        .await
        .call_action(&archive)
        .await
        .assert_action_outcome("success")
        .assert_count_table_records(6);
    Ok(())
}

#[laravel::test]
#[should_panic(expected = "this table has no visible bulk actions")]
async fn page_tests_cannot_select_records_when_the_only_bulk_action_is_hidden() {
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([
                ActionGroupItem::from(BulkAction::new(&archive).hidden(true)),
                Action::new("create").url("/admin/create").into(),
            ])
    });
    let settings = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
    app.scope(seed).await.unwrap();

    page(&acting_as(&app, &editor()), common::PAGE)
        .await
        .assert_action_hidden(TestAction::new("archive").bulk())
        .assert_action_does_not_exist(TestAction::new("create").bulk())
        .select_table_records([1])
        .await;
}

#[laravel::test]
async fn page_tests_submit_a_bulk_action_dialog_and_refresh_the_selected_table()
-> laravel::Result<()> {
    for keep in [true, false] {
        let review = Action::new("review").handler(review);
        let projects = scoped_projects().actions([&review]).table(move |table| {
            table
                .columns([TextColumn::new(Project::status)])
                .toolbar_actions([BulkAction::new(&review)
                    .schema([TextInput::new("status").required(true)])
                    .modal(|modal: Modal| modal.close_after_submit(false))
                    .deselect_records_after_completion(!keep)])
        });
        let form = Form::new("edit").schema((TextInput::new("note"), projects.get_table()));
        let settings = Page::new("settings").content([form]);
        let app = table_app(Panel::new("admin").resources([projects]).pages([settings]));
        app.scope(seed).await?;

        let review = TestAction::new("review").bulk();
        let user = editor();
        let client = acting_as(&app, &user);
        let projects = page(&client, common::PAGE)
            .await
            .fill_form(json!({"note":"Draft"}))
            .await
            .select_table_records([1, 2])
            .await
            .select_table_records(Vec::<u64>::new())
            .await
            .assert_action_hidden(&review)
            .select_table_records([1])
            .await
            .call_action_with_data(&review, json!({"status":""}))
            .await
            .assert_has_action_errors(json!(["status"]))
            .assert_action_mounted(&review)
            .fill_form(json!({"status":"reviewed"}))
            .await
            .call_mounted_action()
            .await
            .assert_action_outcome("success");
        let projects = if keep {
            projects
                .assert_action_mounted(&review)
                .unmount_action()
                .assert_action_visible(&review)
        } else {
            projects
                .assert_no_action_mounted()
                .assert_action_hidden(&review)
        };
        projects
            .assert_schema_state_set(json!({"note":"Draft"}))
            .assert_table_column_state_set(Project::status, "reviewed", 1)
            .assert_table_column_state_set(Project::status, "open", 2);
    }
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each shared case builds its own table and replays its steps"
)]
async fn table_selection_and_bulk_outcomes_follow_the_shared_cases() -> laravel::Result<()> {
    let cases: Value =
        serde_json::from_str(include_str!("../../../../conformance/table-selection.json"))?;
    let fixture: Value =
        serde_json::from_str(include_str!("../../../../conformance/bulk-actions.json"))?;
    for case in cases["cases"].as_array().unwrap() {
        let keep = case["keep"] == true;
        let maximum = case["maximum"].as_u64().map(usize::try_from).transpose()?;
        let page_only = case["pageOnly"] == true;
        let mode = if case["mode"] == "simple" {
            PaginationMode::Simple
        } else {
            PaginationMode::Default
        };
        let archive = Action::new("archive").record_handler(archive_selected);
        let projects = projects(&fixture).actions([&archive]).table(move |table| {
            table
                .columns([TextColumn::new(Project::status)
                    .searchable(true)
                    .searchable_is_individual(true)])
                .sort_query("newest", |_, query: Builder<Project>, _| {
                    query.order_by(Project::id.desc())
                })
                .toolbar_actions([ActionGroup::new("bulk").actions([BulkAction::new(&archive)
                    .deselect_records_after_completion(
                        move |_: Context| async move { Ok(!keep) },
                    )])])
                .check_if_record_is_selectable_using(|_, record: Record<String>| async move {
                    Ok(record.key != "3")
                })
                .pagination_mode(mode)
                .max_selectable_records(move |_: Context| async move { Ok(maximum) })
                .select_current_page_only(page_only)
                .deselect_all_records_when_filtered(!keep)
        });
        let page = Page::new("settings").content([projects.get_table()]);
        let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
        app.scope(seed).await?;
        let user = editor();
        app.get(common::PAGE)
            .acting_as(&user)
            .await
            .assert_inertia()
            .equals("page.schema.0.schema.1.schema.0.schema.0.props.bulk", true);
        let mut token = Value::Null;
        let mut filters = json!({"status":"open"});
        let mut applied = json!({});
        for step in case["steps"].as_array().unwrap() {
            let mut arguments = step["arguments"].clone();
            if let Some(input) = arguments.get("filters") {
                filters.clone_from(input);
            }
            arguments["filters"] = filters.clone();
            if !token.is_null() {
                arguments["selection"] = token.clone();
            }
            let response = app
                .post(common::PAGE)
                .acting_as(&user)
                .json(common::call("projects", "getRecords", arguments, json!({})))
                .await;
            if let Some(status) = step["status"].as_u64() {
                response.assert_status(u16::try_from(status)?);
                if let Some(message) = step["message"].as_str() {
                    response.assert_invalid_messages(&[("arguments.selection", message)]);
                }
                continue;
            }
            let result = &response.assert_ok().json()["result"];
            let selection = &result["recordSelection"];
            token.clone_from(&selection["token"]);
            applied = json!({"component":"projects", "selection":token, "filters":filters});
            for field in ["search", "columnSearches"] {
                if let Some(value) = result.get(field) {
                    applied[field] = value.clone();
                }
            }
            assert_eq!(
                selection["count"].as_u64().unwrap_or_default(),
                step["count"],
                "{case}"
            );
            assert_eq!(selection["all"] == true, step["all"] == true);
            assert_eq!(
                selection["excluded"].as_u64().unwrap_or_default(),
                step["excluded"].as_u64().unwrap_or_default()
            );
            if mode == PaginationMode::Simple {
                assert!(result.get("total").is_none());
            }
            if let Some(expected) = step.get("selected") {
                let selected: Vec<_> = result["records"]
                    .as_array()
                    .unwrap()
                    .iter()
                    .filter(|row| row["selected"] == true)
                    .map(|row| &row["key"])
                    .collect();
                assert_eq!(json!(selected), *expected);
            }
        }
        if let Some(results) = case.get("results") {
            app.scope(async || {
                Project::find_or_fail(9)
                    .await?
                    .update()
                    .status("open")
                    .await
            })
            .await?;
            app.post(common::PAGE)
                .acting_as(&user)
                .json(json!({
                    "component":"projects.toolbarActions.bulk.archive", "method":"action",
                    "table":applied,
                }))
                .await
                .assert_ok()
                .assert_json_path("result.deselectRecordsAfterCompletion", !keep)
                .assert_json_path("result.bulkResults", results.clone());
        }
    }
    Ok(())
}

#[laravel::test]
async fn table_selection_inside_a_modal_uses_its_own_placement_and_keeps_outcomes_on_callback_failure()
-> laravel::Result<()> {
    let archive = Action::new("archive")
        .label(|_: Context| async { Err(laravel::Error::msg("expected a single record")) })
        .before(|_| async { Err(laravel::abort(403)) })
        .record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([BulkAction::new(&archive)
                .requires_confirmation(true)
                .deselect_records_after_completion(|_: Context| async {
                    Err(laravel::Error::msg("could not resolve preference"))
                })])
    });
    let preview = Action::new("preview").modal(Modal::new().schema([projects.get_table()]));
    let page = Page::new("settings").content([preview]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    let surface = |method, request| {
        let mut outer = common::call(
            "preview",
            method,
            json!({"surface":"modal", "key":"modal", "request":request}),
            json!({}),
        );
        outer["table"] = json!({"component":"other", "selection":"invalid"});
        app.post(common::PAGE).acting_as(&user).json(outer)
    };
    surface("prepareSurface", Value::Null)
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.schema.1.schema.0.props.label", "Archive")
        .assert_json_path("result.schema.0.schema.1.schema.0.props.surface", "modal");
    let read = common::call(
        "projects",
        "getRecords",
        json!({"select":["1", "2"]}),
        json!({}),
    );
    let selected = surface("readSurface", read).await.assert_ok().json();
    let mut action = common::call(
        "projects.toolbarActions.archive",
        "action",
        json!({}),
        json!({}),
    );
    action["table"] = json!({"component":"projects", "selection":selected["result"]["result"]["recordSelection"]["token"]});
    surface("surface", action)
        .await
        .assert_ok()
        .assert_json_path("result.result.deselectRecordsAfterCompletion", true)
        .assert_json_path(
            "result.result.bulkResults",
            json!([
                {"key":"1","status":"completed"}, {"key":"2","status":"rejected"}
            ]),
        );
    Ok(())
}

#[laravel::test]
async fn table_selection_rechecks_eligibility_and_permissions_with_validated_modal_input()
-> laravel::Result<()> {
    let review = Action::new("review")
        .handler(review)
        .requires_read_identifier(true);
    let projects = scoped_projects()
        .read_identifier_using(|project| project.budget)
        .authorize_record_using(|_: &User, project: &Project| project.active)
        .actions([&review])
        .table(move |table| {
            table
                .columns([TextColumn::new(Project::status)
                    .requires(|context: Context| async move {
                        assert!(context.request().header("x-bulk").is_none());
                        Ok([Project::budget])
                    })
                    .toggleable(true)
                    .toggled_hidden_by_default(true)])
                .toolbar_actions([
                    BulkAction::new(&review).schema([TextInput::new("status").required(true)])
                ])
                .check_if_record_is_selectable_using(|_, record| async move {
                    assert_eq!(record.attributes.len(), 1);
                    Ok(record.attributes["status"] == "open")
                })
        });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(async || {
        seed().await?;
        let user = editor();
        let selection = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                "projects",
                "getRecords",
                json!({"select":["1","2","3","6"]}),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.records.0.cells", json!([]))
            .json();
        let token = &selection["result"]["recordSelection"]["token"];
        let submit = |status: &str| {
            let request = common::call("form", "submit", json!({}), json!({"status":status}));
            app.post(common::PAGE)
                .acting_as(&user)
                .header("x-bulk", "1")
                .json(json!({
                    "component":"projects.toolbarActions.review", "method":"applySurface",
                    "table":{"component":"projects", "selection":token},
                    "arguments":{"surface":"modal", "key":"modal", "request":request}
                }))
        };
        let invalid = submit("").await.assert_ok().json();
        assert!(invalid["result"]["errors"].get("status").is_some());
        Project::find_or_fail(2)
            .await?
            .update()
            .active(false)
            .await?;
        Project::find_or_fail(3)
            .await?
            .update()
            .status("closed")
            .await?;
        Project::find_or_fail(6).await?.update().budget(2).await?;
        submit("reviewed")
            .await
            .assert_ok()
            .assert_json_path("result.result.deselectRecordsAfterCompletion", true)
            .assert_json_path(
                "result.result.bulkResults",
                json!([
                    {"key":"1","status":"completed"}, {"key":"2","status":"rejected"},
                    {"key":"3","status":"rejected"}, {"key":"6","status":"rejected"}
                ]),
            );
        let reviewed = Project::query()
            .filter(Project::status.eq("reviewed"))
            .pluck(Project::id)
            .await?;
        assert_eq!(reviewed, [1]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn table_selection_tokens_are_immutable_and_bound_to_the_actor_table_cursor_and_size()
-> laravel::Result<()> {
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([BulkAction::new(&archive)])
            .paginated([2, 5])
            .pagination_mode(PaginationMode::Cursor)
            .max_selectable_records(1)
            .without_max_selectable_records()
            .check_if_record_is_selectable_using(|_, _| async { Ok(false) })
            .without_check_if_record_is_selectable_using()
            .select_current_page_only(|_: Context| async { Ok(true) })
    });
    let page =
        Page::new("settings").content([projects.get_table(), projects.get_table().key("other")]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    let read = |arguments| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            "projects",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    let first = read(json!({"select":["1"]})).await.assert_ok().json();
    let token = &first["result"]["recordSelection"]["token"];
    let cursor = &first["result"]["nextCursor"];
    read(json!({"selection":token,"select":["2"]}))
        .await
        .assert_ok()
        .assert_json_path("result.recordSelection.count", 2);
    read(json!({"selection":token,"cursor":cursor}))
        .await
        .assert_ok()
        .assert_json_missing_path("result.recordSelection");
    let submit = |user: &User, component: &str, table: Value| {
        app.post(common::PAGE).acting_as(user).json(json!({
            "component":format!("{component}.toolbarActions.archive"), "method":"action", "table":table,
        }))
    };
    for table in [
        json!({"component":"projects","selection":token,"cursor":cursor}),
        json!({"component":"projects","selection":token,"perPage":5}),
        json!({"component":"projects","selection":"x".repeat(40)}),
    ] {
        submit(&user, "projects", table).await.assert_status(409);
    }
    let table = json!({"component":"projects","selection":token});
    submit(&user, "other", table.clone())
        .await
        .assert_not_found();
    submit(
        &user,
        "other",
        json!({"component":"other","selection":token}),
    )
    .await
    .assert_status(409);
    submit(&User { id: 2, ..editor() }, "projects", table.clone())
        .await
        .assert_status(409);
    submit(&user, "projects", table)
        .await
        .assert_ok()
        .assert_json_path(
            "result.bulkResults",
            json!([{"key":"1","status":"completed"}]),
        );
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each phase remaps the same filter after a different selection"
)]
async fn table_selection_rejects_remapped_filters_even_when_keeping_records_across_filter_changes()
-> laravel::Result<()> {
    static REMAPPED: AtomicBool = AtomicBool::new(false);
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects()
        .attributes([
            Attribute::new(Project::status),
            Attribute::new(Project::name),
        ])
        .list(
            RecordList::new().filters(|_: &User, _: Vec<BaseFilter<User>>| {
                let attribute = if REMAPPED.load(Ordering::SeqCst) {
                    "name"
                } else {
                    "status"
                };
                [BaseFilter::from(
                    TextFilter::new("match").attribute(attribute),
                )]
            }),
        )
        .actions([&archive])
        .table(move |table| {
            table
                .columns([
                    TextColumn::new(Project::status)
                        .searchable(|_: &User| !REMAPPED.load(Ordering::SeqCst))
                        .searchable_is_individual(true),
                    TextColumn::new(Project::name),
                ])
                .toolbar_actions([BulkAction::new(&archive)])
                .paginated([10])
        });
    let page = Page::new("settings").content([
        projects.get_table(),
        projects
            .get_table()
            .key("retained")
            .deselect_all_records_when_filtered(false),
    ]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    let read = |component: &str, arguments| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            component,
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    let submit = |component: &str, filters: Value, token: &Value| {
        app.post(common::PAGE).acting_as(&user).json(json!({
            "component":format!("{component}.toolbarActions.archive"), "method":"action",
            "table":{"component":component, "filters":filters, "selection":token},
        }))
    };
    for component in ["projects", "retained"] {
        REMAPPED.store(false, Ordering::SeqCst);
        let selected = read(
            component,
            json!({"selectAll":true, "filters":{"match":"open"}}),
        )
        .await
        .assert_ok()
        .assert_json_path("result.recordSelection.count", 8)
        .json();
        REMAPPED.store(true, Ordering::SeqCst);
        let token = &selected["result"]["recordSelection"]["token"];
        submit(component, json!({"match":"open"}), token)
            .await
            .assert_status(409);
    }

    // Keys added under a filter applied after the first selection also depend on it.
    REMAPPED.store(false, Ordering::SeqCst);
    let first = read("retained", json!({"select":["1"]}))
        .await
        .assert_ok()
        .json();
    // A search applied to frozen keys still needs permission after the input is cleared.
    let searched = read(
        "retained",
        json!({
            "columnSearches":{"status":"open"},
            "selection":first["result"]["recordSelection"]["token"],
        }),
    )
    .await
    .assert_ok()
    .assert_json_path("result.recordSelection.count", 1)
    .json();
    let added = read(
        "retained",
        json!({
            "filters":{"match":"open"}, "select":["3"],
            "selection":first["result"]["recordSelection"]["token"],
        }),
    )
    .await
    .assert_ok()
    .assert_json_path("result.recordSelection.count", 2)
    .json();
    let token = &added["result"]["recordSelection"]["token"];
    REMAPPED.store(true, Ordering::SeqCst);
    submit(
        "retained",
        json!({}),
        &searched["result"]["recordSelection"]["token"],
    )
    .await
    .assert_status(409);
    read(
        "retained",
        json!({"filters":{"match":"open"}, "selection":token}),
    )
    .await
    .assert_ok()
    .assert_json_missing_path("result.recordSelection");
    submit("retained", json!({"match":"open"}), token)
        .await
        .assert_status(409);

    // A captured filter still binds its keys after the user removes it.
    REMAPPED.store(false, Ordering::SeqCst);
    let filtered = read(
        "retained",
        json!({"filters":{"match":"open"}, "select":["1"]}),
    )
    .await
    .assert_ok()
    .json();
    let token = &filtered["result"]["recordSelection"]["token"];
    read("retained", json!({"filters":{}, "selection":token}))
        .await
        .assert_ok()
        .assert_json_path("result.recordSelection.count", 1);
    REMAPPED.store(true, Ordering::SeqCst);
    read("retained", json!({"filters":{}, "selection":token}))
        .await
        .assert_ok()
        .assert_json_missing_path("result.recordSelection");
    submit("retained", json!({}), token)
        .await
        .assert_status(409);
    app.scope(async || {
        let archived = Project::query()
            .filter(Project::status.eq("archived"))
            .count()
            .await?;
        assert_eq!(archived, 0);
        Ok(())
    })
    .await
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each case replays the same selection and write against a changed filter"
)]
async fn table_selection_keeping_records_rechecks_the_applied_filters_after_each_write()
-> laravel::Result<()> {
    static CHANGED: AtomicBool = AtomicBool::new(false);
    async fn archive_then_change(user: &User, project: Project) -> laravel::Result<()> {
        archive(user, project, "archived".to_owned()).await?;
        CHANGED.store(true, Ordering::SeqCst);
        Ok(())
    }
    let archive = Action::new("archive").record_handler(archive_then_change);
    let projects = scoped_projects()
        .attributes([
            Attribute::new(Project::status),
            Attribute::new(Project::name),
            Attribute::new(Project::budget),
        ])
        .list(
            RecordList::new().filters(|_: &User, _: Vec<BaseFilter<User>>| {
                let changed = CHANGED.load(Ordering::SeqCst);
                let attribute = if changed { "name" } else { "status" };
                let options = if changed {
                    vec![(2, "Two")]
                } else {
                    vec![(1, "One"), (2, "Two")]
                };
                [
                    BaseFilter::from(TextFilter::new("match").attribute(attribute)),
                    SelectFilter::new("cost")
                        .attribute(Project::budget)
                        .options(options)
                        .into(),
                ]
            }),
        )
        .actions([&archive])
        .table(move |table| {
            table
                .columns([
                    TextColumn::new(Project::status),
                    TextColumn::new(Project::name),
                    TextColumn::new(Project::budget),
                ])
                .toolbar_actions([BulkAction::new(&archive)])
                .paginated([10])
                .deselect_all_records_when_filtered(false)
        });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    // The third case changes the applied filter, which keeps the first key it no longer
    // matches. The last one removes the filter, whose captured destination still binds the keys.
    for (selected, submitted, keys, results) in [
        (
            json!({"match":"open"}),
            json!({"match":"open"}),
            ["1", "3"],
            ["completed", "rejected"],
        ),
        (
            json!({"cost":1}),
            json!({"cost":1}),
            ["6", "8"],
            ["completed", "rejected"],
        ),
        (
            json!({"match":"open"}),
            json!({"match":"closed"}),
            ["2", "9"],
            ["completed", "rejected"],
        ),
        (
            json!({"match":"open"}),
            json!({}),
            ["3", "8"],
            ["completed", "rejected"],
        ),
    ] {
        CHANGED.store(false, Ordering::SeqCst);
        let selection = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                "projects",
                "getRecords",
                json!({"filters":selected, "select":[keys[0]]}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let token = &selection["result"]["recordSelection"]["token"];
        let selection = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                "projects",
                "getRecords",
                json!({"filters":submitted, "selection":token, "select":[keys[1]]}),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.recordSelection.count", 2)
            .json();
        let token = &selection["result"]["recordSelection"]["token"];
        app.post(common::PAGE)
            .acting_as(&user)
            .json(json!({
                "component":"projects.toolbarActions.archive", "method":"action",
                "table":{"component":"projects", "filters":submitted, "selection":token},
            }))
            .await
            .assert_ok()
            .assert_json_path(
                "result.bulkResults",
                json!([
                    {"key":keys[0],"status":results[0]}, {"key":keys[1],"status":results[1]}
                ]),
            );
    }
    Ok(())
}

#[laravel::test]
async fn table_selection_runs_bulk_actions_only_from_the_toolbar_of_their_table()
-> laravel::Result<()> {
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([ActionGroup::new("bulk")
                .actions([ActionGroup::new("more").actions([BulkAction::new(&archive)])])])
            .empty_state(ActionGroup::new("other").actions([BulkAction::new(&archive)]))
    });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    let user = editor();
    // The empty state really places a bulk action, which the table shows without rows.
    app.get(common::PAGE)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.schema.0.props.bulk", true);
    app.scope(seed).await?;
    let selected = app
        .post(common::PAGE)
        .acting_as(&user)
        .json(common::call(
            "projects",
            "getRecords",
            json!({"select":["1"]}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    let token = &selected["result"]["recordSelection"]["token"];
    let submit = |component: &str| {
        app.post(common::PAGE).acting_as(&user).json(json!({
            "component":component, "method":"action",
            "table":{"component":"projects", "selection":token},
        }))
    };
    submit("projects.emptyState.other.archive")
        .await
        .assert_not_found();
    app.scope(async || {
        let archived = Project::query()
            .filter(Project::status.eq("archived"))
            .count()
            .await?;
        assert_eq!(archived, 0);
        Ok::<_, laravel::Error>(())
    })
    .await?;
    submit("projects.toolbarActions.bulk.more.archive")
        .await
        .assert_ok()
        .assert_json_path(
            "result.bulkResults",
            json!([{"key":"1","status":"completed"}]),
        );
    Ok(())
}

#[laravel::test]
async fn table_selection_applies_bulk_placement_settings_and_always_runs_the_registered_handler()
-> laravel::Result<()> {
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([
                BulkAction::new(&archive)
                    .key("archiveSelected")
                    .label("Archive selected")
                    .color(filament::Color::Danger)
                    .without_color()
                    .link()
                    .trigger(|trigger: Trigger| trigger.tooltip("Archive every selected project"))
                    .key_bindings(vec!["mod+shift+a".to_owned()])
                    .extra_attributes([("data-kind", "bulk")])
                    .merge_extra_attributes([("data-scope", "selection")])
                    .rate_limit("archive-selected", Limit::per_minute(1)),
                BulkAction::new(&archive)
                    .key("restricted")
                    .authorize(|_: Context| async { Ok(false) }),
            ])
            .max_selectable_records(2)
    });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    let placement = "page.schema.0.schema.1.schema.0.props";
    app.get(common::PAGE)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals(&format!("{placement}.bulk"), true)
        .equals(&format!("{placement}.label"), "Archive selected")
        .equals(&format!("{placement}.trigger"), "link")
        .equals(
            &format!("{placement}.tooltip"),
            "Archive every selected project",
        )
        .equals(&format!("{placement}.keyBindings"), json!(["mod+shift+a"]))
        .equals(
            &format!("{placement}.extraAttributes"),
            json!({"data-kind":"bulk", "data-scope":"selection"}),
        );
    let read = |arguments| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            "projects",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    read(json!({"selectAll":true}))
        .await
        .assert_status(422)
        .assert_invalid_messages(&[("arguments.selection", "Select at most 2 records.")]);
    // A cleared filter is not a filter, when reading and when running the action.
    let selected = read(json!({"filters":{"status":"", "name":null}, "select":["1"]}))
        .await
        .assert_ok()
        .json();
    let token = &selected["result"]["recordSelection"]["token"];
    let submit = |key: &str| {
        app.post(common::PAGE).acting_as(&user).json(json!({
            "component":format!("projects.toolbarActions.{key}"), "method":"action",
            "table":{"component":"projects", "filters":{"status":""}, "selection":token},
        }))
    };
    // The registered name no longer addresses the renamed placement.
    for key in ["archive", "restricted"] {
        submit(key).await.assert_not_found();
    }
    submit("archiveSelected")
        .await
        .assert_ok()
        .assert_json_path(
            "result.bulkResults",
            json!([{"key":"1","status":"completed"}]),
        );
    submit("archiveSelected").await.assert_status(429);
    app.scope(async || {
        let archived = Project::query()
            .filter(Project::status.eq("archived"))
            .pluck(Project::id)
            .await?;
        assert_eq!(archived, [1]);
        Ok(())
    })
    .await
}

/// The default store, which can return an unreadable table selection or fail to read one.
#[derive(Clone, Default)]
struct SelectionStore {
    store: MemoryStore,
    fault: Arc<AtomicU8>,
}

impl SelectionStore {
    const UNREADABLE: u8 = 1;
    const UNAVAILABLE: u8 = 2;
}

impl Store for SelectionStore {
    async fn get(&self, key: &str) -> laravel::Result<Option<String>> {
        if key.contains("table-selection") {
            match self.fault.load(Ordering::SeqCst) {
                Self::UNREADABLE => return Ok(Some(r#"{"filters":7}"#.to_owned())),
                Self::UNAVAILABLE => return Err(laravel::Error::msg("the cache is unavailable")),
                _ => {}
            }
        }
        self.store.get(key).await
    }

    async fn put(&self, key: &str, value: String, ttl: Duration) -> laravel::Result<()> {
        self.store.put(key, value, ttl).await
    }

    async fn add(&self, key: &str, value: String, ttl: Duration) -> laravel::Result<bool> {
        self.store.add(key, value, ttl).await
    }

    async fn increment(&self, key: &str, by: i64) -> laravel::Result<Option<i64>> {
        self.store.increment(key, by).await
    }

    async fn forget(&self, key: &str) -> laravel::Result<bool> {
        self.store.forget(key).await
    }

    async fn flush(&self) -> laravel::Result<()> {
        self.store.flush().await
    }
}

#[laravel::test]
async fn table_selection_expires_an_unreadable_snapshot_but_reports_an_unavailable_cache()
-> laravel::Result<()> {
    let archive = Action::new("archive").record_handler(archive_selected);
    let projects = scoped_projects().actions([&archive]).table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([BulkAction::new(&archive)])
    });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    let store = SelectionStore::default();
    app.scope(async || {
        let manager = cache::manager();
        manager.add_store(manager.default_store_name().to_owned(), store.clone());
        seed().await
    })
    .await?;
    let user = editor();
    let read = |arguments| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            "projects",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    let selected = read(json!({"select":["1"]})).await.assert_ok().json();
    let token = &selected["result"]["recordSelection"]["token"];
    let submit = || {
        app.post(common::PAGE).acting_as(&user).json(json!({
            "component":"projects.toolbarActions.archive", "method":"action",
            "table":{"component":"projects", "selection":token},
        }))
    };

    store
        .fault
        .store(SelectionStore::UNREADABLE, Ordering::SeqCst);
    read(json!({"selection":token}))
        .await
        .assert_ok()
        .assert_json_missing_path("result.recordSelection");
    read(json!({"selection":token, "select":["2"]}))
        .await
        .assert_status(422);
    submit().await.assert_status(409);

    store
        .fault
        .store(SelectionStore::UNAVAILABLE, Ordering::SeqCst);
    read(json!({"selection":token})).await.assert_status(500);
    submit().await.assert_status(500);

    app.scope(async || {
        let archived = Project::query()
            .filter(Project::status.eq("archived"))
            .count()
            .await?;
        assert_eq!(archived, 0);
        Ok::<_, laravel::Error>(())
    })
    .await?;
    store.fault.store(0, Ordering::SeqCst);
    submit().await.assert_ok().assert_json_path(
        "result.bulkResults",
        json!([{"key":"1","status":"completed"}]),
    );
    Ok(())
}

#[laravel::test]
async fn table_selection_rebuilds_resource_and_list_restrictions_after_each_write()
-> laravel::Result<()> {
    static CEILING: AtomicU64 = AtomicU64::new(3);
    static EXCLUDED: AtomicU64 = AtomicU64::new(0);
    async fn archive_first(user: &User, project: Project) -> laravel::Result<()> {
        archive(user, project, "archived".to_owned()).await?;
        CEILING.store(2, Ordering::SeqCst);
        EXCLUDED.store(2, Ordering::SeqCst);
        Ok(())
    }
    let archive = Action::new("archive").record_handler(archive_first);
    let projects = scoped_projects()
        .modify_query_using(|_: &User, query| {
            query.filter(Project::id.le(CEILING.load(Ordering::SeqCst)))
        })
        .list(RecordList::new().filter(|_: &User| Project::id.ne(EXCLUDED.load(Ordering::SeqCst))))
        .actions([&archive])
        .table(move |table| {
            table
                .columns([TextColumn::new(Project::status)])
                .toolbar_actions([BulkAction::new(&archive)])
                .deselect_all_records_when_filtered(false)
        });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await?;
    let user = editor();
    let selected = app
        .post(common::PAGE)
        .acting_as(&user)
        .json(common::call(
            "projects",
            "getRecords",
            json!({"selectAll":true}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.recordSelection.count", 3)
        .json();
    app.post(common::PAGE)
        .acting_as(&user)
        .json(json!({
            "component":"projects.toolbarActions.archive", "method":"action",
            "table":{"component":"projects", "selection":selected["result"]["recordSelection"]["token"]},
        }))
        .await
        .assert_ok()
        .assert_json_path(
            "result.bulkResults",
            json!([
                {"key":"1","status":"completed"}, {"key":"2","status":"rejected"},
                {"key":"3","status":"rejected"}
            ]),
        );
    app.scope(async || {
        let archived = Project::query()
            .filter(Project::status.eq("archived"))
            .pluck(Project::id)
            .await?;
        assert_eq!(archived, [1]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn query_builder_bulk_selection_rejects_skipped_fields_even_without_matches()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        super::seed().await?;
        let user = editor();
        let projects = scoped_projects()
            .attributes([
                Attribute::new(Project::name),
                Attribute::new(Project::organization_id),
            ])
            .list(RecordList::new().filters([QueryBuilder::new().constraints([
                TextConstraint::new(Project::name),
                TextConstraint::new("tenant").attribute(Project::organization_id),
            ])]));
        for (constraint, text, permitted) in [
            ("tenant", "7", false),
            ("tenant", "9", false),
            ("name", "Oak", true),
            ("name", "Missing", true),
        ] {
            let group = json!({"boolean":"and","rules":[
                {"constraint":constraint,"operator":"equals","settings":{"text":text}}
            ]});
            let selected = projects
                .select_records(&user, [1])
                .filter("queryBuilder", group.clone())
                .await;
            let all = projects
                .select_all_records(&user)
                .filter("queryBuilder", group)
                .await;
            for result in [selected, all] {
                if permitted {
                    result?;
                } else {
                    assert_eq!(
                        result.err().unwrap().to_string(),
                        "unavailable resource attribute"
                    );
                }
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn pagination_and_bulk_selection_share_validated_conditions_and_mandatory_scope()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        super::seed().await?;
        let user = editor();
        let action = Action::new("archive").record_handler(archive_project);
        let projects = scoped_projects()
            .actions([&action])
            .attributes([Attribute::new(Project::name).sortable(true)])
            .list(
                RecordList::new()
                    .sort_query("priority", |_, _: Builder<Project>, _| {
                        panic!("a bulk selection has no order")
                    })
                    .default_sort("priority")
                    .filter(Project::active.eq(true))
                    .filters([
                        Filter::new("cost")
                            .form([TextInput::new("from").integer().required(true)])
                            .query(|_, query: Builder<Project>, data| {
                                query.filter(Project::budget.ge(data["from"].as_i64().unwrap()))
                            }),
                        Filter::new("replacement").base_query(|_, _, _| Project::query()),
                    ]),
            );
        let page = projects
            .paginate(&user)
            .sort(Project::name)
            .filter("cost", json!({"from":"50"}))
            .filter("replacement", true)
            .await?;
        assert_eq!(
            page.items()
                .iter()
                .map(|record| record.key)
                .collect::<Vec<_>>(),
            [1, 8]
        );
        assert!(
            projects
                .select_all_records(&user)
                .filter("cost", json!({"from": "bad"}))
                .await
                .is_err()
        );
        let selection = projects
            .select_all_records(&user)
            .filter("cost", json!({"from": "50"}))
            .await?;
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .filter("cost", json!({"from": 60}))
                .await
                .is_err()
        );
        let results = action
            .run_bulk(&projects, &user, &selection)
            .filter("cost", json!({"from": 50}))
            .await?;
        assert_eq!(results.len(), 2);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn selected_keys_are_frozen_across_pages_and_bound_to_the_registered_action_scope()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let user = editor();
        let action = Action::new("archive").record_handler(archive_project);
        let other = projects(&case).actions([&action]);
        let projects = projects(&case).actions([&action]);
        let keys: Vec<u64> = serde_json::from_value(case["include"].clone())?;
        let selection = projects
            .select_records(&user, (100..=400).chain(keys))
            .list("active")
            .filter("status", "open")
            .await?;
        assert!(
            projects
                .select_all_records(&user)
                .filter("unknown", true)
                .await
                .is_err()
        );
        assert!(action.run_bulk(&other, &user, &selection).await.is_err());
        assert!(
            action
                .run_bulk(&projects, &User { id: 2, ..editor() }, &selection)
                .await
                .is_err()
        );
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .without_filters()
                .await
                .is_err()
        );
        assert!(
            action
                .run_bulk(&projects, &user, &selection)
                .filter(Project::status, "closed")
                .await
                .is_err()
        );
        let substitute = Action::new("archive").record_handler(archive_project);
        assert!(
            substitute
                .run_bulk(&projects, &user, &selection)
                .await
                .is_err()
        );
        db::transaction(async |_| {
            assert!(action.run_bulk(&projects, &user, &selection).await.is_err());
            Ok(())
        })
        .await?;
        assert_eq!(
            Project::query()
                .filter(Project::active.eq(false))
                .count()
                .await?,
            0
        );
        let results = action
            .run_bulk(&projects, &user, &selection)
            .filter(Project::status, "open")
            .await?;
        assert_eq!(json!(results), case["included"]);
        let empty = projects.select_records(&user, []).await?;
        assert!(action.run_bulk(&projects, &user, &empty).await?.is_empty());
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_run_never_adds_new_matches_and_rolls_back_each_unsuccessful_write()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let user = editor();
        let action = Action::new("archive").handler(archive);
        let projects = projects(&case).actions([&action]);
        let except: Vec<u64> = serde_json::from_value(case["except"].clone())?;
        let selection = projects
            .select_all_records(&user)
            .filter(Project::status, "open")
            .except(except)
            .await?;
        Project::find_or_fail(3)
            .await?
            .update()
            .status("closed")
            .await?;
        Project::find_or_fail(9)
            .await?
            .update()
            .status("open")
            .await?;
        let results = action
            .run_bulk(&projects, &user, &selection, "archived".to_owned())
            .continue_using(|result| result.status != BulkStatus::Unknown)
            .await?;
        assert_eq!(json!(results), case["mixed"]);
        let committed = Project::query()
            .filter(Project::status.eq("archived"))
            .order_by(Project::id.asc())
            .pluck(Project::id)
            .await?;
        assert_eq!(json!(committed), case["committed"]);
        for (keys, expected) in [
            ([4, 5, 6], BulkStatus::Failed),
            ([4, 7, 8], BulkStatus::Unknown),
        ] {
            let selection = projects.select_records(&user, keys).await?;
            let results = action
                .run_bulk(&projects, &user, &selection, "other".to_owned())
                .await?;
            assert_eq!(
                results
                    .iter()
                    .map(|result| result.status)
                    .collect::<Vec<_>>(),
                [BulkStatus::Rejected, expected, BulkStatus::Unattempted]
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_run_orders_string_keys_and_never_reports_a_post_commit_error_as_a_rollback()
-> laravel::Result<()> {
    async fn publish(_: &User, mut project: Project) -> laravel::Result<()> {
        project.update().status("published").await?;
        db::after_commit(|| async { Err(ActionFailed.into()) }).await
    }

    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        db::table("projects")
            .insert(values! {
                id: 10, organization_id: 7, active: true, name: "New", status: "open", budget: 1,
            })
            .await?;
        let user = editor();
        let action = Action::new("publish").record_handler(publish);
        let projects = projects(&case).actions([&action]);
        let selection = projects.select_records(&user, [2, 10]).await?;
        let results = action.run_bulk(&projects, &user, &selection).await?;
        assert_eq!(
            json!(results),
            json!([
                {"key":"10","status":"unknown"}, {"key":"2","status":"unattempted"}
            ])
        );
        assert_eq!(Project::find_or_fail(10).await?.status, "published");
        assert_eq!(Project::find_or_fail(2).await?.status, "open");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_run_rechecks_the_list_view_policy_and_original_revision_without_expanding_access()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let case = seed().await?;
        let mut user = editor();
        let action = Action::new("archive")
            .record_handler(archive_project)
            .requires_read_identifier(true);
        let projects = projects(&case)
            .authorize_record_using(|user: &User, project: &Project| {
                project.id != if user.email == "changed" { 3 } else { 8 }
            })
            .read_identifier_using(|project| project.budget)
            .actions([&action]);
        let selection = projects
            .select_records(&user, [1, 2, 3, 4, 6, 8])
            .list("active")
            .await?;
        Project::find_or_fail(1).await?.update().budget(2).await?;
        Project::query().filter(Project::id.eq(2)).delete().await?;
        Project::find_or_fail(4)
            .await?
            .update()
            .active(false)
            .await?;
        user.email = "changed".to_owned();
        let results = action.run_bulk(&projects, &user, &selection).await?;
        assert_eq!(
            json!(results),
            json!([
                {"key":"1","status":"rejected"}, {"key":"2","status":"rejected"},
                {"key":"3","status":"rejected"}, {"key":"4","status":"rejected"},
                {"key":"6","status":"completed"}
            ])
        );
        assert_eq!(
            Project::query()
                .filter(Project::active.eq(false))
                .order_by(Project::id.asc())
                .pluck(Project::id)
                .await?,
            [4, 6]
        );
        Ok(())
    })
    .await
}
