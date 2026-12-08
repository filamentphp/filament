use filament_laravel::Panel;
use laravel::auth::Authenticate;

pub fn panel() -> Panel {
    Panel::new("app").brand_name("App").middleware(Authenticate)
}
