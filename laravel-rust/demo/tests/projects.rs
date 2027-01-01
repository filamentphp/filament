mod common;

use app::models::{Organization, Project, ProjectBrief, Task, User};
use laravel::broadcast;
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use serde_json::Value;

const SHARED_PROJECT_ID: u64 = 42;

fn with_shared_project() -> Application {
    app::testing::configure_with_shared_project(Some(SHARED_PROJECT_ID))
        .with_envs([
            ("BROADCAST_CONNECTION", "reverb"),
            ("REVERB_APP_ID", "app"),
            ("REVERB_APP_KEY", "key"),
            ("REVERB_APP_SECRET", "secret"),
        ])
        .create()
}

async fn shared_project() -> laravel::Result<Project> {
    create!(Project {
        id: SHARED_PROJECT_ID,
        name: "Published",
        owner: "original-session"
    })
    .await
}

fn submit(state: Value) -> Value {
    json!({"component": "project", "method": "submit", "state": state})
}

fn edit(state: Value, baseline: &Value) -> Value {
    let mut request = submit(state);
    request["editBaseline"] = baseline.clone();
    request
}

#[laravel::test]
async fn polling_saved_tasks_counts_persisted_rows_without_saving_the_draft(
    app: Application,
) -> laravel::Result<()> {
    let project = create!(Project {
        name: "Release",
        owner: "visitor"
    })
    .await?;
    create!(Task {
        project_id: project.id,
        name: "Review"
    })
    .await?;
    let admin = common::as_admin(&app).await;
    let request = json!({
        "component": "project.savedTasks", "method": "filament:refresh",
        "state": {"name": "Unsaved", "tasks": []}, "updated": ["name"],
        "old": {"name": "Release"}
    });
    let session = json!({"project-owner": project.owner, "project-id": project.id});
    let fresh = admin
        .post("/admin/projects")
        .with_session(session.clone())
        .json(request.clone())
        .await
        .assert_ok()
        .assert_json_path("result.props.content", "Saved tasks: 1")
        .assert_json_path("result.pollingInterval", 10_000)
        .json();
    assert_eq!(fresh.as_object().expect("response").len(), 1);
    assert_eq!(Project::find_or_fail(project.id).await?.name, "Release");

    create!(Task {
        project_id: project.id,
        name: "Publish"
    })
    .await?;
    admin
        .post("/admin/projects")
        .with_session(session)
        .json(request.clone())
        .await
        .assert_ok()
        .assert_json_path("result.props.content", "Saved tasks: 2");
    admin
        .post("/admin/projects")
        .with_session(json!({"project-owner": "another-session", "project-id": project.id}))
        .json(request)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test(app = with_shared_project)]
async fn only_the_owner_can_edit_a_project_shared_with_other_admins(
    app: Application,
) -> laravel::Result<()> {
    let _broadcasts = broadcast::fake();
    let shared = shared_project().await?;
    let owner = common::as_admin(&app).await;
    let viewer = common::as_admin(&app).await;
    let private = create!(Project {
        name: "Unpublished",
        owner: "another-session"
    })
    .await?;
    let opened = owner
        .get("/admin/projects")
        .with_session(json!({"project-owner": shared.owner, "project-id": shared.id}))
        .await;
    let page = opened.assert_ok().assert_inertia();
    let editor = page.prop("page.schema.1.schema.0").unwrap();
    let updates = &editor["props"]["realtime"];
    assert!(updates["scope"].is_string());
    assert_eq!(
        updates["channel"],
        page.prop("page.schema.0.schema.0.realtime.channel")
            .unwrap()
            .clone()
    );
    assert_eq!(
        editor["schema"][5]["schema"][1]["props"]["refreshForm"]["form"],
        true
    );
    let saved = owner
        .post("/admin/projects")
        .with_cookies_from(&opened)
        .json(edit(
            json!({
                "name": "Renamed", "tasks": ["new"], "tasks.new.name": "Private task",
                "brief.summary": "Private brief"
            }),
            &editor["props"]["editBaseline"],
        ))
        .await;
    saved
        .assert_ok()
        .assert_json_missing_path("errors")
        .assert_json_path("submitted.realtime", updates)
        .assert_see("Private task")
        .assert_see("Private brief");

    viewer
        .get("/admin/projects")
        .await
        .assert_ok()
        .assert_dont_see(&private.name)
        .assert_dont_see(&shared.owner)
        .assert_dont_see("Private task")
        .assert_dont_see("Private brief")
        .assert_inertia()
        .missing("page.schema.1.schema.0.props.realtime")
        .equals("page.schema.0.schema.0.schema.0.props.content", "Renamed")
        .equals(
            "page.schema.1.schema.0.schema.3.props.content",
            "No project saved yet.",
        );
    viewer
        .post("/admin/projects")
        .with_session(json!({"project-id": shared.id}))
        .json(submit(json!({"name": "Changed", "tasks": []})))
        .await
        .assert_not_found();
    assert_eq!(Project::find_or_fail(shared.id).await?.name, "Renamed");
    Ok(())
}

