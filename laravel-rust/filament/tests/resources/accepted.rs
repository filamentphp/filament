use std::future::ready;
use std::sync::Arc;

use filament::actions::{Action, ActionReceipt, ActionReceipts, BulkStatus, ResultContext};
use filament::forms::TextInput;
use filament::resources::{Attribute, RegisteredResource, Resource};
use filament::{HasTenants, Page, Panel, Subject};
use laravel::db::{self, col, values};
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{Users, model};
use laravel::queue::{Queueable, job};
use laravel::testing::prelude::*;
use serde_json::{Map, Value};

use super::{User, common, editor};

#[model]
struct Organization {
    id: i64,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .find_many([self.organization_id])
            .await
    }

    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(tenant.id == self.organization_id))
    }
}

#[model]
struct Import {
    id: u64,
    processed: i64,
    records: String,
}

#[derive(Queueable)]
struct ProcessImport {
    receipt_id: String,
    key: u64,
}

#[job(tries = 2)]
impl ProcessImport {
    async fn handle(self) -> laravel::Result<()> {
        assert!(ActionReceipt::receipt_id().is_none());
        let id = &self.receipt_id;
        let Some(identity) = ActionReceipts::accepted_identity(id).await? else {
            return Ok(());
        };
        if identity.resource.as_deref() == Some("imports")
            && identity.action == "sync"
            && identity.target == Some(self.key.to_string())
            && identity.panel.as_deref() == Some("staff")
            && identity.tenant_id.is_none()
            && identity.requester_type == "users"
            && db::table("requesters")
                .filter(col("id").eq(identity.requester_id.as_str()))
                .exists()
                .await?
        {
            let mut import = Import::find_or_fail(self.key).await?;
            import.update().processed(2).await?;
            if import.records == "uncertain" {
                return Err(laravel::Error::msg("confirmation unavailable"));
            }
            ActionReceipts::complete_with_data(
                id,
                &Map::from_iter([("processed".to_owned(), json!(2))]),
            )
            .await?;
        } else {
            ActionReceipts::fail_with_data(
                id,
                &Map::from_iter([("processed".to_owned(), json!(0))]),
            )
            .await?;
        }
        Ok(())
    }

    async fn failed(self, _error: &laravel::Error) {
        ActionReceipts::unknown(&self.receipt_id).await.unwrap();
    }
}

async fn sync(user: &User, import: Import) -> laravel::Result<ActionReceipt> {
    if !user.editor {
        return Err(laravel::abort(403));
    }
    let receipt = Action::accept().await?;
    assert_eq!(ActionReceipt::receipt_id().as_ref(), Some(&receipt.id));
    ProcessImport {
        receipt_id: receipt.id.clone(),
        key: import.id,
    }
    .dispatch()
    .await?;
    Ok(receipt)
}

fn imports() -> Resource<Import, User> {
    Resource::new(Import::query).attributes([
        Attribute::new(Import::processed),
        Attribute::new(Import::records),
    ])
}

