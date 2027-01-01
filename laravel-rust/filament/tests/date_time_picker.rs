//! Picker state across fills, edits, validation and submission.

use crate::common;

use filament::expression::state;
use filament::forms::{
    DatePicker, DateRangePicker, DateTimePicker, Field, Form, TextInput, TimePicker,
};
use filament::{Attribute, Attributes, Context, HtmlString, Page, Panel};
use laravel::auth::Access;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::{date, time};
use laravel::validation::Rule;
use serde::{Deserialize, Serialize};

use crate::common::{METHODS, PAGE, Submission, Submitted, call, form_app, update};

#[laravel::test]
async fn restoring_a_combined_picker_keeps_the_wall_clock_or_day_in_the_display_zone() {
    let app = form_app(
        Form::new("settings").schema((
            TextInput::new("mode"),
            DateTimePicker::new("start")
                .timezone("America/New_York")
                .date(|context: Context| async move { Ok(context.get("mode") != "time") })
                .time(|context: Context| async move { Ok(context.get("mode") != "date") }),
        )),
    );
    app.travel_to("2026-03-01T01:30:00Z".parse::<Timestamp>().unwrap());
    for (mode, start, expected) in [
        ("both", "13:30:45.125", "2026-02-28T13:30:45.125"),
        ("both", "2026-03-05", "2026-03-05T00:00:00"),
        ("date", "2026-11-01T01:30:45-05:00", "2026-11-01"),
        ("time", "2026-11-01T01:30:45-05:00", "01:30:45"),
    ] {
        let response = app
            .post(METHODS)
            .json(update("mode", &json!({"mode":mode,"start":start})))
            .await;
        assert_eq!(response.assert_ok().json()["state"]["start"], expected);
    }
}

#[laravel::test]
async fn default_native_steps_accept_filled_instants_with_subseconds() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema((
            DateTimePicker::new("start").default("2027-01-01T12:30:45.123456Z"),
            DateTimePicker::new("end")
                .seconds(false)
                .default("2027-01-01T13:30:45.123456Z"),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let values = &page["props"]["page"]["schema"][0]["props"]["state"];
    assert_eq!(
        *values,
        json!({"start":"2027-01-01T12:30:45", "end":"2027-01-01T13:30:45"})
    );
    app.post(METHODS)
        .json(common::submit(values.clone()))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({"start":"2027-01-01 12:30:45", "end":"2027-01-01 13:30"})
    );
}

