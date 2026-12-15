mod pages;

use filament::{Heroicon, Panel};

pub fn panel(upload_documents_to_s3: bool) -> Panel {
    Panel::new("admin")
        .brand_name("Admin")
        .vite_theme("resources/css/filament/admin/theme.css")
        .pages([
            pages::dashboard::page()
                .navigation_icon(Heroicon::OutlinedHome)
                .active_navigation_icon(Heroicon::Home)
                .subheading("Your workspace at a glance."),
            pages::sections::page(),
            pages::contact::page(),
            pages::publishing::page(),
            pages::teams::page(),
            pages::projects::page(),
            pages::file_uploads::page(upload_documents_to_s3),
            pages::site::page().navigation_group("Settings"),
            pages::billing::page().navigation_group("Settings"),
            pages::settings::page()
                .navigation_group("Settings")
                .navigation_label("Preferences"),
        ])
}
