use std::future::ready;
use std::panic::catch_unwind;

use filament::Panel;
use filament::resources::filters::{Filter, SelectFilter};
use filament::resources::{Api, Attribute, RecordList, Resource};
use filament::tables::{Table, TextColumn};
use laravel::auth::{
    Access, Authenticatable, Authenticate, MustVerifyEmail, RememberToken, RequestGuard,
};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::mail::Address;
use laravel::model::model;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::{Project, common, migrations, seed};

const MEDIA_TYPE: &str = "application/vnd.api+json";

#[derive(Clone, Authenticatable, MustVerifyEmail)]
struct Caller {
    id: i64,
    role: String,
    tenant: i64,
    email: String,
    email_verified_at: bool,
    password: Option<PasswordHash>,
    remember_token: Option<RememberToken>,
}

impl From<&Caller> for Address {
    fn from(caller: &Caller) -> Self {
        Address::new(&caller.email)
    }
}

struct Tokens;

impl RequestGuard for Tokens {
    type User = Caller;

    fn user(&self, request: &Request) -> impl Future<Output = laravel::Result<Option<Caller>>> {
        let Some(role @ ("manager" | "member" | "blocked" | "outsider" | "unverified")) =
            request.bearer_token()
        else {
            return ready(Ok(None));
        };
        ready(Ok(Some(Caller {
            id: 1,
            role: role.to_owned(),
            tenant: 7,
            email: format!("{role}@example.com"),
            email_verified_at: role != "unverified",
            password: None,
            remember_token: None,
        })))
    }
}

fn configure() -> ApplicationBuilder {
    common::configure([])
        .with_services(|services| {
            services.singleton(|_| async { Ok(Tokens) });
        })
        .with_migrations(migrations())
}

fn projects() -> Resource<Project, Caller> {
    Resource::new(Project::query)
        .modify_query_using(|caller: &Caller, query| {
            query.filter(Project::organization_id.eq(caller.tenant))
        })
        .authorize_resource_using(|caller: &Caller| caller.role != "blocked")
        .authorize_record_using(|caller: &Caller, project: &Project| {
            caller.role == "manager" || project.status != "closed"
        })
        .attributes([
            Attribute::new(Project::name).sortable(true),
            Attribute::new(Project::status),
            Attribute::new(Project::budget)
                .sortable(true)
                .readable(|caller: &Caller| caller.role == "manager"),
        ])
        .list(
            RecordList::new().filters([
                Filter::new("cost").attribute(Project::budget),
                SelectFilter::new(Project::status)
                    .options([("open", "Open"), ("closed", "Closed")])
                    .into(),
            ]),
        )
        .lists([
            (
                "active",
                RecordList::new()
                    .filter(Project::active.eq(true))
                    .default_sort(Project::name)
                    .paginated([2, 5]),
            ),
            ("summary", RecordList::new()),
        ])
}

#[laravel::test]
async fn shared_api_reads_apply_panel_access_scopes_and_the_api_attribute_limit() {
    let app =
        configure()
            .with_providers(|providers| {
                let panel = |id| {
                    Panel::new(id)
                        .api_middleware(Authenticate::via::<Tokens>())
                        .can_access_panel::<Caller>(|caller: &Caller| caller.role != "outsider")
                };
                let directory = Resource::new(Project::query)
                    .slug("directory")
                    .modify_query_using(|caller: &Caller, query| {
                        query.filter(Project::organization_id.eq(caller.tenant))
                    })
                    .table(
                        Table::new()
                            .columns([
                                TextColumn::new(Project::name),
                                TextColumn::new(Project::budget).sortable(true),
                            ])
                            .default_sort(Project::budget)
                            .paginated([2]),
                    )
                    .api(Api::new().only([Project::name]));
                providers.add(panel("staff").path("work").resources([
                    projects().api(|api: Api| {
                        api.lists(["active"]).only([Project::name, Project::status])
                    }),
                    directory,
                ]));
                providers.add(panel("office").resources([projects().api(true)]));
            })
            .create();
    app.scope(seed).await.expect("seed projects");
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../../conformance/api-reads.json"))
            .expect("API cases");
    for case in cases {
        let path = case["path"].as_str().expect("path");
        let caller = case["caller"].as_str().unwrap_or("manager");
        let mut request = app
            .get(path)
            .header("Accept", case["accept"].as_str().unwrap_or(MEDIA_TYPE));
        if let Some(content_type) = case["contentType"].as_str() {
            request = request.header("Content-Type", content_type);
        }
        if caller != "guest" {
            request = request.token(caller);
        }
        let response = request.await;
        assert_eq!(
            response.status().as_u16(),
            case["status"],
            "{case}: {}",
            response.text()
        );
        if case["unmatched"] == true {
            continue;
        }
        response
            .assert_header("content-type", MEDIA_TYPE)
            .assert_header_contains("vary", "Accept");
        if response.status().is_client_error() || response.status().is_server_error() {
            response
                .assert_json_count_at("errors", 1)
                .assert_json_path("errors.0.status", response.status().as_str());
        }
        if let Some(expected) = case.get("json") {
            response.assert_exact_json(expected);
        }
        if let Some(field) = case["field"].as_str() {
            response.assert_exact_json(json!({"errors": [{
                "status": "400", "title": "Invalid selection.", "source": {"parameter": field}
            }]}));
        }
    }
}

