---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title.

A setting given an [expression](../schemas/expressions) follows the form's state in the browser as the user types, without a request, so the fields it reads don't need to be live. Live updates are for what only the server can work out: callbacks, which may read the request, the database or the time, components from `Schema()`, and [hooks](#running-a-hook-when-a-field-changes). A callback reads the form's state each time the form renders, so all a field needs to do is make the form render again when it changes. The `Live()` method does that:

```go
import "github.com/filamentphp/filament-laravel-go"

[]filament.Component{
	filament.NewSelect("country").
		Options([]filament.SelectOption{filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")}).
		Live(true),
	filament.NewSelect("city").
		Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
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

A field passed `true` to the `Live()` method sends its change to the server at once, runs the pending [hooks](#running-a-hook-when-a-field-changes), and renders the form again with the state after them. Text is sent once the user stops typing for 300 milliseconds, and a chosen value, such as a select's, at once.

You may send the change when the user leaves the field instead, using the `LiveOnBlur()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewTextInput("title").
	LiveOnBlur()
```

Or wait for another pause in typing, which also delays a chosen value, using the `LiveDebounce()` method:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
)

filament.NewTextInput("title").
	LiveDebounce(750 * time.Millisecond)
```

Each `Live()`, `LiveOnBlur()` or `LiveDebounce()` call replaces the entire live configuration. A shortcut enables live updates itself; you do not need `Live(true)` too. For example, `LiveOnBlur().LiveDebounce(duration)` selects debounce only, and the reverse selects blur only. Replaced callbacks do not run.

The `Live()` method also takes `false`, for a field that isn't live, or a `filament.Live` value. To configure both timing options, combine them in that value:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
)

filament.NewTextInput("title").
	Live(filament.Live{OnBlur: true, Debounce: 750 * time.Millisecond})
```

With both options, text sends immediately on blur; chosen values use the debounce, without waiting for blur. The delay is not applied after blur. A zero duration uses the field's default delay, not an immediate text request. Other delays must be at least one millisecond; negative or smaller positive durations are configuration errors.

<DynamicSetting language="go" methods="Live()" expressions="none" />

The callback returns a `*filament.Live`, or `nil` for a field that isn't live. The blur and debounce shortcuts take fixed configuration only.

Live configuration resolves when the server renders the field, not on local edits; another request must reach the server to change it.

## Running a hook when a field changes

<DynamicSetting language="go" methods="AfterStateUpdated()" expressions="none" />

You may run a hook on the server after the user changes a field using the `AfterStateUpdated()` method, such as to clear the city when the country changes. It reads and sets values through the [`Context`](overview#field-callbacks):

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("country").
	Options([]filament.SelectOption{filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")}).
	Live(true).
	AfterStateUpdated(func(ctx *filament.Context) error {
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

filament.NewTextInput("title").
	LiveOnBlur().
	AfterStateUpdated(func(ctx *filament.Context) error {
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

filament.NewSection("Address").
	Schema([]filament.Component{
		filament.NewTextInput("street"),
		filament.NewTextInput("city"),
	}).
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("verified", false)

		return nil
	})
```

It runs once in a request, however many fields inside it changed, after their own hooks and before those of the components around it, so the innermost runs first. Its `ctx.Old` is `nil`.

## Rendering only some components again

A live change renders the whole form again by default. When only some components read the field's value, you may render only those using the `RendersOnly()` method, passing their keys:

```go
import "github.com/filamentphp/filament-laravel-go"

[]filament.Component{
	filament.NewSelect("unit").
		Options([]filament.SelectOption{filament.NewSelectOption("kg", "Kilograms"), filament.NewSelectOption("lb", "Pounds")}).
		Live(true).
		RendersOnly([]string{"weight"}),
	filament.NewTextInput("weight").
		Suffix(func(ctx *filament.Context) (string, error) {
			return ctx.String("unit"), nil
		}),
}
```

Keys are relative to the components around the field, as its own key is, such as `"city"` for a sibling, or `"address.city"` for a field inside a sibling section with `Key("address")`. Each leading `../` leaves one keyed component, such as a repeater item, and a leading `/` starts from the form. A section needs a [key](../schemas/sections#giving-a-section-a-key) to render again on its own.

When only the field's own settings read its value, you may render only the field by passing `true` to the `RendersOnlyItself()` method. It combines with `RendersOnly()`.

<DynamicSetting language="go" methods="RendersOnly() RendersOnlyItself()" expressions="server" />

The server evaluates these settings after the hooks run each time the field changes. The startup check can't check the keys a callback or an expression returns, so a key that isn't a component in the form renders the whole form.