#[laravel::test]
async fn zoned_limits_use_the_field_timezone_while_calendar_limits_keep_their_day() {
    let tokyo = date(2027, 1, 1)
        .at(9, 30, 0, 0)
        .in_tz("Asia/Tokyo")
        .unwrap();
    let app = form_app(
        Submitted::default().form().schema((
            DatePicker::new("day").min_date("2027-01-01T00:30:00+09:00"),
            TimePicker::new("opens").min_date(tokyo.clone()),
            DateTimePicker::new("start")
                .timezone("America/New_York")
                .max_date(tokyo)
                .min_date("2027-01-01T09:30:00+09:00"),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let fields = &page["props"]["page"]["schema"][0]["schema"];
    assert_eq!(fields[0]["props"]["minDate"], "2027-01-01");
    assert_eq!(fields[1]["props"]["minDate"], "00:30:00");
    assert_eq!(fields[2]["props"]["maxDate"], "2026-12-31T19:30:00");
    assert_eq!(fields[2]["props"]["minDate"], "2026-12-31T19:30:00");
    app.post(METHODS)
        .json(common::submit(
            json!({"day":"2026-12-31", "opens":"00:29", "start":"2026-12-31T19:31"}),
        ))
        .await
        .assert_errors(&["day", "opens", "start"]);
}

#[laravel::test]
async fn time_only_limits_and_fills_normalize_offsets_and_zulu_times_before_display() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema((
            TimePicker::new("opens")
                .min_date("09:30:00+09:00")
                .max_date("05:00:00Z")
                .default("09:30:00+09:00"),
            TimePicker::new("alarm").default("02:30:00Z"),
            TimePicker::new("closes")
                .format("%T%:z")
                .timezone("Asia/Tokyo")
                .default("23:30:00-02:00"),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &page["props"]["page"]["schema"][0];
    let values = &form["props"]["state"];
    assert_eq!(form["schema"][0]["props"]["minDate"], "00:30:00");
    assert_eq!(form["schema"][0]["props"]["maxDate"], "05:00:00");
    assert_eq!(
        *values,
        json!({"opens":"00:30:00", "alarm":"02:30:00", "closes":"10:30:00"})
    );
    app.post(METHODS)
        .json(common::submit(json!({"opens":"00:29:59"})))
        .await
        .assert_errors(&["opens"]);
    app.post(METHODS)
        .json(common::submit(values.clone()))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().unwrap()["closes"], "01:30:00+00:00");
}

#[laravel::test]
async fn a_partial_date_uses_the_application_calendar_and_an_offset_timestamp_keeps_its_utc_day() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema((
            DatePicker::new("birthday")
                .native(false)
                .format("%m-%d")
                .timezone("Asia/Tokyo")
                .default_focused_date("02-29"),
            DatePicker::new("day")
                .format("%FT%T%.6f%:z")
                .timezone("Asia/Tokyo")
                .default("2025-01-01T00:00:00.000000+09:00"),
        )),
    );
    app.travel_to("2024-12-31T23:30:47Z".parse::<Timestamp>().unwrap());
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &page["props"]["page"]["schema"][0];
    let state = json!({"birthday": null, "day": "2024-12-31"});
    assert_eq!(form["props"]["state"], state);
    assert_eq!(
        form["schema"][0]["props"]["defaultFocusedDate"],
        "2024-02-29"
    );
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap()["day"],
        "2024-12-31T00:00:00.000000+00:00"
    );
}

#[laravel::test]
async fn an_unchanged_fold_keeps_its_instant_and_an_edit_uses_the_earlier_occurrence() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema((
            TextInput::new("zone").default("America/New_York"),
            DateTimePicker::new("start")
                .native(false)
                .timezone(|context: Context| async move {
                    Ok(context.get_string("zone").unwrap_or_default())
                })
                .default("2026-11-01 06:30:00")
                .display_format("%-d %B %Y %R")
                .locale("fr"),
            DatePicker::new("day")
                .format("%d/%m/%Y")
                .timezone("America/Los_Angeles")
                .default("01/11/2026"),
            TimePicker::new("alarm")
                .seconds(false)
                .timezone("Asia/Kathmandu")
                .default("20:00"),
        )),
    );
    let mut state = json!({"zone": "America/New_York", "start": "2026-11-01T01:30:00-05:00", "day":"2026-11-01", "alarm":"01:45"});
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let form = &page["props"]["page"]["schema"][0];
    assert_eq!(form["props"]["state"], state);
    assert_eq!(
        form["schema"][1]["props"]["displayText"],
        "1 novembre 2026 01:30"
    );
    let refresh = app
        .post(METHODS)
        .json(update("day", &state))
        .await
        .assert_ok()
        .json();
    assert!(refresh["state"].get("alarm").is_none());
    assert!(refresh["state"].get("start").is_none());
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({"zone": "America/New_York", "start":"2026-11-01 06:30:00", "day":"01/11/2026", "alarm":"20:00"})
    );

    state["start"] = json!("2026-11-01T01:30");
    let response = app
        .post(METHODS)
        .json(call(
            "settings.start",
            "format",
            json!({"value":"2026-07-02T12:20"}),
            state.clone(),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["result"],
        "2 juillet 2026 12:20"
    );
    app.post(METHODS)
        .json(common::submit(state))
        .await
        .assert_submitted();
    assert_eq!(submitted.get().unwrap()["start"], "2026-11-01 05:30:00");
}

