---
title: Repeater
---

## Introduction

The repeater component holds an ordered list of items with the same fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
		forms.NewSelect("role").
			Options([][2]string{{"member", "Member"}, {"administrator", "Administrator"}, {"owner", "Owner"}}).
			Required(true),
	}).
	Columns(2)
```

Use [`Columns()` and `Gap()`](../schemas/layouts#grid-system) to arrange the fields inside each item. You can nest repeaters and place sections or custom components inside each item. Use a [repeatable entry](../infolists/repeatable-entry) to display a read-only list, including a [preview of the repeater](../infolists/repeatable-entry#previewing-a-repeater).

The form's [`FillUsing()`](overview#filling-a-form) loads a list of maps, and its `SubmitUsing()` receives the items as a list in their current order, such as in a field of this type:

```go
type member struct {
	Name string  `json:"name"`
	Role *string `json:"role"`
}

type settings struct {
	Members []member `json:"members"`
}
```

A repeater's own `FillUsing()` receives its raw value before items get keys, and its `SubmitUsing()` receives the ordered list after its fields' submission transformations.

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do, such as `ctx.Set("members", []any{map[string]any{"name": "Ada Lovelace"}})`. A map of item values keeps its keys, in sorted order.

### Choosing each item's fields

Pass a callback to `Schema()` to choose fields from the current item's values. Make controlling fields live to show changes immediately:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("contacts").
	Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		name := forms.NewTextInput("name").
			Required(true)

		if ctx.String("kind") == "company" {
			name = forms.NewTextInput("company_name").
				Required(true)
		}

		return []filament.Component{
			forms.NewTextInput("kind").
				Default("person").
				Live(true),
			name,
		}, nil
	})
```

In the callback, `ctx.Get()` reads fields inside the current item, and `ctx.ItemKey()` and `ctx.ItemIndex()` return the item's key and zero-based position. Return a `*filament.Schema` to vary the columns or gap by item. Keep the callback read-only, since users choose the fields through browser state.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

## Setting default items

The repeater starts with one empty item when the form has no value for it. To start with another number of empty items, pass it to `DefaultItems()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	DefaultItems(3)
```

<DynamicSetting language="go" methods="DefaultItems()" expressions="none" />

You may pass the starting items to `Default()` instead, such as `Default([]any{map[string]any{"name": "Dan Harrin"}})`, or a `func(ctx *filament.Context) (any, error)` that returns them. Each item fills its fields' defaults for the values it doesn't set. `Default()` and `DefaultItems()` replace each other.

## Adding items

An action button is displayed below the repeater to allow the user to add a new item.

### Setting the add action button's label

The add button's label is "Add to" followed by the repeater's label. You may set another using the `AddActionLabel()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	AddActionLabel("Add member")
```

<DynamicSetting language="go" methods="AddActionLabel()" expressions="browser" />

### Aligning the add action button

By default, the add action is aligned in the center. You may adjust this using the `AddActionAlignment()` method, passing `filament.AlignmentStart` or `filament.AlignmentEnd`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	AddActionAlignment(filament.AlignmentStart)
```

<DynamicSetting language="go" methods="AddActionAlignment()" expressions="browser" />

### Preventing the user from adding items

You may prevent the user from adding items through the built-in add action using the `Addable(false)` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	Addable(false)
```

<DynamicSetting language="go" methods="Addable()" expressions="browser" />

`Addable()`, `Deletable()`, `Cloneable()` and `Reorderable()` control the repeater's buttons. To limit the number of submitted items, use [`MinItems()` and `MaxItems()`](#number-of-items-validation).

### Adding items between others

You may let the user add an item between two others using `AddBetween()`, which shows a button between each pair of items. Its label is "Insert between" until you set another using `AddBetweenActionLabel()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	AddBetween(true).
	AddBetweenActionLabel("Add a member here")
```

<DynamicSetting language="go" methods="AddBetween() AddBetweenActionLabel()" expressions="browser" />

Adding between items needs `Addable()` too.

## Deleting items

An action button is displayed on each item to allow the user to delete it.

### Preventing the user from deleting items

You may prevent the user from deleting items from the repeater using the `Deletable(false)` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	Deletable(false)
```

<DynamicSetting language="go" methods="Deletable()" expressions="browser" />

`Deletable()` is evaluated for each item, so `ctx.Get()` reads that item's fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewTextInput("name"),
		forms.NewTextInput("role"),
	}).
	Deletable(func(ctx *filament.Context) (bool, error) {
		return ctx.String("role") != "owner", nil
	})
```

## Reordering items

