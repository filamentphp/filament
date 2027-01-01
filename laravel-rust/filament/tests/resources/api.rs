use std::collections::BTreeMap;
use std::future::ready;
use std::panic::catch_unwind;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::forms::{Checkbox, Select, SelectOption, TextInput};
use filament::query_builder::{EqualsOperator, TextConstraint};
use filament::resources::filters::{BaseFilter, Filter, QueryBuilder, SelectFilter, TextFilter};
use filament::resources::{Api, Attribute, AttributeGroup, RecordList, Resource};
use filament::tables::{Group, PaginationMode, TextColumn};
use filament::{Attribute as RecordAttribute, Attributes, Context, Panel};
use laravel::Enum;
use laravel::auth::{
    Access, Authenticatable, Authenticate, MustVerifyEmail, RememberToken, RequestGuard,
};
use laravel::db::{self, Builder, Direction};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::mail::Address;
use laravel::model::model;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::Value;
use url::form_urlencoded;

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

impl Caller {
    fn new(role: &str) -> Self {
        Self {
            id: 1,
            role: role.to_owned(),
            tenant: 7,
            email: format!("{role}@example.com"),
            email_verified_at: role != "unverified",
            password: None,
            remember_token: None,
        }
    }
}

impl From<&Caller> for Address {
    fn from(caller: &Caller) -> Self {
        Address::new(&caller.email)
    }
}

struct Tokens;

impl RequestGuard for Tokens {
    type User = Caller;

    fn user(&self, request: &mut Request) -> impl Future<Output = laravel::Result<Option<Caller>>> {
        let Some(role @ ("manager" | "member" | "staff" | "blocked" | "outsider" | "unverified")) =
            request.bearer_token()
        else {
            return ready(Ok(None));
        };
        ready(Ok(Some(Caller::new(role))))
    }
}

fn configure() -> ApplicationBuilder {
    common::configure([])
        .with_services(|services| {
            services.singleton(|_| async { Ok(Tokens) });
        })
        .with_migrations(migrations())
}

fn staff_api(resource: Resource<Project, Caller>) -> Application {
    configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([resource]),
            );
        })
        .create()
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
            RecordList::new().filters((
                TextFilter::new("cost").attribute(Project::budget),
                SelectFilter::new(Project::status)
                    .options([("open", "Open"), ("closed", "Closed")])
                    .default(|_: &Caller| -> &str {
                        panic!("API reads must not resolve table defaults")
                    }),
                QueryBuilder::new().constraints([
                    TextConstraint::new("title")
                        .attribute(Project::name)
                        .operators([EqualsOperator::new()]),
                    TextConstraint::new("state").attribute(Project::status),
                    TextConstraint::new("cost")
                        .attribute(Project::budget)
                        .operators([EqualsOperator::new()]),
                ]),
            )),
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

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    Name,
    Status,
    Budget,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> RecordAttribute {
        match self {
            Self::Name => RecordAttribute::new(Project::name)
                .sortable(|context: Context| async move { Ok(context.panel_id() == Some("staff")) })
                .searchable(true)
                .description("Project name"),
            Self::Status => RecordAttribute::new(Project::status)
                .searchable(true)
                .options([SelectOption::group(
                    "Status",
                    [("open", "Open"), ("closed", "Closed")],
                )]),
            Self::Budget => RecordAttribute::new(Project::budget).sortable(true),
        }
    }
}

fn catalog() -> Resource<Project, Caller> {
    let member_mode = |mode| {
        move |caller: &Caller| {
            if caller.role == "manager" {
                PaginationMode::Default
            } else {
                mode
            }
        }
    };
    Resource::new(Project::query)
        .slug("catalog")
        .modify_query_using(|caller: &Caller, query| {
            query.filter(Project::organization_id.eq(caller.tenant))
        })
        .attributes(ProjectAttribute::VARIANTS)
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name),
                    TextColumn::new(Project::budget),
                ])
                .default_sort(Project::budget)
                .default_sort_direction(Direction::Desc)
                .paginated([10])
        })
        .list(RecordList::new().sort_query(
            "status_then_name",
            |_, query: Builder<Project>, direction| {
                query
                    .order_by(Project::status.expr().order(direction))
                    .order_by(Project::name.expr().order(direction))
            },
        ))
        .lists([
            (
                "active",
                RecordList::new()
                    .filter(Project::active.eq(true))
                    .paginated([2, 5]),
            ),
            ("summary", RecordList::new()),
        ])
        .api(
            Api::new()
                .record_only((Project::name, Project::budget))
                .default_list(
                    RecordList::new()
                        .only([Project::name, Project::status])
                        .paginated([1, 3])
                        .pagination_mode(member_mode(PaginationMode::Simple))
                        .filters([SelectFilter::new(Project::status).options([("open", "Open")])]),
                )
                .lists(["active"])
                .modify_list_using("active", move |_, list| {
                    list.only([Project::name])
                        .paginated([2, 3])
                        .pagination_mode(member_mode(PaginationMode::Cursor))
                })
                .modify_list_using("summary", |_, _| panic!("unpublished list")),
        )
}

fn project_apis() -> Application {
    project_api_panels().create()
}

fn project_api_panels() -> ApplicationBuilder {
    configure().with_providers(|providers| {
        let panel = |id| {
            Panel::new(id)
                .open_api(true)
                .api_middleware(Authenticate::via::<Tokens>())
                .can_access_panel::<Caller>(|caller: &Caller| caller.role != "outsider")
        };
        let directory = Resource::new(Project::query)
            .slug("directory")
            .attributes([
                Attribute::new(Project::name),
                Attribute::from_attribute(ProjectAttribute::Budget),
            ])
            .list(
                RecordList::new()
                    .default_sort(Project::budget)
                    .paginated([2]),
            )
            .modify_query_using(|caller: &Caller, query| {
                query.filter(Project::organization_id.eq(caller.tenant))
            })
            .table(|table| {
                table
                    .columns([
                        TextColumn::new(Project::name),
                        TextColumn::new(Project::budget).sortable(true),
                    ])
                    .default_sort(Project::budget)
                    .paginated([2])
            })
            .api(Api::new().only([Project::name]));
        providers.add(panel("staff").path("work").resources(vec![
                projects().api(|api: Api<Caller>| {
                    api.lists(["active"])
                        .only([Project::name, Project::status])
                        .attribute_schema(
                            Project::status,
                            json!({"type":"string", "enum":["open", "closed"]}),
                        )
                }),
                directory,
                catalog(),
                Resource::new(Project::query)
                    .slug("table-only")
                    .attributes(ProjectAttribute::VARIANTS)
                    .table(|table| table.columns([TextColumn::new(Project::name)]))
                    .lists([("active", RecordList::new())])
                    .without_attributes()
                    .api(Api::new().lists(["active"])),
            ]));
        providers.add(panel("office").resources([projects().api(true)]));
    })
}

