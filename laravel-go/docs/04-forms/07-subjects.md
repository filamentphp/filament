---
title: Subjects
---

## Introduction

A subject makes a server-owned type and optional object available to a component's callbacks. It does not fill fields, save records, authorize access or manage transactions. You may bind a model, data transfer object or service without a database.

For opt-in native root and owned relationship writes, use [persistence](persistence) instead. The manual subject workflow on this page remains available.

## Identifying a type without an object

Use `NewSubject()` to identify a type without constructing an object, such as for a creation form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Post struct {
	ID    int64  `json:"id"`
	Title string `json:"title"`
}

forms.NewForm("post").
	Subject(filament.NewSubject[Post]())
```

In callbacks, `ctx.SubjectType()` returns the native type's `reflect.Type`, and `ctx.Subject[Post]()` returns `(*Post, error)`. A type-only subject returns `nil`, regardless of default primary-key values. Asking for a different subject type is a developer error. Neither the type nor the object is serialized as form state. Treat a bound pointer as read-only; use a copy when preparing an update so a failed handler does not mutate other callbacks' object.

## Resolving and authorizing an existing record

Add `ResolveUsing()` to resolve an existing object. For records, perform a scoped lookup and explicitly authorize the intended action before returning it. For example, using your application's models:

<DynamicSetting language="go" methods="ResolveUsing()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

func editForm(selected int64) *forms.Form {
	return forms.NewForm("post").
		Subject(filament.NewSubject[models.Post]().
			ResolveUsing(func(ctx *filament.Context) (*models.Post, error) {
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

The resolver runs before callbacks that need its subject on each request, including rendering, searching, live updates and submission. It may run again when state or a parent record changes, so keep it read-only. Lookup and authorization errors keep their HTTP status, including `404`; failure never becomes a creation form. Returning `nil` without an error or a different model type is a developer error.

> [!WARNING]
> Route parameters, form state, hidden IDs and repeater keys are untrusted selectors, not permission to bind a record. Scope the lookup and check authorization on every request. Successful lookup alone is not authorization. Binding a subject does not authorize your application's writes or related records.

## Mapping attributes to fields

Use the existing `FillUsing()` callback to project only attributes the form needs, renaming or nesting them as necessary:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Post struct {
	ID    int64   `json:"id"`
	Title string  `json:"title"`
	Body  *string `json:"body"`
}

forms.NewForm("post").
	Subject(filament.NewSubject[Post]()).
	FillUsing(func(ctx *filament.Context) (any, error) {
		post, err := ctx.Subject[Post]()
		if err != nil || post == nil {
			return nil, err
		}

		return map[string]any{"headline": post.Title, "body": post.Body}, nil
	}).
	Schema([]filament.Component{
		forms.NewTextInput("headline").
			Required(true),
		forms.NewTextInput("body"),
	})
```

With a type-only subject this fill returns `nil`, leaving fields to their defaults. With an existing-record resolver it projects the bound record. Missing keys use field defaults; explicit `null` replaces them. Field conversion, hidden/disabled protection and submission settings are unchanged. Submission still receives separate input for your application to map explicitly to model writes or services. There is no automatic mass assignment or persistence.

## Inheriting and overriding context

Ordinary containers and repeater items inherit their nearest subject. You can set `Subject()` on a schema to share it across its children, or on a component or field to include its own callbacks. A subject on a form's schema does not change the form's fill or submit context. A state path nests values but never selects a related record.

For [entries that read values by name](../infolists/overview#reading-structured-data), pass `filament.NewMapSubject(values)` to snapshot a `map[string]any`. `ctx.Subject[map[string]any]()` returns a pointer to a copy of the map, including when entries preview form state. Read the full map through this method, even inside a nested state path.

An explicit child subject replaces both type and object. `NewSubject[Post]()` clears the inherited object even when the type matches; `Subject(nil)` clears both. A child resolver receives the parent's context for scoped lookup and authorization, while the child's callbacks and descendants receive its resolved context. `ctx.ParentSubject[Post]()` reads the immediate parent's object. Siblings remain independent, and every `forms.Form` starts a fresh subject boundary.

Give dynamic scopes distinct component keys when they represent distinct records or roles, including when a selector changes the logical parent. Filament does not infer record identity from ORM keys. Repeater keys address items, never authorize records.

You can use `Relationship[Parent, Related]("Details")` under an application-resolved passive `Subject()` to scope descendant callbacks through the owner's native relationship lookup. Native relationship type, cardinality, connection and owner-scoped selector checks still apply. This does not fill fields, write records or automatically authorize access. Your subject resolver must authorize root access, and your manual fill and submit handlers remain responsible for projecting data, authorizing writes and managing transactions. An optional child `ModelPersistence.AuthorizeUsing()` adds related read checks but does not replace those responsibilities. Only forms opting into [persistence](persistence#saving-owned-relationships) receive automatic root read and write authorization coverage of their declared owned tree.

Reuse a subject configuration when rebuilding the same existing-record scope inside `Schema()`. Replacing its resolver configuration resolves a new record; reusing a `*Subject` keeps its configuration and any request-local replacement.

## Replacing the subject after an application write

After your submit handler or a writing component method explicitly creates or updates an object, call `ctx.ReplaceSubject(post)` with a pointer to that object and handle its error. The replacement must match the subject type. During the handler, `Subject()` sees the staged replacement. Filament publishes it only when the handler succeeds, invalidates derived fills and schemas, and refreshes child resolvers whose parent changed. A type-only child override remains independent.

A state-only ancestor refresh preserves a successful child replacement. A different ancestor key or subject configuration, or explicit parent subject replacement, resets dependent existing-record scopes.

Replacing the subject itself does not clear form input. A successful submit still refills normally, now using the replacement. A failed submit handler does not publish its replacement or refill away the user's input. Reading methods and display callbacks cannot replace records. Application writes, error handling and rollback remain your responsibilities; returning an error does not undo a database write.

The replacement lasts only for this request. On the next request, resolve and authorize the record again using an edit route or a server-owned continuation, such as a record ID stored in the signed-in user's session. Do not trust a browser-editable bound ID.
