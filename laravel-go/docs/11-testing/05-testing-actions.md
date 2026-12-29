---
title: Testing actions
---

## Calling an action in a test

Pass the action's name to `CallAction()` on a [page](overview). The examples use a project page where you've already signed in as a member of the `north` organization.

```go
import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/laraveltest"
)

func archiveProject(t *testing.T, client *laraveltest.Client) {
	filamenttest.Page(t, client, "/workspace/north/projects/7").
		CallAction("archive").
		AssertActionOutcome("success").
		AssertNotified("Project archived").
		AssertRedirect("/workspace/north/projects")
}
```

## Passing arguments and filling a dialog

Use `Arguments()` to pass values to the action and `CallAction()` to fill the fields in its dialog:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func archiveWithReason(page *filamenttest.TestPage) {
	archive := filamenttest.NewTestAction("archive").
		Arguments(map[string]any{"source": "review"})

	page.CallAction(archive, map[string]any{"reason": "Complete"}).
		AssertHasNoActionErrors()
}
```

You can also pass the arguments to `CallAction()` as a second map after the form data.

## Testing an action in a section

Pass a `TestAction` instead of a name to target a specific component. Use `SchemaComponent(true)` to search only within forms. If multiple forms contain a section with the same key, specify the form with `SchemaComponent("details", "project")`.

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func archiveFromDetails(page *filamenttest.TestPage) {
	archive := filamenttest.NewTestAction("archive").
		SchemaComponent("details").
		Arguments(map[string]any{"source": "review"})

	page.AssertActionVisible(archive).
		CallAction(archive, map[string]any{"reason": "Complete"})
}
```

## Testing nested actions

Pass a slice to open each parent dialog before calling the last action. Dots in a name are literal, so `"edit.archive"` targets one action.

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func archiveWhileEditing(page *filamenttest.TestPage) {
	page.CallAction([]string{"edit", "archive"}, map[string]any{"reason": "Complete"}).
		AssertActionMounted("edit").
		UnmountAction().
		AssertActionNotMounted()
}
```

## Testing dialog validation

Use `MountAction()` to open the dialog. You can then check its fields and initial values with the [page assertions](overview). Mounting an action without a dialog runs it immediately.

Pass field names or exact validation messages to `AssertHasActionErrors()`:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkArchiveReason(page *filamenttest.TestPage) {
	page.MountAction("archive").
		AssertFormFieldExists("reason").
		AssertSchemaStateSet(map[string]any{"reason": "Complete"}).
		FillForm(map[string]any{"reason": ""}).
		CallMountedAction().
		AssertHasActionErrors("reason").
		AssertHasActionErrors(map[string]string{"reason": "The reason field is required."}).
		AssertActionMounted("archive").
		FillForm(map[string]any{"reason": "Complete"}).
		CallMountedAction().
		AssertHasNoActionErrors()
}
```

## Testing submit buttons

When a button submits a form, check the form's notifications, such as `Saved`. For a dialog's primary form, check the notifications of the action that opened the dialog instead.

Direct submissions don't accept action arguments. Test buttons that use `ResetFormAfterSubmit()` in a browser. `CallAction()` fails the test before submitting these forms.

## Checking action properties

Use `AssertActionExists()` with an optional callback to check the rendered properties. Use `AssertActionDoesNotExist()` when the page omits an action entirely.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
)

func checkProjectActions(page *filamenttest.TestPage) {
	page.AssertActionExists("archive", func(props map[string]any) bool { return props["label"] == "Archive" }).
		AssertActionVisible("archive").
		AssertActionEnabled("archive").
		AssertActionDisabled("publish").
		AssertActionHasLabel("open", "Open project").
		AssertActionHasIcon("open", "heroicon-eye").
		AssertActionHasColor("open", filament.ColorPrimary).
		AssertActionHasURL("open", "/projects/7").
		AssertActionShouldOpenURLInNewTab("open")
}
```

## Testing access

Calling an action sends a request as the signed-in user. For example, if the page hides `archive` from a viewer and the server returns a 404:

```go
import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/laraveltest"

	"app/models"
)

func checkViewerAccess(t *testing.T, client *laraveltest.Client, viewer models.User) {
	filamenttest.Page(t, client.ActingAs(&viewer), "/workspace/north/projects/7").
		AssertActionHidden("archive").
		CallAction("archive", map[string]any{"reason": "Complete"}).
		Response.AssertNotFound()
}
```

## Checking outcomes and notifications

Use `AssertActionOutcome()` to check an outcome such as `success`, `failure`, `partialSuccess` or `unknown`. Use `AssertActionHalted()` to distinguish a halt from a validation error that also leaves the dialog open.

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkReview(page *filamenttest.TestPage) {
	page.CallAction("archive", map[string]any{"reason": "Review"}).
		AssertActionHalted("archive").
		AssertNotNotified()
}
```

`AssertNotified()` and `AssertNotNotified()` check the last action's notifications. Pass a title, a `Notification` to compare the entire popup except its ID, or no argument to match any notification.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
)

func checkArchiveNotification(page *filamenttest.TestPage) {
	page.CallAction("archive", map[string]any{"reason": "Complete"}).
		AssertNotified(filament.NewNotification().
			Title("Project archived").
			Success())
}
```
