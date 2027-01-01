//! Number constraints compare stored values, related values and aggregates at full precision.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::query_builder::{
    Constraint, ContainsOperator, IsFilledOperator, NumberConstraint, Operator, TextConstraint,
};
use filament::resources::filters::QueryBuilder;
use filament::resources::{Attribute, RecordList, Resource};
use filament::tables::{Table, TextColumn};
use filament::{Attributes, Page, Panel};
use laravel::auth::Access;
use laravel::db::{self, Builder, values};
use laravel::model::{HasMany, model};
use laravel::numeric::Decimal;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::{Application, Enum};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

db::migrations!(fn number_orders = "tests/fixtures/number_constraints");

#[model(table = "number_orders")]
struct NumberOrder {
    id: u64,
    total: Option<Decimal>,
    items: Option<i64>,
    #[has_many]
    lines: HasMany<NumberOrderLine>,
}

#[model(table = "number_order_lines")]
struct NumberOrderLine {
    id: u64,
    number_order_id: u64,
    amount: Decimal,
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum LineAttribute {
    Amount,
}

impl Attributes for LineAttribute {
    fn attribute(self) -> filament::Attribute {
        filament::Attribute::new("lines.amount").authorize_view(Access::deny_as_not_found())
    }
}

fn app(panels: impl IntoIterator<Item = Panel> + 'static) -> Application {
    common::configure(panels)
        .with_migrations(number_orders())
        .create()
}

async fn seed() -> laravel::Result<()> {
    for (id, total, items) in [
        (1, Some("99.999"), Some(1)),
        (2, Some("100"), Some(3)),
        (3, Some("250.5"), Some(4)),
        (4, Some("500"), Some(2)),
        (5, Some("500.001"), Some(9)),
        (6, None, None),
    ] {
        db::table("number_orders")
            .insert(values! {
                id: id,
                total: total.map(str::parse::<Decimal>).transpose()?,
                items: items,
            })
            .await?;
    }
    // Order 1 averages 1.3333…, which rounds to 1.33 at two decimal places. Order 2 averages
    // exactly 1.33.
    for (order, amount) in [
        (1, "1"),
        (1, "1"),
        (1, "2"),
        (2, "1.33"),
        (3, "0.004"),
        (3, "0.004"),
    ] {
        db::table("number_order_lines")
            .insert(values! {number_order_id: order, amount: amount.parse::<Decimal>()?})
            .await?;
    }
    Ok(())
}

fn group(constraint: &str, operator: &str, settings: Value) -> Value {
    let mut rule = json!({"constraint": constraint, "operator": operator});
    if settings != json!({}) {
        rule["settings"] = settings;
    }
    json!({"boolean": "and", "rules": [rule]})
}

fn orders() -> Resource<NumberOrder, ()> {
    Resource::new(NumberOrder::query)
        .attributes([
            Attribute::new(NumberOrder::total),
            Attribute::new(NumberOrder::items),
        ])
        .list(RecordList::new().filters([QueryBuilder::new().constraints([
            NumberConstraint::new(NumberOrder::total).nullable(true),
            NumberConstraint::new(NumberOrder::items).integer(true),
        ])]))
}

async fn matching(
    orders: &Resource<NumberOrder, ()>,
    constraint: &str,
    operator: &str,
    settings: Value,
) -> laravel::Result<Vec<u64>> {
    let page = orders
        .paginate(&())
        .filter("queryBuilder", group(constraint, operator, settings))
        .await?;
    Ok(page.items().iter().map(|record| record.key).collect())
}

/// Reads the keys of the records that one rule matches on the `orders` table of `/admin/settings`.
async fn read(
    app: &Application,
    constraint: &str,
    operator: &str,
    settings: Value,
) -> TestResponse {
    app.post(common::PAGE)
        .json(common::call(
            "orders",
            "getRecords",
            json!({"filters": {"queryBuilder": group(constraint, operator, settings)}}),
            json!({}),
        ))
        .await
}

fn keys(response: &TestResponse) -> Vec<String> {
    let response = response.assert_ok().json();
    response["result"]["records"]
        .as_array()
        .expect("records")
        .iter()
        .map(|record| match &record["key"] {
            Value::String(key) => key.clone(),
            key => key.to_string(),
        })
        .collect()
}

#[laravel::test]
async fn number_constraints_compare_each_end_of_a_range_inclusively_and_leave_blank_numbers_out()
-> laravel::Result<()> {
    let app = app([]);
    app.scope(async || {
        seed().await?;
        let orders = orders();
        for (operator, settings, expected) in [
            ("isMin", json!({"number": 100}), vec![2, 3, 4, 5]),
            ("isMin.inverse", json!({"number": 100}), vec![1]),
            ("isMax", json!({"number": 500}), vec![1, 2, 3, 4]),
            ("isMax.inverse", json!({"number": 500}), vec![5]),
            ("isBetween", json!({"from": 100, "to": 500}), vec![2, 3, 4]),
            (
                "isBetween.inverse",
                json!({"from": 100, "to": 500}),
                vec![1, 5],
            ),
            ("isBetween", json!({"from": 250.5, "to": 250.5}), vec![3]),
            ("equals", json!({"number": 250.5}), vec![3]),
            ("equals.inverse", json!({"number": 250.5}), vec![1, 2, 4, 5]),
            // Three decimal places separate these from the range's ends.
            ("isMax", json!({"number": 99.999}), vec![1]),
            ("isMin", json!({"number": 500.001}), vec![5]),
            ("isFilled.inverse", json!({}), vec![6]),
            ("isFilled", json!({}), vec![1, 2, 3, 4, 5]),
        ] {
            assert_eq!(
                matching(&orders, "total", operator, settings).await?,
                expected,
                "{operator}"
            );
        }
        assert_eq!(
            matching(&orders, "items", "isBetween", json!({"from": 2, "to": 4})).await?,
            vec![2, 3, 4]
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn number_constraints_reject_missing_numbers_decimals_for_integers_and_reversed_ranges() {
    let table = Table::new()
        .key("orders")
        .query(NumberOrder::query())
        .columns([
            TextColumn::new(NumberOrder::total),
            TextColumn::new(NumberOrder::items),
        ])
        .filters([QueryBuilder::new().constraints([
            NumberConstraint::new(NumberOrder::total),
            NumberConstraint::new(NumberOrder::items).integer(true),
        ])]);
    let app = app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    for (constraint, operator, settings, field) in [
        ("total", "isMin", json!({"number": "a lot"}), "number"),
        ("total", "equals", json!({"number": null}), "number"),
        ("items", "isMax", json!({"number": 2.5}), "number"),
        ("total", "isBetween", json!({"from": 500, "to": 100}), "to"),
    ] {
        read(&app, constraint, operator, settings)
            .await
            .assert_status(422)
            .assert_invalid(&[
                format!("arguments.filters.queryBuilder.rules.0.settings.{field}").as_str(),
            ]);
    }
    read(
        &app,
        "total",
        "isBetween",
        json!({"from": 1000.5, "to": 1000.25}),
    )
    .await
    .assert_status(422)
    .assert_invalid_messages(&[(
        "arguments.filters.queryBuilder.rules.0.settings.to",
        "Enter a number greater than or equal to 1,000.5.",
    )]);
}

#[laravel::test]
async fn number_constraints_compare_related_values_aggregates_and_counts_at_full_precision()
-> laravel::Result<()> {
    let table = Table::new()
        .key("orders")
        .query(NumberOrder::query())
        .relationships([NumberOrder::lines])
        .columns([
            TextColumn::new("lines.amount"),
            TextColumn::new("lines_count").counts(NumberOrder::lines),
        ])
        .filters([QueryBuilder::new().constraints([
            NumberConstraint::new("amount")
                .attribute("lines.amount")
                .label("Line amount"),
            NumberConstraint::new("lines_count")
                .label("Lines")
                .integer(true),
        ])]);
    let app = app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    app.scope(async || {
        seed().await?;
        // Rounding aggregates to two decimal places would also match order 1 here.
        for (constraint, operator, settings, expected) in [
            (
                "amount",
                "isMax",
                json!({"number": 1.333, "aggregate": "avg"}),
                vec!["2", "3"],
            ),
            (
                "amount",
                "isMin",
                json!({"number": 1.3334, "aggregate": "avg"}),
                vec![],
            ),
            (
                "amount",
                "equals",
                json!({"number": 0.008, "aggregate": "sum"}),
                vec!["3"],
            ),
            (
                "amount",
                "isMax",
                json!({"number": 0.01, "aggregate": "max"}),
                vec!["3"],
            ),
            (
                "amount",
                "isBetween",
                json!({"from": 1, "to": 1.33, "aggregate": "min"}),
                vec!["1", "2"],
            ),
            // Without an aggregate, any related record can match.
            ("amount", "equals", json!({"number": 2}), vec!["1"]),
            ("amount", "isMin", json!({"number": 10}), vec![]),
            (
                "lines_count",
                "isMax.inverse",
                json!({"number": 2}),
                vec!["1"],
            ),
            (
                "lines_count",
                "equals",
                json!({"number": 0}),
                vec!["4", "5", "6"],
            ),
        ] {
            assert_eq!(
                keys(&read(&app, constraint, operator, settings.clone()).await),
                expected,
                "{constraint} {operator} {settings}"
            );
        }
        read(&app, "lines_count", "equals", json!({"number": 1.5}))
            .await
            .assert_status(422)
            .assert_invalid(&["arguments.filters.queryBuilder.rules.0.settings.number"]);
        // A count has one value per record, so it has no aggregates or blank numbers.
        read(
            &app,
            "lines_count",
            "isMin",
            json!({"number": 1, "aggregate": "sum"}),
        )
        .await
        .assert_status(422);
        read(&app, "amount", "isFilled", json!({}))
            .await
            .assert_status(422);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn number_constraints_on_related_values_leave_out_operators_that_read_a_column()
-> laravel::Result<()> {
    let table = Table::new()
        .key("orders")
        .query(NumberOrder::query())
        .relationships([NumberOrder::lines])
        .columns([TextColumn::new("lines.amount")])
        .filters([QueryBuilder::new().constraints([
            NumberConstraint::new("amount")
                .attribute("lines.amount")
                .push_operators([
                    IsFilledOperator::new(),
                    ContainsOperator::new(),
                    Operator::new("hasFourItems").base_query(
                        |_, query: Builder<NumberOrder>, _| query.filter(NumberOrder::items.eq(4)),
                    ),
                ]),
            // Only number constraints compare related values, even with a base query.
            TextConstraint::new("title")
                .attribute("lines.amount")
                .push_operators([Operator::new("hasFourItems").base_query(
                    |_, query: Builder<NumberOrder>, _| query.filter(NumberOrder::items.eq(4)),
                )]),
        ])]);
    let app = app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    app.scope(async || {
        seed().await?;
        assert_eq!(
            keys(&read(&app, "amount", "hasFourItems", json!({})).await),
            vec!["3"]
        );
        for (constraint, operator, settings) in [
            ("amount", "isFilled", json!({})),
            ("amount", "contains", json!({"text": "1"})),
            ("title", "hasFourItems", json!({})),
        ] {
            read(&app, constraint, operator, settings)
                .await
                .assert_status(422);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn query_builder_infers_number_constraints_except_the_key_and_rejects_related_values_the_caller_may_not_read()
-> laravel::Result<()> {
    let table = |key: &'static str, filter: QueryBuilder| {
        Table::new()
            .key(key)
            .query(NumberOrder::query())
            .relationships([NumberOrder::lines])
            .columns([
                TextColumn::new(NumberOrder::id),
                TextColumn::new(NumberOrder::total),
                TextColumn::new(NumberOrder::items),
                TextColumn::new("lines_count").counts(NumberOrder::lines),
                TextColumn::from_attribute(LineAttribute::Amount),
            ])
            .filters([filter])
    };
    let explicit = QueryBuilder::new()
        .constraints([NumberConstraint::new("amount").attribute("lines.amount")]);
    let app = app([Panel::new("admin").pages([Page::new("settings").content([
        table("orders", QueryBuilder::new()),
        table("explicit", explicit),
    ])])]);
    app.scope(async || {
        seed().await?;
        for (constraint, operator, settings, expected) in [
            ("total", "isMin", json!({"number": 500}), vec!["4", "5"]),
            ("lines_count", "isMin", json!({"number": 1}), vec!["1", "2", "3"]),
            ("total", "isFilled.inverse", json!({}), vec!["6"]),
        ] {
            assert_eq!(
                keys(&read(&app, constraint, operator, settings).await),
                expected,
                "{constraint} {operator}"
            );
        }
        read(&app, "items", "equals", json!({"number": 2.5}))
            .await
            .assert_status(422)
            .assert_invalid(&["arguments.filters.queryBuilder.rules.0.settings.number"]);
        read(&app, "lines_count", "isFilled", json!({}))
            .await
            .assert_status(422);
        read(&app, "lines.amount", "isMin", json!({"number": 1}))
            .await
            .assert_status(422);
        read(&app, "id", "isMin", json!({"number": 1}))
            .await
            .assert_status(422);
        app.post(common::PAGE)
            .json(common::call(
                "explicit",
                "getRecords",
                json!({"filters": {"queryBuilder": group("amount", "isMin", json!({"number": 1}))}}),
                json!({}),
            ))
            .await
            .assert_status(422);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn number_constraints_describe_validated_numbers_to_records_providers_and_format_summaries() {
    let selections = Arc::new(Mutex::new(Vec::new()));
    let seen = selections.clone();
    let constraints: [Constraint; 1] = [NumberConstraint::new("total")];
    let table = Table::new()
        .key("orders")
        .columns([TextColumn::new("total")])
        .filters([QueryBuilder::new().constraints(constraints)])
        .records(move |_, options| {
            seen.lock().unwrap().push(
                options
                    .filters
                    .get("queryBuilder")
                    .map(|group| group["rules"].clone()),
            );
            async { Ok(Vec::new()) }
        });
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([table])])]);
    let request = common::call(
        "orders",
        "getRecords",
        json!({"filters": {"queryBuilder": {"boolean": "or", "rules": [
            {"constraint": "total", "operator": "isBetween", "settings": {"from": 1000, "to": 2500.125}},
            {"constraint": "total", "operator": "isMax.inverse", "settings": {"number": 0.1}}
        ]}}}),
        json!({}),
    );
    app.post(common::PAGE)
        .json(request.clone())
        .await
        .assert_ok()
        .assert_json_path(
            "result.filterIndicators.0.label",
            "Total is between 1,000 and 2,500.125 or Total is greater than 0.1",
        );
    assert_eq!(
        selections.lock().unwrap()[0].clone().unwrap(),
        json!([
            {"constraint": "total", "attribute": "total", "operator": "isBetween", "settings": {"from": "1000", "to": "2500.125"}},
            {"constraint": "total", "attribute": "total", "operator": "isMax.inverse", "settings": {"number": "0.1"}}
        ])
    );

    app.post(common::PAGE)
        .header("X-Locale", "ar")
        .json(request)
        .await
        .assert_ok()
        .assert_json_path(
            "result.filterIndicators.0.label",
            "Total بين 1,000 و2,500.125 أو Total أكبر من 0.1",
        );
}
