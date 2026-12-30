//! Requesting and applying changes through a registered action.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::future::ready;
use std::sync::Arc;

use filament::actions::{Action, ActionFailed, Approval, ApprovalContext, Approvals};
use filament::forms::TextInput;
use filament::history::Tracking;
use filament::resources::{Attribute, Resource};
use filament::schemas::{Inbox, Section, Timeline};
use filament::{Context, HasTenants, History, Page, Panel, Subject};
use laravel::config::database::ConnectionConfig;
use laravel::db::{self, Values, values};
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{create, model};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use user::User;

db::migrations!(fn users = "tests/fixtures/authentication");
db::migrations!(fn reviewer_applied = "tests/fixtures/reviewer_applied");
db::migrations!(fn approval_rounds = "tests/fixtures/approval_rounds");
db::migrations!(fn history = "tests/fixtures/history");
db::migrations!(fn organizations = "tests/fixtures/tenancy");

#[model]
struct Product {
    id: u64,
    price: i64,
    stock: i64,
}

#[model]
struct Organization {
    id: u64,
    #[column("handle")]
    slug: String,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .order_by(Organization::id.asc())
            .get()
            .await
    }

    fn can_access_tenant(
        &self,
        _: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> + Send {
        ready(Ok(true))
    }
}

#[model(table = "organizations")]
struct Team {
    id: u64,
    #[column("handle")]
    slug: String,
}

impl HasTenants<Team> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Team>> {
        Team::query().get().await
    }

    fn can_access_tenant(&self, _: &Team) -> impl Future<Output = laravel::Result<bool>> + Send {
        ready(Ok(true))
    }
}

#[middleware]
async fn before_tenant_verification(request: Request, next: Next) -> laravel::Result<Response> {
    let user = request.user::<User>().await?.unwrap();
    let result = Approval::<User>::named("inspection")
        .shared_across_panels(["tenants", "reviews"])
        .find("00000000-0000-0000-0000-000000000001")
        .decision(&user)
        .await;
    assert_eq!(result.unwrap_err().status(), 403);
    Ok(next.run(request).await)
}

#[derive(Serialize, Deserialize)]
struct Correction {
    price: String,
    stock: String,
}

async fn correct_product(_: &User, mut product: Product, input: Correction) -> laravel::Result<()> {
    product
        .update()
        .price(input.price.parse::<i64>()?)
        .stock(input.stock.parse::<i64>()?)
        .await?;
    if input.price == "13" {
        return Err(ActionFailed.into());
    }
    if input.price == "14" {
        return Err(laravel::Error::msg("Lost the supplier's response."));
    }
    Ok(())
}

fn review() -> Approval<User, Product> {
    Approval::new()
        .applied_by_reviewer(true)
        .authorize_request_using(|user: &User, context: ApprovalContext<'_, Product>| {
            match user.membership.as_str() {
                "owner" => panic!("a direct run does not require request permission"),
                "manager" => false,
                "pricing" => !context.data.contains_key("stock"),
                _ => true,
            }
        })
        .authorize_direct_run_using(|user: &User, context: ApprovalContext<'_, Product>| {
            assert!(context.data.is_empty());
            user.membership == "owner"
        })
        .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Product>| {
            matches!(user.membership.as_str(), "manager" | "lead" | "support")
        })
        .authorize_view_using(|_: &User, _: ApprovalContext<'_, Product>| true)
}

struct Test {
    app: Application,
    path: &'static str,
    support: User,
    manager: User,
    lead: User,
    case: Value,
}

async fn setup() -> Test {
    setup_panel(false).await
}

