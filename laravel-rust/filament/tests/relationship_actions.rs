//! Existing records linked and unlinked through registered parent actions.
#![cfg(feature = "database")]

use crate::common;

use std::future::ready;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use filament::actions::{
    Action, ActionApi, ActionFailed, ActionReceipts, AssociateAction, AttachAction, CreateAction,
    DeleteAction, DetachAction, DissociateAction, EditAction, ViewAction,
};
use filament::forms::{Select, SelectOption, TextInput};
use filament::resources::pages::{CreateRecord, EditRecord, ListRecords};
use filament::resources::{RecordList, Resource};
use filament::schemas::{Method, Modal, Section};
use filament::tables::{Table, TextColumn};
use filament::{Attribute, Attributes, Color, Context, HasTenants, Page, Panel, Schema, Subject};
use laravel::auth::Access;
use laravel::db::{self, DatabaseError, col, values};
use laravel::hash::PasswordHash;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{BelongsTo, BelongsToMany, Changes, HasMany, Hooks, Users, join_row, model};
use laravel::testing::prelude::*;
use laravel::validation::Rule;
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
    members: BelongsToMany<User, Membership>,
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

#[join_row(table = "team_user")]
struct Membership {
    #[default]
    role: String,
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum MembershipAttribute {
    Role,
    PrivateRole,
    LockedRole,
    Team,
    Member,
    Id,
    Picker,
    Nested,
    Undeclared,
}

impl Attributes for MembershipAttribute {
    fn attribute(self) -> Attribute {
        match self {
            Self::Role => Attribute::new("role")
                .rules([Rule::required()])
                .options([
                    SelectOption::new("manager", "Manager"),
                    SelectOption::new("contributor", "Contributor"),
                    SelectOption::new("owner", "Owner").disabled(true),
                ])
                .authorize_view(|context: Context| async move {
                    let team = context.subject::<Team>()?.unwrap();
                    Ok(Access::from(
                        team.id != 1 || context.get("restricted") != "view",
                    ))
                })
                .authorize_update(|context: Context| async move {
                    let team = context.subject::<Team>()?.unwrap();
                    Ok(if team.id == 1 && context.get("restricted") == "update" {
                        Access::deny("Role locked.")
                    } else {
                        Access::allow()
                    })
                }),
            Self::PrivateRole => Attribute::new("role")
                .options([("manager", "Manager")])
                .authorize_view(Access::deny("Role hidden."))
                .authorize_update(Access::allow()),
            Self::LockedRole => Attribute::new("role")
                .options([("manager", "Manager")])
                .authorize_update(Access::from(false)),
            Self::Team => Attribute::new("TEAM_ID"),
            Self::Member => Attribute::new("user_id"),
            Self::Id => Attribute::new("id"),
            Self::Picker => Attribute::new("recordId"),
            Self::Nested => Attribute::new("role.value"),
            Self::Undeclared => Attribute::new("title"),
        }
    }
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
    // PostgreSQL doesn't advance its sequence past these explicit fixture keys.
    let connection = db::default_connection()?;
    if connection.driver() == db::Driver::Postgres {
        connection
            .query("SELECT setval(pg_get_serial_sequence('teams', 'id'), 2)")
            .statement()
            .await?;
    }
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
async fn standalone_actions_use_the_saved_owner_and_recheck_child_membership() {
    let run = Action::new("run").action(Method::write(|context, _: Value| async move {
        let team = Team::find_or_fail(1).await?;
        let input = |title: &str| Map::from_iter([("title".to_owned(), json!(title))]);
        let create = CreateAction::<Task>::new().schema([TextInput::new(Task::title)]);
        let denied = create
            .clone()
            .authorize(false)
            .run_standalone(&context, input("Denied"))
            .await;
        assert_eq!(denied.unwrap_err().status(), 403);
        assert!(
            create
                .clone()
                .retryable(true)
                .run_standalone(&context, input("Unregistered"))
                .await
                .is_err()
        );
        assert_eq!(Task::query().count().await?, 0);
        let task = create
            .relationship(Team::tasks, team.clone())
            .run_standalone(&context, input("Draft"))
            .await?;
        assert_eq!(task.team_id, Some(1));
        let edit = EditAction::new()
            .record(task.clone())
            .schema([TextInput::new(Task::title)]);
        let denied = edit
            .clone()
            .authorize(false)
            .run_standalone(&context, input("Denied"))
            .await;
        assert_eq!(denied.unwrap_err().status(), 403);
        let wrong = edit
            .clone()
            .relationship(Team::tasks, Team::find_or_fail(2).await?)
            .run_standalone(&context, input("Wrong"))
            .await;
        assert_eq!(wrong.unwrap_err().status(), 404);
        let saved = edit
            .relationship(Team::tasks, |_| async { Team::find_or_fail(1).await })
            .run_standalone(&context, input("Saved"))
            .await?;
        assert_eq!(saved.title, "Saved");
        let delete = DeleteAction::<_, Editor>::new().record(task);
        let denied = delete
            .clone()
            .authorize(false)
            .run_standalone(&context)
            .await;
        assert_eq!(denied.unwrap_err().status(), 403);
        delete
            .relationship(Team::tasks, team.clone())
            .run_standalone(&context)
            .await?;
        assert_eq!(Task::query().count().await?, 0);
        Ok(())
    }));
    let app = app(Panel::new("admin").pages([Page::new("direct").content([run])]));
    app.scope(seed).await.unwrap();
    app.post("/admin/direct")
        .acting_as(&editor())
        .json(common::call("run", "action", json!({}), json!({})))
        .await
        .assert_ok();
}

#[laravel::test]
async fn standalone_actions_view_the_owner_and_change_only_authorized_links() {
    let run = Action::new("run").action(Method::write(|context, _: Value| async move {
        let team = Team::find_or_fail(1).await?;
        let keys = |ids| Map::from_iter([("recordId".to_owned(), ids)]);
        let denied = Box::pin(
            attach()
                .authorize(false)
                .record(team.clone())
                .run_standalone::<Editor>(&context, keys(json!(["4"]))),
        )
        .await;
        assert_eq!(denied.unwrap_err().status(), 403);
        let denied = Box::pin(
            attach()
                .record(team.clone())
                .run_standalone::<Editor>(&context, keys(json!(["2"]))),
        )
        .await;
        assert_eq!(denied.unwrap_err().status(), 422);
        Box::pin(
            attach()
                .record(team.clone())
                .run_standalone::<Editor>(&context, keys(json!(["4"]))),
        )
        .await?;
        assert_eq!(team.members().query().count().await?, 2);
        Box::pin(
            DetachAction::new()
                .relationship(Team::members, User::name)
                .authorize_option_using(can_attach)
                .record(team.clone())
                .run_standalone::<Editor>(&context, keys(json!("4"))),
        )
        .await?;
        assert_eq!(team.members().query().count().await?, 1);
        Ok(())
    }));
    let view = ViewAction::new()
        .record(|_| async { Team::find_or_fail(1).await })
        .schema([TextInput::new(Team::name)]);
    let app = app(Panel::new("admin").pages([Page::new("direct").content((run, view))]));
    app.scope(async || {
        seed().await?;
        let send = async |request: Value| {
            app.post("/admin/direct")
                .acting_as(&editor())
                .json(request)
                .await
        };
        let view = common::call(
            "view",
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        );
        assert!(
            send(view)
                .await
                .assert_ok()
                .json()
                .to_string()
                .contains("Alpha")
        );
        send(common::call("run", "action", json!({}), json!({})))
            .await
            .assert_ok();
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn relationship_actions_accept_a_query_row_or_an_explicit_owner_without_a_resource() {
    let table = Table::new()
        .query(|_: Context| async { Ok(Team::query().filter(Team::id.eq(1_u64))) })
        .columns([TextColumn::new(Team::name)])
        .record_actions([attach().before(|_| async {
            assert!(db::in_transaction()?);
            Ok(())
        })]);
    let detach = DetachAction::new()
        .relationship(Team::members, User::name)
        .authorize_option_using(can_attach)
        .record(|_| async { Team::find_or_fail(1).await });
    let app = app(Panel::new("admin").pages([Page::new("plain").content((table, detach))]));
    app.scope(async || {
        seed().await?;
        let post = async |request: Value| {
            app.post("/admin/plain")
                .acting_as(&editor())
                .json(request)
                .await
        };
        let attach = async |key: &str, member: &str| {
            let component = common::record_action_component("table", key, "attach");
            let mut request = submit(&component, json!([member]));
            request["table"] = json!({"component":"table","key":key});
            post(request).await
        };
        attach("2", "4").await.assert_not_found();
        let denied = attach("1", "2").await.assert_ok().json();
        assert!(
            denied["result"]["errors"]["recordId"].is_string(),
            "{denied}"
        );
        assert_eq!(db::table("team_user").count().await?, 1);
        attach("1", "4").await.assert_ok();
        assert_eq!(db::table("team_user").count().await?, 2);
        post(submit("detach", json!("4"))).await.assert_ok();
        assert_eq!(db::table("team_user").count().await?, 1);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_row_edit_resolves_its_query_as_the_table_owner_even_when_locking_the_task() {
    let table = Table::new()
        .query(|context: Context| async move {
            let team = context.subject::<Team>()?.expect("the table's team");
            assert!(context.get("title").is_null());
            Ok(Task::query().filter(col("tasks.team_id").eq(team.id)))
        })
        .columns([TextColumn::new(Task::title)])
        .record_actions([EditAction::<Task>::new().schema([TextInput::new(Task::title)])])
        .record_action("edit");
    let schema = Schema::new([table])
        .subject(Subject::of::<Team>().resolve_using(|_| async { Team::find_or_fail(1).await }));
    let app = app(Panel::new("admin").pages([Page::new("tasks").content(schema)]));
    app.scope(async || {
        seed().await?;
        db::table("tasks")
            .insert([
                values! {id: 1, title: "Draft", team_id: 1},
                values! {id: 2, title: "Other", team_id: 2},
            ])
            .await?;
        let post = async |request: Value| {
            app.post("/admin/tasks")
                .acting_as(&editor())
                .json(request)
                .await
        };
        let records = post(common::call("table", "getRecords", json!({}), json!({})))
            .await
            .assert_ok()
            .json();
        let rows = records["result"]["records"].as_array().unwrap();
        assert_eq!(rows.len(), 1);
        assert_eq!(
            rows[0]["recordAction"],
            common::record_action_component("table", "1", "edit")
        );

        let call = async |key: &str, method: &str, arguments: Value| {
            let component = common::record_action_component("table", key, "edit");
            let mut request = common::call(&component, method, arguments, json!({}));
            request["table"] = json!({"component":"table", "key":key});
            post(request).await
        };
        let opened = call("1", "prepareSurface", json!({"surface":"modal"}))
            .await
            .assert_ok()
            .json();
        let props = &opened["result"]["schema"][0]["props"];
        assert_eq!(props["state"]["title"], "Draft");
        let mut form = common::call("form", "submit", json!({}), json!({"title":"Revised"}));
        form["editBaseline"] = props["editBaseline"].clone();
        let submit = json!({"surface":"modal", "key":"modal", "request":form});
        call("2", "applySurface", submit.clone())
            .await
            .assert_not_found();
        call("1", "applySurface", submit).await.assert_ok();
        assert_eq!(Task::find_or_fail(1).await?.title, "Revised");
        assert_eq!(Task::find_or_fail(2).await?.title, "Other");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn extension_hosts_reject_matching_inline_actions_instead_of_running_them_standalone() {
    struct Membership;

    let resource = || {
        Resource::<Team, Membership>::new(Team::query)
            .table(|table| table.columns([TextColumn::new(Team::name)]))
            .lists([("active", RecordList::new())])
    };
    let page = resource().pages_from_extension([(
        "index",
        ListRecords::route("/").header_actions([CreateAction::<Team>::new()]),
    )]);
    let table = Arc::new(resource());
    let list = table
        .get_table_from_extension()
        .record_actions([EditAction::<Team>::new()]);
    let named = table
        .get_table_for_list_from_extension("active")
        .record_actions([EditAction::<Team>::new()]);
    let index = resource()
        .table(|table| {
            table
                .columns([TextColumn::new(Team::name)])
                .record_actions([EditAction::<Team>::new()])
        })
        .pages_from_extension([("index", ListRecords::route("/"))]);
    for panel in [
        Panel::new("admin").resources([page]),
        Panel::new("admin")
            .resources([Arc::clone(&table)])
            .pages([Page::new("list").content([list])]),
        Panel::new("admin")
            .resources([table])
            .pages([Page::new("named").content([named])]),
        Panel::new("admin").resources([index]),
    ] {
        let error = app(panel)
            .boot()
            .await
            .expect_err("unsupported inline action");
        assert!(
            error
                .to_string()
                .contains("requires an authenticated resource host"),
            "{error}"
        );
    }
}

fn teams_with_inline_actions() -> Resource<Team, Editor> {
    teams()
        .form([TextInput::new(Team::name)])
        .table(|table| {
            table
                .columns([TextColumn::new(Team::name)])
                .record_actions([EditAction::<Team>::new()])
        })
        .pages([
            (
                "index",
                ListRecords::route("/").header_actions((
                    CreateAction::<Team>::new(),
                    EditAction::<Team>::new()
                        .key("editTeam")
                        .record(|_| async { Team::find_or_fail(1).await }),
                    EditAction::<User>::new()
                        .key("editUser")
                        .record(|_| async { User::find_or_fail(1).await })
                        .schema([TextInput::new(User::name)]),
                )),
            ),
            ("create", CreateRecord::route("/new")),
            (
                "edit",
                EditRecord::route("/{record}/edit")
                    .header_actions([DeleteAction::<Team, Editor>::new()]),
            ),
        ])
}

#[laravel::test]
async fn resource_pages_and_tables_supply_inline_action_defaults_without_registration() {
    let panel = Panel::new("admin").resources([teams_with_inline_actions()]);
    let app = common::without_test_transaction([panel])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        db::default_connection()?
            .transaction(ActionReceipts::migrate)
            .await?;
        seed().await?;
        let index = app
            .get("/admin/teams")
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia();
        let link = index.prop("page.headerActions.0.props.url").unwrap();
        assert!(link.as_str().unwrap().ends_with("/admin/teams/new"));
        let edit = index.prop("page.headerActions.1.props.url").unwrap();
        assert!(edit.as_str().unwrap().ends_with("/admin/teams/1/edit"));
        let other = index.prop("page.headerActions.2").unwrap();
        assert!(other["props"]["url"].is_null());
        assert!(other["surfaces"].get("modal").is_some());
        let post = async |path: &str, request: Value| {
            app.post(path).acting_as(&editor()).json(request).await
        };
        let records = post(
            "/admin/teams",
            common::call("teams", "getRecords", json!({}), json!({})),
        )
        .await
        .assert_ok()
        .json();
        let first = records["result"]["records"]
            .as_array()
            .unwrap()
            .iter()
            .find(|row| row["key"] == "1")
            .unwrap();
        assert_eq!(&first["recordActions"][0]["props"]["url"], edit);
        let embedded = post(
            "/admin/_schemas/resources/teams",
            common::call("teams", "getRecords", json!({}), json!({})),
        )
        .await
        .assert_ok()
        .json();
        assert_eq!(embedded["result"]["records"], records["result"]["records"]);
        let create = common::call(
            "create",
            "submit",
            json!({"requestId":"new-team"}),
            json!({"name":"Gamma"}),
        );
        for _ in 0..2 {
            post("/admin/teams/new", create.clone()).await.assert_ok();
        }
        assert_eq!(Team::query().count().await?, 3);
        let page = app
            .get("/admin/teams/3/edit")
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia();
        let mut edit = common::call("edit", "submit", json!({}), json!({"name":"Delta"}));
        edit["editBaseline"] = page
            .prop("page.schema.0.props.editBaseline")
            .unwrap()
            .clone();
        post("/admin/teams/3/edit", edit).await.assert_ok();
        assert_eq!(Team::find_or_fail(3).await?.name, "Delta");
        app.get("/admin/teams/1/edit")
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_see("Alpha")
            .assert_dont_see("Delete");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn view_dialog_footer_links_to_the_authorized_edit_page_from_a_table_row() {
    let allowed = Arc::new(AtomicBool::new(true));
    let permission = Arc::clone(&allowed);
    let teams = teams()
        .form([TextInput::new(Team::name)])
        .actions([&ViewAction::new(), &EditAction::new()]);
    let view = teams.action("view").unwrap();
    let edit = teams.action("edit").unwrap();
    let teams = teams
        .table(move |table| {
            table
                .columns([TextColumn::new(Team::name)])
                .record_actions([view.clone(), edit.clone()])
        })
        .pages([
            ("index", ListRecords::route("/")),
            (
                "edit",
                EditRecord::route("/{record}/change").authorize_access(move |_: Context| {
                    ready(Ok(Access::from(permission.load(Ordering::Relaxed))))
                }),
            ),
        ]);
    let app = app(Panel::new("admin").resources([teams]));
    app.scope(async || {
        seed().await?;
        let mut open = common::call(
            &common::record_action_component("teams", "1", "view"),
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        );
        open["table"] = json!({"component":"teams", "key":"1"});
        for permitted in [true, false] {
            allowed.store(permitted, Ordering::Relaxed);
            let body = app
                .post("/admin/teams")
                .acting_as(&editor())
                .json(open.clone())
                .await
                .assert_ok()
                .json();
            let edit = &body["result"]["schema"][1]["schema"][0];
            if permitted {
                assert!(
                    edit["props"]["url"]
                        .as_str()
                        .is_some_and(|url| url.ends_with("/admin/teams/1/change")),
                    "{body}"
                );
            } else {
                assert_eq!(edit["hidden"], true, "{body}");
            }
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn the_default_row_action_uses_the_query_table_scope() {
    let table = Table::new()
        .query(|_: Context| async { Ok(Team::query().filter(Team::id.eq(1_u64))) })
        .columns([TextColumn::new(Team::name)])
        .record_actions([EditAction::<Team>::new().schema([TextInput::new(Team::name)])])
        .record_action("edit");
    let app = app(Panel::new("admin").pages([Page::new("plain").content([table])]));
    app.scope(async || {
        seed().await?;
        let post = async |path: &str, request: Value| {
            app.post(path).acting_as(&editor()).json(request).await
        };
        let records = post(
            "/admin/plain",
            common::call("table", "getRecords", json!({}), json!({})),
        )
        .await
        .assert_ok()
        .json();
        let row = &records["result"]["records"][0];
        let mut open = common::call(
            row["recordAction"].as_str().unwrap(),
            "prepareSurface",
            json!({"surface":"modal"}),
            json!({}),
        );
        open["table"] = json!({"component":"table", "key":row["key"]});
        post("/admin/plain", open.clone())
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.props.state.name", "Alpha");
        open["component"] = json!(common::record_action_component("table", "2", "edit"));
        open["table"]["key"] = json!("2");
        post("/admin/plain", open).await.assert_not_found();
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn actions_added_to_a_resource_table_inherit_its_form_policy_and_custom_create_page() {
    let allowed = Arc::new(AtomicBool::new(true));
    let permission = Arc::clone(&allowed);
    let create = Page::route("/new").authorize_access(move |context: Context| {
        ready(Ok(Access::from(
            context.resource_page_name() == Some("create") && permission.load(Ordering::Relaxed),
        )))
    });
    let teams = teams()
        .form([TextInput::new(Team::name)])
        .authorize_edit_using(|_: &Editor, team: &Team| team.id == 1)
        .table(|table| table.columns([TextColumn::new(Team::name)]))
        .pages([("create", create)]);
    let table = teams
        .get_table()
        .header_actions([CreateAction::<Team>::new()])
        .record_actions([EditAction::<Team>::new()]);
    let page = Page::new("plain").content([table]);
    let app = app(Panel::new("admin").resources([teams]).pages([page]));
    app.scope(async || {
        seed().await?;
        for permitted in [true, false] {
            allowed.store(permitted, Ordering::Relaxed);
            let page = app
                .get("/admin/plain")
                .acting_as(&editor())
                .await
                .assert_ok()
                .assert_inertia();
            let link = page.prop("page.schema.0.schema.1.schema.0").unwrap();
            if permitted {
                let url = link["props"]["url"].as_str().unwrap();
                assert!(url.ends_with("/admin/teams/new"));
            } else {
                assert_eq!(link["hidden"], true);
            }
        }
        let open = async |key: &str| {
            let mut request = common::call(
                &common::record_action_component("teams", key, "edit"),
                "prepareSurface",
                json!({"surface":"modal"}),
                json!({}),
            );
            request["table"] = json!({"component":"teams", "key":key});
            app.post("/admin/plain")
                .acting_as(&editor())
                .json(request)
                .await
        };
        open("1")
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.props.state.name", "Alpha");
        open("2").await.assert_not_found();
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn callback_schemas_and_slots_apply_the_resource_form_and_recheck_access_on_submit() {
    static ALLOWED: AtomicBool = AtomicBool::new(true);
    let tools = Section::new("Tools")
        .key("tools")
        .schema(|_: Context| async { Ok([CreateAction::<Team>::new()]) })
        .after_header(|_: Context| async { Ok([CreateAction::<Team>::new()]) });
    let teams = teams()
        .authorize_create_using(|_: &Editor| ALLOWED.load(Ordering::Relaxed))
        .form([TextInput::new(Team::name)])
        .pages([("tools", Page::route("/tools").content([tools]))]);
    let app = app(Panel::new("admin").resources([teams]));
    app.scope(async || {
        let post = async |key: &str, method: &str, arguments: Value| {
            app.post("/admin/teams/tools")
                .acting_as(&editor())
                .json(common::call(key, method, arguments, json!({})))
                .await
        };
        for key in ["tools.create", "tools.afterHeader.create"] {
            post(key, "prepareSurface", json!({"surface":"modal"}))
                .await
                .assert_ok();
            let form = common::call("form", "submit", json!({}), json!({"name":key}));
            let submit = json!({"surface":"modal", "key":"modal", "request":form});
            ALLOWED.store(false, Ordering::Relaxed);
            post(key, "applySurface", submit.clone())
                .await
                .assert_not_found();
            ALLOWED.store(true, Ordering::Relaxed);
            post(key, "applySurface", submit).await.assert_ok();
            assert_eq!(Team::query().filter(Team::name.eq(key)).count().await?, 1);
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_dynamic_child_action_creates_through_the_parent_its_nested_page_verified() {
    let teams = teams();
    let tools = Section::new("Tools")
        .key("tools")
        .schema(|_: Context| async {
            Ok([CreateAction::<Task>::new().schema([TextInput::new(Task::title)])])
        });
    let tasks = Resource::<Task, Editor>::new(Task::query)
        .parent_resource(teams.as_parent().relationship(Team::tasks))
        .pages([("tools", Page::route("/tools").content([tools]))]);
    let app = app(Panel::new("admin").resources([teams]).resources([tasks]));
    app.scope(async || {
        seed().await?;
        let form = common::call("form", "submit", json!({}), json!({"title":"Orphan"}));
        app.post("/admin/teams/1/tasks/tools")
            .acting_as(&editor())
            .json(common::call(
                "tools.create",
                "applySurface",
                json!({"surface":"modal", "key":"modal", "request":form}),
                json!({}),
            ))
            .await
            .assert_ok();
        let task = Task::query().first_or_fail().await?;
        assert_eq!(task.team_id, Some(1));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_header_delete_redirects_only_for_the_current_record_unless_overridden() {
    let view = Page::route("/{record}").header_actions((
        DeleteAction::<Team, Editor>::new(),
        DeleteAction::<Team, Editor>::new()
            .key("other")
            .record(|_| async { Team::find_or_fail(2).await }),
        DeleteAction::<Team, Editor>::new()
            .key("custom")
            .success_redirect_url("/archive"),
        EditAction::<Team>::new().url("/editor"),
    ));
    let teams = Resource::<Team, Editor>::new(Team::query)
        .form([TextInput::new(Team::name)])
        .pages([
            ("index", ListRecords::route("/").content(["Teams"])),
            ("view", view),
            ("edit", EditRecord::route("/{record}/edit")),
        ]);
    let app = app(Panel::new("admin").resources([teams]));
    app.scope(async || {
        seed().await?;
        let page = app
            .get(PAGE)
            .acting_as(&editor())
            .await
            .assert_ok()
            .assert_inertia();
        let actions = page.prop("page.headerActions").unwrap();
        assert!(
            actions[0]["props"]["successRedirectUrl"]
                .as_str()
                .unwrap()
                .ends_with("/admin/teams")
        );
        assert!(actions[1]["props"]["successRedirectUrl"].is_null());
        assert_eq!(actions[2]["props"]["successRedirectUrl"], "/archive");
        assert_eq!(actions[3]["props"]["url"], "/editor");
        send(
            &app,
            common::call("headerActions.other", "action", json!({}), json!({})),
        )
        .await;
        assert!(Team::find(2).await?.is_none());
        assert!(Team::find(1).await?.is_some());
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn only_page_header_modals_reload_the_current_list_after_saving() {
    let archived = teams()
        .slug("archived")
        .form([TextInput::new(Team::name)])
        .actions([&CreateAction::new()]);
    let index = ListRecords::route("/").header_actions((
        CreateAction::<Team>::new(),
        CreateAction::<Team>::new()
            .key("custom")
            .success_redirect_url("/archive"),
        CreateAction::<Team>::new()
            .key("stay")
            .without_success_redirect_url(),
        EditAction::<Team>::new().record(|_| async { Team::find_or_fail(1).await }),
        archived.action("create").unwrap().key("other"),
    ));
    let teams = teams()
        .form([TextInput::new(Team::name)])
        .table(|table| {
            table
                .columns([TextColumn::new(Team::name)])
                .header_actions([CreateAction::<Team>::new()])
                .record_actions([EditAction::<Team>::new()])
        })
        .pages([("index", index)]);
    let app = app(Panel::new("admin").resources([teams, archived]));
    app.scope(async || {
        seed().await?;
        let url = "/admin/teams?filter=a%20b&page=2";
        let row = common::record_action_component("teams", "1", "edit");
        for (key, another, redirect) in [
            ("headerActions.create", false, Some(url)),
            ("headerActions.create", true, None),
            ("headerActions.custom", false, Some("/archive")),
            ("headerActions.stay", false, None),
            ("headerActions.edit", false, Some(url)),
            ("headerActions.other", false, None),
            ("teams.headerActions.create", false, None),
            (row.as_str(), false, None),
        ] {
            let send = async |method: &str, arguments: Value| {
                let mut request = common::call(key, method, arguments, json!({}));
                if key == row {
                    request["table"] = json!({"component":"teams","key":"1"});
                } else if key.starts_with("teams.") {
                    request["table"] = json!({"component":"teams"});
                }
                app.post(url)
                    .acting_as(&editor())
                    .json(request)
                    .await
                    .assert_ok()
                    .json()
            };
            let mut form = common::call(
                "form",
                "submit",
                json!({"another":another}),
                json!({"name":key}),
            );
            if key == "headerActions.edit" || key == row {
                let opened = send("prepareSurface", json!({"surface":"modal"})).await;
                form["editBaseline"] =
                    opened["result"]["schema"][0]["props"]["editBaseline"].clone();
            }
            let saved = send(
                "applySurface",
                json!({"surface":"modal","key":"modal","request":form}),
            )
            .await;
            let success = &saved["result"]["actionSuccess"];
            assert!(success.is_object(), "{key}: {saved}");
            assert_eq!(success["redirectUrl"], json!(redirect), "{key}: {saved}");
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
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
async fn an_attach_the_database_refuses_shows_the_failure_in_debug_mode() {
    let app = page(teams().actions([&attach()]), &["attach"]);
    app.scope(async || {
        seed().await?;
        let connection = db::default_connection()?;
        // A trigger's refusal has SQLite's own constraint code.
        if connection.driver() != db::Driver::Sqlite {
            return Ok(());
        }
        connection
            .query("CREATE TRIGGER refuse_member BEFORE INSERT ON team_user WHEN NEW.user_id = 4 BEGIN SELECT RAISE(ABORT, 'refused'); END")
            .statement()
            .await?;
        let response = app
            .post(PAGE)
            .acting_as(&editor())
            .json(submit("attach", json!(["4"])))
            .await;
        response
            .assert_ok()
            .assert_json_path("result.outcome", "failure")
            .assert_json_path("result.message", "The relationship could not be updated.")
            .assert_reported::<DatabaseError>();
        assert_eq!(db::table("team_user").count().await?, 1);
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
    let associate = AssociateAction::new().relationship(Team::tasks, Task::title);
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
    let allowed = Arc::new(AtomicBool::new(false));
    let permission = Arc::clone(&allowed);
    let revoke = Arc::new(AtomicBool::new(false));
    let pending = Arc::clone(&revoke);
    let attach = attach()
        .api(true)
        .authorize(move |_: Context| ready(Ok(permission.load(Ordering::Relaxed))))
        .before(move |_| {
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
        api(&case["valid"]).await.assert_forbidden();
        assert_eq!(direct(&case["valid"]).await.unwrap_err().status(), 403);
        allowed.store(true, Ordering::Relaxed);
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
async fn the_api_and_direct_calls_attach_each_role_only_to_the_selected_teams_links() {
    let attach = attach()
        .authorize_option_using(|_, user| async move { Ok(user.allowed) })
        .allow_pivot_attributes([MembershipAttribute::Role]);
    let direct = attach.clone().key("direct");
    let picker = attach.get_record_select();
    let attach = attach
        .schema([picker, Select::from_attribute(MembershipAttribute::Role)])
        .api(true);
    let teams = Arc::new(teams().api(true).actions([&attach, &direct]));
    let app = app(Panel::new("admin").resources([Arc::clone(&teams)]));
    app.scope(async || {
        seed().await?;
        let pivot = &fixture()["pivot"];
        let api = async |input: &Value| {
            app.post("/api/admin/teams/1/actions/attach")
                .acting_as(&editor())
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":{"input":input}}).to_string())
                .await
        };
        for input in pivot["invalid"].as_array().unwrap() {
            api(input)
                .await
                .assert_status(422)
                .assert_json_path("errors.0.source.pointer", "/meta/input/role");
        }
        assert_eq!(db::table("team_user").count().await?, 1);
        api(&pivot["firstTeam"]).await.assert_ok();
        let input = pivot["secondTeam"].as_object().unwrap().clone();
        assert!(direct.run(&teams, &editor(), 2, input.clone()).await?);
        assert_eq!(
            attach
                .run(&teams, &editor(), 1, input)
                .await
                .unwrap_err()
                .status(),
            422
        );
        let roles = db::table("team_user")
            .order_by(col("team_id").asc())
            .order_by(col("user_id").asc())
            .pluck::<String>("role")
            .await?;
        assert_eq!(roles, ["reader", "manager", "manager", "contributor"]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_forged_hidden_or_disabled_role_cannot_silently_create_a_link() {
    for attribute in [
        MembershipAttribute::PrivateRole,
        MembershipAttribute::LockedRole,
    ] {
        let attach = attach().allow_pivot_attributes([attribute]);
        let picker = attach.get_record_select();
        let attach = attach
            .schema([picker, Select::from_attribute(attribute)])
            .api(true);
        let teams = teams().api(true).actions([&attach]);
        let view = Page::route("/{record}").content([teams.action("attach").unwrap()]);
        let teams = Arc::new(teams.pages([("view", view)]));
        let app = app(Panel::new("admin")
            .middleware(set_locale)
            .resources([Arc::clone(&teams)]));
        app.scope(async || {
            seed().await?;
            let input = &fixture()["pivot"]["firstTeam"];
            app.post("/api/admin/teams/1/actions/attach")
                .acting_as(&editor())
                .header("x-locale", "ar")
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"meta":{"input":input}}).to_string())
                .await
                .assert_status(422)
                .assert_json_path(
                    "errors.0.detail",
                    if matches!(attribute, MembershipAttribute::PrivateRole) {
                        "Role hidden."
                    } else {
                        "هذا الإجراء غير مصرح به."
                    },
                )
                .assert_json_path("errors.0.source.pointer", "/meta/input/role");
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
            let field = &opened["result"]["schema"][0]["schema"][1];
            if matches!(attribute, MembershipAttribute::PrivateRole) {
                assert_eq!(field["hidden"], true, "{opened}");
            } else {
                assert_eq!(field["props"]["disabled"], true, "{opened}");
            }
            let mut request = submit("attach", input["recordId"].clone());
            request["arguments"]["request"]["state"] = input.clone();
            app.post(PAGE)
                .acting_as(&editor())
                .header("x-locale", "ar")
                .json(request)
                .await
                .assert_ok()
                .assert_json_path("result.errors.role", "هذا الإجراء غير مصرح به.");
            let data = input.as_object().unwrap().clone();
            assert_eq!(
                attach
                    .run(&teams, &editor(), 1, data)
                    .await
                    .unwrap_err()
                    .status(),
                422
            );
            assert_eq!(db::table("team_user").count().await?, 1);
            if matches!(attribute, MembershipAttribute::LockedRole) {
                let mut echo = submit("attach", json!(["4"]));
                echo["arguments"]["request"]["state"]["role"] = Value::Null;
                send(&app, echo).await;
                assert_eq!(
                    db::table("team_user").pluck::<String>("role").await?,
                    ["reader", "reader"]
                );
            }
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn an_attach_rechecks_access_before_custom_writes_and_keeps_helper_fields_out_of_the_join() {
    let attach = attach().allow_pivot_attributes([MembershipAttribute::Role]);
    let picker = attach.get_record_select();
    let attach = attach
        .schema((picker, TextInput::new("role"), TextInput::new("note")))
        .before(|context| async move {
            context.set("restricted", context.get("note"));
            context.set("role", "owner");
            Ok(())
        });
    let custom = attach
        .clone()
        .key("custom")
        .using(|context, user| async move {
            assert_eq!(context.get("note"), "approved");
            assert_eq!(context.get("role"), "manager");
            context
                .subject::<Team>()?
                .unwrap()
                .members()
                .attach(user.id)
                .await
        });
    let teams = teams().actions([&attach, &custom]);
    let view = Page::route("/{record}").content([
        teams.action("attach").unwrap(),
        teams.action("custom").unwrap(),
    ]);
    let teams = Arc::new(teams.pages([("view", view)]));
    let app = app(Panel::new("admin").resources([Arc::clone(&teams)]));
    app.scope(async || {
        seed().await?;
        let pivot = &fixture()["pivot"];
        for input in pivot["invalid"].as_array().unwrap() {
            let data = input.as_object().unwrap().clone();
            assert_eq!(
                custom
                    .run(&teams, &editor(), 1, data)
                    .await
                    .unwrap_err()
                    .status(),
                422
            );
        }
        for restriction in ["view", "update"] {
            let mut request = submit("custom", pivot["firstTeam"]["recordId"].clone());
            let state = &mut request["arguments"]["request"]["state"];
            state["role"] = pivot["firstTeam"]["role"].clone();
            state["note"] = json!(restriction);
            let denied = send(&app, request).await;
            assert!(denied["result"]["errors"]["role"].is_string(), "{denied}");
            if restriction == "update" {
                assert_eq!(denied["result"]["errors"]["role"], "Role locked.");
            }
        }
        assert_eq!(db::table("team_user").count().await?, 1);
        let mut request = submit("custom", json!(["4"]));
        request["arguments"]["request"]["state"]["role"] = json!("manager");
        request["arguments"]["request"]["state"]["note"] = json!("approved");
        send(&app, request).await;
        let mut request = submit("attach", json!(["5"]));
        request["arguments"]["request"]["state"]["role"] = json!("manager");
        request["arguments"]["request"]["state"]["note"] = json!("approved");
        send(&app, request).await;
        assert_eq!(
            db::table("team_user")
                .order_by(col("user_id").asc())
                .pluck::<String>("role")
                .await?,
            ["reader", "reader", "manager"]
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[test]
fn pivot_declarations_cannot_target_keys_nested_paths_undeclared_columns_or_the_same_column_twice()
{
    for invalid in [
        MembershipAttribute::Id,
        MembershipAttribute::Picker,
        MembershipAttribute::Member,
        MembershipAttribute::Team,
        MembershipAttribute::Nested,
        MembershipAttribute::Undeclared,
        MembershipAttribute::Role,
    ] {
        assert!(
            std::panic::catch_unwind(|| {
                let attach = attach().allow_pivot_attributes([MembershipAttribute::Role, invalid]);
                teams().actions([&attach])
            })
            .is_err()
        );
    }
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
    let attach = attach()
        .multiple(false)
        .allow_duplicates(true)
        .allow_pivot_attributes([MembershipAttribute::Role]);
    let picker = attach.get_record_select();
    let attach = attach.schema([picker, Select::from_attribute(MembershipAttribute::Role)]);
    let detach = DetachAction::new()
        .relationship(Team::members, "name")
        .authorize_option_using(|_, user| async move { Ok(user.id == 1) })
        .allow_duplicates(true);
    let app = page(teams().actions([&attach, &detach]), &["attach", "detach"]);
    app.scope(async || {
        seed().await?;
        let mut request = submit("attach", json!("1"));
        request["arguments"]["request"]["state"]["role"] = json!("manager");
        send(&app, request).await;
        assert_eq!(
            db::table("team_user")
                .order_by(col("id").asc())
                .pluck::<String>("role")
                .await?,
            ["reader", "manager"]
        );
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
        .multiple(true)
        .associate_another(false);
    let dissociate = DissociateAction::new()
        .relationship(Team::tasks, Task::title)
        .authorize_option_using(|_, task| async move { Ok(task.title == "Move") });
    let view = Page::route("/{record}").content((associate, dissociate));
    let app = app(Panel::new("admin").resources([teams().pages([("view", view)])]));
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
    let dissociate = DissociateAction::new().relationship(Team::tasks, Task::title);
    let teams = teams().actions([&dissociate]);
    let team = Page::route("/{record}").content([teams.action("dissociate").unwrap()]);
    let associate = AssociateAction::new()
        .relationship(Task::subtasks, Task::title)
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
    let delete = Action::new("remove").action(Method::write(|context, _: Value| async move {
        DeleteAction::<_, Editor>::new()
            .record(Task::find_or_fail(12).await?)
            .authorize(true)
            .run_standalone(&context)
            .await
    }));
    let panel = Panel::new("app")
        .can_access_panel::<Editor>(true)
        .tenant::<Team>()
        .scope_model_to_tenant::<Task>()
        .resources([teams.pages([("view", team)])])
        .resources([Arc::clone(&tasks)])
        .pages([Page::new("assign").content([direct, delete])]);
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
            "remove", "action", json!({}), json!({})
        )).await.assert_not_found();
        assert_eq!(Task::find_or_fail(12).await?.team_id, Some(2));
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

#[laravel::test]
async fn record_select_restrictions_apply_and_only_parent_editors_link_records() {
    let attach = AttachAction::new()
        .relationship(Team::members, User::name)
        .record_select(|select| select.authorize_option_using(can_attach))
        .api(true);
    let detach = DetachAction::new()
        .relationship(Team::members, User::name)
        .api(true);
    let teams = Arc::new(
        teams()
            .authorize_edit_using(|_: &Editor, team: &Team| team.id == 1)
            .api(true)
            .actions([&attach, &detach]),
    );
    let panel = Panel::new("admin").resources([Arc::clone(&teams)]);
    let app = app(panel.clone());
    app.scope(async || {
        seed().await?;
        let case = fixture();
        let data = |key: &Value| Map::from_iter([("recordId".to_owned(), json!(key.to_string()))]);
        let forbidden = attach
            .run(&teams, &editor(), 1, data(&case["visibleButForbidden"]))
            .await;
        assert_eq!(forbidden.unwrap_err().status(), 422);
        let read_only = attach.run(&teams, &editor(), 2, data(&json!(4))).await;
        assert_eq!(read_only.unwrap_err().status(), 403);
        let read_only = detach.run(&teams, &editor(), 2, data(&case["linked"])).await;
        assert_eq!(read_only.unwrap_err().status(), 403);
        app.post("/api/admin/teams/2/actions/detach")
            .acting_as(&editor())
            .header("Content-Type", "application/vnd.api+json")
            .body(json!({"meta":{"input":{"recordId":case["linked"].to_string()}}}).to_string())
            .await
            .assert_forbidden();
        assert!(attach.run(&teams, &editor(), 1, data(&json!(4))).await?);
        assert!(
            detach
                .run(&teams, &editor(), 1, data(&case["linked"]))
                .await?
        );
        let linked = Team::find_or_fail(1).await?.members().query().get().await?;
        assert_eq!(linked.iter().map(|user| user.id).collect::<Vec<_>>(), [4]);
        let inspection = panel.inspect().await?;
        let actions = &inspection.facts()["resources"]["teams"]["actions"];
        assert_eq!(
            actions["attach"]["api"]["policy"],
            json!({"state":"dynamic","source":"authorize_edit_using() callback and authorize_option_using() callback"})
        );
        assert_eq!(
            actions["detach"]["api"]["policy"],
            json!({"state":"dynamic","source":"authorize_edit_using() callback"})
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
