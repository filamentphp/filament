---
title: Overview
---

## Introduction

A schema is a list of components that make up a page's content, or the content of another component:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

filament.NewPage("dashboard").
	Content([]filament.Component{
		schemas.NewSection("Welcome").
			Schema([]string{"Choose a page from the navigation to get started."}),
	})
```

Filament provides these components:

- [Sections](sections) group components under a heading.
- [Tabs](tabs) show one panel of components at a time.
- [Callouts](callouts) highlight instructions or feedback.
- [Empty states](empty-states) explain why there's no content and what to do next.
- [Charts](charts) show values and trends across one or more datasets.
- [Stats](stats) show labelled values with descriptions and small trend charts.
- [Inbox](inbox) shows outstanding work by person or group.
- The [collaboration center](collaboration-center) brings page and record discussions together.
- [Actions](../actions/overview) navigate, run server methods or open modal editors.
- [Infolist entries](../infolists/overview) display labelled, read-only values.
- [Text](primes) shows a paragraph.
- [Icons](primes#showing-an-icon) display a single icon with an optional tooltip.
- [Images](primes#showing-an-image) display an application-provided URL with alternative text.
- [Unordered lists](primes#showing-an-unordered-list) show components as bulleted items.
- [Forms](../forms/overview) hold fields, such as a [text input](../forms/text-input) or a [select](../forms/select).

You may also build your own [custom components](custom-components), and arrange components in columns with [layouts](layouts).

Schema components live in the `schemas` package; forms and fields live in the `forms` package. Every component implements `filament.Component`, so a `[]filament.Component` slice mixes them.

## Adding text to a schema

Pass a `[]string` to `Content()`, `Schema()` or `Components()` to show each string as escaped [text](primes). For [formatted text](primes#rendering-html), pass a `[]filament.HTMLString` instead.

To mix text with other components or style individual paragraphs, use `schemas.NewText()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Subscription").
	Schema([]filament.Component{
		schemas.NewText("Included in your plan:"),
		schemas.NewUnorderedList([]string{"Daily backups", "Priority support"}),
	})
```

## Setting component keys

The browser uses a component's key to call its [methods](custom-components) and to [render it again on its own](../forms/live-updates#rendering-only-some-components-again). Its absolute key joins the keys of the keyed components around it and its own key with `.`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// The text input's absolute key is `settings.billing.city`.
forms.NewForm("settings").
	Schema([]filament.Component{
		schemas.NewSection("Billing").
			Key("billing").
			Schema([]filament.Component{
				forms.NewTextInput("city"),
			}),
	})
```

