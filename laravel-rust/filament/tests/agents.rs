//! Laravel AI SDK conversations through authenticated panel requests.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::future::ready;
use std::panic::catch_unwind;
use std::sync::atomic::{AtomicBool, AtomicU16, Ordering};
use std::sync::{Arc, Mutex};

use filament::actions::{
    Action, ActionReceipts, Approval, ApprovalContext, ApprovalRounds, Approvals, EditAction,
    ResultContext,
};
use filament::agents::{Agent, AgentContext, ResourceTools, Tasks, View};
use filament::collaboration::Discussion;
use filament::expression::{state, when};
use filament::forms::{Form, Hidden, Select, SelectOptions, TextInput, Textarea};
use filament::resources::filters::{Filter, TextFilter};
use filament::resources::pages::EditRecord;
use filament::resources::{Attribute, Resource};
use filament::schemas::{Component, Inbox, Timeline};
use filament::tables::{Table, TextColumn};
use filament::{Context, HasTenants, Page, Panel, Subject};
use laravel::ai::{self, Agent as LaravelAgent, Reply, Tool, ToolOutput, Tools};
use laravel::auth::Access;
use laravel::config::ai::Ai;
use laravel::db::{self, col, values};
use laravel::model::{BelongsTo, Model, create, model};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use user::User;

db::migrations!(fn users = "tests/fixtures/authentication");
db::migrations!(fn tenancy = "tests/fixtures/tenancy");
db::migrations!(fn agents = "tests/fixtures/agents");
db::migrations!(fn discussions = "tests/fixtures/discussions");

#[model]
struct Organization {
    id: u64,
    handle: String,
}

#[model]
struct Project {
    id: u64,
    organization_id: Option<u64>,
    #[column("sponsor_id")]
    budget: Option<u64>,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
}

#[model(table = "projects", route_key = "name")]
struct NamedProject {
    id: u64,
    organization_id: Option<u64>,
    name: String,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query().get().await
    }

    fn can_access_tenant(&self, _: &Organization) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(true))
    }
}

#[derive(db::FromRow)]
struct Round {
    id: String,
    agent: Option<String>,
    outcome: Option<String>,
}

#[derive(Clone, Default)]
struct Advisor {
    steps: Arc<Mutex<Vec<ai::PendingStep>>>,
    revoke_membership: bool,
}

impl Advisor {
    fn step(&self, question: &str) -> ai::PendingStep {
        self.steps
            .lock()
            .unwrap()
            .iter()
            .rev()
            .find(|step| step.initial_messages.last().unwrap().text() == question)
            .unwrap()
            .clone()
    }

    fn assert_no_tools(&self, question: &str) {
        assert_eq!(self.step(question).tools, Vec::<ai::ToolDefinition>::new());
    }

    fn assert_reads(&self, question: &str, expected: &Value) {
        let step = self.step(question);
        let mut reads = json!({});
        for result in step
            .response_messages
            .iter()
            .flat_map(ai::Message::tool_results_iter)
            .filter(|result| result.name == "readContext")
        {
            let item = result.arguments["item"].as_str().unwrap();
            assert_eq!(
                result.output,
                ToolOutput::json(json!({"value":expected[item]}))
            );
            reads[item] = expected[item].clone();
        }
        assert_eq!(reads, *expected);
    }

    fn assert_view_tool(&self, case: &Value) {
        let step = self.step(case["question"].as_str().unwrap());
        assert_eq!(step.tools.len(), 1);
        assert_eq!(step.tools[0].name(), case["tool"].as_str().unwrap());
        let parameters = &json!(step.tools[0])["parameters"];
        let schema = jsonschema::validator_for(parameters).unwrap();
        assert!(schema.is_valid(&case["live"]));
        assert!(schema.is_valid(&case["result"]));
        for invalid in case["invalid"].as_array().unwrap() {
            assert!(!schema.is_valid(invalid));
        }
        assert!(!schema.is_valid(&json!({"view":"projects","inputs":{}})));
        assert!(
            !schema.is_valid(&json!({"view":"projects","inputs":{"direction":"asc","text":null}}))
        );
        assert!(
            !schema
                .is_valid(&json!({"view":"projects","inputs":{"direction":"asc","text":"extra"}}))
        );
        let outputs: Vec<_> = step
            .response_messages
            .iter()
            .flat_map(ai::Message::tool_results_iter)
            .map(|result| result.output.as_text())
            .collect();
        assert_eq!(
            outputs[..4],
            ["View requested. No records were returned."; 4]
        );
        assert_eq!(
            outputs[4..],
            vec![
                "The view or its inputs are not allowed.";
                case["invalid"].as_array().unwrap().len() + 5
            ]
        );
    }
}

#[ai::agent(max_steps = 5)]
impl LaravelAgent for Advisor {
    fn instructions(&self) -> String {
        "Answer questions about the selected project.".to_owned()
    }

    fn tools(&self) -> Tools<Self> {
        panic!("the SDK's default tools must never be loaded")
    }

    async fn prepare_step(&self, step: ai::PendingStep) -> laravel::Result<ai::PendingStep> {
        if self.revoke_membership && step.number == 0 {
            db::table("users")
                .filter(col("name").eq("Alice"))
                .update(values! {membership: "member"})
                .await?;
        }
        self.steps.lock().unwrap().push(step.clone());
        Ok(step)
    }
}

#[derive(Clone)]
struct General;

#[ai::agent(max_steps = 5)]
impl LaravelAgent for General {
    fn instructions(&self) -> String {
        "Suggest a clearer name without changing anything.".to_owned()
    }
}

#[derive(Clone, Copy)]
enum DiscussionAssistant {
    ProviderOptions,
    History,
    Tool,
    Cached,
    RevokeUser,
    RemoveTenant,
}

#[ai::agent]
impl LaravelAgent for DiscussionAssistant {
    fn instructions(&self) -> String {
        "Help with the discussion.".to_owned()
    }

    fn provider_options(&self, provider: &str) -> Option<ai::ProviderOptions> {
        matches!(self, Self::ProviderOptions)
            .then(|| ai::ProviderOptions::new().set(provider, "input", json!("Private history")))
    }

    fn middleware(&self) -> Vec<ai::BoxedMiddleware> {
        if !matches!(self, Self::Cached) {
            return Vec::new();
        }
        vec![ai::middleware_fn(|step, _| async move {
            Ok(ai::StepResult::respond(ai::StepResponse::text(
                "Private cached answer",
                step.provider,
                step.model,
            )))
        })]
    }

    async fn prepare_step(&self, mut step: ai::PendingStep) -> laravel::Result<ai::PendingStep> {
        match self {
            Self::History => step.messages.push(ai::Message::user("Private history")),
            Self::Tool => step.tools.push(read_tool("projectSummary").definition()),
            Self::ProviderOptions | Self::Cached => {}
            Self::RevokeUser => {
                db::table("users")
                    .filter(col("name").eq("Alice"))
                    .update(values! { name: "Former admin" })
                    .await?;
            }
            Self::RemoveTenant => {
                db::table("organizations")
                    .filter(col("handle").eq("north"))
                    .delete()
                    .await?;
            }
        }
        Ok(step)
    }
}

struct Fixture {
    app: Application,
    advisor: Advisor,
    alice: User,
    bob: User,
    revoked: Arc<AtomicBool>,
    name_hidden: Arc<AtomicBool>,
    rows_loaded: Arc<AtomicBool>,
    cases: Value,
}

fn projects(
    advisor: Advisor,
    access: Arc<AtomicBool>,
    hidden: Arc<AtomicBool>,
    loaded: Arc<AtomicBool>,
) -> Resource<Project, User> {
    Resource::new(Project::query)
        .authorize_record_using(|_: &User, project: &Project| project.name != "Restricted")
        .attributes([
            Attribute::new(Project::name).readable(move |_: &User| !hidden.load(Ordering::SeqCst)),
            Attribute::new(Project::budget).readable(false),
        ])
        .without_agent()
        .inherit_agent()
        .agent(
            Agent::new(advisor)
                .authorize_using(move |context, participant: User| {
                    let allowed = participant.name != "Bob"
                        || !access.load(Ordering::SeqCst)
                        || context.request().header("x-workspace") == Some("studio");
                    async move {
                        if context.request().route("record").is_some() {
                            assert!(context.subject::<Project>()?.is_some());
                        }
                        Ok(allowed)
                    }
                })
                .audience_using(|context| async move { context.new_query::<User>()?.get().await }),
        )
        .pages([
            (
                "index",
                Page::route("/")
                    .agent_context(
                        AgentContext::new()
                            .selection([11, 12, 13], (Project::name, Project::budget))
                            .table("other")
                            .default_table("table"),
                    )
                    .content([Table::new()
                        .columns([TextColumn::new("name").sortable(true)])
                        .sort("priority")
                        .filters([TextFilter::new("name")])
                        .records(move |_, _| {
                            loaded.store(true, Ordering::SeqCst);
                            async { Ok(Vec::new()) }
                        })]),
            ),
            (
                "view",
                Page::route("/{record}")
                    .without_agent()
                    .inherit_agent()
                    .agent_context(
                        AgentContext::new().default_record((Project::name, Project::budget)),
                    ),
            ),
            (
                "edit",
                Page::route("/{record}/edit")
                    .agent(Agent::new(General))
                    .agent_context(
                        AgentContext::new()
                            .default_draft("edit", ["description"])
                            .default_draft("edit", |_: Context| async {
                                Ok(["name", "secret", "owner", "token", "notes", "code"]
                                    .into_iter()
                                    .map(str::to_owned)
                                    .collect())
                            })
                            .draft("edit", ["description", "history"]),
                    )
                    .content([Form::new("edit").schema([
                        Component::from(TextInput::new("name")),
                        TextInput::new("secret").password().into(),
                        TextInput::new("owner").read_only(true).into(),
                        Hidden::new("token").into(),
                        TextInput::new("notes").hidden(true).into(),
                        TextInput::new("code").disabled(true).into(),
                        Textarea::new("description").into(),
                        Textarea::new("history").read_only(true).into(),
                    ])]),
            ),
        ])
}

async fn setup() -> laravel::Result<Fixture> {
    setup_with(|projects| projects).await
}

async fn setup_with<M: Model, A: 'static>(
    configure: impl FnOnce(Resource<Project, User>) -> Resource<M, A>,
) -> laravel::Result<Fixture> {
    setup_with_profile(true, configure).await
}

async fn setup_with_profile<M: Model, A: 'static>(
    profile: bool,
    configure: impl FnOnce(Resource<Project, User>) -> Resource<M, A>,
) -> laravel::Result<Fixture> {
    setup_with_pages(profile, configure, |_| Vec::new()).await
}

/// Also registers the panel pages that `pages` builds for the configured resource.
async fn setup_with_pages<M: Model, A: 'static>(
    profile: bool,
    configure: impl FnOnce(Resource<Project, User>) -> Resource<M, A>,
    pages: impl FnOnce(&Arc<Resource<M, A>>) -> Vec<Page>,
) -> laravel::Result<Fixture> {
    let revoked = Arc::new(AtomicBool::new(false));
    let name_hidden = Arc::new(AtomicBool::new(false));
    let rows_loaded = Arc::new(AtomicBool::new(false));
    let advisor = Advisor::default();
    let projects = Arc::new(configure(projects(
        advisor.clone(),
        Arc::clone(&revoked),
        Arc::clone(&name_hidden),
        Arc::clone(&rows_loaded),
    )));
    let extra = pages(&projects);
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(users())
        .with_migrations(tenancy())
        .with_migrations(agents())
        .with_migrations(discussions())
        .with_config(|config, _| {
            config.set(Ai::default());
            config.queue.default = "sync".into();
        })
        .with_providers(move |providers| {
            let mut panel = Panel::new("admin").can_access_panel::<User>(true);
            if profile {
                panel = panel.profile((User::name, User::email, User::email_verified_at));
            }
            providers.add(
                panel
                    .middleware(common::request_locale)
                    .tenant::<Organization>()
                    .tenant_slug_attribute(Organization::handle)
                    .agent(Agent::new(General))
                    .pages(
                        [
                            Page::new("home"),
                            Page::new("billing").without_agent(),
                            Page::new("tasks").content([Inbox::new().sources([Tasks::inbox()])]),
                        ]
                        .into_iter()
                        .chain(extra),
                    )
                    .resources([projects]),
            );
        })
        .create();
    let (alice, bob) = app.scope(async || {
        let cases: Value = serde_json::from_str(include_str!("../../../conformance/tenancy.json"))?;
        for tenant in cases["organizations"].as_array().unwrap() {
            db::table("organizations").insert(values! { id: tenant["id"].as_i64().unwrap(), handle: tenant["slug"].as_str().unwrap() }).await?;
        }
        for project in cases["projects"].as_array().unwrap() {
            let id = project["id"].as_i64().unwrap();
            let name = match id { 11 => "Atlas", 13 => "Orion", _ => "Private" };
            db::table("projects").insert(values! {id: id, organization_id: project["organization_id"].as_i64().unwrap(), name: name, sponsor_id: 42000}).await?;
        }
        let alice = create!(User { name: "Alice", email: "alice@example.com", password: "password" }).await?;
        let bob = create!(User { name: "Bob", email: "bob@example.com", password: "password" }).await?;
        Ok::<_, laravel::Error>((alice, bob))
    }).await?;
    Ok(Fixture {
        app,
        advisor,
        alice,
        bob,
        revoked,
        name_hidden,
        rows_loaded,
        cases: serde_json::from_str(include_str!("../../../conformance/agents.json"))?,
    })
}

struct Visit<'a> {
    app: &'a Application,
    user: &'a User,
    url: String,
    agent: Value,
}

impl Fixture {
    async fn visit<'a>(&'a self, user: &'a User, path: &str) -> Visit<'a> {
        let response = self.app.get(format!("/admin/{path}")).acting_as(user).await;
        let inertia = response.assert_ok().assert_inertia();
        Visit {
            app: &self.app,
            user,
            url: inertia
                .prop("page.methodsUrl")
                .unwrap()
                .as_str()
                .unwrap()
                .to_owned(),
            agent: inertia.prop("panel.agent").unwrap().clone(),
        }
    }
}

impl Visit<'_> {
    fn choice(&self, kind: &str) -> &Value {
        self.agent["source"]["choices"]
            .as_array()
            .unwrap()
            .iter()
            .find(|item| item["kind"] == kind)
            .unwrap()
    }

    async fn call(&self, method: &str, mut arguments: Value) -> TestResponse {
        arguments["scope"] = self.agent["scope"].clone();
        self.app
            .post(&self.url)
            .acting_as(self.user)
            .json(json!({"component":"filament:agent", "method":method, "arguments":arguments}))
            .await
    }

    async fn start(&self, mut arguments: Value) -> TestResponse {
        arguments["source"] = self.agent["source"]["key"].clone();
        self.call("send", arguments).await
    }

    async fn delegate(&self, mut arguments: Value) -> TestResponse {
        arguments["source"] = self.agent["source"]["key"].clone();
        self.call("delegate", arguments).await
    }

    async fn timeline(&self, method: &str, arguments: Value) -> TestResponse {
        self.app
            .post(&self.url)
            .acting_as(self.user)
            .json(json!({"component":"timeline", "method":method, "arguments":arguments}))
            .await
    }

    async fn sources(&self) -> Value {
        self.timeline("getTimeline", json!({}))
            .await
            .assert_ok()
            .json()["result"]["sources"]
            .clone()
    }
}

#[test]
fn task_permissions_reject_client_expressions() {
    assert!(catch_unwind(|| Agent::new(General).tasks(state("enabled").is_true())).is_err());
    assert!(
        catch_unwind(|| Agent::new(General).task_actions(when(
            state("enabled").is_true(),
            vec!["sync".to_owned()],
            Vec::new()
        )))
        .is_err()
    );
}

