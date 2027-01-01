//! Serves the pages of the shared browser tests in `conformance/browser/`, as
//! `.github/scripts/test-teams.sh Rust` does, behind a sign-in with database sessions. Build it in
//! `laravel-rust/filament` with `cargo build --all-features --example browser`. Then, from
//! `ui/tests/app`, whose `public/build` holds the frontend build, with `APP_KEY`, `DATABASE_URL`
//! and `RUST_MIN_STACK=8388608` set, run `../../../laravel-rust/target/debug/examples/browser`
//! with `migrate --seed`, then `serve`.

use std::process::ExitCode;

use filament::Panel;
use laravel::Application;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::db::seeder;
use laravel::hash::{self, PasswordHash};
use laravel::inertia::{self, RootPage};
use laravel::model::{Users, create, model};
use laravel::view::Html;

mod teams;

laravel::db::migrations!(fn migrations = "examples/browser/migrations");

#[model]
#[derive(Authenticatable)]
struct User {
    id: u64,
    name: String,
    email: String,
    is_admin: bool,
    #[serde(skip)]
    password: PasswordHash,
    #[serde(skip)]
    remember_token: Option<RememberToken>,
}

/// Signs in the browser tests, and a second account that the panel refuses.
#[seeder(default)]
async fn users() -> laravel::Result<()> {
    for (name, email, is_admin) in [
        ("Admin", "admin@example.com", true),
        ("Member", "member@example.com", false),
    ] {
        create!(User {
            name: name,
            email: email,
            is_admin: is_admin,
            password: hash::make("password").await?,
        })
        .await?;
    }
    Ok(())
}

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        page.view("browser::app").render()
    }
}

fn main() -> ExitCode {
    Application::configure()
        .with_envs([
            ("DB_CONNECTION", "sqlite"),
            ("SESSION_DRIVER", "database"),
            ("CACHE_STORE", "memory"),
        ])
        .with_migrations(migrations())
        .with_seeders(|seeders, _| {
            seeders.discover(env!("CARGO_CRATE_NAME"));
        })
        .with_auth(|auth, _| {
            auth.session::<Users<User>>();
        })
        .with_providers(|providers| {
            providers.add(
                Panel::new("admin")
                    .login::<User>()
                    .can_access_panel(|user: &User| user.is_admin)
                    .pages([teams::page()]),
            );
        })
        .with_views(|views, _| {
            views.namespace(
                "browser",
                concat!(env!("CARGO_MANIFEST_DIR"), "/examples/browser/views"),
            );
        })
        .with_routing(|routing, _| {
            routing.health("/up");
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
        .run()
}
