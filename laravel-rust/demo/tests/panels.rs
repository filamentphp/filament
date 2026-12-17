mod common;

use app::models::User;
use laravel::testing::prelude::*;

#[laravel::test]
async fn the_admin_panel_lists_its_pages(app: Application) {
    let app = common::as_admin(&app).await;
    app.get("/admin")
        .await
        .assert_redirect_to("/admin/dashboard");

    app.get("/admin/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.brandName", "Admin")
        .equals(
            "panel.navigation",
            json!([
                { "items": [
                    { "label": "Dashboard", "url": "/admin/dashboard", "icon": "heroicon-home", "active": true },
                    { "label": "Sections", "url": "/admin/sections", "active": false },
                    { "label": "Contact", "url": "/admin/contact", "active": false },
                    { "label": "Publishing", "url": "/admin/publishing", "active": false },
                    { "label": "Teams", "url": "/admin/teams", "active": false },
                    { "label": "Projects", "url": "/admin/projects", "active": false },
                    { "label": "File uploads", "url": "/admin/file-uploads", "active": false },
                ] },
                { "label": "Settings", "icon": "heroicon-o-cog-6-tooth", "items": [
                    { "label": "Site settings", "url": "/admin/site", "active": false },
                    { "label": "Billing", "url": "/admin/billing", "active": false },
                    { "label": "Preferences", "url": "/admin/settings", "active": false },
                ] },
            ]),
        )
        .equals("page.subheading", "Your workspace at a glance.");
}

#[laravel::test]
async fn the_app_panel_requires_login(app: Application) {
    app.get("/app").await.assert_status(401);
    app.get("/app/dashboard").await.assert_status(401);
    let request = json!({ "component": "post", "method": "submit", "state": { "headline": "Not authorized" } });
    app.post("/app/posts")
        .json(request.clone())
        .await
        .assert_status(401)
        .assert_json_path("message", "Unauthenticated.");

    let user = User::factory().create().await.expect("user");

    app.get("/app/dashboard").acting_as(&user).await.assert_ok();
    app.post("/app/posts")
        .json(request)
        .await
        .assert_status(401)
        .assert_json_path("message", "Unauthenticated.");
    app.assert_database_count("posts", 0).await;
}

#[laravel::test]
async fn component_methods_are_not_inertia_visits(app: Application) {
    let app = common::as_admin(&app).await;
    app.post("/admin/settings")
        .header("x-inertia", "true")
        .json(json!({}))
        .await
        .assert_status(400)
        .assert_json_path(
            "message",
            "Component methods must be called with JSON, not an Inertia visit.",
        );
}
