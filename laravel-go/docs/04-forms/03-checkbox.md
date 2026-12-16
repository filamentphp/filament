---
title: Checkbox
---

## Introduction

The checkbox allows you to interact with a boolean value. It holds `true` or `false`, starts unchecked, and submits `false` when unchecked, which decodes as a `bool`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("is_admin")
```

```go
type settings struct {
	IsAdmin bool `json:"is_admin"`
}
```

A loaded value checks the box unless it's blank, `false`, `0` or `"0"`, so `1`, `"1"` and `"true"` check it, and `nil`, an empty string or an empty list leaves it unchecked.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may check the box by default with the `Default()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("is_subscribed").
	Default(true)
```

<DynamicSetting language="go" methods="Default()" expressions="server" />

## Positioning the label above

By default, the label sits beside the box. You may place it above the box with `Inline(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("is_admin").
	Inline(false)
```

[`InlineLabel()`](overview#displaying-a-fields-label-inline) takes precedence over `Inline()`.

<DynamicSetting language="go" methods="Inline()" expressions="browser" />

## Checkbox validation

As well as the rules on the [validation](validation) page, a checkbox has rules for whether it must be checked. Because `false` is a value, `Required(true)` accepts an unchecked box.

### Accepted validation

You may require the box to be checked with the `Accepted()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("terms_of_service").
	Accepted(true)
```

You may pass a condition to apply the rule only sometimes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewCheckbox("terms_of_service").
	Accepted(filament.State("is_business").IsTrue())
```

<DynamicSetting language="go" methods="Accepted()" expressions="server" />

### Declined validation

You may require the box to be unchecked with the `Declined()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("is_under_18").
	Declined(true)
```

<DynamicSetting language="go" methods="Declined()" expressions="server" />

## Allowing one checked item in a repeater

Inside a [repeater](repeater), `FixIndistinctState()` unchecks the box in the other items when the user checks it in one. It also makes the checkbox `Distinct()` and `Live()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewCheckbox("is_owner").FixIndistinctState(true),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />
