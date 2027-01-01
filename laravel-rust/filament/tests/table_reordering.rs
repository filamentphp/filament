//! Reordering through model queries, resource lists and application-provided records.
#![cfg(feature = "database")]

use crate::common;

use std::sync::{Arc, Mutex};

use filament::actions::Action;
use filament::resources::filters::TernaryFilter;
use filament::resources::{Record, RecordList, Resource};
use filament::tables::{
    Direction, PaginationMode, ReorderRecordsTrigger, ReorderingIndicator, Table, TextColumn,
};
use filament::{Attribute, Attributes, Context, Page, Panel};
use laravel::auth::{Access, Authenticatable, RememberToken};
use laravel::db::{self, Builder, values};
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::pagination::Paginator;
use laravel::testing::prelude::*;
use laravel::{Application, Enum};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::migrations::resources as migrations;

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: u64,
    email: String,
    organization_id: i64,
    editor: bool,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

fn editor() -> User {
    User {
        id: 1,
        organization_id: 7,
        editor: true,
        ..User::default()
    }
}

fn table_app(panel: Panel) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create()
}

#[model(table = "projects")]
struct Task {
    id: u64,
    #[column("organization_id")]
    parent_id: i64,
    name: String,
    #[column("budget")]
    position: i64,
}

fn cases() -> Value {
    serde_json::from_str(include_str!("../../../conformance/table-reordering.json")).unwrap()
}

async fn seed() -> laravel::Result<()> {
    for row in cases()["records"].as_array().unwrap() {
        db::table("projects").insert(values! {
            id: row["id"].as_u64().unwrap(), organization_id: row["parent_id"].as_i64().unwrap(),
            name: row["name"].as_str().unwrap(), budget: row["position"].as_i64().unwrap(),
            status: "open", active: true,
        }).await?;
    }
    Ok(())
}

async fn positions() -> laravel::Result<Value> {
    Ok(json!(
        Task::query()
            .order_by(Task::id)
            .get()
            .await?
            .iter()
            .map(|task| task.position)
            .collect::<Vec<_>>()
    ))
}

fn keys(response: &Value) -> Value {
    Value::Array(
        response["result"]["records"]
            .as_array()
            .unwrap()
            .iter()
            .map(|row| row["key"].clone())
            .collect(),
    )
}

fn tasks() -> Table {
    Table::new()
        .query(Task::query().filter(Task::parent_id.eq(7)))
        .columns([TextColumn::new(Task::name).searchable(true).sortable(true)])
        .record_url("/tasks")
        .paginated([2])
        .reorderable(Task::position)
}

#[laravel::test]
async fn scoped_moves_follow_the_shared_order_and_reject_replay() -> laravel::Result<()> {
    for case in cases()["cases"].as_array().unwrap() {
        let paginated = case["paginated"] == true;
        let table = tasks()
            .reorderable("projects.position")
            .reorderable_direction(if case["direction"] == "desc" {
                Direction::Desc
            } else {
                Direction::Asc
            })
            .paginated_while_reordering(paginated);
        let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
        app.scope(seed).await?;
        let call = |method, arguments| {
            app.post(common::PAGE)
                .acting_as(&editor())
                .json(common::call("table", method, arguments, json!({})))
        };
        let mut arguments = case["arguments"].clone();
        arguments["reordering"] = true.into();
        let response = call("getRecords", arguments.clone())
            .await
            .assert_ok()
            .json();
        assert_eq!(keys(&response), case["keys"], "{}", case["name"]);
        let table = &response["result"];
        assert_eq!(
            table["paginationPageOptions"],
            if paginated { json!([2]) } else { json!([]) }
        );
        assert_eq!(
            table["reorderRecordsTriggerAction"]["props"]["label"],
            "Finish reordering records"
        );
        assert_eq!(table["hasRecordUrl"], false);
        assert_eq!(table["reordering"], true);
        assert_eq!(table["sort"], arguments["sort"]);
        let mut save = arguments.clone();
        save["movedKey"] = case["movedKey"].clone();
        save["toIndex"] = case["toIndex"].clone();
        save["reorderToken"] = table["reorderToken"].clone();
        call("reorderTable", save.clone()).await.assert_ok();
        assert_eq!(app.scope(positions).await?, case["positionsById"]);
        let fresh = call("getRecords", arguments).await.assert_ok().json();
        assert_eq!(keys(&fresh), case["order"]);
        call("reorderTable", save).await.assert_status(409);
    }
    Ok(())
}

