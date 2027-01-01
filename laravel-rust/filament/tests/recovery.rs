//! Recovering retained values through a signed-in user's registered resource action.
#![cfg(feature = "database")]

use crate::common;

use std::sync::Arc;

use filament::actions::{Action, Approval, ApprovalContext, Approvals};
use filament::forms::TextInput;
use filament::history::{Tracking, report_change};
use filament::resources::Resource;
use filament::schemas::{Timeline, TimelineSource};
use filament::tables::TextColumn;
use filament::{Attribute, Attributes, Context, History, Page, Panel, Subject};
use laravel::Enum;
use laravel::auth::{self, Access, RememberToken};
use laravel::db::{self, col, values};
use laravel::hash::PasswordHash;
use laravel::model::model;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::Value;

db::migrations!(fn customers = "tests/fixtures/recovery");
db::migrations!(fn history = "tests/fixtures/history");

#[model]
struct Customer {
    id: u64,
    #[column("street")]
    address: String,
    phone: Option<String>,
    code: String,
    created_at: Timestamp,
    updated_at: Timestamp,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum CustomerAttribute {
    Address,
    Phone,
}

impl Attributes for CustomerAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Address => {
                Attribute::new(Customer::address).authorize_view(|context: Context| async move {
                    Ok(Access::from(
                        context.request().user::<User>().await?.unwrap().role != "hidden address",
                    ))
                })
            }
            Self::Phone => Attribute::new(Customer::phone)
                .authorize_view(|context: Context| async move {
                    Ok(Access::from(
                        context.request().user::<User>().await?.unwrap().role != "hidden phone",
                    ))
                })
                .authorize_update(|context: Context| async move {
                    let user = context.request().user::<User>().await?.unwrap();
                    Ok(Access::from(
                        user.role != "read only"
                            && (user.role != "restricted"
                                || context.get("street") != "8 River Lane"),
                    ))
                }),
        }
    }
}

#[model]
#[derive(Default, auth::Authenticatable)]
struct User {
    id: u64,
    role: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

#[derive(Deserialize, Serialize)]
struct Update {
    street: String,
    phone: Option<String>,
}

async fn update(user: &User, mut customer: Customer, input: Update) -> laravel::Result<()> {
    assert!(db::in_transaction()?);
    match user.role.as_str() {
        "denied" => return Err(laravel::abort(403)),
        "no-op" => return Ok(()),
        "rewrites phone" => {
            customer
                .update()
                .address(input.street)
                .phone(Some("changed".to_owned()))
                .await?;
        }
        "quiet" => customer.update().address(input.street).quietly().await?,
        "rolled back report" => {
            let result = db::transaction(async |_| {
                customer.update().address(input.street.clone()).await?;
                Err::<(), _>(laravel::abort(409))
            })
            .await;
            assert_eq!(result.unwrap_err().status(), 409);
            customer.update().address(input.street).quietly().await?;
        }
        "quiet extra" => {
            customer.update().address(input.street).await?;
            customer.update().code("unreviewed").quietly().await?;
        }
        "other customer" => {
            customer.update().address(input.street).await?;
            let mut other = Customer::query().lock_for_update().find_or_fail(2).await?;
            let error = other.update().address("excluded").await.unwrap_err();
            assert_eq!(error.status(), 422);
        }
        "wrong report" => {
            customer.update().address(input.street).quietly().await?;
            report_change(
                &customer,
                json!({"address":"incorrect"}),
                json!({"address":customer.address}),
            )
            .await?;
        }
        _ => {
            customer
                .update()
                .address(input.street)
                .phone(input.phone)
                .await?;
        }
    }
    Ok(())
}

struct Test {
    app: Application,
    case: Value,
    target: Value,
}

fn approval(reviewer_applies: bool) -> Approval<User, Customer> {
    Approval::new()
        .applied_by_reviewer(reviewer_applies)
        .authorize_request_using(move |user: &User, request: ApprovalContext<'_, Customer>| {
            user.id == 17 && request.data.contains_key("phone") != reviewer_applies
        })
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Customer>| user.id == 18)
}

impl Test {
    async fn new() -> laravel::Result<Self> {
        Self::setup(None).await
    }

