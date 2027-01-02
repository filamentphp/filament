//! Reads and actions on registered resources from panel requests and trusted application code.

#[path = "resources/accepted.rs"]
mod accepted;
#[cfg(feature = "agents")]
use crate::agent_tools;
#[path = "resources/api.rs"]
mod api;
#[path = "resources/approvals.rs"]
mod approvals;
#[path = "resources/bulk.rs"]
mod bulk;
#[path = "resources/checkbox_column.rs"]
mod checkbox_column;
use crate::common;
#[path = "resources/create.rs"]
mod create;
#[path = "resources/data_sources.rs"]
mod data_sources;
#[path = "resources/delete_bulk.rs"]
mod delete_bulk;
#[path = "resources/display.rs"]
mod display;
#[path = "resources/edit.rs"]
mod edit;
#[path = "resources/global_search.rs"]
mod global_search;
#[path = "resources/pages.rs"]
mod pages;
#[path = "resources/receipts.rs"]
mod receipts;
#[path = "resources/select_column.rs"]
mod select_column;
#[path = "resources/view.rs"]
mod view;

use std::collections::BTreeMap;
use std::panic::catch_unwind;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::{
    Action, ActionApi, ActionReceipt, ActionReceipts, ResultContext, StaleRecord,
};
use filament::expression::state;
use filament::forms::{
    Checkbox, Radio, Repeater, Select, SelectOption, TextInput, Textarea, Toggle,
};
use filament::query_builder::{Constraint, Operator, TextConstraint};
use filament::resources::filters::{
    BaseFilter, Filter, Indicator, QueryBuilder, SelectFilter, TextFilter,
};
use filament::resources::{
    Attribute, AttributeGroup, AttributeName, Record, RecordList, RecordPage, RegisteredResource,
    Resource,
};
use filament::schemas::{Component, EmptyState, Method, Modal, Section, Text};
use filament::tables::{Column, Group, PaginationMode, Records, Table, TextColumn};
use filament::testing::{acting_as, page};
use filament::{Color, Context, Page, Panel, Schema, Subject};
use laravel::OrAbort;
use laravel::auth;
use laravel::config::database::ConnectionConfig;
use laravel::db::{self, Builder, Decode, Direction, Row, values};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{Changes, Hooks, Users, model};
use laravel::str::{Uuid, uuid};
use laravel::testing::prelude::*;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

db::migrations!(fn migrations = "tests/fixtures/resources");

#[model(hooks)]
struct Project {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    active: bool,
    name: String,
    status: String,
    budget: i64,
}

impl Hooks for Project {
    // The database rejects the update for a reason other than its data.
    async fn updating(&mut self, _: &Changes<Self>) -> laravel::Result<()> {
        if self.name == "Broken" {
            db::table("projects").update(values! {missing: true}).await?;
        }
        Ok(())
    }
}

#[derive(Clone)]
struct Access {
    tenant: i64,
    manager: bool,
    blocked: bool,
}

impl Access {
    fn from_case(case: &Value) -> Self {
        Self {
            tenant: case["tenant"].as_i64().expect("tenant"),
            manager: case["manager"] == true,
            blocked: case["blocked"] == true,
        }
    }
}

struct ProjectPolicy;

#[auth::policy]
impl ProjectPolicy {
    fn view_any(access: &Access) -> auth::Access {
        if access.blocked {
            auth::Access::deny_as_not_found()
        } else {
            auth::Access::allow()
        }
    }

    fn view(access: &Access, record: &Project) -> auth::Access {
        if access.manager || record.status != "closed" {
            auth::Access::allow()
        } else {
            auth::Access::deny("Managers only.")
        }
    }
}

fn panels() -> BTreeMap<&'static str, Panel> {
    let staff = Resource::new(Project::query)
        .modify_query_using(|access: &Access, query| {
            query.filter(Project::organization_id.eq(access.tenant))
        })
        .authorize_resource_using(ProjectPolicy::view_any)
        .authorize_record_using(ProjectPolicy::view)
        .attributes([
            Attribute::new("name").sortable(true).into(),
            Attribute::new("status").into(),
            AttributeGroup::new("financials")
                .readable(|access: &Access| access.manager)
                .attributes([Attribute::new("budget").sortable(true)]),
        ])
        .list(RecordList::new().filters((
            TextFilter::new("budget"),
            SelectFilter::new("status").options([("open", "Open"), ("closed", "Closed")]),
        )))
        .lists([
            (
                "summary",
                RecordList::new()
                    .paginated([10, 2])
                    .default_pagination_page_option(2),
            ),
            (
                "active",
                RecordList::new()
                    .filter(Project::active.eq(true))
                    .only(["name", "status"])
                    .default_sort("name")
                    .paginated([2, 5]),
            ),
            (
                "open",
                RecordList::new()
                    .filter(Project::status.eq("open"))
                    .filters(|_: &Access, mut filters: Vec<_>| {
                        filters.push(TextFilter::new("cost").attribute("budget").into());
                        filters
                    }),
            ),
        ]);
    let customer = Resource::new(Project::query)
        .modify_query_using(|access: &Access, query| {
            query
                .filter(Project::organization_id.eq(access.tenant))
                .filter(Project::status.eq("open"))
        })
        .attributes([Attribute::new("name")]);

    BTreeMap::from([
        ("staff", Panel::new("staff").pages([]).resources([staff])),
        (
            "customer",
            Panel::new("customer").pages([]).resources([customer]),
        ),
    ])
}

async fn paginate(
    projects: &Resource<Project, Access>,
    access: &Access,
    options: &Value,
) -> laravel::Result<RecordPage<u64>> {
    let mut query = projects.paginate(access);
    if let Some(list) = options["list"].as_str() {
        query = query.list(list);
    }
    if let Some(filters) = options["filters"].as_object() {
        for (name, value) in filters {
            query = query.filter(name, value.clone());
        }
    }
    if let Some(sort) = options["sort"].as_str() {
        query = query.sort(sort);
    }
    if let Some(direction) = options["direction"].as_str() {
        query = query.direction(direction.parse()?);
    }
    if let Some(page) = options.get("page") {
        query = query.page(serde_json::from_value(page.clone())?);
    }
    if let Some(size) = options.get("perPage") {
        query = query.per_page(serde_json::from_value(size.clone())?);
    }
    query.await
}

async fn seed() -> laravel::Result<Value> {
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/reads.json"))?;
    let rows = cases["projects"]
        .as_array()
        .expect("projects")
        .iter()
        .map(|project| {
            values! {
                id: project["id"].as_u64().expect("key"),
                organization_id: project["organization_id"].as_i64().expect("tenant"),
                active: project["active"].as_bool().expect("active"),
                name: project["name"].as_str().expect("name"),
                status: project["status"].as_str().expect("status"),
                budget: project["budget"].as_i64().expect("budget"),
            }
        })
        .collect::<Vec<_>>();
    db::table("projects").insert(rows).await?;
    Ok(cases)
}

