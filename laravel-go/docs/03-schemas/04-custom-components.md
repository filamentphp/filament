---
title: Custom components
---

## Introduction

You may build your own schema components with a Go type and a React renderer.

## Building custom components

Implement `Component`, whose `Node()` returns the frontend type of its React renderer and JSON-compatible props:

```go
import "github.com/filamentphp/filament-laravel-go"

type Badge struct{ Label string }

var _ filament.Component = Badge{}

func (b Badge) Node() filament.Node {
	return filament.Node{Type: "badge", Props: map[string]any{"label": b.Label}}
}
```

Register its React renderer under the same `type`, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains. Each `var _` line asserts the interface the type implements, so the build fails when a method's signature is wrong instead of the type silently losing that ability. Keep each custom component in its own file, named after its type. With several panels, give the ones they share their own package under `filament/`.

You may work out the props each time the page renders by also implementing `Renderer`. Its `Render()` receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component, which are empty outside a form:

```go
import "github.com/filamentphp/filament-laravel-go"

type Greeting struct{}

var _ filament.Renderer = Greeting{}

func (Greeting) Node() filament.Node {
	return filament.Node{Type: "greeting", Props: map[string]any{"name": ""}}
}

func (Greeting) Render(ctx *filament.Context) (filament.Node, error) {
	return filament.Node{Type: "greeting", Props: map[string]any{"name": ctx.String("name")}}, nil
}
```

To share the other components' settings, embed `filament.ComponentBase`, as `schemas.Section` does. Embed it with a pointer to your type, and set it in your constructor with `filament.NewComponentBase()`, so its setters return your type and chain with your own:

```go
import "github.com/filamentphp/filament-laravel-go"

type Card struct {
	filament.ComponentBase[*Card]
}

var _ filament.Component = (*Card)(nil)

func NewCard() *Card {
	card := &Card{}
	card.ComponentBase = filament.NewComponentBase(card)

	return card
}

func (*Card) Node() filament.Node {
	return filament.Node{Type: "card", Props: map[string]any{}}
}
```

