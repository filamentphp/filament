---
title: Authorizing users
---

## Introduction

A panel's [access decision](../panels/authentication) or [middleware](../panels/overview#protecting-a-panel) decides who may open the panel and send its requests. It doesn't decide what each user may see or change inside it. Your callbacks decide that, from the request.

## Treating browser input as untrusted

Validation checks values against your fields' settings and [rules](../forms/validation), not the user's permissions. A user can send any values, call any method of a visible component, and make any branch of a [`Schema()` callback](../schemas/overview#working-out-components-from-the-forms-state) appear. Treat these as untrusted:

- The form's state, which every callback reads, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's `ctx.Old` value.

## Reading the user from the request

Use Laravel Go's `auth` package to check the signed-in user's permissions. Both panel login and your application's middleware use the [authentication guard](../panels/overview#protecting-a-panel) on the request:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

func AccessAdmin(ctx context.Context, user *models.User) error {
	return auth.Allow(user.IsAdmin)
}

schemas.NewSection("Administration").
	Visible(func(ctx *filament.Context) (bool, error) {
		return auth.Can(ctx, AccessAdmin)
	})
```

If you're editing another user, use `auth.User[models.User](ctx)` for the signed-in user and `ctx.Subject[models.User]()` for the [record being edited](../forms/subjects). The user lookup returns `nil` for guests and panics if the request has no guard for `models.User`.

Root model persistence requires [`AuthorizeUsing()`](../forms/persistence#resolving-and-authorizing-records). Actions run without a permission check unless you [authorize them separately](../actions/overview#authorizing-and-controlling-execution).

Never decide what a user may see or change from the form's state alone.

## Hiding and disabling values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. An expression, or a callback that reads the form's state, follows values the user controls.
- Never put secrets, or values only some users may see, in an expression. Every value in one reaches the browser.

## Checking the submission

Your submit handler receives validated values, not permission to save them. Check that the user may change each record and value before saving. Return a `*web.InputError` to show a message under a field, or use Laravel Go's authorization, such as `auth.Authorize()`, to deny the operation.

## Validating with the database

Database rules such as `Unique()` and `Exists()` check a table, not whether the user may read its records. Scope them to the user's records with `UniqueModifyRuleUsing()` and `ExistsModifyRuleUsing()`. `Unique()` ignores the form's [subject](../forms/subjects); take any other record it ignores from the server, never from the form's state:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewTextInput("slug").
	Unique[models.Post]().
	UniqueModifyRuleUsing(func(ctx *filament.Context, rule model.UniqueRule[models.Post]) (model.UniqueRule[models.Post], error) {
		return rule.Where("user_id", models.CurrentUser(ctx).ID), nil
	})
```

Two requests can pass a uniqueness check at the same time, so back the column with a unique index too.

## Checking methods

Authorize the user before querying with a method's arguments or the form's state, in [custom component methods](../schemas/custom-components) and a select's [search results and option labels](../forms/select#returning-custom-search-results). `GetOptionLabelsUsing()` must apply the same scope as the search, since it validates the options the user chose.
