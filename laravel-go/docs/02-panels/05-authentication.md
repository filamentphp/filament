---
title: Authentication
---

## Introduction

Use `Login()` to give a panel a login page and a sign-out button. Pass the user type from your application's `auth.Session` middleware, which implements Laravel's `auth.Authenticatable`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("admin").
	Login[models.User]().
	CanAccessPanel(func(user *models.User) bool { return user.IsAdmin })
```

Call `CanAccessPanel()` after `Login[models.User]()` and before other panel settings, except when configuring [email verification](#making-email-verification-optional), [email changes](#verifying-a-new-email-address) or [multi-factor authentication](multi-factor-authentication#requiring-multi-factor-authentication) per user.

The built-in login and registration forms check access before signing the user in. Filament checks the signed-in user again before redirecting and on each protected panel request. [Authorize the records](../security/authorizing-users) a user may see or change separately.

All panels use Laravel's application session. A user who signs in to one panel can open any other panel that allows them, and signing out ends the application session.

Keep `auth.Session[models.User]{}` in the `web` middleware group, after session startup. The login page checks an email address and password and offers to remember the user, so use Laravel's email login and keep the `remember_token` column.

The built-in login form uses Laravel's limit of five password attempts per minute per email address and IP address or IPv6 `/64` network, shared across panels. A correct password clears this limit.

Use [multi-factor authentication](multi-factor-authentication) to let users pair an authenticator app and enter codes in the panel. For users with Laravel's two-factor authentication, name your application's challenge route `two-factor.challenge`.

Panels without multi-factor authentication and custom login handlers that return `auth.ErrTwoFactorRequired` hand the challenge to your application. Return an Inertia page or an Inertia location response for a full-page visit. After completing the challenge, use `auth.RedirectIntended()` to return users to the panel's login URL and resume their original request.

Serve the panel over HTTPS or localhost so Inertia can encrypt its browser history. If your application already has routes such as `/login` and `/logout`, give the panel its own path, such as `/admin`, to avoid route conflicts.

After sign-in, Filament returns the user to the requested page or redirects them to the panel's path. If you remove all panel pages, register a route at that path that returns an Inertia page or an Inertia location response for a full-page visit.

If your application requires a custom sign-in flow, keep using your [application's middleware](overview#protecting-a-panel) instead of enabling `Login()`. The built-in page doesn't run your application's login handler.

## Checking panel access without a login page

Use `CanAccessPanel[models.User]()` without `Login()` to check users signed in through your application. Filament registers no login or logout routes and returns `401` for guests and `403` for users who don't have access:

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

Filament creates a user with the session's model and signs them in after the transaction commits. Give the `email` column a unique index. If the panel denies access, Filament rolls back the registration.

If your middleware wraps registration in a database transaction, commit it before Laravel's `middleware.StartSession` saves the session. Otherwise, the browser won't receive the signed-in session.

Registration, profile updates and password resets use your application's `rule.Password` policy.

### Saving additional registration fields

The registration form uses [model persistence](../forms/persistence). To save the user's time zone, add a `timezone` column to your users table and a `Timezone string` field to your user model, then customize the form with `RegistrationPage()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation/rule"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	Registration().
	RegistrationPage(func(page *filament.RegistrationPage) {
		page.Form.Schema(filament.NewSchema(
			page.Name,
			page.Email,
			page.Password,
			page.PasswordConfirmation,
			forms.NewTextInput("timezone").
				Required(true).
				Rule(rule.Timezone),
		))
	})
```

Only add fields visitors may set on their own account. Use `Submitted(false)` on fields you want to validate without saving, such as a terms checkbox.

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

Implement Laravel's `auth.MustVerifyEmail` on your user model and configure [account emails](#enabling-password-resets). Use `EmailVerification()` with the panel's user type to require a verified email address before users may open the panel:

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
	EmailVerification[models.User]()
```

Filament sends a signed verification link on registration and lets signed-in users request another. If you supply your own `auth.Users` provider, implement `auth.EmailVerifier` too.

Laravel's default provider writes `email_verified_at`. If your model uses `EmailVerified bool` instead, return it from `HasVerifiedEmail()` and supply a provider whose `MarkEmailAsVerified()` updates that flag.

### Verifying email addresses without a login page

If your application signs users in, you may use `EmailVerification()` with `CanAccessPanel()` without enabling `Login()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("projects").
	CanAccessPanel[models.User](func(user *models.User) bool { return user.IsAdmin }).
	EmailVerification[models.User]()
```

