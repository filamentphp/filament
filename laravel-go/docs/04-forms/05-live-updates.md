---
title: Live updates
---

## Introduction

A live field renders the form again when it changes, and runs its hooks:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/str"
)

forms.NewTextInput("title").
	LiveOnBlur(true).
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("slug", str.Slug(ctx.String("title")))

		return nil
	})
```

The `slug` field must be in the same form. Callbacks run on the server, so use [expressions](../schemas/expressions) for settings that should change without a request.

## Making a field live

`Live(true)` sends text after a 300 ms pause in typing, and chosen values, such as select options, immediately. Use `LiveOnBlur(true)` to send text when the field loses focus, or `LiveDebounce(750 * time.Millisecond)` to delay text and chosen values. Either makes the field live.

`Live()` resets both options, and `Live(false)` turns live updates off.

The `Live()`, `LiveOnBlur()` and `LiveDebounce()` methods each accept a [callback](overview#field-callbacks):

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("title").
	Live(func(ctx *filament.Context) (bool, error) {
		return ctx.String("mode") != "manual", nil
	}).
	LiveOnBlur(func(ctx *filament.Context) (bool, error) {
		return ctx.String("mode") == "review", nil
	}).
	LiveDebounce(func(ctx *filament.Context) (time.Duration, error) {
		if ctx.String("speed") == "slow" {
			return 750 * time.Millisecond, nil
		}

		return 300 * time.Millisecond, nil
	})
```

<DynamicSetting language="go" methods="Live() LiveOnBlur() LiveDebounce()" expressions="none" />

They run when the server renders the field, not as the user types. A zero debounce uses the default delay.

## Running a hook when a field changes

You may run a hook after a field changes using the `AfterStateUpdated()` method. If the field isn't live, the hook runs on the next live update, [writing component method](../schemas/custom-components#changing-the-forms-state-from-a-method) or submission.

<DynamicSetting language="go" methods="AfterStateUpdated()" expressions="none" />

Calling it again adds another hook, which runs after the earlier ones. To remove all hooks registered so far on the same component, use `ClearAfterStateUpdatedHooks()`. Passing `nil` to `AfterStateUpdated()` panics.

Hidden and disabled fields don't run their hooks. The browser can replay a change, so keep hooks free of side effects outside the form.

### Reading the value before the change

You may read the field's value before the change with `ctx.Old`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("email").
	LiveOnBlur(true).
	AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("previous_email", ctx.Old)

		return nil
	})
```

### Running a hook on a component

Forms, sections, repeaters and custom components accept `AfterStateUpdated()` too. Their hooks run once, after the hooks of the fields inside them, innermost first, so a form's hooks run last. Their old value is `nil`.

## Rendering only some components again

After a live update, Filament renders the whole form again. You may render only some components using the `PartiallyRenderComponentsAfterStateUpdated()` method, passing their [keys](../schemas/overview#setting-component-keys):

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("title").
	Live(true).
	PartiallyRenderComponentsAfterStateUpdated([]string{"preview"})
```

Keys are relative to the field's keyed container. Each leading `../` leaves one level, and a leading `/` starts from the form. To render the field itself too, use the `PartiallyRenderAfterStateUpdated()` method.

<DynamicSetting language="go" methods="PartiallyRenderComponentsAfterStateUpdated() PartiallyRenderAfterStateUpdated()" expressions="server" />

If a key no longer exists, Filament renders the whole form.
