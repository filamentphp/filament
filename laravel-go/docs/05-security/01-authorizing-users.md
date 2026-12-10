---
title: Authorizing users
---

## Introduction

A panel's [middleware](../panels/overview#protecting-a-panel) decides who may open the panel, and every request its components make. It doesn't decide what each user may see or change inside it. Your callbacks do that, from the request.

Filament validates each field's value against its own settings, such as a required field or a select's options, and the [rules](../forms/overview#adding-validation-rules) you add. Beyond that, everything the browser sends is unvalidated input:

- The form's state, which every callback reads, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's old value, `ctx.Old`.

A user can send any values, call any method of a component on the page, and make any branch of a [`Schema()`](../schemas/overview#working-out-components-from-the-forms-state) callback appear.

## Reading the user from the request

Read the logged-in user through `ctx`, as you would with a request, to authorize or scope what a callback returns, such as the records a select may search. Never decide what a user may see or change from the form's state alone.

## Protecting values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. The form's state comes from the browser, so an expression, or a callback that reads the form's state, can be turned off by the user.
- Never put secrets, or values only some users may see, in an expression, since every value written into one reaches the browser.

## Checking the submission

The submit handler receives values the user chose. Check that the user may change each record and value before you save it, as you would in any controller. Return a `*web.InputError` for values the user may not choose, so their messages show under the fields.

## Validating with the database

Database rules such as `rule.Unique()` and `rule.Exists()` check a table, not whether the user may read or change its records. Scope them to the records the user may access with `.Where()`, and take the IDs they ignore from the server, such as the [bound record](../forms/model-binding), never from the form's state, which the user can change:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type Post struct {
	ID     int64  `json:"id"`
	TeamID int64  `json:"team_id"`
	Slug   string `json:"slug"`
}

filamentlaravel.NewTextInput("slug").
	Rules(func(ctx *filamentlaravel.Context) ([]validation.Rule, error) {
		post, err := ctx.Record[Post]()
		if err != nil {
			return nil, err
		}

		return []validation.Rule{
			rule.Unique("posts", "slug").Where("team_id", post.TeamID).Ignore(post.ID),
		}, nil
	})
```

The rules run against the request's database connection. Two requests can pass a uniqueness check at once, so back the column with a unique index too.

## Checking methods

A method's arguments and the form's state come from the browser. Authorize the user from the request before you query with them, in [custom components' methods](../schemas/custom-components#adding-methods), in a select's [search](../forms/select#searching-the-server), and in its option labels, which validate the chosen values.