#[laravel::test]
async fn reordering_suspends_default_and_requested_groups_until_the_next_normal_read()
-> laravel::Result<()> {
    let table = tasks().list(
        RecordList::new()
            .groups([Task::name])
            .default_group(Task::name),
    );
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(seed).await?;
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    let ordinary = call("getRecords", json!({})).await.assert_ok().json();
    assert_eq!(ordinary["result"]["grouping"], "name");
    assert_eq!(ordinary["result"]["records"][0]["group"]["key"], "Oak");
    for arguments in [
        json!({"reordering":true}),
        json!({"reordering":true,"grouping":"name","groupingDirection":"desc"}),
    ] {
        let response = call("getRecords", arguments).await.assert_ok().json();
        assert_eq!(keys(&response), json!(["13", "12", "11", "14"]));
        let result = &response["result"];
        for key in ["groups", "grouping", "groupingDirection"] {
            assert!(result.get(key).is_none());
        }
        assert!(
            result["records"]
                .as_array()
                .unwrap()
                .iter()
                .all(|record| record.get("group").is_none())
        );
    }
    let read = json!({"reordering":true,"grouping":false,"groupingDirection":42});
    let response = call("getRecords", read.clone()).await.assert_ok().json();
    let mut save = read;
    save["movedKey"] = json!("14");
    save["toIndex"] = json!(0);
    save["reorderToken"] = response["result"]["reorderToken"].clone();
    call("reorderTable", save).await.assert_ok();
    assert_eq!(app.scope(positions).await?, json!([4, 3, 2, 1, 5]));
    let restored = call("getRecords", json!({})).await.assert_ok().json();
    assert_eq!(restored["result"]["grouping"], "name");
    assert_eq!(keys(&restored), keys(&ordinary));
    Ok(())
}

