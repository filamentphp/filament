use filament::HasTenants;
use laravel::model::{BelongsTo, Draft, Hooks};

use super::*;

#[model]
struct Organization {
    id: i64,
    slug: String,
}

#[model(hooks)]
struct Project {
    id: i64,
    organization_id: Option<i64>,
    name: String,
    initialized: Option<bool>,
    #[belongs_to]
    organization: BelongsTo<Option<Organization>>,
}

impl Hooks for Project {
    fn creating(draft: &mut Draft<Self>) -> impl Future<Output = laravel::Result<()>> {
        draft.set(Self::initialized, Some(true));
        ready(Ok(()))
    }
}

impl HasTenants<Organization> for User {
    async fn get_tenants(&self, _: &str) -> laravel::Result<Vec<Organization>> {
        Organization::query()
            .filter(Organization::id.lt(3))
            .get()
            .await
    }
    fn can_access_tenant(
        &self,
        tenant: &Organization,
    ) -> impl Future<Output = laravel::Result<bool>> {
        ready(Ok(tenant.id < 3 && self.email != "revoked@example.com"))
    }
}

struct ProjectImporter;
impl Importer<Project> for ProjectImporter {
    type User = User;
    fn columns(&self) -> Vec<ImportColumn> {
        vec![ImportColumn::new("name").required_mapping(true)]
    }
    async fn resolve_record(
        &self,
        row: &ImportRow<Project>,
    ) -> laravel::Result<ImportRecord<Project>> {
        let name = row.data["name"].as_str().unwrap();
        if name == "new" {
            return Ok(ImportRecord::Create);
        }
        // Deliberately return an unscoped record. Persistence must re-check the key.
        Ok(ImportRecord::Update(
            Project::find_or_fail(name.parse::<i64>()?).await?,
        ))
    }
}

fn tenant_app() -> Application {
    let page = || Page::new("projects").content([ImportAction::new().importer(ProjectImporter)]);
    let scoped = Panel::new("app")
        .can_access_panel::<User>(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .scope_model_to_tenant::<Project>()
        .database_notifications(true)
        .pages([page()]);
    let shared = Panel::new("shared")
        .can_access_panel::<User>(true)
        .tenant::<Organization>()
        .database_notifications(true)
        .pages([page()]);
    common::without_test_transaction([])
        .with_env("DATABASE_URL", "sqlite::memory:")
        .with_config(|config, _| config.queue.default = "database".into())
        .with_providers(|providers| {
            providers.add(scoped);
            providers.add(shared);
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .create()
}

async fn check_scope(
    app: &Application,
    cases: &Value,
    path: &str,
    expected: Value,
    tenant: Option<i64>,
    revoke: bool,
) -> laravel::Result<()> {
    let (_, user) = seed().await?;
    let connection = db::default_connection()?;
    connection
        .query("CREATE TABLE organizations (id INTEGER PRIMARY KEY, slug TEXT)")
        .statement()
        .await?;
    connection
        .query("CREATE TABLE projects (id INTEGER PRIMARY KEY, organization_id INTEGER, name TEXT, initialized BOOLEAN)")
        .statement()
        .await?;
    for organization in cases["organizations"].as_array().unwrap() {
        db::table("organizations").insert(values!{id:organization["id"].as_i64().unwrap(),slug:organization["slug"].as_str().unwrap()}).await?;
    }
    for project in cases["projects"].as_array().unwrap() {
        db::table("projects").insert(values!{id:project["id"].as_i64().unwrap(),organization_id:project["organization_id"].as_i64().unwrap(),name:"old"}).await?;
    }
    let url = app
        .get(path)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .prop("page.methodsUrl")
        .unwrap()
        .as_str()
        .unwrap()
        .to_owned();
    let file = upload(app, &user, &url, "Name\n11\n12\n13\nnew\n").await;
    app.post(&url)
        .acting_as(&user)
        .json(submit(file, &json!({"name":"Name"})))
        .await
        .assert_ok()
        .assert_json_path("result.outcome", "accepted");
    if revoke {
        connection
            .query("UPDATE users SET email='revoked@example.com' WHERE id=1")
            .statement()
            .await?;
    }
    work(app).await?;
    let mut changed = Vec::new();
    let mut created = false;
    for project in Project::query().order_by(Project::id.asc()).get().await? {
        if project.name == "new" {
            created = true;
            assert_eq!(project.organization_id, tenant);
            assert_eq!(project.initialized, Some(true));
        } else if project.name != "old" {
            changed.push(project.id);
        }
    }
    assert_eq!(json!(changed), expected, "{path}");
    assert_eq!(created, !revoke);
    Ok(())
}

#[laravel::test]
async fn worker_restores_both_tenants_and_keeps_unscoped_models_shared() -> laravel::Result<()> {
    let cases: Value = serde_json::from_str(include_str!("../../../../conformance/tenancy.json"))?;
    for (path, expected, tenant, revoke) in [
        (
            "/app/north/projects",
            cases["visits"][0]["projects"].clone(),
            Some(1),
            false,
        ),
        (
            "/app/south/projects",
            cases["visits"][1]["projects"].clone(),
            Some(2),
            false,
        ),
        ("/shared/1/projects", json!([11, 12, 13]), None, false),
        ("/app/north/projects", json!([]), Some(1), true),
    ] {
        let app = tenant_app();
        app.scope(async || check_scope(&app, &cases, path, expected, tenant, revoke).await)
            .await?;
    }
    Ok(())
}
