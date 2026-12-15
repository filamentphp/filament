---
title: Repeatable entry
---

## Introduction

`infolists.NewRepeatableEntry()` displays a [schema](../schemas/overview) for each item in a slice, array or string-keyed map:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema(
	infolists.NewRepeatableEntry("team.members").
		Placeholder("No members").
		Schema([]filament.Component{
			infolists.NewTextEntry("name"),
			infolists.NewTextEntry("role"),
		}),
).
	Subject(filament.NewMapSubject(map[string]any{
		"team": map[string]any{"members": []any{
			map[string]any{"name": "Ada", "role": "Team lead"},
			map[string]any{"name": "Grace", "role": "Member"},
		}},
	}))
```

The entry reads `team.members` from the nearest [subject](../forms/subjects), and each item becomes the subject for its children, which may include another repeatable entry. Filament sends only the display values to the browser, so authorize access before returning the data, and don't rely on an expression in `Hidden()` to withhold them.

Items are read-only, so they may contain entries, sections, text and custom display components, but not actions, action groups, surfaces, forms, fields, persistence relationships or components with methods. To edit a collection, use a [repeater](../forms/repeater).

## Arranging items in a grid

`Grid()` arranges the items, and `Columns()` and `Gap()` arrange the components **inside** each item, with the usual [responsive breakpoints](../schemas/overview#setting-columns). To remove each item's styled container, use `Contained(false)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewRepeatableEntry("members").
	Grid(filament.Columns{"md": 2, "xl": 3}).
	Contained(false).
	Columns(2).
	Dense(true).
	Schema([]filament.Component{
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("role"),
	})
```

<DynamicSetting language="go" methods="Grid()" expressions="none" />

The collection's callbacks, such as `Grid()`, `Table()` and `Label()`, read the items from `ctx.EntryState()`.

`Label()`, `HiddenLabel()` and `InlineLabel()` set the collection's [label](overview#presenting-the-value), and the item schema inherits the surrounding `InlineLabel()`. [Named slots](overview#adding-extra-content-to-an-entry) on the collection, such as `BelowLabel()`, appear once, not once per item, and fields in them still belong to the surrounding form.

<DynamicSetting language="go" methods="Label() HiddenLabel() InlineLabel() Placeholder() Contained()" expressions="browser" />

## Displaying items in a table

To display items in a table, pass `Table()` one `schemas.TableColumn` for each direct component in the item schema, in the same order. In narrow containers, rows stack and show each entry's label, or its heading if it has none, so keep meaningful entry labels:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

infolists.NewRepeatableEntry("members").
	Table([]schemas.TableColumn{
		schemas.NewTableColumn("Member"),
		schemas.NewTableColumn("Team role").
			WrapHeader(true).
			Alignment(filament.AlignmentEnd).
			Width("12rem"),
	}).
	Schema([]filament.Component{
		infolists.NewTextEntry("name").
			Label("Member"),
		infolists.NewTextEntry("role").
			Label("Team role"),
	})
```

`HiddenHeaderLabel(true)` hides a heading visually but keeps it for screen readers, and `WrapHeader(true)` lets it wrap. `Alignment()` aligns the heading, not its cells, from `filament.AlignmentStart` by default, and `Width()` takes a CSS width, or `""` to clear it.