#[laravel::test]
async fn a_single_move_can_reorder_more_than_the_request_value_limit() -> laravel::Result<()> {
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([tasks()])]));
    app.scope(async || {
        for chunk in (1..=1001).collect::<Vec<i64>>().chunks(100) {
            let rows = chunk.iter().map(|&id| values! {
                id: id, organization_id: 7, name: "Task", budget: id, status: "open", active: true,
            }).collect::<Vec<_>>();
            db::table("projects").insert(rows).await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    let response = call("getRecords", json!({"reordering": true}))
        .await
        .assert_ok()
        .json();
    call(
        "reorderTable",
        json!({
            "reordering": true, "movedKey": "1001", "toIndex": 0,
            "reorderToken": response["result"]["reorderToken"],
        }),
    )
    .await
    .assert_ok();
    let mut expected = (1..=1001).collect::<Vec<_>>();
    expected.rotate_left(1);
    assert_eq!(app.scope(positions).await?, json!(expected));
    Ok(())
}

#[laravel::test]
async fn a_ternary_filters_blank_query_preserves_the_positions_it_hides() -> laravel::Result<()> {
    let oak = |_: &Context, query: Builder<Task>| query.filter(Task::name.like("Oak%"));
    let table = tasks().filters([TernaryFilter::new("oak")
        .queries(oak, |_, query: Builder<Task>| {
            query.filter(!Task::name.like("Oak%"))
        })
        .blank_query(oak)]);
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(seed).await?;
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    let response = call("getRecords", json!({"reordering":true}))
        .await
        .assert_ok()
        .json();
    assert_eq!(keys(&response), json!(["13", "11", "14"]));
    let token = response["result"]["reorderToken"].clone();
    call(
        "reorderTable",
        json!({"reordering":true,"movedKey":"13","toIndex":2,"reorderToken":token}),
    )
    .await
    .assert_ok();
    assert_eq!(app.scope(positions).await?, json!([4, 6, 12, 8, 5]));
    Ok(())
}

#[laravel::test]
async fn invalid_orders_and_ties_across_page_boundaries_never_reach_hooks() -> laravel::Result<()> {
    let table = tasks()
        .paginated_while_reordering(true)
        .before_reordering(|_, _| async { panic!("invalid move reached the hook") });
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(seed).await?;
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    let read = json!({"reordering":true,"page":2});
    let result = call("getRecords", read.clone()).await.assert_ok().json();
    let mut save =
        json!({"reordering":true,"page":2,"reorderToken":result["result"]["reorderToken"]});
    for (key, index) in [("15", 0), ("13", 0), ("14", -1), ("14", 2)] {
        save["movedKey"] = json!(key);
        save["toIndex"] = json!(index);
        call("reorderTable", save.clone()).await.assert_status(409);
    }
    for (key, index) in [
        (json!(11), json!(0)),
        (json!("14"), json!("0")),
        (json!("14"), json!(0.5)),
        (json!(null), json!(1)),
    ] {
        save["movedKey"] = key;
        save["toIndex"] = index;
        call("reorderTable", save.clone()).await.assert_status(422);
    }
    save["movedKey"] = json!("14");
    save["toIndex"] = json!(1);
    call("reorderTable", save.clone()).await.assert_ok();
    save["toIndex"] = json!(0);
    save["search"] = json!("Oak");
    call("reorderTable", save.clone()).await.assert_status(409);
    save.as_object_mut().unwrap().remove("search");
    for (id, position, page, order) in [
        (12, 8, 2, ["14", "12"]),
        (12, 8, 1, ["11", "13"]),
        (12, 4, 1, ["13", "12"]),
    ] {
        app.scope(async || {
            Task::find_or_fail(id)
                .await?
                .update()
                .position(position)
                .await
        })
        .await?;
        save["page"] = json!(page);
        save["movedKey"] = json!(order[0]);
        call("reorderTable", save.clone()).await.assert_status(409);
        let result = call("getRecords", json!({"reordering":true, "page":page}))
            .await
            .assert_ok()
            .json();
        assert_eq!(keys(&result), json!([order[1], order[0]]));
        save["reorderToken"] = result["result"]["reorderToken"].clone();
        call("reorderTable", save.clone()).await.assert_status(422);
    }
    Ok(())
}

#[laravel::test]
async fn policy_and_record_checks_run_in_the_transaction_and_a_failed_hook_rolls_back()
-> laravel::Result<()> {
    let events = Arc::new(Mutex::new(Vec::new()));
    let hooks = Arc::clone(&events);
    let tasks = Resource::new(Task::query)
        .slug("tasks")
        .modify_query_using(|user: &User, query| {
            query.filter(Task::parent_id.eq(user.organization_id))
        })
        .authorize_reorder_using(|user: &User| {
            if user.editor {
                Access::allow()
            } else {
                Access::deny_as_not_found()
            }
        })
        .authorize_record_using(|_: &User, task: &Task| task.name != "Hidden")
        .authorize_edit_using(|_: &User, task: &Task| {
            assert!(db::in_transaction().unwrap());
            task.name != "Locked"
        })
        .table(move |table| {
            let hooks = Arc::clone(&hooks);
            table
                .columns([TextColumn::new(Task::name)])
                .reorderable(Task::position)
                .authorize_reorder(|context: Context| async move {
                    Ok(Access::from(context.request().header("Deny").is_none()))
                })
                .paginated([2])
                .pagination_mode(PaginationMode::Cursor)
                .paginated_while_reordering(true)
                .before_reordering(move |_, order| {
                    hooks.lock().unwrap().push(order);
                    async { Ok(()) }
                })
                .after_reordering(|context, _| async move {
                    if context.request().header("Rollback").is_some() {
                        return Err(laravel::abort(409));
                    }
                    Ok(())
                })
        });
    let page = Page::new("settings").content([tasks.get_table()]);
    let app = table_app(Panel::new("admin").resources([tasks]).pages([page]));
    app.scope(seed).await?;
    let call = |user: &User, method, arguments| {
        app.post(common::PAGE).acting_as(user).json(common::call(
            "tasks",
            method,
            arguments,
            json!({}),
        ))
    };
    let read = json!({"reordering":true,"page":2});
    let response = call(&editor(), "getRecords", read).await.assert_ok().json();
    assert_eq!(keys(&response), json!(["11", "14"]));
    assert_eq!(response["result"]["hasMore"], false);
    let save = json!({"reordering":true,"page":2,"movedKey":"14","toIndex":0,"reorderToken":response["result"]["reorderToken"]});
    call(
        &User {
            editor: false,
            ..editor()
        },
        "reorderTable",
        save.clone(),
    )
    .await
    .assert_not_found();
    call(&editor(), "reorderTable", save.clone())
        .header("Deny", "yes")
        .await
        .assert_forbidden();
    for name in ["Locked", "Hidden"] {
        app.scope(async || Task::find_or_fail(11).await?.update().name(name).await)
            .await?;
        call(&editor(), "reorderTable", save.clone())
            .await
            .assert_forbidden();
    }
    assert!(events.lock().unwrap().is_empty());
    app.scope(async || Task::find_or_fail(11).await?.update().name("Oak").await)
        .await?;
    call(&editor(), "reorderTable", save.clone())
        .header("Rollback", "yes")
        .await
        .assert_status(409);
    assert_eq!(app.scope(positions).await?, json!([8, 6, 4, 12, 5]));
    call(&editor(), "reorderTable", save).await.assert_ok();
    assert_eq!(app.scope(positions).await?, json!([12, 6, 4, 8, 5]));
    assert_eq!(
        events.lock().unwrap().as_slice(),
        [["14", "11"], ["14", "11"]]
    );
    Ok(())
}

#[derive(Clone, Copy, Deserialize, Serialize, Enum)]
enum TaskAttribute {
    Name,
    Position,
    OpenPosition,
    CustomPosition,
}

impl Attributes for TaskAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new(Task::name),
            Self::OpenPosition => Attribute::new(Task::position),
            Self::CustomPosition => Attribute::new("position")
                .authorize_view(|context: Context| async move {
                    let record = context.subject::<Record<String>>()?;
                    Ok(Access::from(match record {
                        None => context.request().header("HidePosition").is_none(),
                        Some(record) => {
                            record.key != "1" || context.request().header("DenyView").is_none()
                        }
                    }))
                })
                .authorize_update(|context: Context| async move {
                    Ok(Access::from(
                        context
                            .subject::<Record<String>>()?
                            .is_none_or(|record| record.key != "1")
                            || context.request().header("DenyUpdate").is_none(),
                    ))
                }),
            Self::Position => Attribute::new(Task::position)
                .authorize_view(|context: Context| async move {
                    Ok(Access::from(
                        context.subject::<Task>()?.is_some()
                            || context.request().header("HidePosition").is_none(),
                    ))
                })
                .authorize_update(|context: Context| async move {
                    Ok(
                        if context.subject::<Task>()?.is_some_and(|task| task.id == 14) {
                            Access::deny_as_not_found()
                        } else {
                            Access::allow()
                        },
                    )
                }),
        }
    }
}

