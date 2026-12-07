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
- Text shows a paragraph, with `NewText("...")`, or works it out each time the page renders with `WithContentUsing()`.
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
		WithVisibleUsing(func(ctx *filament.Context) (bool, error) {
			return ctx.String("method") == "email", nil
		}),
	filament.NewSelect("contact").
		WithKey("contact_team").
		WithOptions(filament.NewSelectOption("sales", "Sales"), filament.NewSelectOption("support", "Support")).
		WithVisibleUsing(func(ctx *filament.Context) (bool, error) {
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
	Hidden()
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

As well as a fixed value, `Hidden()` has a `WithHiddenUsing()` twin, and its opposite `WithVisibleUsing()`, which take a callback to work it out each time the form renders, submits or runs a method:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Company").
	WithVisibleUsing(func(ctx *filament.Context) (bool, error) {
		return ctx.String("billing_type") == "company", nil
	})
```

A custom component can be hidden by implementing [`Hideable`](custom-components#hiding-and-disabling-a-custom-component).

## Disabling components

You may disable every field inside a section using the `Disabled()` method, with its `WithDisabledUsing()` twin:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Billing").
	Disabled()
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`. A custom component can be disabled by implementing [`Disableable`](custom-components#hiding-and-disabling-a-custom-component).

> [!WARNING]
> The form's state comes from the browser, so when disabling protects values, decide from the request in `ctx`, such as the user's permissions, not from the form's state.

## Working out components from the form's state

You may work out the components inside a section from the form's state using the `WithSchemaUsing()` method, such as different fields for each type of account:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Billing").
	WithKey("billing").
	WithSchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
		fields := []filament.Component{
			filament.NewSelect("billing_type").
				WithOptions(filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")).
				Live(),
		}

		if ctx.String("billing_type") == "company" {
			fields = append(fields, filament.NewTextInput("company_name").Required())
		}

		return fields, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once. A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.

> [!WARNING]
> The values the callback reads come from the browser, so a user can make any of its branches appear, submit its fields and call their methods. Decide what the user may change from the request in `ctx`, never from the form's state alone.
