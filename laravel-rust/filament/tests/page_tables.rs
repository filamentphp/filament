//! Stats that read the query of the table on their page.
#![cfg(feature = "database")]

use crate::common;

use filament::forms::Form;
use filament::props::Prop;
use filament::resources::filters::SelectFilter;
use filament::resources::pages::{ListRecords, ListTab};
use filament::resources::{Attribute, RecordList, Resource};
use filament::schemas::{Section, Stat};
use filament::tables::TextColumn;
use filament::{Context, Page, Panel};
use laravel::Application;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::model::{Users, model};
use laravel::testing::prelude::*;
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/page_tables");

#[model]
struct Order {
    id: u64,
    number: String,
    status: String,
    total: i64,
    hidden: bool,
}

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: i64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

fn cases() -> Value {
    serde_json::from_str(include_str!("../../../conformance/page-tables.json")).expect("cases")
}

fn member() -> User {
    User {
        id: 1,
        email: "member@example.com".to_owned(),
        ..User::default()
    }
}

fn orders() -> Resource<Order, User> {
    Resource::new(Order::query)
        .attributes([
            Attribute::new(Order::number),
            Attribute::new(Order::status),
            Attribute::new(Order::total),
        ])
        .list(
            RecordList::new()
                .filter(Order::hidden.eq(false))
                .filters([SelectFilter::new(Order::status)
                    .options([("shipped", "Shipped"), ("new", "New")])])
                .paginated([1]),
        )
        .table(|table| {
            table.columns([
                TextColumn::new(Order::number)
                    .searchable(true)
                    .searchable_is_individual(true),
                TextColumn::new(Order::status),
                TextColumn::new(Order::total).sortable(true),
            ])
        })
}

fn order_count(label: &str) -> Stat {
    Stat::new(label, |context: Context| async move {
        context.page_table_query::<Order>().await?.count().await
    })
}

fn list_app() -> Application {
    let orders = orders();
    let list = ListRecords::route("/").tabs([
        ("all", ListTab::new()),
        ("large", ListTab::new().filter(Order::total.ge(100))),
    ]);
    let table = list.get_table(&orders);
    let list = list.content((
        order_count("Orders"),
        Stat::new("Revenue", |context: Context| async move {
            let revenue = context
                .page_table_query::<Order>()
                .await?
                .sum::<i64>(Order::total)
                .await?;
            Ok(revenue.unwrap_or_default())
        }),
        Stat::new("Everyone", |context: Context| async move {
            context.new_query::<Order>()?.count().await
        }),
        table,
    ));
    app([Panel::new("admin").resources([orders.pages([("index", list)])])])
}

fn app(panels: impl IntoIterator<Item = Panel> + 'static) -> Application {
    common::configure(panels)
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create()
}

async fn seed() -> laravel::Result<()> {
    for order in cases()["orders"].as_array().expect("orders") {
        db::table("orders")
            .insert(values! {
                id: order["id"].as_u64().expect("key"),
                number: order["number"].as_str().expect("number"),
                status: order["status"].as_str().expect("status"),
                total: order["total"].as_i64().expect("total"),
                hidden: order["hidden"].as_bool().expect("hidden"),
            })
            .await?;
    }
    Ok(())
}

async fn methods_url(app: &Application) -> String {
    app.get("/admin/orders")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]["methodsUrl"]
        .as_str()
        .expect("methods URL")
        .to_owned()
}

#[laravel::test]
async fn the_first_render_shows_the_page_table_stats() {
    let cases = cases();
    let app = list_app();
    app.scope(seed).await.expect("seed orders");
    let page = app
        .get("/admin/orders")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = page["props"]["page"]["schema"].as_array().expect("schema");

    let values: Vec<&Value> = schema[..3]
        .iter()
        .map(|node| &node["props"]["value"])
        .collect();
    assert_eq!(
        Value::from(values.into_iter().cloned().collect::<Vec<_>>()),
        cases["initial"]["values"]
    );
    assert_eq!(schema[0]["pageState"], cases["initial"]["pageState"]);
    assert_eq!(schema[1]["pageState"], cases["initial"]["pageState"]);
    assert!(schema[2].get("pageState").is_none());
}

