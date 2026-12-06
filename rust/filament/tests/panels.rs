//! Panels: their routes, paths, navigation, theme, and middleware.

mod common;

use common::Submission;

use filament::schema::Text;
use filament::{Page, Panel};
use laravel::http::{Next, Request, Response, middleware};
use laravel::testing::prelude::*;

fn pages() -> [Page; 2] {
    [
        Page::make("dashboard").title("Dashboard"),
        Page::make("settings").title("Settings").schema([Text::make("Hello")]),
    ]
}

#[laravel::test]
async fn a_panel_redirects_to_its_first_page() {
    let app = common::app([Panel::make("admin").pages(pages())]);

    app.get("/admin").await.assert_redirect_to("/admin/dashboard");
}

#[laravel::test]
async fn a_panel_path_gets_a_leading_slash_and_loses_a_trailing_one() {
    let app = common::app([Panel::make("admin").path("backend/").pages(pages())]);

    app.get("/backend").await.assert_redirect_to("/backend/dashboard");
    app.get("/backend/settings")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.path", "/backend")
        .equals("panel.navigation.1.url", "/backend/settings");
}

#[laravel::test]
async fn a_panel_at_the_root_has_no_double_slashes() {
    let app = common::app([Panel::make("admin").path("/").pages(pages())]);

    app.get("/").await.assert_redirect_to("/dashboard");
    app.get("/settings")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.path", "/")
        .equals("panel.navigation.0.url", "/dashboard");

    let app = common::app([Panel::make("admin").path("").pages(pages())]);

    app.get("/").await.assert_redirect_to("/dashboard");
}

#[laravel::test]
async fn a_panel_page_sends_its_panel_and_navigation() {
    let app = common::app([Panel::make("admin").brand_name("Acme").pages(pages())]);

    app.get("/admin/settings")
        .await
        .assert_ok()
        .assert_inertia()
        .component("filament/Page")
        .equals("panel.id", "admin")
        .equals("panel.path", "/admin")
        .equals("panel.brandName", "Acme")
        .equals(
            "panel.navigation",
            json!([
                { "label": "Dashboard", "url": "/admin/dashboard", "isActive": false },
                { "label": "Settings", "url": "/admin/settings", "isActive": true },
            ]),
        )
        .equals("page.title", "Settings");
}

#[laravel::test]
async fn a_page_title_defaults_to_its_slug() {
    let app = common::app([Panel::make("admin").pages([Page::make("reports")])]);

    app.get("/admin/reports")
        .await
        .assert_inertia()
        .equals("page.title", "reports");
}

#[laravel::test]
async fn a_panel_page_loads_the_default_theme_or_its_own() {
    let app = common::app([
        Panel::make("admin").pages(pages()),
        Panel::make("app").vite_theme("resources/css/filament/app/theme.css"),
    ]);

    let response = app.get("/admin/dashboard").await;
    assert_eq!(
        common::view_data(&response),
        json!({
            "filament": {
                "theme": "node_modules/@filament-hq/ui/core/theme.css",
                "page": "node_modules/@filament-hq/ui/react/pages/page.tsx",
            },
        }),
    );

    let response = app.get("/app/dashboard").await;
    assert_eq!(
        common::view_data(&response)["filament"]["theme"],
        "resources/css/filament/app/theme.css"
    );
}

#[middleware]
async fn require_pass(request: Request, next: Next) -> laravel::Result<Response> {
    if request.header("x-pass").is_none() {
        return Err(laravel::abort(403));
    }

    Ok(next.run(request).await)
}

#[laravel::test]
async fn a_panel_runs_its_middleware_on_every_route() {
    use filament::forms::{Form, Select};

    let app = common::app([Panel::make("admin")
        .middleware(require_pass)
        .pages([Page::make("settings")
            .schema([Form::make("settings").schema([Select::make("country").options([("fr", "France")]).live()])])])]);
    let submit = common::submit(json!({ "country": "fr" }));

    app.get("/admin").await.assert_forbidden();
    app.get("/admin/settings").await.assert_forbidden();
    app.post("/admin/settings/methods")
        .json(submit.clone())
        .await
        .assert_forbidden();
    app.post("/admin/settings/methods")
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "updated": ["country"] }))
        .await
        .assert_forbidden();

    app.get("/admin")
        .header("x-pass", "1")
        .await
        .assert_redirect_to("/admin/settings");
    app.get("/admin/settings").header("x-pass", "1").await.assert_ok();
    app.post("/admin/settings/methods")
        .header("x-pass", "1")
        .json(submit)
        .await
        .assert_saved();
    app.post("/admin/settings/methods")
        .header("x-pass", "1")
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "updated": ["country"] }))
        .await
        .assert_ok();
}
