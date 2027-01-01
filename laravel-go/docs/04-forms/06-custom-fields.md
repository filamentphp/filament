---
title: Custom fields
---

## Introduction

You may build your own form fields with a Go type and a React control, including fields that hold a collection of items.

## Building a custom field

A custom field gets the same setters as a built-in field, such as `Label()`, `Required()` and `Live()`. Pair a React component with a Go type that implements `Field` by embedding `FieldBase`:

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

func NewFromAttribute(attributeCase filament.HasAttribute) *Rating {
	return filament.FromAttribute(attributeCase, New)
}

func (r *Rating) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"stars": r.stars}, nil
}
```

- The field embeds `FieldBase` with itself as its type parameter, so the setters it gets return the field and chain.
- `NewFieldBase()` takes the field, the `type` of its React component, and the field's name.
- `Props()` returns the props of the React component, besides those every field sends.
- `filament.FromAttribute()` builds the field from a [record attribute](../resources/attributes#building-components-from-attributes) with its label and rules, as the built-in `…FromAttribute()` constructors do.
- The `var _ filament.Field` line makes the build fail when a method's signature is wrong, instead of Filament silently treating the type as a plain component.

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

Put the `Prop` itself in the map that `Props()` returns, as in the [first example](#building-a-custom-field), so the browser follows its expression as the user changes the form:

```go
import (
	"app/filament/rating"

	"github.com/filamentphp/filament-laravel-go"
)

rating.New("satisfaction").
	Stars(filament.When(filament.State("detailed").IsTrue(), 10, 5))
```

Where you need the value yourself, such as to validate, `Resolve()` works it out from the `Context`. If you call an application callback directly, pass it `ctx.Clone()`.

When the React component receives a converted value, wrap the setting with `filament.MapProp()`. For example, `filament.MapProp(r.note, textOrNil)` sends an empty text as `nil`. The browser receives an expression's result without the conversion, so keep to conversions the React component makes itself.

For a fallback, use `filament.OrIfBlank(setting, "No note")`, which applies it in the browser too.

When `Props()` already worked out a value from a setting, such as options it loaded, send it with `filament.ResolvedProp(value, setting)`. The browser then still follows the setting's expression.

### Validating the value

Implement `ValidateState()` to return a validation message, or `""` for a valid value. This replaces the default required check, so call `field.RequiredError()` yourself:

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

Check the value's type as well as its contents, since it comes from the browser. Numbers may arrive as `json.Number`.

Use `field.ValidationMessage()` with a key named after the Laravel rule it mirrors, such as `between`, and a default message, so applications can replace it with [`ValidationMessages()`](validation#validation-messages). Replace placeholders other than `:attribute` yourself. `field.RequiredError()` uses the `required` key.

The form runs the field's [`Rules()`](validation#other-rules) after `ValidateState()` passes, against the value `SubmittedState()` returns.

If the value is a list, return rules for each of its items from `NestedRecursiveValidationRules(ctx *filament.Context) ([]validation.Rule, error)`, including the items' type rules, such as `rule.String`. Filament shows their first failure on the field, as the [tags input](tags-input#tags-validation) does.

If your field holds a number, return `true` from `IsNumeric()`, so [`GT()`](validation#greater-than), [`LT()`](validation#less-than) and the other size comparisons compare it as a number:

```go
import "github.com/filamentphp/filament-laravel-go"