const AUTHORIZED: fn(&User, ResultContext<'_, Import>) -> bool =
    |user, context| user.editor && context.record.is_some();

async fn seed() -> laravel::Result<Value> {
    let connection = db::default_connection()?;
    connection.transaction(ActionReceipts::migrate).await?;
    connection.query("CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, reserved_at TIMESTAMP, available_at TIMESTAMP NOT NULL, created_at TIMESTAMP NOT NULL)").statement().await?;
    connection.query("CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT NOT NULL UNIQUE, connection TEXT NOT NULL, queue TEXT NOT NULL, payload TEXT NOT NULL, error TEXT NOT NULL, failed_at TIMESTAMP NOT NULL)").statement().await?;
    connection
        .query("CREATE TABLE imports (id INTEGER PRIMARY KEY, processed INTEGER, records TEXT)")
        .statement()
        .await?;
    connection
        .query("CREATE TABLE requesters (id INTEGER PRIMARY KEY)")
        .statement()
        .await?;
    db::table("imports")
        .insert(values! {id:42, processed:0, records:""})
        .await?;
    db::table("requesters").insert(values! {id:1}).await?;
    Ok(serde_json::from_str(include_str!(
        "../../../../conformance/accepted-actions.json"
    ))?)
}

#[laravel::test]
async fn the_database_worker_checks_the_original_requester_after_the_api_response() {
    for retryable in [false, true] {
        let action = Action::new("sync")
            .retryable(retryable)
            .record_handler(sync)
            .authorize_result_using(AUTHORIZED)
            .api(true);
        let panel = Panel::new("staff").resources([imports().actions([&action]).api(true)]);
        let app = common::without_test_transaction([])
            .with_env("DATABASE_URL", "sqlite::memory:")
            .with_config(|config, _| config.queue.default = "database".into())
            .with_providers(|providers| {
                providers.add(panel);
            })
            .with_auth(|auth, _| {
                auth.session::<Users<User>>();
            })
            .create();
        app.scope(async || {
            let fixture = seed().await?;
            let user = editor();
            let base = "/api/staff/imports";
            let post = async || {
                let mut meta = json!({"input":{}});
                if retryable {
                    meta["requestId"] = json!("client-1");
                }
                app.post(format!("{base}/42/actions/sync"))
                    .acting_as(&user)
                    .header("Content-Type", "application/vnd.api+json")
                    .body(json!({"meta":meta}).to_string())
                    .await
                    .assert_status(
                        serde_json::from_value::<u16>(fixture["accepted"]["status"].clone())
                            .unwrap(),
                    )
                    .json()
            };
            let body = post().await;
            let id = body["meta"]["requestId"].as_str().unwrap();
            assert_eq!(
                body,
                json!({"meta":{"requestId":id,"outcome":fixture["accepted"]["outcome"]}})
            );
            let worker = db::table("filament_action_receipts")
                .value::<String>("id")
                .await?
                .unwrap();
            if retryable {
                assert_eq!(id, "client-1");
                assert_ne!(worker, id);
                assert_eq!(post().await, body);
            } else {
                assert_eq!(worker, id);
            }
            let url = format!("{base}/actions/sync/results/{id}");
            let get = async |user: &User| app.get(&url).acting_as(user).await;
            get(&user)
                .await
                .assert_ok()
                .assert_json_path("meta.outcome", "accepted");
            get(&User { id: 9, ..editor() }).await.assert_status(404);
            assert_eq!(db::table("jobs").count().await?, 1);
            if retryable {
                db::table("requesters")
                    .filter(col("id").eq(1))
                    .delete()
                    .await?;
            }
            app.command("queue:work --stop-when-empty --max-jobs=1")
                .await
                .assert_successful();
            let case = &fixture["cases"][if retryable { "failure" } else { "success" }];
            assert_eq!(
                Import::find_or_fail(42).await?.processed,
                case["data"]["processed"].as_i64().unwrap()
            );
            assert_eq!(
                get(&user).await.assert_ok().json()["meta"],
                json!({"outcome":case["outcome"],"result":case["data"]})
            );
            get(&User {
                editor: false,
                ..editor()
            })
            .await
            .assert_status(serde_json::from_value::<u16>(fixture["revoked"].clone())?);
            assert!(!ActionReceipts::unknown(&worker).await?);
            assert!(ActionReceipts::accepted_identity(&worker).await?.is_none());
            assert_eq!(db::table("jobs").count().await?, 0);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn accepted_identity_decodes_the_verified_tenant_table_and_key() {
    let action = Action::new("sync")
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED)
        .api(true);
    let panel = Panel::new("staff")
        .can_access_panel::<User>(true)
        .tenant::<Organization>()
        .resources([imports()
            .scope_to_tenant(false)
            .actions([&action])
            .api(true)]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    app.scope(async || {
        seed().await?;
        db::default_connection()?
            .query("CREATE TABLE organizations (id INTEGER PRIMARY KEY)")
            .statement()
            .await?;
        db::table("organizations").insert(values! {id:7}).await?;
        let body = app
            .post("/api/staff/7/imports/42/actions/sync")
            .acting_as(&editor())
            .header("Content-Type", "application/vnd.api+json")
            .body(json!({"meta":{"input":{}}}).to_string())
            .await
            .assert_status(202)
            .json();
        let id = body["meta"]["requestId"].as_str().unwrap();
        let stored = db::table("filament_action_receipts")
            .filter(col("id").eq(id))
            .value::<String>("identity")
            .await?
            .unwrap();
        assert_eq!(
            serde_json::from_str::<Value>(&stored)?["scope"]["tenant"],
            r#"["organizations",7]"#
        );
        let identity = ActionReceipts::accepted_identity(id).await?.unwrap();
        assert_eq!(identity.tenant_type.as_deref(), Some("organizations"));
        assert_eq!(identity.tenant_id.as_deref(), Some("7"));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn guarded_synchronous_handlers_do_not_require_a_receipt_scope_until_acceptance() {
    let inspect = Action::new("inspect")
        .handler(async |_: &User| Ok::<_, laravel::Error>(ActionReceipt::receipt_id()))
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor);
    let background = Action::new("background")
        .handler(async |_: &User| Action::accept().await)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor);
    let scoped = Arc::new(imports().actions([&inspect, &background]));
    let _registration = RegisteredResource::<User>::from(Arc::clone(&scoped));
    let user = editor();
    assert_eq!(inspect.run(&scoped, &user).await.unwrap(), None);
    assert_eq!(
        background.run(&scoped, &user).await.unwrap_err().status(),
        403
    );
}

#[laravel::test]
async fn workers_fail_mismatched_actions_before_writing_and_mark_exhausted_work_unknown() {
    let action = Action::new("sync")
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED)
        .api(true);
    let mismatch = Action::new("other")
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED)
        .api(true);
    let panel = Panel::new("staff").resources([imports().actions([&action, &mismatch]).api(true)]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    app.scope(async || {
        let fixture = seed().await?;
        Import::find_or_fail(42)
            .await?
            .update()
            .records("uncertain")
            .await?;
        let user = editor();
        for (name, outcome, processed) in [("other", "failure", 0), ("sync", "unknown", 2)] {
            let body = app
                .post(format!("/api/staff/imports/42/actions/{name}"))
                .acting_as(&user)
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":{"input":{}}}).to_string())
                .await
                .assert_status(202)
                .json();
            let id = body["meta"]["requestId"].as_str().unwrap();
            app.command("queue:work --stop-when-empty --max-jobs=2")
                .await
                .assert_successful();
            assert_eq!(Import::find_or_fail(42).await?.processed, processed);
            let result = app
                .get(format!("/api/staff/imports/actions/{name}/results/{id}"))
                .acting_as(&user)
                .await
                .assert_ok()
                .json();
            let case = &fixture["cases"][outcome];
            assert_eq!(result["meta"]["outcome"], case["outcome"]);
            if outcome == "unknown" {
                assert!(result["meta"].get("result").is_none());
            } else {
                assert_eq!(result["meta"]["result"], case["data"]);
            }
            assert!(!ActionReceipts::partial_success(id).await?);
        }
        assert_eq!(db::table("failed_jobs").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn page_and_modal_return_pending_receipts_without_publishing_the_worker_key() {
    let action = Action::new("sync")
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED);
    let retry = Action::new("retry")
        .retryable(true)
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED);
    let imports = Arc::new(imports().actions([&action, &retry]));
    let subject =
        || Subject::of::<Import>().resolve_using(|_| async { Import::find_or_fail(42).await });
    let direct = action.for_subject(&imports).unwrap().subject(subject());
    let modal = retry
        .for_subject(&imports)
        .unwrap()
        .subject(subject())
        .schema([TextInput::new("name").required(true)]);
    let panel = Panel::new("staff")
        .middleware(enclose_when_requested)
        .resources([Arc::clone(&imports)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("imports").content([direct, modal])]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    app.scope(async || {
        let fixture = seed().await?;
        let user = editor();
        let send = async |user: &User, body: Value| {
            app.post("/staff/imports").acting_as(user).json(body).await
        };
        let direct = send(&user, common::call("sync", "action", json!({}), json!({})))
            .await
            .assert_ok()
            .json();
        let id = direct["requestId"].as_str().unwrap();
        assert_eq!(
            direct,
            json!({"result":null,"outcome":"accepted","requestId":id})
        );
        let read = || common::call("sync", "actionResult", json!({"requestId":id}), json!({}));
        send(&user, read())
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "accepted");
        let partial = &fixture["cases"]["partialSuccess"];
        assert!(
            ActionReceipts::partial_success_with_data(id, partial["data"].as_object().unwrap())
                .await?
        );
        assert!(!ActionReceipts::complete(id).await?);
        assert_eq!(
            send(&user, read()).await.assert_ok().json()["result"],
            json!({"id":id,"outcome":partial["outcome"],"data":partial["data"]})
        );
        send(
            &User {
                editor: false,
                ..editor()
            },
            read(),
        )
        .await
        .assert_status(403);
        let modal = json!({"surface":"modal", "key":"modal", "mount":{"requestId":"client-modal"},
            "request":common::call("form", "submit", json!({}), json!({"name":"Catalog"}))});
        for _ in 0..2 {
            let body = send(
                &user,
                common::call("retry", "applySurface", modal.clone(), json!({})),
            )
            .await
            .assert_ok()
            .json();
            assert_eq!(body["result"]["outcome"], "accepted", "{body}");
            assert_eq!(body["result"]["requestId"], "client-modal");
            assert_eq!(body["result"].get("result"), Some(&Value::Null));
        }
        assert_eq!(db::table("jobs").count().await?, 2);
        let uncommitted = app
            .post("/staff/imports")
            .acting_as(&user)
            .header("x-enclose", "true")
            .json(common::call("sync", "action", json!({}), json!({})))
            .await
            .json();
        let key = uncommitted["requestId"].as_str();
        assert!(uncommitted["outcome"] == "unknown" && key.is_some_and(|key| key != id));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[middleware]
async fn enclose_when_requested(request: Request, next: Next) -> laravel::Result<Response> {
    if request.header("x-enclose").is_none() {
        return Ok(next.run(request).await);
    }
    db::transaction(async |_| Ok(next.run(request).await)).await
}

#[laravel::test]
async fn the_initial_api_response_checks_current_access_and_the_committed_outcome() {
    async fn revoke(user: &User, mut import: Import) -> laravel::Result<ActionReceipt> {
        let receipt = sync(user, import.clone()).await?;
        import.update().records("private").await?;
        Ok(receipt)
    }

    async fn finish(_: &User, _: Import) -> laravel::Result<ActionReceipt> {
        let receipt = Action::accept().await?;
        ActionReceipts::complete_with_data(
            &receipt.id,
            &Map::from_iter([("processed".to_owned(), json!(2))]),
        )
        .await?;
        Ok(receipt)
    }

    for retryable in [false, true] {
        let restricted = Action::new("restricted")
            .retryable(retryable)
            .record_handler(revoke)
            .authorize_result_using(|_: &User, context: ResultContext<'_, Import>| {
                context
                    .record
                    .is_some_and(|record| record.records != "private")
            })
            .api(true);
        let immediate = Action::new("immediate")
            .retryable(retryable)
            .record_handler(finish)
            .authorize_result_using(AUTHORIZED)
            .api(true);
        let panel =
            Panel::new("staff").resources([imports().actions([&restricted, &immediate]).api(true)]);
        let app = common::without_test_transaction([])
            .with_env("DATABASE_URL", "sqlite::memory:")
            .with_config(|config, _| config.queue.default = "database".into())
            .with_providers(|providers| {
                providers.add(panel);
            })
            .with_auth(|auth, _| {
                auth.session::<Users<User>>();
            })
            .create();
        app.scope(async || {
            seed().await?;
            let user = editor();
            let post = async |action: &str| {
                let mut meta = json!({"input":{}});
                if retryable {
                    meta["requestId"] = json!(action);
                }
                app.post(format!("/api/staff/imports/42/actions/{action}"))
                    .acting_as(&user)
                    .header("Content-Type", "application/vnd.api+json")
                    .body(json!({"meta":meta}).to_string())
                    .await
            };
            post("restricted").await.assert_status(403);
            assert_eq!(db::table("jobs").count().await?, 1);
            assert_eq!(
                post("immediate").await.assert_ok().json()["meta"],
                json!({"outcome":"success", "result":{"processed":2}})
            );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn a_failed_deferred_queue_push_marks_only_pending_checked_actions_unknown() {
    async fn dispatch(
        user: &User,
        import: Import,
        settled: bool,
    ) -> laravel::Result<ActionReceipt> {
        let receipt = sync(user, import).await?;
        if settled {
            ActionReceipts::complete(&receipt.id).await?;
        }
        Ok(receipt)
    }
    let action = Action::new("sync")
        .handler(dispatch)
        .authorize_result_using(AUTHORIZED);
    let imports = imports()
        .read_identifier_using(|import| import.processed)
        .actions([&action]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .create();
    app.scope(async || {
        seed().await?;
        db::default_connection()?
            .query("DROP TABLE jobs")
            .statement()
            .await?;
        let user = editor();
        let identifier = imports
            .find(&user, 42)
            .await?
            .unwrap()
            .read_identifier
            .unwrap();
        for (settled, expected) in [(false, "unknown"), (true, "success")] {
            let error = action
                .run_with_read_identifier(&imports, &user, 42, settled, &identifier)
                .await
                .unwrap_err();
            assert!(error.is::<db::AfterCommitError>(), "{error:?}");
            let id = db::table("filament_action_receipts")
                .filter(col("outcome").eq(expected))
                .value::<String>("id")
                .await?
                .unwrap();
            assert_eq!(action.result(&imports, &user, &id).await?.outcome, expected);
            assert!(!ActionReceipts::complete(&id).await?);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn bulk_records_cannot_accept_work_on_behalf_of_the_outer_action() {
    async fn batch(user: &User) -> laravel::Result<()> {
        let action = Action::new("sync")
            .record_handler(sync)
            .authorize_result_using(AUTHORIZED);
        let imports = imports().actions([&action]);
        let selection = imports.select_records(user, [42]).await?;
        let results = action.run_bulk(&imports, user, &selection).await?;
        assert_eq!(results[0].status, BulkStatus::Unknown);
        Ok(())
    }
    let outer = Action::new("batch")
        .handler(batch)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor);
    let imports = imports().actions([&outer]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .create();
    app.scope(async || {
        seed().await?;
        outer.run(&imports, &editor()).await?;
        assert_eq!(db::table("jobs").count().await?, 0);
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn direct_handlers_must_return_the_receipt_and_rollback_discards_the_job() {
    async fn invalid(_: &User) -> laravel::Result<()> {
        Action::accept().await?;
        assert!(Action::accept().await.is_err());
        Ok(())
    }
    let action = Action::new("sync")
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED);
    let broken = Action::new("broken")
        .handler(invalid)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor);
    let imports = imports().actions([&action, &broken]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .create();
    app.scope(async || {
        seed().await?;
        let user = editor();
        let result = Box::pin(db::transaction(async |_| {
            let receipt = action.run(&imports, &user, 42).await?;
            assert_eq!(receipt.outcome, "accepted");
            assert_eq!(db::table("jobs").count().await?, 0);
            Err::<(), _>(laravel::abort(409))
        }))
        .await;
        assert_eq!(result.unwrap_err().status(), 409);
        assert_eq!(db::table("jobs").count().await?, 0);
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        assert!(broken.run(&imports, &user).await.is_err());
        let id = db::table("filament_action_receipts")
            .value::<String>("id")
            .await?
            .unwrap();
        assert_eq!(
            broken.result(&imports, &user, &id).await?.outcome,
            "unknown"
        );
        assert!(!ActionReceipts::complete(&id).await?);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_retryable_attempt_reuses_the_claim_and_only_accepted_work_can_settle() {
    let action = Action::new("sync")
        .retryable(true)
        .record_handler(sync)
        .authorize_result_using(AUTHORIZED);
    let inspect = Action::new("inspect")
        .retryable(true)
        .record_handler(async |_: &User, import: Import| Ok::<_, laravel::Error>(import.id))
        .authorize_result_using(AUTHORIZED);
    let imports = imports().actions([&action, &inspect]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .create();
    app.scope(async || {
        let fixture = seed().await?;
        let user = editor();
        assert!(Action::accept().await.is_err());
        assert_eq!(inspect.run(&imports, &user, 42).await?, 42);
        assert!(action.run(&imports, &user, 42).await.is_err());
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        assert_eq!(db::table("jobs").count().await?, 0);
        let attempt = || action.attempt(&imports, &user, 42, "client-1");
        let receipt = attempt().await?;
        assert_eq!(receipt.id, "client-1");
        assert_eq!(receipt.outcome, "accepted");
        assert_eq!(attempt().await?, receipt);
        let worker = db::table("filament_action_receipts")
            .value::<String>("id")
            .await?
            .unwrap();
        assert_ne!(worker, receipt.id);
        assert!(!ActionReceipts::unknown(&receipt.id).await?);
        assert!(ActionReceipts::unknown(&worker).await?);
        assert!(!ActionReceipts::fail(&worker).await?);
        let result = action.result(&imports, &user, &receipt.id).await?;
        assert_eq!(result.outcome, fixture["cases"]["unknown"]["outcome"]);
        assert_eq!(json!(result.data), fixture["cases"]["unknown"]["data"]);
        assert_eq!(
            action
                .result(
                    &imports,
                    &User {
                        editor: false,
                        ..editor()
                    },
                    &receipt.id
                )
                .await
                .unwrap_err()
                .status(),
            403
        );
        assert_eq!(db::table("jobs").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
