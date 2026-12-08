---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title.

A setting given an [expression](../schemas/expressions) follows the form's state in the browser as the user types, without a request, so the fields it reads don't need to be live. Live updates are for what only the server can work out: callbacks, which may read the request, the database or the time, components from `Schema()`, and [hooks](#running-a-hook-when-a-field-changes). A callback reads the form's state each time the form renders, so all a field needs to do is make the form render again when it changes. The `Live()` method does that:

```go
import "github.com/filamentphp/filament-laravel-go"

[]filamentlaravel.Component{
	filamentlaravel.NewSelect("country").
		Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("fr", "France"), filamentlaravel.NewSelectOption("gb", "United Kingdom")}).
		Live(true),
	filamentlaravel.NewSelect("city").
		Options(func(ctx *filamentlaravel.Context) ([]filamentlaravel.SelectOption, error) {
			switch ctx.String("country") {
			case "gb":
				return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("london", "London")}, nil
			case "fr":
				return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("paris", "Paris")}, nil
			}

			return nil, nil
		}),
}
```

There's no list of the fields a callback depends on: every callback runs again, since callbacks may also read the request, the database or the time.

## Making a field live

A field passed `true` to the `Live()` method sends its change to the server at once, runs the pending [hooks](#running-a-hook-when-a-field-changes), and renders the form again with the state after them. Text is sent once the user stops typing for 300 milliseconds, and a chosen value, such as a select's, at once.

You may send the change when the user leaves the field instead, using the `LiveOnBlur()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("title").
	LiveOnBlur()
```

Or wait for another pause in typing, which also delays a chosen value, using the `LiveDebounce()` method:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
)

filamentlaravel.NewTextInput("title").
	LiveDebounce(750 * time.Millisecond)
```

The two shortcuts combine. The `Live()` method also takes `false`, for a field that isn't live, or a `filamentlaravel.Live` value, whose `OnBlur` and `Debounce` match `LiveOnBlur()` and `LiveDebounce()`. A later call to `Live()` replaces what the shortcuts set:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
)

filamentlaravel.NewTextInput("title").
	Live(filamentlaravel.Live{OnBlur: true, Debounce: 750 * time.Millisecond})
```

You may also decide whether a field is live, and how, each time the form renders, by passing the `Live()` method a callback. It returns a `*filamentlaravel.Live`, or `nil` for a field that isn't live. `Live()` doesn't take an expression.

## Running a hook when a field changes

You may run a hook on the server after the user changes a field using the `AfterStateUpdated()` method, such as to clear the city when the country changes. It reads and sets values through the [`Context`](overview#field-callbacks):

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("country").
	Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("fr", "France"), filamentlaravel.NewSelectOption("gb", "United Kingdom")}).
	Live(true).
	AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
		ctx.Set("city", nil)

		return nil
	})
```

The browser receives the values the hook changed. Each one converts as a filled value does, such as a number set on a text input to text, so the request validates and submits the value the browser is told it holds.

Hooks are deferred. A field that isn't live doesn't send its change on its own: its hook runs when a live field sends its changes, or before the form submits. The hooks of several changed fields run in the order of their last change, on one shared state, and a change the user undid before it was sent runs none.

A request may run the hooks of at most 100 changed fields, `MaxHookedChanges`, counting the fields whose own hook, or that of a component around them, runs. The form resolves again after each hook, so a request that says more fields changed fails with a `422` before any hook runs.

### Reading the value before the change

You may read the field's value before the change, the value the server last saw, with `ctx.Old`, such as to keep a slug the user edited:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

func slug(title string) string {
	return strings.ReplaceAll(strings.ToLower(title), " ", "-")
}

filamentlaravel.NewTextInput("title").
	LiveOnBlur().
	AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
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

You may run a hook after any field inside a [section](../schemas/sections), or a [custom component](../schemas/custom-components#holding-other-components), changes using its `AfterStateUpdated()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Address").
	AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
		ctx.Set("verified", false)

		return nil
	}).
	Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("street"),
		filamentlaravel.NewTextInput("city"),
	})
```

It runs once in a request, however many fields inside it changed, after their own hooks and before those of the components around it, so the innermost runs first. Its `ctx.Old` is `nil`.

## Rendering only some components again

A live change renders the whole form again by default. When only some components read the field's value, you may render only those using the `RendersOnly()` method, passing their keys:

```go
import "github.com/filamentphp/filament-laravel-go"

[]filamentlaravel.Component{
	filamentlaravel.NewSelect("unit").
		Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("kg", "Kilograms"), filamentlaravel.NewSelectOption("lb", "Pounds")}).
		Live(true).
		RendersOnly([]string{"weight"}),
	filamentlaravel.NewTextInput("weight").
		Suffix(func(ctx *filamentlaravel.Context) (string, error) {
			return ctx.String("unit"), nil
		}),
}
```

Keys are relative to the components around the field, as its own key is, such as `"city"` for a sibling, or `"address.city"` for a field inside a sibling section with `Key("address")`. Each leading `../` leaves one keyed component, such as a repeater item, and a leading `/` starts from the form. A section needs a [key](../schemas/sections#giving-a-section-a-key) to render again on its own.

When only the field's own settings read its value, you may render only the field by passing `true` to the `RendersOnlyItself()` method. It combines with `RendersOnly()`.

The `RendersOnly()` and `RendersOnlyItself()` methods also take a callback or an [expression](../schemas/expressions), which the server works out after the hooks run each time the field changes. The startup check can't check the keys a callback or an expression returns, so a key that isn't a component in the form renders the whole form.
