//! Panel plugins: their pages, settings on each panel, and middleware.
#![cfg(feature = "database")]

use crate::common;

use std::future::ready;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::resources::pages::ListRecords;
use filament::resources::{Attribute, RegisteredResource, Resource};
use filament::schemas::Text;
use filament::tables::TextColumn;
use filament::{Context, HasTenants, Page, Panel, Plugin};
use laravel::OrAbort;
use laravel::auth::{self, Authenticatable};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::http::{Middleware, Next, Request, Response};
use laravel::model::{BelongsTo, model};
use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::migrations::tenancy as migrations;

#[model]
struct Organization {
    id: u64,
    #[column("handle")]
    slug: String,
}

#[model]
struct Project {
    id: u64,
    organization_id: Option<u64>,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
}

#[derive(Clone, auth::Authenticatable)]
struct Member {
    id: u64,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

impl HasTenants<Organization> for Member {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query().get().await
    }

    fn can_access_tenant(&self, _: &Organization) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(true))
    }
}

fn member() -> Member {
    Member {
        id: 1,
        password: None,
        remember_token: None,
    }
}

struct Reports {
    currency: String,
    requests: Option<CountRequests>,
}

impl Reports {
    fn new() -> Self {
        Self {
            currency: "USD".to_owned(),
            requests: None,
        }
    }

    fn currency(mut self, currency: &str) -> Self {
        currency.clone_into(&mut self.currency);
        self
    }

    fn count_requests(mut self, requests: &Arc<AtomicUsize>) -> Self {
        self.requests = Some(CountRequests(Arc::clone(requests)));
        self
    }
}

impl<User, Tenant> Plugin<User, Tenant> for Reports {
    fn register(&self, panel: Panel<User, Tenant>) -> Panel<User, Tenant> {
        let panel = panel.pages([Page::new("revenue").content([Text::new(
            |context: Context| async move {
                let reports = context.plugin::<Reports>().or_abort(404)?;
                Ok(format!("Revenue in {}", reports.currency))
            },
        )])]);
        match &self.requests {
            Some(requests) => panel.middleware(requests.clone()),
            None => panel,
        }
    }
}

/// Registers a resource on tenant and non-tenant panels with one implementation.
struct Catalogue;

impl<User: Authenticatable, Tenant> Plugin<User, Tenant> for Catalogue
where
    RegisteredResource<Tenant>: From<Resource<Project, User>>,
{
    fn register(&self, panel: Panel<User, Tenant>) -> Panel<User, Tenant> {
        panel.resources([Resource::new(Project::query)
            .attributes(Vec::<Attribute<_>>::new())
            .api(true)])
    }
}

#[derive(Clone)]
struct CountRequests(Arc<AtomicUsize>);

impl Middleware for CountRequests {
    async fn handle(&self, request: Request, next: Next) -> laravel::Result<Response> {
        self.0.fetch_add(1, Ordering::SeqCst);
        Ok(next.run(request).await)
    }
}

fn app(panels: impl IntoIterator<Item = Panel<Member>> + 'static) -> Application {
    common::configure([])
        .with_providers(|providers| {
            for panel in panels {
                providers.add(panel);
            }
        })
        .with_migrations(migrations())
        .create()
}

fn signed_in(id: &str) -> Panel<Member> {
    Panel::new(id).login::<Member>().can_access_panel(true)
}

async fn navigation_urls(request: TestRequest) -> Vec<String> {
    let page = request.header("x-inertia", "true").await;
    page.assert_ok().json()["props"]["panel"]["navigation"][0]["items"]
        .as_array()
        .expect("navigation items")
        .iter()
        .map(|item| item["url"].as_str().expect("url").to_owned())
        .collect()
}

async fn content(request: TestRequest) -> Value {
    let page = request.header("x-inertia", "true").await;
    page.assert_ok().json()["props"]["page"]["schema"][0]["props"]["content"].clone()
}

