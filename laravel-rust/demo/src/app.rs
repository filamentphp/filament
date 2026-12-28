use acme_billing::BillingServiceProvider;
use filament::history::Tracking;
use filament::{History, Realtime};
use laravel::auth::Authenticate;
use laravel::foundation::ApplicationBuilder;
use laravel::http::middleware::{ConvertEmptyStringsToNull, Throttle, TrimStrings};
use laravel::{Application, inertia, model};

use crate::filament::account;
use crate::filament::workspace::project_views;
use crate::http::middleware::HandleInertiaRequests;
use crate::models::{Project, User};

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    configure_panels(
        crate::config::upload_documents_to_s3(),
        crate::config::shared_project_id(),
    )
}

pub(crate) fn configure_panels(
    upload_documents_to_s3: bool,
    shared_project_id: Option<u64>,
) -> ApplicationBuilder {
    Application::configure()
        .with_providers(|providers| {
            providers.add(
                History::new().observe::<Project>(
                    Tracking::new()
                        .fields([Project::name])
                        .when(|project: &Project| project.organization_id.is_none()),
                ),
            );
            if shared_project_id.is_some() {
                providers.add(Realtime::new().observe::<Project>());
            }
            let workspace = crate::filament::workspace::panel();
            providers
                .add(BillingServiceProvider)
                .add(crate::filament::admin::panel(
                    upload_documents_to_s3,
                    shared_project_id,
                ))
                .add(crate::filament::app::panel(workspace.clone()))
                .add(workspace)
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
                route.get("/two-factor-challenge", account::challenge);
                route
                    .get("/verify-email/{id}/{hash}", account::verify_email)
                    .middleware(Throttle::per_minute(6).bucket("verify-email"));
                route
                    .middleware(Authenticate)
                    .group(|route| project_views::countries().register(route));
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
