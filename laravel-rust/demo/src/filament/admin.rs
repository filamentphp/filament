mod pages;

use filament::Panel;

pub fn panel() -> Panel {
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
            pages::settings::page(),
        ])
}
