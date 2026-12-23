mod follow_up_calls;
mod projects;

use filament::actions::Action;
use filament::pages::tenancy::{EditTenantProfile, RegisterTenant};
use filament::resources::pages::ListRecords;
use filament::resources::{Attribute, Resource};
use filament::schemas::Inbox;
use filament::tables::TextColumn;
use filament::{Context, Heroicon, Page, Panel};
use laravel::{OrAbort, str};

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
    let workspace = panel.clone();
    let register = RegisterTenant::new(Organization::name)
        .label("Create workspace")
        .persistence(|persistence| {
            persistence
                .value(Organization::user_id, |context: Context| async move {
                    Ok(context.request().user::<User>().await?.or_abort(401)?.id)
                })
                .value(Organization::slug, |_| async {
                    Ok(str::ulid().to_string())
                })
        })
        .redirect_url(move |context: Context| {
            let workspace = workspace.clone();
            async move {
                let tenant = context.subject::<Organization>()?.or_abort(403)?;
                workspace
                    .resource::<Project, User>("projects")?
                    .url()
                    .context(&context)
                    .tenant(tenant.as_ref())
                    .absolute(false)
                    .build()
            }
        });
    panel
        .pages([
            page,
            Page::new("inbox").content([Inbox::new().sources([follow_up_calls::items])]),
        ])
        .tenant_registration(register)
        .tenant_profile(EditTenantProfile::new(Organization::name).label("Workspace profile"))
        .searchable_tenant_menu(true)
        .tenant_menu_items([Action::new("workspaces")
            .icon(Heroicon::Squares2x2)
            .url("/app/organizations")
            .visible(|context: Context| async move {
                Ok(context
                    .request()
                    .user::<User>()
                    .await?
                    .or_abort(401)?
                    .is_admin)
            })])
}
