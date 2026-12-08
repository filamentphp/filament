mod pages;

use filament_laravel::Panel;

pub fn panel() -> Panel {
    Panel::new("admin")
        .brand_name("Admin")
        .vite_theme("resources/css/filament/admin/theme.css")
        .pages([pages::dashboard::page(), pages::settings::page()])
}
