//! Creating, editing and deleting child records through a parent resource.
#![cfg(feature = "database")]

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
#[path = "related_record_actions/api.rs"]
mod api;
mod common;

use std::future::{Ready, ready};
use std::sync::Arc;

use filament::actions::{
    Action, ActionFailed, ActionReceipts, Approval, ApprovalContext, ApprovalRounds, CreateAction,
    DeleteAction, EditAction, ViewAction,
};
use filament::forms::{Select, TextInput};
use filament::resources::pages::EditRecord;
use filament::resources::{Api, Attribute, Resource};
use filament::schemas::Method;
use filament::{Context, HasTenants, Page, Panel, Subject};
use laravel::Application;
use laravel::auth;
use laravel::db::{self, values};
use laravel::hash::PasswordHash;
use laravel::model::{BelongsTo, BelongsToMany, HasMany, Users, model};
use laravel::testing::prelude::*;
use serde_json::Value;

db::migrations!(fn migrations = "tests/fixtures/related_record_actions");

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

#[model]
struct Team {
    id: u64,
    name: String,
    #[has_many]
    reports: HasMany<Member>,
    #[belongs_to_many]
    members: BelongsToMany<Member>,
}

#[model]
struct Member {
    id: u64,
    name: String,
    team_id: Option<u64>,
    #[belongs_to]
    team: BelongsTo<Option<Team>>,
    #[belongs_to_many]
    teams: BelongsToMany<Team>,
    #[has_many(foreign_key = "team_id")]
    reports: HasMany<Member>,
}

impl HasTenants<Team> for Editor {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Team>> {
        Team::query().get().await
    }

    fn can_access_tenant(&self, _: &Team) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(true))
    }
}

fn editor(id: u64) -> Editor {
    Editor {
        id,
        ..Editor::default()
    }
}

fn fixture() -> Value {
    serde_json::from_str(include_str!(
        "../../../conformance/related-record-actions.json"
    ))
    .unwrap()
}

async fn seed() -> laravel::Result<()> {
    let case = fixture();
    for key in ["parent", "otherParent"] {
        db::table("teams")
            .insert(values! {id: case[key].as_u64().unwrap(), name: key})
            .await?;
    }
    Ok(())
}

fn members() -> Resource<Member, Editor> {
    Resource::new(Member::query)
        .form([TextInput::new(Member::name).required(true)])
        .authorize_create_using(|user: &Editor| user.id != 2)
        .authorize_edit_using(|user: &Editor, _: &Member| user.id != 3)
        .authorize_delete_using(|user: &Editor, _: &Member| user.id != 4)
        .modify_query_using(|_, query| query.filter(Member::name.ne("Hidden")))
}

fn app(panel: Panel) -> Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_migrations(migrations())
        .create()
}

fn submit(action: &str, state: Value, baseline: Option<Value>) -> Value {
    let mut request = common::call("form", "submit", json!({}), state);
    if let Some(baseline) = baseline {
        request["editBaseline"] = baseline;
    }
    common::call(
        action,
        "applySurface",
        json!({"surface":"modal", "key":"modal", "request":request}),
        json!({}),
    )
}

fn open() -> Value {
    common::call(
        "edit",
        "prepareSurface",
        json!({"surface":"modal"}),
        json!({}),
    )
}

const ON_FIRST_TEAM: fn(Context) -> Ready<laravel::Result<bool>> = |context| {
    ready(
        context
            .parent_subject::<Team>()
            .map(|team| team.is_some_and(|team| team.id == 7)),
    )
};

