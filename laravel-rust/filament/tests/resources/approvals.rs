use std::sync::Arc;
use std::sync::atomic::{AtomicI64, AtomicUsize, Ordering};

use filament::actions::{
    Action, ActionApi, ActionFailed, ActionHandle, ActionReceipts, Approval, ApprovalContext,
    ApprovalRounds, ApprovalStatus, Approvals, BulkStatus, DeleteAction, ResultContext,
};
use filament::forms::{TextInput, Toggle};
use filament::history::Tracking;
use filament::resources::{Api, Attribute, Resource};
use filament::schemas::{Inbox, Method, Modal, Section, Timeline};
use filament::tables::{Table, TextColumn};
use filament::{Attributes, Color, Context, History, Page, Panel, Schema, Subject};
use laravel::auth::Access;
use laravel::config::database::ConnectionConfig;
use laravel::db::{self, DatabaseError, col, values};
use laravel::model::{HasMany, Users, model};
use laravel::testing::prelude::*;
use laravel::{Application, Enum, OrAbort};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::{User, common, editor};

#[model]
struct Order {
    id: u64,
    refunded: i64,
    amount: i64,
}

#[model]
struct Shop {
    id: u64,
    #[has_many]
    orders: HasMany<ShopOrder>,
}

// An order nested under its shop.
#[model(table = "orders")]
struct ShopOrder {
    id: u64,
    shop_id: u64,
    refunded: i64,
}

#[model(table = "orders")]
struct ArchivedOrder {
    id: u64,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum OrderAttribute {
    Amount,
}

impl Attributes for OrderAttribute {
    fn attribute(self) -> filament::Attribute {
        filament::Attribute::new(Order::amount).authorize_view(|context: Context| async move {
            let order = context.subject::<Order>()?;
            Ok(Access::from(
                order.is_some_and(|order| order.id == 42 && order.amount == 0),
            ))
        })
    }
}

#[derive(db::FromRow)]
struct Round {
    previous_id: Option<String>,
    decision: Option<String>,
    explanation: Option<String>,
    superseded_at: Option<jiff::Timestamp>,
    outcome: Option<String>,
}

fn reviewer() -> User {
    User {
        id: 2,
        email: "manager@example.com".to_owned(),
        organization_id: 7,
        editor: false,
        ..User::default()
    }
}

fn review() -> Approval<User, Order> {
    Approval::new()
        .authorize_request_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor)
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Order>| {
            user.email.starts_with("manager")
        })
}

async fn refund(_: &User, mut order: Order, input: Value) -> laravel::Result<()> {
    let amount = match &input["amount"] {
        Value::String(amount) => amount.parse()?,
        amount => amount.as_i64().or_abort(422)?,
    };
    let total = order.refunded + amount;
    order.update().refunded(total).await?;
    Ok(())
}

async fn declined_refund(user: &User, order: Order, input: Value) -> laravel::Result<()> {
    refund(user, order, input).await?;
    Err(ActionFailed.into())
}

fn app() -> Application {
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers
                .add(History::new().observe::<Order>(Tracking::new().fields([Order::refunded])));
        })
        .create()
}

fn approval_case() -> Value {
    serde_json::from_str(include_str!("../../../../conformance/approval-rounds.json")).unwrap()
}

async fn seed() -> laravel::Result<Value> {
    let connection = db::default_connection()?;
    connection.transaction(ApprovalRounds::migrate).await?;
    connection.transaction(ActionReceipts::migrate).await?;
    filament::history::migrate(&connection).await?;
    connection
        .schema()
        .create("orders", |table| {
            table.id();
            table.big_integer("refunded");
            table.big_integer("amount");
        })
        .await?;
    let case = approval_case();
    // Timelines show the stored requester and reviewer by their display names.
    connection
        .schema()
        .create("users", |table| {
            table.id();
            table.string("name");
            table.string("email");
            table.big_integer("organization_id");
            table.boolean("editor");
            table.string("password").nullable();
            table.string("remember_token").nullable();
        })
        .await?;
    for (user, name) in [
        (editor(), &case["names"]["requester"]),
        (reviewer(), &case["names"]["reviewer"]),
    ] {
        db::table("users")
            .insert(values! {
                id: user.id, name: name.as_str().unwrap(), email: &user.email,
                organization_id: user.organization_id, editor: user.editor,
            })
            .await?;
    }
    for key in [&case["target"], &case["otherTarget"]] {
        db::table("orders")
            .insert(values! {id: key.as_u64().unwrap(), refunded: 0, amount: 0})
            .await?;
    }
    Ok(case)
}

async fn round(id: &str) -> laravel::Result<Round> {
    db::table("filament_approval_rounds")
        .filter(col("id").eq(id))
        .first::<Round>()
        .await?
        .or_abort(404)
}

// The attribution of each recorded change, oldest first.
async fn history() -> laravel::Result<Vec<Value>> {
    let payloads = db::table("filament_history")
        .order_by(col("id").asc())
        .pluck::<String>("payload")
        .await?;
    payloads
        .iter()
        .map(|payload| Ok(serde_json::from_str(payload)?))
        .collect()
}

fn attributed(entry: &Value, group: &str) {
    assert_eq!(entry["source"], "approval");
    assert_eq!(entry["group"], group);
    assert_eq!(entry["performedBy"]["kind"], "user");
    assert_eq!(entry["performedBy"]["name"], editor().id.to_string());
}

async fn refunded() -> laravel::Result<i64> {
    Ok(Order::query()
        .get()
        .await?
        .iter()
        .map(|order| order.refunded)
        .sum())
}

// Decisions use the panel and tenant scope of the request, so reviewers decide on the page.
fn approver<Fut>(approve: impl Fn(User, String) -> Fut + Send + Sync + 'static) -> Action
where
    Fut: Future<Output = laravel::Result<()>> + Send + 'static,
{
    let approve = Arc::new(approve);
    Action::new("approve").action(Method::write(move |context: Context, input: Value| {
        let approve = Arc::clone(&approve);
        async move {
            let reviewer = context.request().user::<User>().await?.or_abort(401)?;
            let id = input["id"].as_str().or_abort(422)?.to_owned();
            approve(reviewer, id).await
        }
    }))
}

type Refund<F, Input, R> = ActionHandle<F, ((User, Order), Input, R)>;

fn approve_on<F, Input, R>(
    handle: &Arc<Refund<F, Input, R>>,
    orders: &Arc<Resource<Order, User>>,
) -> Action
where
    F: Send + Sync + 'static,
    Input: 'static,
    R: 'static,
{
    let (handle, orders) = (Arc::clone(handle), Arc::clone(orders));
    approver(move |reviewer, id| {
        let (handle, orders) = (Arc::clone(&handle), Arc::clone(&orders));
        async move { handle.find_approval(&orders, id)?.approve(&reviewer).await }
    })
}

fn panel_app(orders: &Arc<Resource<Order, User>>, content: impl Into<Schema>) -> Application {
    let panel = Panel::new("staff")
        .resources([Arc::clone(orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("support").content(content)]);
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| {
            config
                .database
                .connections
                .insert("other".to_owned(), ConnectionConfig::new("sqlite::memory:"));
        })
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create()
}

// The request step cancels the action with a popup. The new round is the only one awaiting review.
async fn requested(body: &Value, outcome: &Value) -> laravel::Result<String> {
    assert_eq!(outcome, "cancel");
    assert_eq!(body["notifications"][0]["title"], "Approval requested");
    assert!(!body.to_string().contains("approvalId"));
    db::table("filament_approval_rounds")
        .filter(col("superseded_at").is_null() & col("decision").is_null())
        .value::<String>("id")
        .await?
        .or_abort(404)
}

fn status(result: laravel::Result<impl Sized>) -> u16 {
    result.err().expect("an error").status().as_u16()
}

#[laravel::test]
async fn an_input_condition_can_only_add_review_and_never_receives_a_result_read()
-> laravel::Result<()> {
    let case = &approval_case()["directRun"];
    let limit = Arc::new(AtomicI64::new(case["reviewFrom"].as_i64().unwrap()));
    let threshold = Arc::clone(&limit);
    let rules = review()
        .authorize_direct_run_using(|user: &User, context: ApprovalContext<'_, Order>| {
            assert!(context.data.is_empty());
            user.editor
        })
        .required_when(move |_, context| {
            assert_eq!(context.key, Some("42"));
            context.data["amount"].as_i64().unwrap() >= threshold.load(Ordering::Relaxed)
        });
    let action = Action::new("refund")
        .retryable(true)
        .handler(refund)
        .requires_approval(rules.clone())
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let other = Action::new("other")
        .handler(refund)
        .requires_approval(rules.without_required_when());
    let restricted = Action::new("restricted")
        .handler(refund)
        .requires_approval(review().required_when(|_, _| false));
    let orders = Resource::new(Order::query).actions([&action, &other, &restricted]);
    let app = app();
    Box::pin(app.scope(async || {
        seed().await?;
        let requester = editor();
        let allowed = json!({"amount":case["allowedAmount"]});
        let large = json!({"amount":case["reviewAmount"]});
        assert_eq!(
            status(action.run(&orders, &requester, 42, large.clone()).await),
            409
        );
        assert_eq!(
            status(
                restricted
                    .run(&orders, &requester, 42, allowed.clone())
                    .await
            ),
            409
        );
        let attempt = async || {
            action
                .attempt(&orders, &requester, 42, allowed.clone(), "refund-1")
                .await
        };
        assert_eq!(attempt().await?.outcome, "success");
        limit.store(1, Ordering::Relaxed);
        assert_eq!(status(attempt().await), 409);
        assert_eq!(
            action
                .result(&orders, &requester, "refund-1")
                .await?
                .outcome,
            "success"
        );
        other.run(&orders, &requester, 42, large).await?;
        let denied = User {
            editor: false,
            ..editor()
        };
        assert_eq!(
            status(action.result(&orders, &denied, "refund-1").await),
            409
        );
        assert_eq!(
            refunded().await?,
            case["allowedAmount"].as_i64().unwrap() + case["reviewAmount"].as_i64().unwrap()
        );
        Ok(())
    }))
    .await
}

