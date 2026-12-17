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

Call `CanAccessPanel()` after `Login[models.User]()` and before other panel settings, except when [configuring email verification per user](#making-email-verification-optional).

The built-in login and registration forms check access before signing the user in. Filament checks the signed-in user again before redirecting and on each protected panel request. [Authorize the records](../security/authorizing-users) a user may see or change separately.

All panels use Laravel's application session. A user who signs in to one panel can open any other panel that allows them, and signing out ends the application session.

Keep `auth.Session[models.User]{}` in the `web` middleware group, after session startup. The login page checks an email address and password and offers to remember the user, so use Laravel's email login and keep the `remember_token` column.

Serve the panel over HTTPS or localhost so Inertia can encrypt its browser history. If your application already has routes such as `/login` and `/logout`, give the panel its own path, such as `/admin`, to avoid route conflicts.

After sign-in, Filament returns the user to the requested page or redirects them to the panel's path. If you remove all panel pages, register a route at that path that returns an Inertia page or an Inertia location response for a full-page visit.

If your application requires a custom sign-in flow, such as a second factor, keep using your [application's middleware](overview#protecting-a-panel) instead of enabling `Login()`. The built-in page doesn't run your application's login handler.

## Checking panel access without a login page

Use `CanAccessPanel[models.User]()` without `Login()` to check users signed in through your application. Filament registers no account routes and returns `401` for guests and `403` for users who don't have access:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	CanAccessPanel[models.User](func(user *models.User) bool { return user.IsAdmin })
```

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

### Making email verification optional

Use `EmailVerification().RequiresEmailVerification(false)` to send verification links without blocking access to the panel. To require verification for some users, pass a callback to `RequiresEmailVerification()` before calling `CanAccessPanel()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("projects").
	Login[models.User]().
	EmailVerification().
	RequiresEmailVerification(func(user *models.User) bool { return user.IsAdmin }).
	CanAccessPanel(true)
```

## Keeping application email routes

If your application already names `password.reset` and `verification.verify` routes, register them in `Routes.Web`. Keep `{token}` in the reset path and `{id}` and `{hash}` in the verification path. Otherwise, the first panel that enables each feature supplies its route name.

## Disabling password reveal buttons

Use `RevealablePasswords(false)` to hide the reveal buttons on the panel's built-in password fields. You may override this setting on an individual field with `Revealable(true)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("projects").
	Login[models.User]().
	CanAccessPanel(true).
	RevealablePasswords(false)
```

<DynamicSetting language="go" methods="RevealablePasswords()" expressions="none" />

## Customizing the logout action

Use `LogoutAction()` to customize the sign-out button on protected pages and the email verification prompt:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("projects").
	Login[models.User]().
	CanAccessPanel(true).
	LogoutAction(func(action *filament.Action) {
		action.Label("Leave projects")
	})
```

Keep the logout action as a URL action. It can't call a server method, submit a form or open a modal or another surface.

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

Each built-in account form uses `SubmitUsing()` for its operation. Customize the provided `page.Form` to keep that behavior.

To replace the form, call `SubmitDirectly(true)` and `SubmitUsing()` on the new form and include it in the schema you pass to `page.Content()` or `page.Section.Schema()`. Reassigning `page.Form` alone doesn't change the page's schema.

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

Built-in account forms [submit directly](pages#submitting-a-form-directly). Keep the field names the built-in operation expects, including the [hidden](../forms/hidden) `page.Token` field on the password reset page. Adding a field doesn't automatically save it.

The email verification prompt uses `page.ResendAction` instead of a form. Customize it as an [action](../actions/overview), for example with `page.ResendAction.Label("Send again")`.

Registration and password reset use `rule.Password`, `hash.Password` and `Confirmed()` on the password field. The confirmation field uses `Submitted(false)`, so the handler receives only the password.

If you replace a field, provide its validation rules on the replacement. Leave new passwords unchanged when using the built-in operations. Laravel hashes them before saving.

### Customizing the submit action

Use `page.Form` to [customize the submit action](../forms/overview#customizing-the-submit-action) while keeping the login fields, validation and authentication handler:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func login(page *filament.LoginPage) {
	page.Form.SubmitAction(func(action *actions.Action) *actions.Action {
		return action.
			Label("Continue").
			Icon(filament.HeroiconArrowRight).
			Color(filament.ColorSuccess)
	})
}
```

### Replacing the submission handler

Use `SubmitUsing()` on the form to replace the built-in operation. For example, use `RequestPasswordResetPage()` to send reset links through your application's `PasswordRecovery` service:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

type PasswordRecovery interface {
	SendLink(ctx context.Context, email string) error
}

func Projects(recovery PasswordRecovery) *filament.Panel {
	return filament.NewPanel("projects").
		Login[models.User]().
		CanAccessPanel(true).
		PasswordReset().
		RequestPasswordResetPage(func(page *filament.RequestPasswordResetPage) {
			page.Form.SubmitUsing(func(ctx *filament.Context, data struct {
				Email string `json:"email"`
			}) error {
				return recovery.SendLink(ctx, data.Email)
			})
		})
}
```

Your handler receives validated form data and takes responsibility for the operation, including checking panel access before sending a link or signing a user in.

Filament keeps the panel's routes and redirects and skips the built-in success message. Return a [`*web.InputError`](../forms/overview#returning-validation-errors-from-the-submit-handler) to display errors. Returning a result from `SubmitResultUsing()` doesn't change the redirect.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout. By default, a [centered schema](../schemas/layouts#centering-a-schema) limits the card to `filament.WidthMedium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Use `page.Content()` to arrange the [header](../schemas/layouts#adding-a-simple-header), [section](../schemas/sections) and form. Include `page.Status` to show password reset messages.

This example puts the header above the card and leaves half the screen for a photo on larger screens:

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
							page.Status,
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
| `EmailVerification()` | `EmailVerificationPage()` | `*filament.EmailVerificationPage` |