/// Places the product on `/staff/product`, or on `/tenants/{tenant}/product` with `tenancy`,
/// where every tenant shares the product.
#[expect(
    clippy::too_many_lines,
    reason = "the panels share a product but register their own actions and tenants"
)]
async fn setup_panel(tenancy: bool) -> Test {
    let shared = review().shared_across_panels(["tenants", "reviews", "teams"]);
    let correct = Action::new("correct")
        .schema([
            TextInput::new("price").required(true),
            TextInput::new("stock").required(true),
        ])
        .handler(correct_product)
        .requires_approval(shared.clone());
    let products = Arc::new(
        Resource::new(Product::query)
            .attributes([
                Attribute::new(Product::price),
                Attribute::new(Product::stock).readable(|user: &User| user.membership != "lead"),
            ])
            .scope_to_tenant(!tenancy)
            .actions([&correct]),
    );
    let section =
        || {
            Section::new("Product").key("product").subject(
                Subject::of::<Product>().resolve_using(|context: Context| async move {
                    context.new_query::<Product>()?.find_or_fail(1).await
                }),
            )
        };
    let product = section().schema((
        correct.for_subject(&products).unwrap(),
        Timeline::new().sources([Approvals::for_record(&products)]),
    ));
    let history_tracking =
        || History::new().observe::<Product>(Tracking::new().fields(["price", "stock"]));
    let builder = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(users())
        .with_migrations(reviewer_applied())
        .with_migrations(approval_rounds())
        .with_migrations(history());
    let (app, path) = if tenancy {
        let price = Action::new("correct")
            .schema([TextInput::new("price").required(true)])
            .handler(async |user: &User, mut product: Product, data: Value| {
                assert_eq!(user.membership, "manager");
                assert!(data.get("stock").is_none());
                product
                    .update()
                    .price(data["price"].as_str().unwrap().parse::<i64>()?)
                    .await?;
                Ok::<_, laravel::Error>(())
            })
            .requires_approval(shared);
        let prices = Arc::new(
            Resource::new(Product::query)
                .attributes([Attribute::new(Product::price)])
                .scope_to_tenant(false)
                .actions([&price]),
        );
        let pricing = section().schema((
            price.for_subject(&prices).unwrap(),
            Timeline::new().sources([Approvals::for_record(&prices)]),
        ));
        let panel = move |id: &str, resource: Arc<Resource<Product, User>>, page: Section| {
            Panel::new(id)
                .can_access_panel(|_: &User| true)
                .middleware(before_tenant_verification)
                .tenant::<Organization>()
                .tenant_slug_attribute(Organization::slug)
                .resources([resource])
                .pages([Page::new("product").content([page])])
        };
        let app = builder
            .with_migrations(organizations())
            .with_config(|config, _| {
                config.database.connections.insert(
                    "external".to_owned(),
                    ConnectionConfig::new("sqlite::memory:"),
                );
            })
            .with_providers(move |providers| {
                providers.add(panel("tenants", Arc::clone(&products), product.clone()));
                providers.add(panel("reviews", prices, pricing).resolve_tenant_using(
                    |_, key| async move {
                        let mut query = Organization::query();
                        if key == "external" {
                            query = query.connection("external");
                        }
                        query.filter(Organization::slug.eq(key)).first().await
                    },
                ));
                providers.add(
                    Panel::new("teams")
                        .can_access_panel(|_: &User| true)
                        .tenant::<Team>()
                        .tenant_slug_attribute(Team::slug)
                        .resources([products])
                        .pages([Page::new("product").content([product])]),
                );
                providers.add(history_tracking());
            })
            .create();
        (app, "/tenants/north/product")
    } else {
        let inbox = Inbox::new().sources([Approvals::inbox(&products)]);
        let panel = Panel::new("staff")
            .resources([products])
            .can_access_panel(|_: &User| true)
            .pages([
                Page::new("product").content([product]),
                Page::new("inbox").content([inbox]),
            ]);
        let app = builder
            .with_providers(move |providers| {
                providers.add(panel);
                providers.add(history_tracking());
            })
            .create();
        (app, "/staff/product")
    };
    let case: Value =
        serde_json::from_str(include_str!("../../../conformance/reviewer-applied.json")).unwrap();
    let record = case["record"].clone();
    let (support, manager, lead) = app.scope(async || {
        db::table("products").insert(values! { id: 1, price: record["price"].as_i64().unwrap(), stock: record["stock"].as_i64().unwrap() }).await?;
        if tenancy {
            db::table("organizations").insert(values! { id: 1, handle: "north" }).await?;
            db::table("organizations").insert(values! { id: 2, handle: "south" }).await?;
            let external = db::connection("external")?;
            external.schema().create("organizations", |table| {
                table.id();
                table.string("handle");
            }).await?;
            external.table("organizations").insert(values! { id: 1, handle: "external" }).await?;
        }
        let support = create!(User { name: "Maya", email: "maya@example.com", password: "password", membership: "support" }).await?;
        let manager = create!(User { name: "Alex", email: "alex@example.com", password: "password", membership: "manager" }).await?;
        let lead = create!(User { name: "Sam", email: "sam@example.com", password: "password", membership: "lead" }).await?;
        Ok::<_, laravel::Error>((support, manager, lead))
    }).await.unwrap();
    Test {
        app,
        path,
        support,
        manager,
        lead,
        case,
    }
}

