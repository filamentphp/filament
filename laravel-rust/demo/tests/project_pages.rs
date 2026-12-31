use app::filament::{app as member_panel, workspace};
use app::models::{Organization, Project, ProjectTemplate, Task, User};
use app::seeders;
use filament::testing::{acting_as, page};
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;

#[laravel::test]
async fn members_can_only_open_their_own_project_pages(app: Application) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let administrator = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let user = User::factory().create().await?;
    create!(Organization {
        user_id: user.id,
        slug: "east"
    })
    .await?;
    let member = acting_as(&app, &user);
    let admin = acting_as(&app, &administrator);
    let north = Organization::query()
        .filter(Organization::slug.eq("north"))
        .first_or_fail()
        .await?;
    let workspace = workspace::panel();
    let panel = member_panel::panel(workspace.clone());
    // Resource URLs need registered panels. Send requests to the real application below.
    let _routes = Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_providers(|providers| {
            providers.add(workspace.clone()).add(panel.clone());
        })
        .create();
    let projects = workspace
        .resource::<Project, User>("projects")?
        .url()
        .tenant(&north)
        .build()?;
    let templates = panel
        .resource::<ProjectTemplate, User>("project-templates")?
        .url()
        .build()?;
    let organizations = panel
        .resource::<Organization, User>("organizations")?
        .url()
        .build()?;

    page(&app, &templates).await.response.assert_unauthorized();
    page(&member, templates).await.assert_ok();
    page(&member, organizations)
        .await
        .response
        .assert_forbidden();
    page(&member, &projects).await.response.assert_not_found();
    page(&admin, projects).await.assert_ok();
    Ok(())
}

