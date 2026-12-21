mod projects;

use filament::actions::Action;
use filament::resources::pages::ListRecords;
use filament::resources::{Attribute, Resource};
use filament::tables::TextColumn;
use filament::{Context, Panel};

use crate::models::{Organization, Project, ProjectTemplate, User};

pub fn panel() -> Panel<User, Organization> {
    let panel = Panel::new("workspace")
        .brand_name("Workspace")
        .login::<User>()
        .login_page(|page| {
            page.form(|fields| {
                fields.email(|email| email.helper_text("Demo: admin@example.com / password"))
            })
        })
        .can_access_panel(true)
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([Resource::<_, User>::new(Project::query)
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::name).sortable(true)])
                    .empty_state_heading("No projects")
            })
            .pages([(
                "index",
                ListRecords::route("/list")
                    .title("Project list")
                    .navigation_label("Project list")
                    .header_actions([Action::new("openEditor").label("Open project editor").url(
                        |context: Context| async move {
                            let tenant = context.tenant::<Organization>()?;
                            Ok(format!("/workspace/{}/projects", tenant.slug))
                        },
                    )]),
            )])])
        .resources([Resource::<_, User>::new(ProjectTemplate::query)
            .scope_to_tenant(false)
            .attributes([Attribute::new(ProjectTemplate::name)])]);

    let page = projects::page(panel.clone());
    panel.pages([page])
}