#[laravel::test]
async fn shared_api_reads_apply_panel_access_scopes_and_the_api_attribute_limit() {
    let app = project_apis();
    app.scope(seed).await.expect("seed projects");
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../../conformance/api-reads.json"))
            .expect("API cases");
    for case in cases {
        let mut path = case["path"].as_str().expect("path").to_owned();
        if let Some(group) = case.get("queryBuilder") {
            let query = form_urlencoded::Serializer::new(String::new())
                .append_pair("filter[queryBuilder]", &group.to_string())
                .finish();
            path.push('?');
            path.push_str(&query);
        }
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

#[laravel::test]
async fn search_matches_literal_text_and_bounds_the_number_and_length_of_terms() {
    let app = project_apis();
    app.scope(async || {
        seed().await?;
        let mut project = Project::find_or_fail(1).await?;
        project.update().name("Oak 0%_".to_owned()).await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    let search = async |term: &str| {
        app.get(format!("/api/staff/catalog?searchTerm={term}"))
            .token("manager")
            .await
    };
    for (term, total) in [
        ("+%09+", 6),
        ("0", 1),
        ("_", 1),
        ("%25", 1),
        ("%22Oak++0%22", 1),
        ("%22Oak+0%22+closed", 0),
        (&"oak+".repeat(50), 3),
        (&"oak+".repeat(51), 0),
        (&"%C3%A9".repeat(1000), 0),
    ] {
        search(term)
            .await
            .assert_ok()
            .assert_json_path("meta.total", total);
    }
    for term in ["a%00b", &"a".repeat(1001)] {
        search(term)
            .await
            .assert_status(400)
            .assert_json_path("errors.0.source.parameter", "searchTerm");
    }
    app.get("/api/staff/table-only/lists/active")
        .token("manager")
        .await
        .assert_not_found();
}

#[laravel::test]
async fn api_search_targets_are_independent_of_table_and_sparse_fields_and_can_only_narrow() {
    let app = staff_api(
        projects()
            .attributes(ProjectAttribute::VARIANTS)
            .table(|table| table.columns([TextColumn::new(Project::name).searchable(true)]))
            .list(
                RecordList::new()
                    .searchable([Project::status])
                    .individually_searchable((Project::name, Project::budget)),
            )
            .api(Api::new().only(["name", "status"]).default_list(
                |caller: &Caller, list: RecordList<Caller>| {
                    let list = list.searchable(["status", "name"]);
                    if caller.role == "manager" {
                        list.individually_searchable(["name", "status"])
                    } else {
                        list.individually_searchable([])
                    }
                },
            )),
    );
    app.scope(seed).await.unwrap();
    let get = async |query: &str| {
        app.get(format!("/api/staff/projects{query}"))
            .token("manager")
            .await
    };
    get("?searchTerm=oak")
        .await
        .assert_ok()
        .assert_json_path("meta.total", 0);
    get("?searchTerm=open&columnSearches[name]=elm&fields[projects]=status")
        .await
        .assert_ok()
        .assert_json_path("meta.total", 1)
        .assert_json_path("data.0.attributes", json!({"status":"open"}));
    for (query, parameter) in [
        ("?columnSearches[status]=open", "columnSearches[status]"),
        ("?columnSearches[budget]=60", "columnSearches[budget]"),
        (
            "?columnSearches[name]=oak&columnSearches[name]=elm",
            "columnSearches[name]",
        ),
        ("?columnSearches[name]=%00", "columnSearches[name]"),
        ("/1?columnSearches[name]=oak", "columnSearches[name]"),
        (
            &format!("?columnSearches[name]={}", "a".repeat(1001)),
            "columnSearches[name]",
        ),
    ] {
        get(query)
            .await
            .assert_status(400)
            .assert_json_path("errors.0.source.parameter", parameter);
    }
    app.get("/api/staff/projects?columnSearches[name]=oak")
        .token("staff")
        .await
        .assert_status(400);
    for caller in ["manager", "staff"] {
        let document = app
            .get("/api/staff/openapi.json")
            .token(caller)
            .await
            .assert_ok()
            .json();
        let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
        assert!(query.contains_key("searchTerm"));
        assert_eq!(
            query.contains_key("columnSearches[name]"),
            caller == "manager"
        );
        assert!(!query.contains_key("columnSearches[budget]"));
        assert!(!query.contains_key("columnSearches[status]"));
    }
}

#[laravel::test]
async fn a_manual_declaration_replaces_the_enum_and_can_restrict_individual_variants() {
    let app = staff_api(
        projects()
            .attributes(ProjectAttribute::VARIANTS)
            .attributes(|caller: &Caller| {
                [
                    Attribute::from_attribute(ProjectAttribute::Name)
                        .sortable(false)
                        .searchable(false)
                        .readable(caller.role == "manager"),
                    Attribute::from_attribute(ProjectAttribute::Status).readable(false),
                    Attribute::new(Project::budget)
                        .searchable(|caller: &Caller| caller.role == "manager"),
                ]
            })
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::status).sortable(true)])
                    .filters([TextFilter::new(Project::budget)])
                    .default_sort(Project::status)
                    .paginated([2])
            })
            .list(RecordList::new())
            .api(true),
    );
    app.scope(seed).await.unwrap();
    let get = async |query: &str, caller: &str| {
        app.get(format!("/api/staff/projects{query}"))
            .token(caller)
            .await
    };
    get("", "staff")
        .await
        .assert_ok()
        .assert_json_path("meta.perPage", 10)
        .assert_json_path("data.0.attributes", json!({"budget":60}));
    get("/1", "manager")
        .await
        .assert_ok()
        .assert_json_path("data.attributes", json!({"name":"Oak", "budget":60}));
    get("?sort=name", "manager").await.assert_status(400);
    get("?filter[budget]=60", "manager")
        .await
        .assert_status(400);
    get("?searchTerm=oak", "manager")
        .await
        .assert_ok()
        .assert_json_path("meta.total", 0);
    get("?searchTerm=60", "manager")
        .await
        .assert_ok()
        .assert_json_path("meta.total", 1);
    get("?searchTerm=oak", "staff").await.assert_status(400);
    for caller in ["staff", "manager"] {
        let document = app
            .get("/api/staff/openapi.json")
            .token(caller)
            .await
            .assert_ok()
            .json();
        let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
        assert_eq!(query.contains_key("searchTerm"), caller == "manager");
        assert!(!query.contains_key("sort"));
        assert!(!query.contains_key("filter[budget]"));
    }
}

#[laravel::test]
async fn an_api_cap_excludes_display_aliases_before_resolving_model_columns() {
    let app = staff_api(
        projects()
            .attributes([
                Attribute::new(Project::name).searchable(true),
                Attribute::new("tasks_count"),
                Attribute::from_attribute(ProjectAttribute::Status)
                    .searchable(|_: &Caller| -> bool { panic!("excluded attribute") }),
            ])
            .list(RecordList::new().default_sort(Project::status))
            .api(Api::new().only([Project::name]).lists(["active"])),
    );
    app.scope(seed).await.unwrap();
    for (path, field) in [
        ("/1", "data.attributes"),
        ("?searchTerm=oak", "data.0.attributes"),
        ("/lists/active?searchTerm=oak", "data.0.attributes"),
    ] {
        app.get(format!("/api/staff/projects{path}"))
            .token("manager")
            .await
            .assert_ok()
            .assert_json_path(field, json!({"name":"Oak"}));
    }
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let operation = &document["paths"]["/api/staff/projects"]["get"];
    assert!(parameters(operation).contains_key("searchTerm"));
    assert_eq!(
        parameters(operation)["fields[projects]"]["schema"]["items"]["enum"],
        json!(["name"])
    );
}

fn parameters(operation: &Value) -> BTreeMap<&str, &Value> {
    let parameters = operation["parameters"].as_array().expect("parameters");
    let named: BTreeMap<_, _> = parameters
        .iter()
        .map(|parameter| (parameter["name"].as_str().expect("name"), parameter))
        .collect();
    assert_eq!(named.len(), parameters.len());
    named
}

fn response_schema(operation: &Value) -> &Value {
    &operation["responses"]["200"]["content"][MEDIA_TYPE]["schema"]
}

fn paginated_projects() -> Resource<Project, Caller> {
    projects()
        .attributes([
            Attribute::new(Project::name)
                .sortable(true)
                .searchable(true),
            Attribute::new(Project::status).sortable(true),
        ])
        .table(|table| {
            table
                .columns([TextColumn::new(Project::name).sortable(true)])
                .paginated([10])
                .pagination_mode(|_: &Caller| panic!("not an API default"))
        })
        .list(RecordList::new().paginated([2, 5]).sort_query(
            "status",
            |_, query: Builder<Project>, direction| {
                query.order_by(Project::status.expr().order(direction))
            },
        ))
        .lists([
            (
                "simple",
                RecordList::new().pagination_mode(PaginationMode::Simple),
            ),
            (
                "recent",
                RecordList::new()
                    .pagination_mode(PaginationMode::Simple)
                    .individually_searchable([Project::name]),
            ),
        ])
        .api(
            Api::new()
                .lists(["simple", "recent"])
                .modify_list_using("recent", |_, list| {
                    list.pagination_mode(|_: &Caller| PaginationMode::Cursor)
                }),
        )
}

