---
title: Layouts
---

## Introduction

Schemas arrange their components in a responsive grid. You may set the [columns](#grid-system) of a component, how many columns each child [spans](#grid-column-spans), and the [spacing](#controlling-spacing-between-components) between them.

## Arranging content with flex

Use `Flex` to arrange ordinary schema components in a row. Children grow to share the available space by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFlex([]filament.Component{
	forms.NewTextInput("name"),
	forms.NewTextInput("email"),
}).
	From(filament.BreakpointMd).
	AlignBetween().
	VerticallyAlignCenter()
```

`From()` stacks children below the chosen breakpoint and arranges them in a row from that width. It accepts `filament.BreakpointDefault`, `BreakpointSm` (40rem), `BreakpointMd` (48rem), `BreakpointLg` (64rem), `BreakpointXl` (80rem) and `BreakpointTwoXl` (96rem). `WithoutFrom()` restores `BreakpointDefault`, a row at every width.

Callbacks return `filament.Breakpoint`, and browser expressions use `Expression[filament.Breakpoint]`. Use the named constants for fixed values and expression results. Values converted with `filament.Breakpoint(value)` are still checked when rendered, including unused expression branches.

<DynamicSetting language="go" methods="From()" expressions="browser" />

Flex accepts a `*filament.Schema` or a schema callback, and reuses `Gap(false)` and `Dense(true)` for spacing. Its immediate children do not use grid columns or spans; each child's own schema may still use a grid.

`Flex` never creates a form. Child state paths, visibility, validation and server methods work as they do in other layouts.

### Aligning flex children

Children follow schema order in both reading directions. If the row contains only actions, define the primary action first. Filament reverses the row when you align it to the end, so the primary action stays at the outer edge.

Use `Alignment()` with a `filament.Alignment`, or the shortcuts `AlignStart()`, `AlignCenter()`, `AlignEnd()`, `AlignBetween()`, `AlignJustify()`, `AlignLeft()` and `AlignRight()`. Use `VerticalAlignment()` with a `filament.VerticalAlignment`, or `VerticallyAlignStart()`, `VerticallyAlignCenter()` and `VerticallyAlignEnd()`.

Both default to `start`. `AlignStart()` and `VerticallyAlignStart()` restore those defaults, replacing any earlier callback or expression.

`Left` aliases `Start`, `Right` aliases `End`, and `Justify` aliases `Between`. Alignments apply while the layout is horizontal; stacked children use the available width.

<DynamicSetting language="go" methods="Alignment() VerticalAlignment()" expressions="browser" />

### Preventing a child from growing

Use `Grow(false)` on a child to keep its intrinsic width instead of sharing the available space:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFlex([]filament.Component{
	forms.NewTextInput("name"),
	schemas.NewText("Required for invitations").
		Grow(false),
})
```

Actions and action groups keep their natural width by default; use `Grow(true)` to let one share the available space.

`Grow()` is available on fields, entries, forms, actions and custom components using the shared bases. `Grow(true)` enables growth explicitly; `WithoutGrow()` removes the override and restores the parent's default. Growth does not change grid column spans outside a flex layout.

<DynamicSetting language="go" methods="Grow()" expressions="browser" />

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

## Grouping fields in a fieldset

Use `Fieldset` to group related components under a legend. It has a border and two columns from 64rem wide by default. You may set a different grid with `Columns()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFieldset("Address").
	Columns(filament.Columns{"default": 1, "md": 2}).
	Schema([]filament.Component{
		forms.NewTextInput("city"),
		forms.NewTextInput("country"),
	})
```

The legend names the group for screen readers. Each field keeps its own label and validation messages. A fieldset may contain fields, read-only entries and nested layouts, and does not submit or save data on its own.

You may replace the legend with `Label()`, or remove it with `Label("")`. Keep a meaningful legend when the group needs an accessible name. `Columns()` updates only the breakpoints you set, retaining the default two columns at `lg` unless you override it.

<DynamicSetting language="go" methods="Label()" expressions="browser" />

### Using HTML in the legend

You may pass an `HTMLString` to `NewFieldset()` or `Label()` for an HTML legend. Filament sanitizes it to inline formatting before rendering:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFieldset(filament.HTMLString("<strong>Billing</strong> address")).
	Schema([]filament.Component{
		forms.NewTextInput("city"),
		forms.NewTextInput("country"),
	})
```

### Hiding the legend

Use `HiddenLabel(true)` to visually hide the legend while keeping the group's accessible name:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFieldset("Address").
	HiddenLabel(true).
	Schema([]filament.Component{
		forms.NewTextInput("city"),
		forms.NewTextInput("country"),
	})
```

Use `HiddenLabel(false)` to show it again. Removing the legend with `Label("")` also removes its accessible name.

Links in a hidden legend render as text so they cannot receive focus.

<DynamicSetting language="go" methods="HiddenLabel()" expressions="browser" />

### Marking the legend as required

Use `MarkAsRequired(true)` to show a required mark beside the legend. The group announces the mark to screen readers; it does not make its child fields required or change their validation:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewFieldset("Address").
	MarkAsRequired(true).
	Schema([]filament.Component{
		forms.NewTextInput("city").
			Required(true),
		forms.NewTextInput("country").
			Required(true),
	})
```

Use `MarkAsRequired(false)` to remove the mark. Child validation rules do not add a group-level mark automatically.

<DynamicSetting language="go" methods="MarkAsRequired()" expressions="browser" />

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

Use `Contained(true)` to restore the border.

<DynamicSetting language="go" methods="Contained()" expressions="browser" />

Like other containers, fieldsets support [state paths](overview#nesting-state), visibility, disabling, [schema callbacks](overview#working-out-components-from-the-forms-state) and [relationships](../forms/persistence#saving-owned-relationships).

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