#[laravel::test]
async fn a_modal_checks_normalized_input_and_rechecks_under_lock_before_writing()
-> laravel::Result<()> {
    let case = &approval_case()["directRun"];
    let threshold = case["reviewFrom"].as_i64().unwrap();
    let action = Action::new("refund")
        .schema([TextInput::new("amount")
            .integer()
            .strip_characters(",")
            .required(true)])
        .retryable(true)
        .handler(refund)
        .requires_approval(
            review()
                .authorize_direct_run_using(|_: &User, _: ApprovalContext<'_, Order>| true)
                .required_when(move |_, context| {
                    assert_eq!(context.data.len(), 1);
                    let amount = context.data["amount"].as_i64().unwrap();
                    amount >= threshold || (amount == 42 && db::in_transaction().unwrap())
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true)
        .api(ActionApi::new().input([("refund_amount", "amount")]));
    let orders = Arc::new(
        Resource::new(Order::query)
            .actions([&action])
            .api(Api::new()),
    );
    let button = action
        .for_subject(&orders)?
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }));
    let action = Arc::new(action);
    let app = panel_app(&orders, [button, approve_on(&action, &orders)]);
    Box::pin(app.scope(async || {
        seed().await?;
        let user = editor();
        app.get("/staff/support").acting_as(&user).await.assert_ok();
        let submit = async |amount: &str| {
            let request = common::call("form", "submit", json!({}), json!({"amount":amount}));
            let arguments = json!({
                "surface":"modal", "key":"modal", "request":request,
                "mount":{"amount":1,"requestId":format!("refund-{}", amount.replace(',', ""))},
            });
            app.post("/staff/support")
                .acting_as(&user)
                .json(common::call("refund", "applySurface", arguments, json!({})))
                .await
                .assert_ok()
                .json()
        };
        assert!(submit("").await["result"]["errors"].get("amount").is_some());
        let body = submit("10,000").await;
        let id = requested(&body, &body["result"]["outcome"]).await?;
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        app.post("/staff/support")
            .acting_as(&reviewer())
            .json(common::call(
                "approve",
                "action",
                json!({"id":id}),
                json!({}),
            ))
            .await
            .assert_ok();
        let post = async |amount: &Value| {
            let meta = json!({
                "input":{"refund_amount":amount}, "approvalId":id, "requestId":"approved-refund",
            });
            app.post("/api/staff/orders/42/actions/refund")
                .acting_as(&user)
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":meta}).to_string())
                .await
        };
        post(&case["allowedAmount"]).await.assert_status(409);
        for _ in 0..2 {
            post(&case["reviewAmount"])
                .await
                .assert_ok()
                .assert_json_path("meta.outcome", "success");
        }
        assert_eq!(submit("42").await["result"]["outcome"], "failure");
        submit("9,999").await;
        app.post("/staff/support")
            .acting_as(&user)
            .json(common::call(
                "refund",
                "actionResult",
                json!({"requestId":"refund-9999"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.outcome", "success");
        assert_eq!(
            refunded().await?,
            case["allowedAmount"].as_i64().unwrap() + case["reviewAmount"].as_i64().unwrap()
        );
        Ok(())
    }))
    .await
}

#[laravel::test]
async fn api_retries_bind_wire_and_mapped_input_but_receipt_reads_do_not_map_input()
-> laravel::Result<()> {
    let threshold = approval_case()["directRun"]["reviewFrom"].as_i64().unwrap();
    let rate = Arc::new(AtomicI64::new(100));
    let multiplier = Arc::clone(&rate);
    let action = Action::new("refund")
        .retryable(true)
        .handler(refund)
        .requires_approval(
            review()
                .authorize_direct_run_using(|_: &User, _: ApprovalContext<'_, Order>| true)
                .required_when(move |_, context| {
                    context.data["amount"].as_i64().unwrap() >= threshold
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true)
        .api(ActionApi::new().input_using(move |_, data| {
            let rate = multiplier.load(Ordering::Relaxed);
            async move {
                let units = data["units"].as_i64().or_abort(422)?;
                let extra = i64::from(data.contains_key("change") && db::in_transaction()?);
                Ok(json!({"amount":units * rate + extra}))
            }
        }));
    let orders = Arc::new(
        Resource::new(Order::query)
            .actions([&action])
            .api(Api::new()),
    );
    let app = panel_app(&orders, Schema::default());
    app.scope(async || {
        seed().await?;
        let user = editor();
        let post = async |input: Value, id: &str| {
            app.post("/api/staff/orders/42/actions/refund")
                .acting_as(&user)
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":{"input":input,"requestId":id}}).to_string())
                .await
        };
        post(json!({"units":"bad"}), "first")
            .await
            .assert_status(422);
        post(json!({"units":100}), "first")
            .await
            .assert_status(409)
            .assert_json_path("meta.outcome", "rejected");
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        let submit = async || post(json!({"units":50}), "first").await;
        for _ in 0..2 {
            submit()
                .await
                .assert_ok()
                .assert_json_path("meta.outcome", "success");
        }
        post(json!({"units":50,"other":1}), "first")
            .await
            .assert_status(409);
        rate.store(101, Ordering::Relaxed);
        submit().await.assert_status(409);
        rate.store(200, Ordering::Relaxed);
        submit()
            .await
            .assert_status(409)
            .assert_json_path("meta.outcome", "rejected");
        app.get("/api/staff/orders/actions/refund/results/first")
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_json_path("meta.outcome", "success");
        rate.store(100, Ordering::Relaxed);
        post(json!({"units":50,"change":true}), "under-lock")
            .await
            .assert_status(409)
            .assert_json_path("meta.outcome", "rejected");
        assert_eq!(refunded().await?, 5000);
        Ok(())
    })
    .await
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each outcome follows the same selection from denial through approval and retry"
)]
async fn a_whole_selection_approval_is_released_on_denial_and_consumed_once_on_execution()
-> laravel::Result<()> {
    for (outcome, expected) in [
        ("success", BulkStatus::Completed),
        ("failure", BulkStatus::Failed),
        ("unknown", BulkStatus::Unknown),
    ] {
        let app = app();
        Box::pin(app.scope(async || {
            let case = seed().await?;
            let threshold = case["directRun"]["reviewFrom"].as_i64().unwrap();
            let rules = review()
                .authorize_direct_run_using(|_: &User, _: ApprovalContext<'_, Order>| true)
                .authorize_request_using(|user: &User, context: ApprovalContext<'_, Order>| {
                    context.key != Some("43") || user.editor
                })
                .required_when(move |_, context| {
                    context.key == Some("43")
                        && context.data["amount"].as_i64().unwrap() >= threshold
                });
            let calls = Arc::new(AtomicUsize::new(0));
            let counter = Arc::clone(&calls);
            let action = Action::new("settle")
                .bulk_handler(move |user: &User, records: Vec<Order>, input: Value| {
                    let user = user.clone();
                    counter.fetch_add(1, Ordering::Relaxed);
                    async move {
                        assert_eq!(records.len(), 2);
                        for order in records {
                            refund(&user, order, input.clone()).await?;
                        }
                        match outcome {
                            "failure" => Err(ActionFailed.into()),
                            "unknown" => Err(laravel::Error::msg("lost response")),
                            _ => Ok(()),
                        }
                    }
                })
                .requires_approval(rules.clone());
            let individual = Action::new("refund")
                .handler(refund)
                .requires_approval(rules);
            let orders = Resource::new(Order::query).actions([&action, &individual]);
            let user = editor();
            let selection = orders.select_records(&user, [42, 43]).await?;
            let input = json!({"amount":case["directRun"]["reviewAmount"]});
            let direct = action
                .run_bulk(&orders, &user, &selection, input.clone())
                .await?;
            assert!(
                direct
                    .iter()
                    .all(|result| result.status == BulkStatus::Rejected)
            );
            let approval = action
                .request_bulk_approval(&orders, &user, &selection, input.clone())
                .await?;
            approval.approve(&reviewer()).await?;
            let run = async |caller: &User| {
                action
                    .run_bulk(&orders, caller, &selection, input.clone())
                    .approval(&approval)
                    .await
            };
            let denied = User {
                editor: false,
                ..editor()
            };
            assert!(
                run(&denied)
                    .await?
                    .iter()
                    .all(|result| result.status == BulkStatus::Rejected)
            );
            assert_eq!(round(&approval.id).await?.outcome, None);
            assert_eq!(calls.load(Ordering::Relaxed), 0);
            assert!(
                run(&user)
                    .await?
                    .iter()
                    .all(|result| result.status == expected)
            );
            assert_eq!(round(&approval.id).await?.outcome.as_deref(), Some(outcome));
            assert_eq!(status(run(&user).await), 409);
            assert_eq!(calls.load(Ordering::Relaxed), 1);
            assert_eq!(
                refunded().await?,
                if outcome == "success" {
                    2 * threshold
                } else {
                    0
                }
            );
            if outcome == "success" {
                let entries = history().await?;
                assert_eq!(entries.len(), 2);
                for entry in entries {
                    attributed(&entry, &approval.id);
                }
            }
            let results = individual
                .run_bulk(&orders, &user, &selection, input.clone())
                .await?;
            assert_eq!(results[0].status, BulkStatus::Completed);
            assert_eq!(results[1].status, BulkStatus::Rejected);
            Ok::<_, laravel::Error>(())
        }))
        .await?;
    }
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared sequence uses one round across the page and the API"
)]
async fn a_modal_request_matches_mapped_http_input_and_replays_recheck_the_approval() {
    let projections = Arc::new(std::sync::atomic::AtomicUsize::new(0));
    let calls = Arc::clone(&projections);
    let action = Action::new("refund")
        .schema([TextInput::new("amount").required(true)])
        .retryable(true)
        .handler(refund)
        .requires_approval(review().shared_across_panels(["app", "staff"]))
        .api(
            ActionApi::new()
                .input([("refund_amount", "amount")])
                .result_using(move |context, (): &()| {
                    calls.fetch_add(1, std::sync::atomic::Ordering::Relaxed);
                    context.partial_success("Refunded in part")?;
                    Ok(Value::Null)
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let ordinary = Action::new("ordinary").handler(refund).api(true);
    let direct = Action::new("direct")
        .schema([TextInput::new("amount").required(true)])
        .retryable(true)
        .handler(refund)
        .requires_approval(review().authorize_direct_run_using(
            |user: &User, context: ApprovalContext<'_, Order>| {
                assert!(context.data.is_empty());
                user.editor && context.key == Some("42")
            },
        ))
        .api(ActionApi::new().input([("refund_amount", "amount")]))
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let orders = Arc::new(
        Resource::new(Order::query)
            .attributes([Attribute::new(Order::refunded)])
            .read_identifier_using(|order| order.refunded)
            .actions([&action, &ordinary, &direct])
            .api(Api::new()),
    );
    let button = action
        .for_subject(&orders)
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }));
    let action = Arc::new(action);
    let approve = approve_on(&action, &orders);
    let panel = Panel::new("staff")
        .resources([Arc::clone(&orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("support").content([button, approve])])
        .open_api(true);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
            providers.add(
                Panel::new("app")
                    .resources([Arc::clone(&orders)])
                    .can_access_panel::<User>(|_: &User| true),
            );
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let requester = editor();
        let document = app
            .get("/api/staff/openapi.json")
            .acting_as(&requester)
            .await
            .assert_ok()
            .json();
        let meta = &super::request_schema(
            &document["paths"]["/api/staff/orders/{key}/actions/refund"]["post"],
        )["properties"]["meta"];
        assert_eq!(
            meta["required"],
            json!(["input", "requestId", "approvalId"])
        );
        assert_eq!(
            meta["properties"]["approvalId"],
            json!({"type": "string", "format": "uuid"})
        );
        let direct_meta = &super::request_schema(
            &document["paths"]["/api/staff/orders/{key}/actions/direct"]["post"],
        )["properties"]["meta"];
        assert_eq!(direct_meta["required"], json!(["input", "requestId"]));
        assert_eq!(
            direct_meta["properties"]["approvalId"],
            meta["properties"]["approvalId"]
        );
        let identifier = app
            .get("/api/staff/orders/42")
            .acting_as(&requester)
            .await
            .assert_ok()
            .json()["data"]["meta"]["readIdentifier"]
            .take();
        assert!(identifier.is_string());
        let submit = common::call(
            "refund",
            "applySurface",
            json!({
                "surface": "modal", "key": "modal", "mount": {"readIdentifier":identifier},
                "request": common::call("form", "submit", json!({}), json!({"amount": "50"})),
            }),
            json!({}),
        );
        let body = app
            .post("/staff/support")
            .acting_as(&requester)
            .json(submit)
            .await
            .assert_ok()
            .json();
        let id = requested(&body, &body["result"]["outcome"]).await?;
        assert_eq!(db::table("filament_approval_rounds").count().await?, 1);
        let send = async |user: &User, action: &str, meta: Value| {
            app.post(format!("/api/staff/orders/42/actions/{action}"))
                .acting_as(user)
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({ "meta": meta }).to_string())
                .await
        };
        let post = async |user: &User, amount: &str, request_id: &str| {
            let meta = json!({
                "input": {"refund_amount": amount}, "approvalId": id, "requestId": request_id,
            });
            send(user, "refund", meta).await
        };
        let unapproved = json!({"input": {"refund_amount": "50"}, "requestId": "unapproved"});
        let unapproved = send(&requester, "refund", unapproved)
            .await
            .assert_status(409)
            .json();
        assert_eq!(unapproved["meta"]["outcome"], "rejected");
        assert_eq!(
            unapproved["errors"][0]["detail"],
            "Request approval before running this action."
        );
        let ordinary = json!({"input": {"amount": 50}, "approvalId": id});
        send(&requester, "ordinary", ordinary)
            .await
            .assert_status(400);
        let pending = post(&requester, "50", "same-refund")
            .await
            .assert_status(409)
            .json();
        assert_eq!(pending, case["awaitingApproval"]);
        // A direct call outside a panel doesn't join the shared review.
        let outside = action.find_approval(&orders, &id)?;
        assert_eq!(status(outside.decision(&reviewer()).await), 404);
        app.post("/staff/support")
            .acting_as(&reviewer())
            .json(common::call(
                "approve",
                "action",
                json!({"id": id}),
                json!({}),
            ))
            .await
            .assert_ok();
        post(&requester, "500", "changed-refund")
            .await
            .assert_status(409);
        assert_eq!(db::table("filament_action_receipts").count().await?, 1);
        assert_eq!(
            db::table("filament_action_receipts")
                .value::<String>("outcome")
                .await?
                .unwrap(),
            "failure"
        );
        let mismatched = post(&requester, "50", "changed-refund")
            .await
            .assert_status(409)
            .json();
        assert_eq!(
            mismatched,
            json!({"errors":[{"status":"409", "title":"Conflict"}]})
        );
        for _ in 0..2 {
            post(&requester, "50", "same-refund")
                .await
                .assert_ok()
                .assert_json_path("meta.outcome", "partialSuccess");
        }
        let retry = json!({
            "input": {"refund_amount": "50"}, "approvalId": id, "requestId": "same-refund",
        });
        app.post("/api/app/orders/42/actions/refund")
            .acting_as(&requester)
            .header("Content-Type", "application/vnd.api+json")
            .body(json!({"meta": retry}).to_string())
            .await
            .assert_status(403);
        assert_eq!(projections.load(std::sync::atomic::Ordering::Relaxed), 1);
        assert_eq!(round(&id).await?.outcome.as_deref(), Some("partialSuccess"));
        let denied = User {
            editor: false,
            ..editor()
        };
        post(&denied, "50", "same-refund").await.assert_status(403);
        assert_eq!(refunded().await?, 50);
        let mut meta = json!({"input":{"refund_amount":"5"},"requestId":"direct-refund"});
        for _ in 0..2 {
            send(&requester, "direct", meta.clone()).await.assert_ok();
        }
        send(&denied, "direct", meta.clone())
            .await
            .assert_status(409);
        meta["approvalId"] = json!(id);
        meta["requestId"] = json!("foreign-round");
        send(&requester, "direct", meta).await.assert_status(404);
        assert_eq!(refunded().await?, 55);
        assert_eq!(db::table("filament_approval_rounds").count().await?, 1);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn only_approval_conflicts_reject_an_api_action_before_its_handler_starts() {
    async fn conflict(_: &User, _: Order, _: Value) -> laravel::Result<()> {
        Err(laravel::abort_with(409, "Private handler conflict"))
    }

    async fn nested(user: &User, order: Order, input: Value) -> laravel::Result<()> {
        let action = Action::new("refund")
            .handler(refund)
            .requires_approval(review());
        let orders = Resource::new(Order::query).actions([&action]);
        action.run(&orders, user, order.id, input).await
    }

    let approval = review()
        .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Order>| user.editor);
    let ordinary = Action::new("ordinary").handler(conflict).api(true);
    let nested = Action::new("nested").handler(nested).api(true);
    let direct = Action::new("direct")
        .handler(conflict)
        .requires_approval(approval.clone())
        .api(true);
    let retry = Action::new("retry")
        .retryable(true)
        .handler(conflict)
        .requires_approval(approval)
        .api(true)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let orders = Arc::new(
        Resource::new(Order::query)
            .actions([&ordinary, &nested, &direct, &retry])
            .api(Api::new()),
    );
    let app = panel_app(&orders, Schema::default());
    app.scope(async || {
        seed().await?;
        let post = async |user: &User, action: &str, meta: Value| {
            app.post(format!("/api/staff/orders/42/actions/{action}"))
                .acting_as(user)
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":meta}).to_string())
                .await
        };
        post(&reviewer(), "direct", json!({"input":{}}))
            .await
            .assert_status(409)
            .assert_json_path("meta.outcome", "rejected");
        for action in ["ordinary", "nested", "direct"] {
            let body = post(&editor(), action, json!({"input":{}}))
                .await
                .assert_status(409)
                .json();
            assert_eq!(
                body,
                json!({"errors":[{"status":"409", "title":"Conflict"}]})
            );
        }
        let retry = json!({"input":{}, "requestId":"handler-conflict"});
        post(&editor(), "retry", retry.clone())
            .await
            .assert_status(500)
            .assert_json_path("meta.outcome", "unknown");
        post(&editor(), "retry", retry)
            .await
            .assert_ok()
            .assert_json_path("meta.outcome", "unknown");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn permission_to_view_does_not_allow_decisions_and_direct_runs_never_ignore_a_round() {
    let action = Action::new("refund")
        .retryable(true)
        .handler(refund)
        .requires_approval(
            review()
                .authorize_view_using(|user: &User, _: ApprovalContext<'_, Order>| user.id == 3)
                .authorize_direct_run_using(|user: &User, context: ApprovalContext<'_, Order>| {
                    assert!(context.data.is_empty());
                    user.editor && context.key == Some("42")
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let orders = Resource::new(Order::query)
        .attributes([Attribute::new(Order::amount)])
        .actions([&action]);
    let app = app();
    Box::pin(app.scope(async || {
        let input = seed().await?["input"].clone();
        let requester = editor();
        let viewer = User {
            id: 3,
            ..User::default()
        };
        let request = action
            .request_approval(&orders, &requester, 42, input.clone())
            .await?;
        assert_eq!(request.input(&viewer).await?["amount"], input["amount"]);
        assert_eq!(status(request.approve(&viewer).await), 403);
        assert_eq!(
            status(
                Box::pin(action.run_with_approval(
                    &orders,
                    &requester,
                    42,
                    input.clone(),
                    &request
                ))
                .await
            ),
            409
        );
        assert_eq!(
            status(
                Box::pin(action.attempt_with_approval(
                    &orders,
                    &requester,
                    42,
                    input.clone(),
                    "pending",
                    &request
                ))
                .await
            ),
            409
        );
        action.run(&orders, &requester, 42, input.clone()).await?;
        for _ in 0..2 {
            Box::pin(action.attempt(&orders, &requester, 42, input.clone(), "authorized")).await?;
        }
        let denied = User {
            editor: false,
            ..editor()
        };
        assert_eq!(
            status(Box::pin(action.attempt(&orders, &denied, 42, input, "authorized")).await),
            409
        );
        assert_eq!(refunded().await?, 100);
        request.approve(&reviewer()).await?;
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn standalone_decisions_stay_separate_from_execution_and_keep_earlier_rounds() {
    let app = app();
    app.scope(async || {
        let case = seed().await?;
        let review = Approval::named("refund")
            .authorize_request_using(|user: &User, _: ApprovalContext<'_>| user.editor)
            .authorize_decision_using(|user: &User, _: ApprovalContext<'_>| {
                user.email.starts_with("manager")
            });
        let (requester, reviewer) = (editor(), reviewer());
        let first = review.request(&requester, 42, &case["input"]).await?;
        assert_eq!(status(first.approve(&requester).await), 403);
        assert_eq!(status(review.request(&reviewer, 42, json!({})).await), 403);
        first
            .request_changes(&reviewer)
            .explanation("Check the amount.")
            .await?;
        assert_eq!(status(first.approve(&reviewer).await), 409);
        let second = review
            .request(&requester, 42, &case["revision"])
            .previous(&first)
            .await?;
        review.find(second.id.clone()).reject(&reviewer).await?;
        let original = round(&first.id).await?;
        assert_eq!(original.decision.as_deref(), Some("changesRequested"));
        assert_eq!(original.explanation.as_deref(), Some("Check the amount."));
        assert!(original.superseded_at.is_some());
        assert_eq!(
            round(&second.id).await?.decision.as_deref(),
            Some("rejected")
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn only_the_current_approved_round_authorizes_one_exact_run() {
    let action = Action::new("refund")
        .retryable(true)
        .handler(refund)
        .requires_approval(review())
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let ordinary = Action::new("ordinary").handler(refund);
    let orders = Resource::new(Order::query).actions([&action, &ordinary]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (key, data, revision) = (42, case["input"].clone(), case["revision"].clone());
        let (requester, reviewer) = (editor(), reviewer());
        let first = action
            .request_approval(&orders, &requester, key, data.clone())
            .await?;
        assert_eq!(
            status(action.run(&orders, &requester, key, data.clone()).await),
            409
        );
        let run = async |user: &User, key: u64, data: &Value, approval| {
            action
                .run_with_approval(&orders, user, key, data.clone(), approval)
                .await
        };
        assert_eq!(status(run(&requester, key, &data, &first).await), 409);
        assert_eq!(
            status(
                ordinary
                    .run_with_approval(&orders, &requester, key, data.clone(), &first)
                    .await
            ),
            409
        );
        let outsider = User {
            id: 3,
            email: "guest@example.com".to_owned(),
            ..reviewer.clone()
        };
        let pending = first.decision(&reviewer).await?;
        assert_eq!(pending.status, ApprovalStatus::Pending);
        assert_eq!(pending.requester_id, requester.id.to_string());
        assert_eq!(pending.reviewer_id, None);
        assert_eq!(pending.decided_at, None);
        first
            .approve(&reviewer)
            .explanation(case["explanation"].as_str().unwrap())
            .await?;
        let decision = first.decision(&requester).await?;
        assert_eq!(decision.status, ApprovalStatus::Approved);
        assert_eq!(decision.requester_id, requester.id.to_string());
        assert_eq!(decision.reviewer_id, Some(reviewer.id.to_string()));
        assert_eq!(
            decision.explanation.as_deref(),
            case["explanation"].as_str()
        );
        assert!(decision.decided_at.is_some());
        assert!(!decision.superseded);
        assert_eq!(status(first.decision(&outsider).await), 403);
        assert_eq!(status(run(&reviewer, key, &data, &first).await), 403);
        assert_eq!(status(run(&requester, key, &revision, &first).await), 409);
        assert_eq!(status(run(&requester, 43, &data, &first).await), 409);
        // A revision replaces a request for the same record only.
        let elsewhere = action
            .request_approval(&orders, &requester, 43, revision.clone())
            .previous(&first);
        assert_eq!(status(elsewhere.await), 409);
        assert!(round(&first.id).await?.superseded_at.is_none());
        let second = action
            .request_approval(&orders, &requester, key, revision.clone())
            .previous(&first)
            .await?;
        assert_eq!(status(run(&requester, key, &data, &first).await), 409);
        assert!(first.decision(&reviewer).await?.superseded);
        second.approve(&reviewer).await?;
        let reordered = json!({"reason": revision["reason"], "amount": revision["amount"]});
        run(&requester, key, &reordered, &second).await?;
        assert_eq!(status(run(&requester, key, &revision, &second).await), 409);
        assert_eq!(refunded().await?, 500);
        let entries = history().await?;
        assert_eq!(entries.len(), 1);
        attributed(&entries[0], &second.id);
        let decided = round(&first.id).await?;
        assert_eq!(decided.decision.as_deref(), Some("approved"));
        assert_eq!(decided.explanation.as_deref(), case["explanation"].as_str());
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn duplicate_attempts_and_result_reads_recheck_the_approval_and_access() {
    let action = Action::new("refund")
        .retryable(true)
        .handler(refund)
        .requires_approval(review())
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let orders = Resource::new(Order::query)
        .authorize_resource_using(|user: &User| user.email != "blocked@example.com")
        .authorize_record_using(|user: &User, _: &Order| user.email != "restricted@example.com")
        .actions([&action]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let request_id = case["requestId"].as_str().unwrap();
        let requester = editor();
        let approval = action
            .request_approval(&orders, &requester, 42, case["input"].clone())
            .await?;
        let attempt = async |user: &User| {
            let input = case["input"].clone();
            Box::pin(action.attempt_with_approval(&orders, user, 42, input, request_id, &approval))
                .await
        };
        assert_eq!(status(attempt(&requester).await), 409);
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        assert_eq!(
            status(
                Box::pin(action.attempt(
                    &orders,
                    &requester,
                    42,
                    case["input"].clone(),
                    request_id
                ))
                .await
            ),
            409
        );
        approval.approve(&reviewer()).await?;
        for _ in 0..2 {
            assert_eq!(attempt(&requester).await?.outcome, "success");
        }
        for email in ["blocked@example.com", "restricted@example.com"] {
            let denied = User {
                email: email.to_owned(),
                ..editor()
            };
            assert_eq!(status(attempt(&denied).await), 403);
            assert_eq!(
                status(action.result(&orders, &denied, request_id).await),
                403
            );
        }
        let denied = User {
            editor: false,
            ..editor()
        };
        assert_eq!(status(attempt(&denied).await), 403);
        assert_eq!(
            status(action.result(&orders, &denied, request_id).await),
            403
        );
        assert_eq!(refunded().await?, 50);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_failed_payment_keeps_the_approved_decision() {
    let action = Action::new("refund")
        .handler(declined_refund)
        .requires_approval(review());
    let orders = Resource::new(Order::query).actions([&action]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let requester = editor();
        let approval = action
            .request_approval(&orders, &requester, 42, case["input"].clone())
            .await?;
        approval.approve(&reviewer()).await?;
        let error = action
            .run_with_approval(&orders, &requester, 42, case["input"].clone(), &approval)
            .await
            .unwrap_err();
        assert!(error.is::<ActionFailed>());
        let row = round(&approval.id).await?;
        assert_eq!(row.decision.as_deref(), Some("approved"));
        assert_eq!(row.outcome.as_deref(), Some("failure"));
        assert_eq!(refunded().await?, 0);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn accepted_background_work_is_the_outcome_without_settling_it() {
    let action = Action::new("sync")
        .record_handler(async |_: &User, _: Order| Action::accept().await)
        .requires_approval(review())
        .authorize_result_using(|_: &User, _: ResultContext<'_, Order>| true);
    let orders = Resource::new(Order::query).actions([&action]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (requester, key) = (editor(), case["target"].as_u64().unwrap());
        let approval = action.request_approval(&orders, &requester, key).await?;
        approval.approve(&reviewer()).await?;
        let receipt = action
            .run_with_approval(&orders, &requester, key, &approval)
            .await?;
        assert_eq!(receipt.outcome, "accepted");
        assert_eq!(
            round(&approval.id).await?.outcome.as_deref(),
            Some("accepted")
        );
        let outcome = db::table("filament_action_receipts")
            .value::<String>("outcome")
            .await?;
        assert_eq!(outcome.as_deref(), Some("accepted"));
        assert_eq!(
            action
                .result(&orders, &requester, &receipt.id)
                .await?
                .outcome,
            "accepted"
        );
        let again = action.run_with_approval(&orders, &requester, key, &approval);
        assert_eq!(status(again.await), 409);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

fn refund_panel(id: &str, approval: Approval<User, Order>) -> Panel<User> {
    let action = Action::new("refund")
        .schema([TextInput::new("amount").required(true)])
        .handler(refund)
        .requires_approval(approval.reviewable_inputs(["amount"]));
    let orders = Arc::new(
        Resource::new(Order::query)
            .table(|table| table.columns([TextColumn::from_attribute(OrderAttribute::Amount)]))
            .actions([&action]),
    );
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = action.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    Panel::new(id)
        .resources([orders])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("support").content((button, timeline))])
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the same request crosses panels for viewing, deciding, revising and running"
)]
async fn panels_share_decisions_but_only_the_originating_panel_can_revise_or_run_a_request() {
    let panels: Vec<String> =
        serde_json::from_value(approval_case()["sharedPanels"].take()).unwrap();
    let shared = review().shared_across_panels(&panels);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(move |providers| {
            let staff = review().shared_across_panels(panels.into_iter().rev());
            let extra = review().shared_across_panels(["app", "staff", "extra"]);
            providers.add(refund_panel("app", shared.clone()));
            providers.add(refund_panel("staff", staff));
            providers.add(refund_panel("other", shared.clone()));
            providers.add(refund_panel("extra", extra));
            providers.add(refund_panel("local", shared.without_shared_panels()));
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        seed().await?;
        let (requester, reviewer) = (editor(), reviewer());
        let submit = async |panel: &str, mount: Value| {
            let request = common::call("form", "submit", json!({}), json!({"amount": "50"}));
            let arguments =
                json!({"surface": "modal", "key": "modal", "mount": mount, "request": request});
            app.post(format!("/{panel}/support"))
                .acting_as(&requester)
                .json(common::call("refund", "applySurface", arguments, json!({})))
                .await
        };
        let body = submit("app", json!({})).await.assert_ok().json();
        let id = requested(&body, &body["result"]["outcome"]).await?;
        let call = async |panel: &str, user: &User, method: &str| {
            let arguments = json!({"id": id, "decision": "approve"});
            app.post(format!("/{panel}/support"))
                .acting_as(user)
                .json(common::call("timeline", method, arguments, json!({})))
                .await
        };
        let entries = async |panel: &str, user: &User| {
            let body = call(panel, user, "getTimeline").await.assert_ok().json();
            body["result"]["sources"][0]["entries"].clone()
        };
        for panel in ["other", "extra", "local"] {
            assert_eq!(entries(panel, &reviewer).await, json!([]));
            call(panel, &reviewer, "approvals:decide")
                .await
                .assert_status(404);
        }
        assert_eq!(
            entries("staff", &reviewer).await[0]["data"]["input"][0]["value"],
            "50"
        );
        Order::find_or_fail(42).await?.update().amount(1).await?;
        assert_eq!(
            entries("staff", &reviewer).await[0]["data"]["input"],
            json!([])
        );
        assert_eq!(entries("staff", &requester).await, json!([]));
        let manager = User {
            email: reviewer.email.clone(),
            ..requester.clone()
        };
        assert_eq!(
            entries("staff", &manager).await[0]["data"]["canDecide"],
            false
        );
        call("staff", &manager, "approvals:decide")
            .await
            .assert_status(403);
        assert_eq!(
            entries("staff", &reviewer).await[0]["data"]["canDecide"],
            true
        );
        call("staff", &reviewer, "approvals:decide")
            .await
            .assert_ok();
        assert_eq!(entries("staff", &manager).await[0]["data"]["canRun"], false);
        call("staff", &manager, "approvals:run")
            .await
            .assert_status(403);
        submit("staff", json!({"previousApprovalId": id}))
            .await
            .assert_status(409);
        submit("staff", json!({})).await.assert_ok();
        assert!(round(&id).await?.superseded_at.is_none());
        assert_eq!(entries("app", &requester).await[0]["data"]["canRun"], true);
        call("app", &requester, "approvals:run").await.assert_ok();
        call("app", &requester, "approvals:run")
            .await
            .assert_status(409);
        assert_eq!(refunded().await?, 50);
        let history = entries("staff", &reviewer).await;
        let original = history
            .as_array()
            .unwrap()
            .iter()
            .find(|entry| entry["id"] == id)
            .unwrap();
        assert_eq!(original["data"]["outcome"], "success");
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the request, decision and run share one round across three users"
)]
async fn reviewers_decide_and_requesters_run_approvals_from_the_record_timeline() {
    let action = Action::new("refund")
        .label("Refund")
        .authorize(|context: Context| async move {
            Ok(context.subject::<Order>()?.or_abort(404)?.amount != 1)
        })
        .hidden(|context: Context| async move {
            Ok(context.subject::<Order>()?.or_abort(404)?.amount == 2)
        })
        .disabled(|context: Context| async move {
            Ok(context.subject::<Order>()?.or_abort(404)?.amount == 3)
        })
        .schema((
            // A layout component doesn't add to the input's path, so its field still names it.
            Section::new("Refund").schema([TextInput::new("amount")
                .label("Refund amount")
                .required(true)]),
            TextInput::new("reason"),
        ))
        .success_notification_title("Refunded")
        .success_redirect_url("/orders")
        .handler(refund)
        .requires_approval(review().reviewable_inputs(["amount", "reason"]));
    let orders = Arc::new(Resource::new(Order::query).actions([&action]));
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = action.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    let panel = Panel::new("staff")
        .resources([Arc::clone(&orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("support").content((button, timeline))]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (requester, reviewer) = (editor(), reviewer());
        let stranger = User {
            id: 3,
            email: "guest@example.com".to_owned(),
            editor: false,
            ..reviewer.clone()
        };
        let call = async |user: &User, method: &str, arguments: Value| {
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call("timeline", method, arguments, json!({})))
                .await
        };
        let entries = async |user: &User| {
            let body = call(user, "getTimeline", json!({}))
                .await
                .assert_ok()
                .json();
            assert_eq!(body["result"]["sources"][0]["key"], "approvals");
            body["result"]["sources"][0]["entries"].clone()
        };
        // Each viewer sees the shared step's fields on the newest entry, or nothing for `null`.
        let viewers = [
            ("requester", &requester),
            ("reviewer", &reviewer),
            ("stranger", &stranger),
        ];
        let expect_step = async |step: &str| {
            for (name, user) in viewers {
                let Some(expected) = case["timeline"][step].get(name) else {
                    continue;
                };
                let entries = entries(user).await;
                let Some(fields) = expected.as_object() else {
                    assert_eq!(entries, json!([]), "{step}: {name}");
                    continue;
                };
                for (field, value) in fields {
                    assert_eq!(&entries[0]["data"][field], value, "{step}: {name}.{field}");
                }
            }
        };
        let submit = async |amount: &str| {
            let state = json!({"amount": amount, "reason": case["input"]["reason"]});
            let request = common::call("form", "submit", json!({}), state);
            let arguments =
                json!({"surface": "modal", "key": "modal", "mount": {}, "request": request});
            app.post("/staff/support")
                .acting_as(&requester)
                .json(common::call("refund", "applySurface", arguments, json!({})))
                .await
                .assert_ok()
                .json()
        };
        let body = submit(&case["input"]["amount"].to_string()).await;
        let id = requested(&body, &body["result"]["outcome"]).await?;
        // A single-record round is stored under the record's shared identity, not its bare key.
        let target = db::table("filament_approval_rounds")
            .value::<String>("target")
            .await?
            .unwrap();
        assert_eq!(target.len(), 64);
        expect_step("requested").await;
        assert_eq!(entries(&requester).await[0]["data"]["action"], "Refund");

        let approve = json!({"id": id, "decision": "approve"});
        call(&stranger, "approvals:decide", approve.clone())
            .await
            .assert_status(403);
        call(&requester, "approvals:decide", approve)
            .await
            .assert_status(403);
        let explanation = case["explanation"].as_str().unwrap();
        let arguments = json!({
            "id": id, "decision": "approve", "explanation": format!(" {explanation} "),
        });
        call(&reviewer, "approvals:decide", arguments)
            .await
            .assert_ok();
        call(&reviewer, "approvals:run", json!({"id": id}))
            .await
            .assert_status(403);
        assert_eq!(refunded().await?, 0);
        expect_step("approved").await;
        assert_eq!(
            entries(&requester).await[0]["data"]["confirmation"],
            json!({
                "heading": "Refund",
                "description": "Are you sure you would like to do this?",
                "submitActionLabel": "Refund",
                "cancelActionLabel": "Cancel",
            })
        );
        assert!(
            entries(&reviewer).await[0]["data"]
                .get("confirmation")
                .is_none()
        );

        // Each registered action guard can change after approval. A refused run leaves it unused.
        for amount in [1, 2, 3] {
            db::table("orders")
                .filter(col("id").eq(42))
                .update(values! { amount: amount })
                .await?;
            assert_eq!(entries(&requester).await[0]["data"]["canRun"], false);
            call(&requester, "approvals:run", json!({"id": id}))
                .await
                .assert_status(403);
            assert!(round(&id).await?.outcome.is_none());
        }
        assert_eq!(refunded().await?, 0);
        db::table("orders")
            .filter(col("id").eq(42))
            .update(values! { amount: 0 })
            .await?;
        let body = call(&requester, "approvals:run", json!({"id": id}))
            .await
            .assert_ok()
            .json();
        assert_eq!(body["notifications"][0]["title"], "Refunded");
        assert_eq!(body["result"], "/orders");
        call(&requester, "approvals:run", json!({"id": id}))
            .await
            .assert_status(409);
        assert_eq!(json!(refunded().await?), case["input"]["amount"]);
        expect_step("ran").await;

        // Submitting the modal again replaces the requester's open request, but not a used one.
        for amount in ["60", "70"] {
            submit(amount).await;
        }
        let with_amount = async |amount: &str| {
            db::table("filament_approval_rounds")
                .filter(col("snapshot").like(format!("%\"{amount}\"%")))
                .value::<String>("id")
                .await?
                .or_abort(404)
        };
        let (sixty, seventy) = (with_amount("60").await?, with_amount("70").await?);
        assert!(round(&id).await?.superseded_at.is_none());
        assert!(round(&sixty).await?.superseded_at.is_some());
        assert_eq!(round(&seventy).await?.previous_id, Some(sixty));
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_timeline_run_uses_the_configured_confirmation_without_the_action_form() {
    let action = Action::new("refund")
        .color(|_: Context| async { Ok(Color::Warning) })
        .modal(
            Modal::new()
                .heading(|context: Context| async move {
                    Ok(format!(
                        "Refund order {}?",
                        context.subject::<Order>()?.or_abort(404)?.id
                    ))
                })
                .description("This cannot be undone.")
                .submit_action_label("Issue refund")
                .cancel_action_label("Keep order"),
        )
        .schema((
            TextInput::new("amount").integer().label("Refund"),
            Toggle::new("notify").label("Refund"),
        ))
        .handler(refund)
        .requires_approval(review().reviewable_inputs(["amount", "notify"]));
    let orders = Arc::new(Resource::new(Order::query).actions([&action]));
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = action.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    let app = panel_app(&orders, (button, timeline));
    Box::pin(app.scope(async || {
        seed().await?;
        let requester = editor();
        let page = async || {
            app.get("/staff/support")
                .acting_as(&requester)
                .header("X-Inertia", "true")
                .await
                .assert_ok()
                .json()["props"]["page"]["schema"]
                .take()
        };
        assert_eq!(
            page().await[0]["surfaces"]["modal"]["props"]["submitActionLabel"],
            "Issue refund"
        );
        let request = common::call(
            "form",
            "submit",
            json!({}),
            json!({"amount": 50, "notify": true}),
        );
        let arguments =
            json!({"surface": "modal", "key": "modal", "mount": {}, "request": request});
        let body = app
            .post("/staff/support")
            .acting_as(&requester)
            .json(common::call("refund", "applySurface", arguments, json!({})))
            .await
            .assert_ok()
            .json();
        let id = requested(&body, &body["result"]["outcome"]).await?;
        let arguments = json!({"id": id, "decision": "approve"});
        app.post("/staff/support")
            .acting_as(&reviewer())
            .json(common::call(
                "timeline",
                "approvals:decide",
                arguments,
                json!({}),
            ))
            .await
            .assert_ok();
        let data = &page().await[1]["props"]["sources"][0]["entries"][0]["data"];
        assert_eq!(
            data["input"],
            json!([
                {"name": "amount", "label": "Refund", "value": 50},
                {"name": "notify", "label": "Refund", "value": true},
            ])
        );
        assert_eq!(
            data["confirmation"],
            json!({
                "heading": "Refund order 42?",
                "description": "This cannot be undone.",
                "submitActionLabel": "Issue refund",
                "cancelActionLabel": "Keep order",
                "color": "warning",
            })
        );
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_foreign_timeline_cannot_use_another_panels_resource_and_decision_rule() {
    let shared = review().shared_across_panels(["app", "staff"]);
    let refund = Action::new("refund")
        .handler(refund)
        .requires_approval(shared.clone());
    let foreign = Arc::new(Resource::new(Order::query).actions([&refund]));
    let timeline = Timeline::new()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await }))
        .sources([Approvals::for_record(&foreign)]);
    let local = Action::new("refund")
        .handler(declined_refund)
        .requires_approval(
            shared.authorize_decision_using(|_: &User, _: ApprovalContext<'_, Order>| false),
        );
    let orders = Arc::new(Resource::new(Order::query).actions([&local]));
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(move |providers| {
            providers.add(
                Panel::new("app")
                    .can_access_panel::<User>(|_: &User| true)
                    .resources([Arc::clone(&foreign)])
                    .pages([Page::new("support").content([refund
                        .for_subject(&foreign)
                        .unwrap()
                        .subject(
                            Subject::of::<Order>()
                                .resolve_using(|_| async { Order::find_or_fail(42).await }),
                        )])]),
            );
            providers.add(
                Panel::new("staff")
                    .can_access_panel::<User>(|_: &User| true)
                    .resources([orders])
                    .pages([Page::new("support").content([timeline])]),
            );
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    app.scope(async || {
        seed().await?;
        let result = app
            .post("/app/support")
            .acting_as(&editor())
            .json(common::call(
                "refund",
                "action",
                json!({"amount": 50}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let id = requested(&result, &result["outcome"]).await?;
        for method in ["getTimeline", "approvals:decide"] {
            app.post("/staff/support")
                .acting_as(&reviewer())
                .json(common::call(
                    "timeline",
                    method,
                    json!({"id": id, "decision":"approve"}),
                    json!({}),
                ))
                .await
                .assert_status(404);
        }
        assert_eq!(round(&id).await?.decision, None);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn nobody_decides_their_own_request_but_requesters_read_their_input() {
    let action = Action::new("refund")
        .handler(refund)
        .requires_approval(review().reviewable_inputs(["amount"]));
    let orders = Resource::new(Order::query).actions([&action]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let manager = User {
            editor: true,
            ..reviewer()
        };
        let approval = action
            .request_approval(&orders, &manager, 42, case["input"].clone())
            .await?;
        let error = approval.approve(&manager).await.unwrap_err();
        assert_eq!(error.status(), 403);
        assert_eq!(
            error.to_string(),
            "Someone else needs to review your request."
        );
        assert_eq!(round(&approval.id).await?.decision, None);

        let approval = action
            .request_approval(&orders, &editor(), 42, case["input"].clone())
            .await?;
        let amount = &case["input"]["amount"];
        assert_eq!(approval.input(&editor()).await?["amount"], *amount);
        assert_eq!(approval.input(&reviewer()).await?["amount"], *amount);
        let outsider = User {
            id: 3,
            editor: true,
            ..editor()
        };
        assert_eq!(status(approval.input(&outsider).await), 403);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn reviewers_see_readable_attributes_and_only_listed_inputs() {
    let action = Action::new("refund")
        .handler(refund)
        .requires_approval(review().reviewable_inputs(["amount", "reason"]));
    let orders = Resource::new(Order::query)
        .attributes([Attribute::new(Order::amount).readable(|user: &User| {
            user.email.starts_with("manager") && user.organization_id == 7
        })])
        .actions([&action]);
    let app = app();
    app.scope(async || {
        let case = seed().await?;
        let mut input = case["input"].as_object().unwrap().clone();
        input.insert("card".to_owned(), json!("4242"));
        let requester = editor();
        let request = action
            .request_approval(&orders, &requester, 42, Value::Object(input))
            .await?;
        // The requester reads their own input without the decision permission, by field access.
        let reason = json!({"reason": case["input"]["reason"]});
        assert_eq!(Value::Object(request.input(&requester).await?), reason);
        let outsider = User {
            id: 3,
            ..requester.clone()
        };
        assert_eq!(status(request.input(&outsider).await), 403);
        let mut reviewer = reviewer();
        assert_eq!(
            Value::Object(request.input(&reviewer).await?),
            case["input"]
        );
        reviewer.organization_id = 8;
        assert_eq!(Value::Object(request.input(&reviewer).await?), reason);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_listed_attribute_must_be_readable_on_every_selected_record() {
    let action = Action::new("refund")
        .handler(refund)
        .requires_approval(review().reviewable_inputs(["amount", "reason"]));
    let orders = Resource::new(Order::query)
        .table(|table| table.columns([TextColumn::from_attribute(OrderAttribute::Amount)]))
        .actions([&action]);
    app()
        .scope(async || {
            let input = seed().await?["input"].clone();
            let requester = editor();
            let single = action
                .request_approval(&orders, &requester, 42, input.clone())
                .await?;
            assert_eq!(Value::Object(single.input(&reviewer()).await?), input);
            let both = orders.select_records(&requester, [42, 43]).await?;
            let bulk = action
                .request_bulk_approval(&orders, &requester, &both, input.clone())
                .await?;
            let reason = json!({"reason": input["reason"]});
            assert_eq!(Value::Object(bulk.input(&reviewer()).await?), reason);
            Order::find_or_fail(42).await?.update().amount(1).await?;
            assert_eq!(Value::Object(single.input(&reviewer()).await?), reason);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
}

#[laravel::test]
async fn the_same_slug_and_action_cannot_reuse_a_round_for_another_model_or_binding() {
    let anyone = |_: &User, _: ApprovalContext<'_, Order>| true;
    let action = Action::new("refund").handler(refund).requires_approval(
        review()
            .authorize_direct_run_using(anyone)
            .authorize_view_using(anyone)
            .without_authorize_direct_run_using()
            .without_authorize_view_using(),
    );
    let orders = Resource::new(Order::query)
        .slug("orders")
        .actions([&action]);
    let archived = Action::new("refund")
        .handler(async |_: &User, _: ArchivedOrder, _: Value| Ok::<_, laravel::Error>(()))
        .requires_approval(
            Approval::new()
                .authorize_decision_using(|_: &User, _: ApprovalContext<'_, ArchivedOrder>| true),
        );
    let archive = Resource::new(ArchivedOrder::query)
        .slug("orders")
        .actions([&archived]);
    let recordless = Action::new("refund").handler(adjust).requires_approval(
        Approval::new().authorize_decision_using(|_: &User, _: ApprovalContext<'_>| true),
    );
    let batch = Resource::new(Order::query)
        .slug("orders")
        .actions([&recordless]);
    Box::pin(app().scope(async || {
        let input = seed().await?["input"].clone();
        let requester = editor();
        let round = action
            .request_approval(&orders, &requester, 42, input.clone())
            .await?;
        assert_eq!(
            status(action.run(&orders, &requester, 42, input.clone()).await),
            409
        );
        assert_eq!(status(round.input(&User { id: 3, ..editor() }).await), 403);
        let wrong = archived.find_approval(&archive, &round.id)?;
        assert_eq!(status(wrong.approve(&reviewer()).await), 404);
        let unbound = recordless.find_approval(&batch, &round.id)?;
        assert_eq!(status(unbound.input(&reviewer()).await), 404);
        round.approve(&reviewer()).await?;
        assert_eq!(
            status(
                archived
                    .run_with_approval(&archive, &requester, 42, input, &wrong)
                    .await
            ),
            404
        );
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

async fn seed_other_order() -> laravel::Result<()> {
    let connection = db::connection("other")?;
    connection
        .schema()
        .create("orders", |table| {
            table.id();
            table.big_integer("refunded");
            table.big_integer("amount");
        })
        .await?;
    connection
        .table("orders")
        .insert(values! {id: 42, refunded: 0, amount: 0})
        .await?;
    Ok(())
}

#[laravel::test]
async fn matching_keys_on_another_connection_do_not_authorize_single_or_bulk_runs() {
    let action = Action::new("refund")
        .handler(refund)
        .requires_approval(review());
    let orders = Resource::new(Order::query).actions([&action]);
    let other = Resource::new(|| Order::query().connection("other")).actions([&action]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| {
            config
                .database
                .connections
                .insert("other".to_owned(), ConnectionConfig::new("sqlite::memory:"));
        })
        .create();
    Box::pin(app.scope(async || {
        let input = seed().await?["input"].clone();
        seed_other_order().await?;
        let requester = editor();
        let approval = action
            .request_approval(&other, &requester, 42, input.clone())
            .await?;
        approval.approve(&reviewer()).await?;
        assert_eq!(
            status(
                action
                    .run_with_approval(&orders, &requester, 42, input.clone(), &approval)
                    .await
            ),
            404
        );
        assert_eq!(round(&approval.id).await?.outcome, None);
        let original = other.select_records(&requester, [42]).await?;
        let bulk = action
            .request_bulk_approval(&other, &requester, &original, input.clone())
            .await?;
        let wrong = action.find_approval(&orders, &bulk.id)?;
        assert_eq!(status(wrong.input(&reviewer()).await), 404);
        assert_eq!(status(wrong.approve(&reviewer()).await), 404);
        bulk.approve(&reviewer()).await?;
        let selection = orders.select_records(&requester, [42]).await?;
        let revision = action
            .request_bulk_approval(&orders, &requester, &selection, input.clone())
            .previous(&bulk);
        assert_eq!(status(revision.await), 409);
        assert_eq!(
            status(
                action
                    .run_bulk(&orders, &requester, &selection, input)
                    .approval(&bulk)
                    .await
            ),
            409
        );
        assert_eq!(refunded().await?, 0);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_bulk_approval_binds_the_exact_selection_and_reports_each_record() {
    let action = Action::new("bulkRefund")
        .handler(refund)
        .requires_approval(review());
    let orders = Resource::new(Order::query).actions([&action]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (target, other) = (
            case["target"].as_u64().unwrap(),
            case["otherTarget"].as_u64().unwrap(),
        );
        let requester = editor();
        let both = orders.select_records(&requester, [target, other]).await?;
        let input = || case["input"].clone();
        let approval = action
            .request_bulk_approval(&orders, &requester, &both, input())
            .await?;
        let run = async |selection, input: Value| {
            action
                .run_bulk(&orders, &requester, selection, input)
                .approval(&approval)
                .await
        };
        assert_eq!(status(run(&both, input()).await), 409);
        approval.approve(&reviewer()).await?;
        // Request and decision checks run for each record, so a selection needs at least one.
        let none = orders.select_records(&requester, [999]).await?;
        let empty = action.request_bulk_approval(&orders, &requester, &none, input());
        assert_eq!(status(empty.await), 422);
        let one = orders.select_records(&requester, [target]).await?;
        let replacement = action
            .request_bulk_approval(&orders, &requester, &one, input())
            .previous(&approval);
        assert_eq!(status(replacement.await), 409);
        assert_eq!(status(run(&one, input()).await), 409);
        assert_eq!(status(run(&both, case["revision"].clone()).await), 409);
        assert_eq!(
            status(action.run_bulk(&orders, &requester, &both, input()).await),
            409
        );
        Order::find_or_fail(other).await?.delete().await?;
        let results = run(&both, input()).await?;
        let statuses: Vec<_> = results
            .iter()
            .map(|result| (result.key.as_str(), result.status))
            .collect();
        assert_eq!(
            statuses,
            [
                (target.to_string().as_str(), BulkStatus::Completed),
                (other.to_string().as_str(), BulkStatus::Rejected),
            ]
        );
        assert_eq!(status(run(&both, input()).await), 409);
        let row = round(&approval.id).await?;
        assert_eq!(row.decision.as_deref(), Some("approved"));
        assert_eq!(row.outcome.as_deref(), Some("partialSuccess"));
        assert_eq!(json!(refunded().await?), case["input"]["amount"]);
        let entries = history().await?;
        assert_eq!(entries.len(), 1);
        attributed(&entries[0], &approval.id);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn page_submits_request_revise_and_run_the_approved_round_once() {
    let action = Action::new("refund")
        .schema([TextInput::new("amount").required(true)])
        .handler(refund)
        .requires_approval(review().authorize_direct_run_using(
            |_: &User, context: ApprovalContext<'_, Order>| {
                context.record.is_some_and(|order| order.refunded > 0)
            },
        ));
    let ordinary = Action::new("ordinary")
        .schema([TextInput::new("amount").required(true)])
        .handler(refund);
    let orders = Arc::new(Resource::new(Order::query).actions([&action, &ordinary]));
    let subject =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let refund_button = action.for_subject(&orders).unwrap().subject(subject());
    let ordinary_button = ordinary.for_subject(&orders).unwrap().subject(subject());
    let action = Arc::new(action);
    let approve = approve_on(&action, &orders);
    let other = Table::new()
        .key("other")
        .query(Order::query().connection("other"))
        .columns([TextColumn::new(Order::amount)])
        .record_actions([action.for_subject(&orders).unwrap()]);
    let app = panel_app(&orders, (refund_button, ordinary_button, approve, other));
    Box::pin(app.scope(async || {
        seed().await?;
        seed_other_order().await?;
        let requester = editor();
        let submit = async |component: &str, mount: Value, amount: &str| {
            let request = common::call("form", "submit", json!({}), json!({"amount": amount}));
            let arguments =
                json!({"surface": "modal", "key": "modal", "mount": mount, "request": request});
            let mut body = common::call(component, "applySurface", arguments, json!({}));
            if component.starts_with("other.") {
                body["table"] = json!({"component":"other", "key":"42"});
            }
            app.post("/staff/support")
                .acting_as(&requester)
                .json(body)
                .await
        };
        let body = submit("refund", json!({}), "50").await.assert_ok().json();
        let first = requested(&body, &body["result"]["outcome"]).await?;
        let body = submit("refund", json!({"previousApprovalId": first}), "60")
            .await
            .assert_ok()
            .json();
        let second = requested(&body, &body["result"]["outcome"]).await?;
        assert!(round(&first).await?.superseded_at.is_some());
        // Round IDs are UUIDs, so another value is invalid input, not a missing round.
        for mount in [
            json!({"approvalId": "42"}),
            json!({"previousApprovalId": "42"}),
        ] {
            submit("refund", mount, "60").await.assert_status(422);
        }
        submit("refund", json!({"previousApprovalId": first}), "70")
            .await
            .assert_status(409);
        let outside = action.find_approval(&orders, second.clone())?;
        assert_eq!(status(outside.approve(&reviewer()).await), 404);
        app.post("/staff/support")
            .acting_as(&reviewer())
            .json(common::call(
                "approve",
                "action",
                json!({"id": second}),
                json!({}),
            ))
            .await
            .assert_ok();
        submit("refund", json!({"approvalId": second}), "50")
            .await
            .assert_status(409);
        let other = common::record_action_component("other", "42", "refund");
        submit(&other, json!({"approvalId": second}), "60")
            .await
            .assert_not_found();
        assert_eq!(round(&second).await?.outcome, None);
        submit("refund", json!({"approvalId": second}), "60")
            .await
            .assert_ok();
        submit("refund", json!({"approvalId": second}), "60")
            .await
            .assert_status(409);
        submit("ordinary", json!({"approvalId": second}), "60")
            .await
            .assert_status(409);
        assert_eq!(refunded().await?, 60);
        assert_eq!(round(&second).await?.outcome.as_deref(), Some("success"));
        // A previous round is only for revising requests. It cannot force an authorized run into review.
        submit("refund", json!({"previousApprovalId": second}), "10")
            .await
            .assert_ok();
        assert_eq!(refunded().await?, 70);
        assert_eq!(db::table("filament_approval_rounds").count().await?, 2);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

async fn adjust(_: &User, input: Value) -> laravel::Result<()> {
    let mut order = Order::find_or_fail(42).await?;
    let total = order.refunded + input["amount"].as_i64().unwrap_or(1);
    order.update().refunded(total).await?;
    Ok(())
}

#[laravel::test]
async fn a_retained_panel_action_cannot_replace_the_local_approval_rule() {
    let shared = Approval::new()
        .shared_across_panels(["app", "staff"])
        .authorize_request_using(|_: &User, _: ApprovalContext<'_>| true);
    let origin = Action::new("adjust").handler(adjust).requires_approval(
        shared
            .clone()
            .authorize_decision_using(|_: &User, _: ApprovalContext<'_>| true),
    );
    let local = Action::new("adjust").handler(adjust).requires_approval(
        shared.authorize_decision_using(|_: &User, _: ApprovalContext<'_>| false),
    );
    let panel = Panel::new("app")
        .can_access_panel::<User>(|_: &User| true)
        .actions([&origin]);
    let button = origin.for_user(&panel).unwrap();
    let retained = panel.clone();
    let origin = Arc::new(origin);
    let approve = approver(move |reviewer, id| {
        let (origin, retained) = (Arc::clone(&origin), retained.clone());
        async move {
            origin
                .find_approval(&retained, id)?
                .approve(&reviewer)
                .await
        }
    });
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(move |providers| {
            providers.add(panel.pages([Page::new("support").content([button])]));
            providers.add(
                Panel::new("staff")
                    .can_access_panel::<User>(|_: &User| true)
                    .actions([&local])
                    .pages([Page::new("support").content([approve])]),
            );
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    app.scope(async || {
        seed().await?;
        let result = app
            .post("/app/support")
            .acting_as(&editor())
            .json(common::call("adjust", "action", json!({}), json!({})))
            .await
            .assert_ok()
            .json();
        let id = requested(&result, &result["outcome"]).await?;
        app.post("/staff/support")
            .acting_as(&reviewer())
            .json(common::call(
                "approve",
                "action",
                json!({"id": id}),
                json!({}),
            ))
            .await
            .assert_status(404);
        assert_eq!(round(&id).await?.decision, None);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "direct runs, retries and page submits share one recordless action"
)]
async fn recordless_approvals_guard_direct_runs_retries_and_page_submits() {
    let adjust = Action::new("adjust")
        .retryable(true)
        .handler(adjust)
        .requires_approval(
            Approval::new()
                .authorize_request_using(|user: &User, context: ApprovalContext<'_>| {
                    user.editor && context.record.is_none() && context.key.is_none()
                })
                .authorize_decision_using(|user: &User, _: ApprovalContext<'_>| {
                    user.email.starts_with("manager")
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, ()>| true);
    let orders = Arc::new(Resource::new(Order::query).actions([&adjust]));
    let button = adjust.for_user(&orders).unwrap();
    let plain = Action::new("plain").action(Method::write(|_, _: Value| async { Ok(()) }));
    let adjust = Arc::new(adjust);
    let approve = {
        let (handle, orders) = (Arc::clone(&adjust), Arc::clone(&orders));
        approver(move |reviewer, id| {
            let (handle, orders) = (Arc::clone(&handle), Arc::clone(&orders));
            async move { handle.find_approval(&orders, id)?.approve(&reviewer).await }
        })
    };
    let app = panel_app(&orders, [button, plain, approve]);
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (requester, reviewer) = (editor(), reviewer());
        let input = || case["input"].clone();
        assert_eq!(status(adjust.run(&orders, &requester, input()).await), 409);
        assert_eq!(
            status(adjust.attempt(&orders, &requester, input(), "plain").await),
            409
        );
        let approval = adjust
            .request_approval(&orders, &requester, input())
            .await?;
        let attempt = async |data: Value, request_id: &str| {
            Box::pin(adjust.attempt_with_approval(&orders, &requester, data, request_id, &approval))
                .await
        };
        assert_eq!(status(attempt(input(), "early").await), 409);
        assert_eq!(db::table("filament_action_receipts").count().await?, 0);
        assert_eq!(status(approval.approve(&requester).await), 403);
        approval.approve(&reviewer).await?;
        assert_eq!(
            status(attempt(case["revision"].clone(), "changed").await),
            409
        );
        for _ in 0..2 {
            assert_eq!(attempt(input(), "approved").await?.outcome, "success");
        }
        assert_eq!(status(attempt(input(), "again").await), 409);
        assert_eq!(db::table("filament_action_receipts").count().await?, 1);
        assert_eq!(
            round(&approval.id).await?.outcome.as_deref(),
            Some("success")
        );

        let second = adjust
            .request_approval(&orders, &requester, input())
            .previous(&approval)
            .await;
        assert_eq!(status(second), 409);
        let second = adjust
            .request_approval(&orders, &requester, input())
            .await?;
        second.approve(&reviewer).await?;
        let run = async |data: Value| {
            Box::pin(adjust.run_with_approval(&orders, &requester, data, &second)).await
        };
        assert_eq!(status(run(case["revision"].clone()).await), 409);
        run(input()).await?;
        assert_eq!(status(run(input()).await), 409);
        assert_eq!(refunded().await?, 100);

        let call = async |user: &User, component: &str, arguments: Value| {
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call(component, "action", arguments, json!({})))
                .await
        };
        let body = call(&requester, "adjust", json!({}))
            .await
            .assert_ok()
            .json();
        let id = requested(&body, &body["outcome"]).await?;
        assert_eq!(refunded().await?, 100);
        let arguments = |request_id: &str| json!({"approvalId": id, "requestId": request_id});
        call(&requester, "adjust", arguments("early"))
            .await
            .assert_status(409);
        call(&reviewer, "approve", json!({"id": id}))
            .await
            .assert_ok();
        for _ in 0..2 {
            call(&requester, "adjust", arguments("page"))
                .await
                .assert_ok();
        }
        call(&requester, "adjust", arguments("again"))
            .await
            .assert_status(409);
        // A pending or used round refuses the attempt before it stores a receipt.
        let receipt = db::table("filament_action_receipts").filter(col("outcome").ne("success"));
        assert_eq!(receipt.count().await?, 0);
        call(&requester, "plain", json!({"approvalId": id}))
            .await
            .assert_status(409);
        call(&requester, "plain", json!({})).await.assert_ok();
        assert_eq!(refunded().await?, 101);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn delete_actions_need_the_approved_round_for_the_same_record_on_every_path() {
    let delete = DeleteAction::new().requires_approval(review());
    let orders = Arc::new(Resource::new(Order::query).actions([&delete]));
    let button = delete
        .for_subject(&orders)
        .unwrap()
        .subject(Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(43).await }));
    let delete = Arc::new(delete);
    let approve = {
        let (handle, orders) = (Arc::clone(&delete), Arc::clone(&orders));
        approver(move |reviewer, id| {
            let (handle, orders) = (Arc::clone(&handle), Arc::clone(&orders));
            async move { handle.find_approval(&orders, id)?.approve(&reviewer).await }
        })
    };
    let app = panel_app(&orders, [button, approve]);
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (target, other) = (
            case["target"].as_u64().unwrap(),
            case["otherTarget"].as_u64().unwrap(),
        );
        let (requester, reviewer) = (editor(), reviewer());
        let approval = delete.request_approval(&orders, &requester, target).await?;
        approval.approve(&reviewer).await?;
        assert_eq!(status(delete.run(&orders, &requester, target).await), 409);
        let run = async |key: u64| {
            Box::pin(delete.run_with_approval(&orders, &requester, key, &approval)).await
        };
        assert_eq!(status(run(other).await), 409);
        run(target).await?;
        assert_eq!(status(run(target).await), 409);
        let remaining: Vec<u64> = Order::query()
            .get()
            .await?
            .iter()
            .map(|order| order.id)
            .collect();
        assert_eq!(remaining, [other]);

        let call = async |user: &User, component: &str, arguments: Value| {
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call(component, "action", arguments, json!({})))
                .await
        };
        let body = call(&requester, "delete", json!({}))
            .await
            .assert_ok()
            .json();
        let id = requested(&body, &body["outcome"]).await?;
        assert!(Order::find(other).await?.is_some());
        let arguments = json!({"approvalId": id});
        call(&requester, "delete", arguments.clone())
            .await
            .assert_status(409);
        call(&reviewer, "approve", json!({"id": id}))
            .await
            .assert_ok();
        call(&requester, "delete", arguments).await.assert_ok();
        assert!(Order::find(other).await?.is_none());
        assert_eq!(round(&id).await?.outcome.as_deref(), Some("success"));
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_delete_refused_by_the_database_keeps_the_approved_decision_on_the_timeline() {
    let delete = DeleteAction::new().requires_approval(review());
    let orders = Arc::new(Resource::new(Order::query).actions([&delete]));
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = delete.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    let app = panel_app(&orders, (button, timeline));
    Box::pin(app.scope(async || {
        seed().await?;
        db::default_connection()?
            .schema()
            .create("payments", |table| {
                table.foreign_id("order_id").references("orders");
            })
            .await?;
        db::table("payments")
            .insert(values! { order_id: 42 })
            .await?;
        let requester = editor();
        let page = app
            .get("/staff/support")
            .acting_as(&requester)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json();
        assert_eq!(
            page["props"]["page"]["schema"][0]["surfaces"]["modal"]["props"]["submitActionLabel"],
            "Request approval"
        );
        let body = app
            .post("/staff/support")
            .acting_as(&requester)
            .json(common::call("delete", "action", json!({}), json!({})))
            .await
            .assert_ok()
            .json();
        let id = requested(&body, &body["outcome"]).await?;
        let call = async |user: &User, method: &str, arguments: Value| {
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call("timeline", method, arguments, json!({})))
                .await
        };
        let approve = json!({"id": id, "decision": "approve"});
        call(&reviewer(), "approvals:decide", approve)
            .await
            .assert_ok();
        let timeline = call(&requester, "getTimeline", json!({}))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            timeline["result"]["sources"][0]["entries"][0]["data"]["confirmation"],
            json!({
                "heading": "Delete order",
                "description": "Are you sure you would like to do this?",
                "submitActionLabel": "Delete",
                "cancelActionLabel": "Cancel",
                "color": "danger",
            })
        );
        let body = call(&requester, "approvals:run", json!({"id": id}))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            body["notifications"][0]["title"],
            "The record could not be deleted."
        );
        assert_eq!(body["notifications"][0]["status"], "danger");
        assert!(Order::find(42).await?.is_some());
        let row = round(&id).await?;
        assert_eq!(row.decision.as_deref(), Some("approved"));
        assert_eq!(row.outcome.as_deref(), Some("failure"));
        call(&requester, "approvals:run", json!({"id": id}))
            .await
            .assert_status(409);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn an_unexpected_database_error_in_an_approved_delete_fails_the_request_in_debug_mode() {
    let delete = DeleteAction::new().requires_approval(review());
    let orders = Arc::new(Resource::new(Order::query).actions([&delete]));
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = delete.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    let app = panel_app(&orders, (button, timeline));
    Box::pin(app.scope(async || {
        seed().await?;
        // The overflow is an engine error, not a data or constraint refusal.
        db::query!(
            "create trigger broken_delete before delete on orders begin select abs(-9223372036854775807 - 1); end"
        )
        .statement()
        .await?;
        let requester = editor();
        let body = app
            .post("/staff/support")
            .acting_as(&requester)
            .json(common::call("delete", "action", json!({}), json!({})))
            .await
            .assert_ok()
            .json();
        let id = requested(&body, &body["outcome"]).await?;
        let call = async |user: &User, method: &str, arguments: Value| {
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call("timeline", method, arguments, json!({})))
                .await
        };
        call(&reviewer(), "approvals:decide", json!({"id": id, "decision": "approve"}))
            .await
            .assert_ok();
        call(&requester, "approvals:run", json!({"id": id}))
            .await
            .assert_status(500)
            .assert_reported::<DatabaseError>();
        assert!(Order::find(42).await?.is_some());
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn an_error_after_an_approved_deletion_commits_leaves_the_outcome_unknown() {
    async fn after(_: &User, _: Order) -> laravel::Result<()> {
        db::after_commit(|| async { Err(ActionFailed.into()) }).await
    }
    let delete = DeleteAction::new().after(after).requires_approval(review());
    let orders = Resource::new(Order::query).actions([&delete]);
    let app = app();
    Box::pin(app.scope(async || {
        seed().await?;
        let requester = editor();
        let approval = delete.request_approval(&orders, &requester, 42).await?;
        approval.approve(&reviewer()).await?;
        let error = Box::pin(delete.run_with_approval(&orders, &requester, 42, &approval))
            .await
            .unwrap_err();
        assert!(error.is::<db::AfterCommitError>());
        assert!(Order::find(42).await?.is_none());
        let row = round(&approval.id).await?;
        assert_eq!(row.decision.as_deref(), Some("approved"));
        assert_eq!(row.outcome.as_deref(), Some("unknown"));
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

type Rerun = Box<
    dyn Fn(User) -> std::pin::Pin<Box<dyn Future<Output = laravel::Result<()>> + Send>>
        + Send
        + Sync,
>;

// Runs the same action for another order from inside an approved refund.
static RERUN: std::sync::OnceLock<Rerun> = std::sync::OnceLock::new();

async fn refund_and_rerun(user: &User, order: Order, input: Value) -> laravel::Result<()> {
    refund(user, order, input).await?;
    let rerun = RERUN.get().or_abort(500)?;
    rerun(user.clone()).await
}

#[laravel::test]
async fn one_approval_lets_only_its_own_handler_start() {
    let action = Arc::new(
        Action::new("refund")
            .handler(refund_and_rerun)
            .requires_approval(review()),
    );
    let orders = Arc::new(Resource::new(Order::query).actions([&*action]));
    let (inner, inner_orders) = (Arc::clone(&action), Arc::clone(&orders));
    let _ = RERUN.set(Box::new(move |user| {
        let (action, orders) = (Arc::clone(&inner), Arc::clone(&inner_orders));
        Box::pin(async move {
            let run = action.run(&orders, &user, 43, json!({"amount": 7}));
            Box::pin(run).await.map(drop)
        })
    }));
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let (target, other) = (
            case["target"].as_u64().unwrap(),
            case["otherTarget"].as_u64().unwrap(),
        );
        let (requester, input) = (editor(), case["input"].clone());
        let approval = action
            .request_approval(&orders, &requester, target, input.clone())
            .await?;
        approval.approve(&reviewer()).await?;
        let run = action.run_with_approval(&orders, &requester, target, input, &approval);
        assert_eq!(status(Box::pin(run).await), 409);
        assert_eq!(Order::find_or_fail(other).await?.refunded, 0);
        assert_eq!(refunded().await?, 0);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

static DELETABLE: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);

#[laravel::test]
async fn a_policy_refusal_before_the_delete_starts_keeps_the_approval() {
    use std::sync::atomic::Ordering;

    let delete = DeleteAction::new().requires_approval(review());
    let orders = Resource::new(Order::query)
        .authorize_delete_using(|_: &User, _: &Order| DELETABLE.load(Ordering::SeqCst))
        .actions([&delete]);
    let app = app();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let target = case["target"].as_u64().unwrap();
        let requester = editor();
        let approval = delete.request_approval(&orders, &requester, target).await?;
        approval.approve(&reviewer()).await?;
        let run = async || {
            Box::pin(delete.run_with_approval(&orders, &requester, target, &approval)).await
        };
        assert_eq!(status(run().await), 403);
        assert_eq!(round(&approval.id).await?.outcome, None);
        assert!(Order::find(target).await?.is_some());
        DELETABLE.store(true, Ordering::SeqCst);
        run().await?;
        assert!(Order::find(target).await?.is_none());
        assert_eq!(
            round(&approval.id).await?.outcome.as_deref(),
            Some("success")
        );
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_rate_limited_approved_submit_keeps_the_approval() {
    let action = Action::new("refund")
        .schema([TextInput::new("amount").required(true)])
        .rate_limit("refunds", laravel::rate_limit::Limit::per_minute(1))
        .handler(refund)
        .requires_approval(review());
    let orders = Arc::new(Resource::new(Order::query).actions([&action]));
    let subject =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = action.for_subject(&orders).unwrap().subject(subject());
    let action = Arc::new(action);
    let app = panel_app(&orders, [button, approve_on(&action, &orders)]);
    Box::pin(app.scope(async || {
        seed().await?;
        let requester = editor();
        let submit = async |mount: Value, amount: &str| {
            let request = common::call("form", "submit", json!({}), json!({"amount": amount}));
            let arguments =
                json!({"surface": "modal", "key": "modal", "mount": mount, "request": request});
            app.post("/staff/support")
                .acting_as(&requester)
                .json(common::call("refund", "applySurface", arguments, json!({})))
                .await
        };
        let approved = async |amount: &str| {
            let body = submit(json!({}), amount).await.assert_ok().json();
            let id = requested(&body, &body["result"]["outcome"]).await?;
            app.post("/staff/support")
                .acting_as(&reviewer())
                .json(common::call(
                    "approve",
                    "action",
                    json!({"id": id}),
                    json!({}),
                ))
                .await
                .assert_ok();
            Ok::<_, laravel::Error>(id)
        };
        let first = approved("50").await?;
        submit(json!({"approvalId": first}), "50").await.assert_ok();
        let second = approved("60").await?;
        // The limit refuses before the round is reserved, so the approval stays usable.
        submit(json!({"approvalId": second}), "60")
            .await
            .assert_status(429);
        assert_eq!(round(&second).await?.outcome, None);
        assert_eq!(refunded().await?, 50);
        laravel::rate_limit::clear("refunds").await?;
        submit(json!({"approvalId": second}), "60")
            .await
            .assert_ok();
        assert_eq!(refunded().await?, 110);
        assert_eq!(round(&second).await?.outcome.as_deref(), Some("success"));
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the pages need more visible and hidden rounds than one page holds"
)]
async fn timeline_pages_and_cursors_skip_rounds_the_viewer_cannot_see() {
    let action = Action::new("refund")
        .schema([TextInput::new("amount").required(true)])
        .handler(declined_refund)
        .requires_approval(review());
    let orders = Arc::new(Resource::new(Order::query).actions([&action]));
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = action.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    let panel = Panel::new("staff")
        .resources([Arc::clone(&orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("support").content((button, timeline))]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        seed().await?;
        let viewer = editor();
        let colleague = User {
            id: 4,
            email: "colleague@example.com".to_owned(),
            ..editor()
        };
        let request = async |user: &User| {
            let submit = common::call("form", "submit", json!({}), json!({"amount": "5"}));
            let arguments =
                json!({"surface": "modal", "key": "modal", "mount": {}, "request": submit});
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call("refund", "applySurface", arguments, json!({})))
                .await
                .assert_ok();
        };
        // The viewer's rounds are older than a page of a colleague's rounds they can't see.
        for _ in 0..21 {
            request(&viewer).await;
        }
        for _ in 0..25 {
            request(&colleague).await;
        }
        let call = async |user: &User, method: &str, arguments: Value| {
            app.post("/staff/support")
                .acting_as(user)
                .json(common::call("timeline", method, arguments, json!({})))
                .await
        };
        let page = async |cursor: Option<&str>| {
            let arguments = match cursor {
                Some(cursor) => json!({"cursors": {"approvals": cursor}}),
                None => json!({}),
            };
            let body = call(&viewer, "getTimeline", arguments)
                .await
                .assert_ok()
                .json();
            body["result"]["sources"][0].clone()
        };
        let mut viewers: Vec<String> = db::table("filament_approval_rounds")
            .filter(col("requester").like("%,1]"))
            .order_by(col("requested_at").desc())
            .order_by(col("id").desc())
            .pluck::<String>("id")
            .await?;
        assert_eq!(viewers.len(), 21);
        // Across the page boundary, one microsecond overrides the opposite ID order.
        viewers[19..].sort();
        for (id, micros) in viewers[19..].iter().zip([2, 1]) {
            let requested_at = jiff::Timestamp::from_microsecond(micros)?;
            db::table("filament_approval_rounds")
                .filter(col("id").eq(id))
                .update(values! { requested_at: requested_at })
                .await?;
        }
        let ids = |source: &Value| -> Vec<String> {
            source["entries"]
                .as_array()
                .unwrap()
                .iter()
                .map(|entry| entry["id"].as_str().unwrap().to_owned())
                .collect()
        };
        let first = page(None).await;
        assert_eq!(ids(&first), viewers[..20]);
        let cursor = first["nextCursor"].as_str().unwrap().to_owned();
        assert!(cursor.contains(&viewers[19]));
        let second = page(Some(&cursor)).await;
        assert_eq!(ids(&second), viewers[20..]);
        assert_eq!(second["nextCursor"], Value::Null);

        // A failed run shows the failure's own message and keeps the approved decision.
        let id = &viewers[0];
        let approve = json!({"id": id, "decision": "approve"});
        call(&reviewer(), "approvals:decide", approve)
            .await
            .assert_ok();
        let body = call(&viewer, "approvals:run", json!({"id": id}))
            .await
            .assert_ok()
            .json();
        assert_eq!(body["notifications"][0]["title"], "The action failed.");
        assert_eq!(body["notifications"][0]["status"], "danger");
        let row = round(id).await?;
        assert_eq!(row.decision.as_deref(), Some("approved"));
        assert_eq!(row.outcome.as_deref(), Some("failure"));
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[test]
#[should_panic(
    expected = "An action's approval uses the action's name, so remove the name from `Approval::named()`."
)]
fn an_action_approval_cannot_have_its_own_name() {
    let _ = Action::new("refund")
        .handler(refund)
        .requires_approval(Approval::named("budget"));
}

#[laravel::test]
async fn requests_stay_hidden_for_a_page_subject_outside_the_resource_query() {
    let action = Action::new("refund")
        .schema([TextInput::new("amount")])
        .handler(refund)
        .requires_approval(review());
    let orders = Arc::new(
        Resource::new(Order::query)
            .modify_query_using(|_: &User, query| query.filter(Order::refunded.lt(100)))
            .actions([&action]),
    );
    // The page loads its subject itself, outside the resource's query.
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    let button = action.for_subject(&orders).unwrap().subject(order());
    let timeline = Timeline::new()
        .subject(order())
        .sources([Approvals::for_record(&orders)]);
    let panel = Panel::new("staff")
        .resources([Arc::clone(&orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("support").content((button, timeline))]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        seed().await?;
        let submit = common::call("form", "submit", json!({}), json!({"amount": "50"}));
        let arguments = json!({"surface": "modal", "key": "modal", "mount": {}, "request": submit});
        app.post("/staff/support")
            .acting_as(&editor())
            .json(common::call("refund", "applySurface", arguments, json!({})))
            .await
            .assert_ok();
        let sources = async || {
            let body = app
                .post("/staff/support")
                .acting_as(&reviewer())
                .json(common::call(
                    "timeline",
                    "getTimeline",
                    json!({}),
                    json!({}),
                ))
                .await
                .assert_ok()
                .json();
            body["result"]["sources"].clone()
        };
        assert_eq!(
            sources().await[0]["entries"].as_array().map(Vec::len),
            Some(1)
        );
        db::table("orders")
            .filter(col("id").eq(42))
            .update(values! {refunded: 500})
            .await?;
        assert_eq!(sources().await, json!([]));
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one inbox follows the requester, reviewer and viewer through a decision"
)]
async fn the_inbox_lists_pending_requests_and_decides_them_with_the_same_checks() {
    let refund =
        Arc::new(
            Action::new("refund")
                .label("Refund")
                .schema([TextInput::new("amount")
                    .label("Refund amount")
                    .required(true)])
                .handler(refund)
                .requires_approval(review().reviewable_inputs(["amount"]).authorize_view_using(
                    |user: &User, _: ApprovalContext<'_, Order>| user.id == 3,
                )),
        );
    let export = Action::new("export")
        .label("Export orders")
        .schema([TextInput::new("format")])
        .handler(adjust)
        .requires_approval(
            Approval::new()
                .reviewable_inputs(["format"])
                .authorize_request_using(|user: &User, _: ApprovalContext<'_>| user.editor)
                .authorize_decision_using(|user: &User, _: ApprovalContext<'_>| {
                    user.email.starts_with("manager")
                })
                .authorize_view_using(|user: &User, _: ApprovalContext<'_>| user.id == 3),
        );
    let orders = Arc::new(
        Resource::new(Order::query)
            .record_title_attribute("id")
            .actions([&*refund, &export])
            .pages([("view", Page::route("/{record}"))]),
    );
    let order =
        || Subject::of::<Order>().resolve_using(|_| async { Order::find_or_fail(42).await });
    // Requests on selected records come from a table in the panel, so request one in a panel request.
    let owner = Arc::clone(&orders);
    let bulk = Arc::clone(&refund);
    let request_selection =
        Action::new("requestSelection").action(Method::write(move |context: Context, _: Value| {
            let (orders, refund) = (Arc::clone(&owner), Arc::clone(&bulk));
            async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                let selection = orders.select_records(&user, [42, 43]).await?;
                let requested = refund
                    .request_bulk_approval(&orders, &user, &selection, json!({"amount": "5"}))
                    .await?;
                Ok(requested.id)
            }
        }));
    let buttons = (
        refund.for_subject(&orders).unwrap().subject(order()),
        export.for_user(&orders).unwrap(),
        request_selection,
    );
    let panel = Panel::new("staff")
        .resources([Arc::clone(&orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([
            Page::new("support").content(buttons),
            Page::new("inbox").content([Inbox::new().sources([Approvals::inbox(&orders)])]),
        ]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        let case = seed().await?;
        let inbox = &case["inbox"];
        let (requester, reviewer) = (editor(), reviewer());
        let stranger = User {
            id: 3,
            email: "guest@example.com".to_owned(),
            ..reviewer.clone()
        };
        for (action, state) in [
            ("refund", json!({"amount": "50"})),
            ("export", json!({"format": "csv"})),
        ] {
            app.post("/staff/support")
                .acting_as(&requester)
                .json(common::submit_modal(action, state))
                .await
                .assert_ok();
        }
        let id = db::table("filament_approval_rounds")
            .filter(col("snapshot").like("%\"50\"%"))
            .value::<String>("id")
            .await?
            .or_abort(404)?;
        let items = async |user: &User| {
            let page = app
                .get("/staff/inbox")
                .acting_as(user)
                .header("X-Inertia", "true")
                .await
                .assert_ok()
                .json();
            page["props"]["page"]["schema"][0]["schema"]
                .as_array()
                .cloned()
                .unwrap_or_default()
        };
        let titles = |items: &[Value]| -> Value {
            items
                .iter()
                .map(|item| item["props"]["title"].clone())
                .collect()
        };
        let decide = async |user: &User, decision: &str, explanation: Value| {
            let component = format!("inbox.approval-{id}.{decision}");
            let state = json!({"explanation": explanation});
            app.post("/staff/inbox")
                .acting_as(user)
                .json(common::submit_modal(&component, state))
                .await
        };

        // Requesters wait for someone else, so their own requests aren't work for them.
        assert_eq!(items(&requester).await, Vec::<Value>::new());

        let listed = items(&reviewer).await;
        assert_eq!(titles(&listed), inbox["titles"]);
        assert_eq!(listed[1]["key"], format!("inbox.approval-{id}"));
        assert_eq!(listed[1]["props"]["assignee"], inbox["assignee"]);
        assert_eq!(
            json!(common::inbox_actions(&listed[1])),
            inbox["reviewerActions"]
        );
        assert_eq!(listed[1]["schema"][3]["props"]["url"], "/staff/orders/42");
        let redirect = listed[1]["schema"][2]["props"]["successRedirectUrl"]
            .as_str()
            .unwrap();
        assert_eq!(url::Url::parse(redirect)?.path(), "/staff/inbox");
        let mut recordless = inbox["reviewerActions"].clone();
        recordless
            .as_array_mut()
            .unwrap()
            .retain(|action| action != "open");
        assert_eq!(json!(common::inbox_actions(&listed[0])), recordless);
        assert_eq!(
            listed[1]["schema"][0]["surfaces"]["modal"]["props"]["description"],
            format!(
                "Refund · Requested by {}",
                case["names"]["requester"].as_str().unwrap()
            )
        );
        let modal = app
            .post("/staff/inbox")
            .acting_as(&reviewer)
            .json(common::call(
                &format!("inbox.approval-{id}.approve"),
                "prepareSurface",
                json!({"surface": "modal", "mount": {}}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let fields = &modal["result"]["schema"][0]["schema"];
        assert_eq!(fields[0]["props"]["label"], "Order");
        assert_eq!(fields[1]["props"]["label"], "Refund amount");
        assert_eq!(fields[1]["props"]["state"], "50");
        assert_eq!(fields[2]["props"]["label"], "Explanation (optional)");

        let listed = items(&stranger).await;
        assert_eq!(listed.len(), 2);
        assert_eq!(listed[1]["props"]["assignee"]["mine"], false);
        assert_eq!(
            json!(common::inbox_actions(&listed[1])),
            inbox["viewerActions"]
        );
        decide(&stranger, "approve", Value::Null)
            .await
            .assert_status(404);

        // Losing permission between loading the inbox and deciding refuses the decision.
        let former = User {
            email: "former@example.com".to_owned(),
            ..reviewer.clone()
        };
        decide(&former, "approve", Value::Null)
            .await
            .assert_status(404);
        let overlong = decide(&reviewer, "requestChanges", json!("a".repeat(2001))).await;
        assert!(
            overlong.assert_ok().json()["result"]["errors"]
                .get("explanation")
                .is_some()
        );
        assert_eq!(round(&id).await?.decision, None);
        decide(
            &reviewer,
            "requestChanges",
            inbox["explanation"]["submitted"].clone(),
        )
        .await
        .assert_ok();
        let decided = round(&id).await?;
        assert_eq!(decided.decision.as_deref(), Some("changesRequested"));
        assert_eq!(json!(decided.explanation), inbox["explanation"]["stored"]);
        let decided_by = db::table("filament_approval_rounds")
            .filter(col("id").eq(&id))
            .value::<String>("reviewer")
            .await?;
        assert_eq!(decided_by.as_deref(), Some(r#"["users",2]"#));
        assert_eq!(titles(&items(&reviewer).await), json!([inbox["titles"][0]]));
        decide(&reviewer, "approve", Value::Null)
            .await
            .assert_status(404);

        // A request on selected records lists them, so the reviewer knows what they're deciding.
        let selection_id = app
            .post("/staff/support")
            .acting_as(&requester)
            .json(common::call(
                "requestSelection",
                "action",
                json!({}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json()["result"]
            .as_str()
            .unwrap()
            .to_owned();
        let listed = items(&reviewer).await;
        let item = listed
            .iter()
            .find(|item| item["key"] == format!("inbox.approval-{selection_id}"))
            .unwrap();
        assert_eq!(item["props"]["title"], inbox["selection"]["title"]);
        let modal = app
            .post("/staff/inbox")
            .acting_as(&reviewer)
            .json(common::call(
                &format!("inbox.approval-{selection_id}.reject"),
                "prepareSurface",
                json!({"surface": "modal", "mount": {}}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let records = &modal["result"]["schema"][0]["schema"][0]["props"];
        assert_eq!(records["label"], inbox["selection"]["label"]);
        let texts: Value = records["items"]
            .as_array()
            .unwrap()
            .iter()
            .map(|item| item["text"].clone())
            .collect();
        assert_eq!(texts, inbox["selection"]["records"]);
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test follows one request through both nested resources"
)]
async fn the_inbox_lists_a_nested_resources_requests_only_under_their_parent_record() {
    async fn refund(_: &User, mut order: ShopOrder, input: Value) -> laravel::Result<()> {
        let amount: i64 = input["amount"].as_str().or_abort(422)?.parse()?;
        let total = order.refunded + amount;
        order.update().refunded(total).await?;
        Ok(())
    }
    let refund = Action::new("refund")
        .label("Refund")
        .schema([TextInput::new("amount")])
        .handler(refund)
        .requires_approval(
            Approval::new()
                .authorize_request_using(|user: &User, _: ApprovalContext<'_, ShopOrder>| {
                    user.editor
                })
                .authorize_decision_using(|user: &User, _: ApprovalContext<'_, ShopOrder>| {
                    user.email.starts_with("manager")
                }),
        );
    let shops = Resource::<_, User>::new(Shop::query);
    let orders = Resource::new(ShopOrder::query)
        .slug("orders")
        .record_title_attribute("id")
        .parent_resource(shops.as_parent().relationship(Shop::orders))
        .actions([&refund])
        .pages([("view", Page::route("/{record}"))]);
    let orders = Arc::new(orders);
    let order =
        Subject::of::<ShopOrder>().resolve_using(|_| async { ShopOrder::find_or_fail(42).await });
    // The shop's page names the parent, so the request runs under shop 1.
    let button = refund.for_subject(&orders).unwrap().subject(order);
    let inbox = || Inbox::new().sources([Approvals::inbox(&orders)]);
    let shops = shops.pages([(
        "view",
        Page::route("/{record}")
            .header_actions([button])
            .content([inbox()]),
    )]);
    let panel = Panel::new("staff")
        .resources([shops])
        .resources([Arc::clone(&orders)])
        .can_access_panel::<User>(|_: &User| true)
        .pages([Page::new("inbox").content([inbox()])]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    Box::pin(app.scope(async || {
        seed().await?;
        let connection = db::default_connection()?;
        connection
            .schema()
            .create("shops", |table| {
                table.id();
            })
            .await?;
        connection
            .schema()
            .alter("orders", |table| {
                table.big_integer("shop_id").default(1);
            })
            .await?;
        for id in [1, 2] {
            db::table("shops").insert(values! {id: id}).await?;
        }
        app.post("/staff/shops/1")
            .acting_as(&editor())
            .json(common::submit_modal(
                "headerActions.refund",
                json!({"amount": "50"}),
            ))
            .await
            .assert_ok();
        let items = async |path: &str| {
            let page = app
                .get(path)
                .acting_as(&reviewer())
                .header("X-Inertia", "true")
                .await
                .assert_ok()
                .json();
            page["props"]["page"]["schema"][0]["schema"]
                .as_array()
                .cloned()
                .unwrap_or_default()
        };

        let listed = items("/staff/shops/1").await;
        let titles: Vec<&Value> = listed.iter().map(|item| &item["props"]["title"]).collect();
        assert_eq!(titles, [&json!("Review Refund on 42")]);
        let open = listed[0]["schema"].as_array().unwrap().last().unwrap();
        assert_eq!(open["props"]["url"], "/staff/shops/1/orders/42");
        assert_eq!(items("/staff/shops/2").await, Vec::<Value>::new());
        assert_eq!(items("/staff/inbox").await, Vec::<Value>::new());
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}