    async fn setup(approval: Option<Approval<User, Customer>>) -> laravel::Result<Self> {
        let gated = approval.is_some();
        let update = Action::new("update")
            .authorize(|context: Context| async move {
                Ok(context.request().user::<User>().await?.unwrap().role != "hidden action")
            })
            .schema([
                TextInput::new(Customer::address)
                    .label("Address")
                    .max_length(|context: Context| async move {
                        Ok(
                            if context.request().user::<User>().await?.unwrap().role == "short" {
                                4
                            } else {
                                100
                            },
                        )
                    }),
                TextInput::new("phone").disabled(|context: Context| async move {
                    Ok(context.request().user::<User>().await?.unwrap().role == "disabled phone")
                }),
            ])
            .handler(update);
        let update = match approval {
            Some(approval) => update.requires_approval(approval),
            None => update,
        };
        let resource = Arc::new(
            Resource::new(Customer::query)
                .authorize_record_using(|user: &User, _: &Customer| user.role != "hidden record")
                .table(|table| {
                    table.columns([
                        TextColumn::from_attribute(CustomerAttribute::Address),
                        TextColumn::from_attribute(CustomerAttribute::Phone),
                        TextColumn::new(Customer::code),
                    ])
                })
                .actions([&update]),
        );
        let source = History::record::<Customer, User>("customers")
            .recovery_action(&update)
            .authorize_using(|user: &User, _: &Customer| user.role != "hidden history");
        let sources: [Box<dyn TimelineSource>; 2] =
            [source.into(), Approvals::for_record(&resource).into()];
        let timeline = Timeline::new().sources(sources).subject(
            Subject::of::<Customer>().resolve_using(|_| async { Customer::find_or_fail(1).await }),
        );
        let panel = Panel::new("admin")
            .resources([resource])
            .pages([Page::new("settings").content([timeline])]);
        let app = common::configure([panel])
            .with_providers(move |providers| {
                let tracking = Tracking::new()
                    .fields((Customer::address, Customer::phone))
                    .without_values((Customer::code, Customer::updated_at))
                    .when(|record: &Customer| record.address != "excluded");
                let tracking = if gated {
                    tracking.without_values((Customer::phone, Customer::code, Customer::updated_at))
                } else {
                    tracking
                };
                providers.add(History::new().observe::<Customer>(tracking));
            })
            .with_migrations(customers())
            .with_migrations(history())
            .create();
        let case: Value = serde_json::from_str(include_str!("../../../conformance/recovery.json"))?;
        app.scope(async || {
            let original = &case["original"];
            db::table("customers")
                .insert(values! {
                    id: 1,
                    street: original["address"].as_str().unwrap(),
                    phone: original["phone"].as_str().unwrap(),
                    created_at: Timestamp::now(),
                    updated_at: Timestamp::now(),
                    code: original["code"].as_str().unwrap()
                })
                .await?;
            Ok::<_, laravel::Error>(())
        })
        .await?;
        let mut test = Self {
            app,
            case,
            target: Value::Null,
        };
        test.edit(&test.case["change"]).await?;
        let source = test.source().await;
        assert_eq!(source["entries"][0]["data"]["canRecover"], true);
        test.target = json!({"scope":source["props"]["scope"], "id":source["entries"][0]["id"]});
        Ok(test)
    }

    async fn edit(&self, values: &Value) -> laravel::Result<()> {
        self.app
            .scope(async || {
                db::transaction(async |_| {
                    let mut customer = Customer::query().lock_for_update().find_or_fail(1).await?;
                    let mut edit = customer.update();
                    if let Some(address) = values["address"].as_str() {
                        edit = edit.address(address);
                    }
                    if let Some(phone) = values["phone"].as_str() {
                        edit = edit.phone(Some(phone.to_owned()));
                    }
                    if let Some(code) = values["code"].as_str() {
                        edit = edit.code(code);
                    }
                    edit.await?;
                    Ok(())
                })
                .await
            })
            .await
    }

    async fn saved(&self) -> Value {
        let customer = self
            .app
            .scope(async || Customer::find_or_fail(1).await)
            .await
            .unwrap();
        json!({"address":customer.address, "phone":customer.phone, "code":customer.code})
    }

