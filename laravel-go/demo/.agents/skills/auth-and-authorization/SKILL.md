---
name: auth-and-authorization
description: Implements authentication, login flows, two-factor authentication, personal access tokens, password confirmation, session/request guards, policies, and permission checks in Laravel for Go. Use when working on login, registration, logout, 2FA, API tokens or scopes, password confirmation, protected routes, policies, email verification, password resets, or social login.
---

# Authentication & Authorization

Consult the installed framework docs (locate via `.agents/skills/writing-laravel-go-apps/scripts/docs-path.sh`) for complete details: `authentication.md`, `two-factor-authentication.md`, `api-authentication.md`, `authorization.md`, `passwords.md`, `verification.md`, and `social-login.md`.

## Authentication

- Your user model in `models/user.go` implements `auth.Authenticatable` with value-receiver methods over its `ID`, `Password`, and `RememberToken` fields (add `auth.MustVerifyEmail` methods when enabling email verification). Always keep `json:"-"` on `Password`, `RememberToken`, `TwoFactor`, and any other secret fields so they never leak into Inertia props or JSON responses.
- `auth.Session[models.User]{}` is appended to `m.Web` in `bootstrap/app.go`. Register one session middleware for one `User` type, and represent roles (like admin) on `User` and check them in policies rather than adding extra guards.
- Retrieve the signed-in user with `models.CurrentUser(r)` (which returns `nil` for guests). Protect route groups with auth middleware instead of hand-rolling session checks inside handlers.
- Name core auth routes (such as `login`, `password.confirm`, `two-factor.challenge`, `password.reset`, `verification.notice`, and `verification.verify`) so redirects and signed links resolve to the right URLs.
- `auth.Attempt` and `auth.Validate` throttle to five attempts per minute per login and client network by default, clearing the count on success. Use `auth.AttemptThrottled(r, form.Email, form.Password, form.Remember, rate.PerMinute(...))` only to change that limit, return `web.Fail(err)` on failure, and throttle password reset and verification routes separately.

## Password Confirmation

- Protect sensitive routes (such as security settings or billing changes) with `auth.RequirePassword{}` (three-hour window) or `auth.RequirePassword{Within: ...}`, keeping the confirmation form routes outside that group.
- Name the confirmation GET route `password.confirm`, validate the submitted password, call `auth.ConfirmPassword(r, form.Password)`, and return `auth.RedirectIntendedRoute(...)`.

## Two-Factor Authentication

- Add a nullable `two_factor` text column to `users`, add `TwoFactor *crypt.Encrypted[auth.TwoFactorCredentials]` with `json:"-"` on `models.User`, and implement `auth.TwoFactorAuthenticatable` (`TwoFactorAccount`, `TwoFactorCredentials`) with value receivers (check enrollment with `auth.HasTwoFactor(user)`).
- Name the challenge GET route `two-factor.challenge` and use `auth.ChallengedUser[models.User](r)`, `auth.CompleteTwoFactorChallenge(r, form.Code)`, `auth.EnableTwoFactor(r)`, `auth.PendingTwoFactorSetup(r)`, `auth.ConfirmTwoFactor(r, form.Code)`, `auth.RegenerateRecoveryCodes(r)`, and `auth.DisableTwoFactor(r)`.
- `auth.Attempt` starts a pending challenge and returns `auth.ErrTwoFactorRequired` when 2FA is enabled; returning `web.Fail(err)` redirects browsers or returns `{"two_factor": true}` for JSON, so check `errors.Is(err, auth.ErrTwoFactorRequired)` before logging or counting a failed login. `auth.Login` signs in immediately unless you call `auth.LoginWithTwoFactor`. Protect 2FA management routes with `auth.RequirePassword{}` and enable Inertia history encryption when displaying QR codes or recovery codes.

## Personal Access Tokens & API Authentication

- Enable personal access tokens by setting `m.Tokens = true` in `bootstrap/app.go`, create the table via `auth.CreateTokensTable(ctx)`, and protect API routes with `auth.Authenticate{}`. For first-party SPAs, set `m.StatefulAPI = true` instead of enabling tokens.
- Issue tokens with `auth.CreateToken(r, user, name, auth.WithScopes(...), auth.ExpiresIn(...))` and flash `token.PlainText()` once with `inertia.Flash`, since Laravel stores only a hash.
- Enforce scopes on routes with `auth.RequireScopes(...)` or `auth.RequireAnyScope(...)`, and check scopes in handlers or policies with `auth.TokenCan(r, ...)` or `auth.TokenCanFor(ctx, user, ...)` (`TokenCanFor` returns `true` for session requests so one policy protects both web and API routes).
- For mobile login routes that issue tokens, `auth.Validate` only checks email and password; when `auth.HasTwoFactor(user)` is true, verify the submitted code with `auth.VerifyTwoFactor(r, user, form.Code)` before creating the token.

## Authorization & Policies

- Authentication is not authorization, and validation is not authorization—always check permissions explicitly on protected actions. Prefer `404` over `403` when cross-tenant isolation should not reveal whether a record exists.
- Define policies as functions returning `auth.Ability[models.User]` right below the model in `models/<model>.go` (or in `policies/<model>.go` if the project already uses a `policies/` package).
- Return `auth.Allow(condition)` for boolean checks or `auth.Deny("...")` when you need a custom denial message.
- Check abilities in handlers with `if err := auth.Authorize(r, ...); err != nil { return web.Fail(err) }`, or authorize directly on a form struct via its `Authorize` method.

```go
// models/post.go (below the Post struct)
func UpdatePost(post *Post) auth.Ability[User] {
	return func(_ context.Context, user *User) error {
		return auth.Allow(user.ID == post.UserID)
	}
}

func DeletePost(post *Post) auth.Ability[User] {
	return func(_ context.Context, user *User) error {
		return auth.Allow(user.ID == post.UserID)
	}
}
```
