---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component. Each component is sent to the browser as a node with a `type`, which selects the React component that renders it, that component's props, and the nodes of any components inside it:

```go
import "github.com/filamentphp/filament-go"

filament.NewPage("dashboard").WithSchema(
	filament.NewSection("Welcome").
		WithSchema(filament.NewText("Choose a page from the navigation to get started.")),
)
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- Text shows a paragraph, with `NewText("...")`. Its `Content()` method also takes a callback or a [condition](#working-out-settings-from-the-forms-state).
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components). Every component implements the `Component` interface, which `WithSchema()` methods accept.

## Keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components#adding-methods) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```go
import "github.com/filamentphp/filament-go"

// The text input's absolute key is `settings.billing.city`.
filament.NewForm("settings").WithSchema(
	filament.NewSection("Billing").
		WithKey("billing").
		WithSchema(filament.NewTextInput("city")),
)
```

- A form's key is the one you pass to `NewForm()`.
- A field's key is its name, unless you set another with `WithKey()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so the panel reports them when the app starts.

## State paths

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```go
import "github.com/filamentphp/filament-go"

// The text input's state path is `address.city`.
filament.NewForm("settings").WithSchema(
	filament.NewSection("Address").
		WithStatePath("address").
		WithSchema(filament.NewTextInput("city")),
)
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `WithStatePath("address")`, the submit handler receives `{ "address": { "city": "York" } }`.

Keys and state paths are separate on purpose: a section can nest the state of its fields without changing their keys, or have a key without nesting their state.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```go
import "github.com/filamentphp/filament-go"

[]filament.Component{
	filament.NewTextInput("contact").
		WithKey("contact_email").
		Email().
		Visible(func(ctx *filament.Context) (bool, error) {
			return ctx.String("method") == "email", nil
		}),
	filament.NewSelect("contact").
		WithKey("contact_team").
		Options([]filament.SelectOption{filament.NewSelectOption("sales", "Sales"), filament.NewSelectOption("support", "Support")}).
		Visible(func(ctx *filament.Context) (bool, error) {
			return ctx.String("method") == "team", nil
		}),
}
```

Each field runs its own hook. A field whose state path holds another's, such as `address` and `address.city`, is reported when the app starts.

## Hiding components

You may hide a section using the `Hidden()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Advanced").
	Hidden(true)
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