    async fn post(&self, role: &str, method: &str, arguments: Value) -> TestResponse {
        let (id, role) = match role {
            "reviewer" | "read only" | "another user" => (18, role),
            "outsider" => (19, role),
            _ => role
                .strip_prefix("reviewer:")
                .map_or((17, role), |role| (18, role)),
        };
        self.app
            .post(common::PAGE)
            .acting_as(&User {
                id,
                role: role.to_owned(),
                ..User::default()
            })
            .json(common::call("timeline", method, arguments, json!({})))
            .await
    }

    async fn source(&self) -> Value {
        self.sources("editor").await[0].take()
    }

    async fn sources(&self, role: &str) -> Value {
        self.post(role, "getTimeline", json!({}))
            .await
            .assert_ok()
            .json()["result"]["sources"]
            .take()
    }

    async fn request(&self) -> Value {
        let preview = self.preview().await;
        assert_eq!(preview["approval"], "request");
        self.post("editor", "history:recover", self.confirmation(&preview))
            .await
            .assert_ok()
            .assert_json_path("result.requested", true);
        let sources = self.sources("reviewer").await;
        assert_eq!(sources[1]["entries"], json!([]));
        let entry = &sources[0]["entries"][0];
        assert_eq!(entry["data"]["recoveryOf"], self.target["id"]);
        assert_eq!(entry["data"]["canDecide"], true);
        json!({"scope":sources[0]["props"]["scope"], "id":entry["id"], "decision":"approve"})
    }

    async fn approved_input(&self, decision: &Value, mode: &str) -> Value {
        let (scope, role) = if mode == "apply" {
            (&decision["scope"], "reviewer")
        } else {
            (&self.target["scope"], "editor")
        };
        let mut target =
            json!({"id":self.target["id"], "scope":scope, "approvalId":decision["id"]});
        let preview = self
            .post(role, "history:previewRecovery", target.clone())
            .await
            .assert_ok()
            .json()["result"]
            .take();
        assert_eq!(preview["approval"], mode);
        assert_eq!(preview["fields"], self.case["preview"]);
        target["token"] = preview["token"].clone();
        target["restore"] = self.case["restore"].clone();
        target
    }

    async fn preview(&self) -> Value {
        self.post("editor", "history:previewRecovery", self.target.clone())
            .await
            .assert_ok()
            .json()["result"]
            .take()
    }

    fn confirmation(&self, preview: &Value) -> Value {
        let mut input = self.target.clone();
        input["token"] = preview["token"].clone();
        input["restore"] = self.case["restore"].clone();
        input
    }
}

#[laravel::test]
async fn requester_runs_only_the_exact_approved_input_and_never_stores_unretained_values()
-> laravel::Result<()> {
    let test = Test::setup(Some(approval(false))).await?;
    let before = test.saved().await;
    let decision = test.request().await;
    let snapshot = test
        .app
        .scope(async || {
            db::table("filament_approval_rounds")
                .value::<String>("snapshot")
                .await
        })
        .await?
        .unwrap();
    for secret in ["phone", "01234", "code", "private", "replaced"] {
        assert!(!snapshot.contains(secret));
    }
    let snapshot: Value = serde_json::from_str(&snapshot)?;
    assert_eq!(snapshot["input"], json!({"street":"8 River Lane"}));
    assert_eq!(snapshot["original"], json!({"street":"14 New Street"}));
    assert!(snapshot["fingerprint"].is_string());
    for role in ["outsider", "reviewer:hidden address"] {
        let history = test.sources(role).await;
        assert_eq!(history[0]["entries"].as_array().unwrap().len(), 1);
    }
    test.post("reviewer", "approvals:decide", decision.clone())
        .await
        .assert_not_found();
    test.post(
        "reviewer:hidden history",
        "history:decide",
        decision.clone(),
    )
    .await
    .assert_not_found();
    let read_only = test.sources("read only").await;
    let request = &read_only[0]["entries"][0]["data"];
    assert_eq!(
        request["input"],
        json!([{"name":"street", "label":"Address", "value":"8 River Lane"}])
    );
    assert_eq!(request["canDecide"], true);
    test.post("read only", "history:decide", decision.clone())
        .await
        .assert_ok();
    assert_eq!(test.saved().await, before);
    assert_eq!(test.source().await["entries"][0]["data"]["canRun"], true);
    let input = test.approved_input(&decision, "run").await;
    test.post("editor", "approvals:run", decision.clone())
        .await
        .assert_not_found();
    test.post("hidden action", "history:recover", input.clone())
        .await
        .assert_not_found();
    test.post("restricted", "history:recover", input.clone())
        .await
        .assert_status(422);
    test.post("short", "history:recover", input.clone())
        .await
        .assert_status(422);
    let mut forged = input.clone();
    forged["restore"] = json!(["phone"]);
    test.post("editor", "history:recover", forged)
        .await
        .assert_status(422);
    test.edit(&test.case["later"]).await?;
    test.post("editor", "history:recover", input.clone())
        .await
        .assert_status(409);
    assert_eq!(test.saved().await["address"], before["address"]);
    let next = test.request().await;
    test.post("read only", "history:decide", next.clone())
        .await
        .assert_ok();
    test.post("editor", "history:recover", input)
        .await
        .assert_status(409);
    let input = test.approved_input(&next, "run").await;
    test.post("editor", "history:recover", input.clone())
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null);
    test.post("editor", "history:recover", input)
        .await
        .assert_status(409);
    assert_eq!(test.saved().await, test.case["result"]);
    let history = test.source().await;
    let reversal = &history["entries"][0]["data"];
    assert_eq!(reversal["group"], test.target["id"]);
    assert_eq!(reversal["performedBy"]["name"], "17");
    assert!(reversal["requestedBy"].is_null());
    assert_eq!(history["entries"][1]["data"]["outcome"], "success");
    Ok(())
}

