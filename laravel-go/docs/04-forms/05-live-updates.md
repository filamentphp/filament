---
title: Live updates
---

## Introduction

Make a field live to rerender the form's server callbacks and run pending hooks when it changes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/str"
)

forms.NewTextInput("title").
	LiveOnBlur().
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("slug", str.Slug(ctx.String("title")))

		return nil
	})
```

The sibling `slug` field must be in the same form. Changes from hooks return to the existing React form without a page visit. Callbacks run on the server; use [expressions](../schemas/expressions) for settings that should also change locally without a request.

## Making a field live

`Live(true)` sends text changes after a 300 ms typing pause and chosen values, such as select options, immediately. Use `LiveOnBlur()` to send text when the field loses focus, or `LiveDebounce(750 * time.Millisecond)` to choose a delay. A debounce also delays chosen values. With both options, set in a `filament.Live`, text sends immediately on blur, while chosen values use the debounce without waiting for blur:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("title").
	Live(filament.Live{OnBlur: true, Debounce: 750 * time.Millisecond})
```

Use `Live(false)` to disable live updates. Each call replaces the whole live configuration, so `LiveOnBlur()` followed by `Live(true)` restores the default timing.

The `Live()` method also accepts a server callback, which reads [`ctx`](overview#field-callbacks) and returns a `*filament.Live`, or `nil` for a field that isn't live:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("title").
	Live(func(ctx *filament.Context) (*filament.Live, error) {
		if ctx.String("mode") == "manual" {
			return nil, nil
		}

		debounce := 300 * time.Millisecond
		if ctx.String("speed") == "slow" {
			debounce = 750 * time.Millisecond
		}

		return &filament.Live{OnBlur: ctx.String("mode") == "review", Debounce: debounce}, nil
	})
```

<DynamicSetting language="go" methods="Live()" expressions="none" />

These callbacks run when the server renders the field, not as the user types. Pass a zero debounce to use the default delay.

## Running a hook when a field changes

You may run a hook after a field changes using the `AfterStateUpdated()` method. A field that isn't live runs its hook on the next live update, [component method](../schemas/custom-components#adding-methods) or submission. Calling it again adds another hook, which runs after the earlier ones. Pass `nil` to remove them all.

<DynamicSetting language="go" methods="AfterStateUpdated()" expressions="none" />

Later hooks see the changes earlier hooks made. Hidden and disabled fields' hooks don't run. The browser can replay a change, so keep hooks free of side effects outside the form.

### Reading the value before the change

You may read the field's value before the change with `ctx.Old`. A missing or `null` value gives you `nil`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("email").
	LiveOnBlur().
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("previous_email", ctx.Old)

		return nil
	})
```

### Running a hook on a component

Sections, repeaters and custom components accept `AfterStateUpdated()` too. Their hooks run once, after the hooks of the fields inside them, innermost first. Their old value is `nil`.

## Rendering only some components again

After a live update, Filament renders the whole form again. You may render only some components using the `PartiallyRenderComponentsAfterStateUpdated()` method, passing their [keys](../schemas/overview#setting-component-keys):

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("title").
	Live(true).
	PartiallyRenderComponentsAfterStateUpdated([]string{"preview"})
```

Keys are relative to the field's keyed container. Each leading `../` leaves one level, and a leading `/` starts from the form. To render the field itself again, use the `PartiallyRenderAfterStateUpdated()` method, which combines with the other.

<DynamicSetting language="go" methods="PartiallyRenderComponentsAfterStateUpdated() PartiallyRenderAfterStateUpdated()" expressions="server" />

If a key no longer exists, Filament renders the whole form.
