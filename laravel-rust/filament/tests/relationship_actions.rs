//! Existing records linked and unlinked through registered parent actions.
#![cfg(feature = "database")]

mod common;

use std::future::ready;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use filament::actions::{
    Action, ActionApi, ActionFailed, AssociateAction, AttachAction, DetachAction, DissociateAction,
};
use filament::resources::Resource;
use filament::schemas::{Method, Modal};
use filament::{Color, Context, HasTenants, Page, Panel};
use laravel::db::{self, col, values};
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{BelongsTo, BelongsToMany, Changes, HasMany, Hooks, Users, model};
use laravel::testing::prelude::*;
use laravel::{auth, lang};
use serde_json::{Map, Value};

db::migrations!(fn migrations = "tests/fixtures/relationship_actions");

const PAGE: &str = "/admin/teams/1";

#[model]
#[derive(Default, auth::Authenticatable)]
struct Editor {
    id: u64,
    email: String,
    #[serde(skip)]
    password: Option<PasswordHash>,
    #[serde(skip)]
    remember_token: Option<auth::RememberToken>,
}

impl HasTenants<Team> for Editor {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Team>> {
        Team::query().get().await
    }

    fn can_access_tenant(&self, _: &Team) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(true))
    }
}

#[model]
struct Team {
    id: u64,
    name: String,
    #[belongs_to_many]
    members: BelongsToMany<User>,
    #[belongs_to_many(filter = col("team_user.role").eq("editor") & User::active.eq(true))]
    editors: BelongsToMany<User>,
    #[belongs_to_many(filter = col("team_user.role").ne("reader"))]
    non_readers: BelongsToMany<User>,
    #[has_many]
    tasks: HasMany<Task>,
}

#[model]
struct User {
    id: u64,
    name: String,
    active: bool,
    allowed: bool,
}

#[model(hooks)]
struct Task {
    id: u64,
    team_id: Option<u64>,
    parent_id: Option<u64>,
    title: String,
    #[belongs_to]
    team: BelongsTo<Option<Team>>,
    #[has_many(foreign_key = "parent_id")]
    subtasks: HasMany<Task>,
}

impl Hooks for Task {
    fn updating(&mut self, _: &Changes<Self>) -> impl Future<Output = laravel::Result<()>> {
        assert!(db::in_transaction().unwrap());
        ready(if self.title == "Blocked" {
            Err(ActionFailed.into())
        } else {
            Ok(())
        })
    }
}

fn fixture() -> Value {
    serde_json::from_str(include_str!(
        "../../../conformance/relationship-actions.json"
    ))
    .unwrap()
}

async fn seed() -> laravel::Result<()> {
    let case = fixture();
    db::table("teams")
        .insert([
            values! {id: 1, name: "Alpha"},
            values! {id: 2, name: "Beta"},
        ])
        .await?;
    for member in case["members"].as_array().unwrap() {
        db::table("users")
            .insert(values! {
                id: member["id"].as_u64().unwrap(),
                name: member["name"].as_str().unwrap(),
                active: member["active"].as_bool().unwrap(),
                allowed: member["allowed"].as_bool().unwrap()
            })
            .await?;
    }
    Team::find_or_fail(1)
        .await?
        .members()
        .attach(case["linked"].as_u64().unwrap())
        .await
}

fn editor() -> Editor {
    Editor {
        id: 1,
        ..Editor::default()
    }
}

fn teams() -> Resource<Team, Editor> {
    Resource::new(Team::query)
        .authorize_record_using(|editor: &Editor, _: &Team| editor.id == 1)
        .authorize_delete_using(|_: &Editor, _: &Team| false)
}

fn app(panel: Panel) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_migrations(migrations())
        .create()
}

fn page(teams: Resource<Team, Editor>, names: &[&str]) -> Application {
    let actions = names
        .iter()
        .map(|name| teams.action(name).unwrap())
        .collect::<Vec<_>>();
    app(Panel::new("admin")
        .resources([teams.pages([("view", Page::route("/{record}").content(actions))])]))
}