impl Test {
    async fn page(&self, user: &User) -> Value {
        self.app
            .get(self.path)
            .acting_as(user)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["schema"][0]["schema"]
            .take()
    }

    async fn entry(&self, user: &User) -> Value {
        self.page(user).await[1]["props"]["sources"][0]["entries"][0]["data"].take()
    }

    async fn post(
        &self,
        user: &User,
        component: &str,
        method: &str,
        arguments: Value,
    ) -> TestResponse {
        // A tenant page takes its methods at another URL.
        let url = self
            .app
            .get(self.path)
            .acting_as(user)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]["methodsUrl"]
            .as_str()
            .unwrap()
            .to_owned();
        self.app
            .post(url)
            .acting_as(user)
            .json(common::call(component, method, arguments, json!({})))
            .await
    }

    async fn suggest(&self, user: &User, state: &Value) -> TestResponse {
        self.suggest_while(user, state, None).await
    }

    /// Opens the suggestion form, saves `while_open` directly, then submits `state`.
    async fn suggest_while(
        &self,
        user: &User,
        state: &Value,
        while_open: Option<Values>,
    ) -> TestResponse {
        let opened = self
            .post(
                user,
                "product.correct",
                "prepareSurface",
                json!({"surface":"modal", "mount":{}}),
            )
            .await;
        // A denied or missing surface has no result to submit to.
        let Some(form) = serde_json::from_str::<Value>(&opened.text())
            .ok()
            .and_then(|body| body["result"]["schema"][0]["props"].as_object().cloned())
        else {
            return opened;
        };
        if let Some(values) = while_open {
            self.save(values).await;
        }
        let mut request = common::call("form", "submit", json!({}), state.clone());
        request["editBaseline"] = form.get("editBaseline").cloned().unwrap_or_default();
        self.post(
            user,
            "product.correct",
            "applySurface",
            json!({"surface":"modal", "key":"modal", "request":request}),
        )
        .await
    }

    async fn review(&self, user: &User, id: &Value) -> TestResponse {
        self.post(
            user,
            "product.timeline",
            "prepareSurface",
            json!({"surface":"applyApproval", "mount":{"id":id, "explanation":"Reviewed"}}),
        )
        .await
    }

    async fn apply(&self, id: &Value, form: &Value, resolutions: Option<Value>) -> TestResponse {
        self.apply_with_explanation(id, form, resolutions, "Reviewed")
            .await
    }

    async fn apply_with_explanation(
        &self,
        id: &Value,
        form: &Value,
        resolutions: Option<Value>,
        explanation: &str,
    ) -> TestResponse {
        let mut request = common::call("approval", "submit", json!({}), form["state"].clone());
        request["editBaseline"] = form["editBaseline"].clone();
        if let Some(resolutions) = resolutions {
            request["resolutions"] = resolutions;
        }
        self.post(
            &self.manager,
            "product.timeline",
            "applySurface",
            json!({"surface":"applyApproval", "key":"applyApproval", "mount":{"id":id, "explanation":explanation}, "request":request}),
        )
        .await
    }

    async fn reject(&self, user: &User, id: &Value) -> TestResponse {
        self.post(
            user,
            "product.timeline",
            "approvals:decide",
            json!({"id":id, "decision":"reject"}),
        )
        .await
    }

    async fn suggest_and_open(&self, state: &Value) -> (Value, Value) {
        self.suggest(&self.support, state)
            .await
            .assert_ok()
            .assert_json_path(
                "notifications.0.id",
                self.case["notifications"]["requestId"].clone(),
            )
            .assert_json_path(
                "notifications.0.title",
                self.case["notifications"]["request"].clone(),
            );
        let mut source = self.page(&self.manager).await[1]["props"]["sources"][0].take();
        (
            source["props"]["scope"].take(),
            source["entries"][0]["id"].take(),
        )
    }

    async fn review_form(&self, id: &Value) -> Value {
        self.review(&self.manager, id).await.assert_ok().json()["result"]["schema"][0]["props"]
            .take()
    }

    async fn product(&self) -> (i64, i64) {
        self.app
            .scope(async || {
                let product = Product::find_or_fail(1).await?;
                Ok::<_, laravel::Error>((product.price, product.stock))
            })
            .await
            .unwrap()
    }

    async fn status(&self) -> String {
        self.entry(&self.manager).await["status"]
            .as_str()
            .unwrap()
            .to_owned()
    }

    async fn history(&self) -> Vec<Value> {
        let payloads: Vec<String> = self
            .app
            .scope(async || db::table("filament_history").pluck("payload").await)
            .await
            .unwrap();
        payloads
            .iter()
            .map(|payload| serde_json::from_str(payload).unwrap())
            .collect()
    }

    async fn save(&self, values: Values) {
        self.app
            .scope(async || db::table("products").update(values).await)
            .await
            .unwrap();
    }
}

