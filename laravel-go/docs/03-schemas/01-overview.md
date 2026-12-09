---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component. Each component is sent to the browser as a node with a `type`, which selects the React component that renders it, that component's props, and the nodes of any components inside it:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").Schema([]filament.Component{
	filament.NewSection("Welcome").
		Schema([]filament.Component{filament.NewText("Choose a page from the navigation to get started.")}),
})
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- Text shows a paragraph, with `NewText("...")`. Change it with `Content()`. It has the `Key()`, `Hidden()` and `Visible()` methods a section has.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

<DynamicSetting language="go" methods="Content()" expressions="browser" />

## Mixing component types

Every component implements the `Component` interface, which `Schema()` methods accept. Use a `[]filament.Component` slice to mix component types without conversions:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("General").
	Schema([]filament.Component{
		filament.NewTextInput("site_name"),
		filament.NewSelect("country").Options([]filament.SelectOption{
			filament.NewSelectOption("gb", "United Kingdom"),
		}),
	})
```

## Setting columns

Pass a `*Schema` to any `Schema()` method to configure its presentation. `NewSchema()` takes a component slice, and `Columns()` takes a positive integer, defaulting to one:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Contact").
	Schema(filament.NewSchema([]filament.Component{
		filament.NewTextInput("first_name"),
		filament.NewTextInput("last_name"),
	}).Columns(2))
```

Columns apply at viewport widths of 64rem and above; narrower screens use one column. Component slices remain shorthand for a one-column schema. Columns arrange immediate children; nested schemas configure their layout independently. On a repeater, columns arrange the fields inside each item, not the list of items. `Columns()` panics for zero or negative counts.

A `Schema` is reusable configuration. Assigning it snapshots its columns and component slice, so later calls to `Components()` or `Columns()` don't change earlier assignments. Resolving a callback snapshots its returned configuration too. Components themselves are shared, not cloned. Configure them before serving requests, and don't mutate shared configuration from request callbacks.

A `Schema` doesn't introduce a key, state path, subject, execution boundary or persistence scope. Each form still owns its state and persistence independently.

## Coloring text

You may set a text's semantic color using `Color()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewText("Published").
	Color(filament.ColorSuccess)
```

Choose `filament.ColorGray` (the default), `filament.ColorPrimary`, `filament.ColorSuccess`, `filament.ColorInfo`, `filament.ColorWarning`, or `filament.ColorDanger`. Gray keeps the ordinary text color. The other colors use the theme's palettes, with shades for light and dark mode. Color changes presentation only; include meaningful text rather than conveying a status through color alone.

Unsupported color, size or weight values fail rendering with an error that includes the rejected value. This also applies to values returned by callbacks or expressions.

<DynamicSetting language="go" methods="Color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewText("Publication status").
	Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning))
```

An application that overrides the theme's palettes must preserve readable contrast against its backgrounds. See the [shared UI text props](../../../ui/docs/02-pages-and-schemas.md#receiving-text-props) for the frontend contract.

You may also register custom singles, light/dark pairs and palettes on a page. Select the registration's `Color()` through the same setter; see [registering colors](../../../ui/docs/06-colors.md) for the typed API, stylesheet variables and contrast boundaries.

## Sizing and weighting text

You may set the font size and weight independently:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewText("Publication summary").
	Size(filament.TextSizeLg).
	Weight(filament.TextWeightSemibold)
```

Sizes are `filament.TextSizeXs`, `TextSizeSm`, `TextSizeMd`, `TextSizeLg`, and `TextSizeXl`. Weights are `filament.TextWeightNormal`, `TextWeightMedium`, `TextWeightSemibold`, and `TextWeightBold`. Without an explicit size or weight, ordinary text uses the theme's body size and normal weight, while badges use its caption size and medium weight.

<DynamicSetting language="go" methods="Size() Weight()" expressions="browser" />

## Showing text as a badge

You may present text as a noninteractive badge:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewText("Published").
	Color(filament.ColorSuccess).
	Badge(true)
```