Its `Schema()` method sets the components inside it, which its React renderer receives already rendered. It also takes a callback that [works out its components](overview#working-out-components-from-the-forms-state) from the form's state. Fields inside it render, validate and submit as part of the form around it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

NewCard().
	Schema([]filament.Component{
		forms.NewTextInput("company_name"),
	})
```

<DynamicSetting language="go" methods="Schema()" expressions="none" />

`ComponentBase` also provides the settings the [schemas documentation](overview) explains: `Key()`, `StatePath()`, [`Hidden()`, `Visible()` and `Disabled()`](overview#hiding-components), and `AfterStateUpdated()`, which runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside changes:

<DynamicSetting language="go" methods="Hidden() Visible() Disabled()" expressions="browser" />

```go
NewCard().
	Hidden(filament.State("type").Is("company").Not())
```

A component that only shows content doesn't need to embed `ComponentBase`. If it needs shared settings such as visibility but can't render children, initialize the base with `filament.NewLeafComponentBase(component, "badge")` instead. Filament then rejects child schemas, named slots and child layout settings when it resolves the component.

### Following expressions

You may let a prop follow an [expression](expressions), or a callback, by putting a `filament.Prop` in the map of props `Render()` returns. The form replaces it with its value, and sends the browser its expression, which works it out as the user types:

```go
import "github.com/filamentphp/filament-laravel-go"

type Badge struct {
	label filament.Prop[string]
}

var _ filament.Renderer = (*Badge)(nil)

func (b *Badge) Label[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Badge {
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

### Owning separately mounted content

Any keyed component that embeds `ComponentBase` can own a named surface. Use `Surface()` to register a [modal](../actions/modals) without a hidden button. Unlike a slot, a surface has its own lifetime and isolated form drafts:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

NewCard().
	Key("history").
	Surface("details", actions.NewModal().
		Heading("Details").
		Schema([]filament.Component{schemas.NewText("Only published revisions appear here.")}))
```

Its React renderer opens the content with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). Names must start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. `Surface()` replaces the configuration with the same name; pass `nil` to remove it. Owners reserve `prepareSurface`, `readSurface`, `surface` and `applySurface` for transport. Form and field owners use the same API.

### Validating custom configuration

You may reject invalid configuration by implementing `filament.ValidatedComponent`, whose `Validate()` returns an error for each problem as a sentence about the component, joined with `errors.Join()`. A component that embeds `ComponentBase` reads its settings with `GetKey()`, `GetStatePath()`, `GetSchema()` and `HasDynamicSchema()`. Filament reports problems at startup, and fails a request when a component that a `Schema()` callback returns has one. Checks shouldn't run request callbacks:

```go
import (
	"errors"

	"github.com/filamentphp/filament-laravel-go"
)

type Banner struct {
	tone string
}

var _ filament.ValidatedComponent = (*Banner)(nil)

func (b *Banner) Node() filament.Node {
	return filament.Node{Type: "banner", Props: map[string]any{"tone": b.tone}}
}

func (b *Banner) Validate() error {
	if b.tone == "" {
		return errors.New("its tone is empty")
	}

	return nil
}
```

### Displaying read-only items

Implement `filament.DisplayItemComponent` to repeat a component's `Schema()` without adding fields to a form. `Node()` selects the outer renderer and `ItemType()` selects the wrapper around each item's children. For example, preview a collection field's rows in a directory:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

type Directory struct {
	filament.ComponentBase[*Directory]
}

var _ filament.DisplayItemComponent = (*Directory)(nil)

func NewDirectory() *Directory {
	directory := &Directory{}
	directory.ComponentBase = filament.NewComponentBase(directory)

	return directory.Schema([]filament.Component{
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("role"),
	})
}

func (*Directory) Node() filament.Node { return filament.Node{Type: "directory"} }

func (*Directory) ItemType() string { return "directory-row" }

func (*Directory) DisplayItems(ctx *filament.Context) (filament.DisplayItems, error) {
	return ctx.DisplayItemsFromState("members")
}
```

Register [React renderers](../../../ui/docs/03-custom-components.md#rendering-a-component) for both types. Each wrapper receives the rendered children, not the raw source or its key. Filament scopes the schema callback and child callbacks to each item, including `ctx.ItemKey()` and `ctx.ItemIndex()`. Item schemas can't contain fields, forms, actions, action groups, surfaces, components with server methods or persistence relationships. Named slots on the directory render once outside the items.

`ctx.DisplayItemsFromState()` previews only a declared collection sent to the browser. It follows changes to item order and membership and enables [form state lookups](../infolists/overview#showing-entries-alongside-fields) for child entries. Use `"/members"` for the form root or `"../members"` to leave one container. A dotted path counts as one level when a child reads `"../../"` to reach the collection's siblings. Treat form values and keys as untrusted. In an `MaxItemsForProcessing()` callback, the preview is always empty.

For server-owned data, return `filament.NewDisplayItems(records)` instead. Pass a slice, array or string-keyed map of maps or structs. Each item becomes the subject for its children. Authorize the data you display and bound the number of rows before returning them. Use `items.Len()` to check the count. Set `items.Columns = filament.NewColumns(2)` to arrange the rows in a grid; `Columns()` on the component arranges the children inside each row.

If your renderer requires a particular number of cells, implement `filament.ItemSchemaValidator` with `ValidateItemSchema(componentCount int) error`. Filament counts immediate components, including hidden ones. It checks fixed item schemas at startup when available and when rendering the collection, even if it's empty. If a callback defines each item's schema, Filament checks it when rendering that item. This also works for [custom collection fields](../forms/custom-fields#building-collection-fields).

### Adding server methods

Implement `MethodComponent` to expose server methods to your React renderer. Embed `ComponentBase` and set a [key](overview#setting-component-keys) so requests can address it. `Methods()` returns named handlers created with `NewMethod()`, which only reads, or `NewWriteMethod()`, which changes the form's state. Each receives the `Context` and typed JSON arguments, and returns a JSON-compatible result:

```go
import (
	"html"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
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
			return map[string]string{"html": html.EscapeString(strings.ToUpper(preview.Text))}, nil
		}),
		"reset": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("text", "")

			return nil, nil
		}),
	}
}
```

This example uppercases and escapes plain text. To render Markdown, use a parser and sanitize its HTML before sending it to a React component that renders HTML.

Arguments that don't fit the type fail with a `422`. At any depth, each field is required unless it's a pointer or tagged `omitempty` or `omitzero`. Only a pointer, an interface such as `any`, or a type with its own `UnmarshalJSON` other than `time.Time`, such as `json.RawMessage`, accepts a `null`. A method without arguments takes `struct{}`.

Field names bind case-insensitively, and unknown members are ignored, as in `encoding/json`. If several member names match one field, each value must independently satisfy its required-field, `null` and shape rules, even when merging those values could produce a valid final object.

Method requests follow the [panel's body limits](../panels/overview#calling-component-methods). Invalid JSON fails with `400`; a component key or method name longer than 1,024 bytes fails with `422`.

Reading methods may run alongside other form requests. They do not apply state changes or render the form again. A writing method runs in turn with the form's other changes: the hooks of the user's pending changes run first, then the method, then the hooks of the components around it. The browser receives the values that changed and the form rendered again. A writing method of a disabled component fails with a `403`. Its React renderer calls it with `useComponentMethod()`'s `write()`, as the [UI documentation](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method) explains.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.
