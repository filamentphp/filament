mod common;

use app::models::{Project, ProjectBrief, Task};
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use serde_json::Value;

fn submit(state: Value) -> Value {
    json!({"component": "project", "method": "submit", "state": state})
}

fn edit(state: Value, baseline: &Value) -> Value {
    let mut request = submit(state);
    request["editBaseline"] = baseline.clone();
    request
}

#[laravel::test]
async fn a_session_continues_editing_its_project_and_orders_owned_tasks(app: Application) {
    let app = common::as_admin(&app).await;
    let created = app
        .post("/admin/projects")
        .json(submit(json!({
            "name": "Release", "owner": "forged", "tasks": ["new"], "tasks.new.name": "Review"
        })))
        .await;
    created.assert_ok().assert_json_missing_path("errors");
    let project = Project::query().first().await.unwrap().unwrap();
    let task = Task::query().first().await.unwrap().unwrap();
    assert_ne!(project.owner, "forged");
    created
        .assert_session_has("project-owner", &project.owner)
        .assert_session_has("project-id", project.id);
    assert_eq!(task.project_id, project.id);
    assert_eq!(ProjectBrief::query().count().await.unwrap(), 0);

    let updated = app
        .post("/admin/projects")
        .with_cookies_from(&created)
        .json(edit(json!({
            "name": "Launch", "id": 999, "tasks": ["new", "retained"], "tasks.new.name": "Prepare",
            "tasks.retained._record": task.id, "tasks.retained.name": "Approve"
        }), &created.json()["submitted"]["editBaseline"]))
        .await;
    updated.assert_ok().assert_json_fragment(json!({
        "tasks.0.name": "Prepare", "tasks.1._record": task.id, "tasks.1.name": "Approve"
    }));
    assert_eq!(Project::query().count().await.unwrap(), 1);
    assert_eq!(Task::find_or_fail(task.id).await.unwrap().position, 2);
    app.get("/admin/projects")
        .with_cookies_from(&updated)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state.name", "Launch");
    app.post("/admin/projects")
        .with_cookies_from(&updated)
        .json(edit(
            json!({"name":"Launch", "tasks":[]}),
            &updated.json()["submitted"]["editBaseline"],
        ))
        .await
        .assert_ok()
        .assert_json_missing_path("errors");
    assert_eq!(Task::query().count().await.unwrap(), 0);
}

#[laravel::test]
async fn clearing_a_brief_rolls_back_project_changes_while_locked(app: Application) {
    let app = common::as_admin(&app).await;
    let created = app
        .post("/admin/projects")
        .json(submit(json!({
            "name":"Release", "tasks":[], "brief.summary":"December launch"
        })))
        .await;
    created.assert_ok().assert_json_missing_path("errors");
    let mut brief = ProjectBrief::query().first().await.unwrap().unwrap();
    update!(brief { is_locked: true }).await.unwrap();
    let locked = app.get("/admin/projects").with_cookies_from(&created).await;
    locked.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.0.schema.2.schema.1.props.content",
        "This brief is locked against deletion.",
    );

    let clear = json!({"name":"Updated", "tasks":[], "brief.summary":""});
    app.post("/admin/projects")
        .with_cookies_from(&created)
        .json(edit(
            clear.clone(),
            locked
                .assert_inertia()
                .prop("page.schema.0.schema.0.props.editBaseline")
                .unwrap(),
        ))
        .await
        .assert_status(403);
    assert_eq!(
        Project::find_or_fail(brief.project_id).await.unwrap().name,
        "Release"
    );
    assert_eq!(
        ProjectBrief::find_or_fail(brief.id).await.unwrap().summary,
        "December launch"
    );

    update!(brief { is_locked: false }).await.unwrap();
    let unlocked = app.get("/admin/projects").with_cookies_from(&created).await;
    app.post("/admin/projects")
        .with_cookies_from(&created)
        .json(edit(
            clear,
            unlocked
                .assert_ok()
                .assert_inertia()
                .prop("page.schema.0.schema.0.props.editBaseline")
                .unwrap(),
        ))
        .await
        .assert_ok()
        .assert_json_missing_path("conflict")
        .assert_json_missing_path("errors");
    assert_eq!(ProjectBrief::query().count().await.unwrap(), 0);
}

#[laravel::test]
async fn foreign_tasks_and_revoked_project_ownership_are_rejected(app: Application) {
    let app = common::as_admin(&app).await;
    let mut project = create!(Project {
        owner: "visitor",
        name: "Mine"
    })
    .await
    .unwrap();
    let other = create!(Project {
        owner: "other",
        name: "Other"
    })
    .await
    .unwrap();
    let task = create!(Task {
        project_id: other.id,
        name: "Foreign"
    })
    .await
    .unwrap();
    let session = json!({"project-owner":"visitor", "project-id":project.id});
    let opened = app
        .get("/admin/projects")
        .with_session(session.clone())
        .await;
    let baseline = opened
        .assert_ok()
        .assert_inertia()
        .prop("page.schema.0.schema.0.props.editBaseline")
        .cloned()
        .unwrap();
    app.post("/admin/projects").with_session(session.clone()).json(edit(json!({
        "name":"Changed", "tasks":["foreign"], "tasks.foreign._record":task.id, "tasks.foreign.name":"Changed"
    }), &baseline)).await.assert_status(404);
    assert_eq!(
        Project::find_or_fail(project.id).await.unwrap().name,
        "Mine"
    );
    assert_eq!(Task::find_or_fail(task.id).await.unwrap().name, "Foreign");

    update!(project { owner: "revoked" }).await.unwrap();
    app.get("/admin/projects")
        .with_session(session.clone())
        .await
        .assert_status(404);
    app.post("/admin/projects")
        .with_session(session)
        .json(edit(json!({"name":"Changed", "tasks":[]}), &baseline))
        .await
        .assert_status(404);
    assert_eq!(
        Project::find_or_fail(project.id).await.unwrap().name,
        "Mine"
    );
}
