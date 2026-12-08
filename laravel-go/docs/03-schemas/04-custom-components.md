---
title: Custom components
---

## Introduction

A custom component has two halves: a React component that renders it, and a Go type that sends that component's props. The Go type implements `Component`, whose `Node()` returns a `filamentlaravel.Node` with the `type` of its React component and its props, which encode to a JSON object. The page adds the rest, such as the component's key and whether it's hidden:

```go
import "github.com/filamentphp/filament-laravel-go"

type Badge struct{ Label string }

var _ filamentlaravel.Component = Badge{}

func (b Badge) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "badge", Props: map[string]any{"label": b.Label}}
}
```

Then register the React half under the same `type`, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains.

Each `var _` line asserts the interface the type implements, so the build fails when a method's signature is wrong instead of the type silently losing that ability.

Keep each custom component in its own file, named after its type. With several panels, give the ones they share their own package under `filament/`.

## Rendering props for each request

You may work out a component's props each time the page renders by also implementing `Renderer`. Its `Render()` receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component, which are empty outside a form:

```go
import "github.com/filamentphp/filament-laravel-go"

type Greeting struct{}

var _ filamentlaravel.Renderer = Greeting{}

func (Greeting) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "greeting", Props: map[string]any{"name": ""}}
}

func (Greeting) Render(ctx *filamentlaravel.Context) (filamentlaravel.Node, error) {
	return filamentlaravel.Node{Type: "greeting", Props: map[string]any{"name": ctx.String("name")}}, nil
}
```

### Following expressions

You may let a prop follow an [expression](expressions), or a callback, by putting a `filamentlaravel.Prop` in the map of props `Render()` returns. The form replaces it with its value, and sends the browser its expression, which works it out as the user types:

```go
import "github.com/filamentphp/filament-laravel-go"

type Badge struct {
	label filamentlaravel.Prop[string]
}

func (b *Badge) Label[V string | func(*filamentlaravel.Context) (string, error) | filamentlaravel.Expression[string]](label V) *Badge {
	b.label = filamentlaravel.NewProp[string](label)

	return b
}

func (*Badge) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "badge", Props: map[string]any{}}
}

func (b *Badge) Render(*filamentlaravel.Context) (filamentlaravel.Node, error) {
	return filamentlaravel.Node{Type: "badge", Props: map[string]any{"label": b.label}}, nil
}
```

`filamentlaravel.MapProp()`, `filamentlaravel.ResolvedProp()` and `filamentlaravel.OrIfBlank()` cover props whose value needs converting, which the [custom fields documentation](../forms/custom-fields#adding-settings) explains.

## Holding other components

A component holds other components by embedding `filamentlaravel.ComponentBase`, as `Section` does. Embed it with a pointer to your type, and set it in your constructor with `filamentlaravel.NewComponentBase()`, so its setters return your type and chain with your own:

```go
import "github.com/filamentphp/filament-laravel-go"

type Card struct {
	filamentlaravel.ComponentBase[*Card]
}

func NewCard() *Card {
	card := &Card{}
	card.ComponentBase = filamentlaravel.NewComponentBase(card)

	return card
}

func (*Card) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "card", Props: map[string]any{}}
}
```

Its `Schema()` method sets the components inside it, which its React component receives already rendered. It also takes a callback that [works out its components](overview#working-out-components-from-the-forms-state) from the form's state. Fields inside it render, validate and submit as part of the form around it:

```go
NewCard().
	Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("company_name"),
	})
```

`ComponentBase` gives it every other method a section has too:

- `Key()` sets its [key](overview#keys), which its [methods](#adding-methods) need.
- `StatePath()` [nests the state](overview#state-paths) of the fields inside it.
- `AfterStateUpdated()` runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside it changes.

A component that only shows content doesn't need to embed it.

## Hiding and disabling a custom component

A component that embeds [`ComponentBase`](#holding-other-components) has the `Hidden()`, `Visible()` and `Disabled()` methods, which take a fixed value, a callback, or an [expression](expressions) that the browser follows as the user types. They work as a [section's](overview#hiding-components) do:

```go
NewCard().
	Hidden(filamentlaravel.State("type").Is("company").Not())
```

## Adding methods

A component gets methods that its React component calls on the server by implementing `MethodComponent`, such as to load data as the user types. `Methods()` returns its methods by name, which requests address by its [key](overview#keys), so it embeds [`ComponentBase`](#holding-other-components) and needs `Key()`. `NewMethod()` makes one from a function that receives the `Context` and the JSON arguments the browser sent, decoded into a type, and returns a result the browser receives as JSON:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

type MarkdownPreview struct {
	filamentlaravel.ComponentBase[*MarkdownPreview]
}

var _ filamentlaravel.MethodComponent = (*MarkdownPreview)(nil)

func NewMarkdownPreview() *MarkdownPreview {
	preview := &MarkdownPreview{}
	preview.ComponentBase = filamentlaravel.NewComponentBase(preview)

	return preview.Key("preview")
}

func (*MarkdownPreview) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "markdown-preview", Props: map[string]any{}}
}

func (*MarkdownPreview) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"render": filamentlaravel.NewMethod(func(_ *filamentlaravel.Context, preview struct {
			Text string `json:"text"`
		}) (map[string]string, error) {
			return map[string]string{"html": strings.ToUpper(preview.Text)}, nil
		}),
	}
}
```

This example only uppercases the text. A real preview must return sanitized HTML, since its React component renders it as HTML.

Arguments that don't fit the type fail with a `422`. At any depth, each field is required unless it's a pointer or tagged `omitempty` or `omitzero`. Only a pointer, an interface such as `any`, or a type with its own `UnmarshalJSON` other than `time.Time`, such as `json.RawMessage`, accepts a `null`. A method without arguments takes `struct{}`.

The server refuses a method request whose body is larger than 512 KB, or that holds more JSON values than the app's `SERVER_MAX_INPUT_VARS` setting allows, 1,000 by default, with a `413`. A body nested more than 64 levels deep, or that isn't valid JSON, fails with a `400`, and a component's key or a method's name longer than 1,024 bytes with a `422`.

Methods only read: they may run alongside the form's other requests, so changes they make to `ctx.State` are dropped, the user's pending changes stay pending, and nothing renders again.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.

### Changing the form's state from a method

You may add a method that changes the form's state with `NewWriteMethod()`, such as to fill fields from a template:

```go
import "github.com/filamentphp/filament-laravel-go"

type TemplatePicker struct {
	filamentlaravel.ComponentBase[*TemplatePicker]
}

var _ filamentlaravel.MethodComponent = (*TemplatePicker)(nil)

func NewTemplatePicker() *TemplatePicker {
	picker := &TemplatePicker{}
	picker.ComponentBase = filamentlaravel.NewComponentBase(picker)

	return picker.Key("template")
}

func (*TemplatePicker) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "template-picker", Props: map[string]any{}}
}

func (*TemplatePicker) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"apply": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			ctx.Set("site_name", "Acme Inc.")

			return nil, nil
		}),
	}
}
```

It runs in turn with the form's other changes: the hooks of the user's pending changes run first, then the method, then the hooks of the components around it. The browser receives the values that changed and the form rendered again. A writing method of a disabled component fails with a `403`.

Its React component calls it with `useComponentMethod()`'s `write()`, as the [UI documentation](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method) explains.
