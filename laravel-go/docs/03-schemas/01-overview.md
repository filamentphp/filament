---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component. Each component is sent to the browser as a node with a `type`, which selects the React component that renders it, that component's props, and the nodes of any components inside it:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewPage("dashboard").Schema([]filamentlaravel.Component{
	filamentlaravel.NewSection("Welcome").
		Schema([]filamentlaravel.Component{filamentlaravel.NewText("Choose a page from the navigation to get started.")}),
})
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- Text shows a paragraph, with `NewText("...")`. Its `Content()` method also takes a callback or an [expression](expressions), and it has the `Key()`, `Hidden()` and `Visible()` methods a section has.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components). Every component implements the `Component` interface, which `Schema()` methods accept.

## Keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components#adding-methods) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```go
import "github.com/filamentphp/filament-laravel-go"

// The text input's absolute key is `settings.billing.city`.
filamentlaravel.NewForm("settings").Schema([]filamentlaravel.Component{
	filamentlaravel.NewSection("Billing").
		Key("billing").
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("city")}),
})
```

- A form's key is the one you pass to `NewForm()`.
- A field's key is its name, unless you set another with `Key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so the panel reports them when the app starts.

## State paths

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```go
import "github.com/filamentphp/filament-laravel-go"

// The text input's state path is `address.city`.
filamentlaravel.NewForm("settings").Schema([]filamentlaravel.Component{
	filamentlaravel.NewSection("Address").
		StatePath("address").
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("city")}),
})
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `StatePath("address")`, the submit handler receives `{ "address": { "city": "York" } }`.

Keys and state paths are separate on purpose: a section can nest the state of its fields without changing their keys, or have a key without nesting their state.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```go
import "github.com/filamentphp/filament-laravel-go"

[]filamentlaravel.Component{
	filamentlaravel.NewTextInput("contact").
		Key("contact_email").
		Email().
		Visible(filamentlaravel.State("method").Eq("email")),
	filamentlaravel.NewSelect("contact").
		Key("contact_team").
		Options([]filamentlaravel.SelectOption{
			filamentlaravel.NewSelectOption("sales", "Sales"),
			filamentlaravel.NewSelectOption("support", "Support"),
		}).
		Visible(filamentlaravel.State("method").Eq("team")),
}
```

Each field runs its own hook. A field whose state path holds another's, such as `address` and `address.city`, is reported when the app starts.

## Hiding components

You may hide a section, text or a custom component using the `Hidden()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Advanced").
	Hidden(true)
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

The `Hidden()` method, and its opposite `Visible()`, also take a callback, which works out the value each time the form renders, submits or runs a method, or an [expression](expressions), which the browser follows as the user types:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Company").
	Visible(func(ctx *filamentlaravel.Context) (bool, error) {
		return ctx.String("billing_type") == "company", nil
	})
```

A custom component has the same methods by embedding [`ComponentBase`](custom-components#hiding-and-disabling-a-custom-component).

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../security/authorizing-users) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `Disabled()` method, which also takes a callback or an [expression](expressions):

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Billing").
	Disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

## Working out components from the form's state

The same `Schema()` method accepts a component slice or a callback. Use a callback to work out the components inside a section or custom component from the form's state, such as different fields for each type of account:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Billing").
	Key("billing").
	Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
		fields := []filamentlaravel.Component{
			filamentlaravel.NewSelect("billing_type").
				Options([]filamentlaravel.SelectOption{
					filamentlaravel.NewSelectOption("person", "Person"),
					filamentlaravel.NewSelectOption("company", "Company"),
				}).
				Live(true),
		}

		if ctx.String("billing_type") == "company" {
			fields = append(fields, filamentlaravel.NewTextInput("company_name").Required(true))
		}

		return fields, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once.

The last `Schema()` call replaces the previous configuration, including when you switch between slices and callbacks. Page, form and repeater schemas accept fixed component slices only; use a section inside them for request-dependent children.

A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.
