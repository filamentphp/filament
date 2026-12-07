---
title: Repeater
---

## Introduction

The repeater holds a list of items that each have the same fields, which the user adds, deletes, duplicates and reorders:

```go
import "github.com/filamentphp/filament-go"

filament.NewRepeater("members").WithSchema(
	filament.NewTextInput("name").Required(true),
	filament.NewSelect("role").Options([]filament.SelectOption{filament.NewSelectOption("admin", "Admin"), filament.NewSelectOption("editor", "Editor")}),
)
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
import "github.com/filamentphp/filament-go"

filament.NewRepeater("members").
	AddLabel("Add member")
```

The `AddLabel()` method also takes a callback, which works out the label each time the form renders, such as from how many items there are, or a [condition](../schemas/overview#working-out-settings-from-the-forms-state).

## Limiting the number of items

A repeater holds at most 100 items, `DefaultMaxItems`, until you set another limit using the `WithMaxItems()` method, which also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state), evaluated on the server. The user can't add or duplicate items past it, and a request with more fails with a `422`:

```go
import "github.com/filamentphp/filament-go"

filament.NewRepeater("members").
	WithMaxItems(20)
```

Every item's components resolve for each request, so keep the limit as low as the form needs. The fields with items in a form hold at most 500 items together, `DefaultFormMaxItems`, so nested repeaters can't multiply. You may change that limit using the form's `WithMaxItems()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewForm("settings").
	WithMaxItems(1000)
```

A form filled, or set by a hook, with more items than a limit fails the request, naming the field, since that's a mistake in the app.

## Item keys and state paths

Each item has a key, which the server makes when the form fills or the user adds the item. It follows the repeater's key and state path, so a `name` field in the item `k3f9` of a `members` repeater has the state path `members.k3f9.name`. Validation errors use these state paths, so each shows under its item's field.

Callbacks inside an item read its fields with `ctx.Get()` or `ctx.String()`, and the fields beside the repeater with `../../`, which leaves the item and then the repeater:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("total").
	Placeholder(func(ctx *filament.Context) (string, error) {
		return ctx.String("quantity") + " less " + ctx.String("../../discount"), nil
	})
```

In `ctx.State`, a repeater's value is `filament.Items`, which keeps the items in order, since Go maps have none. The submit handler receives it as a list.

## Setting the items from a hook

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do. A map of item values keeps its keys, in sorted order:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("team").
	Options([]filament.SelectOption{filament.NewSelectOption("core", "Core team")}).
	Live(true).
	WithAfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("members", []any{
			map[string]any{"name": "Ada Lovelace"},
			map[string]any{"name": "Alan Turing"},
		})

		return nil
	})
```

## Changing the items

The repeater's React component changes its items through its writing methods, `add`, `delete`, `duplicate` and `reorder`, which run in turn with the form's other changes. An item that's gone, such as one deleted in another request, changes nothing. A disabled repeater's methods fail with a `403`, and a disabled repeater keeps its items.
