use std::future::poll_fn;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::task::Poll;

use filament::actions::{
    Action, ActionApi, ActionReceipt, ActionReceipts, ResultContext, StaleRecord,
};
use filament::forms::TextInput;
use filament::resources::{Api, Attribute, RegisteredResource, Resource};
use filament::schemas::Method;
use filament::tables::TextColumn;
use filament::{Page, Panel, Schema, Subject};
use laravel::Application;
use laravel::config::database::{ConnectionConfig, Endpoint};
use laravel::db::{self, values};
use laravel::model::{Users, model};
use laravel::rate_limit::Limit;
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde_json::{Map, Value};
use tokio::sync::Notify;

use super::{Project, Rename, User, common, editor, migrations, rename_project, scoped_projects};

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared sequence and native controls use the same receipt and live record"
)]
async fn api_retries_replay_filtered_results_without_rechecking_freshness() {
    let calls = Arc::new(AtomicUsize::new(0));
    let effects = Arc::clone(&calls);
    let rename = Action::new("rename")
        .schema([TextInput::new("name").required(true).max_length(40)])
        .retryable(true)
        .handler(move |user: &User, project: Project, input: Rename| {
            let user = user.clone();
            let effects = Arc::clone(&effects);
            async move {
                assert!(ActionReceipt::receipt_id().is_some());
                effects.fetch_add(1, Ordering::SeqCst);
                rename_project(&user, project, input).await
            }
        })
        .requires_read_identifier(true)
        .api(
            ActionApi::new()
                .input([("display_name", "name")])
                .result_using(|context, project: &Project| {
                    if project.name == "Partial" {
                        context.partial_success("Private details")?;
                    }
                    Ok(json!({"private":true}))
                }),
        )
        .authorize_result_using(|user: &User, context: ResultContext<'_, Project>| {
            user.editor
                && context.record.is_some()
                && context
                    .data
                    .is_none_or(|data| data.get("display_name").is_some())
        })
        .result_data_using(|project| {
            Map::from_iter([
                ("name".to_owned(), json!(project.name)),
                ("budget".to_owned(), json!(project.budget)),
            ])
        });
    let ordinary = Action::new("ordinary").handler(rename_project).api(true);
    let projects = scoped_projects()
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::budget),
        ])
        .read_identifier_using(|project| project.name.clone())
        .actions([&rename, &ordinary])
        .api(Api::new().only([Project::name]));
    let panel = Panel::new("staff").resources([projects]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        super::seed().await?;
        db::default_connection()?.transaction(ActionReceipts::migrate).await?;
        let user = editor();
        let url = "/api/staff/projects";
        let read = async || {
            let body = app.get(format!("{url}/1")).acting_as(&user).await.assert_ok().json();
            body["data"]["meta"]["readIdentifier"].clone()
        };
        let original = read().await;
        let post = async |action: &str, meta: Value| {
            app.post(format!("{url}/1/actions/{action}"))
                .acting_as(&user)
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":meta}).to_string())
                .await
        };
        let get = async |user: &User, id: &str| {
            app.get(format!("{url}/actions/rename/results/{id}")).acting_as(user).await
        };
        for meta in [
            json!({"input":{}}),
            json!({"input":{},"requestId":123}),
            json!({"input":{},"requestId":"bad id"}),
            json!({"input":{},"requestId":".."}),
        ] {
            post("rename", meta).await.assert_status(400);
        }
        post("ordinary", json!({"input":{},"requestId":"late"})).await.assert_status(400);
        let cases: Vec<Value> = serde_json::from_str(include_str!("../../../../conformance/api-receipts.json"))?;
        for case in cases {
            let id = case["requestId"].as_str().unwrap();
            let response = match case["method"].as_str().unwrap() {
                "GET" => get(&user, id).await,
                "POST" => {
                    let mut meta = json!({"requestId":id,"input":case["input"]});
                    if let Some(identifier) = case["identifier"].as_str() {
                        meta["readIdentifier"] = if identifier == "original" { original.clone() } else { read().await };
                    }
                    post("rename", meta).await
                }
                _ => panic!("unexpected method"),
            };
            response.assert_status(serde_json::from_value::<u16>(case["status"].clone())?);
            if case.get("outcome").is_some() {
                let body = response.json();
                assert_eq!(body["meta"]["outcome"], case["outcome"]);
                assert_eq!(body["meta"].get("result"), case.get("result"));
            }
        }
        get(&User { editor:false, ..editor() }, "rename-1").await.assert_status(403);
        get(&user, "rename-2").await.assert_ok().assert_json_path("meta.outcome", "failure");
        let invalid = json!({"input":{"display_name":""}, "readIdentifier":read().await, "requestId":"invalid"});
        post("rename", invalid).await.assert_status(422).assert_json_path("meta.outcome", "rejected");
        get(&user, "invalid").await.assert_ok().assert_json_path("meta.outcome", "failure");
        assert_eq!(calls.load(Ordering::SeqCst), 1);
        assert_eq!(Project::find_or_fail(1).await?.name, "Spring");
        let partial = json!({"input":{"display_name":"Partial"}, "readIdentifier":read().await, "requestId":"partial"});
        let body = post("rename", partial).await.assert_ok().json();
        assert_eq!(body["meta"], json!({"outcome":"partialSuccess","result":{"name":"Partial"}}));
        assert_eq!(get(&user, "partial").await.assert_ok().json(), body);
        let failed = json!({"input":{"display_name":"admin"}, "readIdentifier":read().await, "requestId":"failed"});
        post("rename", failed).await.assert_status(500).assert_json_path("meta.outcome", "unknown");
        get(&user, "failed").await.assert_ok().assert_json_path("meta.outcome", "unknown");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[model]
struct Order {
    id: u64,
    refunded: i64,
}

fn orders() -> Resource<Order, User> {
    Resource::new(Order::query).attributes([
        Attribute::new(Order::refunded).readable(|user: &User| user.organization_id == 7)
    ])
}

fn orders_app(orders: Arc<Resource<Order, User>>, actions: impl Into<Schema>) -> Application {
    let panel = Panel::new("staff")
        .resources([orders])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("orders").content(actions)]);
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create()
}

