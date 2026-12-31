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

In the callback, `ctx.Get()` reads fields inside the current item, and `ctx.ItemKey()` and `ctx.ItemIndex()` return the item's key and zero-based position. Keep the callback read-only, since users choose the fields through browser state.

You may return a `*filament.Schema` to vary the columns or gap by item. To change only the layout, use [dynamic grid settings](../schemas/layouts#changing-the-grid-with-form-state).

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

You may pass the starting items to `Default()` instead, such as `Default([]map[string]any{{"name": "Dan Harrin"}})`, or a `func(ctx *filament.Context) (any, error)` that returns them. Each item fills its fields' defaults for the values it doesn't set.

<DynamicSetting language="go" methods="Default()" expressions="none" />

`Default()` and `DefaultItems()` replace each other. Use `DefaultItems(0)` to start empty.

An empty list or `nil` in the loaded data fills no items. Removing every item leaves the repeater empty on subsequent updates. Default items count towards the [processing limits](#limiting-item-processing), including those in nested repeaters.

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

Like `Deletable()`, `Cloneable()` is evaluated for each item. It works independently of `Addable()`. Use `Cloneable(false)` to turn cloning off again.

## Saving related records

You may use the `Relationship()` method to load and save the items through a has-many or morph-many relationship when the form uses [persistence](persistence#saving-owned-relationships). Pass the owning model and the related model as type parameters, and the relationship's name:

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

> [!WARNING]
> Removing an existing item deletes its record when the form is saved. Submitting an empty list deletes all the relationship's records.

You may [authorize changes](persistence#authorizing-related-records), [save the item order](persistence#saving-related-row-order), [edit pivot records](persistence#editing-pivot-records) or [customize how items are saved](persistence#mutating-related-item-data-before-saving).

For manual forms, `RecordIdentity(true)` carries each item's `_record` without loading or saving the relationship. Your handlers must resolve and authorize those selectors themselves.

### Cloning related records

Use `Cloneable(true)` to let users copy an item's current values into a new item:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewRepeater("comments").
	Relationship[models.Post, models.Comment]("Comments").
	Cloneable(true).
	Schema([]filament.Component{
		forms.NewTextInput("body").
			Required(true),
	})
```

The copy and its nested items get new item keys and no record selectors. For a mapped relationship, [persistence](persistence#authorizing-related-records) authorizes the copy as a create on submission and runs the usual creation hooks and any custom `SaveUsing()` callback.

`RecordIdentity(true)` on a manual form also clears the selectors and assigns new keys, but your handler must authorize and save the copy.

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

You may pass a count or [breakpoint map](../schemas/layouts#grid-system) such as `filament.Columns{"md": 2, "xl": 3}`.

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

`MarkAsRequired(true)` marks the heading only, so use `Required(true)` on the field to validate it. The [column settings](../infolists/repeatable-entry#displaying-items-in-a-table) are shared with repeatable entries. A section occupies one cell, and the repeater's own buttons don't need columns.

`Simple()` and `Table()` replace each other. `Table([]schemas.TableColumn{})` returns to the default layout.

Tables use the same [reordering controls](#reordering-items) as other repeaters. An empty table shows “No items” and keeps the add action available when allowed.

### Using field labels as table headings

Call `TableFromSchema()` to use each field's label and required mark as its column heading. Use `MarkAsRequired(false)` on a required field to hide the mark without changing validation:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	TableFromSchema().
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true),
		forms.NewTextInput("email").
			Email(),
	})
```

Filament can infer headings for a fixed list of fields with fixed labels and required marks. If `Required()` is dynamic, set the mark with `MarkAsRequired(true)` or `MarkAsRequired(false)`.

For other schemas, pass a `schemas.TableColumn` for each component to `Table()`. `Table()` and `TableFromSchema()` replace each other.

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

`MinItems()` and `MaxItems()` validate how many items are submitted. They never authorize deleting a related record, which needs its own [authorization](08-persistence.md#authorizing-related-records).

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

Filament compares each field's value after [stripping and trimming](text-input#stripping-characters) within its nearest repeater. Each duplicate field gets its own error:

- A single value fails when another item has the same value, compared as text, or as numbers when both are numeric. Empty values are skipped.
- A list, such as a multiple select's, fails when it shares any value with another item's list, compared as text. `01` and `1` are different choices.
- A boolean allows any number of `false` values and at most one `true`. It fails with `distinct.only_one_must_be_selected` when several are `true`. With two or more items, a required boolean also fails with `distinct.must_be_selected` when none is `true`.

To change the messages, pass the `distinct`, `distinct.only_one_must_be_selected` and `distinct.must_be_selected` keys to `ValidationMessages()`.

#### Automatically fixing indistinct state

If you'd like a [select](select) or [radio group](radio) to fix indistinct state automatically, you can use the `FixIndistinctState()` method:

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

When a user chooses an option in one item, Filament removes it from the same field in the repeater's other items. A single select or radio group there loses its value, and a multiple select loses that option. While it holds, this method also enables `Distinct()` and `Live(true)` on the field.

#### Disabling options when they are already selected in another item

Use `DisableOptionsWhenSelectedInSiblingRepeaterItems()` on a [select](select) or [radio group](radio) to disable options already selected in another item:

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

An item's own choices stay enabled. This method also enables `Distinct()` and `Live(true)` on the field. To [disable more options](select#disabling-specific-options), chain `DisableOptionWhen()`, and both conditions apply.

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

A shared state path counts once towards the form limit and uses the lowest limit of its repeaters. Both `DefaultItems()` and `Default()` must fit the repeater's limit and the remaining form budget before the field's `FillUsing()` runs, including when a later field already has items.

Exceeding a limit while filling the initial form is a configuration error. Exceeding a limit while processing browser input returns a `422` response.

The `MaxItemsForProcessing()` callback receives the request but not the form's state, so a browser can't choose its own limit. Use `MaxItems()` for business rules.

## Editing items without a request

In a fixed form, the browser adds, inserts, clones, deletes and reorders items without a request. These edits follow the same [hook timing](live-updates#running-a-hook-when-a-field-changes) as other non-live changes, so set `Live(true)` on the repeater if its `AfterStateUpdated()` hook must run immediately.

Filament falls back to requests for a repeater when an edit depends on the server:

- Layout callbacks inside an item can require a request. Use grid expressions to change columns or placement in the browser.
- A callback on `Addable()`, `Deletable()`, `Cloneable()`, `Reorderable()`, `ItemLabel()` or `MaxItems()`, a customized button or an extra item action sends every edit to the server. Use [expressions](../schemas/expressions) to keep these settings in the browser.
- A default callback or `FillUsing()` on a field inside the items makes adding request the server.
- A [custom field](custom-fields) without reusable rendering, a server search, a relationship or `FillUsing()` on the repeater makes adding and cloning request the server.
- A select or radio group with `DisableOptionsWhenSelectedInSiblingRepeaterItems()` refreshes its options on the server when you add, clone or delete an item.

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

Item actions keep their default icon buttons when you customize them. Use `Icon()` to change the icon, `Color()` to override the default color (`danger` for delete, `gray` otherwise), or `Link()` to show a link instead.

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
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
				item, err := ctx.ParentRepeaterItemState()
				if err != nil {
					return false, err
				}

				slog.InfoContext(ctx, "Sending an invitation.", "email", item["email"])

				return true, nil
			})),
	})
```

Use `filament.NewWriteMethod()` to access the item's submitted data. `ctx.ParentRepeaterItemState()` validates the item's fields and returns that data. If the item isn't valid, return the error to stop the action and show the errors on the item's fields.

To read the item's submitted data without validating it, use `ctx.ParentRepeaterItemStateSnapshot()`. To change the item's fields, use `ctx.Get()` and `ctx.Set()`, which are relative to the item.
