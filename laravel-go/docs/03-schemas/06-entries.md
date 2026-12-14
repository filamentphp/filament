---
title: Entries
---

## Introduction

Use `NewTextEntry()` to display a labelled value as plain text anywhere in a schema, with or without a form:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("account_owner").
	State("Ada Lovelace")
```

`State()` sets the value the entry displays. The name supplies a label, here `Account owner`, and a path into [structured data](#reading-structured-data) or, if you opt in, [form state](#showing-a-form-summary). An entry has no form state of its own to fill, validate, submit or save. Use `Key()` if you need a [component key](overview#setting-component-keys).

Authorize access before returning data to the browser, including links, tooltips and children. Use a server callback for `Hidden()` or `Visible()` to withhold content. A [browser expression](expressions) can hide content that the browser has already received. Never use form values as permission to show a record.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

## Reading structured data

Pass a `map[string]any` to `Data()` on a schema. Filament takes a snapshot and sends only the selected values to the browser. Dots descend into maps and lists. In a `[]any` list, use zero-based decimal positions like `0` and `1`, without signs or leading zeros. In maps, keys like `01` are literal. Here the label is `Display name`, from the last segment:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSchema([]filament.Component{
	filament.NewTextEntry("contacts.0.display_name").
		Placeholder("No contact"),
}).
	Data(map[string]any{
		"contacts": []any{map[string]any{"display_name": "Ada"}},
	})
```

Select a string, number, boolean or `nil`. Selecting a record, map or list fails rendering. A missing path gives `nil`, not a value from a subject or form field. For request-specific data, return a configured schema from a child, slot or repeater item callback, or set `State()` on an individual entry.

## Sharing data and labels in a schema

Use `DataPath()` to prefix entry names relative to the surrounding schema. Set `InlineLabel(true)` on a schema to put labels beside values by default:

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
				DataPath("contacts.0").
				InlineLabel(true)),
	}).
		Data(map[string]any{
			"name": "Example Ltd",
			"contacts": []any{map[string]any{"name": "Ada", "region": "West"}},
		}))
```

The first `name` shows `Example Ltd`. The second shows `Ada` with its label beside it. `InlineLabel(false)` overrides the section's default for `region`.

Child schemas, including repeater items, inherit the source, prefix and inline label setting. Nested prefixes combine. Named slots inherit from their owner, not from its body schema. Each form starts fresh, without the page's entry settings.

The last call to `Data()` or `FromState()` replaces the source and drops the inherited prefix. It keeps the schema's own `DataPath()` in either order and does not change inline labels. `Data(nil)` supplies an empty snapshot. `FromState(true)` reads [form fields](#showing-a-form-summary), while `FromState(false)` restores the default [subject mode](#reading-a-subject).

Entry names and `DataPath()` must be nonblank and cannot contain blank segments like `account..name`. The last segment of an entry name must produce a nonblank label, so `___` is invalid. Invalid paths or names panic when configured.

## Setting a default or placeholder

`Default()` supplies a value only when the original is missing, `nil`, empty text or entirely Unicode whitespace. A blank default also gives `nil`. `Placeholder()` supplies display text only when the result is `nil`. Filament preserves `0`, `"0"`, `false` and surrounding spaces on nonblank text.

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("plan").
	Default("Standard").
	Tooltip(func(ctx *filament.Context) (string, error) {
		plan, _ := ctx.EntryState().(string)

		return "Plan: " + plan, nil
	})
```

`State()` overrides the schema's source, even with `State(nil)`. `State()` and `Default()` callbacks return `(any, error)`. In presentation callbacks, `ctx.EntryState()` returns the resolved entry state including the default, never the placeholder. Reading it does not run the `State()` callback again. `ctx.State` holds the whole surrounding `FormState`.

`ctx.EntryState()` preserves the Go type of the resolved scalar, including a named type such as `type CustomerID uint64` returned by an expression. The `state` prop uses the underlying scalar, not its custom string or JSON representation.

To avoid rounding in the browser, Filament sends integers outside the range `-9007199254740991` to `9007199254740991` as decimal strings in the `state` prop, fixed defaults and expression results. This also applies to integer `json.Number` values. When decoding JSON, use `Decoder.UseNumber()` to preserve large identifiers before passing them to `Data()`.

<DynamicSetting language="go" methods="State() Default()" expressions="browser" />

