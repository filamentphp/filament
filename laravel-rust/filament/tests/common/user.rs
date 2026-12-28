use filament::{Panel, auth};
use laravel::OrAbort;
use laravel::auth::{
    Authenticatable, EmailVerification, MustVerifyEmail, RememberToken, TwoFactor,
    TwoFactorCredentials,
};
use laravel::crypt::Encrypted;
use laravel::foundation::ApplicationBuilder;
use laravel::hash::{Password, PasswordHash};
use laravel::http::{Redirect, Request};
use laravel::mail::Address;
use laravel::model::{Users, model};
use laravel::time::Timestamp;
use laravel::validation::Valid;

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
    #[default]
    pub email_authentication: bool,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
    #[serde(skip)]
    pub two_factor: Option<Encrypted<TwoFactorCredentials>>,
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
                route.get("/challenge", challenge);
                route.post("/challenge", complete_challenge);
            });
        })
}

#[laravel::auth::page(two_factor_challenge)]
async fn challenge() -> &'static str {
    "Enter your code"
}

#[laravel::input]
#[validate(anyone)]
struct Challenge {
    #[validate(required)]
    code: Password,
}

async fn complete_challenge(
    two_factor: TwoFactor<User>,
    form: Valid<Challenge>,
) -> laravel::Result<Redirect> {
    two_factor.challenge(&form.code).await?;
    Ok(Redirect::intended(challenge, ()))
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