Users who haven't verified their address can request a link from the verification prompt. They must be signed in to the same account to open the link. Without `Login()`, guests receive `401` instead of a redirect to a login page.

The built-in registration, password reset and sign-out features still require `Login()`.

### Making email verification optional

Use `EmailVerification[models.User]().RequiresEmailVerification(false)` to send verification links without blocking access to the panel. To require verification for some users, pass a callback to `RequiresEmailVerification()` before calling `CanAccessPanel()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("projects").
	Login[models.User]().
	EmailVerification[models.User]().
	RequiresEmailVerification(func(user *models.User) bool { return user.IsAdmin }).
	CanAccessPanel(true)
```

## Enabling a profile page

Use `Profile()` to let users edit their name, email address and password. You may also enable it without `Login()` if your application signs users in:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	Profile()
```

The profile belongs to the signed-in user. On tenant panels, it omits tenant navigation because no tenant is selected.

Changing the email address or password requires the current password. Leaving the new password blank keeps the existing one.

Filament allows five profile save attempts per minute per user and per IP address. An IPv6 `/64` network counts as one address, as in Laravel's own rate limits. Component requests and uploads don't count toward these limits.

By default, Filament displays the profile on a simple page. To use the panel layout, call `SimpleProfilePage(false)` after `Profile()`. Use `ProfileURL()` to link to the page or `WithoutProfile()` to remove it. `ProfileURL()` returns an empty string when the page is disabled.

To redirect users after saving, call `page.RedirectURL("/app/dashboard")` inside `ProfilePage()`. Required email verification takes precedence over the redirect.

<DynamicSetting language="go" methods="RedirectURL()" expressions="none" />

Use `page.WithoutRedirectURL()` to return users to their profile after saving.

After a password change, the current session stays signed in. Existing remember-me cookies stop working, including the cookie on the current device.

If middleware wraps the update in a transaction, commit it before Laravel's `middleware.StartSession` saves the session.

### Saving additional profile fields

Use `ProfilePage()` to customize the default form. If your users table has a `timezone` column and your model has a `Timezone string` field, [model persistence](../forms/persistence) loads and saves it with the other fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation/rule"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Profile().
	ProfilePage(func(page *filament.ProfilePage) {
		page.Form.Schema(filament.NewSchema(
			page.Name,
			page.Email,
			page.Password,
			page.PasswordConfirmation,
			page.CurrentPassword,
			forms.NewTextInput("timezone").
				Required(true).
				Rule(rule.Timezone),
		))
	})
```

Only add fields users may edit on their own account. Submit the profile email address and password unchanged, without field transformations.

