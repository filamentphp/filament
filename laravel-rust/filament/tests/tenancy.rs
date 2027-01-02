//! Tenant routes, resource ownership and transactional form persistence.
#![cfg(feature = "database")]

#[cfg(feature = "agents")]
use crate::agent_tools;
use crate::common;

use std::future::{poll_fn, ready};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::task::Poll;

use filament::actions::{
    Action, ActionFailed, ActionReceipt, ActionReceipts, Approval, ApprovalContext, Approvals,
    BulkAction, CreateAction, DeleteAction, EditAction, ResultContext, StaleRecord, ViewAction,
};
use filament::forms::{
    CheckboxList, FileUpload, Form, ModalTableSelect, Repeater, Select, TextInput,
};
use filament::history::Tracking;
use filament::infolists::TextEntry;
use filament::navigation::NavigationItem;
use filament::pages::SubNavigationPosition;
use filament::pages::tenancy::{EditTenantProfile, RegisterTenant};
use filament::persistence::{ModelPersistence, Operation};
use filament::query_builder::{NumberConstraint, Operator, TextConstraint};
use filament::realtime;
use filament::resources::filters::{Filter, QueryBuilder, SelectFilter};
use filament::resources::pages::{
    CreateRecord, EditRecord, ListRecords, ListTab, RecordPage, ViewRecord,
};
use filament::resources::relation_managers::{RelationGroup, RelationManager};
use filament::resources::{Attribute, Record, RecordList, Resource};
use filament::schemas::{Component, Method, Modal, Section, Stat, Text, Timeline};
use filament::tables::{CheckboxColumn, PaginationMode, Table, TextColumn};
use filament::testing::{acting_as, page};
use filament::{
    Breadcrumb, Context, HasTenants, Heroicon, History, Page, Panel, Realtime, Schema, Subject,
    Upload,
};
use laravel::auth::Access;
use laravel::cache::{self, MemoryStore};
use laravel::config::broadcasting::Reverb;
use laravel::db::{self, Builder, Direction, values};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::http::client::Attachment;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{
    BelongsTo, BelongsToMany, Draft, HasMany, HasOne, Hooks, Model, ModelList, Relation, create,
    model, update,
};
use laravel::testing::prelude::*;
use laravel::{OrAbort, auth, broadcast, storage};
use serde_json::Value;
use tokio::sync::Notify;

use crate::common::Submission;

db::migrations!(fn migrations = "tests/fixtures/tenancy");
db::migrations!(fn approval_rounds = "tests/fixtures/approval_rounds");
db::migrations!(fn history_migrations = "tests/fixtures/history");

#[model]
struct Organization {
    id: u64,
    #[column("handle")]
    slug: String,
    #[has_many]
    projects: HasMany<Project>,
    #[has_one]
    featured_project: HasOne<Option<Project>>,
    #[has_one(latest_of_many)]
    latest_project: HasOne<Option<Project>>,
}

#[model]
struct Project {
    id: u64,
    organization_id: Option<u64>,
    sponsor_id: Option<u64>,
    name: String,
    #[default]
    status: String,
    owner: Option<String>,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
    #[belongs_to]
    sponsor: BelongsTo<Option<Organization>>,
    #[belongs_to(foreign_key = "organization_id", filter = Organization::id.gt(1))]
    partner: BelongsTo<Option<Organization>>,
}

#[model(table = "projects", route_key = "name")]
struct NamedProject {
    id: u64,
    organization_id: Option<u64>,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
}

#[model]
struct ProjectTask {
    id: u64,
    project_id: Option<u64>,
    #[belongs_to]
    project: BelongsTo<Option<Project>>,
}

#[model(table = "projects", hooks)]
struct HookedProject {
    id: u64,
    organization_id: Option<u64>,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
}

impl Hooks for HookedProject {
    fn creating(project: &mut Draft<Self>) -> impl Future<Output = laravel::Result<()>> {
        ready(filament::associate_with_tenant(
            project,
            Self::organization_id,
            Organization::id,
        ))
    }

    async fn deleting(&self) -> laravel::Result<()> {
        assert!(db::in_transaction()?);
        db::table("reports")
            .insert(values! {organization_slug: self.id.to_string()})
            .await?;
        Ok(())
    }
}

#[model(hooks)]
struct Report {
    id: u64,
    organization_slug: String,
    #[belongs_to(foreign_key = "organization_slug", owner_key = "slug")]
    publisher: BelongsTo<Organization>,
}

impl Hooks for Report {
    fn creating(report: &mut Draft<Self>) -> impl Future<Output = laravel::Result<()>> {
        ready(filament::associate_with_tenant(
            report,
            Self::organization_slug,
            Organization::slug,
        ))
    }
}

#[derive(Clone, auth::Authenticatable)]
struct User {
    id: u64,
    memberships: Vec<u64>,
    can_view_projects: bool,
    can_create_projects: bool,
    can_edit_projects: bool,
    hidden_project: Option<u64>,
    revoked: Option<u64>,
    preferred: Option<u64>,
    password: Option<PasswordHash>,
    remember_token: Option<auth::RememberToken>,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .order_by(Organization::id.asc())
            .find_many(self.memberships.clone())
            .await
    }

    async fn get_default_tenant(&self, _: &str) -> laravel::Result<Option<Organization>> {
        match self.preferred {
            Some(id) => Organization::find(id).await,
            None => Ok(None),
        }
    }

    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(
            self.memberships.contains(&tenant.id) && self.revoked != Some(tenant.id)
        ))
    }
}

fn member() -> User {
    User {
        id: 7,
        memberships: vec![1, 2],
        can_view_projects: true,
        can_create_projects: true,
        can_edit_projects: true,
        hidden_project: None,
        revoked: None,
        preferred: None,
        password: None,
        remember_token: None,
    }
}

fn panel() -> Panel<User, Organization> {
    Panel::new("app")
        .login::<User>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
}

fn app(panels: impl IntoIterator<Item = Panel<User, Organization>> + 'static) -> Application {
    common::configure([])
        .with_providers(|providers| {
            for panel in panels {
                providers.add(panel);
            }
        })
        .with_migrations(migrations())
        .create()
}

async fn seed() -> laravel::Result<Value> {
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/tenancy.json"))?;
    for tenant in cases["organizations"].as_array().unwrap() {
        db::table("organizations")
            .insert(values! {
                id: tenant["id"].as_u64().unwrap(), handle: tenant["slug"].as_str().unwrap(),
            })
            .await?;
    }
    Ok(cases)
}

async fn seed_projects() -> laravel::Result<Value> {
    let cases = seed().await?;
    for project in cases["projects"].as_array().unwrap() {
        db::table("projects")
            .insert(values! {
                id: project["id"].as_u64().unwrap(),
                organization_id: project["organization_id"].as_u64().unwrap(),
                sponsor_id: project["sponsor_id"].as_u64().unwrap(), name: "Launch",
            })
            .await?;
    }
    Ok(cases)
}

fn history_app() -> Application {
    #[derive(serde::Deserialize)]
    struct Update {
        name: String,
    }

    let update = Action::new("update")
        .schema([TextInput::new(Project::name)])
        .handler(async |_: &User, mut project: Project, input: Update| {
            project.update().name(input.name).await
        });
    let projects = Resource::<_, User>::new(Project::query)
        .attributes([Attribute::new(Project::name)])
        .actions([&update]);
    let shared = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false)
        .attributes([Attribute::new(Project::name)])
        .actions([&update]);
    let timeline = |slug| {
        Timeline::new()
            .key(slug)
            .subject(
                Subject::of::<Project>()
                    .resolve_using(|_| async { Project::find_or_fail(11).await }),
            )
            .sources([History::record::<Project, User>(slug).recovery_action(&update)])
    };
    let workspace = panel()
        .resources([projects, shared])
        .pages([Page::new("history").content([timeline("projects"), timeline("catalogue")])]);
    common::configure([])
        .with_providers(|providers| {
            providers.add(workspace);
            providers
                .add(History::new().observe::<Project>(Tracking::new().fields([Project::name])));
        })
        .with_migrations(migrations())
        .with_migrations(history_migrations())
        .create()
}

#[laravel::test]
async fn history_rechecks_the_resource_tenant_even_for_a_bound_subject() -> laravel::Result<()> {
    let app = history_app();
    app.scope(async || {
        seed_projects().await?;
        Project::find_or_fail(11)
            .await?
            .update()
            .name("North")
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;

    let mut scopes = Vec::new();
    let mut pages = Vec::new();
    for tenant in ["north", "south"] {
        let response = app
            .get(format!("/app/{tenant}/history"))
            .acting_as(&member())
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json();
        let schema = &response["props"]["page"]["schema"];
        let projects = &schema[0]["props"]["sources"];
        assert_eq!(
            projects.as_array().unwrap().len(),
            usize::from(tenant == "north")
        );
        let shared = &schema[1]["props"]["sources"][0];
        assert_eq!(shared["entries"][0]["data"]["fields"][0]["after"], "North");
        scopes.push(shared["props"]["scope"].clone());
        pages.push(response);
    }
    assert_ne!(scopes[0], scopes[1]);

    let north = pages[0]["props"]["page"]["methodsUrl"].as_str().unwrap();
    let south = pages[1]["props"]["page"]["methodsUrl"].as_str().unwrap();
    let source = &pages[0]["props"]["page"]["schema"][0]["props"]["sources"][0];
    assert_eq!(source["entries"][0]["data"]["canRecover"], true);
    let target = json!({"scope":source["props"]["scope"], "id":source["entries"][0]["id"]});
    let post = |url: &str, component: &str, method: &str, arguments: Value| {
        app.post(url).acting_as(&member()).json(common::call(
            component,
            method,
            arguments,
            json!({}),
        ))
    };
    let preview = post(north, "projects", "history:previewRecovery", target.clone())
        .await
        .assert_ok()
        .json()["result"]
        .take();
    assert_eq!(preview["fields"][0]["previous"], "Launch");
    let mut restore = target.clone();
    restore["token"] = preview["token"].clone();
    restore["restore"] = json!(["name"]);

    post(south, "projects", "getTimeline", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.sources", json!([]));
    post(south, "projects", "history:previewRecovery", target)
        .await
        .assert_not_found();
    post(south, "projects", "history:recover", restore.clone())
        .await
        .assert_not_found();
    post(south, "catalogue", "history:recover", restore.clone())
        .await
        .assert_not_found();
    let shared = &pages[1]["props"]["page"]["schema"][1]["props"]["sources"][0];
    post(
        south,
        "catalogue",
        "history:previewRecovery",
        json!({"scope":shared["props"]["scope"], "id":shared["entries"][0]["id"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.fields.0.previous", "Launch");
    app.assert_database_has("projects", json!({"id":11, "name":"North"}))
        .await;
    post(north, "projects", "history:recover", restore)
        .await
        .assert_ok();
    app.assert_database_has("projects", json!({"id":11, "name":"Launch"}))
        .await;
    Ok(())
}

// A model-backed user, which approvals store as the requester, with access to every tenant.
#[model(table = "members")]
#[derive(Default, auth::Authenticatable)]
struct Member {
    id: u64,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

impl HasTenants<Organization> for Member {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .order_by(Organization::id.asc())
            .get()
            .await
    }

    fn can_access_tenant(&self, _: &Organization) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(true))
    }
}

async fn mark_project(_: &Member, _: Project, _: Value) -> laravel::Result<()> {
    Ok(())
}

#[laravel::test]
async fn approval_requests_stay_in_the_tenant_that_made_them_even_for_a_shared_record()
-> laravel::Result<()> {
    let anyone = |_: &Member, _: ApprovalContext<'_, Project>| true;
    let mark = Action::new("mark")
        .schema([TextInput::new("note")])
        .handler(mark_project)
        .requires_approval(
            Approval::new()
                .authorize_request_using(anyone)
                .authorize_decision_using(anyone),
        );
    let catalogue = Arc::new(
        Resource::<_, Member>::new(Project::query)
            .slug("catalogue")
            .scope_to_tenant(false)
            .actions([&mark]),
    );
    let project =
        || Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(12).await });
    let button = mark.for_subject(&catalogue)?.subject(project());
    let timeline = Timeline::new()
        .subject(project())
        .sources([Approvals::for_record(&catalogue)]);
    let workspace = Panel::new("app")
        .login::<Member>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([Arc::clone(&catalogue)])
        .pages([Page::new("review").content((button, timeline))]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(workspace);
        })
        .with_migrations(migrations())
        .with_migrations(approval_rounds())
        .create();
    let member = Member {
        id: 7,
        ..Member::default()
    };
    app.scope(seed_projects).await?;
    let call = async |tenant: &str, component: &str, method: &str, arguments: Value| {
        let page = app
            .get(format!("/app/{tenant}/review"))
            .acting_as(&member)
            .header("X-Inertia", "true")
            .await
            .json();
        app.post(page["props"]["page"]["methodsUrl"].as_str().unwrap())
            .acting_as(&member)
            .json(common::call(component, method, arguments, json!({})))
            .await
    };
    let submit = common::call("form", "submit", json!({}), json!({"note": "Recount"}));
    let arguments = json!({"surface": "modal", "key": "modal", "mount": {}, "request": submit});
    let body = call("north", "mark", "applySurface", arguments)
        .await
        .assert_ok()
        .json();
    assert_eq!(body["result"]["outcome"], "cancel");
    let id = app
        .scope(async || {
            db::table("filament_approval_rounds")
                .value::<String>("id")
                .await
        })
        .await?
        .unwrap();
    let entries = async |tenant: &str| {
        let body = call(tenant, "timeline", "getTimeline", json!({}))
            .await
            .assert_ok()
            .json();
        body["result"]["sources"][0]["entries"].clone()
    };
    assert_eq!(entries("north").await.as_array().map(Vec::len), Some(1));
    assert_eq!(entries("south").await, json!([]));
    let approve = json!({"id": id, "decision": "approve"});
    call("south", "timeline", "approvals:decide", approve)
        .await
        .assert_not_found();
    let undecided = app
        .scope(async || {
            db::table("filament_approval_rounds")
                .filter(db::col("decision").is_null())
                .count()
                .await
        })
        .await?;
    assert_eq!(undecided, 1);
    Ok(())
}

async fn methods_url(app: &Application, path: &str) -> String {
    app.get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned()
}

#[laravel::test]
async fn the_tenant_menu_groups_actions_and_switches_to_the_resource_index_or_home()
-> laravel::Result<()> {
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/tenant-menu.json"))?;
    let workspace = panel()
        .resources([Resource::<_, User>::new(Project::query)
            .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]))
            .pages([
                ("index", ListRecords::route("/list")),
                ("history", Page::route("/{record}/history")),
            ])])
        .searchable_tenant_menu(|_| async { Ok(true) })
        .tenant_menu_items([
            vec![
                Action::new("terms").url("/terms").sort(2),
                Action::new("hidden")
                    .url("/hidden")
                    .hidden(|_| async { Ok(true) }),
                Action::new("help").url("/help"),
            ],
            vec![
                Action::new("settings")
                    .url("/settings")
                    .sort(|_| async { Ok(-1) }),
            ],
        ])
        .tenant_menu_items([Action::new("lock").url("/lock").post_to_url(true)]);
    let app = app([workspace]);
    app.scope(seed_projects).await?;
    let user = User {
        memberships: vec![1, 2, 3],
        revoked: Some(3),
        ..member()
    };
    let keys = |items: &Value| -> Value {
        items
            .as_array()
            .unwrap()
            .iter()
            .map(|item| item["key"].clone())
            .collect()
    };
    for visit in cases["visits"].as_array().unwrap() {
        let props = app
            .get(visit["path"].as_str().unwrap())
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        let menu = props.prop("panel.tenantMenu").unwrap();
        assert_eq!(menu["current"], json!({"name":visit["current"]}));
        assert_eq!(
            menu["tenants"],
            json!([{"name":visit["other"], "url":visit["url"]}])
        );
        assert_eq!(menu["searchable"], true);
        assert_eq!(keys(&menu["before"]), cases["before"]);
        let groups: Value = menu["groups"]
            .as_array()
            .unwrap()
            .iter()
            .map(keys)
            .collect();
        assert_eq!(groups, cases["groups"]);
        assert_eq!(menu["groups"][1][0]["props"]["postToUrl"], true);
    }
    app.get("/app/north/projects/11/history?tab=details")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.tenants.0.url", "/app/south/projects/list");
    Ok(())
}

#[laravel::test]
async fn search_counts_other_tenants_and_switching_can_be_hidden_independently()
-> laravel::Result<()> {
    let app = app([panel()
        .searchable_tenant_menu(false)
        .without_searchable_tenant_menu()
        .tenant_menu(
            |context: Context| async move { Ok(context.request().header("Hide").is_none()) },
        )
        .tenant_switcher(|context: Context| async move {
            Ok(context.request().header("Stay").is_none())
        })]);
    app.scope(async || {
        seed().await?;
        for id in 4..=11 {
            db::table("organizations")
                .insert(values! { id: id, handle: format!("team-{id}") })
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let mut user = User {
        memberships: (1..=11).collect(),
        ..member()
    };
    let path = "/app/north/dashboard";
    app.get(path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.searchable", true);
    user.memberships.pop();
    app.get(path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.searchable", false);
    app.get(path)
        .acting_as(&user)
        .header("Stay", "yes")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.tenants", json!([]))
        .equals("panel.tenantMenu.current.name", "north");
    assert!(
        app.get(path)
            .acting_as(&user)
            .header("Hide", "yes")
            .await
            .assert_ok()
            .assert_inertia()
            .prop("panel.tenantMenu")
            .is_none()
    );
    Ok(())
}

fn tenant_slug() -> TextInput {
    TextInput::new("slug")
        .attribute(Organization::slug)
        .required(true)
}

fn tenant_pages() -> Panel<User, Organization> {
    let register_team = RegisterTenant::new(Organization::slug)
        .label("Add team")
        .form(|_| [tenant_slug()])
        .persistence(|persistence| {
            persistence.create_using(|_, create| async move {
                // Match the fixture memberships even when rolled-back inserts consume IDs.
                let id = Organization::query().count().await? + 1;
                create.set(Organization::id, id).await
            })
        })
        .authorize_using(|_| async { Ok(Access::allow()) });
    let edit_team = EditTenantProfile::new(Organization::slug)
        .label("Team profile")
        .form(|_| [tenant_slug()]);
    panel()
        .tenant_registration(register_team)
        .tenant_profile(edit_team)
}

#[laravel::test]
async fn navigation_badges_and_page_access_use_the_current_tenant() -> laravel::Result<()> {
    let app = app([tenant_pages()
        .authorize_tenant_update_using(|_: &User, _: &Organization| true)
        .scope_model_to_tenant::<Project>()
        .pages([Page::new("projects")
            .authorize_access(|context: Context| async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                Ok(Access::from(
                    user.id == 7 || context.tenant::<Organization>()?.id == 1,
                ))
            })
            .navigation_badge(|context: Context| async move {
                Ok(context.new_query::<Project>()?.count().await?.to_string())
            })])]);
    let cases = app.scope(seed_projects).await?;
    for visit in cases["visits"].as_array().unwrap() {
        let path = visit["path"].as_str().unwrap();
        let response = app.get(path).acting_as(&member()).await;
        if let Some(projects) = visit["projects"].as_array() {
            response
                .assert_ok()
                .assert_inertia()
                .equals("panel.navigation.0.items.0.url", path)
                .equals(
                    "panel.navigation.0.items.0.badge",
                    projects.len().to_string(),
                );
        } else {
            response.assert_not_found();
        }
    }
    let user = User { id: 8, ..member() };
    app.get("/app/north")
        .acting_as(&user)
        .await
        .assert_redirect_to("/app/north/projects");
    app.get("/app/south")
        .acting_as(&user)
        .await
        .assert_redirect_to("/app/south/profile");
    app.get("/app/south/projects")
        .acting_as(&user)
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn registration_requires_membership_before_commit_and_redirects_to_the_created_tenant() {
    let app = app([tenant_pages()
        .pages([])
        .tenant_route_prefix("teams")
        .authorize_tenant_update_using(|user: &User, _: &Organization| user.id == 7)]);
    let user = member();
    app.get("/app")
        .acting_as(&user)
        .await
        .assert_redirect_to("/app/new");
    app.get("/app/new")
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.logo", false);
    let url = methods_url(&app, "/app/new").await;
    app.post(&url)
        .acting_as(&User {
            memberships: vec![],
            ..member()
        })
        .json(json!({"slug":"private"}))
        .await
        .assert_forbidden();
    app.assert_database_count("organizations", 0).await;
    app.post(&url)
        .acting_as(&user)
        .json(json!({"slug":"north"}))
        .await
        .assert_redirect_to("/app/teams/north");
    for path in ["/app", "/app/teams/north"] {
        app.get(path)
            .acting_as(&user)
            .await
            .assert_redirect_to("/app/teams/north/profile");
        app.get(path)
            .acting_as(&User { id: 8, ..member() })
            .await
            .assert_forbidden();
    }
    app.get("/app/teams/north/profile")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state.slug", "north")
        .equals("panel.tenantMenu.tenants", json!([]))
        .equals("panel.tenantMenu.groups.0.0.props.label", "Team profile")
        .equals("panel.tenantMenu.groups.0.1.props.label", "Add team");
}

#[laravel::test]
async fn tenant_pages_recheck_policies_before_additional_checks_and_before_every_post()
-> laravel::Result<()> {
    let app = app([tenant_pages()
        .authorize_tenant_creation_using(|user: &User| {
            if user.preferred.is_none() {
                Access::allow()
            } else {
                Access::deny_with_status(409)
            }
        })
        .authorize_tenant_update_using(|user: &User, _: &Organization| {
            if user.preferred.is_none() {
                Access::allow()
            } else {
                Access::deny_as_not_found()
            }
        })
        .tenant_profile(
            EditTenantProfile::new(Organization::slug)
                .form(|_| [tenant_slug()])
                .authorize_using(|context| async move {
                    Ok(if context.tenant::<Organization>()?.id == 2 {
                        Access::deny("Locked")
                    } else {
                        Access::allow()
                    })
                }),
        )]);
    app.scope(seed).await?;
    let registration = methods_url(&app, "/app/new").await;
    let profile = methods_url(&app, "/app/north/profile").await;
    let blocked = User {
        preferred: Some(1),
        ..member()
    };
    app.get("/app/new")
        .acting_as(&blocked)
        .await
        .assert_status(409);
    app.post(&registration)
        .acting_as(&blocked)
        .json(json!({"slug":"changed"}))
        .await
        .assert_status(409);
    app.get("/app/south/profile")
        .acting_as(&member())
        .await
        .assert_forbidden();
    app.get("/app/north/profile")
        .acting_as(&blocked)
        .await
        .assert_not_found();
    for body in [
        json!({"slug":"changed"}),
        json!({"component":"form","method":"submit"}),
    ] {
        app.post(&profile)
            .acting_as(&blocked)
            .json(body)
            .await
            .assert_not_found();
    }
    app.get("/app/north/dashboard")
        .acting_as(&blocked)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.before", json!([]))
        .equals("panel.tenantMenu.groups", json!([]));
    Ok(())
}

#[laravel::test]
async fn profile_tabs_cannot_be_replayed_against_another_tenant_or_after_revocation()
-> laravel::Result<()> {
    let app = app([tenant_pages().tenant_menu_items([
        Action::tenant_profile().label("Settings"),
        Action::tenant_registration().hidden(true),
    ])]);
    app.scope(seed).await?;
    let north = methods_url(&app, "/app/north/profile?tab=details").await;
    let south = methods_url(&app, "/app/south/profile?tab=details&tag=a%20b").await;
    app.get("/app/north/dashboard")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.before.0.props.label", "Settings")
        .equals("panel.tenantMenu.groups", json!([]));
    let post = |url: &str, user: &User| {
        app.post(url)
            .acting_as(user)
            .json(json!({"slug":"changed"}))
    };
    post(&north.replace("north", "south"), &member())
        .await
        .assert_not_found();
    post(
        &north,
        &User {
            memberships: vec![2],
            ..member()
        },
    )
    .await
    .assert_not_found();
    post(&south, &member())
        .await
        .assert_redirect_to("/app/changed/profile?tab=details&tag=a%20b")
        .assert_session_has("filament.notifications.0.title", "Saved")
        .assert_session_has("filament.notifications.0.status", "success");
    app.assert_database_has("organizations", json!({"id":1,"handle":"north"}))
        .await;
    app.assert_database_has("organizations", json!({"id":2,"handle":"changed"}))
        .await;
    Ok(())
}

#[laravel::test]
async fn grouped_tenant_actions_keep_page_defaults_and_policy_checks() -> laravel::Result<()> {
    let app = app([tenant_pages()
        .authorize_tenant_creation_using(|user: &User| user.id == 7)
        .authorize_tenant_update_using(|user: &User, _: &Organization| user.id == 7)
        .tenant_menu_items([
            vec![
                Action::tenant_registration().label("Create team"),
                Action::new("help").url("/help"),
            ],
            vec![Action::tenant_profile().sort(1)],
        ])]);
    app.scope(seed).await?;
    let path = "/app/north/dashboard";
    app.get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.before", json!([]))
        .equals("panel.tenantMenu.groups.0.0.key", "help")
        .equals("panel.tenantMenu.groups.0.1.props.label", "Create team")
        .equals("panel.tenantMenu.groups.0.1.props.url", "/app/new")
        .equals("panel.tenantMenu.groups.1.0.props.label", "Team profile")
        .equals(
            "panel.tenantMenu.groups.1.0.props.url",
            "/app/north/profile",
        );
    let denied = app
        .get(path)
        .acting_as(&User { id: 8, ..member() })
        .await
        .assert_ok()
        .assert_inertia();
    let groups = denied
        .prop("panel.tenantMenu.groups")
        .unwrap()
        .as_array()
        .unwrap();
    assert_eq!(groups.len(), 1);
    assert_eq!(groups[0].as_array().unwrap().len(), 1);
    assert_eq!(groups[0][0]["key"], "help");
    Ok(())
}

#[laravel::test]
async fn replacement_tenant_links_have_their_own_visibility_rules() -> laravel::Result<()> {
    let app = app([tenant_pages()
        .tenant_registration(
            RegisterTenant::new(Organization::slug)
                .form(|_| [tenant_slug()])
                .authorize_using(|_| async { Ok(Access::deny("Closed")) })
                .without_authorize_using(),
        )
        .authorize_tenant_creation_using(|user: &User| user.id == 7)
        .authorize_tenant_update_using(|user: &User, _: &Organization| user.id == 7)
        .tenant_menu_items([
            Action::new("profile").url("/account"),
            Action::new("register").url("/request-access"),
        ])]);
    app.scope(seed).await?;
    let denied = User { id: 8, ..member() };
    app.get("/app/new").acting_as(&member()).await.assert_ok();
    app.get("/app/new")
        .acting_as(&denied)
        .await
        .assert_forbidden();
    app.get("/app/north/dashboard")
        .acting_as(&denied)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.tenantMenu.before", json!([]))
        .equals("panel.tenantMenu.groups.0.0.props.url", "/account")
        .equals("panel.tenantMenu.groups.0.1.props.url", "/request-access");
    Ok(())
}

#[laravel::test]
async fn an_explicit_profile_redirect_receives_the_saved_tenant() -> laravel::Result<()> {
    let app = app([tenant_pages().tenant_profile(
        EditTenantProfile::new(Organization::slug)
            .form(|_| [tenant_slug()])
            .redirect_url(|context: Context| async move {
                Ok(format!(
                    "/app/{}/dashboard",
                    context.subject::<Organization>()?.or_abort(403)?.slug
                ))
            }),
    )]);
    app.scope(seed).await?;
    let url = methods_url(&app, "/app/north/profile?tab=details").await;
    app.post(&url)
        .acting_as(&member())
        .json(json!({"slug":"changed"}))
        .await
        .assert_redirect_to("/app/changed/dashboard");
    Ok(())
}

#[laravel::test]
async fn domain_panels_redirect_to_the_saved_tenant_and_keep_resource_indexes()
-> laravel::Result<()> {
    let app = app([tenant_pages()
        .tenant_domain("{tenant:slug}.example.com")
        .resources([Resource::<_, User>::new(Project::query)
            .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]))
            .pages([("index", ListRecords::route("/list"))])])]);
    let url = methods_url(&app, "/app/new").await;
    for slug in ["north", "south"] {
        app.post(&url)
            .acting_as(&member())
            .header("X-Inertia", "true")
            .json(json!({"slug":slug}))
            .await
            .assert_status(409)
            .assert_header(
                "X-Inertia-Location",
                &format!("http://{slug}.example.com/app"),
            );
    }
    app.get("http://north.example.com/app/projects/list")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.breadcrumbs.0.url",
            "http://north.example.com/app/projects/list",
        )
        .equals(
            "panel.tenantMenu.tenants.0.url",
            "http://south.example.com/app/projects/list",
        );
    let url = methods_url(&app, "http://north.example.com/app/profile?tab=details").await;
    app.post(format!("http://north.example.com{url}"))
        .acting_as(&member())
        .header("X-Inertia", "true")
        .json(json!({"slug":"changed"}))
        .await
        .assert_status(409)
        .assert_header(
            "X-Inertia-Location",
            "http://changed.example.com/app/profile?tab=details",
        );
    Ok(())
}

#[laravel::test]
async fn global_search_scopes_records_and_links_to_the_current_tenant() -> laravel::Result<()> {
    let resources = ["projects", "catalogue"].map(|slug| {
        Resource::<_, User>::new(NamedProject::query)
            .slug(slug)
            .scope_to_tenant(slug == "projects")
            .attributes([Attribute::new(NamedProject::id).searchable(true)])
            .globally_searchable(true)
            .pages([(
                "view",
                Page::route("/{record}").authorize_access(|context: Context| async move {
                    Ok(Access::from(
                        context.request().header("x-workspace").is_none(),
                    ))
                }),
            )])
    });
    let app = app([panel().resources(resources)]);
    app.scope(seed_projects).await?;
    for (tenant, keys) in [("north", vec![11, 13]), ("south", vec![12])] {
        let user = member();
        let url = methods_url(&app, &format!("/app/{tenant}/dashboard")).await;
        let body = app
            .post(url)
            .acting_as(&user)
            .header("x-workspace", "studio")
            .json(common::call(
                "filament:globalSearch",
                "getResults",
                json!({"search":"1"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let groups = &body["result"];
        let urls: Value = groups[0]["results"]
            .as_array()
            .unwrap()
            .iter()
            .map(|result| result["url"].clone())
            .collect();
        assert_eq!(
            urls,
            keys.iter()
                .map(|key| json!(format!("/app/{tenant}/projects/{key}")))
                .collect::<Value>()
        );
        let titles: Value = groups[1]["results"]
            .as_array()
            .unwrap()
            .iter()
            .map(|result| result["title"].clone())
            .collect();
        assert_eq!(titles, json!(["11", "12", "13"]));
    }
    Ok(())
}

#[laravel::test]
async fn global_search_checks_edit_page_access_and_only_links_readable_route_keys()
-> laravel::Result<()> {
    let resources = ["projects", "hidden"].map(|slug| {
        Resource::<_, User>::new(NamedProject::query)
            .slug(slug)
            .attributes([
                Attribute::new(NamedProject::id).searchable(true),
                Attribute::new(NamedProject::name).readable(slug == "projects"),
            ])
            .globally_searchable(true)
            .form([TextInput::new(NamedProject::name)])
            .actions(
                [&EditAction::new().authorize(|context: Context| async move {
                    Ok(context.request().header("x-workspace") == Some("studio"))
                })],
            )
            .pages([("edit", EditRecord::route("/{record}/edit"))])
    });
    let app = app([panel().resources(resources)]);
    app.scope(seed_projects).await?;
    let url = methods_url(&app, "/app/north/dashboard").await;
    let search = common::call(
        "filament:globalSearch",
        "getResults",
        json!({"search":"1"}),
        json!({}),
    );
    app.post(&url)
        .acting_as(&member())
        .json(&search)
        .await
        .assert_ok()
        .assert_json_path("result", json!([]));
    let response = app
        .post(&url)
        .acting_as(&member())
        .header("x-workspace", "studio")
        .json(search)
        .await
        .assert_ok()
        .json();
    // Both north rows have the same name. Only the row the URL binds may link to it.
    let groups = response["result"].as_array().unwrap();
    assert_eq!(groups.len(), 1);
    let results = groups[0]["results"].as_array().unwrap();
    assert_eq!(results.len(), 1);
    assert_eq!(results[0]["url"], "/app/north/projects/Launch/edit");
    Ok(())
}

fn named_project_pages_app() -> Application {
    let resources = ["projects", "hidden"].map(|slug| {
        Resource::<_, User>::new(NamedProject::query)
            .slug(slug)
            .attributes([
                Attribute::new(NamedProject::id).searchable(true),
                Attribute::new(NamedProject::name).readable(slug == "projects"),
            ])
            .globally_searchable(true)
            .record_title_attribute(NamedProject::name)
            .table(|table| table.columns([TextColumn::new(NamedProject::id)]))
            .infolist([TextEntry::new(NamedProject::id)])
            .form([TextInput::new(NamedProject::name)])
            .actions([&EditAction::new()])
            .pages([
                ("index", ListRecords::route("/")),
                (
                    "view",
                    ViewRecord::route("/{record}").authorize_access(
                        |context: Context| async move {
                            Ok(Access::from(
                                context.request().header("x-deny-view").is_none(),
                            ))
                        },
                    ),
                ),
                (
                    "edit",
                    EditRecord::route("/{record}/edit").authorize_access(
                        |context: Context| async move {
                            Ok(Access::from(
                                context.request().header("x-deny-edit").is_none(),
                            ))
                        },
                    ),
                ),
            ])
    });
    app([panel().resources(resources)])
}

#[laravel::test]
async fn view_pages_link_only_the_bound_record_and_an_authorized_editor() -> laravel::Result<()> {
    let app = named_project_pages_app();
    app.scope(seed_projects).await?;
    let user = member();
    let index = "/app/north/projects";
    let view = "/app/north/projects/Launch";
    let edit = "/app/north/projects/Launch/edit";
    let list = app
        .get(index)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    let methods = list.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let rows = list
        .prop("page.schema.0.props.records")
        .unwrap()
        .as_array()
        .unwrap();
    assert_eq!(rows.len(), 2);
    assert_eq!(
        rows.iter()
            .filter(|row| row["hasRecordUrl"] == true)
            .count(),
        1
    );
    for row in rows {
        let response = app
            .post(methods)
            .acting_as(&user)
            .json(common::call(
                "projects",
                "openRecord",
                json!({"key": row["key"]}),
                json!({}),
            ))
            .await;
        if row["hasRecordUrl"] == true {
            let result = response.assert_ok().json();
            assert_eq!(
                url::Url::parse(result["result"].as_str().unwrap())?.path(),
                view
            );
        } else {
            response.assert_not_found();
        }
    }
    let details = app
        .get(view)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    details.equals("page.title", "View Launch");
    let link = details
        .prop("page.headerActions.0.props.url")
        .unwrap()
        .as_str()
        .unwrap();
    assert_eq!(url::Url::parse(link)?.path(), edit);
    app.get(view)
        .acting_as(&user)
        .header("x-deny-edit", "1")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.headerActions.0.hidden", true);
    let hidden = app
        .get("/app/north/hidden")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    let rows = hidden
        .prop("page.schema.0.props.records")
        .unwrap()
        .as_array()
        .unwrap();
    assert_eq!(rows.len(), 2);
    assert!(rows.iter().all(|row| row.get("hasRecordUrl").is_none()));
    Ok(())
}

#[laravel::test]
async fn global_search_prefers_view_pages_then_falls_back_to_authorized_edit() -> laravel::Result<()>
{
    let app = named_project_pages_app();
    app.scope(seed_projects).await?;
    let user = member();
    let methods = methods_url(&app, "/app/north/projects").await;
    let view = "/app/north/projects/Launch";
    let edit = "/app/north/projects/Launch/edit";
    let search = || {
        app.post(&methods).acting_as(&user).json(common::call(
            "filament:globalSearch",
            "getResults",
            json!({"search":"1"}),
            json!({}),
        ))
    };
    for (response, expected) in [
        (search().await, view),
        (search().header("x-deny-view", "1").await, edit),
    ] {
        let body = response.assert_ok().json();
        let groups = body["result"].as_array().unwrap();
        assert_eq!(groups.len(), 1);
        let results = groups[0]["results"].as_array().unwrap();
        assert_eq!(results.len(), 1);
        assert_eq!(results[0]["url"], expected);
    }
    search()
        .header("x-deny-view", "1")
        .header("x-deny-edit", "1")
        .await
        .assert_ok()
        .assert_json_path("result", json!([]));
    Ok(())
}

fn resource_pages_app() -> Application {
    let projects = || {
        Resource::<_, User>::new(Project::query)
            .authorize_resource_using(|user: &User| user.id == 7)
            .model_label("work item")
            .navigation_label("Work")
            .navigation_sort(1)
            .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]))
            .pages([
                (
                    "index",
                    ListRecords::route("/")
                        .navigation_sort(3)
                        .without_navigation_sort(),
                ),
                (
                    "history",
                    Page::route("/{record}/history").header_actions([Action::new("identity")
                        .action(Method::write(|context: Context, _: Value| async move {
                            Ok(json!([
                                context.resource_slug(),
                                context.resource_page_name(),
                                context.request().route("record"),
                                context.request().uri().query()
                            ]))
                        }))]),
                ),
            ])
    };
    let catalogue = Arc::new(
        Resource::<_, User>::new(Project::query)
            .slug("catalogue")
            .scope_to_tenant(false)
            .plural_model_label("catalogue")
            .navigation_sort(2)
            .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]))
            .pages([("index", ListRecords::route("/"))]),
    );
    let staff = Panel::new("staff")
        .pages([])
        .resources([catalogue.clone()])
        .resources([projects()]);
    let workspace = panel()
        .resources([projects()])
        .resources([catalogue])
        .pages([]);
    common::configure([staff])
        .with_providers(|providers| {
            providers.add(workspace);
        })
        .with_migrations(migrations())
        .create()
}