#[laravel::test]
async fn both_the_resource_and_the_column_can_deny_sorting_or_writing_the_position()
-> laravel::Result<()> {
    for (declared, bound) in [
        (TaskAttribute::Position, None),
        (TaskAttribute::Position, Some(TaskAttribute::OpenPosition)),
        (TaskAttribute::OpenPosition, Some(TaskAttribute::Position)),
    ] {
        let tasks = Resource::<_, User>::new(Task::query)
            .slug("tasks")
            .attributes([TaskAttribute::Name, declared].as_slice())
            .table(move |table| {
                let mut columns = vec![TextColumn::new(Task::name)];
                if let Some(case) = bound {
                    columns.push(TextColumn::from_attribute(case));
                }
                table
                    .columns(columns)
                    .reorderable(Task::position)
                    .before_reordering(|_, _| async { panic!("denied position reached hook") })
            });
        let page = Page::new("settings").content([tasks.get_table()]);
        let app = table_app(Panel::new("admin").resources([tasks]).pages([page]));
        app.scope(seed).await?;
        let call = |method, arguments| {
            app.post(common::PAGE)
                .acting_as(&editor())
                .json(common::call("tasks", method, arguments, json!({})))
        };
        let denied = call("getRecords", json!({"reordering":true}))
            .header("HidePosition", "yes")
            .await
            .assert_ok()
            .json();
        assert!(
            denied["result"]
                .get("reorderRecordsTriggerAction")
                .is_none()
        );
        assert!(denied["result"].get("reorderToken").is_none());
        let ordinary = call("getRecords", json!({}))
            .header("HidePosition", "yes")
            .await
            .assert_ok()
            .json();
        assert_eq!(keys(&denied), keys(&ordinary));
        let response = call("getRecords", json!({"reordering":true}))
            .await
            .assert_ok()
            .json();
        let save = json!({"reordering":true,"movedKey":"14","toIndex":0,"reorderToken":response["result"]["reorderToken"]});
        call("reorderTable", save.clone())
            .header("HidePosition", "yes")
            .await
            .assert_forbidden();
        call("reorderTable", save).await.assert_not_found();
        assert_eq!(app.scope(positions).await?, json!([8, 6, 4, 12, 5]));
    }
    Ok(())
}