#[model]
#[derive(Default, auth::Authenticatable)]
struct User {
    id: i64,
    name: String,
    email: String,
    organization_id: i64,
    editor: bool,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

fn editor() -> User {
    User {
        id: 1,
        email: "editor@example.com".to_owned(),
        organization_id: 7,
        editor: true,
        ..User::default()
    }
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct SharedAction {
    name: String,
    default_limit: usize,
    quick_limit: usize,
    input: String,
    saved: String,
    reserved: String,
    error: String,
}

fn shared_action() -> SharedAction {
    serde_json::from_str(include_str!("../../../conformance/shared-actions.json")).unwrap()
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Rename {
    name: String,
}

async fn rename_project(
    user: &User,
    mut project: Project,
    input: Rename,
) -> laravel::Result<Project> {
    if !user.editor {
        return Err(laravel::abort(403));
    }
    let name = input.name.trim();
    if name.eq_ignore_ascii_case("admin") {
        return Err(InvalidInput::new()
            .with("name", "Choose another name.")
            .into());
    }
    project.update().name(name).await?;
    Ok(project)
}

fn scoped_projects() -> Resource<Project, User> {
    Resource::new(Project::query).modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
}

#[laravel::test]
async fn record_actions_reject_the_same_key_on_another_connection() {
    let inspect = Action::new("inspect")
        .record_handler(async |_: &User, project: Project| Ok::<_, laravel::Error>(project.name));
    let archive = Action::new("archive")
        .retryable(true)
        .record_handler(archive_project)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true);
    let edit = filament::actions::EditAction::new();
    let registered = Arc::new(
        scoped_projects()
            .form([TextInput::new(Project::name)])
            .actions([&inspect, &archive, &edit]),
    );
    let table = |name: &str, query| {
        Table::new()
            .key(name)
            .query(query)
            .columns([TextColumn::new(Project::name)])
            .record_actions([
                inspect.for_subject(&registered).unwrap(),
                archive.for_subject(&registered).unwrap(),
                registered.action("edit").unwrap(),
            ])
    };
    let app = common::without_test_transaction([Panel::new("admin")
        .resources([Arc::clone(&registered)])
        .pages([Page::new("settings").content([
            table("primary", Project::query()),
            table("archive", Project::query().connection("organization")),
        ])])])
    .with_env("DATABASE_URL", "sqlite::memory:")
    .with_auth(|auth, _| {
        auth.session::<Users<User>>();
    })
    .with_config(|config, _| {
        config.database.connections.insert(
            "organization".to_owned(),
            ConnectionConfig::new("sqlite::memory:"),
        );
    })
    .with_migrations(migrations())
    .create();
    app.scope(async || {
        db::migrate().await?;
        seed().await?;
        seed_organization().await?;
        db::default_connection()?
            .transaction(ActionReceipts::migrate)
            .await?;
        let user = editor();
        let call = |table: &str, action: &str, method: &str, arguments: Value| {
            app.post(common::PAGE).acting_as(&user).json(json!({
                "component": common::record_action_component(table, "1", action),
                "method": method, "table": {"component": table, "key": "1"}, "arguments": arguments
            }))
        };
        call("archive", "inspect", "action", json!({}))
            .await
            .assert_not_found();
        call(
            "archive",
            "edit",
            "prepareSurface",
            json!({"surface":"modal"}),
        )
        .await
        .assert_not_found();
        let receipt = json!({"requestId":"primary"});
        call("primary", "archive", "action", receipt.clone())
            .await
            .assert_ok();
        call("primary", "archive", "actionResult", receipt.clone())
            .await
            .assert_ok();
        call("archive", "archive", "actionResult", receipt)
            .await
            .assert_not_found();
        call("archive", "archive", "action", json!({"requestId":"other"}))
            .await
            .assert_not_found();
        assert_eq!(db::table("filament_action_receipts").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

async fn seed_organization() -> laravel::Result<()> {
    let connection = db::connection("organization")?;
    connection
        .schema()
        .create("projects", |table| {
            table.id();
            table.big_integer("organization_id");
            table.boolean("active");
            table.string("name");
            table.string("status");
            table.big_integer("budget");
        })
        .await?;
    connection
        .table("projects")
        .insert(values! {
            id: 1_u64,
            organization_id: 7_i64,
            active: true,
            name: "Oak",
            status: "open",
            budget: 60_i64,
        })
        .await?;
    Ok(())
}

#[laravel::test]
async fn checked_actions_lock_and_write_on_the_scoped_query_connection() {
    let app = common::configure([])
        .with_config(|config, _| {
            config.database.connections.insert(
                "organization".to_owned(),
                ConnectionConfig::new("sqlite::memory:"),
            );
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        seed_organization().await?;
        let rename = Action::new("rename")
            .handler(async |user: &User, project: Project, input: Rename| {
                assert!(db::connection("organization")?.in_transaction());
                rename_project(user, project, input).await
            })
            .requires_read_identifier(true);
        let projects = Resource::new(|| Project::query().connection("organization"))
            .modify_query_using(|user: &User, query| {
                query.filter(Project::organization_id.eq(user.organization_id))
            })
            .read_identifier_using(|project| project.name.clone())
            .actions([&rename]);
        let user = editor();
        let identifier = projects
            .find(&user, 1)
            .await?
            .unwrap()
            .read_identifier
            .unwrap();
        let default = scoped_projects().read_identifier_using(|project| project.name.clone());
        let other = default
            .find(&user, 1)
            .await?
            .unwrap()
            .read_identifier
            .unwrap();
        assert_ne!(other, identifier);
        let input = Rename {
            name: "Birch".to_owned(),
        };
        rename
            .run_with_read_identifier(&projects, &user, 1, input, &identifier)
            .await?;
        assert_eq!(Project::find_or_fail(1).await?.name, "Oak");
        let project = Project::query()
            .connection("organization")
            .find_or_fail(1)
            .await?;
        assert_eq!(project.name, "Birch");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the modal and direct calls continue from the shared HTTP cases"
)]
async fn api_actions_share_the_handler_and_check_every_supplied_identifier() {
    let action = |name: &str| {
        Action::new(name)
            .schema([TextInput::new("name").required(true).max_length(80)])
            .handler(rename_project)
    };
    let private = action("private").api(true).api(false);
    let reject = Action::new("reject")
        .schema([TextInput::new("name").required(true)])
        .handler(
            async |user: &User, project: Project, input: Rename| -> laravel::Result<()> {
                rename_project(user, project, input).await?;
                Err(InvalidInput::new().with("name", "Already taken.").into())
            },
        )
        .api(true);
    let optional = action("optional").api(
        ActionApi::new()
            .result_using(|_, _: &Project| panic!("removed projection"))
            .input([("name", "name")])
            .without_result_using(),
    );
    let reset = action("reset").api(
        ActionApi::new()
            .result_using(|_, project: &Project| Ok(json!({"name": project.name})))
            .input_using(|_, _| async { panic!("removed input mapper") })
            .without_input(),
    );
    let rename = action("rename").requires_read_identifier(true).api(
        ActionApi::new()
            .input([("display_name", "name")])
            .result_using(|_, project: &Project| Ok(json!({"name":project.name})))
            .result_schema(json!({
                "type": "object",
                "properties": {"name": {"type": "string"}},
                "required": ["name"],
            })),
    );
    let calls = Arc::new(AtomicUsize::new(0));
    let projections = Arc::clone(&calls);
    let independent = Action::new("independent")
        .before(|_| async { panic!("UI hook") })
        .handler(rename_project)
        .api(
            ActionApi::new()
                .input_using(|_, input| async move {
                    let name = input
                        .get("label")
                        .and_then(Value::as_str)
                        .ok_or_else(|| InvalidInput::new().with("label", "Required."))?;
                    Ok(Rename {
                        name: name.to_owned(),
                    })
                })
                .result_using(move |context, project: &Project| {
                    projections.fetch_add(1, Ordering::SeqCst);
                    match project.name.as_str() {
                        "Failed" => context.failure("Failed")?,
                        "Partial" => context.partial_success("Partial")?,
                        "Unknown" => context.unknown("Unknown")?,
                        _ => return Err(InvalidInput::new().with("name", "Private").into()),
                    }
                    Ok(Value::Null)
                }),
        );
    let original_resource = Arc::new(scoped_projects().actions([&rename]));
    let replacement = rename
        .for_subject(&original_resource)
        .unwrap()
        .key("replacement")
        .handler(rename_project);
    let projects = Arc::new(
        scoped_projects()
            .attributes(Vec::<Attribute<_>>::new())
            .api(true)
            .read_identifier_using(|project| project.name.clone())
            .actions([
                &private,
                &reject,
                &optional,
                &rename,
                &independent,
                &reset,
                &replacement,
            ]),
    );
    let button = rename
        .for_subject(&projects)
        .unwrap()
        .subject(
            Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(1).await }),
        )
        .after(|context| async move { context.partial_success("Saved. Receipt not sent.") });
    let panel = Panel::new("studio")
        .resources([Arc::clone(&projects)])
        .pages([Page::new("edit").content([button])])
        .open_api(true);
    let staff = Panel::new("staff").resources([Arc::clone(&projects)]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
            providers.add(staff);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let user = editor();
        let url = "/api/studio/projects/1";
        let read = async || {
            let body = app.get(url).acting_as(&user).await.assert_ok().json();
            body["data"]["meta"]["readIdentifier"].clone()
        };
        let original = read().await;
        assert!(original.is_string());
        let direct = projects
            .find(&user, 1)
            .await?
            .unwrap()
            .read_identifier
            .unwrap();
        let other = User { id: 12, ..editor() };
        assert!(
            optional
                .run_with_read_identifier(
                    &projects,
                    &other,
                    1,
                    Rename {
                        name: "Wrong".to_owned()
                    },
                    &direct,
                )
                .await
                .unwrap_err()
                .is::<StaleRecord>()
        );
        let page = app
            .get("/studio/edit")
            .acting_as(&user)
            .header("X-Inertia", "true")
            .await
            .assert_ok()
            .json();
        assert_eq!(
            page["props"]["page"]["schema"][0]["props"]["arguments"]["readIdentifier"],
            original
        );
        let post = async |user: &User, action: &str, meta: Value| {
            app.post(format!("{url}/actions/{action}"))
                .acting_as(user)
                .header("Content-Type", "application/vnd.api+json")
                .header("Accept", "application/vnd.api+json")
                .body(json!({"meta": meta}).to_string())
                .await
        };
        let staff = app
            .get("/api/staff/projects/1")
            .acting_as(&user)
            .await
            .assert_ok()
            .json();
        let foreign = &staff["data"]["meta"]["readIdentifier"];
        assert!(foreign.is_string());
        post(
            &user,
            "optional",
            json!({"input":{"name":"Wrong"},"readIdentifier":foreign}),
        )
        .await
        .assert_status(409);
        let rejected = post(&user, "reject", json!({"input":{"name":"Rolled back"}}))
            .await
            .assert_status(422)
            .json();
        assert_eq!(rejected["meta"]["outcome"], "rejected");
        assert_eq!(
            rejected["errors"][0]["source"]["pointer"],
            "/meta/input/name"
        );
        assert_eq!(Project::find_or_fail(1).await?.name, "Oak");
        let unexpected = json!({"input":{"name":"Unexpected"},"readIdentifier": original});
        post(&user, "replacement", unexpected.clone())
            .await
            .assert_status(404);
        let rejected = post(&user, "rename", unexpected)
            .await
            .assert_status(422)
            .json();
        assert_eq!(rejected["meta"]["outcome"], "rejected");
        assert!(rejected["errors"][0].get("source").is_none());
        let mut saved = json!("Oak");
        let document = app
            .get("/api/studio/openapi.json")
            .acting_as(&user)
            .await
            .assert_ok()
            .json();
        let descriptions: Map<String, Value> = serde_json::from_str(include_str!(
            "../../../conformance/action-descriptions.json"
        ))?;
        for (path, expected) in descriptions {
            let operation = &document["paths"][&path]["post"];
            let meta = &request_schema(operation)["properties"]["meta"];
            assert_eq!(meta["required"], expected["meta"], "{path}");
            assert_eq!(meta["properties"]["input"], expected["input"], "{path}");
            let result = &response_schema(operation, 200)["properties"]["meta"]["properties"];
            assert_eq!(
                result.get("result").unwrap_or(&Value::Null),
                &expected["result"],
                "{path}"
            );
        }
        let cases: Vec<Value> =
            serde_json::from_str(include_str!("../../../conformance/api-actions.json"))?;
        for case in cases {
            let mut meta = json!({"input":case.get("input").cloned().unwrap_or_else(||json!({}))});
            if let Some(identifier) = case["identifier"].as_str() {
                meta["readIdentifier"] = match identifier {
                    "current" => read().await,
                    "original" => original.clone(),
                    _ => json!(identifier),
                };
            }
            let action = case["action"].as_str().unwrap();
            let status = u16::try_from(case["status"].as_u64().unwrap()).unwrap();
            let response = post(&user, action, meta.clone()).await;
            response.assert_status(status);
            let operation = &document["paths"]
                [format!("/api/studio/projects/{{key}}/actions/{action}")]["post"];
            if !operation.is_null() {
                assert_eq!(
                    is_valid(&document, request_schema(operation), &json!({"meta": meta})),
                    case.get("described")
                        .is_none_or(|described| described == true),
                    "{case}"
                );
                let schema = response_schema(operation, status);
                assert!(is_valid(&document, schema, &response.json()), "{case}");
            }
            if case.get("outcome").is_some() {
                let body = response.json();
                assert_eq!(body["meta"]["outcome"], case["outcome"]);
                assert_eq!(body["meta"]["result"], case["result"]);
                assert!(body.get("data").is_none());
                if let Some(pointer) = case.get("pointer") {
                    assert_eq!(body["errors"][0]["source"]["pointer"], *pointer);
                }
            }
            if let Some(name) = case.get("saved") {
                saved = name.clone();
            }
            assert_eq!(saved, Project::find_or_fail(1).await?.name);
        }
        let submit = async |identifier: Value| {
            let arguments = json!({
                "surface": "modal", "key": "modal", "mount": {"readIdentifier": identifier},
                "request": common::call("form", "submit", json!({}), json!({"name":"Panel"}))
            });
            app.post("/studio/edit")
                .acting_as(&user)
                .json(common::call("rename", "applySurface", arguments, json!({})))
                .await
        };
        submit(original.clone()).await.assert_ok();
        assert_eq!(Project::find_or_fail(1).await?.name, "Winter");
        let feedback = submit(read().await).await.assert_ok().json();
        assert_eq!(feedback["result"]["outcome"], "partialSuccess");
        assert_eq!(feedback["result"]["message"], "Saved. Receipt not sent.");
        assert_eq!(Project::find_or_fail(1).await?.name, "Panel");
        let input = || Rename {
            name: "Import".to_owned(),
        };
        assert!(
            rename
                .run(&projects, &user, 1, input())
                .await
                .unwrap_err()
                .is::<StaleRecord>()
        );
        assert!(
            optional
                .run_with_read_identifier(&projects, &user, 1, input(), &direct)
                .await
                .unwrap_err()
                .is::<StaleRecord>()
        );
        let current = projects
            .find(&user, 1)
            .await?
            .unwrap()
            .read_identifier
            .unwrap();
        let saved: Project = rename
            .run_with_read_identifier(&projects, &user, 1, input(), &current)
            .await?;
        assert_eq!(saved.name, "Import");
        let viewer = User {
            editor: false,
            ..editor()
        };
        post(&viewer, "optional", json!({"input":{"name":"Denied"}}))
            .await
            .assert_status(403);
        let outsider = User {
            organization_id: 9,
            ..editor()
        };
        post(&outsider, "optional", json!({"input":{"name":"Denied"}}))
            .await
            .assert_status(404);
        post(&user, "optional", json!({"input":{}}))
            .await
            .assert_status(422);
        post(&user, "independent", json!({"input":{}}))
            .await
            .assert_status(422);
        for (label, outcome) in [
            ("Failed", "failure"),
            ("Partial", "partialSuccess"),
            ("Unknown", "unknown"),
        ] {
            let body = post(&user, "independent", json!({"input":{"label":label}}))
                .await
                .assert_ok()
                .json();
            assert_eq!(body["meta"], json!({"outcome":outcome,"message":label}));
        }
        let committed = json!({"input":{"label":"Committed"},"readIdentifier": read().await});
        let body = post(&user, "independent", committed)
            .await
            .assert_status(500)
            .json();
        assert_eq!(body["meta"], json!({"outcome":"unknown"}));
        assert_eq!(calls.load(Ordering::SeqCst), 4);
        assert_eq!(Project::find_or_fail(1).await?.name, "Committed");
        let reset = post(&user, "reset", json!({"input":{"name":"Restored"}}))
            .await
            .assert_ok()
            .json();
        assert_eq!(reset["meta"]["result"], json!({"name":"Restored"}));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

async fn echo_input(_: &User, _: Project, input: Value) -> laravel::Result<Value> {
    Ok(input)
}

fn studio_api(projects: Resource<Project, User>) -> Application {
    common::configure([])
        .with_providers(|providers| {
            providers.add(Panel::new("studio").resources([projects]).open_api(true));
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create()
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the shared case declares every kind of field the document describes"
)]
async fn inferred_input_describes_the_fixed_settings_of_each_kind_of_field() {
    let configure = Action::new("configure")
        .schema([
            Component::from(
                TextInput::new("seats")
                    .integer()
                    .min_value(1)
                    .max_value(50)
                    .required(true),
            ),
            TextInput::new("rate").numeric().min_value(0).into(),
            TextInput::new("contact").email().max_length(120).into(),
            TextInput::new("website").url().into(),
            TextInput::new("code").length(4).required(true).into(),
            TextInput::new("title")
                .required(true)
                .default("Untitled")
                .into(),
            Textarea::new("summary")
                .min_length(3)
                .max_length(20)
                .required(true)
                .default("Draft")
                .into(),
            Textarea::new("remarks").min_length(2).max_length(5).into(),
            Select::new("status")
                .options([
                    ("open", "Open"),
                    ("closed", "Closed"),
                    ("archived", "Archived"),
                ])
                .disable_option_when(async |_, value, _| Ok(value == "archived"))
                .required(true)
                .into(),
            Select::new("region")
                .options(|_: Context| async {
                    Ok(vec![
                        SelectOption::new("north", "North"),
                        SelectOption::new("south", "South"),
                    ])
                })
                .into(),
            Select::new("layout")
                .options([("grid", "Grid"), ("list", "List")])
                .multiple(|_: Context| async { Ok(false) })
                .into(),
            Select::new("tags")
                .options([("design", "Design"), ("build", "Build")])
                .multiple(true)
                .into(),
            Select::new("reviewers")
                .options([("ana", "Ana"), ("ben", "Ben"), ("cy", "Cy")])
                .multiple(true)
                .max_items(2)
                .required(true)
                .into(),
            Select::new("pair")
                .options([("x", "X"), ("y", "Y"), ("z", "Z")])
                .multiple(true)
                .min_items(2)
                .into(),
            Radio::new("priority")
                .options([("low", "Low"), ("high", "High")])
                .into(),
            Toggle::new("billable").into(),
            Checkbox::new("notify").required(true).into(),
            TextInput::new("nickname")
                .required(|_: Context| async { Ok(true) })
                .into(),
            TextInput::new("owner").disabled(true).into(),
            TextInput::new("notes").submitted(false).into(),
            TextInput::new("alias").hidden(true).required(true).into(),
            TextInput::new("budget")
                .numeric()
                .max_value(|context: Context| async move {
                    let project = context.subject::<Project>()?.expect("the record");
                    Ok(Some(f64::from(u32::try_from(project.id)?)))
                })
                .into(),
        ])
        .handler(echo_input)
        .api(ActionApi::new().result_using(|_, result: &Value| Ok(result.clone())));
    let app = studio_api(scoped_projects().api(true).actions([&configure]));
    app.scope(async || {
        seed().await?;
        let user = editor();
        let case: Value = serde_json::from_str(include_str!(
            "../../../conformance/action-field-descriptions.json"
        ))?;
        let document = app
            .get("/api/studio/openapi.json")
            .acting_as(&user)
            .await
            .assert_ok()
            .json();
        let request = request_schema(
            &document["paths"]["/api/studio/projects/{key}/actions/configure"]["post"],
        );
        assert_eq!(
            request["properties"]["meta"]["properties"]["input"],
            case["input"]
        );
        assert_eq!(request["properties"]["meta"]["required"], json!(["input"]));

        let post = async |input: &Value| {
            app.post("/api/studio/projects/1/actions/configure")
                .acting_as(&user)
                .header("Content-Type", "application/vnd.api+json")
                .header("Accept", "application/vnd.api+json")
                .body(json!({"meta": {"input": input}}).to_string())
                .await
        };
        let describes =
            |input: &Value| is_valid(&document, request, &json!({"meta": {"input": input}}));
        for input in case["valid"].as_array().unwrap() {
            let body = post(input).await.assert_ok().json();
            assert_eq!(body["meta"]["outcome"], "success", "{input}");
            assert_eq!(body["meta"]["result"]["seats"], input["seats"], "{input}");
            assert!(describes(input), "{input}");
        }
        for input in case["invalid"].as_array().unwrap() {
            let body = post(input).await.assert_status(422).json();
            assert_eq!(body["meta"]["outcome"], "rejected", "{input}");
            assert!(!describes(input), "{input}");
        }
        for input in case["unrestricted"].as_array().unwrap() {
            post(input).await.assert_status(422);
            assert!(describes(input), "{input}");
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each kind of description shares the document and its receipts"
)]
async fn api_input_and_results_can_be_described_independently_of_the_form() {
    let refund = Action::new("refund")
        .schema([
            Component::from(TextInput::new("amount").required(true).prefix("$")),
            Repeater::new("items")
                .schema([TextInput::new("sku")])
                .into(),
        ])
        .handler(echo_input)
        .api(
            ActionApi::new()
                .input_using(|_, input| async move {
                    let invalid = |field: &str| InvalidInput::new().with(field, "Invalid.");
                    let cents = input
                        .get("amount_cents")
                        .and_then(Value::as_i64)
                        .filter(|cents| *cents >= 1)
                        .ok_or_else(|| invalid("amount_cents"))?;
                    let items = input.get("items").cloned().unwrap_or_else(|| json!([]));
                    let valid = items
                        .as_array()
                        .ok_or_else(|| invalid("items"))?
                        .iter()
                        .all(|item| {
                            item["sku"].is_string()
                                && item["quantity"]
                                    .as_i64()
                                    .is_some_and(|quantity| quantity >= 1)
                        });
                    if !valid {
                        return Err(invalid("items").into());
                    }
                    Ok(json!({"amount": format!("{}.{:02}", cents / 100, cents % 100)}))
                })
                .input_schema(json!({
                    "type": "object",
                    "properties": {
                        "amount_cents": {
                            "type": "integer",
                            "minimum": 1,
                            "description": "The refund in cents.",
                        },
                        "items": {
                            "type": "array",
                            "items": {
                                "type": "object",
                                "properties": {
                                    "sku": {"type": "string"},
                                    "quantity": {"type": "integer", "minimum": 1},
                                },
                                "required": ["sku", "quantity"],
                            },
                        },
                    },
                    "required": ["amount_cents"],
                }))
                .result_using(|_, result: &Value| Ok(json!({"amount": result["amount"]})))
                .result_schema(json!({
                    "type": "object",
                    "properties": {"amount": {"type": "string"}},
                    "required": ["amount"],
                })),
        );
    let notify = Action::new("notify")
        .schema(|_: Context| async { Ok(Schema::new([TextInput::new("message")])) })
        .handler(echo_input)
        .api(ActionApi::new().input_using(|_, input| async move { Ok(Value::Object(input)) }));
    let touch = Action::new("touch").handler(echo_input).api(true);
    let sync = Action::new("sync")
        .record_handler(async |_: &User, _: Project| Action::accept().await)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .api(
            ActionApi::new()
                .result_using(|_, _: &ActionReceipt| Ok(json!({"queued": true})))
                .result_schema(json!({
                    "type": "object",
                    "properties": {"queued": {"type": "boolean"}},
                })),
        );
    let rename = Action::new("rename")
        .schema([TextInput::new("name").required(true)])
        .retryable(true)
        .handler(rename_project)
        .api(true)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .result_data_using(|project| Map::from_iter([("name".to_owned(), json!(project.name))]));
    let projects = scoped_projects()
        .attributes([Attribute::new(Project::name), Attribute::new(Project::id)])
        .actions([&refund, &notify, &touch, &sync, &rename])
        .api(true);
    let table_only = scoped_projects()
        .slug("table-only")
        .table(|table| table.columns([TextColumn::new(Project::name)]))
        .actions([&rename])
        .api(true);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_providers(|providers| {
            providers.add(
                Panel::new("studio")
                    .resources([projects, table_only])
                    .open_api(true),
            );
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        seed().await?;
        db::default_connection()?
            .transaction(ActionReceipts::migrate)
            .await?;
        let user = editor();
        let document = app
            .get("/api/studio/openapi.json")
            .acting_as(&user)
            .await
            .assert_ok()
            .json();
        let paths = &document["paths"];
        let post = |name: &str| &paths[format!("/api/studio/projects/{{key}}/actions/{name}")]["post"];
        let input = |operation: &Value| request_schema(operation)["properties"]["meta"]["properties"]["input"].clone();
        let result = |operation: &Value| {
            response_schema(operation, 200)["properties"]["meta"]["properties"]["result"].clone()
        };
        assert_eq!(
            input(post("refund")),
            json!({
                "type": "object",
                "properties": {
                    "amount_cents": {"type": "integer", "minimum": 1, "description": "The refund in cents."},
                    "items": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "properties": {
                                "sku": {"type": "string"},
                                "quantity": {"type": "integer", "minimum": 1},
                            },
                            "required": ["sku", "quantity"],
                        },
                    },
                },
                "required": ["amount_cents"],
            })
        );
        assert_eq!(
            result(post("refund")),
            json!({
                "type": "object",
                "properties": {"amount": {"type": "string"}},
                "required": ["amount"],
            })
        );
        let send = async |action: &str, body: &Value| {
            app.post(format!("/api/studio/projects/1/actions/{action}"))
                .acting_as(&user)
                .header("Content-Type", "application/vnd.api+json")
                .header("Accept", "application/vnd.api+json")
                .body(body.to_string())
                .await
        };
        let invalid =
            json!({"meta": {"input": {"amount_cents": 2500, "items": [{"sku": "mug", "quantity": 0}]}}});
        send("refund", &invalid).await.assert_status(422);
        assert!(!is_valid(&document, request_schema(post("refund")), &invalid));
        let body =
            json!({"meta": {"input": {"amount_cents": 2500, "items": [{"sku": "mug", "quantity": 2}]}}});
        let response = send("refund", &body).await.assert_ok().json();
        assert_eq!(response["meta"]["result"], json!({"amount": "25.00"}));
        assert!(is_valid(&document, request_schema(post("refund")), &body));
        assert!(is_valid(&document, response_schema(post("refund"), 200), &response));

        assert_eq!(input(post("notify")), json!({"type": "object"}));
        assert_eq!(result(post("notify")), Value::Null);
        assert_eq!(
            input(post("touch")),
            json!({"type": "object", "properties": {}, "additionalProperties": false})
        );

        let results = &paths["/api/studio/projects/actions/rename/results/{requestId}"]["get"];
        let stored = json!({
            "type": "object",
            "properties": {"name": {"type": "string"}},
            "additionalProperties": false,
        });
        assert_eq!(
            request_schema(post("rename"))["properties"]["meta"]["required"],
            json!(["input", "requestId"])
        );
        assert_eq!(result(post("rename")), stored);
        assert_eq!(result(results), stored);
        assert_eq!(
            results["parameters"],
            json!([{
                "name": "requestId", "in": "path", "required": true,
                "schema": {
                    "type": "string", "pattern": "^[A-Za-z0-9._:-]{1,255}$",
                    "not": {"enum": [".", ".."]},
                },
            }])
        );
        let body = json!({"meta": {"input": {"name": "Autumn"}, "requestId": "rename-7"}});
        let response = send("rename", &body).await.assert_ok().json();
        assert_eq!(response["meta"]["result"], json!({"name": "Autumn"}));
        assert!(is_valid(&document, request_schema(post("rename")), &body));
        assert!(is_valid(&document, response_schema(post("rename"), 200), &response));
        let stored = app
            .get("/api/studio/projects/actions/rename/results/rename-7")
            .acting_as(&user)
            .await
            .assert_ok()
            .json();
        assert!(is_valid(&document, response_schema(results, 200), &stored));

        let sync_results = &paths["/api/studio/projects/actions/sync/results/{requestId}"]["get"];
        assert_eq!(
            result(post("sync")),
            json!({"type": "object", "properties": {"queued": {"type": "boolean"}}})
        );
        assert_eq!(result(sync_results), result(results));
        assert!(post("refund")["responses"].get("202").is_none());
        let accepted = send("sync", &json!({"meta": {"input": {}}}))
            .await
            .assert_status(202)
            .json();
        assert_eq!(accepted["meta"]["outcome"], "accepted");
        assert!(is_valid(&document, response_schema(post("sync"), 202), &accepted));
        let id = accepted["meta"]["requestId"].as_str().unwrap();
        let checked = app
            .get(format!("/api/studio/projects/actions/sync/results/{id}"))
            .acting_as(&user)
            .await
            .assert_ok()
            .json();
        assert_eq!(checked["meta"]["outcome"], "accepted");
        assert!(is_valid(&document, response_schema(sync_results, 200), &checked));

        assert!(paths.get("/api/studio/table-only").is_none());
        assert!(paths.get("/api/studio/table-only/{key}").is_none());
        let rename = &paths["/api/studio/table-only/{key}/actions/rename"]["post"];
        assert_eq!(result(rename)["properties"], json!({}));
        let body = json!({"meta": {"input": {"name": "Winter"}, "requestId": "rename-8"}});
        let response = app
            .post("/api/studio/table-only/1/actions/rename")
            .acting_as(&user)
            .header("Content-Type", "application/vnd.api+json")
            .body(body.to_string())
            .await
            .assert_ok()
            .json();
        assert_eq!(response["meta"]["outcome"], "success");
        assert!(response["meta"].get("result").is_none());
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[test]
#[should_panic(expected = "`result_schema()`")]
fn a_result_schema_describes_only_a_result_projection() {
    let _ = Action::new("report")
        .handler(echo_input)
        .api(ActionApi::new().result_schema(json!({"type": "object"})));
}

#[test]
#[should_panic(expected = "`result_schema()`")]
fn a_result_schema_cannot_describe_a_retryable_result() {
    let _ = Action::new("report")
        .retryable(true)
        .handler(echo_input)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .api(
            ActionApi::new()
                .result_using(|_, result: &Value| Ok(result.clone()))
                .result_schema(json!({"type": "object"})),
        );
}

fn request_schema(operation: &Value) -> &Value {
    &operation["requestBody"]["content"]["application/vnd.api+json"]["schema"]
}

fn response_schema(operation: &Value, status: u16) -> &Value {
    &operation["responses"][status.to_string()]["content"]["application/vnd.api+json"]["schema"]
}

/// Whether `instance` matches `schema`, resolving references to the document's components.
fn is_valid(document: &Value, schema: &Value, instance: &Value) -> bool {
    let mut schema = schema.clone();
    schema["components"] = document["components"].clone();
    jsonschema::options()
        .should_validate_formats(true)
        .build(&schema)
        .expect("the schema compiles")
        .is_valid(instance)
}

#[laravel::test]
async fn a_registered_handler_uses_fresh_scoped_records_without_read_policies_or_ui_hooks() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let case = shared_action();
        let rename = Action::new(&case.name)
            .schema([TextInput::new("name").max_length(1)])
            .authorize(false)
            .before(|_| async { panic!("unexpected UI hook") })
            .database_transaction(true)
            .handler(rename_project);
        let projects = scoped_projects()
            .authorize_resource_using(|_: &User| false)
            .authorize_record_using(|_: &User, _: &Project| false)
            .list(RecordList::new().filter(Project::id.eq(99)))
            .actions([&rename]);
        let user = editor();
        assert!(projects.find(&user, 1).await?.is_none());
        let input = Rename { name: case.input };
        let mut saved: Project = rename.run(&projects, &user, 1, input).await?;
        assert_eq!(saved.name, case.saved);
        assert_eq!(Project::find_or_fail(1).await?.name, case.saved);

        let rejected = || Rename {
            name: "Rejected".to_owned(),
        };
        let substitute = projects.action(&case.name)?.handler(rename_project);
        assert!(
            substitute
                .run(&projects, &user, 1, rejected())
                .await
                .is_err()
        );
        let viewer = User {
            editor: false,
            ..editor()
        };
        assert_eq!(
            rename
                .run(&projects, &viewer, 1, rejected())
                .await
                .unwrap_err()
                .status(),
            403
        );
        let reserved = Rename {
            name: case.reserved,
        };
        assert_eq!(
            rename
                .run(&projects, &user, 1, reserved)
                .await
                .unwrap_err()
                .status(),
            422
        );
        saved.update().organization_id(9).await?;
        assert_eq!(
            rename
                .run(&projects, &user, 1, rejected())
                .await
                .unwrap_err()
                .status(),
            404
        );
        assert_eq!(Project::find_or_fail(1).await?.name, case.saved);
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("scoped action");
}

#[laravel::test]
async fn shared_modal_placements_bind_the_current_user_and_subject_but_validate_separately() {
    let case = shared_action();
    let rename = Action::new(&case.name)
        .schema([TextInput::new("name").required(true).max_length(80)])
        .handler(rename_project);
    let projects = Arc::new(scoped_projects().actions([&rename]));
    let normal = rename
        .for_subject(&projects)
        .unwrap()
        .subject(
            Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(1).await }),
        )
        .modal(Modal::new().heading("Rename project"));
    let quick = normal
        .clone()
        .key("quick")
        .link()
        .modal(Modal::new().heading("Quick rename"))
        .schema([TextInput::new("name").required(true).max_length(40)]);
    assert!(projects.action("quick").is_err());
    let panel = Panel::new("studio")
        .resources([projects])
        .can_access_panel::<User>(|user: &User| user.id != 3)
        .pages([Page::new("projects").content([normal, quick])]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        app.get("/studio/projects/rename").await.assert_status(404);
        let submit = |key: &str, name: &str| {
            common::call(
                key,
                "applySurface",
                json!({
                    "surface":"modal", "key":"modal", "mount":{"key":2,"name":"Untrusted"},
                    "request":common::call("form", "submit", json!({"name":"Argument"}), json!({"name":name,"organization_id":9}))
                }),
                json!({}),
            )
        };
        app.post("/studio/projects")
            .json(submit(&case.name, "Guest"))
            .await
            .assert_status(401);
        let user = editor();
        for (key, limit) in [
            (case.name.as_str(), case.default_limit),
            ("quick", case.quick_limit),
        ] {
            let send = async |name: &str| app.post("/studio/projects").acting_as(&user).json(submit(key, name)).await;
            let invalid = send(&"x".repeat(limit + 1)).await;
            assert!(invalid.assert_ok().json()["result"]["errors"]["name"].is_string());
            let valid = send(&"x".repeat(limit)).await;
            assert!(valid.assert_ok().json()["result"]["result"].is_null());
            let reserved = send(&case.reserved).await;
            assert_eq!(
                reserved.assert_ok().json()["result"]["errors"]["name"],
                case.error
            );
            assert_eq!(Project::find_or_fail(1).await?.name, "x".repeat(limit));
        }
        for (user, name, status) in [
            (User { id: 3, ..editor() }, "Blocked", 403),
            (User { editor: false, ..editor() }, "Viewer", 403),
            (User { organization_id: 9, ..editor() }, "Outside", 404),
        ] {
            app.post("/studio/projects")
                .acting_as(&user)
                .json(submit(&case.name, name))
                .await
                .assert_status(status);
        }
        assert_eq!(
            Project::find_or_fail(1).await?.name,
            "x".repeat(case.quick_limit)
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("shared UI placements");
}

#[test]
fn a_subject_binding_needs_the_registered_handle() {
    let rename = Action::new("rename").handler(rename_project);
    let projects = Arc::new(scoped_projects().actions([&rename]));
    assert!(rename.for_subject(&projects).is_ok());
    let substitute = projects
        .action("rename")
        .unwrap()
        .schema([TextInput::new("name")])
        .handler(rename_project);
    assert!(substitute.for_subject(&projects).is_err());
}

async fn archive_project(user: &User, mut project: Project) -> laravel::Result<Project> {
    if !user.editor {
        return Err(laravel::abort(403));
    }
    project.update().active(false).await?;
    Ok(project)
}

async fn sync_catalogue(user: &User) -> laravel::Result<i64> {
    Ok(user.organization_id)
}

#[laravel::test]
async fn a_record_handler_without_input_loads_the_scoped_key_for_both_interfaces() {
    let archive = Action::new("archive").record_handler(archive_project);
    let sync = Action::new("sync").handler(sync_catalogue);
    let projects = Arc::new(scoped_projects().actions([&archive, &sync]));
    let button = archive
        .for_subject(&projects)
        .unwrap()
        .subject(
            Subject::of::<Project>().resolve_using(|_| async { Project::find_or_fail(1).await }),
        )
        .after(|context| async move {
            assert!(context.parent_subject::<Project>()?.is_none());
            context.replace_subject(Project::find_or_fail(1).await?)?;
            assert!(!context.subject::<Project>()?.unwrap().active);
            Ok(())
        });
    let panel = Panel::new("studio").pages([Page::new("projects").content([button])]);
    let app = common::configure([panel])
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let user = editor();
        assert!(!archive.run(&projects, &user, 5).await?.active);
        let missing = archive.run(&projects, &user, 2).await.unwrap_err();
        assert_eq!(missing.status(), 404);
        let request = common::call("archive", "action", json!({"id":2}), json!({}));
        let response = app
            .post("/studio/projects")
            .acting_as(&user)
            .json(request)
            .await;
        assert!(response.assert_ok().json()["result"].is_null());
        assert!(!Project::find_or_fail(1).await?.active);
        assert!(Project::find_or_fail(2).await?.active);
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("record handler");
}

#[derive(Deserialize)]
struct SyncOptions {
    category: Option<String>,
}

async fn sync_category(user: &User, input: SyncOptions) -> laravel::Result<i64> {
    if let Some(category) = input.category {
        return Err(InvalidInput::new().with("category", category).into());
    }
    sync_catalogue(user).await
}

#[laravel::test]
async fn authenticated_recordless_placements_receive_only_validated_input_or_an_empty_object() {
    let sync = Action::new("sync").handler(sync_catalogue);
    let category = Action::new("category")
        .schema([TextInput::new("category")])
        .fill_form([("category", "Books")])
        .handler(sync_category);
    let projects = Arc::new(scoped_projects().actions([&sync, &category]));
    let panel = Panel::new("studio")
        .can_access_panel::<User>(true)
        .actions([&sync, &category]);
    let actions = [
        sync.for_user(&panel).unwrap(),
        sync.for_user(&projects).unwrap().key("resourceSync"),
        category.for_user(&panel).unwrap().without_fill_form(),
        category
            .for_user(&projects)
            .unwrap()
            .key("all")
            .without_schema()
            .without_fill_form(),
    ];
    // Placements keep their resource alive, so its registration cannot be replaced in place.
    assert!(Arc::try_unwrap(projects).is_err());
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel.pages([Page::new("settings").content(actions)]));
        })
        .create();
    let user = editor();
    for key in ["sync", "resourceSync", "all"] {
        let response = app
            .post("/studio/settings")
            .acting_as(&user)
            .json(common::call(
                key,
                "action",
                json!({"category":"Untrusted"}),
                json!({}),
            ))
            .await;
        assert!(response.assert_ok().json()["result"].is_null());
    }
    let response = app
        .post("/studio/settings")
        .acting_as(&user)
        .json(common::call(
            "category",
            "applySurface",
            json!({
                "surface":"modal", "key":"modal",
                "request":common::call("form", "submit", json!({}), json!({"category":"Submitted"}))
            }),
            json!({}),
        ))
        .await;
    assert_eq!(
        response.assert_ok().json()["result"]["errors"]["category"],
        "Submitted"
    );
}

#[laravel::test]
async fn a_panel_cannot_run_a_removed_or_replaced_handler_through_an_existing_button() {
    let sync = Action::new("sync").handler(sync_catalogue);
    let other = Action::new("sync").handler(sync_catalogue);
    let panel = Panel::new("studio").actions([&sync]);
    let button = sync
        .for_user(&panel)
        .unwrap()
        .key("quick")
        .before(|_| async { Err(laravel::abort(409)) });
    let page = Page::new("settings").content([button]);
    let app = common::app([
        panel.actions([]).pages([page.clone()]),
        Panel::new("other").actions([&other]).pages([page]),
    ]);
    for url in ["/studio/settings", "/other/settings"] {
        app.post(url)
            .acting_as(&editor())
            .json(common::call("quick", "action", json!({}), json!({})))
            .await
            .assert_status(404);
    }
}

#[test]
#[should_panic(expected = "duplicate action [rename]")]
fn shared_action_names_must_be_unique() {
    let rename = Action::new("rename").handler(rename_project);
    let _ = scoped_projects().actions([&rename, &rename]);
}

#[test]
#[should_panic(expected = "an action needs a name")]
fn a_shared_action_needs_a_nonblank_name() {
    let rename = Action::new("  ").handler(rename_project);
    let _ = scoped_projects().actions([&rename]);
}

#[laravel::test]
async fn panel_and_resource_actions_accept_recordless_handlers_with_or_without_input() {
    let sync = Action::new("sync")
        .action(Method::write(|_, _: Value| async { Ok("old handler") }))
        .handler(async |access: &Access| -> laravel::Result<i64> { Ok(access.tenant) });
    let offset = Action::new("offset").handler(
        async |access: &Access, input: i64| -> laravel::Result<i64> { Ok(access.tenant + input) },
    );
    let preview = Action::new("preview").action(Method::write(|_, _: Value| async { Ok("ready") }));
    let projects = Resource::<Project, Access>::new(Project::query).actions([&sync, &offset]);
    let panel = Panel::new("studio").actions([&sync, &offset, &preview]);
    let access = Access {
        tenant: 7,
        manager: true,
        blocked: false,
    };
    assert_eq!(sync.run(&panel, &access).await.unwrap(), 7);
    assert_eq!(sync.run(&projects, &access).await.unwrap(), 7);
    assert_eq!(offset.run(&panel, &access, 3).await.unwrap(), 10);
    assert_eq!(offset.run(&projects, &access, 2).await.unwrap(), 9);

    let other = Action::new("sync")
        .handler(async |_: &Access| -> laravel::Result<i64> { panic!("unregistered handler ran") });
    assert!(other.run(&panel, &access).await.is_err());
    let replaced = panel.clone().actions([&other]);
    assert!(sync.run(&replaced, &access).await.is_err());
    assert!(replaced.actions([]).action("sync").is_err());

    let placement = panel.action("sync").unwrap();
    let invalid = common::app([panel
        .clone()
        .pages([Page::new("settings").content([placement.clone()])])]);
    let error = invalid.boot().await.expect_err("unbound shared action");
    assert!(error.to_string().contains("for_user()"));

    let placement = placement.action(Method::write(|_, _: Value| async { Ok("custom") }));
    let preview = panel.action("preview").unwrap().key("quickPreview");
    let app = common::app([panel.pages([Page::new("settings").content([placement, preview])])]);
    app.post("/studio/settings")
        .json(common::call("quickPreview", "action", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_json_path("result", "ready");
    app.post("/studio/settings")
        .json(common::call("sync", "action", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_json_path("result", "custom");
}

#[laravel::test]
async fn a_panel_scopes_lookups_and_lists_to_the_user_authenticated_on_each_request() {
    let projects = scoped_projects();
    let panel = Panel::new("staff")
        .resources([projects])
        .can_access_panel::<User>(|user: &User| user.id != 3);
    let staff = panel.clone();
    let summary = Text::new(move |context: Context| {
        let staff = staff.clone();
        async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let projects = staff.resource::<Project, User>("projects")?;
            let selected = projects.find(&user, 1).await?;
            let page = projects.paginate(&user).await?;
            Ok(format!(
                "selected: {}, total: {}",
                selected.is_some(),
                page.total().expect("counted list")
            ))
        }
    });
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel.pages([Page::new("summary").content([summary])]));
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        app.get("/staff/summary")
            .acting_as(&User { id: 3, ..editor() })
            .await
            .assert_forbidden();
        for (id, organization_id, expected) in [
            (1, 7, "selected: true, total: 6"),
            (2, 9, "selected: false, total: 1"),
        ] {
            let user = User {
                id,
                organization_id,
                ..editor()
            };
            app.get("/staff/summary")
                .acting_as(&user)
                .await
                .assert_inertia()
                .equals("page.schema.0.props.content", expected);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("authenticated resource reads");
}

#[laravel::test]
async fn filter_forms_read_from_application_code_resolve_with_the_current_panel_request() {
    let cost = Filter::new("cost")
        .form(|context: Context| async move {
            if context.request().uri().path() != "/staff/summary" {
                return Err(laravel::Error::msg("missing the panel request"));
            }
            Ok([TextInput::new("from").integer()])
        })
        .query(|_, query: Builder<Project>, data| {
            query.filter(Project::budget.ge(data["from"].as_i64().unwrap()))
        });
    let panel =
        Panel::new("staff").resources([scoped_projects().list(RecordList::new().filters([cost]))]);
    let staff = panel.clone();
    let summary = Text::new(move |context: Context| {
        let staff = staff.clone();
        async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            let projects = staff.resource::<Project, User>("projects")?;
            let from = json!({"from": "60"});
            let page = projects
                .paginate(&user)
                .filter("cost", from.clone())
                .await?;
            projects
                .select_all_records(&user)
                .filter("cost", from)
                .await?;
            Ok(page.total().expect("counted list").to_string())
        }
    });
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel.pages([Page::new("summary").content([summary])]));
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        app.get("/staff/summary")
            .acting_as(&editor())
            .await
            .assert_inertia()
            .equals("page.schema.0.props.content", "2");
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("filter form reads");
}

fn member(id: i64, organization_id: i64) -> User {
    User {
        id,
        email: format!("member{id}@example.com"),
        organization_id,
        ..User::default()
    }
}

fn table_app(panel: Panel) -> Application {
    table_app_builder(panel).create()
}

fn table_app_builder(panel: Panel) -> ApplicationBuilder {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
}

#[middleware]
async fn identify_user(mut request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(user) = request.user::<User>().await? {
        request.extensions_mut().insert(user);
    }
    Ok(next.run(request).await)
}

#[middleware]
async fn membership(mut request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(user) = request.user::<User>().await? {
        request.extensions_mut().insert(Access {
            tenant: user.organization_id,
            manager: false,
            blocked: user.id == 3,
        });
    }
    Ok(next.run(request).await)
}

fn project_table(table: Table) -> Table {
    table
        .list(RecordList::new().groups((Project::status, Project::active)))
        .columns([
            TextColumn::new(Project::name)
                .sortable(true)
                .searchable(true)
                .searchable_is_individual(true),
            TextColumn::new("status")
                .sortable((Project::status, "budget"))
                .searchable(true),
        ])
        .sort_query(
            "status_then_name",
            |_, query: Builder<Project>, direction| {
                query
                    .order_by(Project::status.expr().order(direction))
                    .order_by(Project::name.expr().order(direction))
            },
        )
        .searchable([Project::budget])
        .filters((
            TextFilter::new(Project::status),
            Filter::new("activeOnly")
                .label("Active only")
                .toggle()
                .base_query(|_, query: Builder<Project>, _| query.filter(Project::active.eq(true))),
            Filter::new("cost")
                .form([
                    TextInput::new("from").integer(),
                    TextInput::new("until").integer(),
                ])
                .query(|_, query: Builder<Project>, data| {
                    query
                        .filter(data["from"].as_i64().map(|from| Project::budget.ge(from)))
                        .filter(
                            data["until"]
                                .as_i64()
                                .map(|until| Project::budget.le(until)),
                        )
                })
                .indicate_using(|_, data| {
                    [
                        data["from"].as_i64().map(|from| {
                            Indicator::new(format!("From {from}")).remove_field("from")
                        }),
                        data["until"]
                            .as_i64()
                            .map(|until| Indicator::new(format!("Until {until}")).removable(false)),
                    ]
                    .into_iter()
                    .flatten()
                }),
            QueryBuilder::new()
                .max_rules(3)
                .max_nesting_depth(2)
                .constraints([
                    TextConstraint::new(Project::name).nullable(true),
                    TextConstraint::new("status"),
                ]),
        ))
        .default_sort(Project::name)
        .paginated([2, 5])
        .record_url(|_, record: Record<String>| async move {
            assert_eq!(record.attributes.len(), 2);
            Ok(format!("/projects/{}", record.key))
        })
}

#[laravel::test]
async fn query_builder_filter_query_replaces_only_the_validated_comparisons() -> laravel::Result<()>
{
    let filter = QueryBuilder::new()
        .constraints([TextConstraint::new("title").attribute(Project::name)])
        .base_query(|(), query: Builder<Project>, group| {
            assert_eq!(group["rules"][0]["attribute"], "name");
            query.filter(Project::active.eq(true))
        })
        .query(|(), _: Builder<Project>, group| {
            assert_eq!(group["rules"][0]["settings"]["text"], "open");
            Project::query().filter(Project::status.eq("open"))
        });
    let resource = |filter| {
        Resource::new(Project::query)
            .modify_query_using(|(), query| query.filter(Project::organization_id.eq(7)))
            .attributes([Attribute::new(Project::name)])
            .list(RecordList::new().filters([filter]))
    };
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let group = |text| {
            json!({"boolean":"and","rules":[
                {"constraint":"title","operator":"equals","settings":{"text":text}}
            ]})
        };
        let projects = resource(filter.clone());
        assert!(
            projects
                .paginate(&())
                .filter("queryBuilder", group(" "))
                .await
                .is_err()
        );
        let page = projects
            .paginate(&())
            .filter("queryBuilder", group(" open "))
            .await?;
        let keys = page
            .items()
            .iter()
            .map(|record| record.key)
            .collect::<Vec<_>>();
        assert_eq!(keys, [1, 5, 6, 8]);

        let projects = resource(filter.without_query().without_base_query());
        let page = projects
            .paginate(&())
            .filter("queryBuilder", group("Elm"))
            .await?;
        assert_eq!(page.total(), Some(1));
        assert_eq!(page.items()[0].key, 3);
        Ok(())
    })
    .await
}

fn page_keys(page: &RecordPage<u64>) -> Vec<u64> {
    page.items().iter().map(|record| record.key).collect()
}

#[laravel::test]
async fn query_builder_custom_operators_match_only_in_their_branch_and_scoped_list()
-> laravel::Result<()> {
    let matches = Operator::new("matches")
        .form([TextInput::new("value").required(true).trim(true)])
        .query(|_, column, rule| {
            let matches = column.eq(rule.settings["value"].as_str().unwrap());
            if rule.is_inverse { !matches } else { matches }
        });
    let projects = Resource::new(Project::query)
        .modify_query_using(|access: &Access, query| {
            query.filter(Project::organization_id.eq(access.tenant))
        })
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::status),
        ])
        .list(
            RecordList::new().filters([QueryBuilder::new().constraints([
                TextConstraint::new("title")
                    .attribute(|_: &Access| Project::name)
                    .operators([matches.clone()]),
                Constraint::new("state").attribute("status").operators([
                    matches,
                    Operator::new("inactive")
                        .query(|_, _, _| panic!("base_query replaces query"))
                        .base_query(|_, query: Builder<Project>, _| {
                            query.filter(Project::active.eq(false))
                        }),
                ]),
            ])]),
        )
        .lists([
            ("titles", RecordList::new().only([Project::name])),
            (
                "seek",
                RecordList::new().pagination_mode(PaginationMode::Cursor),
            ),
        ]);
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let group = json!({"boolean":"or","rules":[
            {"constraint":"title","operator":"matches","settings":{"value":" Ash "}},
            {"constraint":"state","operator":"matches.inverse","settings":{"value":"open"}},
            {"constraint":"state","operator":"inactive"}
        ]});
        for read in [
            projects.paginate(&access),
            projects.paginate(&access).list("seek"),
        ] {
            let page = read.filter("queryBuilder", group.clone()).await?;
            assert_eq!(page_keys(&page), [3, 4, 6]);
        }
        assert!(
            projects
                .paginate(&access)
                .list("titles")
                .filter("queryBuilder", group.clone())
                .await
                .is_err()
        );
        let access = Access {
            tenant: 9,
            ..access
        };
        let page = projects
            .paginate(&access)
            .filter("queryBuilder", group)
            .await?;
        assert_eq!(page_keys(&page), [2]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn grouping_controls_use_a_standalone_list_without_displaying_or_offering_excluded_inputs() {
    let table = Table::new()
        .key("projects")
        .query(Project::query())
        .list(
            RecordList::new()
                .only([Project::name, Project::status])
                .filter(Project::organization_id.eq(7))
                .sorts([])
                .groups([
                    Group::new(Project::status)
                        .label("Stage")
                        .collapsible(true)
                        .title_prefixed_with_label(false),
                    Group::new(Project::budget),
                ])
                .default_group(Project::status),
        )
        .columns([TextColumn::new(Project::name).sortable(true)])
        .grouping_settings_in_dropdown_on_desktop(true)
        .grouping_direction_setting_hidden(true)
        .group_records_trigger_action(|action| action.button().label("Group projects"));
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(seed).await.unwrap();
    let read = async |arguments| {
        app.post(common::PAGE)
            .acting_as(&editor())
            .json(common::call("projects", "getRecords", arguments, json!({})))
            .await
    };
    let response = read(json!({})).await.assert_ok().json();
    let result = &response["result"];
    assert_eq!(result["groups"], json!([{"id":"status","label":"Stage"}]));
    assert_eq!(result["groupingSettingsInDropdownOnDesktop"], true);
    assert_eq!(result["groupingDirectionSettingHidden"], true);
    assert_eq!(
        result["groupRecordsTriggerAction"]["label"],
        "Group projects"
    );
    assert_eq!(result["titlePrefixedWithLabel"], false);
    assert_eq!(result["total"], 6);
    assert_eq!(result["columns"][0]["sortable"], false);
    assert_eq!(result["records"][0]["group"]["key"], "closed");
    assert_eq!(result["records"][0]["cells"].as_array().unwrap().len(), 1);
    let cleared = read(json!({"grouping":""})).await.assert_ok().json();
    assert_eq!(cleared["result"]["grouping"], "");
    assert!(cleared["result"]["records"][0].get("group").is_none());
    read(json!({"grouping":"budget"}))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.grouping"]);
    read(json!({"sort":"name"}))
        .await
        .assert_status(422)
        .assert_invalid(&["arguments.sort"]);
}

#[test]
fn grouping_flags_reject_form_expressions_when_configured() {
    let settings: [fn() -> Table; 4] = [
        || Table::new().collapsed_groups_by_default(state("collapsed").is_true()),
        || Table::new().grouping_settings_hidden(state("hidden").is_true()),
        || Table::new().grouping_direction_setting_hidden(state("hidden").is_true()),
        || Table::new().grouping_settings_in_dropdown_on_desktop(state("dropdown").is_true()),
    ];
    for configure in settings {
        assert!(catch_unwind(configure).is_err());
    }
}

#[laravel::test]
async fn standalone_grouping_lists_keep_table_overrides_in_either_order() {
    let configure = |table: Table| {
        table
            .columns([
                TextColumn::new(Project::name),
                TextColumn::new(Project::status),
            ])
            .filters([TextFilter::new(Project::status)])
            .sort_query("by_name", |_, query: Builder<Project>, direction| {
                query.order_by(Project::name.expr().order(direction))
            })
            .default_sort("by_name")
            .pagination_mode(PaginationMode::Simple)
            .paginated([1, 2])
            .default_pagination_page_option(2)
    };
    let lists = |table: Table| {
        table
            .list(
                RecordList::new()
                    .filter(Project::organization_id.eq(9))
                    .default_group(Project::budget),
            )
            .list(
                RecordList::new()
                    .filter(Project::organization_id.eq(7))
                    .groups([Project::active])
                    .default_group(Project::active)
                    .filters([TextFilter::new(Project::name)])
                    .default_sort(Project::status)
                    .pagination_mode(PaginationMode::Default)
                    .paginated([5]),
            )
    };
    let page = Page::new("settings").content([
        lists(configure(
            Table::new().key("before").query(Project::query()),
        )),
        configure(lists(Table::new().key("after").query(Project::query()))),
    ]);
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(seed).await.unwrap();
    for key in ["before", "after"] {
        for (page, expected, more) in [(1, json!(["3", "6"]), true), (3, json!(["8"]), false)] {
            let arguments = json!({"page":page, "filters":{"status":"open"}});
            let body = app
                .post(common::PAGE)
                .acting_as(&editor())
                .json(common::call(key, "getRecords", arguments, json!({})))
                .await
                .assert_ok()
                .json();
            let result = &body["result"];
            assert_eq!(result["grouping"], "active");
            assert_eq!(result["paginationPageOptions"], json!([1, 2]));
            assert_eq!(result["perPage"], 2);
            assert_eq!(result["hasMore"], more);
            let keys = result["records"]
                .as_array()
                .unwrap()
                .iter()
                .map(|row| &row["key"])
                .collect::<Vec<_>>();
            assert_eq!(json!(keys), expected);
        }
    }
}

#[laravel::test]
async fn grouping_typed_numbers_and_booleans_orders_by_the_native_column() -> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        for (group, column, first) in [
            (Group::new(Project::active), "projects.active", 3_u64),
            (Group::new(Project::budget), "projects.budget", 6),
        ] {
            let projects = scoped_projects()
                .attributes([
                    Attribute::new(Project::name),
                    Attribute::new(Project::active),
                    Attribute::new(Project::budget),
                ])
                .list(RecordList::new().default_group(group).sort_query(
                    "by_name",
                    move |_, query: Builder<Project>, _| {
                        let expected = query.clone().unordered().order_by(db::col(column).asc());
                        assert_eq!(
                            query.to_sql().unwrap().text(),
                            expected.to_sql().unwrap().text()
                        );
                        query.order_by(Project::name)
                    },
                ));
            let page = projects.paginate(&editor()).sort("by_name").await?;
            assert_eq!(page.items()[0].key, first);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn grouping_uses_the_callers_list_and_projected_records_before_sorting_and_paging()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = scoped_projects()
            .table(|table| table.columns([TextColumn::new(Project::name).sortable(true)]))
            .list(
                RecordList::new()
                    .sort_query("append", |_, query: Builder<Project>, _| {
                        query.order_by(Project::name)
                    })
                    .sort_query("replace", |_, query: Builder<Project>, _| {
                        query.unordered().order_by(Project::name)
                    })
                    .groups([Group::new(Project::status)
                        .get_key_from_record_using(|user: &User, record| {
                            assert!(user.editor);
                            assert_eq!(record.attributes.len(), 2);
                            record.attributes["status"].clone()
                        })
                        .get_title_from_record_using(|_, record| {
                            record.attributes["status"].as_str().unwrap().to_uppercase()
                        })
                        .get_description_from_record_using(|_, _, title| format!("State: {title}"))
                        .order_query_using(|_, query: Builder<Project>, direction| {
                            assert_eq!(direction, Direction::Desc);
                            query.order_by(Project::status.asc())
                        })])
                    .default_group(|user: &User| user.editor.then_some(Project::status))
                    .default_group_direction(Direction::Desc),
            )
            .lists([
                (
                    "simple",
                    RecordList::new()
                        .groups(|_: &User, inherited: Vec<_>| inherited)
                        .pagination_mode(PaginationMode::Simple),
                ),
                ("none", RecordList::new().groups([]).without_default_group()),
                (
                    "cursor",
                    RecordList::new().pagination_mode(PaginationMode::Cursor),
                ),
            ]);
        let user = editor();
        let page = projects
            .paginate(&user)
            .list("simple")
            .sort(Project::name)
            .await?;
        assert_eq!(page_keys(&page), [4, 6, 3, 1, 5, 8]);
        let first = &page.items()[0];
        assert_eq!(json!(first.attributes), json!({"name":"Fir"}));
        assert_eq!(
            json!(first.group),
            json!({"id":"status","key":"closed","title":"CLOSED","description":"State: CLOSED"})
        );
        assert!(
            projects.paginate(&user).grouping("").await?.items()[0]
                .group
                .is_none()
        );
        assert!(
            projects
                .paginate(&user)
                .list("none")
                .grouping(Project::status)
                .await
                .is_err()
        );
        assert!(projects.paginate(&user).list("cursor").await.is_err());
        let appended = projects.paginate(&user).sort("append").await?;
        assert_eq!(page_keys(&appended), [4, 6, 3, 1, 5, 8]);
        assert!(projects.paginate(&user).sort("replace").await.is_err());
        let ungrouped = projects
            .paginate(&user)
            .grouping("")
            .sort("replace")
            .await?;
        assert_eq!(page_keys(&ungrouped), [6, 3, 4, 1, 5, 8]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn grouping_order_cannot_filter_the_records() -> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = scoped_projects()
            .attributes([Attribute::new(Project::status)])
            .list(
                RecordList::new().groups([Group::new(Project::status).order_query_using(
                    |_, query: Builder<Project>, _| {
                        query
                            .filter(Project::status.eq("open"))
                            .order_by(Project::status)
                    },
                )]),
            );
        let error = projects
            .paginate(&editor())
            .grouping(Project::status)
            .await
            .unwrap_err();
        assert!(
            error
                .to_string()
                .contains("a group order may only change ordering")
        );
        Ok(())
    })
    .await
}

#[model]
struct Shipment {
    id: u64,
    ordered_at: Option<laravel::time::Timestamp>,
    amount: f64,
    code: Option<String>,
}

#[laravel::test]
async fn grouping_orders_by_calendar_day_and_preserves_null_and_decimal_keys() -> laravel::Result<()>
{
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        db::default_connection()?
            .schema()
            .create("shipments", |table| {
                table.id();
                table.timestamp("ordered_at").nullable();
                table.double("amount");
                table.string("code").nullable();
            })
            .await?;
        for (id, day, amount, code) in [
            (1_u64, Some("2026-01-02T18:00:00Z"), 5.7, Some(" \t")),
            (2, None, 5.4, None),
            (3, Some("2026-01-02T08:00:00Z"), 5.4, Some("")),
            (4, None, 10.2, Some("A")),
            (5, None, 10.2, Some("a")),
            (6, None, 10.2, Some("A")),
        ] {
            let ordered_at = day
                .map(str::parse::<laravel::time::Timestamp>)
                .transpose()?;
            db::table("shipments")
                .insert(values! { id: id, ordered_at: ordered_at, amount: amount, code: code })
                .await?;
        }
        let shipments = Resource::new(Shipment::query)
            .attributes([
                Attribute::new(Shipment::ordered_at),
                Attribute::new(Shipment::amount),
                Attribute::new(Shipment::code),
            ])
            .list(RecordList::new().groups([
                Group::new(Shipment::ordered_at).date(true),
                Group::new(Shipment::amount),
                Group::new("code"),
            ]));
        let page = shipments
            .paginate(&editor())
            .grouping(Shipment::ordered_at)
            .await?;
        let dated = page
            .items()
            .iter()
            .filter(|row| row.group.as_ref().unwrap().key.is_some())
            .map(|row| row.key)
            .collect::<Vec<_>>();
        assert_eq!(dated, [1, 3]);
        for row in page.items() {
            let group = row.group.as_ref().unwrap();
            assert_eq!(
                group.key.as_deref(),
                dated.contains(&row.key).then_some("2026-01-02")
            );
            assert_eq!(
                group.title,
                if dated.contains(&row.key) {
                    "Jan 2, 2026"
                } else {
                    ""
                }
            );
        }
        let page = shipments.paginate(&editor()).grouping("amount").await?;
        let keys = page
            .items()
            .iter()
            .map(|row| row.group.as_ref().unwrap().key.as_deref().unwrap())
            .collect::<Vec<_>>();
        assert_eq!(keys, ["5.4", "5.4", "5.7", "10.2", "10.2", "10.2"]);
        let page = shipments.paginate(&editor()).grouping("code").await?;
        let keys = page.items().iter().map(|row| row.key).collect::<Vec<_>>();
        assert!(keys.windows(3).any(|rows| rows == [1, 2, 3]));
        assert!(keys.windows(2).any(|rows| rows == [4, 6]));
        for row in page.items() {
            let key = row.group.as_ref().unwrap().key.as_deref();
            assert_eq!(
                key,
                match row.key {
                    4 | 6 => Some("A"),
                    5 => Some("a"),
                    _ => None,
                }
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn pagination_modes_seek_both_ways_without_counting_or_skipping_ties() -> laravel::Result<()>
{
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query)
            .modify_query_using(|tenant: &i64, query| {
                query.filter(Project::organization_id.eq(*tenant))
            })
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::name).sortable(true)])
                    .paginated([2, 5])
                    .filters([TextFilter::new(Project::name)])
                    .pagination_mode(|_: &i64| panic!("replaced mode"))
                    .pagination_mode(PaginationMode::Simple)
            })
            .lists([
                (
                    "recent",
                    RecordList::new().pagination_mode(|_: &i64| PaginationMode::Cursor),
                ),
                (
                    "inherited",
                    RecordList::new()
                        .pagination_mode(PaginationMode::Default)
                        .without_pagination_mode(),
                ),
                (
                    "counted",
                    RecordList::new().pagination_mode(PaginationMode::Default),
                ),
            ]);
        assert_eq!(
            projects.paginate(&7).list("counted").await?.total(),
            Some(6)
        );
        let queries = Arc::new(Mutex::new(Vec::new()));
        let events = Arc::clone(&queries);
        db::listen(move |query| events.lock().unwrap().push(query.sql.to_lowercase()));
        let simple = projects.paginate(&7).list("inherited").page(3).await?;
        assert_eq!(page_keys(&simple), [6, 8]);
        assert_eq!(simple.current_page(), Some(3));
        assert_eq!(simple.total(), None);
        assert!(!simple.has_more_pages());
        assert_eq!(queries.lock().unwrap().len(), 1);
        assert!(!queries.lock().unwrap()[0].contains(" in (select"));
        queries.lock().unwrap().clear();

        let read = || {
            projects
                .paginate(&7)
                .list("recent")
                .sort(Project::name)
                .direction(Direction::Desc)
        };
        let first = read().await?;
        let cursor = first.next_cursor().unwrap();
        let second = read().cursor(cursor).await?;
        let previous = read().cursor(second.previous_cursor().unwrap()).await?;
        assert_eq!(page_keys(&first), [8, 5]);
        assert_eq!(page_keys(&second), [1, 4]);
        assert_eq!(page_keys(&previous), [8, 5]);
        assert_eq!(previous.previous_cursor(), None);
        assert_eq!(first.current_page(), None);
        assert_eq!(first.total(), None);
        let reads = queries.lock().unwrap().len();
        assert!((3..=7).contains(&reads));
        for invalid in [
            read().cursor(format!("{cursor}x")),
            read().page(2),
            read().cursor(cursor).per_page(5),
            read().cursor(cursor).filter("name", "Oak"),
            read().cursor(cursor).direction(Direction::Asc),
            projects.paginate(&7).cursor(cursor),
        ] {
            assert_eq!(invalid.await.unwrap_err().status(), 422);
        }
        let queries = queries.lock().unwrap();
        assert_eq!(queries.len(), reads);
        for query in &*queries {
            assert!(
                (1..=3).any(|size| query.ends_with(&format!(" limit {size}")))
                    && !query.contains(" or ")
                    && !query.contains("count(")
                    && !query.contains("offset")
                    && !query.contains(" in (select"),
                "{query}"
            );
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn pagination_modes_reapply_a_moving_query_boundary_on_each_page() -> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query)
            .modify_query_using(|cutoff: &u64, query| query.filter(Project::id.gt(*cutoff)))
            .list(
                RecordList::new()
                    .paginated([2])
                    .pagination_mode(PaginationMode::Cursor),
            );
        let first = projects.paginate(&0).await?;
        assert_eq!(page_keys(&first), [1, 2]);
        let second = projects
            .paginate(&4)
            .cursor(first.next_cursor().unwrap())
            .await?;
        assert_eq!(page_keys(&second), [5, 6]);
        Ok(())
    })
    .await
}

