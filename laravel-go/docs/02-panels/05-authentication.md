---
title: Authentication
---

## Introduction

Use `Login()` to give a panel a login page and a sign-out button. Pass the user type from your application's `auth.Session` middleware:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	Login[models.User]().
	CanAccessPanel(func(user *models.User) bool { return user.IsAdmin })
```

Call `CanAccessPanel()` immediately after `Login[models.User]()`. Other panel setters return `*Panel`, which doesn't have `CanAccessPanel()`.

Filament passes the user to the callback before signing them in and checks access again on each protected panel request. [Authorize the records](../security/authorizing-users) a user may see or change separately.

All panels use Laravel's application session. A user who signs in to one panel can open any other panel that allows them, and signing out ends the application session.

Keep `auth.Session[models.User]{}` in the `web` middleware group, after session startup. The login page checks an email address and password and offers to remember the user, so use Laravel's email login and keep the `remember_token` column.

Serve the panel over HTTPS or localhost so Inertia can encrypt its browser history. If your application already has routes such as `/login` and `/logout`, give the panel its own path, such as `/admin`, to avoid route conflicts.

After sign-in, Filament returns the user to the requested page or redirects them to the panel's path. If you remove all panel pages, register a route at that path that returns an Inertia page or an Inertia location response for a full-page visit.

If your application requires a custom sign-in flow, such as a second factor, keep using your [application's middleware](overview#protecting-a-panel) instead of enabling `Login()`. The built-in page doesn't run your application's login handler.

## Enabling registration

Use `Registration()` to let visitors create an account with their name, email address and password. Use `CanAccessPanel(true)` only if every authenticated user may enter this panel, or `CanAccessPanel(false)` to deny everyone:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	Registration()
```

Filament creates a user with the session's model and signs them in. Give the `email` column a unique index. If the panel denies access, Filament rolls back the registration.

Registration and password resets use your application's `rule.Password` policy.

## Enabling password resets

Use `PasswordReset()` to add a link to the login page. Configure mail delivery, run a queue worker and implement `MailAddress() mail.Address` on your user model for Laravel's account emails:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	PasswordReset()
```

Filament checks panel access before requesting a reset link by looking up the user model's `email` column directly. Your configured `auth.Users` provider must find the same user for that address.

Laravel stores reset tokens and rate limits in your cache, so share it across application servers.

The link in the email opens the panel that sent it. Changing a password changes it for the entire application.

## Requiring email verification

Give your user model Laravel's `EmailVerifiedAt *time.Time` field and configure [account emails](#enabling-password-resets). Use `EmailVerification()` to require a verified email address before users may open the panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	Registration().
	PasswordReset().
	EmailVerification()
```

Filament sends a signed verification link on registration and lets signed-in users request another. If you supply your own `auth.Users` provider, implement `auth.EmailVerifier` too.

Laravel's default provider writes `email_verified_at`. If your model uses `EmailVerified bool` instead, supply a provider whose `MarkEmailAsVerified()` updates that flag.

## Keeping application email routes

If your application already names `password.reset` and `verification.verify` routes, register them in `Routes.Web`. Keep `{token}` in the reset path and `{id}` and `{hash}` in the verification path. Otherwise, the first panel that enables each feature supplies its route name.

## Customizing the authentication pages

Use `LoginPage()` to customize the login page for one panel. To change a field without replacing the form, configure it in the callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("projects").
	Login[models.User]().
	CanAccessPanel(true).
	LoginPage(func(page *filament.LoginPage) {
		page.Password.Revealable(false)
	})
```

Use `page.Form.Schema()` to choose the fields. This example changes the email label and helper text, disables the password reveal button and omits the "Remember me" checkbox:

```go
import "github.com/filamentphp/filament-laravel-go"

func login(page *filament.LoginPage) {
	page.Form.Schema(filament.NewSchema(
		page.Email.
			Label("Work email").
			HelperText("Use your company address."),
		page.Password.
			Revealable(false),
	))
}
```

Keep the field names the authentication handler expects. Adding fields or validation rules to the schema doesn't change what the handler validates or saves.

The form posts directly to the panel's authentication route. Live updates, component methods and `SubmitUsing()` don't run on these pages. Use fixed options for selects and leave out file uploads and repeaters, which require server updates.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout. By default, a [centered schema](../schemas/layouts#centering-a-schema) limits the card to `filament.WidthMedium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Use `page.Content()` to arrange the [header](../schemas/layouts#adding-a-simple-header), [section](../schemas/sections) and form. This example puts the header above the card and leaves half the screen for a photo on larger screens:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func login(page *filament.LoginPage) {
	page.Content(filament.NewSchema().
		Columns(2).
		Gap(false).
		Components([]filament.Component{
			schemas.NewCenter().
				MaxWidth(filament.WidthMedium).
				ExtraAttributes(map[string]string{"class": "project-login"}).
				Schema([]filament.Component{
					page.Header.
						Heading("Welcome back"),
					page.Section.
						Schema([]filament.Component{
							schemas.NewText("Sign in to view your projects."),
							page.Form.
								SubmitActionLabel("Continue"),
						}),
				}),
		}))
}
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

To remove the card, place `page.Form` directly in `Center`. The form keeps its schema and original submission route.

`page.Title()` sets the browser title and default heading. On the login and registration pages, it also sets the default submit label. `page.Header.Heading()` and `page.Form.SubmitActionLabel()` override these defaults in either order.

### Choosing a page to extend

Each callback configures the page when the panel is registered. Customizing a page doesn't enable the feature. For example, enable `PasswordReset()` and use `ResetPasswordPage()` to change only the page that opens from the email.

| Enabled by | Page method | Callback parameter |
| --- | --- | --- |
| `Login[models.User]()` | `LoginPage()` | `*filament.LoginPage` |
| `Registration()` | `RegistrationPage()` | `*filament.RegistrationPage` |
| `PasswordReset()` | `RequestPasswordResetPage()` | `*filament.RequestPasswordResetPage` |
| `PasswordReset()` | `ResetPasswordPage()` | `*filament.ResetPasswordPage` |
| `EmailVerification()` | `EmailVerificationPage()` | `*filament.AuthPage` |
