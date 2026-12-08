---
title: Sections
---

## Introduction

A section groups components under a heading:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("General").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("site_name")})
```

## Adding a description

You may set the text shown under the heading using the `Description()` method. An empty description is left out:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Billing").
	Description("Invoices are sent to this address.")
```

You may change the heading using the `Heading()` method. The `Heading()` and `Description()` methods also take a callback or an [expression](expressions).

## Giving a section a key

Sections have no key by default, so they add nothing to the keys of the components inside them. You may give one a key using the `Key()` method, which it needs to be [rendered again on its own](../forms/live-updates#rendering-only-some-components-again):

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Billing").
	Key("billing")
```

## Nesting the state of fields

You may nest the state of the fields inside a section under a path using the `StatePath()` method, so a `city` field has the state path `address.city`:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Address").
	StatePath("address").
	Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("city")})
```

## Hiding, disabling and working out the components

Sections have `Hidden()`, `Visible()`, `Disabled()` and `Schema()`, which the [schemas documentation](overview#hiding-components) explains. `Hidden()`, `Visible()` and `Disabled()` take a fixed value, a callback or an [expression](expressions).

## Running a hook when a field inside changes

You may run a hook after any field inside the section changes using the `AfterStateUpdated()` method. The [live updates documentation](../forms/live-updates#running-a-hook-on-a-component) explains when it runs.