#[laravel::test]
async fn reviewer_confirms_a_fresh_conflict_and_the_reversal_preserves_unrelated_edits()
-> laravel::Result<()> {
    let test = Test::setup(Some(approval(true))).await?;
    let decision = test.request().await;
    let sources = test.sources("reviewer").await;
    let request = &sources[0]["entries"][0]["data"];
    assert_eq!(request["canApply"], true);
    assert_eq!(
        request["fields"],
        json!([{"name":"street", "label":"Address", "original":"14 New Street", "current":"14 New Street", "suggested":"8 River Lane"}])
    );
    assert_eq!(request["input"], json!([]));
    test.post("reviewer", "history:decide", decision.clone())
        .await
        .assert_status(409);
    test.edit(&test.case["later"]).await?;
    let mut input = test.approved_input(&decision, "apply").await;
    for role in [
        "read only",
        "reviewer:hidden history",
        "reviewer:hidden action",
    ] {
        test.post(role, "history:recover", input.clone())
            .await
            .assert_not_found();
    }
    test.edit(&test.case["duringReview"]).await?;
    let next = test
        .post("reviewer", "history:recover", input.clone())
        .await
        .assert_ok()
        .json()["result"]
        .take();
    assert_eq!(next["fields"], test.case["conflict"]);
    assert_eq!(next["approval"], "apply");
    input["token"] = next["token"].clone();
    input["street"] = json!("Injected");
    input["explanation"] = json!("Confirmed address");
    test.post("reviewer", "history:recover", input.clone())
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null);
    test.post("reviewer", "history:recover", input)
        .await
        .assert_status(409);
    assert_eq!(test.saved().await, test.case["result"]);
    let history = test.source().await;
    assert_eq!(history["entries"].as_array().unwrap().len(), 5);
    let reversal = &history["entries"][0]["data"];
    assert_eq!(reversal["source"], "recovery");
    assert_eq!(reversal["group"], test.target["id"]);
    assert_eq!(reversal["fields"], test.case["history"]);
    assert_eq!(reversal["performedBy"]["name"], "18");
    assert_eq!(reversal["requestedBy"]["name"], "17");
    let round = &history["entries"][3]["data"];
    assert_eq!(round["outcome"], "success");
    assert_eq!(round["explanation"], "Confirmed address");
    let reviewed = test
        .app
        .scope(async || {
            db::table("filament_approval_rounds")
                .value::<String>("reviewed")
                .await
        })
        .await?
        .unwrap();
    assert_eq!(
        serde_json::from_str::<Value>(&reviewed)?,
        json!({"street":"8 River Lane"})
    );
    Ok(())
}

