//! Panels: their routes, paths, navigation, theme, and middleware.

mod common;

use filament::forms::{Form, Select, TextInput};
use filament::schemas::{Component, Text};
use filament::{Context, Page, Panel, Subject};
use laravel::cookie::EncryptCookies;
use laravel::http::middleware::PreventRequestForgery;
use laravel::http::{Middleware, MiddlewareGroup, Next, Request, Response, middleware};
use laravel::inertia;
use laravel::session::StartSession;
use laravel::testing::prelude::*;

use common::Submission;

fn pages() -> [Page; 2] {
    [
        Page::new("dashboard").title("Dashboard"),
        Page::new("settings")
            .title("Settings")
            .schema([Text::new("Hello")]),
    ]
}

#[laravel::test]
async fn a_panel_redirects_to_its_first_page() {
    let app = common::app([Panel::new("admin").pages(pages())]);

    app.get("/admin")
        .await
        .assert_redirect_to("/admin/dashboard");
}

#[laravel::test]
async fn a_panel_path_gets_a_leading_slash_and_loses_a_trailing_one() {
    let app = common::app([Panel::new("admin").path("backend/").pages(pages())]);

    app.get("/backend")
        .await
        .assert_redirect_to("/backend/dashboard");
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
    let subject = Subject::of::<RoutedRecord>().resolve_using(|context: Context| async move {
        let query: RoutedPageQuery = context.request().query().await?;
        Ok(RoutedRecord {
            id: query.record,
            ..Default::default()
        })
    });
    let app = common::app([Panel::new("admin")
        .path("staff")
        .pages([
            Page::new("edit").schema([Form::new("form").subject(subject).schema([
                Component::from(TextInput::new("title")),
                Text::new("")
                    .content(|context: Context| async move {
                        Ok(context
                            .subject::<RoutedRecord>()?
                            .expect("record")
                            .id
                            .clone())
                    })
                    .into(),
            ])]),
        ])]);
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
        .pages([
            Page::new("settings").schema([Form::new("settings").schema([Select::new("country")
                .options([("fr", "France")])
                .live(true)])]),
        ])]);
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
    app.get("/admin/settings")
        .header("x-pass", "1")
        .await
        .assert_ok();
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

#[derive(Clone, Debug)]
struct MiddlewareTrace(&'static str);

impl Middleware for MiddlewareTrace {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let mut trace = request
            .extension::<Vec<&'static str>>()
            .cloned()
            .unwrap_or_default();
        trace.push(self.0);
        request.extensions_mut().insert(trace.clone());

        let response = next.run(request).await;
        if response.headers().contains_key("x-middleware-trace") {
            return Ok(response);
        }

        Ok(response.with_header("x-middleware-trace", trace.join(",")))
    }
}

#[middleware]
#[expect(
    clippy::unused_async,
    reason = "the native `middleware` macro requires an async function"
)]
async fn deny_host(_request: Request, _next: Next) -> laravel::Result<Response> {
    Err(laravel::abort(401))
}

#[laravel::test]
async fn a_panel_replaces_only_its_base_group_and_retains_additions_and_native_protections() {
    let group = MiddlewareGroup::new()
        .with(EncryptCookies::default())
        .with(StartSession)
        .with(PreventRequestForgery::new())
        .with(inertia::middleware(common::HandleInertiaRequests))
        .with(MiddlewareTrace("base"));
    let panel = Panel::new("staff")
        .middleware(MiddlewareTrace("first"))
        .middleware(require_pass)
        .middleware_group(MiddlewareGroup::new().with(deny_host))
        .middleware_group(group)
        .middleware(MiddlewareTrace("second"))
        .pages([Page::new("settings").schema([Form::new("settings")
            .fill_using(|context: Context| async move {
                Ok(json!({ "name": context.request().session()?.get::<String>("staff.name").unwrap_or_else(|| "Initial".to_owned()) }))
            })
            .submit_using(|context: Context, values: serde_json::Value| async move {
                context.request().session()?.put("staff.name", &values["name"]);
                Ok(())
            })
            .schema([TextInput::new("name")])])]);
    let app = common::configure([
        Panel::new("admin"),
        panel,
        Panel::new("bare")
            .middleware_group(MiddlewareGroup::new())
            .middleware(MiddlewareTrace("bare")),
    ])
    .with_middleware(|middleware, _| {
        middleware.append(MiddlewareTrace("global"));
        middleware.web(|web| {
            web.append(deny_host);
        });
    })
    .create();

    app.get("/admin").await.assert_status(401);
    app.get("/admin/dashboard").await.assert_status(401);
    app.post("/admin/dashboard")
        .json(json!({}))
        .await
        .assert_status(401);
    app.get("/bare")
        .await
        .assert_redirect_to("/bare/dashboard")
        .assert_header("x-middleware-trace", "global,bare");
    app.get("/staff").await.assert_forbidden();
    app.get("/staff/settings").await.assert_forbidden();
    app.post("/staff/settings")
        .json(json!({}))
        .await
        .assert_forbidden();

    app.get("/staff")
        .header("x-pass", "1")
        .await
        .assert_redirect_to("/staff/settings")
        .assert_header("x-middleware-trace", "global,base,first,second");
    app.get("/staff/settings")
        .header("x-pass", "1")
        .await
        .assert_header("x-middleware-trace", "global,base,first,second")
        .assert_inertia()
        .equals("page.schema.0.props.state.name", "Initial");

    let body = common::submit(json!({ "name": "North Studio" }));
    app.post("/staff/settings")
        .header("x-pass", "1")
        .header("sec-fetch-site", "cross-site")
        .json(body.clone())
        .await
        .assert_status(419);
    let submitted = app
        .post("/staff/settings")
        .header("x-pass", "1")
        .json(body.clone())
        .await;
    submitted
        .assert_submitted()
        .assert_header("x-middleware-trace", "global,base,first,second");
    app.get("/staff/settings")
        .header("x-pass", "1")
        .with_cookies_from(&submitted)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.state.name", "North Studio");
    app.post("/staff/settings")
        .header("x-pass", "1")
        .header("x-inertia", "true")
        .json(body)
        .await
        .assert_status(400);
    app.post("/staff/settings")
        .header("x-pass", "1")
        .await
        .assert_status(415);
    app.post("/staff/settings")
        .header("x-pass", "1")
        .json(json!({ "padding": "x".repeat(512 * 1024) }))
        .await
        .assert_status(413);
}
