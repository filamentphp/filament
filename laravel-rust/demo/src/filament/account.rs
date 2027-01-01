use filament::auth;
use filament::schemas::{Center, Section};
use filament::{Panel, Width};
use laravel::OrAbort;
use laravel::auth::EmailVerification;
use laravel::http::{Redirect, Request};

use crate::models::User;

pub fn panel() -> Panel<User> {
    Panel::new("account")
        .brand_name("Workspace")
        .brand_logo("/images/account-logo.svg")
        .dark_mode_brand_logo("/images/account-logo-dark.svg")
        .favicon("/images/account-favicon.svg")
        .login::<User>()
        .can_access_panel(true)
        .profile((User::name, User::email, User::email_verified_at))
        .multi_factor_authentication(auth::AppAuthentication::new().recoverable(true))
        .simple_profile_page(false)
        .registration((User::name, User::email, User::password))
        .registration_page(|page| page.form(|fields| fields.name(|name| name.label("Full name"))))
        .password_reset()
        .email_verification()
        .email_verification_page(|page| {
            page.content(|header, resend| {
                [Center::new()
                    .max_width(Width::Medium)
                    .schema((header, Section::new("").schema([resend])))]
            })
        })
}

// Laravel requires a fallback challenge route. All demo sign-ins go through a panel.
#[laravel::auth::page(two_factor_challenge)]
pub async fn challenge() -> Redirect {
    Redirect::to("/account/login")
}

#[laravel::auth::page(verify_email)]
pub async fn verify_email(
    verification: EmailVerification<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    auth::verify_email(&request, &verification)
        .await?
        .or_abort(404)
}