#[laravel::test]
async fn review_without_write_access_allows_rejecting_and_requesting_changes_but_not_applying()
-> laravel::Result<()> {
    let test = Test::setup(Some(approval(true))).await?;
    let before = test.saved().await;
    for (choice, status) in [
        ("requestChanges", "changesRequested"),
        ("reject", "rejected"),
    ] {
        let mut decision = test.request().await;
        let source = test.sources("read only").await;
        let request = &source[0]["entries"][0]["data"];
        assert_eq!(request["canDecide"], true);
        assert_eq!(request["canApply"], false);
        decision["decision"] = json!(choice);
        test.post("read only", "history:decide", decision)
            .await
            .assert_ok();
        assert_eq!(test.source().await["entries"][0]["data"]["status"], status);
    }
    assert_eq!(test.saved().await, before);
    Ok(())
}

#[laravel::test]
async fn an_unverified_approved_edit_rolls_back_but_the_failed_attempt_is_consumed()
-> laravel::Result<()> {
    let test = Test::setup(Some(approval(true))).await?;
    let before = test.saved().await;
    let decision = test.request().await;
    let input = test.approved_input(&decision, "apply").await;
    test.post("reviewer:quiet extra", "history:recover", input.clone())
        .await
        .assert_status(422);
    test.post("reviewer", "history:recover", input)
        .await
        .assert_status(409);
    let history = test.source().await;
    assert_eq!(history["entries"].as_array().unwrap().len(), 2);
    assert_eq!(history["entries"][0]["data"]["outcome"], "failure");
    assert_eq!(test.saved().await, before);
    Ok(())
}

#[laravel::test]
async fn direct_recovery_rechecks_the_actions_approval_bypass() -> laravel::Result<()> {
    let approval = Approval::new().authorize_direct_run_using(
        |user: &User, context: ApprovalContext<'_, Customer>| {
            user.role == "editor" && context.record.unwrap().address == "14 New Street"
        },
    );
    let test = Test::setup(Some(approval)).await?;
    let input = test.confirmation(&test.preview().await);
    test.post("needs approval", "history:recover", input.clone())
        .await
        .assert_not_found();
    assert_eq!(
        test.saved().await["address"],
        test.case["change"]["address"]
    );
    test.post("editor", "history:recover", input)
        .await
        .assert_ok();
    assert_eq!(
        test.saved().await["address"],
        test.case["original"]["address"]
    );
    Ok(())
}

#[laravel::test]
async fn a_race_requires_another_review_and_only_the_confirmed_change_is_recorded()
-> laravel::Result<()> {
    let test = Test::new().await?;
    let case = &test.case;
    test.edit(&case["later"]).await?;
    let preview = test.preview().await;
    assert_eq!(preview["fields"], case["preview"]);
    test.edit(&case["duringReview"]).await?;
    let next = test
        .post("editor", "history:recover", test.confirmation(&preview))
        .await
        .assert_ok()
        .json()["result"]
        .take();
    assert_eq!(next["fields"], case["conflict"]);
    assert_ne!(next["token"], preview["token"]);
    assert_eq!(
        test.saved().await["address"],
        case["duringReview"]["address"]
    );
    test.post("editor", "history:recover", test.confirmation(&next))
        .await
        .assert_ok()
        .assert_json_path("result", Value::Null);
    assert_eq!(test.saved().await, case["result"]);
    let entries = test.source().await["entries"].take();
    assert_eq!(entries.as_array().unwrap().len(), 4);
    let data = &entries[0]["data"];
    assert_eq!(data["source"], "recovery");
    assert_eq!(data["group"], test.target["id"]);
    assert_eq!(data["fields"], case["history"]);
    assert_eq!(data["performedBy"]["name"], "17");
    assert!(data["requestedBy"].is_null());
    assert_eq!(entries[3]["id"], test.target["id"]);
    assert!(entries[3]["data"].get("canRecover").is_none());
    assert_eq!(test.preview().await["fields"], json!([]));
    Ok(())
}

