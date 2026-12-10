mod posts;

use filament::{Page, Panel};
use laravel::auth::Authenticate;

pub fn panel() -> Panel {
    Panel::new("app")
        .brand_name("App")
        .middleware(Authenticate)
        .pages([Page::new("dashboard").title("Dashboard"), posts::page()])
}