async fn seed() -> laravel::Result<Value> {
    let connection = db::default_connection()?;
    connection.transaction(ActionReceipts::migrate).await?;
    connection
        .schema()
        .create("orders", |table| {
            table.id();
            table.big_integer("refunded");
        })
        .await?;
    connection
        .schema()
        .create("provider_calls", |table| {
            table.string("reference");
        })
        .await?;
    db::table("orders")
        .insert([values! {id: 42, refunded: 0}, values! {id: 43, refunded: 0}])
        .await?;
    Ok(serde_json::from_str(include_str!(
        "../../../../conformance/action-receipts.json"
    ))?)
}

const AUTHORIZED: fn(&User, ResultContext<'_, Order>) -> bool = |user, context| {
    user.editor && !user.email.is_empty() && (context.record.is_some() || context.key == 42)
};

#[laravel::test]
async fn record_actions_recover_only_the_authorized_receipt_for_a_deleted_row() {
    let delete = Action::new("delete")
        .retryable(true)
        .record_handler(async |_: &User, order: Order| {
            order.delete().await?;
            Ok::<_, laravel::Error>(())
        })
        .authorize_result_using(AUTHORIZED);
    let orders = Arc::new(orders().actions([&delete]));
    let table = orders
        .get_table()
        .columns([TextColumn::new(Order::refunded)])
        .record_actions([delete.for_subject(&orders).unwrap()]);
    let app = orders_app(orders, [table]);
    app.scope(async || {
        seed().await?;
        let call = async |user: &User, key: &str, method: &str| {
            app.post("/staff/orders")
                .acting_as(user)
                .json(json!({
                    "component": common::record_action_component("orders", key, "delete"),
                    "table": {"component":"orders", "key": key},
                    "method": method, "arguments": {"requestId":"deleted"}
                }))
                .await
        };
        let mut user = editor();
        call(&user, "42", "action").await.assert_ok();
        assert!(Order::find(42).await?.is_none());
        call(&user, "42", "actionResult")
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "success")
            .assert_json_path("result.data", json!({}));
        call(&user, "42", "action").await.assert_not_found();
        call(&user, "43", "actionResult").await.assert_not_found();
        call(&user, "44", "actionResult").await.assert_not_found();
        user.editor = false;
        call(&user, "42", "actionResult").await.assert_status(403);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

fn projection(order: &Order) -> Map<String, Value> {
    Map::from_iter([("refunded".to_owned(), json!(order.refunded))])
}

async fn refund(_: &User, mut order: Order, input: Value) -> laravel::Result<Order> {
    let amount = match &input["amount"] {
        Value::String(amount) => amount.parse()?,
        Value::Null => 50,
        amount => amount.as_i64().unwrap(),
    };
    let total = order.refunded + amount;
    order.update().refunded(total).await?;
    let reference = ActionReceipt::receipt_id().expect("claimed provider key");
    db::table("provider_calls")
        .insert(values! {reference: reference})
        .await?;
    Ok(order)
}

#[laravel::test]
async fn direct_and_page_attempts_bind_the_original_read_without_repeating_the_effect() {
    let action = Action::new("refund")
        .retryable(true)
        .handler(refund)
        .requires_read_identifier(true)
        .authorize_result_using(AUTHORIZED);
    let orders = Arc::new(
        orders()
            .read_identifier_using(|order| order.refunded)
            .actions([&action]),
    );
    let button = action
        .for_subject(&orders)
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }));
    let table = orders
        .get_table()
        .columns([TextColumn::new(Order::refunded)])
        .paginated([1])
        .record_actions([button.clone()]);
    let app = orders_app(Arc::clone(&orders), (button, table));
    app.scope(async || {
        seed().await?;
        let user = editor();
        let direct = orders
            .find(&user, 42)
            .await?
            .unwrap()
            .read_identifier
            .unwrap();
        let attempt = async |identifier: &str| {
            action
                .attempt_with_read_identifier(&orders, &user, 42, json!({}), "direct", identifier)
                .await
        };
        for _ in 0..2 {
            assert_eq!(attempt(&direct).await?.outcome, "success");
        }
        assert_eq!(attempt("different").await.unwrap_err().status(), 409);
        let page = app
            .get("/staff/orders")
            .acting_as(&user)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json();
        let original = &page["props"]["page"]["schema"][0]["props"]["arguments"]["readIdentifier"];
        let send = async |identifier: &Value| {
            let arguments = json!({"requestId":"page", "readIdentifier":identifier});
            app.post("/staff/orders")
                .acting_as(&user)
                .json(common::call("refund", "action", arguments, json!({})))
                .await
        };
        for _ in 0..2 {
            send(original).await.assert_ok();
        }
        let result = async |page| {
            app.post("/staff/orders")
                .acting_as(&user)
                .json(json!({
                    "component": common::record_action_component("orders", "42", "refund"),
                    "table": {"component":"orders", "key":"42", "page":page},
                    "method":"actionResult", "arguments":{"requestId":"page"}
                }))
                .await
        };
        result(1).await.assert_ok();
        result(3).await.assert_not_found();
        send(&json!("different")).await.assert_status(409);
        assert_eq!(db::table("provider_calls").count().await?, 2);
        assert_eq!(Order::find_or_fail(42).await?.refunded, 100);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn stale_errors_after_a_refund_stay_unknown_and_throttled_requests_never_claim() {
    async fn stale_after_refund(user: &User, order: Order, input: Value) -> laravel::Result<()> {
        refund(user, order, input).await?;
        Err(laravel::Error::new(409, StaleRecord))
    }
    let action = Action::new("refund")
        .retryable(true)
        .rate_limit("refund", Limit::per_minute(1))
        .handler(stale_after_refund)
        .authorize_result_using(AUTHORIZED);
    let orders = Arc::new(orders().actions([&action]));
    let button = action
        .for_subject(&orders)
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }));
    let app = orders_app(Arc::clone(&orders), [button]);
    app.scope(async || {
        seed().await?;
        let user = editor();
        let attempt = || action.attempt(&orders, &user, 42, json!({}), "direct");
        assert!(attempt().await.unwrap_err().is::<StaleRecord>());
        assert_eq!(attempt().await?.outcome, "unknown");
        let send = async |method: &str, id: &str| {
            app.post("/staff/orders")
                .acting_as(&user)
                .json(common::call(
                    "refund",
                    method,
                    json!({"requestId":id}),
                    json!({}),
                ))
                .await
        };
        send("action", "page")
            .await
            .assert_ok()
            .assert_json_path("outcome", "unknown");
        send("actionResult", "page")
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "unknown");
        send("action", "limited").await.assert_status(429);
        send("actionResult", "limited").await.assert_status(404);
        assert_eq!(db::table("provider_calls").count().await?, 2);
        assert_eq!(db::table("filament_action_receipts").count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn attempts_require_opt_in_and_a_valid_request_id() {
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .create();
    app.scope(async || {
        let case = seed().await?;
        let request_id = case["requestId"].as_str().unwrap();
        let key = case["target"].as_u64().unwrap();
        let input = || case["input"].clone();
        let action = Action::new("refund")
            .retryable(true)
            .handler(refund)
            .authorize_result_using(AUTHORIZED);
        let ordinary = Action::new("ordinary")
            .retryable(true)
            .retryable(false)
            .handler(refund)
            .authorize_result_using(AUTHORIZED);
        assert!(!ordinary.is_retryable());
        let orders = orders().actions([&action, &ordinary]);
        let user = editor();
        assert!(
            ordinary
                .attempt(&orders, &user, key, input(), request_id)
                .await
                .is_err()
        );
        assert!(
            action
                .attempt(&orders, &user, key, input(), "invalid id")
                .await
                .is_err()
        );
        assert_eq!(db::table("provider_calls").count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_lost_response_replays_only_the_original_permitted_data() {
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .create();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let request_id = case["requestId"].as_str().unwrap();
        let key = case["target"].as_u64().unwrap();
        let input = || case["input"].clone();
        let action = Action::new("refund")
            .retryable(true)
            .handler(refund)
            .authorize_result_using(AUTHORIZED)
            .result_data_using(projection);
        let orders = orders().actions([&action]);
        let mut user = editor();
        action
            .attempt(&orders, &user, key, input(), request_id)
            .await?;
        Order::find_or_fail(key)
            .await?
            .update()
            .refunded(125)
            .await?;
        let reordered = json!({"currency":"GBP", "amount":50});
        let retry = action
            .attempt(&orders, &user, key, reordered, request_id)
            .await?;
        assert_eq!(retry.id, request_id);
        assert_eq!(retry.outcome, "success");
        assert_eq!(json!(retry.data), case["result"]);
        assert_eq!(action.result(&orders, &user, request_id).await?, retry);
        assert_eq!(Order::find_or_fail(key).await?.refunded, 125);
        for (target, data) in [(43, input()), (key, case["changedInput"].clone())] {
            let error = action
                .attempt(&orders, &user, target, data, request_id)
                .await
                .unwrap_err();
            assert_eq!(json!(error.status().as_u16()), case["mismatch"]);
        }
        user.organization_id = 8;
        assert!(
            action
                .result(&orders, &user, request_id)
                .await?
                .data
                .is_empty()
        );
        user.editor = false;
        assert_eq!(
            action
                .result(&orders, &user, request_id)
                .await
                .unwrap_err()
                .status(),
            403
        );
        user.editor = true;
        user.email.clear();
        assert_eq!(
            action
                .attempt(&orders, &user, key, input(), request_id)
                .await
                .unwrap_err()
                .status(),
            403
        );
        user.id += 1;
        assert_eq!(
            action
                .result(&orders, &user, request_id)
                .await
                .unwrap_err()
                .status(),
            404
        );
        db::table("orders").delete().await?;
        let user = editor();
        let status = action
            .attempt(&orders, &user, key, input(), request_id)
            .await?;
        assert_eq!(status.outcome, "success");
        assert!(status.data.is_empty());
        assert_eq!(
            action
                .attempt(&orders, &user, key, input(), "new")
                .await
                .unwrap_err()
                .status(),
            404
        );
        assert_eq!(db::table("provider_calls").count().await?, 1);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn concurrent_and_ambiguous_attempts_do_not_repeat_the_external_effect() {
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .create();
    app.scope(async || {
        let case = seed().await?;
        let called = AtomicBool::new(false);
        let resume = Notify::new();
        let action = Action::new("refund")
            .retryable(true)
            .handler(async |user: &User, order: Order, input: Value| {
                refund(user, order, input).await?;
                assert!(!called.swap(true, Ordering::SeqCst));
                resume.notified().await;
                Err::<(), _>(laravel::Error::msg("lost provider response"))
            })
            .authorize_result_using(AUTHORIZED);
        let orders = orders().actions([&action]);
        let user = editor();
        let send = || action.attempt(&orders, &user, 42, case["input"].clone(), "concurrent");
        let mut first = Box::pin(send());
        poll_fn(|context| {
            assert!(first.as_mut().poll(context).is_pending());
            if called.load(Ordering::SeqCst) {
                Poll::Ready(())
            } else {
                Poll::Pending
            }
        })
        .await;
        assert_eq!(send().await?.outcome, "unknown");
        resume.notify_one();
        assert!(first.await.is_err());
        assert_eq!(send().await?.outcome, "unknown");
        assert_eq!(Order::find_or_fail(42).await?.refunded, 50);
        assert_eq!(db::table("provider_calls").count().await?, 1);
        let worker = db::table("provider_calls")
            .value::<String>("reference")
            .await?
            .unwrap();
        assert_ne!(worker, "concurrent");
        assert!(
            ActionReceipts::resolve(&worker, "success", " ")
                .await
                .is_err()
        );
        assert!(ActionReceipts::resolve(&worker, "success", "provider invoice 15").await?);
        assert!(!ActionReceipts::resolve(&worker, "failure", "duplicate").await?);
        assert_eq!(send().await?.outcome, "success");
        assert_eq!(
            db::table("filament_action_receipts")
                .value::<String>("evidence")
                .await?
                .unwrap(),
            "provider invoice 15"
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn turning_retries_off_retains_guarded_reads_but_never_starts_an_attempt() {
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .create();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let mut user = editor();
        let action = |enabled| {
            Action::new("refund")
                .retryable(enabled)
                .handler(refund)
                .authorize_result_using(AUTHORIZED)
                .result_data_using(projection)
        };
        let enabled = action(true);
        let orders = orders().actions([&enabled]);
        let original = enabled
            .attempt(&orders, &user, 42, case["input"].clone(), "first")
            .await?;
        let disabled = action(false);
        let orders = orders.actions([&disabled]);
        assert_eq!(disabled.result(&orders, &user, "first").await?, original);
        assert!(
            disabled
                .attempt(&orders, &user, 42, case["input"].clone(), "second")
                .await
                .is_err()
        );
        user.editor = false;
        assert_eq!(
            disabled
                .result(&orders, &user, "first")
                .await
                .unwrap_err()
                .status(),
            403
        );
        assert_eq!(db::table("provider_calls").count().await?, 1);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_guarded_action_without_retry_opt_in_can_read_accepted_and_settled_work() {
    let app = common::without_test_transaction([])
        .with_config(|config, _| {
            // Only the writer has the current orders. The reader is a separate empty database.
            config.database.connections.insert(
                config.database.default.clone(),
                ConnectionConfig::new("sqlite::memory:")
                    .read(Endpoint::new("sqlite::memory:"))
                    .sticky(false),
            );
        })
        .create();
    app.scope(async || {
        let case = seed().await?;
        assert!(db::table("orders").count().await.is_err());
        let user = editor();
        let action = Action::new("refund")
            .handler(refund)
            .authorize_result_using(AUTHORIZED);
        let orders = orders().actions([&action]);
        let identity = Map::from_iter([
            ("resource".to_owned(), json!("orders")),
            ("action".to_owned(), json!("refund")),
            ("target".to_owned(), json!(42)),
        ]);
        let id = ActionReceipts::accept(&user, &identity).await?;
        let accepted = ActionReceipts::accepted_identity(&id).await?.unwrap();
        assert_eq!(accepted.resource.as_deref(), Some("orders"));
        assert_eq!(accepted.action, "refund");
        assert_eq!(accepted.target.as_deref(), Some("42"));
        assert_eq!(accepted.requester_type, "users");
        assert_eq!(accepted.requester_id, user.id.to_string());
        assert!(accepted.panel.is_none());
        assert!(accepted.tenant_type.is_none() && accepted.tenant_id.is_none());
        assert_eq!(
            action.result(&orders, &user, &id).await?.outcome,
            "accepted"
        );
        assert!(
            action
                .attempt(&orders, &user, 42, case["input"].clone(), &id)
                .await
                .is_err()
        );
        let data = case["result"].as_object().unwrap();
        assert!(ActionReceipts::settle_accepted(&id, "partialSuccess", data).await?);
        assert!(!ActionReceipts::settle_accepted(&id, "success", &Map::new()).await?);
        let result = action.result(&orders, &user, &id).await?;
        assert_eq!(result.outcome, "partialSuccess");
        assert_eq!(&result.data, data);
        assert_eq!(
            db::table("provider_calls")
                .use_write_connection()
                .count()
                .await?,
            0
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn recordless_receipts_require_a_verified_tenant_unless_the_resource_is_shared() {
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .create();
    app.scope(async || {
        seed().await?;
        let action = Action::new("sync")
            .retryable(true)
            .handler(async |_: &User| Ok::<_, laravel::Error>(()))
            .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor);
        let scoped = Arc::new(orders().actions([&action]));
        let shared = Arc::new(orders().scope_to_tenant(false).actions([&action]));
        let _scoped_registration = RegisteredResource::<User>::from(Arc::clone(&scoped));
        let _shared_registration = RegisteredResource::<User>::from(Arc::clone(&shared));
        let user = editor();
        assert_eq!(
            action
                .attempt(&scoped, &user, "sync")
                .await
                .unwrap_err()
                .status(),
            403
        );
        let receipt = action.attempt(&shared, &user, "sync").await?;
        assert_eq!(receipt.outcome, "success");
        assert_eq!(action.result(&shared, &user, "sync").await?, receipt);
        assert_eq!(
            action
                .result(&scoped, &user, "sync")
                .await
                .unwrap_err()
                .status(),
            403
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[test]
#[should_panic(expected = "retryable actions require authorize_result_using()")]
fn a_retryable_handler_without_a_guard_is_rejected_at_registration() {
    let action = Action::new("refund").retryable(true).handler(refund);
    assert!(action.is_retryable());
    let _ = orders().actions([&action]);
}

#[laravel::test]
async fn explicit_stops_replay_in_the_original_panel_only() {
    let calls = Arc::new(AtomicUsize::new(0));
    let hooks = Arc::clone(&calls);
    let action = Action::new("refund")
        .retryable(true)
        .database_transaction(true)
        .before(move |context| {
            hooks.fetch_add(1, Ordering::SeqCst);
            async move {
                match context.arguments()["requestId"].as_str() {
                    Some("halt") => Err(context.halt()),
                    Some("cancel") => Err(context.cancel()),
                    _ => Ok(()),
                }
            }
        })
        .after(|context| async move {
            if context.arguments()["requestId"] == "after-halt" {
                return Err(context.halt());
            }
            Err(context.cancel())
        })
        .handler(refund)
        .authorize_result_using(AUTHORIZED);
    let orders = Arc::new(orders().actions([&action]));
    let placement = action
        .for_subject(&orders)
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }));
    let app = orders_app(Arc::clone(&orders), [placement]);
    app.scope(async || {
        seed().await?;
        let user = editor();
        for (id, outcome) in [
            ("halt", "halt"),
            ("cancel", "cancel"),
            ("after-halt", "unknown"),
            ("after-cancel", "unknown"),
        ] {
            let call = |method| common::call("refund", method, json!({"requestId": id}), json!({}));
            for _ in 0..2 {
                app.post("/staff/orders")
                    .acting_as(&user)
                    .json(call("action"))
                    .await
                    .assert_ok()
                    .assert_json_path("outcome", outcome);
            }
            app.post("/staff/orders")
                .acting_as(&user)
                .json(call("actionResult"))
                .await
                .assert_ok()
                .assert_json_path("result.outcome", outcome);
            assert_eq!(
                action
                    .result(&orders, &user, id)
                    .await
                    .unwrap_err()
                    .status(),
                404
            );
        }
        assert_eq!(calls.load(Ordering::SeqCst), 4);
        assert_eq!(Order::find_or_fail(42).await?.refunded, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn errors_after_a_page_claim_are_unknown_even_if_they_look_correctable() {
    async fn disconnected(user: &User, order: Order, input: Value) -> laravel::Result<Order> {
        refund(user, order, input).await?;
        Err(InvalidInput::new().with("amount", "Not confirmed.").into())
    }
    let failed = Action::new("failed")
        .retryable(true)
        .handler(disconnected)
        .authorize_result_using(AUTHORIZED);
    let after = Action::new("after")
        .retryable(true)
        .after(|_| async { Err(laravel::abort(403)) })
        .handler(refund)
        .authorize_result_using(AUTHORIZED);
    let lost = Action::new("lost")
        .retryable(true)
        .handler(refund)
        .authorize_result_using(AUTHORIZED);
    let switched = Action::new("switched")
        .retryable(true)
        .before(|context| async move { context.replace_subject(Order::find_or_fail(43).await?) })
        .handler(refund)
        .authorize_result_using(AUTHORIZED);
    let orders = Arc::new(orders().actions([&failed, &after, &lost, &switched]));
    let actions = [
        failed.for_subject(&orders),
        after.for_subject(&orders),
        lost.for_subject(&orders),
        switched.for_subject(&orders),
    ]
    .map(|action| {
        action.unwrap().subject(
            Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }),
        )
    });
    let app = orders_app(orders, actions);
    app.scope(async || {
        seed().await?;
        let user = editor();
        for name in ["switched", "failed", "after", "lost"] {
            if name == "lost" {
                db::query!("CREATE TRIGGER prevent_settlement BEFORE UPDATE ON filament_action_receipts BEGIN SELECT RAISE(ABORT, 'lost'); END").statement().await?;
            }
            for _ in 0..2 {
                app.post("/staff/orders").acting_as(&user)
                    .json(common::call(name, "action", json!({"requestId":name}), json!({})))
                    .await.assert_ok().assert_json_path("outcome", "unknown");
            }
            if name == "switched" {
                assert_eq!(Order::find_or_fail(43).await?.refunded, 0);
                assert_eq!(db::table("provider_calls").count().await?, 0);
            }
        }
        assert_eq!(db::table("provider_calls").count().await?, 3);
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}

#[laravel::test]
async fn modal_and_direct_retries_skip_ui_hooks_and_expose_only_the_receipt() {
    let calls = Arc::new(AtomicUsize::new(0));
    let hooks = Arc::clone(&calls);
    let action = Action::new("refund")
        .retryable(true)
        .database_transaction(true)
        .before(move |_| {
            hooks.fetch_add(1, Ordering::SeqCst);
            async { Ok(()) }
        })
        .handler(refund)
        .authorize_result_using(AUTHORIZED)
        .result_data_using(projection);
    let reader = Action::new("refund")
        .retryable(false)
        .handler(refund)
        .authorize_result_using(AUTHORIZED);
    let read_only = reader
        .for_subject(&Arc::new(orders().actions([&reader])))
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }))
        .key("previousRefund");
    let ordinary =
        Action::new("ordinary").action(Method::write(|_, arguments: Value| async move {
            Ok(arguments["requestId"].clone())
        }));
    let orders = Arc::new(orders().actions([&action]));
    let direct = action
        .for_subject(&orders)
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }));
    let modal = direct
        .clone()
        .key("modalRefund")
        .schema([TextInput::new("amount").required(true)]);
    let app = orders_app(orders, [direct, modal, read_only, ordinary]);
    app.scope(async || {
        let case = seed().await?;
        let user = editor();
        app.get("/staff/orders")
            .acting_as(&user)
            .await
            .assert_inertia()
            .equals("page.schema.0.props.retryable", true);
        let send = async |body: Value| app.post("/staff/orders").acting_as(&user).json(body).await;
        for check in case["pageChecks"].as_array().unwrap() {
            let method = check["method"].as_str().unwrap();
            let status = serde_json::from_value::<u16>(check["status"].clone())?;
            send(common::call("refund", method, check["arguments"].clone(), json!({})))
                .await.assert_status(status);
        }
        assert_eq!(calls.load(Ordering::SeqCst), 0);
        assert_eq!(Order::find_or_fail(42).await?.refunded, 0);
        assert_eq!(db::table("provider_calls").count().await?, 0);
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        let modal = json!({
            "surface": "modal",
            "key": "modal",
            "mount": {"requestId":"modalRefund"},
            "request": common::call("form", "submit", json!({"requestId":"forged"}), json!({"amount":"25"})),
        });
        let direct = json!({"requestId":"refund", "amount":999});
        for (key, method, arguments, amount) in [
            ("refund", "action", direct, 50),
            ("modalRefund", "applySurface", modal, 75),
        ] {
            for _ in 0..2 {
                send(common::call(key, method, arguments.clone(), json!({})))
                    .await
                    .assert_ok();
            }
            for placement in [key, "previousRefund"] {
                let result = send(common::call(
                    placement,
                    "actionResult",
                    json!({"requestId":key}),
                    json!({}),
                ))
                .await;
                assert_eq!(
                    result.assert_ok().json()["result"],
                    json!({"id": key, "outcome":"success", "data":{"refunded":amount}})
                );
            }
        }
        let delayed = |name| common::call(name, "action", json!({"requestId":"refund"}), json!({}));
        send(delayed("previousRefund")).await.assert_status(409);
        send(delayed("ordinary")).await.assert_ok().assert_json_path("result", "refund");
        assert_eq!(calls.load(Ordering::SeqCst), 2);
        assert_eq!(db::table("provider_calls").count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
