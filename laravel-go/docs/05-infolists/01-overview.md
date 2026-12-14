---
title: Infolists
---

## Introduction

Infolists are a family of read-only entries you can use in ordinary [schemas](../schemas/overview), on their own or alongside [form fields](../forms/overview). You don't need a separate container. Use `infolists.NewTextEntry()` to display a labelled value as plain text:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema([]filament.Component{
	infolists.NewTextEntry("account_owner").
		State("Ada Lovelace"),
})
```

`State()` sets the value the entry displays. The name supplies a label, here `Account owner`, and a path into [structured data](#reading-structured-data) or, if you opt in, [form state](#showing-a-form-summary). An entry has no form state of its own to fill, validate, submit or save. Use `Key()` if you need a [component key](../schemas/overview#setting-component-keys).

Use a [repeatable entry](repeatable-entry) to display a schema for each item in a collection, as a list, grid or table.

Authorize access before returning data to the browser, including links, tooltips and children. Use a server callback for `Hidden()` or `Visible()` to withhold content. A [browser expression](../schemas/expressions) can hide content that the browser has already received. Never use form values as permission to show a record.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

## Reading structured data

Pass a `map[string]any` to `NewMapSubject()` and bind it with `Subject()` on a schema or component. Entries read their names from the nearest [subject](../forms/subjects) without a callback for each key. Filament takes a snapshot and sends only the selected values to the browser:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema([]filament.Component{
	infolists.NewTextEntry("plan"),
	infolists.NewTextEntry("contacts.0.display_name").
		Placeholder("No contact"),
}).
	Subject(filament.NewMapSubject(map[string]any{
		"plan": "Annual",
		"contacts": []any{map[string]any{"display_name": "Ada"}},
	}))
```

Dots descend into `map[string]any` and `[]any`. Use zero-based list positions like `0` and `1`, without signs or leading zeros. In maps, keys like `01` are literal. The second entry displays `Ada` with the label `Display name`, from the last segment.