#[laravel::test(app = with_shared_project)]
async fn the_admin_panel_never_shares_or_edits_a_workspace_project(
    app: Application,
) -> laravel::Result<()> {
    let _broadcasts = broadcast::fake();
    let user = User::factory().create().await?;
    let organization = create!(Organization {
        user_id: user.id,
        slug: "north"
    })
    .await?;
    let project = create!(Project {
        id: SHARED_PROJECT_ID,
        organization_id: organization.id,
        owner: user.id.to_string(),
        name: "Workspace only"
    })
    .await?;
    let admin = common::as_admin(&app).await;
    admin
        .get("/admin/projects")
        .with_session(json!({"project-owner": project.owner}))
        .await
        .assert_ok()
        .assert_dont_see(&project.name);
    admin
        .get("/admin/projects")
        .with_session(json!({"project-owner": project.owner, "project-id": project.id}))
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test(app = with_shared_project)]
async fn shared_project_joins_and_refreshes_recheck_the_signed_in_admin(
    app: Application,
) -> laravel::Result<()> {
    let _broadcasts = broadcast::fake();
    let mut shared = shared_project().await?;
    let mut viewer = User::factory().admin().create().await?;
    let other = common::as_admin(&app).await;
    app.get("/admin/projects")
        .await
        .assert_redirect_to("/admin/login")
        .assert_dont_see(&shared.name);
    let login = app
        .post("/admin/login")
        .json(json!({"email": viewer.email, "password": "password"}))
        .await;
    login.assert_authenticated_as(&viewer);
    let page = app
        .get("/admin/projects")
        .with_cookies_from(&login)
        .await
        .assert_ok()
        .assert_inertia();
    let updates = page.prop("page.schema.0.schema.0.realtime").unwrap();
    let read = |method: &str| {
        json!({
            "component": "summary", "method": method,
            "arguments": {"scope": updates["scope"], "socketId": "41.2"}
        })
    };
    let join = read("filament:authorizeRealtime");
    let refresh = read("filament:refreshSubject");

    app.post("/admin/projects")
        .with_cookies_from(&login)
        .json(&join)
        .await
        .assert_ok()
        .assert_json_path_where("result.auth", |auth: String| auth.starts_with("key:"));
    update!(shared { name: "Latest" }).await?;
    app.post("/admin/projects")
        .with_cookies_from(&login)
        .json(&refresh)
        .await
        .assert_ok()
        .assert_json_path("result.schema.0.props.content", "Latest")
        .assert_json_path("result.realtime", updates);

    for request in [&join, &refresh] {
        app.post("/admin/projects")
            .json(request)
            .await
            .assert_unauthorized();
        other
            .post("/admin/projects")
            .json(request)
            .await
            .assert_not_found();
        app.post("/admin/projects")
            .acting_as(&viewer)
            .json(request)
            .await
            .assert_ok();
    }

    update!(viewer { is_admin: false }).await?;
    app.get("/admin/projects")
        .with_cookies_from(&login)
        .await
        .assert_forbidden()
        .assert_dont_see(&shared.name);
    for request in [&join, &refresh] {
        app.post("/admin/projects")
            .with_cookies_from(&login)
            .json(request)
            .await
            .assert_forbidden();
    }

    app.post("/admin/logout")
        .with_cookies_from(&login)
        .await
        .assert_guest()
        .assert_redirect_to("/admin/login");
    for request in [&join, &refresh] {
        app.post("/admin/projects")
            .with_cookies_from(&login)
            .json(request)
            .await
            .assert_unauthorized();
    }
    Ok(())
}

