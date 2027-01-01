mod follow_up_calls;
pub mod project_views;
mod projects;

use filament::actions::{Action, CreateAction, EditAction, ReplicateAction, ViewAction};
use filament::auth::AppAuthentication;
use filament::forms::TextInput;
use filament::infolists::TextEntry;
use filament::pages::SubNavigationPosition;
use filament::pages::tenancy::{EditTenantProfile, RegisterTenant};
use filament::resources::filters::{SelectFilter, TextFilter};
use filament::resources::pages::{
    CreateRecord, EditRecord, ListRecords, ListTab, ManageRelatedRecords, RecordPage, ViewRecord,
};
use filament::resources::relation_managers::RelationManager;
use filament::resources::{Attribute, DataSource, Record, RecordList, Resource};
use filament::schemas::{Inbox, Section, Text};
use filament::tables::{Table, TextColumn};
use filament::{Color, Context, Heroicon, Page, Panel};
use laravel::model::Relation;
use laravel::{Enum, OrAbort, lang, str};

use crate::models::{Organization, Project, ProjectBrief, ProjectTemplate, Task, User};
use project_views::ProjectAttribute;

fn tasks(table: Table<User>) -> Table<User> {
    table
        .columns([
            TextColumn::new(Task::position).sortable(true),
            TextColumn::new(Task::name).sortable(true),
        ])
        .filters([TextFilter::new(Task::name)])
        .persist_filters_in_session(true)
        // The tasks table appears on a project's pages, so each link stays under that project.
        .record_url(|context: Context, record: Record<String>| async move {
            context
                .resource::<Task, User>("tasks")?
                .url()
                .context(&context)
                .page("edit")
                .record(record.key)
                .build()
        })
}