#[laravel::test]
async fn pagination_modes_on_http_and_open_api_come_only_from_lists_and_routes() {
    let app = staff_api(paginated_projects());
    app.scope(seed).await.unwrap();
    let get = async |path: &str| app.get(path).token("manager").await;
    let default = "/api/staff/projects";
    let simple = "/api/staff/projects/lists/simple";
    let recent = "/api/staff/projects/lists/recent";
    get(default)
        .await
        .assert_ok()
        .assert_json_path("meta", json!({"page":1,"perPage":2,"total":6}));
    get(simple)
        .await
        .assert_ok()
        .assert_json_path("meta", json!({"page":1,"perPage":2,"hasMore":true}));
    let first = get(&format!("{recent}?sort=-name&fields[projects]="))
        .await
        .assert_ok()
        .json();
    assert_eq!(first["data"][0]["attributes"], json!({}));
    let cursor = first["meta"]["nextCursor"].as_str().unwrap();
    let second = get(&format!("{recent}?sort=-name&page[cursor]={cursor}"))
        .await
        .assert_ok()
        .json();
    assert_eq!(second["data"][0]["id"], "1");
    assert_eq!(second["data"][0]["attributes"]["name"], "Oak");
    assert!(second["meta"]["previousCursor"].is_string());
    assert!(second["meta"].get("page").is_none() && second["meta"].get("total").is_none());
    for search in ["searchTerm", "columnSearches[name]"] {
        get(&format!(
            "{recent}?sort=-name&{search}=Oak&page[cursor]={cursor}"
        ))
        .await
        .assert_status(400)
        .assert_json_path("errors.0.source.parameter", "page[cursor]");
    }
    for (query, parameter) in [
        ("sort=status", "sort"),
        ("page[number]=2", "page[number]"),
        ("page[cursor]=bad", "page[cursor]"),
    ] {
        get(&format!("{recent}?{query}"))
            .await
            .assert_status(400)
            .assert_json_path("errors.0.source.parameter", parameter);
    }
    let document = get("/api/staff/openapi.json").await.assert_ok().json();
    for (path, names) in [
        (default, ["page", "perPage", "total"]),
        (simple, ["page", "perPage", "hasMore"]),
        (recent, ["perPage", "previousCursor", "nextCursor"]),
    ] {
        let operation = &document["paths"][path]["get"];
        let query = parameters(operation);
        assert_eq!(query.contains_key("page[cursor]"), path == recent);
        assert_eq!(query.contains_key("columnSearches[name]"), path == recent);
        assert_eq!(query.contains_key("page[number]"), path != recent);
        let sorts = if path == recent {
            json!(["name", "-name"])
        } else {
            json!(["status", "-status", "name", "-name"])
        };
        assert_eq!(query["sort"]["schema"]["enum"], sorts);
        let meta = &response_schema(operation)["properties"]["meta"];
        assert_eq!(meta["required"], json!(names));
        if path == recent {
            assert_eq!(
                meta["properties"]["previousCursor"]["type"],
                json!(["string", "null"])
            );
        }
    }
}

#[laravel::test]
async fn the_api_validates_named_conditions_and_uses_the_source_form_and_scope() {
    let resource = projects()
        .list(
            RecordList::new().filters([
                Filter::new("featured")
                    .default(true)
                    .query(|_, query: Builder<Project>, _| {
                        query.filter(Project::budget.gt(85) | Project::name.eq("Ash"))
                    }),
                Filter::new("cost")
                    .form((
                        TextInput::new("from").integer().required(true),
                        Select::new("status").options([("open", "Open")]),
                    ))
                    .query(|_, query: Builder<Project>, data| {
                        query.filter(
                            Project::budget.ge(data["from"].as_i64().expect("validated integer")),
                        )
                    }),
                Filter::new("flags")
                    .form([Checkbox::new("archived")])
                    .query(|_, query: Builder<Project>, _| query.filter(Project::active.eq(false))),
            ]),
        )
        .api(Api::new().default_list(RecordList::new().filters([
            Filter::new("featured"),
            Filter::new("cost"),
            Filter::new("flags"),
        ])));
    let app = staff_api(resource);
    app.scope(seed).await.expect("seed projects");
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
    assert_eq!(query["filter[featured]"]["schema"]["type"], "boolean");
    assert_eq!(query["filter[cost][from]"]["schema"]["type"], "string");
    assert!(query.contains_key("filter[cost][status]"));
    assert!(!query.contains_key("filter[cost]"));
    for (input, total) in [
        ("", 6),
        ("filter[featured]=true", 2),
        ("filter[featured]=false", 6),
        ("filter[flags][archived]=true", 1),
        ("filter[flags][archived]=1", 1),
        ("filter[flags][archived]=false", 6),
        ("filter[flags][archived]=0", 6),
        ("filter[cost][from]=60", 2),
        (
            "filter[cost][from]=60&filter[cost][status]=open&filter[featured]=1",
            1,
        ),
    ] {
        app.get(format!("/api/staff/projects?{input}"))
            .token("manager")
            .await
            .assert_ok()
            .assert_json_path("meta.total", total);
    }
    for input in [
        "filter[featured]=maybe",
        "filter[cost][from]=bad",
        "filter[cost][status]=open",
        "filter[cost][from]=1&filter[cost][status]=closed",
        "filter[cost][from]=0&filter[cost][other]=0",
        "filter[cost][from]=1&filter[cost][from]=2",
        "filter[cost]=1&filter[cost][from]=50",
        "filter[cost][from]=50&filter[cost]=1",
        "filter[cost][from][field]=0",
    ] {
        app.get(format!("/api/staff/projects?{input}"))
            .token("manager")
            .await
            .assert_status(400);
    }
}

#[laravel::test]
async fn the_api_accepts_repeated_array_parameters_only_for_multiple_filter_fields() {
    let resource = projects()
        .list(
            RecordList::new().filters([Filter::new("cost")
                .form([
                    Select::new("status")
                        .multiple(true)
                        .options([("open", "Open"), ("closed", "Closed")]),
                    Select::new("single").options([("open", "Open")]),
                ])
                .query(|_, query: Builder<Project>, data| {
                    let statuses: Vec<String> =
                        serde_json::from_value(data["status"].clone()).unwrap();
                    query.filter(Project::status.is_in(statuses))
                })]),
        )
        .api(true);
    let app = staff_api(resource);
    app.scope(seed).await.expect("seed projects");
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
    assert!(!query.contains_key("filter[cost][status]"));
    assert_eq!(
        query["filter[cost][status][]"]["schema"],
        json!({"type":"array", "items":{"type":"string"}})
    );
    for (input, total) in [
        ("filter[cost][status][]=closed", 1),
        // Like the browser state, a single value for a multiple select becomes a list.
        ("filter[cost][status]=open", 5),
        (
            "filter[cost][status][]=open&filter[cost][status][]=closed",
            6,
        ),
    ] {
        app.get(format!("/api/staff/projects?{input}"))
            .token("manager")
            .await
            .assert_ok()
            .assert_json_path("meta.total", total);
    }
    for input in [
        "filter[cost][status][]=other",
        "filter[cost][single][]=open",
        "filter[cost][status]=open&filter[cost][status][]=closed",
        "filter[cost][status][]=open&filter[cost][status]=closed",
        "filter[cost][]=open",
    ] {
        app.get(format!("/api/staff/projects?{input}"))
            .token("manager")
            .await
            .assert_status(400);
    }
}