#[laravel::test]
async fn request_authorization_sees_no_input_for_visibility_and_only_changed_fields_on_submit() {
    let test = setup().await;
    let pricing = test
        .app
        .scope(async || {
            create!(User {
                name: "Pricing",
                email: "pricing@example.com",
                password: "password",
                membership: "pricing"
            })
            .await
        })
        .await
        .unwrap();
    assert_eq!(
        test.page(&pricing).await[0]["surfaces"]["modal"]["props"]["submitActionLabel"],
        "Request approval"
    );
    test.suggest(&pricing, &json!({"price":"79", "stock":"25"}))
        .await
        .assert_status(403);
    test.suggest(&pricing, &test.case["suggestion"])
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", "Approval requested");
    assert_eq!(
        test.entry(&test.manager).await["fields"][0]["name"],
        "price"
    );
}

#[laravel::test]
async fn an_authorized_user_can_use_the_same_modal_to_edit_directly() {
    let test = setup().await;
    let owner = test
        .app
        .scope(async || {
            create!(User {
                name: "Owner",
                email: "owner@example.com",
                password: "password",
                membership: "owner"
            })
            .await
        })
        .await
        .unwrap();
    assert_eq!(
        test.page(&owner).await[0]["surfaces"]["modal"]["props"]["submitActionLabel"],
        "Submit"
    );
    test.suggest(&owner, &test.case["suggestion"])
        .await
        .assert_ok();
    assert_eq!(test.product().await, (79, 24));
    assert_eq!(
        test.page(&test.manager).await[1]["props"]["sources"][0]["entries"],
        json!([])
    );
}

#[laravel::test]
async fn applying_changes_only_the_reviewed_values_and_keeps_edits_made_since_the_suggestion() {
    let test = setup().await;
    let case = &test.case;
    let (_, id) = test.suggest_and_open(&case["suggestion"]).await;
    assert_eq!(test.product().await, (89, 24));

    test.save(values! { stock: case["laterEdit"]["stock"].as_i64().unwrap() })
        .await;
    let form = test.review_form(&id).await;
    assert_eq!(form["state"], json!({"price":"79", "stock":"30"}));
    assert_eq!(form["baselineState"], json!({"price":"89", "stock":"30"}));

    test.apply(&id, &form, None)
        .await
        .assert_ok()
        .assert_json_path(
            "notifications.0.title",
            case["notifications"]["apply"].clone(),
        );
    let applied = &case["applied"];
    assert_eq!(
        test.product().await,
        (
            applied["price"].as_i64().unwrap(),
            applied["stock"].as_i64().unwrap()
        )
    );
    assert_eq!(test.status().await, "approved");
    let history = test.history().await;
    assert_eq!(history.len(), 1);
    assert_eq!(history[0]["source"], "approval");
    assert_eq!(history[0]["requestedBy"]["kind"], "user");
    assert_eq!(
        history[0]["requestedBy"]["name"],
        test.support.id.to_string()
    );
    assert_eq!(history[0]["performedBy"]["kind"], "user");
    assert_eq!(
        history[0]["performedBy"]["name"],
        test.manager.id.to_string()
    );
    assert_eq!(
        history[0]["fields"],
        json!([{"name": "price", "before": 89, "after": 79}])
    );

    test.apply(&id, &form, None).await.assert_status(409);
    let entry = test.entry(&test.manager).await;
    assert_eq!(entry["status"], "approved");
    assert_eq!(entry["input"], json!([]));
    assert_eq!(entry["canRun"], false);
    assert_eq!(entry["outcome"], "success");
    assert_eq!(entry["explanation"], "Reviewed");
    assert_eq!(entry["reviewer"], "Alex");
    assert_eq!(entry["canApply"], false);
}

