use filament::{Panel, auth};
use laravel::OrAbort;
use laravel::auth::{Authenticatable, EmailVerification, MustVerifyEmail, RememberToken};
use laravel::foundation::ApplicationBuilder;
use laravel::hash::PasswordHash;
use laravel::http::{Redirect, Request};
use laravel::mail::Address;
use laravel::model::{Users, model};
use laravel::time::Timestamp;

use crate::common;

#[model]
#[derive(Authenticatable, MustVerifyEmail)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    pub email_verified_at: Option<Timestamp>,
    #[default]
    pub timezone: String,
    #[default]
    pub membership: String,
    #[default]
    pub newsletter: bool,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

impl From<&User> for Address {
    fn from(user: &User) -> Self {
        Address::new(&user.email)
    }
}

pub fn configure(panels: impl IntoIterator<Item = Panel> + 'static) -> ApplicationBuilder {
    common::configure(panels)
        .with_auth(|auth, _| {
            auth.session::<Users<User>>()
                .discover(env!("CARGO_CRATE_NAME"));
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/verify-email/{id}/{hash}", verify_email);
            });
        })
}

#[laravel::auth::page(verify_email)]
async fn verify_email(
    verification: EmailVerification<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    auth::verify_email(&request, &verification)
        .await?
        .or_abort(404)
}
