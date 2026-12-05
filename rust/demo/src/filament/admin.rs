use filament::Panel;

mod pages;

pub fn panel() -> Panel {
    Panel::make("admin")
        .brand_name("Admin")
        .vite_theme("resources/css/filament/admin/theme.css")
        .pages([pages::dashboard::page(), pages::settings::page()])
}
