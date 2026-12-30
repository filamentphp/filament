---
title: Layout
---

## Stacking columns on mobile

Use `StackedOnMobile(true)` to display each value below its label on screens smaller than `sm`. Larger screens keep the usual table headings:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	Columns(
		tables.NewTextColumn("name"),
		tables.NewTextColumn("email"),
	).
	StackedOnMobile(true)
```

<DynamicSetting language="go" methods="StackedOnMobile()" expressions="none" />

## Hiding columns responsively

Use `VisibleFrom()` to show a column at a breakpoint and above, or `HiddenFrom()` to hide it from that breakpoint. You may also apply either method to a layout component:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTextColumn("phone").
	VisibleFrom(filament.BreakpointMd).
	HiddenFrom(filament.BreakpointXl)
```

<DynamicSetting language="go" methods="VisibleFrom() HiddenFrom()" expressions="none" />

Responsive visibility and collapsed panels leave the values in the browser. Authorize access to sensitive attributes on the server.

## Splitting a row into columns

Use `Split` to place columns side by side. Call `From(filament.BreakpointMd)` to stack them below `md`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewSplit(
	tables.NewTextColumn("name"),
	tables.NewTextColumn("status"),
).
	From(filament.BreakpointMd)
```

<DynamicSetting language="go" methods="From()" expressions="none" />

Custom layouts take precedence over mobile stacking and disable the column manager.

### Controlling column width

By default, columns share the available width. Use `Grow(false)` to keep a column at its natural width.

<DynamicSetting language="go" methods="Grow()" expressions="none" />

### Stacking columns within a split

Use `Stack` to display the name and email vertically beside the status:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Columns(
		tables.NewSplit(
			tables.NewStack(
				tables.NewTextColumn("name").
					Sortable(true).
					Grow(false),
				tables.NewTextColumn("email").
					Grow(false),
			).
				Space(1).
				AlignEnd(),
			tables.NewTextColumn("status").
				Grow(false),
		).
			From(filament.BreakpointMd),
	)
```

### Aligning stacked content

Stacks align to the start by default. Use `AlignEnd()` on the stack and `Grow(false)` on its children to align them to the end.

<DynamicSetting language="go" methods="Alignment()" expressions="none" />

### Spacing stacked content

Stacks have no gap by default. Pass `1`, `2`, `3` or a CSS class to `Space()` to add a gap.

<DynamicSetting language="go" methods="Space()" expressions="none" />

## Arranging columns in a grid

Use a `Grid` to line up values across records. A single number sets the count from `lg` upwards. Use `ColumnSpanFull()` to span the entire grid:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewGrid(filament.Columns{"md": 3}).
	Schema(
		tables.NewTextColumn("name").
			ColumnSpan(filament.ColumnSpans{"md": {Count: 2}}),
		tables.NewTextColumn("status"),
	)
```

## Collapsing extra details

Add one top-level `Panel` alongside the main columns and call `Collapsible(true)` to hide its contents until the user expands the record:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewPanel(
	tables.NewTextColumn("notes"),
).
	Collapsible(true)
```

Only the last collapsible top-level group appears in the details area. Nested groups display inline.

Use `Collapsed(false)` to start expanded, or pass a callback to expand urgent records and hide details for closed records:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	Columns(
		tables.NewTextColumn("status"),
		tables.NewPanel(tables.NewTextColumn("notes")).
			Collapsed(func(ctx *filament.Context, record filament.Record) (bool, error) {
				return record.Attributes["status"] != "urgent", nil
			}).
			Hidden(func(ctx *filament.Context, record *filament.Record) (bool, error) {
				return record != nil && record.Attributes["status"] == "closed", nil
			}),
	)
```

## Hiding columns and groups by record

Use `Hidden()` or `Visible()` to show a column or group for specific records. A callback taking `*filament.Record` also receives `nil` when Filament determines which columns can be searched or sorted.

Returning `false` from `Hidden()` without a record keeps any configured searches and sorts available. Hiding a value on one row does not filter the query.

Layout callbacks can read `ctx.Table()` and `ctx.RowLoop()`. In a custom layout, the loop describes the top-level item and its `Parent` describes the record's position on the page. The loop is `nil` for table-wide settings and direct edits.

<DynamicSetting language="go" methods="Collapsed() Hidden() Visible() ExtraAttributes()" expressions="none" />
