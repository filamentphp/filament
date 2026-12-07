---
title: Custom fields
---

## Introduction

A custom field works exactly as Filament's own do: it gets the same setters, such as `WithLabel()`, `Required()`, `Live()` and `WithAfterStateUpdated()`, and the form handles what they set. Like a [custom component](../schemas/custom-components), it has two halves: a React component that renders it, and a Go type that implements the `Field` interface:

```go
import "github.com/filamentphp/filament-go"

type Rating struct {
	filament.FieldBase[*Rating]

	stars filament.Prop[int]
}

var _ filament.Field = (*Rating)(nil)

func New(name string) *Rating {
	field := &Rating{stars: filament.NewFixedProp(5)}
	field.FieldBase = filament.NewFieldBase(field, "rating", name)

	return field
}

func (r *Rating) Props(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
	stars, err := r.stars.Resolve(ctx)

	return map[string]any{"stars": stars}, err
}
```

- The field embeds `FieldBase` with itself as its type parameter, so the setters it gets return the field and chain.
- `NewFieldBase()` takes the field, the `type` of its React component, and the field's name.
- `Props()` returns the props of the React component, besides those every field sends.
- The `var _ filament.Field` line makes the build fail when a method's signature is wrong. Without it, a method with the wrong signature hides `FieldBase`'s, so the type stops implementing `Field`, and Filament treats it as a plain component without saying so.

Then register the React half under the same `type`, binding it to its form with `useField()`, as the [UI documentation](../../../ui/docs/03-custom-components.md#writing-a-custom-field) explains.

Keep each custom field in its own file, named after its type. With several panels, give the ones they share their own package under `filament/`.

## Adding settings

Keep each setting that can depend on the form in a `Prop`, so it has a `WithXUsing` twin like Filament's own settings. `NewFixedProp()` holds a value, `NewPropUsing()` a callback, and `Resolve()` works it out from the `Context`:

```go
func (r *Rating) WithStars(stars int) *Rating {
	r.stars = filament.NewFixedProp(stars)

	return r
}

func (r *Rating) WithStarsUsing(stars func(ctx *filament.Context) (int, error)) *Rating {
	r.stars = filament.NewPropUsing(stars)

	return r
}
```

## Validating the value

You may validate the field's value by implementing `ValidateState()`, which returns the message to show under the field, or `""` when the value is valid. By default, a required field needs a value that isn't blank. Overriding it replaces that check, so call `field.RequiredError()` yourself:

```go
func (r *Rating) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil {
		return field.RequiredError(nil), nil
	}

	stars, err := r.stars.Resolve(ctx)
	if err != nil {
		return "", err
	}

	if number, ok := wholeNumber(value); !ok || number < 1 || number > stars {
		return fmt.Sprintf("The %s field must be between 1 and %d stars.", field.ValidationLabel(), stars), nil
	}

	return "", nil
}

// wholeNumber returns value as an int when it's a whole number, however JSON decoded it.
func wholeNumber(value any) (int, bool) {
	switch value := value.(type) {
	case int:
		return value, true
	case float64:
		return int(value), value == math.Trunc(value)
	case json.Number:
		number, err := value.Int64()

		return int(number), err == nil
	}

	return 0, false
}
```

The value comes from the browser, so check its type as well as its contents. Numbers may arrive as `json.Number`, so large IDs keep their digits.

## Converting the value

`FieldBase` gives the `Field` interface's other methods defaults that suit a field holding one value. You may implement them to hold or convert something else. Each receives the [`Context`](overview#field-callbacks), so it can resolve the field's settings. While the form fills, the default and browser conversions read the fields before this one as already converted; the submitted conversion reads the state as it was validated:

- `DefaultState()` returns the value the field starts with when the form fills none. `nil` by default.
- `BrowserState()` converts a filled value to the type the React component sends back, such as a number to the text a text input holds.
- `SubmittedState()` converts the valid value to the one the submit handler receives, such as an empty text to `nil`. An app's `WithSubmittedStateUsing()` runs after it.

## Adding methods

You may give the field methods its React component calls by implementing `Methods()`, which returns them by name. `NewMethod()` makes one that only reads, and `NewWriteMethod()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-methods) explains.

## Checking the setup at startup

You may report mistakes in the field's setup by implementing `Problems()`, which returns each as a sentence about the field. The panel lists them when the app starts. Read fixed settings with `Prop.Value()`, whose second result is `false` for a callback:

```go
func (r *Rating) Problems() []string {
	if stars, fixed := r.stars.Value(); fixed && stars < 1 {
		return []string{"it has WithStars(0), which shows no stars"}
	}

	return nil
}
```

## Holding a list of items

A field whose value is a list of items, as a [repeater](repeater)'s is, returns the components inside each item from `ItemSchema()`. The form then holds its items, gives them keys, and submits them as a list, as it does for the repeater. It holds at most `DefaultMaxItems` items, which you may change by implementing `MaxItems()`.