#[laravel::test]
async fn pagination_modes_only_order_scoped_keys_for_limits_and_offsets() -> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let queries = Arc::new(Mutex::new(Vec::new()));
        let events = Arc::clone(&queries);
        db::listen(move |query| events.lock().unwrap().push(query.sql.to_lowercase()));
        let projects = Resource::new(Project::query)
            .modify_query_using(|(): &(), query| query.distinct().order_by(Project::budget.desc()));
        assert_eq!(projects.paginate(&()).await?.total(), Some(7));
        assert!(projects.find(&(), 6).await?.is_some());
        {
            let queries = queries.lock().unwrap();
            assert_eq!(queries.len(), 3);
            for query in &*queries {
                assert!(query.contains(" in (select distinct "), "{query}");
                assert!(!query.contains(" desc"), "{query}");
            }
        }

        let projects = Resource::new(Project::query)
            .modify_query_using(|(): &(), query| query.order_by(Project::id.desc()).offset(1));
        assert_eq!(projects.paginate(&()).await?.total(), Some(6));
        assert!(projects.find(&(), 1).await?.is_some());
        assert!(projects.find(&(), 8).await?.is_none());

        let projects = Resource::new(Project::query)
            .modify_query_using(|(): &(), query| query.order_by(Project::id.desc()).limit(2))
            .list(
                RecordList::new()
                    .pagination_mode(PaginationMode::Cursor)
                    .paginated([1]),
            );
        let first = projects.paginate(&()).await?;
        assert_eq!(first.items()[0].key, 6);
        let second = projects
            .paginate(&())
            .cursor(first.next_cursor().unwrap())
            .await?;
        assert_eq!(second.items()[0].key, 8);
        assert_eq!(second.next_cursor(), None);
        assert!(projects.find(&(), 1).await?.is_none());
        assert!(projects.find(&(), 6).await?.is_some());
        Ok(())
    })
    .await
}