#[laravel::test]
async fn only_confirmed_field_names_can_restore_retained_values_and_sibling_edits_survive()
-> laravel::Result<()> {
    let test = Test::new().await?;
    let mut input = test.confirmation(&test.preview().await);
    test.post("editor", "history:recover", test.target.clone())
        .await
        .assert_status(422);
    let mut malformed = test.target.clone();
    malformed["id"] = json!("invalid");
    test.post("editor", "history:previewRecovery", malformed)
        .await
        .assert_status(422);
    for restore in [
        json!([]),
        json!(["phone"]),
        json!(["code"]),
        json!(["address", "address"]),
        json!([42]),
    ] {
        let mut forged = input.clone();
        forged["restore"] = restore;
        test.post("editor", "history:recover", forged)
            .await
            .assert_status(422);
    }
    test.edit(&test.case["later"]).await?;
    input["street"] = json!("Injected");
    test.post("editor", "history:recover", input)
        .await
        .assert_ok();
    assert_eq!(test.saved().await, test.case["result"]);
    Ok(())
}

#[laravel::test]
async fn rechecks_access_tracking_and_validation_and_rolls_back_unconfirmed_changes()
-> laravel::Result<()> {
    let test = Test::new().await?;
    let input = test.confirmation(&test.preview().await);
    let before = test.saved().await;
    for role in [
        "another user",
        "hidden record",
        "hidden address",
        "hidden phone",
        "hidden history",
        "hidden action",
        "disabled phone",
    ] {
        test.post(role, "history:recover", input.clone())
            .await
            .assert_not_found();
    }
    test.post("denied", "history:recover", input.clone())
        .await
        .assert_forbidden();
    test.post("quiet", "history:recover", input.clone())
        .await
        .assert_status(422)
        .assert_json_path("errors.recovery.0", test.case["unrestorable"].clone());
    for role in [
        "restricted",
        "short",
        "no-op",
        "rewrites phone",
        "rolled back report",
        "quiet extra",
        "wrong report",
    ] {
        test.post(role, "history:recover", input.clone())
            .await
            .assert_status(422);
    }
    assert_eq!(test.saved().await, before);
    assert_eq!(test.source().await["entries"].as_array().unwrap().len(), 1);
    test.edit(&json!({"phone":""})).await?;
    test.post("editor", "history:recover", input.clone())
        .await
        .assert_status(422);
    assert_eq!(test.saved().await["phone"], "");
    test.edit(&json!({"address":"excluded"})).await?;
    test.post("editor", "history:recover", input)
        .await
        .assert_not_found();
    assert!(
        test.source().await["entries"][0]["data"]
            .get("canRecover")
            .is_none()
    );
    Ok(())
}

#[laravel::test]
async fn catching_another_records_history_error_still_rolls_back_both_writes() -> laravel::Result<()>
{
    let test = Test::new().await?;
    test.app
        .scope(async || {
            db::table("customers")
                .insert(values! {
                    id: 2, street: "Other", code: "other",
                    created_at: Timestamp::now(), updated_at: Timestamp::now()
                })
                .await?;
            Ok::<_, laravel::Error>(())
        })
        .await?;
    let before = test.saved().await;
    test.post(
        "other customer",
        "history:recover",
        test.confirmation(&test.preview().await),
    )
    .await
    .assert_status(422);
    assert_eq!(test.saved().await, before);
    let other = test
        .app
        .scope(async || Customer::find_or_fail(2).await)
        .await?;
    assert_eq!(other.address, "Other");
    assert_eq!(test.source().await["entries"].as_array().unwrap().len(), 1);
    Ok(())
}

#[laravel::test]
async fn a_preview_omits_structured_values_and_numbers_the_browser_would_round()
-> laravel::Result<()> {
    let mut test = Test::new().await?;
    for unavailable in [
        json!(["old"]),
        json!({"nested":"value"}),
        json!(9_007_199_254_740_992_u64),
        json!(-9_007_199_254_740_992_i64),
    ] {
        test.app
            .scope(async || {
                let customer = Customer::find_or_fail(1).await?;
                report_change(&customer, json!({"address":unavailable}), json!({})).await
            })
            .await?;
        let entry = &test.source().await["entries"][0];
        assert!(entry["data"].get("canRecover").is_none());
        test.target["id"] = entry["id"].clone();
        let preview = test.preview().await;
        assert_eq!(preview["fields"], json!([]));
        test.post("editor", "history:recover", test.confirmation(&preview))
            .await
            .assert_status(422);
    }
    Ok(())
}

