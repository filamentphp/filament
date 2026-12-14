---
title: Custom fields
---

## Introduction

A custom field uses the same settings as built-in fields, including `Label()`, `Required()` and `Live()`. Pair a React component with a Go type implementing `Field` by embedding `FieldBase`:

```go
import "github.com/filamentphp/filament-laravel-go"

type Rating struct {
	filament.FieldBase[*Rating]

	stars filament.Prop[int]
}

var _ filament.Field = (*Rating)(nil)

func New(name string) *Rating {
	field := &Rating{stars: filament.NewProp[int](5)}
	field.FieldBase = filament.NewFieldBase(field, "rating", name)

	return field
}

func (r *Rating) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"stars": r.stars}, nil
}
```

- The field embeds `FieldBase` with itself as its type parameter, so the setters it gets return the field and chain.
- `NewFieldBase()` takes the field, the `type` of its React component, and the field's name.
- `Props()` returns the props of the React component, besides those every field sends.
- The `var _ filament.Field` line makes the build fail when a method's signature is wrong. Without it, a method with the wrong signature hides `FieldBase`'s, so the type stops implementing `Field`, and Filament treats it as a plain component without saying so.

Register the React component under the same `type` and connect it to the form with `useField()`, as the [UI documentation](../../../ui/docs/03-custom-components.md#writing-a-custom-field) explains.

Keep each custom field in its own file, named after its type. With several panels, give the ones they share their own package under `filament/`.

## Adding settings

Keep each setting in a `filament.Prop`. `filament.NewProp()` accepts a fixed value, callback or expression, and panics for anything else. The setter limits what it accepts with a type constraint:

```go
func (r *Rating) Stars[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](stars V) *Rating {
	r.stars = filament.NewProp[int](stars)

	return r
}
```

<DynamicSetting language="go" methods="Stars()" expressions="browser" />

Put the `Prop` itself in the map that `Props()` returns, as in the [introduction](#introduction). The form works out its value for the form's state. When the setting is an expression, it also sends the browser the expression, so the prop follows it as the user types:

```go
import (
	"app/filament/rating"

	"github.com/filamentphp/filament-laravel-go"
)

rating.New("satisfaction").
	Stars(filament.When(filament.State("detailed").IsTrue(), 10, 5))
```

Where you need the value yourself, such as to validate, `Resolve()` works it out from the `Context`.

### Converting a setting's value

When the React component receives a converted value, wrap the setting with `filament.MapProp()`. For example, `filament.MapProp(r.note, textOrNil)` sends an empty text as `nil`. The browser receives an expression's result without the conversion, so keep to conversions the React component makes itself.

For a fallback, use `filament.OrIfBlank(setting, "No note")`, which applies it in the browser too.

When `Props()` already worked out a value from a setting, such as options it loaded, send it with `filament.ResolvedProp(value, setting)`. The browser then still follows the setting's expression.

## Validating the value

You may validate the field's value by implementing `ValidateState()`, which returns the message to show under the field, or `""` when the value is valid. By default, a required field needs a value that isn't blank. Overriding it replaces that check, so call `field.RequiredError()` yourself:

```go
import (
	"encoding/json"
	"fmt"
	"math"

	"github.com/filamentphp/filament-laravel-go"
)

func (r *Rating) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil {
		return field.RequiredError(nil), nil
	}

	stars, err := r.stars.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if number, ok := wholeNumber(value); !ok || number < 1 || number > stars {
		return field.ValidationMessage("between", fmt.Sprintf("The :attribute field must be between 1 and %d stars.", stars)), nil
	}

	return "", nil
}

// wholeNumber returns value as an int when it's a whole number, however JSON decoded it.
func wholeNumber(value any) (int, bool) {
	switch value := value.(type) {
	case int:
		return value, true
	case float64:
		if math.IsNaN(value) || value < math.MinInt || value >= math.MaxInt || value != math.Trunc(value) {
			return 0, false
		}

		return int(value), true
	case json.Number:
		number, err := value.Int64()

		return int(number), err == nil && int64(int(number)) == number
	}

	return 0, false
}
```

The value comes from the browser, so check its type as well as its contents. Numbers may arrive as `json.Number`, so large IDs keep their digits.

Return each message through `field.ValidationMessage()`, with the name of the check and its default message, so apps can replace it with [`ValidationMessages()`](overview#changing-built-in-validation-messages). An empty replacement keeps the default message, so the check can't be turned off by accident. It replaces each `:attribute` with `field.ValidationLabel()`, which is the field's [`ValidationAttribute()`](overview#changing-how-messages-name-a-field) when it has one, or its lowercased label. Name a check after the Laravel rule it mirrors, such as `between`. `field.RequiredError()` uses the `required` message.

Your custom field also takes [`Rules()`](overview#adding-validation-rules), which run after `ValidateState()` passes, against the value `SubmittedState()` returns.

## Converting the value

`FieldBase` gives the `Field` interface's other methods defaults that suit a field holding one value. You may implement them to hold or convert something else. Each receives the [`Context`](overview#field-callbacks), so it can resolve the field's settings. While the form fills, the default and browser conversions read the fields before this one as already converted. The submitted conversion reads the state as it was validated:

- `DefaultState()` returns the value the field starts with when the form fills none. `nil` by default.
- `BrowserState()` converts a filled value, or one a hook set, to the type the React component sends back, such as a number to the text a text input holds. It also normalizes outgoing browser state. An app's `FillUsing()` runs before it for loaded and default values, not hook-written values or old-value normalization.
- `SubmittedState()` converts the valid value to the one the submit handler receives, such as an empty text to `nil`. An app's `SubmitUsing()` runs after it.

Make `BrowserState()` idempotent: a value already in browser representation must remain unchanged when converted again. Put application-specific transformations that should run only while filling in `FillUsing()` instead.

## Adding methods

You may give the field methods its React component calls by implementing `Methods()`, which returns them by name. `NewMethod()` makes one that only reads, and `NewWriteMethod()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-methods) explains.

## Checking the setup at startup

You may report mistakes in the field's setup by implementing `Problems()`, which returns each as a sentence about the field. The panel lists them when the app starts. Read fixed settings with `Prop.Value()`, whose second result is `false` for a callback or an expression:

```go
func (r *Rating) Problems() []string {
	if stars, fixed := r.stars.Value(); fixed && stars < 1 {
		return []string{"it has Stars less than 1, which shows no stars"}
	}

	return nil
}
```

## Holding a list of items

A field whose value is a list of items, as a [repeater](repeater)'s is, implements `ItemSchema() *filament.Prop[*filament.Schema]`. Store a setting made with `filament.NewProp[*filament.Schema](schema)` or a callback returning `(*filament.Schema, error)` and return its address. The callback resolves inside each item with its current values, subject, stable `ItemKey()` and zero-based `ItemIndex()`. Startup checks inspect only fixed schemas. Return `nil` for a scalar field, or a non-nil setting with an empty schema for a collection with no child components. You may configure [columns](../schemas/overview#setting-columns) on the returned schema; they arrange each item's children, not the item list. Filament snapshots the configuration when resolving it, without cloning its components or attaching request state to it.

The form then holds its items, gives them keys, and submits them as a list, as it does for the repeater. It holds at most `DefaultItemLimit` items. You may change that using the `ItemLimit()` method every field has, such as in its constructor. It accepts a fixed number too. Its callback doesn't receive the form's state, so the user can't raise the limit.

<DynamicSetting language="go" methods="ItemLimit()" expressions="none" />

Each item renders as a `repeater-item` node. To send props with each, such as whether the user may delete it, return them from `ItemProps()`, which works them out inside the item, so `ctx.Get()` reads its fields. Settings among them follow their expressions in the browser, as a field's own props do. The repeater sends its `deletable` and `duplicable` settings this way. Items with a record identity always send `duplicable: false`.

When each item holds one field and the field's value should be a flat list of that field's values, as a [simple repeater](repeater#repeating-one-field)'s is, return the field's name from `SimpleItem()` too. The form then fills each item from one value, held under that name, and submits each item as its value.

## Shipping a custom field in a package

You may ship a custom field in its own module, for other apps to use. Put its React half in a `ui` directory beside the module's `go.mod`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the module's path in its Vite plugin's `packages` option.
