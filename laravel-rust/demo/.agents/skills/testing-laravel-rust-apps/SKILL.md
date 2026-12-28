---
name: testing-laravel-rust-apps
description: Writes straightforward, high-signal tests for Laravel for Rust applications using HTTP feature tests, subsystem fakes, and direct tests for jobs, listeners, and scheduled logic. Use when adding or updating tests under tests/.
---

# Testing Laravel for Rust Applications

Consult `<docs>/testing.md` (found via `node .agents/skills/writing-laravel-rust-apps/scripts/docs-path.mjs`) and the `# Testing` section of any subsystem guide (`queues.md`, `mail.md`, `events.md`, `notifications.md`, `http-client.md`, `filesystem.md`, `ai.md`) for exact assertion methods.

## Core Testing Philosophy

- Test your application, never the framework. Assume routing, built-in validation rules, middleware plumbing, queue workers, and `schedule:run` work—do not write tests that manually invoke `schedule:run` or verify framework internals.
- Lead with straightforward HTTP feature tests. Send real requests through `app.get`, `app.post`, `app.put`, `app.patch`, and `app.delete`, fake side-effect subsystems, and assert the response, database state, and dispatched work.
- Test jobs, listeners, and scheduled logic directly in their own test files. Organize scheduled tasks so the underlying job or function can be called directly in a dedicated test file rather than through the scheduler.
- Test observable behavior with the real test database (never mock the query builder) and framework fakes. Create test records inline with named factory states (e.g., `User::factory().unverified().create()`), and prefer real tests over throwaway verification scripts.

### Endpoint Coverage Checklist

For each endpoint you add or change, cover the applicable boundaries:

- Unauthenticated request (redirects to login for web routes; `401` for API routes).
- Unauthorized or cross-tenant request (`403`, or `404` when another tenant must not learn a record exists).
- Invalid input (assert the validation error on the expected field).
- Valid happy path (assert both the response/redirect and persisted DB state / dispatched side effects).

## 1. Feature Tests (HTTP)

Put feature tests in `tests/` organized by resource (e.g., `tests/posts.rs`, `tests/published_posts.rs`). Use `laravel::testing::prelude::*` and `#[laravel::test]`.

Each test gets an isolated `Application` and (with `refresh_database()` in `src/testing.rs`) an isolated database that rolls back automatically.

```rust
use app::http::handlers::posts;
use app::jobs::ProcessPost;
use app::mail::PostPublished;
use app::models::{Post, User};
use laravel::{mail, queue};
use laravel::testing::prelude::*;

#[laravel::test]
async fn users_can_create_a_post(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let queue = queue::fake();
    let mail = mail::fake();

    let response = app.post("/posts")
        .acting_as(&user)
        .form([
            ("title", "Hello World"),
            ("body", "First post body."),
        ])
        .await;

    let post = Post::query()
        .filter(Post::title.eq("Hello World"))
        .first_or_fail()
        .await?;

    assert_eq!(post.user_id, user.id);
    response.assert_redirect_to_route(posts::show, &post);

    queue.assert_pushed_where::<ProcessPost>(|job| job.post.id == post.id);
    mail.assert_queued_to::<PostPublished>(&user.email);

    Ok(())
}
```

### Request Helpers

- Route URLs: `route!(posts::show, &post)?` builds a URL. Use `.assert_redirect_to_route(posts::show, &post)` to check a redirect.
- Web / Inertia forms: `.form([("key", "value")])` (validation failures redirect back with session errors).
- JSON APIs: `.json(json!({ ... }))` (sets `Accept: application/json`).
- Auth: `.acting_as(&user)` for session auth (chain `.with_scopes([...])` for token scopes or `.password_confirmed()` for `RequirePassword` routes); `.token("...")` for real bearer tokens; `.two_factor_code()` on the response that started 2FA setup, or `TwoFactorCredentials::generate()` with `credentials.current_code()` for 2FA login tests.
- Inertia assertions: `.assert_inertia().component("Posts/Index").has("posts")` (see `<docs>/inertia.md#testing-pages`).
- Database assertions: `app.assert_database_has`, `assert_database_missing`, `assert_database_count`, `assert_model_exists`, `assert_model_missing`, or query the model directly and use `assert_eq!`.

