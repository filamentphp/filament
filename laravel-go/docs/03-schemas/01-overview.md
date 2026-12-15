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
- [Text](primes) shows a paragraph.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components).

Schema components live in the `schemas` package; forms and fields live in the `forms` package. Every component implements `filament.Component`, so a `[]filament.Component` slice mixes them.

## Setting columns

Sections, unordered lists, forms, repeaters and custom components arrange their children in columns with `Columns()`. With `Columns(2)`, these fields sit side by side from 64rem wide and stack on narrower screens:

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

Nested schemas and named slots have their own layouts. On a repeater, `Columns()` arranges the fields inside each item, not the items.

To set a page's layout, or reuse one, set `Columns()` and `Gap()` on a `*filament.Schema`, such as `filament.NewSchema(components...).Columns(2)`, and pass it to `Content()` or `Schema()`. A schema doesn't add a key or state path, and it inherits its [subject](../forms/subjects) unless you set `Subject()` on it.

A setting on the component overrides the same setting on its `Schema`, so `Columns(1)` on a section forces one column but keeps the schema's gap.

### Spanning columns at different widths

To set how many columns a component spans in its parent, use `ColumnSpan()`. `Columns()` and `ColumnSpan()` also accept breakpoints, as `filament.Columns` and `filament.ColumnSpans`, so this form has one column by default, two from 48rem and four from 80rem:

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

`ColumnSpanFull()` spans every column at every width. You may also call these methods on the form itself to set its width in the schema around it.

The breakpoints are `default` for all widths, `sm` for 40rem, `md` for 48rem, `lg` for 64rem, `xl` for 80rem and `2xl` for 96rem, and each value applies until a larger breakpoint overrides it. A single number, such as `ColumnSpan(2)`, applies from `lg`, with one column below it.

Each call replaces the previous setting, including all its breakpoints. Each `filament.ColumnSpans` entry sets either `Count` or `Full`, not both.

### Adjusting the gap

To halve the spacing between components, use `Dense(true)`. To remove it, use `Gap(false)`.

Columns, spans and gaps take fixed values. To change them with the form's state, return a `*filament.Schema` from a [schema callback](#working-out-components-from-the-forms-state).

## Setting component keys

The browser uses a component's key to call its [methods](custom-components) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Its absolute key joins the keys of the keyed components around it and its own key with `.`:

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

Filament rejects two components with the same absolute key.

## Nesting state

A field's state path is where its value lives in its form's state. It's the field's name, after the state paths of the components around it:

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

The form's values, callbacks and validation errors all use state paths, so with `StatePath("address")` the submit handler receives `{"address": {"city": "York"}}`. Fields and forms have no `StatePath()` method.

The section also nests [read-only entries](../infolists/overview#sharing-a-subject-and-nesting-entries), so a `city` entry reads `address.city` from an inherited subject, even outside a form. If you bind a new subject on the section or its schema, the entry reads `city` from that subject instead.

Keys and state paths are independent of each other, and take fixed values, not callbacks or expressions.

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

Filament doesn't render a hidden component's content, and you can't call its methods while it's hidden.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

For example, to show a section only for companies:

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

To work out the components of a section, unordered list or custom component from the form's state, pass a callback to `Schema()`. It returns a slice or a `*filament.Schema`:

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

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes), and a field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item.