Headings must be nonblank, and each `TableColumn` setting takes a fixed value only. `MarkAsRequired(true)` adds a required indicator to the heading, such as to match an [editable table](../forms/repeater#table-repeaters), but doesn't validate the value.

To build the headings on the server, pass a callback returning `([]schemas.TableColumn, error)` to `Table()`.

<DynamicSetting language="go" methods="Table()" expressions="none" />

Hidden components still occupy a cell. A different number of headings and components is an error, at startup for fixed declarations or when rendering for callbacks. Pass an empty list to `Table()` to return to the list layout.

## Reading a relationship

Bind an [authorized subject](../forms/subjects#resolving-and-authorizing-an-existing-record) and return the relationship from `State()`. Filament doesn't read struct fields by name, so select each value in a `State()` callback too. Here the reader may see the post's comments, so the entry fetches the latest ten in one query:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"go.laravel.com/model"

	"app/models"
)

func comments(resolvePost func(*filament.Context) (*models.Post, error)) *infolists.RepeatableEntry {
	return infolists.NewRepeatableEntry("comments").
		Subject(filament.NewSubject[models.Post]().
			ResolveUsing(resolvePost)).
		State(func(ctx *filament.Context) (any, error) {
			post, err := ctx.Subject[models.Post]()
			if err != nil {
				return nil, err
			}

			return model.Related[models.Comment](post, "comments").
				OrderByDesc("id").
				Limit(10).
				Get(ctx)
		}).
		Schema([]filament.Component{
			infolists.NewTextEntry("body").
				State(func(ctx *filament.Context) (any, error) {
					comment, err := ctx.Subject[models.Comment]()
					if err != nil {
						return nil, err
					}

					return comment.Body, nil
				}),
		})
}
```

Each item's subject is the comment, and `ctx.ParentSubject[models.Post]()` reads the post. If you already loaded the relationship, return `post.Comments, nil` instead, and restrict the query to records the user may see.

## Supplying items and choosing their components

`State()` overrides the lookup with a slice, array or string-keyed map of maps or structs, including pointers to records. Lists keep their order and maps use sorted keys, and stable map keys keep each item's identity when items are reordered, while list indices identify positions:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewRepeatableEntry("contacts").
	State(map[string]any{
		"billing": map[string]any{"name": "Ada", "email": "ada@example.com"},
		"support": map[string]any{"name": "Grace"},
	}).
	Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		contact, err := ctx.Subject[map[string]any]()
		if err != nil {
			return nil, err
		}

		components := []filament.Component{
			infolists.NewTextEntry("name").
				Label(fmt.Sprintf("Contact %d", ctx.ItemIndex()+1)),
		}
		if _, ok := (*contact)["email"]; ok {
			components = append(components, infolists.NewTextEntry("email"))
		}

		return components, nil
	})
```

The `Schema()` callback runs once per item and returns `([]filament.Component, error)` or `(*filament.Schema, error)`. `ctx.ItemKey()` returns the item's key as a string and `ctx.ItemIndex()` its zero-based position, or `-1` outside an item, and children of a fixed item schema can read both.

A scalar item fails rendering. `State()` and `Default()` callbacks return `(any, error)`.

`Default()` supplies items when the source is missing or empty, and `Placeholder()` displays text when there are still none. Even `State(nil)` skips the lookup.

<DynamicSetting language="go" methods="State() Default() Schema()" expressions="none" />

## Previewing a repeater

To follow the rows of a repeater in the same form, use `FromState(true)` on the preview schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewForm("directory").
	Schema([]filament.Component{
		forms.NewRepeater("members").
			Schema([]filament.Component{forms.NewTextInput("name")}),
		schemas.NewSection("Preview").
			Schema(filament.NewSchema(
				infolists.NewRepeatableEntry("members").
					Placeholder("No members").
					Schema([]filament.Component{infolists.NewTextEntry("name")}),
			).
				FromState(true)),
	})
```

The preview follows the repeater's items, including nested repeaters, and adds nothing to the submission. When you [edit items without a request](../forms/repeater#editing-items-without-a-request), the browser updates the preview too, if the preview schema is fixed and its item limit covers the repeater. [Text previews](overview#showing-entries-alongside-fields) inside it follow declared fields sent to the browser, without `Live()`.

Inside a section with `StatePath("account")`, `NewRepeatableEntry("/members")` previews the form's root `members` repeater instead of `account.members`.

Form input doesn't become an item subject, so use the item key only as a selector, never as proof of access. A child schema with `FromState(false)` reads the inherited subject at the surrounding layout's path.

## Limiting processed items

Each repeatable entry accepts up to `filament.DefaultMaxItemsForProcessing` (100) items. `MaxItemsForProcessing(200)` raises the limit, and a callback runs without form state.

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

Exceeding the limit fails rendering before any item is built, without truncating the collection or limiting the query. Nested entries have their own limits, and display rows don't count toward a form's limit.
