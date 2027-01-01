use std::panic::catch_unwind;
use std::sync::{Arc, Mutex};

use filament::actions::{
    Action, ActionFailed, ActionGroupItem, BulkAction, DeleteAction, DeleteBulkAction,
};
use filament::resources::Resource;
use filament::tables::{Table, TextColumn};
use filament::{Context, Page, Panel};
use laravel::Application;
use laravel::db::{self, values};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Project, User, common, editor, scoped_projects, table_app};

/// Inserts the fixture's projects that are missing.
async fn seed() -> laravel::Result<Value> {
    let case: Value = serde_json::from_str(include_str!(
        "../../../../conformance/delete-bulk-action.json"
    ))?;
    let locked = case["locked"].as_array().unwrap();
    for key in case["projects"].as_array().unwrap() {
        let id = key.as_u64().unwrap();
        if Project::query().filter(Project::id.eq(id)).exists().await? {
            continue;
        }
        let status = if locked.contains(key) {
            "locked"
        } else {
            "open"
        };
        db::table("projects")
            .insert(values! {
                id: id, organization_id: 7, active: true, name: "Launch", status: status, budget: 1,
            })
            .await?;
    }
    Ok(case)
}

fn locked_projects() -> Resource<Project, User> {
    scoped_projects()
        .authorize_delete_using(|_: &User, project: &Project| project.status != "locked")
}

fn resource_app(
    projects: Resource<Project, User>,
    bulk: DeleteBulkAction<Project, User>,
) -> Application {
    let projects = projects.table(move |table| {
        table
            .columns([TextColumn::new(Project::status)])
            .toolbar_actions([bulk.clone()])
    });
    let settings = Page::new("settings").content([projects.get_table()]);
    table_app(
        Panel::new("admin")
            .middleware(common::request_locale)
            .resources([projects])
            .pages([settings]),
    )
}

fn query_app(bulk: DeleteBulkAction<Project, User>) -> Application {
    let table = Table::new()
        .query(|_: Context| async { Ok(Project::query()) })
        .columns([TextColumn::new(Project::status)])
        .toolbar_actions([bulk]);
    table_app(
        Panel::new("admin")
            .middleware(common::request_locale)
            .pages([Page::new("settings").content([table])]),
    )
}

async fn select(app: &Application, table: &str, arguments: Value) -> Value {
    app.post(common::PAGE)
        .acting_as(&editor())
        .json(common::call(table, "getRecords", arguments, json!({})))
        .await
        .assert_ok()
        .json()["result"]["recordSelection"]["token"]
        .clone()
}

async fn select_all(app: &Application, table: &str, except: &[&str]) -> Value {
    let token = select(app, table, json!({"selectAll": true})).await;
    if except.is_empty() {
        return token;
    }
    select(app, table, json!({"selection": token, "deselect": except})).await
}

async fn delete(app: &Application, table: &str, token: &Value, locale: &str) -> TestResponse {
    run_bulk(app, table, "delete", token, locale).await
}

async fn run_bulk(
    app: &Application,
    table: &str,
    key: &str,
    token: &Value,
    locale: &str,
) -> TestResponse {
    app.post(common::PAGE)
        .acting_as(&editor())
        .header("X-Locale", locale)
        .json(json!({
            "component": format!("{table}.toolbarActions.{key}"), "method": "action",
            "table": {"component": table, "selection": token},
        }))
        .await
}

async fn remaining() -> laravel::Result<Vec<u64>> {
    Project::query()
        .order_by(Project::id.asc())
        .pluck(Project::id)
        .await
}

fn find<'a>(node: &'a Value, key: &str) -> Option<&'a Value> {
    match node {
        Value::Object(object) if object.get("key").and_then(Value::as_str) == Some(key) => {
            Some(node)
        }
        Value::Object(object) => object.values().find_map(|value| find(value, key)),
        Value::Array(items) => items.iter().find_map(|value| find(value, key)),
        _ => None,
    }
}

fn statuses(response: &Value) -> Vec<&str> {
    response["result"]["bulkResults"]
        .as_array()
        .unwrap()
        .iter()
        .map(|result| result["status"].as_str().unwrap())
        .collect()
}