#[model(table = "projects")]
struct PrioritizedProject {
    id: u64,
    priority: Option<i64>,
}

#[laravel::test]
async fn pagination_modes_follow_the_database_order_across_nulls_in_both_directions()
-> laravel::Result<()> {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        for key in [2, 4, 6] {
            PrioritizedProject::find_or_fail(key)
                .await?
                .update()
                .priority(Some(1))
                .await?;
        }
        let projects = Resource::new(PrioritizedProject::query)
            .attributes([Attribute::new(PrioritizedProject::priority).sortable(true)])
            .list(RecordList::new().paginated([1, 10]))
            .lists([(
                "seek",
                RecordList::new().pagination_mode(PaginationMode::Cursor),
            )]);
        for direction in [Direction::Asc, Direction::Desc] {
            let read = || {
                projects
                    .paginate(&())
                    .sort(PrioritizedProject::priority)
                    .direction(direction)
            };
            let counted = read().per_page(10).await?;
            let seek = || read().list("seek").per_page(1);
            let mut page = seek().await?;
            assert_eq!(page.items()[0].key, counted.items()[0].key);
            for record in &counted.items()[1..] {
                page = seek().cursor(page.next_cursor().unwrap()).await?;
                assert_eq!(page.items()[0].key, record.key);
            }
            assert_eq!(page.next_cursor(), None);
            for record in counted.items().iter().rev().skip(1) {
                page = seek().cursor(page.previous_cursor().unwrap()).await?;
                assert_eq!(page.items()[0].key, record.key);
            }
            assert_eq!(page.previous_cursor(), None);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn pagination_modes_bind_cursors_to_the_resolved_key_of_each_nested_table() {
    let table = || {
        Table::new()
            .columns([TextColumn::new("name")])
            .paginated([1])
            .pagination_mode(PaginationMode::Cursor)
    };
    let custom = || {
        table().records(|_, options| async move {
            let key = if options.cursor.is_some() { "2" } else { "1" };
            Ok(Records::cursor(
                vec![Record::new(key.to_owned(), [("name", key.into())])],
                None,
                Some("after one".to_owned()),
            ))
        })
    };
    let page = Page::new("settings").content((
        Section::new("Open").key("open").schema([custom()]),
        Section::new("Closed").key("closed").schema([custom()]),
        Section::new("Recent")
            .key("recent")
            .schema([table().query(Project::query())]),
        Section::new("All")
            .key("all")
            .schema([table().query(Project::query())]),
        Action::new("preview").modal(Modal::new().schema([custom()])),
        Action::new("compare").modal(Modal::new().schema([custom()])),
    ));
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(seed).await.unwrap();
    let user = member(1, 7);
    let page = app
        .get(common::PAGE)
        .acting_as(&user)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    let schema = &page["props"]["page"]["schema"];
    for (index, key, sibling) in [
        (0, "open.table", "closed.table"),
        (2, "recent.table", "all.table"),
    ] {
        let table = &schema[index]["schema"][0];
        assert_eq!(table["key"], key);
        let cursor = table["props"]["nextCursor"].as_str().unwrap();
        let next = async |key: &str, viewer: &User| {
            app.post(common::PAGE)
                .acting_as(viewer)
                .json(common::call(
                    key,
                    "getRecords",
                    json!({"cursor": cursor}),
                    json!({}),
                ))
                .await
        };
        next(key, &user)
            .await
            .assert_ok()
            .assert_json_path("result.records.0.key", "2");
        next(sibling, &user).await.assert_status(422);
        next(key, &member(2, 7)).await.assert_status(422);
    }

    let modal = app
        .post(common::PAGE)
        .acting_as(&user)
        .json(common::call(
            "preview",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json();
    let cursor = modal["result"]["schema"][0]["props"]["nextCursor"]
        .as_str()
        .unwrap();
    let next = async |owner: &str| {
        let request = common::call("table", "getRecords", json!({"cursor":cursor}), json!({}));
        app.post(common::PAGE)
            .acting_as(&user)
            .json(common::call(
                owner,
                "readSurface",
                json!({"surface":"modal", "key":"modal", "request":request}),
                json!({}),
            ))
            .await
    };
    next("preview")
        .await
        .assert_ok()
        .assert_json_path("result.result.records.0.key", "2");
    next("compare").await.assert_status(422);
}

fn custom_cursor_table() -> Table {
    Table::new()
        .key("custom")
        .columns([TextColumn::new("name").sortable(true)])
        .sort("name")
        .sort("priority")
        .paginated([1])
        .pagination_mode(PaginationMode::Cursor)
        .records(|_, options| async move {
            assert_eq!(options.pagination_mode, PaginationMode::Cursor);
            let key = match options.cursor.as_deref() {
                None => "oak",
                Some("after oak") => "elm",
                _ => panic!("unexpected provider cursor"),
            };
            Ok(Records::cursor(
                vec![Record::new(key.to_owned(), [("name", key.into())])],
                None,
                Some("after oak".to_owned()),
            ))
        })
}

#[laravel::test]
async fn pagination_modes_recheck_table_positions_and_recover_disappearing_pages() {
    let model = project_table(
        Table::new()
            .key("model")
            .query(Project::query().filter(Project::organization_id.eq(7))),
    )
    .pagination_mode(PaginationMode::Cursor);
    let simple = Table::new()
        .key("simple")
        .columns([TextColumn::new("name")])
        .paginated([1])
        .pagination_mode(PaginationMode::Simple)
        .records(|_, options| async move {
            assert_eq!(options.pagination_mode, PaginationMode::Simple);
            let rows = (options.page == 1)
                .then(|| Record::new("oak".to_owned(), [("name", "Oak".into())]));
            Ok(Records::simple(rows.into_iter().collect(), false))
        });
    let page = Page::new("settings").content(vec![model, custom_cursor_table(), simple]);
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(seed).await.unwrap();
    let call = async |key: &str, method: &str, arguments: Value| {
        app.post(common::PAGE)
            .acting_as(&member(1, 7))
            .json(common::call(key, method, arguments, json!({})))
            .await
    };
    let first = call("model", "getRecords", json!({}))
        .await
        .assert_ok()
        .json();
    let cursor = first["result"]["nextCursor"].as_str().unwrap();
    assert!(first["result"].get("cursor").is_none());
    let next = call("model", "getRecords", json!({"cursor":cursor}))
        .await
        .assert_ok()
        .json();
    assert_eq!(next["result"]["cursor"], cursor);
    assert_eq!(next["result"]["records"][0]["key"], "4");
    assert!(next["result"].get("total").is_none() && next["result"].get("page").is_none());
    call("model", "openRecord", json!({"cursor":cursor, "key":"4"}))
        .await
        .assert_ok()
        .assert_json_path("result", "/projects/4");
    call("model", "openRecord", json!({"cursor":cursor, "key":"6"}))
        .await
        .assert_not_found();
    call("custom", "getRecords", json!({"cursor": cursor}))
        .await
        .assert_status(422);
    let first = call("custom", "getRecords", json!({}))
        .await
        .assert_ok()
        .json();
    assert_eq!(first["result"]["columns"][0]["sortable"], false);
    assert!(first["result"].get("sorts").is_none());
    for sort in ["name", "priority"] {
        call("custom", "getRecords", json!({"sort":sort}))
            .await
            .assert_status(422);
    }
    let token = first["result"]["nextCursor"].as_str().unwrap();
    assert_ne!(token, "after oak");
    call("custom", "getRecords", json!({"cursor": token}))
        .await
        .assert_ok()
        .assert_json_path("result.records.0.key", "elm");
    call("simple", "getRecords", json!({"page": 5}))
        .await
        .assert_ok()
        .assert_json_path("result.page", 1)
        .assert_json_path("result.hasMore", false);
    app.scope(async || {
        db::table("projects")
            .filter(db::col("id").is_in([1, 4, 5, 8]))
            .delete()
            .await
    })
    .await
    .unwrap();
    let refreshed = call("model", "getRecords", json!({"cursor":cursor}))
        .await
        .assert_ok()
        .json();
    assert_eq!(refreshed["result"]["records"][0]["key"], "6");
    assert!(refreshed["result"].get("cursor").is_none());
}

#[laravel::test]
async fn table_cursors_follow_the_applied_searches_on_model_and_provider_pages() {
    let table = || {
        Table::new()
            .columns([TextColumn::new(Project::name)
                .searchable(true)
                .searchable_is_individual(true)])
            .paginated([1])
            .pagination_mode(PaginationMode::Cursor)
    };
    let model = table()
        .key("model")
        .query(Project::query().filter(Project::organization_id.eq(7)))
        .searchable_query(|_, query: Builder<Project>, word| {
            query.filter(Project::status.eq(word))
        });
    let provider = table().key("provider").records(|_, options| async move {
        assert_eq!(options.search.as_deref(), Some("open"));
        assert_eq!(options.column_searches["name"], "Oak");
        let key = if options.cursor.is_none() { "1" } else { "5" };
        Ok(Records::cursor(
            vec![Record::new(key.to_owned(), [("name", "Oak".into())])],
            None,
            Some("after oak".to_owned()),
        ))
    });
    let simple = table()
        .key("simple")
        .query(Project::query())
        .pagination_mode(PaginationMode::Simple);
    let page = Page::new("settings").content(vec![model, provider, simple]);
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(seed).await.unwrap();
    let read = async |key: &str, arguments| {
        app.post(common::PAGE)
            .acting_as(&member(1, 7))
            .json(common::call(key, "getRecords", arguments, json!({})))
            .await
    };
    for key in ["model", "provider"] {
        let first = read(
            key,
            json!({"search":" open ","columnSearches":{"name":" Oak "}}),
        )
        .await
        .assert_ok()
        .json();
        let cursor = first["result"]["nextCursor"].as_str().unwrap();
        read(
            key,
            json!({"cursor":cursor,"search":"open","columnSearches":{"name":"Oak"}}),
        )
        .await
        .assert_ok()
        .assert_json_path("result.records.0.key", "5")
        .assert_json_path("result.search", "open")
        .assert_json_path("result.columnSearches.name", "Oak");
        for (search, name) in [("open", "Elm"), ("closed", "Oak")] {
            read(
                key,
                json!({"cursor":cursor,"search":search,"columnSearches":{"name":name}}),
            )
            .await
            .assert_status(422)
            .assert_invalid(&["arguments.cursor"]);
        }
    }
    read(
        "simple",
        json!({"page":2,"search":"Oak","columnSearches":{"name":"Oak"}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.records.0.key", "5")
    .assert_json_path("result.hasMore", true);
}

#[laravel::test]
async fn table_search_groups_mapped_fields_and_query_alternatives_without_exposing_inputs() {
    let projects = scoped_projects()
        .attributes([
            Attribute::new(Project::status),
            Attribute::new(Project::name),
            Attribute::new(Project::budget).readable(false),
        ])
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::status),
                    TextColumn::new("title")
                        .state("Project")
                        .searchable((Project::name, "budget"))
                        .searchable_is_individual(true),
                ])
                .searchable_query(|_, query: Builder<Project>, word| {
                    query.filter(Project::status.eq(word))
                })
                .searchable_query(|_, query: Builder<Project>, word| {
                    let Ok(id) = word.parse::<u64>() else {
                        return query;
                    };
                    query.filter(Project::id.eq(id))
                })
                .record_url(|_, record: Record<String>| async move {
                    assert_eq!(record.attributes.len(), 1);
                    Ok(format!("/projects/{}", record.key))
                })
        });
    let page = Page::new("settings").content([projects.get_table()]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await.unwrap();
    let read = |method, arguments| {
        app.post(common::PAGE)
            .acting_as(&member(1, 7))
            .json(common::call("projects", method, arguments, json!({})))
    };
    for (term, total) in [
        ("Ash open", 1),
        ("Oak open", 3),
        ("Oak closed", 0),
        ("missing", 0),
        ("4 closed", 1),
        ("2", 0),
        ("60", 0),
    ] {
        read("getRecords", json!({"search":term}))
            .await
            .assert_ok()
            .assert_json_path("result.total", total);
    }
    read(
        "openRecord",
        json!({"key":"1", "columnSearches":{"title":"oak"}}),
    )
    .await
    .assert_ok()
    .assert_json_path("result", "/projects/1");
    read(
        "openRecord",
        json!({"key":"1", "columnSearches":{"title":"elm"}}),
    )
    .await
    .assert_not_found();
}

#[laravel::test]
async fn named_lists_inherit_search_targets_and_can_override_the_full_term() -> laravel::Result<()>
{
    let projects = scoped_projects()
        .attributes([
            Attribute::new(Project::name).searchable(true),
            Attribute::new(Project::status),
        ])
        .list(RecordList::new().individually_searchable(["status"]))
        .lists([
            (
                "titles",
                RecordList::new()
                    .only([Project::name])
                    .split_search_terms(|_: &User| false),
            ),
            (
                "custom",
                RecordList::new().search_using(|_, _: Builder<Project>, term| {
                    assert_eq!(term, "Ash open");
                    Project::query().filter(Project::name.eq("Ash"))
                }),
            ),
        ]);
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let user = member(1, 7);
        let list = || projects.paginate(&user);
        assert_eq!(list().search("Oak Oak").await?.total(), Some(3));
        assert_eq!(
            list().list("titles").search("Oak Oak").await?.total(),
            Some(0)
        );
        assert!(
            list()
                .list("titles")
                .column_search(Project::status, "open")
                .await
                .is_err()
        );
        let custom = || list().list("custom").search(" Ash open ");
        assert_eq!(
            custom()
                .column_search(Project::status, "open")
                .await?
                .total(),
            Some(1)
        );
        assert_eq!(
            custom().column_search("status", "closed").await?.total(),
            Some(0)
        );
        Ok(())
    })
    .await
}

#[laravel::test]
async fn cursor_sorts_seek_by_one_mapped_field_without_returning_it_and_reject_incompatible_defaults()
-> laravel::Result<()> {
    let projects = scoped_projects()
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name).sortable([Project::budget]),
                    TextColumn::new(Project::status).sortable([Project::status, Project::name]),
                    TextColumn::new(Project::active).sortable_query(|_, _: Builder<Project>, _| {
                        panic!("cursor pagination cannot run a custom sort query")
                    }),
                ])
                .default_sort(Project::name)
                .paginated([2])
                .pagination_mode(PaginationMode::Cursor)
        })
        .lists([
            (
                "searched",
                RecordList::new()
                    .searchable([Project::name])
                    .individually_searchable([Project::status]),
            ),
            ("multiple", RecordList::new().default_sort(Project::status)),
            ("custom", RecordList::new().default_sort(Project::active)),
        ]);
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let user = member(1, 7);
        let first = projects.paginate(&user).await?;
        assert_eq!(page_keys(&first), [6, 4]);
        let second = projects
            .paginate(&user)
            .sort(Project::name)
            .cursor(first.next_cursor().unwrap())
            .await?;
        assert_eq!(page_keys(&second), [5, 3]);
        for record in first.items().iter().chain(second.items()) {
            assert!(record.attributes.contains_key("name"));
            assert!(!record.attributes.contains_key("budget"));
        }
        let previous = projects
            .paginate(&user)
            .cursor(second.previous_cursor().unwrap())
            .await?;
        assert_eq!(page_keys(&previous), [6, 4]);
        let searched = || {
            projects
                .paginate(&user)
                .list("searched")
                .search("Oak")
                .column_search(Project::status, "open")
        };
        let first = searched().await?;
        assert_eq!(page_keys(&first), [5, 1]);
        let cursor = first.next_cursor().unwrap();
        assert_eq!(page_keys(&searched().cursor(cursor).await?), [8]);
        assert!(searched().search("Elm").cursor(cursor).await.is_err());
        assert!(
            searched()
                .sort(Project::name)
                .direction(Direction::Desc)
                .cursor(cursor)
                .await
                .is_err()
        );
        for (list, sort) in [("multiple", "status"), ("custom", "active")] {
            let error = projects.paginate(&user).list(list).await.unwrap_err();
            assert!(error.to_string().contains("cursor pagination"));
            assert_eq!(
                projects
                    .paginate(&user)
                    .sort(sort)
                    .await
                    .unwrap_err()
                    .status(),
                422
            );
            let page = projects
                .paginate(&user)
                .list(list)
                .sort(Project::name)
                .await?;
            assert_eq!(page_keys(&page), [6, 4]);
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn named_sorts_cannot_reintroduce_an_unreadable_attribute_as_a_standalone_order() {
    let projects = scoped_projects()
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::budget).readable(false),
        ])
        .list(
            RecordList::new()
                .sort_query("budget", |_, _: Builder<Project>, _| panic!("unreadable"))
                .sort_query("internal", |_, _: Builder<Project>, _| panic!("disabled"))
                .default_sort("budget")
                .default_sort_direction(Direction::Desc),
        )
        .table(|table| {
            table.columns([
                TextColumn::new(Project::name),
                TextColumn::new("internal")
                    .state("Private")
                    .sortable(|_: &User| false),
            ])
        });
    let page = Page::new("settings").content([projects.get_table()]);
    let projects = Arc::new(projects);
    let app = table_app(
        Panel::new("admin")
            .resources([projects.clone()])
            .pages([page]),
    );
    let user = member(1, 7);
    app.scope(async || {
        seed().await?;
        assert_eq!(projects.paginate(&user).await?.items()[0].key, 1);
        for sort in ["budget", "internal"] {
            assert!(projects.paginate(&user).sort(sort).await.is_err());
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    let read = |arguments| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            "projects",
            "getRecords",
            arguments,
            json!({}),
        ))
    };
    let result = read(json!({})).await.assert_ok().json();
    assert_eq!(result["result"]["records"][0]["key"], "1");
    assert!(result["result"].get("sorts").is_none());
    for sort in ["budget", "internal"] {
        read(json!({"sort":sort})).await.assert_status(422);
    }
}

