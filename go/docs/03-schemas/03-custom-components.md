---
title: Custom components
---

## Introduction

A custom component has two halves: a React component that renders it, and a Go type that sends that component's props. The Go type implements `Component`, whose `Node()` returns the `type` of its React component and its props, which encode to JSON:

```go
import "github.com/filamentphp/filament-go"

type Badge struct{ Label string }

var _ filament.Component = Badge{}

func (b Badge) Node() filament.Node {
	return filament.Node{Type: "badge", Props: map[string]any{"label": b.Label}}
}
```

Then register the React half under the same `type`, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains.

Each `var _` line asserts the interface the type implements, so the build fails when a method's signature is wrong instead of the type silently losing that ability.

Keep each custom component in its own file, named after its type. With several panels, give the ones they share their own package under `filament/`.

## Rendering props for each request

You may work out a component's props each time the page renders by also implementing `Renderer`. Its `Render()` receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component, which are empty outside a form:

```go
import "github.com/filamentphp/filament-go"

type Greeting struct{}

var _ filament.Renderer = Greeting{}

func (Greeting) Node() filament.Node {
	return filament.Node{Type: "greeting", Props: map[string]any{"name": ""}}
}

func (Greeting) Render(ctx *filament.Context) (filament.Node, error) {
	return filament.Node{Type: "greeting", Props: map[string]any{"name": ctx.String("name")}}, nil
}
```

### Following conditions

You may let a prop follow a [condition](overview#working-out-settings-from-the-forms-state), or a callback, by putting a `filament.Prop` in the map of props `Render()` returns. The form replaces it with its value, and sends the browser its condition, which works it out as the user types:

```go
import "github.com/filamentphp/filament-go"

type Badge struct {
	label filament.Prop[string]
}

func (b *Badge) Label[V string | func(*filament.Context) (string, error) | filament.Expr[string]](label V) *Badge {
	b.label = filament.NewProp[string](label)

	return b
}

func (*Badge) Node() filament.Node {
	return filament.Node{Type: "badge", Props: map[string]any{}}
}

func (b *Badge) Render(*filament.Context) (filament.Node, error) {
	return filament.Node{Type: "badge", Props: map[string]any{"label": b.label}}, nil
}
```

`filament.MapProp()`, `filament.ResolvedProp()` and `filament.OrIfBlank()` cover props whose value needs converting, which the [custom fields documentation](../forms/custom-fields#adding-settings) explains.

## Holding other components

A component holds other components by embedding `filament.ComponentBase`, as `Section` does. Embed it with a pointer to your type, and set it in your constructor with `filament.NewComponentBase()`, so its setters return your type and chain with your own:

```go
import "github.com/filamentphp/filament-go"

type Card struct {
	filament.ComponentBase[*Card]
}

func NewCard() *Card {
	card := &Card{}
	card.ComponentBase = filament.NewComponentBase(card)

	return card
}

func (*Card) Node() filament.Node {
	return filament.Node{Type: "card", Props: map[string]any{}}
}
```

Its `Schema()` method sets the components inside it, which its React component receives already rendered. Fields inside it render, validate and submit as part of the form around it:

```go
NewCard().
	Schema(
		filament.NewTextInput("company_name"),
	)
```

`ComponentBase` gives it every other method a section has too:

- `Key()` sets its [key](overview#keys), which its [methods](#adding-methods) need.
- `StatePath()` [nests the state](overview#state-paths) of the fields inside it.
- `SchemaUsing()` [works out its components](overview#working-out-components-from-the-forms-state) from the form's state.
- `AfterStateUpdated()` runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside it changes.

A component that only shows content doesn't need to embed it.

## Hiding and disabling a custom component

A component that embeds [`ComponentBase`](#holding-other-components) has the `Hidden()`, `Visible()` and `Disabled()` methods, which take a fixed value, a callback, or a [condition](overview#working-out-settings-from-the-forms-state) that the browser follows as the user types. They work as a [section's](overview#hiding-components) do:

```go
NewCard().
	Hidden(filament.State("type").Eq("company").Not())
```

## Adding methods

A component gets methods that its React component calls on the server by implementing `MethodComponent`, such as to load data as the user types. `Methods()` returns its methods by name, which requests address by its [key](overview#keys), so it embeds [`ComponentBase`](#holding-other-components) and needs `Key()`. `NewMethod()` makes one from a function that receives the `Context` and the JSON arguments the browser sent, decoded into a type, and returns a result the browser receives as JSON:

```go
import (
	"strings"

	"github.com/filamentphp/filament-go"
)

type MarkdownPreview struct {
	filament.ComponentBase[*MarkdownPreview]
}

var _ filament.MethodComponent = (*MarkdownPreview)(nil)

func NewMarkdownPreview() *MarkdownPreview {
	preview := &MarkdownPreview{}
	preview.ComponentBase = filament.NewComponentBase(preview)

	return preview.Key("preview")
}

func (*MarkdownPreview) Node() filament.Node {
	return filament.Node{Type: "markdown-preview", Props: map[string]any{}}
}

func (*MarkdownPreview) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"render": filament.NewMethod(func(_ *filament.Context, preview struct {
			Text string `json:"text"`
		}) (map[string]string, error) {
			return map[string]string{"html": strings.ToUpper(preview.Text)}, nil
		}),
	}
}
```

This example only uppercases the text. A real preview must return sanitized HTML, since its React component renders it as HTML.

Arguments that don't fit the type fail with a `422`. At any depth, each field is required unless it's a pointer or tagged `omitempty` or `omitzero`, and only a pointer, an interface such as `any`, or a type with its own `UnmarshalJSON` other than `time.Time`, such as `json.RawMessage`, accepts a `null`, as in Rust. A method without arguments takes `struct{}`.

Methods only read: they may run alongside the form's other requests, so changes they make to `ctx.State` are dropped, the user's pending changes stay pending, and nothing renders again.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so authorize the user from the request in `ctx` before querying with them.

### Changing the form's state from a method

You may add a method that changes the form's state with `NewWriteMethod()`, such as to fill fields from a template:

```go
import "github.com/filamentphp/filament-go"

type TemplatePicker struct {
	filament.ComponentBase[*TemplatePicker]
}

var _ filament.MethodComponent = (*TemplatePicker)(nil)

func NewTemplatePicker() *TemplatePicker {
	picker := &TemplatePicker{}
	picker.ComponentBase = filament.NewComponentBase(picker)

	return picker.Key("template")
}

func (*TemplatePicker) Node() filament.Node {
	return filament.Node{Type: "template-picker", Props: map[string]any{}}
}

func (*TemplatePicker) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"apply": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("site_name", "Acme Inc.")

			return nil, nil
		}),
	}
}
```

It runs in turn with the form's other changes: the hooks of the user's pending changes run first, then the method, then the hooks of the components around it. The browser receives the values that changed and the form rendered again. A writing method of a disabled component fails with a `403`.

> [!WARNING]
> The frontend has no public hook for a custom component to call its writing methods through the form yet, so only Filament's own components, such as the repeater, use them. Visit the [UI documentation](../../../ui/docs/03-custom-components.md#calling-methods-on-the-server) for details.