#[laravel::test]
async fn resource_pages_authorize_navigation_visits_and_methods_and_scope_the_default_table()
-> laravel::Result<()> {
    let cases: Value =
        serde_json::from_str(include_str!("../../../conformance/resource-pages.json"))?;
    let app = resource_pages_app();
    app.scope(seed_projects).await?;
    let blocked = User { id: 8, ..member() };
    for visit in cases["visits"].as_array().unwrap() {
        let user = if visit["blocked"] == true {
            blocked.clone()
        } else {
            member()
        };
        let path = visit["path"].as_str().unwrap();
        let props = app
            .get(path)
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_inertia();
        props
            .equals("page.title", visit["title"].clone())
            .equals("page.methodsUrl", path);
        let items = props
            .prop("panel.navigation.0.items")
            .unwrap()
            .as_array()
            .unwrap();
        let labels: Value = items.iter().map(|item| item["label"].clone()).collect();
        assert_eq!(labels, visit["navigation"]);
        let active: Value = items
            .iter()
            .filter(|item| item["active"] == true)
            .map(|item| item["label"].clone())
            .collect();
        assert_eq!(active, json!([visit["active"]]));
    }
    for path in cases["denied"].as_array().unwrap() {
        let path = path.as_str().unwrap();
        app.get(path).acting_as(&blocked).await.assert_forbidden();
        app.post(path)
            .acting_as(&blocked)
            .json(common::call("projects", "getRecords", json!({}), json!({})))
            .await
            .assert_forbidden();
    }
    for table in cases["tables"].as_array().unwrap() {
        let records = table["records"].as_array().unwrap();
        let visit = page(&acting_as(&app, &member()), table["path"].as_str().unwrap())
            .await
            .assert_ok()
            .table(table["key"].as_str().unwrap())
            .assert_count_table_records(records.len() as u64)
            .assert_can_see_table_records_in_order(records.iter().map(|key| key.as_str().unwrap()))
            .response;
        let inertia = visit.assert_inertia();
        let url = inertia.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let result = app
            .post(url)
            .acting_as(&member())
            .json(common::call(
                table["key"].as_str().unwrap(),
                "getRecords",
                json!({}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        let keys: Value = result["result"]["records"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| record["key"].clone())
            .collect();
        assert_eq!(keys, table["records"]);
    }
    let path = "/staff/projects/11/history?tab=work";
    assert_eq!(methods_url(&app, path).await, path);
    app.post(path)
        .acting_as(&member())
        .json(common::call(
            "headerActions.identity",
            "action",
            json!({}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result", json!(["projects", "history", "11", "tab=work"]));
    app.get("/staff")
        .acting_as(&blocked)
        .await
        .assert_redirect_to("/staff/catalogue");
    app.get("/app/west/projects")
        .acting_as(&member())
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn resource_breadcrumbs_link_only_accessible_indexes_in_the_current_tenant()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .plural_model_label("work items")
        .navigation_label("Work")
        .pages([
            (
                "index",
                ListRecords::route("/browse")
                    .register_navigation(false)
                    .content(["Projects"]),
            ),
            (
                "create",
                CreateRecord::route("/new").content(["New project"]),
            ),
            ("history", Page::route("/{record}/history").title("Changes")),
            ("quiet", Page::route("/quiet").without_breadcrumbs()),
        ]);
    let restricted = Resource::<_, User>::new(Project::query)
        .slug("restricted")
        .breadcrumb("Private")
        .pages([
            (
                "index",
                Page::route("/").authorize_access(Access::deny_as_not_found()),
            ),
            ("history", Page::route("/history").breadcrumb("Audit log")),
        ]);
    let archive = Resource::<_, User>::new(Project::query)
        .slug("archive")
        .pages([("history", Page::route("/history"))]);
    let app = app([panel()
        .middleware(common::request_locale)
        .resources([projects, restricted, archive])
        .pages([])]);
    app.scope(seed).await?;
    for (tenant, locale, list, create) in [
        ("north", "en", "List", "Create"),
        ("south", "ar", "القائمة", "إضافة"),
    ] {
        for (path, label) in [
            ("browse", list),
            ("new", create),
            ("unknown/history", "Changes"),
        ] {
            app.get(format!("/app/{tenant}/projects/{path}"))
                .acting_as(&member())
                .header("X-Locale", locale)
                .await
                .assert_ok()
                .assert_inertia()
                .equals(
                    "page.breadcrumbs",
                    json!([
                        {"label":"Work Items", "url":format!("/app/{tenant}/projects/browse")},
                        {"label":label}
                    ]),
                );
        }
    }
    for (slug, parent, label) in [
        ("restricted", "Private", "Audit log"),
        ("archive", "Projects", "History"),
    ] {
        app.get(format!("/app/north/{slug}/history"))
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia()
            .equals(
                "page.breadcrumbs",
                json!([{"label":parent}, {"label":label}]),
            );
    }
    app.get("/app/north/projects/quiet")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .missing("page.breadcrumbs");
    Ok(())
}

#[laravel::test]
async fn resource_breadcrumbs_can_resolve_a_parent_through_the_authorized_resource()
-> laravel::Result<()> {
    let history = Page::route("/{record}/history").breadcrumbs(|context: Context| async move {
        let user = context.request().user::<User>().await?.or_abort(401)?;
        let key = context
            .request()
            .route("record")
            .or_abort(404)?
            .parse::<u64>()
            .ok()
            .or_abort(404)?;
        let projects = context.resource::<Project, User>("projects")?;
        let project = projects
            .find(&user, key)
            .only([Project::name])
            .await?
            .or_abort(404)?;
        let name = project
            .attributes
            .get("name")
            .and_then(Value::as_str)
            .or_abort(404)?;
        Ok(vec![Breadcrumb::new(name), Breadcrumb::new("History")])
    });
    let projects = Resource::<_, User>::new(Project::query)
        .attributes([Attribute::new(Project::name)])
        .pages([("history", history)]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    app.get("/app/north/projects/11/history")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.breadcrumbs",
            json!([{"label":"Launch"}, {"label":"History"}]),
        );
    app.get("/app/south/projects/11/history")
        .acting_as(&member())
        .await
        .assert_not_found();
    Ok(())
}

fn edit_page_app() -> Application {
    let name = |context: Context| async move {
        Ok(context.subject::<Project>()?.or_abort(404)?.name.clone())
    };
    let inspect = Action::new("inspect")
        .label(name)
        .action(Method::new(move |context, _: Value| name(context)));
    let edit = EditAction::new()
        .authorize(|context: Context| async move {
            Ok(context.subject::<Project>()?.is_some()
                && context.request().header("Block-Action").is_none())
        })
        .success_notification_title(move |context: Context| async move {
            Ok(format!("Saved {}", name(context).await?))
        });
    let page = EditRecord::route("/{record}/edit")
        .authorize_access(|context: Context| async move {
            Ok(Access::from(
                context.request().header("Block-Page").is_none(),
            ))
        })
        .header_actions([inspect, Action::new("refresh").refresh_form("edit")]);
    let projects = Resource::<_, User>::new(Project::query)
        .modify_query_using(|_, query| query.filter(Project::id.ne(13)))
        .authorize_resource_using(|user: &User| user.can_view_projects)
        .authorize_record_using(|user: &User, project: &Project| {
            user.hidden_project != Some(project.id)
        })
        .authorize_edit_using(|user: &User, _: &Project| user.can_edit_projects)
        .record_title_attribute(Project::name)
        .form([TextInput::new(Project::name).required(true)])
        .actions([&edit])
        .pages([
            (
                "index",
                ListRecords::route("/").content([Text::new("Projects")]),
            ),
            ("edit", page),
        ]);
    app([panel().resources([projects]).pages([])])
}

#[laravel::test]
async fn edit_pages_bind_the_scoped_record_and_recheck_access_for_every_call() -> laravel::Result<()>
{
    let case: Value = serde_json::from_str(include_str!("../../../conformance/edit-page.json"))?;
    let app = edit_page_app();
    app.scope(seed_projects).await?;
    for path in case["missing"].as_array().unwrap() {
        app.get(path.as_str().unwrap())
            .acting_as(&member())
            .await
            .assert_not_found();
    }
    let path = case["edit"].as_str().unwrap();
    let page = app
        .get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let inspect = common::call("headerActions.inspect", "action", json!({}), json!({}));
    let mut save = common::call(
        "edit",
        "submit",
        json!({"record":12}),
        json!({"name":case["draft"]}),
    );
    save["editBaseline"] = page
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();
    let denied = u16::try_from(case["denied"].as_u64().unwrap())?;
    for (user, header, status) in [
        (
            User {
                can_view_projects: false,
                ..member()
            },
            "Control",
            denied,
        ),
        (
            User {
                hidden_project: Some(11),
                ..member()
            },
            "Control",
            404,
        ),
        (
            User {
                can_edit_projects: false,
                ..member()
            },
            "Control",
            denied,
        ),
        (member(), "Block-Action", denied),
        (member(), "Block-Page", denied),
    ] {
        app.get(path)
            .acting_as(&user)
            .header(header, "true")
            .await
            .assert_status(status);
        for request in [&inspect, &save] {
            app.post(url)
                .acting_as(&user)
                .header(header, "true")
                .json(request)
                .await
                .assert_status(status);
        }
    }
    app.scope(async || {
        let mut project = Project::find_or_fail(11).await?;
        assert_eq!(project.name, "Launch");
        project.update().organization_id(Some(2)).await
    })
    .await?;
    for request in [inspect, save] {
        app.post(url)
            .acting_as(&member())
            .json(request)
            .await
            .assert_not_found();
    }
    Ok(())
}

#[laravel::test]
async fn edit_pages_protect_drafts_and_refresh_the_record_for_header_actions() -> laravel::Result<()>
{
    let case: Value = serde_json::from_str(include_str!("../../../conformance/edit-page.json"))?;
    let app = edit_page_app();
    app.scope(seed_projects).await?;
    let rename = async |name: &str| {
        app.scope(async || Project::find_or_fail(11).await?.update().name(name).await)
            .await
    };
    rename(case["original"].as_str().unwrap()).await?;
    let path = case["edit"].as_str().unwrap();
    let page = app
        .get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    page.equals("page.title", &case["title"])
        .equals("page.heading", &case["title"])
        .equals("page.breadcrumbs.0.url", &case["list"])
        .equals("page.breadcrumbs.1.label", "Edit")
        .equals("page.schema.0.props.state.name", &case["original"])
        .equals("page.schema.0.props.refreshPage", true)
        .equals("page.schema.0.schema.1.schema.0.props.label", "Cancel")
        .equals(
            "page.schema.0.schema.2.schema.0.props.label",
            "Save changes",
        )
        .equals(
            "page.schema.0.schema.2.schema.0.props.keyBindings",
            json!(["mod+s"]),
        );
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let inspect = common::call("headerActions.inspect", "action", json!({}), json!({}));
    let mut save = common::call(
        "edit",
        "submit",
        json!({"record":12}),
        json!({"name":case["draft"]}),
    );
    save["editBaseline"] = page
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();
    let post = |request| app.post(url).acting_as(&member()).json(request);
    let saved_name = async |id| {
        app.scope(async || Project::find_or_fail(id).await)
            .await
            .map(|project| project.name)
    };
    let mut invalid = save.clone();
    invalid["state"]["name"] = json!("");
    assert!(post(invalid).await.assert_ok().json()["errors"]["name"].is_string());
    assert_eq!(saved_name(11).await?, case["original"]);

    rename(case["concurrent"].as_str().unwrap()).await?;
    post(inspect)
        .await
        .assert_ok()
        .assert_json_path("result", &case["concurrent"]);
    let mut refresh = save.clone();
    refresh["method"] = json!("filament:refreshForm");
    refresh["arguments"] = json!({});
    post(refresh)
        .await
        .assert_ok()
        .assert_json_path("state.name", &case["draft"]);
    post(save.clone())
        .await
        .assert_ok()
        .assert_json_path("conflict.fields.0.saved", &case["concurrent"])
        .assert_json_missing_path("notifications");
    assert_eq!(saved_name(11).await?, case["concurrent"]);

    save["editBaseline"] = app
        .get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();
    post(save)
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", &case["notification"])
        .assert_json_missing_path("actionSuccess.redirectUrl");
    app.get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.title", &case["updatedTitle"])
        .equals("page.headerActions.0.props.label", &case["draft"]);
    assert_eq!(saved_name(12).await?, "Launch");
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared case checks every record page against the same scoped records"
)]
async fn record_pages_bind_the_scoped_record_and_another_edit_page_saves_only_its_own_fields()
-> laravel::Result<()> {
    let case: Value = serde_json::from_str(include_str!("../../../conformance/record-pages.json"))?;
    let locked = case["locked"].as_str().unwrap().to_owned();
    let unlocked = move |context: Context| {
        let locked = locked.clone();
        async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            Ok(Access::from(project.name != locked))
        }
    };
    let statement = RecordPage::route("/{record}/statement")
        .authorize_access(unlocked.clone())
        .header_actions([Action::new("inspect").action(Method::new(
            |context: Context, _: Value| async move {
                Ok(context.subject::<Project>()?.or_abort(404)?.name.clone())
            },
        ))])
        .content([Text::new(|context: Context| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            Ok(format!("Statement for {}", project.name))
        })]);
    let projects = Arc::new(
        Resource::<_, User>::new(Project::query)
            .modify_query_using(|_, query| query.filter(Project::id.ne(13)))
            .record_title_attribute(Project::name)
            .form([
                TextInput::new(Project::name).required(true),
                TextInput::new(Project::owner),
            ])
            .pages([
                (
                    "index",
                    ListRecords::route("/").content([Text::new("Projects")]),
                ),
                ("edit", EditRecord::route("/{record}/edit")),
                ("view", ViewRecord::route("/{record}")),
                (
                    "contact",
                    EditRecord::route("/{record}/edit/contact")
                        .form([TextInput::new(Project::owner)])
                        .header_actions([EditAction::<Project>::new()])
                        .authorize_access(unlocked.clone()),
                ),
                (
                    "details",
                    ViewRecord::route("/{record}/details")
                        .header_actions([ViewAction::new()])
                        .authorize_access(unlocked)
                        .content([TextEntry::new(Project::owner)]),
                ),
                ("statement", statement),
            ]),
    );
    let app = app([panel().resources([projects.clone()]).pages([])]);
    app.scope(seed_projects).await?;
    let update = async |name: &str, owner: &str| {
        app.scope(async || {
            Project::find_or_fail(11)
                .await?
                .update()
                .name(name)
                .owner(Some(owner.to_owned()))
                .await
        })
        .await
    };
    let original = &case["original"];
    let (name, owner) = (
        original["name"].as_str().unwrap(),
        original["owner"].as_str().unwrap(),
    );
    update(name, owner).await?;
    app.scope(async || {
        let north = Organization::find_or_fail(1).await?;
        let project = Project::find_or_fail(11).await?;
        let statement = projects.url().page("statement").tenant(&north).record(11);
        assert_eq!(statement.absolute(false).build()?, case["statement"]);
        let contact = projects
            .url()
            .page("contact")
            .tenant(&north)
            .record(&project);
        assert_eq!(contact.absolute(false).build()?, case["contact"]);
        Ok::<_, laravel::Error>(())
    })
    .await?;

    for path in case["missing"].as_array().unwrap() {
        app.get(path.as_str().unwrap())
            .acting_as(&member())
            .await
            .assert_not_found();
    }

    let statement = app
        .get(case["statement"].as_str().unwrap())
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    statement
        .equals("page.title", &case["statementTitle"])
        .equals("page.breadcrumbs.0.url", &case["list"])
        .equals("page.breadcrumbs.1.label", &case["original"]["name"])
        .equals("page.breadcrumbs.2.label", &case["statementTitle"])
        .equals("page.schema.0.props.content", &case["statementText"]);
    let statement_url = statement
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();
    let details = app
        .get(case["details"].as_str().unwrap())
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    details
        .equals("page.title", &case["detailsTitle"])
        .equals("page.headerActions.0.props.surface", "modal")
        .equals("page.schema.0.props.state", owner);
    assert_eq!(
        details
            .prop("page.schema")
            .unwrap()
            .as_array()
            .unwrap()
            .len(),
        1
    );
    let inspect = common::call("headerActions.inspect", "action", json!({}), json!({}));
    app.post(&statement_url)
        .acting_as(&member())
        .json(inspect.clone())
        .await
        .assert_ok()
        .assert_json_path("result", name);

    let contact_path = case["contact"].as_str().unwrap();
    let contact = app
        .get(contact_path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    contact
        .equals("page.title", &case["contactTitle"])
        .equals("page.headerActions.0.props.surface", "modal")
        .equals("page.schema.0.props.state", json!({"owner": owner}));
    let contact_url = contact
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();
    let mut save = common::submit_to("edit", case["draft"].clone());
    save["editBaseline"] = contact
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();

    update(name, case["concurrentOwner"].as_str().unwrap()).await?;
    app.post(&contact_url)
        .acting_as(&member())
        .json(save.clone())
        .await
        .assert_ok()
        .assert_json_path("conflict.fields.0.saved", &case["concurrentOwner"]);

    update(name, owner).await?;
    save["editBaseline"] = app
        .get(contact_path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();
    update(case["concurrentName"].as_str().unwrap(), owner).await?;
    app.post(&contact_url)
        .acting_as(&member())
        .json(save.clone())
        .await
        .assert_ok()
        .assert_json_path("notifications.0.title", &case["notification"]);
    let project = app.scope(async || Project::find_or_fail(11).await).await?;
    assert_eq!(project.name, case["concurrentName"]);
    assert_eq!(project.owner.as_deref(), case["saved"]["owner"].as_str());

    let saved = case["saved"]["owner"].as_str().unwrap();
    update(case["locked"].as_str().unwrap(), saved).await?;
    let denied = u16::try_from(case["denied"].as_u64().unwrap())?;
    app.get(case["details"].as_str().unwrap())
        .acting_as(&member())
        .await
        .assert_status(denied);
    for (path, url, request) in [
        (
            case["statement"].as_str().unwrap(),
            &statement_url,
            &inspect,
        ),
        (contact_path, &contact_url, &save),
    ] {
        app.get(path)
            .acting_as(&member())
            .await
            .assert_status(denied);
        let mut request = request.clone();
        if request["component"] == "edit" {
            request["state"]["owner"] = case["lockedOwner"].clone();
        }
        app.post(url)
            .acting_as(&member())
            .json(request)
            .await
            .assert_status(denied);
    }
    let project = app.scope(async || Project::find_or_fail(11).await).await?;
    assert_eq!(project.owner.as_deref(), Some(saved));

    app.scope(async || {
        Project::find_or_fail(11)
            .await?
            .update()
            .organization_id(Some(2))
            .await
    })
    .await?;
    app.post(&statement_url)
        .acting_as(&member())
        .json(inspect)
        .await
        .assert_not_found();
    app.post(&contact_url)
        .acting_as(&member())
        .json(save)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared case checks the sub-navigation of each record against the same pages"
)]
async fn a_record_sub_navigation_links_the_record_s_accessible_pages_on_each_request()
-> laravel::Result<()> {
    let case: Value = serde_json::from_str(include_str!(
        "../../../conformance/record-sub-navigation.json"
    ))?;
    let locked = case["locked"].as_str().unwrap().to_owned();
    let solo = case["solo"].as_str().unwrap().to_owned();
    let hidden = {
        let (locked, solo) = (locked.clone(), solo.clone());
        move |context: Context| {
            let (locked, solo) = (locked.clone(), solo.clone());
            async move {
                let project = context.subject::<Project>()?.or_abort(404)?;
                Ok(Access::from(project.name != locked && project.name != solo))
            }
        }
    };
    let projects = Resource::<_, User>::new(Project::query)
        .record_title_attribute(Project::name)
        .form([
            TextInput::new(Project::name),
            TextInput::new(Project::owner),
        ])
        .pages([
            (
                "index",
                ListRecords::route("/").content([Text::new("Projects")]),
            ),
            (
                "view",
                ViewRecord::route("/{record}").content([Text::new("Overview")]),
            ),
            (
                "edit",
                EditRecord::route("/{record}/edit").register_navigation({
                    let solo = solo.clone();
                    move |context: Context| {
                        let solo = solo.clone();
                        async move { Ok(context.subject::<Project>()?.or_abort(404)?.name != solo) }
                    }
                }),
            ),
            (
                "contact",
                EditRecord::route("/{record}/edit/contact")
                    .form([TextInput::new(Project::owner)])
                    .navigation_label("Contact")
                    .navigation_icon(Heroicon::OutlinedPhone)
                    .navigation_sort(1)
                    .sub_navigation_position(SubNavigationPosition::Top)
                    .authorize_access(hidden.clone()),
            ),
            (
                "statement",
                RecordPage::route("/{record}/statement")
                    .navigation_badge(|context: Context| async move {
                        let project = context.subject::<Project>()?.or_abort(404)?;
                        Ok(project.owner.clone().unwrap_or_default())
                    })
                    .authorize_access(hidden),
            ),
        ])
        .record_sub_navigation({
            let solo = solo.clone();
            move |context: Context| {
                let solo = solo.clone();
                async move {
                    let project = context.subject::<Project>()?.or_abort(404)?;
                    if project.name == solo {
                        return Ok(vec![
                            "view".into(),
                            "edit".into(),
                            "statement".into(),
                            "contact".into(),
                        ]);
                    }
                    Ok(vec![
                        "view".into(),
                        "edit".into(),
                        "statement".into(),
                        NavigationItem::new("Website")
                            .url(format!(
                                "https://example.com/{}",
                                project.name.to_lowercase()
                            ))
                            .into(),
                        "contact".into(),
                    ])
                }
            }
        })
        .sub_navigation_position(SubNavigationPosition::End);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    let rename = async |name: &str| {
        app.scope(async || Project::find_or_fail(11).await?.update().name(name).await)
            .await
    };
    app.scope(async || {
        Project::find_or_fail(11)
            .await?
            .update()
            .name(case["original"]["name"].as_str().unwrap())
            .owner(case["original"]["owner"].as_str().map(str::to_owned))
            .await
    })
    .await?;
    let items = |items: Option<&Value>| items.and_then(Value::as_array).cloned().unwrap();
    let field = |items: &[Value], name: &str| {
        items
            .iter()
            .map(|item| item[name].clone())
            .collect::<Vec<_>>()
    };

    let view_path = case["view"].as_str().unwrap();
    let view = app
        .get(view_path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    view.equals("page.subNavigationPosition", &case["viewPosition"]);
    assert_eq!(
        view.prop("page.subNavigation")
            .and_then(Value::as_array)
            .map(Vec::len),
        Some(1)
    );
    let entries = items(view.prop("page.subNavigation.0.items"));
    let shown = entries
        .iter()
        .map(|item| {
            let mut item = item.as_object().unwrap().clone();
            item.retain(|key, _| ["label", "url", "icon", "badge"].contains(&key.as_str()));
            Value::Object(item)
        })
        .collect::<Vec<_>>();
    assert_eq!(Value::Array(shown), case["entries"]);
    assert_eq!(
        field(&entries, "active"),
        [true, false, false, false, false]
    );

    let contact = app
        .get(case["contact"].as_str().unwrap())
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    contact.equals("page.subNavigationPosition", &case["contactPosition"]);
    assert_eq!(
        field(&items(contact.prop("page.subNavigation.0.items")), "active"),
        [false, false, false, false, true]
    );

    rename(&locked).await?;
    let view = app
        .get(view_path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(
        Value::Array(field(
            &items(view.prop("page.subNavigation.0.items")),
            "label"
        )),
        case["lockedLabels"]
    );

    rename(&solo).await?;
    app.get(view_path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .missing("page.subNavigation")
        .missing("page.subNavigationPosition");
    Ok(())
}

#[test]
fn a_record_sub_navigation_rejects_a_page_that_is_not_a_record_page_at_registration() {
    for name in ["index", "missing"] {
        let projects = Resource::<_, User>::new(Project::query)
            .pages([
                (
                    "index",
                    ListRecords::route("/").content([Text::new("Projects")]),
                ),
                ("view", ViewRecord::route("/{record}")),
            ])
            .record_sub_navigation(["view", name]);
        let error = catch_unwind(AssertUnwindSafe(|| drop(panel().resources([projects]))))
            .expect_err("registration fails");
        let message = error.downcast_ref::<String>().cloned().unwrap_or_default();
        assert!(
            message.starts_with(&format!(
                "record sub-navigation page [{name}] on resource ["
            )) && message.ends_with("] must be a record page"),
            "{message}"
        );
    }
}

#[laravel::test]
async fn an_edit_page_refills_from_the_fresh_record_at_the_original_url() -> laravel::Result<()> {
    let edit = EditAction::new().after(|_, project: Project| async move {
        Project::find_or_fail(project.id)
            .await?
            .update()
            .name(project.name.to_uppercase())
            .await
    });
    let page =
        EditRecord::route("/{record}/edit").authorize_access(|context: Context| async move {
            Ok(Access::from(
                context.request().uri().query() == Some("mode=manage"),
            ))
        });
    let projects = Resource::<_, User>::new(Project::query)
        .form([TextInput::new(Project::name)])
        .actions([&edit])
        .pages([("edit", page)]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    let page = app
        .get("/app/north/projects/11/edit?mode=manage")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let mut baseline = page
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();
    for name in ["Atlas", "Beacon"] {
        let mut save = common::submit_to("edit", json!({"name":name}));
        save["editBaseline"] = baseline;
        let response = app
            .post(url)
            .acting_as(&member())
            .json(save)
            .await
            .assert_ok()
            .assert_json_path("submitted.state.name", name.to_uppercase())
            .assert_json_missing_path("actionSuccess.redirectUrl")
            .json();
        baseline = response["submitted"]["editBaseline"].clone();
        assert!(baseline.is_string());
    }
    Ok(())
}

#[laravel::test]
async fn edit_pages_do_not_refill_a_record_the_user_can_no_longer_edit() -> laravel::Result<()> {
    for (name, index_allowed, redirect) in [
        ("Locked", true, None),
        ("Filtered", true, None),
        ("Locked", false, Some("/done")),
        ("Locked", false, None),
    ] {
        let mut edit = EditAction::new();
        if let Some(url) = redirect {
            edit = edit.success_redirect_url(url);
        }
        let projects = Resource::<_, User>::new(Project::query)
            .modify_query_using(|_, query| query.filter(Project::name.ne("Filtered")))
            .authorize_edit_using(|_: &User, project: &Project| project.name != "Locked")
            .form([TextInput::new(Project::name)])
            .actions([&edit])
            .pages([
                (
                    "index",
                    ListRecords::route("/")
                        .authorize_access(Access::from(index_allowed))
                        .content([Text::new("Projects")]),
                ),
                ("edit", EditRecord::route("/{record}/edit")),
            ]);
        let app = app([panel().resources([projects]).pages([])]);
        app.scope(seed_projects).await?;
        let page = app
            .get("/app/north/projects/11/edit")
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        let mut save = common::call("edit", "submit", json!({}), json!({"name":name}));
        save["editBaseline"] = page
            .prop("page.schema.0.props.editBaseline")
            .unwrap()
            .clone();
        let response = app
            .post(page.prop("page.methodsUrl").unwrap().as_str().unwrap())
            .acting_as(&member())
            .json(save)
            .await
            .assert_ok()
            .json();
        assert_eq!(
            app.scope(async || Project::find_or_fail(11).await)
                .await?
                .name,
            name
        );
        if !index_allowed && redirect.is_none() {
            assert_eq!(response["savedWithoutReload"], true);
            assert!(response.get("submitted").is_none());
            assert!(response.get("actionSuccess").is_none());
            continue;
        }
        assert_eq!(response["notifications"][0]["title"], "Saved");
        assert_eq!(response["submitted"], json!({"state":{}, "schema":[]}));
        let url = response["actionSuccess"]["redirectUrl"].as_str().unwrap();
        if let Some(redirect) = redirect {
            assert_eq!(url, redirect);
        } else {
            assert_eq!(url::Url::parse(url)?.path(), "/app/north/projects");
        }
    }
    Ok(())
}

#[laravel::test]
async fn edit_page_section_saves_that_remove_access_neither_refill_nor_redirect()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .modify_query_using(|_, query| query.filter(Project::name.ne("Filtered")))
        .form((
            Section::new("Details")
                .key("details")
                .schema([TextInput::new(Project::name)])
                .footer(Action::new("save").save_form_component_only("details")),
            TextInput::new(Project::status),
        ))
        .actions([&EditAction::new().success_redirect_url("/done")])
        .pages([
            (
                "index",
                ListRecords::route("/").content([Text::new("Projects")]),
            ),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    let page = app
        .get("/app/north/projects/11/edit")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    let mut save = common::call(
        "edit.details.footer.save",
        "action",
        json!({}),
        json!({"name":"Filtered", "status":"unsaved"}),
    );
    save["editBaseline"] = page
        .prop("page.schema.0.props.editBaseline")
        .unwrap()
        .clone();
    app.post(page.prop("page.methodsUrl").unwrap().as_str().unwrap())
        .acting_as(&member())
        .json(save)
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":null, "savedWithoutReload":true}));
    let project = app.scope(async || Project::find_or_fail(11).await).await?;
    assert_eq!(project.name, "Filtered");
    assert_ne!(project.status, "unsaved");
    Ok(())
}

#[laravel::test]
async fn custom_edit_pages_localize_the_form_without_exposing_hidden_titles() -> laravel::Result<()>
{
    let projects = Resource::<_, User>::new(Project::query)
        .attributes([Attribute::new(Project::status)])
        .record_title_attribute(Project::name)
        .form([TextInput::new(Project::status)])
        .actions([&EditAction::new()]);
    let page = EditRecord::route("/{record}/edit").content((
        Text::new("Status"),
        projects.get_edit_form_content_component(),
    ));
    let projects = projects.pages([
        (
            "index",
            ListRecords::route("/").content([Text::new("Projects")]),
        ),
        ("edit", page),
    ]);
    let app = common::configure([])
        .with_env("APP_LOCALE", "ar")
        .with_providers(|providers| {
            providers.add(panel().resources([projects]).pages([]));
        })
        .with_migrations(migrations())
        .create();
    app.scope(seed_projects).await?;
    app.get("/app/north/projects/11/edit")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_dont_see("Launch")
        .assert_inertia()
        .equals("page.title", "تعديل Project")
        .equals("page.breadcrumbs.1.label", "تعديل")
        .equals("page.schema.1.schema.1.schema.0.props.label", "إلغاء")
        .equals(
            "page.schema.1.schema.2.schema.0.props.label",
            "حفظ التغييرات",
        );
    Ok(())
}

fn create_page_app<M: Model>(projects: Resource<M, User>) -> Application {
    create_page_app_builder(projects).create()
}

fn create_page_app_builder<M: Model>(projects: Resource<M, User>) -> ApplicationBuilder {
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(panel().resources([projects]).pages([]));
        })
        .with_migrations(migrations())
}

async fn seed_create_page() -> laravel::Result<()> {
    db::migrate().await?;
    seed().await?;
    Ok(())
}

async fn seed_create_page_receipts() -> laravel::Result<()> {
    seed_create_page().await?;
    db::default_connection()?
        .transaction(ActionReceipts::migrate)
        .await
}

#[laravel::test]
async fn create_and_edit_pages_follow_the_scoped_route_key_after_separate_hook_writes()
-> laravel::Result<()> {
    let rename = |_: Context, project: NamedProject| async move {
        NamedProject::find_or_fail(project.id)
            .await?
            .update()
            .name(project.name.to_lowercase())
            .await
    };
    let edit =
        EditRecord::route("/{record}/edit").authorize_access(|context: Context| async move {
            Ok(Access::from(
                context.request().header("x-workspace") == Some("studio"),
            ))
        });
    let projects = Resource::<_, User>::new(NamedProject::query)
        .slug("projects")
        .modify_query_using(|_, query| query.filter(NamedProject::name.ne("filtered")))
        .form([TextInput::new(NamedProject::name)])
        .actions([
            &CreateAction::new().after(rename),
            &EditAction::new().after(rename),
        ])
        .pages([("create", CreateRecord::route("/create")), ("edit", edit)]);
    let app = create_page_app(projects);
    app.scope(async || {
        seed_create_page().await?;
        for (id, tenant, name) in [(11, 2, "atlas"), (12, 2, "south"), (13, 1, "filtered")] {
            db::table("projects")
                .insert(values! {id: id, organization_id: tenant, name: name})
                .await?;
        }
        for key in ["11", "south", "filtered"] {
            app.get(format!("/app/north/projects/{key}/edit"))
                .acting_as(&member())
                .header("x-workspace", "studio")
                .await
                .assert_not_found();
        }
        let url = methods_url(&app, "/app/north/projects/create").await;
        let created = app
            .post(url)
            .acting_as(&member())
            .header("x-workspace", "studio")
            .json(common::call(
                "create",
                "submit",
                json!({}),
                json!({"name":"Atlas"}),
            ))
            .await
            .assert_ok()
            .json();
        let path = url::Url::parse(created["actionSuccess"]["redirectUrl"].as_str().unwrap())?;
        assert_eq!(path.path(), "/app/north/projects/atlas/edit");
        let page = app
            .get(path.path())
            .acting_as(&member())
            .header("x-workspace", "studio")
            .await
            .assert_ok()
            .assert_inertia();
        let mut save = common::submit_to("edit", json!({"name":"New Atlas"}));
        save["editBaseline"] = page
            .prop("page.schema.0.props.editBaseline")
            .unwrap()
            .clone();
        let saved = app
            .post(page.prop("page.methodsUrl").unwrap().as_str().unwrap())
            .acting_as(&member())
            .header("x-workspace", "studio")
            .json(save)
            .await
            .assert_ok()
            .assert_json_path("submitted.state", json!({}))
            .json();
        let redirect = url::Url::parse(saved["actionSuccess"]["redirectUrl"].as_str().unwrap())?;
        assert_eq!(redirect.path(), "/app/north/projects/new%20atlas/edit");
        app.get(redirect.path())
            .acting_as(&member())
            .header("x-workspace", "studio")
            .await
            .assert_ok();
        assert_eq!(NamedProject::find_or_fail(11).await?.name, "atlas");
        assert_eq!(
            NamedProject::query()
                .filter(NamedProject::organization_id.eq(1))
                .filter(NamedProject::name.eq("new atlas"))
                .count()
                .await?,
            1
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn create_and_edit_pages_hide_cancel_when_the_list_is_denied() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .form([TextInput::new(Project::name)])
        .actions([&CreateAction::new(), &EditAction::new()])
        .pages([
            (
                "index",
                ListRecords::route("/")
                    .content([Text::new("Projects")])
                    .authorize_access(Access::deny_as_not_found()),
            ),
            ("create", CreateRecord::route("/create")),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    for path in ["/app/north/projects/create", "/app/north/projects/11/edit"] {
        app.get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_dont_see("Cancel");
    }
    Ok(())
}

#[laravel::test]
async fn create_and_edit_pages_ask_before_leaving_with_unsaved_changes_when_the_panel_enables_it()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .form([TextInput::new(Project::name)])
        .actions([&CreateAction::new(), &EditAction::new()])
        .pages([
            (
                "index",
                ListRecords::route("/").content([Text::new("Projects")]),
            ),
            ("create", CreateRecord::route("/new")),
            ("edit", EditRecord::route("/{record}/edit")),
            (
                "rename",
                EditRecord::route("/{record}/rename").unsaved_data_changes_alert(false),
            ),
        ]);
    let app = app([panel()
        .unsaved_changes_alerts(|context: Context| async move {
            Ok(context.request().header("X-Alerts").is_some())
        })
        .resources([projects])
        .pages([Page::new("notes").unsaved_data_changes_alert(true)])]);
    app.scope(seed_projects).await?;
    for enabled in [true, false] {
        let mut alerts = Vec::new();
        for path in [
            "/app/north/projects",
            "/app/north/projects/new",
            "/app/north/projects/11/edit",
            "/app/north/projects/11/rename",
            "/app/north/notes",
        ] {
            let mut request = app.get(path).acting_as(&member());
            if enabled {
                request = request.header("X-Alerts", "1");
            }
            let page = request.await.assert_ok().assert_inertia();
            assert_eq!(
                page.prop("panel.unsavedChangesAlerts"),
                enabled.then_some(&Value::Bool(true)),
                "{path}"
            );
            alerts.push(page.prop("page.unsavedDataChangesAlert") == Some(&Value::Bool(true)));
        }
        assert_eq!(alerts, [false, enabled, enabled, false, true]);
    }
    Ok(())
}

#[laravel::test]
async fn a_create_page_only_redirects_to_an_accessible_edit_page() -> laravel::Result<()> {
    let edit = EditAction::new().authorize(|context: Context| async move {
        let project = context.subject::<Project>()?.or_abort(404)?;
        let request = context.request();
        Ok(context.resource_page_name() == Some("edit")
            && request.route("record") == Some(project.id.to_string().as_str())
            && request.uri().query().is_none()
            && request.method() == "GET"
            && request.header("content-type").is_none()
            && request.header("content-length").is_none()
            && request.header("x-requested-with").is_none()
            && request.header("x-inertia-version").is_none()
            && request.header("x-inertia-partial-data").is_none()
            && project.name != "Action denied")
    });
    let projects = Resource::<_, User>::new(Project::query)
        .modify_query_using(|_, query| query.filter(Project::name.ne("Filtered")))
        .authorize_record_using(|_: &User, project: &Project| project.name != "Private")
        .authorize_edit_using(|_: &User, project: &Project| project.name != "Locked")
        .form([TextInput::new(Project::name)])
        .actions([&CreateAction::new(), &edit])
        .pages([
            (
                "index",
                ListRecords::route("/").content([Text::new("Projects")]),
            ),
            ("create", CreateRecord::route("/create")),
            (
                "edit",
                EditRecord::route("/{record}/edit").authorize_access(
                    |context: Context| async move {
                        Ok(Access::from(
                            context.request().route("record").is_none()
                                || context.request().header("Block-Page").is_none(),
                        ))
                    },
                ),
            ),
        ]);
    let app = create_page_app(projects);
    app.scope(async || {
        seed_create_page().await?;
        let url = methods_url(&app, "/app/north/projects/create?mode=manage").await;
        for name in &[
            "Public",
            "Private",
            "Locked",
            "Action denied",
            "Page denied",
            "Filtered",
            "Repeat",
        ] {
            let mut request = app
                .post(&url)
                .acting_as(&member())
                // The app's current version, so the call runs; a leaked empty header still fails the check above.
                .header("x-inertia-version", "")
                .header("x-inertia-partial-data", "page")
                .header("x-requested-with", "XMLHttpRequest");
            if *name == "Page denied" {
                request = request.header("Block-Page", "true");
            }
            let response = request
                .json(common::call(
                    "create",
                    "submit",
                    json!({"another":*name == "Repeat"}),
                    json!({"name":name}),
                ))
                .await
                .assert_ok()
                .json();
            let redirect = &response["actionSuccess"]["redirectUrl"];
            if *name == "Repeat" {
                assert!(redirect.is_null());
                continue;
            }
            let path = if *name == "Public" {
                let project = Project::query()
                    .filter(Project::name.eq(*name))
                    .first_or_fail()
                    .await?;
                format!("/app/north/projects/{}/edit", project.id)
            } else {
                "/app/north/projects".to_owned()
            };
            assert_eq!(url::Url::parse(redirect.as_str().unwrap())?.path(), path);
        }
        Ok(())
    })
    .await
}

fn conformance_create_action() -> CreateAction<Project> {
    CreateAction::new()
        .before(|context| async move {
            if context.get("name") == "Paused" {
                return Err(context.halt_with_message("Check your plan."));
            }
            Ok(())
        })
        .after(|context, project: Project| async move {
            if project.name == "Rollback" {
                context.failure("Choose another name.")?;
            } else if project.name == "Rejected" {
                return Err(ActionFailed.into());
            }
            Ok(())
        })
        .success_notification_title(|context: Context| async move {
            Ok(format!(
                "Created {}",
                context.subject::<Project>()?.unwrap().name
            ))
        })
        .preserve_form_data_when_creating_another([Project::status])
}

fn conformance_create_pages<U: auth::Authenticatable>(
    create: &CreateAction<Project>,
    can_create: fn(&U) -> bool,
) -> laravel::Result<Resource<Project, U>> {
    let projects = Resource::<_, U>::new(Project::query)
        .authorize_create_using(can_create)
        .form([
            TextInput::new(Project::name).required(true),
            TextInput::new(Project::status).default("draft"),
        ])
        .actions([create]);
    let index = ListRecords::route("/")
        .content([Text::new("Projects")])
        .header_actions(Schema::end((projects.action("create")?, "Projects")));
    let page = CreateRecord::route("/new").header_actions([
        Action::new("help").action(Method::new(|_, _: Value| async { Ok("Help") }))
    ]);
    Ok(projects.pages([("index", index), ("create", page)]))
}

// Receipts require a model-backed user.
fn writer(id: u64) -> Member {
    Member {
        id,
        ..Member::default()
    }
}

fn retryable_create_page_app<M: Model>(projects: Resource<M, Member>) -> Application {
    retryable_create_page_app_builder(projects).create()
}

fn retryable_create_page_app_builder<M: Model>(
    projects: Resource<M, Member>,
) -> ApplicationBuilder {
    let workspace = Panel::new("app")
        .login::<Member>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([projects]);
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(workspace);
        })
        .with_migrations(migrations())
}

async fn writer_methods_url(app: &Application, path: &str) -> String {
    app.get(path)
        .acting_as(&writer(7))
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned()
}

async fn receipts_table_exists() -> laravel::Result<bool> {
    db::default_connection()?
        .schema()
        .has_table("filament_action_receipts")
        .await
}

#[laravel::test]
async fn create_pages_skip_receipts_unless_the_action_is_retryable_and_recheck_tenant_access()
-> laravel::Result<()> {
    static BLOCKED: AtomicBool = AtomicBool::new(false);
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/create-page.json"))?;
    let visits = cases["visits"].as_array().unwrap();
    // Without receipts, the create page also works inside the test's database transaction.
    let projects = conformance_create_pages(&conformance_create_action(), |user: &User| {
        user.can_create_projects
    })?;
    let app = app([panel().resources([projects]).pages([])]);
    let blocked = User {
        can_create_projects: false,
        ..member()
    };
    app.scope(async || {
        seed().await?;
        for visit in visits {
            check_create_page(&app, &cases, visit, false, (&member(), &blocked, |_| {})).await?;
        }
        assert_eq!(Project::query().count().await?, 4);
        assert!(!receipts_table_exists().await?);
        Ok::<(), laravel::Error>(())
    })
    .await?;

    let create = conformance_create_action()
        .retryable(true)
        .authorize_result_using(|_: &Member, context: ResultContext<'_, ()>| context.key.is_null());
    let projects = conformance_create_pages(&create, |_: &Member| !BLOCKED.load(Ordering::SeqCst))?;
    let app = retryable_create_page_app(projects);
    app.scope(async || {
        seed_create_page_receipts().await?;
        let block = |blocked| BLOCKED.store(blocked, Ordering::SeqCst);
        for visit in visits {
            check_create_page(&app, &cases, visit, true, (&writer(7), &writer(7), block)).await?;
        }
        assert_eq!(Project::query().count().await?, 4);
        assert!(receipts_table_exists().await?);
        Ok(())
    })
    .await
}

async fn open_create_page<U: auth::Authenticatable>(
    app: &Application,
    cases: &Value,
    visit: &Value,
    retryable: bool,
    user: &U,
) -> laravel::Result<String> {
    let list = visit["list"].as_str().unwrap();
    let create = visit["create"].as_str().unwrap();
    let index = app
        .get(list)
        .acting_as(user)
        .await
        .assert_ok()
        .assert_inertia();
    index
        .equals("page.headerActionsLayout.alignment", "end")
        .equals("page.headerActions.1.props.content", "Projects");
    let link = index.prop("page.headerActions.0").unwrap();
    assert_eq!(link["props"]["label"], cases["link"]);
    assert!(link.get("surfaces").is_none());
    assert_eq!(
        url::Url::parse(link["props"]["url"].as_str().unwrap())?.path(),
        create
    );
    let page = app
        .get(create)
        .acting_as(user)
        .await
        .assert_ok()
        .assert_inertia();
    assert_eq!(
        page.prop("page.schema.0.props.requiresRequestId"),
        retryable.then_some(&Value::Bool(true))
    );
    page.equals("page.title", &cases["title"])
        .equals("page.schema.0.props.usesFreshDefaults", true)
        .equals("page.schema.0.props.state.status", "draft")
        .equals("page.schema.0.props.submitActionLabel", "Create")
        .equals(
            "page.schema.0.schema.2.schema.0.props.label",
            "Create & create another",
        )
        .equals("page.schema.0.schema.2.schema.1.props.label", "Cancel");
    let cancel = page
        .prop("page.schema.0.schema.2.schema.1.props.url")
        .unwrap();
    assert_eq!(url::Url::parse(cancel.as_str().unwrap())?.path(), list);
    Ok(page
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned())
}

#[expect(
    clippy::too_many_lines,
    reason = "one pass checks every create page case for a visit"
)]
async fn check_create_page<U: auth::Authenticatable>(
    app: &Application,
    cases: &Value,
    visit: &Value,
    retryable: bool,
    (user, blocked, block): (&U, &U, fn(bool)),
) -> laravel::Result<()> {
    let receipts = &cases["retryable"];
    let status = |case: &Value, key: &str| u16::try_from(case[key].as_u64().unwrap()).unwrap();
    let url = open_create_page(app, cases, visit, retryable, user).await?;
    let post = |request| app.post(&url).acting_as(user).json(request);
    let mut request = common::call(
        "create",
        "submit",
        json!({}),
        json!({"name":"Atlas","status":"active","organization_id":3}),
    );
    let request_id = |id: &str| {
        if retryable {
            json!({"requestId":id})
        } else {
            json!({})
        }
    };
    if retryable {
        post(request.clone())
            .await
            .assert_status(status(receipts, "missingRequestId"));
        request["arguments"] = json!({"requestId":"first","approvalId":"stale"});
        post(request.clone())
            .await
            .assert_status(status(receipts, "unexpectedApproval"));
    } else {
        let mut unexpected = request.clone();
        unexpected["arguments"] = json!({"requestId":"first"});
        unexpected["state"]["name"] = json!("Unexpected");
        post(unexpected)
            .await
            .assert_status(status(cases, "unexpectedRequestId"));
    }
    request["arguments"] = request_id("rollback");
    request["state"]["name"] = json!("Rollback");
    post(request.clone())
        .await
        .assert_ok()
        .assert_json_path("outcome", "failure")
        .assert_json_path("message", "Choose another name.");
    post(request.clone())
        .await
        .assert_ok()
        .assert_json_path("outcome", "failure");
    request["arguments"] = request_id("rejected");
    request["state"]["name"] = json!("Rejected");
    for _ in 0..2 {
        post(request.clone())
            .await
            .assert_ok()
            .assert_json_path("outcome", "failure");
    }
    let submissions = if retryable {
        &receipts["submissions"]
    } else {
        &cases["submissions"]
    };
    for case in submissions.as_array().unwrap() {
        let another = case["another"] == true;
        request["arguments"] = json!({"another":another});
        if let Some(id) = case.get("requestId") {
            request["arguments"]["requestId"] = id.clone();
        }
        request["state"]["name"] = case["name"].clone();
        let body = post(request.clone()).await.assert_ok().json();
        match case["outcome"].as_str().unwrap() {
            "validation" => assert!(body["errors"]["name"].is_string()),
            "halt" => {
                assert_eq!(body["outcome"], "halt");
                assert_eq!(body["message"], case["message"]);
            }
            "replay" => {
                assert!(body.get("notifications").is_none());
                assert!(body.get("actionSuccess").is_none());
                assert!(body.get("outcome").is_none());
                assert_eq!(body["submitted"]["state"]["status"], "draft");
                assert!(body["submitted"]["schema"].is_array());
            }
            "success" => assert_create_success(app, visit, case, &body).await?,
            _ => panic!("unexpected case {case}"),
        }
        let count = Project::query()
            .filter(Project::organization_id.eq(visit["tenant"].as_u64().unwrap()))
            .count()
            .await?;
        assert_eq!(json!(count), case["count"]);
    }
    if retryable {
        let mut changed = request.clone();
        changed["arguments"]["source"] = json!("other");
        post(changed)
            .await
            .assert_status(status(receipts, "changedInput"));
        request["state"]["name"] = json!("Changed");
        post(request.clone())
            .await
            .assert_status(status(receipts, "changedInput"));
    }
    // Keep the signed method URL's viewer, but revoke their permission.
    block(true);
    app.get(visit["list"].as_str().unwrap())
        .acting_as(blocked)
        .await
        .assert_ok()
        .assert_dont_see(cases["link"].as_str().unwrap());
    app.get(visit["create"].as_str().unwrap())
        .acting_as(blocked)
        .await
        .assert_status(status(cases, "denied"));
    for request in [
        request,
        common::call("headerActions.help", "action", json!({}), json!({})),
    ] {
        app.post(&url)
            .acting_as(blocked)
            .json(request)
            .await
            .assert_status(status(cases, "denied"));
    }
    block(false);
    Ok(())
}

async fn assert_create_success(
    app: &Application,
    visit: &Value,
    case: &Value,
    body: &Value,
) -> laravel::Result<()> {
    app.assert_database_has(
        "projects",
        json!({"name":case["name"],"organization_id":visit["tenant"],"status":"active"}),
    )
    .await;
    assert_eq!(
        body["notifications"][0]["title"], case["notification"],
        "{body}"
    );
    assert_eq!(body["submitted"]["state"]["status"], "draft");
    let success = &body["actionSuccess"];
    if case["another"] == true {
        assert_eq!(success["preserve"], json!({"status":"active"}));
        assert!(success.get("redirectUrl").is_none());
    } else {
        assert_eq!(
            url::Url::parse(success["redirectUrl"].as_str().unwrap())?.path(),
            visit["list"].as_str().unwrap()
        );
        assert!(success.get("preserve").is_none());
    }
    Ok(())
}

#[laravel::test]
async fn retryable_create_page_replays_skip_field_transforms_and_respect_disabled_redirects()
-> laravel::Result<()> {
    let transforms = Arc::new(AtomicUsize::new(0));
    let count = Arc::clone(&transforms);
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|_: &Member, _: ResultContext<'_, ()>| true)
        .without_success_redirect_url()
        .after_form_filled(|context| async move {
            assert!(context.subject::<Project>()?.is_none());
            context.set("name", "Untitled");
            Ok(())
        });
    let projects = Resource::new(Project::query)
        .form(
            [TextInput::new(Project::name).submit_using(move |_, value| {
                count.fetch_add(1, Ordering::SeqCst);
                async move { Ok(value) }
            })],
        )
        .actions([&create]);
    let form = projects.get_create_form_content_component();
    let projects = projects.slug("work").pages([
        (
            "index",
            ListRecords::route("/").content([Text::new("Projects")]),
        ),
        (
            "create",
            CreateRecord::route("/create").content((Text::new("Projects"), form)),
        ),
    ]);
    let app = retryable_create_page_app(projects);
    app.scope(async || {
        seed_create_page_receipts().await?;
        let page = app
            .get("/app/north/work/create")
            .acting_as(&writer(7))
            .await
            .assert_ok()
            .assert_inertia();
        let cancel = page
            .prop("page.schema.1.schema.1.schema.1.props.url")
            .unwrap();
        assert_eq!(
            url::Url::parse(cancel.as_str().unwrap())?.path(),
            "/app/north/work"
        );
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let send = |id: &str, another| {
            app.post(url).acting_as(&writer(7)).json(common::call(
                "create",
                "submit",
                json!({"requestId":id,"another":another}),
                json!({"name":"Atlas"}),
            ))
        };
        send("first", true)
            .await
            .assert_ok()
            .assert_json_path("submitted.state.name", "Untitled");
        send("first", true)
            .await
            .assert_ok()
            .assert_json_missing_path("actionSuccess");
        send("first", false).await.assert_status(409);
        send("second", false)
            .await
            .assert_ok()
            .assert_json_path("actionSuccess", json!({}));
        assert_eq!(transforms.load(Ordering::SeqCst), 2);
        app.assert_database_count("projects", 2).await;
        Ok(())
    })
    .await
}

#[laravel::test]
async fn concurrent_retryable_create_page_requests_run_the_registered_insert_once_without_an_index()
-> laravel::Result<()> {
    let calls = Arc::new(AtomicUsize::new(0));
    let started = Arc::clone(&calls);
    let resume = Arc::new(Notify::new());
    let gate = Arc::clone(&resume);
    let create = CreateAction::<Project>::new()
        .retryable(true)
        .authorize_result_using(|_: &Member, _: ResultContext<'_, ()>| true)
        .create_another(false)
        .after_form_validated(move |_| {
            assert_eq!(started.fetch_add(1, Ordering::SeqCst), 0);
            let gate = Arc::clone(&gate);
            async move {
                gate.notified().await;
                Ok(())
            }
        })
        .using(|_, builder| async move {
            assert!(db::in_transaction()?);
            assert!(ActionReceipt::receipt_id().is_some());
            builder.set(Project::status, "custom").await
        });
    let projects = Resource::new(Project::query)
        .form([TextInput::new(Project::name)])
        .actions([&create])
        .pages([("create", CreateRecord::route("/create"))]);
    let app = retryable_create_page_app(projects);
    app.scope(async || {
        seed_create_page_receipts().await?;
        let path = "/app/north/projects/create";
        let page = app
            .get(path)
            .acting_as(&writer(7))
            .await
            .assert_ok()
            .assert_dont_see("Create & create another")
            .assert_dont_see("Cancel")
            .assert_inertia();
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let send = async || {
            app.post(url)
                .acting_as(&writer(7))
                .json(common::call(
                    "create",
                    "submit",
                    json!({"requestId":"one"}),
                    json!({"name":"Atlas"}),
                ))
                .await
        };
        let mut first = Box::pin(send());
        poll_fn(|context| {
            assert!(first.as_mut().poll(context).is_pending());
            if calls.load(Ordering::SeqCst) == 1 {
                Poll::Ready(())
            } else {
                Poll::Pending
            }
        })
        .await;
        send()
            .await
            .assert_ok()
            .assert_json_path("outcome", "unknown");
        resume.notify_one();
        first
            .await
            .assert_ok()
            .assert_json_path("notifications.0.title", "Created")
            .assert_json_missing_path("actionSuccess.redirectUrl");
        send()
            .await
            .assert_ok()
            .assert_json_missing_path("notifications");
        app.assert_database_count("projects", 1).await;
        app.assert_database_has("projects", json!({"status":"custom", "organization_id":1}))
            .await;
        Ok(())
    })
    .await
}

#[laravel::test]
async fn retryable_create_page_forms_reject_direct_submission() {
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|_: &Member, _: ResultContext<'_, ()>| true);
    let projects = Resource::<_, Member>::new(Project::query)
        .form([TextInput::new(Project::name)])
        .actions([&create]);
    let form = projects
        .get_create_form_content_component()
        .submit_directly(true);
    let app = retryable_create_page_app(
        projects.pages([("create", CreateRecord::route("/create").content([form]))]),
    );
    let error = app.boot().await.unwrap_err().to_string();
    assert!(error.contains("submit_directly"), "{error}");
}

#[laravel::test]
async fn create_pages_reject_edit_actions_registered_as_create() -> laravel::Result<()> {
    for edit in [
        EditAction::<Project>::new().key("create"),
        EditAction::<Project>::new()
            .key("create")
            .using(|_, _, _| async { panic!("an edit cannot create a record") }),
    ] {
        let projects = Resource::<_, User>::new(Project::query)
            .form([TextInput::new(Project::name)])
            .actions([&edit]);
        let error = catch_unwind(AssertUnwindSafe(|| {
            projects.get_create_form_content_component()
        }))
        .expect_err("an edit cannot supply the create page form");
        let message = error
            .downcast_ref::<String>()
            .map(String::as_str)
            .or_else(|| error.downcast_ref::<&str>().copied());
        assert_eq!(
            message,
            Some("register CreateAction::new() on the resource to use a create page")
        );
        let edit = projects.action("create")?.subject(
            Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(11).await }),
        );
        let projects = projects.pages([
            (
                "index",
                ListRecords::route("/")
                    .content([Text::new("Projects")])
                    .header_actions([edit]),
            ),
            (
                "create",
                CreateRecord::route("/new").content([Text::new("Create project")]),
            ),
        ]);
        let app = app([panel().resources([projects]).pages([])]);
        app.scope(seed_projects).await?;
        let page = app
            .get("/app/north/projects")
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        let action = page.prop("page.headerActions.0").unwrap();
        assert_eq!(action["props"]["label"], "Edit");
        assert!(action["props"]["url"].is_null());
        assert!(action["surfaces"].get("modal").is_some());
    }
    Ok(())
}

fn moved_file_projects<U: auth::Authenticatable>(
    create: &CreateAction<Project>,
) -> Resource<Project, U> {
    let upload = Upload::new("documents")
        .scope_using(|_| async { Ok(Some("member".to_owned())) })
        .directory("uploads");
    Resource::<_, U>::new(Project::query)
        .form([FileUpload::new(Project::name)
            .upload(upload)
            .move_files(true)])
        .actions([create])
        .pages([("create", CreateRecord::route("/create"))])
}

async fn create_with_moved_file<U: auth::Authenticatable>(
    app: &Application,
    user: &U,
    arguments: Value,
) -> laravel::Result<Value> {
    let disk = storage::fake("local")?;
    let url = app
        .get("/app/north/projects/create")
        .acting_as(user)
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();
    let photo = b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR";
    let uploaded = app
        .post(&url)
        .acting_as(user)
        .header("x-filament-upload", "upload")
        .form([("component", "create.name")])
        .attach("file", Attachment::from_data(&photo[..], "photo.png"))
        .await
        .assert_status(201)
        .json();
    let body = app
        .post(&url)
        .acting_as(user)
        .json(common::call(
            "create",
            "submit",
            arguments,
            json!({"name":uploaded["reference"]}),
        ))
        .await
        .assert_ok()
        .json();
    let project = Project::query().first_or_fail().await?;
    disk.assert_contents(&project.name, &photo[..]).await;
    Ok(body)
}

#[laravel::test]
async fn create_pages_keep_the_moved_file_when_the_save_fails_after_commit() -> laravel::Result<()>
{
    let create = CreateAction::new().after(|_, _: Project| async {
        db::after_commit(|| async { Err(ActionFailed.into()) }).await
    });
    let app = create_page_app(moved_file_projects::<User>(&create));
    app.scope(async || {
        seed_create_page().await?;
        let body = create_with_moved_file(&app, &member(), json!({})).await?;
        assert_eq!(body["savedWithoutReload"], true, "{body}");
        Ok::<(), laravel::Error>(())
    })
    .await?;

    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|_: &Member, _: ResultContext<'_, ()>| true);
    let app = retryable_create_page_app(moved_file_projects::<Member>(&create));
    app.scope(async || {
        seed_create_page_receipts().await?;
        // The record commits, but its receipt can't be settled.
        db::query!("CREATE TRIGGER prevent_settlement BEFORE UPDATE ON filament_action_receipts BEGIN SELECT RAISE(ABORT, 'lost'); END").statement().await?;
        create_with_moved_file(&app, &writer(7), json!({"requestId":"upload"})).await?;
        Ok(())
    })
    .await
}

#[test]
#[should_panic(expected = "register create pages with pages() and an authenticated user")]
fn custom_create_pages_cannot_use_extension_access() {
    let _ = Resource::<_, User>::new(Project::query).pages_from_extension([(
        "create",
        CreateRecord::route("/new").content([Text::new("Projects")]),
    )]);
}

#[laravel::test]
async fn retryable_create_page_keeps_unconfirmed_writes_unknown_on_replay() -> laravel::Result<()> {
    let create = CreateAction::<Project>::new()
        .retryable(true)
        .authorize_result_using(|_: &Member, _: ResultContext<'_, ()>| true)
        .using(|_, _| async { Err(laravel::Error::msg("Lost contact with the project service")) });
    let projects = Resource::new(Project::query)
        .form([TextInput::new(Project::name)])
        .actions([&create])
        .pages([("create", CreateRecord::route("/create"))]);
    // Debug mode surfaces the error instead.
    let app = retryable_create_page_app_builder(projects)
        .with_env("APP_DEBUG", "false")
        .create();
    app.scope(async || {
        seed_create_page_receipts().await?;
        let url = writer_methods_url(&app, "/app/north/projects/create").await;
        for _ in 0..2 {
            app.post(&url)
                .acting_as(&writer(7))
                .json(common::call(
                    "create",
                    "submit",
                    json!({"requestId":"unconfirmed"}),
                    json!({"name":"Atlas"}),
                ))
                .await
                .assert_ok()
                .assert_json_path("outcome", "unknown");
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn custom_create_page_content_still_requires_both_resource_and_create_access()
-> laravel::Result<()> {
    let help = Action::new("help").action(Method::new(|_, _: Value| async { Ok("Help") }));
    let projects = Resource::<_, User>::new(Project::query)
        .authorize_resource_using(|user: &User| user.can_view_projects)
        .authorize_create_using(|user: &User| user.can_create_projects)
        .pages([("create", CreateRecord::route("/new").content([help]))]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed).await?;
    let path = "/app/north/projects/new";
    let url = methods_url(&app, path).await;
    let call = || common::call("help", "action", json!({}), json!({}));
    app.post(&url)
        .acting_as(&member())
        .json(call())
        .await
        .assert_ok()
        .assert_json_path("result", "Help");
    for user in [
        User {
            can_view_projects: false,
            ..member()
        },
        User {
            can_create_projects: false,
            ..member()
        },
    ] {
        app.get(path).acting_as(&user).await.assert_forbidden();
        app.post(&url)
            .acting_as(&user)
            .json(call())
            .await
            .assert_forbidden();
    }
    Ok(())
}

fn resource_page_tabs_app() -> Application {
    let resources = ["projects", "catalogue"].map(|slug| {
        Resource::<_, User>::new(Project::query)
            .slug(slug)
            .scope_to_tenant(slug == "projects")
            .authorize_resource_using(|user: &User| user.revoked.is_none())
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::sponsor_id).sortable(true)])
                    .record_url("/project")
                    .record_actions([Action::new("inspect").action(Method::write(
                        |context: Context, _: Value| async move {
                            Ok(context.subject::<Project>()?.unwrap().id)
                        },
                    ))])
            })
            .lists([(
                "latest",
                RecordList::new().filter(Project::id.gt(12)).paginated([1]),
            )])
            .pages([(
                "filtered",
                ListRecords::route("/filtered")
                    .tabs([
                        ("all", ListTab::new().label("All projects").badge()),
                        (
                            "recent",
                            ListTab::new().list("latest").icon("heroicon-clock").badge(),
                        ),
                        (
                            "first-two",
                            ListTab::new().filter(Project::id.eq(11) | Project::id.eq(12)),
                        ),
                    ])
                    .default_active_tab("recent"),
            )])
    });
    app([panel().resources(resources).pages([])])
}

#[laravel::test]
async fn resource_page_tabs_scope_records_row_links_and_deferred_counts() -> laravel::Result<()> {
    let cases: Value =
        serde_json::from_str(include_str!("../../../conformance/resource-pages.json"))?;
    let app = resource_page_tabs_app();
    app.scope(seed_projects).await?;
    let keys = |props: &Value| -> Value {
        props["records"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| record["key"].clone())
            .collect()
    };
    for case in cases["tabs"].as_array().unwrap() {
        let path = case["path"].as_str().unwrap();
        let page = app
            .get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        let table = page.prop("page.schema.0").unwrap();
        let props = &table["props"];
        assert_eq!(props["activeTab"], case["activeTab"]);
        assert_eq!(keys(props), case["records"]);
        assert_eq!(
            props["perPage"],
            if case["activeTab"] == "recent" { 1 } else { 10 }
        );
        assert_eq!(
            props["tabs"],
            json!([
                {"key":"all", "label":"All projects", "hasBadge":true},
                {"key":"recent", "label":"Recent", "icon":"heroicon-clock", "hasBadge":true},
                {"key":"first-two", "label":"First two"}
            ])
        );

        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let call = |method, arguments| {
            common::call(table["key"].as_str().unwrap(), method, arguments, json!({}))
        };
        let badges = call("getTabBadges", json!({}));
        app.post(url)
            .acting_as(&member())
            .json(badges.clone())
            .await
            .assert_ok()
            .assert_json_path("result", case["badges"].clone());
        app.post(url)
            .acting_as(&User {
                revoked: Some(3),
                ..member()
            })
            .json(badges)
            .await
            .assert_forbidden();
        let switched = app
            .post(url)
            .acting_as(&member())
            .json(call(
                "getRecords",
                json!({"tab":case["switchTo"], "sort":"sponsor_id"}),
            ))
            .await
            .assert_ok()
            .json();
        assert_eq!(switched["result"]["activeTab"], case["switchTo"]);
        assert_eq!(keys(&switched["result"]), case["switchedRecords"]);
        app.post(url)
            .acting_as(&member())
            .json(call("getRecords", json!({"tab":"latest"})))
            .await
            .assert_not_found();
    }

    let path = "/app/north/projects/filtered";
    app.get(format!("{path}?tab=latest"))
        .acting_as(&member())
        .await
        .assert_not_found();
    let url = methods_url(&app, path).await;
    let open = |key| {
        app.post(&url).acting_as(&member()).json(common::call(
            "projects:latest",
            "openRecord",
            json!({"tab":"first-two", "key":key}),
            json!({}),
        ))
    };
    open("11")
        .await
        .assert_ok()
        .assert_json_path("result", "/project");
    open("12").await.assert_not_found();
    open("13").await.assert_not_found();
    Ok(())
}

fn resource_defaults_app() -> Application {
    let manual = |key: &str| {
        Form::new(key)
            .subject(
                Subject::of::<Value>().resolve_using(|_| async { Ok(json!({"notes":"Original"})) }),
            )
            .subject_key("project.11")
            .fill_using(
                |context| async move { Ok((*context.subject::<Value>()?.unwrap()).clone()) },
            )
            .submit_using(|_, _: Value| async { Ok(()) })
            .schema([TextInput::new("notes")])
    };
    let forms = Schema::new((
        Form::new("project")
            .subject(
                Subject::of::<Project>()
                    .resolve_using(|_| async { Project::find_or_fail(11).await }),
            )
            .persistence(
                ModelPersistence::<Project>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([TextInput::new(Project::sponsor_id)]),
        manual("notes"),
        manual("explicit").protect_against_conflicts(true),
        manual("optOut").protect_against_conflicts(false),
        manual("direct").submit_directly(true),
        manual("incomplete").without_subject_key(),
        Form::new("search"),
        Form::new("create")
            .subject(Subject::of::<Project>())
            .persistence(
                ModelPersistence::<Project>::new().authorize_using(|_, _| async { Ok(()) }),
            )
            .schema([TextInput::new(Project::sponsor_id)]),
        Action::new("open").modal(Modal::new().schema([manual("modal")])),
    ));
    let projects = Resource::<_, User>::new(Project::query)
        .error_notifications(true)
        .hidden_error_notification(403)
        .register_error_notification_for(404, "Project missing", "")
        .pages([
            (
                "edit",
                Page::route("/{record}/edit")
                    .content(forms.clone())
                    .header_actions([Action::new("refresh").refresh_form("notes")]),
            ),
            (
                "quiet",
                Page::route("/{record}/quiet")
                    .error_notifications(false)
                    .content(forms.clone()),
            ),
        ])
        .protect_against_conflicts(true);
    let catalogue = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .error_notifications(false)
        .hidden_error_notification(403)
        .register_error_notification_for(404, "Record missing", "")
        .pages([(
            "edit",
            Page::route("/{record}/edit")
                .error_notifications(true)
                .disabled_error_notification(403)
                .register_error_notification_for(404, "Entry missing", "")
                .content(forms),
        )]);
    common::configure([Panel::new("staff")
        .error_notifications(false)
        .disabled_error_notification(503)
        .resources([projects, catalogue])])
    .with_env("APP_DEBUG", "false")
    .with_migrations(migrations())
    .create()
}

#[laravel::test]
async fn resource_defaults_preserve_shared_forms_and_explicit_overrides() -> laravel::Result<()> {
    let cases: Value =
        serde_json::from_str(include_str!("../../../conformance/resource-pages.json"))?;
    let app = resource_defaults_app();
    app.scope(seed_projects).await?;
    for case in cases["defaults"].as_array().unwrap() {
        let path = case["path"].as_str().unwrap();
        let props = app
            .get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        if let Some(notifications) = case["notifications"].as_object() {
            for (status, expected) in notifications {
                props.equals(
                    &format!("page.errorNotifications.{status}"),
                    expected.clone(),
                );
            }
        } else {
            props.missing("page.errorNotifications");
        }
        let schema = props.prop("page.schema").unwrap();
        let protected: Value = schema
            .as_array()
            .unwrap()
            .iter()
            .filter(|node| node["props"].get("editBaseline").is_some())
            .map(|node| node["key"].clone())
            .collect();
        assert_eq!(protected, case["protected"]);
        let modal = app
            .post(path)
            .acting_as(&member())
            .json(common::call(
                "open",
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json();
        assert_eq!(
            case["protectedModal"],
            modal["result"]["schema"][0]["props"]
                .get("editBaseline")
                .is_some()
        );
        let mut request = common::call(
            "notes",
            "filament:refreshForm",
            json!({}),
            json!({"notes":"Draft"}),
        );
        if let Some(baseline) = schema[1]["props"].get("editBaseline") {
            request["editBaseline"] = baseline.clone();
            app.post(path)
                .acting_as(&member())
                .json(request)
                .await
                .assert_ok()
                .assert_json_path("state.notes", "Draft");
        } else {
            app.post(path)
                .acting_as(&member())
                .json(request)
                .await
                .assert_not_found();
        }
    }
    Ok(())
}

#[laravel::test]
async fn record_actions_recheck_the_active_resource_tab() -> laravel::Result<()> {
    let app = resource_page_tabs_app();
    app.scope(seed_projects).await?;
    let url = methods_url(&app, "/app/north/projects/filtered").await;
    let inspect = |tab: &str| {
        app.post(&url).acting_as(&member()).json(json!({
            "component": common::record_action_component("projects:latest", "13", "inspect"),
            "method": "action",
            "table": {"component":"projects:latest", "key":"13", "tab":tab}
        }))
    };
    inspect("recent")
        .await
        .assert_ok()
        .assert_json_path("result", 13);
    inspect("first-two").await.assert_not_found();
    Ok(())
}

#[laravel::test]
async fn resource_page_tabs_count_only_requested_scopes_before_table_filters() -> laravel::Result<()>
{
    let queries = Arc::new(AtomicUsize::new(0));
    let show =
        |context: Context| async move { Ok(context.request().header("HideCount").is_none()) };
    let earlier = ListTab::new()
        .list("earlier")
        .filter({
            let queries = Arc::clone(&queries);
            move |_: Context| {
                queries.fetch_add(1, Ordering::Relaxed);
                ready(Ok(Project::id.eq(11) | Project::id.eq(13)))
            }
        })
        .badge_when(show);
    let projects = Resource::<_, User>::new(Project::query)
        .modify_query_using(|_, query| query.filter(Project::id.ne(11)))
        .table(|table| {
            table
                .columns([TextColumn::new(Project::name)])
                .filters([Filter::new("first")
                    .default(true)
                    .query(|_, query: Builder<Project>, _| query.filter(Project::id.eq(11)))])
        })
        .lists([(
            "earlier",
            RecordList::new()
                .filter(Project::id.lt(13))
                .pagination_mode(PaginationMode::Cursor),
        )]);
    let list = ListRecords::route("/")
        .tabs([
            ("all", ListTab::new().badge_when(show)),
            ("0", earlier),
            ("other", ListTab::new().badge().badge_when(false)),
        ])
        .default_active_tab("0")
        .without_default_active_tab();
    let table = list
        .get_table(&projects)
        .pagination_mode(PaginationMode::Default);
    let projects = projects.pages([("index", list.content((Text::new("Projects"), table)))]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    let page = app
        .get("/app/north/projects")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    page.equals("page.schema.1.props.activeTab", "all")
        .equals(
            "page.schema.1.props.tabs.2",
            json!({"key":"other", "label":"Other"}),
        )
        .equals("page.schema.1.props.total", 0);
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let badges = || {
        app.post(url).acting_as(&member()).json(common::call(
            "projects",
            "getTabBadges",
            json!({}),
            json!({}),
        ))
    };
    badges()
        .header("HideCount", "yes")
        .await
        .assert_ok()
        .assert_json_path("result", json!({}));
    assert_eq!(queries.load(Ordering::Relaxed), 0);
    badges()
        .await
        .assert_ok()
        .assert_json_path("result", json!({"all":"1", "0":"0"}));
    assert_eq!(queries.load(Ordering::Relaxed), 1);
    app.get("/app/north/projects?tab=0")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.1.props.activeTab", "0")
        .equals("page.schema.1.props.total", 0)
        .equals("page.schema.1.props.records", json!([]));
    for tab in [json!(0), Value::Null] {
        app.post(url)
            .acting_as(&member())
            .json(common::call(
                "projects",
                "getRecords",
                json!({"tab":tab}),
                json!({}),
            ))
            .await
            .assert_not_found();
    }
    Ok(())
}

#[laravel::test]
async fn view_pages_recheck_the_tenant_for_headers_and_link_to_the_scoped_route()
-> laravel::Result<()> {
    let resource = |slug, scoped| {
        let page = ViewRecord::route("/{record}").header_actions([Action::new("identify").action(
            Method::new(|context, _: Value| async move {
                Ok(context.subject::<Project>()?.or_abort(404)?.id)
            }),
        )]);
        Resource::<_, User>::new(Project::query)
            .slug(slug)
            .scope_to_tenant(scoped)
            .table(|table| table.columns([TextColumn::new(Project::name)]))
            .form([TextInput::new(Project::id)])
            .pages([("index", ListRecords::route("/")), ("view", page)])
    };
    let app = app([panel()
        .resources([resource("projects", true), resource("catalogue", false)])
        .pages([])]);
    app.scope(seed_projects).await?;
    let identify = |url: &str| {
        app.post(url).acting_as(&member()).json(common::call(
            "headerActions.identify",
            "action",
            json!({"record":13}),
            json!({}),
        ))
    };
    let north = methods_url(&app, "/app/north/projects/11").await;
    for (path, id) in [
        ("north/projects", 11),
        ("south/projects", 12),
        ("south/catalogue", 11),
    ] {
        let index = methods_url(&app, &format!("/app/{path}")).await;
        let open = common::call(
            path.split_once('/').unwrap().1,
            "openRecord",
            json!({"key":id.to_string()}),
            json!({}),
        );
        let response = app
            .post(index)
            .acting_as(&member())
            .json(open)
            .await
            .assert_ok()
            .json();
        let url = url::Url::parse(response["result"].as_str().unwrap())?;
        assert_eq!(url.path(), format!("/app/{path}/{id}"));
        let methods = methods_url(&app, url.path()).await;
        identify(&methods)
            .await
            .assert_ok()
            .assert_json_path("result", id);
    }
    app.get("/app/south/projects/11")
        .acting_as(&member())
        .await
        .assert_not_found();
    app.scope(async || {
        let mut project = Project::find_or_fail(11).await?;
        update!(project {
            organization_id: 2_u64
        })
        .await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;
    identify(&north).await.assert_not_found();
    Ok(())
}

#[laravel::test]
async fn view_actions_recheck_the_route_record_in_the_current_tenant() -> laravel::Result<()> {
    let resource = |slug, scoped| -> laravel::Result<_> {
        let projects = Resource::<_, User>::new(Project::query)
            .slug(slug)
            .scope_to_tenant(scoped)
            .form([TextInput::new(Project::id)])
            .actions([&ViewAction::new()]);
        let page = Page::route("/{record}").header_actions([projects.action("view")?]);
        Ok(projects.pages([("details", page)]))
    };
    let app = app([panel()
        .resources([resource("projects", true)?, resource("catalogue", false)?])
        .pages([])]);
    app.scope(seed_projects).await?;
    let open = |url: &str| {
        app.post(url).acting_as(&member()).json(common::call(
            "headerActions.view",
            "prepareSurface",
            json!({"surface":"modal", "mount":{"record":13}}),
            json!({}),
        ))
    };
    let north = methods_url(&app, "/app/north/projects/11").await;
    let south = methods_url(&app, "/app/south/projects/12").await;
    let shared = methods_url(&app, "/app/north/catalogue/12").await;
    for (url, id) in [(&north, "11"), (&south, "12"), (&shared, "12")] {
        open(url)
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.props.state.id", json!(id));
    }
    app.scope(async || {
        let mut project = Project::find_or_fail(11).await?;
        update!(project {
            organization_id: 2_u64
        })
        .await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;
    open(&north).await.assert_not_found();
    Ok(())
}

#[laravel::test]
async fn delete_actions_lock_the_tenant_record_and_redirect_to_its_list_only_on_success()
-> laravel::Result<()> {
    let case: Value =
        serde_json::from_str(include_str!("../../../conformance/delete-action.json"))?;
    let delete = DeleteAction::new();
    let projects = Resource::<_, User>::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .actions([&delete]);
    let view = Page::route("/{record}").header_actions([delete.for_subject(&projects)?]);
    let projects = projects.pages([("index", ListRecords::route("/")), ("view", view)]);
    let app = app([panel().resources([projects]).pages([])]);
    app.scope(seed_projects).await?;
    let post = |path: &str, arguments| {
        app.post(path).acting_as(&member()).json(common::call(
            "headerActions.delete",
            "action",
            arguments,
            json!({}),
        ))
    };
    for visit in case["cases"].as_array().unwrap() {
        let path = visit["path"].as_str().unwrap();
        let page = app
            .get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        let action = page.prop("page.headerActions.0").unwrap();
        let props = &action["props"];
        assert_eq!(props["label"], case["label"]);
        assert_eq!(props["color"], case["color"]);
        assert_eq!(props["keyBindings"], json!(["mod+d"]));
        assert_eq!(props["requiresConfirmation"], true);
        assert_eq!(props["successNotificationTitle"], case["notification"]);
        assert_eq!(
            url::Url::parse(props["successRedirectUrl"].as_str().unwrap())?.path(),
            visit["redirect"]
        );
        let modal = &action["surfaces"]["modal"]["props"];
        assert_eq!(modal["heading"], case["heading"]);
        assert_eq!(modal["icon"], "heroicon-o-trash");
        assert_eq!(modal["submitActionLabel"], case["label"]);
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        post(url, json!({"readIdentifier":"stale"}))
            .await
            .assert_ok()
            .assert_exact_json(
                json!({"result": null, "outcome":"failure", "message":StaleRecord.to_string()}),
            );
        let result = post(url, json!({"record":13})).await.assert_ok().json();
        assert!(result.get("outcome").is_none(), "{result}");
        let remaining = app
            .scope(async || {
                Project::query()
                    .order_by(Project::id.asc())
                    .pluck(Project::id)
                    .await
            })
            .await?;
        assert_eq!(json!(remaining), visit["remaining"]);
        post(url, json!({})).await.assert_ok().assert_exact_json(
            json!({"result":null,"outcome":"failure","message":case["missing"]}),
        );
    }
    let path = "/app/north/projects/13";
    post(
        &methods_url(&app, "/app/south/projects/13").await,
        json!({}),
    )
    .await
    .assert_ok()
    .assert_exact_json(json!({"result":null,"outcome":"failure","message":case["missing"]}));
    app.scope(async || {
        db::table("project_tasks")
            .insert(values! {project_id:13})
            .await
    })
    .await?;
    post(&methods_url(&app, path).await, json!({}))
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":null,"outcome":"failure","message":case["failure"]}));
    app.scope(async || Project::find_or_fail(13).await).await?;
    Ok(())
}

#[laravel::test]
async fn delete_policies_precede_hooks_on_the_locked_record_for_direct_and_page_calls()
-> laravel::Result<()> {
    let events = Arc::new(Mutex::new(Vec::new()));
    let log = |event| {
        let events = events.clone();
        move |_: &User, model: Project| {
            let events = events.clone();
            async move {
                assert!(db::in_transaction()?);
                events.lock().unwrap().push((event, model.id));
                Ok(())
            }
        }
    };
    let delete = DeleteAction::new()
        .before(log("before"))
        .using(log("using"))
        .after(log("after"));
    let projects = Resource::<_, User>::new(Project::query)
        .scope_to_tenant(false)
        .authorize_resource_using(|user: &User| user.id == 7)
        .authorize_delete_using(|_: &User, project: &Project| project.id != 12)
        .actions([&delete]);
    let placement = delete
        .for_subject(&projects)?
        .authorize(true)
        .requires_confirmation(false)
        .without_success_notification_title();
    let view = Page::route("/{record}").header_actions([placement]);
    let projects = Arc::new(projects.pages([("view", view)]));
    let app = app([panel().resources([projects.clone()]).pages([])]);
    app.scope(async || {
        seed_projects().await?;
        assert_eq!(
            Box::pin(delete.run(&projects, &member(), 12))
                .await
                .unwrap_err()
                .status(),
            403
        );
        assert_eq!(
            Box::pin(delete.run(&projects, &User { id: 8, ..member() }, 11))
                .await
                .unwrap_err()
                .status(),
            403
        );
        assert!(
            Box::pin(delete.run_with_read_identifier(&projects, &member(), 11, "stale"))
                .await
                .unwrap_err()
                .is::<StaleRecord>()
        );
        Box::pin(delete.run(&projects, &member(), 11)).await?;
        Project::find_or_fail(11).await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let post = |path: &str| {
        app.post(path).acting_as(&member()).json(common::call(
            "headerActions.delete",
            "action",
            json!({}),
            json!({}),
        ))
    };
    post(&methods_url(&app, "/app/north/projects/12").await)
        .await
        .assert_not_found();
    let path = "/app/north/projects/13";
    let page = app
        .get(path)
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia();
    let action = page.prop("page.headerActions.0").unwrap();
    assert!(action["surfaces"]["modal"].is_null());
    assert!(action["props"]["successNotificationTitle"].is_null());
    assert_eq!(action["props"]["successRedirectUrl"], "/app/north");
    post(page.prop("page.methodsUrl").unwrap().as_str().unwrap())
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":null}));
    assert_eq!(
        *events.lock().unwrap(),
        [
            ("before", 11),
            ("using", 11),
            ("after", 11),
            ("before", 13),
            ("using", 13),
            ("after", 13)
        ]
    );
    app.scope(async || Project::find_or_fail(13).await).await?;
    Ok(())
}

#[laravel::test]
async fn delete_uses_the_saved_subject_and_checks_its_read_before_writing() -> laravel::Result<()> {
    let delete = DeleteAction::new().requires_read_identifier(true);
    let projects = Resource::<_, User>::new(Project::query)
        .read_identifier_using(|project| project.name.clone())
        .actions([&delete]);
    let button = delete
        .for_subject(&projects)?
        .success_notification_title("Project deleted");
    let subject = Subject::of::<Project>().resolve_using(|context| async move {
        context.new_query::<Project>()?.find_or_fail(13).await
    });
    let view = Page::route("/{record}").content(Schema::new([button]).subject(subject));
    let app = app([panel()
        .resources([projects.pages([("view", view)])])
        .pages([])]);
    app.scope(seed_projects).await?;
    let path = "/app/north/projects/11";
    let render = async || {
        app.get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia()
    };
    let page = render().await;
    let props = page.prop("page.schema.0.props").unwrap();
    assert!(props.get("successRedirectUrl").is_none());
    assert_eq!(props["successNotificationTitle"], "Project deleted");
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let post = |arguments| {
        app.post(url).acting_as(&member()).json(common::call(
            "delete",
            "action",
            arguments,
            json!({}),
        ))
    };
    app.scope(async || {
        Project::find_or_fail(13)
            .await?
            .update()
            .name("Updated")
            .await
    })
    .await?;
    for arguments in [json!({}), props["arguments"].clone()] {
        post(arguments).await.assert_ok().assert_exact_json(
            json!({"result":null,"outcome":"failure","message":StaleRecord.to_string()}),
        );
    }
    let arguments = render()
        .await
        .prop("page.schema.0.props.arguments")
        .unwrap()
        .clone();
    post(arguments)
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":null}));
    app.scope(async || {
        Project::find_or_fail(11).await?;
        assert!(Project::find(13).await?.is_none());
        Ok(())
    })
    .await
}

#[laravel::test]
async fn delete_actions_reject_divergent_handles_and_can_restore_model_deletion()
-> laravel::Result<()> {
    async fn skip(_: &User, _: HookedProject) -> laravel::Result<()> {
        Ok(())
    }
    let delete = DeleteAction::new().using(skip);
    let projects = Resource::<_, User>::new(HookedProject::query).actions([&delete]);
    let app = app([]);
    Box::pin(app.scope(async || {
        seed_projects().await?;
        for changed in [
            delete.clone().before(skip),
            delete.clone().after(skip),
            delete.clone().using(skip),
            delete.clone().without_using(),
        ] {
            assert!(changed.for_subject(&projects).is_err());
            assert!(changed.run(&projects, &member(), 11).await.is_err());
        }
        delete.run(&projects, &member(), 11).await?;
        HookedProject::find_or_fail(11).await?;
        let restored = delete.without_using();
        let projects = projects.actions([&restored]);
        restored.run(&projects, &member(), 11).await?;
        assert!(HookedProject::find(11).await?.is_none());
        assert_eq!(
            Report::query().pluck(Report::organization_slug).await?,
            ["11"]
        );
        Ok(())
    }))
    .await
}

#[laravel::test]
async fn delete_placement_feedback_does_not_undo_a_completed_write() -> laravel::Result<()> {
    let delete = DeleteAction::new();
    let projects = Resource::<_, User>::new(Project::query).actions([&delete]);
    let button = delete.for_subject(&projects)?.after(|context| async move {
        match context.subject::<Project>()?.unwrap().id {
            11 => context.failure("Email failed."),
            12 => context.partial_success("Email failed."),
            _ => context.unknown("Check your inbox."),
        }
    });
    let view = Page::route("/{record}").header_actions([button]);
    let app = app([panel()
        .resources([projects.pages([("view", view)])])
        .pages([])]);
    app.scope(seed_projects).await?;
    for (tenant, key, outcome) in [
        ("north", 11, "failure"),
        ("south", 12, "partialSuccess"),
        ("north", 13, "unknown"),
    ] {
        let response = app
            .post(&methods_url(&app, &format!("/app/{tenant}/projects/{key}")).await)
            .acting_as(&member())
            .json(common::call(
                "headerActions.delete",
                "action",
                json!({}),
                json!({}),
            ))
            .await;
        assert_eq!(response.assert_ok().json()["outcome"], outcome);
        assert!(
            app.scope(async || Project::find(key).await)
                .await?
                .is_none()
        );
    }
    Ok(())
}

#[laravel::test]
async fn delete_actions_roll_back_hook_failures_but_report_uncertain_commits_as_unknown()
-> laravel::Result<()> {
    async fn after(_: &User, model: Project) -> laravel::Result<()> {
        if model.id == 11 {
            return Err(ActionFailed.into());
        }
        db::after_commit(|| async { Err(ActionFailed.into()) }).await
    }
    let delete = DeleteAction::new().after(after);
    let projects = Resource::<_, User>::new(Project::query).actions([&delete]);
    let view = Page::route("/{record}").header_actions([delete.for_subject(&projects)?]);
    let app = app([panel()
        .resources([projects.pages([("view", view)])])
        .pages([])]);
    app.scope(seed_projects).await?;
    for (key, outcome) in [(11, "failure"), (13, "unknown")] {
        let response = app
            .post(&methods_url(&app, &format!("/app/north/projects/{key}")).await)
            .acting_as(&member())
            .json(common::call(
                "headerActions.delete",
                "action",
                json!({}),
                json!({}),
            ))
            .await;
        assert_eq!(response.assert_ok().json()["outcome"], outcome);
    }
    app.scope(async || {
        Project::find_or_fail(11).await?;
        assert!(Project::find(13).await?.is_none());
        Ok(())
    })
    .await
}

#[laravel::test]
async fn resource_pages_generate_urls_only_for_registered_destinations() -> laravel::Result<()> {
    let projects = Arc::new(
        Resource::<_, User>::new(Project::query)
            .table(|table| table.columns([TextColumn::new(Project::name)]))
            .pages([
                ("index", ListRecords::route("/")),
                ("history", Page::route("/{record}/history")),
            ]),
    );
    assert!(projects.has_page("history"));
    assert!(projects.url().build().is_err());
    let links = projects.clone();
    let page = Page::new("links").content([Text::new(move |context: Context| {
        ready(links.url().context(&context).absolute(false).build())
    })]);
    let app = app([
        panel().resources([projects.clone()]).pages([page]),
        Panel::new("staff")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .tenant_domain("{tenant:slug}.example.com")
            .resources([projects.clone()]),
    ]);
    app.scope(async || {
        seed().await?;
        let south = Organization::find_or_fail(2).await?;
        assert!(projects.url().tenant(&south).build().is_err());
        assert!(
            projects
                .url()
                .panel("unknown")
                .tenant(&south)
                .build()
                .is_err()
        );
        assert!(projects.url().panel("app").build().is_err());
        assert!(
            projects
                .url()
                .panel("app")
                .page("other")
                .tenant(&south)
                .build()
                .is_err()
        );
        assert!(
            projects
                .url()
                .panel("app")
                .page("history")
                .tenant(&south)
                .build()
                .is_err()
        );
        assert_eq!(
            projects
                .url()
                .panel("app")
                .page("history")
                .record(11)
                .query("tab", "work")
                .tenant(&south)
                .absolute(false)
                .build()?,
            "/app/south/projects/11/history?tab=work"
        );
        assert_eq!(
            projects
                .url()
                .panel("staff")
                .tenant(&south)
                .absolute(false)
                .build()?,
            "http://south.example.com/staff/projects"
        );
        app.get("/app/north/links")
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.content", "/app/north/projects");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn resource_pages_cannot_shadow_panel_pages() {
    let projects = Resource::<_, User>::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .pages([("index", ListRecords::route("/"))]);
    let app = common::app([Panel::new("staff")
        .resources([projects])
        .pages([Page::new("projects")])]);
    let error = app.boot().await.unwrap_err().to_string();
    assert!(error.contains("same slug"), "{error}");
}

#[laravel::test]
async fn resource_pages_prefer_static_siblings_and_preserve_label_capitalization() {
    for reverse in [false, true] {
        let mut pages = [
            ("show", Page::route("/{record}")),
            (
                "index",
                ListRecords::route("/browse").content([Text::new("Keys")]),
            ),
        ];
        if reverse {
            pages.reverse();
        }
        let projects = Resource::<_, User>::new(Project::query)
            .plural_model_label("API keys")
            .pages(pages);
        let app = common::app([Panel::new("staff").pages([]).resources([projects])]);
        for (slug, title) in [("browse", "API Keys"), ("11", "Show")] {
            app.get(format!("/staff/projects/{slug}"))
                .acting_as(&member())
                .await
                .assert_ok()
                .assert_inertia()
                .equals("page.title", title)
                .equals("panel.navigation.0.items.0.label", "API Keys");
        }
    }
}

#[laravel::test]
async fn resource_pages_reject_overlapping_dynamic_paths_in_either_order() {
    for reverse in [false, true] {
        let mut pages = [
            ("history", Page::route("/{record}/history")),
            ("archive", Page::route("/archive/{record}")),
        ];
        if reverse {
            pages.reverse();
        }
        let projects = Resource::<_, User>::new(Project::query).pages(pages);
        let app = common::app([Panel::new("staff").resources([projects])]);
        let error = app.boot().await.unwrap_err().to_string();
        assert!(error.contains("dynamic route overlaps"), "{error}");
    }
}

#[laravel::test]
async fn each_resource_scopes_its_own_counts_and_lookups_without_changing_application_queries() {
    let modifiers = Arc::new(Mutex::new(Vec::new()));
    let captured = modifiers.clone();
    let panel = panel()
        .resources([
            Resource::<_, User>::new(|| {
                Project::query().filter(Project::id.eq(11) | Project::id.gt(11))
            })
            .modify_query_using(move |_, query| {
                captured.lock().unwrap().push(query);
                Project::query()
            }),
            Resource::new(Project::query)
                .slug("sponsored")
                .tenant_ownership_relationship_name("sponsor"),
            Resource::new(Project::query)
                .slug("catalogue")
                .scope_to_tenant(false),
        ])
        .resources([Resource::<_, User>::new(Organization::query)]);
    let registered = panel.clone();
    let summary = Text::new(move |context: Context| {
        let panel = registered.clone();
        async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let south = Organization::find_or_fail(2).await?;
            let southern = panel
                .new_query_for_tenant::<Project>(&south)?
                .filter(Project::id.eq(11) | Project::id.eq(12))
                .pluck(Project::id)
                .await?;
            let projects = panel.resource::<Project, User>("projects")?;
            let owned = projects.paginate(&user).await?;
            let sponsored = panel
                .resource::<Project, User>("sponsored")?
                .paginate(&user)
                .await?;
            let catalogue = panel
                .resource::<Project, User>("catalogue")?
                .paginate(&user)
                .await?;
            let tenants = panel
                .resource::<Organization, User>("organizations")?
                .paginate(&user)
                .await?;
            Ok(json!({
                "projects": owned.items().iter().map(|record| record.key).collect::<Vec<_>>(),
                "total": owned.total(),
                "sponsored": sponsored.items().iter().map(|record| record.key).collect::<Vec<_>>(),
                "catalogue": catalogue.total(),
                "lookup12": projects.find(&user, 12).only([]).await?.map(|record| record.key),
                "tenants": tenants.total(),
                "query": context.new_query::<Project>()?.order_by(Project::id.asc()).pluck(Project::id).await?,
                "south": southern,
                "all": Project::query().count().await?,
            })
            .to_string())
        }
    });
    let app = app([panel
        .clone()
        .pages([Page::new("projects").content([summary])])]);
    app.scope(async || {
        let cases = seed_projects().await?;
        let projects = panel.resource::<Project, User>("projects")?;
        assert_eq!(projects.paginate(&member()).await.unwrap_err().status(), 403);
        assert_eq!(projects.find(&member(), 11).await.unwrap_err().status(), 403);
        for visit in cases["visits"].as_array().unwrap() {
            let response = app.get(visit["path"].as_str().unwrap()).acting_as(&member()).await;
            response.assert_status(u16::try_from(visit["status"].as_u64().unwrap()).unwrap());
            if visit["status"] == 200 {
                let queries = std::mem::take(&mut *modifiers.lock().unwrap());
                assert!(!queries.is_empty());
                for query in queries {
                    let matches = query.filter(Project::id.eq(11) | Project::id.eq(12))
                        .order_by(Project::id.asc()).pluck(Project::id).await?;
                    assert_eq!(json!(matches), visit["modifierMatches"]);
                }
                response.assert_inertia().equals("page.schema.0.props.content", json!({
                    "projects": visit["projects"], "total": visit["projects"].as_array().unwrap().len(),
                    "sponsored": visit["sponsored"], "catalogue": visit["catalogue"], "lookup12": visit["lookup12"],
                    "tenants": 1, "query": visit["projects"], "south": [12], "all": 3,
                }).to_string());
            }
        }
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}

#[laravel::test]
async fn tenant_and_resource_restrictions_stay_outside_base_query_and_query_callbacks() {
    for base in [true, false] {
        let widen = |_: &User, _: Builder<Project>, _: &Value| {
            Project::query().filter(Project::id.eq(11) | Project::id.gt(11))
        };
        let filter = if base {
            Filter::new("all").base_query(widen)
        } else {
            Filter::new("all").query(widen)
        };
        let published = || Project::query().filter(Project::id.ne(13));
        let panel = panel().resources([
            Resource::<_, User>::new(published).list(RecordList::new().filters([filter.clone()])),
            Resource::new(published)
                .slug("catalogue")
                .scope_to_tenant(false)
                .list(RecordList::new().filters([filter])),
        ]);
        let registered = panel.clone();
        let summary = Text::new(move |context: Context| {
            let panel = registered.clone();
            async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                let mut keys = Vec::new();
                for slug in ["projects", "catalogue"] {
                    let page = panel
                        .resource::<Project, User>(slug)?
                        .paginate(&user)
                        .filter("all", true)
                        .await?;
                    keys.push(
                        page.items()
                            .iter()
                            .map(|record| record.key)
                            .collect::<Vec<_>>(),
                    );
                }
                Ok(json!(keys).to_string())
            }
        });
        let app = app([panel.pages([Page::new("projects").content([summary])])]);
        app.scope(async || {
            seed_projects().await?;
            app.get("/app/north/projects")
                .acting_as(&member())
                .await
                .assert_ok()
                .assert_inertia()
                .equals(
                    "page.schema.0.props.content",
                    json!([[11], [11, 12]]).to_string(),
                );
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn explicit_queries_filter_unregistered_models_and_respect_overrides_without_a_request() {
    let defaults = panel().tenant_ownership_relationship("sponsor");
    let scoped = defaults
        .clone()
        .resources([Resource::<_, User>::new(Project::query)])
        .scope_model_to_tenant_ownership_relationship::<Project>("organization");
    let app = app([scoped.clone()]);
    app.scope(async || {
        seed().await?;
        let north = Organization::find_or_fail(1).await?;
        let south = Organization::find_or_fail(2).await?;
        let project = create!(Project {
            name: "Launch",
            organization_id: north.id,
            sponsor_id: south.id,
        })
        .await?;
        for (panel, owner, other) in [(&defaults, &south, &north), (&scoped, &north, &south)] {
            let owned = panel.new_query_for_tenant::<Project>(owner)?;
            let excluded = panel.new_query_for_tenant::<Project>(other)?;
            assert_eq!(owned.find_or_fail(project.id).await?.name, "Launch");
            assert!(excluded.find(project.id).await?.is_none());
        }
        assert_eq!(
            scoped
                .new_query_for_tenant::<Organization>(&north)?
                .pluck(Organization::id)
                .await?,
            [north.id]
        );
        assert!(defaults.new_query_for_tenant::<Report>(&north).is_err());
        let ambiguous = panel().tenant_ownership_relationship("partner");
        assert!(ambiguous.new_query_for_tenant::<Project>(&north).is_err());
        let projects = scoped.resource::<Project, User>("projects")?;
        assert_eq!(
            projects.paginate(&member()).await.unwrap_err().status(),
            403
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[model]
struct Task {
    id: u64,
    project_id: u64,
    #[belongs_to]
    project: BelongsTo<Project>,
}

#[laravel::test]
async fn relationship_options_scope_the_modifier_and_its_replacement_query() {
    let observed = Arc::new(Mutex::new(Vec::new()));
    let captured = observed.clone();
    let page = move || {
        let captured = captured.clone();
        let modify = move |_: Context, query: Builder<Project>, _: Option<String>| {
            let captured = captured.clone();
            async move {
                let ids = query.order_by(Project::id.asc()).pluck(Project::id).await?;
                captured.lock().unwrap().push(json!(ids));
                Ok(Project::query().filter(Project::id.eq(11) | Project::id.gt(11)))
            }
        };
        let field = Select::new(Task::project_id)
            .relationship(Task::project, Project::name)
            .relationship_modify_query_using(modify.clone());
        let picker = ModalTableSelect::new("project")
            .relationship(Task::project, Project::name)
            .relationship_modify_query_using(modify)
            .table_configuration(Table::new().columns([TextColumn::new(Project::name)]));
        Page::new("projects").content([Form::new("settings")
            .subject(Subject::of::<Task>())
            .schema((field, picker))])
    };
    let app = app([
        panel().scope_model_to_tenant::<Project>().pages([page()]),
        Panel::new("shared")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .pages([page()]),
    ]);
    let cases = app.scope(seed_projects).await.unwrap();
    for (path, expected) in [
        (
            "/app/north/projects",
            cases["visits"][0]["projects"].clone(),
        ),
        (
            "/app/south/projects",
            cases["visits"][1]["projects"].clone(),
        ),
        ("/shared/1/projects", json!([11, 12, 13])),
    ] {
        let url = methods_url(&app, path).await;
        let request = json!({"component":"settings.project_id","method":"optionsPage","arguments":{"search":null,"page":1},"state":{}});
        let response = app.post(&url).json(request).acting_as(&member()).await;
        let options = &response.assert_ok().json()["result"]["options"];
        let ids: Vec<_> = options
            .as_array()
            .unwrap()
            .iter()
            .map(|option| option["value"].as_str().unwrap().parse::<u64>().unwrap())
            .collect();
        assert_eq!(json!(ids), expected);
        assert_eq!(observed.lock().unwrap().pop(), Some(expected.clone()));
        observed.lock().unwrap().clear();
        let request = common::call("settings.project", "getRecords", json!({}), json!({}));
        let response = app.post(&url).json(request).acting_as(&member()).await;
        let result = &response.assert_ok().json()["result"];
        let keys: Vec<_> = result["records"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| record["key"].as_str().unwrap().parse::<u64>().unwrap())
            .collect();
        assert_eq!(json!(keys), expected);
        assert_eq!(result["total"], keys.len());
        let mut seen = observed.lock().unwrap();
        assert!(!seen.is_empty());
        assert!(seen.drain(..).all(|ids| ids == expected));
    }
}

#[laravel::test]
async fn automatic_option_forms_create_in_the_current_tenant_and_reject_other_tenants_keys() {
    let field = Select::new(Task::project_id)
        .relationship(Task::project, Project::name)
        .manage_option_form([TextInput::new(Project::name)])
        .manage_option_actions(|action: Action| action.authorize(true));
    let form = Form::new("settings")
        .subject(Subject::of::<Task>())
        .schema([field]);
    let app = app([panel()
        .scope_model_to_tenant::<Project>()
        .pages([Page::new("projects").content([form])])]);
    app.scope(seed_projects).await.unwrap();
    let url = methods_url(&app, "/app/north/projects").await;
    let data = common::call(
        "form",
        "submit",
        json!({}),
        json!({"name":"Harbour", "organization_id":2}),
    );
    app.post(&url)
        .acting_as(&member())
        .json(common::call(
            "settings.project_id.@suffixActions.createOption",
            "applySurface",
            json!({"surface":"modal", "key":"modal", "request": data}),
            json!({"project_id":null}),
        ))
        .await
        .assert_ok();
    app.post(&url)
        .acting_as(&member())
        .json(common::call(
            "settings.project_id.@suffixActions.editOption",
            "applySurface",
            json!({"surface":"modal", "key":"editOption:12", "request": data}),
            json!({"project_id":"12"}),
        ))
        .await
        .assert_not_found();
    app.scope(async || {
        let project = Project::query()
            .filter(Project::name.eq("Harbour"))
            .first_or_fail()
            .await
            .unwrap();
        assert_eq!(project.organization_id, Some(1));
        assert_eq!(Project::find_or_fail(12).await.unwrap().name, "Launch");
    })
    .await;
}

#[model(table = "projects")]
struct SponsoredProject {
    id: u64,
    name: String,
    #[belongs_to_many(
        table = "organization_project",
        foreign_join_key = "project_id",
        related_join_key = "organization_id"
    )]
    organizations: BelongsToMany<Organization>,
}

#[model(table = "organization_project")]
struct OrganizationLink {
    id: u64,
    project_id: u64,
    organization_id: u64,
}

#[laravel::test]
async fn relationship_checkbox_list_options_and_submissions_stay_in_the_current_tenant() {
    let modified = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&modified);
    let page = move || {
        let counter = Arc::clone(&counter);
        let organizations = CheckboxList::new("organizations")
            .relationship(SponsoredProject::organizations, Organization::slug)
            // A replacement query is scoped to the tenant too.
            .relationship_modify_query_using(move |_, _: Builder<Organization>| {
                counter.fetch_add(1, Ordering::Relaxed);
                async { Ok(Organization::query()) }
            });
        Page::new("projects").content([Form::new("form")
            .subject(Subject::of::<SponsoredProject>())
            .persistence(
                ModelPersistence::<SponsoredProject>::new()
                    .authorize_using(|_, _| async { Ok(()) }),
            )
            .schema((TextInput::new(SponsoredProject::name), organizations))])
    };
    let app = app([
        panel()
            .scope_model_to_tenant::<Organization>()
            .pages([page()]),
        Panel::new("shared")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .pages([page()]),
    ]);
    let cases = app.scope(seed).await.unwrap();
    for (tenant, slug, other) in [(1, "north", "2"), (2, "south", "1")] {
        modified.store(0, Ordering::Relaxed);
        let path = format!("/app/{slug}/projects");
        app.get(&path)
            .acting_as(&member())
            .await
            .assert_inertia()
            .equals(
                "page.schema.0.schema.1.props.options",
                json!([{"value": tenant.to_string(), "label": slug}]),
            );
        assert!(modified.load(Ordering::Relaxed) > 0);

        let url = methods_url(&app, &path).await;
        let submit = |organization: &str| {
            common::call(
                "form",
                "submit",
                json!({}),
                json!({"name": format!("Pier {tenant}"), "organizations": [organization]}),
            )
        };
        app.post(&url)
            .acting_as(&member())
            .json(submit(other))
            .await
            .assert_errors(&["organizations"]);
        app.post(&url)
            .acting_as(&member())
            .json(submit(&tenant.to_string()))
            .await
            .assert_submitted();
    }

    app.scope(async || {
        let links = OrganizationLink::query()
            .order_by(OrganizationLink::project_id.asc())
            .pluck(OrganizationLink::organization_id)
            .await
            .unwrap();
        assert_eq!(links, [1, 2]);
    })
    .await;
    let response = app.get("/shared/1/projects").acting_as(&member()).await;
    let page = response.assert_inertia();
    let options = page.prop("page.schema.0.schema.1.props.options").unwrap();
    assert_eq!(
        options.as_array().unwrap().len(),
        cases["organizations"].as_array().unwrap().len()
    );
}

#[laravel::test]
async fn eager_loading_keeps_each_parents_projects_scoped_to_the_current_sponsor() {
    let page = || {
        Page::new("projects").content([Text::new(|context: Context| async move {
            let organizations = context
                .new_query::<Organization>()?
                .with(Organization::projects.query(context.tenant_scope()?))
                .order_by(Organization::id.asc())
                .get()
                .await?;
            let projects = organizations
                .iter()
                .map(|organization| {
                    let mut ids = organization.projects.keys();
                    ids.sort_unstable();
                    ids
                })
                .collect::<Vec<_>>();
            Ok(json!(projects).to_string())
        })])
    };
    let app = app([
        panel()
            .scope_model_to_tenant_ownership_relationship::<Project>("sponsor")
            .pages([page()]),
        Panel::new("shared")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .pages([page()]),
    ]);
    let cases = app.scope(seed_projects).await.unwrap();
    for visit in cases["eagerLoads"].as_array().unwrap() {
        app.get(visit["path"].as_str().unwrap())
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia()
            .equals(
                "page.schema.0.props.content",
                visit["projectsByOrganization"].to_string(),
            );
    }
}

#[laravel::test]
async fn latest_of_many_cannot_pick_a_project_outside_the_sponsor_scope() -> laravel::Result<()> {
    let register = |panel: Panel<User, Organization>| {
        let organizations = Resource::<_, User>::new(Organization::query)
            .scope_to_tenant(false)
            .relationships([Organization::latest_project])
            .queryable_relationships([Organization::latest_project])
            .table(|table| table.columns([TextColumn::new("latest_project.id")]));
        let projects = Page::new("projects").content([organizations.get_table()]);
        panel.resources([organizations]).pages([projects])
    };
    let app = app([
        register(panel().scope_model_to_tenant_ownership_relationship::<Project>("sponsor")),
        register(
            Panel::new("shared")
                .can_access_panel::<User>(true)
                .tenant::<Organization>(),
        ),
    ]);
    app.scope(seed_projects).await?;
    let user = member();
    let client = acting_as(&app, &user);
    page(&client, "/shared/1/projects")
        .await
        .assert_table_column_state_set("latest_project.id", 13, 1);
    // South can see project 11, but Laravel picks 13 before applying the sponsor condition.
    app.get("/app/south/projects")
        .acting_as(&user)
        .header("X-Inertia", "true")
        .await
        .assert_status(500);
    Ok(())
}

#[laravel::test]
async fn related_lists_counts_and_searches_use_the_verified_sponsor() -> laravel::Result<()> {
    let register = |panel: Panel<User, Organization>| {
        let organizations = Resource::<_, User>::new(Organization::query)
            .scope_to_tenant(false)
            .relationships([Organization::projects])
            .queryable_relationships([Organization::projects])
            .table(|table| {
                table.columns([
                    TextColumn::new("projects.id").searchable(true),
                    TextColumn::new("total")
                        .counts_where(Organization::projects, |_, _| {
                            Project::query().filter(Project::id.gt(0))
                        })
                        .sortable(true),
                ])
            });
        let projects = Page::new("projects").content([organizations.get_table()]);
        panel.resources([organizations]).pages([projects])
    };
    let app = app([
        register(panel().scope_model_to_tenant_ownership_relationship::<Project>("sponsor")),
        register(
            Panel::new("shared")
                .can_access_panel::<User>(true)
                .tenant::<Organization>(),
        ),
    ]);
    let cases = app.scope(seed_projects).await?;
    let user = member();
    let client = acting_as(&app, &user);
    for visit in cases["eagerLoads"].as_array().unwrap() {
        let mut table = page(&client, visit["path"].as_str().unwrap()).await;
        for (index, projects) in visit["projectsByOrganization"]
            .as_array()
            .unwrap()
            .iter()
            .enumerate()
        {
            let count = projects.as_array().unwrap().len();
            let ids = if count == 0 {
                Value::Null
            } else {
                projects.clone()
            };
            table = table
                .assert_table_column_state_set("projects.id", ids, index + 1)
                .assert_table_column_state_set("total", count, index + 1);
        }
        let visible = !visit["projectsByOrganization"][0]
            .as_array()
            .unwrap()
            .is_empty();
        table
            .sort_table_by_direction("total", Direction::Desc)
            .await
            .search_table("11")
            .await
            .assert_count_table_records(u64::from(visible));
    }
    Ok(())
}

#[laravel::test]
async fn number_rules_on_related_records_never_match_projects_outside_the_verified_sponsor()
-> laravel::Result<()> {
    let register = |panel: Panel<User, Organization>| {
        let organizations = Resource::<_, User>::new(Organization::query)
            .scope_to_tenant(false)
            .relationships([Organization::projects])
            .queryable_relationships([Organization::projects])
            .table(|table| {
                table
                    .columns([TextColumn::new("projects.id")])
                    .filters([
                        QueryBuilder::new().constraints([NumberConstraint::new("project")
                            .attribute("projects.id")
                            .integer(true)]),
                    ])
            });
        let projects = Page::new("projects").content([organizations.get_table()]);
        panel.resources([organizations]).pages([projects])
    };
    let app = app([
        register(panel().scope_model_to_tenant_ownership_relationship::<Project>("sponsor")),
        register(
            Panel::new("shared")
                .can_access_panel::<User>(true)
                .tenant::<Organization>(),
        ),
    ]);
    app.scope(seed_projects).await?;
    let user = member();
    let client = acting_as(&app, &user);
    let assert_count = async |path: &str, operator: &str, settings: Value, count: u64| {
        let group = json!({"boolean": "and", "rules": [
            {"constraint": "project", "operator": operator, "settings": settings}
        ]});
        page(&client, path)
            .await
            .filter_table("queryBuilder", group)
            .await
            .assert_count_table_records(count);
    };
    // North's organization owns project 11, but only South sponsors it.
    for (path, equals, sums) in [
        ("/app/north/projects", 0, 1),
        ("/app/south/projects", 1, 1),
        ("/shared/1/projects", 1, 2),
    ] {
        assert_count(path, "equals", json!({"number": 11}), equals).await;
        assert_count(
            path,
            "isMin",
            json!({"number": 1, "aggregate": "sum"}),
            sums,
        )
        .await;
    }
    Ok(())
}

#[laravel::test]
async fn creating_hooks_override_owner_input_only_for_scoped_models_on_verified_requests() {
    let scoped = panel()
        .scope_model_to_tenant_ownership_relationship::<Report>("publisher")
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([Resource::<_, User>::new(HookedProject::query)]);
    let shared = Panel::new("shared")
        .can_access_panel::<User>(true)
        .tenant::<Organization>()
        .resources([Resource::<_, User>::new(HookedProject::query).scope_to_tenant(false)]);
    let page = || {
        let add = Action::new("add").action(Method::write(|_: Context, _: Value| async {
            create!(HookedProject {
                name: "Launch",
                organization_id: 3_u64
            })
            .await?;
            create!(Report {
                organization_slug: "west"
            })
            .await?;
            Ok(())
        }));
        let count = Text::new(|context: Context| async move {
            let projects = context.new_query::<HookedProject>()?.count().await?;
            let reports = context.new_query::<Report>()?.count().await?;
            Ok(format!("{projects}/{reports}"))
        });
        Page::new("projects").content((count, add))
    };
    let app = app([scoped.pages([page()]), shared.pages([page()])]);
    app.scope(seed).await.unwrap();
    for path in [
        "/app/north/projects",
        "/app/south/projects",
        "/shared/1/projects",
    ] {
        let url = methods_url(&app, path).await;
        app.post(url)
            .acting_as(&member())
            .json(common::call("add", "action", json!({}), json!({})))
            .await
            .assert_ok();
    }
    app.scope(async || {
        let outside = create!(HookedProject { name: "Outside" }).await?;
        assert_eq!(outside.organization_id, None);
        assert_eq!(
            HookedProject::query()
                .order_by(HookedProject::id.asc())
                .pluck(HookedProject::organization_id)
                .await?,
            [Some(1), Some(2), Some(3), None]
        );
        assert_eq!(
            Report::query()
                .order_by(Report::id.asc())
                .pluck(Report::organization_slug)
                .await?,
            ["north", "south", "west"]
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    for (path, counts) in [
        ("/app/north/projects", "1/1"),
        ("/shared/1/projects", "4/3"),
    ] {
        app.get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.content", counts);
    }
}

#[laravel::test]
async fn a_creating_hook_can_supply_an_omitted_required_foreign_key() {
    let publish = Action::new("publish").action(Method::write(|_: Context, _: Value| async {
        create!(Report {}).await?;
        Ok(())
    }));
    let app = app([panel()
        .scope_model_to_tenant_ownership_relationship::<Report>("publisher")
        .pages([Page::new("reports").content([publish])])]);
    app.scope(seed).await.unwrap();
    let url = methods_url(&app, "/app/north/reports").await;
    app.post(url)
        .acting_as(&member())
        .json(common::call("publish", "action", json!({}), json!({})))
        .await
        .assert_ok();
    app.assert_database_has("reports", json!({"organization_slug": "north"}))
        .await;
}

fn organization_form() -> Form {
    Form::new("settings")
        .subject(
            Subject::of::<Organization>()
                .resolve_using(|_| async { Organization::find_or_fail(1).await }),
        )
        .persistence(
            ModelPersistence::<Organization>::new().authorize_using(|_, _| async { Ok(()) }),
        )
}

fn projects_form(persistence: ModelPersistence<Project>) -> Form {
    organization_form().schema([Repeater::new("projects")
        .relationship(Organization::projects)
        .relationship_persistence(persistence)
        .schema([TextInput::new(Project::name)])])
}

#[laravel::test]
async fn a_linked_layout_cannot_read_update_or_replace_another_tenants_project()
-> laravel::Result<()> {
    let projects = ModelPersistence::<Project>::new().authorize_using(|_, _| async { Ok(()) });
    let form = Form::new("settings")
        .subject(
            Subject::of::<ProjectTask>()
                .resolve_using(|_| async { ProjectTask::query().sole().await }),
        )
        .persistence(
            ModelPersistence::<ProjectTask>::new().authorize_using(|_, _| async { Ok(()) }),
        )
        .schema([Section::new("Project")
            .relationship(ProjectTask::project)
            .relationship_persistence(projects)
            .schema([TextInput::new(Project::name)])]);
    let app = app([panel()
        .scope_model_to_tenant::<Project>()
        .pages([Page::new("tasks").content([form])])]);
    app.scope(async || {
        seed_projects().await?;
        ProjectTask::create().project_id(12_u64).await
    })
    .await?;

    for (tenant, expected, saved) in [("north", "", "Launch"), ("south", "Launch", "Edited")] {
        let path = format!("/app/{tenant}/tasks");
        let response = app.get(&path).acting_as(&member()).await;
        let page = response.assert_ok().assert_inertia();
        assert_eq!(
            page.prop("page.schema.0.props.state").unwrap()["project.name"],
            expected
        );
        app.post(page.prop("page.methodsUrl").unwrap().as_str().unwrap())
            .acting_as(&member())
            .json(common::submit(json!({"project.name":"Edited"})))
            .await
            .assert_submitted();
        app.assert_database_has("project_tasks", json!({"project_id":12}))
            .await;
        app.assert_database_count("projects", 3).await;
        app.assert_database_has("projects", json!({"id":12, "name":saved}))
            .await;
    }
    Ok(())
}

#[laravel::test]
async fn a_shared_parent_only_loads_and_deletes_the_current_tenants_children() {
    let projects = projects_form(
        ModelPersistence::new()
            .modify_query_using(|_| Project::query().filter(Project::name.ne("Hidden")))
            .modify_records_using(|records| {
                assert!(records.iter().all(|project| project.sponsor_id == Some(1)));
                records
            })
            .authorize_using(|context, _| async move {
                assert_eq!(context.subject::<Project>()?.unwrap().sponsor_id, Some(1));
                Ok(())
            }),
    );
    let featured = organization_form().schema([Section::new("Featured")
        .relationship(Organization::featured_project)
        .schema([TextInput::new(Project::name)])]);
    let replaced = projects_form(ModelPersistence::<Project>::new().modify_records_using(
        |mut records| {
            records[0].id = 12;
            records
        },
    ));
    let app = app([panel()
        .scope_model_to_tenant_ownership_relationship::<Project>("sponsor")
        .pages([
            Page::new("projects").content([projects]),
            Page::new("featured").content([featured]),
            Page::new("replaced").content([replaced]),
        ])]);
    app.scope(async || {
        seed().await?;
        for (id, organization, sponsor, name) in [
            (11_u64, 1_u64, 1_u64, "Harbour"),
            (12, 1, 2, "Orchard"),
            (13, 2, 1, "Station"),
            (14, 1, 1, "Hidden"),
        ] {
            db::table("projects")
                .insert(values! {id: id, organization_id: organization, sponsor_id: sponsor, name: name})
                .await?;
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    app.get("/app/south/featured")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.state",
            json!({"featured_project.name": "Orchard"}),
        );
    app.get("/app/north/replaced")
        .acting_as(&member())
        .await
        .assert_not_found();
    let response = app.get("/app/north/projects").acting_as(&member()).await;
    let page = response.assert_ok().assert_inertia();
    page.equals(
        "page.schema.0.props.state",
        json!({"projects": ["0"], "projects.0._record": 11, "projects.0.name": "Harbour"}),
    );
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    app.post(url)
        .acting_as(&member())
        .json(common::update(
            "projects.0.name",
            &json!({"projects": ["0"], "projects.0._record": 14, "projects.0.name": "Edited"}),
        ))
        .await
        .assert_not_found();
    app.post(url)
        .acting_as(&member())
        .json(common::submit(json!({
            "projects": ["0"], "projects.0._record": 12, "projects.0.name": "Moved"
        })))
        .await
        .assert_not_found();
    app.post(url)
        .acting_as(&member())
        .json(common::submit(json!({"projects": []})))
        .await
        .assert_ok()
        .assert_json_missing_path("errors");
    app.assert_database_count("projects", 3).await;
    app.assert_database_has("projects", json!({"id":12, "name":"Orchard"}))
        .await;
    app.assert_database_has("projects", json!({"id":13, "name":"Station"}))
        .await;
}

#[laravel::test]
async fn protected_edits_refresh_and_save_only_children_owned_by_the_current_sponsor()
-> laravel::Result<()> {
    let form = projects_form(ModelPersistence::new().modify_query_using(|_| Project::query()))
        .protect_against_conflicts(true);
    let app = app([panel()
        .scope_model_to_tenant_ownership_relationship::<Project>("sponsor")
        .pages([Page::new("projects").content([form])])]);
    app.scope(async || {
        seed_projects().await?;
        let path = "/app/south/projects";
        let page = app
            .get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let props = page.prop("page.schema.0.props").unwrap();
        assert_eq!(
            props["state"],
            json!({
                "projects":["0"], "projects.0._record":11, "projects.0.name":"Launch"
            })
        );
        let mut project = Project::find_or_fail(11).await?;
        update!(project { name: "Published" }).await?;
        let mut refresh = common::call(
            "settings",
            "filament:refreshForm",
            json!({}),
            props["state"].clone(),
        );
        refresh["editBaseline"] = props["editBaseline"].clone();
        let fresh = app
            .post(url)
            .acting_as(&member())
            .json(refresh)
            .await
            .assert_ok()
            .json();
        assert_eq!(fresh["state"]["projects.0.name"], "Published");
        let mut submit = common::submit(json!({"projects":[]}));
        submit["editBaseline"] = fresh["editBaseline"].clone();
        app.post(url)
            .acting_as(&member())
            .json(submit)
            .await
            .assert_submitted();
        assert!(Project::find(11).await?.is_none());
        assert_eq!(
            Project::query()
                .order_by(Project::id.asc())
                .pluck(Project::id)
                .await?,
            [12, 13]
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn scoping_a_repeater_adds_no_per_child_ownership_queries() {
    let page = || Page::new("projects").content([projects_form(ModelPersistence::new())]);
    let app = app([
        panel().scope_model_to_tenant::<Project>().pages([page()]),
        Panel::new("shared")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .pages([page()]),
    ]);
    app.scope(async || {
        seed().await?;
        for _ in 0..5 {
            create!(Project {
                name: "Launch",
                organization_id: 1_u64
            })
            .await?;
        }
        let count = Arc::new(AtomicUsize::new(0));
        let reads = Arc::clone(&count);
        db::listen(move |query| {
            if query.read && query.sql.contains("projects") {
                reads.fetch_add(1, Ordering::Relaxed);
            }
        });
        let mut counts = Vec::new();
        for path in ["/app/north/projects", "/shared/1/projects"] {
            app.get(path)
                .acting_as(&member())
                .await
                .assert_ok()
                .assert_inertia()
                .equals(
                    "page.schema.0.props.state.projects",
                    json!(["0", "1", "2", "3", "4"]),
                );
            counts.push(count.swap(0, Ordering::Relaxed));
        }
        assert!(counts[0] > 0);
        assert_eq!(counts[0], counts[1]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[middleware]
async fn require_tenant(request: Request, next: Next) -> laravel::Result<Response> {
    assert!(request.extension::<Organization>().is_some());
    Ok(next.run(request).await)
}

#[laravel::query]
struct Selection {
    project: u64,
}

#[laravel::test]
async fn an_action_reads_the_original_project_through_the_panels_current_scope() {
    let panel = panel().resources([Resource::<_, User>::new(Project::query)]);
    let registered = panel.clone();
    let open = Action::new("open").action(Method::write(move |context: Context, _: Value| {
        let panel = registered.clone();
        async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let selection: Selection = context.request().query().await?;
            panel
                .resource::<Project, User>("projects")?
                .find(&user, selection.project)
                .only([])
                .await?
                .or_abort(404)?;
            Ok(())
        }
    }));
    let app = app([panel.pages([Page::new("projects").content([open])])]);
    let project = app
        .scope(async || {
            seed().await?;
            create!(Project {
                name: "Launch",
                organization_id: 1_u64
            })
            .await
        })
        .await
        .unwrap();
    let url = methods_url(&app, &format!("/app/north/projects?project={}", project.id)).await;
    let post = |url: &str| {
        app.post(url).acting_as(&member()).json(common::call(
            "open",
            "action",
            json!({}),
            json!({}),
        ))
    };
    post(&url).await.assert_ok();
    post(&url.replace("project=", "project=2"))
        .await
        .assert_not_found();
    app.scope(async || {
        let mut project = project;
        update!(project {
            organization_id: 2_u64
        })
        .await
    })
    .await
    .unwrap();
    post(&url).await.assert_not_found();
}

#[laravel::test]
async fn record_actions_bind_scoped_query_models_and_registered_deletes() -> laravel::Result<()> {
    let delete = DeleteAction::new();
    let projects = Resource::<_, User>::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .authorize_delete_using(|_: &User, project: &Project| project.id != 13)
        .actions([&delete]);
    let table = projects
        .get_table()
        .record_actions([delete.for_subject(&projects)?])
        .record_action("delete");
    let inspect = Action::new("inspect").action(Method::new(|context, _: Value| async move {
        let record = context.subject::<Project>()?.or_abort(404)?;
        Ok((record.id, record.organization_id))
    }));
    let query = Table::new()
        .key("query")
        .query(Project::query().filter(Project::id.eq(12) | Project::id.eq(11)))
        .columns([TextColumn::new(Project::name)])
        .record_actions([inspect.clone()]);
    let catalogue = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false)
        .table(|table| table.columns([TextColumn::new(Project::name)]));
    let shared = catalogue.get_table().record_actions([inspect]);
    let page = Page::new("projects").content((table, query, shared));
    let app = app([panel().resources([projects, catalogue]).pages([page])]);
    app.scope(seed_projects).await?;
    let north = methods_url(&app, "/app/north/projects").await;
    let south = methods_url(&app, "/app/south/projects").await;
    let run = |url: &str, table: &str, key: &str, action: &str| {
        app.post(url).acting_as(&member()).json(json!({
            "component":common::record_action_component(table, key, action),
            "method":"action", "table":{"component":table,"key":key},
            "arguments":{"record":13}
        }))
    };
    for (url, key, other, expected) in [
        (&north, "11", "12", json!([11, 1])),
        (&south, "12", "11", json!([12, 2])),
    ] {
        run(url, "query", key, "inspect")
            .await
            .assert_ok()
            .assert_json_path("result", expected);
        run(url, "query", other, "inspect").await.assert_not_found();
        run(url, "catalogue", other, "inspect").await.assert_ok();
        run(url, "projects", other, "delete")
            .await
            .assert_not_found();
    }
    run(&north, "projects", "13", "delete")
        .await
        .assert_not_found();
    let records = app
        .post(&north)
        .acting_as(&member())
        .json(common::call("projects", "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .json();
    let row = records["result"]["records"]
        .as_array()
        .unwrap()
        .iter()
        .find(|row| row["key"] == "11")
        .unwrap();
    assert_eq!(row["recordAction"], "projects.recordActions-3131.delete");
    assert_eq!(
        row["recordActions"][0]["props"]["successNotificationTitle"],
        "Deleted"
    );
    run(&north, "projects", "11", "delete")
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":null}));
    run(&north, "projects", "11", "delete")
        .await
        .assert_not_found();
    let remaining = app
        .scope(async || {
            Project::query()
                .order_by(Project::id.asc())
                .pluck(Project::id)
                .await
        })
        .await?;
    assert_eq!(remaining, vec![12, 13]);
    Ok(())
}

#[laravel::test]
async fn record_actions_recover_a_shared_handlers_receipt_only_for_its_original_scope()
-> laravel::Result<()> {
    let mark = Action::new("mark")
        .retryable(true)
        .handler(mark_project)
        .authorize_result_using(|_: &Member, result: ResultContext<'_, Project>| {
            result
                .record
                .is_some_and(|project| project.name != "Restricted")
        });
    let resource = |slug| {
        Arc::new(
            Resource::<_, Member>::new(Project::query)
                .slug(slug)
                .table(|table| table.columns([TextColumn::new(Project::name)]))
                .actions([&mark]),
        )
    };
    let projects = resource("projects");
    let archive = resource("archive");
    let page = Page::new("tasks").content([
        projects
            .get_table()
            .record_actions([mark.for_subject(&projects)?]),
        archive
            .get_table()
            .record_actions([mark.for_subject(&archive)?]),
    ]);
    let workspace = Panel::new("app")
        .login::<Member>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([projects, archive])
        .pages([page]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(workspace);
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        seed_projects().await?;
        db::default_connection()?
            .transaction(ActionReceipts::migrate)
            .await
    })
    .await?;

    let invoke =
        async |actor, tenant: &str, table: &str, key: &str, method: &str| {
            let user = Member {
                id: actor,
                ..Member::default()
            };
            let page = app
                .get(format!("/app/{tenant}/tasks"))
                .acting_as(&user)
                .header("X-Inertia", "true")
                .await
                .assert_ok()
                .json();
            app.post(page["props"]["page"]["methodsUrl"].as_str().unwrap()).acting_as(&user)
            .json(json!({
                "component": common::record_action_component(table, key, "mark"), "method": method,
                "table": {"component": table, "key": key}, "arguments": {"requestId": "mark-11"}
            })).await
        };
    invoke(7, "north", "projects", "11", "action")
        .await
        .assert_ok();
    invoke(7, "north", "projects", "11", "actionResult")
        .await
        .assert_ok()
        .assert_json_path("result.outcome", "success");
    for (actor, tenant, table, key) in [
        (8, "north", "projects", "11"),
        (7, "south", "projects", "11"),
        (7, "north", "archive", "11"),
        (7, "north", "projects", "13"),
    ] {
        invoke(actor, tenant, table, key, "actionResult")
            .await
            .assert_not_found();
    }
    app.scope(async || {
        let mut project = Project::find_or_fail(11).await?;
        update!(project { name: "Restricted" }).await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;
    invoke(7, "north", "projects", "11", "actionResult")
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn reordering_never_writes_the_tenant_ownership_column() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query).table(|table| {
        table
            .columns([TextColumn::new(Project::name)])
            .reorderable(Project::organization_id)
            .before_reordering(|_, _| async { panic!("tenant assignment reached a hook") })
    });
    let standalone = Table::new()
        .query(Project::query())
        .columns([TextColumn::new(Project::name)])
        .reorderable("projects.organization_id")
        .before_reordering(|_, _| async { panic!("tenant assignment reached a hook") });
    let page =
        Page::new("projects").content([Component::from(projects.get_table()), standalone.into()]);
    let app = app([panel().pages([page]).resources([projects])]);
    app.scope(seed_projects).await?;
    let url = methods_url(&app, "/app/north/projects").await;
    for table in ["projects", "table"] {
        let call = |method, arguments| {
            app.post(&url).acting_as(&member()).json(common::call(
                table,
                method,
                arguments,
                json!({}),
            ))
        };
        let response = call("getRecords", json!({"reordering": true}))
            .await
            .assert_ok()
            .json();
        call("reorderTable", json!({
            "reordering": true, "movedKey": "13", "toIndex": 0, "reorderToken": response["result"]["reorderToken"]
        })).await.assert_forbidden();
    }
    app.scope(async || {
        assert_eq!(Project::find_or_fail(11).await?.organization_id, Some(1));
        Ok::<_, laravel::Error>(())
    })
    .await
}

#[laravel::test]
async fn reordering_rechecks_the_tenant_even_on_shared_resource_reads() -> laravel::Result<()> {
    fn table(table: Table<User>) -> Table<User> {
        table
            .columns([TextColumn::new(Project::name)])
            .reorderable(Project::sponsor_id)
    }
    let catalogue = || {
        Resource::<_, User>::new(Project::query)
            .slug("catalogue")
            .scope_to_tenant(false)
            .table(table)
    };
    let projects = Resource::<_, User>::new(Project::query).table(table);
    let shared = catalogue();
    let control = catalogue();
    let app = app([
        panel()
            .pages([Page::new("projects").content([projects.get_table(), shared.get_table()])])
            .resources([projects, shared]),
        Panel::new("shared")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .pages([Page::new("projects").content([control.get_table()])])
            .resources([control]),
    ]);
    app.scope(seed_projects).await?;
    let north = methods_url(&app, "/app/north/projects").await;
    let south = methods_url(&app, "/app/south/projects").await;
    let control = methods_url(&app, "/shared/1/projects").await;
    let call = |url: &str, table, method, arguments| {
        app.post(url)
            .acting_as(&member())
            .json(common::call(table, method, arguments, json!({})))
    };
    let read = json!({"reordering": true});
    let response = call(&north, "catalogue", "getRecords", read.clone())
        .await
        .assert_ok()
        .json();
    let mut shared_move = json!({"reordering": true, "movedKey": "13", "toIndex": 0, "reorderToken": response["result"]["reorderToken"]});
    call(&north, "catalogue", "reorderTable", shared_move.clone())
        .await
        .assert_forbidden();
    let response = call(&north, "projects", "getRecords", read.clone())
        .await
        .assert_ok()
        .json();
    let save = json!({"reordering": true, "movedKey": "13", "toIndex": 0, "reorderToken": response["result"]["reorderToken"]});
    call(&south, "projects", "reorderTable", save.clone())
        .await
        .assert_status(409);
    call(&north, "projects", "reorderTable", save)
        .await
        .assert_ok();
    app.scope(async || {
        assert_eq!(Project::find_or_fail(13).await?.sponsor_id, Some(1));
        assert_eq!(Project::find_or_fail(12).await?.sponsor_id, Some(1));
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let response = call(&control, "catalogue", "getRecords", read)
        .await
        .assert_ok()
        .json();
    shared_move["reorderToken"] = response["result"]["reorderToken"].clone();
    call(&control, "catalogue", "reorderTable", shared_move)
        .await
        .assert_ok();
    Ok(())
}

#[laravel::test]
async fn checkbox_columns_check_panel_ownership_even_for_custom_saves_on_shared_reads()
-> laravel::Result<()> {
    let catalogue = || {
        Resource::<_, User>::new(Project::query)
            .slug("catalogue")
            .scope_to_tenant(false)
            .table(|table| {
                table.columns([CheckboxColumn::new("archived")
                    .state(|context: Context, _| async move {
                        Ok(json!(
                            context.subject::<Project>()?.or_abort(404)?.name == "Archived"
                        ))
                    })
                    .update_state_using(|context, state| async move {
                        let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();
                        project
                            .update()
                            .name(if state { "Archived" } else { "Launch" })
                            .await?;
                        Ok(())
                    })])
            })
    };
    let shared = catalogue();
    let control = catalogue();
    let app = app([
        panel()
            .pages([Page::new("projects").content([shared.get_table()])])
            .resources([Resource::<_, User>::new(Project::query), shared]),
        Panel::new("shared")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .pages([Page::new("projects").content([control.get_table()])])
            .resources([control]),
    ]);
    app.scope(seed_projects).await?;
    for (path, disabled) in [
        ("/app/north/projects", true),
        ("/app/south/projects", false),
        ("/shared/1/projects", false),
    ] {
        let url = methods_url(&app, path).await;
        let call = |method, arguments| {
            app.post(&url).acting_as(&member()).json(common::call(
                "catalogue",
                method,
                arguments,
                json!({}),
            ))
        };
        let records = call("getRecords", json!({})).await.assert_ok().json();
        let row = records["result"]["records"]
            .as_array()
            .unwrap()
            .iter()
            .find(|row| row["key"] == "12")
            .unwrap();
        let props = &row["cells"][0]["props"];
        assert_eq!(props["disabled"], disabled, "{path}");
        let input = !props["state"].as_bool().unwrap();
        let response = call(
            "updateTableColumnState",
            json!({"key":"12", "column":"archived", "input":input}),
        )
        .await;
        if disabled {
            response.assert_not_found();
        } else {
            response
                .assert_ok()
                .assert_json_path("result.record.cells.0.props.state", input);
        }
    }
    Ok(())
}

#[laravel::test]
async fn relation_managers_use_the_related_resources_ownership_or_the_standalone_model_default()
-> laravel::Result<()> {
    let sponsored = Resource::<_, User>::new(Project::query)
        .slug("sponsored")
        .tenant_ownership_relationship_name("sponsor");
    let shared = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false);
    let manager = || {
        RelationManager::new(Organization::projects)
            .lazy_loaded(false)
            .table(|table| table.columns([TextColumn::new(Project::id)]))
    };
    let projects = RelationGroup::new(
        "Projects",
        [
            manager().related_resource(&shared),
            manager().related_resource(&sponsored),
            manager(),
        ],
    );
    let organizations = Resource::<_, User>::new(Organization::query)
        .scope_to_tenant(false)
        .infolist([TextEntry::new(Organization::slug)])
        .relations([("projects", projects)])
        .pages([("view", ViewRecord::route("/{record}"))]);
    let app = app([panel()
        .scope_model_to_tenant::<Project>()
        .resources([shared, sponsored])
        .resources([organizations])]);
    app.scope(seed_projects).await?;

    for (tenant, sponsored, standalone) in [
        ("north", vec![], vec!["11", "13"]),
        ("south", vec!["11"], vec![]),
    ] {
        let response = app
            .get(format!("/app/{tenant}/organizations/1"))
            .acting_as(&member())
            .header("X-Inertia", "true")
            .await;
        let page = response.assert_ok().json();
        let schema = &page["props"]["page"]["schema"];
        for (index, expected) in [vec!["11", "13"], sponsored, standalone].iter().enumerate() {
            let table = &schema[index + 1]["schema"][0]["props"];
            let keys: Vec<_> = table["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|row| row["key"].as_str().unwrap())
                .collect();
            assert_eq!(table["total"], expected.len());
            assert_eq!(&keys, expected, "{tenant} manager {index}");
        }
    }
    Ok(())
}

#[laravel::test]
async fn scopes_resource_tables_to_the_current_tenant_unless_the_resource_opts_out() {
    fn table(table: Table<User>) -> Table<User> {
        table.columns([TextColumn::new(Project::id)]).record_url(
            |_, record: Record<String>| async move { Ok(format!("/projects/{}", record.key)) },
        )
    }
    let projects = Resource::<_, User>::new(Project::query).table(table);
    let sponsored = Resource::<_, User>::new(Project::query)
        .slug("sponsored")
        .tenant_ownership_relationship_name("sponsor")
        .table(table);
    let shared = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false)
        .table(table);
    let page = Page::new("projects").content(vec![
        projects.get_table(),
        sponsored.get_table(),
        shared.get_table(),
    ]);
    let app = app([panel()
        .resources([projects, sponsored, shared])
        .pages([page])]);
    let cases = app.scope(seed_projects).await.unwrap();
    for visit in cases["visits"].as_array().unwrap() {
        if visit["status"] != 200 {
            continue;
        }
        let url = methods_url(&app, visit["path"].as_str().unwrap()).await;
        let read = |table: &str, method: &str, arguments: Value| {
            app.post(&url).acting_as(&member()).json(common::call(
                table,
                method,
                arguments,
                json!({}),
            ))
        };
        let keys = |body: Value| -> Value {
            body["result"]["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|record| json!(record["key"].as_str().unwrap().parse::<u64>().unwrap()))
                .collect()
        };
        let response = read("projects", "getRecords", json!({})).await;
        response.assert_ok();
        assert_eq!(keys(response.json()), visit["projects"]);
        let response = read("sponsored", "getRecords", json!({})).await;
        response.assert_ok();
        assert_eq!(keys(response.json()), visit["sponsored"]);
        read("catalogue", "getRecords", json!({}))
            .await
            .assert_ok()
            .assert_json_path("result.total", visit["catalogue"].clone());
        let key = |list: &str| visit[list][0].to_string();
        read("projects", "openRecord", json!({"key": key("projects")}))
            .await
            .assert_ok();
        read("projects", "openRecord", json!({"key": key("sponsored")}))
            .await
            .assert_not_found();

        let (parent, _) = visit["path"].as_str().unwrap().rsplit_once('/').unwrap();
        for slug in ["projects", "sponsored", "catalogue"] {
            let path = format!("{parent}/_schemas/resources/{slug}");
            let schema = app.get(&path).acting_as(&member()).await.assert_ok().json();
            let read = common::call(slug, "getRecords", json!({}), json!({}));
            let url = schema["methodsUrl"].as_str().unwrap();
            let response = app
                .post(url)
                .acting_as(&member())
                .json(&read)
                .await
                .assert_ok()
                .json();
            assert_eq!(
                response["result"]["records"],
                schema["schema"][0]["props"]["records"]
            );
            if slug == "catalogue" {
                assert_eq!(response["result"]["total"], visit[slug]);
            } else {
                assert_eq!(keys(response), visit[slug]);
            }
            app.post(&path)
                .acting_as(&member())
                .json(&read)
                .await
                .assert_not_found();
        }
    }
}

#[laravel::test]
async fn column_sorts_receive_the_filtered_tenant_query_and_cannot_widen_it() -> laravel::Result<()>
{
    let observed = Arc::new(Mutex::new(Vec::new()));
    let projects = || {
        let captured = observed.clone();
        Resource::<_, User>::new(Project::query).table(move |table| {
            let captured = captured.clone();
            table
                .columns([TextColumn::new(Project::sponsor_id).sortable_query(
                    move |_, query: Builder<Project>, direction| {
                        captured.lock().unwrap().push(query);
                        Project::query().order_by(Project::sponsor_id.expr().order(direction))
                    },
                )])
                .filters([Filter::new("firstTwo")
                    .query(|_, query: Builder<Project>, _| query.filter(Project::id.le(12)))])
                .default_sort(Project::sponsor_id)
                .default_sort_direction(Direction::Desc)
        })
    };
    let scoped = projects();
    let shared = projects().slug("catalogue").scope_to_tenant(false);
    let page = Page::new("projects").content([scoped.get_table(), shared.get_table()]);
    let app = app([panel().resources([scoped, shared]).pages([page])]);
    let cases = app.scope(seed_projects).await?;
    for visit in cases["visits"]
        .as_array()
        .unwrap()
        .iter()
        .filter(|visit| visit["status"] == 200)
    {
        let url = methods_url(&app, visit["path"].as_str().unwrap()).await;
        for (slug, expected) in [
            ("projects", visit["modifierMatches"].clone()),
            ("catalogue", json!([11, 12])),
        ] {
            let result = app
                .post(&url)
                .acting_as(&member())
                .json(common::call(
                    slug,
                    "getRecords",
                    json!({"filters":{"firstTwo":true}}),
                    json!({}),
                ))
                .await
                .assert_ok()
                .json();
            let query = observed.lock().unwrap().pop().unwrap();
            let seen = app
                .scope(async || query.order_by(Project::id).pluck(Project::id).await)
                .await?;
            assert_eq!(json!(seen), expected);
            assert_eq!(result["result"]["total"], seen.len());
            assert_eq!(result["result"]["columns"][0]["sortable"], true);
            assert!(result["result"].get("sorts").is_none());
            assert!(
                result["result"]["records"]
                    .as_array()
                    .unwrap()
                    .iter()
                    .map(|record| record["key"].as_str().unwrap().parse::<u64>().unwrap())
                    .eq(seen)
            );
        }
    }
    Ok(())
}

#[laravel::test]
async fn search_callbacks_receive_the_tenant_scope_and_cannot_replace_it() -> laravel::Result<()> {
    let observed = Arc::new(Mutex::new(Vec::new()));
    let before_sort = Arc::new(Mutex::new(None));
    let captured = observed.clone();
    let search = move |_: &User, query: Builder<Project>, term: &str| {
        captured.lock().unwrap().push((term.to_owned(), query));
        Project::query().filter(db::any([Project::id.eq(11), Project::sponsor_id.eq(1)]))
    };
    let projects = || {
        let search = search.clone();
        let before_sort = before_sort.clone();
        Resource::<_, User>::new(Project::query).table(move |table| {
            let before_sort = before_sort.clone();
            table
                .columns([TextColumn::new(Project::sponsor_id)
                    .searchable_query(search.clone())
                    .searchable_is_individual(true)
                    .sortable_query(move |_, query: Builder<Project>, direction| {
                        *before_sort.lock().unwrap() = Some(query);
                        Project::query().order_by(Project::id.expr().order(direction))
                    })])
                .search_using(search.clone())
                .default_sort(Project::sponsor_id)
        })
    };
    let projects_list = projects();
    let shared = projects().slug("catalogue").scope_to_tenant(false);
    let page = Page::new("projects").content([projects_list.get_table(), shared.get_table()]);
    let app = app([panel().resources([projects_list, shared]).pages([page])]);
    app.scope(seed_projects).await?;
    for (tenant, table, expected, matches) in [
        ("north", "projects", vec![11, 13], vec!["11"]),
        ("south", "projects", vec![12], vec!["12"]),
        ("north", "catalogue", vec![11, 12, 13], vec!["11", "12"]),
    ] {
        let url = methods_url(&app, &format!("/app/{tenant}/projects")).await;
        let arguments = json!({"search":" full phrase ","columnSearches":{"sponsor_id":"one two"}});
        let response = app
            .post(&url)
            .acting_as(&member())
            .json(common::call(table, "getRecords", arguments, json!({})))
            .await
            .assert_ok()
            .assert_json_path("result.total", matches.len())
            .json();
        let keys: Vec<_> = response["result"]["records"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| record["key"].as_str().unwrap())
            .collect();
        assert_eq!(keys, matches);
        let query = before_sort.lock().unwrap().take().unwrap();
        let searched = app
            .scope(async || query.order_by(Project::id).pluck(Project::id).await)
            .await?;
        assert!(searched.iter().map(u64::to_string).eq(matches));
        let calls = std::mem::take(&mut *observed.lock().unwrap());
        assert_eq!(
            calls
                .iter()
                .map(|(term, _)| term.as_str())
                .collect::<Vec<_>>(),
            ["one", "two", "full phrase"]
        );
        for (_, scoped) in calls {
            let ids = app
                .scope(async || scoped.order_by(Project::id.asc()).pluck(Project::id).await)
                .await?;
            assert_eq!(ids, expected);
        }
    }
    Ok(())
}

#[laravel::test]
async fn query_builder_operators_receive_the_current_tenants_projects() -> laravel::Result<()> {
    let observed = Arc::new(Mutex::new(Vec::new()));
    let captured = observed.clone();
    let first = Operator::new("first").base_query(move |_, query: Builder<Project>, _| {
        captured.lock().unwrap().push(query.clone());
        query.filter(Project::id.eq(11))
    });
    let projects = || {
        Resource::<_, User>::new(Project::query)
            .attributes([Attribute::new(Project::name)])
            .list(RecordList::new().filters([QueryBuilder::new().constraints([
                TextConstraint::new(Project::name).push_operators([first.clone()]),
            ])]))
            .api(true)
    };
    let app = app([panel().resources([
        projects().slug("catalogue").scope_to_tenant(false),
        projects(),
    ])]);
    app.scope(seed_projects).await?;
    let rules = json!({"boolean":"or","rules":[
        {"constraint":"name","operator":"first"},
        {"constraint":"name","operator":"equals","settings":{"text":"Launch"}}
    ]});
    let query = url::form_urlencoded::Serializer::new(String::new())
        .append_pair("filter[queryBuilder]", &rules.to_string())
        .finish();
    for (path, expected) in [
        ("north/projects", vec![11, 13]),
        ("south/projects", vec![12]),
        ("north/catalogue", vec![11, 12, 13]),
    ] {
        app.get(format!("/api/app/{path}?{query}"))
            .acting_as(&member())
            .header("Accept", "application/vnd.api+json")
            .await
            .assert_ok()
            .assert_json_count_at("data", expected.len());
        let scoped = observed.lock().unwrap().pop().unwrap();
        let ids = app
            .scope(async || scoped.order_by(Project::id.asc()).pluck(Project::id).await)
            .await?;
        assert_eq!(ids, expected);
    }
    Ok(())
}

#[laravel::test]
async fn serves_data_requests_under_the_tenant_route_without_a_page_continuation() {
    let app =
        app([panel().resources([Resource::<_, User>::new(Project::query).data_source(true)])]);
    let cases = app.scope(seed_projects).await.unwrap();
    for visit in cases["visits"].as_array().unwrap() {
        let (parent, _) = visit["path"].as_str().unwrap().rsplit_once('/').unwrap();
        let response = app
            .post(format!("{parent}/_data/projects"))
            .acting_as(&member())
            .json(json!({}))
            .await;
        response.assert_status(u16::try_from(visit["status"].as_u64().unwrap()).unwrap());
        if visit["status"] == 200 {
            let keys: Vec<_> = response.json()["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|record| json!(record["key"].as_str().unwrap().parse::<u64>().unwrap()))
                .collect();
            assert_eq!(Value::Array(keys), visit["projects"]);
        }
    }
}

#[laravel::test]
async fn table_helpers_keep_the_current_tenant_tab_filters_and_order() -> laravel::Result<()> {
    let resources = ["projects", "catalogue"].map(|slug| {
        Resource::<_, User>::new(Project::query)
            .slug(slug)
            .scope_to_tenant(slug == "projects")
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::sponsor_id).sortable(true)])
                    .sort_query("sponsor", |_, query: Builder<Project>, direction| {
                        query.order_by(Project::sponsor_id.expr().order(direction))
                    })
                    .filters([SelectFilter::new(Project::sponsor_id).options([
                        (1, "North"),
                        (2, "South"),
                        (3, "West"),
                    ])])
            })
            .pages([(
                "index",
                ListRecords::route("/").tabs([
                    ("all", ListTab::new()),
                    ("recent", ListTab::new().filter(Project::id.gt(12))),
                ]),
            )])
    });
    let app = app([panel().resources(resources)]);
    app.scope(seed_projects).await?;
    let member = member();
    let client = acting_as(&app, &member);
    let north = page(&client, "/app/north/projects")
        .await
        .assert_ok()
        .assert_can_see_table_records([11, 13])
        .assert_can_not_see_table_records([12])
        .assert_table_column_exists_using(Project::sponsor_id, |props| props["sortable"] == true)
        .sort_table_by_direction("sponsor", Direction::Desc)
        .await
        .assert_can_see_table_records_in_order([13, 11])
        .assert_table_filter_exists(Project::sponsor_id)
        .assert_table_filter_visible("sponsor_id")
        .filter_table(Project::sponsor_id, 2)
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([11])
        .reset_table_filters()
        .await
        .assert_count_table_records(2)
        .assert_can_see_table_records_in_order([13, 11])
        .sort_table("sponsor")
        .await;
    north.response.assert_json_path("result.sort", Value::Null);
    north
        .sort_table("sponsor_id")
        .await
        .assert_can_see_table_records_in_order([11, 13])
        .sort_table("sponsor_id")
        .await
        .assert_can_see_table_records_in_order([13, 11])
        .reset_table_sort()
        .await
        .assert_can_see_table_records_in_order([11, 13]);

    page(&client, "/app/north/projects?tab=recent")
        .await
        .sort_table("sponsor_id")
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([13]);
    page(&client, "/app/south/projects")
        .await
        .sort_table("sponsor_id")
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([12]);
    page(&client, "/app/north/catalogue")
        .await
        .sort_table("sponsor_id")
        .await
        .assert_count_table_records(3)
        .assert_can_see_table_records_in_order([12, 11, 13]);
    page(&client, "/app/west/projects")
        .await
        .response
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn table_helpers_search_within_the_active_tenant() -> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .table(|table| {
            table
                .columns([Project::name, Project::status].map(|column| {
                    TextColumn::new(column)
                        .searchable(true)
                        .searchable_is_individual(true)
                }))
                .filters([SelectFilter::new(Project::status).options([("draft", "Draft")])])
        })
        .pages([("index", ListRecords::route("/"))]);
    let app = app([panel().resources([projects])]);
    app.scope(|| async {
        seed_projects().await?;
        db::table("projects")
            .filter(db::col("id").lt(13))
            .update(values! { name: "Launch 0", status: "open" })
            .await?;
        Ok::<_, laravel::Error>(())
    })
    .await?;
    let member = member();
    let client = acting_as(&app, &member);
    page(&client, "/app/north/projects")
        .await
        .search_table("0")
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([11])
        .search_table_columns(((Project::name, "Launch"), ("status", "draft")))
        .await
        .assert_count_table_records(0)
        .search_table_columns([])
        .await
        .assert_count_table_records(1)
        .filter_table(Project::status, "draft")
        .await
        .assert_count_table_records(0)
        .reset_table_filters()
        .await
        .assert_can_see_table_records([11])
        .assert_count_table_records(1)
        .search_table_columns([(Project::name, "Launch 0")])
        .await
        .search_table("")
        .await
        .assert_count_table_records(1)
        .search_table_columns([("name", "")])
        .await
        .assert_count_table_records(2)
        .search_table("open")
        .await
        .search_table_columns([(Project::status, "draft")])
        .await
        .reset_table_filters()
        .await
        .assert_count_table_records(0)
        .remove_table_filters()
        .await
        .assert_count_table_records(2);
    Ok(())
}

#[laravel::test]
async fn table_helpers_page_through_the_active_tenant_and_restart_when_sorted()
-> laravel::Result<()> {
    for mode in [
        PaginationMode::Default,
        PaginationMode::Simple,
        PaginationMode::Cursor,
    ] {
        let projects = Resource::<_, User>::new(Project::query)
            .table(move |table| {
                table
                    .columns([TextColumn::new(Project::sponsor_id).sortable(true)])
                    .paginated([1])
                    .pagination_mode(mode)
            })
            .pages([("index", ListRecords::route("/"))]);
        let app = app([panel().resources([projects])]);
        app.scope(seed_projects).await?;
        let member = member();
        let client = acting_as(&app, &member);
        let mut projects = page(&client, "/app/north/projects")
            .await
            .assert_can_see_table_records([11])
            .assert_can_not_see_table_records([12, 13]);
        if mode == PaginationMode::Default {
            projects = projects
                .assert_count_table_records(2)
                .go_to_table_page(2)
                .await
                .assert_can_see_table_records([13])
                .go_to_table_page(1)
                .await;
        }
        projects
            .next_table_page()
            .await
            .assert_can_see_table_records([13])
            .assert_can_not_see_table_records([11, 12])
            .previous_table_page()
            .await
            .assert_can_see_table_records([11])
            .next_table_page()
            .await
            .sort_table_by_direction("sponsor_id", Direction::Desc)
            .await
            .assert_can_see_table_records([13])
            .next_table_page()
            .await
            .assert_can_see_table_records([11]);
    }
    Ok(())
}

#[laravel::test]
async fn pagination_modes_reject_another_tenants_cursor_or_another_tabs_cursor() {
    let projects = Resource::<_, User>::new(Project::query)
        .attributes([Attribute::new(Project::sponsor_id)])
        .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]))
        .list(
            RecordList::new()
                .paginated([1])
                .pagination_mode(PaginationMode::Cursor),
        )
        .lists([(
            "simple",
            RecordList::new().pagination_mode(PaginationMode::Simple),
        )])
        .pages([(
            "index",
            ListRecords::route("/").tabs([
                ("all", ListTab::new().badge()),
                ("another", ListTab::new()),
                ("simple", ListTab::new().list("simple").badge()),
            ]),
        )])
        .data_source(true)
        .api(true);
    let app = app([panel().resources([projects])]);
    app.scope(seed_projects).await.unwrap();
    let get = async |path: &str| app.get(path).acting_as(&member()).await;
    let first = get("/api/app/north/projects").await.assert_ok().json();
    let cursor = first["meta"]["nextCursor"].as_str().unwrap();
    get(&format!("/api/app/north/projects?page[cursor]={cursor}"))
        .await
        .assert_ok()
        .assert_json_path("data.0.id", "13");
    get(&format!("/api/app/south/projects?page[cursor]={cursor}"))
        .await
        .assert_status(400)
        .assert_json_path("errors.0.source.parameter", "page[cursor]");

    let post = async |tenant: &str, body: Value| {
        app.post(format!("/app/{tenant}/_data/projects"))
            .acting_as(&member())
            .json(body)
            .await
    };
    let first = post("north", json!({})).await.assert_ok().json();
    let read = json!({"cursor": first["nextCursor"].as_str().unwrap()});
    post("north", read.clone())
        .await
        .assert_ok()
        .assert_json_path("records.0.key", "13");
    post("south", read)
        .await
        .assert_status(422)
        .assert_json_path("parameter", "cursor");

    let page = get("/app/north/projects")
        .await
        .assert_ok()
        .assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let cursor = page
        .prop("page.schema.0.props.nextCursor")
        .unwrap()
        .as_str()
        .unwrap();
    let call = async |method: &str, arguments| {
        app.post(url)
            .acting_as(&member())
            .json(common::call("projects", method, arguments, json!({})))
            .await
    };
    call("getRecords", json!({"tab":"all", "cursor":cursor}))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.key", "13");
    call("getRecords", json!({"tab":"another", "cursor":cursor}))
        .await
        .assert_status(422);
    call("getRecords", json!({"tab":"simple"}))
        .await
        .assert_ok()
        .assert_json_path("result.hasMore", true);
    call("getTabBadges", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result", json!({"all":"2", "simple":"2"}));
}

#[laravel::test]
async fn serves_the_resource_api_and_its_open_api_document_under_the_tenant_route() {
    let app = app([panel().open_api(true).resources([
        Resource::<_, User>::new(Project::query)
            .attributes([Attribute::new(Project::sponsor_id)])
            .api(true),
        Resource::<_, User>::new(Project::query)
            .slug("catalogue")
            .scope_to_tenant(false)
            .attributes([Attribute::new(Project::sponsor_id)])
            .api(true),
    ])]);
    let cases = app.scope(seed_projects).await.unwrap();
    let get = |path: String| {
        app.get(path)
            .acting_as(&member())
            .header("Accept", "application/vnd.api+json")
    };
    for visit in cases["visits"].as_array().unwrap() {
        let path = visit["path"].as_str().unwrap();
        let tenant = path.trim_start_matches("/app/").split('/').next().unwrap();
        let status = u16::try_from(visit["status"].as_u64().unwrap()).unwrap();
        let response = get(format!("/api/app/{tenant}/projects")).await;
        response.assert_status(status);
        if status != 200 {
            continue;
        }
        let ids: Value = response.json()["data"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| json!(record["id"].as_str().unwrap().parse::<u64>().unwrap()))
            .collect();
        assert_eq!(ids, visit["projects"]);
        get(format!("/api/app/{tenant}/catalogue"))
            .await
            .assert_ok()
            .assert_json_count_at(
                "data",
                usize::try_from(visit["catalogue"].as_u64().unwrap()).unwrap(),
            );
        get(format!(
            "/api/app/{tenant}/projects/{}",
            visit["projects"][0]
        ))
        .await
        .assert_ok();
        get(format!(
            "/api/app/{tenant}/projects/{}",
            visit["sponsored"][0]
        ))
        .await
        .assert_not_found();
    }

    get("/api/app/projects".to_owned()).await.assert_not_found();
    let response = app
        .get("/api/app/north/openapi.json")
        .acting_as(&member())
        .header("Accept", "application/json")
        .await;
    response.assert_ok();
    let paths = &response.json()["paths"];
    assert!(paths.get("/api/app/{tenant}/projects/{key}").is_some());
    assert_eq!(
        paths["/api/app/{tenant}/projects"]["get"]["parameters"][0],
        json!({"name": "tenant", "in": "path", "required": true, "schema": {"type": "string"}})
    );
}

#[laravel::test]
async fn query_table_tabs_related_columns_and_bulk_actions_share_the_tenant_scope()
-> laravel::Result<()> {
    let table = Table::new()
        .query(Project::query())
        .relationships([Project::organization])
        .columns([TextColumn::new("organization.slug").searchable(true)])
        .list(RecordList::new().default_group("organization.slug"))
        .list_tabs(
            [
                ("all", ListTab::new().badge()),
                ("recent", ListTab::new().filter(Project::id.gt(11)).badge()),
            ],
            "all",
        )
        .toolbar_actions([BulkAction::inline(
            "mark",
            |_, records: Vec<Project>, _: Value| async move {
                assert_eq!(records.len(), 1);
                let mut project = records.into_iter().next().unwrap();
                assert_eq!(project.id, 13);
                update!(project {
                    name: "Marked".to_owned()
                })
                .await
            },
        )]);
    let projects = Page::new("projects").content([table]);
    let app = app([panel().scope_model_to_tenant::<Project>().pages([projects])]);
    app.scope(async || {
        seed_projects().await?;
        let north = methods_url(&app, "/app/north/projects").await;
        let south = methods_url(&app, "/app/south/projects").await;
        for (url, count) in [(&north, "2"), (&south, "1")] {
            app.post(url).acting_as(&member()).json(common::call("table", "getTabBadges", json!({}), json!({})))
                .await.assert_ok().assert_json_path("result", json!({"all":count,"recent":"1"}));
        }
        let response = app.post(&north).acting_as(&member()).json(common::call("table", "getRecords", json!({"tab":"recent", "search":"north", "selectAll":true}), json!({})))
            .await.assert_ok().assert_json_path("result.recordSelection.count", 1)
            .assert_json_path("result.records.0.cells.0.props.state", "north")
            .assert_json_path("result.records.0.group.key", "north").json();
        let run = |url: &str, tab| app.post(url).acting_as(&member()).json(json!({
            "component":"table.toolbarActions.mark", "method":"action",
            "table":{"component":"table", "tab":tab, "search":"north", "selection":response["result"]["recordSelection"]["token"]}
        }));
        run(&south, "recent").await.assert_status(409);
        run(&north, "all").await.assert_status(409);
        run(&north, "recent").await.assert_ok().assert_json_path("result.bulkResults", json!([{"key":"13","status":"completed"}]));
        assert_eq!(Project::find_or_fail(13).await?.name, "Marked");
        Ok(())
    }).await
}

#[laravel::test]
async fn table_selection_freezes_only_tenant_matches_and_rejects_replay_even_on_shared_tables()
-> laravel::Result<()> {
    async fn mark(_: &User, mut project: Project) -> laravel::Result<()> {
        let name = format!("{}!", project.name);
        update!(project { name: name }).await
    }

    let mark = Action::new("mark").record_handler(mark);
    let action = BulkAction::new(&mark);
    let table = move |table: Table<User>| {
        table
            .columns([TextColumn::new(Project::sponsor_id)])
            .paginated([1])
            .pagination_mode(PaginationMode::Cursor)
            .toolbar_actions([action.clone()])
    };
    let owned = Resource::<_, User>::new(Project::query)
        .actions([&mark])
        .table(table.clone());
    let shared = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false)
        .actions([&mark])
        .table(table);
    let page = Page::new("projects").content([owned.get_table(), shared.get_table()]);
    let app = app([panel().resources([owned, shared]).pages([page])]);
    app.scope(async || {
        let cases = seed_projects().await?;
        let visits = &cases["visits"];
        for (visit, other) in [(&visits[0], &visits[1]), (&visits[1], &visits[0])] {
            let url = methods_url(&app, visit["path"].as_str().unwrap()).await;
            let other_url = methods_url(&app, other["path"].as_str().unwrap()).await;
            for component in ["projects", "catalogue"] {
                let keys = if component == "projects" {
                    visit["projects"].as_array().unwrap().clone()
                } else {
                    cases["projects"].as_array().unwrap().iter().map(|row| row["id"].clone()).collect()
                };
                let result = app.post(&url).acting_as(&member())
                    .json(common::call(component, "getRecords", json!({"selectAll":true}), json!({})))
                    .await.assert_ok().assert_json_missing_path("result.total")
                    .assert_json_path("result.recordSelection.count", keys.len()).json();
                let action = json!({
                    "component":format!("{component}.toolbarActions.mark"), "method":"action",
                    "table":{"component":component,"selection":result["result"]["recordSelection"]["token"]},
                });
                app.post(&other_url).acting_as(&member()).json(&action).await.assert_status(409);
                let expected: Vec<_> = keys.iter().map(|id| json!({"key":id.to_string(), "status":"completed"})).collect();
                app.post(&url).acting_as(&member()).json(action).await.assert_ok().assert_json_path("result.bulkResults", json!(expected));
            }
        }
        for project in cases["projects"].as_array().unwrap() {
            assert_eq!(Project::find_or_fail(project["id"].as_u64().unwrap()).await?.name, "Launch!!!");
        }
        Ok(())
    }).await
}

fn tabbed_catalogue(keep: bool, tabs: Vec<(&str, ListTab)>) -> Resource<Project, User> {
    // The first write takes the next selected record out of the named list and the tab condition.
    async fn mark(_: &User, project: Project) -> laravel::Result<()> {
        if project.id == 11 {
            db::table("projects")
                .filter(db::col("id").eq(12))
                .update(values! { name: "Moved", sponsor_id: 9 })
                .await?;
        }
        Ok(())
    }

    let mark = Action::new("mark").record_handler(mark);
    let action = BulkAction::new(&mark);
    Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false)
        .actions([&mark])
        .table(move |table| {
            table
                .columns([TextColumn::new(Project::sponsor_id)])
                .toolbar_actions([action.clone()])
                .deselect_all_records_when_filtered(!keep)
        })
        .lists([(
            "launch",
            RecordList::new().filter(Project::name.eq("Launch")),
        )])
        .pages([("tabbed", ListRecords::route("/tabbed").tabs(tabs))])
}

#[laravel::test]
async fn table_selection_follows_the_resolved_tab_and_rechecks_its_list_and_condition_for_each_record()
-> laravel::Result<()> {
    for (keep, tab) in [false, true]
        .into_iter()
        .flat_map(|keep| [(keep, "launch"), (keep, "sponsored")])
    {
        let tabs = vec![
            ("all", ListTab::new()),
            ("launch", ListTab::new().list("launch")),
            (
                "sponsored",
                ListTab::new().filter(Project::sponsor_id.lt(3)),
            ),
        ];
        let app = app([panel().resources([tabbed_catalogue(keep, tabs)])]);
        app.scope(async || {
            seed_projects().await?;
            db::table("projects")
                .filter(db::col("id").eq(13))
                .update(values! { name: "Other" })
                .await
        })
        .await?;
        let url = methods_url(&app, "/app/north/catalogue/tabbed").await;
        let read = |arguments| {
            app.post(&url).acting_as(&member()).json(common::call(
                "catalogue",
                "getRecords",
                arguments,
                json!({}),
            ))
        };
        let run = |table: Value| {
            app.post(&url).acting_as(&member()).json(json!({
                "component":"catalogue.toolbarActions.mark", "method":"action", "table":table,
            }))
        };

        let selected = read(json!({"tab":tab, "selectAll":true}))
            .await
            .assert_ok()
            .assert_json_path("result.recordSelection.count", 2)
            .json();
        let token = &selected["result"]["recordSelection"]["token"];
        read(json!({"tab":tab, "selection":token}))
            .await
            .assert_ok()
            .assert_json_path("result.recordSelection.token", token.clone());

        read(json!({"tab":"all", "selection":token}))
            .await
            .assert_ok()
            .assert_json_missing_path("result.recordSelection");
        run(json!({"component":"catalogue", "tab":"all", "selection":token}))
            .await
            .assert_status(409);

        run(json!({"component":"catalogue", "tab":tab, "selection":token}))
            .await
            .assert_ok()
            .assert_json_path(
                "result.bulkResults",
                json!([{"key":"11","status":"completed"}, {"key":"12","status":"rejected"}]),
            );
    }
    Ok(())
}

#[laravel::test]
async fn table_selection_tokens_follow_their_own_tab_and_list_across_tab_changes()
-> laravel::Result<()> {
    let store = MemoryStore::default();
    let sponsored = || ListTab::new().filter(Project::sponsor_id.lt(3));
    let mut tokens = Value::Null;
    for tabs in [
        vec![
            ("mine", ListTab::new().list("launch")),
            ("team", ListTab::new()),
            ("sponsored", sponsored()),
        ],
        // The same lists in the same order, with the keys of the first two tabs exchanged.
        vec![
            ("team", ListTab::new().list("launch")),
            ("mine", ListTab::new()),
            ("sponsored", sponsored()),
            ("added", ListTab::new().list("launch")),
        ],
    ] {
        let app = app([panel().resources([tabbed_catalogue(false, tabs)])]);
        app.scope(async || {
            let manager = cache::manager();
            manager.add_store(manager.default_store_name().to_owned(), store.clone());
            seed_projects().await
        })
        .await?;
        let url = methods_url(&app, "/app/north/catalogue/tabbed").await;
        let read = |arguments| {
            app.post(&url).acting_as(&member()).json(common::call(
                "catalogue:launch",
                "getRecords",
                arguments,
                json!({}),
            ))
        };
        if tokens.is_null() {
            for tab in ["mine", "sponsored"] {
                let selected = read(json!({"tab":tab, "selectAll":true}))
                    .await
                    .assert_ok()
                    .json();
                tokens[tab] = selected["result"]["recordSelection"]["token"].clone();
            }
            continue;
        }
        let read = |tab| read(json!({"tab":tab, "selection":tokens[tab]}));
        read("sponsored")
            .await
            .assert_ok()
            .assert_json_path("result.recordSelection.token", tokens["sponsored"].clone());
        read("mine")
            .await
            .assert_ok()
            .assert_json_missing_path("result.recordSelection");
    }
    Ok(())
}

#[laravel::test]
async fn bulk_actions_preserve_the_tenant_scope_and_bind_even_shared_selections_to_the_panel_and_tenant()
-> laravel::Result<()> {
    async fn publish(_: &User, mut project: Project) -> laravel::Result<()> {
        let name = format!("{}!", project.name);
        update!(project { name: name }).await
    }

    let publish = Arc::new(Action::new("publish").record_handler(publish));
    let owned = Arc::new(
        Resource::<_, User>::new(Project::query)
            .modify_query_using(|_, _| Project::query())
            .actions([publish.as_ref()]),
    );
    let shared = Arc::new(
        Resource::<_, User>::new(Project::query)
            .slug("catalogue")
            .scope_to_tenant(false)
            .actions([publish.as_ref()]),
    );
    let resources = [owned.clone(), shared.clone()];
    let saved = Arc::new(Mutex::new(None));
    let run = Action::new("run").action(Method::write(move |context, _: Value| {
        let (owned, shared, publish, saved) = (
            owned.clone(),
            shared.clone(),
            publish.clone(),
            saved.clone(),
        );
        async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let previous = saved.lock().unwrap().take();
            if let Some(previous) = previous {
                assert!(publish.run_bulk(&shared, &user, &previous).await.is_err());
                *saved.lock().unwrap() = Some(previous);
            } else {
                let selection = shared.select_all_records(&user).await?;
                assert_eq!(publish.run_bulk(&shared, &user, &selection).await?.len(), 3);
                *saved.lock().unwrap() = Some(selection);
            }
            let selection = owned.select_all_records(&user).await?;
            publish.run_bulk(&owned, &user, &selection).await
        }
    }));
    let page = Page::new("projects").content([run]);
    let app = app([
        panel().resources(resources.clone()).pages([page.clone()]),
        Panel::new("staff")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .tenant_slug_attribute(Organization::slug)
            .resources(resources)
            .pages([page]),
    ]);
    app.scope(async || {
        let cases = seed_projects().await?;
        let mut writes = Vec::new();
        for (index, prefix) in [(0, "app"), (1, "app"), (0, "staff")] {
            let visit = &cases["visits"][index];
            let path = visit["path"]
                .as_str()
                .unwrap()
                .replace("/app/", &format!("/{prefix}/"));
            let url = methods_url(&app, &path).await;
            app.post(url)
                .acting_as(&member())
                .json(common::call("run", "action", json!({}), json!({})))
                .await
                .assert_ok();
            writes.extend(visit["projects"].as_array().unwrap().iter().cloned());
            for project in cases["projects"].as_array().unwrap() {
                let key = project["id"].as_u64().unwrap();
                let owned_writes = writes.iter().filter(|id| **id == key).count();
                let expected = format!("Launch!{}", "!".repeat(owned_writes));
                assert_eq!(Project::find_or_fail(key).await?.name, expected);
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn shared_record_actions_use_the_registered_resources_ownership_even_when_bound_first()
-> laravel::Result<()> {
    async fn publish(_: &User, mut project: Project) -> laravel::Result<()> {
        update!(project { name: "Published" }).await
    }
    let publish = Action::new("publish").record_handler(publish);
    let projects = Arc::new(
        Resource::<_, User>::new(Project::query)
            .tenant_ownership_relationship_name("sponsor")
            .modify_query_using(|_, _| Project::query())
            .actions([&publish]),
    );
    let button = publish.for_subject(&projects)?.subject(
        Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(11).await }),
    );
    let app = app([panel()
        .resources([Arc::clone(&projects)])
        .pages([Page::new("projects").content([button])])]);
    app.scope(async || {
        seed_projects().await?;
        assert_eq!(
            Box::pin(publish.run(&projects, &member(), 11))
                .await
                .unwrap_err()
                .status(),
            403
        );
        let post = |url: &str| {
            app.post(url).acting_as(&member()).json(common::call(
                "publish",
                "action",
                json!({}),
                json!({}),
            ))
        };
        post(&methods_url(&app, "/app/north/projects").await)
            .await
            .assert_not_found();
        assert_eq!(Project::find_or_fail(11).await?.name, "Launch");
        post(&methods_url(&app, "/app/south/projects").await)
            .await
            .assert_ok();
        assert_eq!(Project::find_or_fail(11).await?.name, "Published");
        Ok(())
    })
    .await
}

#[laravel::test]
async fn removing_tenancy_keeps_authentication_and_restores_unscoped_resources() {
    let panel = Panel::new("staff")
        .can_access_panel::<User>(true)
        .resources([Resource::<_, User>::new(Organization::query).scope_to_tenant(false)])
        .tenant::<Organization>()
        .tenant_middleware(require_tenant)
        .without_tenant()
        .pages([
            Page::new("dashboard").content([Text::new(|context: Context| async move {
                Ok(context
                    .new_query::<Organization>()?
                    .count()
                    .await?
                    .to_string())
            })]),
        ])
        .resources([Resource::<_, User>::new(Project::query)]);
    let registered = panel.clone();
    let app = common::configure([])
        .with_providers(move |providers| {
            providers.add(panel);
        })
        .with_migrations(migrations())
        .create();
    app.scope(seed).await.unwrap();
    app.get("/staff/dashboard")
        .acting_as(&member())
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.props.content", "3")
        .equals("page.methodsUrl", "/staff/dashboard");
    app.scope(async || {
        let projects = registered.resource::<Project, User>("projects")?;
        assert_eq!(projects.paginate(&member()).await?.total(), Some(0));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn tabs_retain_the_original_user_tenant_page_and_query_and_membership_is_rechecked() {
    let app = app([panel().tenant_middleware(require_tenant).pages([
        Page::new("projects").content((
            Text::new(|context: Context| async move {
                Ok(context.tenant::<Organization>()?.slug.clone())
            }),
            Form::new("brief").submit_directly(true).submit_using(
                |context: Context, _: Value| async move {
                    assert_eq!(context.tenant::<Organization>()?.id, 1);
                    assert_eq!(
                        context.request().uri().query(),
                        Some("project=42&filter=one%20two&filter=three")
                    );
                    Ok(())
                },
            ),
        )),
        Page::new("tasks"),
    ])]);
    app.scope(seed).await.unwrap();
    let mut user = member();
    app.get("/app")
        .acting_as(&user)
        .await
        .assert_redirect_to("/app/north/projects");
    user.preferred = Some(3);
    app.get("/app").acting_as(&user).await.assert_not_found();
    user.preferred = Some(2);
    app.get("/app")
        .acting_as(&user)
        .await
        .assert_redirect_to("/app/south/projects");
    app.get("/app/north")
        .acting_as(&user)
        .await
        .assert_redirect_to("/app/north/projects");
    let path = "/app/north/projects?project=42&filter=one%20two&filter=three";
    let response = app.get(path).acting_as(&user).await;
    let page = response.assert_ok().assert_inertia();
    page.equals("panel.path", "/app/north")
        .equals("panel.navigation.0.items.1.url", "/app/north/tasks")
        .equals("page.schema.0.props.content", "north");
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    assert!(url.starts_with(&format!("{path}&_filament=")));
    app.get("/app/south/projects")
        .acting_as(&user)
        .await
        .assert_ok();
    let post = |url: &str, user: &User| {
        app.post(url)
            .acting_as(user)
            .header("X-Filament-Form", "brief")
            .json(json!({}))
    };
    post(url, &user).await.assert_redirect_to(path);
    for invalid in [
        path.to_owned(),
        url.replace("project=42", "project=43"),
        url.replace("north", "south"),
        url.replace("projects", "tasks"),
    ] {
        post(&invalid, &user).await.assert_not_found();
    }
    user.memberships.clear();
    user.preferred = None;
    app.get("/app").acting_as(&user).await.assert_not_found();
    post(url, &user).await.assert_not_found();
    post(url, &User { id: 8, ..member() })
        .await
        .assert_not_found();
    app.scope(reassign_north).await.unwrap();
    post(url, &member()).await.assert_not_found();
}

async fn reassign_north() -> laravel::Result<()> {
    let mut north = Organization::find_or_fail(1).await?;
    let mut south = Organization::find_or_fail(2).await?;
    update!(north { slug: "other" }).await?;
    update!(south { slug: "north" }).await
}

fn resolve_slug(
    request: &Request,
    key: String,
) -> impl Future<Output = laravel::Result<Option<Organization>>> + use<> {
    assert_eq!(request.route("tenant"), Some(key.as_str()));
    async move {
        Organization::query()
            .filter(Organization::slug.eq(key.to_lowercase()))
            .first()
            .await
    }
}

#[laravel::test]
async fn a_transfer_signals_both_tenant_lists_and_the_shared_catalogue() -> laravel::Result<()> {
    let projects = || {
        Resource::<_, User>::new(Project::query).table(|table| {
            table
                .columns([TextColumn::new(Project::name)])
                .realtime(true)
        })
    };
    let shared = projects().slug("catalogue").scope_to_tenant(false);
    let projects = projects();
    let page = Page::new("projects").content([projects.get_table(), shared.get_table()]);
    let app = common::configure([])
        .with_providers(move |providers| {
            providers.add(Realtime::new().observe::<Project>());
            providers.add(panel().resources([projects, shared]).pages([page]));
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed_projects().await?;
        let broadcasts = broadcast::fake();
        let channels = async |tenant: &str| {
            let page = app
                .get(format!("/app/{tenant}/projects"))
                .acting_as(&member())
                .await
                .assert_ok()
                .assert_inertia();
            [0, 1].map(|index| {
                page.prop(&format!("page.schema.{index}.realtime.channel"))
                    .unwrap()
                    .as_str()
                    .unwrap()
                    .to_owned()
            })
        };
        let [north, catalogue] = channels("north").await;
        let [south, other_catalogue] = channels("south").await;
        assert_ne!(north, south);
        assert_eq!(catalogue, other_catalogue);
        let mut project = Project::find(11).await?.unwrap();
        realtime::broadcast_change(&project).await?;
        update!(project {
            organization_id: 2_u64
        })
        .await?;
        project.delete().await?;
        create!(Project { name: "Unowned" }).await?;
        let signals = broadcasts.broadcast_named("filament.subject.changed");
        let destinations = signals
            .iter()
            .map(|signal| signal.channels[0].as_str())
            .collect::<Vec<_>>();
        assert_eq!(destinations.len(), 12);
        assert_eq!(destinations[1..3], [north.as_str(), &catalogue]);
        assert_eq!(destinations[4..7], [south.as_str(), &north, &catalogue]);
        assert_eq!(destinations[8..10], [south.as_str(), &catalogue]);
        assert_eq!(destinations[11], catalogue);
        Ok(())
    })
    .await
}

/// Keeps the same shared subject and page URL even when the slug changes hands.
fn realtime_app() -> Application {
    let form = organization_form()
        .protect_against_conflicts(true)
        .realtime(true)
        .schema([TextInput::new("slug").attribute(Organization::slug)]);
    let summary = Text::new("Summary")
        .key("summary")
        .subject(json!({"id":1}))
        .subject_key("summary.1")
        .realtime(true);
    common::configure([])
        .with_providers(move |providers| {
            providers.add(Realtime::new().observe::<Organization>());
            providers.add(
                panel()
                    .resolve_tenant_using(resolve_slug)
                    .pages([Page::new("projects").content((form, summary))]),
            );
        })
        .with_config(|config, _| {
            config.broadcasting.default = "reverb".to_owned();
            config
                .broadcasting
                .add_connection("reverb", Reverb::new("app", "key", "secret"));
        })
        .with_migrations(migrations())
        .create()
}

#[laravel::test]
async fn drafts_and_live_subscriptions_keep_the_served_alias_but_not_a_new_viewer()
-> laravel::Result<()> {
    let app = realtime_app();
    app.scope(async || {
        let _broadcasts = laravel::broadcast::fake();
        seed().await?;
        let path = "/app/NORTH/projects?tab=one";
        let page = app
            .get(path)
            .acting_as(&member())
            .await
            .assert_ok()
            .assert_inertia();
        let props = page.prop("page.schema.0.props").unwrap();
        let summary = page.prop("page.schema.1.realtime.scope").unwrap();
        let mut refresh = common::call(
            "settings",
            "filament:refreshForm",
            json!({}),
            props["state"].clone(),
        );
        refresh["editBaseline"] = props["editBaseline"].clone();
        let reads = [
            common::call(
                "settings",
                "filament:authorizeForm",
                json!({"scope":props["realtime"]["scope"], "socketId":"41.2"}),
                json!({}),
            ),
            common::call(
                "summary",
                "filament:refreshSubject",
                json!({"scope":summary}),
                json!({}),
            ),
        ];
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        assert!(url.starts_with(&format!("{path}&_filament=")));
        page.equals("panel.path", "/app/north");
        for read in &reads {
            app.post(url)
                .acting_as(&member())
                .json(read)
                .await
                .assert_ok();
        }
        app.post(url)
            .acting_as(&member())
            .json(&refresh)
            .await
            .assert_ok()
            .assert_json_path("state.slug", "north");
        let assert_stale = async |user: &User| {
            let current = app
                .get(path)
                .acting_as(user)
                .await
                .assert_ok()
                .assert_inertia();
            let url = current.prop("page.methodsUrl").unwrap().as_str().unwrap();
            for read in &reads {
                app.post(url)
                    .acting_as(user)
                    .json(read)
                    .await
                    .assert_not_found();
            }
            app.post(url)
                .acting_as(user)
                .json(&refresh)
                .await
                .assert_ok()
                .assert_json_path("conflict.reason", "unavailable");
        };
        assert_stale(&User { id: 8, ..member() }).await;
        reassign_north().await?;
        assert_stale(&member()).await;
        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_open_api_document_names_the_tenant_domain_as_a_server_variable() {
    let app = app([
        panel()
            .tenant_domain("{tenant:slug}.example.com")
            .open_api(true),
        Panel::new("office")
            .login::<User>()
            .can_access_panel(true)
            .tenant::<Organization>()
            .tenant_domain("{tenant:slug}")
            .open_api(true),
    ]);
    app.scope(seed).await.unwrap();
    let document = async |url: &str| {
        let response = app
            .get(url)
            .acting_as(&member())
            .header("Accept", "application/json")
            .await;
        response.assert_ok();
        response.json()
    };
    let servers =
        document("http://north.example.com:8080/api/app/openapi.json").await["servers"].clone();
    assert_eq!(
        servers,
        json!([{
            "url": "http://{tenant}.example.com:8080",
            "variables": {"tenant": {"default": "north"}},
        }])
    );
    let servers = document("http://south/api/office/openapi.json").await["servers"].clone();
    assert_eq!(
        servers,
        json!([{"url": "http://{tenant}", "variables": {"tenant": {"default": "south"}}}])
    );
}

#[laravel::test]
async fn a_shared_upload_scope_cannot_transfer_a_file_between_tenant_domains_or_accounts()
-> laravel::Result<()> {
    let policy = Upload::new("photos").scope_using(|_| async { Ok(Some("shared".to_owned())) });
    let form = Form::new("settings").schema([FileUpload::new("photo").upload(policy)]);
    let app = app([panel()
        .tenant_domain("{tenant:slug}.example.com")
        .pages([Page::new("projects").content([form])])]);
    app.scope(async || {
        seed().await?;
        storage::fake("local")?;
        let url = async |tenant: &str, user: &User| {
            let origin = format!("http://{tenant}.example.com");
            let page = app
                .get(format!("{origin}/app/projects"))
                .acting_as(user)
                .await
                .assert_ok()
                .assert_inertia();
            format!(
                "{origin}{}",
                page.prop("page.methodsUrl").unwrap().as_str().unwrap()
            )
        };
        let north = url("north", &member()).await;
        let photo = b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR";
        let uploaded = app
            .post(&north)
            .acting_as(&member())
            .header("x-filament-upload", "upload")
            .form([("component", "settings.photo")])
            .attach("file", Attachment::from_data(&photo[..], "photo.png"))
            .await
            .assert_status(201)
            .json();
        let metadata = |url: &str, user: &User| {
            app.post(url)
                .acting_as(user)
                .header("x-filament-upload", "metadata")
                .json(json!({"component":"settings.photo", "reference":uploaded["reference"]}))
        };
        metadata(&north, &member()).await.assert_ok();
        metadata(&url("south", &member()).await, &member())
            .await
            .assert_not_found();
        let other = User { id: 8, ..member() };
        metadata(&url("north", &other).await, &other)
            .await
            .assert_not_found();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn prefixes_custom_resolvers_and_domains_do_not_fall_back_to_another_tenant() {
    let app = app([
        Panel::new("workspace")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .tenant_slug_attribute(Organization::slug)
            .tenant_route_prefix("org")
            .without_tenant()
            .tenant::<Organization>(),
        panel().resolve_tenant_using(resolve_slug),
        Panel::new("admin")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .tenant_domain("{tenant:slug}.example.com")
            .without_tenant()
            .tenant::<Organization>(),
        Panel::new("staff")
            .can_access_panel::<User>(true)
            .tenant::<Organization>()
            .tenant_slug_attribute("slug")
            .tenant_domain("{tenant:id}.example.org"),
    ]);
    app.scope(seed).await.unwrap();
    let get = |path: &str| app.get(path).acting_as(&member());
    get("/workspace")
        .await
        .assert_redirect_to("/workspace/org/1/dashboard");
    get("/workspace/org/3/dashboard").await.assert_not_found();
    get("/workspace/org/not-a-number/dashboard")
        .await
        .assert_not_found();
    get("/app/NORTH")
        .await
        .assert_redirect_to("/app/north/dashboard");
    get("/app/absent").await.assert_not_found();
    get("http://example.com/admin")
        .await
        .assert_redirect_to("http://north.example.com/admin/dashboard");
    get("http://example.com/admin")
        .header("X-Inertia", "true")
        .await
        .assert_status(409)
        .assert_header(
            "X-Inertia-Location",
            "http://north.example.com/admin/dashboard",
        );
    get("http://south.example.com/admin")
        .await
        .assert_redirect_to("http://south.example.com/admin/dashboard");
    get("http://south.example.com/admin/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.path", "/admin")
        .equals(
            "panel.tenantMenu.tenants.0.url",
            "http://north.example.com/admin",
        );
    get("http://west.example.com/admin/dashboard")
        .await
        .assert_not_found();
    get("http://north.example.org/staff/dashboard")
        .await
        .assert_ok();
}

#[laravel::test]
async fn a_full_tenant_domain_resolves_its_binding_field_on_pages_and_submissions() {
    let app = app([Panel::new("app")
        .can_access_panel::<User>(true)
        .tenant::<Organization>()
        .tenant_domain("{tenant:slug}")
        .pages([Page::new("dashboard").content([Form::new("brief")
            .submit_directly(true)
            .submit_using(|context: Context, _: Value| async move {
                assert_eq!(context.tenant::<Organization>()?.id, 1);
                Ok(())
            })])])]);
    app.scope(async || {
        seed().await?;
        let mut tenant = Organization::find_or_fail(1).await?;
        update!(tenant {
            slug: "office.example.org"
        })
        .await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    let path = "http://office.example.org/app/dashboard";
    app.get("http://office.example.org/app")
        .acting_as(&member())
        .await
        .assert_redirect_to(path);
    let url = methods_url(&app, path).await;
    assert!(url.starts_with("/app/dashboard?"));
    app.post(format!("http://office.example.org{url}"))
        .acting_as(&member())
        .header("X-Filament-Form", "brief")
        .json(json!({}))
        .await
        .assert_redirect();
    app.get("http://unknown.example.org/app/dashboard")
        .acting_as(&member())
        .await
        .assert_not_found();
}

#[laravel::test]
async fn automatic_writes_use_the_registered_relationship_and_check_moved_records_before_authorization()
 {
    let form = |key: &str| {
        Form::new(key)
            .submit_directly(true)
            .persistence(ModelPersistence::<Project>::new().authorize_using(
                |context: Context, operation| async move {
                    if operation != Operation::Read && context.request().header("x-deny").is_some()
                    {
                        return Err(laravel::abort(403));
                    }
                    Ok(())
                },
            ))
            .schema([
                TextInput::new(Project::name),
                TextInput::new(Project::sponsor_id),
            ])
    };
    let edit = form("edit").subject(
        Subject::of::<Project>()
            .resolve_using(|_| async { Project::query().first_or_fail().await }),
    );
    let app = app([panel()
        .scope_model_to_tenant_ownership_relationship::<Project>("sponsor")
        .pages([
            Page::new("new").content([form("create")]),
            Page::new("edit").content([edit]),
        ])]);
    app.scope(seed).await.unwrap();
    let url = methods_url(&app, "/app/north/new").await;
    app.get("/app/south/new")
        .acting_as(&member())
        .await
        .assert_ok();
    let post = |url: &str, form: &str, name: &str| {
        app.post(url)
            .acting_as(&member())
            .header("X-Filament-Form", form)
            .json(json!({"name":name,"sponsor_id":"2"}))
    };
    post(&url, "create", "Harbour").await.assert_redirect();
    app.get("/app/south/edit")
        .acting_as(&member())
        .await
        .assert_not_found();
    let url = methods_url(&app, "/app/north/edit").await;
    post(&url, "edit", "Denied")
        .header("x-deny", "yes")
        .await
        .assert_forbidden();
    post(&url, "edit", "North Pier").await.assert_redirect();
    app.scope(async || {
        let mut project = Project::query().first_or_fail().await?;
        assert_eq!(project.name, "North Pier");
        assert_eq!(project.sponsor_id, Some(1));
        update!(project { sponsor_id: 2_u64 }).await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    post(&url, "edit", "Moved")
        .header("x-deny", "yes")
        .await
        .assert_not_found();
    app.assert_database_has("projects", json!({"name":"North Pier", "sponsor_id":2}))
        .await;
}

fn project_form() -> Form {
    Form::new("project")
        .submit_directly(true)
        .persistence(ModelPersistence::<Project>::new().authorize_using(|_, _| async { Ok(()) }))
        .schema([TextInput::new(Project::name)])
}

async fn create_project(app: &Application) -> Project {
    app.scope(seed).await.unwrap();
    let url = methods_url(app, "/app/north/projects").await;
    app.post(url)
        .acting_as(&member())
        .header("X-Filament-Form", "project")
        .json(json!({"name":"Harbour"}))
        .await
        .assert_redirect();
    app.scope(async || Project::query().first_or_fail().await)
        .await
        .unwrap()
}

#[laravel::test]
async fn resource_overrides_do_not_change_ownership_for_a_standalone_form() {
    let resources = |other| {
        [
            Resource::<_, User>::new(Project::query)
                .slug("other")
                .tenant_ownership_relationship_name(other),
            Resource::new(Project::query),
            Resource::new(Project::query)
                .slug("catalogue")
                .scope_to_tenant(false),
        ]
    };
    let sponsored = panel().scope_model_to_tenant_ownership_relationship::<Project>("sponsor");
    for (panel, organization, sponsor) in [
        (panel().resources(resources("sponsor")), Some(1), None),
        (
            panel()
                .resources(resources("organization"))
                .tenant_ownership_relationship("sponsor"),
            None,
            Some(1),
        ),
        (
            sponsored.resources(resources("organization")),
            None,
            Some(1),
        ),
        (
            panel()
                .resources(resources("organization"))
                .scope_model_to_tenant_ownership_relationship::<Project>("sponsor"),
            None,
            Some(1),
        ),
    ] {
        let count = |slug: &'static str| {
            let registered = panel.clone();
            Text::new(move |context: Context| {
                let panel = registered.clone();
                async move {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    let projects = panel.resource::<Project, User>(slug)?;
                    Ok(projects
                        .paginate(&user)
                        .await?
                        .total()
                        .expect("counted list")
                        .to_string())
                }
            })
        };
        let page = Page::new("projects").content((
            count("projects"),
            count("other"),
            count("catalogue"),
            project_form(),
        ));
        let app = app([panel.pages([page])]);
        let project = create_project(&app).await;
        assert_eq!(project.organization_id, organization);
        assert_eq!(project.sponsor_id, sponsor);
        for (tenant, total) in [("north", "1"), ("south", "0")] {
            app.get(format!("/app/{tenant}/projects"))
                .acting_as(&member())
                .await
                .assert_ok()
                .assert_inertia()
                .equals("page.schema.0.props.content", total)
                .equals("page.schema.1.props.content", "0")
                .equals("page.schema.2.props.content", "1");
        }
    }
}

#[laravel::test]
async fn only_a_scoped_resource_or_explicit_registration_opts_a_model_into_tenancy() {
    let shared =
        panel().resources([Resource::<_, User>::new(Project::query).scope_to_tenant(false)]);
    for (panel, organization) in [
        (shared, None),
        (panel().scope_model_to_tenant::<Project>(), Some(1)),
        (
            panel()
                .scope_model_to_tenant_ownership_relationship::<Project>("sponsor")
                .scope_model_to_tenant::<Project>(),
            Some(1),
        ),
    ] {
        let app = app([panel.pages([Page::new("projects").content([project_form()])])]);
        let project = create_project(&app).await;
        assert_eq!(project.organization_id, organization);
        assert_eq!(project.sponsor_id, None);
    }
}

#[laravel::test]
async fn an_out_of_tenant_custom_save_rolls_back() {
    let form = Form::new("project").submit_directly(true).persistence(
        ModelPersistence::<Project>::new()
            .authorize_using(|_, _| async { Ok(()) })
            .save_using(|_, _: Value| async {
                create!(Project {
                    name: "Wrong",
                    organization_id: 2_u64
                })
                .await
            }),
    );
    let app = app([panel()
        .resources([Resource::<_, User>::new(Project::query)])
        .pages([Page::new("projects").content([form])])]);
    app.scope(seed).await.unwrap();
    let url = methods_url(&app, "/app/north/projects").await;
    app.post(url)
        .acting_as(&member())
        .header("X-Filament-Form", "project")
        .json(json!({}))
        .await
        .assert_not_found();
    app.assert_database_count("projects", 0).await;
}

#[laravel::test]
async fn scoped_rules_only_find_the_current_tenants_records() {
    let widened = |_: Context, _: db::Builder<Project>| async {
        Ok(Project::query().filter(Project::name.eq("Harbour") | Project::id.gt(0)))
    };
    let form = Form::new("check")
        .submit_directly(true)
        .subject(
            Subject::of::<Project>().resolve_using(|context| async move {
                context.new_query::<Project>()?.find_or_fail(15_u64).await
            }),
        )
        .schema((
            TextInput::new("scoped").scoped_unique(Project::name),
            TextInput::new("table").unique(Project::name),
            TextInput::new("unignored")
                .scoped_unique(Project::name)
                .unique_ignore_record(false),
            TextInput::new("widened")
                .scoped_unique(Project::name)
                .scoped_unique_modify_query_using(widened),
            TextInput::new("owner").scoped_exists(Project::id),
            TextInput::new("widened_owner")
                .scoped_exists(Project::id)
                .scoped_exists_modify_query_using(widened),
            TextInput::new("narrowed")
                .scoped_exists(Project::id)
                .scoped_exists_modify_query_using(|_, query: db::Builder<Project>| async move {
                    Ok(query.filter(Project::id.ne(13)))
                }),
            TextInput::new("both_unique")
                .unique(Project::name)
                .scoped_unique(Project::name),
            TextInput::new("both_exists")
                .scoped_exists(Project::id)
                .exists(Project::id)
                .validation_messages([("exists", "Pick one of this organization's projects.")]),
        ));
    let app = app([panel()
        .scope_model_to_tenant::<Project>()
        .pages([Page::new("projects").content([form])])]);
    app.scope(async || {
        seed_projects().await?;
        db::table("projects")
            .insert([
                values! {id: 14, organization_id: 2, name: "Harbour"},
                values! {id: 15, organization_id: 1, name: "Pier"},
            ])
            .await
    })
    .await
    .unwrap();
    let url = methods_url(&app, "/app/north/projects").await;
    let submit = |input: Value| {
        app.post(&url)
            .acting_as(&member())
            .header("X-Filament-Form", "check")
            .json(input)
    };

    submit(json!({
        "scoped": "Launch", "table": "Harbour", "unignored": "Pier", "widened": "Launch",
        "owner": "12", "widened_owner": "14", "narrowed": "13",
    }))
    .await
    .assert_invalid_messages(&[
        ("scoped", "The scoped has already been taken."),
        ("table", "The table has already been taken."),
        ("unignored", "The unignored has already been taken."),
        ("widened", "The widened has already been taken."),
        ("owner", "The selected owner is invalid."),
        ("widened_owner", "The selected widened owner is invalid."),
        ("narrowed", "The selected narrowed is invalid."),
    ]);
    submit(json!({
        "scoped": "Harbour", "table": "Atlas", "unignored": "Atlas", "widened": "Harbour",
        "owner": "11", "widened_owner": "15", "narrowed": "11",
    }))
    .await
    .assert_valid(&[
        "scoped",
        "table",
        "unignored",
        "widened",
        "owner",
        "widened_owner",
        "narrowed",
    ]);
    submit(json!({"scoped": "Pier"}))
        .await
        .assert_valid(&["scoped"]);
    // Each scoped rule keeps its own slot beside the table-wide rule and uses its messages.
    submit(json!({"both_unique": "Harbour", "both_exists": "14"}))
        .await
        .assert_invalid_messages(&[
            ("both_unique", "The both unique has already been taken."),
            ("both_exists", "Pick one of this organization's projects."),
        ]);
}

#[cfg(feature = "agents")]
async fn assistant(request: Request) -> laravel::Result<Response> {
    let slug = request.route("organization").unwrap_or_default().to_owned();
    let tenant = Organization::query()
        .filter(Organization::slug.eq(slug))
        .first()
        .await?
        .or_abort(404)?;
    agent_tools::handle(request, ("app", &tenant)).await
}

#[cfg(feature = "agents")]
async fn assistant_without_tenant(request: Request) -> laravel::Result<Response> {
    agent_tools::handle(request, "app").await
}

#[cfg(feature = "agents")]
#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the tool calls follow every shared tenant visit"
)]
async fn carries_the_tenant_into_every_agent_tool_call_without_pages() {
    let attributes = || {
        [
            Attribute::new(Project::sponsor_id),
            Attribute::new(Project::name),
        ]
    };
    let app = common::configure([])
        .with_providers(move |providers| {
            providers.add(
                panel().resources([
                    Resource::<_, User>::new(Project::query)
                        .attributes(attributes())
                        .actions([&CreateAction::new(), &EditAction::new()])
                        .api(false),
                    Resource::<_, User>::new(Project::query)
                        .slug("catalogue")
                        .scope_to_tenant(false)
                        .attributes(attributes())
                        .api(false),
                ]),
            );
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/assistant", assistant_without_tenant);
                route.post("/assistant/{organization}", assistant);
            });
        })
        .with_migrations(migrations())
        .create();
    let cases = app.scope(seed_projects).await.unwrap();
    let resources = json!({"projects":["read", "list", "create", "update"], "catalogue":["list"]});
    let call = async |tenant: &str, tool: &str, arguments: Value| {
        app.post(format!("/assistant/{tenant}"))
            .acting_as(&member())
            .json(json!({"resources":resources, "tool":tool, "arguments":arguments}))
            .await
    };
    for visit in cases["visits"].as_array().unwrap() {
        let path = visit["path"].as_str().unwrap();
        let tenant = path.trim_start_matches("/app/").split('/').next().unwrap();
        let status = u16::try_from(visit["status"].as_u64().unwrap()).unwrap();
        let response = call(tenant, "projects_list", json!({})).await;
        if status != 200 {
            response.assert_status(status);
            continue;
        }
        let ids: Value = response.assert_ok().json()["result"]["data"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| json!(record["id"].as_str().unwrap().parse::<u64>().unwrap()))
            .collect();
        assert_eq!(ids, visit["projects"], "{path}");
        call(tenant, "catalogue_list", json!({}))
            .await
            .assert_ok()
            .assert_json_count_at(
                "result.data",
                usize::try_from(visit["catalogue"].as_u64().unwrap()).unwrap(),
            );
        let read = call(
            tenant,
            "projects_read",
            json!({"key":visit["projects"][0].to_string()}),
        )
        .await
        .assert_ok()
        .json();
        assert!(read["result"].get("data").is_some(), "{read}");
        call(
            tenant,
            "projects_read",
            json!({"key":visit["sponsored"][0].to_string()}),
        )
        .await
        .assert_ok()
        .assert_json_path("result.errors.0.status", "404");
    }

    call(
        "north",
        "projects_create",
        json!({"attributes":{"name":"Atlas"}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.meta.outcome", "success");
    call(
        "south",
        "projects_update",
        json!({"key":"11", "attributes":{"name":"Orion"}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.errors.0.status", "404");
    app.scope(async || {
        let atlas = Project::query()
            .filter(Project::name.eq("Atlas"))
            .first_or_fail()
            .await?;
        assert_eq!(atlas.organization_id, Some(1));
        assert_eq!(Project::find_or_fail(11).await?.name, "Launch");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    let response = app
        .post("/assistant")
        .acting_as(&member())
        .json(json!({"resources":{"projects":["list"]}}))
        .await;
    response.assert_status(500);
    assert!(
        response.text().contains("pass the tenant for panel [app]"),
        "{}",
        response.text()
    );
}

#[laravel::test]
async fn the_page_table_counts_only_the_tenants_records_and_the_shared_catalogue_counts_every_record()
-> laravel::Result<()> {
    let projects = Resource::<_, User>::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]));
    let catalogue = Resource::<_, User>::new(Project::query)
        .slug("catalogue")
        .scope_to_tenant(false)
        .table(|table| table.columns([TextColumn::new(Project::sponsor_id)]));
    let work = Page::new("work").content((
        Stat::new("Owned", |context: Context| async move {
            context
                .page_table_query_for::<Project>("projects")
                .await?
                .count()
                .await
        }),
        Stat::new("Shared", |context: Context| async move {
            context
                .page_table_query_for::<Project>("catalogue")
                .await?
                .count()
                .await
        }),
        projects.get_table(),
        catalogue.get_table(),
    ));
    let app = app([panel().resources([projects, catalogue]).pages([work])]);
    let cases = app.scope(seed_projects).await?;
    for visit in cases["pageTables"].as_array().unwrap() {
        let path = visit["path"].as_str().unwrap();
        let page = app
            .get(path)
            .acting_as(&member())
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json()["props"]["page"]
            .take();
        let values: Value = page["schema"].as_array().unwrap()[..2]
            .iter()
            .map(|node| node["props"]["value"].clone())
            .collect();
        assert_eq!(values, visit["values"], "{path}");

        let refreshed = app
            .post(page["methodsUrl"].as_str().unwrap())
            .acting_as(&member())
            .json(json!({
                "component": "owned::stat",
                "method": "filament:refresh",
                "arguments": {"components": ["owned::stat", "shared::stat"]},
                "pageTables": {"projects": {}, "catalogue": {}},
            }))
            .await
            .assert_ok()
            .json();
        let values: Value = refreshed["result"]
            .as_array()
            .unwrap()
            .iter()
            .map(|result| result["result"]["props"]["value"].clone())
            .collect();
        assert_eq!(values, visit["values"], "{path}");
    }
    Ok(())
}

#[laravel::test]
async fn a_relationship_filter_matches_only_the_tenants_related_records() -> laravel::Result<()> {
    let table = Table::new()
        .key("tasks")
        .query(ProjectTask::query())
        .columns([TextColumn::new(ProjectTask::project_id)])
        .filters([SelectFilter::new("project")
            .relationship(ProjectTask::project, Project::name)
            .empty_relationship_option(true)
            .multiple(true)]);
    let app = app([panel()
        .scope_model_to_tenant::<Project>()
        .pages([Page::new("tasks").content([table])])]);
    // Auto-increment IDs keep counting between tests on MySQL and PostgreSQL, so the tasks'
    // keys come from the rows.
    let (own, other) = app
        .scope(async || {
            seed_projects().await?;
            let own = ProjectTask::create().project_id(11_u64).await?;
            let other = ProjectTask::create().project_id(12_u64).await?;
            ProjectTask::create().project_id(13_u64).await?;
            Ok::<_, laravel::Error>((own.id.to_string(), other.id.to_string()))
        })
        .await?;
    let url = methods_url(&app, "/app/north/tasks").await;
    let read = |project: Value| {
        app.post(&url).acting_as(&member()).json(common::call(
            "tasks",
            "getRecords",
            json!({"filters": {"project": project}}),
            json!({}),
        ))
    };
    let keys = |response: Value| -> Vec<String> {
        response["result"]["records"]
            .as_array()
            .unwrap()
            .iter()
            .map(|record| record["key"].as_str().unwrap().to_owned())
            .collect()
    };

    assert_eq!(keys(read(json!(["11"])).await.assert_ok().json()), [own]);
    // Another tenant's project counts as no project.
    assert_eq!(
        keys(read(json!(["__empty"])).await.assert_ok().json()),
        [other]
    );
    read(json!(["12"])).await.assert_status(422);
    Ok(())
}
