use filament::Panel;

mod dashboard;
mod settings;

pub fn panel() -> Panel {
    Panel::make("admin")
        .brand_name("Admin")
        .vite_theme("resources/css/filament/admin/theme.css")
        .pages([dashboard::page(), settings::page()])
}
