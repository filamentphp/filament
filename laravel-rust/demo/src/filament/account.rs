use filament::auth::{self, Registration};
use filament::schemas::{Center, Section};
use filament::{Panel, Width};
use laravel::OrAbort;
use laravel::auth::EmailVerification;
use laravel::http::{Redirect, Request};
use laravel::model::create;

use crate::models::User;

pub fn panel() -> Panel<User> {
    Panel::new("account")
        .brand_name("Workspace")
        .login::<User>()
        .can_access_panel(true)
        .registration(
            |Registration {
                 name,
                 email,
                 password,
             }| {
                create!(User {
                    name,
                    email,
                    password
                })
            },
        )
        .registration_page(|page| page.form(|fields| fields.name(|name| name.label("Full name"))))
        .password_reset()
        .email_verification()
        .email_verification_page(|page| {
            page.content(|header, resend, status| {
                [Center::new()
                    .max_width(Width::Medium)
                    .schema((header, Section::new("").schema((resend, status))))]
            })
        })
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