In a [form summary](#showing-a-form-summary), the browser can follow both the entry state and its default. **Every branch of a browser expression and any fixed default in the rule are visible to the user, even when unused.** Use only strings, numbers, booleans or `nil` as results. Passing a callback to `Default()` keeps the entire state calculation on the server. The callback runs only when the entry state is blank.

<DynamicSetting language="go" methods="Placeholder() Tooltip()" expressions="browser" />

## Reusing a value in callbacks

Call `ResolveState(ctx)` to use the same calculation in visibility, a slot, a child schema or another component. For example, hide an absent plan and show a renewal note only for an annual plan:

```go
import "github.com/filamentphp/filament-laravel-go"

func planDetails() *filament.TextEntry {
	plan := filament.NewTextEntry("plan")

	return plan.
		Visible(func(ctx *filament.Context) (bool, error) {
			state, err := plan.ResolveState(ctx)

			return state != nil, err
		}).
		Slot("belowContent", func(ctx *filament.Context) ([]filament.Component, error) {
			state, err := plan.ResolveState(ctx)
			if err != nil || state != "Annual" {
				return nil, err
			}

			return []filament.Component{filament.NewText("Renews once a year")}, nil
		})
}
```

Each explicit read evaluates the entry state and any needed default again, using the caller's entry source, subject and form scope. It does not render the entry, bind another subject or check the entry's visibility or permissions. Authorize the caller before reading sensitive values. For ordinary presentation settings, use `ctx.EntryState()` instead.

## Reading a subject

In the default mode, Filament for Laravel Go does not look up subject attributes by entry name or `DataPath()`. Use a typed `State()` callback instead. Without one or an explicit source, the entry has no state before its default.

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
				State(func(ctx *filament.Context) (any, error) {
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

Use `FromState(true)` to preview a field as the user types. To calculate a different value from form state, pass [expressions](expressions) to `State()` and `Default()`. Neither approach requires a live field:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewForm("edit").
	Schema([]filament.Component{
		filament.NewTextInput("address.city"),
		filament.NewSection("Preview").
			Schema(filament.NewSchema([]filament.Component{
				filament.NewTextEntry("city").
					Default("Unknown"),
				filament.NewTextEntry("delivery").
					State(filament.When(filament.State("address.city").Is("York"), "Local", "")).
					Default(filament.When(filament.State("address.city").Is("Bath"), "Courier", "Standard")),
			}).
				FromState(true).
				DataPath("address")),
	})
```

The delivery entry shows `Local` for York. For other cities the entry state is blank, so the browser applies the default: `Courier` for Bath and `Standard` elsewhere. Expressions passed to `State()` work without `FromState(true)` too.

`filament.State("address.city")` reads the field relative to the current container. In a repeater, each item reads its own fields. `DataPath()` only prefixes the entry lookup, not the state paths in expressions.

`FromState(true)` reads only declared fields sent to the browser. Undeclared paths, withheld fields, lists and objects count as missing. Filament never falls back to schema data or a subject. Record selectors carried as repeater metadata aren't fields either, but an [explicit expression](expressions#building-expressions) can read them.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `ResolveState()` treats a direct `FromState(true)` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `ctx.Get("city")`.

The server resolves the initial entry state and any needed default. If a fixed value, schema data or a `State()` callback supplies blank state, the browser can still follow a `Default()` expression. If the state is filled, Filament omits that expression.

`State()` and presentation callbacks run only on the server. Make the fields they depend on [live](../forms/live-updates) to recalculate as the user edits them. Here the server calculates the summary while the browser updates its label immediately:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewForm("edit").
	Schema([]filament.Component{
		filament.NewTextInput("city").
			Live(true),
		filament.NewTextEntry("summary").
			State(func(ctx *filament.Context) (any, error) {
				return "City: " + ctx.String("city"), nil
			}).
			Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
	})
```

Only `city` is submitted. A value sent by the browser as `summary` does not become the entry's state.

## Presenting a value

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextEntry("contact").
	State("Ada").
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
	State("Ada").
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
	State(4).
	Maximum(5)
```

Custom prop callbacks can read `ctx.EntryState()` too. You can use the same keys, visibility settings, schemas, slots and [component methods](custom-components#adding-methods) as other components. Register `score` with the [matching React renderer](../../../ui/docs/07-entries.md#creating-a-custom-entry).
