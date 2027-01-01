use app::models::{Organization, Project, ProjectBrief, User};
use app::seeders;
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;

#[laravel::test]
async fn a_new_member_can_create_and_rename_a_workspace_without_changing_its_url(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    app.get("/workspace")
        .acting_as(&user)
        .await
        .assert_redirect_to("/workspace/new");
    let registration = app
        .get("/workspace/new")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    registration.equals("page.title", "Create workspace");
    let response = app
        .post(
            registration
                .prop("page.methodsUrl")
                .unwrap()
                .as_str()
                .unwrap(),
        )
        .acting_as(&user)
        .json(json!({"name":"Dock", "slug":"new", "user_id":999}))
        .await;
    let workspace = Organization::query().first_or_fail().await?;
    assert_eq!(workspace.user_id, user.id);
    assert_ne!(workspace.slug, "new");
    let path = format!("/workspace/{}", workspace.slug);
    response.assert_redirect_to(format!("{path}/projects/list"));
    let profile = app
        .get(format!("{path}/profile"))
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    profile
        .equals("page.title", "Workspace profile")
        .equals("panel.tenantMenu.tenants", json!([]))
        .equals("panel.tenantMenu.current.name", "Dock")
        .equals("panel.tenantMenu.groups.0.1.key", "register");
    app.post(profile.prop("page.methodsUrl").unwrap().as_str().unwrap())
        .acting_as(&user)
        .json(json!({"name":"Harbour", "slug":"changed"}))
        .await
        .assert_redirect_to(format!("{path}/profile"));
    app.get(format!("{path}/projects/list"))
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_dont_see("New project")
        .assert_inertia()
        .equals("panel.tenantMenu.current.name", "Harbour");
    app.get(format!("{path}/projects/create"))
        .acting_as(&user)
        .await
        .assert_forbidden();
    Ok(())
}

#[laravel::test]
async fn members_share_templates_but_only_admins_can_open_their_own_organizations(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let admin = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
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
    let admin = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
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
    south_props
        .equals("page.schema.1.schema.0.props.content", templates)
        .equals("panel.tenantMenu.current.label", "Workspace")
        .equals("panel.tenantMenu.current.name", "South")
        .equals("panel.tenantMenu.tenants.0.url", "/workspace/north")
        .equals("panel.tenantMenu.searchable", true)
        .equals(
            "panel.tenantMenu.before.0.props.url",
            "/workspace/south/profile",
        )
        .equals(
            "panel.tenantMenu.groups.0.0.props.url",
            "/app/organizations",
        )
        .equals("panel.tenantMenu.groups.0.1.props.url", "/workspace/new");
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
            json!({"name":"Harbour", "brief.summary":"Build a pier", "labels":[], "templates":[]}),
        );
    get(south).await.assert_ok().assert_inertia().equals(
        "page.schema.0.schema.0.props.state",
        json!({"name":"Garden", "brief.summary":"Plant a tree", "labels":[], "templates":[]}),
    );
    for (editor, name) in [(north, "Harbour"), (south, "Garden")] {
        get(&format!("{editor}/list"))
            .await
            .assert_ok()
            .assert_inertia()
            .equals("page.headerActions.0.props.label", "New project")
            .equals("page.headerActions.1.props.url", editor)
            .equals("page.schema.0.props.total", 1)
            .equals("page.schema.0.props.records.0.cells.0.props.state", name);
    }
    let member = User::factory().create().await?;
    app.get(north).acting_as(&member).await.assert_not_found();
    Ok(())
}

#[laravel::test]
async fn the_project_list_creates_a_private_project_and_its_brief() -> laravel::Result<()> {
    // The receipt must commit before the write, outside the test transaction.
    let app = app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("DATABASE_URL", "sqlite::memory:"),
            ("BCRYPT_ROUNDS", "4"),
            ("SESSION_DRIVER", "memory"),
            ("INERTIA_SSR", "false"),
        ])
        .create();
    app.scope(async || {
        db::migrate().await?;
        let user = User::factory().admin().create().await?;
        for slug in ["north", "south"] {
            create!(Organization { user_id: user.id, slug }).await?;
        }
        let path = "/workspace/north/projects/list";
        let page = app.get(path).acting_as(&user).await.assert_ok().assert_inertia();
        let link = page.prop("page.headerActions.0.props.url").unwrap().as_str().unwrap();
        let create = app.get(link).acting_as(&user).await.assert_ok().assert_inertia();
        let url = create.prop("page.methodsUrl").unwrap().as_str().unwrap();
        let request = json!({
            "component":"create", "method":"submit", "arguments":{"requestId":"new-project"},
            "state":{
                "name":"Harbour", "brief.summary":"Build a pier", "organization_id":2, "owner":"other"
            }
        });
        let response = app.post(url).acting_as(&user).json(request).await;
        response.assert_ok().assert_json_path("notifications.0.title", "Created");
        let project = Project::query().first_or_fail().await?;
        let view = format!("{}/{}", link.strip_suffix("/create").unwrap(), project.id);
        let edit = format!("{view}/edit");
        response.assert_json_path("actionSuccess.redirectUrl", &edit);
        assert_eq!(project.owner, user.id.to_string());
        let brief = ProjectBrief::query().first_or_fail().await?;
        assert_eq!(brief.project_id, project.id);
        assert_eq!(brief.summary, "Build a pier");
        app.get(&edit).acting_as(&user).await.assert_ok().assert_inertia()
            .equals("page.title", "Edit Harbour")
            .equals("page.headerActions.0.props.label", "Replicate")
            .equals("page.headerActions.1.props.label", "Refresh")
            .equals("page.schema.0.props.state", json!({"name":"Harbour", "brief.summary":"Build a pier", "labels":[], "templates":[]}));
        let list = app.get(path).acting_as(&user).await.assert_ok().assert_inertia();
        app.post(list.prop("page.methodsUrl").unwrap().as_str().unwrap()).acting_as(&user)
            .json(json!({"component":list.prop("page.schema.0.key").unwrap(), "method":"openRecord", "arguments":{"key":project.id.to_string()}}))
            .await.assert_ok().assert_json_path("result", &view);
        app.get(&view).acting_as(&user).await.assert_ok().assert_inertia()
            .equals("page.title", "View Harbour")
            .equals("page.headerActions.0.props.label", "Edit")
            .equals("page.headerActions.0.props.url", &edit);
        app.get("/workspace/south/projects/list").acting_as(&user).await.assert_ok().assert_dont_see("Harbour");
        Ok(())
    })
    .await
}

