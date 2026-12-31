mod pages;

use acme_billing::Billing;
use filament::actions::{Action, Approvals};
use filament::auth::AppAuthentication;
use filament::forms::TextInput;
use filament::navigation::NavigationGroup;
use filament::resources::{RecordList, Resource};
use filament::schemas::{EmptyState, Inbox, Timeline};
use filament::tables::TextColumn;
use filament::{Heroicon, History, Page, Panel};
use laravel::session::Session;
use laravel::time::Timestamp;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::json;

use crate::models::{Project, User};

pub fn panel(upload_documents_to_s3: bool, shared_project_id: Option<u64>) -> Panel<User> {
    let rename = Action::new("rename")
        .schema([TextInput::new(Project::name).required(true).max_length(100)])
        .handler(rename_project);
    let projects = projects().actions([&rename]);
    let history = Timeline::new()
        .sources([
            History::record_from_extension::<Project, Session>("projects").recovery_action(&rename),
        ]);
    let tables = pages::tables::page(&projects);
    let (products, products_page) = pages::products::resource_and_page();
    let inbox = Page::new("inbox").content([Inbox::new().sources([Approvals::inbox(&products)])]);
    Panel::new("admin")
        .brand_name("Admin")
        .global_search_key_bindings(["command+k", "ctrl+k"])
        .sidebar_collapsible_on_desktop(true)
        .login::<User>()
        .database_notifications(true)
        .can_access_panel(|user: &User| user.is_admin)
        .profile((User::name, User::email, User::email_verified_at))
        .multi_factor_authentication(AppAuthentication::new().recoverable(true))
        .email_change_verification(true)
        .user_menu_items([Action::new("documentation")
            .icon(Heroicon::BookOpen)
            .url("https://filamentphp.com/docs")
            .open_url_in_new_tab(true)])
        .login_page(|page| {
            page.form(|fields| {
                fields.email(|email| email.helper_text("Demo: admin@example.com / password"))
            })
        })
        .vite_theme("resources/css/filament/admin/theme.css")
        .navigation_groups([
            NavigationGroup::new("Components")
                .icon(Heroicon::OutlinedRectangleStack)
                .collapsed(true),
            NavigationGroup::new("Forms")
                .icon(Heroicon::OutlinedPencilSquare)
                .collapsed(true),
            NavigationGroup::new("Settings").icon(Heroicon::OutlinedCog6Tooth),
        ])
        .resources([projects])
        .resources([products])
        .plugin(Billing::new().currency("GBP"))
        .pages([
            pages::dashboard::page()
                .navigation_icon(Heroicon::OutlinedHome)
                .active_navigation_icon(Heroicon::Home)
                .subheading("Your workspace at a glance."),
            pages::teams::page().navigation_icon(Heroicon::OutlinedUsers),
            pages::projects::page(shared_project_id, history)
                .navigation_icon(Heroicon::OutlinedFolder),
            pages::discussions::page().navigation_icon(Heroicon::OutlinedChatBubbleLeftRight),
            pages::collaboration_center::page().navigation_icon(Heroicon::OutlinedInbox),
            products_page.navigation_icon(Heroicon::OutlinedShoppingBag),
            inbox.navigation_icon(Heroicon::OutlinedInboxStack),
            pages::sections::page().navigation_group("Components"),
            pages::callouts::page().navigation_group("Components"),
            pages::empty_states::page().navigation_group("Components"),
            pages::icons::page().navigation_group("Components"),
            tables.navigation_group("Components"),
            pages::contact::page().navigation_group("Forms"),
            pages::publishing::page().navigation_group("Forms"),
            pages::file_uploads::page(upload_documents_to_s3).navigation_group("Forms"),
            pages::site::page().navigation_group("Settings"),
            pages::billing::page().navigation_group("Settings"),
            pages::settings::page()
                .navigation_group("Settings")
                .navigation_label("Preferences"),
        ])
}

#[derive(Deserialize)]
struct RenameProject {
    name: String,
}

async fn rename_project(
    session: &Session,
    mut project: Project,
    input: RenameProject,
) -> laravel::Result<()> {
    if project.organization_id.is_some()
        || session.get::<String>("project-owner").as_ref() != Some(&project.owner)
    {
        return Err(laravel::abort(403));
    }
    if input.name.trim().is_empty() || input.name.chars().count() > 100 {
        return Err(InvalidInput::new()
            .with("name", "Enter a name of 1 to 100 characters.")
            .into());
    }
    project.update().name(input.name).await?;
    Ok(())
}

fn projects() -> Resource<Project, Session> {
    Resource::new(Project::query)
        .modify_query_using(|session: &Session, query| {
            query.filter(
                Project::owner.eq(session.get::<String>("project-owner").unwrap_or_default()),
            )
        })
        .table(|table| {
            table
                .columns([
                    TextColumn::new(Project::name).sortable(true),
                    TextColumn::new(Project::updated_at)
                        .label("Last updated")
                        .format_state_using(|_, state| async move {
                            let updated: Timestamp = serde_json::from_value(state)?;
                            Ok(json!(updated.strftime("%b %-d, %Y").to_string()))
                        }),
                ])
                .default_sort(Project::name)
                .empty_state(|_, empty_state: EmptyState| async move {
                    Ok(empty_state
                        .heading("No saved project yet")
                        .icon(Heroicon::OutlinedFolderOpen)
                        .description("Save a project to see it here.")
                        .footer(
                            Action::new("createProject")
                                .icon(Heroicon::Plus)
                                .url("/admin/projects"),
                        ))
                })
        })
        .lists([(
            "saved",
            RecordList::new().filter(|session: &Session| {
                Project::id.eq(session.get::<u64>("project-id").unwrap_or_default())
            }),
        )])
}
