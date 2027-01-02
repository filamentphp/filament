//! Creating, editing and deleting child records through a parent resource.
#![cfg(feature = "database")]

#[cfg(feature = "agents")]
use crate::agent_tools;
#[path = "related_record_actions/api.rs"]
mod api;
use crate::common;

use std::future::{Ready, ready};
use std::sync::Arc;

use filament::actions::{
    Action, ActionFailed, ActionReceipts, Approval, ApprovalContext, ApprovalRounds, AttachAction,
    CreateAction, DeleteAction, EditAction, ResultContext, ViewAction,
};
use filament::forms::{CheckboxList, Select, TextInput};
use filament::resources::pages::EditRecord;
use filament::resources::{Api, Attribute, Resource};
use filament::schemas::Method;
use filament::{Attributes, Context, HasTenants, Page, Panel, Subject};
use laravel::Application;
use laravel::auth::{self, Access};
use laravel::db::{self, Json, col, values};
use laravel::hash::PasswordHash;
use laravel::model::{BelongsTo, BelongsToMany, HasMany, Users, join_row, model};
use laravel::testing::prelude::*;
use laravel::validation::Rule;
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
    members: BelongsToMany<Member, Membership>,
    #[belongs_to_many(filter = col("member_team.role").ne("viewer"))]
    leads: BelongsToMany<Member, Membership>,
    #[belongs_to_many]
    guests: BelongsToMany<Member>,
    #[belongs_to_many]
    developers: BelongsToMany<Member, Skills>,
}

#[join_row(table = "member_team")]
struct Membership {
    id: u64,
    role: Option<String>,
}

