---
title: View action
---

## Viewing a record

Add `actions.NewViewAction()` to a record page. Filament checks view access and links to the [resource's](../resources/overview) `view` page. If you're already on a view page or haven't registered one, it opens a modal instead.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func Projects() *filament.Resource[models.Project] {
	return filament.NewResource[models.Project]().
		RecordTitleAttribute("name").
		Form(filament.NewSchema(
			forms.NewTextInput("name"),
			forms.NewTextInput("status"),
		)).
		Pages(map[string]*filament.Page{
			"details": filament.NewResourcePage("/{record}").
				HeaderActions(actions.NewViewAction()),
		})
}
```

You may also use a [table row](../tables/actions) or a saved [subject](../forms/subjects) instead of the page's `{record}`.

Without a resource, use `Record[models.Project](project)` and `AuthorizeUsing()` to select and authorize the record. Call `RunRecord[models.Project](ctx)` to return the fresh model without opening a modal.

The modal displays the resource's infolist without form state. Actions in the infolist keep their own authorization.

If the infolist is empty, Filament displays the resource form with every field disabled. It never submits the form.

## Limiting the displayed attributes

Filament reads the attributes used by the schema, even when the table doesn't show them. An explicit `Attributes()` list limits those reads. Model visibility and `Readable()` still apply.

To apply an [attribute case's view permission](../resources/attributes#restricting-access-to-an-attribute), use `forms.NewTextInputFromAttribute()`, `infolists.NewTextEntryFromAttribute()` or `filament.NewAttributeFromAttribute()`. A matching name alone doesn't apply the case's permissions.

Allow related records with `Relationships()`. If you set `Attributes()`, include the related fields you want to display, such as `tasks.name` for a repeater or `tags.id` for a multiple select.

## Defining an infolist

Use `Infolist()` on the resource to display [entries](../infolists/overview) instead of fields:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewResource[models.Project]().
	Infolist(filament.NewSchema(
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("status").
			Badge(true),
	))
```

Use `WithoutInfolist()` to return to the resource form.

## Customizing the schema

Use `Schema()` to override the resource schema for one action or `WithoutSchema()` to restore it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

actions.NewViewAction().
	Schema(filament.NewSchema(
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("notes"),
	))
```

<DynamicSetting language="go" methods="Schema()" expressions="none" />

Pass fields directly, without a separate `Form` component. If the schema contains fields, Filament disables the form and its actions.

## Customizing the data before displaying it

Use `MutateRecordDataUsing()` to change the displayed values without updating the record:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewViewAction().
	MutateRecordDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		if status, ok := data["status"].(string); ok {
			data["status"] = strings.ToUpper(status)
		}
		return data, nil
	})
```

Use `WithoutMutateRecordDataUsing()` to remove the callback. You may use `FillForm()` instead to supply the values yourself, or `WithoutFillForm()` to restore the normal fill.

Without an explicit `Attributes()` list, you may add computed values under new keys such as `summary`. Neither method can restore excluded attributes.

## Offering an edit action

Register the [edit action](edit) as `edit` on the same resource to show it in the default modal footer. Filament checks the resource's [edit access](../resources/overview#checking-edit-access) and the action's own authorization.

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

filament.NewResource[models.Project]().
	Actions(actions.NewViewAction(), actions.NewEditAction())
```

On the resource list, **Edit** links to the [edit page](../resources/editing-records) if you registered one. Filament hides the link if the user can't access the page.

Without an edit page, **Edit** opens a second modal. Saving closes both dialogs. Cancelling **Edit** returns to **View**.

For a custom link, [customize the modal footer](modals#customizing-the-footer) and authorize the update at the destination too.
