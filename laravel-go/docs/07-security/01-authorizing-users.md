---
title: Authorizing users
---

## Introduction

A panel's [middleware](../panels/overview#protecting-a-panel) decides who may open the panel and send its requests. It doesn't decide what each user may see or change inside it. Your callbacks decide that, from the request.

## Treating browser input as untrusted

Validation checks values against your fields' settings and [rules](../forms/validation), not the user's permissions. A user can send any values, call any method of a visible component, and make any branch of a [`Schema()` callback](../schemas/overview#working-out-components-from-the-forms-state) appear. Treat these as untrusted:

- The form's state, which every callback reads, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's `ctx.Old` value.

## Reading the user from the request

Read the signed-in user from `ctx`, which carries the request, with Laravel Go's `auth` package, and use it to authorize or scope what a callback returns, such as the records a select may search:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
)

type User struct {
	ID      int64
	IsAdmin bool
}

func AccessAdmin(ctx context.Context, user *User) error {
	return auth.Allow(user.IsAdmin)
}

schemas.NewSection("Administration").
	Visible(func(ctx *filament.Context) (bool, error) {
		return auth.Can(ctx, AccessAdmin)
	})
```

Never decide what a user may see or change from the form's state alone.

## Hiding and disabling values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. An expression, or a callback that reads the form's state, follows values the user controls.
- Never put secrets, or values only some users may see, in an expression. Every value in one reaches the browser.

## Checking the submission

Your submit handler receives validated values, not permission to save them. Check that the user may change each record and value before saving. Return a `*web.InputError` to show a message under a field, or use Laravel Go's authorization, such as `auth.Authorize()`, to deny the operation.

## Validating with the database

Database rules such as `rule.Unique()` and `rule.Exists()` check a table, not whether the user may read its records. Scope them to the user's records, and take any ID they ignore from the server, such as the [bound record](../forms/subjects), never from the form's state:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"app/models"
)

forms.NewTextInput("slug").
	Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
		post, err := ctx.Subject[models.Post]()
		if err != nil {
			return nil, err
		}

		unique := rule.Unique("posts", "slug").
			Where("user_id", models.CurrentUser(ctx).ID)
		if post != nil {
			unique = unique.Ignore(post.ID)
		}

		return []validation.Rule{unique}, nil
	})
```

Two requests can pass a uniqueness check at the same time, so back the column with a unique index too.

## Checking methods

Authorize the user before querying with a method's arguments or the form's state, in [custom component methods](../schemas/custom-components) and a select's [search results and option labels](../forms/select#returning-custom-search-results). `GetOptionLabelsUsing()` must apply the same scope as the search, since it validates the options the user chose.