/// Stores a list of languages on each link.
#[join_row(table = "member_team")]
struct Skills {
    languages: Option<Json<Vec<String>>>,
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
async fn a_view_action_reads_a_nested_member_under_its_route_parent() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::reports))
        .actions([&ViewAction::new()]);
    let page = Page::route("/{record}").content([members.action("view").unwrap()]);
    let app = app(Panel::new("admin")
        .resources([teams])
        .resources([members.pages([("details", page)])]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").team_id(7_u64).await?;
        let mut request = open();
        request["component"] = json!("view");
        app.post(format!("/admin/teams/7/members/{}", member.id))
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
        app.post("/admin/teams/7/members/custom")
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
        let create = CreateAction::<Member>::new()
            .retryable(true)
            .authorize_result_using(|_: &Editor, _: ResultContext<'_, ()>| true)
            .after(|context, member| async move {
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
                    .relationship(Member::teams, Team::name),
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
            // Only the registered retryable action replays a request ID, and only under the same parent.
            let arguments = if registered {
                json!({"requestId":"new-member"})
            } else {
                json!({})
            };
            for team in [7, 7, 12] {
                app.post(format!("/admin/teams/{team}"))
                    .acting_as(&editor(1))
                    .json(common::call(
                        "create",
                        "submit",
                        arguments.clone(),
                        input.clone(),
                    ))
                    .await
                    .assert_ok();
            }
            let (members, links) = if registered { (2, 3) } else { (3, 5) };
            assert_eq!(Member::query().count().await?, members);
            assert_eq!(db::table("member_team").count().await?, links);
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

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum MembershipAttribute {
    Role,
}

// Editors 2 to 4 have resource restrictions, so editor 8 and the read case's `hiddenFrom` may
// not view roles and editor 9 may not change them on the first team.
impl Attributes for MembershipAttribute {
    fn attribute(self) -> filament::Attribute {
        filament::Attribute::new("role")
            .rules([Rule::required()])
            .options([
                ("manager", "Manager"),
                ("contributor", "Contributor"),
                ("viewer", "Viewer"),
            ])
            .authorize_view(|context: Context| async move {
                let user = context.request().user::<Editor>().await?;
                let hidden = [
                    8,
                    fixture()["pivot"]["read"]["hiddenFrom"].as_u64().unwrap(),
                ];
                Ok(Access::from(
                    user.is_none_or(|user| !hidden.contains(&user.id)),
                ))
            })
            .authorize_update(|context: Context| async move {
                let user = context.request().user::<Editor>().await?;
                let team = context.subject::<Team>()?;
                Ok(
                    if user.is_some_and(|user| user.id == 9)
                        && team.is_some_and(|team| team.id == 7)
                    {
                        Access::deny("Role locked.")
                    } else {
                        Access::allow()
                    },
                )
            })
    }
}

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum SkillAttribute {
    Languages,
}

impl Attributes for SkillAttribute {
    fn attribute(self) -> filament::Attribute {
        // The join row's field type tells Filament that the column holds a list.
        filament::Attribute::field("languages", |row: &Skills| &row.languages).options([
            ("php", "PHP"),
            ("go", "Go"),
            ("rust", "Rust"),
        ])
    }
}

fn pivot_actions(schema: bool) -> (CreateAction<Member>, EditAction<Member>) {
    let create = CreateAction::new().allow_pivot_attributes([MembershipAttribute::Role]);
    let edit = EditAction::new().allow_pivot_attributes([MembershipAttribute::Role]);
    if !schema {
        return (create, edit);
    }
    let fields = || {
        (
            TextInput::new(Member::name).required(true),
            Select::from_pivot_attribute(MembershipAttribute::Role),
        )
    };
    (create.schema(fields()), edit.schema(fields()))
}

async fn links() -> laravel::Result<Vec<(u64, u64, Option<String>)>> {
    let rows = || db::table("member_team").order_by(col("id").asc());
    let teams = rows().pluck::<u64>("team_id").await?;
    let members = rows().pluck::<u64>("member_id").await?;
    let roles = rows().pluck::<Option<String>>("role").await?;
    Ok(teams
        .into_iter()
        .zip(members)
        .zip(roles)
        .map(|((team, member), role)| (team, member, role))
        .collect())
}

async fn link(team: u64, member: u64, role: &str) -> laravel::Result<()> {
    db::table("member_team")
        .insert(values! {team_id: team, member_id: member, role: role})
        .await?;
    Ok(())
}

fn input(values: &Value) -> serde_json::Map<String, Value> {
    values.as_object().unwrap().clone()
}

fn with_pivot(name: &str, values: &Value) -> serde_json::Map<String, Value> {
    let mut input = input(&json!({"name": name}));
    for (key, value) in values.as_object().unwrap() {
        input.insert(format!("pivot.{key}"), value.clone());
    }
    input
}

#[laravel::test]
async fn a_members_role_stays_separate_on_each_team_when_creating_and_editing() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let (create, edit) = pivot_actions(true);
    let members = Arc::new(
        members()
            .parent_resource(teams.as_parent().relationship(Team::members))
            .actions([&create, &edit]),
    );
    let child =
        Subject::of::<Member>().resolve_using(|_| async { Member::query().first_or_fail().await });
    let owner = Arc::clone(&members);
    let run = Action::new("run").action(Method::write(move |context, _: Value| {
        let create = create.clone();
        let members = Arc::clone(&owner);
        async move {
            let pivot = &fixture()["pivot"];
            create
                .for_parent(12)
                .run(&members, &context, with_pivot("Dee", &pivot["edit"]))
                .await
        }
    }));
    let view = Page::route("/{record}").content([
        members.action("create").unwrap(),
        members.action("edit").unwrap().subject(child),
        run,
    ]);
    let app = app(Panel::new("admin")
        .resources([teams.pages([("view", view)])])
        .resources([members]));
    app.scope(async || {
        seed().await?;
        let pivot = &fixture()["pivot"];
        let member = Member::create().name("Ada").await?;
        link(12, member.id, pivot["create"]["role"].as_str().unwrap()).await?;
        let send = async |team: u64, body| {
            app.post(format!("/admin/teams/{team}"))
                .acting_as(&editor(1))
                .json(body)
                .await
        };
        let opened = send(12, open()).await.assert_ok().json();
        let props = &opened["result"]["schema"][0]["props"];
        assert_eq!(
            props["state"],
            json!({"name":"Ada", "pivot.role":pivot["create"]["role"]}),
            "{opened}"
        );
        let state = json!({"name":"Bea", "pivot.role":pivot["edit"]["role"]});
        send(
            12,
            submit("edit", state, Some(props["editBaseline"].clone())),
        )
        .await
        .assert_ok()
        .assert_json_path("result.completion.close", true);
        let state = json!({"name":"Cy", "pivot.role":pivot["create"]["role"]});
        send(7, submit("create", state, None))
            .await
            .assert_ok()
            .assert_json_path("result.completion.close", true);
        // An explicit parent wins over the parent that the page's route verified.
        send(7, common::call("run", "action", json!({}), json!({})))
            .await
            .assert_ok();
        let id = async |name: &str| {
            Member::query()
                .filter(Member::name.eq(name))
                .first_or_fail()
                .await
                .map(|member| member.id)
        };
        let role = |key: &str| Some(pivot[key]["role"].as_str().unwrap().to_owned());
        assert_eq!(
            links().await?,
            [
                (12, member.id, role("edit")),
                (7, id("Cy").await?, role("create")),
                (12, id("Dee").await?, role("edit")),
            ]
        );
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Bea");
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_checkbox_list_creates_and_edits_a_list_of_languages_on_each_link() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let fields = || {
        (
            TextInput::new(Member::name).required(true),
            CheckboxList::from_pivot_attribute(SkillAttribute::Languages),
        )
    };
    let create = CreateAction::new()
        .allow_pivot_attributes([SkillAttribute::Languages])
        .schema(fields());
    let edit = EditAction::new()
        .allow_pivot_attributes([SkillAttribute::Languages])
        .schema(fields());
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::developers))
        .actions([&create, &edit]);
    let child =
        Subject::of::<Member>().resolve_using(|_| async { Member::query().first_or_fail().await });
    let view = Page::route("/{record}").content([
        members.action("create").unwrap(),
        members.action("edit").unwrap().subject(child),
    ]);
    let app = app(Panel::new("admin")
        .resources([teams.pages([("view", view)])])
        .resources([members]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        db::table("member_team")
            .insert(values! {team_id: 7, member_id: member.id, languages: r#"["rust"]"#})
            .await?;
        let send = async |body| {
            app.post("/admin/teams/7")
                .acting_as(&editor(1))
                .json(body)
                .await
        };
        let opened = send(open()).await.assert_ok().json();
        let form = &opened["result"]["schema"][0];
        assert_eq!(
            form["props"]["state"],
            json!({"name": "Ada", "pivot.languages": ["rust"]}),
            "{opened}"
        );
        assert_eq!(
            form["schema"][1]["props"]["options"],
            json!([
                {"value": "php", "label": "PHP"},
                {"value": "go", "label": "Go"},
                {"value": "rust", "label": "Rust"},
            ])
        );
        let state = json!({"name": "Ada", "pivot.languages": ["go", "php"]});
        send(submit(
            "edit",
            state,
            Some(form["props"]["editBaseline"].clone()),
        ))
        .await
        .assert_ok()
        .assert_json_path("result.completion.close", true);
        let state = json!({"name": "Cy", "pivot.languages": ["php", "go"]});
        send(submit("create", state, None))
            .await
            .assert_ok()
            .assert_json_path("result.completion.close", true);
        let state = json!({"name": "Dee", "pivot.languages": ["cobol"]});
        send(submit("create", state, None))
            .await
            .assert_ok()
            .assert_json_path(
                "result.errors",
                json!({"pivot.languages": "The selected languages is invalid."}),
            );

        let rows = || db::table("member_team").order_by(col("id").asc());
        let members = rows().pluck::<u64>("member_id").await?;
        let languages = rows().pluck::<String>("languages").await?;
        let cy = Member::query()
            .filter(Member::name.eq("Cy"))
            .first_or_fail()
            .await?;
        assert_eq!(
            members.into_iter().zip(languages).collect::<Vec<_>>(),
            [
                (member.id, r#"["go","php"]"#.to_owned()),
                (cy.id, r#"["php","go"]"#.to_owned()),
            ]
        );
        assert!(
            !Member::query()
                .filter(Member::name.eq("Dee"))
                .exists()
                .await?
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_role_changed_since_the_edit_opened_merges_and_conflicts_like_the_members_name() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let (_, edit) = pivot_actions(true);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .actions([&edit]);
    let child =
        Subject::of::<Member>().resolve_using(|_| async { Member::query().first_or_fail().await });
    let view = Page::route("/{record}").content([members.action("edit").unwrap().subject(child)]);
    let app = app(Panel::new("admin")
        .resources([teams.pages([("view", view)])])
        .resources([members]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        link(7, member.id, "manager").await?;
        let send = async |body| {
            app.post("/admin/teams/7")
                .acting_as(&editor(1))
                .json(body)
                .await
                .assert_ok()
                .json()
        };
        let baseline =
            async || send(open()).await["result"]["schema"][0]["props"]["editBaseline"].clone();
        let set_role = async |role: &str| {
            db::table("member_team")
                .update(values! {role: role})
                .await
                .map(drop)
        };
        let role = |role: &str| vec![(7, member.id, Some(role.to_owned()))];

        // A role the editor left alone takes the saved one, as a name the editor left alone does.
        let opened = baseline().await;
        set_role("contributor").await?;
        let state = json!({"name":"Bea", "pivot.role":"manager"});
        let saved = send(submit("edit", state, Some(opened))).await;
        assert_eq!(saved["result"]["completion"]["close"], true, "{saved}");
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Bea");
        assert_eq!(links().await?, role("contributor"));

        // A changed role conflicts with a concurrent change, as a changed name does, and the
        // save writes neither the member nor its link.
        let opened = baseline().await;
        Member::find_or_fail(member.id)
            .await?
            .update()
            .name("Cy")
            .await?;
        let state = json!({"name":"Dee", "pivot.role":"contributor"});
        let conflict = send(submit("edit", state, Some(opened))).await;
        assert_eq!(
            conflict["result"]["conflict"]["fields"][0]["path"], "name",
            "{conflict}"
        );
        let opened = baseline().await;
        set_role("owner").await?;
        let state = json!({"name":"Dee", "pivot.role":"manager"});
        let conflict = send(submit("edit", state.clone(), Some(opened.clone()))).await;
        let fields = &conflict["result"]["conflict"]["fields"];
        assert_eq!(fields.as_array().map(Vec::len), Some(1), "{conflict}");
        assert_eq!(fields[0]["path"], "pivot.role");
        assert!(fields[0]["token"].is_string(), "{conflict}");
        // A select's conflict doesn't show the two values, whether it edits the record or its link.
        assert!(fields[0].get("draft").is_none() && fields[0].get("saved").is_none());
        assert!(conflict["result"].get("completion").is_none());
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Cy");
        assert_eq!(links().await?, role("owner"));

        // Keeping the draft resolves the conflict against the saved role and writes both values.
        let mut resolved = submit("edit", state, Some(opened));
        resolved["arguments"]["request"]["resolutions"] =
            json!({"pivot.role":{"choice":"draft", "token":fields[0]["token"]}});
        let saved = send(resolved).await;
        assert_eq!(saved["result"]["completion"]["close"], true, "{saved}");
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Dee");
        assert_eq!(links().await?, role("manager"));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn an_invalid_role_saves_neither_the_member_nor_its_link() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let (create, edit) = pivot_actions(false);
    let members = Arc::new(
        members()
            .parent_resource(teams.as_parent().relationship(Team::members))
            .actions([&create, &edit]),
    );
    let owner = Arc::clone(&members);
    let run = Action::new("run").action(Method::write(move |context, _: Value| {
        let (create, edit) = (create.clone(), edit.clone());
        let members = Arc::clone(&owner);
        async move {
            let member = Member::query().first_or_fail().await?;
            for values in fixture()["pivot"]["invalid"].as_array().unwrap() {
                let created = create
                    .for_parent(7)
                    .run(&members, &context, with_pivot("Bea", values))
                    .await;
                assert_eq!(created.unwrap_err().status(), 422, "{values}");
                let edited = edit
                    .for_parent(7)
                    .run(&members, &context, member.id, with_pivot("Bea", values))
                    .await;
                assert_eq!(edited.unwrap_err().status(), 422, "{values}");
            }
            let failing = EditAction::<Member>::new()
                .relationship(Team::members, |_| async { Team::find_or_fail(7).await })
                .record(member)
                .allow_pivot_attributes([MembershipAttribute::Role])
                .schema([TextInput::new(Member::name)])
                .after(|_, _| async { Err(ActionFailed.into()) });
            let failed = failing
                .run_standalone(&context, with_pivot("Bea", &json!({"role":"contributor"})))
                .await;
            assert!(failed.unwrap_err().is::<ActionFailed>());
            Ok(())
        }
    }));
    let app = app(Panel::new("admin")
        .resources([teams])
        .resources([members])
        .pages([Page::new("direct").content([run])]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        link(7, member.id, "manager").await?;
        app.post("/admin/direct")
            .acting_as(&editor(1))
            .json(common::call("run", "action", json!({}), json!({})))
            .await
            .assert_ok();
        assert_eq!(db::table("members").pluck::<String>("name").await?, ["Ada"]);
        assert_eq!(links().await?, [(7, member.id, Some("manager".to_owned()))]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn a_direct_role_stays_out_when_its_field_is_hidden_or_disabled() {
    for disabled in [false, true] {
        let teams = Resource::<_, Editor>::new(Team::query);
        let fields = || {
            let role = Select::from_pivot_attribute(MembershipAttribute::Role);
            let role = if disabled {
                role.disabled(true)
            } else {
                role.hidden(true)
            };
            (TextInput::new(Member::name), role)
        };
        let create = CreateAction::new()
            .allow_pivot_attributes([MembershipAttribute::Role])
            .schema(fields());
        let edit = EditAction::new()
            .allow_pivot_attributes([MembershipAttribute::Role])
            .schema(fields());
        let members = Arc::new(
            members()
                .parent_resource(teams.as_parent().relationship(Team::members))
                .actions([&create, &edit]),
        );
        let owner = Arc::clone(&members);
        let run = Action::new("run").action(Method::write(move |context, _: Value| {
            let (create, edit) = (create.clone(), edit.clone());
            let members = Arc::clone(&owner);
            async move {
                let member = Member::query().first_or_fail().await?;
                // Without the role, the attribute's required rule rejects the new link.
                let created = create
                    .for_parent(7)
                    .run(
                        &members,
                        &context,
                        with_pivot("Bea", &json!({"role":"manager"})),
                    )
                    .await;
                assert_eq!(created.unwrap_err().status(), 422);
                edit.for_parent(7)
                    .run(
                        &members,
                        &context,
                        member.id,
                        with_pivot("Cy", &json!({"role":"contributor"})),
                    )
                    .await?;
                Ok(())
            }
        }));
        let app = app(Panel::new("admin")
            .resources([teams])
            .resources([members])
            .pages([Page::new("direct").content([run])]));
        app.scope(async || {
            seed().await?;
            let member = Member::create().name("Ada").await?;
            link(7, member.id, "manager").await?;
            app.post("/admin/direct")
                .acting_as(&editor(1))
                .json(common::call("run", "action", json!({}), json!({})))
                .await
                .assert_ok();
            assert_eq!(db::table("members").pluck::<String>("name").await?, ["Cy"]);
            assert_eq!(links().await?, [(7, member.id, Some("manager".to_owned()))]);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the test checks the role for each caller"
)]
async fn a_role_is_hidden_or_locked_for_a_caller_who_may_not_see_or_change_it() {
    for user in [8, 9] {
        let hidden = user == 8;
        let teams = Resource::<_, Editor>::new(Team::query);
        let (create, edit) = pivot_actions(true);
        let members = Arc::new(
            members()
                .parent_resource(teams.as_parent().relationship(Team::members))
                .actions([&create, &edit]),
        );
        let child = Subject::of::<Member>()
            .resolve_using(|_| async { Member::query().first_or_fail().await });
        let view = Page::route("/{record}").content([
            members.action("create").unwrap(),
            members.action("edit").unwrap().subject(child),
        ]);
        let owner = Arc::clone(&members);
        let run = Action::new("run").action(Method::write(move |context, _: Value| {
            let edit = edit.clone();
            let members = Arc::clone(&owner);
            async move {
                let member = Member::query().first_or_fail().await?;
                let edited = edit
                    .for_parent(7)
                    .run(
                        &members,
                        &context,
                        member.id,
                        with_pivot("Bea", &json!({"role":"contributor"})),
                    )
                    .await;
                assert_eq!(edited.unwrap_err().status(), 422);
                Ok(())
            }
        }));
        let app = app(Panel::new("admin")
            .resources([teams.pages([("view", view)])])
            .resources([members])
            .pages([Page::new("direct").content([run])]));
        app.scope(async || {
            seed().await?;
            let member = Member::create().name("Ada").await?;
            link(7, member.id, "manager").await?;
            let send = async |body| {
                app.post("/admin/teams/7")
                    .acting_as(&editor(user))
                    .json(body)
                    .await
                    .assert_ok()
                    .json()
            };
            let assert_restricted = |content: &Value| {
                let field = &content["result"]["schema"][0]["schema"][1];
                if hidden {
                    assert_eq!(field["hidden"], true, "{content}");
                } else {
                    assert_eq!(field["props"]["disabled"], true, "{content}");
                }
            };
            let mut prepare = open();
            prepare["component"] = json!("create");
            assert_restricted(&send(prepare).await);
            let forged = json!({"name":"Bea", "pivot.role":"contributor"});
            let rejected = send(submit("create", forged.clone(), None)).await;
            assert!(
                rejected["result"]["errors"]["pivot.role"].is_string(),
                "{rejected}"
            );
            let opened = send(open()).await;
            assert_restricted(&opened);
            let props = &opened["result"]["schema"][0]["props"];
            let filled = if hidden {
                json!({"name":"Ada"})
            } else {
                json!({"name":"Ada", "pivot.role":"manager"})
            };
            assert_eq!(props["state"], filled, "{opened}");
            let baseline = props["editBaseline"].clone();
            let rejected = send(submit("edit", forged, Some(baseline.clone()))).await;
            assert!(
                rejected["result"]["errors"]["pivot.role"].is_string(),
                "{rejected}"
            );
            if !hidden {
                assert_eq!(rejected["result"]["errors"]["pivot.role"], "Role locked.");
            }
            assert_eq!(db::table("members").pluck::<String>("name").await?, ["Ada"]);
            assert_eq!(links().await?, [(7, member.id, Some("manager".to_owned()))]);
            app.post("/admin/direct")
                .acting_as(&editor(user))
                .json(common::call("run", "action", json!({}), json!({})))
                .await
                .assert_ok();
            let mut state = filled;
            state["name"] = json!("Cy");
            let saved = send(submit("edit", state, Some(baseline))).await;
            assert_eq!(saved["result"]["completion"]["close"], true, "{saved}");
            let saved = send(submit("create", json!({"name":"Dee"}), None)).await;
            assert_eq!(saved["result"]["completion"]["close"], true, "{saved}");
            assert_eq!(Member::find_or_fail(member.id).await?.name, "Cy");
            let roles: Vec<_> = links().await?.into_iter().map(|link| link.2).collect();
            assert_eq!(roles, [Some("manager".to_owned()), None]);
            Ok::<_, laravel::Error>(())
        })
        .await
        .unwrap();
    }
}

#[laravel::test]
async fn a_role_field_needs_a_related_action_that_allows_the_role_on_a_many_to_many_relationship() {
    let unlisted =
        "allow pivot attribute [pivot.role] on the action using `allow_pivot_attributes()`";
    let role = || Select::from_pivot_attribute(MembershipAttribute::Role);
    let create = CreateAction::new().schema((TextInput::new(Member::name), role()));
    let attach = AttachAction::<Team, Member>::new()
        .relationship(Team::members, Member::name);
    let picker = attach.get_record_select();
    let attach = attach.schema([picker, role()]);
    let teams = Arc::new(Resource::<_, Editor>::new(Team::query).actions([&attach]));
    let members = Arc::new(
        members()
            .parent_resource(teams.as_parent().relationship(Team::members))
            .actions([&create]),
    );
    let owner = Arc::clone(&members);
    let run = Action::new("run").action(Method::write(move |context, _: Value| {
        let create = create.clone();
        let members = Arc::clone(&owner);
        async move {
            let member = Member::query().first_or_fail().await?;
            let created = create
                .for_parent(7)
                .run(
                    &members,
                    &context,
                    with_pivot("Bea", &json!({"role":"manager"})),
                )
                .await;
            assert!(created.unwrap_err().to_string().contains(unlisted));
            let outside = EditAction::<Member>::new()
                .record(member)
                .allow_pivot_attributes([MembershipAttribute::Role])
                .schema((TextInput::new(Member::name), role()))
                .run_standalone(&context, with_pivot("Bea", &json!({"role":"manager"})))
                .await;
            assert!(outside.unwrap_err().to_string().contains(unlisted));
            let reports = CreateAction::<Member>::new()
                .relationship(Team::reports, |_| async { Team::find_or_fail(7).await })
                .allow_pivot_attributes([MembershipAttribute::Role])
                .schema([TextInput::new(Member::name)])
                .run_standalone(&context, input(&json!({"name":"Bea"})))
                .await;
            assert!(reports.unwrap_err().to_string().contains("many-to-many"));
            Ok(())
        }
    }));
    let app = app(Panel::new("admin")
        .resources([Arc::clone(&teams)])
        .resources([members])
        .pages([Page::new("direct").content([run])]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        app.post("/admin/direct")
            .acting_as(&editor(1))
            .json(common::call("run", "action", json!({}), json!({})))
            .await
            .assert_ok();
        let data = input(&json!({"recordId":[member.id.to_string()], "pivot.role":"manager"}));
        let attached = attach.run(&teams, &editor(1), 7, data).await;
        assert!(attached.unwrap_err().to_string().contains(unlisted));
        assert_eq!(db::table("members").pluck::<String>("name").await?, ["Ada"]);
        assert_eq!(links().await?, []);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}
