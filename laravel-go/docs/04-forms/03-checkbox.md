---
title: Checkbox
---

## Introduction

A checkbox starts unchecked. It submits `true` when checked and `false` when unchecked:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("is_admin")
```

Use a `bool` in your submission type:

```go
type settings struct {
	IsAdmin bool `json:"is_admin"`
}
```

When filling the form, blank values, `false`, `0` and `"0"` leave the box unchecked. Other values, including the string `"false"`, check it.

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting a default value

You may check the box with `Default(true)` when the form has no value for the field:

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

An unchecked box has a value, `false`, so [`Required(true)`](validation) accepts it. Use `Accepted(true)` to require `true` or `Declined(true)` to require `false`.

### Accepted validation

You may require the box to be checked with the `Accepted()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("terms_of_service").
	Accepted(true)
```

You may pass a condition to apply the rule only to business accounts:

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

You may require the box to be unchecked with `Declined(true)`. Like `Accepted()`, it takes a condition:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckbox("is_under_18").
	Declined(true)
```

<DynamicSetting language="go" methods="Declined()" expressions="server" />

## Allowing one checked item in a repeater

Inside a [repeater](repeater), `FixIndistinctState(true)` unchecks the box in the other items when the user checks it in one. It also makes the checkbox [`Distinct()`](repeater#distinct-state-validation) and `Live(true)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewCheckbox("is_owner").
			FixIndistinctState(true),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />
