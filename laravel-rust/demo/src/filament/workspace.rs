mod follow_up_calls;
pub mod project_views;
mod projects;

use filament::actions::{Action, CreateAction, EditAction};
use filament::auth::AppAuthentication;
use filament::pages::tenancy::{EditTenantProfile, RegisterTenant};
use filament::resources::pages::{CreateRecord, EditRecord, ListRecords, ListTab};
use filament::resources::{Attribute, DataSource, Record, RecordList, Resource};
use filament::schemas::Inbox;
use filament::tables::TextColumn;
use filament::{Color, Context, Heroicon, Page, Panel};
use laravel::model::Relation;
use laravel::{Enum, OrAbort, str};

use crate::models::{Organization, Project, ProjectTemplate, User};
use project_views::ProjectAttribute;

pub fn panel() -> Panel<User, Organization> {
    let create = CreateAction::new()
        .mutate_data_using(|context, mut data| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            data.set(Project::owner, user.id.to_string())?;
            Ok(data)
        })
        .preserve_form_data_when_creating_another(["brief.summary"]);
    let projects = Resource::<_, User>::new(Project::query)
        .authorize_create_using(|user: &User| user.is_admin)
        .authorize_edit_using(|user: &User, _: &Project| user.is_admin)
        .form(projects::schema())
        .actions([&create, &EditAction::new()]);
    let create = projects.action("create").expect("registered create action");
    let panel = Panel::new("workspace")
        .brand_name("Workspace")
        .top_navigation(true)
        .login::<User>()
        .login_page(|page| {
            page.form(|fields| {
                fields.email(|email| email.helper_text("Demo: admin@example.com / password"))
            })
        })
        .can_access_panel(true)
        .multi_factor_authentication(AppAuthentication::new().recoverable(true))
        .tenant::<Organization>()
        .tenant_slug_attribute(Organization::slug)
        .resources([projects
            .attributes(ProjectAttribute::VARIANTS)
            .record_title_attribute(Project::name)
            .relationships([Project::brief])
            .lists([("briefed", RecordList::new().filter(Project::brief.exists()))])
            .data_source(|source: DataSource<User>| {
                source.lists(["briefed"]).only((
                    Project::name,
                    Project::created_at,
                    "brief.summary",
                ))
            })
            .table(|table| {
                table
                    .columns([TextColumn::new(Project::name).sortable(true)])
                    .empty_state_heading("No projects")
                    .record_url(|context: Context, record: Record<String>| async move {
                        if !context
                            .request()
                            .user::<User>()
                            .await?
                            .or_abort(401)?
                            .is_admin
                        {
                            return Ok(String::new());
                        }
                        context
                            .resource::<Project, User>("projects")?
                            .url()
                            .context(&context)
                            .page("edit")
                            .record(record)
                            .build()
                    })
            })
            .pages([
                (
                    "index",
                    ListRecords::route("/list")
                        .title("Project list")
                        .navigation_label("Project list")
                        .tabs([
                            (
                                "all",
                                ListTab::new()
                                    .label("All projects")
                                    .icon(Heroicon::OutlinedFolder)
                                    .badge(),
                            ),
                            (
                                "briefed",
                                ListTab::new()
                                    .label("With brief")
                                    .list("briefed")
                                    .icon(Heroicon::OutlinedDocumentText)
                                    .badge(),
                            ),
                            (
                                "unbriefed",
                                ListTab::new()
                                    .label("Without brief")
                                    .filter(!Project::brief.exists())
                                    .badge(),
                            ),
                        ])
                        .header_actions([
                            create,
                            Action::new("openEditor")
                                .label("Open project editor")
                                .color(Color::Gray)
                                .url(|context: Context| async move {
                                    let tenant = context.tenant::<Organization>()?;
                                    Ok(format!("/workspace/{}/projects", tenant.slug))
                                }),
                        ]),
                ),
                ("create", CreateRecord::route("/create")),
                (
                    "edit",
                    EditRecord::route("/{record}/edit").header_actions([Action::new("refresh")
                        .label("Refresh")
                        .color(Color::Gray)
                        .refresh_form("edit")]),
                ),
            ])])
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
            project_views::page(),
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
