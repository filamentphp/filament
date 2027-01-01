//! Panels: their routes, paths, navigation, theme, and middleware.

use crate::common;

use filament::actions::{Action, ActionGroup};
use filament::expression::state;
use filament::forms::{Form, Select, TextInput};
use filament::navigation::{NavigationGroup, NavigationItem};
use filament::notifications::Notification;
use filament::schemas::{Method, Section, Text};
use filament::testing::page;
use filament::{
    Breadcrumb, Color, Context, Heroicon, HtmlString, Page, Panel, Plugin, Schema, Subject,
};
use laravel::OrAbort;
use laravel::auth::{self, Access};
use laravel::cookie::EncryptCookies;
use laravel::hash::PasswordHash;
use laravel::http::client::Attachment;
use laravel::http::middleware::PreventRequestForgery;
use laravel::http::{Middleware, MiddlewareGroup, Next, Request, Response, middleware};
use laravel::inertia;
use laravel::session::StartSession;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::common::{Submission, Submitted};

fn pages() -> [Page; 2] {
    [
        Page::new("dashboard").title("Dashboard"),
        Page::new("settings")
            .title("Settings")
            .content([Text::new("Hello")]),
    ]
}

#[laravel::test]
async fn page_headers_keep_content_keys_and_only_dispatch_the_visible_actions() {
    let export = |result: &'static str| {
        Action::new("export").action(Method::write(move |_: Context, _: Value| async move {
            Ok(result)
        }))
    };
    let reports = Page::new("reports")
        .heading("Old heading")
        .heading(("Reports", export("Heading")))
        .subheading(Schema::center([export("Subheading")]))
        .header([export("Replaced")])
        .header(Schema::default())
        .header_actions([ActionGroup::new("tools").actions([export("Header")])])
        .content([export("Content")]);
    let custom = Page::new("summary")
        .heading("Summary")
        .subheading([export("Hidden")])
        .breadcrumbs(|_: Context| async { Err(laravel::Error::msg("replaced trail")) })
        .header_actions([export("Hidden")])
        .header(Schema::new((Text::new("Quarterly reports"), export("Custom"))).columns(2))
        .footer([export("Footer")]);
    let simple = Page::simple("join")
        .breadcrumb("Join")
        .header([export("Hidden")])
        .footer([Text::new("Help")]);
    let app = common::app([Panel::new("admin").pages([reports, custom, simple])]);
    app.get("/admin/reports")
        .await
        .assert_ok()
        .assert_inertia()
        .missing("page.breadcrumbs")
        .equals("page.heading", "Reports")
        .equals("page.headingSchema.1.key", "heading.export")
        .equals("page.subheadingSchema.0.key", "subheading.export")
        .equals("page.subheadingLayout.alignment", "center")
        .equals(
            "page.headerActions.0.schema.0.key",
            "headerActions.tools.export",
        )
        .equals("page.schema.0.key", "export");
    app.get("/admin/summary")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.heading", "Summary")
        .missing("page.breadcrumbs")
        .missing("page.subheadingSchema")
        .missing("page.headerActions")
        .equals("page.headerLayout.columns.lg", 2)
        .equals("page.header.1.key", "header.export")
        .equals("page.footer.0.key", "footer.export");
    app.get("/admin/join")
        .await
        .assert_ok()
        .assert_inertia()
        .missing("page.breadcrumbs")
        .missing("page.header")
        .equals("page.footer.0.props.content", "Help");
    let call = |path: &str, key: &str| {
        app.post(path)
            .json(common::call(key, "action", json!({}), json!({})))
    };
    call("/admin/reports", "heading.export")
        .await
        .assert_ok()
        .assert_json_path("result", "Heading");
    call("/admin/reports", "subheading.export")
        .await
        .assert_ok()
        .assert_json_path("result", "Subheading");
    call("/admin/reports", "headerActions.tools.export")
        .await
        .assert_ok()
        .assert_json_path("result", "Header");
    call("/admin/reports", "export")
        .await
        .assert_ok()
        .assert_json_path("result", "Content");
    call("/admin/summary", "header.export")
        .await
        .assert_ok()
        .assert_json_path("result", "Custom");
    call("/admin/summary", "footer.export")
        .await
        .assert_ok()
        .assert_json_path("result", "Footer");
    call("/admin/summary", "subheading.export")
        .await
        .assert_not_found();
    call("/admin/summary", "headerActions.export")
        .await
        .assert_not_found();
    call("/admin/join", "header.export")
        .await
        .assert_not_found();
}

