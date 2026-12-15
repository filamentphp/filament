---
title: Live updates
---

## Introduction

Fields can react to each other as the user edits them: a select's options can follow the chosen country, a label can follow a type, and a hook can fill a slug from a title.

Use an [expression](../schemas/expressions) for a setting that can follow field values in the browser without a request. Use `Live()` when changes need a server callback, dynamic schema or [hook](#running-a-hook-when-a-field-changes):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

[]filament.Component{
	forms.NewSelect("country").
		Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("gb", "United Kingdom")}).
		Live(true),
	forms.NewSelect("city").
		Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
			switch ctx.String("country") {
			case "gb":
				return []forms.SelectOption{forms.NewSelectOption("london", "London")}, nil
			case "fr":
				return []forms.SelectOption{forms.NewSelectOption("paris", "Paris")}, nil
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
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("title").
	LiveOnBlur()
```

Or wait for another pause in typing, which also delays a chosen value, using the `LiveDebounce()` method:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("title").
	LiveDebounce(750 * time.Millisecond)
```

Each `Live()`, `LiveOnBlur()` or `LiveDebounce()` call replaces the live configuration. The shortcuts enable live updates themselves, so you do not need `Live(true)` too.

The `Live()` method also takes `false`, for a field that isn't live, or a `filament.Live` value. To configure both timing options, combine them in that value:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("title").
	Live(filament.Live{OnBlur: true, Debounce: 750 * time.Millisecond})
```

With both options, text sends immediately on blur; chosen values use the debounce, without waiting for blur. The delay is not applied after blur. A zero duration uses the field's default delay, not an immediate text request. Other delays must be at least one millisecond; negative or smaller positive durations are configuration errors.

<DynamicSetting language="go" methods="Live()" expressions="none" />

The callback returns a `*filament.Live`, or `nil` for a field that isn't live. The blur and debounce shortcuts take fixed configuration only.

Live configuration resolves when the server renders the field, not on local edits; another request must reach the server to change it.

## Running a hook when a field changes

<DynamicSetting language="go" methods="AfterStateUpdated()" expressions="none" />

You may run a hook on the server after the user changes a field using the `AfterStateUpdated()` method, such as to clear the city when the country changes. Calling it again adds another hook, which runs after the earlier ones; pass `nil` to remove them all. It reads and sets values through the [`Context`](overview#field-callbacks):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("country").
	Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("gb", "United Kingdom")}).
	Live(true).
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("city", nil)

		return nil
	})
```

Filament converts values a hook sets to the field's browser representation without running `FillUsing()` again. For example, a number set on a plain text input becomes text.

Hooks are deferred. A non-live field waits for the next live update, [writing method](../schemas/custom-components#adding-methods) or submission. Read-only methods, such as select searches, receive current values without running hooks. Hooks run in the order of each field's last change, on one shared state. Undoing an edit before the request starts skips its hook.

A request may run the hooks of at most 100 changed fields, `MaxHookedChanges`, counting the fields whose own hook, or that of a component around them, runs. The form resolves again after each hook, so a request that says more fields changed fails with a `422` before any hook runs.

### Reading the value before the change

You may read the field's value before the change, the value the server last saw, with `ctx.Old`, such as to keep a slug the user edited:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func slug(title string) string {
	return strings.ReplaceAll(strings.ToLower(title), " ", "-")
}

forms.NewTextInput("title").
	LiveOnBlur().
	AfterStateUpdated(func(ctx *filament.Context) error {
		oldTitle, _ := ctx.Old.(string)

		if ctx.String("slug") == slug(oldTitle) {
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
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Address").
	Schema([]filament.Component{
		forms.NewTextInput("street"),
		forms.NewTextInput("city"),
	}).
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("verified", false)

		return nil
	})
```

It runs once in a request, however many fields inside it changed, after their own hooks and before those of the components around it, so the innermost runs first. Its `ctx.Old` is `nil`.

A repeater follows the same rule. If you add an item and edit its fields before the next request, the repeater's hook runs once, after the fields' hooks, with `nil` as the old value.

## Rendering only some components again

A live change renders the whole form again by default. When only some components read the field's value, you may render only those using the `PartiallyRenderComponentsAfterStateUpdated()` method, passing their keys:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

[]filament.Component{
	forms.NewSelect("unit").
		Options([]forms.SelectOption{forms.NewSelectOption("kg", "Kilograms"), forms.NewSelectOption("lb", "Pounds")}).
		Live(true).
		PartiallyRenderComponentsAfterStateUpdated([]string{"weight"}),
	forms.NewTextInput("weight").
		Suffix(func(ctx *filament.Context) (string, error) {
			return ctx.String("unit"), nil
		}),
}
```

Keys are relative to the components around the field, as its own key is, such as `"city"` for a sibling, or `"address.city"` for a field inside a sibling section with `Key("address")`. Each leading `../` leaves one keyed component, such as a repeater item, and a leading `/` starts from the form. A section needs a [key](../schemas/sections#giving-a-section-a-key) to render again on its own.

Targeting a whole row in a [table repeater](repeater#editing-items-in-a-table) refreshes the repeater so its headings and cells stay together. Filament also refreshes the whole collection when an enclosing schema callback can replace it, for example to switch from a table to cards. Targeting a field inside a row still refreshes only that field.

When you change the list of items in a repeater, Filament refreshes the whole form if the repeater or a component around it has an update hook, or the form contains a repeatable entry. This keeps the rows and previews in sync even when a hook changes the order or removes an item.

When only the field's own settings read its value, you may render only the field by passing `true` to the `PartiallyRenderAfterStateUpdated()` method. It combines with `PartiallyRenderComponentsAfterStateUpdated()`.

<DynamicSetting language="go" methods="PartiallyRenderComponentsAfterStateUpdated() PartiallyRenderAfterStateUpdated()" expressions="server" />

The server evaluates these settings after the hooks run each time the field changes. The startup check can't check the keys a callback or an expression returns, so a key that isn't a component in the form renders the whole form.