#[laravel::test]
async fn named_api_overrides_respect_explicit_limits_and_resolve_settings_once_when_needed() {
    let counters = [(); 5].map(|()| Arc::new(AtomicUsize::new(0)));
    let [modifiers, sizes, filters, options, conditions] = counters.clone();
    let active = RecordList::new()
        .only([Project::name, Project::status])
        .sorts([Project::name])
        .paginated(move |_: &Caller| {
            sizes.fetch_add(1, Ordering::Relaxed);
            [2, 5]
        })
        .filters(move |_: &Caller, _: Vec<BaseFilter<Caller>>| {
            filters.fetch_add(1, Ordering::Relaxed);
            let calls = Arc::clone(&options);
            [
                TextFilter::new("alias").attribute(Project::name).into(),
                SelectFilter::new(Project::status)
                    .options(move |_: &Caller| {
                        calls.fetch_add(1, Ordering::Relaxed);
                        [("open", "Open")]
                    })
                    .into(),
            ]
        });
    let api = Api::new()
        .lists(["active"])
        .modify_list_using("active", move |_, list| {
            modifiers.fetch_add(1, Ordering::Relaxed);
            let condition_calls = Arc::clone(&conditions);
            list.only(["name", "status", "budget"])
                .sorts([Project::name, Project::status])
                .paginated([2, 3])
                .filter(move |_: &Caller| {
                    condition_calls.fetch_add(1, Ordering::Relaxed);
                    Project::active.eq(true)
                })
                .filters(|_: &Caller, mut inherited: Vec<BaseFilter<Caller>>| {
                    let BaseFilter::Text(alias) = inherited.remove(0) else {
                        panic!("expected a comparison")
                    };
                    [
                        alias.attribute(Project::status).into(),
                        SelectFilter::new("status")
                            .options([("open", "Open"), ("closed", "Closed")])
                            .into(),
                        TextFilter::new(Project::name).into(),
                    ]
                })
        });
    let resource = projects()
        .attributes([
            Attribute::new(Project::name).sortable(true),
            Attribute::new(Project::status).sortable(true),
            Attribute::new(Project::budget),
        ])
        .without_list()
        .lists([("active", active)])
        .api(api);
    let app = staff_api(resource);
    app.scope(seed).await.expect("seed projects");
    let path = "/api/staff/projects/lists/active";
    let calls = || {
        counters
            .each_ref()
            .map(|count| count.load(Ordering::Relaxed))
    };
    let get = async |path: &str| app.get(path).token("manager").await;
    app.get(path).token("blocked").await.assert_forbidden();
    get("/api/staff/projects").await.assert_not_found();
    get("/api/staff/projects/1").await.assert_ok();
    assert_eq!(calls(), [0, 0, 0, 0, 0]);
    let document = get("/api/staff/openapi.json").await.assert_ok().json();
    let query = parameters(&document["paths"][path]["get"]);
    assert_eq!(query["filter[status]"]["schema"]["enum"], json!(["open"]));
    assert!(!query.contains_key("filter[name]"));
    assert!(!query.contains_key("filter[alias]"));
    assert_eq!(query["sort"]["schema"]["enum"], json!(["name", "-name"]));
    assert_eq!(query["page[size]"]["schema"]["enum"], json!([2]));
    assert_eq!(calls(), [1, 1, 1, 1, 0]);
    get(path)
        .await
        .assert_ok()
        .assert_json_path("data.0.attributes", json!({"name":"Oak", "status":"open"}))
        .assert_json_path("meta.total", 5);
    assert_eq!(calls(), [2, 2, 2, 1, 1]);
    for query in [
        "filter[status]=closed",
        "filter[alias]=open",
        "filter[name]=Oak",
        "sort=status",
        "page[size]=3",
    ] {
        get(&format!("{path}?{query}")).await.assert_status(400);
    }
    assert_eq!(calls()[3], 2);
}

#[laravel::test]
async fn grouping_in_api_lists_uses_the_same_choices_as_open_api() {
    let app = staff_api(
        projects()
            .list(
                RecordList::new()
                    .groups((Project::status, Project::budget))
                    .default_group(Project::status)
                    .default_group_direction(Direction::Desc),
            )
            .api(|api: Api<Caller>| {
                api.lists(["summary"])
                    .modify_list_using("summary", |_, list| {
                        list.groups(["budget", "name"]).default_group("name")
                    })
            }),
    );
    app.scope(seed).await.unwrap();
    let path = "/api/staff/projects";
    let document = app
        .get("/api/staff/openapi.json")
        .token("member")
        .await
        .assert_ok()
        .json();
    let operation = &document["paths"][path]["get"];
    let schema = &parameters(operation)["groupBy"]["schema"];
    assert_eq!(schema["enum"], json!(["", "status", "-status"]));
    assert_eq!(schema["default"], "-status");
    let body = app
        .get(format!(
            "{path}?groupBy=-status&sort=name&fields[projects]=name"
        ))
        .token("member")
        .await
        .assert_ok()
        .json();
    let first = &body["data"][0];
    assert_eq!(first["attributes"], json!({"name":"Ash"}));
    assert_eq!(
        first["meta"]["group"],
        json!({"id":"status", "key":"open", "title":"open"})
    );
    assert!(jsonschema::is_valid(response_schema(operation), &body));
    let clear = app
        .get(format!("{path}?groupBy="))
        .token("member")
        .await
        .assert_ok()
        .json();
    assert!(clear["data"][0].get("meta").is_none());
    for (role, suffix) in [
        ("member", "?groupBy=budget"),
        ("manager", "/lists/summary?groupBy=name"),
        ("manager", "/lists/summary?groupBy=status"),
    ] {
        app.get(format!("{path}{suffix}"))
            .token(role)
            .await
            .assert_status(400)
            .assert_json_path("errors.0.source.parameter", "groupBy");
    }
}

#[laravel::test]
async fn grouping_overrides_can_select_but_not_redefine_the_sources_fixed_default() {
    let app = staff_api(
        projects()
            .list(
                RecordList::new().default_group(
                    Group::new("stage")
                        .column(Project::status)
                        .get_title_from_record_using(|_, _| "Source title"),
                ),
            )
            .api(
                Api::new()
                    .default_list(
                        RecordList::new()
                            .groups([Group::new("stage").column(Project::budget)])
                            .default_group(Group::new("stage").column(Project::name)),
                    )
                    .lists(["active", "summary"])
                    .modify_list_using("active", |_, list| list.without_default_group())
                    .modify_list_using("summary", |_, list| list.groups([]).default_group("stage")),
            ),
    );
    app.scope(seed).await.unwrap();
    let get = async |suffix: &str| {
        app.get(format!("/api/staff/projects{suffix}"))
            .token("manager")
            .await
    };
    for suffix in ["", "/lists/active?groupBy=stage"] {
        let response = get(suffix).await.assert_ok().json();
        assert_eq!(
            response["data"][0]["meta"]["group"],
            json!({"id":"stage","key":"closed","title":"Source title"})
        );
    }
    for suffix in ["/lists/active", "/lists/summary"] {
        let response = get(suffix).await.assert_ok().json();
        assert!(response["data"][0].get("meta").is_none());
    }
    get("/lists/summary?groupBy=stage").await.assert_status(400);
}

#[laravel::test]
async fn named_sorts_in_the_api_and_its_document_come_only_from_the_resource_list() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = calls.clone();
    let projects = projects()
        .attributes([Attribute::new(Project::name)
            .sortable(true)
            .searchable(true)])
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name),
                    TextColumn::new("priority").state("Normal").sortable(false),
                ])
                .sort_query("internal", |_, _: Builder<Project>, _| panic!("table only"))
        })
        .list(
            RecordList::new()
                .sort_query(
                    "priority",
                    move |caller: &Caller, query: Builder<Project>, direction| {
                        assert_eq!(caller.id, 1);
                        counter.fetch_add(1, Ordering::Relaxed);
                        query
                            .order_by(Project::status.expr().order(direction))
                            .order_by(Project::name.expr().order(direction))
                    },
                )
                .sort_query("blocked", |_, _: Builder<Project>, _| panic!("not allowed"))
                .sorts(["name", "priority"])
                .default_sort("priority")
                .default_sort_direction(Direction::Desc),
        )
        .api(true);
    let app = staff_api(projects);
    app.scope(seed).await.expect("seed projects");
    let path = "/api/staff/projects";
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let parameters = parameters(&document["paths"][path]["get"]);
    assert_eq!(
        parameters["sort"]["schema"]["enum"],
        json!(["priority", "-priority", "name", "-name"])
    );
    assert_eq!(parameters["sort"]["schema"]["default"], "-priority");
    assert_eq!(calls.load(Ordering::Relaxed), 0);
    for sort in ["internal", "blocked", "status"] {
        app.get(format!("{path}?sort={sort}"))
            .token("manager")
            .await
            .assert_status(400);
    }
    for (query, keys) in [
        ("searchTerm=Oak", vec!["8", "5", "1"]),
        ("sort=priority", vec!["4", "6", "3", "1", "5", "8"]),
        ("sort=-priority", vec!["8", "5", "1", "3", "6", "4"]),
    ] {
        let body = app
            .get(format!("{path}?{query}"))
            .token("manager")
            .await
            .assert_ok()
            .json();
        assert!(
            body["data"]
                .as_array()
                .unwrap()
                .iter()
                .map(|record| record["id"].as_str().unwrap())
                .eq(keys)
        );
    }
    assert_eq!(calls.load(Ordering::Relaxed), 3);
}

#[laravel::test]
async fn api_lists_and_their_document_select_attributes_for_the_current_caller() {
    let api = Api::new()
        .default_list(|caller: &Caller, list: RecordList<Caller>| {
            let field = if caller.role == "manager" {
                Project::name
            } else {
                Project::status
            };
            list.only([field])
        })
        .lists(["active"])
        .modify_list_using("active", |caller, list| {
            let field = if caller.role == "manager" {
                Project::status
            } else {
                Project::name
            };
            list.only([field])
        });
    let app = staff_api(projects().api(api));
    app.scope(seed).await.expect("seed projects");
    for (caller, default, active) in [("manager", "name", "status"), ("member", "status", "name")] {
        let document = app
            .get("/api/staff/openapi.json")
            .token(caller)
            .await
            .assert_ok()
            .json();
        for (path, field) in [
            ("/api/staff/projects", default),
            ("/api/staff/projects/lists/active", active),
        ] {
            let body = app.get(path).token(caller).await.assert_ok().json();
            let attributes = body["data"][0]["attributes"]
                .as_object()
                .expect("attributes");
            assert_eq!(attributes.keys().collect::<Vec<_>>(), [field]);
            let operation = &document["paths"][path]["get"];
            assert_eq!(
                parameters(operation)["fields[projects]"]["schema"]["items"]["enum"],
                json!([field])
            );
            jsonschema::validate(response_schema(operation), &body)
                .expect("matching response schema");
        }
    }
}

#[laravel::test]
async fn each_route_can_reset_its_overrides_without_changing_the_resource_or_other_panels() {
    let api = Api::new()
        .record_only(["budget", "name"])
        .only([Project::name, Project::status])
        .default_list(false)
        .default_list(|_: &Caller, list: RecordList<Caller>| list.only([]).paginated([1]))
        .modify_list_using("active", |_, list| list.only([]).paginated([5]))
        .modify_list_using("active", |_, list| list.only(["status"]))
        .lists(["active"]);
    let resource = Arc::new(projects().api(api.clone()));
    let registered = Arc::clone(&resource);
    let app = configure()
        .with_providers(|providers| {
            let panel = |id| Panel::new(id).api_middleware(Authenticate::via::<Tokens>());
            providers.add(panel("staff").resources([registered]));
            providers.add(
                panel("office").resources([projects().api(
                    api.without_record_only()
                        .default_list(true)
                        .without_modify_list_using("active"),
                )]),
            );
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    app.get("/api/staff/projects/1")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("data.attributes", json!({"name":"Oak"}));
    app.get("/api/staff/projects")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("meta.perPage", 1)
        .assert_json_path("data.0.attributes", json!({}));
    app.get("/api/staff/projects/lists/active")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("meta.perPage", 2)
        .assert_json_path("data.0.attributes", json!({"status":"open"}));
    app.get("/api/office/projects/1")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("data.attributes", json!({"name":"Oak", "status":"open"}));
    app.get("/api/office/projects")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("meta.perPage", 10)
        .assert_json_path("data.0.attributes", json!({"name":"Oak", "status":"open"}));
    app.get("/api/office/projects/lists/active")
        .token("manager")
        .await
        .assert_ok()
        .assert_json_path("data.0.attributes", json!({"name":"Ash", "status":"open"}));

    app.scope(async move || {
        let caller = Caller::new("manager");
        let page = resource.paginate(&caller).await.expect("default list");
        assert_eq!(page.per_page(), 10);
        assert_eq!(page.items()[0].attributes["budget"], 60);
        let page = resource
            .paginate(&caller)
            .list("active")
            .await
            .expect("named list");
        assert_eq!(page.items()[0].attributes["name"], "Ash");
    })
    .await;
}

fn assert_operation(panel: &str, path: &str, operation: &Value, expected: &Value) {
    let parameters = parameters(operation);
    let schema = response_schema(operation);
    let data = &schema["properties"]["data"];
    let record = data.get("items").unwrap_or(data);
    let slug = path.split('/').nth(3).expect("slug");
    let fields = format!("fields[{slug}]");
    let attributes = &record["properties"]["attributes"];
    assert_eq!(record["properties"]["type"]["const"], slug);
    assert_eq!(record["properties"]["id"]["type"], "string");
    assert_eq!(attributes["additionalProperties"], false);
    assert_eq!(
        json!(
            attributes["properties"]
                .as_object()
                .expect("properties")
                .keys()
                .collect::<Vec<_>>()
        ),
        expected["fields"]
    );
    assert_eq!(
        parameters[fields.as_str()]["schema"]["items"]["enum"],
        expected["fields"]
    );
    assert_eq!(parameters[fields.as_str()]["explode"], false);
    assert_eq!(parameters[fields.as_str()]["allowEmptyValue"], true);
    for status in ["400", "401", "403", "404", "406", "415", "default"] {
        assert_eq!(
            operation["responses"][status]["content"][MEDIA_TYPE]["schema"]["$ref"],
            "#/components/schemas/Errors"
        );
    }
    if expected.get("sizes").is_none() {
        assert_eq!(operation["operationId"], format!("{panel}.{slug}.show"));
        assert_eq!(parameters.len(), 2);
        assert_eq!(
            parameters["key"],
            &json!({"name":"key", "in":"path", "required":true, "schema":{"type":"string"}})
        );
        return;
    }
    let suffix = path
        .split_once("/lists/")
        .map_or_else(|| "index".to_owned(), |(_, name)| format!("lists.{name}"));
    assert_eq!(operation["operationId"], format!("{panel}.{slug}.{suffix}"));
    assert_eq!(schema["required"], json!(["data", "meta"]));
    assert_eq!(parameters["page[number]"]["schema"]["maximum"], u32::MAX);
    assert_eq!(
        parameters["page[size]"]["schema"]["enum"],
        expected["sizes"]
    );
    assert_eq!(
        parameters["page[size]"]["schema"]["default"],
        expected["defaultSize"]
    );
    let mut count = 3;
    if expected["search"] == true {
        assert_eq!(
            parameters["searchTerm"]["schema"],
            json!({"type":"string", "maxLength":1000})
        );
        count += 1;
    }
    for property in ["description", "enum"] {
        if let Some(fields) = expected[property].as_object() {
            for (name, value) in fields {
                assert_eq!(&attributes["properties"][name][property], value);
            }
        }
    }
    if let Some(filters) = expected["filters"].as_object() {
        for (name, options) in filters {
            assert_eq!(
                &parameters[format!("filter[{name}]").as_str()]["schema"]["enum"],
                options
            );
            count += 1;
        }
    }
    if let Some(constraints) = expected.get("queryBuilder") {
        let parameter = parameters["filter[queryBuilder]"];
        assert_eq!(
            parameter["content"]["application/json"]["schema"]["type"],
            "object"
        );
        assert_eq!(&parameter["x-constraints"], constraints);
        count += 1;
    }
    if let Some(sort) = expected.get("sort") {
        assert_eq!(&parameters["sort"]["schema"]["enum"], sort);
        assert_eq!(
            parameters["sort"]["schema"]["default"],
            expected["defaultSort"]
        );
        count += 1;
    }
    assert_eq!(parameters.len(), count);
}

#[laravel::test]
async fn the_document_describes_only_the_callers_api_without_querying_projects() {
    let app = project_apis();
    let queries = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&queries);
    app.scope(async move || {
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
    })
    .await;

    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../../conformance/openapi.json"))
            .expect("OpenAPI cases");
    for case in cases {
        let panel = case["panel"].as_str().expect("panel");
        let response = app
            .get(format!("/api/{panel}/openapi.json"))
            .header("Accept", "application/json")
            .token(case["caller"].as_str().expect("caller"))
            .await;
        assert_eq!(
            response.status().as_u16(),
            case["status"],
            "{case}: {}",
            response.text()
        );
        response
            .assert_header("content-type", "application/json")
            .assert_header_contains("cache-control", "no-store");
        if case["status"] != 200 {
            response.assert_json_path("errors.0.status", response.status().as_str());
            continue;
        }
        let document = response.json();
        assert_eq!(document["openapi"], "3.1.0");
        assert_eq!(document["info"]["title"], format!("{panel} API"));
        assert!(document.get("security").is_none());
        let paths = document["paths"].as_object().expect("paths");
        let expected = case["paths"].as_object().expect("expected paths");
        assert_eq!(paths.len(), expected.len());
        for (path, selection) in expected {
            assert_operation(panel, path, &paths[path]["get"], selection);
        }
    }
    assert_eq!(queries.load(Ordering::Relaxed), 0);
    app.get("/api/staff/projects")
        .token("manager")
        .await
        .assert_ok();
    assert!(queries.load(Ordering::Relaxed) > 0);
}

#[laravel::test]
async fn the_document_schemas_match_real_records_sparse_lists_and_errors() {
    let app = project_apis();
    app.scope(seed).await.expect("seed projects");
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    for path in ["projects/{key}", "projects", "projects/lists/active"] {
        let operation = &document["paths"][format!("/api/staff/{path}")]["get"];
        let validator =
            jsonschema::validator_for(response_schema(operation)).expect("response schema");
        let request = format!("/api/staff/{}", path.replace("{key}", "3"));
        let mut response = app.get(&request).token("manager").await.assert_ok().json();
        validator.validate(&response).expect("valid response");
        let data = &mut response["data"];
        let record = if data.is_array() { &mut data[0] } else { data };
        record["attributes"]["status"] = json!("unknown");
        assert!(!validator.is_valid(&response));
        let sparse = app
            .get(format!("{request}?fields[projects]="))
            .token("manager")
            .await
            .assert_ok()
            .json();
        validator.validate(&sparse).expect("valid sparse response");
    }
    let error = app
        .get("/api/staff/projects?sort=budget")
        .token("manager")
        .await
        .assert_status(400)
        .json();
    jsonschema::validate(&document["components"]["schemas"]["Errors"], &error)
        .expect("valid error");
}

#[laravel::test]
async fn publishing_the_document_and_publishing_reads_are_independent() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(Panel::new("staff").resources([projects().api(true)]));
            providers.add(Panel::new("office").open_api(true).open_api(false));
            providers.add(
                Panel::new("empty")
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .modify_open_api_using(|_, _| panic!("removed modifier"))
                    .without_modify_open_api_using(),
            );
            providers.add(
                Panel::new("directory")
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([projects(), projects().slug("disabled").api(false)]),
            );
        })
        .create();
    for path in [
        "staff/openapi.json",
        "office/openapi.json",
        "directory/projects",
    ] {
        app.get(format!("/api/{path}")).await.assert_not_found();
    }
    for panel in ["directory", "empty"] {
        app.get(format!("/api/{panel}/openapi.json"))
            .token("manager")
            .await
            .assert_ok()
            .assert_json_path("paths", json!({}));
    }
}