pub fn panel() -> Panel<User, Organization> {
    let create = CreateAction::new()
        .mutate_data_using(|context, mut data| async move {
            let user = context.request().user::<User>().await?.or_abort(401)?;
            data.set(Project::owner, user.id.to_string())?;
            Ok(data)
        })
        .preserve_form_data_when_creating_another(["brief.summary"]);
    let replicate = ReplicateAction::new()
        .schema(projects::schema())
        .mutate_record_data_using(|_, mut data| async move {
            let name = format!("{} (copy)", data["name"].as_str().unwrap_or_default());
            data.insert("name".to_owned(), name.into());
            Ok(data)
        });
    let templates = shared_templates();
    let projects = Resource::<_, User>::new(Project::query)
        .authorize_create_using(|user: &User| user.is_admin)
        .authorize_edit_using(|user: &User, _: &Project| user.is_admin)
        .infolist([Section::new("Project details")
            .schema([
                TextEntry::from_attribute(ProjectAttribute::Name),
                TextEntry::from_attribute(ProjectAttribute::CreatedAt).date_time(),
            ])
            .columns(2)])
        .form(projects::schema())
        .actions([&create, &EditAction::new(), &replicate]);
    let create = projects.action("create").expect("registered create action");
    let replicate = projects
        .action("replicate")
        .expect("registered replicate action")
        .color(Color::Gray);
    // Tasks reach the workspace through their project. The project's tasks page lists them, and
    // each task opens under its project.
    let project_tasks = Resource::<_, User>::new(Task::query)
        .parent_resource(projects.as_parent().relationship(Project::tasks))
        .scope_to_tenant(false)
        .record_title_attribute(Task::name)
        .table(tasks)
        .form([TextInput::new(Task::name)
            .label("Task name")
            .required(true)
            .max_length(100)])
        .actions([&CreateAction::new(), &EditAction::new()]);
    let panel = Panel::new("workspace")
        .brand_name("Workspace")
        .top_navigation(true)
        .unsaved_changes_alerts(true)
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
            .relations([
                ("tasks", RelationManager::new(Project::tasks).table(tasks)),
                (
                    "templates",
                    RelationManager::new(Project::templates).related_resource(&templates),
                ),
            ])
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
                    .filters([SelectFilter::new("templates")
                        .relationship(Project::templates, ProjectTemplate::name)
                        // Templates are shared across all workspaces, so every member may filter by any of them.
                        .authorize_option_using(|_, _: ProjectTemplate| async { Ok(true) })
                        .empty_relationship_option(true)
                        .empty_relationship_option_label(|_: Context| async {
                            Ok(lang::get!("No template"))
                        })
                        .multiple(true)
                        .searchable(true)
                        .preload(true)])
                    .empty_state_heading("No projects")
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
                    "view",
                    ViewRecord::route("/{record}")
                        .combined_relation_manager_tabs_with_content(true),
                ),
                (
                    "edit",
                    EditRecord::route("/{record}/edit").header_actions([
                        replicate,
                        Action::new("refresh")
                            .label("Refresh")
                            .color(Color::Gray)
                            .refresh_form("edit"),
                        Action::new("summary")
                            .label("Summary")
                            .color(Color::Gray)
                            .url(|context: Context| record_url(context, "summary")),
                        Action::new("tasks")
                            .label("View tasks")
                            .color(Color::Gray)
                            .visible(|context: Context| async move {
                                let project = context.subject::<Project>()?.or_abort(404)?;
                                context
                                    .resource::<Project, User>("projects")?
                                    .can_access_record_page(&context, "tasks", &project)
                                    .await
                            })
                            .url(|context: Context| record_url(context, "tasks")),
                    ]),
                ),
                (
                    "brief",
                    EditRecord::route("/{record}/edit/brief")
                        .navigation_label("Brief")
                        .navigation_icon(Heroicon::OutlinedDocumentText)
                        .form([projects::brief()]),
                ),
                (
                    "summary",
                    RecordPage::route("/{record}/summary")
                        .navigation_icon(Heroicon::OutlinedClipboardDocumentList)
                        .header_actions([Action::new("editBrief")
                            .label("Edit brief")
                            .visible(|context: Context| async move {
                                let user = context.request().user::<User>().await?.or_abort(401)?;
                                let project = context.subject::<Project>()?.or_abort(404)?;
                                context
                                    .resource::<Project, User>("projects")?
                                    .can_edit(&user, &project)
                                    .await
                            })
                            .url(|context: Context| record_url(context, "brief"))])
                        .content([Text::new(|context: Context| async move {
                            let project = context.subject::<Project>()?.or_abort(404)?;
                            let brief = ProjectBrief::query()
                                .filter(ProjectBrief::project_id.eq(project.id))
                                .first()
                                .await?;
                            Ok(brief.map_or_else(
                                || "This project has no brief yet.".to_owned(),
                                |brief| brief.summary,
                            ))
                        })]),
                ),
                (
                    "tasks",
                    Page::from(
                        ManageRelatedRecords::route("/{record}/tasks")
                            .relationship(Project::tasks)
                            .related_resource(&project_tasks),
                    )
                    .header_actions([Action::new("createTask")
                        .label("New task")
                        .url(|context: Context| async move {
                            let project = context.subject::<Project>()?.or_abort(404)?;
                            context
                                .resource::<Task, User>("tasks")?
                                .url()
                                .context(&context)
                                .parent("project", project.as_ref())
                                .page("create")
                                .build()
                        })]),
                ),
            ])
            .record_sub_navigation(["view", "edit", "brief", "summary", "tasks"])
            .sub_navigation_position(SubNavigationPosition::Top)])
        .resources([project_tasks.pages([
            ("create", CreateRecord::route("/create")),
            ("edit", EditRecord::route("/{record}/edit")),
        ])])
        .resources([templates]);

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

async fn record_url(context: Context, page: &str) -> laravel::Result<String> {
    let project = context.subject::<Project>()?.or_abort(404)?;
    context
        .resource::<Project, User>("projects")?
        .url()
        .context(&context)
        .page(page)
        .record(project.as_ref())
        .build()
}

/// Opens a view dialog when a row is clicked, and Edit links admins to the full edit page.
fn shared_templates() -> Resource<ProjectTemplate, User> {
    let templates = Resource::<_, User>::new(ProjectTemplate::query)
        .scope_to_tenant(false)
        .attributes([
            Attribute::new(ProjectTemplate::name),
            Attribute::new(ProjectTemplate::created_at),
        ])
        .record_title_attribute(ProjectTemplate::name)
        .authorize_edit_using(|user: &User, _: &ProjectTemplate| user.is_admin)
        .form([TextInput::new(ProjectTemplate::name)
            .required(true)
            .max_length(100)])
        .infolist([
            TextEntry::new("name"),
            TextEntry::new("created_at").label("Created").date_time(),
        ])
        .actions([&ViewAction::new(), &EditAction::new()]);
    let view = templates.action("view").expect("registered view action");
    let edit = templates.action("edit").expect("registered edit action");
    templates
        .table(move |table| {
            table
                .columns([TextColumn::new(ProjectTemplate::name).sortable(true)])
                .record_actions([view.clone(), edit.clone()])
        })
        .pages([
            (
                "index",
                ListRecords::route("/").subheading("Templates are shared across all workspaces."),
            ),
            ("edit", EditRecord::route("/{record}/edit")),
        ])
}
