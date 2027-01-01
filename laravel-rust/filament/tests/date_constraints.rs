//! Date constraints compare half-open ranges in the constraint's time zone and describe them to records providers.

use crate::common;

use std::sync::{Arc, Mutex};

use filament::query_builder::{Constraint, DateConstraint, IsAfterOperator, IsMonthOperator};
use filament::resources::filters::QueryBuilder;
use filament::resources::{Attribute, RecordList, Resource};
use filament::tables::{Table, TextColumn};
use filament::{Page, Panel};
use laravel::db::{self, values};
use laravel::model::model;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::{Date, DateTime};
use laravel::time::tz::TimeZone;
use serde_json::{Value, json};

db::migrations!(fn date_orders = "tests/fixtures/date_constraints");

#[model(table = "date_orders")]
struct DateOrder {
    id: u64,
    reference: Option<String>,
    placed_on: Option<Date>,
    placed_at: Option<Timestamp>,
    placed_local: Option<DateTime>,
}

const NOW: &str = "2026-03-31T10:30:45Z";

fn app() -> laravel::Application {
    common::configure([])
        .with_migrations(date_orders())
        .create()
}

// DST starts in Chisinau on 29 March 2026, so February is UTC+2 and the end of March UTC+3.
async fn seed(app: &laravel::Application) -> laravel::Result<()> {
    app.travel_to(NOW.parse::<Timestamp>()?);
    for (id, placed_on, placed_at) in [
        (1, Some("2026-02-27"), Some("2026-02-28T21:59:59Z")),
        (2, Some("2026-02-28"), Some("2026-02-28T22:00:00Z")),
        (3, Some("2026-03-01"), Some("2026-03-01T21:59:59Z")),
        (4, Some("2026-03-02"), Some("2026-03-01T22:00:00Z")),
        (5, None, None),
        (6, Some("2025-12-31"), Some("2026-03-31T07:31:00Z")),
    ] {
        let placed_at = placed_at.map(str::parse::<Timestamp>).transpose()?;
        db::table("date_orders")
            .insert(values! {
                id: id,
                placed_on: placed_on.map(str::parse::<Date>).transpose()?,
                placed_at: placed_at,
                // The same instant as a UTC wall time without an offset.
                placed_local: placed_at.map(|instant| TimeZone::UTC.to_datetime(instant)),
            })
            .await?;
    }
    Ok(())
}

fn orders(constraints: Option<Vec<Constraint<()>>>) -> Resource<DateOrder, ()> {
    let filter = match constraints {
        Some(constraints) => QueryBuilder::new().constraints(constraints),
        None => QueryBuilder::new(),
    };
    Resource::new(DateOrder::query)
        .attributes([
            Attribute::new(DateOrder::reference),
            Attribute::new(DateOrder::placed_on),
            Attribute::new(DateOrder::placed_at),
        ])
        .list(RecordList::new().filters([filter]))
}

fn explicit() -> Resource<DateOrder, ()> {
    orders(Some(vec![
        DateConstraint::new("placed_on").nullable(true),
        DateConstraint::new("placed_at")
            .time(true)
            .timezone("Europe/Chisinau"),
    ]))
}

async fn matching(
    orders: &Resource<DateOrder, ()>,
    constraint: &str,
    operator: &str,
    settings: Value,
) -> laravel::Result<Vec<u64>> {
    let group = json!({"boolean":"and","rules":[
        {"constraint":constraint,"operator":operator,"settings":settings}
    ]});
    let page = orders.paginate(&()).filter("queryBuilder", group).await?;
    Ok(page.items().iter().map(|record| record.key).collect())
}

