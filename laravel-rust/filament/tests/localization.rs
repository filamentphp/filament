//! Request-local built-in translations, native application overrides and the shared wire contract.

use crate::common;

use filament::expression::{state, when};
use filament::forms::{Form, KeyValue, Radio, Repeater, RichEditor, Select, TextColor, TextInput};
use filament::schemas::{Step, Wizard};
use filament::{Page, Panel, Schema};
use laravel::http::{Next, Request, Response, middleware};
use laravel::lang;
use laravel::testing::prelude::*;
use serde::Deserialize;

#[middleware]
async fn locale(request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(locale) = request.header("x-locale") {
        lang::set_locale(locale);
    }
    if request.header("x-overlap").is_some() {
        tokio::task::yield_now().await;
    }
    Ok(next.run(request).await)
}

#[derive(Deserialize)]
struct Case {
    locale: String,
    direction: String,
    dashboard: String,
    translations: std::collections::BTreeMap<String, String>,
}

impl Case {
    fn assert_translations(&self, translations: &serde_json::Value) {
        if self.translations.is_empty() {
            assert_eq!(translations, &json!({}));
        }
        for (key, expected) in &self.translations {
            assert_eq!(translations[key], *expected);
        }
    }
}

#[laravel::test]
async fn requests_follow_the_shared_localization_contract_without_leaking_locales() {
    let app = common::app([Panel::new("admin")
        .middleware(locale)
        .pages([Page::new("dashboard")])]);
    let cases: Vec<Case> =
        serde_json::from_str(include_str!("../../../conformance/localization.json")).unwrap();
    for case in cases {
        app.get("/admin/dashboard")
            .header("x-locale", &case.locale)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("localization.locale", &case.locale)
            .equals("localization.direction", &case.direction)
            .equals("page.title", &case.dashboard)
            .equals("panel.navigation.0.items.0.label", &case.dashboard);
        let response = app
            .get("/admin/dashboard")
            .header("x-locale", &case.locale)
            .header("x-inertia", "true")
            .await;
        case.assert_translations(&response.json()["props"]["localization"]["translations"]);
    }
    app.get("/admin/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("localization.locale", "en")
        .equals("page.title", "Dashboard");
}

#[laravel::test]
async fn shared_schemas_resolve_default_text_in_each_request_and_keep_explicit_values() {
    let schema = Schema::new([Form::new("settings").schema((
        Select::new("status").no_options_message(when(state("custom").is("custom"), "Custom", "")),
        Select::new("custom").no_options_message("No options available."),
        KeyValue::new("metadata"),
        Radio::new("active").boolean().boolean_true_label("Yes"),
        Repeater::new("items").schema([TextInput::new("name")]),
        Wizard::new([Step::new("Project"), Step::new("Owner")]),
    ))]);
    let app = common::app([Panel::new("admin")
        .middleware(locale)
        .pages([Page::new("settings").title("Dashboard").content(schema)])]);
    let arabic = app
        .get("/admin/settings")
        .header("x-locale", "ar")
        .header("x-inertia", "true")
        .await;
    arabic.assert_ok();
    let arabic = arabic.json()["props"].clone();
    assert_eq!(arabic["page"]["title"], "Dashboard");
    assert_eq!(
        arabic["page"]["schema"][0]["props"]["submitActionLabel"],
        "حفظ"
    );
    assert_eq!(
        arabic["page"]["schema"][0]["schema"][0]["props"]["noOptionsMessage"],
        "لا توجد خيارات متاحة."
    );
    assert_eq!(
        arabic["page"]["schema"][0]["schema"][1]["props"]["noOptionsMessage"],
        "No options available."
    );
    assert_eq!(
        arabic["page"]["schema"][0]["schema"][2]["props"]["addActionLabel"],
        "إضافة صف"
    );
    let options = &arabic["page"]["schema"][0]["schema"][3]["props"]["options"];
    assert_eq!(options[0]["label"], "Yes");
    assert_eq!(options[1]["label"], "لا");
    assert_eq!(
        arabic["page"]["schema"][0]["schema"][4]["props"]["addActionLabel"],
        "إضافة إلى items"
    );
    let wizard = &arabic["page"]["schema"][0]["schema"][5]["schema"];
    assert_eq!(wizard[0]["schema"][0]["props"]["label"], "الخطوة السابقة");
    assert_eq!(wizard[1]["schema"][0]["props"]["label"], "الخطوة التالية");
    let english = app.get("/admin/settings").header("x-inertia", "true").await;
    english.assert_ok();
    assert_eq!(
        english.json()["props"]["page"]["schema"][0]["props"]["submitActionLabel"],
        "Save"
    );
}

#[laravel::test]
async fn shared_editors_translate_defaults_per_request_without_relabeling_application_colors() {
    let mut colors = TextColor::defaults();
    colors.retain(|(name, _)| name == "blue");
    colors.push(("red".to_owned(), TextColor::new("Red", "#f00")));
    let form = Form::new("settings").schema([RichEditor::new("body")
        .loading_placeholder(when(state("body").is_blank(), "", "Writing"))
        .text_colors(colors)]);
    let app = common::app([Panel::new("admin")
        .middleware(locale)
        .pages([Page::new("settings").content([form])])]);

    for (language, loading, heading, blue) in [
        ("ar", "جارٍ التحميل…", "لون النص", "أزرق"),
        ("en", "Loading…", "Text color", "Blue"),
    ] {
        app.get(common::PAGE)
            .header("x-locale", language)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.schema.0.props.loadingPlaceholder", loading)
            .equals(
                "page.schema.0.schema.0.surfaces.textColor.props.heading",
                heading,
            );

        app.post(common::METHODS)
            .header("x-locale", language)
            .json(common::call(
                "settings.body",
                "prepareSurface",
                json!({"surface": "textColor", "mount": {"color": "blue"}}),
                json!({"body": null}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.props.state.color", "blue")
            .assert_json_path("result.schema.0.schema.0.props.options.0.value", "blue")
            .assert_json_path("result.schema.0.schema.0.props.options.0.label.plain", blue)
            .assert_json_path("result.schema.0.schema.0.props.options.1.value", "red")
            .assert_json_path(
                "result.schema.0.schema.0.props.options.1.label.plain",
                "Red",
            );
    }
}

#[laravel::test]
async fn application_json_overrides_package_lines_and_keeps_named_browser_placeholders() {
    let app = common::configure([Panel::new("admin").middleware(locale)])
        .with_env(
            "APP_BASE_PATH",
            concat!(env!("CARGO_MANIFEST_DIR"), "/tests/fixtures/localization"),
        )
        .create();
    let response = app
        .get("/admin/dashboard")
        .header("x-locale", "ar")
        .header("x-inertia", "true")
        .await;
    response.assert_ok();
    let props = response.json()["props"].clone();
    assert_eq!(props["page"]["title"], "لوحتي");
    assert_eq!(
        props["localization"]["translations"]["filament::components/pagination.actions.previous.label"],
        "السابق المخصص"
    );
    assert!(props["localization"]["translations"]["filament-forms::components.select.max_items_message"].as_str().unwrap().contains(":count"));
    assert!(
        props["localization"]["translations"]
            .get("private.application.secret")
            .is_none()
    );
    let english = app
        .get("/admin/dashboard")
        .header("x-inertia", "true")
        .await;
    assert_eq!(
        english.json()["props"]["localization"]["translations"],
        json!({"filament-tables::table.actions.filter.label": "Refine"})
    );
}

#[laravel::test]
async fn plural_forms_use_the_fallback_language_without_changing_the_request_locale() {
    let app = common::configure([Panel::new("admin").middleware(locale)])
        .with_env("APP_FALLBACK_LOCALE", "ar")
        .create();
    let response = app
        .get("/admin/dashboard")
        .header("x-locale", "fr")
        .header("x-inertia", "true")
        .await;
    response.assert_ok();
    let localization = &response.json()["props"]["localization"];
    assert_eq!(localization["locale"], "fr");
    assert_eq!(
        localization["pluralLocales"]["filament-schemas::components.inbox.outstanding"],
        "ar"
    );
}

#[laravel::test]
async fn unsupported_locales_and_fallbacks_never_expose_translation_ids() {
    let app = common::configure([Panel::new("admin").middleware(locale)])
        .with_env("APP_FALLBACK_LOCALE", "zz")
        .create();
    app.get("/admin/dashboard")
        .header("x-locale", "xx")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("localization.locale", "xx")
        .equals("localization.direction", "ltr")
        .equals("page.title", "Dashboard");
}

#[laravel::test]
async fn overlapping_requests_keep_their_own_locales() {
    let app = common::app([Panel::new("admin").middleware(locale)]);
    let (arabic, english) = tokio::join!(
        async {
            app.get("/admin/dashboard")
                .header("x-locale", "ar")
                .header("x-overlap", "true")
                .await
        },
        async {
            app.get("/admin/dashboard")
                .header("x-locale", "en")
                .header("x-overlap", "true")
                .await
        },
    );
    let cases: Vec<Case> =
        serde_json::from_str(include_str!("../../../conformance/localization.json")).unwrap();
    for (response, case) in [arabic, english].into_iter().zip(cases) {
        response
            .assert_ok()
            .assert_inertia()
            .equals("localization.locale", &case.locale)
            .equals("localization.direction", &case.direction)
            .equals("page.title", &case.dashboard);
    }
}

#[laravel::test]
async fn embedded_schemas_include_the_shared_localization_contract_without_a_panel() {
    let app = common::configure([])
        .with_services(filament::register_translations)
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(locale);
            });
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                Schema::new([Select::new("status")])
                    .name("summary")
                    .register(route);
            });
        })
        .create();
    let cases: Vec<Case> =
        serde_json::from_str(include_str!("../../../conformance/localization.json")).unwrap();
    for case in cases {
        let response = app
            .get("/_schemas/summary")
            .header("x-locale", &case.locale)
            .await;
        response.assert_ok();
        let body = response.json();
        assert_eq!(body["localization"]["locale"], case.locale);
        assert_eq!(body["localization"]["direction"], case.direction);
        case.assert_translations(&body["localization"]["translations"]);
    }
}