#[laravel::test]
async fn custom_moves_check_attribute_access_and_both_page_boundaries_before_hooks()
-> laravel::Result<()> {
    let prioritize = Action::new("prioritize").handler(|_: &User, input: Value| async move {
        assert_eq!(input, json!({"order":["2","1"], "positions":[1,2]}));
        Ok(())
    });
    let projects = Arc::new(Resource::<_, User>::new(Task::query).actions([&prioritize]));
    let table = Table::new()
        .columns([
            TextColumn::new("name"),
            TextColumn::from_attribute(TaskAttribute::CustomPosition),
        ])
        .list(RecordList::new().default_group("name"))
        .paginated([2])
        .paginated_while_reordering(true)
        .records(|context, options| async move {
            if context.request().header("HidePosition").is_some() {
                assert!(!options.is_reordering);
                assert!(options.sort.is_none());
                assert_eq!(options.grouping.as_deref(), Some("name"));
            } else {
                assert!(options.is_reordering);
                assert!(options.grouping.is_none());
                assert_eq!(options.grouping_direction, Direction::Asc);
                assert_eq!(options.sort.as_deref(), Some("position"));
            }
            let rows = if options.page == 1 { [1, 2] } else { [3, 4] };
            let records = rows
                .into_iter()
                .map(|key| {
                    let slot = if key == 3 && context.request().header("Tie").is_some() {
                        json!("2")
                    } else {
                        json!(key)
                    };
                    Record::new(
                        key.to_string(),
                        [("name", json!("Oak")), ("position", slot)],
                    )
                })
                .collect();
            let wrong_size = context.request().header("WrongSize").is_some();
            let wrong_neighbor =
                options.page == 2 && context.request().header("WrongPage").is_some();
            Ok(Paginator::new(
                records,
                4,
                options.per_page + u64::from(wrong_size),
                options.page + u64::from(wrong_neighbor),
            ))
        })
        .reorderable("position")
        .reorder_records_using(prioritize.for_user(&projects)?)
        .before_reordering(|context, _| async move {
            assert!(context.request().header("Valid").is_some());
            Ok(())
        });
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    let read = json!({"reordering":true});
    let denied = call("getRecords", read.clone())
        .header("HidePosition", "yes")
        .await
        .assert_ok()
        .json();
    let denied = &denied["result"];
    assert!(denied.get("reorderToken").is_none());
    assert!(denied.get("reorderRecordsTriggerAction").is_none());
    let result = call("getRecords", read).await.assert_ok().json();
    let save = json!({"reordering":true,"grouping":"name","groupingDirection":"desc","movedKey":"2","toIndex":0,"reorderToken":result["result"]["reorderToken"]});
    for header in ["HidePosition", "DenyView", "DenyUpdate"] {
        call("reorderTable", save.clone())
            .header(header, "yes")
            .await
            .assert_forbidden();
    }
    for header in ["WrongSize", "WrongPage"] {
        call("reorderTable", save.clone())
            .header(header, "yes")
            .await
            .assert_status(409);
    }
    for (page, key) in [(1, "2"), (2, "4")] {
        let result = call("getRecords", json!({"reordering":true,"page":page}))
            .header("Tie", "yes")
            .await
            .assert_ok()
            .json();
        call("reorderTable", json!({"reordering":true,"page":page,"movedKey":key,"toIndex":0,"reorderToken":result["result"]["reorderToken"]}))
            .header("Tie", "yes").await.assert_status(422);
    }
    call("reorderTable", save)
        .header("Valid", "yes")
        .await
        .assert_ok();
    Ok(())
}

