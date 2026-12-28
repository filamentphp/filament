---
title: Multi-factor authentication
---

## Introduction

Multi-factor authentication (MFA) asks users for a code after they enter their password. Users can set up an authenticator app or email verification codes on their [profile](authentication#enabling-a-profile-page). Your application stores the credentials and verifies the codes.

Panel MFA protects browser access. Enforce any second-factor requirement for resource APIs in your API authentication.

## Setting up authenticator app authentication

Configure [session authentication](authentication), enable Filament's `database` feature for the profile page and add a nullable `two_factor` text column to your `users` table. Laravel's `Authenticatable` derive recognizes the encrypted column on your model:

```rust
use filament::Panel;
use filament::auth::AppAuthentication;
use laravel::auth::{Authenticatable, RememberToken, TwoFactorCredentials};
use laravel::crypt::Encrypted;
use laravel::hash::PasswordHash;
use laravel::model::model;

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
    #[serde(skip)]
    pub two_factor: Option<Encrypted<TwoFactorCredentials>>,
}

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .profile((User::name, User::email))
    .multi_factor_authentication(AppAuthentication::new())
```

Laravel requires a `#[laravel::auth::page(two_factor_challenge)]` route for this model. Keep your application's challenge route for logins outside Filament and [panels without MFA pages](authentication). Protect your application's own credential management routes with the same second-factor checks.

Users confirm their current password, scan a QR code or enter the setup key, then enter a code from their app. They pair the app once for all panels. Laravel uses your application's name in the authenticator app.

## Requiring multi-factor authentication

Setup is optional by default. The built-in login page challenges enrolled users before signing them in, even when setup is optional. If your application already signed the user in, Filament checks for an accepted challenge in the current session before opening the panel.

Use `requires_multi_factor_authentication(true)` to require setup before users can open the panel. They can complete setup without a profile page or a selected tenant:

```rust
use filament::Panel;
use filament::auth::AppAuthentication;

use crate::models::User;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .multi_factor_authentication(AppAuthentication::new())
    .requires_multi_factor_authentication(true)
```

You may pass a predicate such as `.requires_multi_factor_authentication(|user: &User| user.is_admin)` to require setup for particular users. Passing `false` or replacing the providers with `multi_factor_authentication()` makes setup optional again.

If none of a user's enrolled methods are accepted, Filament denies access. Users can't disable a method if the panel would reject every remaining method. If they disable their only method and setup is required, Filament returns them to setup.

## Enabling recovery codes

Use `recoverable(true)` to let users sign in with a single-use recovery code if they lose their device. Users can copy or download the codes only when they set up the app or regenerate their codes:

```rust
use filament::auth::AppAuthentication;

AppAuthentication::new()
    .recoverable(true)
```

A recovery code doesn't grant access to a panel that requires an authenticator code.

Users must verify their identity with an enrolled method or an accepted recovery code before adding or disabling a method or replacing codes. Generating new codes invalidates the previous set. Use `regenerable_recovery_codes(false)` to prevent replacement on this panel:

```rust
use filament::auth::AppAuthentication;

AppAuthentication::new()
    .recoverable(true)
    .regenerable_recovery_codes(false)
```

## Setting up email authentication

Implement `filament::auth::EmailCodeProvider<User>` on your application's email code service and `From<&User>` for `laravel::mail::Address`. Use `is_enabled()`, `enable()` and `disable()` for enrollment, `send()` to email a code and `verify()` to validate and consume it. Bind codes to the user, email address and session, expire them, and limit sends and attempts.

Register the service once in your application so every panel can check whether a user has enabled email codes, even if the panel doesn't offer them:

```rust
use filament::auth::{EmailAuthentication, EmailCodeProvider};
use laravel::Application;
use laravel::foundation::ApplicationBuilder;

use crate::models::User;

fn configure(email_codes: impl EmailCodeProvider<User>) -> ApplicationBuilder {
    Application::configure()
        .with_services(move |services| EmailAuthentication::register(services, email_codes))
}
```

Pass `EmailAuthentication::new()` alone or pair it with `AppAuthentication` in display order:

```rust
use filament::Panel;
use filament::auth::{AppAuthentication, EmailAuthentication};

use crate::models::User;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .profile((User::name, User::email))
    .multi_factor_authentication((
        AppAuthentication::new().recoverable(true),
        EmailAuthentication::new(),
    ))
    .requires_multi_factor_authentication(true)
```

A panel without MFA pages denies access to email-only users. If the user also has an authenticator app, that panel hands sign-in to Laravel's challenge route.

[Verifying an email address](authentication#requiring-email-verification) doesn't count as a sign-in challenge. If email is a user's only method, access to their inbox also lets them pair an authenticator app.

## Selecting methods for each user

Pass a callback returning `MultiFactorProviders<User>` when the choices differ between users. For example, you may accept only an authenticator app for administrators and either method for other users:

```rust
use filament::Panel;
use filament::auth::{AppAuthentication, EmailAuthentication, MultiFactorProviders};

use crate::models::User;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .profile((User::name, User::email))
    .multi_factor_authentication(|user: &User| -> MultiFactorProviders<User> {
        let app = AppAuthentication::new();
        if user.is_admin {
            app.into()
        } else {
            (app, EmailAuthentication::new()).into()
        }
    })
```

## Customizing the profile layout

If you replace the profile page's content, include `multi_factor_authentication_section::<User>()` to keep the built-in controls. The section is hidden when the panel offers no methods to the current user:

```rust
use filament::Panel;
use filament::auth::multi_factor_authentication_section;

use crate::models::User;

fn customize(panel: Panel<User>) -> Panel<User> {
    panel.profile_page(|page| {
        page.content(|header, form| {
            (header, form, multi_factor_authentication_section::<User>())
        })
    })
}
```

## Customizing the authentication pages

Use `set_up_required_multi_factor_authentication_page()` and `multi_factor_challenge_page()` to [customize the pages](authentication#customizing-the-authentication-pages). To change the default `multi-factor-authentication/set-up` path, set the shared route prefix and setup slug:

```rust
use filament::Panel;
use filament::auth::AppAuthentication;

use crate::models::User;

Panel::new("admin")
    .login::<User>()
    .can_access_panel(true)
    .multi_factor_authentication(AppAuthentication::new())
    .requires_multi_factor_authentication(true)
    .set_up_required_multi_factor_authentication_page(|page| {
        page.header(|header| header.heading("Secure your account"))
    })
    .multi_factor_challenge_page(|page| {
        page.header(|header| header.heading("Enter your security code"))
    })
    .multi_factor_authentication_route_prefix("security")
    .set_up_required_multi_factor_authentication_route_slug("enroll")
```

Use `set_up_required_multi_factor_authentication_url()` to get the setup URL. You may remove the separate setup page with `without_set_up_required_multi_factor_authentication_page()` when enrollment is optional.

Use `without_multi_factor_authentication()` to remove the panel's MFA pages and requirement. If you enable MFA again, Filament keeps your custom route prefix and slug.
