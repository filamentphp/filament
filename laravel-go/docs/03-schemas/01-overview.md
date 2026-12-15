---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("dashboard").
	Content([]filament.Component{
		schemas.NewSection("Welcome").
			Schema([]filament.Component{
				schemas.NewText("Choose a page from the navigation to get started."),
			}),
	})
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph, with `schemas.NewText("...")`. Change it with `Content()`. It has the `Key()`, `Hidden()` and `Visible()` methods a section has.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

Schema components live in the `schemas` package; forms and fields live in the `forms` package. Every component implements `filament.Component`, so a `[]filament.Component` slice mixes them.

## Setting columns

Call `Columns()` and `Gap()` on a section, unordered list, form, repeater or custom component to arrange its immediate children. For example, `Columns(2)` puts these fields side by side at viewport widths of 64rem and above. On narrower screens they stack in one column:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Address").
	Columns(2).
	Dense(true).
	Schema([]filament.Component{
		forms.NewTextInput("city"),
		forms.NewTextInput("country"),
	})
```

Each schema starts with one column and the usual spacing. Nested schemas and named slots have independent layouts. On a repeater, these methods arrange the fields inside each item, not the list of items. `schemas.Text` panics on a child layout, and fields such as `forms.TextInput` and `forms.Select` have no layout methods.

You can also set `Columns()` and `Gap()` on a `*filament.Schema` and pass it to `Schema()`, such as `filament.NewSchema(components...).Columns(2)`. Use this approach for a page's layout or to reuse a layout. A schema doesn't add a key or state path. It inherits its [subject](../forms/subjects) unless you set `Subject()` on it. Each form still owns its state and persistence independently.

Each setting on the component overrides only the matching setting on the `Schema`, even if you call `Schema()` later or return the `Schema` from a callback. For example, calling `Columns(1)` on a section forces one column but keeps the schema's gap. The last call to each method wins.

### Spanning columns at different widths

Use `ColumnSpan()` on a component to set how many columns it occupies in its parent schema. You can set both counts and spans at specific breakpoints, with `filament.Columns` and `filament.ColumnSpans`. This contact form has one column by default, two from 48rem and four from 80rem:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("contact").
	Columns(filament.Columns{"md": 2, "xl": 4}).
	Dense(true).
	Schema([]filament.Component{
		forms.NewTextInput("first_name"),
		forms.NewTextInput("last_name"),
		forms.NewTextInput("email").
			Email().
			ColumnSpan(filament.ColumnSpans{
				"md": {Full: true},
				"xl": {Count: 2},
			}),
		forms.NewTextInput("street_address").
			ColumnSpanFull(),
	})
```

At `md` the email field fills its own row. At `xl` it shares a row with both names. `ColumnSpanFull()` gives the street address a full row at every width. You can also call these methods on the form itself to set its width in the surrounding schema.

Each setting starts at one and applies from the specified viewport width until you override it at a larger breakpoint. Use `default` for all widths, `sm` for 40rem, `md` for 48rem, `lg` for 64rem, `xl` for 80rem or `2xl` for 96rem. A single number, such as `ColumnSpan(2)`, applies from `lg`. A component never spans more columns than its parent has.

Each call replaces the previous setting, including all its breakpoints. Use `Columns(1)` or `ColumnSpan(1)` to reset it, or specify one at a breakpoint to switch back to a single column from that width. Both methods panic on zero counts and empty breakpoint maps, and each `filament.ColumnSpans` entry sets either `Count` or `Full`, not both.

### Adjusting the gap

Use `Dense(true)` to halve the usual spacing between rows and columns, or `Gap(false)` to remove it. `Dense(false)` and `Gap(true)` undo them. The gap applies even in a single column.

Columns, spans and gaps take fixed values. To change the layout with form state, return a `*filament.Schema` from a [schema callback](#working-out-components-from-the-forms-state).

## Setting component keys

A component's key addresses it on its page: the browser uses it to call the component's [methods](custom-components) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Keys nest. A component's absolute key is the keys of the keyed components around it, each followed by a `.`, and then its own:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// The text input's absolute key is `settings.billing.city`.
forms.NewForm("settings").
	Schema([]filament.Component{
		schemas.NewSection("Billing").
			Key("billing").
			Schema([]filament.Component{
				forms.NewTextInput("city"),
			}),
	})
```

- A form's key is the one you pass to `forms.NewForm()`.
- A field's key is its name, unless you set another with `Key()`.
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Two components with the same absolute key couldn't be told apart, so Filament rejects them.

## Nesting state

A field's state path says where its value lives in its form's state. It's the field's name, after the state paths of the components around it, and starts again at each form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// The text input's state path is `address.city`.
forms.NewForm("settings").
	Schema([]filament.Component{
		schemas.NewSection("Address").
			StatePath("address").
			Schema([]filament.Component{
				forms.NewTextInput("city"),
			}),
	})
```

The form's values, the values your submit handler receives, the values your callbacks read, and the validation errors all use state paths. With `StatePath("address")`, the submit handler receives `{"address": {"city": "York"}}`. A field's state path is its name, so fields and forms have no `StatePath()` method.

The same section also nests [read-only entries](../infolists/overview#sharing-a-subject-and-nesting-entries). A `city` entry reads `address.city` from an inherited subject, even outside a form. Binding a new subject on the section or its schema makes the entry read `city` from that subject instead, without changing the field's path.

A section can nest its fields' state without changing their keys, or have a key without nesting their state. Keys and state paths take fixed values, not callbacks or expressions.

### Sharing a state path between fields

Two fields may share a state path when their keys differ, such as variants of a field shown one at a time:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

[]filament.Component{
	forms.NewTextInput("contact").
		Key("contact_email").
		Email().
		Visible(filament.State("method").Is("email")),
	forms.NewSelect("contact").
		Key("contact_team").
		Options([]forms.SelectOption{
			forms.NewSelectOption("sales", "Sales"),
			forms.NewSelectOption("support", "Support"),
		}).
		Visible(filament.State("method").Is("team")),
}
```

Each field runs its own hook.

## Hiding components

You may hide a section, text or a custom component using the `Hidden()` method:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Advanced").
	Hidden(true)
```

A hidden component keeps its place in the schema. Filament doesn't render its content, and you can't call its methods while it's hidden.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

For example, choose visibility from the current account type:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Company").
	Visible(func(ctx *filament.Context) (bool, error) {
		return ctx.String("billing_type") == "company", nil
	})
```

A custom component has the same methods by embedding `filament.ComponentBase`, as the [custom components documentation](custom-components) explains.

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../security/authorizing-users) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `Disabled()` method:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Billing").
	Disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="go" methods="Disabled()" expressions="browser" />

## Working out components from the form's state

The same `Schema()` method on a section, unordered list or custom component accepts a slice, a `*filament.Schema`, or a callback that returns either. It doesn't accept expressions. Use a callback to work out the components from the form's state, such as different fields for each type of account:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
	Key("billing").
	Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		components := []filament.Component{
			forms.NewSelect("billing_type").
				Options([]forms.SelectOption{
					forms.NewSelectOption("person", "Person"),
					forms.NewSelectOption("company", "Company"),
				}).
				Live(true),
		}

		if ctx.String("billing_type") == "company" {
			components = append(components, forms.NewTextInput("company_name").
				Required(true))
		}

		return components, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once.

To vary the [layout](#setting-columns) with the form's state, return a `*filament.Schema` instead of the slice. Leave the setting you want to vary off the section itself.

Page and form schemas take fixed components only, so put a section inside them for components that change.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes). A field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item.
