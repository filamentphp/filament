use laravel::foundation::ApplicationBuilder;
use laravel::{Application, inertia, model};

use crate::http::middleware::{HandleInertiaRequests, example_middleware};
use crate::models::User;
use crate::routes;

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_providers(|providers| {
            providers
                .add(
                    filament::Panel::make("admin")
                        .brand_name("Admin")
                        .vite_theme("resources/css/filament/admin/theme.css")
                        .pages([
                            filament::Page::make("dashboard").title("Dashboard").schema([
                                filament::schema::Section::make("Welcome")
                                    .description("This page is a schema the Rust backend sends.")
                                    .schema([filament::schema::Text::make(
                                        "Add pages to a panel with pages(), and content to a page with schema().",
                                    )]),
                            ]),
                            filament::Page::make("settings")
                                .title("Settings")
                                .schema([filament::schema::Section::make("General")
                                    .schema([filament::schema::Text::make("Settings will appear here.")])]),
                        ]),
                )
                .add(filament::Panel::make("app").brand_name("App"));
        })
        .with_migrations(migrations())
        .with_schema(laravel::db::schema!("database/schema"))
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
        })
        .with_routing(|routing, _| {
            routing
                .web(routes::web::routes)
                .api(routes::api::routes)
                .channels(routes::channels::routes)
                .health("/up");
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests))
                    .append(example_middleware);
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
