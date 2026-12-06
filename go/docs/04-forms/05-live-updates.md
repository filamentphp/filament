---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title. Each `WithXUsing` callback reads the form's state each time the form renders, so all a field needs to do is make the form render again when it changes. The `Live()` method does that:

```go
import "github.com/filamentphp/filament-go"

[]filament.Component{
	filament.NewSelect("country").
		WithOptions(filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")).
		Live(),
	filament.NewSelect("city").
		WithOptionsUsing(func(ctx *filament.Context) ([]filament.SelectOption, error) {
			switch ctx.String("country") {
			case "gb":
				return []filament.SelectOption{filament.NewSelectOption("london", "London")}, nil
			case "fr":
				return []filament.SelectOption{filament.NewSelectOption("paris", "Paris")}, nil
			}

			return nil, nil
		}),
}
```

There's no list of the fields a callback depends on: every callback runs again, since callbacks may also read the request, the database or the time.

## Making a field live

A live field sends its change to the server at once, runs the pending [hooks](#running-a-hook-when-a-field-changes), and renders the form again with the state after them. Text is sent once the user stops typing for 300 milliseconds, and a chosen value, such as a select's, at once.

You may send the change when the user leaves the field instead, using the `LiveOnBlur()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("title").
	LiveOnBlur()
```

Or wait for another pause in typing, which also delays a chosen value, using the `LiveDebounce()` method:

```go
import (
	"time"

	"github.com/filamentphp/filament-go"
)

filament.NewTextInput("title").
	LiveDebounce(750 * time.Millisecond)
```

You may also decide whether a field is live, and how, each time the form renders using the `WithLiveUsing()` method. Its callback returns a `*filament.Live`, whose `OnBlur` and `Debounce` match `LiveOnBlur()` and `LiveDebounce()`, or `nil` for a field that isn't live.

## Running a hook when a field changes

You may run a hook on the server after the user changes a field using the `WithAfterStateUpdated()` method, such as to clear the city when the country changes. It reads and sets values through the [`Context`](overview#field-callbacks):

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("country").
	WithOptions(filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")).
	Live().
	WithAfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("city", nil)

		return nil
	})
```

The browser receives the enabled fields whose values the hook changed, and sets each one the user hasn't changed again while the hook ran.

Hooks are deferred. A field that isn't live doesn't send its change on its own: its hook runs when a live field sends its changes, or before the form submits. The hooks of several changed fields run in the order of their last change, on one shared state, and a change the user undid before it was sent runs none.

### Reading the value before the change

You may read the field's value before the change, the value the server last saw, with `ctx.Old`, such as to keep a slug the user edited:

```go
import (
	"strings"

	"github.com/filamentphp/filament-go"
)

func slug(title string) string {
	return strings.ReplaceAll(strings.ToLower(title), " ", "-")
}

filament.NewTextInput("title").
	LiveOnBlur().
	WithAfterStateUpdated(func(ctx *filament.Context) error {
		old, _ := ctx.Old.(string)

		if ctx.String("slug") == slug(old) {
			ctx.Set("slug", slug(ctx.String("title")))
		}

		return nil
	})
```

Like the state, it comes from the browser, so use it to compare values, not to authorize anything.

> [!WARNING]
> The browser decides which changes it sends, so a hook may run again with the same values. Keep hooks to reading and setting values, and leave side effects, such as sending email, to the [submit handler](overview#submitting-a-form).

### Running a hook on a component

You may run a hook after any field inside a [section](../schemas/sections) changes using its `WithAfterStateUpdated()` method, and a custom component may have one by implementing [`AfterStateUpdatedComponent`](../schemas/custom-components#holding-other-components):

```go
import "github.com/filamentphp/filament-go"

filament.NewSection("Address").
	WithAfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("verified", false)

		return nil
	}).
	WithSchema(
		filament.NewTextInput("street"),
		filament.NewTextInput("city"),
	)
```

It runs once in a request, however many fields inside it changed, after their own hooks and before those of the components around it, so the innermost runs first. Its `ctx.Old` is `nil`.

## Rendering only some components again

A live change renders the whole form again by default. When only some components read the field's value, you may render only those using the `RendersOnly()` method, passing their keys:

```go
import "github.com/filamentphp/filament-go"

[]filament.Component{
	filament.NewSelect("unit").
		WithOptions(filament.NewSelectOption("kg", "Kilograms"), filament.NewSelectOption("lb", "Pounds")).
		Live().
		RendersOnly("weight"),
	filament.NewTextInput("weight").
		WithSuffixUsing(func(ctx *filament.Context) (string, error) {
			return ctx.String("unit"), nil
		}),
}
```

Keys are relative to the components around the field, as its own key is, such as `"city"` for a sibling, or `"address.city"` for a field inside a sibling section with `WithKey("address")`. Each leading `../` leaves one keyed component, such as a repeater item, and a leading `/` starts from the form. A section needs a [key](../schemas/sections#giving-a-section-a-key) to render again on its own.

When only the field's own settings read its value, you may render only the field using the `RendersOnlyItself()` method. It combines with `RendersOnly()`.

As well as fixed keys, the `RendersOnly()` method has a `WithRendersOnlyUsing()` twin, which takes a callback to work out the keys each time the field changes.

When several fields change in one request, the form renders all the keys they ask for, or the whole form when one of them doesn't render partially.
