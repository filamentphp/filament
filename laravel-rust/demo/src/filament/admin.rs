mod pages;

use filament::Panel;

pub fn panel(upload_documents_to_s3: bool) -> Panel {
    Panel::new("admin")
        .brand_name("Admin")
        .vite_theme("resources/css/filament/admin/theme.css")
        .pages([
            pages::dashboard::page(),
            pages::sections::page(),
            pages::site::page(),
            pages::contact::page(),
            pages::publishing::page(),
            pages::billing::page(),
            pages::teams::page(),
            pages::projects::page(),
            pages::file_uploads::page(upload_documents_to_s3),
            pages::settings::page(),
        ])
}
