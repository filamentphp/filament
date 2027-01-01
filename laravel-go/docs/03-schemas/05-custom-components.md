---
title: Custom components
---

## Introduction

You may build your own schema components with a Go type and a React renderer.

## Building custom components

Implement `Component`, and return the type of its React renderer and its JSON-compatible props from `Node()`:

```go
import "github.com/filamentphp/filament-laravel-go"

type Badge struct{ Label string }

var _ filament.Component = Badge{}

func (b Badge) Node() filament.Node {
	return filament.Node{Type: "badge", Props: map[string]any{"label": b.Label}}
}
```

Register its React renderer under the same type, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains. Each `var _` line asserts the interface the type implements, so the build fails when a method's signature is wrong. Keep each custom component in its own file, named after its type, and give the ones several panels share their own package under `filament/`.

You may work out the props each time the page renders by also implementing `Renderer`. Its `Render()` receives the [`Context`](../forms/overview#field-callbacks), with the request and the values of the form around the component:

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

To give your component the other components' settings, embed `filament.ComponentBase` with a pointer to your type, and set it in your constructor with `filament.NewComponentBase()`:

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

You may set the components inside it using `Schema()`, which also takes a callback that [works out its components](overview#working-out-components-from-the-forms-state). Its React renderer receives them already rendered, and fields inside them belong to the form around it:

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

It has the other components' settings, which the [schemas documentation](overview) explains: `Key()`, `StatePath()`, [`Hidden()`, `Visible()` and `Disabled()`](overview#hiding-components), and `AfterStateUpdated()`, which runs a [hook](../forms/live-updates#running-a-hook-on-a-component) after a field inside changes:

<DynamicSetting language="go" methods="Hidden() Visible() Disabled()" expressions="browser" />

```go
NewCard().
	Hidden(filament.State("type").Is("company").Not())
```

If your component can't render children, initialize the base with `filament.NewLeafComponentBase(component, "badge")` instead, and Filament rejects child schemas, named slots and child layout settings.

### Following expressions

To let a prop follow an [expression](expressions) in the browser, put a `filament.Prop` in the props that `Render()` returns:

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

You may give a keyed component that embeds `ComponentBase` a named surface, a [modal](../actions/modals) or slideover without a button, using `Surface()`. Unlike a slot, a surface is mounted separately, and its forms have their own drafts:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

NewCard().
	Key("history").
	Surface("details", schemas.NewModal().
		Heading("Details").
		Schema([]filament.Component{schemas.NewText("Only published revisions appear here.")}))
```

Its React renderer opens the surface with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). A name starts with an ASCII letter and contains only ASCII letters, digits, underscores and hyphens. Use `WithoutSurface("details")` to remove that surface. Its owner can't register methods named `prepareSurface`, `readSurface`, `surface` or `applySurface`.

Open surfaces stay open when the page renders again. To replace open instances when the content changes, change the surface's `Key()`. `Lazy(false)` sends the content, including its forms' values, with the page instead of loading it when the surface opens.

### Validating custom configuration

You may reject invalid configuration by implementing `filament.ValidatedComponent`, whose `Validate()` returns each problem as an error with a sentence about the component, joined with `errors.Join()`. Filament checks it at startup and when it resolves components, so it shouldn't run request callbacks:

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

Implement `filament.DisplayItemComponent` to repeat your component's `Schema()` for each item. Return the type of the wrapper around each item's children from `ItemType()`, and register a [React renderer](../../../ui/docs/03-custom-components.md#rendering-a-component) for both types:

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

Callbacks can read each item's key using `ctx.ItemKey()` and its position using `ctx.ItemIndex()`. Only the rendered children reach the browser, not the keys or subjects.

Item schemas can't contain fields, forms, actions, action groups, surfaces, persistence relationships or components with server methods. Named slots on the component render once, outside the items.

`ctx.DisplayItemsFromState()` [previews](../infolists/overview#showing-entries-alongside-fields) a collection field. The path is relative to the current form container, so use `"../members"` for its parent or `"/members"` for the form root. The rows follow the collection as the user changes it, and only fields sent to the browser supply their values.

For server-owned data, return `filament.NewDisplayItems(records)` instead, passing a slice, array or string-keyed map of maps or structs. Each item becomes the subject of its children. Authorize the data and limit its number of rows, which `items.Len()` counts, before returning it. Set `items.Columns = filament.NewColumns(2)` to arrange the items in a grid, and `Columns()` on the component arranges each item's children.

To check each item's number of immediate components, including hidden ones, implement `filament.ItemSchemaValidator` with `ValidateItemSchema(componentCount int) error`. This also works for [custom collection fields](../forms/custom-fields#building-collection-fields).

### Reading the page's filters

A custom component may read the [page's filters](../panels/pages#filtering-the-pages-data) in `Render()` using `ctx.PageFilters()`. Give it a `Key()` so Filament can refresh it when the filters change:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

type RevenueCard struct {
	filament.ComponentBase[*RevenueCard]
}

var _ filament.Renderer = (*RevenueCard)(nil)

func NewRevenueCard() *RevenueCard {
	card := &RevenueCard{}
	card.ComponentBase = filament.NewLeafComponentBase(card, "revenue card")

	return card
}

func (*RevenueCard) Node() filament.Node {
	return filament.Node{Type: "revenue-card", Props: map[string]any{}}
}

func (*RevenueCard) Render(ctx *filament.Context) (filament.Node, error) {
	filters, err := ctx.PageFilters()
	if err != nil {
		return filament.Node{}, err
	}
	query, err := ctx.NewQuery[models.Order]()
	if err != nil {
		return filament.Node{}, err
	}
	if date, _ := filters["startDate"].(string); date != "" {
		query = query.WhereDate("created_at", ">=", date)
	}
	total, err := query.Sum[int64](ctx, "total")
	if err != nil {
		return filament.Node{}, err
	}

	return filament.Node{Type: "revenue-card", Props: map[string]any{"total": total}}, nil
}

var _ = NewRevenueCard().
	Key("revenue")
```

The component must be read-only. Its React renderer receives the new props after each refresh, so it doesn't need to read the filters itself.

### Adding server methods

You may add methods that the React renderer calls on the server by implementing `MethodComponent`. The component embeds `ComponentBase` and needs a [key](overview#setting-component-keys). `Methods()` returns named handlers created with `NewMethod()`, which only reads the form's state, or `NewWriteMethod()`, which changes it. Each receives the `Context` and typed JSON arguments, and returns a JSON-compatible result:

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
	}
}
```

This example only uppercases and escapes the text; a real Markdown preview must return sanitized HTML.

Arguments that don't fit the type fail with a `422`. Each field is required unless it's a pointer or tagged `omitempty` or `omitzero`. A method without arguments takes `struct{}`.

A reading method may run alongside the form's other requests, so it only reads the form's state.

To return props from a method such as `getBadge` for a [lazy-loaded tab badge](tabs#lazy-loading-tab-badges), use `filament.PrepareProps(ctx, props)`. It resolves each `Prop` in the component's state scope and returns `props` alongside any `expressions` the browser can follow.

Filament reserves `filament:authorizeRealtime`, `filament:refreshSubject`, `filament:authorizeForm` and `filament:refreshForm` for [real-time updates](realtime) and [refreshing a form](../actions/overview#refreshing-a-form). It reserves `filament:presence` for [presence](presence), `filament:refresh` for [polling](polling) and `filament:load` for [lazy loading](overview#lazy-loading-a-read-only-component).

### Changing the form's state from a method

Use `NewWriteMethod()` to change the form's state. For example, add `NewTemplatePicker()` to a form with a `site_name` field and register its [React renderer](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method):

```go
import "github.com/filamentphp/filament-laravel-go"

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

A writing method runs after the updated fields' hooks and renders the form again. A hidden component's methods fail with a `404`, and a disabled component's writing methods fail with a `403`.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so validate them and authorize the user from the request, as [authorizing users](../security/authorizing-users) explains.

### Using a dropdown to update a field

You may use Filament's [dropdown and loading indicator](../../../ui/docs/13-shared-controls.md#opening-a-dropdown-from-a-custom-component) in a custom renderer. For example, add `NewAssignTeam()` to a form with a `team` field. Its `assign` method accepts either of the two teams offered by the menu:

```go
import (
	"net/http"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/web"
)

type AssignTeam struct {
	filament.ComponentBase[*AssignTeam]
}

var _ filament.MethodComponent = (*AssignTeam)(nil)

func NewAssignTeam() *AssignTeam {
	assignment := &AssignTeam{}
	assignment.ComponentBase = filament.NewComponentBase(assignment)

	return assignment.Key("assignment")
}

func (*AssignTeam) Node() filament.Node {
	return filament.Node{Type: "assign-team", Props: map[string]any{}}
}

func (*AssignTeam) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"assign": filament.NewWriteMethod(func(ctx *filament.Context, arguments struct {
			Team string `json:"team"`
		}) (any, error) {
			if arguments.Team != "Finance" && arguments.Team != "Support" {
				return nil, web.Errorf(http.StatusUnprocessableEntity, "The selected team is invalid.")
			}

			ctx.Set("team", arguments.Team)

			return nil, nil
		}),
	}
}
```

You may also use the same controls on [your own application pages](../../../ui/docs/13-shared-controls.md#paginating-an-application-page) without a schema.

### Validating part of a form

In a writing method, return the error from `ctx.ValidateSchema("order.checkout.delivery")` to validate the fields inside a component without submitting the form. Choose the [component key](overview#setting-component-keys) on the server. Use `.` for the component that owns the method or `./delivery` for its child, even inside a repeater item.

By default, pending `AfterStateUpdated()` hooks on parent components and the form run after the method. Use `SettleUpdates(true)` to run them first so the method validates the updated draft:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type DeliverySection struct {
	*schemas.Section
}

var _ filament.MethodComponent = (*DeliverySection)(nil)

func NewDeliverySection() *DeliverySection {
	section := schemas.NewSection("Delivery").
		Key("delivery").
		Schema(filament.NewSchema(
			forms.NewTextInput("postcode").
				Required(true),
		))

	return &DeliverySection{Section: section}
}

func (*DeliverySection) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"check": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return nil, ctx.ValidateSchema(".")
		}).
			SettleUpdates(true),
	}
}
```
