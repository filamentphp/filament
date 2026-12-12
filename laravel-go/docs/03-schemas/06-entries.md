---
title: Entries
---

## Introduction

Use `NewTextEntry()` to display a labelled value as plain text anywhere in a schema, with or without a form:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("account_owner").
	Value("Ada Lovelace")
```

The name supplies a label, here `Account owner`, and a path into structured data. It does not set a [component key](overview#setting-component-keys) or read a field of the same name. An entry has no form state to fill, validate, submit or save. Use `Key()` if you need to address it.

Authorize access before returning data to the browser, including links, tooltips and children. Use a server callback for `Hidden()` or `Visible()` to withhold content. A [browser expression](expressions) can hide content that the browser has already received. Never use form values as permission to show a record.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

## Reading structured data

Pass a `map[string]any` to `Data()`. Dots descend into maps and lists. In a `[]any` list, use zero-based decimal positions like `0` and `1`, without signs or leading zeros. In maps, keys like `01` are literal. Here the label is `Display name`, from the last segment:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("contacts.0.display_name").
	Data(map[string]any{
		"contacts": []any{map[string]any{"display_name": "Ada"}},
	}).
	Placeholder("No contact")
```

Filament selects a fixed value when you call `Data()`. For request-specific data, pass a `func(ctx *filament.Context) (map[string]any, error)` instead. A missing path gives `nil`. Select a string, number, boolean or `nil`; returning an entire record, map or list as the value fails rendering.

<DynamicSetting language="go" methods="Data()" expressions="none" />

## Sharing data and labels in a schema

Use `EntryData()` to share a fixed snapshot across entries. `EntryDataPath()` selects a branch relative to the surrounding schema. Only each entry's selected value reaches the browser, not the whole map:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPage("account").
	Schema(filament.NewSchema([]filament.Component{
		filament.NewTextEntry("name"),
		filament.NewSection("Primary contact").
			Schema(filament.NewSchema([]filament.Component{
				filament.NewTextEntry("name"),
				filament.NewTextEntry("region").
					InlineLabel(false),
			}).
				EntryDataPath("contacts.0").
				InlineLabel(true)),
	}).
		EntryData(map[string]any{
			"name": "Example Ltd",
			"contacts": []any{map[string]any{"name": "Ada", "region": "West"}},
		}))
```

The first `name` shows `Example Ltd`. The second shows `Ada` with its label beside it. `InlineLabel(false)` overrides the section's default for `region`.

Set these options on a page, form or child schema. For request-specific data, return a configured schema from a child, slot or repeater item callback. A child inherits the surrounding data and label setting unless it overrides them. `EntryData()` starts a new root, and `EntryData(nil)` clears inherited data. An entry's own `Data()` also starts at its own root. A missing path never falls back to a subject or form state.

Named slots inherit from their owner, not from its body schema. Each form starts independently, without the page's entry data or inline label setting.

Entry names and `EntryDataPath()` must be nonblank and cannot contain blank segments like `account..name`. The last segment of an entry name must produce a nonblank label, so `___` is invalid. Invalid paths or names panic when configured.

## Setting a default or placeholder

`Default()` supplies a value only when the original is missing, `nil`, empty text or entirely Unicode whitespace. A blank default also gives `nil`. `Placeholder()` supplies display text only when the result is `nil`. Filament preserves `0`, `"0"`, `false` and surrounding spaces on nonblank text.

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("plan").
	Default("Standard").
	Tooltip(func(ctx *filament.Context) (string, error) {
		plan, _ := ctx.EntryValue().(string)

		return "Plan: " + plan, nil
	})
```

`Value()` takes precedence over `Data()` in either order. Even `Value(nil)` skips the data callback and inherited data. `Value()` and `Default()` callbacks return `(any, error)`. In presentation callbacks, `ctx.EntryValue()` returns the resolved value including the default, never the placeholder. Reading it does not run the value callback again.

`ctx.EntryValue()` preserves the Go type of the resolved scalar, including a named type such as `type CustomerID uint64` returned by an expression. The `value` prop uses the underlying scalar, not its custom string or JSON representation.

To avoid rounding in the browser, Filament sends integers outside the range `-9007199254740991` to `9007199254740991` as decimal strings in the `value` prop. This also applies to integer `json.Number` values. When decoding JSON, use `Decoder.UseNumber()` to preserve large identifiers before passing them to `Data()`.

<DynamicSetting language="go" methods="Value() Default()" expressions="server" />

<DynamicSetting language="go" methods="Placeholder() Tooltip()" expressions="browser" />

## Reusing a value in callbacks

Call `ResolveValue(ctx)` to use the same calculation in visibility, a slot, a child schema or another component. For example, hide an absent plan and show a renewal note only for an annual plan:

```go
import "github.com/filamentphp/filament-laravel-go"

func planDetails() *filament.TextEntry {
	plan := filament.NewTextEntry("plan")

	return plan.
		Visible(func(ctx *filament.Context) (bool, error) {
			value, err := plan.ResolveValue(ctx)

			return value != nil, err
		}).
		Slot("belowContent", func(ctx *filament.Context) ([]filament.Component, error) {
			value, err := plan.ResolveValue(ctx)
			if err != nil || value != "Annual" {
				return nil, err
			}

			return []filament.Component{filament.NewText("Renews once a year")}, nil
		})
}
```

