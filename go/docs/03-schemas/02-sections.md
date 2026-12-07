---
title: Sections
---

## Introduction

A section groups components under a heading:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("General").WithSchema(filament.NewTextInput("site_name"))
```

## Adding a description

You may set the text shown under the heading using the `WithDescription()` method. An empty description is left out:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Billing").
	WithDescription("Invoices are sent to this address.")
```

As well as fixed values, the heading and the `WithDescription()` method have `WithHeadingUsing()` and `WithDescriptionUsing()` twins, which take a callback to work out the text each time the form renders.

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `WithKey()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Billing").
	WithKey("billing")
```

## Nesting the state of fields

You may nest the state of the fields inside a section under a path using the `WithStatePath()` method, so a `city` field has the state path `address.city`:

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Address").
	WithStatePath("address").
	WithSchema(filament.NewTextInput("city"))
```

## Hiding, disabling and working out the components

Sections have `Hidden()`, `WithHiddenUsing()`, `WithVisibleUsing()`, `Disabled()`, `WithDisabledUsing()` and `WithSchemaUsing()`, which the [schemas documentation](overview#hiding-components) explains.

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `WithAfterStateUpdated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