The badge uses the shared badge typography unless you set `Size()` or `Weight()` explicitly. Gray badges use the theme's neutral badge colors. A badge is not a button or link, adds no keyboard stop, and does not announce updates as a live region. Content remains escaped text. Use an action when the user needs to do something.

The `Badge()` setting defaults to `false`. Pass `false` to return to ordinary text.

<DynamicSetting language="go" methods="Badge()" expressions="browser" />

## Keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components#adding-methods) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```go
import "github.com/filamentphp/filament-laravel-go"

// The text input's absolute key is `settings.billing.city`.
filament.NewForm("settings").Schema([]filament.Component{
	filament.NewSection("Billing").
		Key("billing").
		Schema([]filament.Component{filament.NewTextInput("city")}),
})
```

- A form's key is the one you pass to `NewForm()`.
- A field's key is its name, unless you set another with `Key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so the panel reports them when the app starts.

## State paths

Keys and state paths are fixed configuration, not callbacks or expressions.

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```go
import "github.com/filamentphp/filament-laravel-go"

// The text input's state path is `address.city`.
filament.NewForm("settings").Schema([]filament.Component{
	filament.NewSection("Address").
		StatePath("address").
		Schema([]filament.Component{filament.NewTextInput("city")}),
})
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `StatePath("address")`, the submit handler receives `{ "address": { "city": "York" } }`.

Keys and state paths are separate on purpose: a section can nest the state of its fields without changing their keys, or have a key without nesting their state.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```go
import "github.com/filamentphp/filament-laravel-go"

[]filament.Component{
	filament.NewTextInput("contact").
		Key("contact_email").
		Email().
		Visible(filament.State("method").Is("email")),
	filament.NewSelect("contact").
		Key("contact_team").
		Options([]filament.SelectOption{
			filament.NewSelectOption("sales", "Sales"),
			filament.NewSelectOption("support", "Support"),
		}).
		Visible(filament.State("method").Is("team")),
}
```

Each field runs its own hook. A field whose state path holds another's, such as `address` and `address.city`, is reported when the app starts.

## Hiding components

You may hide a section, text or a custom component using the `Hidden()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Advanced").
	Hidden(true)
```

A hidden component and everything inside it don't render: their fields aren't validated or submitted, and their methods can't be called. It keeps its place, so it shows there again when it stops being hidden.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

For example, choose visibility from the current account type:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Company").
	Visible(func(ctx *filament.Context) (bool, error) {
		return ctx.String("billing_type") == "company", nil
	})
```

A custom component has the same methods by embedding [`ComponentBase`](custom-components#hiding-and-disabling-a-custom-component).

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../security/authorizing-users) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `Disabled()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Billing").
	Disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="go" methods="Disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a callback on the outer section.

## Working out components from the form's state

The same `Schema()` method accepts a component slice or a callback. Use a callback to work out the components inside a section or custom component from the form's state, such as different fields for each type of account:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Billing").
	Key("billing").
	Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		fields := []filament.Component{
			filament.NewSelect("billing_type").
				Options([]filament.SelectOption{
					filament.NewSelectOption("person", "Person"),
					filament.NewSelectOption("company", "Company"),
				}).
				Live(true),
		}

		if ctx.String("billing_type") == "company" {
			fields = append(fields, filament.NewTextInput("company_name").Required(true))
		}

		return fields, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once.

Return a `*Schema` instead of a slice to set columns along with its components, such as `return filament.NewSchema(fields).Columns(2), nil`. Section and custom-component schemas accept slices, `*Schema` values, or callbacks returning either, never expressions.

The last `Schema()` call replaces the previous configuration, including when you switch between fixed components and callbacks. Replaced callbacks never run. Page and form schemas accept fixed component slices or `*Schema` values only; use a section inside them for request-dependent children. Callbacks aren't run during startup checks.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

This support applies to sections and custom components. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item. Page and form schemas stay fixed.

A field that appears starts with its default, and one that disappears leaves the form's state, validation and submission. The components it returns can't be checked when the app starts, so two with the same key fail the request instead.
