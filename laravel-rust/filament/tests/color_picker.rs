//! Color pickers: settings resolved per request, preset labels and the submitted text.

use crate::common;

use filament::expression::state;
use filament::forms::{ColorFormat, ColorPicker, ColorPickerPreset, TextInput};
use filament::{Context, HtmlString};
use laravel::testing::prelude::*;
use serde_json::Value;

use common::{PAGE, Submission, Submitted};

#[laravel::test]
async fn preset_colors_the_loading_placeholder_and_the_format_resolve_from_callbacks_during_the_request()
 {
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([ColorPicker::new("color")
                .format(|_: Context| async { Ok(ColorFormat::Rgb) })
                .preset_colors(|_: Context| async {
                    Ok(vec![
                        ColorPickerPreset::new("rgb(239, 68, 68)").label("Red"),
                        "rgb(17, 24, 39)".into(),
                    ])
                })
                .loading_placeholder(|_: Context| async {
                    Ok(Some(HtmlString::new("<span>Loading colors…</span>")))
                })
                .eye_dropper(true)
                .copyable(true)]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.type", "color-picker")
        .equals("page.schema.0.schema.0.props.format", "rgb")
        .equals(
            "page.schema.0.schema.0.props.presetColors",
            json!([
                {"color": "rgb(239, 68, 68)", "label": "Red"},
                {"color": "rgb(17, 24, 39)", "label": "rgb(17, 24, 39)"},
            ]),
        )
        .equals(
            "page.schema.0.schema.0.props.loadingPlaceholder",
            "<span>Loading colors…</span>",
        )
        .equals("page.schema.0.schema.0.props.copyMessage", "Copied")
        .equals("page.schema.0.schema.0.props.eyeDropper", true)
        .equals("page.schema.0.schema.0.props.copyable", true);
}

#[laravel::test]
async fn later_settings_replace_earlier_ones_and_an_empty_copy_message_shows_the_default() {
    let app = common::form_app(
        Submitted::default()
            .form()
            .schema([ColorPicker::new("color")
                .preset_colors([("#ef4444", "Red")])
                .preset_colors(["#111827"])
                .rgba()
                .hsl()
                .copy_message("")]),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.format", "hsl")
        .equals(
            "page.schema.0.schema.0.props.presetColors",
            json!([{"color": "#111827", "label": "#111827"}]),
        )
        .equals("page.schema.0.schema.0.props.copyMessage", "Copied")
        .equals(
            "page.schema.0.schema.0.props.loadingPlaceholder",
            Value::Null,
        )
        .equals("page.schema.0.schema.0.props.placeholder", Value::Null)
        .equals("page.schema.0.schema.0.props.copyable", false);
}

#[laravel::test]
async fn expressions_decide_the_eye_dropper_and_copying_in_the_browser() {
    let app = common::form_app(
        Submitted::default().form().schema((
            TextInput::new("mode"),
            ColorPicker::new("color")
                .eye_dropper(state("mode").is("pick"))
                .copyable(state("mode").is("copy")),
        )),
    );

    let page = app.get(PAGE).header("X-Inertia", "true").await;
    let picker = &page.assert_ok().json()["props"]["page"]["schema"][0]["schema"][1];
    assert!(picker["expressions"]["eyeDropper"].is_object(), "{picker}");
    assert!(picker["expressions"]["copyable"].is_object(), "{picker}");
}

#[laravel::test]
async fn the_color_starts_empty_fills_numbers_as_text_and_submits_empty_text_as_null() {
    let submitted = Submitted::default();
    let app = common::form_app(
        submitted
            .form()
            .fill_using(|_| async { Ok(json!({"code": 123_456})) })
            .schema((
                ColorPicker::new("color"),
                ColorPicker::new("code"),
                ColorPicker::new("fallback").default("#2563eb"),
            )),
    );

    app.get(PAGE)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.color", "")
        .equals("page.schema.0.props.state.code", "123456")
        .equals("page.schema.0.props.state.fallback", "#2563eb");

    app.post(PAGE)
        .json(common::submit(
            json!({"color": "", "code": "#abc", "fallback": "#2563eb"}),
        ))
        .await
        .assert_submitted();
    assert_eq!(
        submitted.get(),
        Some(json!({"color": null, "code": "#abc", "fallback": "#2563eb"}))
    );

    app.post(PAGE)
        .json(common::submit(
            json!({"color": ["#abc"], "code": "", "fallback": ""}),
        ))
        .await
        .assert_errors(&["color"]);
}

#[laravel::test]
async fn the_default_copy_message_follows_the_requests_locale() {
    let app = common::app([filament::Panel::new("admin")
        .middleware(common::request_locale)
        .pages([
            filament::Page::new("settings").content([Submitted::default()
                .form()
                .schema([ColorPicker::new("color").copyable(true)])]),
        ])]);

    for (locale, message) in [("ar", "تم النسخ"), ("en", "Copied")] {
        app.get(PAGE)
            .header("x-locale", locale)
            .await
            .assert_inertia()
            .equals("page.schema.0.schema.0.props.copyMessage", message);
    }
}
