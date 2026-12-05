use laravel::testing::prelude::*;

#[laravel::test]
async fn a_panel_redirects_to_its_first_page(app: Application) {
    app.get("/admin").await.assert_redirect_to("/admin/dashboard");
}

#[laravel::test]
async fn a_panel_page_sends_its_navigation_and_schema(app: Application) {
    app.get("/admin/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.brandName", "Admin")
        .equals(
            "panel.navigation",
            json!([
                { "label": "Dashboard", "url": "/admin/dashboard", "isActive": true },
                { "label": "Settings", "url": "/admin/settings", "isActive": false },
            ]),
        )
        .equals("page.title", "Dashboard")
        .equals(
            "page.schema",
            json!([{
                "type": "section",
                "props": {
                    "heading": "Welcome",
                    "description": "This page is a schema the Rust backend sends.",
                },
                "schema": [{
                    "type": "text",
                    "props": { "content": "Add pages to a panel with pages(), and content to a page with schema()." },
                }],
            }]),
        );
}
