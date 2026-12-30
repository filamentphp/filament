//! JSON:API writes through registered resource actions.
#![cfg(feature = "database")]

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;

use std::future::ready;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use filament::actions::{ActionReceipts, CreateAction, DeleteAction, EditAction, ResultContext};
use filament::forms::TextInput;
use filament::resources::{Api, Attribute as ResourceAttribute, Resource};
use filament::{Attribute, Attributes, HasTenants, Panel};
use laravel::Enum;
use laravel::auth::{Access, Authenticatable, RememberToken};
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::model::{BelongsTo, Users, model};
use laravel::testing::prelude::*;
use laravel::validation::{InvalidInput, Rule};
use serde::{Deserialize, Serialize};
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/resources");

const URL: &str = "/api/staff/projects";
const MEDIA_TYPE: &str = "application/vnd.api+json";

#[model]
struct Project {
    id: u64,
    organization_id: i64,
    #[column("priority")]
    sponsor_id: Option<i64>,
    name: String,
    status: String,
    active: bool,
    budget: i64,
    #[belongs_to]
    organization: BelongsTo<Organization>,
    #[belongs_to]
    sponsor: BelongsTo<Option<Organization>>,
}

#[model]
struct Organization {
    id: i64,
    name: String,
}

#[model]
#[derive(Default, Authenticatable)]
struct User {
    id: i64,
    email: String,
    editor: bool,
    organization_id: i64,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .find_many([self.organization_id])
            .await
    }

    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(self.organization_id == tenant.id))
    }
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

fn scoped_projects() -> Resource<Project, User> {
    Resource::new(Project::query).modify_query_using(|user: &User, query| {
        query.filter(Project::organization_id.eq(user.organization_id))
    })
}

fn app(panel: Panel) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create()
}

fn receipt_app(panel: Panel) -> Application {
    common::without_test_transaction([panel])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_migrations(migrations())
        .create()
}

#[derive(Clone, Copy, Serialize, Deserialize, Enum)]
enum ProjectAttribute {
    Name,
    Status,
    Budget,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Name => Attribute::new(Project::name).rules([Rule::required()]),
            Self::Status => {
                Attribute::new(Project::status).options([("open", "Open"), ("closed", "Closed")])
            }
            Self::Budget => {
                Attribute::new(Project::budget).authorize_update(Access::deny("Private"))
            }
        }
    }
}

fn projects() -> Resource<Project, User> {
    let create = CreateAction::new().mutate_data_using(|_, mut data| async move {
        data.set(Project::budget, 13)?;
        data.set(Project::organization_id, 7)?;
        data.set(Project::active, true)?;
        Ok(data)
    });
    let edit = EditAction::new()
        .requires_read_identifier(true)
        .mutate_data_using(|_, mut data| async move {
            if let Some(name) = data.get("name").and_then(Value::as_str) {
                let trimmed = name.trim().to_owned();
                data.insert("name".to_owned(), trimmed.into());
            }
            Ok(data)
        })
        .before(|context| async move {
            if context.get("name") == "Reserved" {
                return Err(context.halt_with_message("Reserved name."));
            }
            Ok(())
        });
    scoped_projects()
        .attributes(ProjectAttribute::VARIANTS)
        .form([TextInput::new(Project::budget).required(true)])
        .read_identifier_using(|project| project.name.clone())
        .authorize_edit_using(|user: &User, _: &Project| user.editor)
        .actions([&create, &edit, &DeleteAction::new()])
}