#[laravel::test]
async fn page_table_stats_refresh_with_the_state_the_table_sends() {
    let cases = cases();
    let app = list_app();
    app.scope(seed).await.expect("seed orders");
    let url = methods_url(&app).await;
    let table = cases["table"].as_str().expect("table");

    for case in cases["cases"].as_array().expect("cases") {
        let response = app
            .post(&url)
            .acting_as(&member())
            .json(json!({
                "component": cases["stats"][0],
                "method": "filament:refresh",
                "arguments": {"components": cases["stats"]},
                "pageTables": {table: case["table"]},
            }))
            .await
            .assert_ok()
            .json();
        let results = response["result"].as_array().expect("results");
        let name = &case["name"];

        if let Some(status) = case.get("status") {
            let statuses: Vec<&Value> = results.iter().map(|result| &result["status"]).collect();
            assert_eq!(statuses, [status, status], "{name}");
            // Batched results carry no validation errors, so refresh one stat on its own.
            if let Some(field) = case.get("errorField") {
                let errors = app
                    .post(&url)
                    .acting_as(&member())
                    .json(json!({
                        "component": cases["stats"][0],
                        "method": "filament:refresh",
                        "pageTables": {table: case["table"]},
                    }))
                    .await
                    .assert_status(422)
                    .json()["errors"]
                    .take();
                let fields: Vec<&String> = errors.as_object().expect("errors").keys().collect();
                assert_eq!(fields, [field.as_str().expect("field")], "{name}");
            }
            continue;
        }
        let values: Vec<Value> = results
            .iter()
            .map(|result| result["result"]["props"]["value"].clone())
            .collect();
        assert_eq!(Value::from(values), case["values"], "{name}");
    }
}

#[laravel::test]
async fn a_component_that_neither_reads_page_state_nor_polls_does_not_refresh() {
    let cases = cases();
    let app = list_app();
    app.scope(seed).await.expect("seed orders");
    let url = methods_url(&app).await;

    app.post(&url)
        .acting_as(&member())
        .json(json!({
            "component": cases["unrelated"],
            "method": "filament:refresh",
            "pageTables": {cases["table"].as_str().expect("table"): {}},
        }))
        .await
        .assert_not_found();
}

fn reports_app(stat: Stat) -> Application {
    let orders = orders();
    let page = Page::new("overview").content((
        stat,
        orders.get_table().key("first"),
        orders.get_table().key("second"),
    ));
    app([Panel::new("reports").resources([orders]).pages([page])])
}

#[laravel::test]
async fn a_page_with_several_tables_needs_the_key_of_the_table_to_read() {
    let app = reports_app(order_count("Orders"));
    app.scope(seed).await.expect("seed orders");

    app.get("/reports/overview")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await
        .assert_status(500)
        .assert_see("The page has several tables. Pass the key of the table to read.");
}

#[laravel::test]
async fn a_named_table_is_read_when_the_page_has_several() {
    let app = reports_app(Stat::new("Orders", |context: Context| async move {
        context
            .page_table_query_for::<Order>("second")
            .await?
            .count()
            .await
    }));
    app.scope(seed).await.expect("seed orders");

    let response = app
        .post("/reports/overview")
        .acting_as(&member())
        .json(json!({
            "component": "orders::stat",
            "method": "filament:refresh",
            "pageTables": {
                "first": {"search": "A-"},
                "second": {"filters": {"status": "new"}},
            },
        }))
        .await
        .assert_ok()
        .json();
    assert_eq!(response["result"]["props"]["value"], "1");
    assert_eq!(
        response["result"]["pageState"],
        json!(["pageTables.second"])
    );
}

