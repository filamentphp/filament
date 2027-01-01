mod common;

use app::models::{Product, User};
use app::seeders;
use laravel::testing::prelude::*;

#[laravel::test]
async fn global_search_opens_the_selected_product(app: Application) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let product = Product::query()
        .filter(Product::name.eq("Felt desk mat"))
        .first_or_fail()
        .await?;
    let url = format!("/admin/products?product={}", product.id);
    let admin = common::as_admin(&app).await;
    admin.get("/admin/dashboard").await.assert_inertia().equals(
        "panel.globalSearch.keyBindings",
        json!(["command+k", "ctrl+k"]),
    );
    admin.post("/admin/dashboard")
        .json(json!({"component":"filament:globalSearch", "method":"getResults", "arguments":{"search":"desk"}}))
        .await.assert_ok()
        .assert_json_path("result.0.results.0.title", "Oak desk lamp")
        .assert_json_path("result.0.results.1.url", url.clone())
        .assert_json_path("result.0.results.1.details", json!([{"label":"In stock", "value":"0"}]));
    admin
        .get(url)
        .await
        .assert_inertia()
        .equals("page.schema.2.props.heading", product.name);
    admin
        .get("/admin/products?product=invalid")
        .await
        .assert_not_found();
    Ok(())
}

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
        .equals("panel.sidebarCollapsibleOnDesktop", true)
        .equals(
            "panel.navigation",
            json!([
                { "items": [
                    { "label": "Dashboard", "url": "/admin/dashboard", "icon": "heroicon-home", "active": true },
                    { "label": "Teams", "url": "/admin/teams", "icon": "heroicon-o-users", "active": false },
                    { "label": "Projects", "url": "/admin/projects", "icon": "heroicon-o-folder", "active": false },
                    { "label": "Discussions", "url": "/admin/discussions", "icon": "heroicon-o-chat-bubble-left-right", "active": false },
                    { "label": "Collaboration center", "url": "/admin/collaboration-center", "icon": "heroicon-o-inbox", "active": false },
                    { "label": "Products", "url": "/admin/products", "icon": "heroicon-o-shopping-bag", "active": false },
                    { "label": "Inbox", "url": "/admin/inbox", "icon": "heroicon-o-inbox-stack", "active": false },
                    { "label": "Invoices", "url": "/admin/invoices", "active": false },
                ] },
                { "label": "Components", "icon": "heroicon-o-rectangle-stack", "collapsed": true, "items": [
                    { "label": "Sections", "url": "/admin/sections", "active": false },
                    { "label": "Callouts", "url": "/admin/callouts", "active": false },
                    { "label": "Empty states", "url": "/admin/empty-states", "active": false },
                    { "label": "Icons", "url": "/admin/icons", "active": false },
                    { "label": "Images", "url": "/admin/images", "active": false },
                    { "label": "Project tables", "url": "/admin/tables", "active": false },
                ] },
                { "label": "Forms", "icon": "heroicon-o-pencil-square", "collapsed": true, "items": [
                    { "label": "Contact", "url": "/admin/contact", "active": false },
                    { "label": "Publishing", "url": "/admin/publishing", "active": false },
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
async fn the_project_table_opens_the_selected_project(app: Application) {
    let app = common::as_admin(&app).await;
    app.get("/admin/tables")
        .await
        .assert_inertia()
        .equals("page.schema.1.props.total", 11)
        .equals("page.schema.1.props.records.0.key", "p1");

    app.post("/admin/tables")
        .json(json!({"component":"recent", "method":"getRecords", "arguments":{"search":"Mobile checkout", "sort":"team_then_name"}}))
        .await
        .assert_ok()
        .assert_json_path("result.total", 2)
        .assert_json_path("result.records.0.key", "p9")
        .assert_json_path("result.records.1.key", "p7");
    app.post("/admin/tables")
        .json(json!({"component":"recent", "method":"getRecords", "arguments":{"search":"Mobile checkout", "columnSearches":{"team":"platform"}}}))
        .await
        .assert_ok()
        .assert_json_path("result.total", 1)
        .assert_json_path("result.records.0.key", "p9");
    app.post("/admin/tables")
        .json(json!({"component":"recent", "method":"openRecord", "arguments":{"filters":{"status":"open"},"page":2,"key":"p9"}}))
        .await
        .assert_ok()
        .assert_json_path("result", "/admin/tables?project=p9");
    app.get("/admin/tables?project=p9")
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.content",
            "Selected project: Mobile checkout",
        );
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