For a text entry, select a string, finite number, boolean or `nil`. Selecting a record, map or list fails rendering. A missing path gives `nil`, not a value from a parent subject or form field. For request-specific values, bind `NewSubject[map[string]any]()` with a [resolver](../forms/subjects#resolving-and-authorizing-an-existing-record) returning `(*map[string]any, error)`. The same name lookup applies. For structs, use a [typed callback](#reading-a-subject).

## Sharing a subject and nesting entries

Use a layout's [state path](../schemas/overview#nesting-state) to nest fields and entries together. Set `InlineLabel(true)` on a schema to put labels beside values by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("account").
	Schema(filament.NewSchema([]filament.Component{
		infolists.NewTextEntry("name"),
		schemas.NewSection("Primary contact").
			StatePath("contacts.0").
			Schema(filament.NewSchema([]filament.Component{
				infolists.NewTextEntry("name"),
				infolists.NewTextEntry("region").
					InlineLabel(false),
			}).
				InlineLabel(true)),
	}).
		Subject(filament.NewMapSubject(map[string]any{
			"name": "Example Ltd",
			"contacts": []any{map[string]any{"name": "Ada", "region": "West"}},
		})))
```

The first `name` shows `Example Ltd`. The second shows `Ada` with its label beside it. `InlineLabel(false)` overrides the section's default for `region`.

An entry reads its name relative to the nearest subject. Nested `StatePath()` values combine. Binding a new subject on a layout or its body schema starts the lookup again inside that layout: with a new subject in the example above, the second entry reads `name`, not `contacts.0.name`. A named slot inherits its owner's subject, not the body schema's, and adds the slot name to the path. Each form starts fresh, without the page's subject or entry settings.

On a schema, `Subject()` replaces the subject for all its children and turns off inherited [form previews](#showing-a-form-summary). `Subject(nil)` clears the subject. On a component, `Subject()` keeps the inherited preview mode.

Use `FromState(true)` to preview fields or `FromState(false)` to read the subject again. Both keep the subject available to callbacks. A schema's own `FromState()` applies regardless of whether you call it before or after `Subject()`.

Entry names must be nonblank and cannot contain blank segments like `account..name`. The last segment must produce a nonblank label, so `___` is invalid. Invalid names panic when configured.

## Setting a default or placeholder

`Default()` supplies a value only when the original is missing, `nil`, empty text or entirely Unicode whitespace. A blank default also gives `nil`. `Placeholder()` supplies display text only when the result is `nil`. Filament preserves `0`, `"0"`, `false` and surrounding spaces on nonblank text.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("plan").
	Default("Standard").
	Tooltip(func(ctx *filament.Context) (string, error) {
		plan, _ := ctx.EntryState().(string)

		return "Plan: " + plan, nil
	})
```

`State()` overrides the schema's source, even with `State(nil)`. `State()` and `Default()` callbacks return `(any, error)`. In presentation callbacks, `ctx.EntryState()` returns the resolved entry state including the default, never the placeholder. Reading it does not run the `State()` callback again. `ctx.State` holds the whole surrounding `FormState`.

`ctx.EntryState()` preserves the Go type of the resolved scalar, including a named type such as `type CustomerID uint64` returned by an expression. The `state` prop uses the underlying scalar, not its custom string or JSON representation.

To avoid rounding in the browser, Filament sends integers outside the range `-9007199254740991` to `9007199254740991` as decimal strings in the `state` prop, fixed defaults and expression results. This also applies to integer `json.Number` values. When decoding JSON, use `Decoder.UseNumber()` to preserve large identifiers before passing them to `NewMapSubject()`.

<DynamicSetting language="go" methods="State() Default()" expressions="browser" />

In a [form summary](#showing-a-form-summary), the browser can follow both the entry state and its default. **Every branch of a browser expression and any fixed default in the rule are visible to the user, even when unused.** Use only strings, numbers, booleans or `nil` as results. Passing a callback to `Default()` keeps the entire state calculation on the server. The callback runs only when the entry state is blank.

<DynamicSetting language="go" methods="Placeholder() Tooltip()" expressions="browser" />

## Reusing a value in callbacks

Call `ResolveState(ctx)` to use the same calculation in visibility, a slot, a child schema or another component. For example, hide an absent plan and show a renewal note only for an annual plan:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func planDetails() *infolists.TextEntry {
	plan := infolists.NewTextEntry("plan")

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

			return []filament.Component{schemas.NewText("Renews once a year")}, nil
		})
}
```

Each explicit read evaluates the entry state and any needed default again, using the caller's entry source, subject and form scope. It does not render the entry, bind another subject or check the entry's visibility or permissions. Authorize the caller before reading sensitive values. For ordinary presentation settings, use `ctx.EntryState()` instead.

## Reading a subject

Filament looks up entry names automatically only on `map[string]any` subjects. It does not inspect struct fields or JSON tags. Use a typed `State()` callback to select a value from a struct.

Bind a [subject](../forms/subjects) on a section to share an authorized object with its entries. Supply a resolver that scopes the lookup to the current user and authorizes the read on every request. Read the object through `ctx.Subject[T]()` and return only the attribute you intend to display:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type Customer struct {
	DisplayName string
}

func customerDetails(resolveAuthorized func(*filament.Context) (*Customer, error)) *schemas.Section {
	return schemas.NewSection("Customer").
		Subject(filament.NewSubject[Customer]().
			ResolveUsing(resolveAuthorized)).
		Schema([]filament.Component{
			infolists.NewTextEntry("display_name").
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

You can read related data in the same callback or bind a related `Subject()` on a nested entry. The child resolver receives the parent's context. Once bound, `ctx.Subject[T]()` reads the child and `ctx.ParentSubject[Customer]()` reads its immediate owner.

An ordinary repeater's items inherit the surrounding subject. Filament does not append the repeater's field name or browser-supplied item key to the subject lookup. To display a separate object per item, bind an authorized subject on the item schema. Its resolver can read `ctx.ItemKey()` and `ctx.ItemIndex()` on both fixed and dynamic item schemas. Treat both as untrusted selectors, not record identities or permission to read records.

In a [relationship repeater](../forms/persistence#saving-owned-relationships), each item already has its own subject, which can be `nil` for a new item.

## Showing a form summary

Use `FromState(true)` to preview a field as the user types. To calculate a different value from form state, pass [expressions](../schemas/expressions) to `State()` and `Default()`. Neither approach requires a live field:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewForm("edit").
	Schema([]filament.Component{
		schemas.NewSection("Address").
			StatePath("address").
			Schema(filament.NewSchema([]filament.Component{
				forms.NewTextInput("city"),
				infolists.NewTextEntry("city").
					Default("Unknown"),
				infolists.NewTextEntry("delivery").
					State(filament.When(filament.State("city").Is("York"), "Local", "")).
					Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard")),
			}).
				FromState(true)),
	})
```