#[model(table = "projects")]
struct MappedProject {
    id: u64,
    #[column("name")]
    title: String,
    status: String,
    active: bool,
    budget: Option<i64>,
}

fn mapped_projects() -> Resource<MappedProject, Caller> {
    Resource::new(MappedProject::query)
        .slug("projects")
        .attributes([
            Attribute::new(MappedProject::title).sortable(true),
            Attribute::new("status"),
            Attribute::new(MappedProject::active),
            Attribute::new(MappedProject::budget),
        ])
        .list(
            RecordList::new()
                .filters((
                    SelectFilter::new("cost")
                        .attribute(MappedProject::budget)
                        .options(|caller: &Caller| {
                            if caller.role == "manager" {
                                vec![(10, "Low"), (20, "Medium")]
                            } else {
                                vec![]
                            }
                        }),
                    TextFilter::new("_invalid").attribute("title"),
                ))
                .default_sort("title")
                .default_sort_direction(Direction::Desc)
                .paginated(|caller: &Caller| {
                    if caller.role == "manager" {
                        [20, 10]
                    } else {
                        [5, 5]
                    }
                }),
        )
        .lists([("names", RecordList::new().only(["title"]))])
        .api(
            Api::new()
                .record(false)
                .lists(["names"])
                .attribute_schema("title", json!({"type":"number"}))
                .attribute_schema(
                    MappedProject::title,
                    json!({"type":"string", "description":"Title"}),
                )
                .attribute_schema(MappedProject::active, json!({"type":"integer"}))
                .without_attribute_schema("active")
                .attribute_schema("missing", json!({"type":"string"})),
        )
}

#[laravel::test]
async fn attribute_schemas_list_settings_and_document_modifications_are_local_to_the_caller() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .middleware(resolve_membership)
                    .resources([mapped_projects()])
                    .modify_open_api_using(|_, _| panic!("replaced modifier"))
                    .modify_open_api_using(|request, mut document| {
                        document["info"]["version"] = json!("2.0.0");
                        if request.extension::<Caller>().expect("verified caller").role == "manager"
                        {
                            document["security"] = json!([{"token": []}]);
                        }
                        document
                    }),
            );
        })
        .with_routing(|routing, _| {
            routing.api_prefix("/v2/{organization:slug}");
        })
        .create();
    for (caller, manager) in [("manager", true), ("staff", false)] {
        let document = app
            .get("/v2/7/staff/openapi.json")
            .token(caller)
            .await
            .assert_ok()
            .json();
        assert_eq!(document["info"]["version"], "2.0.0");
        assert_eq!(document.get("security").is_some(), manager);
        let paths = document["paths"].as_object().expect("paths");
        assert_eq!(paths.len(), 2);
        let index = &paths["/v2/{organization}/staff/projects"]["get"];
        let fields = &response_schema(index)["properties"]["data"]["items"]["properties"]["attributes"]
            ["properties"];
        assert_eq!(
            fields,
            &json!({
                "title":{"type":"string", "description":"Title"}, "status":{},
                "active":{"type":"boolean"}, "budget":{"type":["integer","null"]},
            })
        );
        let query = parameters(index);
        assert_eq!(query["organization"]["in"], "path");
        assert_eq!(query["sort"]["schema"]["default"], "-title");
        assert!(!query.contains_key("filter[_invalid]"));
        assert_eq!(query.contains_key("filter[cost]"), manager);
        if manager {
            assert_eq!(query["filter[cost]"]["schema"]["enum"], json!(["10", "20"]));
        }
        assert_eq!(
            query["page[size]"]["schema"]["enum"],
            if manager { json!([20, 10]) } else { json!([5]) }
        );
        let names = parameters(&paths["/v2/{organization}/staff/projects/lists/names"]["get"]);
        assert_eq!(
            names["fields[projects]"]["schema"]["items"]["enum"],
            json!(["title"])
        );
        assert!(!names.contains_key("filter[cost]"));
    }
}