#[laravel::test]
async fn deletes_every_selected_record_it_may_and_summarizes_the_rest() -> laravel::Result<()> {
    for (locale, on_resource) in [("en", true), ("ar", true), ("en", false), ("ar", false)] {
        let (app, table) = if on_resource {
            (
                resource_app(locked_projects(), DeleteBulkAction::new()),
                "projects",
            )
        } else {
            let bulk = DeleteBulkAction::new().authorize_individual_records(
                |_: &User, project: &Project| project.status != "locked",
            );
            (query_app(bulk), "table")
        };
        app.scope(async || {
            let case = seed().await?;
            for run in case["cases"].as_array().unwrap() {
                let keys = |list: &Value| -> Vec<String> {
                    list.as_array()
                        .unwrap()
                        .iter()
                        .map(ToString::to_string)
                        .collect()
                };
                let token = if let Some(selected) = run.get("select") {
                    select(&app, table, json!({"select": keys(selected)})).await
                } else {
                    let except = keys(&run["except"]);
                    let except: Vec<&str> = except.iter().map(String::as_str).collect();
                    select_all(&app, table, &except).await
                };
                delete(&app, table, &token, locale)
                    .await
                    .assert_ok()
                    .assert_json_path("result.bulkResults", run["results"].clone())
                    .assert_json_path("result.message", run["messages"][locale].clone());
                assert_eq!(
                    json!(remaining().await?),
                    run["remaining"],
                    "{locale} {table}"
                );
                seed().await?;
            }

            let read = app
                .post(common::PAGE)
                .acting_as(&editor())
                .header("X-Locale", locale)
                .json(common::call(table, "getRecords", json!({}), json!({})))
                .await
                .assert_ok()
                .json();
            let action = find(&read["result"], &format!("{table}.toolbarActions.delete")).unwrap();
            assert_eq!(action["props"]["color"], case["color"]);
            let heading = action["surfaces"]["modal"]["props"]["heading"]
                .as_str()
                .unwrap();
            if locale == "en" {
                assert_eq!(action["props"]["label"], case["label"]);
                assert_eq!(
                    action["props"]["successNotificationTitle"],
                    case["notification"]
                );
                assert_eq!(heading, case["heading"]);
                assert_eq!(
                    action["surfaces"]["modal"]["props"]["submitActionLabel"],
                    case["submit"]
                );
            } else {
                assert_ne!(action["props"]["label"], case["label"]);
                assert_ne!(
                    action["surfaces"]["modal"]["props"]["submitActionLabel"],
                    case["submit"]
                );
                assert!(heading.ends_with(" Projects") && heading != case["heading"]);
            }
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn runs_the_registered_delete_with_its_hooks_unless_the_bulk_action_writes_on_its_own()
-> laravel::Result<()> {
    for (key, own) in [
        ("delete", false),
        ("deleteSelected", false),
        ("delete", true),
    ] {
        let calls = Arc::new(Mutex::new(Vec::new()));
        let registered = Arc::clone(&calls);
        let delete = DeleteAction::new().before(move |_: &User, project: Project| {
            let calls = Arc::clone(&registered);
            async move {
                calls
                    .lock()
                    .unwrap()
                    .push(format!("registered:{}", project.id));
                Ok(())
            }
        });
        let mut bulk = DeleteBulkAction::new().key(key);
        if own {
            let calls = Arc::clone(&calls);
            bulk = bulk.using(move |_: &User, project: Project| {
                let calls = Arc::clone(&calls);
                async move {
                    calls.lock().unwrap().push(format!("own:{}", project.id));
                    project.delete().await
                }
            });
        }
        let app = resource_app(locked_projects().actions([&delete]), bulk);
        app.scope(async || {
            seed().await?;
            let token = select(&app, "projects", json!({"select": ["1", "2", "3"]})).await;
            let response = run_bulk(&app, "projects", key, &token, "en")
                .await
                .assert_ok()
                .json();
            assert_eq!(statuses(&response), ["completed", "rejected", "completed"]);
            let expected = if own {
                ["own:1", "own:3"]
            } else {
                ["registered:1", "registered:3"]
            };
            assert_eq!(*calls.lock().unwrap(), expected);
            assert_eq!(remaining().await?, [2, 4, 5, 6]);
            Ok::<_, laravel::Error>(())
        })
        .await?;
    }
    Ok(())
}

#[laravel::test]
async fn fails_when_the_registered_delete_is_not_a_delete_action() -> laravel::Result<()> {
    let other = Action::new("delete")
        .record_handler(async |_: &User, _: Project| Ok::<_, laravel::Error>(()));
    let bulk = DeleteBulkAction::new().key("deleteSelected");
    let app = resource_app(locked_projects().actions([&other]), bulk);
    app.scope(async || {
        seed().await?;
        let token = select(&app, "projects", json!({"select": ["1"]})).await;
        run_bulk(&app, "projects", "deleteSelected", &token, "en")
            .await
            .assert_status(500);
        assert_eq!(remaining().await?, [1, 2, 3, 4, 5, 6]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn stops_only_when_an_outcome_is_unknown() -> laravel::Result<()> {
    let bulk = DeleteBulkAction::new().using(|_: &User, project: Project| async move {
        match project.id {
            1 => Err(ActionFailed.into()),
            4 => Err(laravel::Error::msg("lost the response")),
            _ => project.delete().await,
        }
    });
    let app = resource_app(locked_projects(), bulk);
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "projects", &[]).await;
        let response = delete(&app, "projects", &token, "en").await;
        let response = response.assert_ok().json();
        assert_eq!(
            statuses(&response),
            [
                "failed",
                "rejected",
                "completed",
                "unknown",
                "unattempted",
                "unattempted"
            ]
        );
        assert!(response["result"].get("message").is_none());
        assert_eq!(remaining().await?, [1, 2, 4, 5, 6]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn deletes_the_selection_with_one_query_per_chunk_when_given_a_reason() -> laravel::Result<()>
{
    assert!(
        catch_unwind(
            || DeleteBulkAction::<Project, User>::new().without_fetching_selected_records(" ")
        )
        .is_err()
    );
    let bulk = DeleteBulkAction::new()
        .without_fetching_selected_records(
            "Projects have no observers and any editor may delete them.",
        )
        .chunk_selected_records(2);
    let app = query_app(bulk);
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "table", &["3"]).await;
        Project::find_or_fail(6).await?.delete().await?;
        let response = delete(&app, "table", &token, "en").await.assert_ok().json();
        assert_eq!(
            statuses(&response),
            [
                "completed",
                "completed",
                "completed",
                "completed",
                "rejected"
            ]
        );
        assert_eq!(remaining().await?, [3]);
        Ok::<_, laravel::Error>(())
    })
    .await?;

    let fast = || {
        DeleteBulkAction::<Project, User>::new()
            .without_fetching_selected_records("Projects have no observers.")
    };
    assert!(
        catch_unwind(|| ActionGroupItem::from(
            fast().using(|_: &User, project: Project| async move { project.delete().await })
        ))
        .is_err()
    );
    assert!(
        catch_unwind(|| ActionGroupItem::from(
            fast().action(|_, _: Vec<Project>| async { Ok(()) })
        ))
        .is_err()
    );
    Ok(())
}

#[laravel::test]
async fn a_fast_delete_continues_after_a_refused_chunk_and_stops_when_a_commit_fails()
-> laravel::Result<()> {
    let bulk = DeleteBulkAction::<Project, User>::new()
        .without_fetching_selected_records("Projects have no observers.")
        .chunk_selected_records(2);
    let table = Table::new()
        .query(|_: Context| async { Ok(Project::query()) })
        .columns([TextColumn::new(Project::status)])
        .toolbar_actions([bulk]);
    // SQLite's deferred foreign key makes the second chunk fail at commit, not at delete.
    let app = common::configure([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([table])])])
    .with_env("DATABASE_URL", "sqlite::memory:")
    .with_auth(|auth, _| {
        auth.session::<laravel::model::Users<User>>();
    })
    .with_migrations(super::migrations())
    .create();
    app.scope(async || {
        seed().await?;
        let connection = db::default_connection()?;
        // Project 1's row refuses the delete statement, and project 3's row refuses the commit.
        for statement in [
            "PRAGMA foreign_keys = ON",
            "CREATE TABLE pins (project_id INTEGER REFERENCES projects(id))",
            "CREATE TABLE notes (project_id INTEGER REFERENCES projects(id) DEFERRABLE INITIALLY DEFERRED)",
            "INSERT INTO pins VALUES (1)",
            "INSERT INTO notes VALUES (3)",
        ] {
            connection.query(statement).statement().await?;
        }
        let token = select_all(&app, "table", &[]).await;
        let response = delete(&app, "table", &token, "en").await.assert_ok().json();
        assert_eq!(
            statuses(&response),
            ["failed", "failed", "unknown", "unknown", "unattempted", "unattempted"]
        );
        assert_eq!(remaining().await?, [1, 2, 3, 4, 5, 6]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn passes_only_permitted_records_to_its_own_callback_one_chunk_at_a_time()
-> laravel::Result<()> {
    let calls = Arc::new(Mutex::new(Vec::new()));
    let seen = Arc::clone(&calls);
    let bulk = DeleteBulkAction::new().chunk_selected_records(2).action(
        move |_, records: Vec<Project>| {
            let seen = Arc::clone(&seen);
            async move {
                let keys: Vec<u64> = records.iter().map(|project| project.id).collect();
                let unknown = keys.contains(&4);
                seen.lock().unwrap().push(keys);
                if unknown {
                    return Err(laravel::Error::msg("lost the response"));
                }
                Ok(())
            }
        },
    );
    let app = resource_app(locked_projects(), bulk);
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "projects", &[]).await;
        let response = delete(&app, "projects", &token, "en")
            .await
            .assert_ok()
            .json();
        assert_eq!(
            statuses(&response),
            [
                "completed",
                "rejected",
                "unknown",
                "unknown",
                "unattempted",
                "unattempted"
            ]
        );
        assert_eq!(*calls.lock().unwrap(), [vec![1], vec![3, 4]]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn customizes_the_failure_title_with_the_counts() -> laravel::Result<()> {
    let bulk = DeleteBulkAction::new()
        .authorize_individual_records(|_: &User, project: &Project| project.id != 1)
        .failure_notification_title(|_: Context, deleted: usize, total: usize| async move {
            if deleted == 0 {
                return Err(laravel::Error::msg("the title is unavailable"));
            }
            Ok(format!("{deleted} of {total} projects deleted."))
        });
    let app = query_app(bulk);
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "table", &[]).await;
        delete(&app, "table", &token, "en")
            .await
            .assert_ok()
            .assert_json_path(
                "result.message",
                "5 of 6 projects deleted. You don't have permission to delete 1.",
            );
        assert_eq!(remaining().await?, [1]);
        // A failing title falls back to the default instead of hiding the results.
        let token = select_all(&app, "table", &[]).await;
        delete(&app, "table", &token, "en")
            .await
            .assert_ok()
            .assert_json_path(
                "result.message",
                "Failed to delete. You don't have permission to delete 1.",
            );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn keeps_the_results_of_earlier_chunks_when_a_later_chunk_cannot_be_checked()
-> laravel::Result<()> {
    let calls = Arc::new(Mutex::new(Vec::new()));
    let seen = Arc::clone(&calls);
    let bulk = DeleteBulkAction::new()
        .chunk_selected_records(2)
        .authorize_individual_records(|_: &User, project: &Project| {
            if project.id == 3 {
                return Err(laravel::Error::msg("the policy is unavailable"));
            }
            Ok(true)
        })
        .action(move |_, records: Vec<Project>| {
            let seen = Arc::clone(&seen);
            async move {
                seen.lock()
                    .unwrap()
                    .extend(records.iter().map(|project| project.id));
                Ok(())
            }
        });
    let app = query_app(bulk);
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "table", &[]).await;
        let response = delete(&app, "table", &token, "en").await.assert_ok().json();
        assert_eq!(
            statuses(&response),
            [
                "completed",
                "completed",
                "unattempted",
                "unattempted",
                "unattempted",
                "unattempted"
            ]
        );
        assert_eq!(*calls.lock().unwrap(), [1, 2]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_query_table_requires_its_own_record_check() -> laravel::Result<()> {
    let app = query_app(DeleteBulkAction::new());
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "table", &[]).await;
        delete(&app, "table", &token, "en").await.assert_status(500);
        assert_eq!(remaining().await?, [1, 2, 3, 4, 5, 6]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bulk_callback_receives_only_the_records_its_individual_check_allows()
-> laravel::Result<()> {
    let calls = Arc::new(Mutex::new(Vec::new()));
    let seen = Arc::clone(&calls);
    let archive = BulkAction::inline("archive", move |_, records: Vec<Project>, _: Value| {
        let seen = Arc::clone(&seen);
        async move {
            seen.lock()
                .unwrap()
                .extend(records.iter().map(|project| project.id));
            Ok(())
        }
    })
    .authorize_individual_records(|_: &User, project: &Project| project.status != "locked");
    let table = Table::new()
        .query(|_: Context| async { Ok(Project::query()) })
        .columns([TextColumn::new(Project::status)])
        .toolbar_actions([archive]);
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(async || {
        seed().await?;
        let token = select_all(&app, "table", &[]).await;
        let response = app
            .post(common::PAGE)
            .acting_as(&editor())
            .json(json!({
                "component": "table.toolbarActions.archive", "method": "action",
                "table": {"component": "table", "selection": token},
            }))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            statuses(&response),
            [
                "completed",
                "rejected",
                "completed",
                "completed",
                "rejected",
                "completed"
            ]
        );
        assert_eq!(*calls.lock().unwrap(), [1, 3, 4, 6]);
        Ok(())
    })
    .await
}