#[laravel::test]
async fn named_sorts_match_calculated_columns_and_respect_the_list_and_column_conditions() {
    let projects = scoped_projects()
        .attributes([Attribute::new(Project::name)])
        .list(
            RecordList::new()
                .sort_query("priority", |_, query: Builder<Project>, direction| {
                    query.order_by(Project::budget.expr().order(direction))
                })
                .default_sort("priority")
                .default_sort_direction(Direction::Desc),
        )
        .lists([("restricted", RecordList::new().sorts([]))])
        .table(|table| {
            table.columns([
                TextColumn::new(Project::name)
                    .sortable_query(|_, _: Builder<Project>, _| panic!("replaced"))
                    .sortable([Project::status, Project::name]),
                TextColumn::new("priority").state("Normal"),
                TextColumn::new("hidden")
                    .state("Normal")
                    .sortable(|_: &User| false)
                    .sortable_query(|_, _: Builder<Project>, _| panic!("disabled")),
            ])
        });
    let table = projects.get_table();
    let page = Page::new("settings").content([table]);
    let projects = Arc::new(projects);
    let app = table_app(
        Panel::new("admin")
            .resources([projects.clone()])
            .pages([page]),
    );
    let user = member(1, 7);
    app.scope(async || {
        seed().await?;
        assert_eq!(projects.paginate(&user).await?.items()[0].key, 8);
        assert_eq!(
            projects.paginate(&user).sort("priority").await?.items()[0].key,
            6
        );
        assert!(
            projects
                .paginate(&user)
                .list("restricted")
                .sort("priority")
                .await
                .is_err()
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
    for (arguments, first) in [
        (json!({}), "8"),
        (json!({"sort":"priority"}), "6"),
        (json!({"sort":"name"}), "4"),
    ] {
        let result = app
            .post(common::PAGE)
            .acting_as(&user)
            .json(common::call("projects", "getRecords", arguments, json!({})))
            .await
            .assert_ok()
            .json();
        assert_eq!(result["result"]["records"][0]["key"], first);
        assert_eq!(result["result"]["columns"][1]["sortable"], true);
        assert_eq!(result["result"]["columns"][2]["sortable"], false);
        assert!(result["result"].get("sorts").is_none());
    }
}

fn assert_query_table_sorts(result: &Value, cursor: bool) {
    if cursor {
        assert!(result.get("sorts").is_none());
        assert_eq!(result["columns"][0]["sortable"], true);
        assert_eq!(result["columns"][1]["sortable"], false);
    } else {
        assert_eq!(
            result["sorts"],
            json!([{"name":"status_then_name", "label":"Status then name"}])
        );
    }
}

fn query_table_cases() -> serde_json::Result<Vec<Value>> {
    let mut cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/query-table.json"))?;
    cases.extend(serde_json::from_str::<Vec<Value>>(include_str!(
        "../../../conformance/list-search.json"
    ))?);
    Ok(cases)
}

#[laravel::test]
async fn standalone_tables_filter_sort_and_page_fixed_and_contextual_queries() {
    let projects = |tenant| {
        Project::query()
            .filter(Project::organization_id.eq(tenant))
            .distinct()
            .order_by(Project::budget)
    };
    let fixed = Table::new()
        .key("fixed")
        .query(|_| async { Ok(User::query()) })
        .query(projects(7));
    let contextual = Table::new().key("contextual").query(User::query()).query(
        move |context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            Ok(projects(user.organization_id))
        },
    );
    let page = Page::new("settings").content(vec![
        project_table(fixed),
        project_table(contextual),
        project_table(Table::new().key("simple").query(projects(7)))
            .pagination_mode(PaginationMode::Simple),
        project_table(Table::new().key("cursor").query(projects(7)))
            .pagination_mode(PaginationMode::Cursor),
    ]);
    let app = table_app(Panel::new("admin").pages([page]));
    app.scope(async || {
        seed().await?;
        let user = member(1, 7);
        for case in query_table_cases()? {
            let keys = match case["mode"].as_str() {
                Some(mode) => &[mode][..],
                None => &["fixed", "contextual"][..],
            };
            for key in keys {
                let arguments = case["arguments"].clone();
                let call = common::call(key, "getRecords", arguments, json!({}));
                let response = app.post(common::PAGE).acting_as(&user).json(call).await;
                if case.get("status").is_some() || case.get("errorField").is_some() {
                    let response = response
                        .assert_status(u16::try_from(case["status"].as_u64().unwrap_or(422))?);
                    if let Some(field) = case["errorField"].as_str() {
                        response.assert_invalid(&[field]);
                    }
                    continue;
                }
                let result = &response.assert_ok().json()["result"];
                for field in ["total", "hasMore", "previousCursor", "nextCursor"] {
                    assert_eq!(result.get(field), case.get(field));
                }
                assert_query_table_sorts(result, case["mode"] == "cursor");
                if case["mode"] == "cursor" {
                    assert!(result.get("page").is_none());
                }
                if let Some(labels) = case["indicators"].as_array() {
                    let actual = result["filterIndicators"].as_array().expect("indicators");
                    let actual_labels = actual.iter().map(|indicator| &indicator["label"]);
                    assert!(actual_labels.eq(labels));
                    if case["arguments"]["filters"]["cost"].get("from").is_some() {
                        assert_eq!(actual[1]["removeField"], "from");
                        assert_eq!(actual[2]["removable"], false);
                    }
                }
                let keys = result["records"]
                    .as_array()
                    .expect("records")
                    .iter()
                    .map(|row| &row["key"])
                    .collect::<Vec<_>>();
                assert_eq!(json!(keys), case["keys"]);
            }
        }
        let open = |table| common::call(table, "openRecord", json!({"key": "6"}), json!({}));
        app.post(common::PAGE)
            .acting_as(&user)
            .json(open("contextual"))
            .await
            .assert_ok()
            .assert_json_path("result", "/projects/6");
        app.post(common::PAGE)
            .acting_as(&member(2, 9))
            .json(open("contextual"))
            .await
            .assert_not_found();
        Project::find_or_fail(6)
            .await?
            .update()
            .organization_id(9)
            .await?;
        app.post(common::PAGE)
            .json(open("fixed"))
            .await
            .assert_not_found();
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("standalone query tables");
}

#[laravel::test]
async fn a_query_table_paginates_by_default_and_can_switch_to_custom_records() {
    let table = || {
        Table::new()
            .query(Project::query())
            .columns([TextColumn::new(Project::name)])
    };
    let custom = table()
        .key("custom")
        .without_query()
        .records(|_, _| async { Ok(Vec::new()) });
    let restored = table()
        .key("restored")
        .records(|_, _| async { Ok(Vec::new()) })
        .without_records();
    let page = Page::new("settings").content(vec![table(), custom, restored]);
    let app = table_app(Panel::new("admin").pages([page]));
    app.get(common::PAGE)
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.props.paginationPageOptions",
            json!([5, 10, 25, 50]),
        )
        .equals("page.schema.0.props.perPage", 10)
        .equals("page.schema.1.props.paginationPageOptions", json!([]))
        .equals(
            "page.schema.2.props.paginationPageOptions",
            json!([5, 10, 25, 50]),
        );
}

#[laravel::test]
async fn a_query_row_is_styled_from_the_attribute_of_a_toggled_off_column() -> laravel::Result<()> {
    let table = Table::new()
        .key("projects")
        .query(Project::query())
        .columns([
            TextColumn::new(Project::name),
            TextColumn::new(Project::status)
                .toggleable(true)
                .toggled_hidden_by_default(true),
        ])
        .record_color(|_, record: Record<String>| async move {
            let status = record.attributes.get("status").and_then(Value::as_str);
            Ok((status == Some("closed")).then_some(Color::Danger))
        });
    let app = table_app(Panel::new("admin").pages([Page::new("settings").content([table])]));
    app.scope(seed).await?;

    let response = app
        .post(common::PAGE)
        .json(common::call("projects", "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .json();

    let records = &response["result"]["records"];
    let colors: Vec<_> = records
        .as_array()
        .expect("records")
        .iter()
        .filter_map(|record| Some((record["key"].as_str()?, record.get("color")?.as_str()?)))
        .collect();
    assert_eq!(colors, [("4", "danger")]);
    assert!(!records.to_string().contains("closed"));
    Ok(())
}

#[test]
#[should_panic(expected = "either a query or custom records")]
fn a_query_table_rejects_custom_records() {
    let table = Table::new()
        .query(Project::query())
        .columns([TextColumn::new(Project::name)])
        .records(|_, _| async { Ok(Vec::new()) });
    let _ = Page::new("settings").content([table]);
}

#[test]
#[should_panic(expected = "a resource supplies its table's records and list")]
fn a_resource_table_definition_rejects_a_query() {
    let _ =
        Resource::<Project, User>::new(Project::query).table(|table| table.query(Project::query()));
}

#[laravel::test]
async fn a_page_may_change_a_resource_tables_list_settings_and_replace_its_query() {
    let projects = Resource::<Project, User>::new(Project::query).table(|table| {
        table
            .columns([TextColumn::new(Project::name)])
            .paginated([2])
    });
    let content = [
        projects
            .get_table()
            .paginated([5])
            .default_sort_direction(Direction::Desc),
        projects
            .get_table()
            .key("replaced")
            .query(Project::query().filter(Project::id.eq(3_u64))),
    ];
    let panel = Panel::new("admin")
        .resources([projects])
        .pages([Page::new("settings").content(content)]);
    let app = table_app(panel);
    app.scope(seed).await.expect("seed projects");
    app.get(common::PAGE)
        .acting_as(&member(1, 7))
        .await
        .assert_inertia()
        .equals("page.schema.0.props.paginationPageOptions", json!([5]))
        .equals("page.schema.0.props.records.0.key", "8")
        .equals("page.schema.1.props.total", 1)
        .equals("page.schema.1.props.records.0.key", "3");
}

#[laravel::test]
async fn a_mounted_table_can_disable_or_replace_the_resources_record_url() {
    let projects = Resource::<_, User>::new(Project::query).table(|table| {
        table
            .columns([TextColumn::new(Project::name)])
            .record_url("/projects")
    });
    let table = || projects.get_table();
    let page = Page::new("settings").content(vec![
        table(),
        table()
            .key("disabled")
            .record_url("/unused")
            .without_record_url(),
        table()
            .key("replaced")
            .without_record_url()
            .record_url("/overview".to_owned()),
    ]);
    let app = table_app(Panel::new("admin").resources([projects]).pages([page]));
    app.scope(seed).await.expect("seed projects");
    let user = member(1, 7);
    app.get(common::PAGE)
        .acting_as(&user)
        .await
        .assert_inertia()
        .equals("page.schema.0.props.hasRecordUrl", true)
        .equals("page.schema.1.props.hasRecordUrl", false)
        .equals("page.schema.2.props.hasRecordUrl", true);
    let open = |table| {
        app.post(common::PAGE).acting_as(&user).json(common::call(
            table,
            "openRecord",
            json!({"key":"1"}),
            json!({}),
        ))
    };
    open("projects")
        .await
        .assert_ok()
        .assert_json_path("result", "/projects");
    open("disabled").await.assert_not_found();
    open("replaced")
        .await
        .assert_ok()
        .assert_json_path("result", "/overview");
}

#[laravel::test]
async fn embedded_tables_require_login_and_recheck_the_resource_and_table_without_a_page() {
    let projects = scoped_projects()
        .authorize_resource_using(|user: &User| user.id != 3)
        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name).sortable(true),
                    TextColumn::new(Project::status),
                ])
                .filters([TextFilter::new(Project::status)])
                .paginated([2, 5])
                .embeddable(false)
                .embeddable(|context: Context| async move {
                    Ok(context.request().header("x-private").is_none())
                })
        });
    let private = scoped_projects().slug("private").table(|table| {
        table
            .columns([TextColumn::new(Project::name)])
            .embeddable(false)
    });
    let unconfigured = scoped_projects().slug("unconfigured");
    let app = table_app(
        Panel::new("admin")
            .pages([])
            .middleware(identify_user)
            .resources([projects, private, unconfigured]),
    );
    app.scope(seed).await.unwrap();
    let url = "/admin/_schemas/resources/projects";
    let read = common::call(
        "projects",
        "getRecords",
        json!({"sort":"name", "direction":"desc", "filters":{"status":"open"}}),
        json!({}),
    );
    app.get(url).await.assert_unauthorized();
    app.post(url).json(&read).await.assert_unauthorized();
    let user = member(1, 7);
    let schema = app
        .get(url)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_json_path("methodsUrl", url)
        .json();
    assert_eq!(schema["schema"].as_array().unwrap().len(), 1);
    assert_eq!(schema["schema"][0]["type"], "table");
    app.post(url)
        .acting_as(&user)
        .json(&read)
        .await
        .assert_ok()
        .assert_json_path("result.total", 5)
        .assert_json_path("result.records.0.key", "8");
    app.get(format!("{url}?list=active"))
        .acting_as(&user)
        .await
        .assert_status(422);
    for slug in ["private", "unconfigured"] {
        app.get(format!("/admin/_schemas/resources/{slug}"))
            .acting_as(&user)
            .await
            .assert_not_found();
    }
    app.get(url)
        .acting_as(&user)
        .header("x-private", "true")
        .await
        .assert_not_found();
    app.post(url)
        .acting_as(&user)
        .header("x-private", "true")
        .json(&read)
        .await
        .assert_not_found();
    let denied = member(3, 7);
    app.get(url).acting_as(&denied).await.assert_forbidden();
    app.post(url)
        .acting_as(&denied)
        .json(&read)
        .await
        .assert_forbidden();
}