#[laravel::test(app = with_shared_project)]
async fn removing_the_shared_project_does_not_block_another_admins_draft(
    app: Application,
) -> laravel::Result<()> {
    let _broadcasts = broadcast::fake();
    let shared = shared_project().await?;
    let app = common::as_admin(&app).await;
    let page = app.get("/admin/projects").await;
    page.assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.schema.0.props.content", "Published");
    shared.delete().await?;

    app.post("/admin/projects")
        .with_cookies_from(&page)
        .json(submit(json!({"name": "Mine", "tasks": []})))
        .await
        .assert_ok()
        .assert_json_missing_path("errors");
    assert_eq!(Project::query().first_or_fail().await?.name, "Mine");
    Ok(())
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

    // A concurrent refresh can save the session as it was before the first save.
    let updated = app
        .post("/admin/projects")
        .with_session(json!({"project-owner": project.owner}))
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
    app.get("/admin/tables")
        .with_cookies_from(&updated)
        .await
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.3.schema.0.props.records.0.cells.0.props.state",
            "Launch",
        )
        .equals(
            "page.schema.4.schema.0.props.records.0.cells.1.props.state",
            "Prepare",
        )
        .equals(
            "page.schema.4.schema.0.props.records.1.cells.1.props.state",
            "Approve",
        );
    for session in [
        json!({"project-owner": "other", "project-id": project.id}),
        json!({"project-owner": project.owner}),
    ] {
        app.post("/admin/tables")
            .with_session(session)
            .json(json!({"component": "tasks", "method": "getRecords", "arguments": {}}))
            .await
            .assert_ok()
            .assert_json_path("result.total", 0);
    }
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
async fn a_session_without_a_selection_cannot_edit_an_ambiguous_project(
    app: Application,
) -> laravel::Result<()> {
    let app = common::as_admin(&app).await;
    for name in ["First", "Second"] {
        create!(Project {
            owner: "visitor",
            name: name
        })
        .await?;
    }
    app.post("/admin/projects")
        .with_session(json!({"project-owner": "visitor"}))
        .json(submit(json!({"name": "Changed", "tasks": []})))
        .await
        .assert_not_found();
    assert_eq!(
        Project::query()
            .order_by(Project::id.asc())
            .pluck(Project::name)
            .await?,
        ["First", "Second"]
    );
    Ok(())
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

#[laravel::test]
async fn replicates_a_workspace_project_with_a_renamed_copy_of_its_brief(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().admin().create().await?;
    let north = create!(Organization {
        user_id: user.id,
        slug: "north"
    })
    .await?;
    let project = create!(Project {
        organization_id: Some(north.id),
        owner: user.id.to_string(),
        name: "Harbour"
    })
    .await?;
    create!(ProjectBrief {
        project_id: project.id,
        summary: "Open the pier"
    })
    .await?;
    let edit = format!("/workspace/north/projects/{}/edit", project.id);
    let page = app
        .get(&edit)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    let url = page
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();
    let button = page.prop("page.headerActions.0").unwrap().clone();
    assert_eq!(button["props"]["label"], "Replicate");
    let key = button["key"].as_str().unwrap();
    let opened = app
        .post(&url)
        .acting_as(&user)
        .json(json!({"component": key, "method": "prepareSurface", "arguments": {"surface": "modal"}}))
        .await
        .assert_ok()
        .json();
    let mut state = opened["result"]["schema"][0]["props"]["state"].clone();
    assert_eq!(state["name"], "Harbour (copy)", "{state}");
    assert_eq!(state["brief.summary"], "Open the pier", "{state}");
    assert_eq!(
        opened["result"]["schema"][1]["schema"][0]["props"]["color"],
        "primary"
    );

    state["brief.summary"] = "Open the marina".into();
    let response = app
        .post(&url)
        .acting_as(&user)
        .json(json!({"component": key, "method": "applySurface", "arguments": {
            "surface": "modal", "key": "modal",
            "request": {"component": "form", "method": "submit", "state": state, "arguments": {}}
        }}))
        .await;
    response
        .assert_ok()
        .assert_json_path("notifications.0.title", "Replicated");
    let copy = Project::query()
        .filter(Project::name.eq("Harbour (copy)"))
        .first_or_fail()
        .await?;
    let redirect = response.json()["result"]["actionSuccess"]["redirectUrl"].clone();
    assert!(
        redirect
            .as_str()
            .unwrap_or_default()
            .ends_with(&format!("/workspace/north/projects/{}/edit", copy.id)),
        "{redirect}"
    );
    assert_eq!(copy.organization_id, project.organization_id);
    let summary = async |project: u64| {
        ProjectBrief::query()
            .filter(ProjectBrief::project_id.eq(project))
            .first_or_fail()
            .await
            .map(|brief| brief.summary)
    };
    assert_eq!(summary(copy.id).await?, "Open the marina");
    assert_eq!(summary(project.id).await?, "Open the pier");
    Ok(())
}
