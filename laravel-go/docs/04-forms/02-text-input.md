---
title: Text input
---

## Introduction

The text input allows you to interact with a string:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name")
```

An empty text input submits `null`, not an empty string. Use a pointer for optional text in your submit handler's input type:

```go
type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}
```

## Setting the input type

Use `InputType()` with `forms.InputTypeText` (the default), `forms.InputTypeEmail`, `forms.InputTypePassword`, `forms.InputTypeTel`, `forms.InputTypeURL`, `forms.InputTypeNumeric` or `forms.InputTypeInteger`. The type controls how the browser presents the input; email, phone and URL types also validate the value. `Email()`, `Password()`, `Tel()` and `URL()` are shortcuts, and [numbers](#accepting-numbers) have their own:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("support_email").
	Email()
```

Filament validates an email address and a URL with the same `email` and `url` rules as your app's own validation, so both accept the same values. A URL must use `http` or `https`, and a phone number may hold digits, spaces, `+`, `-`, `.`, `/` and a bracketed area code.

<DynamicSetting language="go" methods="InputType()" expressions="browser" />

Switching between text and numbers converts the existing value. Invalid decimal text stays editable, and dynamic types must settle after conversion.

For example, choose a type from another field's value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("contact").
	InputType(filament.Switch(filament.State("contact_method"), forms.InputTypeText,
		filament.Case("email", forms.InputTypeEmail),
		filament.Case("phone", forms.InputTypeTel),
	))
```

### Hiding what the user types

You may hide what the user types, for a password, using the `Password()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Password()
```

> [!WARNING]
> `Password()` only hides the text on screen. The value still reaches the browser when the form fills or a hook sets it, so leave passwords out of the form's [`FillUsing()`](overview#filling-a-form), and hash them with [`SubmitUsing()`](overview#changing-a-fields-submitted-value) or in the form's submit handler.

#### Letting users reveal the password

You may add a button that reveals and hides what the user types, so they can check a long password, using the `Revealable()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Password().
	Revealable(true)
```

> [!WARNING]
> Revealing changes only what the screen shows. The value is no safer to fill, log or send back to the browser than with `Password()` alone, so the warning above still applies.

The button shows only while the input's type is a password, and it's disabled while the field is. The password is hidden again when the form submits, the type changes, or the field is disabled. Revealing doesn't change how the value is validated or submitted.

<DynamicSetting language="go" methods="Revealable()" expressions="browser" />

## Accepting numbers

You may accept only numbers using the `Numeric()` method, or only whole numbers using the `Integer()` method. The input then holds a number instead of text, with buttons that step it up and down, and the up and down arrow keys step it too:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("quantity").
	Integer().
	MinValue(1).
	MaxValue(100)
```

A numeric input submits decimal text, such as `"19.99"`; an integer input submits an `int64`. Both submit `nil` when empty. Required values can use scalars; optional values need pointers:

```go
type product struct {
	Quantity int64   `json:"quantity"`
	Price    string  `json:"price"`
	Weight   *string `json:"weight"`
}
```

In this example, make `quantity` and `price` required, while `weight` may be blank.

