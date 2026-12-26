---
title: Key-value
---

## Introduction

The key-value field edits named values, such as metadata or product details, as rows of a key and its value:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta")
```

You may fill it with a map, whose rows are in sorted key order, or with a slice of rows with `key` and `value`, which keep their order. It submits a map of keys to values, such as `map[string]any{"og:type": "website"}`.

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the field in the same shapes, such as `ctx.Set("meta", map[string]any{"og:type": "website"})`. `ctx.Get("meta")` returns a `map[string]any` of keys to values, without rows that have a blank key. `ctx.State.Get("meta")` returns the rows as `filament.Items` instead.

A number, `bool` or `nil` that the user doesn't edit keeps its type, except that an integer beyond 9,007,199,254,740,991 becomes text, since browsers can't hold it exactly. An edited value is submitted as text, and an emptied value as `nil`. Values can't be nested maps or slices.

Use a [key-value entry](../infolists/key-value-entry) to display the same rows without editing them.

### Saving to a model

If you save the values in a model, use a JSON column and declare its field as a map:

```go
import "go.laravel.com/db"

type Product struct {
	ID   int64                   `json:"id"`
	Meta db.JSON[map[string]any] `json:"meta"`
}
```

## Setting default values

The field starts with one blank row. To start with other rows, pass them to `Default()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	Default([]map[string]any{
		{"key": "og:type", "value": "website"},
		{"key": "og:site_name", "value": "Filament"},
	})
```

<DynamicSetting language="go" methods="Default()" expressions="none" />

## Adding rows

An action button is displayed below the rows to allow the user to add a new row.

### Setting the add action button's label

You may change the button's label using the `AddActionLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	AddActionLabel("Add property")
```

<DynamicSetting language="go" methods="AddActionLabel()" expressions="browser" />

### Preventing the user from adding rows

You may prevent the user from adding rows using the `Addable(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	Addable(false)
```

<DynamicSetting language="go" methods="Addable()" expressions="browser" />

`Addable()`, `Deletable()`, `Reorderable()`, `EditableKeys()` and `EditableValues()` control the field's interface, not what a request may submit. To protect saved values, check the submitted values before saving them.

## Deleting rows

An action button is displayed on each row to allow the user to delete it. You may change its label using the `DeleteActionLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	DeleteActionLabel("Remove property")
```

<DynamicSetting language="go" methods="DeleteActionLabel()" expressions="browser" />

### Preventing the user from deleting rows

You may prevent the user from deleting rows using the `Deletable(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	Deletable(false)
```

<DynamicSetting language="go" methods="Deletable()" expressions="browser" />

`Deletable()` is evaluated for each row, so `ctx.Get()` reads that row's `key` and `value`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewKeyValue("meta").
	Deletable(func(ctx *filament.Context) (bool, error) {
		return ctx.String("key") != "og:type", nil
	})
```

## Reordering rows

You may allow the user to reorder rows using the `Reorderable()` method. The handle on each row also works with the keyboard:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	Reorderable(true).
	ReorderActionLabel("Move property")
```

<DynamicSetting language="go" methods="Reorderable() ReorderActionLabel()" expressions="browser" />

Go maps, MySQL `JSON` and PostgreSQL `jsonb` columns don't keep the order of keys, so the rows return in key order after saving. To keep their order, [submit a list of rows](#submitting-a-list-of-rows).

### Submitting a list of rows

You may submit a list of rows with `key` and `value` in their current order using the `SubmitAsList(true)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	Reorderable(true).
	SubmitAsList(true)
```

Callbacks still read `ctx.Get("meta")` as a `map[string]any`, which has no order. `ctx.State.Get("meta")` returns the rows in their order.

The submit handler and the model may then hold the rows as a slice of structs:

```go
import "go.laravel.com/db"

type Property struct {
	Key   string `json:"key"`
	Value any    `json:"value"`
}

type Product struct {
	ID   int64               `json:"id"`
	Meta db.JSON[[]Property] `json:"meta"`
}
```

## Editing keys

### Customizing the key inputs' label

You may change the label of the key inputs using the `KeyLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	KeyLabel("Property name")
```

<DynamicSetting language="go" methods="KeyLabel()" expressions="browser" />

### Adding key input placeholders

You may add a placeholder to the key inputs using the `KeyPlaceholder()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	KeyPlaceholder("og:title")
```

<DynamicSetting language="go" methods="KeyPlaceholder()" expressions="browser" />

### Preventing the user from editing keys

You may make the key inputs read-only using the `EditableKeys(false)` method. New rows have read-only keys too, so prevent adding rows as well:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	EditableKeys(false).
	Addable(false)
```

<DynamicSetting language="go" methods="EditableKeys()" expressions="browser" />

## Editing values

### Customizing the value inputs' label

You may change the label of the value inputs using the `ValueLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	ValueLabel("Property value")
```

<DynamicSetting language="go" methods="ValueLabel()" expressions="browser" />

### Adding value input placeholders

You may add a placeholder to the value inputs using the `ValuePlaceholder()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	ValuePlaceholder("My website")
```

<DynamicSetting language="go" methods="ValuePlaceholder()" expressions="browser" />

### Preventing the user from editing values

You may make the value inputs read-only using the `EditableValues(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	EditableValues(false)
```

<DynamicSetting language="go" methods="EditableValues()" expressions="browser" />

## Key-value validation

Rows with a blank key and value aren't submitted. A row with a value needs a key, and each key must be unique. Keys are compared as exact text, so `1` and `01` are different keys.

If your submit handler [returns a validation error](overview#returning-validation-errors-from-the-submit-handler) for a key, such as `meta.og:type`, the message shows on that row's value.

Use `Required()` to require at least one row with a key:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewKeyValue("meta").
	Required(true)
```

Rules you add with `Rules()` check the `map[string]any` that `ctx.Get("meta")` returns.

The field processes at most 100 rows, which count towards the form's [processing limit](repeater#limiting-item-processing). You may change the field's limit using `MaxItemsForProcessing()`.

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

## Customizing the row actions

This field uses action objects for customization of its buttons. Pass a function to an action registration method. It receives the [action](../actions/overview), which you can customize, and may take the `*filament.Context` first. The delete and reorder actions read their row through `ctx.Get()`:

- `AddAction()`
- `DeleteAction()`
- `ReorderAction()`

For example, you may ask the user to confirm before deleting a row:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewKeyValue("meta").
	DeleteAction(func(action *actions.Action) *actions.Action {
		return action.Modal(schemas.NewModal().
			Heading("Delete this property?"))
	})
```

Calling a method again replaces its callback, and passing `true` restores the default button.