#[laravel::test]
async fn embedded_tables_use_verified_request_extensions_and_preserve_policy_statuses() {
    let projects = Resource::new(Project::query)
        .authorize_resource_using(ProjectPolicy::view_any)
        .modify_query_using(|access: &Access, query| {
            query.filter(Project::organization_id.eq(access.tenant))
        })
        .table(|table| {
            table
                .columns([TextColumn::new(Project::name)])
                .paginated([10])
        });
    let app = table_app(
        Panel::new("admin")
            .middleware(membership)
            .resources([projects]),
    );
    app.scope(seed).await.unwrap();
    let url = "/admin/_schemas/resources/projects";
    let read = common::call("projects", "getRecords", json!({}), json!({}));
    app.get(url).acting_as(&member(1, 7)).await.assert_ok();
    app.post(url)
        .acting_as(&member(1, 7))
        .json(&read)
        .await
        .assert_ok();
    app.post(url)
        .acting_as(&member(3, 7))
        .json(&read)
        .await
        .assert_not_found();
}

#[laravel::test]
async fn resource_pages_hide_missing_callers_without_hiding_policy_errors() {
    let projects = Resource::<_, User>::new(Project::query)
        .authorize_resource_using(|_: &User| async { Err::<bool, _>(laravel::abort(503)) })
        .pages([("index", Page::route("/"))]);
    let catalogue = Resource::<_, Access>::new(Project::query)
        .slug("catalogue")
        .pages_from_extension([("index", Page::route("/"))]);
    let panel = Panel::new("staff")
        .resources([projects])
        .resources([catalogue]);
    let app = common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create();
    app.get("/staff")
        .await
        .assert_redirect_to("/staff/dashboard");
    app.get("/staff/dashboard")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("panel.navigation.0.items.0.label", "Dashboard")
        .missing("panel.navigation.0.items.1");
    for (path, status) in [("/staff/projects", 401), ("/staff/catalogue", 403)] {
        app.get(path).await.assert_status(status);
        app.post(path)
            .json(common::call("example", "action", json!({}), json!({})))
            .await
            .assert_status(status);
    }
    app.get("/staff/dashboard")
        .acting_as(&editor())
        .await
        .assert_status(503);
}