## 2. Database, Factories & Seeders

- Always keep `refresh_database()` enabled in `src/testing.rs`. Every test runs in a rolled-back transaction on an isolated database copy, so never write manual table-cleanup code or create tables inside tests (define schema changes in migrations).
- Never hardcode auto-increment IDs like `1` in assertions—transaction rollbacks do not reset database sequences, so always reference the created model's actual `id`.
- Create per-test records inline using model factories and named states (e.g., `User::factory().unverified().create().await?`, `Post::factory().for_(Post::user, &user).count(3).create().await?`) so each test clearly shows the data it depends on. Keep each model's factory in the same file as the model.
- Use `app.seed(seeders::posts).await` only when a test needs a larger fixture graph, and use `seed_once(crate::seeders::roles)` in `src/testing.rs` when almost every test needs shared baseline reference data.

## 3. Faking Subsystems

Always bind the fake handle to a named variable—never `let _ = mail::fake();`, which drops the guard immediately and disables the fake.

| Subsystem | Fake |
| --- | --- |
| Queues | `let queue = queue::fake();` |
| Mail | `let mail = mail::fake();` |
| Notifications | `let notifications = notification::fake();` |
| Events | `let events = event::fake();` |
| HTTP client | `let http = client::fake();` |
| File storage | `let disk = storage::fake("public")?;` |
| Broadcasting | `let broadcast = broadcast::fake();` |
| Feature flags | `feature::fake(features::new_api, true);` (pins the flag, no handle) |
| Processes | `let process = process::fake();` |
| AI SDK (`ai` feature) | `let fake = MyAgent::fake();` (or `ai::fake()`, `ai::fake_images()`, `ai::fake_audio()`, `ai::fake_transcriptions()`, `ai::fake_embeddings()`, `ai::fake_classification()`) |

Prefer faking notifications as a whole (`notification::fake()`) rather than faking individual delivery channels like SMS or Slack separately. For custom application services bound in the container, use `app.swap(MyService::fake())` or `app.swap_as(...)` before sending requests.

## 4. Testing Jobs, Listeners, and Scheduled Code Directly

Keep job, listener, and scheduled-task tests in focused files directly under `tests/`, such as `tests/process_post_job.rs`.

If you group tests in a subdirectory, declare each file as a module in the group's `main.rs`. For example, to include `tests/jobs/process_post.rs` and `tests/jobs/send_email.rs`, add the following to `tests/jobs/main.rs`:

```rust
mod process_post;
mod send_email;
```

Cargo discovers `tests/jobs/main.rs` as the `jobs` test target without any changes to `Cargo.toml`. Run `cargo test --test jobs` to run the group or `cargo test --test jobs process_post::` to run just the `process_post` module.

### Jobs

Invoke a single job attempt directly with `app.job(...)` and assert its outcome and side effects:

```rust
use app::jobs::ProcessPost;
use app::models::Post;
use laravel::mail;
use laravel::testing::prelude::*;

#[laravel::test]
async fn processing_a_post_publishes_it(app: Application) -> laravel::Result<()> {
    let post = Post::factory().create().await?;
    let mail = mail::fake();

    app.job(ProcessPost { post: post.clone() })
        .await
        .assert_succeeded();

    let post = Post::find_or_fail(post.id).await?;
    assert!(post.published_at.is_some());
    mail.assert_nothing_sent();

    Ok(())
}
```

Available job outcome assertions: `assert_succeeded`, `assert_released`, `assert_released_after`, `assert_deleted`, `assert_failed`, `assert_failed_with::<E>()`. Use `.attempt(n)` when testing retry-dependent behavior.

### Scheduled Tasks & Domain Actions

Never invoke `schedule:run` in tests. Instead, have your schedule dispatch a job or call a plain async function/service, and invoke that job (`app.job(...)`) or function directly inside a `#[laravel::test]` with `_app: Application` (or `app: Application` if you call `app.job(...)`, `app.travel(...)`, or `app.resolve::<T>()`).

### Time-Dependent Behavior

Use `app.travel(25.hours())`, `app.travel_to(...)`, `app.freeze_time()`, or `app.freeze_second()` instead of sleeping.

## Running Tests

```sh
cargo test
cargo test users_can_create_a_post
```