async fn can_attach(context: Context, user: User) -> laravel::Result<bool> {
    Ok(context
        .request()
        .user::<Editor>()
        .await?
        .is_some_and(|editor| editor.id == 1)
        && context
            .subject::<Team>()?
            .is_some_and(|team| team.name == "Alpha")
        && user.allowed)
}

fn attach() -> AttachAction<Team, User> {
    let limit = u32::try_from(fixture()["limit"].as_u64().unwrap()).unwrap();
    AttachAction::new()
        .relationship(Team::members, User::name)
        .authorize_option_using(can_attach)
        .record_select_options_query(|_, query, _| async move {
            Ok(query.filter(User::active.eq(true)))
        })
        .record_select(move |select| select.options_limit(limit))
        .multiple(true)
        .preload_record_select(true)
}

async fn send(app: &Application, request: Value) -> Value {
    app.post(PAGE)
        .acting_as(&editor())
        .json(request)
        .await
        .assert_ok()
        .json()
}

fn options(name: &str, page: usize, search: &Value) -> Value {
    let request = common::call(
        "form.recordId",
        "optionsPage",
        json!({"page":page,"search":search}),
        json!({}),
    );
    common::call(
        name,
        "readSurface",
        json!({"surface":"modal","key":"modal","request":request}),
        json!({}),
    )
}

fn submit(name: &str, keys: Value) -> Value {
    let state = Map::from_iter([("recordId".to_owned(), keys)]);
    let request = common::call("form", "submit", json!({}), Value::Object(state));
    common::call(
        name,
        "applySurface",
        json!({"surface":"modal","key":"modal","request":request}),
        json!({}),
    )
}

#[middleware]
async fn set_locale(request: Request, next: Next) -> laravel::Result<Response> {
    if let Some(locale) = request.header("x-locale") {
        lang::set_locale(locale);
    }
    Ok(next.run(request).await)
}

