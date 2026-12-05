use app::models::User;
use laravel::testing::prelude::*;

#[laravel::test]
async fn the_admin_panel_lists_its_pages(app: Application) {
    app.get("/admin").await.assert_redirect_to("/admin/dashboard");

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
        );
}

#[laravel::test]
async fn the_app_panel_requires_login(app: Application) {
    app.get("/app").await.assert_status(401);
    app.get("/app/dashboard").await.assert_status(401);

    let user = User::factory().create().await.expect("user");

    app.get("/app/dashboard").acting_as(&user).await.assert_ok();
}