#[laravel::test]
async fn an_inbox_on_the_task_origin_does_not_rebuild_its_table_or_send_selection_keys()
-> laravel::Result<()> {
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        projects
            .agent(Agent::new(advisor.clone()).tasks(true))
            .pages([(
                "index",
                Page::route("/")
                    .agent_context(
                        AgentContext::new()
                            .selection([11], [Project::name])
                            .table("table"),
                    )
                    .content([
                        Component::from(Inbox::new().sources([Tasks::inbox()])),
                        Table::new()
                            .columns([TextColumn::new("name")])
                            .records(|_, _| async { Ok(Vec::new()) })
                            .into(),
                    ]),
            )])
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("readContext", json!({"item":"1:original:selection"})),
                Reply::call("askUser", json!({"question":"Which supplier?"})),
            ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let selection = page.choice("selection");
    let response = page
        .delegate(json!({"question":"Review", "choices":[selection["key"]]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["requester"], "Alice");
    assert_eq!(task["task"]["status"], "waiting", "{task}");
    advisor.assert_reads("Review", &json!({"1:original:selection":{"name":"Atlas"}}));
    assert!(
        !json!(advisor.step("Review").tools)
            .to_string()
            .contains("#11")
    );
    let inbox = fixture
        .app
        .get("/admin/north/projects")
        .acting_as(&fixture.alice)
        .await;
    assert!(inbox.assert_ok().text().contains(&format!(
        "#filament-agent-task={}",
        task["id"].as_str().unwrap()
    )));
    Ok(())
}

#[laravel::test]
async fn a_shared_task_resumes_only_for_the_assignee_without_granting_private_context()
-> laravel::Result<()> {
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        projects.agent(
            Agent::new(advisor.clone())
                .authorize_using(|_, _: User| async { Ok(true) })
                .tasks(|_: Context| async { Ok(true) })
                .task_audience_using(
                    |context| async move { context.new_query::<User>()?.get().await },
                ),
        )
    })
    .await?;
    let case = &fixture.cases["task"];
    let _fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([Reply::call("askUser", json!({"question":case["question"]}))])
                .reply::<Advisor>(case["result"].as_str().unwrap())
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let home = fixture.visit(&fixture.bob, "north/home").await;
    assert!(home.agent["source"].get("tasks").is_none());
    home.delegate(json!({"question":"Unexpected"}))
        .await
        .assert_status(409);
    let audience = &page.agent["source"]["tasks"]["audience"]["key"];
    page.delegate(json!({"question":case["request"],"audience":audience,"choices":[page.choice("record")["key"]]})).await.assert_status(422);
    let response = page
        .delegate(json!({"question":case["request"],"audience":audience}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["status"], case["waiting"], "{task}");
    assert_eq!(task["task"]["questions"][0]["question"], case["question"]);
    let id = &task["id"];
    let assignee = &task["task"]["assignees"][0]["key"];
    let reassignment = page
        .call(
            "assign",
            json!({"id":id,"revision":task["revision"],"assignee":assignee}),
        )
        .await;
    let revision = &reassignment.assert_ok().json()["result"]["revision"];
    let inbox = fixture
        .app
        .get("/admin/north/tasks")
        .acting_as(&fixture.bob)
        .await;
    assert!(
        inbox
            .assert_ok()
            .text()
            .contains(&format!("#filament-agent-task={}", id.as_str().unwrap()))
    );
    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(11))
                .update(values! {name: "Changed"})
                .await
        })
        .await?;
    let answer = json!({"id":id,"revision":revision,"answer":case["answer"]});
    page.call("answer", answer.clone()).await.assert_status(409);
    home.call("cancel", answer.clone()).await.assert_status(403);
    let result = home.call("answer", answer.clone()).await;
    let completed = &result.assert_ok().json()["result"]["task"];
    assert_eq!(completed["status"], case["completed"], "{completed}");
    assert_eq!(completed["result"], case["result"]);
    assert_eq!(completed["questions"][0]["answeredBy"], "Bob");
    home.call("answer", answer)
        .await
        .assert_status(serde_json::from_value::<u16>(case["replay"].clone())?);
    assert!(
        advisor
            .steps
            .lock()
            .unwrap()
            .iter()
            .all(|step| step.tools.len() == 1)
    );
    assert_eq!(answer_output(&advisor), json!({"answer":case["answer"]}));
    Ok(())
}

// The first item in the tenant's inbox.
async fn inbox_item(fixture: &Fixture, user: &User) -> Value {
    let page = fixture
        .app
        .get("/admin/north/tasks")
        .acting_as(user)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    page["props"]["page"]["schema"][0]["schema"][0].clone()
}

// Calls an inbox item's action as `user` with the given request body.
async fn inbox_call(fixture: &Fixture, user: &User, body: Value) -> TestResponse {
    let url = fixture.visit(user, "north/tasks").await.url;
    fixture.app.post(url).acting_as(user).json(body).await
}

#[laravel::test]
async fn a_question_is_answered_from_the_inbox_and_an_item_that_changed_after_loading_is_refused()
-> laravel::Result<()> {
    let advisor = Advisor::default();
    let fixture =
        setup_with(|projects| projects.agent(Agent::new(advisor.clone()).tasks(true))).await?;
    let case = &fixture.cases["task"];
    let _fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([Reply::call("askUser", json!({"question":case["question"]}))])
                .script::<Advisor>([Reply::call(
                    "askUser",
                    json!({"question":"Which supplier?"}),
                )])
                .reply::<Advisor>(case["result"].as_str().unwrap())
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page.delegate(json!({"question":case["request"]})).await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["status"], case["waiting"], "{task}");
    let answer = async |user: &User, item: &Value, answer: &str| {
        let component = format!("{}.answer", item["key"].as_str().unwrap());
        let body = common::submit_modal(&component, json!({"answer":answer}));
        inbox_call(&fixture, user, body).await
    };
    let first = inbox_item(&fixture, &fixture.alice).await;
    assert_eq!(
        first["key"],
        format!(
            "inbox.agent-task-{}-{}",
            task["id"].as_str().unwrap(),
            task["revision"]
        )
    );
    assert_eq!(
        json!(common::inbox_actions(&first)),
        case["inbox"]["question"]
    );
    assert_eq!(
        first["schema"][0]["surfaces"]["modal"]["props"]["heading"],
        case["question"]
    );
    let blank = answer(&fixture.alice, &first, " ").await;
    assert!(
        blank.assert_ok().json()["result"]["errors"]
            .get("answer")
            .is_some()
    );
    answer(&fixture.bob, &first, "Per item")
        .await
        .assert_not_found();

    // Answering elsewhere moves the task on, so the old item no longer answers the new question.
    page.call(
        "answer",
        json!({"id":task["id"], "revision":task["revision"], "answer":case["answer"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "waiting");
    answer(&fixture.alice, &first, "Per item")
        .await
        .assert_not_found();
    let second = inbox_item(&fixture, &fixture.alice).await;
    assert_eq!(second["props"]["title"], "Which supplier?");
    answer(&fixture.alice, &second, "Acme").await.assert_ok();
    let opened = page.call("open", json!({"id":task["id"]})).await;
    let completed = &opened.assert_ok().json()["result"]["task"];
    assert_eq!(completed["status"], case["completed"], "{completed}");
    assert_eq!(
        completed["questions"],
        json!([
            {"question":case["question"], "answer":case["answer"], "answeredBy":"Alice"},
            {"question":"Which supplier?", "answer":"Acme", "answeredBy":"Alice"},
        ])
    );
    assert_eq!(inbox_item(&fixture, &fixture.alice).await, Value::Null);
    Ok(())
}

fn answer_output(advisor: &Advisor) -> Value {
    let steps = advisor.steps.lock().unwrap();
    let reply = steps
        .last()
        .unwrap()
        .messages
        .iter()
        .flat_map(ai::Message::tool_results_iter)
        .find(|result| result.name == "askUser")
        .unwrap();
    let ToolOutput::Json(value) = &reply.output else {
        panic!("expected a JSON answer")
    };
    value.clone()
}

#[laravel::test]
async fn a_task_reads_the_redacted_value_when_the_requester_loses_membership_during_inference()
-> laravel::Result<()> {
    let advisor = Advisor {
        revoke_membership: true,
        ..Advisor::default()
    };
    let fixture = setup_with(|projects| {
        projects
            .agent(Agent::new(advisor.clone()).tasks(true))
            .pages([(
                "view",
                Page::route("/{record}").agent_context(AgentContext::new().page(
                    |context: Context| async move {
                        let requester = context.request().user::<User>().await?.unwrap();
                        let budget = if requester.membership == "editor" {
                            json!(42000)
                        } else {
                            json!("redacted")
                        };
                        Ok([("budget".to_owned(), budget)].into())
                    },
                )),
            )])
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            db::table("users")
                .filter(col("id").eq(fixture.alice.id))
                .update(values! { membership: "editor" })
                .await?;
            Ok::<_, laravel::Error>(ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("readContext", json!({"item":"1:original:page:budget"})),
                Reply::text("Reviewed"),
            ]))
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    page.delegate(json!({"question":"Budget", "choices":[page.choice("page")["key"]]}))
        .await
        .assert_ok()
        .assert_json_path("result.task.status", "completed");
    advisor.assert_reads("Budget", &json!({"1:original:page:budget":"redacted"}));
    Ok(())
}

#[laravel::test]
async fn a_task_does_not_run_an_application_tool_bound_to_a_former_role() -> laravel::Result<()> {
    check_task_tool_access(true).await
}

#[laravel::test]
async fn callback_task_tools_never_run_without_a_requester_check() -> laravel::Result<()> {
    check_task_tool_access(false).await
}

async fn check_task_tool_access(profile: bool) -> laravel::Result<()> {
    let reads = Arc::new(Mutex::new(Vec::new()));
    let fixture = setup_with_profile(profile, |projects| {
        let reads = Arc::clone(&reads);
        let advisor = Advisor {
            revoke_membership: true,
            ..Advisor::default()
        };
        projects.agent(
            Agent::new(advisor)
                .tasks(true)
                .tools(move |context: Context| {
                    let reads = Arc::clone(&reads);
                    async move {
                        let requester = context.request().user::<User>().await?.unwrap();
                        Ok(Tools::new().with(project_summary(requester.membership, reads)))
                    }
                }),
        )
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            db::table("users")
                .filter(col("id").eq(fixture.alice.id))
                .update(values! { membership: "editor" })
                .await?;
            let replies = || {
                [
                    Reply::call("projectSummary", json!({})),
                    Reply::text("Reviewed"),
                ]
            };
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<Advisor>(replies())
                    .script::<Advisor>(replies()),
            )
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    // Conversations still offer the tool, and the task composer leaves it out without a requester check.
    assert_eq!(
        page.agent["source"]["tasks"].get("excludesTools"),
        (!profile).then_some(&json!(true))
    );
    let request = json!({"question":"Summarize", "choices":[page.choice("tool")["key"]]});
    if !profile {
        // Without `authorize_using()` or a profile, no call could recheck the requester.
        page.delegate(request).await.assert_status(422);
        fake.assert_not_prompted::<Advisor>();
        assert!(reads.lock().unwrap().is_empty());
        return Ok(());
    }
    page.delegate(request.clone())
        .await
        .assert_ok()
        .assert_json_path("result.task.status", "failed");
    assert!(reads.lock().unwrap().is_empty());
    page.delegate(request)
        .await
        .assert_ok()
        .assert_json_path("result.task.status", "completed");
    assert_eq!(*reads.lock().unwrap(), ["member"]);
    Ok(())
}

#[laravel::test]
async fn tasks_offer_only_resource_tools_that_read_and_only_with_a_requester_check()
-> laravel::Result<()> {
    for profile in [false, true] {
        let fixture = setup_with_profile(profile, |projects| {
            projects.actions([&EditAction::new()]).agent(
                Agent::new(Advisor::default())
                    .tasks(true)
                    .resource_tools(ResourceTools::new().resource("projects", ["read", "update"])),
            )
        })
        .await?;
        let page = fixture.visit(&fixture.alice, "north/projects/11").await;
        // Resource tools act as the requester they were built for, as a `tools()` callback may.
        assert_eq!(
            page.agent["source"]["tasks"].get("excludesTools"),
            (!profile).then_some(&json!(true))
        );
        let key = |tool: &str| {
            page.agent["source"]["choices"]
                .as_array()
                .unwrap()
                .iter()
                .find(|choice| choice["field"] == tool)
                .unwrap()["key"]
                .clone()
        };
        page.delegate(json!({"question":"Rename the project", "choices":[key("projects_update")]}))
            .await
            .assert_status(422);
        if !profile {
            page.delegate(json!({"question":"Read the project", "choices":[key("projects_read")]}))
                .await
                .assert_status(422);
        }
    }
    Ok(())
}

#[laravel::test]
async fn a_private_task_warns_the_agent_when_a_selected_value_changes_during_a_pause()
-> laravel::Result<()> {
    let advisor = Advisor::default();
    let fixture =
        setup_with(|projects| projects.agent(Agent::new(advisor.clone()).tasks(true))).await?;
    let _fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([Reply::call(
                    "askUser",
                    json!({"question":"Which supplier?"}),
                )])
                .reply::<Advisor>("Reviewed")
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Review","choices":[page.choice("record")["key"]]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    let step = json!({"id":task["id"],"revision":task["revision"],"answer":"Vendor"});
    fixture
        .visit(&fixture.bob, "north/home")
        .await
        .call("open", step.clone())
        .await
        .assert_not_found();
    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(11))
                .update(values! {name: "Changed"})
                .await
        })
        .await?;
    let completed = page.call("answer", step).await;
    assert_eq!(
        completed.assert_ok().json()["result"]["task"]["result"],
        "Reviewed"
    );
    let output = answer_output(&advisor);
    assert_eq!(output["answer"], "Vendor");
    assert!(output["warning"].as_str().unwrap().contains("data changed"));
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one task follows the action from confirmation through result revocation"
)]
async fn a_task_runs_a_selected_registered_action_once_after_confirmation() -> laravel::Result<()> {
    static READABLE: AtomicBool = AtomicBool::new(true);
    let runs = Arc::new(AtomicU16::new(0));
    let counter = Arc::clone(&runs);
    let disabled = Arc::new(AtomicBool::new(false));
    let hidden = Arc::clone(&disabled);
    let disable = Arc::clone(&disabled);
    let checks = Arc::new(AtomicU16::new(0));
    let locked = Arc::clone(&checks);
    let sync = Action::new("sync")
        .label(|context: Context| async move {
            let project = context.subject::<Project>()?;
            Ok(project.map_or_else(
                || "Sync".to_owned(),
                |project| format!("Sync {}", project.name),
            ))
        })
        .retryable(true)
        .disabled(move |_: Context| ready(Ok(hidden.load(Ordering::SeqCst))))
        .record_handler(move |user: &User, project: Project| {
            assert_eq!(user.name, "Alice");
            assert_eq!(project.id, 11);
            assert!(
                locked.load(Ordering::SeqCst) >= 2,
                "check both confirmation and execution under lock"
            );
            disable.store(true, Ordering::SeqCst);
            counter.fetch_add(1, Ordering::SeqCst);
            ready(Ok(()))
        })
        .authorize_result_using(|user: &User, _: ResultContext<'_, Project>| {
            user.name == "Alice" && READABLE.load(Ordering::SeqCst)
        })
        .agent_tasks(true);
    let other = |name| {
        Action::new(name)
            .retryable(true)
            .record_handler(|_: &User, _: Project| ready(Ok(())))
            .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
    };
    let ordinary = other("ordinary");
    let withdrawn = other("withdrawn").agent_tasks(true).agent_tasks(false);
    let fixture = setup_with(|projects| {
        projects.actions([&sync, &ordinary, &withdrawn]).agent(
            Agent::new(General)
                .tasks(true)
                .task_actions(move |_: Context| {
                    let checks = Arc::clone(&checks);
                    async move {
                        if db::in_transaction()? {
                            checks.fetch_add(1, Ordering::SeqCst);
                        }
                        Ok(["sync", "ordinary", "withdrawn", "missing"]
                            .map(str::to_owned)
                            .to_vec())
                    }
                }),
        )
    })
    .await?;
    let case = &fixture.cases["task"];
    fixture
        .app
        .scope(async || {
            db::default_connection()?
                .transaction(ActionReceipts::migrate)
                .await
        })
        .await?;
    let _fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .script::<General>([Reply::call("requestAction", case["sync"].clone())])
                .script::<General>([Reply::call(
                    "askUser",
                    json!({"question":"Sync succeeded. Send a summary?"}),
                )])
                .reply::<General>("Synced")
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    assert_eq!(
        page.agent["source"]["tasks"]["actions"],
        json!([{"key":"sync", "label":"Sync Atlas"}])
    );
    page.delegate(json!({"question":"Sync", "actions":["missing"]}))
        .await
        .assert_status(422);
    let response = page
        .delegate(json!({"question":"Sync", "actions":["sync"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["status"], "confirming", "{task}");
    assert_eq!(task["task"]["confirmation"]["action"], "Sync Atlas");
    assert_eq!(task["task"]["confirmation"]["input"], json!([]));
    assert_eq!(task["task"]["confirmation"]["available"], true);
    assert_eq!(runs.load(Ordering::SeqCst), 0);
    let confirmation = json!({"id":task["id"],"revision":task["revision"]});
    disabled.store(true, Ordering::SeqCst);
    page.call("open", confirmation.clone())
        .await
        .assert_ok()
        .assert_json_path("result.task.confirmation.action", "Sync Atlas");
    page.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items.0.taskStatus", "confirming");
    let inbox = fixture
        .app
        .get("/admin/north/tasks")
        .acting_as(&fixture.alice)
        .await;
    let inbox = inbox.assert_ok().text();
    assert!(inbox.contains("#filament-agent-task="));
    assert!(inbox.contains("Confirm Sync Atlas on"), "{inbox}");
    disabled.store(false, Ordering::SeqCst);
    let result = page.call("confirm", confirmation.clone()).await;
    let waiting = &result.assert_ok().json()["result"];
    assert_eq!(waiting["task"]["status"], "waiting", "{waiting}");
    let answer = json!({"id":task["id"], "revision":waiting["revision"], "answer":"Yes"});
    READABLE.store(false, Ordering::SeqCst);
    page.call("open", confirmation.clone())
        .await
        .assert_not_found();
    page.call("answer", answer.clone()).await.assert_not_found();
    page.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", json!([]));
    let inbox = fixture
        .app
        .get("/admin/north/tasks")
        .acting_as(&fixture.alice)
        .await;
    assert!(!inbox.assert_ok().text().contains("Sync succeeded"));
    READABLE.store(true, Ordering::SeqCst);
    let response = page.call("answer", answer).await;
    let completed = &response.assert_ok().json()["result"]["task"];
    assert_eq!(completed["status"], case["completed"], "{completed}");
    assert_eq!(completed["result"], "Synced");
    assert_eq!(
        completed["operations"],
        json!([{"action":"Sync Atlas","outcome":"success"}])
    );
    page.call("confirm", confirmation.clone())
        .await
        .assert_status(409);
    page.call("open", confirmation.clone())
        .await
        .assert_ok()
        .assert_json_path("result.task.operations.0.outcome", "success");
    READABLE.store(false, Ordering::SeqCst);
    page.call("open", confirmation).await.assert_not_found();
    page.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", json!([]));
    assert_eq!(runs.load(Ordering::SeqCst), 1);
    Ok(())
}

#[laravel::test]
async fn a_confirmation_stays_visible_and_stoppable_after_a_record_change_hides_its_action()
-> laravel::Result<()> {
    static RAN: AtomicBool = AtomicBool::new(false);
    let sync = Action::new("sync")
        .retryable(true)
        .hidden(|context: Context| async move {
            Ok(context
                .subject::<Project>()?
                .is_some_and(|project| project.budget == Some(100)))
        })
        .record_handler(|_: &User, _: Project| {
            RAN.store(true, Ordering::SeqCst);
            ready(Ok(()))
        })
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    let fixture = setup_with(|projects| {
        projects
            .actions([&sync])
            .agent(Agent::new(General).tasks(true).task_actions(["sync"]))
    })
    .await?;
    let request = || Reply::call("requestAction", fixture.cases["task"]["sync"].clone());
    let _fake = fixture
        .app
        .scope(async || {
            db::default_connection()?
                .transaction(ActionReceipts::migrate)
                .await?;
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<General>([request()])
                    .script::<General>([request()])
                    .reply::<General>("Reconsidered"),
            )
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let mut tasks = Vec::new();
    for _ in 0..2 {
        let response = page
            .delegate(json!({"question":"Sync", "actions":["sync"]}))
            .await;
        let task = &response.assert_ok().json()["result"];
        assert_eq!(task["task"]["status"], "confirming", "{task}");
        tasks.push(json!({"id":task["id"], "revision":task["revision"]}));
    }
    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(11))
                .update(values! {sponsor_id: 100})
                .await
        })
        .await?;
    page.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items.0.taskStatus", "confirming")
        .assert_json_path("result.items.1.taskStatus", "confirming");
    page.call("open", tasks[0].clone())
        .await
        .assert_ok()
        .assert_json_path("result.task.confirmation.action", "Sync");
    page.call("cancel", tasks[0].clone())
        .await
        .assert_ok()
        .assert_json_path("result.task.status", "stopped");
    let response = page.call("confirm", tasks[1].clone()).await;
    let completed = &response.assert_ok().json()["result"]["task"];
    assert_eq!(completed["status"], "completed", "{completed}");
    assert_eq!(completed["result"], "Reconsidered");
    assert_eq!(completed["operations"], json!([]));
    assert!(!RAN.load(Ordering::SeqCst));
    Ok(())
}