#[laravel::test]
async fn the_first_render_reads_the_filters_the_table_restores_from_the_session() {
    let orders = orders();
    let table = orders.get_table().persist_filters_in_session(true);
    let page = Page::new("overview").content((order_count("Orders"), table));
    let app = app([Panel::new("reports").resources([orders]).pages([page])]);
    app.scope(seed).await.expect("seed orders");
    let first = app
        .get("/reports/overview")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await;
    first.assert_ok();
    let key = first.json()["props"]["page"]["schema"][1]["key"]
        .as_str()
        .expect("table key")
        .to_owned();

    let session = app
        .post("/reports/overview")
        .acting_as(&member())
        .with_cookies_from(&first)
        .json(common::call(
            &key,
            "getRecords",
            json!({"filters": {"status": "new"}, "page": 1, "perPage": 1, "direction": "asc"}),
            json!({}),
        ))
        .await;
    session.assert_ok();
    let page = app
        .get("/reports/overview")
        .acting_as(&member())
        .with_cookies_from(&session)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    assert_eq!(page["props"]["page"]["schema"][0]["props"]["value"], "1");
}

#[laravel::test]
async fn a_stat_inside_a_form_cannot_read_the_page_table() {
    let orders = orders();
    let page = Page::new("overview").content((
        Form::new("settings").schema([order_count("Orders")]),
        orders.get_table(),
    ));
    let app = app([Panel::new("reports").resources([orders]).pages([page])]);
    app.scope(seed).await.expect("seed orders");

    let response = app
        .get("/reports/overview")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await;
    response.assert_status(500);
    let text = response.text();
    assert!(
        text.contains("Only components outside forms and modals can read the page table."),
        "{text}"
    );
}

#[laravel::test]
async fn a_component_that_contains_the_table_cannot_read_it() {
    let orders = orders();
    let page = Page::new("overview").content([Section::new("Orders")
        .key("summary")
        .description(|context: Context| async move {
            let count = context.page_table_query::<Order>().await?.count().await?;
            Ok(format!("{count} orders"))
        })
        .schema([orders.get_table()])]);
    let app = app([Panel::new("reports").resources([orders]).pages([page])]);
    app.scope(seed).await.expect("seed orders");

    let response = app
        .get("/reports/overview")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await;
    response.assert_status(500);
    let text = response.text();
    assert!(
        text.contains("The page table can")
            && text.contains("t be read by the table or a component that contains it."),
        "{text}"
    );
}

#[laravel::test]
async fn a_keyless_stat_cannot_refresh_a_section_that_contains_its_table() {
    let orders = orders();
    let page =
        Page::new("overview").content([Section::new("Orders").key("summary").schema((
            Stat::new(
                |_: Context| async { Ok("Matching orders".to_owned()) },
                |context: Context| async move {
                    context.page_table_query::<Order>().await?.count().await
                },
            ),
            orders.get_table(),
        ))]);
    let app = app([Panel::new("reports").resources([orders]).pages([page])]);
    app.scope(seed).await.expect("seed orders");

    app.get("/reports/overview")
        .acting_as(&member())
        .header("X-Inertia", "true")
        .await
        .assert_status(500)
        .assert_see("A component that reads the page table needs a key.");
}

#[laravel::test]
async fn reading_a_hidden_table_fails_with_a_404() {
    for hidden in [
        Prop::fixed(true),
        Prop::from(|_: Context| async { Ok(true) }),
    ] {
        let orders = orders();
        let page = Page::new("overview")
            .content((order_count("Orders"), orders.get_table().hidden(hidden)));
        let app = app([Panel::new("reports").resources([orders]).pages([page])]);
        app.scope(seed).await.expect("seed orders");

        app.get("/reports/overview")
            .acting_as(&member())
            .header("X-Inertia", "true")
            .await
            .assert_not_found();
    }
}

#[laravel::test]
async fn visibility_callbacks_cannot_read_the_page_table() {
    for stat in [
        Stat::new("Orders", 1)
            .key("summary")
            .visible(|context: Context| async move {
                Ok(context.page_table_query::<Order>().await?.count().await? > 0)
            }),
        Stat::new("No orders", 0)
            .key("empty")
            .hidden(|context: Context| async move {
                Ok(context.page_table_query::<Order>().await?.count().await? > 0)
            }),
    ] {
        let orders = orders();
        let page = Page::new("overview").content((stat, orders.get_table()));
        let app = app([Panel::new("reports").resources([orders]).pages([page])]);
        app.scope(seed).await.expect("seed orders");

        app.get("/reports/overview")
            .acting_as(&member())
            .header("X-Inertia", "true")
            .await
            .assert_status(500)
            .assert_see("not in schema or visibility callbacks.");
    }
}
