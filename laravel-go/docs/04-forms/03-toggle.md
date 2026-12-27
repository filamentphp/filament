---
title: Toggle
---

## Introduction

A toggle is an on/off switch for a boolean value. It starts off, and submits `true` when on and `false` when off:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggle("is_admin")
```

Use a `bool` in your submission type:

```go
type settings struct {
	IsAdmin bool `json:"is_admin"`
}
```

When filling the form, blank values, `false`, `0` and `"0"` leave the toggle off. Other values, including the string `"false"`, turn it on.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may turn the toggle on with `Default(true)` when the form has no value for the field:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggle("is_subscribed").
	Default(true)
```

<DynamicSetting language="go" methods="Default()" expressions="server" />

## Adding icons to the toggle button

You may show an icon in the switch while it's on with `OnIcon()`, and while it's off with `OffIcon()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggle("is_admin").
	OnIcon(filament.HeroiconBolt).
	OffIcon(filament.HeroiconUser)
```

<DynamicSetting language="go" methods="OnIcon() OffIcon()" expressions="browser" />

The icons are decorative. The switch's position shows whether it's on, and screen readers announce it.

## Customizing the color of the toggle button

The switch is `filament.ColorPrimary` while on and a light neutral while off. You may change the colors with `OnColor()` and `OffColor()`. Setting `OffColor(filament.ColorGray)` gives the off switch a darker gray than the default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggle("is_admin").
	OnColor(filament.ColorSuccess).
	OffColor(filament.ColorDanger)
```

<DynamicSetting language="go" methods="OnColor() OffColor()" expressions="browser" />

## Positioning the label above

By default, the label sits beside the switch. You may place it above the switch with `Inline(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggle("is_admin").
	Inline(false)
```

[`InlineLabel()`](overview#displaying-a-fields-label-inline) takes precedence over `Inline()`.

<DynamicSetting language="go" methods="Inline()" expressions="browser" />

## Toggle validation

A toggle that's off has a value, `false`, so [`Required(true)`](validation) accepts it. Use `Accepted(true)` to require `true` or `Declined(true)` to require `false`.

### Accepted validation

You may require the toggle to be on with the `Accepted()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggle("terms_of_service").
	Accepted(true)
```

You may pass a condition to apply the rule only to business accounts:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggle("terms_of_service").
	Accepted(filament.State("is_business").IsTrue())
```

<DynamicSetting language="go" methods="Accepted()" expressions="server" />

### Declined validation

You may require the toggle to be off with `Declined(true)`. Like `Accepted()`, it takes a condition:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggle("is_under_18").
	Declined(true)
```

<DynamicSetting language="go" methods="Declined()" expressions="server" />

## Allowing one toggle on in a repeater

Inside a [repeater](repeater), `FixIndistinctState(true)` turns the toggle off in the other items when the user turns it on in one. It also makes the toggle [`Distinct()`](repeater#distinct-state-validation) and `Live(true)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewToggle("is_owner").
			FixIndistinctState(true),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />
