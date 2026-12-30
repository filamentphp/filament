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

Use [tenancy](tenancy) to check which organizations each signed-in user may access. The panel's account pages stay outside the tenant routes.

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

The built-in login form uses Laravel's limit of five password attempts per minute per email address and IP address or IPv6 `/64` network, shared across panels. A correct password clears this limit.

To let users set up a second factor and enter codes in Filament, enable [multi-factor authentication](multi-factor-authentication). Otherwise, the login page sends users with Laravel's two-factor authentication to your application's `#[laravel::auth::page(two_factor_challenge)]` route. Return an Inertia page or an Inertia location response for a full-page visit.

Starting an application challenge replaces Laravel's intended URL with the panel's login URL. After completing the challenge, use `Redirect::intended()` to return users to the panel and resume their original request.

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

You may enable a [profile page](#enabling-a-profile-page), [email verification](#verifying-email-addresses-without-a-login-page) and [multi-factor authentication](multi-factor-authentication) with your application's sign-in.

Guests receive `401` and users denied access receive `403`. To redirect guests to your login page, add your [application's middleware](overview#protecting-a-panel).

## Enabling registration

Enable Filament's `database` feature and call `.registration((User::name, User::email, User::password))` on your panel to let visitors create an account. Pass the `String` columns for the name and email address and the `PasswordHash` column for the password.

Filament creates a user with the session's model and signs them in after the transaction commits. If the panel denies access, Filament rolls back the registration.

The default email field checks for an existing account using your user provider's `find_for_login()`. Give the `email` column a unique index to catch concurrent registrations and addresses changed by field transformations.

Laravel validates the confirmed password against the application's `PasswordRule` and hashes it when saving the user.

### Saving additional registration fields

The registration form uses [model persistence](../forms/persistence). To save the user's time zone, add a `timezone` column to your users table and model, then customize the form with `registration_page()`:

```rust
use filament::Panel;
use filament::forms::TextInput;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::model::model;
use laravel::validation::Rule;

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    pub timezone: String,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

Panel::new("account")
    .login::<User>()
    .can_access_panel(true)
    .registration((User::name, User::email, User::password))
    .registration_page(|page| {
        page.form(|fields| {
            (
                fields.name,
                fields.email,
                fields.password,
                fields.password_confirmation,
                TextInput::new(User::timezone)
                    .required(true)
                    .rule(Rule::timezone()),
            )
        })
    })
```

Only add fields visitors may set on their own account. Use `submitted(false)` on fields you want to validate without saving, such as a terms checkbox.

## Enabling password resets

Use `password_reset()` after `login::<User>()` to add a reset link to the login page. For password resets and verification, configure mail delivery and run your queue worker.

Implement `From<&User> for Address` once on your user model, as in the [email verification example](#requiring-email-verification). Password resets alone don't require `MustVerifyEmail`.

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

### Verifying email addresses without a login page

If your application signs users in, you may use `email_verification()` with `can_access_panel()` without enabling `login()`. Keep the verification handler above:

```rust
use filament::Panel;
use filament::auth::PanelAccess;
use laravel::auth::MustVerifyEmail;
use laravel::mail::Address;

fn projects<User: MustVerifyEmail>(access: impl PanelAccess<User>) -> Panel<User>
where
    for<'a> &'a User: Into<Address>,
{
    Panel::new("projects")
        .can_access_panel::<User>(access)
        .email_verification()
}
```

Users who haven't verified their address can request a link from the verification prompt. They must be signed in to the same account to open the link. Without `login()`, guests receive `401` instead of a redirect to a login page.

The built-in registration, password reset and sign-out features still require `login()`.

### Making email verification optional

Use `requires_email_verification(false)` after `email_verification()` to send verification links without blocking access to the panel. If your user model has an `is_admin` field, use `.requires_email_verification(|user: &User| user.is_admin)` to require verification only for administrators.

## Enabling a profile page

Enable Filament's `database` feature and call `.profile((User::name, User::email, User::email_verified_at))` to let users edit their name, email address and password.

Use `.profile((User::name, User::email))` only for models that don't track email verification. Filament checks for the third column at startup if the model derives `MustVerifyEmail` or has a field or column named `email_verified_at`, even on panels without `email_verification()`.

The profile belongs to the signed-in user. On tenant panels, it omits tenant navigation because no tenant is selected.

Changing the email address or password requires the current password. Leaving the new password blank keeps the existing one.

Filament allows five profile save attempts per minute per user and per IP address. An IPv6 `/64` network counts as one address, as in Laravel's own rate limits. Component requests and uploads don't count toward these limits.

After a password change, the current session stays signed in. Other sessions and existing remember-me cookies stop working, including the cookie on the current device.

By default, Filament displays the profile on a simple page. Call `simple_profile_page(false)` after `profile()` to use the panel layout. Use `profile_url()` to link to it or `without_profile()` to remove the page, clear its customizations and disable email change verification. If you re-enable verification later, Filament keeps your custom route prefix and slug.

### Saving additional profile fields

Use `profile_page()` to customize the default form. For example, if your users table has a `timezone` column, [model persistence](../forms/persistence) loads and saves it with the other fields:

```rust
use filament::Panel;
use filament::forms::TextInput;
use laravel::auth::{Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::model::model;
use laravel::validation::Rule;

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: u64,
    pub name: String,
    pub email: String,
    pub timezone: String,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
}

Panel::new("account")
    .can_access_panel::<User>(true)
    .profile((User::name, User::email))
    .profile_page(|page| {
        page.form(|fields| {
            (
                fields.name,
                fields.email,
                fields.password,
                fields.password_confirmation,
                fields.current_password,
                TextInput::new(User::timezone)
                    .required(true)
                    .rule(Rule::timezone()),
            )
        })
    })
```

Only add fields users may edit on their own account. Keep the email address and password unchanged during submission. The built-in profile operation rejects transformations of either value.

To [replace the layout](#customizing-the-page-layout), include the `form` component in your `content()` schema.

### Redirecting after a profile update

By default, users return to their profile. Use `redirect_url()` to send them elsewhere after saving. If the new email address requires verification, the verification prompt takes precedence.

```rust
use filament::Panel;

use crate::models::User;

fn customize_profile(panel: Panel<User>) -> Panel<User> {
    panel.profile_page(|page| page.redirect_url("/account/dashboard"))
}
```

<DynamicSetting language="rust" methods="redirect_url()" expressions="none" />

In a callback, use `context.subject::<User>()?` to read the saved user. A blank URL returns the user to their profile. Use `without_redirect_url()` to restore the default redirect.

### Verifying a new email address

By default, changing the email address clears the verification timestamp. If you enabled `email_verification()`, Filament sends a verification link to the new address.

Use `email_change_verification(true)` to keep the current address until the user verifies the new one. Give the email column a unique index, [configure mail delivery](#enabling-password-resets) and use a shared cache store with atomic locks.

You may pass a callback such as `.email_change_verification(|user: &User| user.is_admin)`. Passing `false` disables the routes and doesn't require a profile. To change the link paths, use `email_change_verification_route_prefix()` and `email_change_verification_route_slug()`.

Filament queues `filament::auth::VerifyEmailChange` for the new address and `filament::auth::NoticeOfEmailChangeRequest` with a link to block the change for the old one. Both links expire after 60 minutes.

Only the latest email change request for that account across all panels remains valid. Changing the address directly on another panel cancels any pending request. Other profile changes take effect immediately without cancelling it.

Listen for `filament::auth::EmailChangeVerified<User>` after the change commits. Use `event.user` for the updated user and `event.previous_email` for the old address.

### Customizing the profile action

Use `profile_action()` to change the link to the profile page or `without_profile_action()` to restore the default link. Keep it a URL action without a modal, component method or form submission:

```rust
use filament::Panel;

use crate::models::User;

fn customize_profile(panel: Panel<User>) -> Panel<User> {
    panel.profile_action(|action| action.label("My account"))
}
```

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

Built-in account forms [submit directly](pages#submitting-a-form-directly). Keep the field names the built-in operation expects, including the [hidden](../forms/hidden) `token` field on the password reset page.

Registration, profile updates and password reset use `rule(Rule::password())` and `confirmed()` on the password field. To change the confirmation error, use `validation_messages([("confirmed", "Passwords must match.")])` on that field.

The confirmation field uses `submitted(false)`, so the handler receives only the password. Leave passwords unchanged when using the built-in operations.

If you replace a field, include the validation rules it needs. Filament uses the form schema to validate the fields before applying [field transformations](../forms/overview#changing-a-fields-submitted-value).

### Restricting access to an account page

Use [`authorize_access()`](navigation#authorizing-access-to-a-page) to restrict an account page. Filament checks access on every visit and submission, and hides the profile action when the user can't open the profile.

```rust
use filament::{Context, Panel};
use laravel::auth::Access;

use crate::models::User;

fn restrict_profile(panel: Panel<User>) -> Panel<User> {
    panel.profile_page(|page| {
        page.authorize_access(|context: Context| async move {
            let user = context.request().user::<User>().await?;

            Ok(Access::from(user.is_some_and(|user| user.editor)))
        })
    })
}
```

Use `without_authorize_access()` to remove the restriction without changing the panel's authentication requirements.

<DynamicSetting language="rust" methods="authorize_access()" expressions="none" />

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

To keep the built-in operation, customize the form passed to `form_content_component()` or `content()`. If you return a new `Form` instead, call `submit_directly(true)` and give it its own handler or model persistence.

Use `submit_using()` on the provided form to replace the built-in operation. On the registration and profile forms, call `without_persistence()` first. Your handler then takes responsibility for saving the user, hashing passwords and handling email changes or sign-in.

Filament limits replacement login handlers to six submissions per minute per email address and IP network, including successful attempts. For password sign-in, use `Auth::validate()` and `login(&user).with_two_factor()` to apply Laravel's password limit as well and challenge enrolled users.

When replacing profile persistence, also provide `fill_using()` to populate the form with editable values. Never fill password fields or include password hashes, remember tokens or other credentials in the form state.

For example, after [enabling password resets](#enabling-password-resets), use `request_password_reset_page()` to send reset links through your application's `PasswordRecovery` service:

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

fn customize_password_reset(panel: Panel<User>) -> Panel<User> {
    panel.request_password_reset_page(|page| {
        page.form_content_component(|form| {
            form.submit_using(|_, data: RequestPasswordReset| async move {
                let recovery = laravel::resolve::<dyn PasswordRecovery>().await?;
                recovery.send_link(data.email).await
            })
        })
    })
}
```

Bind `dyn PasswordRecovery` to your implementation in Laravel's service container. Your handler receives validated form data and takes responsibility for the operation, including checking panel access before sending a link or signing a user in.

Filament keeps the panel's routes and redirects and skips the built-in success notification. Return an [`InvalidInput`](../forms/overview#returning-validation-errors-from-the-submit-handler) error to display errors. The handler's return value doesn't change the redirect.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout. By default, a [centered schema](../schemas/layouts#centering-a-schema) limits the card to `Width::Medium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Return a schema from `form()` to choose the fields. Use `content()` to arrange the [header](../schemas/layouts#adding-a-simple-header) and form.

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

To remove the card, place `form` directly in `Center`. The form uses your `form()` schema and keeps its original submission route. Messages such as a successful password reset appear as [notifications](../notifications/overview), whatever the layout.

Use `title()` to set the browser title. The heading defaults to the title, as does the submit label on login and registration pages. You may use `header()` and `submit_action_label()` without changing the layout.

### Choosing a page to extend

Customizing a page doesn't enable the feature. For example, enable `password_reset()` and use `reset_password_page()` to change only the page that opens from the email.

| Enabled by | Page method | Default fields passed to `form()` |
| --- | --- | --- |
| `login::<User>()` | `login_page()` | `email`, `password`, `remember` |
| `registration()` | `registration_page()` | `name`, `email`, `password`, `password_confirmation` |
| `profile()` | `profile_page()` | `name`, `email`, `password`, `password_confirmation`, `current_password` |
| `password_reset()` | `request_password_reset_page()` | `email` |
| `password_reset()` | `reset_password_page()` | `email`, `password`, `password_confirmation`, `token` |

### Customizing the verification prompt

Use `email_verification_page()` to customize the prompt enabled by `email_verification()`. Its `content()` callback receives the `resend` [action](../actions/overview) instead of a form:

```rust
use filament::Panel;

use crate::models::User;

fn customize_prompt(panel: Panel<User>) -> Panel<User> {
    panel.email_verification_page(|page| {
        page.content(|header, resend| (header, resend.label("Send again")))
    })
}
```
