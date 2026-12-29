use app::models::{Organization, Project, User};
use app::seeders;
use laravel::model::{create, update};
use laravel::testing::prelude::*;

#[laravel::test]
async fn calls_and_their_actions_follow_the_workspace_owner_and_current_assignment(
    app: Application,
) -> laravel::Result<()> {
    app.seed(seeders::admin).await;
    let admin = User::query()
        .filter(User::email.eq("admin@example.com"))
        .first_or_fail()
        .await?;
    let north = Organization::query()
        .filter(Organization::slug.eq("north"))
        .first_or_fail()
        .await?;
    let mut project = create!(Project {
        organization_id: north.id,
        owner: admin.id.to_string(),
        name: "Harbour"
    })
    .await?;
    let other = create!(Project {
        organization_id: north.id,
        owner: admin.id.to_string(),
        name: "Garden",
        follow_up: "unassigned"
    })
    .await?;

    let get = |path: &str| app.get(path).acting_as(&admin);
    let action = |url: &str, id: u64, name: &str| {
        app.post(url).acting_as(&admin).json(json!({
            "component": format!("inbox.call-{id}.{name}"), "method": "action"
        }))
    };
    let south = get("/workspace/south/inbox").await;
    let props = south
        .assert_ok()
        .assert_dont_see("Harbour")
        .assert_inertia();
    let url = props.prop("page.methodsUrl").unwrap().as_str().unwrap();
    action(url, project.id, "complete").await.assert_not_found();
    get(&format!("/workspace/south/projects?project={}", project.id))
        .await
        .assert_not_found();

    let inbox = "/workspace/north/inbox";
    let page = get(inbox).await;
    let props = page.assert_ok().assert_inertia();
    props
        .equals("page.schema.0.schema.0.props.title", "Follow up on Harbour")
        .equals("page.schema.0.schema.0.props.assignee.mine", true);
    let url = props.prop("page.methodsUrl").unwrap().as_str().unwrap();
    get(&format!("/workspace/north/projects?project={}", other.id))
        .await
        .assert_ok()
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.state.name", "Garden");

    action(url, project.id, "assignToMe").await.assert_ok();
    action(url, project.id, "assignToMe")
        .await
        .assert_not_found();
    get(inbox)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.assignee.type", "person");
    action(url, project.id, "assignToSales").await.assert_ok();
    get(inbox)
        .await
        .assert_inertia()
        .equals("page.schema.0.schema.0.props.assignee.id", "sales");
    update!(project { owner: "other" }).await?;
    get(inbox).await.assert_dont_see("Harbour");
    get(&format!("/workspace/north/projects?project={}", project.id))
        .await
        .assert_not_found();
    action(url, project.id, "complete").await.assert_not_found();
    update!(project {
        owner: admin.id.to_string()
    })
    .await?;
    action(url, project.id, "complete").await.assert_ok();
    action(url, project.id, "withdraw").await.assert_not_found();
    action(url, other.id, "withdraw").await.assert_ok();
    assert_eq!(
        Project::query()
            .order_by(Project::id)
            .pluck(Project::follow_up)
            .await?,
        ["completed", "withdrawn"]
    );
    get(inbox)
        .await
        .assert_ok()
        .assert_dont_see("Harbour")
        .assert_dont_see("Garden");
    Ok(())
}

#[laravel::test]
async fn a_non_admin_can_open_but_not_change_their_call(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let tenant = create!(Organization {
        user_id: user.id,
        slug: "east"
    })
    .await?;
    let project = create!(Project {
        organization_id: tenant.id,
        owner: user.id.to_string(),
        name: "Bridge"
    })
    .await?;
    let page = app
        .get("/workspace/east/inbox")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia();
    page.equals("page.schema.0.schema.0.props.assignee.mine", false)
        .equals(
            "page.schema.0.schema.0.schema.0.props.url",
            format!("/workspace/east/projects?project={}", project.id),
        );
    let url = page.prop("page.methodsUrl").unwrap().as_str().unwrap();
    for name in ["assignToMe", "complete", "withdraw"] {
        app.post(url)
            .acting_as(&user)
            .json(json!({
                "component": format!("inbox.call-{}.{name}", project.id), "method": "action"
            }))
            .await
            .assert_not_found();
    }
    assert_eq!(Project::query().first_or_fail().await?.follow_up, "sales");
    Ok(())
}
