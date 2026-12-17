---
title: Layouts
---

## Introduction

Schemas arrange their components in a responsive grid. You may set the [columns](#grid-system) of a component, how many columns each child [spans](#grid-column-spans), and the [spacing](#controlling-spacing-between-components) between them.

## Grouping fields in a fieldset

Use `Fieldset` to group components under a legend. Fieldsets have a border and [two columns](#grid-system) from 64rem wide by default, with one column on narrower screens:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFieldset("Contact details").
	Schema([]filament.Component{
		forms.NewTextInput("name"),
		forms.NewTextInput("email").
			Email(),
	})
```

The legend names the group for screen readers. Each field keeps its own label and validation messages. Keep a meaningful legend when the group needs an accessible name.

Use `Label()` to replace the legend, or pass an empty string to remove it. `Columns()` updates only the breakpoints you set, retaining the default two columns at `lg` unless you override it.

<DynamicSetting language="go" methods="Label() Contained()" expressions="browser" />

### Removing the border from a fieldset

Use `Contained(false)` to remove the border while keeping the semantic link between the legend and its components:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFieldset("Address").
	Contained(false).
	Columns(1).
	Schema([]filament.Component{
		forms.NewTextInput("city"),
	})
```

### Nesting fieldsets and state

Fieldsets accept nested layouts, fields and entries through `Schema()`, including a [schema callback](overview#working-out-components-from-the-forms-state). Use `StatePath()` to [group child field values](overview#nesting-state), or configure an owned singular [relationship](../forms/persistence#saving-owned-relationships) through the inherited `Relationship()` methods.

A fieldset does not submit a value of its own or save data automatically. Its child fields follow the form's normal validation, visibility, disabled and submission rules; entries display state without submitting it.

## Centering a schema

Use `Center` to center a schema horizontally and vertically in the available space. By default, the schema uses the available width. You may limit it with `MaxWidth()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCenter().
	MaxWidth(filament.WidthLarge).
	Schema([]filament.Component{
		schemas.NewSection("Project brief").
			Schema([]string{"Describe the goals of your project."}),
	})
```

<DynamicSetting language="go" methods="MaxWidth()" expressions="browser" />

Use `WithoutMaxWidth()` to remove the limit. To align components in a row instead, use `filament.Center()`.

## Adding a simple header

Use `SimpleHeader` for a centered page heading. You may add a text logo above it with `Logo()` and components below it with `Schema()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSimpleHeader("Welcome back").
	Logo("Workspace").
	Schema([]filament.Component{
		schemas.NewText("Sign in to view your projects."),
	})
```

<DynamicSetting language="go" methods="Heading() Logo()" expressions="browser" />

Use `WithoutLogo()` to remove the logo from an existing header.

## Grid system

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

### Grid column spans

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

`ColumnSpanFull()` spans every column by default. You may also call these methods on the form itself to set its width in the schema around it.

The breakpoints are `default` for all widths, `sm` for 40rem, `md` for 48rem, `lg` for 64rem, `xl` for 80rem and `2xl` for 96rem, and each value applies until a larger breakpoint overrides it. A single number, such as `ColumnSpan(2)`, applies from `lg`, with one column below it.

Each `filament.ColumnSpans` entry sets either `Count` or `Full`, not both.

Repeated calls on the same component or schema update only the breakpoints you set. `Columns(2)` sets `lg`, while `ColumnSpan(2)` sets `default` to one and `lg` to two.

`ColumnSpanFull()` only changes `default`. For example, `.ColumnSpan(2).ColumnSpanFull()` spans the whole row below `lg` and two columns from `lg`.

## Controlling spacing between components

To halve the spacing between components, use `Dense(true)`. To remove it, use `Gap(false)`.

Columns, spans and gaps take fixed values. To change them with the form's state, return a `*filament.Schema` from a [schema callback](overview#working-out-components-from-the-forms-state).
