//! Participant, tenant and target checks on interactive timeline sources.
#![cfg(feature = "database")]

mod common;
#[path = "common/user.rs"]
mod user;

use std::fmt;
use std::future::ready;
use std::io;

use filament::collaboration::Discussion;
use filament::forms::{Form, Hidden, Repeater};
use filament::resources::Resource;
use filament::resources::pages::{EditRecord, ListRecords};
use filament::schemas::{CollaborationCenter, Presence, Section, Timeline};
use filament::tables::TextColumn;
use filament::{Context, HasTenants, Page, Panel, Schema, Subject};
use laravel::auth::{Access, Authenticatable, RememberToken};
use laravel::config::broadcasting::Reverb;
use laravel::db::{self, col, values};
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{BelongsTo, HasMany, Model, create, model};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use user::User;

db::migrations!(fn users = "tests/fixtures/authentication");
db::migrations!(fn tenancy = "tests/fixtures/tenancy");
db::migrations!(fn discussions = "tests/fixtures/discussions");
db::migrations!(fn notifications = "tests/fixtures/notifications");

#[model]
struct Organization {
    id: u64,
    handle: String,
}

#[model(table = "projects")]
struct Venture {
    id: u64,
    name: String,
    #[has_many(foreign_key = "project_id")]
    tasks: HasMany<VentureTask>,
}

#[model(table = "project_tasks")]
struct VentureTask {
    id: u64,
    project_id: u64,
    #[belongs_to(foreign_key = "project_id")]
    venture: BelongsTo<Venture>,
}

#[model]
#[derive(Authenticatable)]
struct Staff {
    id: u64,
    #[serde(skip)]
    password: PasswordHash,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, laravel::Newtype)]
struct ProjectId(u64);

impl fmt::Display for ProjectId {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("hidden")
    }
}

#[model]
struct Project {
    id: ProjectId,
    name: String,
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query().get().await
    }

    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(tenant.handle != "north" || self.membership != "south"))
    }
}

fn page(slug: &str, record: u64) -> Page {
    let discussion = Discussion::for_record::<Project>()
        .authorize_using(|context, participant: User| async move {
            if participant.membership == "unavailable" {
                return Err(io::Error::other("participant lookup failed").into());
            }
            Ok(Access::from(
                participant.membership != "blocked"
                    && (participant.membership != "limited"
                        || context.request().route("record").is_none())
                    && context.subject::<Project>()?.is_some(),
            ))
        })
        .mentionable_users_using(|context, _, term| async move {
            context
                .new_query::<User>()?
                .filter(User::name.contains(term))
                .get()
                .await
        })
        .read_only(|_: Context, participant: User| async move {
            Ok(participant.membership == "reader")
        });
    let primary = if slug == "edit" {
        discussion.clone().name("staff").without_name()
    } else {
        discussion.clone()
    };
    let timeline = Timeline::new()
        .subject(
            Subject::of::<Project>().resolve_using(move |context| async move {
                context
                    .new_query::<Project>()?
                    .find_or_fail(ProjectId(record))
                    .await
            }),
        )
        .sources([
            primary,
            discussion
                .name("staff")
                .without_mentionable_users()
                .replyable(false)
                .resolvable(|_: Context, participant: User| async move {
                    Ok(participant.name == "Bob")
                }),
            Discussion::for_page()
                .name("planning")
                .authorize_using(|_, _| async { Ok(true) }),
        ]);
    let item = Timeline::new().sources([Discussion::for_page()
        .name("planning")
        .authorize_using(|_, _: User| async { Ok(true) })]);
    Page::new(slug).content((
        timeline,
        Form::new("form").schema([Repeater::new("tasks").schema([item])]),
    ))
}

fn form_page() -> Page {
    let form = Form::new("project")
        .subject(
            Subject::of::<Project>().resolve_using(|context| async move {
                context
                    .new_query::<Project>()?
                    .find_or_fail(ProjectId(11))
                    .await
            }),
        )
        .fill_using(|context| async move {
            let viewer = context.request().user::<User>().await?.unwrap();
            let member = context.new_query::<User>()?.find_or_fail(viewer.id).await?;
            Ok(if member.membership == "limited" {
                json!({"status":"closed"})
            } else {
                json!({})
            })
        })
        .schema((
            Hidden::new("status").default("open"),
            Timeline::new()
                .visible(|context: Context| async move { Ok(context.get("status") == "open") })
                .sources([Discussion::for_record::<Project>()
                    .authorize_using(|_, _: User| async { Ok(true) })]),
        ));
    Page::new("planning").content([Section::new("Launch").schema([form])])
}

#[middleware]
async fn rollback_post(request: Request, next: Next) -> laravel::Result<Response> {
    if request.header("rollback").is_none() {
        return Ok(next.run(request).await);
    }
    db::transaction(async |_| {
        assert!(next.run(request).await.status().is_success());
        assert_eq!(db::table("filament_discussion_messages").count().await?, 1);
        assert_eq!(db::table("filament_notifications").count().await?, 0);
        Err(laravel::abort(409))
    })
    .await
}

async fn project_access(context: Context) -> laravel::Result<Access> {
    let user = context.request().user::<User>().await?.unwrap();
    match user.membership.as_str() {
        "restricted" => Ok(Access::deny_with_status(451)),
        "failed" => Err(laravel::abort(422)),
        _ => Ok(Access::allow()),
    }
}

