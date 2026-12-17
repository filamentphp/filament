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

To restrict access, pass a callback such as `.can_access_panel(|user: &User| user.is_admin)` or `false` to deny all users.

The built-in login and registration forms check access before signing the user in. Filament checks the signed-in user again before redirecting and on each protected panel request. [Authorize the records](../security/authorizing-users) a user may see or change separately.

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

## Using your application's login page

To check the session guard's user without registering login or logout routes, call `can_access_panel::<User>()` without `login()`:

```rust
use filament::Panel;

use crate::models::User;

Panel::new("projects")
    .can_access_panel::<User>(true)
```

Only customize account pages and the logout action on panels that call `login()`. Filament checks this when the application boots.

Guests receive `401` and users denied access receive `403`. To redirect guests to your login page, add your [application's middleware](overview#protecting-a-panel).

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

The default email field checks for an existing account using your user provider's `find_for_login()`. Use a unique index on `email` to catch concurrent registrations and addresses changed by field transformations.

Create the user on the default database connection so Filament can roll back registration if the panel denies access. Laravel validates the confirmed password against the application's `PasswordRule` and hashes it for the `PasswordHash` column.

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

### Making email verification optional

Use `requires_email_verification(false)` after `email_verification()` to send verification links without blocking access to the panel. If your user model has an `is_admin` field, use `.requires_email_verification(|user: &User| user.is_admin)` to require verification only for administrators.

## Disabling password reveal buttons

Use `revealable_passwords(false)` to hide the reveal buttons on the panel's built-in password fields. You may override this setting on an individual field with `revealable(true)`:

```rust
use filament::Panel;

use crate::models::User;

Panel::new("projects")
    .login::<User>()
    .can_access_panel(true)
    .revealable_passwords(false)
```

<DynamicSetting language="rust" methods="revealable_passwords()" expressions="none" />

## Customizing the logout action

Use `logout_action()` to customize the sign-out button on protected pages and the email verification prompt:

```rust
use filament::Panel;

use crate::models::User;

Panel::new("projects")
    .login::<User>()
    .can_access_panel(true)
    .logout_action(|action| action.label("Leave projects"))
```

Only URL actions are supported. You can't use a server method, submit a form or open a modal from the logout action.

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

Built-in account forms [submit directly](pages#submitting-a-form-directly). Keep the field names the built-in operation expects, including the [hidden](../forms/hidden) `token` field on the password reset page. Adding a field doesn't automatically save it.

Registration and password reset use `rule(Rule::password())` and `confirmed()` on the password field. To change the confirmation error, use `validation_messages([("confirmed", "Passwords must match.")])` on that field.

The confirmation field uses `submitted(false)`, so the handler receives only the password. Leave passwords unchanged when using the built-in operations.

If you replace a field, include the validation rules it needs. Filament uses the form schema to validate the fields before applying [field transformations](../forms/overview#changing-a-fields-submitted-value).

### Customizing the submit action

Use `form_content_component()` to [customize the submit action](../forms/overview#customizing-the-submit-action) while keeping the login fields, validation and authentication handler:

```rust
use filament::actions::Action;
use filament::{Color, Heroicon, Panel};

use crate::models::User;

Panel::new("projects")
    .login::<User>()
    .can_access_panel(true)
    .login_page(|page| {
        page.form_content_component(|form| {
            form.submit_action(|action: Action| {
                action
                    .label("Continue")
                    .icon(Heroicon::ArrowRight)
                    .color(Color::Success)
            })
        })
    })
```

### Replacing the submission handler

Each built-in account form uses `submit_using()` to handle submissions. To keep the built-in operation, customize the form passed to `form_content_component()` or `content()`. If you return a new `Form` instead, call `submit_directly(true)` and give it its own handler.

Set `submit_using()` on the provided form to replace the built-in operation. For example, use `request_password_reset_page()` to send reset links through your application's `PasswordRecovery` service:

```rust
use filament::Panel;
use filament::forms::BoxFuture;
use serde::Deserialize;

use crate::models::User;

pub trait PasswordRecovery: Send + Sync {
    fn send_link(&self, email: String) -> BoxFuture<'_, ()>;
}

#[derive(Deserialize)]
struct RequestPasswordReset {
    email: String,
}

Panel::new("projects")
    .login::<User>()
    .can_access_panel(true)
    .password_reset()
    .request_password_reset_page(|page| {
        page.form_content_component(|form| {
            form.submit_using(|_, data: RequestPasswordReset| async move {
                let recovery = laravel::resolve::<dyn PasswordRecovery>().await?;
                recovery.send_link(data.email).await
            })
        })
    })
```

Bind `dyn PasswordRecovery` to your implementation in Laravel's service container. Your handler receives validated form data and takes responsibility for the operation, including checking panel access before sending a link or signing a user in.

Filament keeps the panel's routes and redirects and skips the built-in success message. Return an [`InvalidInput`](../forms/overview#returning-validation-errors-from-the-submit-handler) error to display errors. The handler's return value doesn't change the redirect.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout. By default, a [centered schema](../schemas/layouts#centering-a-schema) limits the card to `Width::Medium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Return a schema from `form()` to choose the fields. Use `content()` to arrange the [header](../schemas/layouts#adding-a-simple-header), form and status text. Include `status` to display messages such as the password reset confirmation. It stays hidden when there is no message.

This example puts the header above the [section](../schemas/sections) and leaves half the screen for a photo on larger screens:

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
        .content(|header, form, status| {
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
                                status,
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

### Choosing a page to extend

Customizing a page doesn't enable the feature. For example, enable `password_reset()` and use `reset_password_page()` to change only the page that opens from the email.

| Enabled by | Page method | Default fields passed to `form()` |
| --- | --- | --- |
| `login::<User>()` | `login_page()` | `email`, `password`, `remember` |
| `registration()` | `registration_page()` | `name`, `email`, `password`, `password_confirmation` |
| `password_reset()` | `request_password_reset_page()` | `email` |
| `password_reset()` | `reset_password_page()` | `email`, `password`, `password_confirmation`, `token` |

### Customizing the verification prompt

Use `email_verification_page()` to customize the prompt enabled by `email_verification()`. Its `content()` callback receives the `resend` [action](../actions/overview) instead of a form:

```rust
use filament::Panel;

use crate::models::User;

fn customize_prompt(panel: Panel<User>) -> Panel<User> {
    panel.email_verification_page(|page| {
        page.content(|header, resend, status| (header, resend.label("Send again"), status))
    })
}
```