#[laravel::test]
async fn page_areas_require_a_keyed_component_for_lazy_loading() {
    let reports = Page::new("reports").footer(Schema::center(["Totals"]).lazy_loaded(true));
    let app = common::app([Panel::new("admin").pages([reports])]);
    let error = app.boot().await.unwrap_err().to_string();
    assert!(error.contains("keyed component"), "{error}");
}

#[laravel::test]
async fn page_breadcrumbs_replace_the_default_trail_for_the_current_request() {
    let reports = Page::new("reports")
        .breadcrumb("Reports")
        .breadcrumbs([Breadcrumb::new("Replaced")])
        .breadcrumbs(|context: Context| async move {
            let year = context.request().header("X-Year").or_abort(400)?;
            Ok(vec![
                Breadcrumb::new(HtmlString::new("<strong>Reports</strong>")).url("/admin/reports"),
                Breadcrumb::new(year),
            ])
        });
    let summary = Page::new("summary").breadcrumb("Overview");
    let help = Page::new("help")
        .breadcrumb("Help")
        .breadcrumbs([])
        .footer([Action::new("contact").url("/support")]);
    let app = common::app([Panel::new("admin").pages([reports, summary, help])]);
    for year in ["2025", "2026"] {
        app.get("/admin/reports")
            .header("X-Year", year)
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.breadcrumbs.0.label.plain", "Reports")
            .equals("page.breadcrumbs.0.url", "/admin/reports")
            .equals("page.breadcrumbs.1.label", year);
    }
    app.get("/admin/summary")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.breadcrumbs", json!([{"label":"Overview"}]));
    page(&app, "/admin/help")
        .await
        .assert_action_exists("contact")
        .response
        .assert_inertia()
        .missing("page.breadcrumbs");
}

#[laravel::test]
async fn popups_cross_a_redirect_without_replaying_on_reload() {
    #[middleware]
    async fn publish(request: Request, next: Next) -> laravel::Result<Response> {
        if request.header("x-publish").is_some() {
            Notification::new()
                .id("post")
                .title("Published")
                .persistent(true)
                .send(&request)
                .await?;
        }
        Ok(next.run(request).await)
    }

    let app = common::app([Panel::new("admin")
        .middleware(publish)
        .notification_duration(8500)
        .pages(pages())]);
    let redirect = app.get("/admin").header("x-publish", "1").await;
    redirect.assert_redirect_to("/admin/dashboard");
    let page = app
        .get("/admin/dashboard")
        .header("x-inertia", "true")
        .with_cookies_from(&redirect)
        .await;
    page.assert_ok()
        .assert_json_path("props.panel.notifications.duration", 8500)
        .assert_json_path(
            "flash.filamentNotifications.0",
            json!({"id":"post", "title":"Published", "persistent":true}),
        );
    app.get("/admin/dashboard")
        .header("x-inertia", "true")
        .with_cookies_from(&page)
        .await
        .assert_ok()
        .assert_json_missing_path("flash.filamentNotifications");
}

#[laravel::test]
async fn a_panel_redirects_to_its_first_page() {
    let app = common::app([Panel::new("admin").pages(pages())]);

    app.get("/admin")
        .await
        .assert_redirect_to("/admin/dashboard");
}

#[laravel::test]
async fn simple_pages_only_appear_in_navigation_when_registered() {
    let app = common::app([Panel::new("admin").pages([
        Page::simple("onboarding"),
        Page::new("dashboard"),
        Page::simple("welcome").register_navigation(true),
    ])]);

    app.get("/admin")
        .await
        .assert_redirect_to("/admin/dashboard");
    app.get("/admin/dashboard")
        .await
        .assert_inertia()
        .missing("page.simple")
        .equals("panel.navigation.0.items.0.url", "/admin/dashboard")
        .equals("panel.navigation.0.items.1.url", "/admin/welcome")
        .missing("panel.navigation.0.items.2");
    app.get("/admin/welcome")
        .await
        .assert_inertia()
        .equals("page.simple", true)
        .equals("panel.navigation.0.items.1.active", true);
    app.get("/admin/onboarding")
        .await
        .assert_inertia()
        .equals("page.simple", true)
        .equals("page.schema", json!([]));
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
        .equals("panel.navigation.0.items.1.url", "/backend/settings");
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
        .equals("panel.navigation.0.items.0.url", "/dashboard");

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
            json!([{ "items": [
                { "label": "Dashboard", "url": "/admin/dashboard", "active": false },
                { "label": "Settings", "url": "/admin/settings", "active": true },
            ] }]),
        )
        .equals("page.title", "Settings")
        .equals("page.heading", "Settings");
}