#[laravel::test]
async fn restoring_two_fields_does_not_depend_on_the_old_tracking_order() -> laravel::Result<()> {
    let test = Test::new().await?;
    let original = &test.case["original"];
    // Simulate an entry recorded when `phone` was tracked before `address`.
    let payload = json!({"source":"model", "fields":[
        {"name":"phone", "before":"00000", "after":original["phone"]},
        {"name":"address", "before":original["address"], "after":test.case["change"]["address"]},
    ]});
    test.app
        .scope(async || {
            db::table("filament_history")
                .filter(col("id").eq(test.target["id"].as_str().unwrap()))
                .update(values! { payload: payload.to_string() })
                .await
        })
        .await?;
    let mut input = test.confirmation(&test.preview().await);
    input["restore"] = json!(["address", "phone"]);
    test.post("editor", "history:recover", input)
        .await
        .assert_ok();
    let saved = test.saved().await;
    assert_eq!(saved["phone"], "00000");
    assert_eq!(saved["address"], original["address"]);
    Ok(())
}

#[laravel::test]
async fn approval_requires_valid_handler_input_even_for_an_optional_field() -> laravel::Result<()> {
    let mut test = Test::setup(Some(approval(false))).await?;
    test.app
        .scope(async || {
            let customer = Customer::find_or_fail(1).await?;
            report_change(
                &customer,
                json!({"address":null}),
                json!({"address":customer.address}),
            )
            .await
        })
        .await?;
    test.target["id"] = test.source().await["entries"][0]["id"].clone();
    let preview = test.preview().await;
    test.post("editor", "history:recover", test.confirmation(&preview))
        .await
        .assert_status(422);
    assert_eq!(test.source().await["entries"].as_array().unwrap().len(), 2);
    Ok(())
}

#[laravel::test]
async fn a_retained_null_is_restorable_but_an_absent_value_is_not() -> laravel::Result<()> {
    let mut test = Test::new().await?;
    test.app
        .scope(async || {
            let customer = Customer::find_or_fail(1).await?;
            report_change(
                &customer,
                json!({"phone": null}),
                json!({"address":customer.address}),
            )
            .await
        })
        .await?;
    test.target["id"] = test.source().await["entries"][0]["id"].clone();
    let preview = test.preview().await;
    assert_eq!(
        preview["fields"],
        json!([{
            "name":"phone", "label":"Phone", "previous":null,
            "current":test.case["original"]["phone"], "conflict":true,
        }])
    );
    let mut confirmation = test.confirmation(&preview);
    confirmation["restore"] = json!(["phone"]);
    test.post("editor", "history:recover", confirmation)
        .await
        .assert_ok();
    assert!(test.saved().await["phone"].is_null());
    assert_eq!(test.preview().await["fields"], json!([]));
    Ok(())
}

#[laravel::test]
async fn a_missing_baseline_is_a_conflict_and_an_untracked_result_rolls_back() -> laravel::Result<()>
{
    let mut test = Test::new().await?;
    test.app
        .scope(async || {
            let customer = Customer::find_or_fail(1).await?;
            report_change(&customer, json!({"address":"excluded"}), json!({})).await
        })
        .await?;
    test.target["id"] = test.source().await["entries"][0]["id"].clone();
    let preview = test.preview().await;
    assert_eq!(preview["fields"][0]["conflict"], true);
    test.post("editor", "history:recover", test.confirmation(&preview))
        .await
        .assert_status(422);
    assert_eq!(
        test.saved().await["address"],
        test.case["change"]["address"]
    );
    Ok(())
}

#[test]
fn history_is_read_only_by_default_and_after_removing_the_action() {
    let history = History::record::<Customer, User>("customers");
    assert!(history.methods().is_empty());
    let action = Action::new("update")
        .schema([TextInput::new(Customer::address)])
        .handler(update);
    let history = history.recovery_action(&action);
    assert!(history.methods().contains_key("recover"));
    assert!(history.without_recovery_action().methods().is_empty());
}

#[test]
#[should_panic(expected = "one direct field per attribute")]
fn recovery_rejects_indirect_mappings() {
    let action = Action::new("update")
        .schema([TextInput::new("phone").attribute(Customer::address)])
        .handler(update);
    let _ = History::record::<Customer, User>("customers").recovery_action(&action);
}
