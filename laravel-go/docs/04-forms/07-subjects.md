---
title: Subjects
---

## Introduction

A subject supplies a server-owned type and optional object to a component and its callbacks. It does not fill fields, save records, grant permissions or manage transactions. You can bind a model, DTO, service or another native struct without an ORM adapter or database driver. Forms without a subject continue to work with data and services alone.

For opt-in native root and owned relationship writes, use [persistence](persistence) instead. The manual subject workflow on this page remains available.

## Identifying a type without an object

Use `NewSubject()` to identify a type without constructing an object, such as for a creation form:

```go
import "github.com/filamentphp/filament-laravel-go"

type Post struct {
	ID    int64  `json:"id"`
	Title string `json:"title"`
}

filament.NewForm("post").
	Subject(filament.NewSubject[Post]())
```

In callbacks, `ctx.SubjectType()` returns the native type's `reflect.Type`, and `ctx.Subject[Post]()` returns `(*Post, error)`. A type-only subject returns `nil`, regardless of default primary-key values. Asking for a different subject type is a developer error. Neither the type nor the object is serialized as form state. Treat a bound pointer as read-only; use a copy when preparing an update so a failed handler does not mutate other callbacks' object.

## Resolving and authorizing an existing record

Add `ResolveUsing()` to resolve an existing object. For records, perform a scoped lookup and explicitly authorize the intended action before returning it. For example, using your application's models:

<DynamicSetting language="go" methods="ResolveUsing()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

func editForm(selected int64) *filament.Form {
	return filament.NewForm("post").
		Subject(filament.NewSubject[models.Post]().ResolveUsing(func(ctx *filament.Context) (*models.Post, error) {
			post, err := model.Query[models.Post]().
				Where("user_id", "=", models.CurrentUser(ctx).ID).
				Find(ctx, selected)
			if err != nil {
				return nil, err
			}
			if err := auth.Authorize(ctx, models.UpdatePost(&post)); err != nil {
				return nil, err
			}
			return &post, nil
		}))
}
```

The resolver runs on each request that uses the scope, including render, search, live updates and submission, before dependent schema callbacks, defaults, conversion, validation or handlers. Filament caches a resolved scope only within that request. It may resolve again when the input state, containing state path or parent record changes, so keep resolution read-only. Lookup and authorization errors retain their host status, including an intentional `404` denial; failure never becomes a creation form. Returning `nil` without an error, or a different model type, is a developer error.

> [!WARNING]
> Route parameters, form state, hidden IDs and repeater keys are untrusted selectors, not permission to bind a record. Scope the lookup and check authorization on every request. Successful lookup alone is not authorization. Binding a subject does not authorize your application's writes or related records.

## Mapping attributes to fields

Use the existing `FillUsing()` callback to project only attributes the form needs, renaming or nesting them as necessary:

```go
import "github.com/filamentphp/filament-laravel-go"

type Post struct {
	ID    int64   `json:"id"`
	Title string  `json:"title"`
	Body  *string `json:"body"`
}

filament.NewForm("post").
	Subject(filament.NewSubject[Post]()).
	FillUsing(func(ctx *filament.Context) (any, error) {
		post, err := ctx.Subject[Post]()
		if err != nil || post == nil {
			return nil, err
		}
		return map[string]any{"headline": post.Title, "body": post.Body}, nil
	}).
	Schema([]filament.Component{
		filament.NewTextInput("headline").Required(true),
		filament.NewTextInput("body"),
	})
```

With a type-only subject this fill returns `nil`, leaving fields to their defaults. With an existing-record resolver it projects the bound record. Missing keys use field defaults; explicit `null` replaces them. Field conversion, hidden/disabled protection and submission settings are unchanged. Submission still receives separate input for your application to map explicitly to model writes or services. There is no automatic mass assignment or persistence.

## Inheriting and overriding context

Ordinary containers and repeater items inherit their nearest subject. A state path only nests values; it never selects a related record. The same `Subject()` setting is available on layout components, custom components and fields.

An explicit child subject replaces both type and object. `NewSubject[Post]()` clears the inherited object even when the type matches; `Subject(nil)` clears both. A child resolver receives the parent's context for scoped lookup and authorization, while the child's callbacks and descendants receive its resolved context. `ctx.ParentSubject[Post]()` reads the immediate parent's object. Siblings remain independent, and every `Form` starts a fresh subject boundary.

Give dynamic scopes distinct component keys when they represent distinct records or roles, including when a selector changes the logical parent. Filament does not infer record identity from ORM keys. Repeater keys address items, never authorize records.

You can use `Relationship[Parent, Related]("Details")` under an application-resolved passive `Subject()` to scope descendant callbacks through the owner's native relationship lookup. Native relationship type, cardinality, connection and owner-scoped selector checks still apply. This does not fill fields, write records or automatically authorize access. Your subject resolver must authorize root access, and your manual fill and submit handlers remain responsible for projecting data, authorizing writes and managing transactions. An optional child `ModelPersistence.AuthorizeUsing()` adds related read checks but does not replace those responsibilities. Only forms opting into [persistence](persistence#saving-owned-relationships) receive automatic root read and write authorization coverage of their declared owned tree.

Reuse a subject configuration when rebuilding the same existing-record scope inside `Schema()`. Replacing its resolver configuration resolves a new record; reusing a `*Subject` keeps its configuration and any request-local replacement.

## Replacing the subject after an application write

After your submit handler or a writing component method explicitly creates or updates an object, call `ctx.ReplaceSubject(post)` with a pointer to that object and handle its error. The replacement must match the subject type. During the handler, `Subject()` sees the staged replacement. Filament publishes it only when the handler succeeds, invalidates derived fills and schemas, and refreshes child resolvers whose parent changed. A type-only child override remains independent.

A state-only ancestor refresh preserves a successful child replacement. A different ancestor key or subject configuration, or explicit parent subject replacement, resets dependent existing-record scopes.

Replacing the subject itself does not clear form input. A successful submit still refills normally, now using the replacement. A failed submit handler does not publish its replacement or refill away the user's input. Reading methods and display callbacks cannot replace records. Application writes, error handling and rollback remain your responsibilities; returning an error does not undo a database write.

The replacement lasts only for this request. Your next request must resolve and authorize the record again using an edit route or a server-owned continuation, not a browser-editable bound ID. The authenticated Post editor in `filament/app/posts.go` uses a server-session continuation keyed by user; `tests/feature/posts_test.go` exercises creation, editing, forged IDs and revoked ownership. Its Settings form remains a data-only example.
