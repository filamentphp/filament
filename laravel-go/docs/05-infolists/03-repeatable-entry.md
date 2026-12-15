---
title: Repeatable entry
---

## Introduction

Use `infolists.NewRepeatableEntry()` to display a [schema](../schemas/overview) for each item in a slice, array or string-keyed map. For example, display each team member's name and role:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema([]filament.Component{
	infolists.NewRepeatableEntry("team.members").
		Placeholder("No members").
		Schema([]filament.Component{
			infolists.NewTextEntry("name"),
			infolists.NewTextEntry("role"),
		}),
}).
	Subject(filament.NewMapSubject(map[string]any{
		"team": map[string]any{"members": []any{
			map[string]any{"name": "Ada", "role": "Team lead"},
			map[string]any{"name": "Grace", "role": "Member"},
		}},
	}))
```

The entry reads `team.members` from the nearest [subject](../forms/subjects). Each item becomes the subject for its children. You can nest another repeatable entry to display a collection on that item. Filament sends the selected display values, not the source records. Authorize access before returning the data. An expression passed to `Hidden()` does not withhold it from the browser.

Items are read-only. Use entries, sections, text or custom display components. Items can't contain actions, action groups, surfaces, forms, fields, persistence relationships or components with methods. Use a [repeater](../forms/repeater) to edit a collection instead.

## Arranging items in a grid

Use `Grid()` to arrange the items and `Columns()` and `Gap()` to arrange the components **inside** each item. Both column settings accept the usual [responsive breakpoints](../schemas/overview#setting-columns). Each item has a styled container by default. Use `Contained(false)` to remove it:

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

The collection's presentation callbacks, including `Grid()`, `Table()` and `Label()`, read the resolved items from `ctx.EntryState()`.

Use `Label()`, `HiddenLabel()` and `InlineLabel()` for the collection's [label](overview#presenting-the-value). The item schema inherits the surrounding schema's `InlineLabel()` setting. Add [named slots](overview#adding-extra-content-to-an-entry) to the collection with methods such as `BelowLabel()`. They appear once, not once per item. Fields in those outer slots still belong to the surrounding form.

<DynamicSetting language="go" methods="Label() HiddenLabel() InlineLabel() Placeholder() Contained()" expressions="browser" />

## Displaying items in a table

Pass one `schemas.TableColumn` for each direct component in the item schema, in the same order. Keep meaningful entry labels. In narrow containers, rows stack and show each entry's label or, if it has none, its visible column heading.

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

Use `HiddenHeaderLabel(true)` to hide a heading visually while keeping its accessible name. `WrapHeader(true)` lets longer headings wrap. `Alignment()` positions the heading, not its cells, and defaults to `filament.AlignmentStart`. Pass a CSS width to `Width()` or `""` to clear it. `MarkAsRequired(true)` adds a required indicator to the heading, for example to match an [editable table](../forms/repeater#editing-items-in-a-table). It does not validate the value. Headings must be nonblank, and each `TableColumn` setting takes a fixed value only.

To build the headings on the server, pass a callback returning `([]schemas.TableColumn, error)` to `Table()`.

<DynamicSetting language="go" methods="Table()" expressions="none" />

Hidden components still occupy a cell. A different number of headings and components is an error. Filament checks fixed declarations at startup. If a callback builds the headings, Filament checks the fixed item schema when rendering, even for an empty collection. If a callback builds each row, Filament checks each rendered row. Pass a typed nil, `[]schemas.TableColumn(nil)`, or an empty list to `Table()` to return to the list layout.

## Reading a relationship

Bind an [authorized subject](../forms/subjects#resolving-and-authorizing-an-existing-record) and return the relationship from `State()`. Filament doesn't read struct fields by name, so select each value in a `State()` callback too. For example, if the reader may see the post's comments, fetch the latest ten in one query:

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

The item subject is the comment, and `ctx.ParentSubject[models.Post]()` reads the post. If you already loaded the relationship, return `post.Comments, nil` instead. Restrict the query to records the user may see. Reading a relationship doesn't need `Relationship()` or persistence.

## Supplying items and choosing their components

Use `State()` to override the lookup. It accepts a slice, array or string-keyed map of maps or structs, including pointers to records. Lists keep their order, and maps use sorted keys. Stable map keys keep the same item identity across reordering; list indices identify positions instead.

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

The `Schema()` callback runs once per displayed item and can return `([]filament.Component, error)` or `(*filament.Schema, error)`. `ctx.ItemKey()` returns the original key as a string. `ctx.ItemIndex()` returns its zero-based position, or `-1` outside an item. Children of a fixed item schema can read both too. A scalar item fails rendering. `State()` and `Default()` callbacks return `(any, error)`.

Use `Default()` to supply items when the source is missing, `nil` or empty. Even `State(nil)` skips the lookup. `Placeholder()` supplies a hint if there are still no items.

<DynamicSetting language="go" methods="State() Default() Schema()" expressions="none" />

## Previewing a repeater

Use `FromState(true)` on the preview schema to follow the rows of a repeater in the same form:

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
			Schema(filament.NewSchema([]filament.Component{
				infolists.NewRepeatableEntry("members").
					Placeholder("No members").
					Schema([]filament.Component{infolists.NewTextEntry("name")}),
			}).
				FromState(true)),
	})
```

The preview follows the repeater's item keys, including nested repeaters. Inside a section with `StatePath("account")`, use `NewRepeatableEntry("/members")` to preview the form's root `members` repeater instead of `account.members`. When you [edit items without a request](../forms/repeater#editing-items-without-a-request), the browser updates the preview rows too. Keep the preview schema fixed and its item limit high enough for the repeater. Otherwise, changing the rows refreshes the preview on the server. Direct [text previews](overview#showing-entries-alongside-fields) follow edits in the browser without `Live()`. Only declared fields sent to the browser provide preview values. The preview adds nothing to the submission.

Form input does not become an item subject. A child schema with `FromState(false)` reads the inherited subject at the surrounding layout's path. Use the item key only as a selector, never as proof of access. Explicit `State()` or fallback items come from your application instead of the repeater.

## Limiting processed items

Each repeatable entry accepts up to `filament.DefaultMaxItemsForProcessing` (100) items. Use `MaxItemsForProcessing(200)` to raise the limit. A callback runs without form state.

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

Exceeding the limit fails rendering before Filament builds any item schemas. It does not truncate the collection or limit the source query. Nested entries have independent limits. Display rows do not count toward a form's processing limit.