#[laravel::test]
async fn gaps_invalid_offsets_and_forged_dates_and_steps_never_reach_the_handler() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted.form().schema((
            DateTimePicker::new("start")
                .timezone("America/New_York")
                .native(false)
                .minutes_step(15),
            DatePicker::new("day")
                .min_date(date(2026, 3, 2))
                .max_date("2026-03-07")
                .disabled_dates([date(2026, 3, 4)])
                .validation_messages([("not_in", "Unavailable.")]),
            TimePicker::new("alarm")
                .min_date(time(9, 5, 0, 0))
                .minutes_step(15)
                .seconds(false),
        )),
    );
    for (start, day, alarm) in [
        (json!("2026-03-08T02:30"), "2026-02-30", "24:00"),
        (json!("2026-03-08T03:31"), "2026-03-01", "09:15"),
        (json!("2026-11-01T01:30+02:00"), "2026-03-08", "08:50"),
        (json!(["not a date"]), "2026-03-04", "12:99"),
    ] {
        let response = app
            .post(METHODS)
            .json(common::submit(
                json!({"start": start, "day": day, "alarm": alarm}),
            ))
            .await;
        response.assert_errors(&["start", "day", "alarm"]);
        if day == "2026-03-04" {
            assert_eq!(response.json()["errors"]["day"], "Unavailable.");
        }
    }
    assert!(submitted.get().is_none());
    app.post(METHODS)
        .json(common::submit(
            json!({"start":"2026-03-08T03:30", "day":"2026-03-07", "alarm":"09:20"}),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({"start":"2026-03-08 07:30:00", "day":"2026-03-07", "alarm":"09:20"})
    );
}

#[laravel::test]
async fn a_loaded_iso_instant_and_a_browser_edit_of_the_same_shape_convert_only_once() {
    let submitted = Submitted::default();
    let app = form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({"start":"2026-07-02T12:20:37.125", "epoch": 0})) })
            .schema((
                DateTimePicker::new("start")
                    .timezone("Asia/Kathmandu")
                    .format("%FT%T%.3f")
                    .seconds(false)
                    .step(0.125),
                DatePicker::new("epoch")
                    .timezone("America/New_York")
                    .format("%s"),
                DatePicker::new("literal")
                    .timezone("America/New_York")
                    .format("%%s %F")
                    .default("%s 1970-01-01"),
            )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let state = &page["props"]["page"]["schema"][0]["props"]["state"];
    assert_eq!(
        *state,
        json!({"start":"2026-07-02T18:05:37.125", "epoch":"1969-12-31", "literal":"1970-01-01"})
    );
    app.post(METHODS)
        .json(common::submit(json!({"start":"2026-07-02T18:05:37.126"})))
        .await
        .assert_errors(&["start"]);
    app.post(METHODS)
        .json(common::submit(state.clone()))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get().unwrap(),
        json!({"start":"2026-07-02T12:20:37.125", "epoch":"-68400", "literal":"%s 1970-01-01"})
    );
}

