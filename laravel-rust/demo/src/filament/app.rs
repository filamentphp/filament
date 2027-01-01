mod posts;

use std::time::Duration;

use filament::actions::{AttachAction, CreateAction, DeleteAction, EditAction, ViewAction};
use filament::forms::{Select, SelectOption, TextInput};
use filament::infolists::TextEntry;
use filament::resources::pages::{ListRecords, ManageRecords, ViewRecord};
use filament::resources::relation_managers::RelationManager;
use filament::resources::{Record, Resource};
use filament::schemas::Modal;
use filament::tables::TextColumn;
use filament::{Attribute, Attributes, Context, Page, Panel, UserMenuPosition};
use laravel::auth::{Access, Authenticate};
use laravel::validation::Rule;
use laravel::{OrAbort, lang};

use crate::models::{Organization, Project, ProjectTemplate, User};

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum MembershipAttribute {
    Role,
}

impl Attributes for MembershipAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new("role")
            .label(|_: Context| async { Ok(lang::get!("Role")) })
            .rules([Rule::required()])
            .options(|_: Context| async {
                Ok(vec![
                    SelectOption::new("manager", lang::get!("Manager")),
                    SelectOption::new("contributor", lang::get!("Contributor")),
                ])
            })
            .authorize_update(|context: Context| async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                let organization = context.subject::<Organization>()?;
                Ok(Access::from(
                    user.is_admin
                        && organization.is_some_and(|organization| organization.user_id == user.id),
                ))
            })
    }
}

pub fn panel(workspace: Panel<User, Organization>) -> Panel<User> {
    let countries = Resource::from_source(super::workspace::project_views::countries())
        .table(|table| {
            table
                .columns([TextColumn::new("name"), TextColumn::new("region")])
                .poll(Duration::from_secs(10))
        })
        .pages([("index", ListRecords::route("/"))]);
    let delete = DeleteAction::new();
    let templates = Resource::<_, User>::new(ProjectTemplate::query)
        .record_title_attribute(ProjectTemplate::name)
        .form([TextInput::new(ProjectTemplate::name)
            .required(true)
            .max_length(100)])
        .actions([
            &CreateAction::new(),
            &ViewAction::new(),
            &EditAction::new(),
            &delete,
        ]);
    let row_actions = [
        templates.action("view").expect("registered view action"),
        templates.action("edit").expect("registered edit action"),
        delete
            .for_subject(&templates)
            .expect("registered delete action"),
    ];
    let create = templates
        .action("create")
        .expect("registered create action");
    let templates = templates
        .table(move |table| {
            table
                .columns([TextColumn::new(ProjectTemplate::name)
                    .sortable(true)
                    .searchable(true)])
                .default_sort(ProjectTemplate::name)
                .record_actions(row_actions.clone())
        })
        .pages([(
            "index",
            ManageRecords::route("/")
                .subheading("These templates are shared across all workspaces.")
                .header_actions([create]),
        )]);
    let attach = AttachAction::new()
        .relationship(Organization::members, User::name)
        .authorize_option_using(|_, member| async move { Ok(member.is_admin) })
        .allow_pivot_attributes([MembershipAttribute::Role])
        .preload_record_select(true)
        .record_select(|select| {
            select
                .hidden_label(false)
                .label(|_: Context| async { Ok(lang::get!("Member")) })
        })
        .modal(|modal: Modal| modal.heading(|_: Context| async { Ok(lang::get!("Attach member")) }))
        .attach_another(false);
    let picker = attach.get_record_select();
    let attach = attach.schema([picker, Select::from_attribute(MembershipAttribute::Role)]);
    // A member's account is shared by every workspace, so a workspace only edits the role.
    let edit_member = EditAction::<User>::new()
        .allow_pivot_attributes([MembershipAttribute::Role])
        .schema([Select::from_pivot_attribute(MembershipAttribute::Role)]);
    let members = RelationManager::new(Organization::members)
        .title(|_: Context| async { Ok(lang::get!("Members")) })
        .read_only(false)
        .lazy_loaded(false)
        .table(move |table| {
            table
                .columns((
                    TextColumn::new(User::name)
                        .label(|_: Context| async { Ok(lang::get!("Name")) }),
                    TextColumn::from_pivot_attribute(MembershipAttribute::Role),
                ))
                .record_actions([edit_member.clone()])
        });
    let organizations = Resource::<_, User>::new(Organization::query)
        .model_label("workspace")
        .authorize_resource_using(|user: &User| user.is_admin)
        .modify_query_using(|user, query| query.filter(Organization::user_id.eq(user.id)))
        .infolist([TextEntry::new(Organization::slug).label("Workspace")])
        .actions([&attach, &ViewAction::new()])
        .relations([("members", members)]);
    let attach = organizations
        .action("attach")
        .expect("registered attach action");
    let view = organizations
        .action("view")
        .expect("registered view action");
    let header_attach = attach.clone();
    let organizations = organizations
        .table(move |table| {
            let workspace = workspace.clone();
            table
                .columns([TextColumn::new(Organization::slug)
                    .label("Workspace")
                    .sortable(true)])
                .record_actions([attach.clone(), view.clone()])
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
        .pages([
            (
                "index",
                ListRecords::route("/").subheading("Select a workspace to view its projects."),
            ),
            (
                "view",
                ViewRecord::route("/{record}").header_actions([header_attach]),
            ),
        ]);
    Panel::new("app")
        .brand_name("App")
        .brand_logo("/images/app-logo.svg")
        .dark_mode_forced(true)
        .sidebar_fully_collapsible_on_desktop(true)
        .middleware(Authenticate)
        .can_access_panel::<User>(true)
        .user_name_using(|user: &User| user.name.clone())
        .user_menu_position(UserMenuPosition::Sidebar)
        .resources([templates])
        .resources([organizations])
        .resources([countries])
        .pages([Page::new("dashboard"), posts::page()])
}
