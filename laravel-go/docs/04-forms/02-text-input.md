---
title: Text input
---

## Introduction

The text input allows you to interact with a string:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("name")
```

An empty text input submits `null`, not an empty string, so the value you save is `nil` when the user leaves it blank:

```go
type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}
```

## Setting the input type

You may set what the input holds using the `InputType()` method, with one of `filamentlaravel.InputTypeText` (the default), `InputTypeEmail`, `InputTypePassword`, `InputTypeTel` or `InputTypeURL`. It sets the HTML input type, so phones show a matching keyboard, and the email, phone and URL types also validate the value. The `Email()`, `Password()`, `Tel()` and `URL()` methods are shortcuts:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("support_email").
	Email()
```

Filament validates an email address and a URL with the same `email` and `url` rules as your app's own validation, so both accept the same values. A URL must use `http` or `https`, and a phone number may hold digits, spaces, `+`, `-`, `.`, `/` and a bracketed area code.

The `InputType()` method also takes a callback, which works out the type each time the form renders and validates, or an [expression](../schemas/expressions), which the browser follows as the user types, such as the type that another field chooses:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("contact").
	InputType(filamentlaravel.Switch(filamentlaravel.State("contact_method"), filamentlaravel.InputTypeText,
		filamentlaravel.Case("email", filamentlaravel.InputTypeEmail),
		filamentlaravel.Case("phone", filamentlaravel.InputTypeTel),
	))
```

### Hiding what the user types

You may hide what the user types, for a password, using the `Password()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("password").
	Password()
```

> [!WARNING]
> `Password()` only hides the text on screen. The value still reaches the browser when the form fills or a hook sets it, so leave passwords out of the form's [`FillUsing()`](overview#filling-a-form), and hash them with [`SubmitUsing()`](overview#changing-a-fields-submitted-value) or in the form's submit handler.

#### Letting users reveal the password

You may add a button that reveals and hides what the user types, so they can check a long password, using the `Revealable()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("password").
	Password().
	Revealable(true)
```

> [!WARNING]
> Revealing changes only what the screen shows. The value is no safer to fill, log or send back to the browser than with `Password()` alone, so the warning above still applies.

The button shows only while the input's type is a password, and it's disabled while the field is. The password is hidden again when the form submits, the type changes, or the field is disabled. Revealing doesn't change how the value is validated or submitted.

The `Revealable()` method also takes a callback or an [expression](../schemas/expressions).

## Setting the default value

You may set the value the input starts with when the form has none, using the `Default()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("site_name").
	Default("My site")
```

The default is used when the form's [fill](overview#filling-a-form) has no value for the field, and when the field appears in a form that has already loaded, such as in a new [repeater](repeater) item.

The `Default()` method also takes a callback, which works out the value when the field needs one, or an [expression](../schemas/expressions), which the server evaluates then. Both read the fields before this one as already filled.

## Setting a placeholder

You may set the text shown in the empty input using the `Placeholder()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("site_name").
	Placeholder("Acme Inc.")
```

The `Placeholder()` method also takes a callback or an [expression](../schemas/expressions). An empty text shows no placeholder:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("city").
	Placeholder(filamentlaravel.Switch(filamentlaravel.State("country"), "",
		filamentlaravel.Case("gb", "London"),
		filamentlaravel.Case("fr", "Paris"),
	))
```

## Adding affix text aside the field

You may place text before and after the input using the `Prefix()` and `Suffix()` methods:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("domain").
	Prefix("https://").
	Suffix(".com")
```

The `Prefix()` and `Suffix()` methods also take a callback or an [expression](../schemas/expressions), such as a unit that another field chooses. An empty text shows no affix:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("weight").
	Suffix(filamentlaravel.When(filamentlaravel.State("unit").Is("lb"), "lb", "kg"))
```

## Limiting the length of the text

You may limit the value to a number of characters using the `MaxLength()` method. The input stops the user typing more, and Filament validates the length when the form submits:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("site_name").
	MaxLength(255)
```

Filament counts characters, not bytes, so `"café"` is 4 characters long. Passing `0` removes the limit.

The `MaxLength()` method also takes a callback, which works out the limit each time the form renders and validates, or an [expression](../schemas/expressions):

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("headline").
	MaxLength(filamentlaravel.When(filamentlaravel.State("plan").Is("pro"), 255, 60))
```

## Suggesting values with a datalist

You may suggest values as the user types, such as manufacturers or recently used tags, using the `Datalist()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("manufacturer").
	Datalist([]string{"BMW", "Ford", "Mercedes-Benz", "Toyota"})
```

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. To limit the value to a list, use a [select](select) instead.

The `Datalist()` method also takes a callback, such as one that loads recently used values, or an [expression](../schemas/expressions). An empty list suggests nothing.

The whole list is sent to the browser, so only include values the user may see, and keep it short.

Browsers decide how suggestions look and which of them match what the user has typed, so they differ between browsers and devices. Password inputs show no suggestions. The list doesn't zoom with the page or follow high-contrast mode, and some screen reader and browser pairs, such as NVDA with Firefox, don't announce it, so don't rely on suggestions to tell users what to type: use a placeholder or [helper text](overview#adding-helper-text) for that.

## Text input validation

As well as [the validation every field has](overview#validating-fields), such as `Required()`, the text input validates its own value when the form submits:

- The value must be text.
- A required text input fails when its value is empty or only whitespace.
- With `MaxLength()`, the value must not have more characters than the limit.
- With `Email()`, the value must be a valid email address, with `URL()` a valid `http` or `https` URL, and with `Tel()` a valid phone number.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."
