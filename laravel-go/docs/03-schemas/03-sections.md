---
title: Sections
---

## Introduction

A section groups components under a heading:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("General").Schema([]filament.Component{filament.NewTextInput("site_name")})
```

## Adding a description

You may set the text shown under the heading using the `Description()` method. An empty description is left out:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Billing").
	Description("Invoices are sent to this address.")
```

You may change the heading using the `Heading()` method.

<DynamicSetting language="go" methods="Heading() Description()" expressions="browser" />

## Setting the heading level

Sections use an `h2` heading by default. Use `HeadingLevel()` with `HeadingLevelH1` through `HeadingLevelH6` to match the surrounding document hierarchy. This changes semantics, not typography:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Billing").
    HeadingLevel(filament.HeadingLevelH3)
```

The setting also takes a callback returning a `HeadingLevel` or an [expression](expressions). Choose heading levels appropriate to your page; sections do not infer levels from nesting. Unsupported levels return a rendering error.

## Rendering a headerless card

Pass an empty heading to keep the card without a heading:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("").
    Schema([]filament.Component{filament.NewTextInput("reference")})
```

A description can appear without a heading. When both are empty or whitespace, the entire header is omitted. The card and its fields remain visible and participate in the form normally.

## Placing the heading beside the content

Use `Aside(true)` for a settings section with its heading and description beside the content card when the section's available width is at least `64rem` (1024px at the default root font size). Below that width they appear above the card, in the same reading order. This uses a container query, so a section inside a narrow column stays stacked even on a wide screen:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Billing").
    Description("Choose where invoices are sent.").
    Aside(true).
    Schema([]filament.Component{filament.NewTextInput("billing_email").Email()})
```

The setting also takes a callback or an [expression](expressions); `Aside(false)` restores the standard card. Without header content, it renders as a headerless card. Changing presentation does not clear child field values. This setting does not configure columns inside the section.

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `Key()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Billing").
	Key("billing")
```

## Nesting the state of fields

You may nest the state of the fields inside a section under a path using the `StatePath()` method, so a `city` field has the state path `address.city`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSection("Address").
	StatePath("address").
	Schema([]filament.Component{filament.NewTextInput("city")})
```

## Hiding, disabling and working out the components

Sections have `Hidden()`, `Visible()`, `Disabled()` and `Schema()`, which the [schemas documentation](overview#hiding-components) explains, including their callback and expression support.

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `AfterStateUpdated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
