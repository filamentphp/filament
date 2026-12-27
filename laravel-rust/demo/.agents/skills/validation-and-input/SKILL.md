---
name: validation-and-input
description: Validates request bodies, query strings, forms, uploads, and custom rules in Laravel for Rust. Use when defining input or query structs, validating requests, handling PATCH updates, or writing custom validation rules.
---

# Validation & Typed Request Input

Consult `<docs>/validation.md` and `<docs>/requests.md` (locate via `node .agents/skills/writing-laravel-rust-apps/scripts/docs-path.mjs`) for the full rule catalog, nested/list validation, custom messages, and custom rule APIs.

## Core Rules & Footguns

- Never use Axum's `Form<T>`, `Json<T>`, or `Query<T>` extractors—they skip Laravel's error handling and respond with plain text. Always use Laravel's `Valid<T>` (`#[laravel::input]`) for bodies and `Query<T>` (`#[laravel::query]`) for query strings.
- Body input and query strings are strictly separated. `Valid<T>` and `request.parse()` read only the request body; `Query<T>` and `request.query()` read only the query string.
- `Valid<T>` consumes the request body and must be the handler's last argument. If your handler needs both validated input and `Request`, take `ValidRequest<T>` as the last argument instead of both.
- Declare who may submit each request input. Use `#[validate(anyone)]` for public forms, `#[validate(authenticated)]` for any signed-in user, or `#[validate(authorize(PostPolicy::update, route))]` for a policy. Write `ValidatesRequest::authorize` for custom checks.
- Use parenthesized rule arguments in `#[validate(...)]` (e.g., `max_length(255)`, `min_value(1)`, `unique(Post::title)`, `exists(Post::id)`). You do not need type rules like `string` or `integer` because the Rust field types enforce them.
- Attach `fills = Model` (`#[laravel::input(fills = Post)]`) when the form writes to a model so `create!(Post { ..form })` only fills declared fields and ignores any extra submitted fields.
- Use `Option<T>` for nullable fields (empty text inputs are trimmed and converted to `null` by default middleware). Use `Sometimes<T>` for `PATCH` or partial-update forms where a missing field means "keep current value", and `Sometimes<Option<T>>` when a submitted `null` means "clear it".
- Use `laravel::numeric::Decimal` (never `f64`) for money and exact decimal values.
- Mark filter/search structs with `#[laravel::query]` and extract them with `Query<T>`. Fields with fallbacks (`Option<T>`, `#[default]`, `#[default = value]`) are lenient—bad or blank query parameters fall back cleanly instead of failing the page.
- Write custom messages, `label` values, and `field.reject(...)` text in plain English, without `lang::get!`. Laravel translates them by their English text, so add that text to the application's `lang/*.json` files if it has any.
- Keep one-off custom rules in the handler file that uses them; place reusable `ValidationRule` implementations in `src/rules.rs` or `src/rules/`.

```rust
use laravel::model::create;
use laravel::prelude::*;

use crate::models::{Post, User};

#[laravel::input(fills = Post)]
#[validate(authenticated)]
pub struct StorePost {
    #[validate(required, max_length(255), unique(Post::title))]
    pub title: String,
    #[validate(required)]
    pub body: String,
}

#[laravel::query]
pub struct PostFilters {
    pub search: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    pub page: u32,
}

pub async fn store(
    Authenticated(user): Authenticated<User>,
    Valid(form): Valid<StorePost>,
) -> laravel::Result<Redirect> {
    let post = create!(Post { user: &user, ..form }).await?;

    Ok(redirect!(show, &post))
}
```