func (r *Rating) IsNumeric(*filament.Context) (bool, error) {
	return true, nil
}
```

Filament skips validation of protected server values. To validate them too, such as a [file reference](file-upload) that can expire, return `true` from `ValidatesProtectedState() bool`.

In `ValidateState()`, call `field.ResolveInitialValue()` to compare the submitted value with the field's server fill or default, not opening arguments or previous browser edits. If `field.ResolveInitialValue` is `nil` in a Builder dialog that edits a draft, defer the comparison until the parent form validates the field.

In new repeater items and action dialogs, a default counts only if both the value and the schema are fixed. In a dialog, load authorized values with `FillForm()`. Filament ignores field transformations for this comparison because they can read the user's opening arguments.

For a [custom file picker](upload-policies), implement `filament.UploadComponent` to declare its policy, which Filament also checks when resolving a dynamic schema.

### Saving images embedded in a field

If your field stores image IDs inside a document, like the [rich editor](rich-editor#attaching-images), return `policy.ForAttachments(canAttach)` from `UploadPolicy()`. This restricts a copy of the policy to image types. The `canAttach` callback takes a `*filament.Context` and returns `(bool, error)` to control new uploads. `ResolveExistingUsing()` must authorize every permanent ID, including IDs in a document the server filled.

In `ValidateState()`, check each ID with `ctx.CurrentUpload().Inspect(id, false)`. Modals allow existing images but reject temporary references. Return `true` from `ValidatesProtectedState()` to recheck protected values that are submitted. Never accept a path or preview URL from the document.

Implement `SaveFileAttachments(ctx *filament.Context, value any) (any, error)` to store each distinct temporary upload once and replace its references with the permanent ID in the submitted value. Filament calls this method after validation and `SubmitValue()`, before the field's `SubmitUsing()` callback, only when the form submits to a handler or saves through persistence. Validating a parent form for an action runs `SubmitValue()` but skips `SaveFileAttachments()`, leaving the draft's temporary references available for a later save.

### Converting the value

`FieldBase` gives the `Field` interface's other methods defaults that suit a field holding one value. You may implement them to hold or convert something else:

- `DefaultState()` returns the value the field starts with when the form fills none. `nil` by default.
- `FilledState()` converts loaded values and defaults after `FillUsing()`. It calls `BrowserState()` unless you override it, for example to convert a stored time to the user's time zone only when filling the form.
- `BrowserState()` converts a value a hook set, or an existing browser value, to the type the React component sends back, such as a number to the text a text input holds.
- `BrowserStateFormat() string` names a distinct browser state format. Fields sharing a state path must return the same format. The default is `""`.
- `ValidateBrowserState(ctx context.Context, path string, value any) error` can reject malformed browser input with a `*web.InputError` before conversion. This also checks the previous value before passing it to an update hook.
- `SubmittedState()` converts the cleaned value after `ValidateState()` and before additional validation rules, such as empty text to `nil`.
- `SubmitValue(ctx *filament.Context, value any) (any, error)` converts a scalar field's value after validation and before the field's `SubmitUsing()` callback. For example, a [boolean radio group](radio#setting-boolean-options) validates `"0"` and `"1"` and submits `false` and `true`, and a [select](select#using-typed-values) submits its chosen option's typed value.

Handle unvalidated values in `SubmittedState()`. When validating one repeater item, [`Distinct()`](repeater#distinct-state-validation) also calls it on the matching fields in other items without running their `ValidateState()` or `SubmitUsing()`.

Custom fields inherit [`StripCharacters()` and `Trim()`](text-input#stripping-characters). They apply to strings before `ValidateState()`, including defaults and values set in code. For a field holding a list, call `CleanState()` on each string item in `SubmittedState()`.

Use `HasStateCleanup()` to check whether either setting is configured without running its callbacks. For example, a numeric field can keep formatted text in `BrowserState()` until the server removes the formatting.

Make `BrowserState()` idempotent, since Filament also runs it on values already in that type.

### Supporting local repeater edits

By default, a custom field needs the server to [create or clone a repeater item](repeater#editing-items-without-a-request). Implement `LocalItemSupport() filament.LocalItemSupport` only if the browser can reuse your rendering for any item, and return the zero value for unsupported settings. Set `Component` to the receiver only when rendering needs no application callbacks or server-only data, which `filament.HasCallbacks()` checks without resolving your props.

For a scalar field, set `FixedDefault` to `true` only if `DefaultState()` and `FilledState()` produce a constant default without application callbacks, since Filament sends it to the browser even when the repeater is empty.

For a [collection field](#building-collection-fields) with custom defaults, override `LocalDefaultItemCount() (int, bool)`. The default, `0, true`, tells the browser to start the collection empty when it adds a surrounding item.

Return `count, true` for a fixed number of empty items the browser can create. Return `0, false` for a [simple collection](repeater#simple-repeaters-with-one-field) with a positive count, or when a callback, supplied values or `FillUsing()` requires the server to build the items.

If adding, cloning or deleting a sibling item changes how your field renders, return `true` from `DependsOnSiblingItems()`.

### Adding server methods

You may give the field methods its React component calls by implementing `Methods()`, which returns them by name. `NewMethod()` makes one that only reads, and `NewWriteMethod()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-server-methods) explains.

### Providing default modals

Implement `DefaultActions(ctx *filament.Context) (map[string]filament.Surface, error)` to provide [modals](../actions/modals) by name. Assert `var _ filament.HasDefaultActions = (*Rating)(nil)` to check the signature at compile time.

Return only fixed definitions when `ctx` is `nil` during startup. Filament resolves the modals again with the current form state when rendering the field and handling a modal request. An explicit `Surface()` with the same name takes precedence.

To embed a writing [action](../actions/overview) in the field, call `modal, available, err := action.GetActionFormModal(ctx)` with the same context. Propagate any error. When `available` is `false`, the action is hidden, disabled or unauthorized. When `available` is `true` and `modal` is `nil`, the action needs no dialog. Otherwise, return the modal under `action.GetKey()`.

An embedded action can use `Schema()` or `RequiresConfirmation(true)`. Use `action.HasActionSchema()` to distinguish a form from a confirmation dialog. You can't use `ValidateParentForm(true)` because the field owns the dialog.