#[laravel::test]
async fn a_resource_page_table_reads_through_the_registered_resource_with_its_slug() {
    let registered =
        scoped_projects().table(|table| table.columns([TextColumn::new(Project::name)]));
    // The page's table and its URL come from this resource; its records from the registered one.
    let unscoped = Resource::<Project, User>::new(Project::query).table(|table| {
        table
            .columns([TextColumn::new(Project::name)])
            .record_url("/projects")
    });
    let other_access = Resource::<Project, Access>::new(Project::query)
        .table(|table| table.columns([TextColumn::new(Project::name)]));
    let missing = Resource::<Project, User>::new(Project::query)
        .slug("missing")
        .table(|table| table.columns([TextColumn::new(Project::name)]));
    let pages = [
        Page::new("settings").content([unscoped.get_table()]),
        Page::new("other").content([other_access.get_table_from_extension()]),
        Page::new("missing").content([missing.get_table()]),
    ];
    let panel = Panel::new("admin")
        .middleware(membership)
        .resources([registered])
        .pages(pages);
    let app = table_app(panel);
    app.scope(async || {
        seed().await?;
        let user = member(2, 9);
        let call = |component, method, arguments| {
            app.post(common::PAGE).acting_as(&user).json(common::call(
                component,
                method,
                arguments,
                json!({}),
            ))
        };
        call("projects", "getRecords", json!({}))
            .await
            .assert_ok()
            .assert_json_path("result.total", 1)
            .assert_json_path("result.records.0.key", "2");
        call("projects", "openRecord", json!({"key":"1"}))
            .await
            .assert_not_found();
        call("projects", "openRecord", json!({"key":"2"}))
            .await
            .assert_ok()
            .assert_json_path("result", "/projects");
        for path in ["/admin/other", "/admin/missing"] {
            app.get(path).acting_as(&user).await.assert_server_error();
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("registered resource reads");
}

#[laravel::test]
async fn record_actions_recheck_the_named_list_current_page_and_policies() -> laravel::Result<()> {
    let projects = Resource::new(Project::query)
        .authorize_resource_using(ProjectPolicy::view_any)
        .authorize_record_using(ProjectPolicy::view)
        .modify_query_using(|access: &Access, query| {
            query.filter(Project::organization_id.eq(access.tenant))
        })
        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])
        .table(|table| {
            table
                .columns([TextColumn::new(Project::name)
                    .sortable(true)
                    .searchable(true)
                    .searchable_is_individual(true)])
                .filters([TextFilter::new(Project::name)])
                .paginated([2])
                .record_actions([Action::new("inspect")
                    .authorize(|context: Context| async move {
                        Ok(context.subject::<Project>()?.or_abort(404)?.budget > 20)
                    })
                    .action(Method::write(|context, arguments: Value| async move {
                        let project = context.subject::<Project>()?.or_abort(404)?;
                        Ok(json!([project.name, project.organization_id, arguments]))
                    }))])
                .record_action(|context: Context| async move {
                    let project = context.subject::<Project>()?.or_abort(404)?;
                    Ok(project.active.then(|| "inspect".to_owned()))
                })
        });
    let table = projects.get_table_for_list_from_extension("active");
    let app = table_app(
        Panel::new("admin")
            .middleware(membership)
            .resources([projects])
            .pages([Page::new("settings").content([table])]),
    );
    app.scope(seed).await?;
    let user = member(1, 7);
    let name = "projects:active";
    let page = app
        .post(common::PAGE)
        .acting_as(&user)
        .json(common::call(name, "getRecords", json!({}), json!({})))
        .await
        .assert_ok()
        .assert_dont_see("budget")
        .json();
    assert_eq!(
        page["result"]["records"][0]["recordAction"],
        "projects:active.recordActions-31.inspect"
    );
    assert!(page["result"]["records"][1].get("recordActions").is_none());
    let run = |user: &User, key: &str, mut selection: Value| {
        selection["component"] = json!(name);
        selection["key"] = json!(key);
        app.post(common::PAGE).acting_as(user).json(json!({
            "component":common::record_action_component(name, key, "inspect"),
            "method":"action", "table":selection, "arguments":{"key":"2"}
        }))
    };
    for key in ["2", "3", "4", "5"] {
        run(&user, key, json!({})).await.assert_not_found();
    }
    run(&member(3, 7), "1", json!({})).await.assert_not_found();
    for selection in [
        json!({"selection":"other-page"}),
        json!({"page":9}),
        json!({"filters":{"name":"Ash"}}),
        json!({"search":"Ash"}),
        json!({"columnSearches":{"name":"Ash"}}),
        json!({"sort":"name","direction":"desc"}),
    ] {
        run(&user, "1", selection).await.assert_not_found();
    }
    for selection in [
        json!({"page":2}),
        json!({"filters":{"name":"Oak"}}),
        json!({"search":"Oak","columnSearches":{"name":"Oak"}}),
    ] {
        run(&user, "5", selection).await.assert_ok();
    }
    run(&user, "1", json!({"sort":"budget"}))
        .await
        .assert_status(422);
    app.scope(async || {
        let mut project = Project::find_or_fail(1).await?;
        project.update().name("Pine").await?;
        run(&user, "1", json!({}))
            .await
            .assert_ok()
            .assert_json_path("result", json!(["Pine", 7, {"key":"2"}]));
        project.update().budget(10).await?;
        run(&user, "1", json!({})).await.assert_not_found();
        project.update().budget(60).active(false).await?;
        run(&user, "1", json!({})).await.assert_not_found();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn a_bound_table_resolves_its_named_list_once_and_rechecks_the_page_when_opening_a_row() {
    let calls = Arc::new(AtomicUsize::new(0));
    let counter = Arc::clone(&calls);
    let projects = Resource::new(Project::query)
        .authorize_resource_using(ProjectPolicy::view_any)
        .authorize_record_using(ProjectPolicy::view)
        .modify_query_using(|access: &Access, query| {
            query.filter(Project::organization_id.eq(access.tenant))
        })
        .list(RecordList::new().default_pagination_page_option(2))
        .lists([("active", RecordList::new().filter(Project::active.eq(true)))])
        .table(move |table| {
            let counter = Arc::clone(&counter);
            table
                .columns((
                    TextColumn::new(Project::name).sortable(true),
                    Column::custom(Project::status, "status-column"),
                ))
                .filters([
                    SelectFilter::new(Project::status).options(move |_: &Access| {
                        counter.fetch_add(1, Ordering::Relaxed);
                        [("open", "Open"), ("closed", "Closed")]
                    }),
                ])
                .default_sort(Project::name)
                .paginated([5, 2])
                .record_url(|_, record: Record<String>| async move {
                    assert_eq!(record.attributes.len(), 2);
                    Ok(format!("/projects/{}", record.key))
                })
        });
    let table = projects.get_table_for_list_from_extension("active");
    let panel = Panel::new("admin")
        .middleware(membership)
        .resources([projects])
        .pages([Page::new("settings").content([table])]);
    let app = table_app(panel);
    app.scope(async || {
        seed().await?;
        let user = member(1, 7);
        app.get(common::PAGE).await.assert_forbidden();
        app.get(common::PAGE)
            .acting_as(&user)
            .await
            .assert_inertia()
            .equals("page.schema.0.key", "projects:active")
            .equals("page.schema.0.props.total", 5)
            .equals("page.schema.0.props.perPage", 2)
            .equals("page.schema.0.props.records.0.key", "6")
            .equals(
                "page.schema.0.props.records.1.cells.1.props.state",
                "closed",
            );
        assert_eq!(calls.load(Ordering::Relaxed), 1);
        let call = |method, input| common::call("projects:active", method, input, json!({}));
        app.post(common::PAGE)
            .acting_as(&user)
            .json(call(
                "getRecords",
                json!({"filters":{"status":"open"},"page":3}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.page", 2)
            .assert_json_path("result.records.1.cells.1.props.state", "open")
            .assert_dont_see("emptyState")
            .assert_json_path("result.total", 4)
            .assert_json_path("result.filters.0.props.options.0.label", "Open")
            .assert_json_path("result.columns.0.sortable", true)
            .assert_json_path("result.paginationPageOptions", json!([5, 2]));
        assert_eq!(calls.load(Ordering::Relaxed), 3);
        for key in ["1", "2", "3", "06"] {
            app.post(common::PAGE)
                .acting_as(&user)
                .json(call("openRecord", json!({"key":key})))
                .await
                .assert_not_found();
        }
        // The table checks the page, not the record policy, before opening a row.
        app.post(common::PAGE)
            .acting_as(&user)
            .json(call("openRecord", json!({"key":"4"})))
            .await
            .assert_ok()
            .assert_json_path("result", "/projects/4");
        app.post(common::PAGE)
            .acting_as(&user)
            .json(call("openRecord", json!({"key":"1", "page":2})))
            .await
            .assert_ok()
            .assert_json_path("result", "/projects/1");
        app.post(common::PAGE)
            .acting_as(&member(3, 7))
            .json(call("getRecords", json!({})))
            .await
            .assert_not_found();
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("resource table");
}

#[laravel::test]
async fn a_page_table_overrides_or_clears_the_resource_empty_state_and_heading_independently() {
    let projects = Resource::<Project, User>::new(Project::query).table(|table| {
        table
            .columns([TextColumn::new(Project::name)])
            .empty_state_heading("No projects")
            .empty_state(|_, empty_state: EmptyState| async move {
                Ok(empty_state.description("Create a project."))
            })
    });
    let content = [
        projects
            .get_table()
            .empty_state_heading("No active projects")
            .empty_state(Text::new("Replaced"))
            .without_empty_state(),
        projects
            .get_table()
            .key("recent")
            .empty_state(|_, empty_state: EmptyState| async move {
                Ok(empty_state.description("Try changing the filters."))
            }),
    ];
    let panel = Panel::new("admin")
        .resources([projects])
        .pages([Page::new("settings").content(content)]);
    let app = table_app(panel);
    app.get(common::PAGE)
        .acting_as(&member(1, 7))
        .await
        .assert_inertia()
        .equals(
            "page.schema.0.schema.0.schema.0.props.heading",
            "No active projects",
        )
        .equals(
            "page.schema.0.schema.0.schema.0.props.description",
            Value::Null,
        )
        .equals(
            "page.schema.1.schema.0.schema.0.props.heading",
            "No projects",
        )
        .equals(
            "page.schema.1.schema.0.schema.0.props.description",
            "Try changing the filters.",
        );
}

#[laravel::test]
async fn named_list_tables_key_by_slug_and_list_and_name_the_plural_model_label_when_empty() {
    let projects = Resource::<Project, User>::new(Project::query)
        .plural_model_label("initiatives")
        .lists([
            ("open", RecordList::new().filter(Project::status.eq("open"))),
            (
                "closed",
                RecordList::new().filter(Project::status.eq("closed")),
            ),
        ])
        .table(|table| table.columns([TextColumn::new(Project::name)]));
    let content = vec![
        projects.get_table(),
        projects.get_table_for_list("open"),
        projects.get_table_for_list("closed"),
        projects.get_table_for_list("open").key("mine"),
    ];
    let panel = Panel::new("admin")
        .resources([projects])
        .pages([Page::new("settings").content(content)]);
    let app = table_app(panel);
    app.scope(async || {
        let user = member(1, 7);
        app.get(common::PAGE)
            .acting_as(&user)
            .await
            .assert_inertia()
            .equals("page.schema.0.key", "projects")
            .equals("page.schema.1.key", "projects:open")
            .equals("page.schema.2.key", "projects:closed")
            .equals("page.schema.3.key", "mine")
            .equals(
                "page.schema.1.schema.0.schema.0.props.heading",
                "No initiatives",
            );
        let cases = seed().await?;
        let projects = cases["projects"].as_array().expect("projects");
        let count = |status: &str| {
            projects
                .iter()
                .filter(|project| project["status"] == status)
                .count()
        };
        for (component, total) in [
            ("projects", projects.len()),
            ("projects:open", count("open")),
            ("projects:closed", count("closed")),
        ] {
            app.post(common::PAGE)
                .acting_as(&user)
                .json(common::call(component, "getRecords", json!({}), json!({})))
                .await
                .assert_ok()
                .assert_json_path("result.total", total);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("named list tables");
}

#[laravel::test]
async fn only_direct_bindings_infer_attributes_and_explicit_lists_override_table_defaults() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query)
            .table(|table| {
                table
                    .columns((
                        TextColumn::new(Project::name)
                            .sortable(true)
                            .format_state_using::<_, _, Value>(|_, _| async {
                                panic!("direct reads must not render cells")
                            }),
                        Column::custom("status", "status-column"),
                        TextColumn::new(Project::budget).state("private"),
                    ))
                    .filters([TextFilter::new(Project::status)])
                    .default_sort("name")
                    .paginated([2])
            })
            .list(RecordList::new().filters(|(): &(), filters: Vec<_>| {
                assert_eq!(filters.len(), 1);
                filters
            }))
            .lists([(
                "plain",
                RecordList::new()
                    .without_default_sort()
                    .only(["status"])
                    .filters(Vec::new()),
            )]);
        let record = projects.find(&(), 1).await?.expect("project");
        assert_eq!(
            json!(record.attributes),
            json!({"name":"Oak", "status":"open"})
        );
        let page = projects.paginate(&()).filter("status", "open").await?;
        assert_eq!(page.per_page(), 2);
        assert_eq!(page.items()[0].key, 2);
        assert_eq!(projects.paginate(&()).sort("name").await?.total(), Some(7));
        assert!(projects.paginate(&()).sort("budget").await.is_err());
        let page = projects.paginate(&()).list("plain").await?;
        assert_eq!(json!(page.items()[0].attributes), json!({"status":"open"}));
        assert!(
            projects
                .paginate(&())
                .list("plain")
                .filter("status", "open")
                .await
                .is_err()
        );
        let projects = projects.without_list();
        assert!(projects.paginate(&()).await.is_err());
        assert_eq!(projects.paginate(&()).list("plain").await?.per_page(), 10);
        let projects = projects.attributes(|(): &()| Vec::<Attribute<()>>::new());
        assert!(
            projects
                .find(&(), 1)
                .await?
                .expect("project")
                .attributes
                .is_empty()
        );
        assert!(
            projects.paginate(&()).list("plain").await?.items()[0]
                .attributes
                .is_empty()
        );
        let projects = projects.without_attributes();
        assert_eq!(
            projects.find(&(), 1).await?.unwrap().attributes["name"],
            "Oak"
        );
        assert_eq!(
            projects.paginate(&()).list("plain").await?.items()[0].attributes["status"],
            "open"
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("table defaults");
}

#[laravel::test]
async fn scalar_filter_defaults_narrow_table_queries_but_not_direct_list_reads() {
    let projects = Resource::<Project, User>::new(Project::query)
        .attributes([
            Attribute::new(Project::name),
            Attribute::new(Project::status),
            Attribute::new(Project::budget).readable(false),
        ])
        .modify_query_using(|user, query| {
            query.filter(Project::organization_id.eq(user.organization_id))
        })
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name),
                    TextColumn::new(Project::status),
                ])
                .filters((
                    TextFilter::new(Project::name)
                        .default(|user: &User| (user.organization_id == 7).then_some("Ash")),
                    TextFilter::new(Project::budget).default(|_: &User| -> &str {
                        panic!("an unavailable filter must not evaluate its default")
                    }),
                    SelectFilter::new(Project::status)
                        .options([("open", "Open"), ("closed", "Closed")])
                        .default("open"),
                ))
        });
    let projects = Arc::new(projects);
    let content = [projects.get_table()];
    let panel = Panel::new("admin")
        .resources([Arc::clone(&projects)])
        .pages([Page::new("settings").content(content)]);
    let app = table_app(panel);
    app.scope(async || {
        seed().await?;
        assert_eq!(projects.paginate(&member(1, 7)).await?.total(), Some(6));
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("read the list without defaults");
    page(&acting_as(&app, &member(1, 7)), common::PAGE)
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([6])
        .remove_table_filters()
        .await
        .assert_count_table_records(6)
        .filter_table("status", "closed")
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([4])
        .reset_table_filters()
        .await
        .assert_count_table_records(1)
        .assert_can_see_table_records([6]);
    app.post(common::PAGE)
        .acting_as(&member(1, 7))
        .json(common::call(
            "projects",
            "getRecords",
            json!({"filters":{"name":"Oak", "status":"invalid"}, "resetFilters":["status"]}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path(
            "result.appliedFilters",
            json!({"name":"Oak", "status":"open"}),
        )
        .assert_json_path("result.total", 3);
    page(&acting_as(&app, &member(2, 9)), common::PAGE)
        .await
        .assert_can_see_table_records([2])
        .assert_schema_component_exists_using("projects", |props| {
            props["appliedFilters"] == json!({"status":"open"})
        });
}

#[laravel::test]
async fn a_resource_table_reads_its_bound_columns_and_text_filters_keep_the_column_type() {
    let projects = Resource::<Project, User>::new(Project::query)
        .attributes([
            Attribute::new("name").sortable(true),
            Attribute::new("active"),
            Attribute::new("budget"),
            Attribute::new("status").readable(false),
        ])
        .table(|table| {
            table
                .columns((
                    TextColumn::new(Project::name),
                    TextColumn::new("budget"),
                    TextColumn::new(Project::active),
                    TextColumn::new(Project::status).sortable(true),
                ))
                .filters([
                    TextFilter::new(Project::budget),
                    TextFilter::new(Project::active),
                    TextFilter::new("stage").attribute("status"),
                ])
        });
    let content = [
        projects.get_table(),
        projects.get_table().key("custom").columns((
            TextColumn::new("name").sortable(false),
            TextColumn::new(Project::id),
            TextColumn::new("status"),
        )),
    ];
    let panel = Panel::new("admin")
        .resources([projects])
        .pages([Page::new("settings").content(content)]);
    let app = table_app(panel);
    app.scope(async || {
        seed().await?;
        let user = member(1, 7);
        app.get(common::PAGE).await.assert_status(401);
        app.get(common::PAGE)
            .acting_as(&user)
            .await
            .assert_inertia()
            .equals("page.schema.0.props.columns.0.sortable", false)
            .equals(
                "page.schema.0.props.columns",
                json!([
                    {"name":"name", "label":"Name", "sortable":false},
                    {"name":"budget", "label":"Budget", "sortable":false},
                    {"name":"active", "label":"Active", "sortable":false},
                ]),
            )
            .equals(
                "page.schema.1.props.columns",
                json!([
                    {"name":"name", "label":"Name", "sortable":false},
                ]),
            );
        let call =
            |component, arguments| common::call(component, "getRecords", arguments, json!({}));
        app.post(common::PAGE)
            .acting_as(&user)
            .json(call(
                "projects",
                json!({"filters":{"budget":"50", "active":"false"}}),
            ))
            .await
            .assert_ok()
            .assert_json_path("result.total", 1)
            .assert_json_path("result.records.0.key", "3")
            .assert_json_path("result.filters.1.props.name", "active");
        for (component, arguments, field) in [
            ("custom", json!({"sort":"name"}), "sort"),
            ("projects", json!({"sort":"name"}), "sort"),
            ("projects", json!({"sort":"status"}), "sort"),
            (
                "projects",
                json!({"filters":{"stage":"open"}}),
                "filters.stage",
            ),
            (
                "projects",
                json!({"filters":{"active":"wrong"}}),
                "filters.active",
            ),
            ("projects", json!({"page":0}), "page"),
            ("projects", json!({"perPage":3}), "perPage"),
            ("projects", json!({"direction":"invalid"}), "direction"),
        ] {
            app.post(common::PAGE)
                .acting_as(&user)
                .json(call(component, arguments))
                .await
                .assert_status(422)
                .assert_invalid(&[&format!("arguments.{field}")]);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("user table");
}

#[laravel::test]
async fn shared_reads_apply_the_current_callers_access_to_each_panels_resource() {
    let panels = panels();
    let app = common::configure(panels.clone().into_values())
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        let cases = seed().await?;
        let resource = |case: &Value| {
            panels[case["panel"].as_str().expect("panel")].resource::<Project, Access>("projects")
        };

        for case in cases["records"].as_array().expect("records") {
            let access = Access::from_case(case);
            let key = case["key"].as_u64().expect("key");
            let mut query = resource(case)?.find(&access, key);
            if let Some(only) = case["only"].as_array() {
                query = query.only(only.iter().map(|name| name.as_str().expect("attribute")));
            }
            let record = query.await?;
            assert_eq!(
                record.as_ref().map(|record| record.key),
                (!case["attributes"].is_null()).then_some(key),
                "{case}"
            );
            assert_eq!(
                json!(record.map(|record| record.attributes)),
                case["attributes"],
                "{case}"
            );
        }

        let projects = cases["projects"].as_array().expect("projects");
        for case in cases["lists"].as_array().expect("lists") {
            let page = paginate(resource(case)?, &Access::from_case(case), case).await?;
            assert_eq!(page.total().expect("counted list"), case["total"], "{case}");
            let keys = page
                .items()
                .iter()
                .map(|record| record.key)
                .collect::<Vec<_>>();
            assert_eq!(json!(keys), case["keys"], "{case}");
            for record in page.items() {
                let row = projects
                    .iter()
                    .find(|row| row["id"] == record.key)
                    .expect("project");
                let expected = case["attributes"]
                    .as_array()
                    .expect("attributes")
                    .iter()
                    .map(|attribute| {
                        let name = attribute.as_str().expect("attribute");
                        (name.to_owned(), row[name].clone())
                    })
                    .collect::<Map<_, _>>();
                assert_eq!(record.attributes, expected, "{case}");
            }
        }

        let staff = panels["staff"].resource::<Project, Access>("projects")?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        for options in cases["invalidLists"].as_array().expect("invalid lists") {
            assert!(
                paginate(staff, &access, options).await.is_err(),
                "{options}"
            );
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("shared resource reads");
}

#[laravel::test]
async fn the_resource_policy_runs_before_both_queries_and_the_record_policy_is_independent() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let open = Project::query().find(1).await?.expect("open project");
        let closed = Project::query().find(4).await?.expect("closed project");
        let projects = Resource::new(Project::query)
            .authorize_resource_using(|_: &Access| true)
            .authorize_resource_using(ProjectPolicy::view_any)
            .authorize_record_using(ProjectPolicy::view);
        let blocked = Access {
            tenant: 7,
            manager: false,
            blocked: true,
        };
        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });

        assert_eq!(
            projects.view_any_authorization_response(&blocked).await?,
            auth::Access::deny_as_not_found()
        );
        assert!(!projects.can_view_any(&blocked).await?);
        assert_eq!(
            projects
                .authorize_view_any(&blocked)
                .await
                .unwrap_err()
                .status(),
            404
        );
        assert!(projects.find(&blocked, 1).await?.is_none());
        assert_eq!(
            projects
                .paginate(&blocked)
                .list("unknown")
                .await
                .unwrap_err()
                .status(),
            404
        );
        assert!(projects.can_view(&blocked, &open).await?);
        projects.authorize_view(&blocked, &open).await?;
        assert_eq!(
            projects
                .view_authorization_response(&blocked, &closed)
                .await?,
            auth::Access::deny("Managers only.")
        );
        assert!(!projects.can_view(&blocked, &closed).await?);
        assert_eq!(
            projects
                .authorize_view(&blocked, &closed)
                .await
                .unwrap_err()
                .to_string(),
            "Managers only."
        );
        assert_eq!(queries.load(Ordering::Relaxed), 0);

        let member = Access {
            blocked: false,
            ..blocked
        };
        projects.authorize_view_any(&member).await?;
        assert!(projects.find(&member, 4).await?.is_none());
        assert_eq!(projects.paginate(&member).await?.total(), Some(7));
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("resource and record policies");
}

async fn view_project(access: &Access, project: &Project) -> laravel::Result<auth::Access> {
    if access.tenant != project.organization_id {
        return Err(laravel::Error::msg("missing membership"));
    }

    Ok(access.manager.into())
}

#[laravel::test]
async fn a_denied_record_is_unavailable_but_a_policy_error_propagates() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query).authorize_record_using(view_project);
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        assert!(projects.find(&access, 1).await?.is_none());
        assert!(projects.find(&access, 2).await.is_err());
        let projects = projects.authorize_resource_using(|_: &Access| async {
            Err::<bool, _>(laravel::Error::msg("membership lookup failed"))
        });
        assert_eq!(
            projects
                .can_view_any(&access)
                .await
                .unwrap_err()
                .to_string(),
            "membership lookup failed"
        );
        assert_eq!(
            projects.find(&access, 1).await.unwrap_err().to_string(),
            "membership lookup failed"
        );
        assert_eq!(
            projects.paginate(&access).await.unwrap_err().to_string(),
            "membership lookup failed"
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("async policy");
}

#[model(table = "regions", route_key = "name")]
struct SalesRegion {
    #[key]
    code: String,
    #[column("region_name")]
    name: String,
}

#[laravel::test]
async fn a_panel_uses_the_model_name_key_and_mapped_columns_and_keeps_earlier_registrations() {
    let panel = Panel::new("staff")
        .resources(
            [Resource::<_, Access>::new(Project::query).attributes([Attribute::new("name")])],
        )
        .resources([
            RegisteredResource::from(Resource::<_, Access>::new(Project::query).slug("work")),
            Resource::<_, Access>::new(SalesRegion::query)
                .slug("work")
                .without_slug()
                .attributes(|_: &Access| [Attribute::new(SalesRegion::name).sortable(true)])
                .list(
                    RecordList::new()
                        .only([SalesRegion::name])
                        .filters([TextFilter::new("name")])
                        .sorts([SalesRegion::name])
                        .default_sort(SalesRegion::name)
                        .default_sort_direction(Direction::Desc),
                )
                .into(),
        ]);
    let app = common::configure([panel.clone()])
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        assert!(panel.resource::<Project, Access>("projects").is_ok());
        assert!(panel.resource::<Project, Access>("sales-regions").is_err());
        let projects = panel.resource::<Project, Access>("work")?;
        assert!(
            projects
                .find(&access, 3)
                .await?
                .expect("project")
                .attributes
                .is_empty()
        );
        assert_eq!(projects.paginate(&access).await?.per_page(), 10);

        db::table("regions")
            .insert([
                values! {code: "CA", region_name: "North"},
                values! {code: "US", region_name: "North"},
                values! {code: "AU", region_name: "South"},
            ])
            .await?;
        let regions = panel.resource::<SalesRegion, Access>("sales-regions")?;
        let region = regions
            .find(&access, "CA".to_owned())
            .only([SalesRegion::name])
            .await?
            .expect("region");
        assert_eq!(region.key, "CA");
        assert_eq!(region.attributes["name"], "North");
        assert_eq!(regions.paginate(&access).await?.items()[0].key, "AU");
        let ascending = regions.paginate(&access).sort(SalesRegion::name).await?;
        assert_eq!(ascending.items()[0].key, "CA");
        let north = regions
            .paginate(&access)
            .filter(SalesRegion::name, "North")
            .await?;
        assert_eq!(north.total(), Some(2));
        assert_eq!(north.items()[0].key, "US");
        assert!(regions.paginate(&access).sort("region_name").await.is_err());
        let regions = regions.paginate(&access).filter("name", "North").await?;
        assert_eq!(regions.items()[0].key, "US");
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("registered resources");
}

#[laravel::test]
async fn columns_from_a_different_model_cannot_stand_in_for_a_field_of_the_same_name() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = || {
            Resource::new(Project::query)
                .attributes([Attribute::new(Project::name).sortable(true)])
                .list(RecordList::new().filters([TextFilter::new(Project::name)]))
        };
        let foreign = SalesRegion::name;
        assert!(projects().find(&(), 1).only([foreign]).await.is_err());
        assert!(projects().paginate(&()).sort(foreign).await.is_err());
        assert!(
            projects()
                .paginate(&())
                .filter(foreign, "Oak")
                .await
                .is_err()
        );
        assert!(
            projects()
                .attributes([Attribute::new(foreign)])
                .paginate(&())
                .await
                .is_err()
        );
        assert!(
            projects()
                .list(RecordList::new().only([foreign]))
                .paginate(&())
                .await
                .is_err()
        );
        assert!(
            projects()
                .list(RecordList::new().sorts([foreign]))
                .paginate(&())
                .sort("name")
                .await
                .is_err()
        );
        assert!(
            projects()
                .list(RecordList::new().default_sort(foreign))
                .paginate(&())
                .await
                .is_err()
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("foreign columns");
}

#[model]
struct Invoice {
    #[key]
    #[column("invoice_uuid")]
    code: Uuid,
    #[column("organization_uuid")]
    organization_id: Uuid,
    reference: String,
}

#[laravel::test]
async fn filters_bind_uuid_keys_and_typed_columns_without_converting_text() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let key = uuid();
        let organization = uuid();
        let reference = organization.simple().to_string();
        db::table("invoices")
            .insert([
                values! {invoice_uuid: key, organization_uuid: organization, reference: "First"},
                values! {invoice_uuid: uuid(), organization_uuid: uuid(), reference: &reference},
            ])
            .await?;
        let invoices = Resource::new(Invoice::query)
            .attributes([
                Attribute::new("code"),
                Attribute::new("organization_id"),
                Attribute::new("reference"),
            ])
            .list(RecordList::new().filters([
                TextFilter::new("invoice").attribute("code"),
                TextFilter::new(Invoice::organization_id),
                TextFilter::new("organization").attribute(Invoice::organization_id),
                TextFilter::new("reference"),
            ]))
            .lists([(
                "selected",
                RecordList::new().filters([SelectFilter::new(Invoice::organization_id)
                    .attribute(Invoice::reference)
                    .without_attribute()
                    .options([(reference.as_str(), "Office")])]),
            )]);
        for name in ["organization_id", "organization"] {
            let page = invoices
                .paginate(&())
                .filter(name, reference.as_str())
                .await?;
            assert_eq!(page.total(), Some(1));
            assert_eq!(page.items()[0].key, key);
            assert!(
                invoices
                    .paginate(&())
                    .filter(name, "invalid")
                    .await
                    .is_err()
            );
        }
        assert!(
            invoices
                .paginate(&())
                .filter("organization_uuid", reference.as_str())
                .await
                .is_err()
        );
        let selected = invoices
            .paginate(&())
            .list("selected")
            .filter("organization_id", reference.as_str())
            .await?;
        assert_eq!(selected.items()[0].key, key);
        let page = invoices
            .paginate(&())
            .filter("invoice", key.simple().to_string())
            .await?;
        assert_eq!(page.total(), Some(1));
        assert_eq!(page.items()[0].key, key);
        let remapped = invoices
            .paginate(&())
            .filter("reference", reference.as_str())
            .await?;
        assert_eq!(remapped.total(), Some(1));
        assert_ne!(remapped.items()[0].key, key);
        assert!(
            invoices
                .paginate(&())
                .filter("invoice", "invalid")
                .await
                .is_err()
        );

        let invoices = invoices.list(
            RecordList::new()
                .filters([TextFilter::new(Invoice::organization_id).attribute("reference")]),
        );
        let page = invoices
            .paginate(&())
            .filter("organization_id", reference)
            .await?;
        assert_eq!(page.total(), Some(1));
        assert_eq!(page.items()[0].key, remapped.items()[0].key);
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("UUID key filtering");
}

#[model(table = "projects")]
struct AliasedProject {
    id: u64,
    status: String,
    #[column("status")]
    state: String,
}

#[test]
#[should_panic(expected = "column [status] maps to multiple model fields")]
fn a_typed_filter_requires_a_unique_field_for_its_column() {
    let _ = TextFilter::<()>::new(AliasedProject::state);
}

#[derive(Clone, Debug, Serialize, Deserialize, db::Embed)]
struct Details {
    name: String,
    status: String,
}

#[model(table = "projects")]
struct EmbeddedProject {
    id: u64,
    #[embed(prefix = "")]
    details: Details,
}

#[laravel::test]
async fn a_filter_cannot_target_an_attribute_spanning_multiple_columns() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        let projects = Resource::new(EmbeddedProject::query)
            .attributes([Attribute::new("details")])
            .list(RecordList::new().filters([TextFilter::new(EmbeddedProject::details.status)]));
        assert!(
            projects
                .paginate(&())
                .filter("details", "open")
                .await
                .is_err()
        );
    })
    .await;
}

#[laravel::test]
async fn named_lists_and_lookups_work_independently_of_the_default_list() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let projects = Resource::new(Project::query)
            .modify_query_using(|_, query| query.filter(Project::id.eq(1) | Project::id.eq(3)))
            .attributes(|_: &Access| [Attribute::new("budget")])
            .attributes([Attribute::new("name"), Attribute::new("organization_id")])
            .list(RecordList::new().filter(Project::active.eq(false)))
            .without_list()
            .lists([
                ("active", RecordList::new().filter(Project::active.eq(true))),
                (
                    "keys",
                    RecordList::new()
                        .only([])
                        .default_sort_direction(Direction::Desc),
                ),
            ]);
        let record = projects
            .find(&access, 1)
            .only((Project::name, Project::organization_id, "budget"))
            .await?
            .expect("record");
        assert_eq!(json!(record.attributes), json!({"name": "Oak"}));
        assert!(projects.find(&access, 2).await?.is_none());
        assert!(
            projects
                .find(&access, 1)
                .only([])
                .await?
                .expect("key only")
                .attributes
                .is_empty()
        );
        assert!(projects.paginate(&access).await.is_err());
        let active = projects.paginate(&access).list("active").await?;
        assert_eq!(active.total(), Some(1));
        assert_eq!(active.items()[0].key, 1);
        let keys = projects.paginate(&access).list("keys").await?;
        assert_eq!(keys.items()[0].key, 3);
        assert!(keys.items()[0].attributes.is_empty());

        let projects = projects
            .attributes([
                Attribute::new("active"),
                Attribute::new("name").sortable(true),
            ])
            .list(
                RecordList::new()
                    .only(vec![Project::active])
                    .filters(["active", "name"].map(TextFilter::new))
                    .sorts([Project::name, Project::status].into_iter().take(1)),
            );
        let mut selection: Vec<AttributeName> = vec![Project::name.into()];
        selection.push(Project::active.into());
        let record = projects
            .find(&access, 1)
            .only(selection)
            .await?
            .expect("project");
        assert_eq!(
            json!(record.attributes),
            json!({"name": "Oak", "active": true})
        );
        let inactive = projects.paginate(&access).filter("active", false).await?;
        assert_eq!(inactive.items()[0].key, 3);
        assert_eq!(
            json!(inactive.items()[0].attributes),
            json!({"active": false})
        );
        assert!(
            projects
                .paginate(&access)
                .filter("name", "Elm")
                .await
                .is_err()
        );
        assert!(projects.paginate(&access).sort("name").await.is_err());
        assert!(
            projects
                .paginate(&access)
                .filter("active", json!([]))
                .await
                .is_err()
        );
        assert!(projects.paginate(&access).page(0).await.is_err());
        assert!(projects.paginate(&access).page(u64::MAX).await.is_err());
        let projects = projects.lists([]);
        assert!(projects.paginate(&access).list("active").await.is_err());
        assert_eq!(projects.paginate(&access).await?.total(), Some(2));
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("named lists");
}

#[laravel::test]
async fn named_lists_resolve_inherited_sizes_sorts_and_options_for_each_caller() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let calls = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&calls);
        let defaults = RecordList::new()
            .paginated([50])
            .pagination_page_options(move |access: &Access| {
                counter.fetch_add(1, Ordering::Relaxed);
                if access.manager { [10, 2] } else { [1, 3] }
            })
            .default_pagination_page_option(|access: &Access| if access.manager { 2 } else { 3 })
            .default_sort(|access: &Access| if access.manager { "budget" } else { "name" })
            .default_sort_direction(|access: &Access| {
                if access.manager {
                    Direction::Desc
                } else {
                    Direction::Asc
                }
            })
            .filters([SelectFilter::new(Project::status)
                .options([("draft", "Draft")])
                .options(|access: &Access| {
                    if access.manager {
                        [("closed", "Closed")]
                    } else {
                        [("open", "Open")]
                    }
                })]);
        let projects = Resource::new(Project::query)
            .attributes([
                Attribute::new(Project::status),
                Attribute::new(Project::name),
                Attribute::new(Project::budget),
            ])
            .list(defaults)
            .lists([
                (
                    "summary",
                    RecordList::new()
                        .paginated([1])
                        .without_pagination_page_options()
                        .default_pagination_page_option(1)
                        .without_default_pagination_page_option(),
                ),
                (
                    "fixed",
                    RecordList::new()
                        .default_pagination_page_option(1)
                        .pagination_page_options([1])
                        .default_sort(|_: &Access| Project::budget),
                ),
                ("invalid", RecordList::new().paginated([5])),
            ]);
        let manager = Access {
            tenant: 7,
            manager: true,
            blocked: false,
        };
        let page = projects.paginate(&manager).list("summary").await?;
        assert_eq!(page.per_page(), 2);
        assert_eq!([page.items()[0].key, page.items()[1].key], [8, 2]);
        assert_eq!(calls.load(Ordering::Relaxed), 1);
        let page = projects.paginate(&manager).list("fixed").await?;
        assert_eq!(page.per_page(), 1);
        assert_eq!(page.items()[0].key, 6);
        assert_eq!(calls.load(Ordering::Relaxed), 1);
        let closed = projects
            .paginate(&manager)
            .filter("status", "closed")
            .await?;
        assert_eq!(closed.total(), Some(1));
        let invalid = projects.paginate(&manager).list("invalid").per_page(5);
        assert!(invalid.await.is_err());

        let member = Access {
            manager: false,
            ..manager
        };
        let page = projects
            .paginate(&member)
            .list("summary")
            .filter(Project::status, "open")
            .await?;
        assert_eq!(page.per_page(), 3);
        let keys = page.items().iter().map(|record| record.key);
        assert!(keys.eq([2, 6, 3]));
        let closed = projects.paginate(&member).filter("status", "closed");
        assert!(closed.await.is_err());
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("caller-dependent list settings");
}

#[laravel::test]
async fn a_new_default_sort_replaces_descending_order_and_can_fall_back_to_the_primary_key() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let descending = || {
            RecordList::new()
                .default_sort(Project::name)
                .default_sort_direction(Direction::Desc)
        };
        let projects = Resource::new(Project::query)
            .attributes([
                Attribute::new(Project::name),
                Attribute::new(Project::budget).readable(|access: &Access| access.manager),
            ])
            .list(descending())
            .lists([
                (
                    "replaced",
                    descending()
                        .default_sort(|access: &Access| access.manager.then_some(Project::budget)),
                ),
                (
                    "inherited",
                    RecordList::new()
                        .default_sort(|access: &Access| access.manager.then_some("budget")),
                ),
            ]);
        let member = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let manager = Access {
            manager: true,
            ..member
        };
        assert_eq!(projects.paginate(&member).await?.items()[0].key, 8);
        for list in ["replaced", "inherited"] {
            let page = projects.paginate(&member).list(list).await?;
            assert_eq!(page.items()[0].key, 1);
            assert_eq!(json!(page.items()[0].attributes), json!({"name": "Oak"}));
            let page = projects.paginate(&manager).list(list).await?;
            assert_eq!(page.items()[0].key, 6);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("optional default sort");
}

#[laravel::test]
async fn page_sizes_must_be_nonempty_positive_database_limits() {
    for sizes in [vec![], vec![0, 10], vec![10, u64::MAX]] {
        let projects = Resource::new(Project::query)
            .list(RecordList::new().paginated(move |(): &()| sizes.clone()));
        let error = projects.paginate(&()).await.unwrap_err();
        assert_eq!(error.to_string(), "a list needs positive page sizes");
    }
}

#[laravel::test]
async fn a_list_rejects_excluded_options_before_querying_and_can_replace_its_settings() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let list = || {
            RecordList::new()
                .filters([TextFilter::new("budget")])
                .sorts((Project::name, Project::budget))
                .paginated([2, 10])
                .default_sort("name")
                .default_sort_direction(Direction::Desc)
                .only([Project::name])
        };
        let projects = Resource::new(Project::query)
            .attributes([
                Attribute::new("name").sortable(|_: &Access| -> bool {
                    panic!("a sort excluded by the list must not evaluate its rule")
                }),
                Attribute::new("budget").sortable(true),
            ])
            .list(list());

        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
        assert!(
            projects
                .paginate(&access)
                .sort(Project::budget)
                .await
                .is_err()
        );
        assert!(
            projects
                .paginate(&access)
                .filter("budget", 0)
                .await
                .is_err()
        );
        assert!(projects.paginate(&access).page(0).await.is_err());
        assert_eq!(queries.load(Ordering::Relaxed), 0);

        assert_eq!(projects.paginate(&access).await?.per_page(), 10);
        assert_eq!(
            projects.paginate(&access).per_page(2).await?.items()[0].key,
            8
        );
        let projects = projects.list(list().without_only().without_default_sort().sorts([]));
        let page = projects.paginate(&access).filter("budget", 0).await?;
        assert_eq!(
            json!(page.items()[0].attributes),
            json!({"name": "Ash", "budget": 0})
        );
        assert_eq!(
            projects.paginate(&access).per_page(2).await?.items()[0].key,
            1
        );
        assert!(
            projects
                .paginate(&access)
                .sort(Project::name)
                .await
                .is_err()
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("replacement list settings");
}

#[laravel::test]
async fn a_replacement_query_keeps_other_conditions_and_shared_joins_match_one_joined_row() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query).list(
            RecordList::new().filters([
                Filter::new("cost")
                    .form([TextInput::new("from").integer()])
                    .query(|(), query: Builder<Project>, data| {
                        query.filter(Project::budget.ge(data["from"].as_i64().unwrap()))
                    }),
                Filter::new("twins").base_query(|(), query: Builder<Project>, _| {
                    query.join(
                        "projects as twins",
                        db::col("twins.name").eq(db::col("projects.name")),
                    )
                }),
                Filter::new("atLeast").query(|(), query: Builder<Project>, _| {
                    query.filter(db::col("twins.budget").ge(60))
                }),
                Filter::new("atMost").query(|(), query: Builder<Project>, _| {
                    query.filter(db::col("twins.budget").le(60))
                }),
                Filter::new("everything").query(|(), _, _| Project::query()),
            ]),
        );
        let keys = async |filters: &[&str]| -> laravel::Result<Vec<u64>> {
            let mut read = projects.paginate(&());
            for &name in filters {
                read = if name == "cost" {
                    read.filter(name, json!({"from": "60"}))
                } else {
                    read.filter(name, true)
                };
            }
            Ok(read
                .await?
                .items()
                .iter()
                .map(|record| record.key)
                .collect())
        };
        assert_eq!(keys(&["cost"]).await?, [1, 2, 8]);
        assert_eq!(keys(&["cost", "everything"]).await?, [1, 2, 8]);
        // Only Oak has a single project with a budget of both at least and at most 60.
        assert_eq!(keys(&["twins", "atLeast", "atMost"]).await?, [1, 5, 8]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("composed filter queries");
}

#[laravel::test]
async fn select_filters_match_only_the_last_options_on_the_mapped_attribute() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query)
            .attributes([Attribute::new("budget")])
            .list(
                RecordList::new().filters([SelectFilter::new("cost")
                    .attribute(Project::budget)
                    .options([(10, "Ten")])
                    .options([(0, "Free")])]),
            )
            .lists([(
                "paid",
                RecordList::new().filters(|(): &(), mut filters: Vec<_>| {
                    let cost =
                        SelectFilter::try_from(filters.remove(0)).expect("inherited select filter");
                    [cost.options([(10, "Ten")]).into()]
                }),
            )]);
        let paid = projects
            .paginate(&())
            .list("paid")
            .filter("cost", 10)
            .await?;
        assert_eq!(paid.items()[0].key, 4);
        assert!(
            projects
                .paginate(&())
                .list("paid")
                .filter("cost", 0)
                .await
                .is_err()
        );
        let page = projects.paginate(&()).filter("cost", 0).await?;
        assert_eq!(page.items()[0].key, 6);
        assert!(
            projects
                .paginate(&())
                .filter(Project::budget, 0)
                .await
                .is_err()
        );
        let page = projects.paginate(&()).filter("cost", "0").await?;
        assert_eq!(page.items()[0].key, 6);
        for value in [json!(10), json!(false), json!(0.0), Value::Null] {
            assert!(projects.paginate(&()).filter("cost", value).await.is_err());
        }

        db::table("regions")
            .insert([
                values! {code: "01", region_name: "10"},
                values! {code: "02", region_name: "010"},
            ])
            .await?;
        let regions = Resource::new(SalesRegion::query)
            .attributes([Attribute::new("name")])
            .list(RecordList::new().filters([SelectFilter::new("name").options([("10", "Ten")])]));
        for value in [json!(10), json!("10")] {
            let page = regions.paginate(&()).filter("name", value).await?;
            assert_eq!(page.total(), Some(1));
            assert_eq!(page.items()[0].key, "01");
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("select filter options");
}

#[laravel::test]
async fn named_lists_inherit_restrictions_and_can_amend_or_replace_filters_independently() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let projects = Resource::new(Project::query)
            .modify_query_using(|access: &Access, query| {
                query.filter(Project::organization_id.eq(access.tenant))
            })
            .attributes([
                Attribute::new("name").sortable(true),
                Attribute::new("status"),
            ])
            .lists([
                (
                    "featured",
                    RecordList::new()
                        .filter(Project::id.is_in([3, 4]) | Project::name.eq("Ash"))
                        .filters(|_: &Access, mut filters: Vec<BaseFilter<Access>>| {
                            let BaseFilter::Text(filter) = filters.remove(0) else {
                                panic!("expected a comparison")
                            };
                            [filter.attribute("name").into()]
                        }),
                ),
                (
                    "plain",
                    RecordList::new()
                        .without_default_sort()
                        .filters(Vec::new())
                        .sorts([]),
                ),
                (
                    "by_name",
                    RecordList::new().filters([TextFilter::new("name")]),
                ),
            ])
            .list(
                RecordList::new()
                    .filter(Project::active.eq(true))
                    .filters(|access: &Access, _: Vec<_>| {
                        let target = if access.manager { "name" } else { "status" };
                        [TextFilter::new("match").attribute(target).into()]
                    })
                    .default_sort("name")
                    .paginated([2]),
            );

        let page = projects.paginate(&access).list("featured").await?;
        assert_eq!(page.total(), Some(2));
        assert_eq!(page.per_page(), 2);
        assert_eq!([page.items()[0].key, page.items()[1].key], [6, 4]);
        let featured = projects
            .paginate(&access)
            .list("featured")
            .filter("match", "Ash")
            .await?;
        assert_eq!(featured.items()[0].key, 6);
        let closed = projects.paginate(&access).filter("match", "closed").await?;
        assert_eq!(closed.items()[0].key, 4);
        let manager = Access {
            manager: true,
            ..access
        };
        let ash = projects.paginate(&manager).filter("match", "Ash").await?;
        assert_eq!(ash.items()[0].key, 6);

        let plain = projects.paginate(&access).list("plain").await?;
        assert_eq!([plain.items()[0].key, plain.items()[1].key], [1, 4]);
        assert!(
            projects
                .paginate(&access)
                .list("plain")
                .sort("name")
                .await
                .is_err()
        );
        for list in ["plain", "by_name"] {
            assert!(
                projects
                    .paginate(&access)
                    .list(list)
                    .filter("match", "open")
                    .await
                    .is_err()
            );
        }
        let oak = projects
            .paginate(&access)
            .list("by_name")
            .filter("name", "Oak")
            .await?;
        assert_eq!(oak.total(), Some(3));
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("list inheritance");
}

#[laravel::test]
async fn list_conditions_use_the_current_caller_and_intersect_with_inherited_restrictions() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let projects = Resource::new(Project::query)
            .modify_query_using(|_, query| query.filter(Project::status.eq("open")))
            .list(
                RecordList::new()
                    .filter(Project::active.eq(true))
                    .filter(|access: &Access| Project::organization_id.eq(access.tenant)),
            )
            .lists([(
                "featured",
                RecordList::new().filter(|access: &Access| {
                    Project::name.eq("Ash")
                        | Project::id.is_in(if access.manager { [1, 3] } else { [3, 4] })
                }),
            )]);
        for (tenant, manager, expected) in [
            (7, false, vec![6]),
            (7, true, vec![1, 6]),
            (9, true, vec![2]),
        ] {
            let access = Access {
                tenant,
                manager,
                blocked: false,
            };
            let page = projects.paginate(&access).list("featured").await?;
            assert_eq!(
                page.items()
                    .iter()
                    .map(|record| record.key)
                    .collect::<Vec<_>>(),
                expected
            );
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("caller-dependent list conditions");
}

#[laravel::test]
async fn replacing_a_query_cannot_drop_prior_restrictions_or_duplicate_joined_records() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        db::table("regions")
            .insert([
                values! {code: "CA", region_name: "North"},
                values! {code: "US", region_name: "North"},
            ])
            .await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let projects = Resource::new(Project::query)
            .modify_query_using(|access: &Access, query| {
                query.filter(Project::organization_id.eq(access.tenant))
            })
            .modify_query_using(|_, _| {
                Project::query()
                    .cross_join("regions")
                    .filter(Project::id.eq(3) | Project::name.eq("Ash"))
                    .order_by(Project::id.desc())
            })
            .authorize_record_using(|_: &Access, _: &Project| false)
            .authorize_record_using(|_: &Access, project: &Project| project.active)
            .attributes(|access: &Access| {
                [Attribute::new(if access.manager {
                    "budget"
                } else {
                    "name"
                })]
            });
        assert!(projects.find(&access, 2).await?.is_none());
        assert!(projects.find(&access, 3).await?.is_none());
        assert!(projects.find(&access, 5).await?.is_none());
        let manager = Access {
            manager: true,
            ..access
        };
        let record = projects.find(&manager, 6).await?.expect("active");
        assert_eq!(json!(record.attributes), json!({"budget": 0}));
        let page = projects.paginate(&access).await?;
        assert_eq!(page.total(), Some(2));
        assert_eq!(page.items()[0].key, 3);
        assert_eq!(json!(page.items()[0].attributes), json!({"name": "Elm"}));

        let joined = Resource::new(|| Project::query().cross_join("regions"))
            .list(RecordList::new().paginated([2]));
        let page = joined.paginate(&access).page(2).await?;
        assert_eq!(page.total(), Some(7));
        assert_eq!([page.items()[0].key, page.items()[1].key], [3, 4]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("scoped records");
}

#[laravel::test]
async fn group_and_member_rules_apply_together_and_duplicate_definitions_are_invalid() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let manager = Access {
            tenant: 7,
            manager: true,
            blocked: false,
        };
        let member = Access {
            manager: false,
            ..manager
        };
        let projects = Resource::new(Project::query).attributes([AttributeGroup::new("details")
            .readable(false)
            .readable(true)
            .attributes([
                Attribute::new("name").sortable(|access: &Access| access.manager),
                Attribute::new("budget").readable(false),
            ])]);
        let page = projects.paginate(&manager).sort("name").await?;
        assert_eq!(json!(page.items()[0].attributes), json!({"name": "Ash"}));
        assert!(projects.paginate(&member).sort("name").await.is_err());
        let projects = projects.list(RecordList::new().filters([TextFilter::new(Project::budget)]));
        assert!(
            projects
                .paginate(&manager)
                .filter("budget", 10)
                .await
                .is_err()
        );
        for filter in [
            TextFilter::new(SalesRegion::name),
            TextFilter::new("region").attribute(SalesRegion::name),
        ] {
            let other = Resource::new(Project::query)
                .attributes([Attribute::new("name")])
                .list(RecordList::new().filters([filter]));
            assert!(other.paginate(&manager).await.is_err());
        }
        let projects = projects.list(
            RecordList::new().filters([TextFilter::new("name"), TextFilter::new(Project::name)]),
        );
        assert!(projects.paginate(&manager).await.is_err());
        let projects = projects.attributes([
            AttributeGroup::new("details")
                .readable(false)
                .attributes([Attribute::new("budget")]),
            Attribute::new("budget").into(),
        ]);
        assert!(projects.find(&manager, 1).await.is_err());
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("attribute rules");
}