#[laravel::test]
async fn timeline_explanations_over_2000_characters_do_not_decide_or_apply_a_request() {
    let test = setup().await;
    let (_, id) = test.suggest_and_open(&test.case["suggestion"]).await;
    let form = test.review_form(&id).await;
    let explanation = "界".repeat(2000);
    let overlong = format!("{explanation}!");
    test.post(
        &test.manager,
        "product.timeline",
        "approvals:decide",
        json!({"id":id, "decision":"reject", "explanation":overlong}),
    )
    .await
    .assert_status(422);
    assert_eq!(test.status().await, "pending");

    test.apply_with_explanation(&id, &form, None, &overlong)
        .await
        .assert_status(422);
    assert_eq!(test.status().await, "pending");
    assert_eq!(test.product().await, (89, 24));
    assert_eq!(test.history().await, Vec::<Value>::new());

    test.apply_with_explanation(&id, &form, None, &format!(" {explanation}\n"))
        .await
        .assert_ok();
    assert_eq!(test.entry(&test.manager).await["explanation"], explanation);
    assert_eq!(test.product().await, (79, 24));
}

#[laravel::test]
async fn the_inbox_offers_only_rejecting_or_requesting_changes() {
    let test = setup().await;
    let (_, id) = test.suggest_and_open(&test.case["suggestion"]).await;
    let page = test
        .app
        .get("/staff/inbox")
        .acting_as(&test.manager)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let item = &page["props"]["page"]["schema"][0]["schema"][0];
    let approvals: Value =
        serde_json::from_str(include_str!("../../../conformance/approval-rounds.json")).unwrap();
    assert_eq!(
        item["key"],
        format!("inbox.approval-{}", id.as_str().unwrap())
    );
    assert_eq!(
        json!(common::inbox_actions(item)),
        approvals["inbox"]["appliedByReviewerActions"]
    );
    let approve = format!("inbox.approval-{}.approve", id.as_str().unwrap());
    test.app
        .post("/staff/inbox")
        .acting_as(&test.manager)
        .json(common::call(&approve, "action", json!({}), json!({})))
        .await
        .assert_status(404);
    assert_eq!(test.product().await, (89, 24));
}

#[laravel::test]
async fn shows_reviewed_values_only_for_readable_requested_changes() {
    let test = setup().await;
    let (_, id) = test
        .suggest_and_open(&json!({"price":"98", "stock":"25"}))
        .await;
    let pending = test.entry(&test.lead).await;
    assert!(pending["fields"][0].get("reviewed").is_none());
    let mut form = test.review_form(&id).await;
    form["state"]["price"] = json!("96");
    test.apply(&id, &form, None).await.assert_ok();
    assert_eq!(test.product().await, (96, 25));
    test.save(values! { price: 100 }).await;
    let entry = test.entry(&test.lead).await;
    assert_eq!(entry["hiddenFields"], 1);
    assert_eq!(entry["fields"].as_array().unwrap().len(), 1);
    let price = &entry["fields"][0];
    assert_eq!(price["suggested"], "98");
    assert_eq!(price["reviewed"], "96");
    assert_eq!(price["current"], 100);
}

