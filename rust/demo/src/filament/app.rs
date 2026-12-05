use filament::Panel;
use laravel::auth::Authenticate;

pub fn panel() -> Panel {
    Panel::make("app").brand_name("App").middleware(Authenticate)
}
