---
title: Editing records
---

## Registering an edit page

Define your fields in `Form()` and add `NewEditRecord()` to `Pages()`. The table's [edit action](../actions/edit) links to this page using the row's record:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		RecordTitleAttribute("name").
		Form(filament.NewSchema(
			forms.NewTextInput("name").Required(true),
		)).
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name")).
			RecordActions(actions.NewEditAction())).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
			"edit": filament.NewEditRecord("/{record}/edit"),
		})
}
```

Use `projects.URL().Page("edit").Record(project).Build(ctx)` to link to the page from a model.

Set `RecordTitleAttribute("name")` on the resource to show the project's name in the heading and browser title. If the title is empty or the attribute isn't readable, Filament uses the model label.

## Authorizing access

Filament resolves the record through the [resource query](overview#restricting-records) and [tenant scope](../panels/tenancy) on every request. To open the page, run a header action or save, the signed-in user needs resource access, [permission to view and update the record](overview#checking-edit-access) and authorization to run the edit action.

## Customizing the saving process

The page uses the resource form by default. Register `actions.NewEditAction()` in `Actions()` to [change data before filling](../actions/edit#customizing-data-before-filling-the-form) or [saving](../actions/edit#customizing-data-before-saving), [replace the write](../actions/edit#customizing-the-saving-process), [run code after saving](../actions/edit#lifecycle-hooks) or [halt the save](../actions/edit#halting-the-saving-process).

**Save changes** (Ctrl+S or ⌘S) checks for [concurrent edits](../forms/persistence#resolving-concurrent-edits) before writing. If another user changed the same field, you can review both values before saving again.

## Redirecting after saving

By default, saving keeps the edit page open and shows a **Saved** notification. If the save changes the record's route key, Filament opens the new edit URL. If the user can no longer edit the saved record, Filament returns to the list when it's accessible. **Cancel** also returns to the list.

When saving only a section, Filament asks the user to reload instead of redirecting if the edit URL changes or the user loses access. This keeps unsaved changes in other sections on screen.

Use `SuccessRedirectURL()` to redirect after saving, or `WithoutSuccessRedirectURL()` to remove the redirect:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewEditAction().
	SuccessRedirectURL("/admin/projects")
```

<DynamicSetting language="go" methods="SuccessRedirectURL()" expressions="server" />

You may also [customize or disable the notification](../actions/edit#customizing-the-save-notification).

## Adding header actions

Page actions receive the current record through `ctx.Subject[models.Project]()`. Use `RefreshForm("edit")` to reload untouched fields without replacing the user's edits:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewEditRecord("/{record}/edit").
	HeaderActions(
		actions.NewAction("refresh").
			Label("Refresh").
			RefreshForm("edit"),
	)
```

## Warning about unsaved changes

When the panel enables [unsaved changes alerts](../panels/overview#warning-about-unsaved-changes), leaving the page with unsaved edits asks the user to confirm first. To turn this off for the page, use `UnsavedDataChangesAlert(false)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewEditRecord("/{record}/edit").
	UnsavedDataChangesAlert(false)
```

## Customizing the page content

Use `GetEditFormContentComponent()` to place the edit form alongside other components in `Content()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func EditProject(projects *filament.Resource[models.Project]) (*filament.Page, error) {
	form, err := projects.GetEditFormContentComponent()
	if err != nil {
		return nil, err
	}

	return filament.NewEditRecord("/{record}/edit").
		Content(filament.NewSchema(
			schemas.NewText("The project name is visible to the whole team."),
			form,
		)), nil
}
```

## Creating another edit page

One edit page may not be enough space for many fields. You may register as many edit pages as you want. Give each its own name and path, and pass its fields to `Form()`:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func ConfigurePages(projects *filament.Resource[models.Project]) {
	projects.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"edit": filament.NewEditRecord("/{record}/edit"),
		"edit-billing": filament.NewEditRecord("/{record}/edit/billing").
			Form(filament.NewSchema(
				forms.NewTextInput("budget"),
				forms.NewTextInput("spent"),
			)),
	})
}
```

Saving the page writes only its own fields, using the same edit action, [authorization](#authorizing-access) and conflict checks as the main edit page. Use `WithoutForm()` to restore the edit action's form. An edit page with `Form()` can't also set `Content()`, so to place other components beside its fields, pass them to `Schema()` on [`GetEditFormContentComponent()`](#customizing-the-page-content) in `Content()` instead.

Use `AuthorizeAccess()` to add a check for one page, such as a separate policy for billing details. It receives the record, as on [custom record pages](custom-pages#authorizing-access).
