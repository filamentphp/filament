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

Use `SimpleHeader` for a centered page heading, with the panel's [logo](../panels/overview#adding-a-logo) above it. You may add components below it with `Schema()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSimpleHeader("Welcome back").
	Schema([]filament.Component{
		schemas.NewText("Sign in to view your projects."),
	})
```

<DynamicSetting language="go" methods="Heading()" expressions="browser" />

To hide the logo, pass `false` to `Logo()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSimpleHeader("Create your team").
	Logo(false)
```

<DynamicSetting language="go" methods="Logo()" expressions="browser" />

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

## Grouping components without a box

Use `Group` to apply settings to several components without adding a visible box. For example, use `StatePath()` to nest the fields under `address`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewGroup([]filament.Component{
	forms.NewTextInput("city"),
	forms.NewTextInput("country"),
}).
	StatePath("address")
```

Without `StatePath()`, the fields keep their original paths. Neither `Group` nor `Grid` creates a form or saves data on its own.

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

### Adding a grid without a box

Use `Grid` to arrange components in columns without a section heading or border. `schemas.NewGrid()` defaults to two columns from `lg`. Setting columns on the grid or its schema replaces that default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewGrid().
	Columns(filament.Columns{"md": 2, "xl": 3}).
	Schema([]filament.Component{
		forms.NewTextInput("city"),
		forms.NewTextInput("region"),
		forms.NewTextInput("country"),
	})
```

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

Each `filament.ColumnSpans` entry sets either `Count` or `Full`, not both. To span every column from `lg` only, use `ColumnSpan(filament.ColumnSpan{Full: true})`.

Repeated calls on the same component or schema update only the breakpoints you set. `Columns(2)` sets `lg`, while `ColumnSpan(2)` sets `default` to one and `lg` to two.

`ColumnSpanFull()` only changes `default`. For example, `.ColumnSpan(2).ColumnSpanFull()` spans the whole row below `lg` and two columns from `lg`.

### Setting the starting column and visual order

Use `ColumnStart()` to count columns from the start of the row, beginning at one. Use `ColumnOrder()` to place lower numbers first. The default order is zero:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewGrid().
	Columns(3).
	Schema([]filament.Component{
		forms.NewTextInput("email").
			ColumnStart(2).
			ColumnSpan(2),
		forms.NewTextInput("name").
			ColumnOrder(-1),
	})
```

Keep the schema in a logical reading order. Visual order does not change screen reader or keyboard navigation order.

Starts and spans fit within the available columns. A single number applies from `lg`. Use `filament.Columns` to set individual breakpoints, or `filament.WithoutBreakpoint()` to remove a value, for example `ColumnStart(filament.WithoutBreakpoint("md"))`.

### Changing the grid with form state

Use an [expression](expressions) to expand a field when its neighbour disappears. Custom fields support the same layout settings as built-in fields:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

var emailOnly = filament.State("email_only").IsTrue()

schemas.NewGrid().
	Schema([]filament.Component{
		forms.NewCheckbox("email_only").
			ColumnSpanFull(),
		forms.NewTextInput("email").
			ColumnSpan(filament.When(
				emailOnly,
				filament.ColumnSpans{"default": {Full: true}},
				filament.ColumnSpans{"default": {Count: 1}},
			)),
		forms.NewTextInput("phone").
			Hidden(emailOnly),
	})
```

Callbacks may return an `int` or `filament.Columns`, followed by an `error`. For `ColumnSpan()`, return an `int`, `filament.ColumnSpan` or `filament.ColumnSpans`. A single value uses the same breakpoints as a fixed value.

Use `Live(true)` on the fields a callback reads to update the layout immediately. Callbacks for the form's own placement, columns and spacing run on a full form render, not a partial update.

<DynamicSetting language="go" methods="Columns() ColumnSpan() ColumnStart() ColumnOrder()" expressions="browser" />

### Clearing a breakpoint conditionally

Use `filament.NullableColumns` or `filament.NullableColumnSpans` to return `nil` at a breakpoint from a callback or expression. For a single value, use `*int` or `*filament.ColumnSpan`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("email").
	ColumnStart(filament.When(
		filament.State("wide").IsTrue(),
		filament.NullableColumns{"md": new(2)},
		filament.NullableColumns{"md": nil},
	))
```

To set a callback at one breakpoint, use `filament.ColumnCallbacks` or `filament.ColumnSpanCallbacks`. Setting that breakpoint again replaces the callback without running it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewGrid().
	Columns(filament.ColumnCallbacks{
		"md": func(ctx *filament.Context) (*int, error) {
			if ctx.String("mode") == "wide" {
				return new(3), nil
			}

			return nil, nil
		},
	})
```

### Using container queries

Use `GridContainer(true)` to measure the available width of a component instead of the screen. Prefix breakpoints with `@` to use the nearest container:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewGrid().
	Columns(filament.Columns{"@md": 2}).
	GridContainer(true).
	Schema([]filament.Component{
		forms.NewTextInput("first_name"),
		forms.NewTextInput("last_name"),
	})
```

Container breakpoints are `@3xs` (16rem), `@2xs` (18rem), `@xs` (20rem), `@sm` (24rem), `@md` (28rem), `@lg` (32rem), `@xl` (36rem), `@2xl` (42rem), `@3xl` (48rem), `@4xl` (56rem), `@5xl` (64rem), `@6xl` (72rem) and `@7xl` (80rem). Matching container breakpoints take precedence over screen breakpoints.

Use `!@sm` through `!@2xl` for screen breakpoints that apply only in browsers without container queries. Use `GridContainer(false)` to stop measuring this component.

<DynamicSetting language="go" methods="GridContainer()" expressions="none" />

## Controlling spacing between components

To halve the spacing between components, use `Dense(true)`. To remove it, use `Gap(false)`.

Use `Dense(false)` to restore normal spacing and `Gap(true)` to restore a removed gap. On a component, form or repeater, use `WithoutDense()` and `WithoutGap()` to inherit the child schema's settings instead. A callback returning `(*bool, error)` may also return `nil, nil` to inherit the setting.

<DynamicSetting language="go" methods="Dense() Gap()" expressions="none" />

## Setting the starting heading level

Headings start at `h2`. Use `RootHeadingLevel()` when embedding a schema under another heading:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewSchema(
	schemas.NewSection("Account").
		Schema([]filament.Component{
			schemas.NewSection("Billing").
				Schema([]string{"No invoices yet."}),
		}),
).
	RootHeadingLevel(3)
```

Here, Account uses `h3` and Billing uses `h4`. Only sections with a heading advance the level. Groups, grids and untitled sections pass it through unchanged. Levels start at one, and headings beyond `h6` render as paragraphs.