#[laravel::test]
async fn the_document_uses_the_filter_binding_and_only_requestable_page_sizes() {
    let maximum = u64::from(u32::MAX);
    let oversized = maximum + 1;
    let resource = Resource::<_, Caller>::new(Project::query)
        .attributes([
            Attribute::new("id"),
            Attribute::new("active"),
            Attribute::new(Project::budget),
            Attribute::new(Project::name),
        ])
        .list(
            RecordList::new()
                .filters((
                    TextFilter::new("identifier").attribute("id"),
                    TextFilter::new(Project::active),
                    TextFilter::new("cost").attribute(Project::budget),
                    TextFilter::new("budget"),
                    TextFilter::new(Project::name).attribute("budget"),
                    SelectFilter::new("tier")
                        .attribute(Project::budget)
                        .options([(50, "Standard")]),
                ))
                .paginated([oversized, maximum, 2]),
        )
        .lists([("large", RecordList::new().paginated([oversized]))])
        .api(Api::new().lists(["large"]));
    let app = staff_api(resource);
    app.scope(seed).await.expect("seed projects");
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
    assert_eq!(
        query["filter[identifier]"]["schema"],
        json!({"type":"integer", "minimum":0, "maximum":u64::MAX})
    );
    assert_eq!(
        query["filter[cost]"]["schema"],
        json!({"type":"integer", "minimum":i64::MIN, "maximum":i64::MAX})
    );
    assert_eq!(query["filter[budget]"]["schema"], json!({"type":"string"}));
    assert_eq!(query["filter[name]"]["schema"], json!({"type":"string"}));
    assert_eq!(
        query["filter[tier]"]["schema"],
        json!({"type":"string", "enum":["50"]})
    );
    assert_eq!(
        query["page[size]"]["schema"],
        json!({"type":"integer", "enum":[maximum, 2]})
    );
    let large = parameters(&document["paths"]["/api/staff/projects/lists/large"]["get"]);
    assert!(!large.contains_key("page[size]"));
    assert_eq!(query["page[number]"]["schema"]["maximum"], u32::MAX);
    assert_eq!(large["page[number]"]["schema"]["maximum"], i32::MAX);

    let boolean =
        jsonschema::validator_for(&query["filter[active]"]["schema"]).expect("boolean schema");
    for value in ["true", "false", "0", "1", "2", "yes"] {
        let valid = matches!(value, "true" | "false" | "0" | "1");
        assert_eq!(boolean.is_valid(&json!(value)), valid);
        app.get(format!(
            "/api/staff/projects?filter[active]={value}&page[size]=2"
        ))
        .token("manager")
        .await
        .assert_status(if valid { 200 } else { 400 });
    }
    app.get(format!("/api/staff/projects?page[size]={oversized}"))
        .token("manager")
        .await
        .assert_status(400);
}

#[laravel::test]
async fn the_document_omits_select_keys_rejected_by_a_typed_filter_on_either_list() {
    let resource = Resource::<_, Caller>::new(Project::query)
        .attributes([Attribute::new(Project::budget)])
        .list(
            RecordList::new().filters((
                SelectFilter::new("budget")
                    .options([(json!("050"), "Padded"), (json!(50), "Standard")]),
                TextFilter::new("cost").attribute(Project::budget),
                TextFilter::new("tier").attribute(Project::budget),
            )),
        )
        .api(
            Api::new().default_list(
                RecordList::new().filters((
                    TextFilter::new(Project::budget),
                    SelectFilter::new("cost")
                        .attribute("budget")
                        .options([("050", "Padded"), ("50", "Standard")]),
                    SelectFilter::new("tier")
                        .attribute("budget")
                        .options([("050", "Padded")]),
                )),
            ),
        );
    let app = staff_api(resource);
    app.scope(seed).await.expect("seed projects");
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
    assert!(!query.contains_key("filter[tier]"));
    for name in ["budget", "cost"] {
        assert_eq!(
            query[format!("filter[{name}]").as_str()]["schema"]["enum"],
            json!(["50"])
        );
        for (key, status) in [("050", 400), ("50", 200)] {
            app.get(format!("/api/staff/projects?filter[{name}]={key}"))
                .token("manager")
                .await
                .assert_status(status);
        }
    }
}

#[laravel::test]
async fn hidden_groups_and_empty_selections_do_not_publish_attributes_or_query_controls() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([
                        projects().api(Api::new().only([])),
                        projects()
                            .slug("costs")
                            .attributes([AttributeGroup::new("finance")
                                .readable(|caller: &Caller| caller.role == "manager")
                                .attributes([Attribute::new(Project::budget).sortable(true)])])
                            .api(Api::new().attribute_schema("budget", json!({"minimum":0}))),
                    ]),
            );
        })
        .create();
    let document = app
        .get("/api/staff/openapi.json")
        .token("staff")
        .await
        .assert_ok()
        .json();
    for slug in ["projects", "costs"] {
        let list = &document["paths"][format!("/api/staff/{slug}")]["get"];
        assert_eq!(parameters(list).len(), 2);
        let record = &document["paths"][format!("/api/staff/{slug}/{{key}}")]["get"];
        assert_eq!(parameters(record).len(), 1);
        assert_eq!(
            response_schema(record)["properties"]["data"]["properties"]["attributes"]["properties"],
            json!({})
        );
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
                    .open_api(true)
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources([Resource::<_, Caller>::new(TypedProject::query)
                        .slug("projects")
                        .attributes([
                            Attribute::new(TypedProject::id).sortable(true),
                            Attribute::new(TypedProject::r#type),
                            Attribute::new(TypedProject::name_),
                        ])
                        .list(RecordList::new().filters([TextFilter::new(TypedProject::r#type)]))
                        .api(true)]),
            );
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
    assert!(!query.contains_key("fields[projects]"));
    assert_eq!(query["sort"]["schema"]["enum"], json!(["id", "-id"]));
    assert!(query.contains_key("filter[type]"));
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
        request.extensions_mut().insert(caller);
    }
    Ok(next.run(request).await)
}

#[laravel::test]
async fn a_named_list_can_be_the_only_route_and_use_membership_from_shared_middleware() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .open_api(true)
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
                        .api_from_extension(|api: Api<Membership>| api.lists(["active"]))
                        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])]),
            );
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let path = "/api/staff/projects/lists/active";
    app.get("/api/staff/openapi.json")
        .token("outsider")
        .await
        .assert_forbidden();
    let document = app
        .get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_ok()
        .json();
    assert_eq!(document["paths"].as_object().expect("paths").len(), 1);
    assert_eq!(
        document["paths"][path]["get"]["operationId"],
        "staff.projects.lists.active"
    );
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
                    .open_api(true)
                    .login::<Caller>()
                    .can_access_panel(true)
                    .email_verification()
                    .api_middleware(Authenticate::via::<Tokens>())
                    .resources(vec![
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
    app.get("/api/staff/openapi.json")
        .token("unverified")
        .await
        .assert_forbidden();
    app.get("/api/staff/openapi.json")
        .token("manager")
        .await
        .assert_status(500)
        .assert_exact_json(
            json!({"errors": [{"status": "500", "title": "Internal Server Error"}]}),
        );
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
    assert!(catch_unwind(|| Panel::new("bad/id").open_api(true)).is_err());
    assert!(
        catch_unwind(|| Panel::new("staff").resources([projects()
            .api(Api::new().attribute_schema(MappedProject::status, json!({"type":"string"})))]))
        .is_err()
    );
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

#[cfg(feature = "agents")]
async fn assistant(request: Request) -> laravel::Result<Response> {
    super::agent_tools::handle(request, "staff").await
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn offers_agent_tools_that_read_exactly_what_the_same_caller_reads_through_the_api() {
    let app = project_api_panels()
        .with_routing(|routing, _| {
            routing.web(|route| {
                route
                    .middleware(Authenticate::via::<Tokens>())
                    .group(|route| {
                        route.post("/assistant", assistant);
                    });
            });
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let cases: Value =
        serde_json::from_str(include_str!("../../../../conformance/agent-tools.json"))
            .expect("agent tool cases");
    let resources = json!({"projects":["read", "list"], "catalog":["read", "list"]});
    let ask = |caller: &str, input: Value| app.post("/assistant").token(caller).json(input);
    let names = |tools: &Value| -> Vec<String> {
        tools
            .as_array()
            .expect("tools")
            .iter()
            .map(|tool| tool["name"].as_str().expect("name").to_owned())
            .collect()
    };
    let keys = |schema: &Value| -> Vec<String> {
        schema["properties"]
            .as_object()
            .expect("properties")
            .keys()
            .cloned()
            .collect()
    };

    for case in cases["offered"].as_array().expect("offered") {
        assert_eq!(case["panel"], "staff");
        let caller = case["caller"].as_str().expect("caller");
        let body = ask(caller, json!({"resources":case["resources"]}))
            .await
            .assert_ok()
            .json();
        assert_eq!(json!(names(&body["tools"])), case["tools"], "{case}");
    }

    let offered = ask("manager", json!({"resources":resources}))
        .await
        .assert_ok()
        .json();
    for case in cases["arguments"].as_array().expect("arguments") {
        let tool = offered["tools"]
            .as_array()
            .expect("tools")
            .iter()
            .find(|tool| tool["name"] == case["tool"])
            .expect("offered tool");
        let schema = &tool["parameters"];
        assert_eq!(json!(keys(schema)), case["properties"], "{case}");
        for group in ["filter", "page"] {
            if let Some(expected) = case.get(group) {
                assert_eq!(
                    json!(keys(&schema["properties"][group])),
                    *expected,
                    "{case}"
                );
            }
        }
    }

    for case in cases["calls"].as_array().expect("calls") {
        let caller = case["caller"].as_str().unwrap_or("manager");
        let path = case["path"].as_str().expect("path");
        let result = ask(
            caller,
            json!({"resources":resources, "tool":case["tool"], "arguments":case["arguments"]}),
        )
        .await
        .assert_ok()
        .json();
        let expected = app
            .get(path)
            .token(caller)
            .header("Accept", MEDIA_TYPE)
            .await
            .json();
        assert_eq!(result["result"], expected, "{path}");
    }
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn tool_names_must_be_unique_and_tool_lists_must_have_valid_names() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .can_access_panel::<Caller>(|_: &Caller| true)
                    .resources([
                        projects()
                            .lists([("read", RecordList::new())])
                            .api(Api::new().lists(["read"])),
                        // Only managers may see this resource's tools.
                        projects()
                            .slug("projects_list")
                            .authorize_resource_using(|caller: &Caller| caller.role == "manager")
                            .api(true),
                        // Without routes, nothing else checks the list names.
                        projects()
                            .slug("drafts")
                            .lists([("bad.name", RecordList::new())])
                            .api(Api::new().lists(["bad.name"]))
                            .api(false),
                    ]),
            );
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route
                    .middleware(Authenticate::via::<Tokens>())
                    .group(|route| {
                        route.post("/assistant", assistant);
                    });
            });
        })
        .create();
    let ask = |caller: &'static str, resources: Value| {
        app.post("/assistant")
            .token(caller)
            .json(json!({"resources":resources}))
    };
    let offered = ask("member", json!({"projects":["list"]}))
        .await
        .assert_ok()
        .json();
    assert!(
        offered["tools"]
            .as_array()
            .expect("tools")
            .iter()
            .any(|tool| tool["name"] == "projects_list_read"),
        "{offered}"
    );
    let hidden = ask("member", json!({"projects_list":["read"]}))
        .await
        .assert_ok()
        .json();
    assert_eq!(hidden["tools"], json!([]), "{hidden}");
    // A member sees only one of the colliding tools, and the configuration still fails.
    for (caller, resources, message) in [
        (
            "member",
            json!({"projects":["list"], "projects_list":["read"]}),
            "the agent tool name [projects_list_read] is already in use",
        ),
        (
            "manager",
            json!({"projects":["list"], "projects_list":["read"]}),
            "the agent tool name [projects_list_read] is already in use",
        ),
        (
            "manager",
            json!({"drafts":["list"]}),
            "invalid API list name [bad.name] on resource [drafts]",
        ),
    ] {
        let response = ask(caller, resources).await;
        response.assert_status(500);
        assert!(response.text().contains(message), "{}", response.text());
    }
}

