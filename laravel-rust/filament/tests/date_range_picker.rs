//! Date ranges are one field, including in custom fill and submit callbacks.

mod common;

use filament::Context;
use filament::forms::{DatePicker, DateRangePicker, DateRangePreset, Field, Form};
use laravel::testing::prelude::*;
use laravel::time::civil::date;
use serde_json::Value;

use common::{METHODS, PAGE, Submission, Submitted, call, form_app, submit};

#[test]
fn schema_validation_rejects_invalid_fixed_presets_without_resolving_callbacks() {
    let picker = DateRangePicker::new("period").presets([
        DateRangePreset::custom("Invalid", ("2026-02-29", "2026-03-01")),
        DateRangePreset::custom("Reversed", ("2026-03-02", "2026-03-01")),
        DateRangePreset::custom(" ", ("2026-03-01", "2026-03-01")),
        DateRangePreset::custom("Dynamic", |_: Context| async {
            Err::<(String, String), _>(laravel::Error::msg("only resolved at render time"))
        }),
    ]);
    assert_eq!(picker.validate().unwrap_err().len(), 3);
    assert!(picker.presets(false).validate().is_ok());
}

#[laravel::test]
async fn both_endpoints_are_formatted_in_the_field_locale_before_and_after_an_edit() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema([DateRangePicker::new("period")
            .native(true)
            .date(false)
            .time(true)
            .format("%d/%m/%Y")
            .display_format("%-d %B %Y")
            .locale("fr")
            .timezone("America/Los_Angeles")
            .default(json!(["28/02/2028", "29/02/2028"]))
            .fill_using(|_, value| async move { Ok(json!({"start": value[0], "end": value[1]})) })
            .submit_using(|_, value| async move { Ok(json!([value["start"], value["end"]])) })]),
    );
    let initial = json!({"start":"2028-02-28", "end":"2028-02-29"});
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &page["props"]["page"]["schema"][0];
    assert_eq!(form["props"]["state"]["period"], initial);
    let props = &form["schema"][0]["props"];
    assert_eq!(props["displayText"], "28 février 2028 – 29 février 2028");
    assert_eq!(props["presets"], json!([]));
    assert_eq!(props["native"], false);
    assert_eq!(props["date"], true);
    assert_eq!(props["time"], false);

    let period = json!({"start":"2028-03-29", "end":"2028-04-01"});
    let state = json!({"period":period});
    let response = app.post(METHODS).json(json!({"component":"settings", "method":"afterStateUpdated", "updated":["period"], "old":{"period":initial}, "state":state})).await;
    assert!(response.assert_ok().json()["state"].get("period").is_none());
    for (value, expected) in [
        (period, json!("29 mars 2028 – 1 avril 2028")),
        (
            json!({"start":"2028-02-29", "end":"2028-02-30"}),
            Value::Null,
        ),
    ] {
        let response = app
            .post(METHODS)
            .json(call(
                "settings.period",
                "format",
                json!({"value":value}),
                state.clone(),
            ))
            .await;
        assert_eq!(response.assert_ok().json()["result"], expected);
    }
    app.post(METHODS)
        .json(submit(state))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({"period":["29/03/2028", "01/04/2028"]})
    );
}

#[laravel::test]
async fn presets_and_day_limits_resolve_from_the_form_and_replace_earlier_settings() {
    let app = form_app(
        Form::new("settings").schema((
            DatePicker::new("day").default("2026-05-02"),
            DateRangePicker::new("all")
                .presets(true)
                .min_days(1)
                .max_days(90),
            DateRangePicker::new("period")
                .presets(true)
                .presets(|_: Context| async {
                    Ok([
                        DateRangePreset::WeekToDate,
                        DateRangePreset::custom("Sale", |context: Context| async move {
                            Ok((context.get_string("day").unwrap(), date(2026, 5, 8)))
                        }),
                        DateRangePreset::Yesterday,
                    ])
                })
                .min_days(|_: Context| async { Ok(2) })
                .max_days(4)
                .without_max_days()
                .close_on_date_selection(false),
            DateRangePicker::new("none")
                .presets(true)
                .presets(false)
                .min_days(2)
                .min_days(|_: Context| async { Ok(None) })
                .max_days(|_: Context| async { Ok(Some(14)) }),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let fields = &page["props"]["page"]["schema"][0]["schema"];
    assert_eq!(
        fields[1]["props"]["presets"],
        json!([
            "today",
            "yesterday",
            "weekToDate",
            "pastSevenDays",
            "pastThirtyDays",
            "monthToDate",
            "previousMonth",
            "yearToDate"
        ])
    );
    let period = &fields[2]["props"];
    assert_eq!(
        period["presets"],
        json!(["weekToDate", {"label":"Sale", "start":"2026-05-02", "end":"2026-05-08"}, "yesterday"])
    );
    assert_eq!(period["minDays"], 2);
    assert_eq!(period["maxDays"], Value::Null);
    assert_eq!(period["closeOnDateSelection"], false);
    assert_eq!(fields[3]["props"]["presets"], json!([]));
    assert_eq!(fields[3]["props"]["minDays"], Value::Null);
    assert_eq!(fields[3]["props"]["maxDays"], 14);
}

#[laravel::test]
async fn optional_ranges_still_require_exactly_two_ordered_calendar_days_and_count_inclusively() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema([DateRangePicker::new("period")
            .min_date("2026-03-07")
            .max_date("2026-03-18")
            .disabled_dates(["2026-03-12"])
            .min_days(1)
            .max_days(|_: Context| async { Ok(3) })
            .validation_messages([("max", "At most :max days.")])]),
    );
    for period in [
        json!(""),
        json!(" "),
        json!(false),
        json!(0),
        json!([]),
        json!("2026-03-07"),
        json!(["2026-03-07", "2026-03-08"]),
        json!({"start":"2026-03-07", "end":null}),
        json!({"start":"2026-03-07", "end":"2026-03-08", "extra":"untrusted"}),
        json!({"start":"2026-03-07", "end":["2026-03-08"]}),
        json!({"start":"2026-03-07", "end":"2026-03-08T00:00"}),
        json!({"start":"2026-03-07", "end":"2026-3-8"}),
        json!({"start":"2026-03-07", "end":"2026-02-30"}),
        json!({"start":"2026-03-06", "end":"2026-03-07"}),
        json!({"start":"2026-03-11", "end":"2026-03-12"}),
        json!({"start":"2026-03-12", "end":"2026-03-13"}),
    ] {
        app.post(METHODS)
            .json(submit(json!({"period":period})))
            .await
            .assert_errors(&["period"]);
    }
    let response = app
        .post(METHODS)
        .json(submit(
            json!({"period":{"start":"2026-03-07", "end":"2026-03-10"}}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["errors"]["period"],
        "At most 3 days."
    );
    assert!(submitted.get().is_none());
    for period in [
        json!({"start":"2026-03-07", "end":"2026-03-09"}),
        json!({"start":"2026-03-18", "end":"2026-03-18"}),
        Value::Null,
    ] {
        app.post(METHODS)
            .json(submit(json!({"period":period})))
            .await
            .assert_submitted();
        assert_eq!(submitted.get().unwrap(), json!({"period":period}));
    }
}