#[laravel::test]
async fn validation_defaults_share_native_translations_without_rewording_explicit_messages() {
    let form = common::Submitted::default().form().schema((
        TextInput::new("name").label("name").required(true),
        TextInput::new("code").label("code").alpha(),
        TextInput::new("title").min_length(3),
        TextInput::new("alias").rule(laravel::validation::Rule::min_length(4)),
        TextInput::new("custom")
            .required(true)
            .validation_messages([("required", "The :attribute field is required.")]),
        TextInput::new("reference")
            .alpha()
            .validation_messages([("alpha", "Use letters for :attribute.")]),
    ));
    let app = common::configure([Panel::new("admin")
        .middleware(locale)
        .pages([Page::new("settings").content([form])])])
    .with_env(
        "APP_BASE_PATH",
        concat!(env!("CARGO_MANIFEST_DIR"), "/tests/fixtures/localization"),
    )
    .create();
    for (language, expected) in [
        (
            "ar",
            json!({
                "name": "أدخل name.",
                "code": "استخدم أحرفًا في code.",
                "title": "أدخل 3 أحرف على الأقل في title.",
                "alias": "أدخل 4 أحرف على الأقل في alias.",
                "custom": "The custom field is required.",
                "reference": "Use letters for reference.",
            }),
        ),
        (
            "en",
            json!({
                "name": "The name field is required.",
                "code": "The code field must only contain letters.",
                "title": "The title field must be at least 3 characters.",
                "alias": "The alias field must be at least 4 characters.",
                "custom": "The custom field is required.",
                "reference": "Use letters for reference.",
            }),
        ),
    ] {
        let response = app
            .post(common::METHODS)
            .header("x-locale", language)
            .json(common::submit(json!({
                "code": "123", "title": "x", "alias": "x", "reference": "123",
            })))
            .await;
        response.assert_ok();
        assert_eq!(response.json()["errors"], expected);
    }
}