#[model(table = "projects")]
struct RenamedProject {
    id: u64,
    #[serde(skip)]
    organization_id: i64,
    #[serde(rename = "displayName")]
    name: String,
    #[serde(rename = "name")]
    status: String,
}

#[laravel::test]
async fn skipped_fields_and_values_that_differ_from_the_model_are_unavailable() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        seed().await?;
        let access = Access {
            tenant: 7,
            manager: false,
            blocked: false,
        };
        let projects = Resource::new(RenamedProject::query)
            .attributes([
                Attribute::new("name").sortable(true),
                Attribute::new("organization_id"),
            ])
            .list(
                RecordList::new().filters([TextFilter::new("tenant").attribute("organization_id")]),
            );
        let record = projects.find(&access, 1).await?.expect("project");
        assert!(record.attributes.is_empty());
        assert!(projects.paginate(&access).sort("name").await.is_err());
        for tenant in [7, 999] {
            assert!(
                projects
                    .paginate(&access)
                    .filter("tenant", tenant)
                    .await
                    .is_err()
            );
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("model field visibility");
}

#[test]
#[should_panic(expected = "duplicate resource slug")]
fn two_resources_cannot_share_a_slug_in_one_panel() {
    let _ = Panel::new("staff")
        .resources([Resource::<_, Access>::new(Project::query)])
        .resources([Resource::<_, Access>::new(Project::query)]);
}

#[test]
#[should_panic(expected = "duplicate list")]
fn a_list_cannot_be_defined_twice() {
    let _ = Resource::<_, Access>::new(Project::query)
        .lists([("active", RecordList::new()), ("active", RecordList::new())]);
}

#[test]
#[should_panic(expected = "a list name cannot be empty")]
fn a_named_list_needs_a_name() {
    let _ = Resource::<_, Access>::new(Project::query).lists([("", RecordList::new())]);
}

// Laravel's model hooks cover writes. Count one required column decode per loaded model instead.
static LOADED: AtomicUsize = AtomicUsize::new(0);

#[derive(Clone, Debug, Serialize)]
struct MeasuredBudget(i64);

impl Decode for MeasuredBudget {
    fn decode(row: &Row, index: usize) -> laravel::Result<Self> {
        LOADED.fetch_add(1, Ordering::Relaxed);
        Ok(Self(i64::decode(row, index)?))
    }
}

impl From<&MeasuredBudget> for db::Value<'_> {
    fn from(budget: &MeasuredBudget) -> Self {
        budget.0.into()
    }
}

impl From<MeasuredBudget> for db::Value<'_> {
    fn from(budget: MeasuredBudget) -> Self {
        budget.0.into()
    }
}

#[model(table = "projects")]
struct MeasuredProject {
    id: u64,
    organization_id: i64,
    active: bool,
    name: String,
    status: String,
    budget: MeasuredBudget,
}

#[laravel::test]
async fn a_page_over_ten_thousand_tied_records_counts_once_and_loads_only_that_page() {
    let app = common::configure([]).with_migrations(migrations()).create();
    app.scope(async || {
        for start in (1..=10_000).step_by(100) {
            let rows = (start..start + 100)
                .map(|id| {
                    values! {
                        id: id,
                        organization_id: id % 2,
                        active: id % 3 != 0,
                        name: "Same",
                        status: "open",
                        budget: 123,
                    }
                })
                .collect::<Vec<_>>();
            db::table("projects").insert(rows).await?;
        }
        let projects = Resource::new(MeasuredProject::query)
            .modify_query_using(|access: &Access, query| {
                query.filter(MeasuredProject::organization_id.eq(access.tenant))
            })
            .attributes([
                Attribute::new("name").sortable(true),
                Attribute::new("status"),
            ])
            .list(RecordList::new().filters([TextFilter::new("status")]))
            .lists([(
                "active",
                RecordList::new().filter(MeasuredProject::active.eq(true)),
            )]);

        let queries = Arc::new(AtomicUsize::new(0));
        let counter = Arc::clone(&queries);
        db::listen(move |_| {
            counter.fetch_add(1, Ordering::Relaxed);
        });
        let access = Access {
            tenant: 1,
            manager: false,
            blocked: false,
        };
        let page = projects
            .paginate(&access)
            .list("active")
            .filter("status", "open")
            .sort("name")
            .direction(Direction::Desc)
            .page(40)
            .per_page(25)
            .await?;

        assert_eq!(queries.load(Ordering::Relaxed), 2);
        assert_eq!(LOADED.load(Ordering::Relaxed), 25);
        assert_eq!(page.total(), Some(3333));
        let expected = (1..=10_000)
            .rev()
            .filter(|id| id % 2 == 1 && id % 3 != 0)
            .skip(39 * 25)
            .take(25)
            .collect::<Vec<_>>();
        assert_eq!(
            page.items()
                .iter()
                .map(|record| record.key)
                .collect::<Vec<_>>(),
            expected
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .expect("bounded page");
}
