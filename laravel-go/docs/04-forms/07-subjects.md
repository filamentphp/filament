---
title: Subjects
---

## Introduction

A subject gives a schema, a component and their callbacks a map, a struct or a type, such as the record a form edits. It doesn't fill fields, save anything or authorize access. To load and save a Laravel Go model, use [persistence](persistence) instead.

## Identifying a type without an object

You may pass `filament.NewSubject()` to `Subject()` to name the type a form works with before a record exists, such as in a creation form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewForm("post").
	Subject(filament.NewSubject[models.Post]())
```

Callbacks read the type with `ctx.SubjectType()` and the object, or `nil`, with `ctx.Subject[models.Post]()`. Read a map subject with `ctx.Subject[map[string]any]()`.

## Resolving and authorizing an existing record

You may pass a callback to the subject's `ResolveUsing()` method that looks up and authorizes the record on each request:

<DynamicSetting language="go" methods="ResolveUsing()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

forms.NewForm("post").
	Subject(filament.NewSubject[models.Post]().
		ResolveUsing(func(ctx *filament.Context) (*models.Post, error) {
			post, err := model.Query[models.Post]().
				Where("user_id", "=", models.CurrentUser(ctx).ID).
				Find(ctx, ctx.Request().URL.Query().Get("post"))
			if err != nil {
				return nil, err
			}

			if err := auth.Authorize(ctx, models.UpdatePost(&post)); err != nil {
				return nil, err
			}

			return &post, nil
		})).
	FillUsing(func(ctx *filament.Context) (any, error) {
		post, err := ctx.Subject[models.Post]()
		if err != nil {
			return nil, err
		}

		return map[string]any{"headline": post.Title}, nil
	}).
	Schema([]filament.Component{
		forms.NewTextInput("headline").
			Required(true),
	})
```

Open this page with a query such as `/admin/posts?post=123`. The query comes from the browser, so scope the lookup to the user's records and authorize it. A failed lookup keeps its status, such as `404`, and never becomes a creation form.

The callback runs once per request, so keep it free of side effects. It must return an object; returning `nil` without an error is a configuration error, so use a separate form with a type-only subject to create a record.

## Mapping attributes to fields

You may load only the attributes the form needs, under any field names, from the form's `FillUsing()` callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewForm("post").
	Subject(filament.NewSubject[models.Post]()).
	FillUsing(func(ctx *filament.Context) (any, error) {
		post, err := ctx.Subject[models.Post]()
		if err != nil || post == nil {
			return nil, err
		}

		return map[string]any{"title": post.Title, "body": post.Body}, nil
	}).
	Schema([]filament.Component{
		forms.NewTextInput("title").
			Required(true),
		forms.NewTextInput("body"),
	})
```

Without a record, the fill returns `nil` and the fields use their defaults. Your submit handler maps the submitted values back to the record.

## Binding service-backed objects

A subject may be any type, such as a data object your application loads and saves through a service:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Contact struct {
	Name string `json:"name"`
}

func LoadContact(ctx context.Context) (*Contact, error) {
	// Load the contact from your service...
	return &Contact{}, nil
}

func SaveContact(ctx context.Context, contact Contact) error {
	// Save the contact through your service...
	return nil
}

forms.NewForm("contact").
	Subject(filament.NewSubject[Contact]().
		ResolveUsing(func(ctx *filament.Context) (*Contact, error) {
			return LoadContact(ctx)
		})).
	FillUsing(func(ctx *filament.Context) (any, error) {
		return ctx.Subject[Contact]()
	}).
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
	}).
	SubmitUsing(func(ctx *filament.Context, submitted Contact) error {
		return SaveContact(ctx, submitted)
	})
```

## Inheriting and overriding context

Components inherit the nearest subject around them, and each form starts with its own. Calling `Subject()` on a component replaces the inherited subject for it and the components inside it, and `WithoutSubject()` clears it. Callbacks may read the subject around that one with `ctx.ParentSubject[T]()`.

A section's `StatePath()` nests its fields' state without changing their subject.

## Replacing the subject after an application write

After your submit handler or a component method saves a record, you may replace the subject with the saved record using `ctx.ReplaceSubject()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewForm("post").
	SubmitUsing(func(ctx *filament.Context, data map[string]any) error {
		post, err := ctx.Subject[models.Post]()
		if err != nil {
			return err
		}

		updated := *post
		updated.Title, _ = data["headline"].(string)
		if err := model.Save(ctx, &updated); err != nil {
			return err
		}

		return ctx.ReplaceSubject(&updated)
	})
```

The replacement must be a pointer of the subject's type, or a pointer to a map for a map subject. After a successful submission, the form fills from it. It lasts for the current request only, so the next request looks up the record again.