#[laravel::test]
async fn keeps_the_request_and_reviewed_values_when_the_handler_fails() {
    let test = setup().await;
    let (_, id) = test.suggest_and_open(&test.case["suggestion"]).await;
    test.post(
        &test.manager,
        "product.timeline",
        "approvals:decide",
        json!({"id":id,"decision":"approve"}),
    )
    .await
    .assert_status(409);
    test.post(
        &test.support,
        "product.timeline",
        "approvals:run",
        json!({"id":id}),
    )
    .await
    .assert_status(409);
    let mut form = test.review_form(&id).await;
    form["state"]["price"] = json!("13");
    test.apply(&id, &form, None).await.assert_ok();
    assert_eq!(test.product().await, (89, 24));
    let entry = test.entry(&test.manager).await;
    assert_eq!(entry["status"], "approved");
    assert_eq!(entry["outcome"], "failure");
    assert_eq!(entry["fields"][0]["suggested"], "79");
    assert_eq!(entry["fields"][0]["reviewed"], "13");
    assert_eq!(entry["fields"].as_array().unwrap().len(), 1);
    let reviewed: String = test
        .app
        .scope(async || {
            db::table("filament_approval_rounds")
                .value("reviewed")
                .await
        })
        .await
        .unwrap()
        .unwrap();
    assert_eq!(
        serde_json::from_str::<Value>(&reviewed).unwrap(),
        form["state"]
    );
    test.apply(&id, &form, None).await.assert_status(409);
}

#[laravel::test]
async fn an_unexpected_handler_error_keeps_the_decision_with_an_unknown_outcome() {
    let test = setup().await;
    let (_, id) = test.suggest_and_open(&test.case["suggestion"]).await;
    let mut form = test.review_form(&id).await;
    form["state"]["price"] = json!("14");
    test.apply(&id, &form, None).await.assert_status(500);
    assert_eq!(test.product().await, (89, 24));
    let entry = test.entry(&test.manager).await;
    assert_eq!(entry["status"], "approved");
    assert_eq!(entry["outcome"], "unknown");
    assert_eq!(entry["fields"][0]["reviewed"], "14");
    test.apply(&id, &form, None).await.assert_status(409);
}

