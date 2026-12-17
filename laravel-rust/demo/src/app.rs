use laravel::foundation::ApplicationBuilder;
use laravel::http::middleware::{ConvertEmptyStringsToNull, Throttle, TrimStrings};
use laravel::{Application, inertia, model};

use crate::filament::account;
use crate::http::middleware::HandleInertiaRequests;
use crate::models::User;

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    configure_with_document_storage(crate::config::upload_documents_to_s3())
}

pub(crate) fn configure_with_document_storage(upload_documents_to_s3: bool) -> ApplicationBuilder {
    Application::configure()
        .with_providers(|providers| {
            providers
                .add(crate::filament::admin::panel(upload_documents_to_s3))
                .add(crate::filament::app::panel())
                .add(account::panel());
        })
        .with_migrations(migrations())
        .with_schema(laravel::db::schema!("database/schema"))
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
        })
        .with_routing(|routing, _| {
            routing.health("/up");
            routing.web(|route| {
                route
                    .get("/verify-email/{id}/{hash}", account::verify_email)
                    .middleware(Throttle::per_minute(6).bucket("verify-email"));
            });
        })
        .with_middleware(|middleware, _| {
            // Only panels accept input here. Let each field decide how to clean it.
            middleware.remove::<TrimStrings>();
            middleware.remove::<ConvertEmptyStringsToNull>();
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