The `Hidden()` method, and its opposite `Visible()`, also take a callback, which works out the value each time the form renders, submits or runs a method, or a [condition](#working-out-settings-from-the-forms-state), which the browser follows as the user types:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Company").
	Visible(func(ctx *filament.Context) (bool, error) {
		return ctx.String("billing_type") == "company", nil
	})
```

A custom component can be hidden by implementing [`Hideable`](custom-components#hiding-and-disabling-a-custom-component).

## Disabling components

You may disable every field inside a section using the `Disabled()` method, which also takes a callback or a [condition](#working-out-settings-from-the-forms-state):

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Billing").
	Disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`. A custom component can be disabled by implementing [`Disableable`](custom-components#hiding-and-disabling-a-custom-component).

> [!WARNING]
> The form's state comes from the browser, so when disabling protects values, decide from the request in a callback's `ctx`, such as the user's permissions, not from the form's state or a condition.

## Working out settings from the form's state

Each setting's method takes one of three forms:

- A fixed value, such as `Label("Full name")` or `Required(true)`.
- A callback, `func(ctx *filament.Context) (T, error)`, which the server runs each time the form renders, validates and submits. It reads the request and the form's state through the [`Context`](../forms/overview#field-callbacks).
- A condition, a `filament.Expr[T]` built from the form's state, which both the server and the browser evaluate.

The browser follows a condition as the user types, without a request, and the server applies the same rule each time it renders, validates and submits, so the two agree. Here the contact field's label, input type and requirement follow the "Contact by" select, and the "Agency" section shows once the agency is filled in:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Contact").WithSchema(
	filament.NewSelect("contact_by").
		Label("Contact by").
		Options([]filament.SelectOption{
			filament.NewSelectOption("email", "Email"),
			filament.NewSelectOption("phone", "Phone"),
		}).
		Default("email"),
	filament.NewTextInput("contact").
		Label(filament.When(filament.State("contact_by").Eq("phone"), "Phone number", "Email address")).
		InputType(filament.Switch(filament.State("contact_by"), filament.InputTypeEmail,
			filament.Case("phone", filament.InputTypeTel))).
		Required(filament.State("contact_by").Filled()),
	filament.NewTextInput("agency").
		HelperText("Fill in to add its contact."),
	filament.NewSection("Agency").
		Visible(filament.State("agency").Filled()).
		WithSchema(filament.NewTextInput("agency_contact").Required(true)),
)
```

None of these fields needs to be [live](../forms/live-updates): the browser updates the label, the input type, the required marker and the section on its own, and the server validates `agency_contact` only while the section is visible.

Use a condition when the setting depends only on the form's values. Use a callback when it needs anything else, such as the request, the user's permissions, the database or the time, and make the fields it reads [`Live()`](../forms/live-updates) so the form renders again when they change.

A condition reads only the form's state and the values written into it. You may write in a value the server worked out, such as one a [`SchemaUsing()`](#working-out-components-from-the-forms-state) callback read from the request, with `filament.Value()`.

> [!WARNING]
> A component that a condition hides is still sent to the browser, with its props and the components inside it, since the browser needs them to show it again. Hide what the user mustn't see with a callback, which leaves it out of the page. The form's state comes from the browser, so never protect a value with a condition: decide from the request in a callback's `ctx`.

### Building conditions

You may read a value from the form's state with `filament.State()`, passing a state path relative to the component's container, as `ctx.Get()` reads it: each leading `../` leaves one level, such as a [repeater](../forms/repeater) item, and a leading `/` starts from the form. `filament.Value()` is a fixed value, which must encode to JSON. A repeater's value reads as the list of its item keys.

Read fields' values with `filament.State()`. A path that holds no field, such as the state path of a section around some fields, reads as an object on the server but as `null` in the browser, which keeps each field's value on its own.

Each of these compares a value and returns a `filament.Expr[bool]`:

- `Eq(value)` holds when the value is the same JSON, without converting between types, so `"1"` doesn't equal `1`. Numbers compare by value, so `1` equals `1.0`.
- `EqState(path)` holds when the value equals the one at another state path.
- `OneOf(values...)` holds when the value equals one of them, or, for a list, such as a multiple select's, when it holds one of them.
- `Gt(number)` and `Lt(number)` hold when the value is a number greater or less than `number`, or text written as one, such as a text input's `"12.5"`. Anything else is never greater or less.
- `Filled()` holds when the value isn't blank, and `Blank()` when it is. `null`, text of only whitespace, and an empty list or object are blank, as for a required field.
- `IsTrue()` holds when the value is `true`.

You may combine conditions with `Not()`, `filament.All()`, which holds when every condition does, and `filament.Any()`, which holds when at least one does:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("vat_number").
	Visible(filament.All(
		filament.State("billing_type").Eq("company"),
		filament.State("country").OneOf("fr", "gb").Not(),
	))
```

You may work out a value other than a `bool` with `filament.When()`, which returns its second argument while the condition holds and its third otherwise, or `filament.Switch()`, which returns the value of the first `filament.Case()` whose value the subject equals, as `Eq()` compares them, or the default it takes after the subject:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("contact").
	Placeholder(filament.Switch(filament.State("contact_by"), "",
		filament.Case("email", "you@example.com"),
		filament.Case("phone", "+44 20 7946 0000"),
	))
```

### Where conditions are followed

The browser follows conditions on the settings a component sends it, as the user types: a field's label, helper text, and whether it's required, disabled or hidden, a section's heading and description and whether it's hidden or disabled, a text's content, a [text input](../forms/text-input)'s type, placeholder, prefix, suffix and maximum length, a [select](../forms/select)'s options, placeholder and whether it's searchable or multiple, a [repeater](../forms/repeater)'s add button label, and the props of a [custom field](../forms/custom-fields#adding-settings).

Settings that only the server reads evaluate a condition on the server only, each time it needs them, from the state it has: a field's default value, whether a field is submitted, also while it's hidden or disabled, a repeater's and a form's maximum number of items, a form's submit button label, and the keys a field [renders again](../forms/live-updates#rendering-only-some-components-again).

> [!WARNING]
> A [form](../forms/overview) inside a section that a condition disables doesn't follow that condition in the browser, since its fields only read its own values. The server still disables it, and refuses its submit, so the user sees the change once the page renders again. Disable it with a callback, or put the condition on the inner form's fields.

## Working out components from the form's state

You may work out the components inside a section from the form's state using the `SchemaUsing()` method, such as different fields for each type of account:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Billing").
	WithKey("billing").
	SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
		fields := []filament.Component{
			filament.NewSelect("billing_type").
				Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).
				Live(true),
		}

		if ctx.String("billing_type") == "company" {
			fields = append(fields, filament.NewTextInput("company_name").Required(true))
		}

		return fields, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once. A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.

> [!WARNING]
> The values the callback reads come from the browser, so a user can make any of its branches appear, submit its fields and call their methods. Decide what the user may change from the request in `ctx`, never from the form's state alone.
