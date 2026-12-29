---
name: writing-laravel-rust-apps
description: Builds and refactors Laravel for Rust application code using the installed framework's Markdown documentation, resource-oriented handlers, and idiomatic Laravel for Rust patterns. Use when adding features, routes, handlers, models, migrations, validation, jobs, mail, events, scheduling, or any backend application code.
---

# Writing Laravel for Rust Applications

## 1. Consult the Installed Framework Docs

The `laravel-rust` crate bundles the complete Markdown documentation for the exact version this application depends on. Always check the relevant guide before using or changing a framework API—never guess from Laravel PHP or other Rust frameworks.

Locate the docs directory for this project:

```sh
node .agents/skills/writing-laravel-rust-apps/scripts/docs-path.mjs
```

Start with `<docs>/documentation.md` for the full table of contents, or open the guide you need directly:

| Topic | Guide |
| --- | --- |
| App layout, config, prelude | `structure.md`, `configuration.md`, `prelude.md` |
| Routing, handlers, middleware, requests, responses | `routing.md`, `handlers.md`, `middleware.md`, `requests.md`, `responses.md`, `urls.md` |
| Validation & errors | `validation.md`, `errors.md` |
| Models, relationships, factories, queries, migrations | `models.md`, `model-relationships.md`, `factories.md`, `queries.md`, `migrations.md`, `pagination.md` |
| Auth, 2FA, API tokens, authorization, verification, passwords, social login | `authentication.md`, `two-factor-authentication.md`, `api-authentication.md`, `authorization.md`, `verification.md`, `passwords.md`, `social-login.md` |
| Queues, events, mail, notifications, scheduling, workflows | `queues.md`, `events.md`, `mail.md`, `notifications.md`, `scheduling.md`, `workflows.md` |
| AI agents, tools, streaming, media, embeddings, classification | `ai.md` |
| Cache, session, storage, HTTP client, rate limiting | `cache.md`, `session.md`, `filesystem.md`, `http-client.md`, `rate-limiting.md` |
| Inertia, views, head metadata | `inertia.md`, `views.md`, `head.md` |
| Localization: translations, plurals, request and recipient languages | `localization.md` |
| Time, strings, console commands | `time.md`, `strings.md`, `console.md` |
| Testing | `testing.md` |

## 2. Code Philosophy & File Organization

Write idiomatic Rust guided by Laravel's emphasis on clarity and developer ergonomics:

- Before writing code, check sibling files (nearby handlers, models, tests) and follow the application's established patterns rather than introducing a second way to do the same job.
- Name types with domain nouns, operations with verbs, and predicates with `is_`, `has_`, `can_`, or `should_` (`Post::published()`, `send_welcome_email`, `is_expired`) rather than generic or abbreviated names (`process`, `handle_data`, `mgr`). Keep function names short when the module or receiver already supplies the context.
- Put high-level operations first, followed by the private helpers they call so files read top-down rather than alphabetically. Keep code in its owning domain and avoid catch-all `helpers`, `common`, or `utils` modules.
- Extract a helper function or method when its name clarifies the caller, isolates a meaningful policy or decision, removes real duplication, or marks a distinct boundary. Do not extract mechanically to hit a line limit, and keep ordered steps together when splitting them would hide sequencing or force passing a bundle of intermediate state—ask whether the caller becomes a clearer explanation or merely shorter.
- Prefer direct model queries, concrete types, and visible control flow over speculative abstractions. Use early-return guards and `?` to keep the main path flat, keep explicit `match`/`if` branches when they read clearer than dense expressions, and avoid repository traits or manager wrappers unless there is a real, immediate need.
- Use single blank lines like paragraphs to separate logical phases (setup, guards, main work, final return), keeping tightly related lines together and avoiding blank lines immediately inside blocks.
- Use comments sparingly—almost never. Let clear names and small functions explain the code; never write comments that narrate what a block does. When a rare `//` implementation comment is genuinely warranted for a non-obvious *why* (such as an external API quirk or subtle invariant), prefer a concise single line ending with `...`.
- Be disciplined about creating new folders and files—split a module when it holds distinct responsibilities, not when it crosses a line count, and remember Rust doesn't require one type per file:
  - Keep a model, its model-specific enums, its authorization policy, and its factory together in the same model file (e.g., `src/models/post.rs`), ordered top-down as model, then policy, then factory.
  - Group related events by domain in a single file; if an app only has a handful of events or listeners, keeping them in one `events` or `listeners` file is completely fine. Split into domain files only when a file actually grows large.
  - Stick to the skeleton's directory structure and organize neatly by domain; don't create unsolicited documentation files.