Use [`Unique[models.User]()`](../forms/validation#unique) on each additional field that must be unique. Filament reports a conflict on `email` only when another account has claimed that address.

To [replace the layout](#customizing-the-page-layout), include `page.Form` in `page.Content()`.

### Verifying a new email address

By default, changing the email address clears `email_verified_at`. If you enabled `EmailVerification()`, Filament sends a verification link to the new address.

Use `EmailChangeVerification(true)` to keep the current address until the user verifies the new one. Give the `email` column a unique index, configure [account emails](#enabling-password-resets) and use a shared cache store with atomic locks:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	Login[models.User]().
	CanAccessPanel(true).
	Profile().
	EmailChangeVerification(true)
```

<DynamicSetting language="go" methods="EmailChangeVerification()" expressions="none" />

After `CanAccessPanel()`, use `ctx.Subject[models.User]()` in the callback to check the signed-in user, including when your application handles sign-in. Between `Login[models.User]()` and `CanAccessPanel()`, you may instead call `EmailChangeVerification(func(user *models.User) bool { return user.IsAdmin })`.

Filament queues `filament.VerifyEmailChange` with a confirmation link for the new address and `filament.NoticeOfEmailChangeRequest` with a link to block the change for the old one. Both links expire after 60 minutes.

Other profile changes take effect immediately. Only the latest request for that account across all panels remains valid, and changing the address directly cancels it.

Run a queue worker if you use an asynchronous queue. Use `EmailChangeVerificationRoutePrefix()` and `EmailChangeVerificationRouteSlug()` to customize the `email-change-verification/verify` path.

Listen for `filament.EmailChangeVerified[models.User]` after the change commits. Use `event.User` for the updated user and `event.PreviousEmail` for the old address.

### Customizing the profile action

Protected panel pages display the profile link alongside the sign-out action when `Login()` is enabled. Use `ProfileAction()` to customize the link, keeping it a URL action without a modal:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Profile().
	ProfileAction(func(action *filament.Action) {
		action.Label("My account")
	})
```

Use `WithoutProfileAction()` to restore the default link without changing the profile page.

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

Customize the provided `page.Form` to keep the built-in operation.

To replace the form, call `SubmitDirectly(true)` on the new form, give it its own handler and include it in the schema you pass to `page.Content()` or `page.Section.Schema()`. Reassigning `page.Form` alone doesn't change the page's schema.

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

Built-in account forms [submit directly](pages#submitting-a-form-directly). Keep the field names the built-in operation expects, including the [hidden](../forms/hidden) `page.Token` field on the password reset page.

The email verification prompt uses `page.ResendAction` instead of a form. Customize it as an [action](../actions/overview), for example with `page.ResendAction.Label("Send again")`.

Registration and password reset use `rule.Password`, `hash.Password` and `Confirmed()` on the password field. The confirmation field uses `Submitted(false)`, so the handler receives only the password.

If you replace a field, provide its validation rules on the replacement. Leave new passwords unchanged when using the built-in operations. Laravel hashes them before saving.

### Restricting access to an account page

Use [`AuthorizeAccess()`](navigation#authorizing-access-to-a-page) to restrict an account page. Filament checks access on every visit and submission, and hides the profile action when the user can't open the profile.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"

	"app/models"
)

filament.NewPanel("app").
	CanAccessPanel[models.User](true).
	Profile().
	ProfilePage(func(page *filament.ProfilePage) {
		page.AuthorizeAccess(func(ctx *filament.Context) error {
			user := auth.User[models.User](ctx)
			return auth.Allow(user != nil && user.IsAdmin)
		})
	})
```

Use `WithoutAuthorizeAccess()` to remove the restriction without changing the panel's authentication requirements.

<DynamicSetting language="go" methods="AuthorizeAccess()" expressions="none" />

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

Use `SubmitUsing()` on the form to replace the built-in operation. On the registration and profile forms, call `page.Form.WithoutPersistence()` first. Your handler then takes responsibility for saving the user, hashing passwords and handling email changes or sign-in.

Filament limits replacement login handlers to six submissions per minute per email address and IP network, including successful attempts. For password sign-in, use `auth.Validate()` and `auth.LoginWithTwoFactor()` to apply Laravel's password limit as well and challenge enrolled users.

On a profile form, also use `FillUsing()` to load the editable values without the password hash or remember token. Keep the current password check for sensitive changes.

For example, use `RequestPasswordResetPage()` to send reset links through your application's `PasswordRecovery` service:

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

Filament keeps the panel's routes and redirects and skips the built-in success notification. Return a [`*web.InputError`](../forms/overview#returning-validation-errors-from-the-submit-handler) to display errors. Returning a result from `SubmitResultUsing()` doesn't change the redirect.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout by default. A [centered schema](../schemas/layouts#centering-a-schema) limits the card to `filament.WidthMedium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Use `page.Content()` to arrange the [header](../schemas/layouts#adding-a-simple-header), [section](../schemas/sections) and form.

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

To remove the card, place `page.Form` directly in `Center`. The form keeps its schema and original submission route. Messages such as a successful password reset appear as [notifications](../notifications/overview), whatever the layout.

`page.Title()` sets the browser title and default heading. On the login and registration pages, it also sets the default submit label. `page.Header.Heading()` and `page.Form.SubmitActionLabel()` override these defaults in either order.

### Choosing a page to extend

Each callback configures the page when the panel is registered. Customizing a page doesn't enable the feature. For example, enable `PasswordReset()` and use `ResetPasswordPage()` to change only the page that opens from the email.

| Enabled by | Page method | Callback parameter |
| --- | --- | --- |
| `Login[models.User]()` | `LoginPage()` | `*filament.LoginPage` |
| `Registration()` | `RegistrationPage()` | `*filament.RegistrationPage` |
| `PasswordReset()` | `RequestPasswordResetPage()` | `*filament.RequestPasswordResetPage` |
| `PasswordReset()` | `ResetPasswordPage()` | `*filament.ResetPasswordPage` |
| `EmailVerification[models.User]()` | `EmailVerificationPage()` | `*filament.EmailVerificationPage` |
| `Profile()` | `ProfilePage()` | `*filament.ProfilePage` |