async fn conflicting_change(during_review: bool) {
    let test = setup().await;
    let (_, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    if !during_review {
        test.save(values! { price: 85 }).await;
        let field = &test.entry(&test.manager).await["fields"][0];
        assert_eq!(
            (&field["original"], &field["suggested"], &field["current"]),
            (&json!(89), &json!("79"), &json!(85))
        );
    }

    let form = test.review_form(&id).await;
    if during_review {
        test.save(values! { price: 85 }).await;
    }

    let body = test.apply(&id, &form, None).await.assert_ok().json();
    let conflict = body["result"]["conflict"]["fields"].as_array().unwrap();
    assert_eq!(conflict.len(), 1);
    assert_eq!(
        (
            &conflict[0]["path"],
            &conflict[0]["saved"],
            &conflict[0]["draft"]
        ),
        (&json!("price"), &json!("85"), &json!("79"))
    );
    assert_eq!(test.product().await, (85, 24));
    assert_eq!(test.status().await, "pending");

    let resolutions = json!({"price":{"token":conflict[0]["token"], "choice":"draft"}});
    test.apply(&id, &form, Some(resolutions)).await.assert_ok();
    assert_eq!(test.product().await, (79, 24));
}

#[laravel::test]
async fn applying_asks_to_resolve_a_value_saved_since_the_suggestion() {
    conflicting_change(false).await;
}

#[laravel::test]
async fn applying_asks_to_resolve_a_value_saved_during_review() {
    conflicting_change(true).await;
}

#[laravel::test]
async fn suggesting_viewing_rejecting_and_applying_are_authorized_separately() {
    let test = setup().await;
    assert_eq!(test.page(&test.manager).await[0]["hidden"], true);
    test.suggest(&test.manager, &json!({"price":"1", "stock":"24"}))
        .await
        .assert_status(404);

    let (_, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    let entry = test.entry(&test.support).await;
    assert_eq!(
        (&entry["canApply"], &entry["canDecide"]),
        (&json!(false), &json!(false))
    );
    test.review(&test.support, &id).await.assert_status(403);
    test.reject(&test.support, &id).await.assert_status(403);
    test.suggest(&test.support, &json!({"price":"89", "stock":"24"}))
        .await
        .assert_ok()
        .assert_json_path("result.errors.price", test.case["unchanged"].clone());

    test.reject(&test.manager, &id).await.assert_ok();
    assert_eq!(test.product().await, (89, 24));
    assert_eq!(test.status().await, "rejected");
    test.review(&test.manager, &id).await.assert_status(409);
}

#[laravel::test]
async fn shows_suggestions_only_to_people_who_can_view_every_suggested_attribute() {
    let test = setup().await;
    assert_eq!(test.page(&test.lead).await[0]["hidden"], true);
    test.suggest(&test.lead, &json!({"price":"79", "stock":"24"}))
        .await
        .assert_status(404);

    let (_, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    let entry = test.entry(&test.lead).await;
    assert_eq!(entry["hiddenFields"], 0);
    assert_eq!(entry["fields"].as_array().unwrap().len(), 1);
    assert_eq!(
        (&entry["canApply"], &entry["canDecide"]),
        (&json!(false), &json!(true))
    );
    test.review(&test.lead, &id).await.assert_status(403);
}

#[test]
#[should_panic(expected = "reviewer-applied approvals can't require a read identifier")]
fn rejects_reviewer_application_on_an_action_that_requires_a_read_identifier() {
    let correct = Action::new("correct")
        .schema([TextInput::new("price"), TextInput::new("stock")])
        .handler(correct_product)
        .requires_read_identifier(true)
        .requires_approval(Approval::new().applied_by_reviewer(true));
    let _ = Resource::new(Product::query)
        .read_identifier_using(|product: &Product| product.price)
        .actions([&correct]);
}

#[laravel::test]
async fn keeps_edits_saved_while_the_suggestion_form_is_open() {
    let test = setup().await;
    test.suggest_while(
        &test.support,
        &json!({"price":"79", "stock":"24"}),
        Some(values! { stock: 30 }),
    )
    .await
    .assert_ok();

    let entry = test.entry(&test.manager).await;
    assert_eq!(entry["fields"].as_array().unwrap().len(), 1);
    assert_eq!(entry["fields"][0]["name"], "price");
}

#[laravel::test]
async fn another_panel_can_apply_a_suggestion_only_for_the_same_verified_tenant() {
    let mut test = setup_panel(true).await;
    let (north, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    test.review(&test.manager, &id).await.assert_ok();

    for path in [
        "/tenants/south/product",
        "/reviews/south/product",
        "/reviews/external/product",
        "/teams/north/product",
    ] {
        test.path = path;
        let source = test.page(&test.manager).await[1]["props"]["sources"][0].take();
        let south = &source["props"]["scope"];
        assert!(south.is_string());
        assert_ne!(south, &north);
        assert_eq!(source["entries"], json!([]));
        test.review(&test.manager, &id).await.assert_status(404);
        test.reject(&test.manager, &id).await.assert_status(404);
    }
    test.path = "/reviews/north/product";
    assert_eq!(test.status().await, "pending");
    assert_eq!(test.entry(&test.manager).await["canApply"], true);
    test.review(&test.support, &id).await.assert_status(403);
    test.save(values! { stock: 30 }).await;
    let form = test.review_form(&id).await;
    assert_eq!(form["state"], json!({"price":"79"}));
    test.apply(&id, &form, None).await.assert_ok();
    test.path = "/tenants/north/product";
    assert_eq!(test.entry(&test.support).await["outcome"], "success");
    assert_eq!(test.product().await, (79, 30));
    assert_eq!(
        test.history().await[0]["performedBy"]["name"],
        test.manager.id.to_string()
    );
}

#[laravel::test]
async fn a_narrower_review_form_must_include_every_changed_field() {
    let mut test = setup_panel(true).await;
    let (_, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"25"}))
        .await;
    test.path = "/reviews/north/product";
    let entry = test.entry(&test.manager).await;
    assert_eq!(entry["canApply"], false);
    assert_eq!(entry["hiddenFields"], 1);
    test.review(&test.manager, &id).await.assert_status(409);
    assert_eq!(test.product().await, (89, 24));
    assert_eq!(test.status().await, "pending");
}
