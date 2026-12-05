use laravel::testing::prelude::*;

#[laravel::test]
async fn a_panel_redirects_to_its_first_page(app: Application) {
    app.get("/admin").await.assert_redirect_to("/admin/dashboard");
}

#[laravel::test]
async fn a_panel_page_sends_its_navigation_and_schema(app: Application) {
    app.get("/admin/settings")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.brandName", "Admin")
        .equals(
            "panel.navigation",
            json!([
                { "label": "Dashboard", "url": "/admin/dashboard", "isActive": false },
                { "label": "Settings", "url": "/admin/settings", "isActive": true },
            ]),
        )
        .equals("page.title", "Settings")
        .equals(
            "page.schema",
            json!([{
                "type": "section",
                "props": { "heading": "General" },
                "schema": [{ "type": "text", "props": { "content": "Settings will appear here." } }],
            }]),
        );
}
