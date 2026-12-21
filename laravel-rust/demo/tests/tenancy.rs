use app::models::{Organization, Project, ProjectBrief, User};
use app::seeders;
use laravel::model::create;
use laravel::testing::prelude::*;

#[laravel::test]
async fn members_share_templates_but_only_admins_can_open_their_own_organizations(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let admin = User::query().first_or_fail().await?;
    let member = User::factory().create().await?;
    create!(Organization {
        user_id: member.id,
        slug: "east"
    })
    .await?;
    app.get("/app/project-templates")
        .await
        .assert_unauthorized();
    let response = app.get("/app/project-templates").acting_as(&member).await;
    response
        .assert_ok()
        .assert_inertia()
        .equals(
            "page.schema.0.props.records.0.cells.0.props.state",
            "Design review",
        )
        .equals("page.schema.0.props.total", 3);
    response.assert_dont_see("Workspaces");
    app.get("/app/organizations")
        .acting_as(&member)
        .await
        .assert_forbidden();
    app.post("/app/organizations")
        .acting_as(&member)
        .json(json!({"component":"organizations", "method":"getRecords"}))
        .await
        .assert_forbidden();
    let props = app
        .get("/app/organizations")
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia();
    props
        .equals("page.title", "Workspaces")
        .equals("page.schema.0.props.total", 2)
        .equals("page.schema.0.props.records.0.cells.0.props.state", "north")
        .equals("page.schema.0.props.records.1.cells.0.props.state", "south");
    let key = props.prop("page.schema.0.props.records.1.key").unwrap();
    app.post("/app/organizations")
        .acting_as(&admin)
        .json(json!({"component":"organizations", "method":"openRecord", "arguments":{"key":key}}))
        .await
        .assert_ok()
        .assert_json_path("result", "/workspace/south/projects/list");
    Ok(())
}

#[laravel::test]
async fn the_demo_admin_shares_templates_but_keeps_projects_and_briefs_private(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let north = "/workspace/north/projects";
    let south = "/workspace/south/projects";
    let guest = app.get(north).await;
    guest.assert_redirect_to("/workspace/login");
    app.get("/workspace/login")
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.methodsUrl", "/workspace/login");
    let login = app
        .post("/workspace/login")
        .with_cookies_from(&guest)
        .json(json!({"email":"admin@example.com", "password":"password"}))
        .await;
    login.assert_authenticated().assert_redirect_to(north);
    let admin = User::query().first_or_fail().await?;
    let get = |path: &str| app.get(path).with_cookies_from(&login);
    get("/workspace").await.assert_redirect_to(north);
    let page = get(north).await;
    let url = page
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();
    let templates = "Product launch · Design review · Team retreat";
    let south_page = get(south).await;
    let south_props = south_page.assert_ok().assert_inertia();
    south_props.equals("page.schema.1.schema.0.props.content", templates);
    let south_url = south_props
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap();
    let save = |url: &str, name: &str, summary: &str| {
        app.post(url).with_cookies_from(&login).json(json!({
            "component": "project", "method": "submit",
            "state": {"name":name, "brief.summary":summary, "organization_id":2}
        }))
    };
    save(&url, "Harbour", "Build a pier")
        .await
        .assert_ok()
        .assert_json_missing_path("errors");
    let project = Project::query().first_or_fail().await?;
    assert_eq!(project.owner, admin.id.to_string());
    assert_eq!(
        project.organization_id,
        Some(
            Organization::query()
                .filter(Organization::slug.eq("north"))
                .first_or_fail()
                .await?
                .id
        )
    );
    assert_eq!(
        ProjectBrief::query().first_or_fail().await?.project_id,
        project.id
    );
    get(south)
        .await
        .assert_ok()
        .assert_dont_see("Harbour")
        .assert_dont_see("Build a pier");
    save(south_url, "Garden", "Plant a tree")
        .await
        .assert_ok()
        .assert_json_missing_path("errors");
    get(north)
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.1.schema.0.props.content", templates)
        .equals(
            "page.schema.0.schema.0.props.state",
            json!({"name":"Harbour", "brief.summary":"Build a pier"}),
        );
    get(south).await.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.0.props.state",
        json!({"name":"Garden", "brief.summary":"Plant a tree"}),
    );
    for (editor, name) in [(north, "Harbour"), (south, "Garden")] {
        get(&format!("{editor}/list"))
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.headerActions.0.props.url", editor)
            .equals("page.schema.0.props.total", 1)
            .equals("page.schema.0.props.records.0.cells.0.props.state", name);
    }
    let member = User::factory().create().await?;
    app.get(north).acting_as(&member).await.assert_not_found();
    Ok(())
}
