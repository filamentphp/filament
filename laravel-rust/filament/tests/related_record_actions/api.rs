use std::panic::{AssertUnwindSafe, catch_unwind};

use filament::Panel;
use filament::actions::{ActionReceipts, CreateAction, DeleteAction, EditAction, ResultContext};
use filament::resources::{Api, Attribute, DataSource, Resource};
use laravel::db;
use laravel::model::Users;
use laravel::testing::prelude::*;

use super::{
    Editor, Member, MembershipAttribute, Team, app, common, editor, fixture, members, migrations,
    pivot_actions, seed,
};

const MEDIA_TYPE: &str = "application/vnd.api+json";

#[laravel::test]
async fn only_nested_writes_run_the_registered_child_actions() {
    let case = fixture();
    for relationship in case["relationships"].as_array().unwrap() {
        let teams = Resource::<_, Editor>::new(Team::query)
            .authorize_record_using(|user: &Editor, _: &Team| user.id != 5);
        let members = match relationship.as_str().unwrap() {
            "reports" => members().parent_resource(teams.as_parent().relationship(Team::reports)),
            "members" => members().parent_resource(teams.as_parent().relationship(Team::members)),
            _ => panic!("unknown relationship"),
        };
        let create = CreateAction::new().mutate_data_using(|context, mut data| async move {
            assert_eq!(context.parent_subject::<Team>()?.unwrap().id, 7);
            data["name"] = data["name"].as_str().unwrap().to_uppercase().into();
            Ok(data)
        });
        let members = members
            .attributes([Attribute::new(Member::name)])
            .actions([&create, &EditAction::new(), &DeleteAction::new()])
            .api(Api::new().create(true).update(true).delete(true));
        let app = app(Panel::new("staff").resources([members]).resources([teams]));
        app.scope(async || {
            seed().await?;
            let post = async |path: &str, user| {
                app.post(format!("/api/staff/{path}"))
                    .acting_as(&editor(user))
                    .header("Content-Type", MEDIA_TYPE)
                    .body(json!({"data":{"type":"members","attributes":case["create"]}}).to_string())
                    .await
            };
            assert!(matches!(post("members", 1).await.status().as_u16(), 404 | 405));
            post("teams/7/members", 5).await.assert_forbidden();
            post("teams/7/members", 2).await.assert_forbidden();
            post("teams/7/members", 1).await.assert_status(201);
            let team = Team::find_or_fail(7).await?;
            let member = if relationship == "reports" {
                team.reports().first_or_fail().await?
            } else {
                team.members().query().first_or_fail().await?
            };
            assert_eq!(member.name, "ADA");
            let patch = async |base: &str, stale: bool| {
                let meta = if stale { json!({"readIdentifier":"stale"}) } else { json!({}) };
                app.patch(format!("/api/staff/{base}/{}", member.id))
                    .acting_as(&editor(1))
                    .header("Content-Type", MEDIA_TYPE)
                    .body(json!({"data":{"type":"members","id":member.id.to_string(),"attributes":case["edit"]},"meta":meta}).to_string())
                    .await
            };
            assert!(matches!(patch("members", false).await.status().as_u16(), 404 | 405));
            patch("teams/12/members", false).await.assert_not_found();
            patch("teams/12/members", true).await.assert_not_found();
            patch("teams/7/members", true).await.assert_status(409);
            patch("teams/7/members", false).await.assert_ok();
            assert_eq!(Member::find_or_fail(member.id).await?.name, "Bea");
            let delete = async |base: &str| app.delete(format!("/api/staff/{base}/{}", member.id)).acting_as(&editor(1)).await;
            assert!(matches!(delete("members").await.status().as_u16(), 404 | 405));
            delete("teams/12/members").await.assert_not_found();
            delete("teams/7/members").await.assert_ok();
            assert_eq!(Member::query().count().await?, 0);
            Ok::<_, laravel::Error>(())
        }).await.unwrap();
    }
}

#[cfg(feature = "agents")]
async fn assistant(request: laravel::http::Request) -> laravel::Result<laravel::http::Response> {
    super::agent_tools::handle(request, "staff").await
}