Decode a numeric value into a `string`, or into a decimal type such as `decimal.Decimal` from `github.com/shopspring/decimal`. To store it as a float, convert it in [`SubmitUsing()`](overview#changing-a-fields-submitted-value).

The browser holds the value as a JavaScript number. Filament rejects a numeric value whose shortest decimal representation has more than 15 significant digits and an integer beyond ±9007199254740991. Conversion to a number happens before validation, so filled or typed decimal text can already have rounded. Do not use a numeric input when you need to preserve arbitrary-precision decimal text. A numeric value submits as the shortest text that reads back as its number, so `19.90` submits `"19.9"`.

### Setting the minimum and maximum value

You may set the lowest and highest number the input accepts using the `MinValue()` and `MaxValue()` methods. The step buttons stop at them, a typed number outside them moves to the nearest one when the user leaves the input, and Filament validates them when the form submits:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("discount").
	Numeric().
	MinValue(0).
	MaxValue(100)
```

A callback returns a `*float64`, or `nil` for no limit.

<DynamicSetting language="go" methods="MinValue() MaxValue()" expressions="browser" />

### Setting the step

The input steps by `1` until you set another step using the `Step()` method. The value must land on a step, counted from `MinValue()`, or from 0 without one, so a numeric input accepts only whole numbers until you set a smaller step, such as `0.01` for an amount of money:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("price").
	Numeric().
	MinValue(0).
	Step(0.01)
```

A typed number snaps to the nearest step when the user leaves the input. A step that isn't positive counts as `1`.

<DynamicSetting language="go" methods="Step()" expressions="browser" />

## Copying the input value

Use `Copyable(true)` to show a copy button. Copying requires a secure context, such as HTTPS, a user gesture and browser Clipboard API support. Enable it only for values the user may copy. The button copies the displayed text, including unsaved edits, without the prefix or suffix. Disabled inputs cannot be copied. Users must first reveal a password using the toggle enabled by `Revealable(true)`.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("reference").
	Copyable(true).
	CopyMessage("Reference copied").
	CopyMessageDuration(3000)
```

Copying is off by default. The success message defaults to `Copied!` and remains visible for `2000` milliseconds. It is announced politely to assistive technology. If copying is unavailable or fails, the field shows guidance to copy manually; it does not report success. Copying does not call a server action, retrieve another value or send a notification.

<DynamicSetting language="go" methods="Copyable() CopyMessage() CopyMessageDuration()" expressions="browser" />

Each setter replaces only its own setting. For example, `Copyable(false)` disables copying without resetting the message or duration; a later `Copyable(true)` uses those settings again. Replaced callbacks do not run. Duration callbacks and expressions return `float64` milliseconds.

## Setting the default value

You may set the value the input starts with when the form has none, using the `Default()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Default("My site")
```

Filament uses the default when the form's [fill](overview#filling-a-form) has no value for the field, such as in a new [repeater](repeater) item. If the field appears later while you edit a [persisted record](persistence#mapping-allowed-attributes), the stored value, including `null`, takes precedence over the default.

<DynamicSetting language="go" methods="Default()" expressions="server" />

It reads the fields before this one as already filled.

## Setting a placeholder

You may set the text shown in the empty input using the `Placeholder()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Placeholder("Acme Inc.")
```

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

An empty text shows no placeholder:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("city").
	Placeholder(filament.Switch(filament.State("country"), "",
		filament.Case("gb", "London"),
		filament.Case("fr", "Paris"),
	))
```

## Adding affix text aside the field

You may place text before and after the input using the `Prefix()` and `Suffix()` methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("domain").
	Prefix("https://").
	Suffix(".com")
```

<DynamicSetting language="go" methods="Prefix() Suffix()" expressions="browser" />

For example, choose a unit from another field's value. An empty text shows no affix:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("weight").
	Suffix(filament.When(filament.State("unit").Is("lb"), "lb", "kg"))
```

## Limiting the length of the text

You may limit the value to a number of characters using the `MaxLength()` method. The input stops the user typing more, and Filament validates the length when the form submits:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	MaxLength(255)
```

Filament counts characters, not bytes, so `"café"` is 4 characters long. Passing `0` removes the limit.

<DynamicSetting language="go" methods="MaxLength()" expressions="browser" />

### Requiring a minimum length

You may require a filled value to have at least a number of characters using the `MinLength()` method. Filament validates it when the form submits:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Password().
	MinLength(8)
```

Filament counts characters, not bytes. An empty value passes unless the field is required. Passing `0` removes the minimum, and numeric and integer inputs ignore it.

<DynamicSetting language="go" methods="MinLength()" expressions="browser" />

### Requiring an exact length

You may require an exact number of characters using the `Length()` method, which sets both the minimum and the maximum:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("pin").
	Length(4)
```

<DynamicSetting language="go" methods="Length()" expressions="browser" />

For example, vary the limit by plan:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("headline").
	MaxLength(filament.When(filament.State("plan").Is("pro"), 255, 60))
```

## Suggesting values with a datalist

You may suggest values as the user types, such as manufacturers or recently used tags, using the `Datalist()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("manufacturer").
	Datalist([]string{"BMW", "Ford", "Mercedes-Benz", "Toyota"})
```

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. To limit the value to a list, use a [select](select) instead.

<DynamicSetting language="go" methods="Datalist()" expressions="browser" />

An empty list suggests nothing.

The whole list is sent to the browser, so only include values the user may see, and keep it short.

Browsers decide how suggestions look and which of them match what the user has typed, so they differ between browsers and devices. Password inputs show no suggestions. The list doesn't zoom with the page or follow high-contrast mode, and some screen reader and browser pairs, such as NVDA with Firefox, don't announce it, so don't rely on suggestions to tell users what to type: use a placeholder or [helper text](overview#adding-helper-text) for that.

## Validating text input

As well as [the validation every field has](overview#validating-fields), such as `Required()`, the text input validates its own value when the form submits:

- The value must be text, or a number for a numeric or integer input.
- A required text input fails when its value is empty or only whitespace.
- With `MinLength()`, a filled value must not have fewer characters than the minimum.
- With `MaxLength()`, the value must not have more characters than the limit.
- With `Email()`, the value must be a valid email address, with `URL()` a valid `http` or `https` URL, and with `Tel()` a valid phone number.
- With `Numeric()` or `Integer()`, the value must be within `MinValue()` and `MaxValue()` and land on a `Step()`, an integer must be whole, and a numeric value must have no more than 15 significant digits.

Each rule shows its error under the field, using the field's label, such as "The site name field must not be greater than 255 characters."
