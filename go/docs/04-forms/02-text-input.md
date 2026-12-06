---
title: Text input
---

## Introduction

The text input allows you to interact with a string:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("name")
```

Until you [set a label](overview#setting-a-fields-label), the text input's label comes from its name, so `support_email` is labelled "Support email".

An empty text input submits `null`, not an empty string, so the value you save is `nil` when the user leaves it blank:

```go
type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}
```

## Accepting only email addresses

You may accept only email addresses using the `Email()` method. It also shows the email keyboard on phones:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("support_email").
	Email()
```

Filament validates the address with the same `email` rule as your app's own validation, so both accept the same addresses.

As well as a fixed value, the `Email()` method has a `WithEmailUsing()` twin, which takes a callback to work out the value each time the form renders and validates. The callback receives the [`Context`](overview#field-callbacks), so it can read the request and the form's state:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("contact").
	WithEmailUsing(func(ctx *filament.Context) (bool, error) {
		return ctx.String("contact_method") == "email", nil
	})
```

When another field decides the value, make that field [`Live()`](live-updates) so the form renders again as soon as it changes.

## Hiding what the user types

You may hide what the user types, for a password, using the `Password()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("password").
	Password()
```

> [!WARNING]
> `Password()` only hides the text on screen. The value still reaches the browser when the form fills or a hook sets it, so leave passwords out of the form's [`WithFillUsing()`](overview#filling-a-form), and hash them with [`WithSubmittedStateUsing()`](overview#changing-a-fields-submitted-value) or in the form's submit handler.

## Setting the default value

You may set the value the input starts with when the form has none, using the `WithDefault()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("site_name").
	WithDefault("My site")
```

The default is used when the form's [fill](overview#filling-a-form) has no value for the field, and when the field appears in a form that has already loaded, such as in a new [repeater](repeater) item.

## Setting a placeholder

You may set the text shown in the empty input using the `WithPlaceholder()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("site_name").
	WithPlaceholder("Acme Inc.")
```

As well as a fixed value, the `WithPlaceholder()` method has a `WithPlaceholderUsing()` twin, which takes a callback to work out the text each time the form renders. An empty text shows no placeholder:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("city").
	WithPlaceholderUsing(func(ctx *filament.Context) (string, error) {
		switch ctx.String("country") {
		case "gb":
			return "London", nil
		case "fr":
			return "Paris", nil
		}

		return "", nil
	})
```

## Adding affix text aside the field

You may place text before and after the input using the `WithPrefix()` and `WithSuffix()` methods:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("domain").
	WithPrefix("https://").
	WithSuffix(".com")
```

As well as fixed values, the `WithPrefix()` and `WithSuffix()` methods have `WithPrefixUsing()` and `WithSuffixUsing()` twins, which take a callback to work out the text each time the form renders, such as a unit that another field chooses. An empty text shows no affix:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("weight").
	WithSuffixUsing(func(ctx *filament.Context) (string, error) {
		if unit := ctx.String("unit"); unit != "" {
			return unit, nil
		}

		return "kg", nil
	})
```

## Limiting the length of the text

You may limit the value to a number of characters using the `WithMaxLength()` method. The input stops the user typing more, and Filament validates the length when the form submits:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("site_name").
	WithMaxLength(255)
```

Filament counts characters, not bytes, so `"café"` is 4 characters long. Passing `0` removes the limit.

As well as a fixed value, the `WithMaxLength()` method has a `WithMaxLengthUsing()` twin, which takes a callback to work out the limit each time the form renders and validates:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("headline").
	WithMaxLengthUsing(func(ctx *filament.Context) (int, error) {
		if ctx.String("plan") == "pro" {
			return 255, nil
		}

		return 60, nil
	})
```

## Text input validation

As well as [the validation every field has](overview#validating-fields), such as `Required()`, the text input validates its own value when the form submits:

- The value must be text. A filled number becomes text in the input, so `42` fills it as `"42"`.
- A required text input fails when its value is empty or only whitespace.
- With `WithMaxLength()`, the value must not have more characters than the limit.
- With `Email()`, the value must be a valid email address.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."