#[cfg(feature = "agents")]
static PANEL_OPEN: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(true);

#[cfg(feature = "agents")]
async fn revoking_assistant(request: Request) -> laravel::Result<Response> {
    super::agent_tools::handle_with(request, "staff", || {
        PANEL_OPEN.store(false, Ordering::SeqCst);
    })
    .await
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn a_pageless_tool_call_is_refused_once_panel_access_is_revoked() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .can_access_panel::<Caller>(|_: &Caller| PANEL_OPEN.load(Ordering::SeqCst))
                    .resources([projects().api(true)]),
            );
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route
                    .middleware(Authenticate::via::<Tokens>())
                    .group(|route| {
                        route.post("/assistant", assistant);
                        route.post("/revoking-assistant", revoking_assistant);
                    });
            });
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let input = json!({"resources":{"projects":["list"]}, "tool":"projects_list"});
    let allowed = app
        .post("/assistant")
        .token("manager")
        .json(input.clone())
        .await
        .assert_ok()
        .json();
    assert!(allowed["result"]["data"].is_array(), "{allowed}");

    let revoked = app
        .post("/revoking-assistant")
        .token("manager")
        .json(input.clone())
        .await
        .assert_ok()
        .json();
    assert_eq!(revoked["tools"][0]["name"], "projects_list");
    assert_eq!(revoked["result"]["errors"][0]["status"], "403", "{revoked}");
    assert!(revoked["result"].get("data").is_none(), "{revoked}");
    app.post("/assistant")
        .token("manager")
        .json(input)
        .await
        .assert_status(403);
}

#[cfg(feature = "agents")]
static REFUSING: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);

#[cfg(feature = "agents")]
async fn refusing_assistant(request: Request) -> laravel::Result<Response> {
    super::agent_tools::handle_with(request, "staff", || {
        REFUSING.store(true, Ordering::SeqCst);
    })
    .await
}

#[cfg(feature = "agents")]
#[middleware]
async fn refuse_when_closed(request: Request, next: Next) -> Response {
    if REFUSING.load(Ordering::SeqCst) {
        return Response::new("Closed").with_status(429);
    }
    next.run(request).await
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn panel_middleware_that_refuses_the_request_stops_a_pageless_tool_call() {
    let app = configure()
        .with_providers(|providers| {
            providers.add(
                Panel::new("staff")
                    .middleware(refuse_when_closed)
                    .can_access_panel::<Caller>(|_: &Caller| true)
                    .resources([projects().api(true)]),
            );
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route
                    .middleware(Authenticate::via::<Tokens>())
                    .group(|route| {
                        route.post("/assistant", assistant);
                        route.post("/refusing-assistant", refusing_assistant);
                    });
            });
        })
        .create();
    app.scope(seed).await.expect("seed projects");
    let input = json!({"resources":{"projects":["list"]}, "tool":"projects_list"});
    let allowed = app
        .post("/assistant")
        .token("manager")
        .json(input.clone())
        .await
        .assert_ok()
        .json();
    assert!(allowed["result"]["data"].is_array(), "{allowed}");

    let refused = app
        .post("/refusing-assistant")
        .token("manager")
        .json(input)
        .await
        .assert_ok()
        .json();
    assert_eq!(refused["tools"][0]["name"], "projects_list");
    assert_eq!(refused["result"]["errors"][0]["status"], "429", "{refused}");
    assert!(refused["result"].get("data").is_none(), "{refused}");
}

#[laravel::test]
async fn a_multiple_select_filter_reads_each_choice_of_a_repeated_api_parameter() {
    let resource = projects()
        .list(RecordList::new().filters([
            SelectFilter::new(Project::status).multiple(true).options([
                ("open", "Open"),
                ("closed", "Closed"),
                ("draft", "Draft"),
            ]),
        ]))
        .api(Api::new());
    let app = staff_api(resource);
    app.scope(seed).await.expect("seed projects");
    let get = async |path: &str| app.get(path).token("manager").await;
    let document = get("/api/staff/openapi.json").await.assert_ok().json();
    let query = parameters(&document["paths"]["/api/staff/projects"]["get"]);
    assert_eq!(
        *query["filter[status][]"],
        json!({"name": "filter[status][]", "in": "query", "schema": {"type": "array", "items": {"type": "string", "enum": ["open", "closed", "draft"]}}})
    );
    let closed = get("/api/staff/projects?filter[status][]=closed&filter[status][]=draft")
        .await
        .assert_ok()
        .json();
    let ids: Vec<_> = closed["data"]
        .as_array()
        .unwrap()
        .iter()
        .map(|project| project["id"].clone())
        .collect();
    assert_eq!(ids, [json!("4")]);
    for query in ["filter[status]=closed", "filter[status][]=archived"] {
        get(&format!("/api/staff/projects?{query}"))
            .await
            .assert_status(400);
    }
}
