---
name: validation-and-input
description: Validates request bodies, query strings, forms, uploads, and custom rules in Laravel for Go. Use when defining input or query structs, validating requests, handling PATCH updates, or writing custom validation rules.
---

# Validation & Typed Request Input

Consult `<docs>/validation.md` and `<docs>/requests.md` (locate via `.agents/skills/writing-laravel-go-apps/scripts/docs-path.sh`) for the full rule catalog, nested/list validation, custom messages, and custom rule APIs.

## Core Rules & Footguns

- Always read request input through typed structs with `json` tags—there are no untyped `r.Input`, `r.String`, or `r.File` helpers.
- Body input and query strings are strictly separated. `r.Validate[T]()` and `r.Bind[T]()` read only the request body; `r.Query[T]()` and `r.QueryInto(&filters)` read only the query string.
- Define rules on a pointer receiver `func (f *StorePost) Rules() validation.Rules` using `validation.For(f, rule.Field(&f.Title, ...), ...)` so misspelled field names fail to compile. Use `model.Unique[models.Post]()` and `model.Exists[models.Post]()` for database checks.
- You do not need type rules like `string` or `integer` because the Go field types enforce them automatically.
- Pass the error returned by `r.Validate[T]()` directly to `web.Fail(err)`—Laravel redirects web and Inertia forms back with errors and returns a `422` JSON response to API clients.
- Never validate directly into a model struct (`r.Validate[models.Post]()`); always validate into a dedicated input struct and copy the allowed fields into the model to prevent mass assignment.
- Use pointer fields (`*string`) for nullable fields (empty text inputs are trimmed and converted to `null` by default middleware). Use `validation.Sometimes[T]` for `PATCH` or partial-update forms where a missing field means "keep current value". When `null` should clear the field, declare it as a pointer (`validation.Sometimes[*string]`), because `null` sent for a value type such as `Sometimes[int]` fails as required.
- Use `numeric.Decimal` (never `float64`) for money and exact decimal values.
- Use `failed, err := validation.Validate(ctx, &input)` when validating a struct outside an HTTP request (such as in an action, job, or command). Validation failures come back in `failed` (`validation.Errors`); `err` only reports a rule that could not run.
- Write custom messages, labels, and `field.Fail(...)` text in plain English, without `lang.Get`. Laravel translates them by their English text, so add that text to the application's `lang/*.json` files if it has any.
- Keep one-off custom rules inline with `rule.Func(...)` or in the handler package; place reusable rules in `rules/`.

Protect this route with authentication middleware before reading `models.CurrentUser(r).ID`.

```go
package posts

import (
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/models"
)

type StorePost struct {
	Title string `json:"title"`
	Body  string `json:"body"`
}

func (f *StorePost) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Title, rule.Required, rule.Max(255), model.Unique[models.Post]()),
		rule.Field(&f.Body, rule.Required),
	)
}

func Store(r *web.Request) *web.Response {
	form, err := r.Validate[StorePost]()
	if err != nil {
		return web.Fail(err)
	}

	post := models.Post{UserID: models.CurrentUser(r).ID, Title: form.Title, Body: &form.Body}
	if err := model.Create(r, &post); err != nil {
		return web.Fail(err)
	}

	return web.RedirectRoute("posts.show", &post)
}
```
