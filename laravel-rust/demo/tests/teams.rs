mod common;

use laravel::testing::prelude::*;

const TEAMS: &str = "/admin/teams";

#[laravel::test]
async fn teams_are_saved_and_reset_only_in_the_current_session(app: Application) {
    let app = common::as_admin(&app).await;
    let saved = app
        .post(TEAMS)
        .json(json!({
            "component": "teams", "method": "submit",
            "state": {
                "teams": ["design"], "teams.design.name": "Design",
                "teams.design.members": ["grace"], "teams.design.members.grace.name": " Grace ",
                "teams.design.members.grace.role": "member"
            }
        }))
        .await;
    saved.assert_ok().assert_session_has(
        "workspace-teams",
        json!({
            "teams":[{"name":"Design","members":[{"name":" Grace ","role":"member"}]}]
        }),
    );

    let state = "page.schema.0.schema.0.props.state";
    app.get(TEAMS)
        .with_cookies_from(&saved)
        .await
        .assert_inertia()
        .equals(
            state,
            json!({
                "teams":["0"], "teams.0.name":"Design", "teams.0.members":["0"],
                "teams.0.members.0.name":" Grace ", "teams.0.members.0.role":"member"
            }),
        );
    app.get(TEAMS).await.assert_inertia().equals(
        state,
        json!({
            "teams":["0"], "teams.0.name":"Engineering", "teams.0.members":["0"],
            "teams.0.members.0.name":"Ada Lovelace", "teams.0.members.0.role":"lead"
        }),
    );
    app.post(TEAMS)
        .with_cookies_from(&saved)
        .json(json!({"component":"reset-teams", "method":"action"}))
        .await
        .assert_ok()
        .assert_session_missing("workspace-teams");
}

#[laravel::test]
async fn teams_preview_the_submitted_email_unless_preparing_another_invitation(app: Application) {
    let app = common::as_admin(&app).await;
    let invite = |arguments| {
        json!({
            "component":"shortcuts.tools.invite", "method":"applySurface",
            "arguments":{
                "surface":"modal", "key":"modal", "mount":arguments,
                "request":{
                    "component":"form", "method":"submit", "arguments":arguments,
                    "state":{"email":"ada@example.com"}
                }
            }
        })
    };
    app.post(TEAMS)
        .json(invite(json!({"repeat":true})))
        .await
        .assert_ok()
        .assert_json_path("result.submitted.state.email", "ada@example.com")
        .assert_json_path("result.result", "ada@example.com")
        .assert_json_missing_path("result.replacement");

    let response = app.post(TEAMS).json(invite(json!({}))).await;
    let invitation = response.assert_ok().json();
    let replacement = &invitation["result"]["replacement"];
    assert_eq!(
        replacement,
        &json!({"action":"review", "arguments":{"email":"ada@example.com"}})
    );

    app.post(TEAMS)
        .json(json!({
            "component":"shortcuts.tools.review", "method":"prepareSurface",
            "arguments":{"surface":"modal", "mount":replacement["arguments"]}
        }))
        .await
        .assert_ok()
        .assert_json_path(
            "result.schema.0.props.content",
            "Prepared for ada@example.com",
        );

    for arguments in [json!({}), json!({"email": null}), json!({"email": 42})] {
        app.post(TEAMS)
            .json(json!({
                "component":"shortcuts.tools.review", "method":"prepareSurface",
                "arguments":{"surface":"modal", "mount":arguments}
            }))
            .await
            .assert_ok()
            .assert_json_path("result.schema.0.props.content", "No recipient selected.");
    }
}
