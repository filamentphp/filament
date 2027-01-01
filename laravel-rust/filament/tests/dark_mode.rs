//! Each panel applies its own appearance before the first paint.

use filament::{Panel, ThemeMode};
use laravel::Application;
use laravel::inertia::{self, RootPage};
use laravel::testing::prelude::*;
use laravel::view::{self, Html};
use serde_json::{Value, json};

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        view::use_csp_nonce("asset-nonce");
        page.view("assets::app").render()
    }
}

/// Applies one case of `conformance/theme-mode.json` to a panel.
fn configure(panel: Panel, case: &Value) -> Panel {
    let settings = &case["panel"];
    let mut panel = panel
        .dark_mode(settings["darkMode"].as_bool().unwrap_or(true))
        .dark_mode_forced(settings["darkModeForced"].as_bool().unwrap_or(false))
        .theme_switcher(settings["themeSwitcher"].as_bool().unwrap_or(true));
    if let Some(mode) = settings.get("defaultThemeMode") {
        panel =
            panel.default_theme_mode(serde_json::from_value::<ThemeMode>(mode.clone()).unwrap());
    }
    panel
}

/// The configuration the inline `<head>` script applies, if the page has one.
fn theme_mode(html: &str) -> Option<Value> {
    let script = html.split(r#"<script nonce="asset-nonce">"#).nth(1)?;
    let script = &script[..script.find("</script>")?];
    let configuration = &script[script.rfind("})(")? + 3..script.rfind(')')?];
    Some(serde_json::from_str(configuration).unwrap())
}

#[laravel::test]
async fn each_panel_applies_its_appearance_before_the_first_paint() {
    let cases: Value =
        serde_json::from_str(include_str!("../../../conformance/theme-mode.json")).unwrap();
    // A user menu needs a panel with a user type, which `tests/user_menu.rs` covers.
    let cases: Vec<Value> = cases
        .as_array()
        .unwrap()
        .iter()
        .filter(|case| case["panel"].get("userMenu").is_none())
        .cloned()
        .collect();
    let panels: Vec<Panel> = cases
        .iter()
        .enumerate()
        .map(|(index, case)| configure(Panel::new(format!("case{index}")), case))
        .collect();
    let app = Application::configure()
        .for_testing(concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/tests/fixtures/vite/hot"
        ))
        .with_views(|views, _| {
            views.namespace(
                "assets",
                concat!(env!("CARGO_MANIFEST_DIR"), "/tests/fixtures/vite"),
            );
        })
        .with_providers(move |providers| {
            for panel in panels {
                providers.add(panel);
            }
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/", || async { inertia::render("Welcome", json!({})) });
            });
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
        .create();

    for (index, case) in cases.iter().enumerate() {
        let panel = format!("case{index}");
        let response = app.get(format!("/{panel}/dashboard")).await;
        response.assert_ok();
        let mut expected = case["themeMode"].clone();
        expected["panel"] = json!(panel);
        assert_eq!(
            theme_mode(&response.text()),
            Some(expected),
            "{}",
            case["name"]
        );
    }
    let response = app.get("/").await;
    response.assert_ok();
    assert_eq!(theme_mode(&response.text()), None);
}