#[derive(Clone, Debug, Deserialize, PartialEq)]
struct Order {
    order: Vec<String>,
    positions: Vec<i64>,
}

#[laravel::test]
async fn a_shared_action_replaces_the_model_update_inside_the_same_transaction()
-> laravel::Result<()> {
    let prioritize = Action::new("prioritize").handler(|_: &User, input: Order| async move {
        assert!(db::in_transaction()?);
        assert_eq!(input.order, ["14", "13", "12", "11"]);
        for (key, position) in input.order.iter().zip(input.positions) {
            Task::find_or_fail(key.parse::<u64>()?)
                .await?
                .update()
                .position(position * 10)
                .await?;
        }
        Ok(())
    });
    let projects = Arc::new(Resource::<_, User>::new(Task::query).actions([&prioritize]));
    let table = tasks()
        .reorder_records_using(prioritize.for_user(&projects)?)
        .after_reordering(|context, _| async move {
            if context.request().header("Rollback").is_some() {
                return Err(laravel::abort(409));
            }
            Ok(())
        });
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(seed).await?;
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    let read = call("getRecords", json!({"reordering":true}))
        .await
        .assert_ok()
        .json();
    let save = json!({"reordering":true,"movedKey":"14","toIndex":0,"reorderToken":read["result"]["reorderToken"]});
    call("reorderTable", save.clone())
        .header("Rollback", "yes")
        .await
        .assert_status(409);
    assert_eq!(app.scope(positions).await?, json!([8, 6, 4, 12, 5]));
    call("reorderTable", save).await.assert_ok();
    assert_eq!(app.scope(positions).await?, json!([40, 30, 20, 10, 5]));
    Ok(())
}