#[laravel::test]
async fn calendar_settings_follow_the_request_locale_and_the_last_declaration() {
    let form = Form::new("settings").schema((
        DatePicker::new("day")
            .native(false)
            .time(true)
            .default("2026-03-05")
            .default_date_display_format("%-d %B")
            .display_format("%F")
            .without_display_format()
            .locale("fr")
            .without_locale()
            .week_starts_on_sunday()
            .reset_first_day_of_week()
            .first_day_of_week(8)
            .disabled_dates([Timestamp::UNIX_EPOCH])
            .default_focused_date(|_: Context| async { Ok(date(2026, 3, 1)) })
            .loading_placeholder(HtmlString::new("<span>…</span>"))
            .extra_trigger_attributes([("class", "old")])
            .extra_trigger_attributes([("class", "one")])
            .merge_extra_trigger_attributes([("class", "two"), ("data-name", "day")]),
        TimePicker::new("alarm")
            .date(true)
            .minutes_step(15)
            .seconds_step(5)
            .step("any")
            .without_step()
            .read_only(true)
            .datalist(["08:00"]),
    ));
    let app = common::app([Panel::new("admin")
        .middleware(common::request_locale)
        .pages([Page::new("settings").content([form])])]);
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .header("X-Locale", "ar")
        .await
        .assert_ok()
        .json();
    let fields = &page["props"]["page"]["schema"][0]["schema"];
    let day = &fields[0]["props"];
    assert_eq!(day["locale"], "ar");
    assert_eq!(day["displayText"], "5 مارس");
    assert_eq!(day["time"], false);
    assert_eq!(day["firstDayOfWeek"], 1);
    assert_eq!(day["disabledDates"], json!(["1970-01-01"]));
    assert_eq!(day["defaultFocusedDate"], "2026-03-01");
    assert_eq!(day["loadingPlaceholder"], "<span>…</span>");
    assert_eq!(
        day["extraTriggerAttributes"],
        json!({"class":"one two", "data-name":"day"})
    );
    assert_eq!(fields[1]["props"]["date"], false);
    assert_eq!(fields[1]["props"]["step"], 5);
    assert_eq!(fields[1]["props"]["datalist"], json!([]));
}

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
enum EventAttribute {
    Date,
    Locked,
}

impl Attributes for EventAttribute {
    fn attribute(self) -> Attribute {
        if matches!(self, Self::Locked) {
            return Attribute::new("locked").authorize_update(Access::deny("Locked."));
        }
        Attribute::field("date", |date: &String| date)
            .label("Event date")
            .rules([Rule::required()])
    }
}

#[laravel::test]
async fn only_native_pickers_the_browser_can_unlock_receive_datalist_suggestions() {
    let locked = || state("mode").is("locked");
    let app = form_app(
        Form::new("settings").schema((
            TextInput::new("mode").default("locked"),
            TimePicker::new("opens")
                .read_only(locked())
                .datalist(["09:00"]),
            TimePicker::new("closes")
                .disabled(locked())
                .datalist(["17:00"]),
            TimePicker::new("fixed").disabled(true).datalist(["08:00"]),
            TimePicker::from_attribute(EventAttribute::Locked)
                .disabled(locked())
                .datalist(["06:00"]),
        )),
    );
    let page = app
        .get(PAGE)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let fields = &page["props"]["page"]["schema"][0]["schema"];
    assert_eq!(fields[1]["props"]["readOnly"], true);
    assert_eq!(fields[1]["props"]["datalist"], json!(["09:00"]));
    assert_eq!(fields[2]["props"]["disabled"], true);
    assert_eq!(fields[2]["props"]["datalist"], json!(["17:00"]));
    assert_eq!(fields[3]["props"]["datalist"], json!([]));
    assert_eq!(fields[4]["props"]["datalist"], json!([]));
}

#[laravel::test]
async fn every_picker_keeps_its_attribute_case_and_inherits_its_rules() {
    let day = DatePicker::from_attribute(EventAttribute::Date).label("Day");
    let start = DateTimePicker::from_attribute(EventAttribute::Date);
    let clock = TimePicker::from_attribute(EventAttribute::Date);
    let period = DateRangePicker::from_attribute(EventAttribute::Date);
    for field in [&day as &dyn Field, &start, &clock, &period] {
        assert!(field.base().attribute_case().is_some());
    }
    let app = form_app(Submitted::default().form().schema([day]));
    let response = app
        .post(METHODS)
        .json(common::submit(json!({"date":null})))
        .await;
    response.assert_errors(&["date"]);
    assert_eq!(
        response.json()["errors"]["date"],
        "The day field is required."
    );
}