#[laravel::test]
async fn a_panel_has_a_default_dashboard_and_the_app_name_as_its_brand_name() {
    let app = common::app([Panel::new("admin")]);

    app.get("/admin")
        .await
        .assert_redirect_to("/admin/dashboard");
    app.get("/admin/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "panel",
            json!({
                "id": "admin",
                "path": "/admin",
                "brandName": "Laravel",
                "navigation": [{ "items": [
                    { "label": "Dashboard", "url": "/admin/dashboard", "active": true },
                ] }],
            }),
        )
        .equals(
            "page",
            json!({
                "title": "Dashboard",
                "heading": "Dashboard",
                "methodsUrl": "/admin/dashboard",
                "schema": [],
            }),
        );
}

#[laravel::test]
async fn a_page_title_defaults_to_its_slug_as_a_headline() {
    let app = common::app([Panel::new("admin").pages([Page::new("weekly-reports")])]);

    app.get("/admin/weekly-reports")
        .await
        .assert_inertia()
        .equals("page.title", "Weekly Reports")
        .equals("page.heading", "Weekly Reports")
        .equals("panel.navigation.0.items.0.label", "Weekly Reports");
}

#[laravel::test]
async fn a_panel_sorts_groups_and_hides_navigation_items_and_sends_page_headings() {
    let app = common::configure([
        Panel::new("admin").brand_name("").pages([
            Page::new("site-settings")
                .title("")
                .heading("")
                .navigation_label("")
                .navigation_group("Settings")
                .navigation_icon("heroicon-o-cog")
                .active_navigation_icon("heroicon-s-cog"),
            Page::new("billing")
                .navigation_group("Settings")
                .navigation_sort(-2),
            Page::new("reports")
                .navigation_label("All reports")
                .navigation_icon(Heroicon::ChartBar)
                .active_navigation_icon("")
                .navigation_group("")
                .navigation_sort(2),
            Page::new("audit").register_navigation(false),
            Page::new("home")
                .title("Overview")
                .heading("Welcome back")
                .subheading("Here is what changed.")
                .navigation_sort(1),
            Page::new("help").subheading("").navigation_icon(""),
        ]),
        Panel::new("staff").pages([
            Page::new("audit").register_navigation(false),
            Page::new("reports"),
        ]),
        Panel::new("hidden").pages([Page::new("audit").register_navigation(false)]),
    ])
    .with_env("APP_NAME", "Acme")
    .create();

    app.get("/admin/site-settings")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.brandName", "Acme")
        .equals("page.title", "Site Settings")
        .equals("page.heading", "Site Settings")
        .missing("page.subheading")
        .equals(
            "panel.navigation",
            json!([
                { "items": [
                    { "label": "Help", "url": "/admin/help", "active": false },
                    { "label": "Overview", "url": "/admin/home", "active": false },
                    { "label": "All reports", "url": "/admin/reports", "icon": "heroicon-chart-bar", "active": false },
                ] },
                { "label": "Settings", "items": [
                    { "label": "Billing", "url": "/admin/billing", "active": false },
                    { "label": "Site Settings", "url": "/admin/site-settings", "icon": "heroicon-s-cog", "active": true },
                ] },
            ]),
        );

    app.get("/admin/home")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.title", "Overview")
        .equals("page.heading", "Welcome back")
        .equals("page.subheading", "Here is what changed.")
        .equals("panel.navigation.1.items.1.icon", "heroicon-o-cog");
    // A page left out of the navigation is still served, and the panel's path redirects to the
    // first navigation item, or the first page when every page is left out.
    app.get("/admin/audit")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.title", "Audit");
    // Empty strings count as unset.
    app.get("/admin/reports")
        .await
        .assert_inertia()
        .equals("panel.navigation.0.items.2.icon", "heroicon-chart-bar");
    app.get("/admin/help")
        .await
        .assert_inertia()
        .missing("page.subheading")
        .missing("panel.navigation.0.items.0.icon");
    app.get("/admin").await.assert_redirect_to("/admin/help");
    app.get("/staff").await.assert_redirect_to("/staff/reports");
    app.get("/hidden").await.assert_redirect_to("/hidden/audit");
}