#[model(table = "projects")]
struct TypedProject {
    id: u64,
    #[column("status")]
    r#type: String,
    #[column("name")]
    name_: String,
}

#[laravel::test]
async fn reserved_fields_can_select_records_but_are_not_json_api_attributes() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([Resource::<_, Caller>::new(TypedProject::query)
                        .slug("projects")
                        .attributes([
                            Attribute::new(TypedProject::id).sortable(true),
                            Attribute::new(TypedProject::r#type),
                            Attribute::new(TypedProject::name_),
                        ])
                        .list(RecordList::new().filters([Filter::new(TypedProject::r#type)]))
                        .api(true)]),
            );
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let object = json!({"type": "projects", "id": "4", "attributes": {}});
    app.get("/api/staff/projects/4")
        .token("manager")
        .await
        .assert_ok()
        .assert_exact_json(json!({"data": object}));
    app.get("/api/staff/projects?filter[type]=closed&sort=-id")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("data", json!([object]));
}

#[derive(Clone)]
struct Membership(i64);

#[middleware]
async fn resolve_membership(mut request: Request, next: Next) -> laravel::Result<Response> {
    assert!(request.session().is_err());
    let caller = request
        .user::<Caller>()
        .await?
        .expect("API middleware ran first");
    if caller.role != "outsider" {
        request.extensions_mut().insert(Membership(caller.tenant));
    }
    Ok(next.run(request).await)
}

#[laravel::test]
async fn a_named_list_can_be_the_only_route_and_use_membership_from_shared_middleware() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .middleware(resolve_membership)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([Resource::new(Project::query)
                        .modify_query_using(|membership: &Membership, query| {
                            query.filter(Project::organization_id.eq(membership.0))
                        })
                        .attributes([Attribute::new("name"), Attribute::new("status")])
                        .api_from_extension(
                            Api::new().record(false).default_list(false).only(["name"]),
                        )
                        .api_from_extension(false)
                        .api_from_extension(|api: Api| api.lists(["active"]))
                        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])]),
            );
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let path = "/api/staff/projects/lists/active";
    app.get(path).token("outsider").await.assert_forbidden();
    app.get(path)
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("meta.total", 5)
        .assert_json_path("data.0.attributes", json!({"name": "Oak"}));
    for path in ["/api/staff/projects", "/api/staff/projects/1"] {
        app.get(path).token("manager").await.assert_not_found();
    }
}

#[laravel::test]
async fn api_routes_are_opt_in_and_require_a_user_even_without_panel_authentication() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .middleware(resolve_membership)
                    .resources([
                        projects(),
                        projects().slug("disabled").api(true).api(false),
                        projects().slug("records").without_list().api(true),
                    ]),
            );
        })
        .create();
    for path in [
        "projects",
        "projects/1",
        "disabled",
        "disabled/1",
        "records",
    ] {
        app.get(format!("/api/staff/{path}"))
            .await
            .assert_not_found();
    }
    app.get("/api/staff/records/1")
        .await
        .assert_unauthorized()
        .assert_header("content-type", MEDIA_TYPE)
        .assert_exact_json(json!({"errors": [{"status": "401", "title": "Unauthorized"}]}));
}

