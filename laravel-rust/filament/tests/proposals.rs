//! Suggesting, reviewing, dismissing and applying stored proposals for a registered action.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::future::ready;
use std::sync::Arc;

use filament::actions::Action;
use filament::forms::TextInput;
use filament::history::Tracking;
use filament::proposals::{Operation, Proposals};
use filament::resources::Resource;
use filament::schemas::{Section, Timeline};
use filament::{Attribute, Attributes, Context, HasTenants, History, Page, Panel, Subject};
use laravel::auth::Access;
use laravel::db::{self, Values, values};
use laravel::model::{create, model};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use user::User;

db::migrations!(fn users = "tests/fixtures/authentication");
db::migrations!(fn proposals = "tests/fixtures/proposals");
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

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
enum ProductAttribute {
    Price,
    Stock,
}

impl Attributes for ProductAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Price => Attribute::new(Product::price),
            // A lead may review suggestions but not view stock.
            Self::Stock => {
                Attribute::new(Product::stock).authorize_view(|context: Context| async move {
                    let user = context.request().user::<User>().await?;
                    Ok(Access::from(
                        user.is_none_or(|user| user.membership != "lead"),
                    ))
                })
            }
        }
    }
}

#[derive(Deserialize)]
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
    Ok(())
}

fn review(user: &User, operation: Operation, _: &Product) -> Access {
    match operation {
        Operation::Suggest => Access::from(matches!(user.membership.as_str(), "support" | "lead")),
        Operation::View => Access::allow(),
        Operation::Dismiss | Operation::Apply
            if matches!(user.membership.as_str(), "manager" | "lead") =>
        {
            Access::allow()
        }
        Operation::Dismiss | Operation::Apply => {
            Access::deny("Only managers can review suggestions.")
        }
    }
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
async fn setup_panel(tenancy: bool) -> Test {
    let correct = Action::new("correct")
        .schema([
            TextInput::new("price").required(true),
            TextInput::new("stock").required(true),
        ])
        .handler(correct_product)
        .proposals(
            Proposals::new([ProductAttribute::Price, ProductAttribute::Stock])
                .authorize_using(review),
        );
    let products = Arc::new(
        Resource::new(Product::query)
            .scope_to_tenant(!tenancy)
            .actions([&correct]),
    );
    let product = Section::new("Product")
        .key("product")
        .subject(
            Subject::of::<Product>().resolve_using(|context: Context| async move {
                context.new_query::<Product>()?.find_or_fail(1).await
            }),
        )
        .schema((
            correct.for_subject(&products).unwrap().suggest(),
            Timeline::new().sources([Proposals::for_record(&products)]),
            // Managers can also correct the product directly.
            correct.for_subject(&products).unwrap(),
        ));
    let history_tracking =
        || History::new().observe::<Product>(Tracking::new().fields(["price", "stock"]));
    let builder = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(users())
        .with_migrations(proposals())
        .with_migrations(history());
    let (app, path) = if tenancy {
        let panel = Panel::new("tenants")
            .can_access_panel(|_: &User| true)
            .tenant::<Organization>()
            .tenant_slug_attribute(Organization::slug)
            .resources([products])
            .pages([Page::new("product").content([product])]);
        let app = builder
            .with_migrations(organizations())
            .with_providers(move |providers| {
                providers.add(panel);
                providers.add(history_tracking());
            })
            .create();
        (app, "/tenants/north/product")
    } else {
        let panel = Panel::new("staff")
            .resources([products])
            .can_access_panel(|_: &User| true)
            .pages([Page::new("product").content([product])]);
        let app = builder
            .with_providers(move |providers| {
                providers.add(panel);
                providers.add(history_tracking());
            })
            .create();
        (app, "/staff/product")
    };
    let case: Value =
        serde_json::from_str(include_str!("../../../conformance/proposals.json")).unwrap();
    let record = case["record"].clone();
    let (support, manager, lead) = app.scope(async || {
        db::table("products").insert(values! { id: 1, price: record["price"].as_i64().unwrap(), stock: record["stock"].as_i64().unwrap() }).await?;
        if tenancy {
            db::table("organizations").insert(values! { id: 1, handle: "north" }).await?;
            db::table("organizations").insert(values! { id: 2, handle: "south" }).await?;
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
                "product.correctSuggestion",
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
        let mut request = common::call("suggestion", "submit", json!({}), state.clone());
        request["editBaseline"] = form.get("editBaseline").cloned().unwrap_or_default();
        self.post(
            user,
            "product.correctSuggestion",
            "applySurface",
            json!({"surface":"modal", "key":"modal", "request":request}),
        )
        .await
    }

    async fn review(&self, user: &User, scope: &Value, id: &Value) -> TestResponse {
        self.post(
            user,
            "product.timeline",
            "prepareSurface",
            json!({"surface":"applyProposal", "mount":{"scope":scope, "proposal":id}}),
        )
        .await
    }

    async fn apply(
        &self,
        scope: &Value,
        id: &Value,
        form: &Value,
        resolutions: Option<Value>,
    ) -> TestResponse {
        let mut request = common::call("proposal", "submit", json!({}), form["state"].clone());
        request["editBaseline"] = form["editBaseline"].clone();
        if let Some(resolutions) = resolutions {
            request["resolutions"] = resolutions;
        }
        self.post(
            &self.manager,
            "product.timeline",
            "applySurface",
            json!({"surface":"applyProposal", "key":"applyProposal", "mount":{"scope":scope, "proposal":id}, "request":request}),
        )
        .await
    }

    async fn dismiss(&self, user: &User, scope: &Value, id: &Value) -> TestResponse {
        self.post(
            user,
            "product.timeline",
            "proposals:dismiss",
            json!({"scope":scope, "proposal":id}),
        )
        .await
    }

    /// Suggests `state` as the support user and returns the proposal's scope and ID.
    async fn suggest_and_open(&self, state: &Value) -> (Value, Value) {
        self.suggest(&self.support, state).await.assert_ok();
        let mut source = self.page(&self.manager).await[1]["props"]["sources"][0].take();
        (
            source["props"]["scope"].take(),
            source["entries"][0]["id"].take(),
        )
    }

    async fn review_form(&self, scope: &Value, id: &Value) -> Value {
        self.review(&self.manager, scope, id)
            .await
            .assert_ok()
            .json()["result"]["schema"][0]["props"]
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
        self.app
            .scope(async || db::table("filament_proposals").value("status").await)
            .await
            .unwrap()
            .unwrap()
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
async fn applying_changes_only_the_reviewed_values_and_keeps_edits_made_since_the_suggestion() {
    let test = setup().await;
    let case = &test.case;
    let (scope, id) = test.suggest_and_open(&case["suggestion"]).await;
    assert_eq!(test.product().await, (89, 24));

    test.save(values! { stock: case["laterEdit"]["stock"].as_i64().unwrap() })
        .await;
    let form = test.review_form(&scope, &id).await;
    assert_eq!(form["state"], json!({"price":"79", "stock":"30"}));
    assert_eq!(form["baselineState"], json!({"price":"89", "stock":"30"}));

    test.apply(&scope, &id, &form, None)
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
    assert_eq!(test.status().await, "applied");
    let history = test.history().await;
    assert_eq!(history.len(), 1);
    assert_eq!(history[0]["source"], "proposal");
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

    test.apply(&scope, &id, &form, None)
        .await
        .assert_status(409);
    let entry = test.entry(&test.manager).await;
    assert_eq!(entry["status"], "applied");
    assert_eq!(entry["decidedBy"], "Alex");
    assert_eq!(entry["canApply"], false);
}

async fn conflicting_change(during_review: bool) {
    let test = setup().await;
    let (scope, id) = test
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

    let form = test.review_form(&scope, &id).await;
    if during_review {
        test.save(values! { price: 85 }).await;
    }

    let body = test
        .apply(&scope, &id, &form, None)
        .await
        .assert_ok()
        .json();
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
    assert_eq!(test.status().await, "open");

    let resolutions = json!({"price":{"token":conflict[0]["token"], "choice":"draft"}});
    test.apply(&scope, &id, &form, Some(resolutions))
        .await
        .assert_ok();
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
async fn suggesting_viewing_dismissing_and_applying_are_authorized_separately() {
    let test = setup().await;
    assert_eq!(test.page(&test.manager).await[0]["hidden"], true);
    test.suggest(&test.manager, &json!({"price":"1", "stock":"24"}))
        .await
        .assert_status(404);

    let (scope, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    let entry = test.entry(&test.support).await;
    assert_eq!(
        (&entry["canApply"], &entry["canDismiss"]),
        (&json!(false), &json!(false))
    );
    test.review(&test.support, &scope, &id)
        .await
        .assert_status(403);
    test.dismiss(&test.support, &scope, &id)
        .await
        .assert_status(403);
    test.suggest(&test.support, &json!({"price":"89", "stock":"24"}))
        .await
        .assert_ok()
        .assert_json_path("result.errors.price", test.case["unchanged"].clone());

    test.dismiss(&test.manager, &json!("other"), &id)
        .await
        .assert_status(404);
    test.dismiss(&test.manager, &scope, &id)
        .await
        .assert_ok()
        .assert_json_path(
            "notifications.0.title",
            test.case["notifications"]["dismiss"].clone(),
        );
    assert_eq!(test.product().await, (89, 24));
    assert_eq!(test.status().await, "dismissed");
    test.review(&test.manager, &scope, &id)
        .await
        .assert_status(409);
}

#[laravel::test]
async fn shows_suggestions_only_to_people_who_can_view_every_suggested_attribute() {
    let test = setup().await;
    assert_eq!(test.page(&test.lead).await[0]["hidden"], true);
    test.suggest(&test.lead, &json!({"price":"79", "stock":"24"}))
        .await
        .assert_status(404);

    let (scope, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    let entry = test.entry(&test.lead).await;
    assert_eq!(entry["hiddenFields"], 0);
    assert_eq!(entry["fields"].as_array().unwrap().len(), 1);
    assert_eq!(
        (&entry["canApply"], &entry["canDismiss"]),
        (&json!(false), &json!(true))
    );
    test.review(&test.lead, &scope, &id)
        .await
        .assert_status(403);
}

#[test]
#[should_panic(expected = "an action with proposals can't require a read identifier")]
fn rejects_proposals_on_an_action_that_requires_a_read_identifier() {
    let correct = Action::new("correct")
        .schema([TextInput::new("price"), TextInput::new("stock")])
        .handler(correct_product)
        .requires_read_identifier(true)
        .proposals(
            Proposals::new([ProductAttribute::Price, ProductAttribute::Stock])
                .authorize_using(|_: &User, _: Operation, _: &Product| true),
        );
    let _ = Resource::new(Product::query)
        .read_identifier_using(|product: &Product| product.price)
        .actions([&correct]);
}

#[test]
#[should_panic(expected = "proposals require authorize_using()")]
fn requires_authorize_using_for_an_action_with_proposals() {
    let correct = Action::new("correct")
        .schema([TextInput::new("price"), TextInput::new("stock")])
        .handler(correct_product)
        .proposals(Proposals::new([
            ProductAttribute::Price,
            ProductAttribute::Stock,
        ]));
    let _ = Resource::new(Product::query).actions([&correct]);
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

    let (original, changes): (String, String) = test
        .app
        .scope(async || {
            let row = db::table("filament_proposals")
                .select(["original", "changes"])
                .first::<(String, String)>()
                .await?;
            Ok::<_, laravel::Error>(row.unwrap())
        })
        .await
        .unwrap();
    assert_eq!(
        serde_json::from_str::<Value>(&changes).unwrap(),
        json!({"price":"79"})
    );
    assert_eq!(
        serde_json::from_str::<Value>(&original).unwrap(),
        json!({"price":89, "stock":30})
    );
}

#[laravel::test]
async fn keeps_suggestions_within_their_tenant() {
    let mut test = setup_panel(true).await;
    let (north, id) = test
        .suggest_and_open(&json!({"price":"79", "stock":"24"}))
        .await;
    test.review(&test.manager, &north, &id).await.assert_ok();

    test.path = "/tenants/south/product";
    let source = test.page(&test.manager).await[1]["props"]["sources"][0].take();
    let south = &source["props"]["scope"];
    assert!(south.is_string());
    assert_ne!(south, &north);
    assert_eq!(source["entries"], json!([]));
    test.review(&test.manager, south, &id)
        .await
        .assert_status(404);
    test.dismiss(&test.manager, south, &id)
        .await
        .assert_status(404);
    assert_eq!(test.status().await, "open");
}