### Where Things Live

| Thing | Location |
| --- | --- |
| Routes & rate limiters | `src/routes/` (`web.rs`, `api.rs`, `channels.rs`), or `src/app.rs` for global rate limiters |
| Resource handlers | `src/http/handlers/` |
| Reusable HTTP middleware | `src/http/middleware/` |
| Custom validation rules | Inline in the handler file if used once; `src/rules.rs` or `src/rules/` if reused |
| Models, factories & policies | `src/models/` (keep each model's factory, enums, and policy in the model's file) |
| Reusable domain actions | `src/actions/` (group by domain as it grows, e.g., `src/actions/billing/`) |
| Queued jobs & job middleware | `src/jobs/` |
| Workflows | `src/workflows/` |
| AI agents & shared tools | `src/ai/agents/` and `src/ai/tools/` (or colocate single-agent tools with the agent) |
| Mailables | `src/mail/` |
| Notifications | `src/notifications.rs` (or `src/notifications/` if many) |
| Events & listeners | `src/events/` and `src/listeners/` |
| Feature flags | `src/features.rs` |
| Console commands & schedule | `src/console/` (`src/console/mod.rs` for the schedule) |
| Translations | `lang/`, one JSON file per language (e.g., `lang/es.json`); `laravel lang:publish es` adds Laravel's own messages |
| Container services & API clients | `src/services/` |
| Shared value objects, enums, custom errors & custom drivers | `src/support/` (organized by domain when needed, e.g., `src/support/billing/`) |

## 3. Resource-Oriented, Lean Handlers

Organize `src/http/handlers/` by resource, keeping each module focused on standard CRUD actions (whether routes are registered individually or in groups):

- `index` — list resources
- `create` — show creation form
- `store` — validate and create a resource
- `show` — display a single resource
- `edit` — show edit form
- `update` — validate and update a resource
- `destroy` — delete a resource

### Extract Sub-Resources Instead of Custom Verbs

When an operation doesn't fit those seven actions, introduce a new resource module instead of adding custom verbs like `publish`, `archive`, or `resend` to an existing handler module:

- Publishing a post → `src/http/handlers/published_posts.rs` (`store`, `destroy`)
- Archiving a project → `src/http/handlers/project_archives.rs` (`store`, `destroy`)
- Resending an invitation → `src/http/handlers/invitation_resends.rs` (`store`)
- Exporting an invoice → `src/http/handlers/invoice_exports.rs` (`store`, `show`)

This keeps every handler module small, predictable, and easy to navigate.

### Keep Handlers Thin

A handler should read like a short summary of the HTTP exchange:

1. Receive typed inputs via handler arguments: route model binding (`post: Post`), validated body input (`Valid(input): Valid<NewPost>` with `#[laravel::input]`; body only, or `request.parse()`), query parameters (`Query(filters): Query<PostFilters>` with `#[laravel::query]`; query string only, or `request.query()`), authenticated user (`Authenticated(user): Authenticated<User>`), or container services (`billing: Inject<Billing>`).
2. Authorize via a policy or gate. For a form, `#[validate(authorize(PostPolicy::update, route))]` checks the bound record before validation.
3. Perform the action—a model operation (`create!`, `update!`, `delete`), a focused domain function/service, or dispatching a job/event/mail.
4. Return the response—`inertia::render(...)`, `redirect!(...)`, or JSON.

Push reusable multi-step domain operations into single-purpose actions under `src/actions/` (grouped by domain as needed, e.g., `src/actions/billing/`), and push external API calls or slow side effects into jobs (`src/jobs/`) or services (`src/services/`) rather than growing handler bodies.