#[laravel::test]
async fn a_requested_action_is_confirmed_or_declined_from_the_inbox() -> laravel::Result<()> {
    for (method, runs) in [("confirm", 1), ("decline", 0)] {
        let calls = Arc::new(AtomicU16::new(0));
        let counter = Arc::clone(&calls);
        let sync = Action::new("sync")
            .label("Sync")
            .retryable(true)
            .schema([TextInput::new("note").label("Note")])
            .handler(move |user: &User, project: Project, _: Value| {
                assert_eq!((project.id, user.name.as_str()), (11, "Alice"));
                counter.fetch_add(1, Ordering::SeqCst);
                ready(Ok::<_, laravel::Error>(()))
            })
            .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
            .agent_tasks(true);
        let fixture = setup_with(|projects| {
            projects
                .actions([&sync])
                .agent(Agent::new(General).tasks(true).task_actions(["sync"]))
        })
        .await?;
        let _fake = fixture
            .app
            .scope(async || {
                db::default_connection()?
                    .transaction(ActionReceipts::migrate)
                    .await?;
                Ok::<_, laravel::Error>(
                    ai::fake()
                        .prevent_stray_prompts()
                        .script::<General>([Reply::call(
                            "requestAction",
                            json!({"action":"sync", "input":r#"{"note":"Rush"}"#}),
                        )])
                        .reply::<General>("Done"),
                )
            })
            .await?;
        let page = fixture.visit(&fixture.alice, "north/projects/11").await;
        let response = page
            .delegate(json!({"question":"Sync", "actions":["sync"]}))
            .await;
        let task = &response.assert_ok().json()["result"];
        assert_eq!(task["task"]["status"], "confirming", "{task}");
        let target = task["task"]["confirmation"]["target"].as_str().unwrap();
        let item = inbox_item(&fixture, &fixture.alice).await;
        let key = item["key"].as_str().unwrap();
        assert_eq!(
            json!(common::inbox_actions(&item)),
            fixture.cases["task"]["inbox"]["confirmation"]
        );
        assert_eq!(
            item["schema"][0]["surfaces"]["modal"]["props"]["heading"],
            format!("Run Sync on {target}?")
        );
        let surface = json!({"surface":"modal", "mount":{}});
        let prepare = common::call(
            &format!("{key}.confirm"),
            "prepareSurface",
            surface,
            json!({}),
        );
        let prepared = inbox_call(&fixture, &fixture.alice, prepare).await;
        let entry = &prepared.assert_ok().json()["result"]["schema"][0]["schema"][0]["props"];
        assert_eq!(entry["label"], "Note");
        assert_eq!(entry["state"], "Rush");

        let component = format!("{key}.{method}");
        let action = common::call(&component, "action", json!({}), json!({}));
        inbox_call(&fixture, &fixture.bob, action)
            .await
            .assert_not_found();
        inbox_call(
            &fixture,
            &fixture.alice,
            common::submit_modal(&component, json!({})),
        )
        .await
        .assert_ok();
        assert_eq!(calls.load(Ordering::SeqCst), runs);
        assert_eq!(inbox_item(&fixture, &fixture.alice).await, Value::Null);
    }
    Ok(())
}

#[laravel::test]
async fn an_action_disabled_while_claiming_its_receipt_is_recorded_as_a_failure()
-> laravel::Result<()> {
    static DISABLED: AtomicBool = AtomicBool::new(false);
    let sync = Action::new("sync")
        .retryable(true)
        .disabled(|_: Context| ready(Ok(DISABLED.load(Ordering::SeqCst))))
        .record_handler(
            |_: &User, _: Project| -> std::future::Ready<laravel::Result<()>> {
                panic!("a disabled action must not run")
            },
        )
        .authorize_result_using(|_: &User, context: ResultContext<'_, Project>| {
            if context.data.is_some() {
                DISABLED.store(true, Ordering::SeqCst);
            }
            true
        })
        .agent_tasks(true);
    let fixture = setup_with(|projects| {
        projects
            .actions([&sync])
            .agent(Agent::new(General).tasks(true).task_actions(["sync"]))
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            db::default_connection()?
                .transaction(ActionReceipts::migrate)
                .await?;
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<General>([Reply::call(
                        "requestAction",
                        fixture.cases["task"]["sync"].clone(),
                    )])
                    .reply::<General>("Reconsidered"),
            )
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Sync", "actions":["sync"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    let response = page
        .call(
            "confirm",
            json!({"id":task["id"], "revision":task["revision"]}),
        )
        .await;
    let completed = &response.assert_ok().json()["result"]["task"];
    assert_eq!(completed["status"], "completed", "{completed}");
    assert_eq!(
        completed["operations"],
        json!([{"action":"Sync","outcome":"failure"}])
    );
    Ok(())
}

#[laravel::test]
async fn a_task_awaiting_review_reaches_the_inbox_only_once_the_round_is_decided()
-> laravel::Result<()> {
    let approval = Approval::new()
        .authorize_request_using(|_: &User, _: ApprovalContext<'_, Project>| true)
        .authorize_decision_using(|_: &User, _: ApprovalContext<'_, Project>| true);
    let sync = Action::new("sync")
        .retryable(true)
        .record_handler(
            |_: &User, _: Project| -> std::future::Ready<laravel::Result<()>> {
                panic!("an undecided request must not run")
            },
        )
        .requires_approval(approval)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    let fixture = setup_with(|projects| {
        projects
            .actions([&sync])
            .agent(Agent::new(General).tasks(true).task_actions(["sync"]))
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            let connection = db::default_connection()?;
            connection.transaction(ApprovalRounds::migrate).await?;
            connection.transaction(ActionReceipts::migrate).await?;
            Ok::<_, laravel::Error>(ai::fake().prevent_stray_prompts().script::<General>([
                Reply::call("requestAction", fixture.cases["task"]["sync"].clone()),
            ]))
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Sync", "actions":["sync"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    page.call(
        "confirm",
        json!({"id":task["id"], "revision":task["revision"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "review");
    let inbox = async || {
        let response = fixture
            .app
            .get("/admin/north/tasks")
            .acting_as(&fixture.alice)
            .await;
        response.assert_ok().text()
    };
    assert!(!inbox().await.contains("#filament-agent-task="));
    // A replaced round leaves no reviewer to decide it, so the owner can still resume the task.
    let supersede = async |at: Option<jiff::Timestamp>| {
        fixture
            .app
            .scope(async || {
                db::table("filament_approval_rounds")
                    .update(values! { superseded_at: at })
                    .await
            })
            .await
    };
    supersede(Some(jiff::Timestamp::now())).await?;
    let replaced = inbox().await;
    assert!(replaced.contains("Check review of Sync on"), "{replaced}");
    supersede(None).await?;
    fixture
        .app
        .scope(async || {
            db::table("filament_approval_rounds")
                .update(values! {decision: "rejected"})
                .await
        })
        .await?;
    let decided = inbox().await;
    assert!(decided.contains("Check review of Sync on"), "{decided}");
    let item = inbox_item(&fixture, &fixture.alice).await;
    assert_eq!(
        json!(common::inbox_actions(&item)),
        fixture.cases["task"]["inbox"]["review"]
    );
    assert_eq!(
        item["schema"][0]["surfaces"]["modal"]["props"]["description"],
        "Rejected"
    );
    Ok(())
}

#[laravel::test]
async fn a_task_losing_direct_permission_during_the_receipt_claim_cannot_bypass_approval()
-> laravel::Result<()> {
    static RECHECKED: AtomicBool = AtomicBool::new(false);
    async fn revoke(user: &User, context: ResultContext<'_, Project>) -> laravel::Result<Access> {
        if context.data.is_some() {
            db::table("users")
                .filter(col("id").eq(user.id))
                .update(values! {membership: "revoked"})
                .await?;
        }
        Ok(Access::allow())
    }
    let approval = Approval::new()
        .authorize_request_using(|_: &User, _: ApprovalContext<'_, Project>| true)
        .authorize_decision_using(|_: &User, _: ApprovalContext<'_, Project>| true)
        .authorize_direct_run_using(|user: &User, _: ApprovalContext<'_, Project>| {
            if user.membership == "revoked" {
                RECHECKED.store(true, Ordering::SeqCst);
                return false;
            }
            true
        });
    let sync = Action::new("sync")
        .retryable(true)
        .record_handler(
            |_: &User, _: Project| -> std::future::Ready<laravel::Result<()>> {
                panic!("a revoked requester must not run without approval")
            },
        )
        .requires_approval(approval)
        .authorize_result_using(revoke)
        .agent_tasks(true);
    let fixture = setup_with(|projects| {
        projects
            .actions([&sync])
            .agent(Agent::new(General).tasks(true).task_actions(["sync"]))
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            let connection = db::default_connection()?;
            connection.transaction(ApprovalRounds::migrate).await?;
            connection.transaction(ActionReceipts::migrate).await?;
            Ok::<_, laravel::Error>(ai::fake().prevent_stray_prompts().script::<General>([
                Reply::call("requestAction", fixture.cases["task"]["sync"].clone()),
            ]))
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Sync", "actions":["sync"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["status"], "confirming", "{task}");
    page.call(
        "confirm",
        json!({"id":task["id"], "revision":task["revision"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "failed");
    assert!(RECHECKED.load(Ordering::SeqCst));
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "one task follows a proposal from confirmation until a reviewer applies it"
)]
async fn a_task_stores_a_confirmed_proposal_on_the_requesters_behalf_for_someone_else_to_apply()
-> laravel::Result<()> {
    #[derive(serde::Deserialize, serde::Serialize)]
    struct Rename {
        name: String,
    }
    static CALLS: Mutex<Vec<(u64, String, String)>> = Mutex::new(Vec::new());
    async fn rename_project(
        user: &User,
        mut project: Project,
        input: Rename,
    ) -> laravel::Result<()> {
        CALLS
            .lock()
            .unwrap()
            .push((project.id, user.name.clone(), input.name.clone()));
        project.update().name(input.name).await
    }
    // Applying the proposal hides the action, which must not make the resumed task stale.
    let rename = Action::new("rename")
        .schema([TextInput::new("name").required(true)])
        .retryable(true)
        .hidden(|context: Context| async move {
            Ok(context
                .subject::<Project>()?
                .is_some_and(|project| project.name != "Atlas"))
        })
        .handler(rename_project)
        .requires_approval(
            Approval::new()
                .applied_by_reviewer(true)
                .authorize_request_using(|_: &User, _: ApprovalContext<'_, Project>| true)
                .authorize_decision_using(|user: &User, _: ApprovalContext<'_, Project>| {
                    user.name == "Bob"
                }),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    // Nobody may request it, so no task can propose it.
    let unrequestable = Action::new("unrequestable")
        .schema([TextInput::new("name").required(true)])
        .retryable(true)
        .handler(rename_project)
        .requires_approval(Approval::new().applied_by_reviewer(true))
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    let advisor = Advisor::default();
    let fixture = setup_with_pages(
        true,
        |projects| {
            projects.actions([&rename, &unrequestable]).agent(
                Agent::new(advisor.clone())
                    .tasks(true)
                    .task_actions(["rename", "unrequestable"]),
            )
        },
        |projects| {
            vec![
                Page::new("review").content((
                    Timeline::new()
                        .subject(
                            Subject::of::<Project>().resolve_using(|context| async move {
                                context.new_query::<Project>()?.find_or_fail(11).await
                            }),
                        )
                        .sources([Approvals::for_record(projects)]),
                    Inbox::new().sources([Approvals::inbox(projects)]),
                )),
            ]
        },
    )
    .await?;
    let case = &fixture.cases["task"]["proposal"];
    let _fake = fixture
        .app
        .scope(async || {
            let connection = db::default_connection()?;
            connection.transaction(ApprovalRounds::migrate).await?;
            connection.transaction(ActionReceipts::migrate).await?;
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<Advisor>([Reply::call(
                        "requestAction",
                        json!({"action":case["action"], "input":case["input"]}),
                    )])
                    .reply::<Advisor>("Proposed"),
            )
        })
        .await?;
    let rounds = async || {
        fixture
            .app
            .scope(async || db::table("filament_approval_rounds").get::<Round>().await)
            .await
    };
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    assert_eq!(
        page.agent["source"]["tasks"]["actions"],
        json!([{"key":"rename", "label":"Rename"}])
    );
    let response = page
        .delegate(json!({"question":"Rename", "actions":["rename"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["status"], "confirming", "{task}");
    assert_eq!(task["task"]["confirmation"]["proposal"], true);
    assert!(rounds().await?.is_empty());
    let response = page
        .call(
            "confirm",
            json!({"id":task["id"], "revision":task["revision"]}),
        )
        .await;
    let review = &response.assert_ok().json()["result"];
    assert_eq!(review["task"]["status"], "review", "{review}");
    let [round] = &rounds().await?[..] else {
        panic!("a confirmed proposal stores exactly one request");
    };
    let id = &round.id;
    assert_eq!(
        round.agent.as_deref(),
        Some(std::any::type_name::<Advisor>())
    );
    let name = async || {
        fixture
            .app
            .scope(async || Project::find_or_fail(11).await)
            .await
            .map(|project| project.name)
    };
    assert_eq!(name().await?, "Atlas");

    let timeline = fixture.visit(&fixture.alice, "north/review").await;
    let entry = &timeline.sources().await[0]["entries"][0]["data"];
    assert_eq!(entry["agent"], true, "{entry}");
    assert_eq!(entry["requester"], "Alice");
    assert_eq!(entry["canDecide"], false);
    let reviewer = fixture.visit(&fixture.bob, "north/review").await;
    // The reviewer's inbox says the assistant proposed it, as the timeline does.
    let inbox = fixture
        .app
        .get("/admin/north/review")
        .acting_as(&fixture.bob)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json();
    assert_eq!(
        inbox["props"]["page"]["schema"][1]["schema"][0]["schema"][0]["surfaces"]["modal"]["props"]
            ["description"],
        format!("Rename · {}", case["requestedBy"].as_str().unwrap())
    );
    let surface = async |visit: &Visit<'_>, method: &str, mut arguments: Value| {
        arguments["surface"] = json!("applyApproval");
        arguments["mount"] = json!({"id":id, "explanation":"Reviewed"});
        fixture
            .app
            .post(&visit.url)
            .acting_as(visit.user)
            .json(common::call("timeline", method, arguments, json!({})))
            .await
    };
    // The person the assistant proposed it for can't apply their own request.
    surface(&timeline, "prepareSurface", json!({}))
        .await
        .assert_status(403);
    let form = surface(&reviewer, "prepareSurface", json!({}))
        .await
        .assert_ok()
        .json()["result"]["schema"][0]["props"]
        .clone();
    assert_eq!(form["state"]["name"], case["name"], "{form}");
    let mut request = common::call("approval", "submit", json!({}), form["state"].clone());
    request["editBaseline"] = form["editBaseline"].clone();
    let apply = json!({"key":"applyApproval", "request":request});
    surface(&timeline, "applySurface", apply.clone())
        .await
        .assert_status(403);
    surface(&reviewer, "applySurface", apply).await.assert_ok();

    let response = page
        .call(
            "resume",
            json!({"id":task["id"], "revision":review["revision"]}),
        )
        .await;
    let completed = &response.assert_ok().json()["result"]["task"];
    assert_eq!(completed["status"], "completed", "{completed}");
    assert_eq!(completed["operations"], json!([]));
    // Applying the proposal changed the record, which doesn't make its review stale.
    let reply = advisor
        .steps
        .lock()
        .unwrap()
        .iter()
        .flat_map(|step| step.messages.iter().chain(&step.response_messages))
        .flat_map(ai::Message::tool_results_iter)
        .filter(|result| result.name == "requestAction")
        .last()
        .map(|result| result.output.clone());
    assert_eq!(
        reply,
        Some(ToolOutput::json(json!({"outcome":case["outcome"]})))
    );
    assert_eq!(
        *CALLS.lock().unwrap(),
        [(
            11,
            "Bob".to_owned(),
            case["name"].as_str().unwrap().to_owned()
        )]
    );
    assert_eq!(name().await?, case["name"]);
    let [round] = &rounds().await?[..] else {
        panic!("applying a proposal doesn't add a request");
    };
    assert_eq!(round.outcome.as_deref(), case["outcome"].as_str());
    Ok(())
}

#[laravel::test]
async fn a_task_runs_a_reviewer_applied_action_directly_when_the_requester_may_skip_review()
-> laravel::Result<()> {
    #[derive(serde::Deserialize, serde::Serialize)]
    struct Rename {
        name: String,
    }
    static CALLS: Mutex<Vec<(u64, String, String)>> = Mutex::new(Vec::new());
    async fn rename_project(
        user: &User,
        mut project: Project,
        input: Rename,
    ) -> laravel::Result<()> {
        CALLS
            .lock()
            .unwrap()
            .push((project.id, user.name.clone(), input.name.clone()));
        project.update().name(input.name).await
    }
    let rename = Action::new("rename")
        .schema([TextInput::new("name").required(true)])
        .retryable(true)
        .handler(rename_project)
        .requires_approval(
            Approval::new()
                .applied_by_reviewer(true)
                .authorize_direct_run_using(|_: &User, _: ApprovalContext<'_, Project>| true),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        projects.actions([&rename]).agent(
            Agent::new(advisor.clone())
                .tasks(true)
                .task_actions(["rename"]),
        )
    })
    .await?;
    let case = &fixture.cases["task"]["proposal"];
    let _fake = fixture
        .app
        .scope(async || {
            let connection = db::default_connection()?;
            connection.transaction(ApprovalRounds::migrate).await?;
            connection.transaction(ActionReceipts::migrate).await?;
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<Advisor>([Reply::call(
                        "requestAction",
                        json!({"action":case["action"], "input":case["input"]}),
                    )])
                    .reply::<Advisor>("Renamed"),
            )
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Rename", "actions":["rename"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["confirmation"].get("proposal"), None, "{task}");
    page.call(
        "confirm",
        json!({"id":task["id"], "revision":task["revision"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "completed");
    let rounds = fixture
        .app
        .scope(async || db::table("filament_approval_rounds").get::<Round>().await)
        .await?;
    assert!(rounds.is_empty());
    assert_eq!(
        *CALLS.lock().unwrap(),
        [(
            11,
            "Alice".to_owned(),
            case["name"].as_str().unwrap().to_owned()
        )]
    );
    Ok(())
}

#[laravel::test]
async fn a_task_reports_a_proposal_the_record_already_matches_as_stale() -> laravel::Result<()> {
    #[derive(serde::Deserialize, serde::Serialize)]
    struct Rename {
        name: String,
    }
    let rename = Action::new("rename")
        .schema([TextInput::new("name").required(true)])
        .retryable(true)
        .handler(
            |_: &User, _: Project, _: Rename| -> std::future::Ready<laravel::Result<()>> {
                panic!("a proposal must not run")
            },
        )
        .requires_approval(
            Approval::new()
                .applied_by_reviewer(true)
                .authorize_request_using(|_: &User, _: ApprovalContext<'_, Project>| true),
        )
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        projects.actions([&rename]).agent(
            Agent::new(advisor.clone())
                .tasks(true)
                .task_actions(["rename"]),
        )
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            let connection = db::default_connection()?;
            connection.transaction(ApprovalRounds::migrate).await?;
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<Advisor>([Reply::call(
                        "requestAction",
                        json!({"action":"rename", "input":r#"{"name":"Atlas"}"#}),
                    )])
                    .reply::<Advisor>("Unchanged"),
            )
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Rename", "actions":["rename"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["confirmation"]["proposal"], true, "{task}");
    page.call(
        "confirm",
        json!({"id":task["id"], "revision":task["revision"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "completed");
    let reply = advisor
        .steps
        .lock()
        .unwrap()
        .iter()
        .flat_map(|step| step.messages.iter().chain(&step.response_messages))
        .flat_map(ai::Message::tool_results_iter)
        .filter(|result| result.name == "requestAction")
        .last()
        .map(|result| result.output.clone());
    assert_eq!(
        reply,
        Some(ToolOutput::json(
            json!({"outcome":"The data changed. Read the current values and reconsider the change before requesting a new confirmation."})
        ))
    );
    let rounds = fixture
        .app
        .scope(async || db::table("filament_approval_rounds").get::<Round>().await)
        .await?;
    assert!(rounds.is_empty());
    Ok(())
}

#[laravel::test]
async fn a_task_marks_the_requester_run_approval_request_it_makes() -> laravel::Result<()> {
    let approval = Approval::new()
        .authorize_request_using(|_: &User, _: ApprovalContext<'_, Project>| true)
        .authorize_decision_using(|_: &User, _: ApprovalContext<'_, Project>| true);
    let sync = Action::new("sync")
        .retryable(true)
        .record_handler(
            |_: &User, _: Project| -> std::future::Ready<laravel::Result<()>> {
                panic!("an undecided request must not run")
            },
        )
        .requires_approval(approval)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true)
        .agent_tasks(true);
    let fixture = setup_with_pages(
        true,
        |projects| {
            projects
                .actions([&sync])
                .agent(Agent::new(General).tasks(true).task_actions(["sync"]))
        },
        |projects| {
            vec![
                Page::new("direct").content([sync.for_subject(projects).unwrap().subject(
                    Subject::of::<Project>().resolve_using(|context| async move {
                        context.new_query::<Project>()?.find_or_fail(11).await
                    }),
                )]),
            ]
        },
    )
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            let connection = db::default_connection()?;
            connection.transaction(ApprovalRounds::migrate).await?;
            connection.transaction(ActionReceipts::migrate).await?;
            Ok::<_, laravel::Error>(ai::fake().prevent_stray_prompts().script::<General>([
                Reply::call("requestAction", fixture.cases["task"]["sync"].clone()),
            ]))
        })
        .await?;
    let agents = async || {
        fixture
            .app
            .scope(async || {
                let rounds = db::table("filament_approval_rounds").get::<Round>().await?;
                let mut agents = rounds
                    .into_iter()
                    .map(|round| round.agent)
                    .collect::<Vec<_>>();
                agents.sort();
                Ok::<_, laravel::Error>(agents)
            })
            .await
    };
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Sync", "actions":["sync"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(task["task"]["status"], "confirming", "{task}");
    assert!(task["task"]["confirmation"].get("proposal").is_none());
    page.call(
        "confirm",
        json!({"id":task["id"], "revision":task["revision"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "review");
    let agent = Some(std::any::type_name::<General>().to_owned());
    assert_eq!(agents().await?, std::slice::from_ref(&agent));
    let direct = fixture.visit(&fixture.alice, "north/direct").await;
    fixture
        .app
        .post(&direct.url)
        .acting_as(&fixture.alice)
        .json(common::call("sync", "action", json!({}), json!({})))
        .await
        .assert_ok();
    assert_eq!(agents().await?, [None, agent]);
    Ok(())
}

#[laravel::test]
async fn a_worker_rechecks_result_access_before_resuming_the_sdk() -> laravel::Result<()> {
    static RAN: AtomicBool = AtomicBool::new(false);
    static READABLE: AtomicBool = AtomicBool::new(true);
    let sync = Action::new("sync")
        .retryable(true)
        .record_handler(|_: &User, _: Project| {
            RAN.store(true, Ordering::SeqCst);
            ready(Ok(()))
        })
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| {
            // The attempt can return its receipt, but no subsequent read is allowed.
            !RAN.load(Ordering::SeqCst) || READABLE.swap(false, Ordering::SeqCst)
        })
        .agent_tasks(true);
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        projects.actions([&sync]).agent(
            Agent::new(advisor.clone())
                .tasks(true)
                .task_actions(["sync"]),
        )
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            db::default_connection()?
                .transaction(ActionReceipts::migrate)
                .await?;
            Ok::<_, laravel::Error>(
                ai::fake()
                    .prevent_stray_prompts()
                    .script::<Advisor>([Reply::call(
                        "requestAction",
                        fixture.cases["task"]["sync"].clone(),
                    )])
                    .reply::<Advisor>("Sync succeeded"),
            )
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Sync", "actions":["sync"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    page.call(
        "confirm",
        json!({"id":task["id"], "revision":task["revision"]}),
    )
    .await
    .assert_not_found();
    assert!(RAN.load(Ordering::SeqCst));
    assert_eq!(advisor.steps.lock().unwrap().len(), 1);
    Ok(())
}

#[laravel::test]
async fn a_task_shows_exact_mapped_input_and_reconsiders_a_changed_record_without_a_write()
-> laravel::Result<()> {
    static OFFERED: AtomicBool = AtomicBool::new(true);
    let update = Action::new("updatePrice")
        .retryable(true)
        .schema([
            TextInput::new("code")
                .label("Price code")
                .required(true)
                .submit_using(|_, value: Value| async move {
                    Ok(json!(value.as_str().unwrap().parse::<u64>().unwrap()))
                }),
            TextInput::new("note"),
        ])
        .handler(
            |_: &User, _: Project, _: Value| -> std::future::Ready<laravel::Result<()>> {
                panic!("a stale confirmation must not run")
            },
        )
        .agent_tasks(true)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true);
    let fixture = setup_with(|projects| {
        projects
            .actions([&update])
            .agent(
                Agent::new(General)
                    .tasks(true)
                    .task_actions(|_: Context| async {
                        let offered = OFFERED.load(Ordering::SeqCst);
                        Ok(offered
                            .then(|| "updatePrice".to_owned())
                            .into_iter()
                            .collect())
                    }),
            )
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .script::<General>([Reply::call(
                    "requestAction",
                    json!({"action":"updatePrice","input":r#"{"code":"9007199254740993","note":"Rush"}"#}),
                )])
                .reply::<General>("Reconsidered")
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Update price", "actions":["updatePrice"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(
        task["task"]["confirmation"]["input"],
        json!([{"label":"Price code","value":"9007199254740993"}, {"label":"Note","value":"Rush"}]),
        "{task}"
    );
    assert_eq!(task["task"]["confirmation"]["available"], true);
    let step = json!({"id":task["id"],"revision":task["revision"]});
    OFFERED.store(false, Ordering::SeqCst);
    page.call("open", step.clone())
        .await
        .assert_ok()
        .assert_json_path("result.task.confirmation.available", false);
    OFFERED.store(true, Ordering::SeqCst);
    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(11))
                .update(values! {sponsor_id: 100})
                .await
        })
        .await?;
    let result = page.call("confirm", step).await;
    let completed = &result.assert_ok().json()["result"]["task"];
    assert_eq!(completed["result"], "Reconsidered", "{completed}");
    assert_eq!(completed["operations"], json!([]));
    Ok(())
}

#[laravel::test]
async fn a_task_does_not_invoke_a_handler_with_a_twice_transformed_input() -> laravel::Result<()> {
    #[derive(serde::Deserialize, serde::Serialize)]
    struct Price {
        #[serde(deserialize_with = "suffix")]
        code: String,
    }
    fn suffix<'a, D: serde::Deserializer<'a>>(value: D) -> Result<String, D::Error> {
        let code: String = serde::Deserialize::deserialize(value)?;
        Ok(format!("{code}-USD"))
    }
    let update = Action::new("updatePrice")
        .retryable(true)
        .schema([TextInput::new("code").required(true)])
        .handler(
            |_: &User, _: Project, _: Price| -> std::future::Ready<laravel::Result<()>> {
                panic!("must not invoke a handler with a different price")
            },
        )
        .agent_tasks(true)
        .authorize_result_using(|_: &User, _: ResultContext<'_, Project>| true);
    let fixture = setup_with(|projects| {
        projects.actions([&update]).agent(
            Agent::new(General)
                .tasks(true)
                .task_actions(["updatePrice"]),
        )
    })
    .await?;
    let _fake = fixture
        .app
        .scope(async || {
            db::default_connection()?
                .transaction(ActionReceipts::migrate)
                .await?;
            Ok::<_, laravel::Error>(ai::fake().prevent_stray_prompts().script::<General>([
                Reply::call(
                    "requestAction",
                    json!({"action":"updatePrice","input":r#"{"code":"20"}"#}),
                ),
            ]))
        })
        .await?;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let response = page
        .delegate(json!({"question":"Update price", "actions":["updatePrice"]}))
        .await;
    let task = &response.assert_ok().json()["result"];
    assert_eq!(
        task["task"]["confirmation"]["input"],
        json!([{"label":"Code","value":"20-USD"}])
    );
    page.call(
        "confirm",
        json!({"id":task["id"],"revision":task["revision"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.task.status", "failed");
    Ok(())
}

async fn discussion_fixture() -> laravel::Result<(Fixture, Value)> {
    let fixture = setup_with(|projects| {
        let planning = Discussion::<User>::for_page().authorize_using(|_, _| async { Ok(true) });
        let dispatch = planning.clone().name("dispatch").allow_agent_participation(
            |_: Context, participant: User| async move { Ok(participant.name == "Alice") },
        );
        let timeline = Timeline::new()
            .subject(
                Subject::of::<Project>().resolve_using(|context| async move {
                    context
                        .new_query::<Project>()?
                        .find_or_fail(context.request().route_as::<u64>("record")?)
                        .await
                }),
            )
            .sources([
                dispatch.clone(),
                Discussion::<User>::for_record::<Project>()
                    .authorize_using(|context, _| async move {
                        Ok(context.subject::<Project>()?.is_some())
                    })
                    .allow_agent_participation(true),
                planning.name("default"),
                dispatch
                    .clone()
                    .name("reset")
                    .allow_agent_participation(false),
                dispatch.name("closed").replyable(false),
            ]);
        projects.pages([
            ("index", Page::route("/")),
            (
                "view",
                Page::route("/{record}")
                    .agent_context(AgentContext::new().default_record([Project::name]))
                    .content([timeline.clone()]),
            ),
            (
                "tools",
                Page::route("/{record}/tools")
                    .agent(Agent::new(Advisor::default()).tools([read_tool("projectSummary")]))
                    .content([timeline]),
            ),
        ])
    })
    .await?;
    let cases: Value = serde_json::from_str(include_str!("../../../conformance/discussions.json"))?;
    Ok((fixture, cases["agent"].clone()))
}

#[laravel::test]
async fn a_discussion_shares_only_the_question_and_explicit_parent_and_posts_an_unread_reply()
-> laravel::Result<()> {
    let (fixture, case) = discussion_fixture().await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>(case["answer"].as_str().unwrap())
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let sources = page.sources().await;
    let props = &sources[0]["props"];
    assert!(props["agent"].is_string());
    assert!(sources[1]["props"]["agent"].is_string());
    for source in &sources.as_array().unwrap()[2..] {
        assert!(source["props"].get("agent").is_none());
    }
    let parent = page
        .timeline(
            "dispatch:post",
            json!({"scope":props["scope"], "body":case["message"]}),
        )
        .await
        .assert_ok()
        .json()["result"]
        .clone();
    let record = &sources[1]["props"];
    page.timeline("discussion:askAgent", json!({"scope":record["scope"], "agent":record["agent"], "body":case["question"], "replyTo":parent}))
        .await.assert_not_found();
    page.timeline("dispatch:askAgent", json!({"scope":props["scope"], "agent":props["agent"], "body":case["question"], "mentions":[{}]}))
        .await.assert_status(422);
    fake.assert_nothing_prompted();
    page.timeline("dispatch:askAgent", json!({
        "scope":props["scope"], "agent":props["agent"], "body":format!(" {} ", case["question"].as_str().unwrap()),
        "replyTo":parent, "choices":[page.choice("record")["key"]], "confirmed":true
    })).await.assert_ok().assert_json_path("result", json!(true));
    let text = json!({"replyTo":case["message"], "question":case["question"]}).to_string();
    fake.assert_prompted::<Advisor>(|prompt| prompt.text() == text);
    let step = fixture.advisor.step(&text);
    assert_eq!(step.messages, [ai::Message::user(text)]);
    assert_eq!(step.tools, [] as [ai::ToolDefinition; 0]);
    assert_eq!(page.sources().await[0]["entries"][0]["data"]["read"], false);
    let other = fixture.visit(&fixture.bob, "north/projects/11").await;
    let sources = other.sources().await;
    assert!(sources[0]["props"].get("agent").is_none());
    let entries = &sources[0]["entries"];
    assert_eq!(
        entries[0]["data"],
        json!({"agent":true,"author":null,"body":case["answer"],"replyTo":entries[1]["id"],"mentions":[],"read":false})
    );
    assert_eq!(entries[1]["data"]["author"], "Alice");
    assert_eq!(entries[1]["data"]["replyTo"], parent);
    other.timeline("dispatch:askAgent", json!({"scope":sources[0]["props"]["scope"], "agent":props["agent"], "body":case["question"]}))
        .await.assert_forbidden();
    fake.assert_prompted_times::<Advisor>(1);
    assert!(
        !fixture
            .app
            .scope(async || db::table("agent_conversations").exists().await)
            .await?
    );
    Ok(())
}

#[laravel::test]
async fn revoking_the_record_agent_while_answering_leaves_only_the_saved_question()
-> laravel::Result<()> {
    let (fixture, case) = discussion_fixture().await?;
    let revoked = Arc::clone(&fixture.revoked);
    let withheld = case["withheld"].as_str().unwrap().to_owned();
    let fake = fixture
        .app
        .scope(async move || {
            ai::fake()
                .prevent_stray_prompts()
                .reply_with::<Advisor, _>(move |_| {
                    revoked.store(true, Ordering::SeqCst);
                    withheld.clone()
                })
        })
        .await;
    let page = fixture.visit(&fixture.bob, "north/projects/11").await;
    let props = &page.sources().await[1]["props"];
    let arguments =
        json!({"scope":props["scope"], "agent":props["agent"], "body":case["question"]});
    page.timeline("discussion:askAgent", arguments.clone())
        .await
        .assert_ok()
        .assert_json_path("result", json!(false));
    fake.assert_prompted::<Advisor>(|prompt| prompt.text() == case["question"]);
    let source = &page.sources().await[1];
    assert!(source["props"].get("agent").is_none());
    assert_eq!(source["entries"].as_array().unwrap().len(), 1);
    assert_eq!(source["entries"][0]["data"]["body"], case["question"]);
    page.timeline("discussion:askAgent", arguments)
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn discussions_reject_stale_agents_and_never_run_tools_or_publish_failed_turns()
-> laravel::Result<()> {
    let (fixture, case) = discussion_fixture().await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("projectSummary", json!({})),
                Reply::text(case["withheld"].as_str().unwrap()),
            ])
        })
        .await;
    let original = fixture.visit(&fixture.alice, "north/projects/11").await;
    let page = fixture
        .visit(&fixture.alice, "north/projects/11/tools")
        .await;
    let props = &page.sources().await[1]["props"];
    page.timeline("discussion:askAgent", json!({"scope":props["scope"], "agent":original.sources().await[1]["props"]["agent"], "body":case["question"]}))
        .await.assert_forbidden();
    fake.assert_nothing_prompted();
    let arguments = json!({"scope":props["scope"], "agent":props["agent"], "body":case["question"], "choices":[page.choice("tool")["key"]], "confirmed":true});
    // The fake rejects the second prompt before recording it because it has no script left.
    for _ in 0..2 {
        page.timeline("discussion:askAgent", arguments.clone())
            .await
            .assert_ok()
            .assert_json_path("result", json!(false));
    }
    let entries = &page.sources().await[1]["entries"];
    assert_eq!(entries.as_array().unwrap().len(), 2);
    for entry in entries.as_array().unwrap() {
        assert_eq!(entry["data"]["body"], case["question"]);
    }
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn discussion_turns_block_provider_overrides_and_steps_that_add_history_or_tools()
-> laravel::Result<()> {
    for assistant in [
        DiscussionAssistant::ProviderOptions,
        DiscussionAssistant::History,
        DiscussionAssistant::Tool,
    ] {
        let fixture = setup_guarded_discussion(assistant).await?;
        let fake = fixture
            .app
            .scope(async || {
                ai::fake()
                    .prevent_stray_prompts()
                    .reply::<DiscussionAssistant>("Withheld")
            })
            .await;
        let page = fixture.visit(&fixture.alice, "north/projects/11").await;
        let props = &page.sources().await[0]["props"];
        page.timeline(
            "discussion:askAgent",
            json!({"scope":props["scope"], "agent":props["agent"], "body":"Hello"}),
        )
        .await
        .assert_ok()
        .assert_json_path("result", json!(false));
        fake.assert_nothing_prompted();
        assert_eq!(
            page.sources().await[0]["entries"].as_array().unwrap().len(),
            1
        );
    }
    Ok(())
}

#[laravel::test]
async fn discussions_do_not_offer_agents_whose_middleware_can_return_a_cached_answer()
-> laravel::Result<()> {
    let fixture = setup_guarded_discussion(DiscussionAssistant::Cached).await?;
    let fake = fixture
        .app
        .scope(async || ai::fake().prevent_stray_prompts())
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let props = &page.sources().await[0]["props"];
    assert!(props.get("agent").is_none());
    page.timeline(
        "discussion:askAgent",
        json!({"scope":props["scope"], "agent":"stale", "body":"Hello"}),
    )
    .await
    .assert_forbidden();
    fake.assert_nothing_prompted();
    assert_eq!(page.sources().await[0]["entries"], json!([]));
    Ok(())
}

#[laravel::test]
async fn discussions_do_not_offer_agents_on_pages_authorized_by_a_request_extension()
-> laravel::Result<()> {
    let fixture = setup_with(|_| {
        let discussion = Discussion::<User>::for_page()
            .authorize_using(|_, _| async { Ok(true) })
            .allow_agent_participation(true);
        Resource::<_, Organization>::new(Project::query).pages_from_extension([(
            "index",
            Page::route("/").content([Timeline::new().sources([discussion])]),
        )])
    })
    .await?;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let props = &page.sources().await[0]["props"];
    assert!(props.get("agent").is_none());
    page.timeline(
        "discussion:post",
        json!({"scope":props["scope"], "body":"Hello"}),
    )
    .await
    .assert_ok();
    Ok(())
}

#[laravel::test]
async fn discussions_reload_the_caller_and_tenant_before_publishing_an_answer()
-> laravel::Result<()> {
    for assistant in [
        DiscussionAssistant::RevokeUser,
        DiscussionAssistant::RemoveTenant,
    ] {
        let fixture = setup_guarded_discussion(assistant).await?;
        let fake = fixture
            .app
            .scope(async || {
                ai::fake()
                    .prevent_stray_prompts()
                    .reply::<DiscussionAssistant>("Withheld")
            })
            .await;
        let page = fixture.visit(&fixture.alice, "north/projects/11").await;
        let props = &page.sources().await[0]["props"];
        page.timeline(
            "discussion:askAgent",
            json!({"scope":props["scope"], "agent":props["agent"], "body":"Hello"}),
        )
        .await
        .assert_ok()
        .assert_json_path("result", json!(false));
        fake.assert_prompted_times::<DiscussionAssistant>(1);
        fixture
            .app
            .scope(async || {
                if matches!(assistant, DiscussionAssistant::RevokeUser) {
                    assert_eq!(
                        User::query().find_or_fail(fixture.alice.id).await?.name,
                        "Former admin"
                    );
                } else {
                    assert!(Organization::query().find(1).await?.is_none());
                }
                assert_eq!(
                    db::table("filament_discussion_messages")
                        .pluck::<String>("body")
                        .await?,
                    ["Hello"]
                );
                Ok::<_, laravel::Error>(())
            })
            .await?;
    }
    Ok(())
}

async fn setup_guarded_discussion(assistant: DiscussionAssistant) -> laravel::Result<Fixture> {
    setup_with(|projects| {
        let discussion = Discussion::<User>::for_page()
            .authorize_using(|_, _| async { Ok(true) })
            .allow_agent_participation(true);
        projects
            .authorize_record_using(|user: &User, _: &Project| user.name == "Alice")
            .agent(Agent::new(assistant))
            .pages([(
                "view",
                Page::route("/{record}").content([Timeline::new().sources([discussion])]),
            )])
    })
    .await
}

#[laravel::test]
async fn falling_back_to_the_same_agent_at_a_broader_level_changes_the_source()
-> laravel::Result<()> {
    let mut keys = Vec::new();
    for level in ["page", "resource", "panel"] {
        let fixture = setup_with(|resource| {
            let mut index = Page::route("/");
            let resource = if level == "panel" {
                resource.inherit_agent()
            } else {
                resource.agent(Agent::new(General))
            };
            if level == "page" {
                index = index.agent(Agent::new(General));
            }
            resource.pages([("index", index)])
        })
        .await?;
        let fake = fixture
            .app
            .scope(async || ai::fake().prevent_stray_prompts())
            .await;
        let page = fixture.visit(&fixture.alice, "north/projects").await;
        let key = &page.agent["source"]["key"];
        assert!(key.is_string());
        for previous in &keys {
            assert_ne!(key, previous);
            page.call("send", json!({"source":previous, "question":"Continue"}))
                .await
                .assert_status(409);
        }
        keys.push(key.clone());
        fake.assert_not_prompted::<General>();
    }
    Ok(())
}

#[laravel::test]
async fn a_conversation_cannot_follow_the_author_to_another_tenant() -> laravel::Result<()> {
    let fixture = setup().await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<General>("Only this tenant.")
        })
        .await;
    let north = fixture.visit(&fixture.alice, "north/home").await;
    let south = fixture.visit(&fixture.alice, "south/home").await;
    assert_ne!(north.agent["scope"], south.agent["scope"]);
    let response = north.start(json!({"question":"Who can see this?"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    south
        .call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", json!([]));
    south
        .call("open", json!({"id":id}))
        .await
        .assert_not_found();
    south
        .call("send", json!({"id":id,"revision":1,"question":"Continue"}))
        .await
        .assert_not_found();
    fake.assert_prompted_times::<General>(1);
    Ok(())
}

#[laravel::test]
async fn defaults_and_optional_context_replace_independently_and_only_offer_selected_items()
-> laravel::Result<()> {
    let fixture = setup_with(|projects| {
        projects
            .attributes([
                Attribute::new(Project::name),
                Attribute::new(Project::id),
                Attribute::new(Project::organization_id),
            ])
            .pages([(
                "view",
                Page::route("/{record}")
                    .agent_context(
                        AgentContext::new()
                            .default_page([("region", "Europe")])
                            .page([("time_zone", "London")])
                            .default_page(|context: Context| async move {
                                assert_eq!(context.subject::<Project>()?.unwrap().id, 11);
                                Ok([("currency".to_owned(), json!("GBP"))].into())
                            })
                            .page([("currency", "USD"), ("language", "English")])
                            .default_record([Project::id])
                            .record([Project::organization_id])
                            .record(("name", Project::id))
                            .default_record(|_: Context| async { Ok([Project::name]) })
                            .default_table("table")
                            .without_table(),
                    )
                    .content([Table::new()
                        .columns([TextColumn::new("name")])
                        .records(|_, _| async { Ok(Vec::new()) })]),
            )])
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("readContext", json!({"item":"1:original:page:currency"})),
                Reply::text("GBP"),
            ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let source = &page.agent["source"];
    let choices = source["choices"].as_array().unwrap();
    assert_eq!(
        choices
            .iter()
            .map(|choice| &choice["field"])
            .collect::<Vec<_>>(),
        ["currency", "language", "name", "id"]
    );
    let currency = &choices[0]["key"];
    assert_eq!(source["defaults"], json!([currency, choices[2]["key"]]));
    assert!(!source.to_string().contains("GBP"));
    page.start(json!({"question":"Which currency?", "choices":[currency]}))
        .await
        .assert_ok()
        .assert_json_count_at("result.attached", 1);
    fake.assert_prompted::<Advisor>(|prompt| prompt.text() == "Which currency?");
    let step = fixture.advisor.step("Which currency?");
    assert_eq!(step.tools.len(), 1);
    assert_eq!(step.tools[0].name(), "readContext");
    assert_eq!(
        json!(step.tools[0])["parameters"],
        json!({
            "type":"object", "properties":{"item":{"type":"string", "enum":["1:original:page:currency"]}},
            "required":["item"], "additionalProperties":false,
        })
    );
    assert!(!json!(step.tools).to_string().contains("GBP"));
    fixture.advisor.assert_reads(
        "Which currency?",
        &json!({"1:original:page:currency":"GBP"}),
    );
    Ok(())
}

#[laravel::test]
async fn resuming_keeps_the_origin_and_rechecks_even_detached_sources() -> laravel::Result<()> {
    let fixture = setup().await?;
    let cases = &fixture.cases;
    let fake = fixture
        .app
        .scope(async || {
            let mut fake = ai::fake().prevent_stray_prompts();
            for name in ["first", "resume", "compare", "detach"] {
                let reads = cases[name]["reads"]
                    .as_object()
                    .unwrap()
                    .keys()
                    .map(|item| Reply::call("readContext", json!({"item":item})));
                let answer = Reply::text(cases[name]["answer"].as_str().unwrap());
                fake = fake.script::<Advisor>(reads.chain([answer]));
            }
            fake
        })
        .await;
    let first = fixture.visit(&fixture.alice, "north/projects/11").await;
    let choices = first.agent["source"]["choices"].as_array().unwrap();
    assert_eq!(choices.len(), 1);
    assert_eq!(choices[0]["field"], "name");
    let name = &choices[0]["key"];
    assert_eq!(first.agent["source"]["defaults"], json!([name]));
    let response = first
        .start(json!({"question":cases["first"]["question"], "choices":[name]}))
        .await;
    let thread = &response.assert_ok().json()["result"];
    assert_eq!(thread["messages"][0]["answer"], cases["first"]["answer"]);
    assert_eq!(
        thread["messages"][0]["coverage"],
        json!([{"title":"View #11", "kind":"record", "label":"Name"}])
    );
    let id = &thread["id"];
    let next = fixture.visit(&fixture.alice, "north/projects/13").await;
    next.call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.title", "View #11");
    let home = fixture.visit(&fixture.alice, "north/home").await;
    home.call(
        "send",
        json!({"id":id,"revision":1,"question":cases["resume"]["question"],"choices":[name]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.messages.1.coverage", json!([]))
    .assert_json_path("result.messages.1.answer", &cases["resume"]["answer"]);
    home.call(
        "send",
        json!({"id":id,"revision":cases["replay"]["revision"],"question":"Replay"}),
    )
    .await
    .assert_status(serde_json::from_value::<u16>(
        cases["replay"]["status"].clone(),
    )?);
    next.start(json!({
        "id": id, "revision": 2, "question": cases["compare"]["question"],
        "choices": [name, next.agent["source"]["choices"][0]["key"]],
    }))
    .await
    .assert_ok()
    .assert_json_path("result.messages.2.coverage.1.title", "View #13")
    .assert_json_count_at("result.attached", 2);
    home.call(
        "send",
        json!({"id":id,"revision":3,"question":cases["detach"]["question"]}),
    )
    .await
    .assert_ok()
    .assert_json_path("result.attached", json!([]));
    for name in ["first", "resume", "compare", "detach"] {
        let question = cases[name]["question"].as_str().unwrap();
        fake.assert_prompted::<Advisor>(|prompt| prompt.text() == question);
        fixture
            .advisor
            .assert_reads(question, &cases[name]["reads"]);
    }
    fixture
        .advisor
        .assert_no_tools(cases["detach"]["question"].as_str().unwrap());
    assert_resumed_history(&fixture, &home, id).await?;
    fake.assert_prompted_times::<Advisor>(4);
    fake.assert_not_prompted::<General>();
    Ok(())
}

async fn assert_resumed_history(
    fixture: &Fixture,
    home: &Visit<'_>,
    id: &Value,
) -> laravel::Result<()> {
    let cases = &fixture.cases;
    let list = home.call("list", json!({})).await.assert_ok().json()["result"].clone();
    assert_eq!(list["hasMore"], false);
    let [item] = list["items"].as_array().unwrap().as_slice() else {
        panic!("expected one conversation: {list}");
    };
    assert_eq!(item["id"], *id);
    assert_eq!(item["title"], "View #11");
    assert_eq!(item["preview"], cases["first"]["question"]);
    assert_eq!(item["shared"], false);
    let updated = item["updatedAt"].as_str().unwrap();
    assert!(updated.ends_with('Z') && updated.parse::<jiff::Timestamp>().is_ok());
    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(13))
                .update(values! {name: "Restricted"})
                .await
        })
        .await?;
    let revoked = &cases["revoked"];
    home.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", &revoked["items"]);
    home.call("open", json!({"id":id}))
        .await
        .assert_status(serde_json::from_value::<u16>(revoked["status"].clone())?);
    home.call(
        "send",
        json!({"id":id,"revision":4,"question":revoked["question"]}),
    )
    .await
    .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn reads_recheck_the_additional_record_and_return_its_current_value() -> laravel::Result<()> {
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        let changes = Mutex::new(["Renamed", "Restricted"].into_iter());
        let status = Tool::dynamic(
            "status",
            "Read project status.",
            json!({"type":"object"}),
            move |_, _| {
                // Simulate a concurrent edit after the question but before `readContext`.
                let name = changes.lock().unwrap().next().unwrap();
                async move {
                    db::table("projects")
                        .filter(col("id").eq(13))
                        .update(values! {name: name})
                        .await?;
                    Ok(ToolOutput::text("Active"))
                }
            },
        );
        projects.agent(Agent::new(advisor.clone()).tools([status]))
    })
    .await?;
    let item = "3:additional:record:name";
    let fake = fixture
        .app
        .scope(async || {
            let read = || {
                [
                    Reply::call("status", json!({})),
                    Reply::call("readContext", json!({"item":item})),
                    Reply::text("Answer"),
                ]
            };
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("Hello")
                .script::<Advisor>(read())
                .script::<Advisor>(read())
        })
        .await;
    let first = fixture.visit(&fixture.alice, "north/projects/11").await;
    let other = fixture.visit(&fixture.alice, "north/projects/13").await;
    let response = first.start(json!({"question":"Hello"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    let choices = json!([
        first.choice("tool")["key"],
        first.choice("record")["key"],
        other.choice("record")["key"]
    ]);
    other
        .start(json!({"id":id,"revision":1,"question":"Latest name?","choices":choices}))
        .await
        .assert_ok()
        .assert_json_path(
            "result.messages.1.coverage",
            json!([
                {"title":"View #11", "kind":"tool", "label":"Status", "ran":true},
                {"title":"View #13", "kind":"record", "label":"Name"},
            ]),
        );
    advisor.assert_reads("Latest name?", &json!({(item):"Renamed"}));
    first
        .start(json!({"id":id,"revision":2,"question":"Read again","choices":choices}))
        .await
        .assert_not_found();
    assert_eq!(
        advisor.step("Read again").number,
        1,
        "no step after a denied read"
    );
    fake.assert_prompted_times::<Advisor>(3);
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks each read and its history entry"
)]
async fn reads_and_history_distinguish_denied_pages_from_policy_failures() -> laravel::Result<()> {
    let advisor = Advisor::default();
    let access = Arc::new(AtomicU16::new(200));
    let require_workspace = Arc::new(AtomicBool::new(false));
    let fixture =
        setup_with(|_| {
            let policy = Arc::clone(&access);
            let restricted = Arc::clone(&require_workspace);
            let changed = Arc::clone(&access);
            let status = Tool::dynamic(
                "status",
                "Read project status.",
                json!({"type":"object"}),
                move |_, _| {
                    changed.store(422, Ordering::SeqCst);
                    ready(Ok(ToolOutput::text("Active")))
                },
            );
            Resource::<_, User>::new(NamedProject::query)
                .slug("projects")
                .attributes([Attribute::new(NamedProject::name)])
                .form([TextInput::new(NamedProject::name)])
                .actions([&EditAction::new().authorize(move |context: Context| {
                    ready(Ok(!restricted.load(Ordering::SeqCst)
                        || context.request().header("x-workspace") == Some("yes")))
                })])
                .agent(Agent::new(advisor.clone()).tools([status]).authorize_using(
                    |context, _: User| async move {
                        Ok(context.request().header("x-workspace").is_none())
                    },
                ))
                .pages([(
                    "edit",
                    EditRecord::route("/{record}/edit")
                        .authorize_access(move |_: Context| {
                            ready(match policy.load(Ordering::SeqCst) {
                                451 => Ok(Access::deny_with_status(451)),
                                422 => Err(laravel::abort(422)),
                                _ => Ok(Access::allow()),
                            })
                        })
                        .agent_context(
                            AgentContext::new()
                                .record([NamedProject::name])
                                .draft("edit", ["name"]),
                        ),
                )])
        })
        .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("Hello")
                .script::<Advisor>([
                    Reply::call("status", json!({})),
                    Reply::call("readContext", json!({"item":"1:original:record:name"})),
                    Reply::text("Withheld"),
                ])
        })
        .await;
    let page = fixture
        .visit(&fixture.alice, "north/projects/Atlas/edit")
        .await;
    let response = page.start(json!({"question":"Hello"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    let home = fixture.visit(&fixture.alice, "north/home").await;
    require_workspace.store(true, Ordering::SeqCst);
    home.call("open", json!({"id":id})).await.assert_not_found();
    fixture.app.post(&home.url)
        .acting_as(&fixture.alice)
        .header("x-workspace", "yes")
        .json(json!({"component":"filament:agent", "method":"open", "arguments":{"scope":home.agent["scope"], "id":id}}))
        .await.assert_ok();
    require_workspace.store(false, Ordering::SeqCst);
    access.store(451, Ordering::SeqCst);
    home.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", json!([]));
    home.call("open", json!({"id":id})).await.assert_not_found();
    access.store(200, Ordering::SeqCst);
    home.call("open", json!({"id":id})).await.assert_ok();
    page.start(json!({"question":"Check access", "choices":[page.choice("record")["key"], page.choice("tool")["key"]]}))
        .await
        .assert_status(422);
    assert_eq!(advisor.step("Check access").number, 1);
    home.call("list", json!({})).await.assert_status(422);
    home.call("open", json!({"id":id})).await.assert_status(422);
    access.store(200, Ordering::SeqCst);
    fixture
        .app
        .scope(async || {
            let mut original = Project::find_or_fail(11).await?;
            let mut other = Project::find_or_fail(13).await?;
            original.update().name("Renamed").await?;
            other.update().name("Atlas").await
        })
        .await?;
    home.call("open", json!({"id":id})).await.assert_not_found();
    fake.assert_prompted_times::<Advisor>(2);
    Ok(())
}

#[laravel::test]
async fn invalid_read_arguments_never_return_values_or_count_as_reads() -> laravel::Result<()> {
    let fixture = setup().await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("readContext", json!({"item":"1:original:record:budget"})),
                Reply::call(
                    "readContext",
                    json!({"item":"1:original:record:name", "record":13}),
                ),
                Reply::text("Unavailable"),
            ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    page.start(json!({"question":"Private?", "choices":[page.choice("record")["key"]]}))
        .await
        .assert_ok()
        .assert_json_path("result.messages.0.coverage", json!([]));
    let step = fixture.advisor.step("Private?");
    let outputs: Vec<_> = step
        .response_messages
        .iter()
        .flat_map(ai::Message::tool_results_iter)
        .map(|result| result.output.as_text())
        .collect();
    assert_eq!(outputs, ["Item unavailable.", "Item unavailable."]);
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn history_pages_after_excluding_conversations_that_lost_access() -> laravel::Result<()> {
    let fixture = setup().await?;
    let fake = fixture
        .app
        .scope(async || {
            (0..27).fold(ai::fake().prevent_stray_prompts(), |fake, _| {
                fake.reply::<Advisor>("Hello")
            })
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let other = fixture.visit(&fixture.alice, "north/projects/13").await;
    for number in 1..=26 {
        page.start(json!({"question":format!("Question {number}")}))
            .await
            .assert_ok();
    }
    other
        .start(json!({"question":"Hidden question"}))
        .await
        .assert_ok();
    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(13))
                .update(values! {name: "Restricted"})
                .await
        })
        .await?;
    let first = page.call("list", json!({})).await;
    assert!(!first.text().contains("Hidden question"));
    first
        .assert_ok()
        .assert_json_count_at("result.items", 25)
        .assert_json_path("result.items.0.preview", "Question 26")
        .assert_json_path("result.hasMore", true);
    page.call("list", json!({"page":2}))
        .await
        .assert_ok()
        .assert_json_count_at("result.items", 1)
        .assert_json_path("result.items.0.preview", "Question 1")
        .assert_json_path("result.hasMore", false);
    for invalid in [
        json!(0),
        json!(1_000_001),
        json!("2"),
        json!(1.5),
        Value::Null,
    ] {
        page.call("list", json!({"page":invalid}))
            .await
            .assert_status(422);
    }
    fake.assert_prompted_times::<Advisor>(27);
    Ok(())
}

#[laravel::test]
async fn only_chosen_tools_can_read_the_original_project_and_revocation_hides_history()
-> laravel::Result<()> {
    let reads = Arc::new(Mutex::new(Vec::new()));
    let revoked = Arc::new(AtomicBool::new(false));
    let fixture = setup_with(|projects| {
        let reads = Arc::clone(&reads);
        let revoked = Arc::clone(&revoked);
        projects.agent(
            Agent::new(Advisor::default()).tools(move |context: Context| {
                let reads = Arc::clone(&reads);
                let revoked = revoked.load(Ordering::SeqCst);
                async move {
                    let Some(project) = context.subject::<Project>()? else {
                        return Ok(Tools::new());
                    };
                    if revoked && project.id == 11 {
                        return Ok(Tools::new().with(read_tool("projectNotes")));
                    }
                    Ok(Tools::new()
                        .with(project_summary(project.name.clone(), reads))
                        .with(read_tool("projectNotes")))
                }
            }),
        )
    })
    .await?;
    let read = &fixture.cases["read"];
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("No tools selected")
                .script::<Advisor>([
                    Reply::call(read["tool"].as_str().unwrap(), json!({})),
                    Reply::text(read["answer"].as_str().unwrap()),
                ])
                .reply::<Advisor>("Detached")
        })
        .await;
    let first = fixture.visit(&fixture.alice, "north/projects/11").await;
    let second = fixture.visit(&fixture.alice, "north/projects/13").await;
    let index = fixture.visit(&fixture.alice, "north/projects").await;
    let choice = first.choice("tool");
    let notes = &first.agent["source"]["choices"][1];
    assert_eq!(choice["field"], read["tool"]);
    assert_eq!(
        first.agent["source"]["defaults"],
        json!([first.choice("record")["key"]])
    );
    let response = first.start(json!({"question":"Hello"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    for (page, kind) in [(&second, "tool"), (&index, "table")] {
        let foreign = page.choice(kind);
        page.start(
            json!({"id":id,"revision":1,"question":read["question"],"choices":[foreign["key"]]}),
        )
        .await
        .assert_status(422);
    }
    assert!(reads.lock().unwrap().is_empty());
    second
        .start(json!({"id":id,"revision":1,"question":read["question"],"choices":[choice["key"],notes["key"]]}))
        .await
        .assert_ok()
        .assert_json_path("result.messages.1.answer", &read["answer"])
        .assert_json_path("result.messages.1.coverage", json!([
            {"title":"View #11", "kind":"tool", "label":"Project Summary", "ran":true},
            {"title":"View #11", "kind":"tool", "label":"Project Notes", "ran":false},
        ]))
        .assert_json_path("result.attached.0.field", &read["tool"]);
    second.call("open", json!({"id":id})).await.assert_ok();
    fake.assert_prompted_times::<Advisor>(2);
    fake.assert_tool_called::<Advisor>(read["tool"].as_str().unwrap());
    second
        .call("send", json!({"id":id,"revision":2,"question":"Detach"}))
        .await
        .assert_ok()
        .assert_json_path("result.attached", json!([]));
    revoked.store(true, Ordering::SeqCst);
    second
        .call("open", json!({"id":id}))
        .await
        .assert_not_found();
    second
        .call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", json!([]));
    second
        .call("send", json!({"id":id,"revision":3,"question":"Continue"}))
        .await
        .assert_not_found();
    fake.assert_prompted_times::<Advisor>(3);
    assert_eq!(*reads.lock().unwrap(), [read["result"].as_str().unwrap()]);
    Ok(())
}

fn project_summary(name: String, reads: Arc<Mutex<Vec<String>>>) -> Tool<Advisor> {
    Tool::dynamic(
        "projectSummary",
        "Read the current project name.",
        json!({"type":"object","properties":{},"additionalProperties":false}),
        move |_, _| {
            reads.lock().unwrap().push(name.clone());
            ready(Ok(ToolOutput::text(name.clone())))
        },
    )
}

fn read_tool(name: &str) -> Tool<Advisor> {
    Tool::dynamic(
        name,
        "Read a summary.",
        json!({"type":"object"}),
        |_, _| async { panic!("an unauthorized tool must not run") },
    )
}

#[laravel::test]
async fn a_tool_must_still_be_allowed_on_the_original_project_when_the_sdk_invokes_it()
-> laravel::Result<()> {
    let revoked = Arc::new(AtomicBool::new(false));
    let fixture = setup_with(|projects| {
        let revoked = Arc::clone(&revoked);
        projects.agent(
            Agent::new(Advisor::default()).tools(move |context: Context| {
                let revoked = Arc::clone(&revoked);
                async move {
                    let project = context.subject::<Project>()?.unwrap();
                    if project.id == 11 && revoked.load(Ordering::SeqCst) {
                        return Ok(Tools::new());
                    }
                    Ok(
                        Tools::new().with(read_tool("projectSummary").require_approval_when(
                            move |_, _| {
                                // The SDK checks approvals after tool selection, just before invocation.
                                revoked.store(true, Ordering::SeqCst);
                                None
                            },
                        )),
                    )
                }
            }),
        )
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("First answer")
                .script::<Advisor>([
                    Reply::call("projectSummary", json!({})),
                    Reply::text("Withheld"),
                ])
        })
        .await;
    let first = fixture.visit(&fixture.alice, "north/projects/11").await;
    let second = fixture.visit(&fixture.alice, "north/projects/13").await;
    let key = &first.choice("tool")["key"];
    let response = first.start(json!({"question":"Hello"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    second
        .start(json!({"id":id,"revision":1,"question":"Summarize", "choices":[key]}))
        .await
        .assert_not_found();
    assert!(revoked.load(Ordering::SeqCst));
    second
        .call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.revision", 0)
        .assert_json_count_at("result.messages", 1);
    fake.assert_prompted_times::<Advisor>(2);
    Ok(())
}

#[laravel::test]
async fn selecting_a_tool_does_not_bypass_sdk_approval() -> laravel::Result<()> {
    let fixture = setup_with(|projects| {
        projects.agent(
            Agent::new(Advisor::default())
                .tools([read_tool("projectSummary").require_approval("Confirm access")]),
        )
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([Reply::call("projectSummary", json!({}))])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let key = &page.choice("tool")["key"];
    page.start(json!({"question":"Summarize", "choices":[key]}))
        .await
        .assert_status(409);
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn shared_answers_reject_application_tools_before_prompting() -> laravel::Result<()> {
    let fixture = setup_with(|projects| {
        projects.agent(
            Agent::new(Advisor::default())
                .tools([read_tool("projectSummary")])
                .authorize_using(|_, _: User| async { Ok(true) })
                .audience_using(|context| async move { context.new_query::<User>()?.get().await }),
        )
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("Shared answer")
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let source = &page.agent["source"];
    assert_eq!(source["choices"][0]["kind"], "tool");
    let audience = &source["audience"]["key"];
    page.start(
        json!({"question":"Share", "audience":audience, "choices":[source["choices"][0]["key"]]}),
    )
    .await
    .assert_status(422);
    fake.assert_not_prompted::<Advisor>();
    page.start(json!({"question":"Share", "audience":audience}))
        .await
        .assert_ok();
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn invalid_application_tool_names_are_rejected() -> laravel::Result<()> {
    for name in [
        "   ",
        "readContext",
        "suggestChange",
        "editDraft",
        "showView",
        "askUser",
        "requestAction",
        "projectSummary",
    ] {
        let fixture = setup_with(|projects| {
            projects.agent(
                Agent::new(Advisor::default())
                    .tools([read_tool("projectSummary"), read_tool(name)]),
            )
        })
        .await?;
        fixture
            .app
            .get("/admin/north/projects/11")
            .acting_as(&fixture.alice)
            .await
            .assert_server_error();
    }
    Ok(())
}

#[laravel::test]
async fn views_and_their_inputs_require_non_numeric_names_and_views_must_be_unique()
-> laravel::Result<()> {
    for name in ["   ", "0", "1.2", " 3e4 "] {
        assert!(catch_unwind(|| View::new(name)).is_err());
        assert!(catch_unwind(|| View::result("summary").input(name)).is_err());
    }
    let fixture = setup_with(|projects| {
        projects.agent(
            Agent::new(Advisor::default()).views([View::new("projects"), View::result("projects")]),
        )
    })
    .await?;
    fixture
        .app
        .get("/admin/north/projects/11")
        .acting_as(&fixture.alice)
        .await
        .assert_server_error();
    Ok(())
}

#[laravel::test]
async fn only_the_last_valid_request_for_each_view_is_saved_and_live_reads_recheck_the_origin()
-> laravel::Result<()> {
    let advisor = Advisor::default();
    let restricted = Arc::new(AtomicBool::new(false));
    let fixture = setup_with(|projects| {
        let restricted = Arc::clone(&restricted);
        projects.agent(
            Agent::new(advisor.clone())
                .views([View::new("private")])
                .views(move |context: Context| {
                    let restricted = restricted.load(Ordering::SeqCst);
                    async move {
                        if context.subject::<Project>()?.unwrap().name != "Atlas" {
                            return Ok(Vec::new());
                        }
                        if restricted {
                            return Ok(vec![
                                View::new("projects").input_with_options("direction", ["asc"]),
                                View::new("summary").input("text"),
                            ]);
                        }
                        Ok(vec![
                            View::new("projects").input_with_options("direction", ["asc", "desc"]),
                            View::result("summary").input("text"),
                        ])
                    }
                }),
        )
    })
    .await?;
    let case = &fixture.cases["views"];
    let tool = case["tool"].as_str().unwrap();
    let fake = fixture
        .app
        .scope(async || {
            let calls = [
                json!({"view":"projects", "inputs":{"direction":"asc"}}),
                json!({"view":"summary", "inputs":{"text":"é".repeat(4000)}}),
                case["live"].clone(),
                case["result"].clone(),
            ]
            .into_iter()
            .chain(case["invalid"].as_array().unwrap().iter().cloned())
            .chain([
                json!({"view":"summary", "inputs":{"text":"é".repeat(4001)}}),
                json!({"view":"summary", "inputs":{"text":42}}),
                json!({"view":"summary", "inputs":{}}),
                json!({"view":"summary", "inputs":{"text":"Extra"}, "extra":true}),
                json!({"view":"summary", "inputs":{"direction":"asc"}}),
            ])
            .map(|arguments| (tool.to_owned(), arguments))
            .collect();
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::calls(calls),
                Reply::text(case["answer"].as_str().unwrap()),
            ])
        })
        .await;
    let first = fixture.visit(&fixture.alice, "north/projects/11").await;
    let home = fixture.visit(&fixture.alice, "north/home").await;
    let response = first.start(json!({"question":case["question"]})).await;
    let thread = &response.assert_ok().json()["result"];
    assert_eq!(thread["messages"][0]["views"], case["expected"]);
    assert_eq!(thread["messages"][0]["coverage"], json!([]));
    advisor.assert_view_tool(case);

    let id = &thread["id"];
    let reference = json!({"id":id,"message":0,"view":0});
    home.call("view", reference.clone())
        .await
        .assert_ok()
        .assert_exact_json(json!({"result":{"available":true}}));
    home.call("view", json!({"id":id,"message":0,"view":1}))
        .await
        .assert_not_found();
    restricted.store(true, Ordering::SeqCst);
    home.call("view", reference).await.assert_not_found();
    home.call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.messages.0.views", json!([null, null]))
        .assert_json_path("result.messages.0.answer", &case["answer"]);
    restricted.store(false, Ordering::SeqCst);
    home.call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result", thread);
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn views_are_only_offered_in_private_by_the_original_page() -> laravel::Result<()> {
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        projects.agent(
            Agent::new(advisor.clone())
                .views([View::new("projects")])
                .authorize_using(|_, _: User| async { Ok(true) })
                .audience_using(|context| async move { context.new_query::<User>()?.get().await }),
        )
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("Shared answer")
                .reply::<Advisor>("Private answer")
                .script::<Advisor>([
                    Reply::call("showView", json!({"view":"projects", "inputs":{}})),
                    Reply::text("Projects"),
                ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    page.start(json!({"question":"Share", "audience":page.agent["source"]["audience"]["key"]}))
        .await
        .assert_ok();
    assert!(
        advisor
            .step("Share")
            .tools
            .iter()
            .all(|tool| tool.name() != "showView")
    );
    let response = page.start(json!({"question":"Hello"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    let home = fixture.visit(&fixture.alice, "north/home").await;
    home.start(json!({"id":id,"revision":1,"question":"Show projects"}))
        .await
        .assert_ok()
        .assert_json_path(
            "result.messages.1.views",
            json!([{"name":"projects","inputs":{},"result":false}]),
        );
    let reference = json!({"id":id,"message":1,"view":0});
    home.call("view", reference.clone()).await.assert_ok();
    for arguments in [
        json!({"id":id,"message":0,"view":0}),
        json!({"id":id,"message":2,"view":0}),
        json!({"id":id,"message":1,"view":1}),
    ] {
        home.call("view", arguments).await.assert_not_found();
    }
    for arguments in [
        json!({"id":"invalid","message":1,"view":0}),
        json!({"id":id,"message":-1,"view":0}),
        json!({"id":id,"message":1,"view":"0"}),
        json!({"id":id,"view":0}),
    ] {
        home.call("view", arguments).await.assert_status(422);
    }
    for (user, path) in [(&fixture.bob, "north/home"), (&fixture.alice, "south/home")] {
        fixture
            .visit(user, path)
            .await
            .call("view", reference.clone())
            .await
            .assert_not_found();
    }
    let mut stale = fixture.visit(&fixture.alice, "north/home").await;
    stale.agent["scope"] = json!("stale");
    stale
        .call("view", reference.clone())
        .await
        .assert_not_found();

    fixture
        .app
        .scope(async || {
            db::table("projects")
                .filter(col("id").eq(11))
                .update(values! {name:"Restricted"})
                .await
        })
        .await?;
    home.call("view", reference).await.assert_not_found();
    fake.assert_prompted_times::<Advisor>(3);
    fake.assert_not_prompted::<General>();
    Ok(())
}

#[laravel::query]
struct Selection {
    id: u64,
}

#[laravel::test]
async fn drafts_follow_the_original_query_and_refuse_a_changed_form_subject() -> laravel::Result<()>
{
    let remapped = Arc::new(AtomicBool::new(false));
    let fixture = setup_with(|projects| {
        let remapped = Arc::clone(&remapped);
        let subject = Subject::of::<Project>().resolve_using(move |context| {
            let remapped = remapped.load(Ordering::SeqCst);
            async move {
                let selection: Selection = context.request().query().await?;
                let id = if remapped { 13 } else { selection.id };
                context.new_query::<Project>()?.find_or_fail(id).await
            }
        });
        projects.pages([(
            "index",
            Page::route("/")
                .agent_context(AgentContext::new().draft("edit", ["name"]))
                .content([Form::new("edit")
                    .subject(subject)
                    .schema([TextInput::new("name")])]),
        )])
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || ai::fake().prevent_stray_prompts().reply::<Advisor>("Atlas"))
        .await;
    let first = fixture.visit(&fixture.alice, "north/projects?id=11").await;
    let second = fixture.visit(&fixture.alice, "north/projects?id=13").await;
    let source = &first.agent["source"];
    let key = source["choices"][0]["key"].as_str().unwrap();
    assert_ne!(source["key"], second.agent["source"]["key"]);
    assert_ne!(key, second.agent["source"]["choices"][0]["key"]);
    let draft = json!({"question":"Which project?", "choices":[key], "draft":{(key):"Atlas"}});
    let response = first.start(draft.clone()).await;
    let id = &response.assert_ok().json()["result"]["id"];
    let stored = fixture
        .app
        .scope(async || {
            db::table("filament_agent_conversations")
                .value::<String>("context")
                .await
        })
        .await?
        .unwrap();
    assert!(!stored.contains("_filament"));
    second
        .call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.origin", &source["key"])
        .assert_json_path("result.attached", json!([]));
    second.start(json!({"id":id,"revision":1,"question":"Retarget", "choices":[key], "draft":{(key):"Orion"}}))
        .await.assert_status(422);
    first
        .call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.attached.0.key", key);
    remapped.store(true, Ordering::SeqCst);
    first.start(draft).await.assert_status(422);
    second
        .call("open", json!({"id":id}))
        .await
        .assert_not_found();
    second
        .call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items", json!([]));
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn a_manual_draft_requires_the_same_explicit_subject_key() -> laravel::Result<()> {
    let changed = Arc::new(AtomicBool::new(false));
    let fixture = setup_with(|projects| {
        let changed = Arc::clone(&changed);
        let subject = Subject::of::<String>().resolve_using(move |_| {
            let project = if changed.load(Ordering::SeqCst) {
                "Orion"
            } else {
                "Atlas"
            };
            ready(Ok(project.to_owned()))
        });
        projects.pages([(
            "index",
            Page::route("/")
                .agent_context(
                    AgentContext::new()
                        .default_draft("edit", ["name"])
                        .draft("edit", ["name"])
                        .default_draft("unidentified", ["name"]),
                )
                .content([
                    Form::new("edit")
                        .subject(subject.clone())
                        .subject_key(|context: Context| async move {
                            Ok(context.subject::<String>()?.unwrap().to_string())
                        })
                        .schema([TextInput::new("name")]),
                    Form::new("unidentified")
                        .subject(subject)
                        .schema([TextInput::new("name")]),
                ]),
        )])
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || ai::fake().prevent_stray_prompts().reply::<Advisor>("Atlas"))
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let choices = page.agent["source"]["choices"].as_array().unwrap();
    assert_eq!(choices.len(), 1);
    assert_eq!(choices[0]["component"], "edit");
    let key = choices[0]["key"].as_str().unwrap();
    assert_eq!(page.agent["source"]["defaults"], json!([key]));
    let response = page
        .start(json!({"question":"Name?", "choices":[key], "draft":{(key):"Atlas"}}))
        .await;
    let id = &response.assert_ok().json()["result"]["id"];
    changed.store(true, Ordering::SeqCst);
    page.call("open", json!({"id":id})).await.assert_not_found();
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn draft_suggestions_distinguish_same_named_fields_and_identify_the_selected_subject()
-> laravel::Result<()> {
    let fixture = setup_with(|projects| {
        projects.pages([(
            "index",
            Page::route("/")
                .agent_context(
                    AgentContext::new()
                        .draft("edit", ["name"])
                        .draft("other", ["name"]),
                )
                .content([
                    Form::new("edit")
                        .subject_key("project:11")
                        .schema([TextInput::new("name").label("Project name")]),
                    Form::new("other")
                        .subject_key("project:13")
                        .schema([TextInput::new("name")]),
                ]),
        )])
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("readContext", json!({"item":"1:original:draft:edit:name"})),
                Reply::call(
                    "suggestChange",
                    json!({"target":"draft:edit:name", "value":"Atlas UK"}),
                ),
                Reply::text("Try this name."),
            ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let choices = page.agent["source"]["choices"].as_array().unwrap();
    assert_eq!(choices[0]["label"], "Project name");
    assert_eq!(choices[0]["component"], "edit");
    assert_eq!(choices[1]["label"], "Name");
    assert_eq!(choices[1]["component"], "other");
    let edit = choices[0]["key"].as_str().unwrap();
    let other = choices[1]["key"].as_str().unwrap();
    let response = page
        .start(json!({
            "question":"Shorten the first name", "choices":[edit, other],
            "draft":{(edit):"Atlas United Kingdom", (other):"Orion"},
        }))
        .await;
    let thread = &response.assert_ok().json()["result"];
    assert_eq!(
        thread["messages"][0]["coverage"],
        json!([
            {"title":"Index", "kind":"draft", "label":"Project name", "component":"edit"},
        ])
    );
    let change = &thread["messages"][0]["suggestions"][0];
    assert_eq!(
        change,
        &json!({
            "kind":"draft", "choice":edit, "component":"edit", "field":"name", "label":"Project name",
            "original":"Atlas United Kingdom", "value":"Atlas UK",
        })
    );
    page.call("open", json!({"id":thread["id"]}))
        .await
        .assert_ok()
        .assert_json_path("result.messages.0.suggestions.0.choice", edit);
    fake.assert_prompted::<Advisor>(|prompt| prompt.text() == "Shorten the first name");
    fixture.advisor.assert_reads(
        "Shorten the first name",
        &json!({"1:original:draft:edit:name":"Atlas United Kingdom"}),
    );
    let definitions = json!(fixture.advisor.step("Shorten the first name").tools).to_string();
    assert!(!definitions.contains("Atlas") && !definitions.contains("Orion"));
    fake.assert_prompted_times::<Advisor>(1);
    Ok(())
}

#[laravel::test]
async fn only_selected_draft_fields_can_be_read_or_suggested() -> laravel::Result<()> {
    let fixture = setup().await?;
    let draft = &fixture.cases["draft"];
    let suggestion = &fixture.cases["suggestion"];
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<General>(draft["unshared"]["answer"].as_str().unwrap())
                .script::<General>([
                    Reply::call("readContext", json!({"item":draft["shared"]["item"]})),
                    Reply::text(draft["shared"]["answer"].as_str().unwrap()),
                ])
                .script::<General>([
                    Reply::call(
                        suggestion["tool"].as_str().unwrap(),
                        suggestion["arguments"].clone(),
                    ),
                    Reply::text(suggestion["answer"].as_str().unwrap()),
                ])
        })
        .await;
    let disabled = fixture.visit(&fixture.alice, "north/billing").await;
    assert!(disabled.agent.get("source").is_none());
    disabled
        .call("send", json!({"question":"Hello"}))
        .await
        .assert_not_found();
    let edit = fixture
        .visit(&fixture.alice, "north/projects/11/edit")
        .await;
    let choices = edit.agent["source"]["choices"].as_array().unwrap();
    assert_eq!(choices.len(), 2);
    assert_eq!(choices[0]["field"], "name");
    assert_eq!(choices[1]["field"], "description");
    let defaults: Vec<_> = draft["defaults"]
        .as_array()
        .unwrap()
        .iter()
        .map(|field| {
            &choices
                .iter()
                .find(|choice| choice["field"] == *field)
                .unwrap()["key"]
        })
        .collect();
    assert_eq!(edit.agent["source"]["defaults"], json!(defaults));
    let key = choices[0]["key"].as_str().unwrap();
    let mut input = json!({"question":draft["unshared"]["question"],"draft":{(key):draft["name"],"secret":draft["secret"]}});
    edit.start(input.clone()).await.assert_ok();
    input["question"] = draft["shared"]["question"].clone();
    input["choices"] = json!(["secret"]);
    edit.start(input.clone())
        .await
        .assert_status(serde_json::from_value::<u16>(
            draft["invalidStatus"].clone(),
        )?);
    input["choices"] = json!([key]);
    let id = edit.start(input.clone()).await.assert_ok().json()["result"]["id"].clone();
    input["id"] = id.clone();
    input["revision"] = json!(1);
    input["question"] = suggestion["question"].clone();
    let response = edit.start(input).await;
    let change = &response.assert_ok().json()["result"]["messages"][1]["suggestions"][0];
    response
        .assert_json_path("result.messages.0.coverage.0.component", "edit")
        .assert_json_path("result.messages.1.coverage", json!([]));
    assert_eq!(change["original"], draft["name"]);
    assert_eq!(change["value"], suggestion["arguments"]["value"]);
    fake.assert_prompted::<General>(|prompt| prompt.text() == draft["unshared"]["question"]);
    fake.assert_prompted::<General>(|prompt| {
        prompt.text() == draft["shared"]["question"] && prompt.tools_called == ["readContext"]
    });
    fake.assert_prompted::<General>(|prompt| prompt.text() == suggestion["question"]);
    assert!(
        fake.recorded()
            .iter()
            .all(|prompt| !prompt.text().contains(draft["secret"].as_str().unwrap()))
    );
    let record = fixture
        .app
        .scope(async || Project::find_or_fail(11).await)
        .await?;
    assert_eq!(record.name, "Atlas");
    let bob = fixture.visit(&fixture.bob, "north/home").await;
    bob.call("open", json!({"id":id})).await.assert_not_found();
    Ok(())
}

async fn setup_editable_drafts() -> laravel::Result<Fixture> {
    setup_with(|projects| {
        projects.pages([(
            "view",
            Page::route("/{record}")
                .agent_context(
                    AgentContext::new()
                        .editable_draft("edit", ["description"])
                        .default_draft("edit", ["name"])
                        .draft("edit", ["description"])
                        .editable_draft("edit", ["name", "notes", "budget", "secret", "owner"]),
                )
                .content([Form::new("edit").schema([
                    Component::from(TextInput::new("name")),
                    Textarea::new("description").into(),
                    Textarea::new("notes").into(),
                    TextInput::new("budget").numeric().into(),
                    TextInput::new("secret").password().into(),
                    TextInput::new("owner").read_only(true).into(),
                ])]),
        )])
    })
    .await
}

#[laravel::test]
async fn only_selected_editable_drafts_request_one_time_edits_and_suggestions_take_precedence()
-> laravel::Result<()> {
    let fixture = setup_editable_drafts().await?;
    let edit = &fixture.cases["edit"];
    let tool = edit["tool"].as_str().unwrap();
    let target = &edit["arguments"]["target"];
    let fake = fixture
        .app
        .scope(async || {
            let calls = [
                edit["arguments"].clone(),
                json!({"target":"draft:edit:description", "value":"Not editable"}),
                json!({"target":"draft:edit:notes", "value":"Not selected"}),
                json!({"target":target, "value":"Extra", "extra":true}),
                json!({"target":target, "value":42}),
                json!({"target":target, "value":"é".repeat(4001)}),
            ]
            .into_iter()
            .map(|arguments| (tool.to_owned(), arguments))
            .collect();
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([
                    Reply::calls(calls),
                    Reply::text(edit["answer"].as_str().unwrap()),
                ])
                .script::<Advisor>([
                    Reply::call("suggestChange", json!({"target":target,"value":"Proposed"})),
                    Reply::call(tool, edit["arguments"].clone()),
                    Reply::text("Please review."),
                ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let source = &page.agent["source"];
    let choices = source["choices"].as_array().unwrap();
    assert_eq!(choices.len(), 4);
    assert_eq!(choices[0]["editable"], true);
    assert!(choices[1].get("editable").is_none());
    assert_eq!(choices[2]["field"], "notes");
    assert_eq!(choices[2]["editable"], true);
    assert!(choices[3].get("editable").is_none());
    let name = choices[0]["key"].as_str().unwrap();
    let description = choices[1]["key"].as_str().unwrap();
    assert_eq!(source["defaults"], json!([name]));
    let mut input = json!({
        "question":edit["question"], "choices":[name,description],
        "draft":{(name):null,(description):"Keep this"},
    });
    let response = page.start(input.clone()).await;
    let thread = &response.assert_ok().json()["result"];
    assert_eq!(thread["edits"], json!([name]));
    assert_eq!(
        thread["messages"][0]["suggestions"],
        json!([{
            "kind":"draft", "choice":name, "component":"edit", "field":"name", "label":"Name",
            "original":null, "value":edit["arguments"]["value"],
        }])
    );
    let step = fixture.advisor.step(edit["question"].as_str().unwrap());
    let definition = step.tools.iter().find(|item| item.name() == tool).unwrap();
    assert_eq!(
        json!(definition)["parameters"]["properties"]["target"]["enum"],
        json!([target])
    );
    let opened = page.call("open", json!({"id":thread["id"]})).await;
    let history = &opened.assert_ok().json()["result"];
    assert!(history.get("edits").is_none());
    assert_eq!(history["messages"], thread["messages"]);
    input["id"] = thread["id"].clone();
    input["revision"] = json!(1);
    let response = page.start(input).await;
    let result = &response.assert_ok().json()["result"];
    assert!(result.get("edits").is_none());
    assert_eq!(result["messages"][1]["suggestions"][0]["value"], "Proposed");
    let record = fixture
        .app
        .scope(async || Project::find_or_fail(11).await)
        .await?;
    assert_eq!(record.name, "Atlas");
    fake.assert_prompted_times::<Advisor>(2);
    Ok(())
}

#[laravel::test]
async fn shared_answers_and_additional_pages_never_offer_draft_edits() -> laravel::Result<()> {
    let fixture = setup_editable_drafts().await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("Hello")
                .reply::<Advisor>("Orion")
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let other = fixture.visit(&fixture.alice, "north/projects/13").await;
    let name = page.choice("draft")["key"].as_str().unwrap();
    page.start(json!({
        "question":"Share", "audience":page.agent["source"]["audience"]["key"],
        "choices":[name], "draft":{(name):"Atlas"},
    }))
    .await
    .assert_status(422);
    let response = page.start(json!({"question":"Hello"})).await;
    let id = &response.assert_ok().json()["result"]["id"];
    fixture.advisor.assert_no_tools("Hello");
    let other_name = other.choice("draft")["key"].as_str().unwrap();
    other
        .start(json!({
            "id":id,"revision":1,"question":"Compare",
            "choices":[other_name],"draft":{(other_name):"Orion"},
        }))
        .await
        .assert_ok();
    let step = fixture.advisor.step("Compare");
    assert_eq!(step.tools.len(), 1);
    assert_eq!(step.tools[0].name(), "readContext");
    fake.assert_prompted_times::<Advisor>(2);
    Ok(())
}

#[laravel::test]
async fn revoking_edit_permission_during_a_turn_leaves_only_a_suggestion() -> laravel::Result<()> {
    let fixture = setup_with(|projects| {
        let editable = Arc::new(AtomicBool::new(true));
        let permission = Arc::clone(&editable);
        let status = Tool::dynamic(
            "status",
            "Read project status.",
            json!({"type":"object"}),
            move |_, _| {
                permission.store(false, Ordering::SeqCst);
                ready(Ok(ToolOutput::text("Locked")))
            },
        );
        projects
            .agent(Agent::new(Advisor::default()).tools([status]))
            .pages([(
                "index",
                Page::route("/")
                    .agent_context(AgentContext::new().draft("edit", ["name"]).editable_draft(
                        "edit",
                        move |_: Context| {
                            ready(Ok(if editable.load(Ordering::SeqCst) {
                                vec!["name".to_owned()]
                            } else {
                                Vec::new()
                            }))
                        },
                    ))
                    .content([Form::new("edit").schema([TextInput::new("name")])]),
            )])
    })
    .await?;
    let edit = &fixture.cases["edit"];
    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call(edit["tool"].as_str().unwrap(), edit["arguments"].clone()),
                Reply::call("status", json!({})),
                Reply::text(edit["answer"].as_str().unwrap()),
            ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let name = page.choice("draft")["key"].as_str().unwrap();
    let response = page
        .start(json!({
            "question":edit["question"], "choices":[name,page.choice("tool")["key"]],
            "draft":{(name):fixture.cases["draft"]["name"]},
        }))
        .await;
    let result = &response.assert_ok().json()["result"];
    assert!(result.get("edits").is_none());
    let suggestion = &result["messages"][0]["suggestions"][0];
    assert_eq!(suggestion["choice"], name);
    assert_eq!(suggestion["original"], fixture.cases["draft"]["name"]);
    fake.assert_tool_called::<Advisor>("status");
    Ok(())
}

#[laravel::test]
async fn table_suggestions_skip_unsupported_filter_inputs_and_remote_selects() -> laravel::Result<()>
{
    let fixture = setup_with(|projects| {
        let filter = Filter::new("project").form([
            Component::from(TextInput::new("name")),
            TextInput::new("budget").numeric().into(),
            TextInput::new("count").integer().into(),
            TextInput::new("secret").password().into(),
            TextInput::new("locked").read_only(true).into(),
            TextInput::new("disabled").disabled(true).into(),
            TextInput::new("hidden").hidden(true).into(),
            Select::new("status").options([("open", "Open")]).into(),
            Select::new("tags")
                .options([("open", "Open")])
                .multiple(true)
                .into(),
            Select::new("owner")
                .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) })
                .into(),
            Select::new("team")
                .options(SelectOptions::paginated(|_, _, _, _| async {
                    panic!("unexpected page lookup")
                }))
                .get_option_labels_using(|_, _| async { Ok(Vec::new()) })
                .into(),
        ]);
        projects.pages([(
            "index",
            Page::route("/")
                .agent_context(AgentContext::new().default_table("table").table("table"))
                .content([Table::new()
                    .columns([TextColumn::new("name")])
                    .filters([filter])
                    .records(|_, _| async { Ok(Vec::new()) })]),
        )])
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            let calls = [
                "name", "budget", "count", "secret", "locked", "disabled", "hidden", "status",
                "tags", "owner", "team",
            ]
            .into_iter()
            .map(|field| {
                (
                    "suggestChange".to_owned(),
                    json!({
                        "target":format!("filter:table:project:{field}"), "value":"open",
                    }),
                )
            })
            .collect();
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([Reply::calls(calls), Reply::text("Try these filters.")])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    assert!(page.agent["source"].get("defaults").is_none());
    let response = page
        .start(json!({"question":"Filter projects", "choices":[page.choice("table")["key"]]}))
        .await;
    let changes = response.assert_ok().json()["result"]["messages"][0]["suggestions"]
        .as_array()
        .unwrap()
        .clone();
    assert_eq!(
        changes
            .iter()
            .map(|change| &change["field"])
            .collect::<Vec<_>>(),
        ["name", "status"]
    );
    fake.assert_tool_called::<Advisor>("suggestChange");
    let step = fixture.advisor.step("Filter projects");
    assert_eq!(step.tools.len(), 1);
    assert_eq!(step.tools[0].name(), "suggestChange");
    response.assert_json_path("result.messages.0.coverage", json!([]));
    Ok(())
}

#[laravel::test]
async fn table_suggestions_are_limited_to_current_controls_without_reading_other_rows()
-> laravel::Result<()> {
    let fixture = setup().await?;
    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::calls(vec![
                    (
                        "readContext".to_owned(),
                        json!({"item":"1:original:selection"}),
                    ),
                    (
                        "readContext".to_owned(),
                        json!({"item":"2:original:table:table"}),
                    ),
                ]),
                Reply::call(
                    "suggestChange",
                    json!({"target":"sort:table:budget","value":"asc"}),
                ),
                Reply::call(
                    "suggestChange",
                    json!({"target":"sort:table:name","value":"desc"}),
                ),
                Reply::calls(vec![
                    (
                        "suggestChange".to_owned(),
                        json!({"target":"sort:table:priority","value":"desc"}),
                    ),
                    (
                        "suggestChange".to_owned(),
                        json!({"target":"filter:table:name","value":"Orion"}),
                    ),
                ]),
                Reply::text("Try this view."),
            ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let choices = page.agent["source"]["choices"].as_array().unwrap();
    assert_eq!(
        choices
            .iter()
            .map(|choice| &choice["kind"])
            .collect::<Vec<_>>(),
        ["selection", "selection", "table"]
    );
    assert_eq!(page.agent["source"]["defaults"], json!([choices[2]["key"]]));
    let table = choices[2]["key"].as_str().unwrap();
    let controls = json!({"filter:table:name":"At", "sort:table:priority":"asc"});
    assert!(fixture.rows_loaded.swap(false, Ordering::SeqCst));
    let response = page
        .start(json!({"question":"Sort and filter", "choices":[choices[0]["key"], table], "tables":{(table):controls}}))
        .await;
    let changes = &response.assert_ok().json()["result"]["messages"][0]["suggestions"];
    assert_eq!(changes.as_array().unwrap().len(), 3);
    assert_eq!(changes[0]["kind"], "sort");
    assert_eq!(changes[0]["field"], "name");
    assert_eq!(
        changes[1],
        json!({"kind":"sort", "component":"table", "field":"priority", "label":"Priority", "value":"desc"})
    );
    assert_eq!(changes[2]["kind"], "filter");
    let id = &response.json()["result"]["id"];
    response
        .assert_json_path("result.messages.0.coverage.0.kind", "selection")
        .assert_json_path("result.messages.0.coverage.1.kind", "table");
    page.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_count_at("result.items", 1);
    page.call("open", json!({"id":id})).await.assert_ok();
    assert!(!fixture.rows_loaded.load(Ordering::SeqCst));
    fake.assert_prompted::<Advisor>(|prompt| prompt.text() == "Sort and filter");
    fixture.advisor.assert_reads(
        "Sort and filter",
        &json!({"1:original:selection":{"name":"Atlas"}, "2:original:table:table":controls}),
    );
    let definitions = json!(fixture.advisor.step("Sort and filter").tools).to_string();
    assert!(
        !definitions.contains("Atlas")
            && !definitions.contains("\"At\"")
            && !definitions.contains("#11")
    );
    Ok(())
}

#[laravel::test]
async fn table_reads_require_current_supported_controls_at_send_invocation_and_reopen()
-> laravel::Result<()> {
    let sortable = Arc::new(AtomicBool::new(true));
    let advisor = Advisor::default();
    let fixture = setup_with(|projects| {
        let changed = Arc::clone(&sortable);
        let sortable = Arc::clone(&sortable);
        let status = Tool::dynamic(
            "status",
            "Read project status.",
            json!({"type":"object"}),
            move |_, _| {
                changed.store(false, Ordering::SeqCst);
                ready(Ok(ToolOutput::text("Active")))
            },
        );
        projects
            .agent(Agent::new(advisor.clone()).tools([status]))
            .pages([(
                "index",
                Page::route("/")
                    .agent_context(AgentContext::new().table("table"))
                    .content([Table::new()
                        .columns([TextColumn::new("name")
                            .toggleable(true)
                            .toggled_hidden_by_default(true)
                            .sortable(move |_: &Context| sortable.load(Ordering::SeqCst))])
                        .records(|_, _| async { Ok(Vec::new()) })]),
            )])
    })
    .await?;
    let fake = fixture
        .app
        .scope(async || {
            let read = || Reply::call("readContext", json!({"item":"1:original:table:table"}));
            ai::fake()
                .prevent_stray_prompts()
                .script::<Advisor>([read(), Reply::text("Ascending")])
                .script::<Advisor>([
                    Reply::call("status", json!({})),
                    read(),
                    Reply::text("Withheld"),
                ])
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects").await;
    let table = page.choice("table")["key"].as_str().unwrap();
    fixture
        .app
        .post(&page.url)
        .acting_as(&fixture.alice)
        .json(common::call(
            "table",
            "getRecords",
            json!({"sort":"name"}),
            json!({}),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.columns", json!([]))
        .assert_json_path("result.sorts.0.name", "name");
    for controls in [
        json!({"sort:table:budget":"asc"}),
        json!({"sort:table:name":42}),
        json!({"sort:table:name":"a".repeat(8001)}),
    ] {
        page.start(json!({"question":"Sort?", "choices":[table], "tables":{(table):controls}}))
            .await
            .assert_status(422);
    }
    fake.assert_not_prompted::<Advisor>();
    let tables = json!({(table):{"sort:table:name":"asc"}});
    let response = page
        .start(json!({"question":"Sort?", "choices":[table], "tables":tables}))
        .await;
    let id = &response.assert_ok().json()["result"]["id"];
    let home = fixture.visit(&fixture.alice, "north/home").await;
    home.start(
        json!({"id":id, "revision":1, "question":"Sort?", "choices":[table], "tables":tables}),
    )
    .await
    .assert_status(422);
    home.call("open", json!({"id":id})).await.assert_ok();
    page.start(json!({"question":"Check again", "choices":[table, page.choice("tool")["key"]], "tables":tables})).await.assert_not_found();
    assert_eq!(advisor.step("Check again").number, 1);
    assert!(!sortable.load(Ordering::SeqCst));
    home.call("open", json!({"id":id})).await.assert_not_found();
    fake.assert_prompted_times::<Advisor>(2);
    Ok(())
}

#[laravel::test]
async fn a_failed_turn_preserves_verified_history_without_allowing_a_replay() -> laravel::Result<()>
{
    let fixture = setup().await?;
    let hidden = Arc::clone(&fixture.name_hidden);
    let fake = fixture
        .app
        .scope(async move || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("First answer")
                .reply_with::<Advisor, _>(move |_| {
                    hidden.store(true, Ordering::SeqCst);
                    "Unverified answer".to_owned()
                })
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let name = &page.agent["source"]["choices"][0]["key"];
    let thread = page
        .start(json!({"question":"First question", "choices":[name]}))
        .await
        .assert_ok()
        .json()["result"]
        .clone();
    let id = &thread["id"];
    let turn = json!({"id":id, "revision":1, "question":"Second question"});
    page.call("send", turn.clone()).await.assert_not_found();
    page.call("open", json!({"id":id})).await.assert_not_found();
    fixture.name_hidden.store(false, Ordering::SeqCst);
    page.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_path("result.items.0.id", id);
    page.call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.revision", 0)
        .assert_json_path("result.messages", &thread["messages"]);
    page.call("send", turn).await.assert_status(409);
    page.call("send", json!({"id":id, "revision":0, "question":"Retry"}))
        .await
        .assert_status(422);
    fake.assert_prompted_times::<Advisor>(2);
    Ok(())
}

#[laravel::test]
async fn shared_answers_have_separate_history_and_recheck_every_participant_before_publication()
-> laravel::Result<()> {
    let fixture = setup().await?;
    let revoked = Arc::clone(&fixture.revoked);
    let fake = fixture
        .app
        .scope(async move || {
            ai::fake()
                .prevent_stray_prompts()
                .reply::<Advisor>("Private answer")
                .reply::<Advisor>("Shared answer")
                .reply_with::<Advisor, _>(move |_| {
                    revoked.store(true, Ordering::SeqCst);
                    "Withheld answer".to_owned()
                })
        })
        .await;
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let source = &page.agent["source"];
    assert_eq!(source["audience"]["names"], json!(["Bob"]));
    let private = page
        .start(json!({"question":"Private question"}))
        .await
        .assert_ok()
        .json()["result"]["id"]
        .clone();
    let audience = &source["audience"]["key"];
    page.start(json!({"question":"Share", "audience":audience, "id":private, "revision":1}))
        .await
        .assert_status(422);
    page.start(
        json!({"question":"Share", "audience":audience, "choices":[source["choices"][0]["key"]]}),
    )
    .await
    .assert_status(422);
    let input = json!({"question":"Share", "audience":audience});
    let id = page.start(input.clone()).await.assert_ok().json()["result"]["id"].clone();
    fixture.advisor.assert_no_tools("Share");
    let bob = fixture.visit(&fixture.bob, "north/home").await;
    bob.call("list", json!({}))
        .await
        .assert_ok()
        .assert_json_count_at("result.items", 1)
        .assert_json_path("result.items.0.title", "View #11")
        .assert_json_path("result.items.0.preview", "Shared answer")
        .assert_json_path("result.items.0.shared", true);
    bob.call("open", json!({"id":private}))
        .await
        .assert_not_found();
    bob.call("open", json!({"id":id}))
        .await
        .assert_ok()
        .assert_json_path("result.readOnly", true)
        .assert_json_path(
            "result.messages",
            json!([{"answer":"Shared answer","coverage":[]}]),
        );
    bob.call("send", json!({"id":id,"revision":1,"question":"Continue"}))
        .await
        .assert_not_found();
    let response = page.start(input).await;
    assert!(
        !response
            .assert_not_found()
            .text()
            .contains("Withheld answer")
    );
    let home = fixture.visit(&fixture.alice, "north/home").await;
    fixture.app.post(&home.url)
        .acting_as(&fixture.alice)
        .header("x-workspace", "studio")
        .json(json!({"component":"filament:agent", "method":"open", "arguments":{"scope":home.agent["scope"], "id":id}}))
        .await.assert_not_found();
    page.call("open", json!({"id":private})).await.assert_ok();
    fake.assert_prompted_times::<Advisor>(3);
    fake.assert_prompted::<Advisor>(|prompt| {
        prompt.text() == "Share"
            && prompt
                .messages
                .iter()
                .all(|message| !message.text().contains("Private"))
    });
    Ok(())
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the labels, the offering and both calls share one page visit"
)]
async fn offers_resource_tools_under_access_and_runs_only_the_selected_ones() -> laravel::Result<()>
{
    let advisor = Advisor::default();
    let fixture = setup_with({
        let advisor = advisor.clone();
        |projects| {
            projects
                .actions([&EditAction::new()])
                .agent(Agent::new(advisor).resource_tools(
                    ResourceTools::new().resource("projects", ["read", "list", "update"]),
                ))
        }
    })
    .await?;
    let tools = |agent: &Value| -> Vec<(String, Value, Value)> {
        agent["source"]["choices"]
            .as_array()
            .unwrap()
            .iter()
            .filter(|choice| choice["kind"] == "tool")
            .map(|choice| {
                (
                    choice["label"].as_str().unwrap().to_owned(),
                    choice["key"].clone(),
                    choice.get("changes").cloned().unwrap_or(Value::Null),
                )
            })
            .collect()
    };
    let arabic = fixture
        .app
        .get("/admin/north/projects/11")
        .acting_as(&fixture.alice)
        .header("X-Locale", "ar")
        .await
        .assert_ok()
        .assert_inertia()
        .prop("panel.agent")
        .unwrap()
        .clone();
    let labels: Vec<_> = tools(&arabic)
        .into_iter()
        .map(|(label, ..)| label)
        .collect();
    assert_eq!(
        labels,
        ["قراءة project", "عرض قائمة projects", "تحديث project"]
    );
    let page = fixture.visit(&fixture.alice, "north/projects/11").await;
    let choices = tools(&page.agent);
    assert_eq!(
        choices
            .iter()
            .map(|(label, _, changes)| (label.as_str(), changes.clone()))
            .collect::<Vec<_>>(),
        [
            ("Read project", Value::Null),
            ("List projects", Value::Null),
            ("Update project", json!(true)),
        ]
    );
    let key = |label: &str| {
        choices
            .iter()
            .find(|choice| choice.0 == label)
            .unwrap()
            .1
            .clone()
    };
    let result = |question: &str, tool: &str| -> Value {
        let output = advisor
            .step(question)
            .response_messages
            .iter()
            .flat_map(ai::Message::tool_results_iter)
            .find(|result| result.name == tool)
            .unwrap()
            .output
            .as_text();
        serde_json::from_str(&output).unwrap()
    };

    let fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call("projects_list", json!({"page":{"size":5}})),
                Reply::text("Atlas and Orion"),
            ])
        })
        .await;
    page.start(json!({"question":"List the projects.", "choices":[key("List projects")]}))
        .await
        .assert_ok();
    let offered: Vec<String> = advisor
        .step("List the projects.")
        .tools
        .iter()
        .map(|tool| tool.name().to_owned())
        .collect();
    assert!(offered.contains(&"projects_list".to_owned()), "{offered:?}");
    assert!(
        !offered.contains(&"projects_read".to_owned())
            && !offered.contains(&"projects_update".to_owned()),
        "{offered:?}"
    );
    assert_eq!(
        result("List the projects.", "projects_list")["data"],
        json!([
            {"type":"projects", "id":"11", "attributes":{"name":"Atlas"}},
            {"type":"projects", "id":"13", "attributes":{"name":"Orion"}},
        ])
    );
    drop(fake);

    let _fake = fixture
        .app
        .scope(async || {
            ai::fake().prevent_stray_prompts().script::<Advisor>([
                Reply::call(
                    "projects_update",
                    json!({"key":"11", "attributes":{"name":"Atlas UK"}}),
                ),
                Reply::text("Renamed"),
            ])
        })
        .await;
    page.start(json!({"question":"Rename Atlas.", "choices":[key("Update project")]}))
        .await
        .assert_ok()
        .assert_json_path(
            "result.messages.0.coverage.0",
            json!({"title":"View #11", "kind":"tool", "label":"Update project", "ran":true}),
        );
    assert_eq!(
        result("Rename Atlas.", "projects_update")["meta"]["outcome"],
        "success"
    );
    let name = fixture
        .app
        .scope(async || Ok::<_, laravel::Error>(Project::find_or_fail(11).await?.name))
        .await?;
    assert_eq!(name, "Atlas UK");
    Ok(())
}
