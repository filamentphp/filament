//! Panels: their routes, paths, navigation, theme, and middleware.

mod common;

use filament_laravel::forms::{Form, Select, TextInput};
use filament_laravel::schema::{Component, Text};
use filament_laravel::{Binding, Context, Page, Panel};
use laravel::http::{Next, Request, Response, middleware};
use laravel::testing::prelude::*;

use common::Submission;

fn pages() -> [Page; 2] {
    [
        Page::new("dashboard").title("Dashboard"),
        Page::new("settings").title("Settings").schema([Text::new("Hello")]),
    ]
}

#[laravel::test]
async fn a_panel_redirects_to_its_first_page() {
    let app = common::app([Panel::new("admin").pages(pages())]);

    app.get("/admin").await.assert_redirect_to("/admin/dashboard");
}

#[laravel::test]
async fn a_panel_path_gets_a_leading_slash_and_loses_a_trailing_one() {
    let app = common::app([Panel::new("admin").path("backend/").pages(pages())]);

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
    let app = common::app([Panel::new("admin").path("/").pages(pages())]);

    app.get("/").await.assert_redirect_to("/dashboard");
    app.get("/settings")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.path", "/")
        .equals("panel.navigation.0.url", "/dashboard");

    let app = common::app([Panel::new("admin").path("").pages(pages())]);

    app.get("/").await.assert_redirect_to("/dashboard");
}

#[laravel::test]
async fn a_panel_page_sends_its_panel_and_navigation() {
    let app = common::app([Panel::new("admin").brand_name("Acme").pages(pages())]);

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
                { "label": "Dashboard", "url": "/admin/dashboard", "active": false },
                { "label": "Settings", "url": "/admin/settings", "active": true },
            ]),
        )
        .equals("page.title", "Settings");
}

#[laravel::test]
async fn a_page_title_defaults_to_its_slug() {
    let app = common::app([Panel::new("admin").pages([Page::new("reports")])]);

    app.get("/admin/reports")
        .await
        .assert_inertia()
        .equals("page.title", "reports");
}

#[laravel::test]
async fn a_panel_page_loads_the_default_theme_or_its_own() {
    let app = common::app([
        Panel::new("admin").pages(pages()),
        Panel::new("app").vite_theme("resources/css/filament/app/theme.css"),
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

#[laravel::model::model]
#[derive(Default)]
struct RoutedRecord {
    pub id: String,
}

#[laravel::query]
struct RoutedPageQuery {
    record: String,
}

#[laravel::test]
async fn a_panel_preserves_page_query_inputs_for_method_record_resolution() {
    let binding = Binding::model::<RoutedRecord>().record_using(|context: Context| async move {
        let query: RoutedPageQuery = context.request().query().await?;
        Ok(RoutedRecord {
            id: query.record,
            ..Default::default()
        })
    });
    let app = common::app([Panel::new("admin")
        .path("staff")
        .pages([Page::new("edit").schema([Form::new("form").binding(binding).schema([
            Component::from(TextInput::new("title")),
            Text::new("")
                .content(
                    |context: Context| async move { Ok(context.record::<RoutedRecord>()?.expect("record").id.clone()) },
                )
                .into(),
        ])])])]);
    let url = "/staff/edit?record=project%2F42&filters%5B%5D=open&filters%5B%5D=mine";
    app.get(url)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.methodsUrl", url)
        .equals("page.schema.0.schema.1.props.content", "project/42");
    app.post(url)
        .json(json!({
            "component": "form", "method": "submit", "state": { "title": "Changed", "record": "forged" },
            "arguments": { "record": "forged" },
        }))
        .await
        .assert_ok()
        .assert_json_path("submitted.schema.1.props.content", "project/42");
}

#[laravel::test]
async fn a_panel_runs_its_middleware_on_every_route() {
    let app = common::app([Panel::new("admin")
        .middleware(require_pass)
        .pages([Page::new("settings").schema([
            Form::new("settings").schema([Select::new("country").options([("fr", "France")]).live(true)])
        ])])]);
    let submit = common::submit(json!({ "country": "fr" }));

    app.get("/admin").await.assert_forbidden();
    app.get("/admin/settings").await.assert_forbidden();
    app.post("/admin/settings")
        .json(submit.clone())
        .await
        .assert_forbidden();
    app.post("/admin/settings")
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "updated": ["country"] }))
        .await
        .assert_forbidden();

    app.get("/admin")
        .header("x-pass", "1")
        .await
        .assert_redirect_to("/admin/settings");
    app.get("/admin/settings").header("x-pass", "1").await.assert_ok();
    app.post("/admin/settings")
        .header("x-pass", "1")
        .json(submit)
        .await
        .assert_submitted();
    app.post("/admin/settings")
        .header("x-pass", "1")
        .json(json!({ "component": "settings", "method": "afterStateUpdated", "updated": ["country"] }))
        .await
        .assert_ok();
}