#[laravel::test]
async fn reordering_rechecks_the_condition_and_rejects_pages_on_an_unpaged_list()
-> laravel::Result<()> {
    let table = tasks().reorderable_condition(|context: Context| async move {
        Ok(context.request().header("Locked").is_none())
    });
    let page = Page::new("settings").content((
        table,
        ReorderRecordsTrigger::new(),
        ReorderingIndicator::new(),
    ));
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(seed).await?;
    app.get(common::PAGE)
        .acting_as(&editor())
        .await
        .assert_inertia()
        .equals("page.schema.1.type", "table-reorder-trigger")
        .equals("page.schema.2.type", "table-reordering-indicator");
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    call("getRecords", json!({"reordering":true,"page":2}))
        .await
        .assert_status(422);
    let read = call("getRecords", json!({"reordering":true}))
        .await
        .assert_ok()
        .json();
    call("reorderTable", json!({"reordering":true,"movedKey":"14","toIndex":0,"reorderToken":read["result"]["reorderToken"]}))
        .header("Locked", "yes").await.assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn custom_records_use_the_registered_user_handler_both_inside_and_outside_the_table()
-> laravel::Result<()> {
    let calls = Arc::new(Mutex::new(Vec::new()));
    let log = Arc::clone(&calls);
    let prioritize = Action::new("prioritize")
        .authorize(|context: Context| async move { Ok(context.request().header("Deny").is_none()) })
        .handler(move |_: &User, input: Order| {
            log.lock().unwrap().push(input);
            async { Ok(()) }
        });
    let projects = Arc::new(Resource::<_, User>::new(Task::query).actions([&prioritize]));
    let table = Table::new()
        .columns([TextColumn::new("name")])
        .records(|_, options| async move {
            assert!(!options.is_paginated);
            if options.is_reordering {
                assert_eq!(options.sort.as_deref(), Some("position"));
            }
            Ok(vec![
                Record::new("01".to_owned(), [("name", json!("Oak"))]),
                Record::new("1".to_owned(), [("name", json!("Ash"))]),
            ])
        })
        .reorderable("position")
        .reorder_records_using(prioritize.for_user(&projects)?)
        .before_reordering(|context, _| async move {
            assert!(context.request().header("Deny").is_none());
            Ok(())
        })
        .reorder_records_trigger_action(|context, action, active| {
            action
                .button()
                .icon("")
                .label(if active { "Done" } else { "Prioritize" })
                .extra_attributes([("data-priority", "tasks")])
                .disabled(context.request().header("Disable").is_some())
                .hidden(|context: Context| async move {
                    Ok(context.request().header("Hide").is_some())
                })
                .authorize(|context: Context| async move {
                    Ok(context.request().header("DenyTrigger").is_none())
                })
        });
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    let call = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("table", method, arguments, json!({})))
    };
    call("getRecords", json!({}))
        .header("Disable", "yes")
        .await
        .assert_ok()
        .assert_json_path("result.reorderRecordsTriggerAction.type", "button")
        .assert_json_path("result.reorderRecordsTriggerAction.props.disabled", true)
        .assert_json_path(
            "result.reorderRecordsTriggerAction.props.extraAttributes.data-priority",
            "tasks",
        )
        .assert_json_path(
            "result.reorderRecordsTriggerAction.props.label",
            "Prioritize",
        );
    for header in ["Hide", "DenyTrigger"] {
        let response = call("getRecords", json!({"reordering":true}))
            .header(header, "yes")
            .await
            .assert_ok()
            .assert_json_path("result.reordering", true)
            .json();
        assert!(
            response["result"]
                .get("reorderRecordsTriggerAction")
                .is_none()
        );
    }
    let response = call("getRecords", json!({"reordering":true}))
        .await
        .assert_ok()
        .assert_json_path("result.reorderRecordsTriggerAction.props.label", "Done")
        .assert_json_path("result.reorderRecordsTriggerAction.props.icon", Value::Null)
        .json();
    let input = Order {
        order: vec!["1".to_owned(), "01".to_owned()],
        positions: vec![1, 2],
    };
    let save = json!({"reordering":true,"movedKey":"1","toIndex":0,"reorderToken":response["result"]["reorderToken"]});
    call("reorderTable", save.clone())
        .header("Deny", "yes")
        .await
        .assert_forbidden();
    call("reorderTable", save).await.assert_ok();
    app.scope(async || prioritize.run(&projects, &editor(), input.clone()).await)
        .await?;
    assert_eq!(calls.lock().unwrap().as_slice(), [input.clone(), input]);
    Ok(())
}
