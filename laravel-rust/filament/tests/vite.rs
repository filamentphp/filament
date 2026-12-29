//! The root helper selects isolated entries and preserves Laravel's Vite integration.

use filament::Panel;
use laravel::Application;
use laravel::inertia::{self, RootPage};
use laravel::testing::prelude::*;
use laravel::view::{self, Html};

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        view::use_csp_nonce("asset-nonce");
        page.view("assets::app").render()
    }
}

fn app(mode: &str) -> Application {
    Application::configure()
        .for_testing(format!(
            "{}/tests/fixtures/vite/{mode}",
            env!("CARGO_MANIFEST_DIR")
        ))
        .with_env("APP_DEBUG", "true")
        .with_env("ASSET_URL", "https://cdn.example.test")
        .with_views(|views, _| {
            views.namespace(
                "assets",
                concat!(env!("CARGO_MANIFEST_DIR"), "/tests/fixtures/vite"),
            );
        })
        .with_providers(|providers| {
            providers.add(Panel::new("default"));
            providers.add(Panel::new("admin").vite_theme("resources/css/admin.css"));
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/", || async {
                    inertia::render("Welcome", serde_json::json!({}))
                });
            });
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
        .create()
}

#[laravel::test]
async fn the_helper_keeps_hot_panel_and_application_entries_isolated_and_ordered() {
    let app = app("hot");

    for (path, theme) in [
        (
            "/default/dashboard",
            "node_modules/@filament-hq/ui/core/theme.css",
        ),
        ("/admin/dashboard", "resources/css/admin.css"),
        ("/", "resources/css/app.css"),
    ] {
        let response = app.get(path).await;
        response.assert_ok();
        let html = response.text();
        assert_eq!(html.matches("/@react-refresh").count(), 1);
        assert_eq!(html.matches("/@vite/client").count(), 1);
        assert_eq!(
            html.matches(&format!("http://localhost:5173/{theme}"))
                .count(),
            1
        );
        let refresh = html.find("/@react-refresh").unwrap();
        let style = html.find(theme).unwrap();
        let entry = html.find("resources/js/console.tsx").unwrap();
        assert!(refresh < style && style < entry);
        if path == "/" {
            assert!(!html.contains("@filament-hq"));
            assert!(!html.contains("resources/css/admin.css"));
        } else {
            assert!(
                entry
                    < html
                        .find("node_modules/@filament-hq/ui/react/pages/page.tsx")
                        .unwrap()
            );
            assert!(!html.contains("resources/css/app.css"));
        }
        assert!(html.contains("nonce=\"asset-nonce\""));
        // Laravel's view helper adds backend reload support as well as Vite's client.
        assert!(html.contains("laravel:restarted"));
    }
}

#[laravel::test]
async fn the_helper_uses_manifest_assets_and_integrity_without_development_scripts() {
    let app = app("production");
    let response = app.get("/admin/dashboard").await;
    response.assert_ok();
    let html = response.text();
    for expected in [
        "https://cdn.example.test/build/assets/admin.css",
        "https://cdn.example.test/build/assets/app.js",
        "https://cdn.example.test/build/assets/page.js",
        "integrity=\"sha384-theme\"",
        "integrity=\"sha384-app\"",
        "nonce=\"asset-nonce\"",
    ] {
        assert!(html.contains(expected), "missing {expected}: {html}");
    }
    for excluded in [
        "@react-refresh",
        "@vite/client",
        "laravel:restarted",
        "/build/assets/default.css",
        "/build/assets/app.css",
    ] {
        assert!(!html.contains(excluded), "unexpected {excluded}");
    }
}