#[laravel::test]
async fn date_constraints_compare_calendar_dates_inclusively_and_leave_blank_dates_out()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed(&app).await?;
        let orders = explicit();
        for (operator, settings, expected) in [
            ("isAfter", json!({"date":"2026-03-01"}), vec![3, 4]),
            (
                "isAfter.inverse",
                json!({"date":"2026-03-01"}),
                vec![1, 2, 6],
            ),
            ("isBefore", json!({"date":"2026-02-28"}), vec![1, 2, 6]),
            ("isBefore.inverse", json!({"date":"2026-02-28"}), vec![3, 4]),
            ("isDate", json!({"date":"2026-02-28"}), vec![2]),
            (
                "isDate.inverse",
                json!({"date":"2026-02-28"}),
                vec![1, 3, 4, 6],
            ),
            ("isMonth", json!({"month":"2"}), vec![1, 2]),
            ("isMonth.inverse", json!({"month":"2"}), vec![3, 4, 6]),
            ("isYear", json!({"year":"2025"}), vec![6]),
            ("isYear.inverse", json!({"year":2025}), vec![1, 2, 3, 4]),
            ("isFilled.inverse", json!({}), vec![5]),
            ("isFilled", json!({}), vec![1, 2, 3, 4, 6]),
        ] {
            assert_eq!(
                matching(&orders, "placed_on", operator, settings).await?,
                expected,
                "{operator}"
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn date_constraints_use_day_boundaries_in_the_constraint_time_zone_for_times()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed(&app).await?;
        let orders = explicit();
        // 1 March in Chisinau runs from 22:00 UTC on 28 February to 22:00 UTC on 1 March.
        for (operator, settings, expected) in [
            ("isDate", json!({"date":"2026-03-01"}), vec![2, 3]),
            ("isYear", json!({"year":2026}), vec![1, 2, 3, 4, 6]),
            (
                "isAfter",
                json!({"date":"2026-03-01T00:00:00"}),
                vec![2, 3, 4, 6],
            ),
            // Picker values are local times. The selected second is included.
            (
                "isBefore",
                json!({"date":"2026-03-01T23:59:59"}),
                vec![1, 2, 3],
            ),
            (
                "isBefore",
                json!({"date":"2026-03-02T00:00:00"}),
                vec![1, 2, 3, 4],
            ),
        ] {
            assert_eq!(
                matching(&orders, "placed_at", operator, settings).await?,
                expected,
                "{operator}"
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn date_constraints_resolve_rolling_windows_without_skipping_short_months()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed(&app).await?;
        let orders = explicit();
        let custom = |unit: &str, value: Value| {
            json!({"mode":"relative","preset":"custom","tense":"past","relative_value":value,"relative_unit":unit})
        };
        // One month before 31 March is 28 February, not 3 March.
        for (constraint, operator, settings, expected) in [
            ("placed_on", "isAfter", json!({"mode":"relative","preset":"past_month"}), vec![2, 3, 4]),
            ("placed_on", "isAfter", custom("month", json!("1")), vec![2, 3, 4]),
            ("placed_on", "isBefore", json!({"mode":"relative","preset":"this_year"}), vec![6]),
            // It is 13:30:45 in Chisinau, so the past three hours start at 07:30:45 UTC.
            ("placed_at", "isAfter", custom("hour", json!(3)), vec![6]),
            ("placed_at", "isAfter", json!({"mode":"relative","preset":"today"}), vec![6]),
        ] {
            assert_eq!(
                matching(&orders, constraint, operator, settings).await?,
                expected,
                "{operator}"
            );
        }
        for (operator, settings) in [
            ("isAfter", json!({"mode":"relative","preset":"past_hour"})),
            ("isAfter", custom("hour", json!(1))),
            ("isAfter", custom("year", json!(3000))),
            ("isAfter", custom("year", json!(i64::MAX))),
            ("isYear", json!({"year":10_000})),
        ] {
            assert!(
                matching(&orders, "placed_on", operator, settings.clone())
                    .await
                    .is_err(),
                "{settings}"
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn date_constraints_bind_civil_times_for_a_typed_civil_column_on_an_untyped_attribute()
-> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed(&app).await?;
        // The attribute is declared by name, so only the constraint's typed column is civil.
        let orders = Resource::new(DateOrder::query)
            .attributes([Attribute::new("placed_local")])
            .list(
                RecordList::new().filters([QueryBuilder::new().constraints([
                    DateConstraint::new(DateOrder::placed_local)
                        .time(true)
                        .timezone("Europe/Chisinau"),
                ])]),
            );
        // 1 March in Chisinau runs from 22:00 UTC on 28 February to 22:00 UTC on 1 March.
        for (operator, settings, expected) in [
            ("isDate", json!({"date":"2026-03-01"}), vec![2, 3]),
            (
                "isAfter",
                json!({"date":"2026-03-01T00:00:00"}),
                vec![2, 3, 4, 6],
            ),
        ] {
            assert_eq!(
                matching(&orders, "placed_local", operator, settings).await?,
                expected,
                "{operator}"
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn date_operators_with_custom_labels_keep_their_dates_in_summaries() {
    let table = Table::new()
        .key("orders")
        .columns([TextColumn::new("placed_on")])
        .filters([
            QueryBuilder::new().constraints([DateConstraint::new("placed_on").push_operators([
                IsAfterOperator::new().label("Since"),
                IsMonthOperator::new().label("In"),
            ])]),
        ])
        .records(|_, _| async { Ok(Vec::new()) });
    let app = common::app([Panel::new("admin").pages([Page::new("settings").content([table])])]);
    let rules = json!([
        {"constraint":"placed_on","operator":"isAfter","settings":{"date":"2026-03-01"}},
        {"constraint":"placed_on","operator":"isMonth","settings":{"month":"2"}}
    ]);
    app.post(common::PAGE)
        .json(common::call(
            "orders",
            "getRecords",
            json!({"filters":{"queryBuilder":{"boolean":"and","rules":rules}}}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.filterIndicators.0.label",
            "Placed on since Mar 1, 2026 and Placed on in February",
        );
}

#[laravel::test]
async fn date_constraints_describe_rules_to_records_providers_as_ranges_and_months() {
    let selections = Arc::new(Mutex::new(Vec::new()));
    let seen = selections.clone();
    let table = Table::new()
        .key("orders")
        .columns([TextColumn::new("placed_on"), TextColumn::new("placed_at")])
        .filters([QueryBuilder::new().constraints([
            DateConstraint::new("placed_on"),
            DateConstraint::new("placed_at")
                .time(true)
                .timezone("Europe/Chisinau"),
        ])])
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
    app.travel_to(NOW.parse::<Timestamp>().unwrap());
    let rules = json!([
        {"constraint":"placed_at","operator":"isDate","settings":{"date":"2026-03-01"}},
        {"constraint":"placed_on","operator":"isBefore.inverse","settings":{"mode":"relative","preset":"past_month"}},
        {"constraint":"placed_on","operator":"isMonth","settings":{"month":"2"}},
        {"constraint":"placed_at","operator":"isAfter","settings":{"mode":"relative","preset":"past_hour"}}
    ]);
    let request = |rules: Value| {
        common::call(
            "orders",
            "getRecords",
            json!({"filters":{"queryBuilder":{"boolean":"or","rules":rules}}}),
            json!({}),
        )
    };
    app.post(common::PAGE)
        .json(request(rules.clone()))
        .await
        .assert_ok()
        .assert_json_path(
            "result.filterIndicators.0.label",
            "Placed at is Mar 1, 2026 or Placed on is not before Feb 28, 2026 or Placed on is February or Placed at is after Tue, Mar 31, 2026 12:30:45",
        )
        .assert_json_path("result.appliedFilters.queryBuilder.rules.1", rules[1].clone());
    let described = selections.lock().unwrap()[0].clone().unwrap();
    let described: Vec<_> = described
        .as_array()
        .unwrap()
        .iter()
        .map(|rule| {
            let mut rule = rule.clone();
            rule.as_object_mut().unwrap().remove("settings");
            rule
        })
        .collect();
    assert_eq!(
        json!(described),
        json!([
            {"constraint":"placed_at","attribute":"placed_at","operator":"isDate","range":{"from":"2026-02-28T22:00:00+00:00","until":"2026-03-01T22:00:00+00:00"}},
            {"constraint":"placed_on","attribute":"placed_on","operator":"isBefore.inverse","range":{"from":null,"until":"2026-03-01"}},
            {"constraint":"placed_on","attribute":"placed_on","operator":"isMonth","month":2},
            {"constraint":"placed_at","attribute":"placed_at","operator":"isAfter","range":{"from":"2026-03-31T09:30:45+00:00","until":null}}
        ])
    );

    app.post(common::PAGE)
        .header("X-Locale", "ar")
        .json(request(json!([rules[2]])))
        .await
        .assert_ok()
        .assert_json_path("result.filterIndicators.0.label", "Placed on هو فبراير");
}

#[laravel::test]
async fn query_builder_infers_date_constraints_with_times_for_timestamps() -> laravel::Result<()> {
    let app = app();
    app.scope(async || {
        seed(&app).await?;
        let orders = orders(None);
        let custom = json!({"mode":"relative","preset":"custom","tense":"past","relative_value":"3","relative_unit":"hour"});
        for (constraint, operator, settings, expected) in [
            ("placed_at", "isAfter", json!({"date":"2026-03-01T21:59:59"}), vec![3, 4, 6]),
            ("placed_on", "isAfter", json!({"date":"2026-03-01"}), vec![3, 4]),
            ("placed_at", "isAfter", custom, vec![6]),
            ("placed_on", "isFilled.inverse", json!({}), vec![5]),
            ("reference", "isFilled.inverse", json!({}), vec![1, 2, 3, 4, 5, 6]),
        ] {
            assert_eq!(
                matching(&orders, constraint, operator, settings).await?,
                expected,
                "{constraint} {operator}"
            );
        }
        let past_hour = json!({"mode":"relative","preset":"past_hour"});
        assert!(
            matching(&orders, "placed_on", "isAfter", past_hour)
                .await
                .is_err()
        );
        Ok(())
    })
    .await
}