#[laravel::test]
async fn project_briefs_are_validated_and_saved_in_the_selected_workspace(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let user = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let admin = acting_as(&app, &user);
    let north = Organization::query()
        .filter(Organization::slug.eq("north"))
        .first_or_fail()
        .await?;
    page(&admin, "/workspace/north/projects")
        .await
        .assert_ok()
        .assert_schema_exists("project")
        .fill_form(json!({"name":"Launch"}))
        .await
        .submit_form()
        .await
        .assert_has_form_errors(json!(["brief.summary"]))
        .assert_has_no_form_errors_for(json!(["name"]))
        .fill_form(json!({"brief.summary":"Open the pier"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();

    app.assert_database_count("projects", 1).await;
    app.assert_database_has(
        "projects",
        json!({"name":"Launch", "organization_id":north.id}),
    )
    .await;
    app.assert_database_has("project_briefs", json!({"summary":"Open the pier"}))
        .await;
    Ok(())
}

#[laravel::test]
async fn project_labels_and_shared_templates_save_except_the_disabled_urgent_label(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let user = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let admin = acting_as(&app, &user);
    let template = ProjectTemplate::query().first_or_fail().await?;
    page(&admin, "/workspace/north/projects")
        .await
        .assert_ok()
        .fill_form(json!({
            "name":"Launch",
            "brief.summary":"Open the pier",
            "labels":["urgent"],
            "templates":[template.id.to_string()],
        }))
        .await
        .submit_form()
        .await
        .assert_has_form_errors(json!(["labels"]))
        .fill_form(json!({"labels":["bug", "design"]}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();

    let project = Project::query().first_or_fail().await?;
    assert_eq!(
        project.labels.map(|labels| labels.0),
        Some(vec!["bug".to_owned(), "design".to_owned()])
    );
    app.assert_database_has(
        "project_project_template",
        json!({"project_id":project.id, "project_template_id":template.id}),
    )
    .await;
    Ok(())
}

#[laravel::test]
async fn the_remaining_task_can_be_edited_after_removing_the_first_one(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().admin().create().await?;
    let admin = acting_as(&app, &user);
    page(&admin, "/admin/projects")
        .await
        .assert_ok()
        .fill_form(json!({"name":"Release", "tasks.0.name":"Draft"}))
        .await
        .add_repeater_item("tasks")
        .await
        .submit_form()
        .await
        .assert_has_form_errors(json!(["tasks.1.name"]))
        .remove_repeater_item("tasks", 1)
        .await
        .assert_has_no_form_errors()
        .add_repeater_item("tasks")
        .await
        .fill_form(json!({"tasks.1.name":"Review"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors()
        .remove_repeater_item("tasks", 0)
        .await
        .assert_schema_state_set(json!({"tasks.0.name":"Review"}))
        .fill_form(json!({"tasks.0.name":"Publish"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();

    app.assert_database_count("tasks", 1).await;
    assert_eq!(Task::query().first_or_fail().await?.name, "Publish");
    Ok(())
}

#[laravel::test]
async fn signing_in_returns_the_administrator_to_the_requested_project_page(app: Application) {
    app.seed(seeders::admin).await;
    page(&app, "/admin/projects")
        .await
        .assert_redirect("/admin/login")
        .visit("/admin/login")
        .await
        .fill_form(json!({"email":"admin@example.com", "password":"incorrect"}))
        .await
        .submit_form()
        .await
        .assert_has_form_errors(json!({"email": "These credentials do not match our records."}))
        .assert_schema_state_set(json!({"email":"admin@example.com", "password":null}))
        .fill_form(json!({"password":"password"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors()
        .assert_redirect("/admin/projects");
}

#[laravel::test]
async fn a_member_registers_a_workspace_and_edits_only_its_own_profile(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let user = User::factory().create().await?;
    let member = acting_as(&app, &user);
    page(&member, "/workspace")
        .await
        .assert_redirect("/workspace/new");
    let registration = page(&member, "/workspace/new")
        .await
        .assert_form_field_exists_using("name", |props| props["required"] == true)
        .submit_form()
        .await
        .assert_has_form_errors(json!({"name": "The name field is required."}))
        .fill_form(json!({"name":"East"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();
    let east = Organization::query()
        .filter(Organization::user_id.eq(user.id))
        .first_or_fail()
        .await?;
    let path = format!("/workspace/{}", east.slug);
    registration.assert_redirect(format!("{path}/projects/list"));

    page(&member, format!("{path}/profile"))
        .await
        .assert_schema_state_set(json!({"name":"East"}))
        .fill_form(json!({"name":"East studio"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors()
        .assert_redirect(format!("{path}/profile"));
    app.assert_database_has(
        "organizations",
        json!({"slug":east.slug, "name":"East studio"}),
    )
    .await;
    page(&member, "/workspace/north/profile")
        .await
        .response
        .assert_not_found();
    Ok(())
}

#[laravel::test]
async fn tasks_are_managed_only_under_a_project_in_the_current_workspace(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let administrator = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let member = User::factory().create().await?;
    let north = Organization::query()
        .filter(Organization::slug.eq("north"))
        .first_or_fail()
        .await?;
    let east = create!(Organization {
        user_id: member.id,
        slug: "east"
    })
    .await?;
    let launch = create!(Project {
        organization_id: Some(north.id),
        owner: administrator.id.to_string(),
        name: "Launch"
    })
    .await?;
    let other = create!(Project {
        organization_id: Some(east.id),
        owner: administrator.id.to_string(),
        name: "Elsewhere"
    })
    .await?;
    let draft = create!(Task {
        project_id: other.id,
        name: "Draft"
    })
    .await?;
    let admin = acting_as(&app, &administrator);
    let project = format!("/workspace/north/projects/{}", launch.id);
    let tasks = format!("{project}/tasks");

    page(&admin, format!("{project}/edit"))
        .await
        .assert_ok()
        .assert_action_exists_using("tasks", |props| {
            props["url"]
                .as_str()
                .is_some_and(|url| url.ends_with(&tasks))
        });
    page(&admin, format!("{tasks}/create"))
        .await
        .assert_ok()
        .fill_form(json!({"name":"Publish"}))
        .await
        .submit_form()
        .await
        .assert_has_no_form_errors();
    let created: Vec<Task> = Task::query()
        .filter(Task::project_id.eq(launch.id))
        .get()
        .await?;
    assert_eq!(
        created
            .iter()
            .map(|task| task.name.as_str())
            .collect::<Vec<_>>(),
        ["Publish"]
    );
    let publish = &created[0];

    page(&admin, &tasks)
        .await
        .assert_ok()
        .assert_action_exists_using("createTask", |props| {
            props["url"]
                .as_str()
                .is_some_and(|url| url.ends_with(&format!("{tasks}/create")))
        });

    // The task pages lead back to the project's tasks page, which lists them.
    let props = app
        .get(format!("{tasks}/{}/edit", publish.id))
        .acting_as(&administrator)
        .header("X-Inertia", "true")
        .await
        .assert_ok()
        .json()["props"]["page"]
        .clone();
    assert_eq!(props["title"], "Edit Publish - Launch");
    assert_eq!(
        props["breadcrumbs"].as_array().unwrap()[1..3],
        [
            json!({"label": "Launch", "url": project}),
            json!({"label": "Tasks", "url": tasks}),
        ]
    );

    // The wrong project, a missing project and a project the user can no longer reach.
    for path in [
        format!("{tasks}/{}/edit", draft.id),
        format!("/workspace/north/projects/{}/tasks", other.id),
        "/workspace/north/projects/999/tasks".to_owned(),
    ] {
        page(&admin, path).await.response.assert_not_found();
    }
    db::table("organizations")
        .filter(db::col("id").eq(north.id))
        .update(db::values! {user_id: member.id})
        .await?;
    page(&admin, &tasks).await.response.assert_not_found();
    Ok(())
}
