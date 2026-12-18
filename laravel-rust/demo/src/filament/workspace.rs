mod projects;

use filament::Panel;
use filament::resources::{Attribute, Resource};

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
        .resources([Resource::<_, User>::new(Project::query)])
        .resources([Resource::<_, User>::new(ProjectTemplate::query)
            .scope_to_tenant(false)
            .attributes([Attribute::new(ProjectTemplate::name)])]);

    let page = projects::page(panel.clone());
    panel.pages([page])
}