Each item has a handle to drag it to a new position, which also works with the keyboard. Each item also has move buttons for screen readers, which [reordering with buttons](#reordering-items-with-buttons) shows.

### Preventing the user from reordering items

You may prevent the user from reordering items from the repeater using the `Reorderable(false)` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	Reorderable(false)
```

<DynamicSetting language="go" methods="Reorderable()" expressions="browser" />

### Reordering items with buttons

You may use `ReorderableWithButtons()` to display move up and move down buttons:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	ReorderableWithButtons(true)
```

<DynamicSetting language="go" methods="ReorderableWithButtons()" expressions="browser" />

### Preventing reordering with drag and drop

You may use the `ReorderableWithDragAndDrop(false)` method to prevent items from being ordered with drag and drop:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	ReorderableWithDragAndDrop(false)
```

<DynamicSetting language="go" methods="ReorderableWithDragAndDrop()" expressions="browser" />

This also removes the move buttons for screen readers, but not those from `ReorderableWithButtons()`. To prevent all reordering, use `Reorderable(false)`.

## Collapsing items

The repeater may be `Collapsible()` to optionally hide content in long forms:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("qualifications").
	Schema([]filament.Component{
		// ...
	}).
	Collapsible(true)
```

You may also collapse all items by default, which makes them collapsible too:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("qualifications").
	Schema([]filament.Component{
		// ...
	}).
	Collapsed(true)
```

<DynamicSetting language="go" methods="Collapsible() Collapsed()" expressions="browser" />

Collapsed items are still validated and submitted.

## Cloning items

You may allow repeater items to be duplicated using the `Cloneable()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("qualifications").
	Schema([]filament.Component{
		// ...
	}).
	Cloneable(true)
```

<DynamicSetting language="go" methods="Cloneable()" expressions="browser" />

Like `Deletable()`, `Cloneable()` is evaluated for each item. Items of a [relationship](#integrating-with-an-eloquent-relationship) can't be cloned.

## Integrating with an Eloquent relationship

You may use the `Relationship()` method to load and save the items through a has-many relationship when the form uses [persistence](persistence#saving-owned-relationships). Pass the owning model and the related model as type parameters, and the relationship's name:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	Schema([]filament.Component{
		forms.NewTextInput("body").
			Required(true),
	})
```

Permission to save the main record covers the relationship. Each item holds its record's key in `_record`, which is untrusted input, so Filament looks it up through the relationship. If a hook switches an item to a different record, replace the whole item, since changing only `_record` could save its other values to the wrong record.

> [!WARNING]
> Removing an existing item deletes its record when the form is saved. Submitting an empty list deletes all the relationship's records.

To customize how the related records are loaded and saved, pass a `ModelPersistence` to `RelationshipPersistence()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AuthorizeUsing(models.AuthorizeComment)).
	Schema([]filament.Component{
		// ...
	})
```

For manual forms, `RecordIdentity(true)` carries each item's `_record` without loading or saving the relationship. Your handlers must resolve and authorize those selectors themselves.

### Integrating with a `BelongsToMany` Eloquent relationship

The repeater saves its items to the related model, not to the pivot table, so it can't use a `belongs_to_many` relationship. To edit each row of a pivot table as an item, use a `has_many` relationship to a pivot model, such as an `OrderProducts` relationship on an `Order` model.

The pivot model needs its own primary key column, such as `ID`, so Filament can tell which rows to create, update and delete.

Then use that relationship with the repeater:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("order_products").
	Relationship[models.Order, models.OrderProduct]("OrderProducts").
	Schema([]filament.Component{
		forms.NewTextInput("product_id").
			Integer().
			Required(true),
		forms.NewTextInput("quantity").
			Integer().
			Required(true),
	})
```

### Reordering items in a relationship

By default, relationship items can't be reordered, because the related model needs a column to store their order. To enable reordering, use the `OrderColumn()` method, passing in the name of an integer column on your related model:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	Schema([]filament.Component{
		// ...
	}).
	OrderColumn("position")
```

See [saving related row order](persistence#saving-related-row-order) for how positions are written.

When saving a relationship, Filament checks `Deletable()` against each removed item's stored data. With an `OrderColumn()`, it also rejects changes to the relative order of saved items when `Reorderable()` returns `false`.

### Mutating related item data before filling the field

You may mutate the data for a related item before it is filled into the field using the `MutateDataBeforeFillUsing()` method. It receives the item's data and returns the modified map:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		MutateDataBeforeFillUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			body, _ := data["body"].(string)
			data["body"] = strings.TrimSpace(body)

			return data, nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

### Mutating related item data before creating

You may mutate the data for a new related item before it is created using the `MutateDataBeforeCreateUsing()` method. It receives the item's data and returns the modified map:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		MutateDataBeforeCreateUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			data["body"] = "New: " + ctx.String("body")

			return data, nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

Only mapped attributes are written, so use [`Value()`](persistence#mapping-allowed-attributes) for a server-controlled column, such as the current user's ID.

### Mutating related item data before saving

You may mutate the data for an existing related item before it is saved using the `MutateDataBeforeSaveUsing()` method. It receives the item's data and returns the modified map:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		MutateDataBeforeSaveUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			body, _ := data["body"].(string)
			data["body"] = strings.TrimSpace(body)

			return data, nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

These callbacks run after authorization, before the attributes are written or [`SaveUsing()`](persistence#replacing-the-native-write) runs.

### Running code after creating a related item

You may run code after a new related item is created using the `AfterCreate()` method. It receives the data that created the record and the record:

```go
import (
	"log/slog"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AfterCreate(func(ctx *filament.Context, data map[string]any, comment *models.Comment) error {
			slog.InfoContext(ctx, "Created a comment.", "id", comment.ID)

			return nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

`AfterCreate()`, `AfterUpdate()` and `AfterDelete()` run once the save's transaction commits, like [`AfterSave()`](persistence#continuing-after-a-save).

### Running code after updating a related item

You may run code after an existing related item is updated using the `AfterUpdate()` method. It receives the data that updated the record and the record:

```go
import (
	"log/slog"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AfterUpdate(func(ctx *filament.Context, data map[string]any, comment *models.Comment) error {
			slog.InfoContext(ctx, "Updated a comment.", "id", comment.ID)

			return nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

### Running code after deleting a related item

You may run code after a related item is deleted using the `AfterDelete()` method. It receives the deleted record, whose fields you can still read:

```go
import (
	"log/slog"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		AfterDelete(func(ctx *filament.Context, comment *models.Comment) error {
			slog.InfoContext(ctx, "Deleted a comment.", "id", comment.ID)

			return nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

### Modifying the related records query

You may limit which related records the repeater loads using the `ModifyQueryUsing()` method. It receives the relationship query and returns the query to use:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewRepeater("pinned_comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.Comment]) *model.Builder[models.Comment] {
			return query.Where("position", "<", 3)
		})).
	Schema([]filament.Component{
		// ...
	})
```

Records outside the query are never loaded, selected or deleted by the repeater.

### Modifying related records after retrieval

You may filter or reorder the related records after they are retrieved using the `ModifyRecordsUsing()` method. It receives the records and returns the records to fill the repeater with:

```go
import (
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	RelationshipPersistence(filament.NewModelPersistence[models.Comment]().
		ModifyRecordsUsing(func(ctx *filament.Context, comments []models.Comment) ([]models.Comment, error) {
			return slices.DeleteFunc(comments, func(comment models.Comment) bool {
				return strings.TrimSpace(comment.Body) == ""
			}), nil
		})).
	Schema([]filament.Component{
		// ...
	})
```

Saving only deletes removed items whose records this callback returns, so two repeaters can split one relationship between them.

## Grid layout

You may organize repeater items into columns by using the `Grid()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("qualifications").
	Schema([]filament.Component{
		// ...
	}).
	Grid(2)
```

<DynamicSetting language="go" methods="Grid()" expressions="none" />

This method accepts the same options as the [`Columns()` method](../schemas/layouts#grid-system), so you may pass breakpoints such as `filament.Columns{"md": 2, "xl": 3}`.

## Adding a label to repeater items based on their content

You may add a label for repeater items using the `ItemLabel()` method. It is worked out for each item, inside it, so `ctx.Get()` reads the item's fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true).
			Live(true),
		// ...
	}).
	ItemLabel(func(ctx *filament.Context) (string, error) {
		return ctx.String("name"), nil
	})
```

<DynamicSetting language="go" methods="ItemLabel()" expressions="browser" />

Long labels are truncated to one line until you call `TruncateItemLabel(false)`. To hide each item's header with its label and buttons, use `ItemHeaders(false)`.

You may also show a label between items using `LabelBetweenItems()`, such as `LabelBetweenItems("or")`.

## Numbering repeater items

You can add the repeater item's number next to its label using the `ItemNumbers()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	ItemNumbers(true)
```

<DynamicSetting language="go" methods="ItemNumbers()" expressions="browser" />

## Simple repeaters with one field

You can use the `Simple()` method to create a repeater with a single field, using a minimal design:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRepeater("invitations").
	Simple(forms.NewTextInput("email").
		Email().
		Required(true))
```

Simple repeaters fill and submit a flat list of values, such as `[]any{"dan@example.com", "ryan@example.com"}`, which the submit handler may receive in a `[]string` field. Inside an item, the value keeps the field's name, so `ctx.Get("email")` reads it and a hook sets the items as `[]any{map[string]any{"email": "dan@example.com"}}`.

`Simple()` and `Schema()` replace each other. A simple repeater can't use a relationship.

## Accessing parent field values

Inside an item, `ctx.Get()` and `ctx.Set()` are relative to that item. Use `../../` to reach fields beside the repeater, or `/` to start at the form root:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("name").
	HelperText(func(ctx *filament.Context) (string, error) {
		return "Team: " + ctx.String("../../team_name"), nil
	})
```

In `ctx.State`, a repeater's value is `filament.Items`, which holds its items in order, each with its key, such as `abc` in `members.abc.name`. Browser expressions see its ordered list of keys.

Item keys identify items in the browser, not records, so never use them for authorization.

Any component inside an item can read the nearest repeater from `filament.Context`. `ParentRepeater()` returns the repeater, `ParentRepeaterStatePath()` its state path, and `ParentRepeaterItemKey()` and `ParentRepeaterItemIndex()` the item that holds the component. Outside a repeater, they return `nil`, `""`, `""` and `-1`:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("name").
	HelperText(func(ctx *filament.Context) (string, error) {
		return fmt.Sprintf("Member %d", ctx.ParentRepeaterItemIndex()+1), nil
	})
```

## Table repeaters

You can present repeater items in a table using the `Table()` method. Pass one `schemas.TableColumn` per component in `Schema()`, in the same order, including hidden components:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	Table([]schemas.TableColumn{
		schemas.NewTableColumn("Name").
			MarkAsRequired(true),
		schemas.NewTableColumn("Role").
			Width("12rem"),
	}).
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
		forms.NewSelect("role").
			Options([][2]string{{"member", "Member"}, {"administrator", "Administrator"}, {"owner", "Owner"}}),
	})
```

<DynamicSetting language="go" methods="Table()" expressions="none" />

`MarkAsRequired(true)` marks the heading only, so use `Required(true)` on the field to validate it. The [column settings](../infolists/repeatable-entry#displaying-items-in-a-table) are shared with repeatable entries. A section occupies one cell, and the repeater's own buttons don't need columns.

`Simple()` and `Table()` replace each other.

### Compact table repeaters

You can make table repeaters more compact by using the `Compact()` method, to fit more data in a smaller space:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	Table([]schemas.TableColumn{
		// ...
	}).
	Compact(true).
	Schema([]filament.Component{
		// ...
	})
```

<DynamicSetting language="go" methods="Compact()" expressions="browser" />

## Repeater validation

As well as all rules listed on the [validation](validation) page, there are additional rules that are specific to repeaters.

### Number of items validation

You can validate the minimum and maximum number of items that you can have in a repeater by setting the `MinItems()` and `MaxItems()` methods:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	MinItems(2).
	MaxItems(5)
```

<DynamicSetting language="go" methods="MinItems() MaxItems()" expressions="browser" />

The add and clone buttons disappear once the repeater has `MaxItems()` items.

To change their messages, pass the `min` and `max` keys to `ValidationMessages()`. `:min` and `:max` give the limit.

### Distinct state validation

You may use the `Distinct()` method to validate that a field's state is unique across the repeater's items:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewTextInput("email").
			Distinct(),
		forms.NewSelect("roles").
			Multiple(true).
			Options([][2]string{{"admin", "Admin"}, {"editor", "Editor"}}).
			Distinct(),
	})
```

<DynamicSetting language="go" methods="Distinct()" expressions="server" />

How the field's state is compared depends on its type:

- A single value fails when another item has the same value, compared as text, or as numbers when both are numeric. Empty values are skipped.
- A list, such as a multiple select's, fails when it shares any value with another item's list.
- A boolean allows one item to be `true`. It fails with `distinct.only_one_must_be_selected` when several are, or, when the field is required, with `distinct.must_be_selected` when none is.

To change the messages, pass the `distinct`, `distinct.only_one_must_be_selected` and `distinct.must_be_selected` keys to `ValidationMessages()`.

#### Automatically fixing indistinct state

If you'd like a [select](select) to fix indistinct state automatically, you can use the `FixIndistinctState()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewSelect("role").
			Options([][2]string{{"owner", "Owner"}, {"billing", "Billing contact"}}).
			FixIndistinctState(true),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />

When a user chooses an option in one item, Filament removes it from the same select in the repeater's other items. A single select there loses its value, and a multiple select loses that option. While it holds, this method also enables `Distinct()` and `Live()` on the select.

#### Disabling options when they are already selected in another item

If you'd like to disable a [select](select)'s options when they are already selected in another item, you can use the `DisableOptionsWhenSelectedInSiblingRepeaterItems()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewSelect("role").
			Options([][2]string{{"owner", "Owner"}, {"billing", "Billing contact"}}).
			DisableOptionsWhenSelectedInSiblingRepeaterItems(),
	})
```

An item's own choices stay enabled. This method also enables `Distinct()` and `Live()` on the select. To [disable more options](select#disabling-specific-options), chain `DisableOptionWhen()`, and both conditions apply.

## Limiting item processing

Each repeater processes at most 100 items, `filament.DefaultMaxItemsForProcessing`, and the form at most 500 items across all its repeaters, `filament.DefaultFormMaxItemsForProcessing`. You may change a repeater's limit using `MaxItemsForProcessing()`, and the form's using the form's method of the same name:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	MaxItems(5).
	MaxItemsForProcessing(25)
```

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

A request with more items than a limit fails with a `422` response. The callback receives the request but not the form's state, so a browser can't choose its own limit. Use `MaxItems()` for business rules.

## Editing items without a request

In a fixed form, the browser adds, inserts, clones, deletes and reorders items without a request. These edits follow the same [hook timing](live-updates#running-a-hook-when-a-field-changes) as other non-live changes, so set `Live(true)` on the repeater if its `AfterStateUpdated()` hook must run immediately.

Filament falls back to requests for a repeater when an edit depends on the server:

- A callback on `Addable()`, `Deletable()`, `Cloneable()`, `Reorderable()`, `ItemLabel()` or `MaxItems()`, a customized button or an extra item action sends every edit to the server. Use [expressions](../schemas/expressions) to keep these settings in the browser.
- A default callback or `FillUsing()` on a field inside the items makes adding request the server.
- A [custom field](custom-fields) without reusable rendering, a server search, a relationship or `FillUsing()` on the repeater makes adding and cloning request the server.

The page sends an example item to the browser even when the repeater is empty, so don't put protected information in item defaults or options.

## Customizing the repeater item actions

This field uses action objects for customization of its buttons. Pass a function to an action registration method. It receives the [action](../actions/overview), which you can customize, and may take the `*filament.Context` first. Item actions read their item through `ctx.Get()`:

- `AddAction()`
- `AddBetweenAction()`
- `CloneAction()`
- `CollapseAction()`
- `CollapseAllAction()`
- `DeleteAction()`
- `ExpandAction()`
- `ExpandAllAction()`
- `MoveDownAction()`
- `MoveUpAction()`
- `ReorderAction()`

Here is an example of how you might customize an action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	CollapseAllAction(func(action *actions.Action) *actions.Action {
		return action.Label("Collapse all members")
	})
```

Calling a method again replaces its callback, and passing `true` restores the default button.

### Confirming repeater actions with a modal

You can confirm actions with a modal by using the `RequiresConfirmation()` method on the action. You may use any [modal customization method](../actions/modals) to change its content:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		// ...
	}).
	DeleteAction(func(ctx *filament.Context, action *actions.Action) (filament.Component, error) {
		return action.Modal(schemas.NewModal().
			Heading("Remove " + ctx.String("name") + "?").
			SubmitActionLabel("Remove member")), nil
	})
```

Confirming removes the item from the form, and its related record is deleted only when the form is saved. Modal text is sent to the browser with the page, so don't put protected information in it.

The `CollapseAction()`, `CollapseAllAction()`, `ExpandAction()` and `ExpandAllAction()` methods don't support confirmation modals, as their buttons don't make a request. Completing a drag that changes the order runs `ReorderAction()`, which does.

### Adding extra item actions to a repeater

You may add new [action buttons](../actions/overview) to the header of each repeater item by passing actions into `ExtraItemActions()`:

```go
import (
	"log/slog"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewTextInput("email").
			Email().
			Required(true),
		// ...
	}).
	ExtraItemActions([]*actions.Action{
		actions.NewAction("sendInvitation").
			Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
				item, err := ctx.ParentRepeaterItemState()
				if err != nil {
					return false, err
				}

				slog.InfoContext(ctx, "Sending an invitation.", "email", item["email"])

				return true, nil
			})),
	})
```

Each action runs in its item. `ctx.ParentRepeaterItemState()` validates that item's fields and returns its submitted data. If the item isn't valid, it returns an error that stops the action, and the errors show on the item's fields.

To read the item's submitted data without validating it, use `ctx.ParentRepeaterItemStateSnapshot()`. To change the item's fields, use `ctx.Get()` and `ctx.Set()`, which are relative to the item.