Each explicit read evaluates the value and any needed default again, using the caller's schema data, subject and form scope. It does not render the entry, bind another subject or check the entry's visibility or permissions. Authorize the caller before reading sensitive values. For ordinary presentation settings, use `ctx.EntryValue()` instead.

## Reading a subject

Bind a [subject](../forms/subjects) on a section to share an authorized object with its entries. Supply a resolver that scopes the lookup to the current user and authorizes the read on every request. Read the object through `ctx.Subject[T]()` and return only the attribute you intend to display:

```go
import "github.com/filamentphp/filament-laravel-go"

type Customer struct {
	DisplayName string
}

func customerDetails(resolveAuthorized func(*filament.Context) (*Customer, error)) *filament.Section {
	return filament.NewSection("Customer").
		Subject(filament.NewSubject[Customer]().
			ResolveUsing(resolveAuthorized)).
		Schema([]filament.Component{
			filament.NewTextEntry("display_name").
				Value(func(ctx *filament.Context) (any, error) {
					customer, err := ctx.Subject[Customer]()
					if err != nil || customer == nil {
						return nil, err
					}

					return customer.DisplayName, nil
				}),
		})
}
```

You can read related data in the same callback or bind a related `Subject()` on a nested entry. The child resolver receives the parent's context. Once bound, `ctx.Subject[T]()` reads the child and `ctx.ParentSubject[Customer]()` reads its immediate owner. In a [relationship repeater](../forms/persistence#saving-owned-relationships), each item has its own subject, which can be `nil` for a new item. An ordinary repeater inherits its surrounding subject. Item keys and state paths do not grant access to records.

## Showing a form summary

Read an editable field explicitly with `ctx.String()` or `ctx.Get()`. Make the field live if the server should recalculate the value as the user edits it. The label expression follows changes in the browser without waiting for the server:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewForm("edit").
	Schema([]filament.Component{
		filament.NewTextInput("city").
			Live(true),
		filament.NewTextEntry("summary").
			Value(func(ctx *filament.Context) (any, error) {
				return "City: " + ctx.String("city"), nil
			}).
			Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
	})
```

Only `city` is submitted. A value sent by the browser as `summary` does not become the entry's value.

## Presenting a value

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("contact").
	Value("Ada").
	Label("Primary contact").
	InlineLabel(true).
	Alignment(filament.AlignmentEnd).
	Tooltip("View profile").
	URL("/customers/42").
	OpenURLInNewTab(true)
```

A blank `Label()` falls back to the generated label. `InlineLabel(true)` places the label beside the value. `HiddenLabel(true)` visually hides it while keeping an accessible name. Align the content with `AlignmentStart` (the default), `AlignmentCenter` or `AlignmentEnd`. Keep essential information visible rather than relying on a tooltip.

Only the value or placeholder becomes a link. Validate destinations in your application, including the host if you restrict external navigation. The UI links only to relative or HTTP(S) URLs. `OpenURLInNewTab(true)` opens the link in a new tab. An empty URL, tooltip or placeholder clears it.

<DynamicSetting language="go" methods="Label() InlineLabel() HiddenLabel() Alignment() URL() OpenURLInNewTab()" expressions="browser" />

## Adding content around an entry

Use `Slot()` for a named position and `Schema()` for extra content below the value:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("contact").
	Key("contact").
	Value("Ada").
	Slot("belowLabel", []filament.Component{filament.NewText("Primary contact")}).
	Schema([]filament.Component{filament.NewText("Available on weekdays")})
```

Choose `aboveLabel`, `beforeLabel`, `afterLabel` or `belowLabel` around the label, and `aboveContent`, `beforeContent`, `afterContent` or `belowContent` around the value. The body follows `belowContent`. Slots nest keys and state paths under the slot name. Fields you place inside the entry still participate in the surrounding form.

<DynamicSetting language="go" methods="Slot() Schema()" expressions="none" />

## Creating a custom entry

Embed `EntryBase` in a [custom component](custom-components). Call `EntryProps(ctx)` once from `Render()` to get the common props, then add your own settings. For example, a `score` entry adds a numeric `maximum`:

```go
import "github.com/filamentphp/filament-laravel-go"

type Score struct {
	filament.EntryBase[*Score]
	maximum filament.Prop[int]
}

var _ filament.Component = (*Score)(nil)

var _ filament.Renderer = (*Score)(nil)

func NewScore(name string) *Score {
	entry := &Score{maximum: filament.NewProp[int](5)}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

func (s *Score) Maximum[V int | func(*filament.Context) (int, error) | filament.Expression[int]](maximum V) *Score {
	s.maximum = filament.NewProp[int](maximum)

	return s
}

func (s *Score) Node() filament.Node {
	return filament.Node{Type: "score"}
}

func (s *Score) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := s.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["maximum"] = s.maximum

	return filament.Node{Type: "score", Props: props}, nil
}

NewScore("rating").
	Value(4).
	Maximum(5)
```

Custom prop callbacks can read `ctx.EntryValue()` too. You can use the same keys, visibility settings, schemas, slots and [component methods](custom-components#adding-methods) as other components. Register `score` with the [matching React renderer](../../../ui/docs/07-entries.md#creating-a-custom-entry).
