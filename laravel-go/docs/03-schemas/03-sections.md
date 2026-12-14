---
title: Sections
---

## Introduction

A section groups components under a heading:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("General").
	Schema([]filament.Component{
		forms.NewTextInput("site_name"),
	})
```

## Adding a description

You may set the text shown under the heading using the `Description()` method. An empty description is left out:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Billing").
	Description("Invoices are sent to this address.")
```

You may change the heading using the `Heading()` method.

<DynamicSetting language="go" methods="Heading() Description()" expressions="browser" />

## Setting the heading level

Sections use an `h2` heading by default. Use `HeadingLevel()` with `schemas.HeadingLevelH1` through `schemas.HeadingLevelH6` to match the surrounding document hierarchy. This changes semantics, not typography:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Billing").
	HeadingLevel(schemas.HeadingLevelH3)
```

<DynamicSetting language="go" methods="HeadingLevel()" expressions="browser" />

Choose heading levels appropriate to your page; sections do not infer levels from nesting. Unsupported levels return a rendering error.

## Rendering a headerless card

Pass an empty heading to keep the card without a heading:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("").
	Schema([]filament.Component{forms.NewTextInput("reference")})
```

A description can appear without a heading. When heading, description and header schema content are all empty, the entire header is omitted unless the section is collapsible and needs a disclosure button. The card and its fields participate in the form normally.

## Placing the heading beside the content

Use `Aside(true)` to place the heading and description beside the card when the section is at least `64rem` wide. Narrower sections keep the heading above the card, even on a wide screen:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
	Description("Choose where invoices are sent.").
	Aside(true).
	Schema([]filament.Component{
		forms.NewTextInput("billing_email").
			Email(),
	})
```

<DynamicSetting language="go" methods="Aside()" expressions="browser" />

Use `Aside(false)` to restore the standard card. Without header content or a disclosure button, it renders as a headerless card. Changing presentation does not clear child field values. This setting does not configure columns inside the section.

## Collapsing sections

Use `Collapsible(true)` to let the user expand and collapse a section, and `Collapsed(true)` to start it collapsed:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
    Key("billing").
    Collapsible(true).
    Collapsed(true).
    CollapsePersistenceKey("billing-preferences").
    Schema([]filament.Component{forms.NewTextInput("billing_email").Email()})
```

Both flags default to `false`. Each setter replaces only its own setting: `Collapsed(true)` does not enable `Collapsible()`, and `Collapsible(false)` does not reset the initial collapsed state. `Collapsed()` is an initial presentation default, not a command that overrides the user's browser choice on every server response.

<DynamicSetting language="go" methods="Collapsible() Collapsed() CollapsePersistenceKey()" expressions="browser" />

The persistence setting takes a `string`, a `*string`, a callback returning `(*string, error)`, or an `Expression[*string]`. Plain strings configure a fixed key without a pointer wrapper. Use `(*string)(nil)` or an empty string to clear it.

Persistence is opt-in. Give the section an explicit, stable `Key()` and a nonempty `CollapsePersistenceKey()`. The browser scopes that identity by panel ID, page URL pathname and the section's absolute component key; headings never provide identity. Changing the heading does not reset the preference. Use distinct keys for distinct sections, and change the persistence identity when you intentionally want a fresh preference. A `nil` (the default) or empty persistence key means no browser storage.

Inside a repeater, the absolute component key includes the item key. If item keys come from list positions, a different record may inherit the preference after you reorder and reload the list. Only persist a per-record preference when the item key stays with the record.

The browser remembers the user's expansion choice in `localStorage` on a best-effort basis. Storage can be unavailable or cleared; it is not server-side or cross-device state. A remembered choice takes precedence over the initial collapsed default. Do not put secrets in persistence identities.

Collapsing is presentation only, not authorization or lazy loading. The server still builds the children, including header and footer schemas, and their fields still fill, validate and submit. Protect sensitive data with server authorization rather than collapsing it.

## Composing headers and footers

Use `Header()` to add components below the heading and description, and `Footer()` to add them below the body:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
	Key("billing").
	Header([]filament.Component{
		schemas.NewText("Monthly plan").
			Key("summary"),
	}).
	Schema([]filament.Component{schemas.NewText("Your current subscription.")}).
	Footer([]filament.Component{
		schemas.NewText("Prices exclude tax.").
			Key("summary"),
	})
```

Both methods accept a component slice, a `*filament.Schema` with its own columns, or a callback returning either with an error. Each call replaces only that position; an empty schema clears it. Callbacks read the section's child state scope, while components inside a slot read its nested scope. Put browser expressions on those components, not on the schema.

<DynamicSetting language="go" methods="Header() Footer()" expressions="none" />

Give sections distinct keys when they share slot names under the same keyed ancestor. Use separate state paths too when their fields have the same name; a key alone does not change state paths.

Named slots are ordinary schema containers. Their children participate in defaults, visibility, disabling, validation, update hooks, methods and partial renders. The slot name adds a level to both keys and state paths: the summaries above have keys `billing.header.summary` and `billing.footer.summary`. Inside a section with `StatePath("billing")`, a header field named `note` has state path `billing.header.note`; its callback reads `../mode` to reach a body field named `mode`. Repeated items retain their own scope. Form state, validation and submission still belong to the enclosing form.

Custom layout components use `Slot("name", schema)` through `ComponentBase`, and render named content through the [shared registry](../../../ui/docs/03-custom-components.md#rendering-named-slots). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Give body components different keys from slot containers to avoid duplicate absolute keys. Built-in fields, forms and `schemas.Text` do not accept named slots.

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `Key()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewSection("Billing").
	Key("billing")
```

## Nesting the state of fields

Use `StatePath()` to nest fields and [entry lookups](../infolists/overview#sharing-a-subject-and-nesting-entries) inside a section. Here a `city` field has the state path `address.city`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Address").
	StatePath("address").
	Schema([]filament.Component{forms.NewTextInput("city")})
```

## Hiding, disabling and working out the components

Sections have `Hidden()`, `Visible()`, `Disabled()` and `Schema()`, which the [schemas documentation](overview#hiding-components) explains, including their callback and expression support.

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `AfterStateUpdated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