fn find_table(node: &serde_json::Value) -> Option<&serde_json::Value> {
    if node["props"]["columns"].is_array() {
        return Some(node);
    }
    match node {
        serde_json::Value::Array(items) => items.iter().find_map(find_table),
        serde_json::Value::Object(fields) => fields.values().find_map(find_table),
        _ => None,
    }
}

fn record_action(table: &str, key: &str, action: &str) -> String {
    let hex: String = key.bytes().map(|byte| format!("{byte:02x}")).collect();
    format!("{table}.recordActions-{hex}.{action}")
}

fn submit(
    component: String,
    table: Option<(&str, &str)>,
    state: serde_json::Value,
) -> serde_json::Value {
    let mut request = json!({
        "component": component, "method": "applySurface",
        "arguments": {"surface":"modal", "key":"modal", "request": {
            "component":"form", "method":"submit", "state":state, "arguments":{}
        }}
    });
    if let Some((table, key)) = table {
        request["table"] = json!({"component":table, "key":key});
    }
    request
}

#[laravel::test]
async fn membership_roles_stay_separate_from_workspace_access(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let user = async |email: &str| {
        User::query()
            .filter(User::email.eq(email))
            .first_or_fail()
            .await
    };
    let admin = user("admin@example.com").await?;
    let colleague = user("colleague@example.com").await?;
    let workspace = async |slug: &str| {
        Organization::query()
            .filter(Organization::slug.eq(slug))
            .first_or_fail()
            .await
    };
    let colleague_key = colleague.id.to_string();
    for slug in ["north", "south"] {
        let key = workspace(slug).await?.id.to_string();
        let attach = submit(
            record_action("organizations", &key, "attach"),
            Some(("organizations", &key)),
            json!({"recordId":colleague_key, "role":"manager"}),
        );
        app.post("/app/organizations")
            .acting_as(&admin)
            .json(attach)
            .await
            .assert_ok()
            .assert_json_path("result.completion.close", true);
    }
    let roles = async || {
        db::table("organization_user")
            .filter(db::col("user_id").eq(colleague.id))
            .order_by(db::col("organization_id").asc())
            .pluck::<String>("role")
            .await
    };
    assert_eq!(roles().await?, ["manager", "manager"]);
    app.get("/workspace/north/projects")
        .acting_as(&colleague)
        .await
        .assert_not_found();

    let url = format!("/app/organizations/{}", workspace("south").await?.id);
    let page = app
        .get(&url)
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia();
    let page = page.prop("page").unwrap();
    let table = find_table(page).expect("the members table");
    let columns: Vec<_> = table["props"]["columns"]
        .as_array()
        .unwrap()
        .iter()
        .map(|column| column["name"].clone())
        .collect();
    assert_eq!(columns, [json!("name"), json!("pivot.role")]);
    assert_eq!(
        table["props"]["records"][0]["cells"][1]["props"]["state"],
        "manager"
    );
    let table_key = table["key"].as_str().unwrap();
    let component = record_action(table_key, &colleague_key, "edit");
    let opened = app
        .post(&url)
        .acting_as(&admin)
        .json(json!({
            "component": component, "method": "prepareSurface",
            "table": {"component":table_key, "key":colleague_key}, "arguments": {"surface":"modal"}
        }))
        .await
        .assert_ok()
        .json();
    let props = &opened["result"]["schema"][0]["props"];
    assert_eq!(props["state"], json!({"pivot.role":"manager"}), "{opened}");
    let mut edit = submit(
        component,
        Some((table_key, &colleague_key)),
        json!({"pivot.role":"contributor"}),
    );
    edit["arguments"]["request"]["editBaseline"] = props["editBaseline"].clone();
    app.post(&url)
        .acting_as(&admin)
        .json(edit)
        .await
        .assert_ok()
        .assert_json_path("result.completion.close", true);
    // Editing the membership in one workspace leaves the shared account and the other
    // workspace's role unchanged.
    assert_eq!(roles().await?, ["manager", "contributor"]);
    assert_eq!(user("colleague@example.com").await?.name, "Demo Colleague");
    let attach = submit(
        "headerActions.attach".to_owned(),
        None,
        json!({"recordId":admin.id.to_string(), "role":"manager"}),
    );
    app.post(&url)
        .acting_as(&admin)
        .json(attach)
        .await
        .assert_ok()
        .assert_json_path("result.completion.close", true);
    let admin_role = db::table("organization_user")
        .filter(db::col("user_id").eq(admin.id))
        .pluck::<String>("role")
        .await?;
    assert_eq!(admin_role, ["manager"]);
    Ok(())
}
