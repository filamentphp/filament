---
title: Multi-factor authentication
---

## Introduction

Multi-factor authentication (MFA) asks users for a code after they enter their password. Users can set up an authenticator app or email verification codes on their [profile](authentication#enabling-a-profile-page). Your application stores the credentials and verifies the codes.

Panel MFA protects browser access. Enforce any second-factor requirement for resource APIs in your API authentication.

## Setting up authenticator app authentication

Keep `auth.Session[models.User]{}` in the `web` middleware group. In a migration, add a nullable `two_factor` text column to your users table:

```go
import (
	"context"

	"go.laravel.com/schema"
)

func addTwoFactorToUsers(ctx context.Context) error {
	return schema.Alter(ctx, "users", func(table *schema.Blueprint) {
		table.Text("two_factor").Nullable()
	})
}
```

Add the encrypted `TwoFactor` field to your user model and implement Laravel's `auth.TwoFactorAuthenticatable` interface with value receivers:

```go
import (
	"strconv"

	"go.laravel.com/auth"
	"go.laravel.com/crypt"
)

type User struct {
	ID            int64
	Name          string
	Email         string
	Password      string `json:"-"`
	RememberToken *string `json:"-"`
	TwoFactor     *crypt.Encrypted[auth.TwoFactorCredentials] `json:"-"`
}

var _ auth.TwoFactorAuthenticatable = User{}

func (u User) AuthIdentifier() string { return strconv.FormatInt(u.ID, 10) }

func (u User) AuthPassword() string { return u.Password }

func (u User) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

func (u User) TwoFactorAccount() string { return u.Email }

func (u User) TwoFactorCredentials() *auth.TwoFactorCredentials {
	if u.TwoFactor == nil {
		return nil
	}

	return &u.TwoFactor.Value
}
```

Pass `filament.NewAppAuthentication[models.User]()` to `MultiFactorAuthentication()` on each panel that accepts authenticator codes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	Login[models.User]().
	CanAccessPanel(true).
	Profile().
	MultiFactorAuthentication(filament.NewAppAuthentication[models.User]())
```

Users confirm their current password, scan a QR code or enter the setup key, then enter a code from their app. They pair the app once for all panels. Laravel uses your application's name and `TwoFactorAccount()` to label the account.

Laravel requires your application to register a route named `two-factor.challenge` for users implementing `auth.TwoFactorAuthenticatable`. Panel challenges use separate routes. If all sign-ins use panels with multi-factor authentication, your application route can redirect to a panel's login page.

Protect your application's own credential management routes with the same second-factor checks.

## Requiring multi-factor authentication

Setup is optional by default. The built-in login page challenges enrolled users before signing them in, even when setup is optional. If your application already signed the user in, Filament checks for an accepted challenge in the current session before opening the panel.

Filament uses Laravel's `auth.ModelUsers` to reload the account for panel challenges and email enrollment changes. Put any additional access restrictions in `CanAccessPanel()` so Filament can check them again after verifying a code.

Call `RequiresMultiFactorAuthentication(true)` after `MultiFactorAuthentication()` to require setup for everyone:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	Login[models.User]().
	CanAccessPanel(true).
	MultiFactorAuthentication(filament.NewAppAuthentication[models.User]()).
	RequiresMultiFactorAuthentication(true)
```

Pass `false` to make setup optional again. Replacing the providers resets setup to optional.

Users can complete setup without a profile page or a selected tenant. If the panel [requires email verification](authentication#requiring-email-verification), users must verify their address before setting up a method.

To require setup for particular users, pass a callback between `Login()` and `CanAccessPanel()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	Login[models.User]().
	MultiFactorAuthentication(filament.NewAppAuthentication[models.User]()).
	RequiresMultiFactorAuthentication(func(user *models.User) bool { return user.IsAdmin }).
	CanAccessPanel(true).
	Profile()
```

If none of a user's enrolled methods are accepted, Filament denies access. Users can't disable a method if the panel would reject every remaining method. If they disable their only method and setup is required, Filament returns them to setup.

## Enabling recovery codes

Use `Recoverable(true)` to let users sign in with a single-use recovery code if they lose their device. Users can copy or download the codes only when they set up the app or regenerate their codes.

A recovery code doesn't grant access to a panel that requires an authenticator code.

Users must verify their identity with an enrolled method or an accepted recovery code before adding or disabling a method or replacing codes. Generating new codes invalidates the previous set. Use `RegenerableRecoveryCodes(false)` to prevent replacement on this panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewAppAuthentication[models.User]().
	Recoverable(true).
	RegenerableRecoveryCodes(false)
```

## Setting up email authentication

Implement `filament.EmailCodeProvider[models.User]` on your application's email service. `IsEnabled()`, `Enable()` and `Disable()` manage enrollment. `Send()` emails a code, and `Verify()` checks and consumes it. Each method receives the request and a pointer to the user, who may not yet be signed in.

Bind codes to the user, email address and session, expire them, and limit sends and attempts.

Register the service once with `WithEmailCodeProvider()` before your panels in `laravel.Options.Packages`. Pass `NewEmailAuthentication()` alongside the authenticator app or on its own in panels that accept email codes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	laravel "go.laravel.com"

	"app/models"
)

func Packages(emailCodes filament.EmailCodeProvider[models.User]) []laravel.Package {
	admin := filament.NewPanel("admin").
		Login[models.User]().
		CanAccessPanel(true).
		Profile().
		MultiFactorAuthentication(
			filament.NewAppAuthentication[models.User]().Recoverable(true),
			filament.NewEmailAuthentication(),
		).
		RequiresMultiFactorAuthentication(true)

	return []laravel.Package{filament.WithEmailCodeProvider(emailCodes), admin}
}
```

[Verifying an email address](authentication#requiring-email-verification) doesn't count as a sign-in challenge. If email is a user's only method, access to their inbox also lets them pair an authenticator app.

## Selecting methods for each user

Pass a callback to `MultiFactorAuthentication()` between `Login()` and `CanAccessPanel()`. Filament checks the methods for the user signing in and again on subsequent requests.

If your application handles sign-in, use `SessionUser[models.User]()` instead of `Login()` to configure both callbacks without adding login or logout routes. For example, you may require an authenticator app for administrators and allow email codes for other users:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	SessionUser[models.User]().
	MultiFactorAuthentication(func(user *models.User) []filament.MultiFactorAuthenticationProvider {
		methods := []filament.MultiFactorAuthenticationProvider{filament.NewAppAuthentication[models.User]()}
		if !user.IsAdmin {
			methods = append(methods, filament.NewEmailAuthentication())
		}

		return methods
	}).
	RequiresMultiFactorAuthentication(func(user *models.User) bool { return user.IsAdmin }).
	CanAccessPanel(true).
	Profile()
```

## Customizing the profile layout

When replacing the [profile page](authentication#enabling-a-profile-page) content, include `page.MultiFactorAuthentication` outside `page.Form`. This section is available when you configure multi-factor authentication.

## Customizing the authentication pages

Use `SetUpRequiredMultiFactorAuthenticationPage()` and `MultiFactorChallengePage()` to [customize the pages](authentication#customizing-the-authentication-pages). Use `MultiFactorAuthenticationRoutePrefix()` and `SetUpRequiredMultiFactorAuthenticationRouteSlug()` to change the default `multi-factor-authentication/set-up` path:

```go
import "github.com/filamentphp/filament-laravel-go"

func CustomizeSecurity(panel *filament.Panel) {
	panel.MultiFactorAuthenticationRoutePrefix("security").
		SetUpRequiredMultiFactorAuthenticationRouteSlug("enroll").
		SetUpRequiredMultiFactorAuthenticationPage(func(page *filament.AuthPage) {
			page.Header.Heading("Secure your account")
		}).
		MultiFactorChallengePage(func(page *filament.AuthPage) {
			page.Header.Heading("Enter your security code")
		})
}
```

`SetUpRequiredMultiFactorAuthenticationURL()` returns the setup URL, or an empty string if the page is disabled. Use `WithoutSetUpRequiredMultiFactorAuthenticationPage()` only when setup isn't required.
