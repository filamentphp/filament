---
title: Repeatable entry
---

## Introduction

Use `infolists.NewRepeatableEntry()` to display a read-only schema for each item in a collection. For example, read the members of a team from a [map subject](overview#reading-structured-data):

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
		"team": map[string]any{"members": []map[string]any{
			{"name": "Ada", "role": "Team lead"},
			{"name": "Grace", "role": "Member"},
		}},
	}))
```

Each item becomes the subject for its children. Nest another repeatable entry to display a collection within an item. Filament sends the rendered components, not the source records. Authorize access to each value you display. A server-side `Hidden()` setting withholds the content and skips resolving the collection. A browser expression only hides content already sent to the browser.

Use entries, text and layouts in each item. Items can't contain fields, forms, actions, action groups, surfaces, components with server methods or persistence relationships. To let users edit a collection, use a [repeater](../forms/repeater) instead.

## Providing items

`State()` overrides the subject or form preview, even when you pass `nil`. `Default()` supplies items only when the source is missing, `nil` or empty. `Placeholder()` shows text if there are still no items:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewRepeatableEntry("contacts").
	State([]map[string]any{{"name": "Support"}}).
	Schema([]filament.Component{infolists.NewTextEntry("name")})
```

Pass a slice, array or string-keyed map of maps or structs, including pointers to records. A scalar item fails rendering. Lists keep their order. Maps use sorted keys, which can include dots. Use `map[string]any` items for automatic name lookups and [callbacks for native types](#displaying-related-records). `State()` and `Default()` callbacks return `(any, error)`.

<DynamicSetting language="go" methods="State() Default()" expressions="none" />

Each entry processes at most `filament.DefaultMaxItemsForProcessing` (100) items. `MaxItemsForProcessing(20)` changes this for one entry, independently of any nested entries, repeaters or form limits. Exceeding the limit fails rendering before item schemas run. Limit database queries separately. An `MaxItemsForProcessing()` callback doesn't receive form state.

<DynamicSetting language="go" methods="MaxItemsForProcessing()" expressions="none" />

## Arranging items

`Grid()` arranges the list of items. `Columns()` and `Gap()` arrange the components **inside** each item. Both column settings use the [schema breakpoints](../schemas/overview#setting-columns). Use `Contained(false)` to remove each item's container:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewRepeatableEntry("members").
	Label("Team directory").
	Grid(filament.Columns{"md": 2, "xl": 3}).
	Contained(false).
	Columns(2).
	Dense(true).
	Schema([]filament.Component{
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("role"),
	})
```

Use `HiddenLabel(true)` or `InlineLabel(true)` on the entry for its own label. A schema's `InlineLabel()` default also applies to the item's children. [Named slots](overview#adding-content-around-an-entry) on the repeatable entry render once around the whole collection. In a form, these outer slots can contain fields, unlike the repeated rows.

<DynamicSetting language="go" methods="Label() HiddenLabel() InlineLabel() Placeholder() Contained()" expressions="browser" />

## Displaying a table

Pass one `schemas.TableColumn` for each immediate component in the item schema, in the same order. A hidden component still occupies a cell. Filament checks fixed item schemas at startup when available and when rendering the entry, even if it's empty. If a callback defines each item's schema, Filament checks it when rendering that row. In narrow containers, rows stack and show each entry's label or, if it has none, its visible column heading:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

infolists.NewRepeatableEntry("members").
	Table([]schemas.TableColumn{
		schemas.NewTableColumn("Member").
			WrapHeader(true),
		schemas.NewTableColumn("Role").
			Alignment(filament.AlignmentEnd).
			Width("10rem"),
	}).
	Schema([]filament.Component{
		infolists.NewTextEntry("name").
			Label("Member"),
		infolists.NewTextEntry("role").
			Alignment(filament.AlignmentEnd),
	})
```

`Alignment()` on a column positions the heading, not its cells. `HiddenHeaderLabel(true)` visually hides a nonblank heading while keeping it available to screen readers. `Table(nil)` restores the list layout. Use the same columns on a [repeater](../forms/repeater#editing-items-in-a-table) to make a table editable.

## Choosing each item's components

Pass a callback to `Schema()` to return `([]filament.Component, error)` or `(*filament.Schema, error)` for each item. Both the schema callback and callbacks on its child components can read `ctx.ItemIndex()` (zero-based) and `ctx.ItemKey()` (the list position as a string, the map key or a repeater key). This also works for children of a fixed schema. A map key can be empty, so check for `ctx.ItemIndex() == -1` to detect when you're outside an item. Item keys aren't record identifiers or proof of permission.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

## Displaying related records

Bind an [authorized subject](../forms/subjects#resolving-and-authorizing-an-existing-record) and return the native relationship result from `State()`. For example, if the reader may see the post's comments, fetch the latest ten in one query. Each child can read its `Comment` with `ctx.Subject[models.Comment]()` and the owning post with `ctx.ParentSubject[models.Post]()`:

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

If you already loaded the relationship, return `post.Comments, nil` instead. Reading the relationship doesn't configure persistence or authorize access to related records.

## Previewing a repeater

Set `FromState(true)` on a schema in a form to preview the rows of an existing repeater with the same path:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

forms.NewForm("directory").
	Schema(filament.NewSchema([]filament.Component{
		forms.NewRepeater("members").
			Schema([]filament.Component{forms.NewTextInput("name")}),
		infolists.NewRepeatableEntry("members").
			Label("Preview").
			Schema([]filament.Component{infolists.NewTextEntry("name")}),
	}).
		FromState(true))
```

The preview follows the repeater's item keys and order, including nested repeaters. Inside a section with `StatePath("account")`, use `NewRepeatableEntry("/members")` to preview the form's root `members` repeater instead of `account.members`. The browser updates the text as you type, without `Live()`.

When the repeater supports [local edits](../forms/repeater#editing-items-without-a-request), adding, removing or reordering rows updates the preview without a request. Use a fixed item schema with text entries, browser expressions or nested previews. Keep the preview's item limit high enough for every row the repeater can hold. Overriding the collection with `State()` or `Default()` or using a callback to render the preview makes structural edits use requests instead.

The preview adds no fields to the submission. It reads only declared fields sent to the browser, never arbitrary submitted paths or withheld fields. Form state and item keys are untrusted: don't use them to authorize a lookup.