async fn setup() -> (Application, User, User) {
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(users())
        .with_migrations(tenancy())
        .with_migrations(discussions())
        .with_migrations(notifications())
        .with_providers(|providers| {
            providers.add(
                Panel::new("app")
                    .login::<User>()
                    .can_access_panel(|user: &User| user.membership != "external")
                    .middleware(rollback_post)
                    .database_notifications(true)
                    .tenant::<Organization>()
                    .tenant_slug_attribute(Organization::handle)
                    .pages([
                        page("projects", 11)
                            .authorize_access(project_access)
                            .register_navigation(false),
                        page("edit", 11),
                        page("other", 13),
                        form_page(),
                        Page::new("center").content([CollaborationCenter::new()]),
                    ]),
            );
            providers.add(
                Panel::new("quiet").can_access_panel::<User>(true).pages([
                    page("projects", 11),
                    page("projects/{record}", 11)
                        .title("Project details")
                        .authorize_access(project_access)
                        .register_navigation(false),
                    Page::new("center").content([CollaborationCenter::new()]),
                ]),
            );
        })
        .create();
    let (alice, bob) = app.scope(async || {
        let cases: Value = serde_json::from_str(include_str!("../../../conformance/tenancy.json"))?;
        for tenant in cases["organizations"].as_array().unwrap() {
            db::table("organizations").insert(values! { id: tenant["id"].as_i64().unwrap(), handle: tenant["slug"].as_str().unwrap() }).await?;
        }
        for project in cases["projects"].as_array().unwrap() {
            db::table("projects").insert(values! { id: project["id"].as_i64().unwrap(), name: "Launch" }).await?;
        }
        let alice = create!(User { name: "Alice", email: "alice@example.com", password: "password" }).await?;
        let bob = create!(User { name: "Bob", email: "bob@example.com", password: "password" }).await?;
        Ok::<_, laravel::Error>((alice, bob))
    }).await.unwrap();
    (app, alice, bob)
}

async fn methods(app: &Application, user: &User, path: &str) -> String {
    app.get(path)
        .acting_as(user)
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned()
}

async fn call(
    app: &Application,
    user: &User,
    url: &str,
    method: &str,
    arguments: Value,
) -> TestResponse {
    app.post(url)
        .acting_as(user)
        .json(json!({"component":"timeline", "method":method, "arguments":arguments}))
        .await
}

async fn sources(app: &Application, user: &User, url: &str) -> Value {
    call(app, user, url, "getTimeline", json!({}))
        .await
        .assert_ok()
        .json()["result"]["sources"]
        .clone()
}

async fn membership(app: &Application, user: &User, membership: &'static str) {
    let id = user.id;
    app.scope(async move || {
        db::table("users")
            .filter(col("id").eq(id))
            .update(values! { membership: membership })
            .await
    })
    .await
    .unwrap();
}