#[laravel::test]
async fn a_plugin_keeps_its_pages_whether_the_panel_sets_its_own_before_or_after_it() {
    let app = common::app([
        Panel::new("admin")
            .pages([Page::new("settings")])
            .plugin(Reports::new()),
        Panel::new("staff")
            .plugin(Reports::new())
            .pages([Page::new("settings")]),
        Panel::new("guest").plugin(Reports::new()),
    ]);

    assert_eq!(
        navigation_urls(app.get("/admin/settings")).await,
        ["/admin/settings", "/admin/revenue"]
    );
    assert_eq!(
        navigation_urls(app.get("/staff/settings")).await,
        ["/staff/settings", "/staff/revenue"]
    );
    assert_eq!(
        navigation_urls(app.get("/guest/dashboard")).await,
        ["/guest/dashboard", "/guest/revenue"]
    );
}

#[laravel::test]
async fn plugin_pages_come_before_resource_pages_in_the_navigation() {
    let projects = Resource::<_, Member>::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .pages([("index", ListRecords::route("/"))]);
    let app = app([signed_in("admin")
        .resources([projects])
        .plugin(Reports::new())
        .pages([Page::new("dashboard")])]);

    assert_eq!(
        navigation_urls(app.get("/admin/dashboard").acting_as(&member())).await,
        ["/admin/dashboard", "/admin/revenue", "/admin/projects"]
    );
}

#[laravel::test]
async fn each_panel_reads_its_own_plugin_settings_on_its_requests() {
    let app = common::app([
        Panel::new("admin").plugin(Reports::new().currency("GBP")),
        Panel::new("staff").plugin(Reports::new()),
        Panel::new("guest").pages([Page::new("dashboard").content([Text::new(
            |context: Context| async move {
                Ok(format!(
                    "Has reports: {}",
                    context.plugin::<Reports>().is_some()
                ))
            },
        )])]),
    ]);

    assert_eq!(content(app.get("/admin/revenue")).await, "Revenue in GBP");
    assert_eq!(content(app.get("/staff/revenue")).await, "Revenue in USD");
    assert_eq!(
        content(app.get("/guest/dashboard")).await,
        "Has reports: false"
    );
    app.get("/guest/revenue").await.assert_not_found();
}

#[laravel::test]
async fn a_tenant_panel_page_reads_its_plugin() -> laravel::Result<()> {
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(
                Panel::new("app")
                    .login::<Member>()
                    .can_access_panel(true)
                    .tenant::<Organization>()
                    .tenant_slug_attribute(Organization::slug)
                    .plugin(Catalogue)
                    .plugin(Reports::new().currency("EUR")),
            );
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::table("organizations")
            .insert(values! { id: 1, handle: "north" })
            .await
    })
    .await?;

    assert_eq!(
        content(app.get("/app/north/revenue").acting_as(&member())).await,
        "Revenue in EUR"
    );
    Ok(())
}

#[laravel::test]
async fn middleware_that_a_plugin_adds_runs_only_on_its_panel() {
    let requests = Arc::new(AtomicUsize::new(0));
    let app = common::app([
        Panel::new("admin").plugin(Reports::new().count_requests(&requests)),
        Panel::new("guest"),
    ]);

    app.get("/guest/dashboard").await.assert_ok();
    assert_eq!(requests.load(Ordering::SeqCst), 0);

    app.get("/admin/revenue").await.assert_ok();
    assert_eq!(requests.load(Ordering::SeqCst), 1);
}

#[laravel::test]
async fn middleware_that_a_plugin_adds_runs_on_its_panels_resource_api() {
    let requests = Arc::new(AtomicUsize::new(0));
    let app = app([
        signed_in("admin")
            .plugin(Catalogue)
            .plugin(Reports::new().count_requests(&requests)),
        signed_in("staff").plugin(Catalogue),
    ]);

    app.get("/api/staff/projects")
        .acting_as(&member())
        .await
        .assert_ok();
    assert_eq!(requests.load(Ordering::SeqCst), 0);

    app.get("/api/admin/projects")
        .acting_as(&member())
        .await
        .assert_ok();
    assert_eq!(requests.load(Ordering::SeqCst), 1);
}

#[test]
#[should_panic(expected = "duplicate plugin [suite_panels::plugins::Reports] in panel [admin]")]
fn a_panel_rejects_a_second_plugin_of_the_same_type() {
    let _ = Panel::new("admin")
        .plugin(Reports::new())
        .plugin(Reports::new().currency("GBP"));
}