```rust
use laravel::inertia::{self, Page, props};
use laravel::model::create;
use laravel::prelude::*;

use crate::models::{Post, User};

#[laravel::input(fills = Post)]
#[validate(authenticated)]
pub struct NewPost {
    #[validate(required, max_length(255))]
    pub title: String,
    #[validate(required)]
    pub body: String,
}

pub async fn index() -> laravel::Result<Page> {
    let posts = Post::query().latest(Post::created_at).get().await?;

    Ok(inertia::render("Posts/Index", props! { posts }))
}

pub async fn show(post: Post) -> Page {
    inertia::render("Posts/Show", props! { post })
}

pub async fn store(
    Authenticated(user): Authenticated<User>,
    Valid(input): Valid<NewPost>,
) -> laravel::Result<Redirect> {
    let post = create!(Post { user: &user, ..input }).await?;

    Ok(redirect!(show, &post))
}
```

### Action Functions

When a multi-step domain operation is reused across handlers, jobs, or commands—or would make a handler noisy—extract a plain async function under `src/actions/` (or a domain submodule like `src/actions/billing/`). Write a direct function rather than wrapping it in an empty struct, and drop the repeated noun when grouping by domain so call sites read cleanly (e.g., `actions::posts::publish(post)` rather than `actions::posts::publish_post(post)`):

```rust
// src/actions/posts.rs
use laravel::model::update;

use crate::events::PostPublished;
use crate::models::Post;

pub async fn publish(mut post: Post) -> laravel::Result<Post> {
    update!(post { published_at: laravel::now() }).await?;

    PostPublished { post_id: post.id }.dispatch().await?;

    Ok(post)
}
```

Then call it cleanly from a handler, job, or command:

```rust
// src/http/handlers/published_posts.rs
use laravel::prelude::*;

use crate::actions;
use crate::http::handlers::posts;
use crate::models::Post;

pub async fn store(post: Post) -> laravel::Result<Redirect> {
    let post = actions::posts::publish(post).await?;

    Ok(redirect!(posts::show, &post))
}
```

## 4. Organizing Scheduled Work & Background Jobs

Keep scheduled task callbacks thin: point the scheduler at a job or a plain async function/service method so the underlying logic can be invoked and tested directly without going through the scheduler.

## 5. Queries, Security & Framework Idioms

- Eager load relationships when displaying lists, use relationship counts (`with_count`) instead of loading full relations just to count them, chunk large datasets, and always pair pagination with a deterministic `ORDER BY` (including a unique tie-breaker like `id` when needed).
- Authentication is not authorization, and validation is not authorization—explicitly authorize protected actions via policies or gates (prefer `404` over `403` when cross-tenant isolation shouldn't reveal whether a record exists). Never interpolate untrusted input into raw SQL (always bind parameters and allow-list user-chosen sort columns), and read environment variables through `src/config/` rather than scattering env reads in handlers.
- Put `Valid<T>` last because it consumes the request body. Use `ValidRequest<T>` when you also need `Request`.
- Outside handler arguments, `let post: Post = request.bound().await?;` reads `{post}`. Name the parameter only when it differs, as in `let post: Post = request.model("other").await?;` for `{other}`.
- Prefer `use laravel::prelude::*;` in handlers and routes; check `<docs>/prelude.md` for what's included.
- Always read the current time via `laravel::now()` (not `SystemTime::now()` or `ZonedDateTime::now()`) so tests can control time with `app.travel(...)`.
- Pass readable duration helpers like `5.minutes()`, `30.seconds()`, `24.hours()`.
- Optional framework capabilities (`database-postgres`, `database-sqlite`, `database-mysql`, `redis`, `sqs`, `s3`, `ses`, `reverb`, `search`, `ai`, `opentelemetry`) are Cargo features on `laravel-rust` in `Cargo.toml`. Check `Cargo.toml` before using an optional driver.
- Keep `[lib] name = "app"` in `Cargo.toml`; tests import application types from `app::*`.
- Register routes, middleware, auth guards, migrations, and providers in `src/app.rs`.