#[laravel::test]
async fn runs_registered_actions_with_attribute_rules_and_record_access() {
    let resource = projects().api(
        Api::new()
            .create(true)
            .update(true)
            .update_only((Project::name, "budget"))
            .delete(true)
            .record_only([Project::name]),
    );
    let panel = Panel::new("staff").resources([resource]);
    let app = app(panel.clone());
    app.scope(async || {
        let inspection = panel.inspect().await?;
        let actions = &inspection.facts()["resources"]["projects"]["actions"];
        assert_eq!(
            actions["create"]["api"]["route"],
            "POST /api/staff/projects"
        );
        assert_eq!(actions["create"]["api"]["readIdentifier"]["state"], "none");
        assert_eq!(
            actions["edit"]["api"]["route"],
            "PATCH /api/staff/projects/{key}"
        );
        assert_eq!(actions["edit"]["api"]["input"]["state"], "dynamic");
        assert_eq!(
            actions["delete"]["api"]["route"],
            "DELETE /api/staff/projects/{key}"
        );
        app.post(URL).await.assert_status(401);
        run_write_cases(async |case, user, identifier, id| {
            let mut document = json!({"data":{"type":"projects","attributes":case["attributes"]}});
            if let Some(identifier) = identifier {
                document["meta"] = json!({"readIdentifier": identifier});
            }
            let request = match case["method"].as_str().unwrap() {
                "POST" => app.post(URL).body(document.to_string()),
                "PATCH" => {
                    document["data"]["id"] = json!(id);
                    app.patch(format!("{URL}/{id}")).body(document.to_string())
                }
                "DELETE" => app.delete(format!("{URL}/{id}")),
                _ => panic!("unexpected method"),
            };
            let response = request
                .acting_as(user)
                .header("Content-Type", MEDIA_TYPE)
                .await;
            Ok((response.status().as_u16(), response.json()))
        })
        .await?;
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

/// Runs the shared write cases in order, sending each with `write`, which returns the status and
/// JSON:API document of the write.
async fn run_write_cases(
    mut write: impl AsyncFnMut(&Value, &User, Option<&Value>, &str) -> laravel::Result<(u16, Value)>,
) -> laravel::Result<()> {
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../../../conformance/api-writes.json"))?;
    let mut saved = None;
    let mut current = Value::Null;
    let mut original = Value::Null;
    let mut id = String::new();
    for case in cases {
        let user = User {
            editor: case["denied"] != true,
            ..editor()
        };
        let identifier = case["identifier"].as_str().map(|identifier| {
            if identifier == "original" {
                &original
            } else {
                &current
            }
        });
        let (status, body) = write(&case, &user, identifier, &id).await?;
        assert_eq!(json!(status), case["status"], "{case}: {body}");
        assert_eq!(
            body["meta"]["outcome"],
            if status < 300 { "success" } else { "rejected" },
            "{case}: {body}"
        );
        if let Some(pointer) = case.get("pointer") {
            assert_eq!(&body["errors"][0]["source"]["pointer"], pointer);
        }
        if case["general"] == true {
            assert_eq!(body["errors"][0]["detail"], "Reserved name.");
            assert!(body["errors"][0].get("source").is_none());
        }
        if let Some(name) = case.get("saved") {
            saved = Some(name.clone());
            assert_eq!(body["data"]["attributes"], json!({"name":name}));
            current = body["data"]["meta"]["readIdentifier"].clone();
            assert!(current.is_string());
            if id.is_empty() {
                id = body["data"]["id"].as_str().unwrap().to_owned();
                original = current.clone();
            }
        } else if case["method"] == "DELETE" {
            saved = None;
        }
        assert_eq!(
            db::table("projects").count().await?,
            u64::from(saved.is_some())
        );
        if let Some(name) = &saved {
            let project = Project::find_or_fail(id.parse::<u64>()?).await?;
            assert_eq!(name, &project.name);
            assert_eq!(project.status, "open");
            assert_eq!(project.budget, 13);
        }
    }
    Ok(())
}

#[cfg(feature = "agents")]
async fn assistant(request: laravel::http::Request) -> laravel::Result<laravel::http::Response> {
    agent_tools::handle(request, "staff").await
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn runs_agent_tool_writes_through_the_same_registered_actions_without_api_write_routes() {
    let resource = projects().api(
        Api::new()
            .delete(true)
            .update_only((Project::name, "budget"))
            .record_only([Project::name]),
    );
    let app = common::configure([Panel::new("staff").resources([resource])])
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/assistant", assistant);
            });
        })
        .with_migrations(migrations())
        .create();
    app.post(URL)
        .acting_as(&editor())
        .header("Content-Type", MEDIA_TYPE)
        .await
        .assert_status(405);
    app.scope(async || {
        run_write_cases(async |case, user, identifier, id| {
            let creating = match case["method"].as_str().unwrap() {
                "POST" => true,
                "PATCH" => false,
                _ => {
                    let response = app
                        .delete(format!("{URL}/{id}"))
                        .acting_as(user)
                        .header("Content-Type", MEDIA_TYPE)
                        .await;
                    return Ok((response.status().as_u16(), response.json()));
                }
            };
            let mut arguments = json!({"attributes":case["attributes"]});
            if !creating {
                arguments["key"] = json!(id);
            }
            if let Some(identifier) = identifier {
                arguments["meta"] = json!({"readIdentifier": identifier});
            }
            let tool = if creating { "projects_create" } else { "projects_update" };
            let body = app
                .post("/assistant")
                .acting_as(user)
                .json(json!({"resources":{"projects":["create", "update"]}, "tool":tool, "arguments":arguments}))
                .await
                .assert_ok()
                .json();
            let document = body["result"].clone();
            let status = match document["errors"][0]["status"].as_str() {
                Some(status) => status.parse()?,
                None if creating => 201,
                None => 200,
            };
            Ok((status, document))
        })
        .await
    })
    .await
    .unwrap();
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn retryable_create_tools_require_a_request_id_and_replay_the_same_change() {
    let calls = Arc::new(AtomicUsize::new(0));
    let attempts = Arc::clone(&calls);
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor)
        .mutate_data_using(|_, mut data| async move {
            data.set(Project::budget, 13)?;
            data.set(Project::organization_id, 7)?;
            data.set(Project::active, true)?;
            data.set(Project::status, "open".to_owned())?;
            Ok(data)
        })
        .after(move |_, _: Project| {
            attempts.fetch_add(1, Ordering::SeqCst);
            async { Ok(()) }
        });
    let resource = projects().actions([&create]).api(Api::new().create(true));
    let app = common::without_test_transaction([Panel::new("staff").resources([resource])])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/assistant", assistant);
            });
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        db::default_connection()?.transaction(ActionReceipts::migrate).await?;
        let user = editor();
        let ask = async |arguments: Value| {
            app.post("/assistant")
                .acting_as(&user)
                .json(json!({"resources":{"projects":["create"]}, "tool":"projects_create", "arguments":arguments}))
                .await
                .assert_ok()
                .json()
        };

        let offered = ask(json!({})).await;
        let parameters = &offered["tools"][0]["parameters"];
        assert_eq!(parameters["required"], json!(["attributes", "meta"]));
        let meta = &parameters["properties"]["meta"];
        assert_eq!(meta["required"], json!(["requestId"]));
        assert_eq!(meta["additionalProperties"], false);
        assert_eq!(
            meta["properties"].as_object().unwrap().keys().collect::<Vec<_>>(),
            ["requestId"]
        );
        let request_id = &meta["properties"]["requestId"];
        assert_eq!(request_id["type"], "string");
        assert!(request_id["pattern"].is_string(), "{request_id}");
        assert_eq!(request_id["not"], json!({"enum":[".", ".."]}));

        let change = |id: &str, name: &str| json!({"attributes":{"name":name}, "meta":{"requestId":id}});
        for arguments in [json!({"attributes":{"name":"Ash"}}), change("..", "Ash")] {
            let rejected = ask(arguments).await;
            assert_eq!(rejected["result"]["errors"][0]["status"], "400", "{rejected}");
            assert_eq!(rejected["result"]["meta"]["outcome"], "rejected");
        }

        let first = ask(change("ash", "Ash")).await;
        assert_eq!(first["result"]["meta"]["outcome"], "success", "{first}");
        assert_eq!(first["result"]["data"]["attributes"]["name"], "Ash");
        let replay = ask(change("ash", "Ash")).await;
        assert_eq!(replay["result"]["meta"]["outcome"], "success", "{replay}");
        let reused = ask(change("ash", "Elm")).await;
        assert_eq!(reused["result"]["errors"][0]["status"], "409", "{reused}");

        assert_eq!(calls.load(Ordering::SeqCst), 1);
        assert_eq!(db::table("projects").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn only_publishes_selected_routes_and_rejects_malformed_documents() {
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor)
        .retryable(false);
    let resource = projects()
        .actions([&create, &EditAction::new(), &DeleteAction::new()])
        .api(
            Api::new()
                .create(true)
                .create_only(["name"])
                .delete(true)
                .delete(false),
        );
    let panel = Panel::new("staff").resources([resource]);
    let app = app(panel.clone());
    app.scope(async || {
        let inspection = panel.inspect().await?;
        let api = &inspection.facts()["resources"]["projects"]["actions"]["create"]["api"];
        assert_eq!(
            api["results"]["route"],
            "GET /api/staff/projects/actions/create/results/{requestId}"
        );
        app.get(format!("{URL}/actions/create/results/once"))
            .await
            .assert_status(401);
        let user = editor();
        app.patch(format!("{URL}/1"))
            .acting_as(&user)
            .await
            .assert_status(405);
        app.delete(format!("{URL}/1"))
            .acting_as(&user)
            .await
            .assert_status(405);
        for (body, status) in [
            (json!({"data": []}), 400),
            (json!({"data":{"type":"other","attributes":{}}}), 409),
            (
                json!({"data":{"type":"projects","id":"1","attributes":{}}}),
                400,
            ),
            (
                json!({"data":{"type":"projects","attributes":{},"relationships":{}}}),
                400,
            ),
            (
                json!({"data":{"type":"projects","attributes":{}},"meta":{"requestId":"once"}}),
                400,
            ),
            (
                json!({"data":{"type":"projects","attributes":{"name":123}}}),
                422,
            ),
            (
                json!({"data":{"type":"projects","attributes":{"name":"Atlas","status":"open"}}}),
                422,
            ),
        ] {
            app.post(URL)
                .acting_as(&user)
                .header("Content-Type", MEDIA_TYPE)
                .body(body.to_string())
                .await
                .assert_status(status)
                .assert_json_path("meta.outcome", "rejected");
        }
        assert_eq!(db::table("projects").count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn plain_columns_accept_partial_updates_and_delete_errors_are_general() {
    let delete = DeleteAction::new().before(|_: &User, _: Project| async {
        Err(InvalidInput::new().with("name", "Still in use.").into())
    });
    let resource = scoped_projects()
        .attributes([
            ResourceAttribute::new(Project::status),
            ResourceAttribute::new(Project::name),
        ])
        .actions([&EditAction::new(), &delete])
        .api(Api::new().update(true).update_only(["status"]).delete(true));
    let app = app(Panel::new("staff").resources([resource]));
    app.scope(async || {
        db::table("projects")
            .insert(values! {
                id: 1, organization_id: 7, active: true, name: "Oak", status: "open", budget: 60,
            })
            .await?;
        let user = editor();
        for (id, status) in [(json!(1), 400), (json!("2"), 409), (json!("1"), 200)] {
            let document =
                json!({"data":{"type":"projects","id":id,"attributes":{"status":"closed"}}});
            app.patch(format!("{URL}/1"))
                .acting_as(&user)
                .header("Content-Type", MEDIA_TYPE)
                .body(document.to_string())
                .await
                .assert_status(status);
        }
        let body = app
            .delete(format!("{URL}/1"))
            .acting_as(&user)
            .header("Content-Type", MEDIA_TYPE)
            .body(json!({"meta":{}}).to_string())
            .await
            .assert_status(422)
            .json();
        assert_eq!(body["errors"][0]["detail"], "Still in use.");
        assert!(body["errors"][0].get("source").is_none());
        let saved = Project::find_or_fail(1).await?;
        assert_eq!(saved.name, "Oak");
        assert_eq!(saved.status, "closed");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn the_edit_actions_own_authorization_restricts_updates() {
    let resource = scoped_projects()
        .attributes([ResourceAttribute::new(Project::status)])
        .actions([&EditAction::new().authorize(false)])
        .api(Api::new().update(true));
    let app = app(Panel::new("staff").resources([resource]));
    app.scope(async || {
        db::table("projects")
            .insert(values! {
                id: 1, organization_id: 7, active: true, name: "Oak", status: "open", budget: 60,
            })
            .await?;
        let document =
            json!({"data":{"type":"projects","id":"1","attributes":{"status":"closed"}}});
        app.patch(format!("{URL}/1"))
            .acting_as(&editor())
            .header("Content-Type", MEDIA_TYPE)
            .body(document.to_string())
            .await
            .assert_status(403);
        assert_eq!(Project::find_or_fail(1).await?.status, "open");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn stale_identifiers_do_not_reveal_hidden_updates_or_denied_deletions() {
    let resource = projects()
        .authorize_record_using(|_: &User, _: &Project| false)
        .authorize_delete_using(|user: &User, _: &Project| user.editor)
        .api(Api::new().update(true).delete(true));
    let app = app(Panel::new("staff").resources([resource]));
    app.scope(async || {
        db::table("projects")
            .insert(values! {
                id: 1, organization_id: 7, active: true, name: "Oak", status: "open", budget: 60,
            })
            .await?;
        let user = editor();
        let meta = json!({"readIdentifier":"stale"});
        let document =
            json!({"data":{"type":"projects","id":"1","attributes":{"name":"Ash"}},"meta":meta});
        app.patch(format!("{URL}/1"))
            .acting_as(&user)
            .header("Content-Type", MEDIA_TYPE)
            .body(document.to_string())
            .await
            .assert_status(404);
        for (allowed, status) in [(false, 403), (true, 409)] {
            app.delete(format!("{URL}/1"))
                .acting_as(&User {
                    editor: allowed,
                    ..editor()
                })
                .header("Content-Type", MEDIA_TYPE)
                .body(json!({"meta":meta}).to_string())
                .await
                .assert_status(status);
        }
        assert_eq!(Project::find_or_fail(1).await?.name, "Oak");
        app.delete(format!("{URL}/1"))
            .acting_as(&user)
            .await
            .assert_ok();
        assert_eq!(db::table("projects").count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn writes_use_the_verified_tenant_and_never_accept_its_key_from_input() {
    let resource = || {
        Resource::<_, User>::new(Project::query)
            .attributes([
                ResourceAttribute::new(Project::organization_id),
                ResourceAttribute::new(Project::sponsor_id),
                ResourceAttribute::new(Project::name),
                ResourceAttribute::new(Project::status),
                ResourceAttribute::new(Project::active),
                ResourceAttribute::new(Project::budget),
            ])
            .actions([
                &CreateAction::new(),
                &EditAction::new(),
                &DeleteAction::new(),
            ])
            .api(Api::new().create(true).update(true).delete(true))
    };
    let sponsored = resource()
        .slug("sponsored")
        .tenant_ownership_relationship_name("sponsor");
    let shared = resource().slug("shared").scope_to_tenant(false);
    let panel = Panel::new("staff")
        .login::<User>()
        .can_access_panel(true)
        .tenant::<Organization>()
        .resources([resource(), sponsored, shared]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        for id in [7, 8] {
            db::table("organizations")
                .insert(values! {id: id, name: "Team", email: "team@example.com", marker: 1})
                .await?;
        }
        let user = editor();
        let post = async |tenant: i64, slug: &str, attributes: Value| {
            let document = json!({"data":{"type":slug,"attributes":attributes}});
            app.post(format!("/api/staff/{tenant}/{slug}"))
                .acting_as(&user)
                .header("Content-Type", MEDIA_TYPE)
                .body(document.to_string())
                .await
        };
        let fields = json!({"name":"Oak","status":"open","active":true,"budget":60});
        post(8, "projects", fields.clone()).await.assert_status(404);
        for (slug, key) in [
            ("projects", "organization_id"),
            ("shared", "organization_id"),
            ("sponsored", "organization_id"),
            ("sponsored", "sponsor_id"),
        ] {
            let mut forged = fields.clone();
            forged[key] = json!(8);
            post(7, slug, forged)
                .await
                .assert_status(422)
                .assert_json_path("errors.0.source.pointer", format!("/data/attributes/{key}"));
        }
        post(7, "projects", fields)
            .await
            .assert_status(201)
            .assert_json_path("data.attributes.organization_id", 7);
        assert_eq!(db::table("projects").count().await?, 1);
        db::table("projects").insert(values! {
            id: 42, organization_id: 8, priority: 7, active: true, name: "Ash", status: "open", budget: 60,
        }).await?;
        for slug in ["shared", "sponsored"] {
            let path = format!("/api/staff/7/{slug}/42");
            app.get(&path).acting_as(&user).await.assert_ok();
            let document = json!({"data":{"type":slug,"id":"42","attributes":{"name":"Elm"}},"meta":{"readIdentifier":"stale"}});
            app.patch(&path).acting_as(&user).header("Content-Type", MEDIA_TYPE)
                .body(document.to_string()).await.assert_status(404);
            app.delete(&path).acting_as(&user).await.assert_status(404);
        }
        assert_eq!(Project::find_or_fail(42).await?.name, "Ash");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn retryable_creates_replay_results_instead_of_repeating_the_write() {
    let calls = Arc::new(AtomicUsize::new(0));
    let attempts = Arc::clone(&calls);
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor)
        .using(move |context, builder| {
            attempts.fetch_add(1, Ordering::SeqCst);
            async move {
                if context.get("name") == "Lost" {
                    return Err(laravel::Error::msg("Connection lost"));
                }
                if context.get("name") == "Late" {
                    return Err(InvalidInput::new().with("name", "After sending.").into());
                }
                builder
                    .set(Project::organization_id, 7_i64)
                    .set(Project::budget, 13_i64)
                    .set(Project::active, true)
                    .set(Project::status, "open")
                    .await
            }
        })
        .after(|context, project: Project| async move {
            match project.name.as_str() {
                "After" => Err(InvalidInput::new().with("name", "After saving.").into()),
                "Unknown" => context.unknown("Check delivery."),
                "Partial" => context.partial_success("Sent some messages."),
                "Rejected" => context.failure("Nothing sent."),
                _ => Ok(()),
            }
        });
    let resource = projects()
        .authorize_create_using(|_: &User| async { Ok(db::table("projects").count().await? == 0) })
        .actions([&create])
        .api(Api::new().create(true));
    let panel = Panel::new("staff").resources([resource]);
    let app = receipt_app(panel.clone());
    app.scope(async || {
        db::migrate().await?;
        db::default_connection()?.transaction(ActionReceipts::migrate).await?;
        let inspection = panel.inspect().await?;
        let api = &inspection.facts()["resources"]["projects"]["actions"]["create"]["api"];
        assert_eq!(api["results"]["route"], "GET /api/staff/projects/actions/create/results/{requestId}");
        let user = editor();
        let post = async |id: &str, name: &str| {
            let document = json!({"data":{"type":"projects","attributes":{"name":name}},"meta":{"requestId":id}});
            app.post(URL).acting_as(&user).header("Content-Type", MEDIA_TYPE).body(document.to_string()).await
        };
        post("one", "").await.assert_status(422).assert_json_path("meta.outcome", "rejected");
        app.get(format!("{URL}/actions/create/results/one")).acting_as(&user).await.assert_ok().assert_json_path("meta.outcome", "failure");
        for name in ["Lost", "Late", "After", "Unknown", "Partial"] {
            post(name, name).await.assert_status(500).assert_json_path("meta.outcome", "unknown");
            post(name, name).await.assert_ok().assert_json_path("meta.outcome", "unknown");
        }
        post("two", "Rejected").await.assert_status(422).assert_json_path("meta.outcome", "rejected");
        post("two", "Rejected").await.assert_ok().assert_json_path("meta.outcome", "failure");
        post("three", "Atlas").await.assert_status(201).assert_json_path("data.attributes.name", "Atlas");
        post("four", "").await.assert_status(403);
        app.get(format!("{URL}/actions/create/results/three")).acting_as(&user).await.assert_ok().assert_json_path("meta.outcome", "success");
        post("three", "Atlas").await.assert_ok().assert_json_path("meta.outcome", "success");
        post("three", "Other").await.assert_status(409);
        assert_eq!(calls.load(Ordering::SeqCst), 7);
        assert_eq!(db::table("projects").count().await?, 1);
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}

#[laravel::test]
async fn unique_constraints_confirm_failure_only_for_builtin_saves() {
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|user: &User, _: ResultContext<'_, ()>| user.editor)
        .after(|_, project: Project| async move {
            if project.name == "After" {
                Project::create()
                    .name("Oak")
                    .status("open")
                    .organization_id(7)
                    .active(true)
                    .budget(60)
                    .await?;
            }
            Ok(())
        });
    let resource = || {
        scoped_projects().attributes([
            ResourceAttribute::new(Project::organization_id),
            ResourceAttribute::new(Project::name),
            ResourceAttribute::new(Project::status),
            ResourceAttribute::new(Project::active),
            ResourceAttribute::new(Project::budget),
        ])
    };
    let builtin = resource()
        .actions([&create, &EditAction::new()])
        .api(Api::new().create(true).update(true));
    let custom = resource()
        .slug("custom")
        .actions([&create.using(|_, builder| builder.into_future())])
        .api(Api::new().create(true));
    let app = receipt_app(Panel::new("staff").resources([builtin, custom]));
    app.scope(async || {
        db::migrate().await?;
        let connection = db::default_connection()?;
        connection.transaction(ActionReceipts::migrate).await?;
        connection
            .query("CREATE UNIQUE INDEX projects_name_unique ON projects (name)")
            .statement()
            .await?;
        let user = editor();
        let post = async |slug: &str, id: &str, name: &str| {
            let document = json!({
                "data":{"type":slug,"attributes":{
                    "name":name,"organization_id":7,"status":"open","active":true,"budget":60
                }},
                "meta":{"requestId":id}
            });
            app.post(format!("/api/staff/{slug}"))
                .acting_as(&user)
                .header("Content-Type", MEDIA_TYPE)
                .body(document.to_string())
                .await
        };
        post("projects", "one", "Oak").await.assert_status(201);
        post("projects", "two", "Elm").await.assert_status(201);
        post("projects", "duplicate", "Oak")
            .await
            .assert_status(422)
            .assert_json_path("meta.outcome", "rejected");
        post("projects", "duplicate", "Oak")
            .await
            .assert_ok()
            .assert_json_path("meta.outcome", "failure");
        let document = json!({"data":{"type":"projects","id":"2","attributes":{"name":"Oak"}}});
        app.patch(format!("{URL}/2"))
            .acting_as(&user)
            .header("Content-Type", MEDIA_TYPE)
            .body(document.to_string())
            .await
            .assert_status(422)
            .assert_json_path("meta.outcome", "rejected");
        for (slug, name) in [("custom", "Oak"), ("projects", "After")] {
            post(slug, name, name)
                .await
                .assert_status(500)
                .assert_json_path("meta.outcome", "unknown");
            post(slug, name, name)
                .await
                .assert_ok()
                .assert_json_path("meta.outcome", "unknown");
        }
        assert_eq!(Project::find_or_fail(2).await?.name, "Elm");
        assert_eq!(db::table("projects").count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn only_a_database_refusal_confirms_a_failed_builtin_delete() {
    let delete = DeleteAction::new()
        .retryable(true)
        .authorize_result_using(|user: &User, _: ResultContext<'_, Project>| user.editor)
        .after(|_: &User, _: Project| async { Err(laravel::Error::msg("delivery interrupted")) });
    let resource = projects().actions([&delete]).api(Api::new().delete(true));
    let app = receipt_app(Panel::new("staff").resources([resource]));
    app.scope(async || {
        db::migrate().await?;
        let connection = db::default_connection()?;
        connection.transaction(ActionReceipts::migrate).await?;
        connection
            .schema()
            .create("payments", |table| {
                table.foreign_id("project_id").references("projects");
            })
            .await?;
        for id in [1, 2] {
            db::table("projects").insert(values! {
                id: id, organization_id: 7, active: true, name: "Oak", status: "open", budget: 60,
            }).await?;
        }
        db::table("payments")
            .insert(values! {project_id: 1})
            .await?;
        let user = editor();
        let delete = async |id: &str| {
            app.delete(format!("{URL}/{id}"))
                .acting_as(&user)
                .header("Content-Type", MEDIA_TYPE)
                .body(json!({"meta":{"requestId":id}}).to_string())
                .await
        };
        delete("1")
            .await
            .assert_status(422)
            .assert_json_path("meta.outcome", "rejected");
        delete("1")
            .await
            .assert_ok()
            .assert_json_path("meta.outcome", "failure");
        delete("2")
            .await
            .assert_status(500)
            .assert_json_path("meta.outcome", "unknown");
        delete("2")
            .await
            .assert_ok()
            .assert_json_path("meta.outcome", "unknown");
        assert_eq!(db::table("projects").count().await?, 2);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
