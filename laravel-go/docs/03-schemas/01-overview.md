---
title: Overview
---

## Introduction

A schema is a list of components that make up a page or part of another component:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	Schema([]filament.Component{
		filament.NewSection("Welcome").
			Schema([]filament.Component{
				filament.NewText("Choose a page from the navigation to get started."),
			}),
	})
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- Text shows a paragraph, with `NewText("...")`. Change it with `Content()`. It has the `Key()`, `Hidden()` and `Visible()` methods a section has.
- [Unordered lists](#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).
- [Infolist entries](../infolists/overview) display labelled, read-only values.

You may also build your own [custom components](custom-components).

<DynamicSetting language="go" methods="Content()" expressions="browser" />

## Mixing component types

Every component implements the `Component` interface, which `Schema()` methods accept. Use a `[]filament.Component` slice to mix component types without conversions:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("General").
	Schema([]filament.Component{
		filament.NewTextInput("site_name"),
		filament.NewSelect("country").
			Options([]filament.SelectOption{
				filament.NewSelectOption("gb", "United Kingdom"),
			}),
	})
```

## Setting columns

By default, components stack in one column. Call `Columns()` directly on a section, unordered list, form, repeater or custom container that embeds `ComponentBase`. `Columns(2)` places these fields side by side at viewport widths of 64rem and above, and stacks them on narrower screens:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Contact").
	Columns(2).
	Schema([]filament.Component{
		filament.NewTextInput("first_name"),
		filament.NewTextInput("last_name"),
	})
```

Columns and gaps apply only to immediate children. Nested schemas and named slots have their own layout. On a repeater, the schema arranges the fields inside each item, not the list of items. `Text` has no children and rejects `Columns()` and `Gap()`. Layout does not change component keys, state paths or subjects. Each form still owns its state and persistence independently.

You can also pass a `*Schema` with its own layout to `Schema()`. Use this approach for a page, which has no `Columns()` or `Gap()` methods:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("dashboard").
	Schema(filament.NewSchema([]filament.Component{
		filament.NewSection("Orders"),
		filament.NewSection("Customers"),
	}).
		Columns(2))
```

### Spanning columns at different widths

Use `filament.Columns` to set the column count at different breakpoints. Use `ColumnSpan()` on a component to choose how many of its parent's columns it occupies. In this contact form, the email field takes a full row from 48rem. From 80rem it takes two of the four columns, fitting alongside both name fields:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewForm("contact").
	ColumnSpanFull().
	Columns(filament.Columns{"md": 2, "xl": 4}).
	Gap(filament.GapCompact).
	Schema([]filament.Component{
		filament.NewTextInput("first_name"),
		filament.NewTextInput("last_name"),
		filament.NewTextInput("email").
			Email().
			ColumnSpan(filament.ColumnSpans{
				"md": {Full: true},
				"xl": {Count: 2},
			}),
	})
```

Both maps use minimum viewport widths: `default` (all widths), `sm` (40rem), `md` (48rem), `lg` (64rem), `xl` (80rem) and `2xl` (96rem). Counts and spans start at one and carry forward until the next breakpoint you set. Set an explicit `1` to return to one at a breakpoint. A span never exceeds the available columns.

`ColumnSpan(2)` applies from `lg`, just like `Columns(2)`. `ColumnSpanFull()` spans the full row at every width. Here it applies to the form itself, independently of the columns inside it. Custom components and fields get the same methods by embedding `ComponentBase` or `FieldBase`.

### Adjusting the gap between components

`Gap(filament.GapCompact)` halves the normal spacing between rows and columns. Use `filament.GapNone` to remove it or `filament.GapDefault` to restore it.

### Replacing layout settings

Setting `Columns()` or `Gap()` directly on a container overrides just that setting on its schema, whether you call it before or after `Schema()`. This also applies to schemas returned by callbacks. For example, `Columns(1)` on a section forces one column but keeps the gap its callback returns.

Calling the same method again replaces its previous value, including all breakpoints. `ColumnSpan(1)` clears any span, including `ColumnSpanFull()`. Empty maps, unknown breakpoints or gaps, and non-positive counts panic. For each `filament.ColumnSpans` entry, set either a positive `Count` or `Full: true`, never both.

Layout settings take fixed values, not callbacks or expressions. To vary the layout by request, [return a schema from a callback](#working-out-components-from-the-forms-state). Filament copies breakpoint maps when you set them and keeps the layout and component list a schema had when assigned or returned by a callback. Components themselves remain shared: configure them before serving requests, and do not mutate them from request callbacks.

## Coloring text

You may set a text's semantic color using `Color()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewText("Published").
	Color(filament.ColorSuccess)
```

Choose `filament.ColorGray` (the default), `filament.ColorPrimary`, `filament.ColorSuccess`, `filament.ColorInfo`, `filament.ColorWarning`, or `filament.ColorDanger`. Gray keeps the ordinary text color. The other colors use the theme's palettes, with shades for light and dark mode. Color changes presentation only; include meaningful text rather than conveying a status through color alone.

You may also choose a Tailwind CSS 4.1 palette, such as `filament.ColorIndigo` or `filament.ColorEmerald`. Use `filament.ColorGray` to reset the text to its default semantic color.

Invalid color names and unsupported sizes or weights fail rendering with an error that includes the rejected value. This also applies to values returned by callbacks or expressions.

<DynamicSetting language="go" methods="Color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewText("Publication status").
	Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning))
```

An application that overrides the theme's palettes must preserve readable contrast against its backgrounds. See the [shared UI text props](../../../ui/docs/02-pages-and-schemas.md#receiving-text-props) for the frontend contract.

### Using custom colors

[Define your color in your stylesheet](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces), then use its name as a `filament.Color` constant. You don't need to register it on the server:

```go
import "github.com/filamentphp/filament-laravel-go"

const ColorBrand filament.Color = "brand"

var plan = filament.NewText("Enterprise").
	Color(ColorBrand).
	Badge(true)
```

Use the same constant in expressions and callbacks returning `(filament.Color, error)`. The server checks that the resolved name matches `[a-z][a-z0-9-]*`, not that your stylesheet defines it. Check contrast in both modes: Filament preserves exact single or paired colors even when contrast is low.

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

Badges use the theme's badge typography unless you set `Size()` or `Weight()`. They display escaped text, not interactive controls or live announcements. Do not rely on a badge alone to announce a status change to screen reader users.

The `Badge()` setting defaults to `false`. Pass `false` to return to ordinary text.

<DynamicSetting language="go" methods="Badge()" expressions="browser" />

## Showing an unordered list

Use `UnorderedList` to show one bullet for each visible component in its `Schema()`. Use `Text` for plain, escaped strings. A section or a custom component with its own children still counts as one item:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewUnorderedList().
	Size(filament.TextSizeMd).
	Schema([]filament.Component{
		filament.NewText("Daily backups"),
		filament.NewText("Priority support").
			Size(filament.TextSizeLg),
	})
```

The list's `Size()` controls the bullets independently of each item's [text size](#sizing-and-weighting-text). It accepts the same sizes and defaults to the theme's body size.

<DynamicSetting language="go" methods="Size()" expressions="browser" />

To change the items with the request, pass a [callback to `Schema()`](#working-out-components-from-the-forms-state). Give each item a stable [key](#setting-component-keys), such as `Key("backups")`, so it keeps its identity when items move. The list shares the surrounding context and adds no form state or persistence of its own.

Put fields in `Schema()`. The [built-in list renderer](../../../ui/docs/02-pages-and-schemas.md#rendering-unordered-lists) doesn't display named slots, but the form can still validate and submit fields in them.

Filament omits the list if its schema is empty or you hide every item. To avoid empty list items, use [`Hidden()`](#hiding-components) on custom components instead of hiding their content in React.

Only include data the user may see. Give custom content meaningful text and accessible names for any controls.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

## Setting component keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components#adding-methods) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```go
import "github.com/filamentphp/filament-laravel-go"

// The text input's absolute key is `settings.billing.city`.
filament.NewForm("settings").
	Schema([]filament.Component{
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

## Nesting state

Keys and state paths are fixed configuration, not callbacks or expressions.

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```go
import "github.com/filamentphp/filament-laravel-go"

// The text input's state path is `address.city`.
filament.NewForm("settings").
	Schema([]filament.Component{
		filament.NewSection("Address").
			StatePath("address").
			Schema([]filament.Component{filament.NewTextInput("city")}),
	})
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `StatePath("address")`, the submit handler receives `{ "address": { "city": "York" } }`.

An [entry](../infolists/overview#sharing-a-subject-and-nesting-entries) named `city` inside the same section also reads `address.city` from an inherited map subject. Binding a subject on the section or its schema starts entry lookups at that subject's root without changing field paths.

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

A hidden component keeps its place in the schema. Filament skips its content and child-schema callbacks when rendering, and you can't call its methods while it's hidden.

By default, hidden fields don't submit. A [repeater](../forms/repeater) that opts in with `SubmittedWhenHidden(true)` is an exception: Filament resolves its item schemas even while hidden, including nested items. This lets server callbacks read the same protected values when filling, editing and submitting the form. A conditional opt-in also needs these values to evaluate the condition. Filament still withholds the hidden items from the browser.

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

The same `Schema()` method accepts a component slice or a callback. Use a callback to work out the components inside a section, unordered list or custom component from the form's state, such as different fields for each type of account:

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
			fields = append(fields, filament.NewTextInput("company_name").
				Required(true))
		}

		return fields, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once.

Return a `*Schema` instead of a slice to set columns or spacing along with its components, such as `return filament.NewSchema(fields).Columns(2), nil`. Sections, unordered lists and custom components accept slices, `*Schema` values, or callbacks returning either, never expressions.

Each `Schema()` call replaces the previous schema, not the [layout settings on the container](#replacing-layout-settings). Page and form schemas accept only fixed component slices or `*Schema` values; put a section inside them for request-dependent content.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

[Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item.

A field that appears uses its default only if it has no value to fill. When editing a [persisted record](../forms/persistence#mapping-allowed-attributes), Filament checks the stored attribute before using the default. A field that disappears leaves the form's state, validation and submission.

Filament can't check the components returned by a callback when the app starts, so two with the same key fail the request instead.
