mod pages;

use filament::navigation::NavigationGroup;
use filament::{Heroicon, Panel};

use crate::models::User;

pub fn panel(upload_documents_to_s3: bool, shared_project_id: Option<u64>) -> Panel<User> {
    Panel::new("admin")
        .brand_name("Admin")
        .login::<User>()
        .can_access_panel(|user: &User| user.is_admin)
        .profile((User::name, User::email, User::email_verified_at))
        .email_change_verification(true)
        .login_page(|page| {
            page.form(|fields| {
                fields.email(|email| email.helper_text("Demo: admin@example.com / password"))
            })
        })
        .vite_theme("resources/css/filament/admin/theme.css")
        .navigation_groups([NavigationGroup::new("Settings").icon(Heroicon::OutlinedCog6Tooth)])
        .pages([
            pages::dashboard::page()
                .navigation_icon(Heroicon::OutlinedHome)
                .active_navigation_icon(Heroicon::Home)
                .subheading("Your workspace at a glance."),
            pages::sections::page(),
            pages::contact::page(),
            pages::publishing::page(),
            pages::teams::page(),
            pages::projects::page(shared_project_id),
            pages::file_uploads::page(upload_documents_to_s3),
            pages::site::page().navigation_group("Settings"),
            pages::billing::page().navigation_group("Settings"),
            pages::settings::page()
                .navigation_group("Settings")
                .navigation_label("Preferences"),
        ])
}
