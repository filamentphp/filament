---
title: Testing pages and forms
---

## Opening a page

Use `filamenttest.Page()` in a Laravel feature test. Pass the test, the test client and the page URL, including the panel and [tenant](../panels/tenancy). The examples assume you've created a member of the `north` organization.

```go
import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"

	"app/models"
)

func saveProject(t *testing.T, client *laraveltest.Client, member models.User) {
	filamenttest.Page(t, client.ActingAs(&member), "/workspace/north/projects").
		AssertOK().
		FillForm(map[string]any{"name": "Launch", "brief.summary": "Open the pier"}).
		SubmitForm().
		AssertHasNoFormErrors()

	client.AssertDatabaseHas("projects", db.Values{"name": "Launch"})
}
```

Filament uses Laravel's HTTP test client, so middleware, access checks and request limits still apply. A failed check stops the test at the calling line. Use `Response` for Laravel assertions on the last request:

```go
import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/laraveltest"

	"app/models"
)

func checkAccess(t *testing.T, client *laraveltest.Client, member models.User) {
	filamenttest.Page(t, client.ActingAs(&member), "/workspace/south/projects").Response.AssertNotFound()
}
```

If a request fails with a server error, the test fails at that step with the error's message.

## Filling a form

Use field names, including dotted paths for nested fields. You can't fill hidden, disabled or read-only fields, file uploads or entire repeaters directly.

`FillForm()` runs live updates in key order. Use separate calls when one change must come before another, or pass a callback that receives the current state. This example assumes the project's name is `Launch`:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func renameProject(page *filamenttest.TestPage) {
	page.AssertSchemaExists("project").
		FillForm(func(state map[string]any) map[string]any {
			return map[string]any{"name": state["name"].(string) + " II"}
		}).
		AssertSchemaStateSet(map[string]any{"name": "Launch II"})
}
```

If the page has multiple forms, select one by key with `page.Form("project")` before filling, submitting or checking it.

## Testing validation and redirects

Pass field names or exact validation messages to `AssertHasFormErrors()`. Omit the arguments to check for any errors, or use `AssertHasNoFormErrors()` to check for none:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkValidation(page *filamenttest.TestPage) {
	page.FillForm(map[string]any{"name": "", "brief.summary": "Open the pier"}).
		SubmitForm().
		AssertHasFormErrors("name").
		AssertHasFormErrors(map[string]string{"name": "The project name field is required."}).
		AssertHasNoFormErrors("brief.summary")
}
```

For a form that redirects, chain `.AssertRedirect("/admin")` after `SubmitForm()`. Filament does not follow the redirect.

## Testing fields and entries

Use a field's name or a component's `Key()` to check its visibility and state. A callback passed to `AssertFormFieldExists()` or `AssertSchemaComponentExists()` receives the rendered properties. For example:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkProject(page *filamenttest.TestPage) {
	page.AssertFormFieldExists("name", func(props map[string]any) bool { return props["required"] == true }).
		AssertFormFieldVisible("name").
		AssertFormFieldEnabled("name").
		AssertFormFieldDisabled("owner").
		AssertFormFieldHidden("internal_notes").
		AssertFormFieldReadOnly("reference").
		AssertSchemaComponentVisible("details").
		AssertSchemaComponentStateSet("status", "Draft")
}
```

Use `AssertSchemaComponentHidden()` for a hidden component. If the server omits it entirely, use `AssertSchemaComponentDoesNotExist()` or `AssertFormFieldDoesNotExist()` instead.

## Testing repeaters

Use zero-based positions in the current order. Positions shift when you remove an item. The project form starts with one task:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func editTasks(page *filamenttest.TestPage) {
	page.AddRepeaterItem("tasks").
		FillForm(map[string]any{"tasks.1.name": "Review"}).
		RemoveRepeaterItem("tasks", 0).
		AssertSchemaStateSet(map[string]any{"tasks.0.name": "Review"}).
		AssertFormFieldDoesNotExist("tasks.1.name")
}
```