#[laravel::test]
async fn shared_relationship_actions_resolve_translations_for_each_request() {
    let detach = DetachAction::new()
        .relationship(Team::members, User::name)
        .authorize_option_using(can_attach);
    let teams = teams().actions([&attach(), &detach]);
    let view = Page::route("/{record}").content([
        teams.action("attach").unwrap(),
        teams.action("detach").unwrap(),
    ]);
    let app = app(Panel::new("admin")
        .middleware(set_locale)
        .resources([teams.pages([("view", view)])]));
    app.scope(async || {
        seed().await?;
        for (locale, label, success) in [("ar", "إرفاق", "تم الإرفاق"), ("en", "Attach", "Attached")]
        {
            app.get(PAGE)
                .acting_as(&editor())
                .header("x-locale", locale)
                .await
                .assert_ok()
                .assert_inertia()
                .equals("page.schema.0.props.label", label)
                .equals("page.schema.0.props.color", "gray")
                .equals("page.schema.0.props.successNotificationTitle", success)
                .equals(
                    "page.schema.0.surfaces.modal.props.heading",
                    format!("{label} Member"),
                );
        }
        let arabic = async |request| {
            app.post(PAGE)
                .acting_as(&editor())
                .header("x-locale", "ar")
                .json(request)
                .await
                .assert_ok()
                .json()
        };
        let opened = arabic(common::call(
            "attach",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        ))
        .await;
        assert!(opened.to_string().contains("إرفاق وبدء إرفاق المزيد"));
        let invalid = arabic(submit("attach", json!(["2"]))).await;
        assert_eq!(
            invalid["result"]["errors"]["recordId"],
            "الخيار المحدد غير صالح."
        );
        let stale = arabic(submit("detach", json!("5"))).await;
        assert_eq!(
            stale["result"]["errors"]["recordId"],
            "لم يعد هذا السجل مرتبطًا."
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn the_modal_pages_authorized_choices_and_rechecks_every_selection_before_writing() {
    let case = fixture();
    let app = page(teams().actions([&attach()]), &["attach"]);
    app.scope(async || {
        seed().await?;
        app.get(PAGE)
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia()
            .equals(
                "page.schema.0.surfaces.modal.props.heading",
                &case["heading"],
            )
            .equals(
                "page.schema.0.surfaces.modal.props.submitActionLabel",
                &case["submit"],
            );
        let opened = send(
            &app,
            common::call(
                "attach",
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({}),
            ),
        )
        .await;
        let form = &opened["result"]["schema"][0];
        assert_eq!(form["type"], "form");
        let field = &form["schema"][0];
        assert_eq!(field["type"], "select", "{opened}");
        assert_eq!(field["key"], "form.recordId");
        assert_eq!(field["props"]["label"], case["field"]);
        assert_eq!(field["props"]["hiddenLabel"], true);
        assert_eq!(field["props"]["required"], true);
        assert_eq!(field["props"]["multiple"], true);
        assert_eq!(field["props"]["searchable"], true);
        assert_eq!(field["props"]["searchesPages"], true);
        let footer = &opened["result"]["schema"][1]["schema"];
        assert_eq!(footer[0]["props"]["modalLabel"], "submit");
        assert_eq!(footer[0]["props"]["color"], case["submitColor"]);
        assert_eq!(footer[1]["key"], "footer.attachAnother");
        assert_ne!(footer[1]["hidden"], true);
        assert_eq!(footer[1]["props"]["label"], case["another"]);
        assert_eq!(footer[1]["props"]["color"], "gray");
        for (index, keys) in case["pages"].as_array().unwrap().iter().enumerate() {
            let search = if index == 0 {
                &Value::Null
            } else {
                &case["search"]
            };
            let response = send(&app, options("attach", index + 1, search)).await;
            let items = response["result"]["result"]["options"].as_array().unwrap();
            assert_eq!(
                json!(items.iter().map(|item| &item["value"]).collect::<Vec<_>>()),
                *keys
            );
        }
        let mut submit = submit("attach", case["valid"].clone());
        submit["arguments"]["request"]["arguments"] = json!({"another":true});
        let mut revoked = User::find_or_fail(5).await?;
        revoked.update().allowed(false).await?;
        let denied = send(&app, submit.clone()).await;
        assert!(
            denied["result"]["errors"]["recordId"].is_string(),
            "{denied}"
        );
        assert_eq!(db::table("team_user").count().await?, 1);
        revoked.update().allowed(true).await?;
        send(&app, submit).await;
        assert_eq!(db::table("team_user").count().await?, 3);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn only_a_fixed_gray_link_trigger_defaults_the_submit_button_to_primary() {
    let associate = AssociateAction::new()
        .relationship(Team::tasks, Task::title)
        .authorize_option_using(|_, _| async { Ok(true) });
    let teams = teams().actions([&associate]);
    let button = teams.action("associate").unwrap();
    let buttons = [
        button.clone(),
        button.clone().key("custom").color(Color::Success),
        button
            .key("dynamic")
            .color(|_: Context| async { Ok(Color::Gray) }),
    ];
    let view = Page::route("/{record}").content(buttons);
    let app = app(Panel::new("admin").resources([teams.pages([("view", view)])]));
    app.scope(async || {
        seed().await?;
        app.get(PAGE)
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.schema.0.props.color", "gray")
            .equals("page.schema.1.props.color", "success")
            .equals("page.schema.2.props.color", "gray");
        for name in ["associate", "custom", "dynamic"] {
            let opened = send(
                &app,
                common::call(
                    name,
                    "prepareSurface",
                    json!({"surface":"modal"}),
                    json!({}),
                ),
            )
            .await;
            let submit = &opened["result"]["schema"][1]["schema"][0]["props"];
            assert_eq!(submit["modalLabel"], "submit");
            if name == "associate" {
                assert_eq!(submit["color"], "primary");
            } else {
                assert!(submit.get("color").is_none(), "{submit}");
            }
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn direct_calls_and_the_api_reject_ineligible_keys_and_preserve_existing_links() {
    let revoke = Arc::new(AtomicBool::new(false));
    let pending = Arc::clone(&revoke);
    let attach = attach().api(true).before(move |_| {
        let revoke = pending.load(Ordering::Relaxed);
        async move {
            assert!(db::in_transaction()?);
            if revoke {
                User::find_or_fail(5).await?.update().allowed(false).await?;
            }
            Ok(())
        }
    });
    let teams = teams().api(true).actions([&attach]);
    let button = teams.action("attach").unwrap();
    let teams = Arc::new(teams.pages([("view", Page::route("/{record}").content([button]))]));
    let app = app(Panel::new("admin").resources([Arc::clone(&teams)]));
    app.scope(async || {
        seed().await?;
        let case = fixture();
        let api = async |keys: &Value| {
            app.post("/api/admin/teams/1/actions/attach")
                .acting_as(&editor())
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":{"input":{"recordId":keys}}}).to_string())
                .await
        };
        let direct = async |keys: &Value| {
            let data = Map::from_iter([("recordId".to_owned(), keys.clone())]);
            attach.run(&teams, &editor(), 1, data).await
        };
        for keys in case["invalid"].as_array().unwrap() {
            assert_eq!(direct(keys).await.unwrap_err().status(), 422);
            api(keys).await.assert_status(422);
        }
        revoke.store(true, Ordering::Relaxed);
        let denied = send(&app, submit("attach", case["valid"].clone())).await;
        assert!(
            denied["result"]["errors"]["recordId"].is_string(),
            "{denied}"
        );
        api(&case["valid"]).await.assert_status(422);
        assert_eq!(direct(&case["valid"]).await.unwrap_err().status(), 422);
        assert!(User::find_or_fail(5).await?.allowed);
        assert_eq!(db::table("team_user").count().await?, 1);
        revoke.store(false, Ordering::Relaxed);
        api(&json!(["4"])).await.assert_ok();
        assert!(direct(&json!(["5"])).await?);
        assert_eq!(db::table("team_user").count().await?, 3);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn reported_feedback_survives_after_hooks_and_api_projection_without_rejecting_writes() {
    let attach = attach()
        .using(|context, _| async move { context.failure("Not saved") })
        .api(true);
    let projected = attach
        .clone()
        .key("projected")
        .after(|context| async move { context.unknown("Check the link") })
        .api(ActionApi::new().result_using(|_, completed: &bool| Ok(json!(completed))));
    let linked = attach
        .clone()
        .key("linked")
        .without_using()
        .after(|context| async move { context.partial_success("Email not sent") });
    let teams = teams().api(true).actions([&attach, &projected, &linked]);
    let buttons = [
        teams.action("projected").unwrap(),
        teams.action("linked").unwrap(),
    ];
    let teams = Arc::new(teams.pages([("view", Page::route("/{record}").content(buttons))]));
    let app = app(Panel::new("admin").resources([Arc::clone(&teams)]));
    app.scope(async || {
        seed().await?;
        let data = Map::from_iter([("recordId".to_owned(), json!(["4"]))]);
        assert!(!projected.run(&teams, &editor(), 1, data.clone()).await?);
        let api = async |name: &str| {
            app.post(format!("/api/admin/teams/1/actions/{name}"))
                .acting_as(&editor())
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":{"input":data}}).to_string())
                .await
                .assert_ok()
                .json()
        };
        assert_eq!(
            api("attach").await["meta"],
            json!({"outcome":"failure","message":"Not saved"})
        );
        assert_eq!(
            api("projected").await["meta"],
            json!({"outcome":"unknown","message":"Check the link","result":false})
        );
        let modal = send(&app, submit("projected", json!(["4"]))).await;
        assert_eq!(modal["result"]["outcome"], "unknown", "{modal}");
        assert_eq!(modal["result"]["message"], "Check the link");
        let partial = send(&app, submit("linked", json!(["5"]))).await;
        assert_eq!(partial["result"]["outcome"], "partialSuccess", "{partial}");
        assert_eq!(partial["result"]["message"], "Email not sent");
        assert_eq!(
            api("linked").await["meta"],
            json!({"outcome":"partialSuccess","message":"Email not sent"})
        );
        assert_eq!(db::table("team_user").count().await?, 3);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_distinct_joined_option_window_limits_search_and_locked_selection() {
    let attach = attach()
        .multiple(false)
        .modal(Modal::new().submit_action(|action: Action| action.color(Color::Success)))
        .record_select_options_query(|_, query, _| async move {
            Ok(query
                .left_join("team_user", col("team_user.user_id").eq(User::id))
                .filter(User::active.eq(true))
                .distinct()
                .offset(1)
                .limit(1))
        });
    let app = page(teams().actions([&attach]), &["attach"]);
    app.scope(async || {
        seed().await?;
        let opened = send(
            &app,
            common::call(
                "attach",
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({}),
            ),
        )
        .await;
        assert_eq!(
            opened["result"]["schema"][1]["schema"][0]["props"]["color"],
            "success"
        );
        let matches = send(&app, options("attach", 1, &json!("a"))).await;
        assert_eq!(matches["result"]["result"]["options"][0]["value"], "4");
        let denied = send(&app, submit("attach", json!("5"))).await;
        assert!(
            denied["result"]["errors"]["recordId"].is_string(),
            "{denied}"
        );
        send(&app, submit("attach", json!("4"))).await;
        assert_eq!(
            db::table("team_user")
                .filter(col("user_id").eq(4))
                .count()
                .await?,
            1
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn custom_pickers_reject_disabled_keys_and_a_custom_write_can_veto_the_batch() {
    let attach = AttachAction::new()
        .relationship(Team::members, User::name)
        .authorize_option_using(can_attach)
        .multiple(|_: Context| async { Ok(true) })
        .record_select_search_columns(|_: Context| async { Ok([User::name]) })
        .record_title(|_, user: User| async move { Ok(format!("Member {}", user.name)) })
        .record_select(|select| {
            select.disable_option_when(|_, _, label| async move { Ok(label == "Member Cam") })
        })
        .using(|context, user| async move {
            assert!(db::in_transaction()?);
            context
                .subject::<Team>()?
                .unwrap()
                .members()
                .attach(user.id)
                .await?;
            Ok(user.id != 5)
        });
    let picker = attach.get_record_select();
    let attach = attach.schema([picker]);
    let app = page(teams().actions([&attach]), &["attach"]);
    app.scope(async || {
        seed().await?;
        let matches = send(&app, options("attach", 1, &json!("Cam"))).await;
        assert_eq!(
            matches["result"]["result"]["options"][0]["label"],
            "Member Cam"
        );
        let denied = send(&app, submit("attach", json!(["3"]))).await;
        assert!(
            denied["result"]["errors"]["recordId"].is_string(),
            "{denied}"
        );
        let rejected = send(&app, submit("attach", json!(["4", "5"]))).await;
        assert_eq!(rejected["result"]["outcome"], "failure", "{rejected}");
        assert_eq!(db::table("team_user").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn duplicates_are_addressed_by_join_row_and_unlinking_has_its_own_policy() {
    let attach = attach().multiple(false).allow_duplicates(true);
    let detach = DetachAction::new()
        .relationship(Team::members, "name")
        .authorize_option_using(|_, user| async move { Ok(user.id == 1) })
        .allow_duplicates(true);
    let app = page(teams().actions([&attach, &detach]), &["attach", "detach"]);
    app.scope(async || {
        seed().await?;
        send(&app, submit("attach", json!("1"))).await;
        Team::find_or_fail(2).await?.members().attach(1).await?;
        Team::find_or_fail(1).await?.members().attach(4).await?;
        let ids = db::table("team_user")
            .order_by(col("id").asc())
            .pluck::<u64>("id")
            .await?;
        assert_eq!(ids.len(), 4);
        let response = send(&app, options("detach", 1, &json!("Ada"))).await;
        let items = &response["result"]["result"]["options"];
        assert_eq!(items[0]["label"], format!("Ada #{}", ids[0]), "{response}");
        assert_eq!(items[1]["label"], format!("Ada #{}", ids[1]));
        assert_eq!(items[1]["value"], ids[1].to_string());
        send(&app, submit("detach", json!(ids[1].to_string()))).await;
        for key in &ids[1..] {
            let stale = send(&app, submit("detach", json!(key.to_string()))).await;
            assert_eq!(
                stale["result"]["errors"]["recordId"],
                fixture()["stale"],
                "{stale}"
            );
        }
        assert_eq!(db::table("team_user").count().await?, 3);
        assert_eq!(User::find_or_fail(1).await?.name, "Ada");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn an_unsupported_pivot_filter_cannot_create_an_out_of_scope_link() {
    let attach = AttachAction::new()
        .relationship(Team::non_readers, User::name)
        .authorize_option_using(can_attach);
    let teams = teams().actions([&attach]);
    let app = app(Panel::new("admin"));
    app.scope(async || {
        seed().await?;
        let input = Map::from_iter([("recordId".to_owned(), json!("4"))]);
        let error = attach.run(&teams, &editor(), 1, input).await.unwrap_err();
        assert!(error.to_string().contains("attach scope"), "{error}");
        assert_eq!(db::table("team_user").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn filtered_links_with_identical_keys_are_independent() {
    let attach = AttachAction::new()
        .relationship(Team::editors, User::name)
        .authorize_option_using(can_attach);
    let detach = DetachAction::new()
        .relationship(Team::editors, User::name)
        .authorize_option_using(can_attach);
    let app = page(teams().actions([&attach, &detach]), &["attach", "detach"]);
    app.scope(async || {
        seed().await?;
        let matches = send(&app, options("attach", 1, &json!("Cam"))).await;
        assert_eq!(matches["result"]["result"]["options"], json!([]));
        let denied = send(&app, submit("attach", json!("3"))).await;
        assert!(denied["result"]["errors"]["recordId"].is_string());
        send(&app, submit("attach", json!("1"))).await;
        assert_eq!(db::table("team_user").count().await?, 2);
        assert_eq!(
            Team::find_or_fail(1)
                .await?
                .editors()
                .query()
                .count()
                .await?,
            1
        );
        send(&app, submit("detach", json!("1"))).await;
        assert_eq!(db::table("team_user").count().await?, 1);
        assert_eq!(
            db::table("team_user")
                .value::<String>("role")
                .await?
                .as_deref(),
            Some("reader")
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn an_association_veto_rolls_back_the_move_and_dissociation_preserves_the_task() {
    let associate = AssociateAction::new()
        .relationship(Team::tasks, Task::title)
        .authorize_option_using(|_, _| async { Ok(true) })
        .multiple(true)
        .associate_another(false);
    let dissociate = DissociateAction::new()
        .relationship(Team::tasks, Task::title)
        .authorize_option_using(|_, task| async move { Ok(task.title == "Move") });
    let app = page(
        teams().actions([&associate, &dissociate]),
        &["associate", "dissociate"],
    );
    app.scope(async || {
        seed().await?;
        db::table("tasks")
            .insert(values! {id: 1, title: "Move", team_id: 2})
            .await?;
        db::table("tasks")
            .insert(values! {id: 2, title: "Blocked"})
            .await?;
        let mut another = submit("associate", json!(["1"]));
        another["arguments"]["request"]["arguments"] = json!({"another":true});
        app.post(PAGE)
            .acting_as(&editor())
            .json(another)
            .await
            .assert_forbidden();
        let rejected = send(&app, submit("associate", json!(["1", "2"]))).await;
        assert_eq!(rejected["result"]["outcome"], "failure", "{rejected}");
        assert_eq!(Task::find_or_fail(1).await?.team_id, Some(2));
        send(&app, submit("associate", json!(["1"]))).await;
        assert_eq!(Task::find_or_fail(1).await?.team_id, Some(1));
        send(&app, submit("dissociate", json!("1"))).await;
        assert_eq!(Task::find_or_fail(1).await?.team_id, None);
        let stale = send(&app, submit("dissociate", json!("1"))).await;
        assert_eq!(stale["result"]["errors"]["recordId"], fixture()["stale"]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn writes_cannot_remove_tenant_ownership_of_the_parent_or_any_selected_record() {
    let dissociate = DissociateAction::new()
        .relationship(Team::tasks, Task::title)
        .authorize_option_using(|_, _| async { Ok(true) });
    let teams = teams().actions([&dissociate]);
    let team = Page::route("/{record}").content([teams.action("dissociate").unwrap()]);
    let associate = AssociateAction::new()
        .relationship(Task::subtasks, Task::title)
        .authorize_option_using(|_, _| async { Ok(true) })
        .record_select_options_query(|_, _, _| async { Ok(Task::query()) })
        .after(|context| async move {
            let mut parent = (*context.subject::<Task>()?.unwrap()).clone();
            parent.update().team_id(2).await
        });
    let tasks = Resource::<_, Editor>::new(Task::query).actions([&associate]);
    let task = Page::route("/{record}").content([tasks.action("associate").unwrap()]);
    let tasks = Arc::new(tasks.pages([("view", task)]));
    let owner = Arc::clone(&tasks);
    let action = associate.clone();
    let direct =
        Action::new("assign").action(Method::write(move |context, data: Map<String, Value>| {
            let owner = Arc::clone(&owner);
            let action = action.clone();
            async move {
                let editor = context.request().user::<Editor>().await?.unwrap();
                action.run(&owner, &editor, 11, data).await
            }
        }));
    let panel = Panel::new("app")
        .can_access_panel::<Editor>(true)
        .tenant::<Team>()
        .scope_model_to_tenant::<Task>()
        .resources([teams.pages([("view", team)])])
        .resources([Arc::clone(&tasks)])
        .pages([Page::new("assign").content([direct])]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let case: Value = serde_json::from_str(include_str!("../../../conformance/tenancy.json"))?;
        for project in case["projects"].as_array().unwrap() {
            db::table("tasks").insert(values! {
                id: project["id"].as_u64().unwrap(), team_id: project["organization_id"].as_u64().unwrap(), title: "Open"
            }).await?;
        }
        let methods_url = async |path: &str| {
            app.get(path).acting_as(&editor()).await.assert_ok().assert_inertia()
                .prop("page.methodsUrl").unwrap().as_str().unwrap().to_owned()
        };
        let input = Map::from_iter([("recordId".to_owned(), json!("13"))]);
        assert_eq!(associate.run(&tasks, &editor(), 11, input).await.unwrap_err().status(), 403);
        let direct_url = methods_url("/app/1/assign").await;
        app.post(&direct_url).acting_as(&editor()).json(common::call(
            "assign", "action", json!({"recordId":"12"}), json!({})
        )).await.assert_status(422);
        let team_url = methods_url("/app/1/teams/1").await;
        app.post(&team_url).acting_as(&editor()).json(submit("dissociate", json!("11"))).await.assert_not_found();
        assert_eq!(Task::find_or_fail(11).await?.team_id, Some(1));
        let task_url = methods_url("/app/1/tasks/11").await;
        let response = app.post(&task_url).acting_as(&editor()).json(submit("associate", json!("12"))).await;
        assert!(response.assert_ok().json()["result"]["errors"]["recordId"].is_string());
        app.post(&task_url).acting_as(&editor()).json(submit("associate", json!("13"))).await.assert_not_found();
        assert_eq!(Task::find_or_fail(11).await?.team_id, Some(1));
        assert_eq!(Task::find_or_fail(13).await?.parent_id, None);
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}
