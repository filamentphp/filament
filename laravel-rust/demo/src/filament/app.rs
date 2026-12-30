mod posts;

use std::time::Duration;

use filament::resources::pages::ListRecords;
use filament::resources::{Record, Resource};
use filament::tables::TextColumn;
use filament::{Context, Page, Panel};
use laravel::OrAbort;
use laravel::auth::Authenticate;

use crate::models::{Organization, Project, ProjectTemplate, User};

pub fn panel(workspace: Panel<User, Organization>) -> Panel {
    let countries = Resource::from_source(super::workspace::project_views::countries())
        .table(|table| {
            table
                .columns([TextColumn::new("name"), TextColumn::new("region")])
                .poll(Duration::from_secs(10))
        })
        .pages([("index", ListRecords::route("/"))]);
    let templates = Resource::<_, User>::new(ProjectTemplate::query)
        .table(|table| {
            table
                .columns([TextColumn::new(ProjectTemplate::name).sortable(true)])
                .default_sort(ProjectTemplate::name)
        })
        .pages([(
            "index",
            ListRecords::route("/").subheading("These templates are shared across all workspaces."),
        )]);
    let organizations = Resource::<_, User>::new(Organization::query)
        .model_label("workspace")
        .authorize_resource_using(|user: &User| user.is_admin)
        .modify_query_using(|user, query| query.filter(Organization::user_id.eq(user.id)))
        .table(move |table| {
            let workspace = workspace.clone();
            table
                .columns([TextColumn::new(Organization::slug)
                    .label("Workspace")
                    .sortable(true)])
                .default_sort(Organization::slug)
                .record_url(move |context: Context, record: Record<String>| {
                    let workspace = workspace.clone();
                    async move {
                        let user = context.request().user::<User>().await?.or_abort(401)?;
                        let organization = Organization::query()
                            .filter(Organization::user_id.eq(user.id))
                            .find_or_fail(record.key.parse::<u64>()?)
                            .await?;
                        workspace
                            .resource::<Project, User>("projects")?
                            .url()
                            .context(&context)
                            .tenant(&organization)
                            .absolute(false)
                            .build()
                    }
                })
        })
        .pages([(
            "index",
            ListRecords::route("/").subheading("Select a workspace to view its projects."),
        )]);
    Panel::new("app")
        .brand_name("App")
        .sidebar_fully_collapsible_on_desktop(true)
        .middleware(Authenticate)
        .resources([templates])
        .resources([organizations])
        .resources([countries])
        .pages([Page::new("dashboard"), posts::page()])
}