#[laravel::test]
async fn standalone_actions_authorize_the_resolved_parent_and_not_the_ambient_subject() {
    let run = Action::new("run").action(Method::write(|context, _: Value| async move {
        let create = CreateAction::<Member>::new()
            .relationship(Team::reports, |_| async { Team::find_or_fail(7).await })
            .authorize(ON_FIRST_TEAM)
            .schema([TextInput::new(Member::name)]);
        let member = create
            .run_standalone(&context, fixture()["create"].as_object().unwrap().clone())
            .await?;
        assert_eq!(member.team_id, Some(7));
        let member = EditAction::<Member>::new()
            .relationship(Team::reports, |_| async { Team::find_or_fail(7).await })
            .authorize(ON_FIRST_TEAM)
            .record(member)
            .schema([TextInput::new(Member::name)])
            .run_standalone(&context, fixture()["edit"].as_object().unwrap().clone())
            .await?;
        assert_eq!(member.name, "Bea");
        DeleteAction::<Member, Editor>::new()
            .relationship(Team::reports, |_| async { Team::find_or_fail(7).await })
            .record(member)
            .authorize(ON_FIRST_TEAM)
            .run_standalone(&context)
            .await
    }));
    let page = Page::new("direct").content([run
        .subject(Subject::of::<Team>().resolve_using(|_| async { Team::find_or_fail(12).await }))]);
    let app = app(Panel::new("admin").pages([page]));
    app.scope(async || {
        seed().await?;
        app.post("/admin/direct")
            .acting_as(&editor(1))
            .json(common::call("run", "action", json!({}), json!({})))
            .await
            .assert_ok();
        assert_eq!(Member::query().count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn standalone_page_forms_create_and_edit_only_current_children() {
    let create = CreateAction::<Member>::new()
        .relationship(Team::reports, |_| async { Team::find_or_fail(7).await })
        .authorize(ON_FIRST_TEAM)
        .schema([TextInput::new(Member::name)])
        .using(|_, builder| async move {
            match Member::query().first().await? {
                Some(member) => Ok(member),
                None => builder.await,
            }
        })
        .get_standalone_form()
        .unwrap();
    let edit = EditAction::<Member>::new()
        .record(|_| async {
            let mut member = Member::query().first_or_fail().await?;
            member.name = "Stale".to_owned();
            Ok(member)
        })
        .relationship(Team::reports, |_| async { Team::find_or_fail(7).await })
        .authorize(ON_FIRST_TEAM)
        .schema([TextInput::new(Member::name)])
        .get_standalone_form()
        .unwrap();
    let panel = Panel::new("admin").pages([
        Page::new("new").content([create]),
        Page::new("change").content([edit]),
    ]);
    let app = common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_events(|events, _| CreateAction::<Member>::observe_creates(events))
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let case = fixture();
        let request = common::submit_to("create", case["create"].clone());
        app.post("/admin/new")
            .json(request.clone())
            .await
            .assert_not_found();
        app.post("/admin/new")
            .acting_as(&editor(1))
            .json(request.clone())
            .await
            .assert_ok();
        let mut member = Member::query().first_or_fail().await?;
        assert_eq!(member.team_id, Some(7));
        app.post("/admin/new")
            .acting_as(&editor(1))
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("outcome", "failure");
        let page = app
            .get("/admin/change")
            .acting_as(&editor(1))
            .await
            .assert_ok()
            .assert_inertia();
        let props = page.prop("page.schema.0.props").unwrap();
        assert_eq!(props["state"], case["create"]);
        let mut request = common::submit_to("edit", case["edit"].clone());
        request["editBaseline"] = props["editBaseline"].clone();
        app.post("/admin/change")
            .acting_as(&editor(1))
            .json(request.clone())
            .await
            .assert_ok();
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Bea");
        member.update().team_id(Some(12)).await?;
        app.post("/admin/change")
            .acting_as(&editor(1))
            .json(request)
            .await
            .assert_not_found();
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn related_edits_enforce_child_attributes_and_authorize_with_the_owner() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .attributes([
            Attribute::new(Member::name),
            Attribute::new(Member::team_id).readable(false),
        ])
        .form([
            TextInput::new(Member::name),
            TextInput::new(Member::team_id).integer(),
        ])
        .actions([&EditAction::new().authorize(ON_FIRST_TEAM)])
        .api(Api::new().update(true));
    let child =
        Subject::of::<Member>().resolve_using(|_| async { Member::query().first_or_fail().await });
    let view = Page::route("/{record}").content([members.action("edit").unwrap().subject(child)]);
    let app = app(Panel::new("admin")
        .resources([teams.pages([("view", view)])])
        .resources([members]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").team_id(7_u64).await?;
        for team in [7, 12] {
            Team::find_or_fail(team).await?.members().attach(member.id).await?;
        }
        let send = async |team: u64, body| {
            app.post(format!("/admin/teams/{team}")).acting_as(&editor(1)).json(body).await
        };
        send(12, open()).await.assert_not_found();
        let content = send(7, open()).await.assert_ok().json();
        let props = &content["result"]["schema"][0]["props"];
        assert_eq!(props["state"]["name"], "Ada");
        assert!(props["state"]["team_id"].is_null());
        send(7, submit("edit", json!({"name":"Bea", "team_id":12}), Some(props["editBaseline"].clone())))
            .await.assert_ok();
        let saved = Member::find_or_fail(member.id).await?;
        assert_eq!(saved.name, "Bea");
        assert_eq!(saved.team_id, Some(7));
        let patch = async |team: u64| {
            app.patch(format!("/api/admin/teams/{team}/members/{}", member.id))
                .acting_as(&editor(1))
                .header("Content-Type", "application/vnd.api+json")
                .body(json!({"data":{"type":"members", "id":member.id.to_string(), "attributes":{"name":"Eve"}}}).to_string())
                .await
        };
        patch(12).await.assert_forbidden();
        patch(7).await.assert_ok();
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}

#[laravel::test]
async fn registering_a_parent_for_writes_does_not_require_one_to_view_a_member() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::reports))
        .actions([&ViewAction::new()]);
    let page = Page::route("/{record}").content([members.action("view").unwrap()]);
    let app = app(Panel::new("admin")
        .resources([teams])
        .resources([members.pages([("details", page)])]));
    app.scope(async || {
        let member = Member::create().name("Ada").await?;
        let mut request = open();
        request["component"] = json!("view");
        app.post(format!("/admin/members/{}", member.id))
            .acting_as(&editor(1))
            .json(request)
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.props.state.name", "Ada");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn an_inline_action_cannot_replace_its_hosts_registered_parent() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let create = CreateAction::<Member>::new()
        .relationship(Team::reports, |_| async { Team::find_or_fail(7).await });
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .pages([("custom", Page::route("/custom").content([create]))]);
    let app = app(Panel::new("admin").resources([teams]).resources([members]));
    app.scope(async || {
        seed().await?;
        app.post("/admin/members/custom")
            .acting_as(&editor(1))
            .json(submit("create", fixture()["create"].clone(), None))
            .await
            .assert_not_found();
        assert_eq!(Member::query().count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_self_related_action_requires_a_child_even_when_the_page_owner_is_a_member() {
    let edit = EditAction::<Member>::new()
        .relationship(Member::reports, |_| async { Member::find_or_fail(7).await });
    let explicit = edit
        .clone()
        .key("selected")
        .record(|_| async { Member::find_or_fail(7).await });
    let page = EditRecord::route("/{record}/edit").content([edit, explicit]);
    let app = app(Panel::new("admin").resources([members().pages([("edit", page)])]));
    app.scope(async || {
        seed().await?;
        db::table("members")
            .insert(values! {id: 7_u64, team_id: 7_u64, name: "Ada"})
            .await?;
        let prepare = async |action: &str| {
            app.post("/admin/members/7/edit")
                .acting_as(&editor(1))
                .json(common::call(
                    action,
                    "prepareSurface",
                    json!({"surface":"modal"}),
                    json!({}),
                ))
                .await
        };
        prepare("edit").await.assert_not_found();
        prepare("selected").await.assert_ok();
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn the_parent_page_targets_only_current_members_and_deletes_the_child_itself() {
    let case = fixture();
    let page = format!("/admin/teams/{}", case["parent"]);
    let other = format!("/admin/teams/{}", case["otherParent"]);
    for relation in case["relationships"].as_array().unwrap() {
        let teams = Resource::<_, Editor>::new(Team::query)
            .authorize_record_using(|user: &Editor, _: &Team| user.id != 5);
        let members = match relation.as_str().unwrap() {
            "reports" => members().parent_resource(teams.as_parent().relationship(Team::reports)),
            "members" => members().parent_resource(teams.as_parent().relationship(Team::members)),
            _ => panic!("unknown relationship"),
        };
        let delete = DeleteAction::new();
        let members = members.actions([&CreateAction::new(), &EditAction::new(), &delete]);
        let child = Subject::of::<Member>()
            .resolve_using(|_| async { Member::query().first_or_fail().await });
        let view = Page::route("/{record}").content([
            members.action("create").unwrap(),
            members.action("edit").unwrap().subject(child.clone()),
            delete.for_subject(&members).unwrap().subject(child),
        ]);
        let app = app(Panel::new("admin")
            .resources([teams.pages([("view", view)])])
            .resources([members]));
        app.scope(async || {
            seed().await?;
            let team = Team::find_or_fail(case["parent"].as_u64().unwrap()).await?;
            let record = Member::create().name("Placeholder").await?;
            let send = async |path: &str, caller, body| {
                app.post(path).acting_as(&editor(caller)).json(body).await
            };
            let create = || submit("create", case["create"].clone(), None);
            let delete = || common::call("delete", "action", json!({}), json!({}));
            send(&page, 2, create()).await.assert_not_found();
            send(&page, 5, create()).await.assert_not_found();
            send(&page, 1, create())
                .await
                .assert_ok()
                .assert_json_path("result.completion.close", true);
            record.delete().await?;
            let member = Member::query().first_or_fail().await?;
            if relation == "reports" {
                assert_eq!(member.team_id, Some(team.id));
            } else {
                assert_eq!(team.members().query().first_or_fail().await?.id, member.id);
            }
            send(&other, 1, open()).await.assert_not_found();
            send(&other, 1, delete()).await.assert_not_found();
            send(&page, 3, open()).await.assert_not_found();
            send(&page, 4, delete()).await.assert_not_found();
            let content = send(&page, 1, open()).await.assert_ok().json();
            let props = &content["result"]["schema"][0]["props"];
            assert_eq!(props["state"], case["create"]);
            let edit = |key: &str| {
                submit(
                    "edit",
                    case[key].clone(),
                    Some(props["editBaseline"].clone()),
                )
            };
            send(&page, 1, edit("edit"))
                .await
                .assert_ok()
                .assert_json_path("result.completion.close", true);
            assert_eq!(
                Member::find_or_fail(member.id).await?.name,
                case["edit"]["name"]
            );
            if relation == "reports" {
                let mut moved = Member::find_or_fail(member.id).await?;
                moved.update().team_id(case["otherParent"].as_u64()).await?;
            } else {
                team.members().detach(member.id).await?;
                Team::find_or_fail(case["otherParent"].as_u64().unwrap())
                    .await?
                    .members()
                    .attach(member.id)
                    .await?;
            }
            send(&page, 1, edit("rejected")).await.assert_not_found();
            send(&page, 1, delete()).await.assert_not_found();
            send(&other, 1, delete()).await.assert_ok();
            assert!(Member::find(member.id).await?.is_none());
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn an_edit_rechecks_permission_when_the_before_hook_changes_the_child() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let edit = EditAction::new().before(|context| async move {
        let mut member = Member::find_or_fail(context.subject::<Member>()?.unwrap().id).await?;
        member.update().name("Restricted").await?;
        Ok(())
    });
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::reports))
        .authorize_edit_using(|_: &Editor, member: &Member| member.name != "Restricted")
        .actions([&edit]);
    let child =
        Subject::of::<Member>().resolve_using(|_| async { Member::query().first_or_fail().await });
    let view = Page::route("/{record}").content([members.action("edit").unwrap().subject(child)]);
    let app = app(Panel::new("admin")
        .resources([teams.pages([("view", view)])])
        .resources([members]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().team_id(7_u64).name("Ada").await?;
        let send = async |body: Value| {
            app.post("/admin/teams/7")
                .acting_as(&editor(1))
                .json(body)
                .await
        };
        let content = send(open()).await.assert_ok().json();
        let baseline = content["result"]["schema"][0]["props"]["editBaseline"].clone();
        send(submit("edit", fixture()["edit"].clone(), Some(baseline)))
            .await
            .assert_forbidden();
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Ada");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

fn create_report() -> CreateAction<Member> {
    CreateAction::<Member>::new()
        .authorize(ON_FIRST_TEAM)
        .mutate_data_using(|context, mut data| async move {
            assert_eq!(context.parent_subject::<Team>()?.unwrap().id, 7);
            data.set(Member::team_id, Some(12))?;
            Ok(data)
        })
        .before(|context| async move {
            assert_eq!(context.parent_subject::<Team>()?.unwrap().id, 7);
            Ok(())
        })
        .using(|context, builder| async move {
            assert_eq!(context.parent_subject::<Team>()?.unwrap().id, 7);
            builder.set(Member::team_id, Some(12_u64)).await
        })
        .after(|context, child| async move {
            assert_eq!(context.parent_subject::<Team>()?.unwrap().id, 7);
            assert_eq!(context.subject::<Member>()?.unwrap().id, child.id);
            Ok(())
        })
}

#[laravel::test]
async fn direct_calls_keep_the_registered_parent_and_roll_back_a_custom_move() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let create = create_report();
    let edit = EditAction::<Member>::new().authorize(ON_FIRST_TEAM).using(
        |context, mut member, _| async move {
            assert_eq!(context.parent_subject::<Team>()?.unwrap().id, 7);
            member.update().team_id(12_u64).await?;
            Ok(member)
        },
    );
    let delete = DeleteAction::new()
        .key("deleteReport")
        .authorize(ON_FIRST_TEAM);
    let members = Arc::new(
        members()
            .parent_resource(
                teams
                    .as_parent()
                    .relationship(Team::reports)
                    .inverse_relationship("team")
                    .page("reports")
                    .without_page(),
            )
            .actions([&create, &edit, &delete]),
    );
    let owner = Arc::clone(&members);
    let run = Action::new("run").action(Method::write(move |context, _: Value| {
        let create = create.clone();
        let edit = edit.clone();
        let delete = delete.clone();
        let members = Arc::clone(&owner);
        async move {
            let case = fixture();
            let data = |key: &str| case[key].as_object().unwrap().clone();
            let parent = case["parent"].as_u64().unwrap();
            let other = case["otherParent"].as_u64().unwrap();
            let missing = create.run(&members, &context, data("create")).await;
            assert_eq!(missing.unwrap_err().status(), 404);
            let child = create
                .for_parent(parent)
                .run(&members, &context, data("create"))
                .await?;
            assert_eq!(child.team_id, Some(parent));
            let user = editor(1);
            for (key, expected) in [(parent, 409), (other, 404)] {
                let edit = edit.for_parent(key);
                let delete = delete.for_parent(key);
                let input = data("rejected");
                let stale = edit
                    .run_with_read_identifier(&members, &context, child.id, input, "stale")
                    .await;
                assert_eq!(stale.unwrap_err().status(), expected);
                let stale = delete
                    .run_with_read_identifier(&members, &user, child.id, "stale")
                    .await;
                assert_eq!(stale.unwrap_err().status(), expected);
                let moved = edit
                    .run(&members, &context, child.id, data("rejected"))
                    .await;
                assert_eq!(moved.unwrap_err().status(), 404);
            }
            assert_eq!(Member::find_or_fail(child.id).await?.team_id, Some(parent));
            let unrelated = delete
                .for_parent(other)
                .run(&members, &user, child.id)
                .await;
            assert_eq!(unrelated.unwrap_err().status(), 404);
            delete
                .for_parent(parent)
                .run(&members, &user, child.id)
                .await
        }
    }));
    let app = app(Panel::new("admin")
        .resources([teams])
        .resources([members])
        .pages([Page::new("direct").content([run])]));
    app.scope(async || {
        seed().await?;
        app.post("/admin/direct")
            .acting_as(&editor(1))
            .json(common::call("run", "action", json!({}), json!({})))
            .await
            .assert_ok();
        assert_eq!(Member::query().count().await?, 0);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_failed_hook_rolls_back_the_child_and_its_link_and_a_custom_create_cannot_attach_an_existing_member()
 {
    let teams = Resource::<_, Editor>::new(Team::query);
    let create = CreateAction::<Member>::new()
        .using(|_, builder| async move {
            match Member::query().first().await? {
                Some(member) => Ok(member),
                None => builder.await,
            }
        })
        .after(|_, member| async move {
            assert_eq!(member.name, "Ada");
            assert_eq!(
                Team::find_or_fail(7)
                    .await?
                    .members()
                    .query()
                    .first_or_fail()
                    .await?
                    .id,
                member.id
            );
            Err(ActionFailed.into())
        });
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .actions([&create]);
    let view = Page::route("/{record}").content([members.action("create").unwrap()]);
    let app = app(Panel::new("admin")
        .resources([teams.pages([("view", view)])])
        .resources([members]));
    app.scope(async || {
        seed().await?;
        for count in 0..=1 {
            let response = app
                .post("/admin/teams/7")
                .acting_as(&editor(1))
                .json(submit("create", fixture()["create"].clone(), None))
                .await;
            response
                .assert_ok()
                .assert_json_path("result.outcome", "failure");
            assert_eq!(Member::query().count().await?, count);
            assert_eq!(db::table("member_team").count().await?, 0);
            if count == 0 {
                Member::create().name("Existing").await?;
            }
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn page_retries_follow_the_child_and_parent_and_inverse_sync_preserves_the_link() {
    for registered in [true, false] {
        let teams = Resource::<_, Editor>::new(Team::query);
        let create = CreateAction::<Member>::new().after(|context, member| async move {
            let parent = context.parent_subject::<Team>()?.unwrap();
            let linked = member.teams().query().get().await?;
            assert!(linked.iter().any(|team| team.id == parent.id));
            assert!(linked.iter().any(|team| team.id == 12));
            Ok(())
        });
        let members = members()
            .parent_resource(teams.as_parent().relationship(Team::members))
            .form((
                TextInput::new(Member::name),
                Select::new("teams")
                    .multiple(true)
                    .relationship(Member::teams, Team::name)
                    .authorize_option_using(|_, _: Team| async { Ok(true) }),
            ));
        let members = if registered {
            members.actions([&create])
        } else {
            members
        };
        let view = Page::route("/{record}").content([members.get_create_form_content_component()]);
        let panel = Panel::new("admin")
            .resources([teams.pages([("view", view)])])
            .resources([members.slug("staff")]);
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
            let mut input = fixture()["create"].clone();
            input["teams"] = json!(["12"]);
            for team in [7, 7, 12] {
                app.post(format!("/admin/teams/{team}"))
                    .acting_as(&editor(1))
                    .json(common::call(
                        "create",
                        "submit",
                        json!({"requestId":"new-member"}),
                        input.clone(),
                    ))
                    .await
                    .assert_ok();
            }
            assert_eq!(Member::query().count().await?, 2);
            assert_eq!(db::table("member_team").count().await?, 3);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn an_approved_deletion_cannot_be_replayed_through_another_parent_of_the_same_child() {
    let teams = Arc::new(Resource::<_, Editor>::new(Team::query));
    let delete = DeleteAction::new()
        .authorize(|context: Context| async move {
            Ok(context
                .parent_subject::<Team>()?
                .is_some_and(|team| team.name != "Blocked"))
        })
        .requires_approval(
            Approval::new()
                .authorize_request_using(|user: &Editor, _: ApprovalContext<'_, Member>| {
                    user.id == 1
                })
                .authorize_decision_using(|user: &Editor, _: ApprovalContext<'_, Member>| {
                    user.id == 2
                }),
        );
    let members = Arc::new(
        members()
            .parent_resource(teams.as_parent().relationship(Team::members))
            .actions([&delete]),
    );
    let panel = Panel::new("admin")
        .resources([teams])
        .resources([Arc::clone(&members)]);
    let app = common::without_test_transaction([panel])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_migrations(migrations())
        .create();
    Box::pin(app.scope(async || {
        db::migrate().await?;
        db::default_connection()?
            .transaction(ApprovalRounds::migrate)
            .await?;
        seed().await?;
        let member = Member::create().name("Ada").await?;
        let requester = editor(1);
        let first = delete.for_parent(7);
        let second = delete.for_parent(12);
        Team::find_or_fail(7)
            .await?
            .members()
            .attach(member.id)
            .await?;
        assert!(
            second
                .request_approval(&members, &requester, member.id)
                .await
                .is_err()
        );
        Team::find_or_fail(12)
            .await?
            .members()
            .attach(member.id)
            .await?;
        let request = first
            .request_approval(&members, &requester, member.id)
            .await?;
        request.approve(&editor(2)).await?;
        assert!(
            second
                .run_with_approval(&members, &requester, member.id, &request)
                .await
                .is_err()
        );
        let mut team = Team::find_or_fail(7).await?;
        team.update().name("Blocked").await?;
        let denied = first
            .run_with_approval(&members, &requester, member.id, &request)
            .await;
        assert_eq!(denied.unwrap_err().status(), 403);
        assert!(Member::find(member.id).await?.is_some());
        team.update().name("Available").await?;
        first
            .run_with_approval(&members, &requester, member.id, &request)
            .await?;
        assert!(Member::find(member.id).await?.is_none());
        Ok::<_, laravel::Error>(())
    }))
    .await
    .unwrap();
}

#[laravel::test]
async fn a_shared_parent_does_not_expose_other_tenants_children() {
    let teams = Resource::<_, Editor>::new(Team::query).scope_to_tenant(false);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .actions([&CreateAction::new(), &EditAction::new()]);
    let child =
        Subject::of::<Member>().resolve_using(|_| async { Member::query().first_or_fail().await });
    let view = Page::route("/{record}").content([
        members.action("create").unwrap(),
        members.action("edit").unwrap().subject(child),
    ]);
    let panel = Panel::new("staff")
        .can_access_panel::<Editor>(true)
        .tenant::<Team>()
        .scope_model_to_tenant::<Member>()
        .resources([teams.pages([("view", view)])])
        .resources([members]);
    let app = common::configure([])
        .with_providers(|providers| {
            providers.add(panel);
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").team_id(7_u64).await?;
        let team = Team::find_or_fail(7).await?;
        team.members().attach(member.id).await?;
        let url = async |path: &str| {
            app.get(path)
                .acting_as(&editor(1))
                .await
                .assert_ok()
                .assert_inertia()
                .prop("page.methodsUrl")
                .unwrap()
                .as_str()
                .unwrap()
                .to_owned()
        };
        let north = url("/staff/7/teams/7").await;
        let south = url("/staff/12/teams/7").await;
        app.post(&north)
            .acting_as(&editor(1))
            .json(open())
            .await
            .assert_ok();
        app.post(&south)
            .acting_as(&editor(1))
            .json(open())
            .await
            .assert_not_found();
        app.post(&south)
            .acting_as(&editor(1))
            .json(submit("create", fixture()["edit"].clone(), None))
            .await
            .assert_ok();
        assert_eq!(
            team.members()
                .query()
                .filter(Member::name.eq("Bea"))
                .first_or_fail()
                .await?
                .team_id,
            Some(12)
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
