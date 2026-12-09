---
title: Repeater
---

## Introduction

The repeater holds a list of items that each have the same fields, which the user adds, deletes, duplicates and reorders:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
	filamentlaravel.NewTextInput("name").Required(true),
	filamentlaravel.NewSelect("role").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("admin", "Admin"), filamentlaravel.NewSelectOption("editor", "Editor")}),
})
```

The submit handler receives the items as a list, in order:

```go
type member struct {
	Name string  `json:"name"`
	Role *string `json:"role"`
}

type settings struct {
	Members []member `json:"members"`
}
```

The form's [`FillUsing()`](overview#filling-a-form) fills them from a list too.

## Setting the add button's label

The button that adds an item is labelled "Add to" and the repeater's label until you set another using the `AddLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").
	AddLabel("Add member")
```

The `AddLabel()` method also takes a callback, which works out the label each time the form renders, such as from how many items there are, or an [expression](../schemas/expressions).


## Preventing changes to the items

The user adds, deletes, duplicates and reorders items until you prevent it using the `Addable()`, `Deletable()`, `Duplicable()` and `Reorderable()` methods. The fields inside the items stay editable, so a list whose items come from elsewhere can still have its values changed:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").
	Addable(false).
	Deletable(false).
	Duplicable(false).
	Reorderable(false).
	Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")})
```

Each method also takes a callback or an [expression](../schemas/expressions). `Addable()` and `Reorderable()` are worked out for the whole repeater, and `Deletable()` and `Duplicable()` for each item, inside it, so `ctx.Get()` reads the item's own fields:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").
	Deletable(func(ctx *filamentlaravel.Context) (bool, error) {
		return ctx.String("role") != "owner", nil
	}).
	Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("name"),
		filamentlaravel.NewTextInput("role"),
	})
```

The browser hides the buttons for changes these settings don't allow, and the server works them out again for each request, so a request that makes one anyway changes nothing. They control the repeater's own buttons, not what the form submits: the submit handler still receives the items the browser holds, so check them there, such as their count, when a rule must hold for the saved data.

## Inserting items between others

The user adds items at the end of the list. You may also let them add an item between two others using the `AddBetween()` method, which shows a button between each pair of items:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").
	AddBetween(true).
	AddBetweenLabel("Add a member here")
```

The new item gets its fields' defaults, and the repeater's `AfterStateUpdated()` hook runs, as for an item added at the end. The button is labelled "Insert between" until you set another using the `AddBetweenLabel()` method. Both methods also take a callback or an expression. Adding between items needs `Addable()` too, and stops at the repeater's [most items](#limiting-the-number-of-items).

## Aligning the add button

The add button sits at the start of the line under the items until you move it using the `AddAlignment()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").
	AddAlignment(filamentlaravel.AlignmentCenter)
```

It takes `AlignmentStart`, `AlignmentCenter` or `AlignmentEnd`, a callback, or an expression.

## Limiting the number of items

A repeater holds at most 100 items, `DefaultMaxItems`, until you set another limit using the `MaxItems()` method. The user can't add or duplicate items past it, and a request with more fails with a `422`:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewRepeater("members").
	MaxItems(20)
```

The `MaxItems()` method also takes a callback, which works out the limit from the request each time it's needed. It doesn't take an expression, and its callback doesn't receive the form's state, since a limit read from the browser's state would let the user raise it.

Every item's components resolve for each request, so keep the limit as low as the form needs. The fields with items in a form hold at most 500 items together, `DefaultFormMaxItems`, so nested repeaters can't multiply. You may change that limit using the form's `MaxItems()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewForm("settings").
	MaxItems(1000)
```

A form whose items hold more than about `SERVER_MAX_INPUT_VARS` values in total, 1,000 by default, also needs that setting raised, since each item's key and each field's value counts against it, and each request still has to fit in 512 KB.

A form filled, or set by a hook, with more items than a limit fails the request, naming the field, since that's a mistake in the app.

## Item keys and state paths

Each item has a key, which the server makes when the form fills or the user adds the item. It follows the repeater's key and state path, so a `name` field in the item `k3f9` of a `members` repeater has the state path `members.k3f9.name`. Validation errors use these state paths, so each shows under its item's field.

Callbacks and expressions inside an item read its fields with `ctx.Get()` or `ctx.String()`, and the fields beside the repeater with `../../`, which leaves the item and then the repeater:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("total").
	Placeholder(func(ctx *filamentlaravel.Context) (string, error) {
		return ctx.String("quantity") + " less " + ctx.String("../../discount"), nil
	})
```

In `ctx.State`, a repeater's value is `filamentlaravel.Items`, which keeps the items in order, since Go maps have none. The submit handler receives it as a list.

## Editing related records

Use `Relationship()` when the repeater edits an [owned relationship](persistence#saving-owned-relationships) in a form with an explicit persistence policy:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"app/models"
)

filamentlaravel.NewRepeater("notes").
	Relationship[models.Post, models.PostNote]("Notes").
	Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body").Required(true)})
```

The component owns relationship configuration, including loading and writes in the form's transaction. The root form's explicit authorization allows its declared owned tree; ordinary relationships need no separate policy. Pass an optional child `Persistence` to add checks, server values or a custom save, never to bypass root denial. Filament does not discover policies automatically.

`Relationship()` automatically preserves each item's `_record` selector through fills, live requests, validation and submission, without rendering an input for it. Both model types are explicit for native Laravel Go queries; the related type can be inferred when a child policy is supplied. `RecordIdentity(true)` remains available for manual fill and submit handlers, which must resolve and authorize selectors themselves; it does not enable persistence.

Browser item keys remain separate from record IDs. Reordering does not change which record an item selects. New items carry `null`; removing an item requests deletion only when the form submits successfully. Existing selectors resolve through the owner's relationship. Creates, updates and deletions require the root write permission and any optional child checks. Configure each nested owned collection's relationship on its own item field.

`_record` is reserved item metadata in this mode. Do not add a field for it or treat it as trusted. Relationship-backed descendants automatically receive the authorized related-model [binding](model-binding), with a `nil` record for new items. `RecordIdentity()` alone keeps the inherited binding unchanged. Related persistence callbacks receive the native record and its parent.

Disabled or server-hidden fields that opt into submission reload their protected values from the filled item with the same record selector, including nested collections. An existing selector absent from that authorized fill fails with `422`; new items use field defaults. If a hook or submit reload replaces an item's record selector, the browser replaces that item's whole subtree, discarding concurrent edits intended for the previous record.

Record-backed items cannot be duplicated: the button is disabled and direct duplicate requests fail with `403`. Reordering changes the submitted list's order, but does not write a position column. The native collection loader orders by primary key; persisted ordering and related-record copying are not supported yet.

## Setting the items from a hook

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do. A map of item values keeps its keys, in sorted order:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("team").
	Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("core", "Core team")}).
	Live(true).
	AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
		ctx.Set("members", []any{
			map[string]any{"name": "Ada Lovelace"},
			map[string]any{"name": "Alan Turing"},
		})

		return nil
	})
```