#[cfg(feature = "agents")]
fn assistant_app(panel: Panel) -> laravel::Application {
    common::configure([panel])
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.post("/assistant", assistant);
            });
        })
        .with_migrations(migrations())
        .create()
}

#[cfg(feature = "agents")]
fn properties(tool: &serde_json::Value) -> Vec<String> {
    tool["parameters"]["properties"]
        .as_object()
        .unwrap()
        .keys()
        .cloned()
        .collect()
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn nested_agent_tools_read_each_teams_role_as_the_nested_api_does() {
    let read = &fixture()["pivot"]["read"];
    // Editor 5 may not view the second team.
    let teams = Resource::<_, Editor>::new(Team::query)
        .authorize_record_using(|user: &Editor, team: &Team| user.id != 5 || team.id != 12);
    let members = members()
        .parent_resource(
            teams
                .as_parent()
                .relationship(Team::members)
                .allow_pivot_attributes([MembershipAttribute::Role]),
        )
        .attributes([Attribute::new(Member::name)])
        .api(Api::new());
    let app = assistant_app(Panel::new("staff").resources([members]).resources([teams]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        let outsider = Member::create().name("Bea").await?;
        let links = read["links"].as_array().unwrap();
        for link in links {
            db::table("member_team")
                .insert(db::values! {team_id: link["parent"].as_u64().unwrap(), member_id: member.id, role: link["pivot"]["role"].as_str().unwrap()})
                .await?;
        }
        let resources = json!({"members":["read", "list"]});
        let ask = async |user: u64, input: serde_json::Value| {
            app.post("/assistant")
                .acting_as(&editor(user))
                .json(input)
                .await
                .assert_ok()
                .json()
        };
        let call = async |user: u64, tool: &str, arguments: serde_json::Value| {
            ask(user, json!({"resources":resources, "tool":tool, "arguments":arguments})).await["result"].clone()
        };
        let get = async |user: u64, path: String| {
            app.get(format!("/api/staff/teams/{path}"))
                .acting_as(&editor(user))
                .header("Accept", MEDIA_TYPE)
                .await
                .json()
        };

        let offered = ask(1, json!({"resources":resources})).await;
        let tool = |name: &str| {
            offered["tools"]
                .as_array()
                .unwrap()
                .iter()
                .find(|tool| tool["name"] == name)
                .unwrap()
                .clone()
        };
        assert_eq!(properties(&tool("members_read")), ["team", "key", "fields"]);
        let list = tool("members_list");
        assert_eq!(
            list["parameters"]["properties"]["team"],
            json!({"type":"string", "description":"The key of the team this member belongs to."})
        );
        assert!(list["parameters"]["required"].as_array().unwrap().contains(&json!("team")), "{list}");
        assert!(list["description"].as_str().unwrap().contains(" Name the parent record by key in `team`. "), "{list}");

        // The same tools read under one team, then another, then the first again.
        for link in links.iter().chain([&links[0]]) {
            let team = link["parent"].to_string();
            let listed = call(1, "members_list", json!({"team":team})).await;
            assert_eq!(listed, get(1, format!("{team}/members")).await);
            assert_eq!(listed["data"][0]["meta"]["pivot"], link["pivot"]);
            assert_eq!(
                call(1, "members_read", json!({"team":team, "key":member.id.to_string(), "fields":{"members":[]}})).await,
                get(1, format!("{team}/members/{}?fields[members]=", member.id)).await
            );
        }

        for (team, key, status) in [("7", outsider.id, "404"), ("99", member.id, "404"), ("12", member.id, "403")] {
            let expected = get(5, format!("{team}/members/{key}")).await;
            assert_eq!(expected["errors"][0]["status"], status, "{team}");
            assert_eq!(call(5, "members_read", json!({"team":team, "key":key.to_string()})).await, expected, "{team}");
        }

        assert_eq!(
            call(1, "members_read", json!({"team":"7/", "key":member.id.to_string()})).await,
            json!({"errors":[{"status":"404", "title":"Not Found"}]})
        );
        assert_eq!(
            call(1, "members_list", json!({})).await,
            json!({"errors":[{"status":"404", "title":"Not Found"}]})
        );
        assert_eq!(
            call(1, "members_list", json!({"team":7})).await,
            json!({"errors":[{"status":"400", "title":"Bad Request"}]})
        );
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[cfg(feature = "agents")]
#[laravel::test]
#[expect(
    clippy::too_many_lines,
    reason = "the creates and edits share one member and its links"
)]
async fn nested_agent_tools_create_and_edit_a_members_role_on_one_team_as_the_nested_api_does() {
    let pivot = &fixture()["pivot"];
    // Editor 5 may not view the second team.
    let teams = Resource::<_, Editor>::new(Team::query)
        .authorize_record_using(|user: &Editor, team: &Team| user.id != 5 || team.id != 12);
    let (create, edit) = pivot_actions(false);
    let members = members()
        .parent_resource(
            teams
                .as_parent()
                .relationship(Team::members)
                .allow_pivot_attributes([MembershipAttribute::Role]),
        )
        .attributes([Attribute::new(Member::name)])
        .actions([&create, &edit])
        .api(Api::new().create(true).update(true));
    let app = assistant_app(Panel::new("staff").resources([members]).resources([teams]));
    app.scope(async || {
        seed().await?;
        let resources = json!({"members":["create", "update"]});
        let ask = async |user: u64, input: serde_json::Value| {
            app.post("/assistant")
                .acting_as(&editor(user))
                .json(input)
                .await
                .assert_ok()
                .json()
        };
        let call = async |user: u64, tool: &str, arguments: serde_json::Value| {
            ask(user, json!({"resources":resources, "tool":tool, "arguments":arguments})).await["result"].clone()
        };
        let write = async |user: u64, method: &str, path: &str, data: serde_json::Value| {
            let mut document = json!({"type":"members"});
            document.as_object_mut().unwrap().extend(data.as_object().unwrap().clone());
            let url = format!("/api/staff/teams/{path}");
            let request = if method == "POST" { app.post(url) } else { app.patch(url) };
            request
                .acting_as(&editor(user))
                .header("Content-Type", MEDIA_TYPE)
                .body(json!({"data":document}).to_string())
                .await
                .json()
        };

        let offered = ask(1, json!({"resources":resources})).await;
        let tool = |name: &str| {
            offered["tools"]
                .as_array()
                .unwrap()
                .iter()
                .find(|tool| tool["name"] == name)
                .unwrap()
                .clone()
        };
        let created = tool("members_create");
        assert_eq!(properties(&created), ["team", "attributes", "meta"]);
        let required = created["parameters"]["required"].as_array().unwrap();
        assert!(required.contains(&json!("team")) && required.contains(&json!("attributes")), "{created}");
        let roles = created["parameters"]["properties"]["meta"]["properties"]["pivot"]["properties"]["role"]["enum"]
            .as_array()
            .cloned()
            .unwrap_or_default();
        for role in ["manager", "contributor", "viewer"] {
            assert!(roles.contains(&json!(role)), "{created}");
        }
        assert_eq!(properties(&tool("members_update")), ["team", "key", "attributes", "meta"]);

        for values in pivot["invalid"].as_array().unwrap() {
            assert_eq!(
                call(1, "members_create", json!({"team":"7", "attributes":{"name":"Ada"}, "meta":{"pivot":values}})).await,
                write(1, "POST", "7/members", json!({"attributes":{"name":"Ada"}, "meta":{"pivot":values}})).await
            );
        }
        assert_eq!(
            call(1, "members_create", json!({"team":"7", "attributes":{"name":"Ada", "pivot":pivot["create"]}})).await["errors"][0]["source"]["pointer"],
            "/data/attributes/pivot"
        );
        for meta in [json!({"pivot":"manager"}), json!({"pivot":["manager"]}), json!({"pivot":pivot["create"], "role":"manager"})] {
            assert_eq!(
                call(1, "members_create", json!({"team":"7", "attributes":{"name":"Ada"}, "meta":meta})).await,
                json!({"meta":{"outcome":"rejected"}, "errors":[{"status":"400", "title":"Bad Request"}]}),
                "{meta}"
            );
        }
        assert_eq!(
            call(1, "members_create", json!({"attributes":{"name":"Ada"}, "meta":{"pivot":pivot["create"]}})).await["errors"][0]["status"],
            "404"
        );
        assert_eq!(Member::query().count().await?, 0);

        let saved = call(1, "members_create", json!({"team":"7", "attributes":{"name":"Ada"}, "meta":{"pivot":pivot["create"]}})).await;
        assert_eq!(saved["meta"]["outcome"], "success", "{saved}");
        assert_eq!(saved["data"]["meta"]["pivot"], pivot["create"]);
        let member = Team::find_or_fail(7).await?.members().query().first_or_fail().await?;
        let role = |key: &str| pivot[key]["role"].as_str().unwrap().to_owned();
        db::table("member_team")
            .insert(db::values! {team_id: 12_u64, member_id: member.id, role: role("create")})
            .await?;
        let id = member.id.to_string();
        let update = |team: &str, key: &str, name: &str, meta: Option<serde_json::Value>| {
            let mut arguments = json!({"team":team, "key":key, "attributes":{"name":name}});
            if let Some(meta) = meta {
                arguments["meta"] = meta;
            }
            arguments
        };

        assert_eq!(
            call(1, "members_update", update("12", &id, "Bea", Some(json!({"pivot":pivot["edit"]})))).await["data"]["meta"]["pivot"],
            pivot["edit"]
        );
        assert_eq!(call(1, "members_update", update("7", &id, "Cy", None)).await["meta"]["outcome"], "success");
        let rows = || db::table("member_team").order_by(db::col("team_id").asc());
        assert_eq!(rows().pluck::<u64>("team_id").await?, [7, 12]);
        assert_eq!(rows().pluck::<String>("role").await?, [role("create"), role("edit")]);

        let outsider = Member::create().name("Dee").await?.id.to_string();
        assert_eq!(
            call(1, "members_update", update("12", &outsider, "Bea", None)).await,
            write(1, "PATCH", &format!("12/members/{outsider}"), json!({"id":outsider, "attributes":{"name":"Bea"}})).await
        );

        // Editor 9 may not change roles on the first team.
        let locked = call(9, "members_update", update("7", &id, "Dee", Some(json!({"pivot":pivot["edit"]})))).await;
        assert_eq!(
            locked,
            write(9, "PATCH", &format!("7/members/{id}"), json!({"id":id, "attributes":{"name":"Dee"}, "meta":{"pivot":pivot["edit"]}})).await
        );
        assert_eq!(locked["errors"][0]["detail"], "Role locked.");
        assert_eq!(locked["errors"][0]["source"]["pointer"], "/data/meta/pivot/role");

        assert_eq!(
            call(5, "members_update", update("12", &id, "Dee", Some(json!({"pivot":pivot["create"]})))).await["errors"][0]["status"],
            "403"
        );
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Cy");
        assert_eq!(rows().pluck::<String>("role").await?, [role("create"), role("edit")]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[cfg(feature = "agents")]
#[test]
fn agent_tool_writes_refuse_an_action_that_belongs_to_a_parent_the_tool_has_no_argument_for() {
    let create =
        CreateAction::new().relationship(Team::reports, |_| async { Team::find_or_fail(7).await });
    let result = catch_unwind(AssertUnwindSafe(|| {
        members()
            .attributes([Attribute::new(Member::name)])
            .actions([&create])
            .api(Api::new())
    }));
    let Err(error) = result else {
        panic!("an action with its own parent must be refused");
    };
    let message = error
        .downcast_ref::<String>()
        .map(String::as_str)
        .or_else(|| error.downcast_ref::<&str>().copied())
        .unwrap_or_default();
    assert!(
        message.contains(
            "configure the parent on the child resource, not the registered action [create]"
        ),
        "{message}"
    );
}

#[cfg(feature = "agents")]
#[laravel::test]
async fn agent_tools_refuse_a_parent_argument_that_another_argument_already_uses() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let members = members()
        .parent_resource(
            teams
                .as_parent()
                .relationship(Team::members)
                .inverse_relationship("page"),
        )
        .attributes([Attribute::new(Member::name)])
        .api(Api::new());
    let app = assistant_app(Panel::new("staff").resources([members]).resources([teams]));
    let response = app
        .post("/assistant")
        .acting_as(&editor(1))
        .json(json!({"resources": {"members": ["read"]}}))
        .await;
    response.assert_status(500);
    assert!(
        response
            .text()
            .contains("the agent tools on [members] can't take the parent argument [page]"),
        "{}",
        response.text()
    );
}

#[laravel::test]
async fn tenant_and_parent_both_scope_the_retry_and_its_result() {
    let teams = Resource::<_, Editor>::new(Team::query).scope_to_tenant(false);
    let create = CreateAction::new()
        .retryable(true)
        .authorize_result_using(|_: &Editor, _: ResultContext<'_, ()>| true);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .attributes([Attribute::new(Member::name)])
        .actions([&create])
        .api(Api::new().create(true));
    let panel = Panel::new("staff")
        .can_access_panel::<Editor>(true)
        .tenant::<Team>()
        .scope_model_to_tenant::<Member>()
        .resources([teams])
        .resources([members]);
    let app = common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_auth(|auth, _| {
            auth.session::<Users<Editor>>();
        })
        .with_providers(|providers| {
            providers.add(panel.clone());
        })
        .with_migrations(migrations())
        .create();
    app.scope(async || {
        db::migrate().await?;
        db::default_connection()?.transaction(ActionReceipts::migrate).await?;
        seed().await?;
        let inspection = panel.inspect().await?;
        let api = &inspection.facts()["resources"]["members"]["actions"]["create"]["api"];
        assert_eq!(api["route"], "POST /api/staff/{tenant}/teams/{team}/members");
        assert_eq!(api["results"]["route"], "GET /api/staff/{tenant}/teams/{team}/members/actions/create/results/{requestId}");
        let post = async |tenant, team| app.post(format!("/api/staff/{tenant}/teams/{team}/members"))
            .acting_as(&editor(1)).header("Content-Type", MEDIA_TYPE)
            .body(json!({"data":{"type":"members","attributes":fixture()["create"]},"meta":{"requestId":"new-member"}}).to_string()).await;
        post(12, 7).await.assert_status(201);
        post(12, 7).await.assert_ok().assert_json_path("meta.outcome", "success");
        assert_eq!(Member::query().count().await?, 1);
        assert_eq!(Team::find_or_fail(7).await?.members().query().first_or_fail().await?.team_id, Some(12));
        let read = async |base: &str| app.get(format!("/api/staff/{base}/members/actions/create/results/new-member")).acting_as(&editor(1)).await;
        read("12").await.assert_not_found();
        read("12/teams/12").await.assert_not_found();
        read("7/teams/7").await.assert_not_found();
        read("12/teams/7").await.assert_ok().assert_json_path("meta.outcome", "success");
        post(12, 12).await.assert_status(201);
        assert_eq!(Member::query().count().await?, 2);
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}

#[laravel::test]
async fn nested_writes_set_roles_through_the_pivot_meta() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let (create, edit) = pivot_actions(false);
    let members = members()
        .parent_resource(teams.as_parent().relationship(Team::members))
        .attributes([Attribute::new(Member::name)])
        .actions([&create, &edit])
        .api(Api::new().create(true).update(true));
    let app = app(Panel::new("staff").resources([members]).resources([teams]));
    app.scope(async || {
        seed().await?;
        let pivot = &fixture()["pivot"];
        let write = async |user, method: &str, path: &str, data: serde_json::Value| {
            let mut document = json!({"type":"members"});
            document.as_object_mut().unwrap().extend(data.as_object().unwrap().clone());
            let url = format!("/api/staff/teams/{path}");
            let request = if method == "POST" { app.post(url) } else { app.patch(url) };
            request
                .acting_as(&editor(user))
                .header("Content-Type", MEDIA_TYPE)
                .body(json!({"data":document}).to_string())
                .await
        };
        let first_key = |values: &serde_json::Value| {
            values.as_object().unwrap().keys().next().unwrap().clone()
        };
        for values in pivot["invalid"].as_array().unwrap() {
            write(1, "POST", "7/members", json!({"attributes":{"name":"Ada"}, "meta":{"pivot":values}}))
                .await
                .assert_status(422)
                .assert_json_path("errors.0.source.pointer", format!("/data/meta/pivot/{}", first_key(values)));
        }
        write(1, "POST", "7/members", json!({"attributes":{"name":"Ada", "pivot":pivot["create"]}}))
            .await
            .assert_status(422)
            .assert_json_path("errors.0.source.pointer", "/data/attributes/pivot");
        write(1, "POST", "7/members", json!({"attributes":{"name":"Ada", "role":pivot["create"]["role"]}}))
            .await
            .assert_status(422)
            .assert_json_path("errors.0.source.pointer", "/data/attributes/role");
        write(1, "POST", "7/members", json!({"attributes":{"name":"Ada"}, "meta":{"pivot":pivot["create"], "role":"manager"}}))
            .await
            .assert_status(400);
        assert_eq!(Member::query().count().await?, 0);
        write(1, "POST", "7/members", json!({"attributes":{"name":"Ada"}, "meta":{"pivot":pivot["create"]}}))
            .await
            .assert_status(201);
        let member = Team::find_or_fail(7).await?.members().query().first_or_fail().await?;
        let role = |key: &str| pivot[key]["role"].as_str().unwrap().to_owned();
        db::table("member_team")
            .insert(db::values! {team_id: 12_u64, member_id: member.id, role: role("create")})
            .await?;
        let id = member.id.to_string();
        for values in pivot["invalid"].as_array().unwrap() {
            write(1, "PATCH", &format!("12/members/{id}"), json!({"id":id, "attributes":{"name":"Bea"}, "meta":{"pivot":values}}))
                .await
                .assert_status(422)
                .assert_json_path("errors.0.source.pointer", format!("/data/meta/pivot/{}", first_key(values)));
        }
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Ada");
        write(1, "PATCH", &format!("12/members/{id}"), json!({"id":id, "attributes":{"name":"Bea"}, "meta":{"pivot":pivot["edit"]}}))
            .await
            .assert_ok();
        write(1, "PATCH", &format!("7/members/{id}"), json!({"id":id, "attributes":{"name":"Cy"}}))
            .await
            .assert_ok();
        write(9, "PATCH", &format!("7/members/{id}"), json!({"id":id, "attributes":{"name":"Dee"}, "meta":{"pivot":pivot["edit"]}}))
            .await
            .assert_status(422)
            .assert_json_path("errors.0.source.pointer", "/data/meta/pivot/role")
            .assert_json_path("errors.0.detail", "Role locked.");
        assert_eq!(Member::find_or_fail(member.id).await?.name, "Cy");
        let rows = || db::table("member_team").order_by(db::col("team_id").asc());
        assert_eq!(rows().pluck::<u64>("team_id").await?, [7, 12]);
        assert_eq!(rows().pluck::<String>("role").await?, [role("create"), role("edit")]);
        Ok::<_, laravel::Error>(())
    }).await.unwrap();
}

#[laravel::test]
async fn a_write_outside_a_relationship_refuses_pivot_meta() {
    let members = members()
        .attributes([Attribute::new(Member::name)])
        .actions([&CreateAction::new()])
        .api(Api::new().create(true));
    let app = app(Panel::new("staff").resources([members]));
    app.scope(async || {
        seed().await?;
        let post = async |data: serde_json::Value| {
            app.post("/api/staff/members")
                .acting_as(&editor(1))
                .header("Content-Type", MEDIA_TYPE)
                .body(json!({"data":data}).to_string())
                .await
        };
        let pivot = &fixture()["pivot"]["create"];
        post(json!({"type":"members", "attributes":{"name":"Ada"}, "meta":{"pivot":pivot}}))
            .await
            .assert_status(400);
        assert_eq!(Member::query().count().await?, 0);
        post(json!({"type":"members", "attributes":{"name":"Ada"}}))
            .await
            .assert_status(201);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn nested_reads_show_each_teams_role_in_the_pivot_meta() {
    let read = &fixture()["pivot"]["read"];
    let teams = Resource::<_, Editor>::new(Team::query);
    let members = members()
        .parent_resource(
            teams
                .as_parent()
                .relationship(Team::members)
                .allow_pivot_attributes([MembershipAttribute::Role]),
        )
        .attributes([Attribute::new(Member::name)])
        .api(Api::new());
    let app = app(Panel::new("staff")
        .open_api(true)
        .resources([members])
        .resources([teams]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        Member::create().name("Bea").await?;
        let links = read["links"].as_array().unwrap();
        for link in links {
            db::table("member_team")
                .insert(db::values! {team_id: link["parent"].as_u64().unwrap(), member_id: member.id, role: link["pivot"]["role"].as_str().unwrap()})
                .await?;
        }
        // A later link to the same team doesn't replace the first link's role.
        db::table("member_team")
            .insert(db::values! {team_id: links[0]["parent"].as_u64().unwrap(), member_id: member.id, role: "viewer"})
            .await?;
        let get = async |user, path: String| {
            app.get(format!("/api/staff/teams/{path}"))
                .acting_as(&editor(user))
                .header("Accept", MEDIA_TYPE)
                .await
        };
        for link in links {
            let parent = &link["parent"];
            get(1, format!("{parent}/members"))
                .await
                .assert_ok()
                .assert_json_count_at("data", 1)
                .assert_json_path("data.0.meta.pivot", &link["pivot"]);
            get(1, format!("{parent}/members/{}?fields[members]=", member.id))
                .await
                .assert_ok()
                .assert_json_path("data.attributes", json!({}))
                .assert_json_path("data.meta.pivot", &link["pivot"]);
        }
        let document = app
            .get("/api/staff/openapi.json")
            .acting_as(&editor(1))
            .await
            .assert_ok()
            .json();
        let schema = &document["paths"]["/api/staff/teams/{team}/members"]["get"]["responses"]["200"]["content"][MEDIA_TYPE]["schema"];
        let pivot = &schema["properties"]["data"]["items"]["properties"]["meta"]["properties"]["pivot"];
        assert_eq!(pivot["type"], "object", "{schema}");
        assert_eq!(pivot["additionalProperties"], false, "{schema}");
        let roles = pivot["properties"]["role"]["enum"].as_array().cloned().unwrap_or_default();
        for role in ["manager", "contributor", "viewer"] {
            assert!(roles.contains(&json!(role)), "{schema}");
        }
        let hidden = read["hiddenFrom"].as_u64().unwrap();
        for link in links {
            let parent = &link["parent"];
            get(hidden, format!("{parent}/members"))
                .await
                .assert_ok()
                .assert_json_path("data.0.id", member.id.to_string())
                .assert_json_missing_path("data.0.meta.pivot");
            get(hidden, format!("{parent}/members/{}", member.id))
                .await
                .assert_ok()
                .assert_json_missing_path("data.meta.pivot");
        }
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn nested_reads_take_a_role_only_from_links_that_the_relationship_keeps() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let members = members()
        .parent_resource(
            teams
                .as_parent()
                .relationship(Team::leads)
                .allow_pivot_attributes([MembershipAttribute::Role]),
        )
        .attributes([Attribute::new(Member::name)])
        .api(Api::new());
    let app = app(Panel::new("staff").resources([members]).resources([teams]));
    app.scope(async || {
        seed().await?;
        let member = Member::create().name("Ada").await?;
        for role in ["viewer", "manager"] {
            db::table("member_team")
                .insert(db::values! {team_id: 12_u64, member_id: member.id, role: role})
                .await?;
        }
        app.get(format!("/api/staff/teams/12/members/{}", member.id))
            .acting_as(&editor(1))
            .header("Accept", MEDIA_TYPE)
            .await
            .assert_ok()
            .assert_json_path("data.meta.pivot", json!({"role":"manager"}));
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[laravel::test]
async fn nested_writes_return_the_saved_links_role() {
    let pivot = &fixture()["pivot"];
    let teams = Resource::<_, Editor>::new(Team::query);
    let (create, edit) = pivot_actions(false);
    let members = members()
        .parent_resource(
            teams
                .as_parent()
                .relationship(Team::members)
                .allow_pivot_attributes([MembershipAttribute::Role]),
        )
        .attributes([Attribute::new(Member::name)])
        .actions([&create, &edit])
        .api(Api::new().create(true).update(true));
    let app = app(Panel::new("staff").resources([members]).resources([teams]));
    app.scope(async || {
        seed().await?;
        let write = async |method: &str, path: &str, data: serde_json::Value| {
            let mut document = json!({"type":"members"});
            document.as_object_mut().unwrap().extend(data.as_object().unwrap().clone());
            let url = format!("/api/staff/teams/{path}");
            let request = if method == "POST" { app.post(url) } else { app.patch(url) };
            request
                .acting_as(&editor(1))
                .header("Content-Type", MEDIA_TYPE)
                .body(json!({"data":document}).to_string())
                .await
        };
        write("POST", "7/members", json!({"attributes":{"name":"Ada"}, "meta":{"pivot":pivot["create"]}}))
            .await
            .assert_status(201)
            .assert_json_path("data.meta.pivot", &pivot["create"]);
        let member = Team::find_or_fail(7).await?.members().query().first_or_fail().await?;
        db::table("member_team")
            .insert(db::values! {team_id: 12_u64, member_id: member.id, role: pivot["create"]["role"].as_str().unwrap()})
            .await?;
        let id = member.id.to_string();
        write("PATCH", &format!("12/members/{id}"), json!({"id":id, "attributes":{"name":"Bea"}, "meta":{"pivot":pivot["edit"]}}))
            .await
            .assert_ok()
            .assert_json_path("data.meta.pivot", &pivot["edit"]);
        Ok::<_, laravel::Error>(())
    })
    .await
    .unwrap();
}

#[test]
fn registration_allows_read_pivot_attributes_only_on_declared_columns_of_a_many_to_many_relationship()
 {
    let register = |relationship: &str, attributes: Vec<MembershipAttribute>| {
        let teams = Resource::<_, Editor>::new(Team::query);
        let parent = teams.as_parent();
        let members = match relationship {
            "reports" => members().parent_resource(
                parent
                    .relationship(Team::reports)
                    .allow_pivot_attributes([MembershipAttribute::Role])
                    .allow_pivot_attributes(attributes),
            ),
            "guests" => members().parent_resource(
                parent
                    .relationship(Team::guests)
                    .allow_pivot_attributes(attributes),
            ),
            _ => members().parent_resource(
                parent
                    .relationship(Team::members)
                    .allow_pivot_attributes(attributes),
            ),
        };
        Panel::new("staff").resources([teams]).resources([members])
    };
    let role = MembershipAttribute::Role;
    for (relationship, attributes, message) in [
        (
            "reports",
            vec![role],
            "pivot attributes require a many-to-many relationship",
        ),
        (
            "guests",
            vec![role],
            "declare pivot column [role] on the relationship's join row",
        ),
        (
            "members",
            vec![role, role],
            "invalid or duplicate pivot attribute [role]",
        ),
    ] {
        let error = catch_unwind(AssertUnwindSafe(|| register(relationship, attributes)))
            .expect_err("registration fails");
        let panic = error
            .downcast_ref::<String>()
            .cloned()
            .or_else(|| error.downcast_ref::<&str>().map(|text| (*text).to_owned()))
            .unwrap_or_default();
        assert!(panic.contains(message), "{relationship}: {panic}");
    }
    // An empty list clears the attributes.
    register("reports", Vec::new());
}

#[test]
#[should_panic(expected = "pivot attributes require a many-to-many relationship")]
fn a_data_source_refuses_read_pivot_attributes() {
    let teams = Resource::<_, Editor>::new(Team::query);
    let _ = Resource::from_source(DataSource::new("notes")).parent_resource(
        teams
            .as_parent()
            .allow_pivot_attributes([MembershipAttribute::Role]),
    );
}
