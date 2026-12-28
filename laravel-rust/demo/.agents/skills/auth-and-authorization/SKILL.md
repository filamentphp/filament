---
name: auth-and-authorization
description: Implements authentication, login flows, two-factor authentication, personal access tokens, password confirmation, session/request guards, policies, and permission checks in Laravel for Rust. Use when working on login, registration, logout, 2FA, API tokens or scopes, password confirmation, protected routes, policies, email verification, password resets, or social login.
---

# Authentication & Authorization

Consult the installed framework docs (locate via `node .agents/skills/writing-laravel-rust-apps/scripts/docs-path.mjs`) for complete details: `authentication.md`, `two-factor-authentication.md`, `api-authentication.md`, `authorization.md`, `passwords.md`, `verification.md`, and `social-login.md`.

## Authentication

- Your user model derives `Authenticatable` (wired to the session guard in `src/app.rs` via `auth.session::<model::Users<User>>()`).
- `PasswordHash`, `RememberToken`, and `Encrypted<T>` do not implement `Serialize`, so always annotate `password`, `remember_token`, and `two_factor` with `#[serde(skip)]` on `User` to keep secrets out of Inertia props and JSON responses.
- Mark core auth page handlers with `#[laravel::auth::page(...)]` (e.g., `login`, `confirm_password`, `two_factor_challenge`, `reset_password`, `verification_notice`, `verify_email`) only for the pages your app uses so redirects and signed links resolve to the right routes.
- Extract the signed-in user in handlers with `Authenticated(user): Authenticated<User>` (or `Auth<User>` and `auth.user().await?` when guests are allowed). Protect route groups with auth middleware instead of hand-rolling session checks inside handlers.
- Register one session guard for one `User` type. Represent roles (like admin) on `User` and check them in policies rather than adding extra guards.
- `auth.attempt(&form.email, &form.password)` and `auth.validate(&form.email, &form.password)` throttle to five attempts per minute per login and client network by default, clearing the count on success. Chain `.throttle(Limit::per_minute(...))` with `laravel::rate_limit::Limit` only to change that limit, and throttle password reset and verification routes separately.

## Password Confirmation

- Protect sensitive routes (such as security settings or billing changes) with `RequirePassword::default()` (three-hour window) or `RequirePassword::within(...)`, keeping the confirmation form routes outside that group.
- Mark the confirmation GET handler with `#[laravel::auth::page(confirm_password)]`, validate the submitted `Password`, call `auth.confirm_password(&form.password).await?`, and return `Redirect::intended(...)`.

## Two-Factor Authentication

- Add a nullable `two_factor` text column to `users` and `#[serde(skip)] pub two_factor: Option<Encrypted<TwoFactorCredentials>>` on `User` (`Authenticatable` recognizes `two_factor` by name; check enrollment with `user.has_two_factor()`).
- Mark the challenge GET handler with `#[laravel::auth::page(two_factor_challenge)]` and accept `TwoFactor<User>` in challenge and settings handlers (`enable`, `pending`, `confirm`, `regenerate_recovery_codes`, `disable`, `challenged_user`, `challenge`). Type submitted `code` fields as `Password` so codes stay out of logs and old input.
- `auth.attempt` redirects to the challenge page automatically when 2FA is enabled, whereas `auth.login(&user)` signs in immediately unless you chain `.with_two_factor()`. Protect 2FA management routes with `RequirePassword` and enable Inertia history encryption when displaying QR codes or recovery codes.

## Personal Access Tokens & API Authentication

- Enable personal access tokens with `auth.tokens()` in `with_auth` (`src/app.rs`), create the table via `laravel::auth::tokens_table!()`, and protect API routes with `Authenticate`. For first-party SPAs, use `middleware.stateful_api()` instead of personal access tokens.
- Issue tokens with `PersonalAccessToken::create(&user, &name)` (chaining `.scopes(...)` or `.expires_in(...)`) and flash `token.plain_text()` once with `inertia::flash`, since Laravel stores only a hash.
- Enforce scopes on routes with `RequireScopes::all([...])` or `RequireScopes::any([...])`, and pair `user.token_can(...)` with policies (`token_can` returns `true` for session requests so one policy protects both web and API routes).
- For mobile login routes that issue tokens, `auth.validate` only checks email and password; when `user.has_two_factor()` is true, verify the submitted code with `two_factor.verify(&user, code).await?` before creating the token.

## Authorization & Policies

- Authentication is not authorization, and validation is not authorization—always check permissions explicitly on protected actions. Prefer `404` over `403` when cross-tenant isolation should not reveal whether a record exists.
- Define policies by applying `#[policy]` to an `impl PostPolicy` block on a unit struct, kept right beside the model in `src/models/post.rs` (ordered top-down as model, then policy, then factory, and re-exported from `src/models/mod.rs`).
- Every function inside a `#[policy]` block is treated as an ability—put private helper functions in a separate `impl PostPolicy` block without `#[policy]`.
- Return `bool` for standard checks or `Access` (`Access::allow()` / `Access::deny("...")`) when you need a custom denial message.
- Check abilities with `user.authorize(PostPolicy::update, &post).await?` or put `#[validate(authorize(PostPolicy::update, route))]` on the form to authorize the bound `{post}`.

```rust
// src/models/post.rs (alongside Post and PostFactory)
use laravel::auth::policy;

pub struct PostPolicy;

#[policy]
impl PostPolicy {
    pub fn update(user: &User, post: &Post) -> bool {
        user.id == post.user_id
    }

    pub fn delete(user: &User, post: &Post) -> bool {
        user.id == post.user_id
    }
}
```