#[derive(Clone, Default, auth::Authenticatable)]
struct Shopper {
    id: u64,
    staff: bool,
    orders: usize,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

async fn is_staff(context: Context) -> laravel::Result<bool> {
    Ok(context
        .request()
        .user::<Shopper>()
        .await?
        .or_abort(401)?
        .staff)
}

struct Staff;

impl Plugin for Staff {
    fn register(&self, panel: Panel) -> Panel {
        panel.pages([Page::new("staff")
            .authorize_access(|context: Context| async move {
                Ok(if is_staff(context).await? {
                    Access::allow()
                } else {
                    Access::deny_with_status(451)
                })
            })
            .navigation_group("Staff")
            .navigation_badge(|context: Context| async move {
                assert!(is_staff(context).await?);
                Ok("1".to_owned())
            })
            .content((
                Form::new("details").schema([TextInput::new("name")]),
                Form::new("direct")
                    .submit_directly(true)
                    .schema([TextInput::new("name")]),
            ))])
    }
}

#[laravel::test]
async fn navigation_and_plugin_access_follow_the_user_on_every_request() {
    let app = common::app([Panel::new("shop")
        .plugin(Staff)
        .pages([
            Page::new("archive").register_navigation(is_staff),
            Page::new("orders")
                .navigation_parent_item("manage")
                .navigation_badge(|context: Context| async move {
                    let user = context.request().user::<Shopper>().await?.or_abort(401)?;
                    Ok(user.orders.to_string())
                }),
        ])
        .navigation_items([
            NavigationItem::new("Help").url("/help").visible(is_staff),
            NavigationItem::new("Manage")
                .key("manage")
                .child_items([NavigationItem::new("Export").url("/export").sort(2)]),
        ])]);
    let mut user = Shopper {
        id: 1,
        staff: true,
        orders: 7,
        ..Shopper::default()
    };
    app.get("/shop/staff")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.navigation.0.items.0.label", "Help")
        .equals("panel.navigation.0.items.1.childItems.0.badge", "7")
        .equals("panel.navigation.0.items.2.label", "Archive")
        .equals("panel.navigation.1.items.0.active", true);

    user.staff = false;
    app.get("/shop/staff")
        .acting_as(&user)
        .await
        .assert_status(451);
    for body in [
        common::submit_to("details", json!({"name":"New"})),
        common::call("details", "afterStateUpdated", json!({}), json!({})),
    ] {
        app.post("/shop/staff")
            .acting_as(&user)
            .json(body)
            .await
            .assert_status(451);
    }
    app.post("/shop/staff")
        .acting_as(&user)
        .header("X-Filament-Form", "direct")
        .form([("name", "New")])
        .await
        .assert_status(451);

    let guest = Shopper {
        id: 2,
        ..Shopper::default()
    };
    app.get("/shop")
        .acting_as(&guest)
        .await
        .assert_redirect_to("/shop/orders");
    app.get("/shop/archive")
        .acting_as(&guest)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.navigation.0.items.0.label", "Manage")
        .equals("panel.navigation.0.items.0.childItems.0.badge", "0")
        .equals("panel.navigation.0.items.0.childItems.1.label", "Export")
        .missing("panel.navigation.0.items.0.childItems.2")
        .missing("panel.navigation.0.items.1")
        .missing("panel.navigation.1");
}

#[laravel::test]
async fn navigation_home_skips_custom_links_and_denials_but_propagates_policy_failures() {
    let denied = Page::new("billing").authorize_access(Access::deny_as_not_found());
    let help = NavigationItem::new("Help").url("/admin");
    let app = common::app([
        Panel::new("admin").navigation_items([help.clone()]).pages([
            denied.clone(),
            Page::new("archive")
                .authorize_access(Access::deny_as_not_found())
                .without_authorize_access()
                .register_navigation(false),
        ]),
        Panel::new("staff").navigation_items([help]).pages([denied]),
        Panel::new("news").pages([
            Page::new("reports")
                .register_navigation(false)
                .authorize_access(|_: Context| async { Err(laravel::Error::msg("policy failed")) }),
            Page::new("latest"),
        ]),
        Panel::new("broken").pages([Page::new("reports")
            .authorize_access(|_: Context| async { Err(laravel::Error::msg("policy failed")) })]),
    ]);
    app.get("/news").await.assert_redirect_to("/news/latest");
    app.get("/news/latest").await.assert_ok();
    app.get("/admin").await.assert_redirect_to("/admin/archive");
    app.get("/staff").await.assert_forbidden();
    app.get("/staff/billing").await.assert_not_found();
    app.get("/broken").await.assert_server_error();
    app.get("/broken/reports").await.assert_server_error();
}

#[laravel::test]
async fn navigation_resolves_badges_attributes_and_activity_only_on_their_own_items() {
    let app = common::app([Panel::new("shop")
        .pages([
            Page::new("orders")
                .navigation_label("Purchases")
                .navigation_badge("  ")
                .navigation_badge_color(Color::Danger),
            Page::new("archive")
                .navigation_parent_item("Purchases")
                .navigation_badge("Old")
                .without_navigation_badge(),
        ])
        .navigation_items([
            NavigationItem::new("Invoices")
                .url("/invoices")
                .parent_item("orders")
                .icon("inactive")
                .active_icon("current")
                .active_when(|context: Context| async move {
                    Ok(context.request().path() == "/shop/archive")
                })
                .badge("0")
                .badge_color(|_: Context, badge: String| async move {
                    Ok(if badge == "0" {
                        Color::Success
                    } else {
                        Color::Danger
                    })
                })
                .badge_tooltip(
                    |_: Context, badge: String| async move { Ok(format!("{badge} due")) },
                )
                .extra_attributes([("id", "old")])
                .extra_attributes(json!({"class":"one", "title":"old"}))
                .merge_extra_attributes(json!({"class":"two", "title":false, "data-open":true})),
            NavigationItem::new("Hidden")
                .visible(true)
                .hidden(true)
                .url("/hidden"),
            NavigationItem::new("Empty").group("Empty"),
        ])
        .navigation_items([
            NavigationItem::new("Help")
                .key("old")
                .without_key()
                .url("/help")
                .badge("Old")
                .badge_color(Color::Info)
                .badge("New"),
            NavigationItem::new("News")
                .url("/news")
                .badge("Old")
                .without_badge(),
        ])]);
    app.get("/shop/archive")
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "panel.navigation",
            json!([{ "items": [
                { "label": "Help", "key": "Help", "custom": true, "url": "/help", "active": false, "badge": "New" },
                { "label": "News", "key": "News", "custom": true, "url": "/news", "active": false },
                { "label": "Purchases", "url": "/shop/orders", "active": false, "childItems": [
                    {
                        "label": "Invoices", "key": "Invoices", "custom": true, "url": "/invoices",
                        "active": true, "icon": "current", "badge": "0", "badgeColor": "success",
                        "badgeTooltip": "0 due", "extraAttributes": { "class": "one two", "data-open": true },
                    },
                    { "label": "Archive", "url": "/shop/archive", "active": true }
                ] }
            ] }]),
        );
    app.get("/shop/orders")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.navigation.0.items.2.active", true)
        .equals("panel.navigation.0.items.2.childItems.0.active", false)
        .equals("panel.navigation.0.items.2.childItems.0.icon", "inactive")
        .equals("panel.navigation.0.items.2.childItems.1.active", false);
}