#[middleware]
#[expect(
    clippy::unused_async,
    reason = "the native `middleware` macro requires an async function"
)]
async fn rate_limited(_request: Request, _next: Next) -> Response {
    Response::new("Request limit reached")
        .with_status(429)
        .with_header("Retry-After", "30")
}

#[laravel::test]
async fn only_resource_routes_wrap_middleware_errors_and_keep_their_headers() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .api_middleware(rate_limited)
                    .resources([projects().api(true)]),
            );
        })
        .with_routing(|routing, _| {
            routing.api(|route| {
                route
                    .get("/staff/other", || async { "Hello" })
                    .middleware(rate_limited);
            });
        })
        .create();
    app.get("/api/staff/projects")
        .header(
            "Accept",
            "application/vnd.api+json;profile=\"https://example.org/a,b;c\";q=0.001",
        )
        .header("Content-Type", "application/json")
        .await
        .assert_status(429)
        .assert_header("retry-after", "30")
        .assert_header("content-type", MEDIA_TYPE)
        .assert_header_contains("vary", "Accept")
        .assert_exact_json(json!({"errors": [{"status": "429", "title": "Too Many Requests"}]}));
    let response = app
        .get("/api/staff/other")
        .header("Accept", MEDIA_TYPE)
        .await;
    response
        .assert_status(429)
        .assert_header("retry-after", "30");
    assert_eq!(response.text(), "Request limit reached");
}

#[laravel::test]
async fn api_requests_enforce_verification_and_preserve_policy_denials_and_failures_as_json() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .login::<Caller>()
                    .can_access_panel(true)
                    .email_verification()
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([
                        projects()
                            .api(Api::new().record(false))
                            .api(Api::new().only([]).without_only()),
                        projects()
                            .slug("denied")
                            .authorize_resource_using(|_: &Caller| Access::deny_with_status(451))
                            .api(true),
                        projects()
                            .slug("private")
                            .authorize_resource_using(|_: &Caller| Access::deny("Managers only."))
                            .api(true),
                        projects()
                            .slug("broken")
                            .authorize_resource_using(|_: &Caller| async {
                                Err::<bool, _>(laravel::Error::msg("policy failed"))
                            })
                            .api(true),
                    ]),
            );
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    app.get("/api/staff/projects/3")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("data.attributes.budget", 50);
    app.get("/api/staff/private")
        .token("manager")
        .await
        .assert_forbidden()
        .assert_exact_json(json!({"errors": [{
            "status": "403", "title": "Forbidden", "detail": "Managers only."
        }]}));
    for (caller, path, status, title) in [
        ("unverified", "projects", 403, "Forbidden"),
        ("manager", "denied", 451, "Unavailable For Legal Reasons"),
        ("manager", "broken", 500, "Internal Server Error"),
        ("manager", "broken/1", 500, "Internal Server Error"),
    ] {
        app.get(format!("/api/staff/{path}"))
            .token(caller)
            .await
            .assert_status(status)
            .assert_header("content-type", MEDIA_TYPE)
            .assert_header_contains("vary", "Accept")
            .assert_exact_json(json!({"errors": [{"status": status.to_string(), "title": title}]}))
            .assert_header_missing("location");
    }
}

#[test]
fn route_segments_and_explicit_list_names_must_be_valid_unique_and_registered() {
    for (panel, slug, lists) in [
        ("bad/id", "projects", vec![]),
        ("staff", "{key}", vec![]),
        ("staff", "_projects", vec![]),
        ("staff", "projects-", vec![]),
        ("staff", "projects", vec!["active", "active"]),
        ("staff", "projects", vec!["other"]),
        ("staff", "projects", vec!["bad.name"]),
    ] {
        assert!(
            catch_unwind(|| {
                Panel::new(panel).resources([projects()
                    .slug(slug)
                    .lists([
                        ("active", RecordList::new()),
                        ("bad.name", RecordList::new()),
                    ])
                    .api(Api::new().lists(lists))])
            })
            .is_err()
        );
    }
}