### Linking existing records

To [load and save links to existing records](persistence#linking-existing-records) instead of mapping your field's name to a column, implement `Association() *filament.Association`. Return the `Association()` of a [relationship select](select#integrating-with-a-model-relationship) or [relationship checkbox list](checkbox-list#integrating-with-a-model-relationship) configured with `AuthorizeOptionUsing()`.

Delegate `Props()` to the same field for its options and selected labels, and `Methods()` for a select's server search.

If you provide your own `Association` for a `belongs_to_many` relationship, return the keys the user may manage from `LinkedKeys`. Return an empty slice for no links, or `nil` instead of a partial list if the field cannot edit the whole set. Filament checks again before syncing and leaves the links and pivot data untouched if `LinkedKeys` returns `nil`.

If your field lists every option it can save at once, as a checkbox list does, set `CanListOptions` to report whether they all fit. While it returns `false`, Filament disables the field with a message about the option limit and neither submits nor saves it, even when creating a record or in a form without persistence.

`AuthorizedKeys` runs inside the save transaction. Look up the submitted keys again, reject missing or unauthorized choices, and return the related records' own keys. Filament writes the links.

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

For a field with a schema per item, embed `filament.CollectionBase` instead of `filament.FieldBase`, as the [repeater](repeater) does. Initialize it with `filament.NewCollectionBase(field, "tasks", name)`. It adds `Schema()`, `Simple()`, `Columns()` and `Gap()`, whose layout applies inside each item.

In a write method, `items := field.Items(ctx)` returns a copy of the items with their keys, which you keep when reordering. To read an existing item's fields and subject, pass `field.ItemContext(ctx, key)` to a setting's `Resolve()`.

To add an item, check `field.ItemsFull(ctx, items)`, append a `filament.Item` whose `Key` comes from `items.NewKey()`, then call `field.SetItems(ctx, items)`.

To copy an item, use `field.CopyItem(ctx, item, items.NewKey())` for the new item. For an item with record identity, this clears the record selectors and gives nested items new keys.

If the field builds its own item schema, embed `filament.ItemsBase` instead, initialized with `filament.NewItemsBase(field, "tasks", name)`. It has the same item methods without the schema setters. Implement `ItemSchema() *filament.Prop[*filament.Schema]` on it, returning the address of a setting made with `filament.NewProp[*filament.Schema]()` from a schema or a callback. `nil` means a scalar field, and an empty schema still means a collection. The callback resolves inside each item with its values, subject, `ItemKey()` and zero-based `ItemIndex()`.

The form submits the items as a list without their keys. A collection holds at most `filament.DefaultMaxItemsForProcessing` items. You may change that using `MaxItemsForProcessing()`, such as in the field's constructor. Its callback doesn't receive the form's state, so the user can't raise the limit.

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

If `DefaultState()` builds a list of items, call `field.CheckDefaultItems(ctx, count)` before allocating it and return any error. It checks the lowest limit for the state path and the remaining form budget.

Each item renders as a `collection-item` with its key in the `item` prop. To use your own [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component), implement `ItemType() string` with its registered type, and return more props, other than `item`, from `ItemProps()`, where `ctx.Get()` reads the item's fields.

By default, [targeting an item](live-updates#rendering-only-some-components-again) refreshes only that item unless the collection comes from a schema callback. Return `true` from `ShouldRenderWithItem() bool` to always refresh the whole collection field instead.

A custom field must enforce its own copying rules on the server, since neither a browser item key nor a record selector grants access to a record.

If each item holds one field, use `Simple()` on `CollectionBase` or return the field's name from `SimpleItem()`, and the collection fills from and submits a flat list of that field's values, as a [simple repeater](repeater#simple-repeaters-with-one-field) does. A flat list can't carry record identity or map a relationship.

If the field fills from a value that isn't a list of items, convert it in `FilledItems()`, which runs after `FillUsing()` and when a hook sets a map or list with an entry that isn't an item. To submit a map instead of a list, return the names of the two fields that hold each item's key and value from `MapItem() (key, value string)`. `ctx.Get()` reads the items as `filament.Items`, and the field's `Rules()` read them by their keys, unless you convert them in `CallbackState(value any) any`.

To leave an item out of the submitted value, return `false` for it from `ShouldSubmitItem()`, as the [key-value field](key-value#key-value-validation) does for blank rows. It receives the values the item's fields submit.

## Shipping a custom field in a package

You may ship a custom field in its own module, for other apps to use. Put its React half in a `ui` directory beside the module's `go.mod`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the module's path in its Vite plugin's `packages` option. To add the field with resources and pages to chosen panels, bundle them in a [plugin](../panels/plugins).