- A form's key is the one you pass to `forms.NewForm()`, unless you replace it with `Key()`.
- A field's key is its name, unless you set another with `Key()`.
- An entry uses its name when it needs a key, such as for slots, polling or [lazy loading](../infolists/overview#loading-entry-state-lazily).
- Components without a key, such as most sections, add nothing to the keys inside them.
- The page is the root, with no key.

Filament rejects two components with the same absolute key.

## Lazy loading a child schema

By default, Filament renders the whole schema when the page loads. To render a child schema when it comes into view, give its parent a [key](#setting-component-keys) and use `LazyLoaded(true)` on the child schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Customer details").
	Key("customerDetails").
	Schema(filament.NewSchema(
		forms.NewTextInput("name").
			Required(true),
		forms.NewTextInput("email").
			Email(),
	).LazyLoaded(true))
```

The heading appears immediately. The body waits until the section is open and the loading indicator enters the viewport. Nested lazy schemas load independently. If loading fails temporarily, the user can retry.

Filament still builds the form's field definitions, fills defaults, validates and submits the fields even if the user never opens the section. A validation error loads the affected schema so the user can correct it. Forms using `SubmitDirectly(true)` do not support lazy loading.

If a modal uses `Fill()` to populate a field when it opens, Filament renders the schemas containing that field and its form at opening time. Other lazy schemas still wait until they come into view.

### Customizing the loading placeholder

Use `LoadingPlaceholder()` to replace the spinner with decorative HTML. Use `WithoutLoadingPlaceholder()` to restore the default:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSchema().
	LazyLoaded(true).
	LoadingPlaceholder(filament.HTMLString(`<div class="customer-skeleton"></div>`))
```

Use `div`, `span`, `p`, `strong`, `em` or `br` elements and style them with CSS classes. Filament removes other elements and inline styles, and announces loading separately to screen readers.

## Lazy loading a read-only component

To delay a read-only component's display data, give it a key and use `LazyLoaded(true)` on the component itself. Filament still resolves the schema structure to find fields and route component methods. Put expensive queries in the callback that supplies the displayed value, outside the callback that builds the schema:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/date"
)

schemas.NewText(func(ctx *filament.Context) (string, error) {
	return date.Now(ctx).Format("15:04:05"), nil
}).
	Key("updatedTime").
	LazyLoaded(true).
	Poll(10 * time.Second)
```

Each load runs the page's middleware. Authorize the data you read in the callback. The component and its descendants must be read-only, as for [polling](polling).

For repeated display items, use `LazyLoaded()` on the collection itself or [load an entry's state lazily](../infolists/overview#loading-entry-state-lazily) inside each item.

Use `LazyLoadingPlaceholder()` on the component to customize its loading indicator. It accepts the same decorative HTML as a child schema's `LoadingPlaceholder()`. Use `WithoutLazyLoadingPlaceholder()` to restore the default indicator.

On a component or child schema, use `LazyLoaded(false)` to restore eager loading.

<DynamicSetting language="go" methods="LazyLoaded() LoadingPlaceholder() LazyLoadingPlaceholder()" expressions="none" />

## Nesting state

A field's state path is where its value lives in its form's state. It's the field's name, after the state paths of the components around it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// The text input's state path is `address.city`.
forms.NewForm("settings").
	Schema([]filament.Component{
		schemas.NewSection("Address").
			StatePath("address").
			Schema([]filament.Component{
				forms.NewTextInput("city"),
			}),
	})
```

The form's values, callbacks and validation errors all use state paths, so with `StatePath("address")` the submit handler receives `{"address": {"city": "York"}}`. Fields and forms have no `StatePath()` method.

The section also nests [read-only entries](../infolists/overview#sharing-a-subject-and-nesting-entries), so a `city` entry reads `address.city` from an inherited subject, even outside a form. If you bind a new subject on the section or its schema, the entry reads `city` from that subject instead.

Explicit keys and state paths are independent and take fixed values. A section's state path contributes to its [inferred key](sections#setting-a-sections-key).

### Sharing a state path between fields

Two fields may share a state path when their keys differ and they use the same browser state format, such as variants of a field shown one at a time:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

[]filament.Component{
	forms.NewTextInput("contact").
		Key("contact_email").
		Email().
		Visible(filament.State("method").Is("email")),
	forms.NewSelect("contact").
		Key("contact_team").
		Options([][2]string{
			{"sales", "Sales"},
			{"support", "Support"},
		}).
		Visible(filament.State("method").Is("team")),
}
```

Each field runs its own hook.

## Hiding components

You may hide a section, text or a custom component using the `Hidden()` method:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Advanced").
	Hidden(true)
```

Filament doesn't render a hidden component's content, and you can't call its methods while it's hidden.

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

For example, to show a section only for companies:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Company").
	Visible(func(ctx *filament.Context) (bool, error) {
		return ctx.String("billing_type") == "company", nil
	})
```

A custom component has the same methods by embedding `filament.ComponentBase`, as the [custom components documentation](custom-components) explains.

> [!WARNING]
> The form's state comes from the browser, so decide what a user may see or change from the request, as [authorizing users](../security/authorizing-users) explains.

## Disabling components

You may disable every field inside a section, or a custom component, using the `Disabled()` method:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Billing").
	Disabled(true)
```

Its fields keep their values, and their writing methods, such as a repeater's `add`, fail with a `403`.

<DynamicSetting language="go" methods="Disabled()" expressions="browser" />

## Working out components from the form's state

To work out the components of a section, unordered list or custom component from the form's state, pass a callback to `Schema()`. It returns a `[]string`, `[]filament.HTMLString`, `[]filament.Component` or `*filament.Schema`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
	Key("billing").
	Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		components := []filament.Component{
			forms.NewSelect("billing_type").
				Options([][2]string{
					{"person", "Person"},
					{"company", "Company"},
				}).
				Live(true),
		}

		if ctx.String("billing_type") == "company" {
			components = append(components, forms.NewTextInput("company_name").
				Required(true))
		}

		return components, nil
	})
```

Make the fields it reads [`Live()`](../forms/live-updates) to show the change at once.

To change only the layout, use [dynamic grid settings](layouts#changing-the-grid-with-form-state). If your callback also changes the components, you may return a `*filament.Schema` instead of the slice. Settings on the section override those on the returned schema.

Page and form schemas take fixed components only, so put a section inside them for components that change.

<DynamicSetting language="go" methods="Schema()" expressions="none" />

A field that appears starts with its [default](../forms/overview#setting-the-default-value-of-a-field), or its stored attribute when editing a [persisted record](../forms/persistence#mapping-allowed-attributes), and a field that disappears leaves the form's state, validation and submission. [Repeater item schemas](../forms/repeater#choosing-each-items-fields) also accept callbacks, resolved inside each item.
