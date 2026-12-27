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

Open this page with a query such as `/admin/posts?post=123`. The query comes from the browser, so scope the lookup to the user's records and authorize it. A failed lookup keeps its status, such as `404`.

The callback may run more than once per request, so keep it free of side effects. It must return an object or an error, not `nil`.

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

Without a record, the fields use their defaults. Your submit handler maps the submitted values back to the record.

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

## Protecting manual edits

Use `ProtectAgainstConflicts(true)` to [review conflicting edits](persistence#resolving-concurrent-edits) when saving through `SubmitUsing()`. Resolve and authorize the latest subject on each request. Give it a stable, nonblank `SubjectKey()` that distinguishes accounts and records, without including the version.

<DynamicSetting language="go" methods="SubjectKey()" expressions="none" />

For example, `FindForEdit()` below checks the user's access to the requested project. `UpdateIfVersion()` checks access and updates the project only if its version still matches, incrementing the version in the same atomic write:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type ProjectInput struct {
	Headline string `json:"headline"`
	Summary  string `json:"summary"`
}

type Project struct {
	AccountID string
	ID        string
	Version   int
	ProjectInput
}

type ProjectService interface {
	FindForEdit(ctx context.Context, id string) (*Project, error)
	UpdateIfVersion(ctx context.Context, id string, version int, data ProjectInput) (bool, error)
}

func EditProject(projects ProjectService) *forms.Form {
	return forms.NewForm("project").
		Subject(filament.NewSubject[Project]().
			ResolveUsing(func(ctx *filament.Context) (*Project, error) {
				return projects.FindForEdit(ctx, ctx.Request().URL.Query().Get("project"))
			})).
		SubjectKey(func(ctx *filament.Context) (string, error) {
			project, err := ctx.Subject[Project]()
			if err != nil {
				return "", err
			}

			return "projects." + project.AccountID + "." + project.ID, nil
		}).
		FillUsing(func(ctx *filament.Context) (ProjectInput, error) {
			project, err := ctx.Subject[Project]()
			if err != nil {
				return ProjectInput{}, err
			}

			return project.ProjectInput, nil
		}).
		ProtectAgainstConflicts(true).
		Schema([]filament.Component{
			forms.NewTextInput("headline").
				Required(true),
			forms.NewTextInput("summary").
				Required(true),
		}).
		SubmitUsing(func(ctx *filament.Context, data ProjectInput) error {
			project, err := ctx.Subject[Project]()
			if err != nil {
				return err
			}

			saved, err := projects.UpdateIfVersion(ctx, project.ID, project.Version, data)
			if err != nil {
				return err
			}
			if !saved {
				return filament.ErrEditConflict
			}

			return nil
		})
}
```

Filament compares the values from `FillUsing()` and passes the validated, merged data to `SubmitUsing()` with the subject it just compared. Your service must check that subject's version atomically with the write.

Return `filament.ErrEditConflict` only when the service rejects a stale version without saving anything. Filament reloads the subject and compares the original draft again without retrying the write. A timeout doesn't tell you whether the write succeeded.

After saving, Filament resolves the subject again unless you call `ReplaceSubject()` with the saved object. If its key changes, Filament reports the save but won't switch the editor to a different subject.

Return the full editable values from `FillUsing()`. If a draft field is missing from the original or latest form, Filament stops the save.

A [refresh action](../actions/overview#refreshing-a-form) or [real-time update](../schemas/realtime#refreshing-an-edit-form) resolves the subject again and calls `FillUsing()` without calling `SubmitUsing()`.

Filament refreshes and compares a manual repeater as one ordered list. If both users change it differently, or a hidden field appears in an existing row while the user edits the list, Filament stops the save so the user can reconcile the changes.

Manual conflict protection doesn't require model persistence or real-time updates. You can't combine it with `SubmitDirectly(true)`. Use `WithoutSubjectKey()` to remove a key after turning protection off.

## Inheriting and overriding context

Components inherit the nearest subject around them, and each form starts with its own. Calling `Subject()` on a component replaces the inherited subject for it and the components inside it, and `WithoutSubject()` clears it. Callbacks may read the subject around that one with `ctx.ParentSubject[T]()`.

A section's `StatePath()` nests its fields' state without changing their subject.

## Replacing the subject after an application write

After your submit handler or a component method saves a record, you may replace the subject with the saved record using `ctx.ReplaceSubject()`:

```go
import (
	"net/http"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/models"
)

forms.NewForm("post").
	SubmitUsing(func(ctx *filament.Context, data map[string]any) error {
		post, err := ctx.Subject[models.Post]()
		if err != nil {
			return err
		}
		if post == nil {
			return &web.Error{Status: http.StatusNotFound}
		}

		updated := *post
		updated.Title, _ = data["headline"].(string)
		if err := model.Save(ctx, &updated); err != nil {
			return err
		}

		return ctx.ReplaceSubject(&updated)
	})
```

The replacement must be a pointer of the subject's type, or a pointer to a map for a map subject. After a successful submission, the form fills from it, and the next request looks up the record again.