The delivery entry shows `Local` for York. For other cities the entry state is blank, so the browser applies the default: `Courier` for Bath and `Standard` elsewhere. Expressions passed to `State()` work without `FromState(true)` too.

Both the preview and `filament.State("city")` read the field at `address.city`. Field paths always use the full form container, even when you bind another subject. In a repeater, each item reads its own fields.

`FromState(true)` reads only declared fields sent to the browser. For text entries, undeclared paths, withheld fields, lists and objects count as missing. Use a [repeatable entry to preview a repeater](repeatable-entry#previewing-a-repeater). Filament never falls back to the subject. Record selectors carried as repeater metadata aren't fields either, but an [explicit expression](../schemas/expressions#building-expressions) can read them.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `ResolveState()` treats a direct `FromState(true)` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `ctx.Get("city")`.

If you call `ResolveState()` in those callbacks, an expression in `State()` or `Default()` can read server-only fields. The same expression on a rendered entry reads those fields as `null`. Don't pass the callback result to the browser unless the user may see it.

The server resolves the initial entry state and any needed default. If a fixed value, map subject or a `State()` callback supplies blank state, the browser can still follow a `Default()` expression. If the state is filled, Filament omits that expression.

`State()` and presentation callbacks run only on the server. Make the fields they depend on [live](../forms/live-updates) to recalculate as the user edits them. Here the server calculates the summary while the browser updates its label immediately:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

forms.NewForm("edit").
	Schema([]filament.Component{
		forms.NewTextInput("city").
			Live(true),
		infolists.NewTextEntry("summary").
			State(func(ctx *filament.Context) (any, error) {
				return "City: " + ctx.String("city"), nil
			}).
			Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
	})
```

Only `city` is submitted. A value sent by the browser as `summary` does not become the entry's state.

## Presenting a value

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewTextEntry("contact").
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

Use `Slot()` for a named position and `Schema()` for extra content below a text entry's value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

infolists.NewTextEntry("contact").
	Key("contact").
	State("Ada").
	Slot("belowLabel", []filament.Component{schemas.NewText("Primary contact")}).
	Schema([]filament.Component{schemas.NewText("Available on weekdays")})
```

Choose `aboveLabel`, `beforeLabel`, `afterLabel` or `belowLabel` around the label, and `aboveContent`, `beforeContent`, `afterContent` or `belowContent` around the value. The body follows `belowContent`. Slots nest keys and state paths under the slot name. Fields you place inside the entry still participate in the surrounding form.

<DynamicSetting language="go" methods="Slot() Schema()" expressions="none" />

## Creating a custom entry

Embed `EntryBase` in a [custom component](../schemas/custom-components). Call `EntryProps(ctx)` once from `Render()` to get the common props, then add your own settings. For example, a `score` entry adds a numeric `maximum`:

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

Custom prop callbacks can read `ctx.EntryState()` too. You can use the same keys, visibility settings, schemas, slots and [component methods](../schemas/custom-components#adding-methods) as other components. Register `score` with the [matching React renderer](../../../ui/docs/07-infolists.md#creating-a-custom-entry).