async fn center(app: &Application, user: &User, url: &str, tab: &str, page: usize) -> Value {
    app.post(url)
        .acting_as(user)
        .json(common::call(
            "collaborationCenter",
            "getDiscussions",
            json!({"tab":tab,"page":page}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json()["result"]
        .clone()
}

fn resource_audience_content<M: Model>(subject: Subject) -> Schema {
    Schema::new((
        Timeline::new().subject(subject.clone()).sources([
            Discussion::<User>::for_record::<M>().mentionable_users_using(
                |context, _, search| async move {
                    context
                        .new_query::<User>()?
                        .filter(User::name.contains(search))
                        .get()
                        .await
                },
            ),
            Discussion::<User>::for_record::<M>().name("private"),
            Discussion::for_record::<M>()
                .name("explicit")
                .authorize_using(|_, _: User| async { Ok(true) }),
        ]),
        Presence::for_record::<M>().subject(subject.clone()),
        Presence::for_record::<M>()
            .key("private")
            .name("private")
            .subject(subject.clone()),
        Presence::for_record::<M>()
            .key("explicit")
            .name("explicit")
            .subject(subject)
            .authorize_using(|_, _: User| async { Ok(Access::allow()) }),
    ))
}

#[test]
#[should_panic(expected = "more than one participant check")]
fn resource_audiences_reject_competing_registrations_across_calls() {
    let projects = Resource::<Project, User>::new(Project::query)
        .authorize_named_participant_using("staff", |_, _: User| async { Ok(true) });
    let archive = Resource::<Project, User>::new(Project::query)
        .slug("archive")
        .authorize_named_participant_using("staff", |_, _: User| async { Ok(false) });
    let _ = Panel::new("admin")
        .resources([projects])
        .resources([archive]);
}

fn resource_audience_app() -> Application {
    let subject = Subject::of::<Project>().resolve_using(|context| async move {
        context
            .new_query::<Project>()?
            .find_or_fail(ProjectId(42))
            .await
    });
    let content = resource_audience_content::<Project>(subject.clone());
    let other = resource_audience_content::<User>(Subject::of::<User>().resolve_using(
        |context| async move {
            context
                .new_query::<User>()?
                .filter(User::name.eq("Alice"))
                .first_or_fail()
                .await
        },
    ));
    user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(users())
        .with_migrations(tenancy())
        .with_migrations(discussions())
        .with_config(|config, _| {
            config.broadcasting.default = "reverb".to_owned();
            config
                .broadcasting
                .add_connection("reverb", Reverb::new("app", "key", "secret"));
        })
        .with_providers(|providers| {
            let projects = Resource::<Project, User>::new(Project::query)
                .authorize_named_participant_using("private", |_, _: User| async { Ok(true) })
                .without_authorize_named_participant_using("private")
                .authorize_participant_using(|context, participant: User| async move {
                    Ok(Access::from(
                        participant.membership != "blocked"
                            && context
                                .subject::<Project>()?
                                .is_some_and(|project| project.id == ProjectId(42)),
                    ))
                })
                .pages([
                    (
                        "activity",
                        Page::route("/activity").content(content.clone()),
                    ),
                    ("other", Page::route("/other").content(other)),
                    (
                        "create",
                        Page::route("/create").content(resource_audience_content::<Project>(
                            Subject::of::<Project>(),
                        )),
                    ),
                ]);
            let archive = Resource::<Project, User>::new(Project::query)
                .slug("archive")
                .authorize_named_participant_using("private", |_, participant: User| async move {
                    Ok(participant.membership == "blocked")
                })
                .authorize_participant_using(|_, _: User| async { Ok(true) })
                .without_authorize_participant_using()
                .pages([(
                    "activity",
                    Page::route("/activity").content(content.clone()),
                )]);
            providers.add(
                Panel::new("admin")
                    .login::<User>()
                    .can_access_panel(|user: &User| user.membership != "external")
                    .resources([projects, archive])
                    .pages([
                        Page::new("outside").content(content.clone()),
                        Page::new("mismatched-user").content([Timeline::new()
                            .subject(subject.clone())
                            .sources([Discussion::<Staff>::for_record::<Project>()])]),
                        Page::new("override-presence").content([Presence::for_record::<Project>()
                            .subject(subject.clone())
                            .authorize_using(|_, _: User| async { Ok(Access::allow()) })]),
                        Page::new("override-discussion").content([Timeline::new()
                            .subject(subject)
                            .sources([Discussion::for_record::<Project>()
                                .name("private")
                                .authorize_using(|_, _: User| async { Ok(true) })])]),
                    ]),
            );
            providers.add(
                Panel::new("missing")
                    .can_access_panel::<User>(true)
                    .resources([Resource::<Project, User>::new(Project::query)
                        .pages([("activity", Page::route("/activity").content(content))])]),
            );
        })
        .create()
}

async fn resource_audience_users() -> laravel::Result<(User, User)> {
    db::table("projects")
        .insert(values! { id: 42, name: "Launch" })
        .await?;
    let alice = create!(User {
        name: "Alice",
        email: "alice@example.com",
        password: "password"
    })
    .await?;
    let bob = create!(User {
        name: "Bob",
        email: "bob@example.com",
        password: "password"
    })
    .await?;
    Ok((alice, bob))
}

#[laravel::test]
async fn resource_audiences_recheck_each_participant_for_mentions_and_presence()
-> laravel::Result<()> {
    let app = resource_audience_app();
    app.scope(async || {
        let _broadcasts = laravel::broadcast::fake();
        let (alice, bob) = resource_audience_users().await?;
        let path = "/admin/projects/activity";
        let page = app
            .get(path)
            .acting_as(&alice)
            .await
            .assert_ok()
            .assert_inertia();
        let schema = page.prop("page.schema").unwrap();
        assert_eq!(schema[0]["props"]["sources"].as_array().unwrap().len(), 2);
        assert_eq!(schema[0]["props"]["sources"][0]["key"], "discussion");
        assert!(schema[1]["props"]["subscription"]["scope"].is_string());
        assert!(schema[2]["props"]["subscription"].is_null());
        assert!(schema[3]["props"]["subscription"]["scope"].is_string());
        let scope = schema[0]["props"]["sources"][0]["props"]["scope"].clone();
        let mentions = json!({"scope":scope,"search":"Bo"});
        call(
            &app,
            &alice,
            path,
            "discussion:searchMentions",
            mentions.clone(),
        )
        .await
        .assert_ok()
        .assert_json_path("result.0.name", "Bob");

        let heartbeat = async |participant: &User| {
            let page = app
                .get(path)
                .acting_as(participant)
                .await
                .assert_ok()
                .assert_inertia();
            common::call(
                "presence",
                "filament:presence",
                json!({
                    "scope":page.prop("page.schema.1.props.subscription.scope").unwrap(),
                    "tab":format!("{:036x}", participant.id),
                }),
                json!({}),
            )
        };
        let alice_heartbeat = heartbeat(&alice).await;
        let bob_heartbeat = heartbeat(&bob).await;
        app.post(path)
            .acting_as(&bob)
            .json(&bob_heartbeat)
            .await
            .assert_ok();
        app.post(path)
            .acting_as(&alice)
            .json(&alice_heartbeat)
            .await
            .assert_ok()
            .assert_json_path("result.0.name", "Bob");
        for status in ["blocked", "external"] {
            membership(&app, &bob, status).await;
            call(
                &app,
                &alice,
                path,
                "discussion:searchMentions",
                mentions.clone(),
            )
            .await
            .assert_ok()
            .assert_json_path("result", json!([]));
            app.post(path)
                .acting_as(&alice)
                .json(&alice_heartbeat)
                .await
                .assert_ok()
                .assert_json_path("result", json!([]));
        }
        membership(&app, &alice, "blocked").await;
        call(&app, &alice, path, "discussion:searchMentions", mentions)
            .await
            .assert_not_found();
        app.post(path)
            .acting_as(&alice)
            .json(&alice_heartbeat)
            .await
            .assert_forbidden();
        Ok(())
    })
    .await
}

#[laravel::test]
async fn resource_audiences_follow_the_saved_subject_and_name_across_the_panel()
-> laravel::Result<()> {
    let app = resource_audience_app();
    app.scope(async || {
        let (alice, _) = resource_audience_users().await?;
        for url in [
            "/admin/override-presence",
            "/admin/override-discussion",
            "/admin/mismatched-user",
        ] {
            app.get(url).acting_as(&alice).await.assert_server_error();
        }
        for url in [
            "/admin/projects/other",
            "/admin/projects/create",
            "/missing/projects/activity",
        ] {
            let page = app
                .get(url)
                .acting_as(&alice)
                .await
                .assert_ok()
                .assert_inertia();
            let schema = page.prop("page.schema").unwrap();
            assert!(schema[1]["props"]["subscription"].is_null(), "{url}");
            assert!(schema[2]["props"]["subscription"].is_null(), "{url}");
            let sources = schema[0]["props"]["sources"].as_array().unwrap();
            if url.ends_with("/create") {
                assert_eq!(sources.len(), 0, "{url}");
            } else {
                assert_eq!(sources.len(), 1, "{url}");
                assert_eq!(sources[0]["key"], "explicit", "{url}");
                assert!(
                    schema[3]["props"]["subscription"]["scope"].is_string(),
                    "{url}"
                );
            }
        }
        for (status, key) in [("allowed", "discussion"), ("blocked", "private")] {
            membership(&app, &alice, status).await;
            for url in [
                "/admin/projects/activity",
                "/admin/outside",
                "/admin/archive/activity",
            ] {
                let page = app
                    .get(url)
                    .acting_as(&alice)
                    .await
                    .assert_ok()
                    .assert_inertia();
                let schema = page.prop("page.schema").unwrap();
                let sources = schema[0]["props"]["sources"].as_array().unwrap();
                assert_eq!(sources.len(), 2, "{url}");
                assert_eq!(sources[0]["key"], key, "{url}");
                assert_eq!(sources[1]["key"], "explicit", "{url}");
                assert_eq!(
                    schema[1]["props"]["subscription"]["scope"].is_string(),
                    key == "discussion",
                    "{url}"
                );
                assert_eq!(
                    schema[2]["props"]["subscription"]["scope"].is_string(),
                    key == "private",
                    "{url}"
                );
                assert!(
                    schema[3]["props"]["subscription"]["scope"].is_string(),
                    "{url}"
                );
            }
        }
        Ok(())
    })
    .await
}

#[laravel::test]
async fn the_center_finds_mentions_and_replies_without_notifications_and_rechecks_access() {
    let case: Value = serde_json::from_str(include_str!(
        "../../../conformance/collaboration-center.json"
    ))
    .unwrap();
    let (app, alice, bob) = setup().await;
    let url = "/quiet/projects";
    let scope = sources(&app, &alice, url).await[0]["props"]["scope"].clone();
    let options = call(
        &app,
        &alice,
        url,
        "discussion:searchMentions",
        json!({"scope":scope, "search":"Bob"}),
    )
    .await
    .assert_ok()
    .json();
    let question = call(&app, &alice, url, "discussion:post", json!({
        "scope":scope, "body":case["question"], "mentions":[{"search":"Bob", "key":options["result"][0]["key"]}]
    })).await.assert_ok().json()["result"].clone();
    call(
        &app,
        &alice,
        url,
        "discussion:post",
        json!({"scope":scope,"body":case["update"]}),
    )
    .await
    .assert_ok();
    let for_bob = async |tab: &str| center(&app, &bob, "/quiet/center", tab, 1).await;
    let unread = for_bob("unread").await;
    assert_eq!(unread["counts"], case["mentioned"]);
    assert_eq!(unread["items"][0]["preview"], case["update"]);
    let mentions = for_bob("mentions").await;
    assert_eq!(mentions["items"][0]["preview"], case["question"]);
    assert_eq!(
        mentions["items"][0]["url"],
        format!(
            "{url}#timeline=timeline&source=discussion&entry={}",
            question.as_str().unwrap()
        )
    );
    assert_eq!(mentions["items"][0]["read"], false);

    let scope = sources(&app, &bob, url).await[0]["props"]["scope"].clone();
    for (method, arguments) in [
        (
            "discussion:markRead",
            json!({"scope":scope,"ids":[question]}),
        ),
        ("discussion:follow", json!({"scope":scope,"following":true})),
        (
            "discussion:post",
            json!({"scope":scope,"body":case["reply"],"replyTo":question}),
        ),
    ] {
        call(&app, &bob, url, method, arguments).await.assert_ok();
    }
    let mentions = for_bob("mentions").await;
    assert_eq!(mentions["counts"], case["participating"]);
    assert_eq!(mentions["items"][0]["read"], true);
    assert_eq!(
        for_bob("following").await["items"][0]["preview"],
        case["reply"]
    );
    app.get("/quiet/center")
        .acting_as(&alice)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.type", "collaboration-center")
        .equals("page.schema.0.key", "collaborationCenter")
        .equals("page.schema.0.props.counts", case["author"].clone())
        .equals("page.schema.0.props.items.0.preview", case["reply"].clone())
        .equals("page.schema.0.props.items.0.read", false);
    app.assert_database_count("filament_notifications", 0).await;

    membership(&app, &bob, "blocked").await;
    assert_eq!(
        for_bob("mentions").await,
        json!({"counts":case["revoked"],"items":[]})
    );
}

#[laravel::test]
async fn the_center_skips_denied_page_origins_but_propagates_page_access_failures() {
    let (app, alice, mut bob) = setup().await;
    let details = "/quiet/projects/11";
    let scope = sources(&app, &alice, details).await[1]["props"]["scope"].clone();
    call(
        &app,
        &alice,
        details,
        "staff:post",
        json!({"scope":scope,"body":"Update"}),
    )
    .await
    .assert_ok();
    assert_eq!(
        center(&app, &bob, "/quiet/center", "unread", 1).await["counts"]["unread"],
        1
    );

    bob.membership = "restricted".to_owned();
    app.get(details).acting_as(&bob).await.assert_status(451);
    let denied = center(&app, &bob, "/quiet/center", "unread", 1).await;
    assert_eq!(denied["counts"]["unread"], 0);
    assert_eq!(denied["items"], json!([]));

    bob.membership = "failed".to_owned();
    app.post("/quiet/center")
        .acting_as(&bob)
        .json(common::call(
            "collaborationCenter",
            "getDiscussions",
            json!({"tab":"unread","page":1}),
            json!({}),
        ))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn the_center_preserves_message_origins_across_pages_and_omits_inaccessible_links() {
    let (app, alice, bob) = setup().await;
    let projects = "/quiet/projects";
    let details = "/quiet/projects/11";
    let scope = sources(&app, &alice, projects).await[1]["props"]["scope"].clone();
    let first = call(
        &app,
        &alice,
        projects,
        "staff:post",
        json!({"scope":scope,"body":"é".repeat(181)}),
    )
    .await
    .assert_ok()
    .json()["result"]
        .clone();
    for index in 1..=25 {
        call(
            &app,
            &alice,
            details,
            "staff:post",
            json!({"scope":scope, "body":format!("Update {index}")}),
        )
        .await
        .assert_ok();
    }
    app.assert_database_count("filament_discussion_origins", 2)
        .await;
    let unread = async |page| center(&app, &bob, "/quiet/center", "unread", page).await;
    let latest = unread(1).await;
    assert_eq!(latest["counts"]["unread"], 26);
    assert_eq!(latest["items"].as_array().unwrap().len(), 25);
    let item = &latest["items"][0];
    assert_eq!(item["title"], "Project details #11 · staff");
    assert_eq!(item["preview"], "Update 25");
    assert!(
        item["url"]
            .as_str()
            .unwrap()
            .starts_with("/quiet/projects/11#timeline=timeline&source=staff&entry=")
    );
    assert_eq!(item.as_object().unwrap().len(), 5);
    let older = unread(2).await;
    assert_eq!(older["items"].as_array().unwrap().len(), 1);
    assert_eq!(
        older["items"][0]["title"],
        "Projects · Record discussion · staff"
    );
    assert_eq!(
        older["items"][0]["preview"],
        format!("{}…", "é".repeat(180))
    );
    assert_eq!(
        older["items"][0]["url"],
        format!(
            "{projects}#timeline=timeline&source=staff&entry={}",
            first.as_str().unwrap()
        )
    );
    let joined = center(&app, &alice, "/quiet/center", "joined", 1).await;
    assert_eq!(joined["counts"]["joined"], 1);
    assert_eq!(joined["items"][0]["url"], item["url"]);
    membership(&app, &bob, "limited").await;
    let limited = unread(1).await;
    assert_eq!(limited["counts"]["unread"], 1);
    assert_eq!(limited["items"], older["items"]);

    app.scope(async || {
        db::table("projects")
            .filter(col("id").eq(11))
            .delete()
            .await
    })
    .await
    .unwrap();
    let missing = unread(1).await;
    assert_eq!(missing["counts"]["unread"], 0);
    assert_eq!(missing["items"], json!([]));
}

#[laravel::test]
async fn following_restores_legacy_posts_and_lists_empty_discussions_last_only_in_this_tenant()
-> laravel::Result<()> {
    let (app, alice, bob) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let scope = sources(&app, &alice, &url).await[0]["props"]["scope"].clone();
    call(
        &app,
        &alice,
        &url,
        "discussion:post",
        json!({"scope":scope,"body":"Legacy post"}),
    )
    .await
    .assert_ok();
    app.scope(async || {
        db::table("filament_discussion_messages")
            .update(values! { origin: None::<String> })
            .await?;
        db::table("filament_discussion_origins").delete().await
    })
    .await?;
    let north = methods(&app, &bob, "/app/north/center").await;
    assert_eq!(
        center(&app, &bob, &north, "unread", 1).await["counts"]["unread"],
        0
    );
    let url = methods(&app, &bob, "/app/north/projects").await;
    let timeline = sources(&app, &bob, &url).await;
    for (index, method) in [(0, "discussion:follow"), (2, "planning:follow")] {
        call(
            &app,
            &bob,
            &url,
            method,
            json!({"scope":timeline[index]["props"]["scope"],"following":true}),
        )
        .await
        .assert_ok();
    }
    let following = center(&app, &bob, &north, "following", 1).await;
    assert_eq!(
        following["counts"],
        json!({"joined":0,"following":2,"unread":1,"mentions":0})
    );
    assert_eq!(following["items"][0]["preview"], "Legacy post");
    assert_eq!(
        following["items"][1],
        json!({
            "title":"Projects · planning", "url":"/app/north/projects#timeline=timeline&source=planning",
            "preview":null,"occurredAt":null,"read":true
        })
    );
    let south = methods(&app, &bob, "/app/south/center").await;
    for url in [&south[..], "/quiet/center"] {
        assert_eq!(
            center(&app, &bob, url, "following", 1).await,
            json!({
                "counts":{"joined":0,"following":0,"unread":0,"mentions":0}, "items":[]
            })
        );
    }
    Ok(())
}

async fn inbox(app: &Application, user: &User, path: &str) -> Value {
    let page = app
        .get(path)
        .acting_as(user)
        .await
        .assert_ok()
        .assert_inertia();
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    let scope = page.prop("panel.databaseNotifications.scope").unwrap();
    let result = app
        .post(url)
        .acting_as(user)
        .json(common::call(
            "filament:databaseNotifications",
            "getNotifications",
            json!({"scope": scope}),
            json!({}),
        ))
        .await
        .assert_ok()
        .json()["result"]
        .clone();
    page.equals(
        "panel.databaseNotifications.unreadCount",
        result["unreadCount"].clone(),
    );
    result
}

#[laravel::test]
async fn the_center_and_notifications_rebind_a_form_timeline_with_its_current_fill_and_defaults() {
    let (app, alice, bob) = setup().await;
    for (user, method) in [(&bob, "discussion:follow"), (&alice, "discussion:post")] {
        let page = app
            .get("/app/north/planning")
            .acting_as(user)
            .await
            .assert_ok()
            .assert_inertia();
        let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let scope = page
            .prop("page.schema.0.schema.0.schema.1.props.sources.0.props.scope")
            .unwrap();
        app.post(url)
            .acting_as(user)
            .json(common::call(
                "project.timeline",
                method,
                json!({"scope":scope,"following":true,"body":"Schedule"}),
                json!({"status":"open"}),
            ))
            .await
            .assert_ok();
    }

    let path = "/app/north/center";
    let url = methods(&app, &bob, path).await;
    let unread = async || center(&app, &bob, &url, "unread", 1).await;
    assert_eq!(unread().await["items"][0]["preview"], "Schedule");
    assert_eq!(unread().await["items"][0]["title"], "Planning · Launch");
    assert_eq!(inbox(&app, &bob, path).await["unreadCount"], 1);
    membership(&app, &bob, "limited").await;
    app.get("/app/north/planning")
        .acting_as(&bob)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.1.hidden", true)
        .missing("page.schema.0.schema.0.schema.1.props.sources");
    assert_eq!(
        unread().await,
        json!({"counts":{"joined":0,"following":0,"unread":0,"mentions":0},"items":[]})
    );
    assert_eq!(inbox(&app, &bob, path).await["unreadCount"], 0);
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "each delivery check needs the posts made at the start"
)]
async fn posts_notify_authorized_followers_and_mentions_once_after_commit() -> laravel::Result<()> {
    let (app, alice, bob) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let bob_url = methods(&app, &bob, "/app/north/projects").await;
    let scope = sources(&app, &alice, &url).await[0]["props"]["scope"].clone();
    let bob_scope = sources(&app, &bob, &bob_url).await[0]["props"]["scope"].clone();
    for (user, path, token) in [(&alice, &url, &scope), (&bob, &bob_url, &bob_scope)] {
        call(
            &app,
            user,
            path,
            "discussion:follow",
            json!({"scope":token, "following":true}),
        )
        .await
        .assert_ok();
    }

    let message = json!({"scope":scope, "body":"Private question"});
    app.post(&url)
        .acting_as(&alice)
        .header("rollback", "1")
        .json(common::call(
            "timeline",
            "discussion:post",
            message.clone(),
            json!({}),
        ))
        .await
        .assert_status(409);
    app.assert_database_count("filament_discussion_messages", 0)
        .await;
    let options = call(
        &app,
        &alice,
        &url,
        "discussion:searchMentions",
        json!({"scope":scope, "search":"Bo"}),
    )
    .await
    .assert_ok()
    .json();
    let post = async |arguments| {
        call(&app, &alice, &url, "discussion:post", arguments)
            .await
            .assert_ok()
            .json()["result"]
            .clone()
    };
    let mut mention = message.clone();
    mention["mentions"] = json!([{"key": options["result"][0]["key"], "search":"Bo"}]);
    let id = post(mention.clone()).await;
    let rows = app
        .scope(async || {
            db::table("filament_notifications")
                .pluck::<String>("data")
                .await
        })
        .await?;
    assert_eq!(rows.len(), 1);
    assert!(!rows[0].contains("Private question"));
    let data: Value = serde_json::from_str(&rows[0])?;
    let reference = &data["reference"];
    assert_eq!(reference.as_object().unwrap().len(), 2);
    assert_eq!(reference["id"], id);
    assert_eq!(reference["scope"].as_str().unwrap().len(), 64);

    let mailbox = async || inbox(&app, &bob, "/app/north/other").await;
    let result = mailbox().await;
    assert_eq!(result["unreadCount"], 1);
    let content = &result["items"][0]["content"];
    assert_eq!(content["title"], "New discussion message");
    assert_eq!(
        content["body"]["html"],
        format!(
            "<a href=\"/app/north/projects#timeline=timeline&amp;source=discussion&amp;entry={}\">View message</a>",
            id.as_str().unwrap()
        )
    );
    assert_eq!(
        inbox(&app, &alice, "/app/north/other").await["unreadCount"],
        0
    );
    assert_eq!(
        inbox(&app, &bob, "/app/south/other").await["unreadCount"],
        0
    );

    let follow = async |following: bool| {
        call(
            &app,
            &bob,
            &bob_url,
            "discussion:follow",
            json!({"scope":bob_scope, "following":following}),
        )
        .await
        .assert_ok();
    };
    post(message.clone()).await;
    assert_eq!(mailbox().await["unreadCount"], 2);
    follow(false).await;
    post(message.clone()).await;
    app.assert_database_count("filament_notifications", 2).await;
    post(mention).await;
    assert_eq!(mailbox().await["unreadCount"], 3);
    follow(true).await;
    membership(&app, &bob, "blocked").await;
    let result = mailbox().await;
    assert_eq!(result["unreadCount"], 0);
    assert_eq!(result["items"], json!([]));
    post(message).await;
    app.assert_database_count("filament_notifications", 3).await;
    Ok(())
}

#[laravel::test]
async fn a_failing_follower_is_reported_without_failing_the_post_or_skipping_other_followers()
-> laravel::Result<()> {
    let (app, alice, bob) = setup().await;
    let carol = app
        .scope(async || {
            create!(User {
                name: "Carol",
                email: "carol@example.com",
                password: "password"
            })
            .await
        })
        .await?;
    let path = "/app/north/projects";
    for user in [&alice, &bob] {
        let url = methods(&app, user, path).await;
        let scope = sources(&app, user, &url).await[0]["props"]["scope"].clone();
        call(
            &app,
            user,
            &url,
            "discussion:follow",
            json!({"scope":scope, "following":true}),
        )
        .await
        .assert_ok();
    }
    membership(&app, &alice, "unavailable").await;
    let url = methods(&app, &carol, path).await;
    let scope = sources(&app, &carol, &url).await[0]["props"]["scope"].clone();
    call(
        &app,
        &carol,
        &url,
        "discussion:post",
        json!({"scope":scope, "body":"Launch"}),
    )
    .await
    .assert_ok()
    .assert_reported::<io::Error>();
    app.assert_database_count("filament_discussion_messages", 1)
        .await;
    app.assert_database_count("filament_notifications", 1).await;
    assert_eq!(inbox(&app, &bob, path).await["unreadCount"], 1);
    Ok(())
}

#[laravel::test]
async fn page_notifications_require_the_original_page_scope_and_a_surviving_message()
-> laravel::Result<()> {
    let (app, alice, mut bob) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let bob_url = methods(&app, &bob, "/app/north/projects").await;
    let scope = sources(&app, &alice, &url).await[2]["props"]["scope"].clone();
    let bob_scope = sources(&app, &bob, &bob_url).await[2]["props"]["scope"].clone();
    call(
        &app,
        &bob,
        &bob_url,
        "planning:follow",
        json!({"scope":bob_scope, "following":true}),
    )
    .await
    .assert_ok();
    app.post(&url)
        .acting_as(&alice)
        .json(json!({
            "component":"form.tasks.transient.timeline", "method":"planning:post",
            "arguments":{"scope":scope, "body":"From a repeater"}, "state":{"tasks":["transient"]}
        }))
        .await
        .assert_ok();
    assert_eq!(
        app.scope(async || db::table("filament_notifications").count().await)
            .await?,
        0
    );
    call(
        &app,
        &alice,
        &url,
        "planning:post",
        json!({"scope":scope, "body":"Launch"}),
    )
    .await
    .assert_ok();
    let membership = bob.membership.clone();
    bob.membership = "restricted".to_owned();
    assert_eq!(inbox(&app, &bob, "/app/north/edit").await["unreadCount"], 0);
    bob.membership = "failed".to_owned();
    app.get("/app/north/edit")
        .acting_as(&bob)
        .await
        .assert_status(422);
    bob.membership = membership;
    let mailbox = async || inbox(&app, &bob, "/app/north/edit").await;
    assert_eq!(mailbox().await["unreadCount"], 1);
    let center_url = methods(&app, &bob, "/app/north/center").await;
    let unread = center(&app, &bob, &center_url, "unread", 1).await;
    assert_eq!(unread["counts"]["unread"], 1);
    assert_eq!(unread["items"][0]["preview"], "Launch");
    let original = app
        .scope(async || {
            db::table("filament_notifications")
                .value::<String>("data")
                .await
        })
        .await?
        .unwrap();
    let mut changed: Value = serde_json::from_str(&original)?;
    changed["page"] = json!("edit");
    app.scope(async || {
        db::table("filament_notifications")
            .update(values! {data: changed.to_string()})
            .await
    })
    .await?;
    assert_eq!(mailbox().await["unreadCount"], 0);
    app.scope(async || {
        db::table("filament_notifications")
            .update(values! {data: original})
            .await?;
        db::table("filament_discussion_messages").delete().await
    })
    .await?;
    let result = mailbox().await;
    assert_eq!(result["unreadCount"], 0);
    assert_eq!(result["items"], json!([]));
    Ok(())
}

#[laravel::test]
async fn removing_mention_search_hides_and_disables_the_lookup() {
    let (app, alice, _) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let page = sources(&app, &alice, &url).await;
    assert_eq!(page[0]["props"]["mentionable"], true);
    assert_eq!(page[1]["props"]["mentionable"], false);
    call(
        &app,
        &alice,
        &url,
        "staff:searchMentions",
        json!({ "scope": page[1]["props"]["scope"], "search": "Bob" }),
    )
    .await
    .assert_forbidden();
}

#[laravel::test]
async fn resolving_an_empty_discussion_blocks_the_first_post_until_reopened() {
    let (app, alice, _) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let scope = sources(&app, &alice, &url).await[0]["props"]["scope"].clone();

    for resolved in [true, false] {
        call(
            &app,
            &alice,
            &url,
            "discussion:resolve",
            json!({ "scope": scope, "resolved": resolved }),
        )
        .await
        .assert_ok();
        let page = sources(&app, &alice, &url).await;
        assert_eq!(page[0]["props"]["resolved"], resolved);
        assert_eq!(page[0]["entries"], json!([]));
        call(
            &app,
            &alice,
            &url,
            "discussion:post",
            json!({ "scope": scope, "body": "First message" }),
        )
        .await
        .assert_status(if resolved { 409 } else { 200 });
    }
}

#[laravel::test]
async fn only_the_reader_follows_and_marks_the_reply_read() {
    let case: Value =
        serde_json::from_str(include_str!("../../../conformance/discussions.json")).unwrap();
    let (app, author, reader) = setup().await;
    membership(&app, &reader, "reader").await;
    let url = methods(&app, &author, "/app/north/projects").await;
    let scope = sources(&app, &author, &url).await[0]["props"]["scope"].clone();
    let first = call(
        &app,
        &author,
        &url,
        "discussion:post",
        json!({"scope":scope, "body":case["first"]}),
    )
    .await
    .assert_ok()
    .json()["result"]
        .clone();
    let reply = call(
        &app,
        &author,
        &url,
        "discussion:post",
        json!({"scope":scope, "body":case["reply"], "replyTo":first}),
    )
    .await
    .assert_ok()
    .json()["result"]
        .clone();
    let reader_url = methods(&app, &reader, "/app/north/projects").await;
    let reader_scope = sources(&app, &reader, &reader_url).await[0]["props"]["scope"].clone();
    assert_ne!(scope, reader_scope);
    call(
        &app,
        &reader,
        &reader_url,
        "discussion:markRead",
        json!({"scope":reader_scope, "ids":[reply]}),
    )
    .await
    .assert_ok();
    call(
        &app,
        &reader,
        &reader_url,
        "discussion:follow",
        json!({"scope":reader_scope, "following":true}),
    )
    .await
    .assert_ok();
    for (user, path, role) in [(&reader, &reader_url, "reader"), (&author, &url, "author")] {
        let source = &sources(&app, user, path).await[0];
        let entries = &source["entries"];
        assert_eq!(entries[0]["data"]["body"], case["reply"]);
        assert_eq!(entries[1]["data"]["body"], case["first"]);
        assert_eq!(entries[0]["data"]["replyTo"], first);
        assert_eq!(
            json!({"following":source["props"]["following"], "read":[entries[0]["data"]["read"],entries[1]["data"]["read"]]}),
            case[role]
        );
    }
    call(
        &app,
        &reader,
        &reader_url,
        "discussion:post",
        json!({"scope": reader_scope,"body":"Denied"}),
    )
    .await
    .assert_forbidden();
    call(
        &app,
        &reader,
        &reader_url,
        "discussion:resolve",
        json!({"scope":reader_scope, "resolved":true}),
    )
    .await
    .assert_forbidden();
    call(
        &app,
        &author,
        &url,
        "discussion:resolve",
        json!({"scope":scope, "resolved":true}),
    )
    .await
    .assert_ok();
    call(
        &app,
        &author,
        &url,
        "discussion:post",
        json!({"scope":scope, "body":"Late"}),
    )
    .await
    .assert_status(409);
}

#[laravel::test]
async fn stale_scopes_and_foreign_message_ids_cannot_cross_records_or_tenants() {
    let (app, alice, bob) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let original = sources(&app, &alice, &url).await;
    let scope = &original[0]["props"]["scope"];
    let id = call(
        &app,
        &alice,
        &url,
        "discussion:post",
        json!({"scope":scope, "body":"Question"}),
    )
    .await
    .assert_ok()
    .json()["result"]
        .clone();
    let edit = methods(&app, &alice, "/app/north/edit").await;
    let shared = sources(&app, &alice, &edit).await;
    assert_eq!(shared[0]["key"], "discussion");
    assert_eq!(shared[0]["entries"][0]["id"], id);
    assert_ne!(shared[2]["props"]["scope"], original[2]["props"]["scope"]);
    for path in ["/app/north/other", "/app/south/projects"] {
        let other = methods(&app, &alice, path).await;
        let page = call(
            &app,
            &alice,
            &other,
            "getTimeline",
            json!({"focus":{"source":"discussion","id":id}}),
        )
        .await
        .assert_ok()
        .json();
        let target = &page["result"]["sources"][0];
        assert_eq!(target["entries"], json!([]));
        call(
            &app,
            &alice,
            &other,
            "discussion:post",
            json!({"scope":scope, "body":"Stale"}),
        )
        .await
        .assert_not_found();
        call(
            &app,
            &alice,
            &other,
            "discussion:post",
            json!({"scope":target["props"]["scope"], "replyTo":id, "body":"Stale"}),
        )
        .await
        .assert_not_found();
    }
    let staff = &original[1]["props"]["scope"];
    call(
        &app,
        &alice,
        &url,
        "staff:post",
        json!({"scope":staff, "body":"Reply", "replyTo":id}),
    )
    .await
    .assert_forbidden();
    call(
        &app,
        &alice,
        &url,
        "staff:resolve",
        json!({"scope":staff, "resolved":true}),
    )
    .await
    .assert_forbidden();
    let bob_url = methods(&app, &bob, "/app/north/projects").await;
    assert_eq!(
        sources(&app, &bob, &bob_url).await[1]["props"]["resolvable"],
        true
    );
}

#[laravel::test]
async fn losing_panel_tenant_or_application_access_invalidates_mentions_and_stale_requests() {
    let (app, alice, bob) = setup().await;
    let url = methods(&app, &alice, "/app/north/projects").await;
    let bob_url = methods(&app, &bob, "/app/north/projects").await;
    let bob_scope = sources(&app, &bob, &bob_url).await[0]["props"]["scope"].clone();
    let scope = sources(&app, &alice, &url).await[0]["props"]["scope"].clone();
    let search = json!({"scope":scope,"search":"Bo"});
    let options = call(
        &app,
        &alice,
        &url,
        "discussion:searchMentions",
        search.clone(),
    )
    .await
    .assert_ok()
    .json();
    assert_eq!(options["result"][0]["name"], "Bob");
    let post = json!({"scope":scope,"body":"Check?", "mentions":[{"search":"Bo","key":options["result"][0]["key"]}]});
    call(&app, &alice, &url, "discussion:post", post.clone())
        .await
        .assert_ok();
    assert_eq!(
        sources(&app, &alice, &url).await[0]["entries"][0]["data"]["mentions"],
        json!(["Bob"])
    );
    for status in ["external", "south", "blocked"] {
        membership(&app, &bob, status).await;
        call(
            &app,
            &alice,
            &url,
            "discussion:searchMentions",
            search.clone(),
        )
        .await
        .assert_ok()
        .assert_json_path("result", json!([]));
        call(&app, &alice, &url, "discussion:post", post.clone())
            .await
            .assert_status(422);
        call(
            &app,
            &bob,
            &bob_url,
            "discussion:post",
            json!({"scope":bob_scope, "body":"Stale"}),
        )
        .await
        .assert_not_found();
        assert_eq!(
            sources(&app, &alice, &url).await[0]["entries"][0]["data"]["mentions"],
            json!([])
        );
    }
}

#[laravel::test]
async fn the_center_rebinds_a_parent_record_page_that_embeds_a_nested_table() -> laravel::Result<()>
{
    let ventures = Resource::<Venture, User>::new(Venture::query);
    let tasks = Resource::<VentureTask, User>::new(VentureTask::query)
        .parent_resource(ventures.as_parent().relationship(Venture::tasks))
        .table(|table| table.columns([TextColumn::new(VentureTask::id)]))
        .pages([("index", ListRecords::route("/"))]);
    let table = tasks.get_table();
    let ventures = ventures.pages([(
        "edit",
        EditRecord::route("/{record}/edit").content((
            Timeline::new().sources([Discussion::for_record::<Venture>()
                .authorize_using(|_, _: User| async { Ok(true) })]),
            table,
        )),
    )]);
    let app = user::configure([])
        .with_env("BCRYPT_ROUNDS", "4")
        .with_migrations(users())
        .with_migrations(tenancy())
        .with_migrations(discussions())
        .with_providers(move |providers| {
            providers.add(
                Panel::new("nested")
                    .login::<User>()
                    .can_access_panel(|_: &User| true)
                    .resources([ventures])
                    .resources([tasks])
                    .pages([Page::new("center").content([CollaborationCenter::new()])]),
            );
        })
        .create();
    app.scope(async || {
        db::table("projects")
            .insert(values! { id: 11, name: "Launch" })
            .await?;
        db::table("project_tasks")
            .insert(values! { id: 5, project_id: 11 })
            .await?;
        let alice = create!(User {
            name: "Alice",
            email: "alice@example.com",
            password: "password"
        })
        .await?;
        let bob = create!(User {
            name: "Bob",
            email: "bob@example.com",
            password: "password"
        })
        .await?;
        let page = "/nested/ventures/11/edit";
        let url = methods(&app, &alice, page).await;
        let records = app
            .post(&url)
            .acting_as(&alice)
            .json(common::call(
                "venture-tasks",
                "getRecords",
                json!({"page":1}),
                json!({}),
            ))
            .await
            .assert_ok()
            .json()["result"]["records"]
            .clone();
        assert_eq!(records[0]["key"], "5", "{records}");
        let scope = sources(&app, &alice, &url).await[0]["props"]["scope"].clone();
        call(
            &app,
            &alice,
            &url,
            "discussion:post",
            json!({"scope":scope,"body":"Update"}),
        )
        .await
        .assert_ok();
        let unread = center(&app, &bob, "/nested/center", "unread", 1).await;
        assert_eq!(unread["counts"]["unread"], 1, "{unread}");
        let link = unread["items"][0]["url"].as_str().unwrap_or_default();
        assert!(link.starts_with(page), "{unread}");
        Ok(())
    })
    .await
}