#[laravel::test]
async fn a_panel_page_loads_the_default_theme_or_its_own() {
    let app = common::app([
        Panel::new("admin").pages(pages()),
        Panel::new("app").vite_theme("resources/css/filament/app/theme.css"),
    ]);

    let response = app.get("/admin/dashboard").await;
    let view = common::view_data(&response);
    assert_eq!(
        view["filament"]["theme"],
        "node_modules/@filament-hq/ui/core/theme.css"
    );
    assert_eq!(
        view["filament"]["page"],
        "node_modules/@filament-hq/ui/react/pages/page.tsx"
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
async fn direct_submissions_use_the_absolute_key_and_redirect_with_the_original_query() {
    let submitted = Submitted::default();
    let app = common::app([Panel::new("admin").pages([
        Page::new("preferences").content((
            Form::new("other").submit_directly(true).hidden(true),
            Section::new("Project")
                .key("projet + été")
                .schema([submitted
                    .form()
                    .submit_directly(true)
                    .schema([TextInput::new("code").required(true).min_length(4)])]),
        )),
        Page::simple("edit").content([Form::new("settings")
            .submit_directly(true)
            .submit_directly(false)]),
    ])]);
    let url = "/admin/preferences?record=project%2F42&filters%5B%5D=open&filters%5B%5D=mine";
    let key = "projet%20%2B%20%C3%A9t%C3%A9.settings";
    let large = "x".repeat(260 * 1024);
    app.post(url)
        .header("X-Filament-Form", key)
        .form([("code", large.as_str()), ("other", large.as_str())])
        .attach("file", Attachment::from_data("file", "test.txt"))
        .await
        .assert_status(413);
    app.get(url)
        .await
        .assert_inertia()
        .component("filament/Page")
        .missing("page.simple")
        .equals("page.methodsUrl", url)
        .equals("page.schema.1.schema.0.props.submitDirectly", true);
    for invalid in ["other", "settings", "missing", ""] {
        app.post(url)
            .header("X-Filament-Form", invalid)
            .json(json!({"code": "secret"}))
            .await
            .assert_not_found();
    }
    app.post(url)
        .from(url)
        .header("X-Filament-Form", key)
        .header("X-Inertia", "true")
        .form([("code", "abc")])
        .await
        .assert_redirect_back_with_errors(&["code"])
        .assert_session_missing("_old_input");
    assert!(submitted.get().is_none());
    app.post(url)
        .header("X-Inertia", "true")
        .header("X-Filament-Form", key)
        .form([("code", "secret"), ("form", "other")])
        .await
        .assert_redirect_to(url);
    assert_eq!(submitted.get(), Some(json!({"code":"secret"})));
    app.get("/admin/edit")
        .await
        .assert_inertia()
        .missing("page.submitUrl")
        .missing("page.schema.0.props.submitDirectly")
        .equals("page.methodsUrl", "/admin/edit");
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
            Page::new("edit").content([Form::new("form").subject(subject).schema((
                TextInput::new("title"),
                Text::new(|context: Context| async move {
                    Ok(context
                        .subject::<RoutedRecord>()?
                        .expect("record")
                        .id
                        .clone())
                }),
            ))]),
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
            Page::new("settings").content([Form::new("settings").schema([Select::new("country")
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
        .pages([Page::new("settings").content([Form::new("settings")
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
        .assert_status(403);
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

#[laravel::test]
async fn each_navigation_groups_call_adds_to_the_registered_groups() {
    let app = common::app([Panel::new("admin")
        .navigation_groups(["Reports"])
        .navigation_groups([NavigationGroup::new("Settings").icon(Heroicon::OutlinedCog6Tooth)])
        .pages([
            Page::new("billing").navigation_group("Settings"),
            Page::new("weekly").navigation_group("Reports"),
        ])]);

    app.get("/admin").await.assert_redirect_to("/admin/weekly");
    app.get("/admin/billing").await.assert_inertia().equals(
        "panel.navigation",
        json!([
            { "label": "Reports", "items": [
                { "label": "Weekly", "url": "/admin/weekly", "active": false },
            ] },
            { "label": "Settings", "icon": "heroicon-o-cog-6-tooth", "items": [
                { "label": "Billing", "url": "/admin/billing", "active": true },
            ] },
        ]),
    );
}

#[laravel::test]
async fn navigation_groups_from_an_enum_resolve_collapse_settings_per_request() {
    enum Group {
        Shop,
        Settings,
    }

    impl From<Group> for NavigationGroup {
        fn from(group: Group) -> Self {
            match group {
                Group::Shop => Self::new("Shop").collapsible(true).collapsed(false),
                Group::Settings => Self::new("Settings").collapsed(|context: Context| async move {
                    Ok(context.request().header("Compact").is_some())
                }),
            }
        }
    }

    let app = common::app([Panel::new("admin")
        .top_navigation(|context: Context| async move {
            Ok(context.request().header("Compact").is_some())
        })
        .collapsible_navigation_groups(|context: Context| async move {
            Ok(context.request().header("Compact").is_none())
        })
        .navigation_groups([Group::Shop, Group::Settings])
        .pages([
            Page::new("dashboard"),
            Page::new("orders").navigation_group("Shop"),
            Page::new("billing").navigation_group("Settings"),
            Page::new("weekly").navigation_group("Reports"),
        ])]);

    app.get("/admin/dashboard")
        .await
        .assert_inertia()
        .missing("panel.topNavigation")
        .equals("panel.navigation.1.collapsible", false)
        .equals("panel.navigation.2.collapsible", false)
        .missing("panel.navigation.2.collapsed")
        .missing("panel.navigation.3.collapsible");
    app.get("/admin/dashboard")
        .header("Compact", "yes")
        .await
        .assert_inertia()
        .equals("panel.topNavigation", true)
        .missing("panel.navigation.0.collapsible")
        .missing("panel.navigation.2.collapsible")
        .equals("panel.navigation.2.collapsed", true)
        .equals("panel.navigation.3.collapsible", false);
}

#[laravel::test]
async fn simple_pages_keep_navigation_items_without_resolving_layout_callbacks() {
    let unexpected = |_: Context| async { Err(laravel::Error::msg("unexpected layout callback")) };
    let app = common::app([Panel::new("admin")
        .top_navigation(unexpected)
        .sidebar_collapsible_on_desktop(unexpected)
        .sidebar_fully_collapsible_on_desktop(unexpected)
        .collapsible_navigation_groups(unexpected)
        .navigation_groups([NavigationGroup::new("Shop").collapsed(unexpected)])
        .pages([
            Page::simple("welcome")
                .register_navigation(true)
                .navigation_group("Shop"),
            Page::new("billing").navigation_group("Settings"),
        ])]);

    app.get("/admin/welcome")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.navigation.0.items.0.active", true)
        .equals("panel.navigation.1.items.0.active", false);
}

#[test]
#[should_panic(expected = "navigation settings do not support form expressions")]
fn panel_navigation_rejects_form_expressions() {
    let _ = Panel::new("admin").sidebar_collapsible_on_desktop(state("compact").is_true());
}

#[test]
#[should_panic(expected = "navigation settings do not support form expressions")]
fn navigation_groups_reject_form_expressions() {
    let _ = NavigationGroup::new("Shop").collapsed(state("compact").is_true());
}

#[laravel::test]
async fn pages_get_their_error_notifications_by_status_code_outside_debug_mode() {
    let app = common::configure([
        Panel::new("admin")
            .register_error_notification("An error occurred", |_: Context| async {
                Ok("Please try again.".to_owned())
            })
            .register_error_notification_for(404, "Record not found", "It may have been deleted.")
            .hidden_error_notification(403)
            .disabled_error_notification(503)
            .pages([
                Page::new("dashboard"),
                Page::new("reports")
                    .register_error_notification_for(404, "Report missing", "")
                    .disabled_error_notification(403),
                Page::new("audit").error_notifications(false),
            ]),
        Panel::new("office").error_notifications(false),
    ])
    .with_env("APP_DEBUG", "false")
    .create();
    let visit = async |url: &str| app.get(url).header("x-inertia", "true").await;

    visit("/admin/dashboard").await.assert_json_path(
        "props.page.errorNotifications",
        json!({
            "": {"title": "An error occurred", "body": "Please try again."},
            "403": {"hidden": true},
            "404": {"title": "Record not found", "body": "It may have been deleted."},
            "419": {"title": "This page has expired", "body": "Reload the page to continue."},
            "503": {"disabled": true},
        }),
    );
    visit("/admin/reports")
        .await
        .assert_json_path(
            "props.page.errorNotifications.404",
            json!({"title": "Report missing"}),
        )
        .assert_json_path(
            "props.page.errorNotifications.403",
            json!({"disabled": true}),
        )
        .assert_json_path(
            "props.page.errorNotifications.503",
            json!({"disabled": true}),
        );
    visit("/admin/audit")
        .await
        .assert_json_missing_path("props.page.errorNotifications");
    visit("/office/dashboard")
        .await
        .assert_json_missing_path("props.page.errorNotifications");
}

#[laravel::test]
async fn debug_mode_leaves_out_error_notifications() {
    common::app([Panel::new("admin")])
        .get("/admin/dashboard")
        .header("x-inertia", "true")
        .await
        .assert_json_missing_path("props.page.errorNotifications");
}
