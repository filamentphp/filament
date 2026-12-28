---
title: Multi-factor authentication
---

## Introduction

Multi-factor authentication (MFA) asks users for a code after they enter their password. Users can set up an authenticator app or email verification codes on their [profile](authentication#enabling-a-profile-page). Your application stores the credentials and verifies the codes.

Panel MFA protects browser access. Enforce any second-factor requirement for resource APIs in your API authentication.

## Setting up authenticator app authentication

Install [Laravel Fortify](https://laravel.com/docs/fortify#two-factor-authentication) and run its migrations if your application doesn't already use it:

```bash
composer require laravel/fortify:^1.45
php artisan fortify:install
php artisan migrate
```

Enable `Features::twoFactorAuthentication(['confirm' => true])` in the `features` array in `config/fortify.php`. Add `TwoFactorAuthenticatable` to your user model and hide the secret and recovery codes from serialization:

```php
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable
{
    use TwoFactorAuthenticatable;

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];
}
```

If you only use Filament's account pages, call `Fortify::ignoreRoutes()` in your service provider's `register()` method. Otherwise, protect your application's own credential management routes with the same second-factor checks.

Pass `AppAuthentication` to `multiFactorAuthentication()` on each panel that accepts authenticator codes:

```php
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(true)
    ->profile()
    ->multiFactorAuthentication(AppAuthentication::make())
    ->register();
```

Filament doesn't redirect users to Fortify's challenge page. If a panel uses `canAccessPanel()` without `multiFactorAuthentication()`, users with MFA enabled can't access it, even if they're already signed in.

Users confirm their current password, scan a QR code or enter the setup key, then enter a code from their app. They pair the app once for all panels. Fortify uses your application's name in the authenticator app.

## Requiring multi-factor authentication

Setup is optional by default. The built-in login page challenges enrolled users before signing them in, even when setup is optional. If your application already signed the user in, Filament checks for an accepted challenge in the current session before opening the panel.

Pass `isRequired: true` to require setup before users can open the panel. They can complete setup without a profile page or a selected tenant:

```php
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(true)
    ->multiFactorAuthentication(AppAuthentication::make(), isRequired: true)
    ->register();
```

Use `requiresMultiFactorAuthentication()` to require setup for particular users. Pass `false` to make setup optional again:

```php
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(true)
    ->profile()
    ->multiFactorAuthentication(AppAuthentication::make())
    ->requiresMultiFactorAuthentication(static fn (User $user): bool => $user->can('manage-users'))
    ->register();
```

Calling `multiFactorAuthentication()` again replaces the providers and makes setup optional unless you pass `isRequired` again.

If none of a user's enrolled methods are accepted, Filament denies access. Users can't disable a method if the panel would reject every remaining method. If they disable their only method and setup is required, Filament returns them to setup.

## Enabling recovery codes

Use `recoverable()` to let users sign in with a single-use recovery code if they lose their device. Users can copy or download the codes only when they set up the app or regenerate their codes:

```php
use Filament\Auth\MultiFactor\App\AppAuthentication;

AppAuthentication::make()
    ->recoverable();
```

A recovery code doesn't grant access to a panel that requires an authenticator code. Users must verify their identity with an enrolled method or an accepted recovery code before adding or disabling a method or replacing codes.

Generating new codes invalidates the previous set. Use `regenerableRecoveryCodes(false)` to prevent replacement on this panel:

```php
use Filament\Auth\MultiFactor\App\AppAuthentication;

AppAuthentication::make()
    ->recoverable()
    ->regenerableRecoveryCodes(false);
```

## Setting up email authentication

Bind `Filament\Auth\MultiFactor\Email\Contracts\EmailCodeProvider` to your application's email code service in a service provider. Implement `isEnabled()`, `enable()` and `disable()` for the user's enrollment, `send()` to email a code and `verify()` to validate and consume it. Bind codes to the user, email address and session, expire them, and limit sends and attempts.

Add `EmailAuthentication` to the methods the panel accepts. Email codes alone don't require Fortify:

```php
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(true)
    ->profile()
    ->multiFactorAuthentication([
        AppAuthentication::make()->recoverable(),
        EmailAuthentication::make(),
    ], isRequired: true)
    ->register();
```

[Verifying an email address](authentication#requiring-email-verification) doesn't count as a sign-in challenge. If email is a user's only method, access to their inbox also lets them pair an authenticator app.

## Selecting methods for each user

Pass a callback to `multiFactorAuthentication()` to accept only an authenticator app for administrators and either method for other users:

```php
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(true)
    ->profile()
    ->multiFactorAuthentication(static fn (User $user): array => $user->can('manage-users')
        ? [AppAuthentication::make()]
        : [AppAuthentication::make(), EmailAuthentication::make()])
    ->register();
```

## Customizing the profile layout

If you replace the profile page's content, include `$this->getMultiFactorAuthenticationContentComponent()` outside the profile form to keep the management controls.

## Customizing the authentication pages

Pass a page instance or subclass to `setUpRequiredAction` or `challengeAction` to [customize the pages](authentication#customizing-the-authentication-pages). Use `multiFactorAuthenticationRoutePrefix()` and `setUpRequiredMultiFactorAuthenticationRouteSlug()` to change the default `multi-factor-authentication/set-up` path:

```php
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Pages\MultiFactorChallenge;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(true)
    ->multiFactorAuthentication(
        AppAuthentication::make(),
        setUpRequiredAction: SetUpRequiredMultiFactorAuthentication::make()->heading('Secure your account'),
        isRequired: true,
        challengeAction: MultiFactorChallenge::make()->heading('Enter your security code'),
    )
    ->multiFactorAuthenticationRoutePrefix('security')
    ->setUpRequiredMultiFactorAuthenticationRouteSlug('enroll')
    ->register();
```

Use `getSetUpRequiredMultiFactorAuthenticationUrl()` to get the setup URL. You may pass `setUpRequiredAction: null` to remove the separate setup page when enrollment is optional.
