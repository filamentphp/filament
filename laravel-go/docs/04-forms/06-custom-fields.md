---
title: Custom fields
---

## Introduction

You may build your own form fields with a Go type and a React control, including fields that hold a collection of items.

## Building a custom field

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

Register the React component under the same `type` and connect it to the form with `useField()`, as the [UI documentation](../../../ui/docs/04-custom-fields.md#binding-a-field-to-its-state) explains.

Keep each custom field in its own file, named after its type. With several panels, give the ones they share their own package under `filament/`.

### Adding settings

Keep each setting in a `filament.Prop`. `filament.NewProp()` accepts a fixed value, callback or expression, and panics for anything else. The setter limits what it accepts with a type constraint:

```go
func (r *Rating) Stars[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](stars V) *Rating {
	r.stars = filament.NewProp[int](stars)

	return r
}
```

<DynamicSetting language="go" methods="Stars()" expressions="browser" />

Put the `Prop` itself in the map that `Props()` returns, as in the [first example](#building-a-custom-field). The form works out its value for the form's state. When the setting is an expression, it also sends the browser the expression, so the prop follows it as the user types:

```go
import (
	"app/filament/rating"

	"github.com/filamentphp/filament-laravel-go"
)

rating.New("satisfaction").
	Stars(filament.When(filament.State("detailed").IsTrue(), 10, 5))
```

Where you need the value yourself, such as to validate, `Resolve()` works it out from the `Context`. It isolates the callback's form state for you. If you call an application callback directly, pass `ctx.Clone()` to give it the same isolation.

When the React component receives a converted value, wrap the setting with `filament.MapProp()`. For example, `filament.MapProp(r.note, textOrNil)` sends an empty text as `nil`. The browser receives an expression's result without the conversion, so keep to conversions the React component makes itself.

For a fallback, use `filament.OrIfBlank(setting, "No note")`, which applies it in the browser too.

When `Props()` already worked out a value from a setting, such as options it loaded, send it with `filament.ResolvedProp(value, setting)`. The browser then still follows the setting's expression.

### Validating the value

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

Return each message through `field.ValidationMessage()`, with the name of the check and its default message, so apps can replace it with [`ValidationMessages()`](validation#validation-messages). An empty replacement keeps the default message, so the check can't be turned off by accident. It replaces each `:attribute` with `field.ValidationLabel()`, which is the field's [`ValidationAttribute()`](validation#customizing-validation-attributes) when it has one, or its lowercased label. Name a check after the Laravel rule it mirrors, such as `between`. `field.RequiredError()` uses the `required` message.

Your custom field also takes [`Rules()`](validation#other-rules), which run after `ValidateState()` passes, against the value `SubmittedState()` returns.

If your field holds a number, return `true` from `IsNumeric()`, so [`GT()`](validation#greater-than), [`LT()`](validation#less-than) and the other size comparisons compare the value as a number instead of measuring its length:

```go
import "github.com/filamentphp/filament-laravel-go"

func (r *Rating) IsNumeric(*filament.Context) (bool, error) {
	return true, nil
}
```

By default, Filament skips validation of protected server values. Return `true` from `ValidatesProtectedState() bool` to check those values too when submitted, for example when a [file reference](file-upload) can expire.

For a [custom file picker](upload-policies), implement `filament.UploadComponent` to declare its policy, which Filament also checks when resolving a dynamic schema.

### Converting the value

`FieldBase` gives the `Field` interface's other methods defaults that suit a field holding one value. You may implement them to hold or convert something else. Each receives the [`Context`](overview#field-callbacks), so it can resolve the field's settings. While the form fills, the default and browser conversions read the fields before this one as already converted. The submitted conversion reads the state as it was validated:

- `DefaultState()` returns the value the field starts with when the form fills none. `nil` by default.
- `BrowserState()` converts a filled value, or one a hook set, to the type the React component sends back, such as a number to the text a text input holds. It also normalizes outgoing browser state. An app's `FillUsing()` runs before it for loaded and default values, not hook-written values or old-value normalization.
- `SubmittedState()` converts the valid value to the one the submit handler receives, such as an empty text to `nil`. An app's `SubmitUsing()` runs after it.

Make `BrowserState()` idempotent: a value already in browser representation must remain unchanged when converted again. Put application-specific transformations that should run only while filling in `FillUsing()` instead.

### Supporting local repeater edits

By default, a custom field needs the server to [create or duplicate a repeater item](repeater#editing-items-without-a-request). Implement `LocalItemSupport() filament.LocalItemSupport` only if the browser can reuse your rendering for any item. Return the zero value for unsupported settings. Set `Component` to the receiver only when rendering needs no application callbacks or server-only data. Use `filament.HasCallbacks()` to check your props without resolving them. For a scalar field, set `FixedDefault` to `true` only if `DefaultState()` and `BrowserState()` produce a constant default without application callbacks. Filament sends that value to the browser even when the repeater is empty.

### Adding server methods

You may give the field methods its React component calls by implementing `Methods()`, which returns them by name. `NewMethod()` makes one that only reads, and `NewWriteMethod()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-server-methods) explains.

### Validating custom configuration

You may reject invalid configuration of the field by implementing `Validate()`, which returns an error for each problem as a sentence about the field, joined with `errors.Join()`. The panel lists them when the app starts, and a request fails when a field that a `Schema()` callback returns has one. Read fixed settings with `Prop.Value()`, whose second result is `false` for a callback or an expression:

```go
import "errors"

func (r *Rating) Validate() error {
	if stars, fixed := r.stars.Value(); fixed && stars < 1 {
		return errors.New("it has Stars less than 1, which shows no stars")
	}

	return nil
}
```

## Building collection fields

For a field with a schema per item, embed `filament.CollectionBase` instead of `filament.FieldBase`, as the [repeater](repeater) does. Initialize it with `filament.NewCollectionBase(field, "tasks", name)`. It includes `FieldBase` and adds `Schema()`, `Simple()`, `Columns()` and `Gap()`. The layout applies to each item's children.

When filling from a list, the form assigns each item a key. In a write method, `items := field.Items(ctx)` returns a copy with those keys. Preserve them when reordering. For an item present when the method started, pass `field.ItemContext(ctx, key)` to a setting's `Resolve()` method to read that item's fields and subject.

Before adding an item, check `field.ItemsFull(ctx, items)` and handle any error. Give each new `filament.Item` a unique `Key` with `items.NewKey()`, append it, then call `field.SetItems(ctx, items)` to publish your changes. `SetItems()` uses the keys you supply. The new item's subject resolves when Filament next resolves the schema.

If you need different schema settings, you may implement `ItemSchema() *filament.Prop[*filament.Schema]` directly on a field that embeds `FieldBase`. Store a setting made with `filament.NewProp[*filament.Schema](schema)` or a callback returning `(*filament.Schema, error)` and return its address. The callback resolves inside each item with its current values, subject, stable `ItemKey()` and zero-based `ItemIndex()`. Startup checks inspect only fixed schemas. Return `nil` for a scalar field, or a non-nil setting with an empty schema for a collection with no child components. Filament snapshots the configuration when resolving it, without cloning its components or attaching request state to it.

The form submits the items as an ordered list without their keys. Each collection holds at most `filament.DefaultMaxItemsForProcessing` items by default. You may change that using `MaxItemsForProcessing()` in the field's constructor. Its callback doesn't receive the form's state, so the user can't raise the limit.

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

Each item renders as a `collection-item` node. Render `children` in your [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component) to show the item's schema without repeater controls. For a custom wrapper, implement `ItemType() string` on the field and register a renderer for the returned type. Return extra props from `ItemProps()`, where `ctx.Get()` reads the item's fields. Filament supplies `item` with the item's key. You can't replace it with a prop or expression.

By default, [targeting an item](live-updates#rendering-only-some-components-again) refreshes only that item unless the collection comes from a schema callback. Return `true` from `ShouldRenderWithItem() bool` on your field to always refresh the whole collection with the item, for example when the field supplies shared headings.

The [repeater](repeater#integrating-with-an-eloquent-relationship) disables duplication for record-backed items. Custom fields define their own actions and must enforce their rules on the server. Never copy a record selector into a new item or trust browser-supplied keys or selectors as authorization.

For a flat list of values, use `Simple()` on `CollectionBase` or return the single field's name from `SimpleItem()` on a custom `FieldBase`. As with a [simple repeater](repeater#simple-repeaters-with-one-field), the form fills each item from one value, held under that name, and submits each item as its value. A flat list can't carry record identities or map a relationship.

## Shipping a custom field in a package

You may ship a custom field in its own module, for other apps to use. Put its React half in a `ui` directory beside the module's `go.mod`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the module's path in its Vite plugin's `packages` option.
