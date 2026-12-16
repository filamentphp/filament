---
title: Authentication
---

## Introduction

Use `login::<User>()` to give a panel a login page and a sign-out button. You must also specify who may use the panel with `can_access_panel()`. Pass `true` only if every authenticated user may enter:

```rust
use filament::Panel;

use crate::models::User;

pub fn panel() -> Panel<User> {
    Panel::new("account")
        .login::<User>()
        .can_access_panel(true)
}
```

To restrict access, pass a callback such as `.can_access_panel(|user: &User| user.is_admin)` or `false` to deny all users. Filament checks access before signing a user in and on every protected request. [Authorize the records](../security/authorizing-users) a user may see or change separately.

All panels use the application's session guard. For model-backed sessions, enable a Laravel database driver such as `database-sqlite` and register your `Authenticatable` user model with its email, password and remember token columns in `src/app.rs`:

```rust
use laravel::{Application, model};

use crate::models::User;

Application::configure()
    .with_auth(|auth, _| {
        auth.session::<model::Users<User>>();
    });
```

A user who signs in to one panel can open any other panel that allows them, and signing out ends the application session.

Serve the panel over HTTPS or localhost so Inertia can encrypt its browser history. If your application already has routes such as `/login` and `/logout`, give the panel its own path, such as `/account`, to avoid route conflicts.

After sign-in, Filament returns the user to the requested page or redirects them to the panel's path. If you remove all panel pages, register a route at that path that returns an Inertia page or an Inertia location response for a full-page visit.

If your application requires a custom sign-in flow, such as a second factor, keep using your [application's middleware](overview#protecting-a-panel) instead of enabling `login()`.

## Enabling registration

Use `registration()` to let visitors create an account. Enable Filament's `database` feature and return a `create!` builder or an async result from your callback:

```rust
use filament::Panel;
use filament::auth::Registration;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::model::{create, model};

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

Panel::new("account")
    .login::<User>()
    .can_access_panel(true)
    .registration(|Registration { name, email, password }| create!(User { name, email, password }))
```

Use a unique index on `email` and create the user on the default database connection so Filament can roll back registration if the panel denies access. Laravel validates the confirmed password against the application's `PasswordRule` and hashes it for the `PasswordHash` column.

## Enabling password resets

Use `password_reset()` to add a link to the login page. For resets and verification, make your user a mail recipient, configure mail delivery and run your queue worker:

```rust
use filament::Panel;
use laravel::mail::Address;

use crate::models::User;

impl From<&User> for Address {
    fn from(user: &User) -> Self {
        Address::new(&user.email)
    }
}

Panel::new("account")
    .login::<User>()
    .can_access_panel(true)
    .password_reset()
```

Laravel stores reset tokens and rate limits in the default cache. Use a shared cache across servers. The link opens the panel that sent it, but changing a password changes it for the entire application.

## Requiring email verification

Derive `MustVerifyEmail` on your user model with a nullable `email_verified_at` timestamp. Use `email_verification()` to require a verified address before users may open the panel. Filament sends a link on registration and lets signed-in users request another.

Laravel uses a single `#[laravel::auth::page(verify_email)]` handler for the application. Call `filament::auth::verify_email()` from that handler and continue your application's existing verification flow when it returns `None`.

Update the same user model and `Application::configure()` chain you use for login. Keep your existing `with_auth()` configuration:

```rust
use filament::{Panel, auth};
use laravel::Application;
use laravel::auth::{Authenticatable, EmailVerification, MustVerifyEmail, RememberToken};
use laravel::hash::PasswordHash;
use laravel::http::middleware::Throttle;
use laravel::http::{Redirect, Request};
use laravel::mail::Address;
use laravel::model::model;
use laravel::time::Timestamp;

#[model]
#[derive(Authenticatable, MustVerifyEmail)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    pub email_verified_at: Option<Timestamp>,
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

#[laravel::auth::page(verify_email)]
pub async fn verify_email(
    verification: EmailVerification<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    if let Some(redirect) = auth::verify_email(&request, &verification).await? {
        return Ok(redirect);
    }

    verification.verify().await?;

    Ok(Redirect::to("/"))
}

Application::configure()
    .with_providers(|providers| {
        providers.add(
            Panel::new("account")
                .login::<User>()
                .can_access_panel(true)
                .email_verification(),
        );
    })
    .with_routing(|routing, _| {
        routing.web(|route| {
            route.get("/verify-email/{id}/{hash}", verify_email)
                .middleware(Throttle::per_minute(6).bucket("verify-email"));
        });
    });
```

Keep the verification route in the `web` group. To send signed-out visitors back through the originating panel's login page, let the helper handle guests before redirecting them to an application login page.

## Customizing the authentication pages

Use `login_page()` to change a panel's login page. To customize one field without replacing the form, pass a callback to the field's method:

```rust
use filament::Panel;

use crate::models::User;

Panel::new("projects")
    .login::<User>()
    .can_access_panel(true)
    .login_page(|page| {
        page.form(|fields| fields.password(|password| password.revealable(false)))
    })
```

Keep the field names the authentication handler expects. Adding fields or validation rules to the schema doesn't change what the handler validates or saves.

The form posts directly to the panel's authentication route. Live updates, component methods and `submit_using()` don't run on these pages. Use fixed options for selects and leave out file uploads and repeaters, which require server updates.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout. By default, a [centered schema](../schemas/layouts#centering-a-schema) limits the card to `Width::Medium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Return a schema from `form()` to choose the fields. Use `content()` to arrange the [header](../schemas/layouts#adding-a-simple-header), [section](../schemas/sections) and form. This example puts the header above the card and leaves half the screen for a photo on larger screens:

```rust
use filament::schemas::{Center, Section, Text};
use filament::{Panel, Schema, Width};

use crate::models::User;

Panel::new("projects")
    .brand_name("Projects")
    .login::<User>()
    .can_access_panel(true)
    .login_page(|page| {
        page.form(|fields| {
            (
                fields.email
                    .label("Work email")
                    .helper_text("Use your company address."),
                fields.password
                    .revealable(false),
            )
        })
        .content(|header, form| {
            Schema::new([
                Center::new()
                    .max_width(Width::Medium)
                    .extra_attributes([("class", "project-login")])
                    .schema((
                        header.heading("Welcome back"),
                        Section::new("")
                            .schema((
                                Text::new("Sign in to view your projects."),
                                form.submit_action_label("Continue"),
                            )),
                    )),
            ])
            .columns(2)
            .gap(false)
        })
    })
```

Add the decorative photo to the second column in your [theme](themes):

```css
@media (width >= 64rem) {
    .fi-simple-page-content:has(.project-login)::after {
        content: '';
        background: url('/images/lake.jpg') center / cover;
    }
}
```

To remove the card, place `form` directly in `Center`. The form uses your `form()` schema and keeps its original submission route.

Use `title()` to set the browser title. The heading defaults to the title, as does the submit label on login and registration pages. You may use `header()` and `submit_action_label()` without changing the layout.

### Choosing a page to customize

Each page accepts the same settings. Customizing a page doesn't enable the feature. For example, enable `password_reset()` and use `reset_password_page()` to change only the page that opens from the email.

| Enabled by | Page method | Default fields passed to `form()` |
| --- | --- | --- |
| `login::<User>()` | `login_page()` | `email`, `password`, `remember` |
| `registration()` | `registration_page()` | `name`, `email`, `password`, `password_confirmation` |
| `password_reset()` | `request_password_reset_page()` | `email` |
| `password_reset()` | `reset_password_page()` | `email`, `password`, `password_confirmation` |
| `email_verification()` | `email_verification_page()` | An empty `Schema` |
