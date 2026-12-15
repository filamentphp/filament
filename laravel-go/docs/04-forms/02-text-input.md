---
title: Text input
---

## Introduction

The text input allows you to interact with a string. It submits `null` when empty, so use a pointer for optional text in your submit handler's input type:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name")
```

```go
type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}
```

See [forms](01-overview.md) for filling, submitting, visibility, labels and callbacks.

## Setting the HTML input type

You may set the type of string using a set of methods. Some, such as `Email()`, also provide validation:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("support_email").
	Email() // or
	// Numeric()
	// Integer()
	// Password()
	// Tel()
	// URL()
```

Email and HTTP/HTTPS URLs use the same `email` and `url` rules as your app's own validation. [Numeric and integer inputs](#accepting-numbers) hold a number instead of text.

You may instead use the `Type()` method, with one of `forms.InputTypeText` (the default), `forms.InputTypeEmail`, `forms.InputTypePassword`, `forms.InputTypeTel`, `forms.InputTypeURL`, `forms.InputTypeNumeric` or `forms.InputTypeInteger`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("contact").
	Type(filament.When(filament.State("contact_by").Is("phone"), forms.InputTypeTel, forms.InputTypeEmail))
```

<DynamicSetting language="go" methods="Type()" expressions="browser" />

The `Email()`, `Numeric()`, `Integer()`, `Password()`, `Tel()` and `URL()` shortcuts take no arguments. Use `Type()` for a type that changes.

Switching between text and numbers converts the existing value. Invalid decimal text stays editable.

## Setting the HTML input mode

You may set the [`inputmode` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#inputmode) of the input using the `InputMode()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("verification_code").
	InputMode("numeric")
```

Without one, numeric and integer inputs choose a number keyboard that suits their step and minimum value.

<DynamicSetting language="go" methods="InputMode()" expressions="browser" />

## Accepting numbers

`Numeric()` accepts only numbers and `Integer()` only whole numbers:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("quantity").
	Integer()
```

A numeric input submits its number as decimal text, such as `"19.99"`. An integer input submits an `int64`. Either submits `nil` when empty, so optional values need pointers:

```go
type product struct {
	Quantity int64   `json:"quantity"`
	Price    string  `json:"price"`
	Weight   *string `json:"weight"`
}
```

Decode a numeric value into a `string`, or into a decimal type such as `decimal.Decimal` from `github.com/shopspring/decimal`. To store it as a float, convert it in [`SubmitUsing()`](01-overview.md#changing-a-fields-submitted-value).

The browser holds the value as a JavaScript number. Filament rejects a numeric value whose shortest decimal representation has more than 15 significant digits and an integer beyond ±9007199254740991, so don't use a numeric input when you need arbitrary-precision decimal text. A numeric value submits as the shortest text that reads back as its number, so `19.90` submits `"19.9"`.

## Setting the numeric step

You may set the step of a numeric or integer input using the `Step()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("price").
	Numeric().
	MinValue(0).
	Step(0.01)
```

With a step, the input has buttons and arrow keys that step the value up and down, a typed number snaps to the nearest step when the user leaves the input, and Filament validates that the value lands on a step, counted from `MinValue()`, or from 0 without one. Without a step, a numeric input accepts any decimal and has no step buttons, and an integer input steps by `1`. A step that isn't positive removes it.

<DynamicSetting language="go" methods="Step()" expressions="browser" />

## Autocompleting text

You may allow the text to be [autocompleted by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#autocomplete) using the `Autocomplete()` method. Pass `"off"` to turn it off:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Password().
	Autocomplete("new-password")
```

<DynamicSetting language="go" methods="Autocomplete()" expressions="browser" />

### Autocompleting text with a datalist

You may suggest values as the user types using the `Datalist()` method. An empty list suggests nothing:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("manufacturer").
	Datalist([]string{"BMW", "Ford", "Mercedes-Benz", "Porsche", "Toyota", "Volkswagen"})
```

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. Use a [select](03-select.md) if the value must be one of a list. The whole list is sent to the browser, so only include values the user may see.

Browsers decide how suggestions look and which of them match, and password inputs show none. Some screen reader and browser pairs, such as NVDA with Firefox, don't announce them, so use a placeholder or helper text to tell users what to type.

<DynamicSetting language="go" methods="Datalist()" expressions="browser" />

## Autocapitalizing text

You may allow the text to be [autocapitalized by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#autocapitalize) using the `Autocapitalize()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Autocapitalize("words")
```

<DynamicSetting language="go" methods="Autocapitalize()" expressions="browser" />

## Setting a placeholder

You may show text while the input is empty using the `Placeholder()` method. Empty text removes it:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Placeholder("Acme Studio")
```

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

## Adding affix text aside the field

You may place text before and after the input using the `Prefix()` and `Suffix()` methods, without adding it to the value:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("domain").
	Prefix("https://").
	Suffix(".com")
```

Use `InlinePrefix(true)` and `InlineSuffix(true)` to show an affix inside the input instead of beside it:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("price").
	Numeric().
	Prefix("€").
	InlinePrefix(true)
```

<DynamicSetting language="go" methods="Prefix() Suffix() InlinePrefix() InlineSuffix()" expressions="browser" />

### Using icons as affixes

You may place an icon before and after the input using the `PrefixIcon()` and `SuffixIcon()` methods:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("domain").
	URL().
	SuffixIcon(filament.HeroiconGlobeAlt)
```

<DynamicSetting language="go" methods="PrefixIcon() SuffixIcon()" expressions="browser" />

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `PrefixIconColor()` and `SuffixIconColor()` methods:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("domain").
	URL().
	SuffixIcon(filament.HeroiconCheckCircle).
	SuffixIconColor(filament.ColorSuccess)
```

<DynamicSetting language="go" methods="PrefixIconColor() SuffixIconColor()" expressions="browser" />

## Revealable password inputs

When using `Password()`, you can also make the input `Revealable()`, so that the user can see a plain text version of the password they're typing by clicking a button:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Password().
	Revealable(true)
```

Masking doesn't protect a value sent to the browser: leave existing passwords out of the fill and hash new ones in your submit handler or with the field's `SubmitUsing()`.

<DynamicSetting language="go" methods="Revealable()" expressions="browser" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, such that clicking on a button next to the input copies the text to the clipboard, and optionally specify a custom confirmation message and duration in milliseconds:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("api_key").
	Label("API key").
	Copyable(true).
	CopyMessage("Copied!").
	CopyMessageDuration(1500)
```

The message defaults to "Copied" and shows for 2000 milliseconds, and is announced to assistive technology. The button copies the displayed text, including unsaved edits, without the prefix or suffix. Disabled inputs can't be copied, and a password must be revealed first. Each setter replaces only its own setting.

<DynamicSetting language="go" methods="Copyable() CopyMessage() CopyMessageDuration()" expressions="browser" />

> [!WARNING]
> Copying only works in a secure context, such as HTTPS.

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the input value using the `Trim()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Trim(true)
```

Trimming applies to validation and the submitted value, without changing the browser value.

<DynamicSetting language="go" methods="Trim()" expressions="none" />

## Making the field read-only

Not to be confused with [disabling the field](01-overview.md#disabling-a-field), you may make the field "read-only" using the `ReadOnly()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("reference").
	ReadOnly(true)
```

A read-only field is still focusable and can be copied, has no disabled styling, and is still submitted, so the browser can change its value. Use [`Submitted(false)`](01-overview.md#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="go" methods="ReadOnly()" expressions="browser" />

## Text input validation

As well as the rules in [validating fields](01-overview.md#validating-fields), the value must be text, or a number for a numeric or integer input, and a required text input fails when its value is empty or only whitespace. There are additional rules that are specific to text inputs.

### Length validation

You may limit the length of the input by setting the `MinLength()` and `MaxLength()` methods. They're validated when the form submits, and the maximum also stops the user typing past it:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	MinLength(2).
	MaxLength(255)
```

You can also specify the exact length of the input by setting the `Length()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("code").
	Length(8)
```

On a numeric or integer input, these count digits instead of characters. A length of `0` removes a limit.

<DynamicSetting language="go" methods="MinLength() MaxLength() Length()" expressions="browser" />

### Size validation

You may validate the minimum and maximum value of a numeric input by setting the `MinValue()` and `MaxValue()` methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("quantity").
	Integer().
	MinValue(1).
	MaxValue(100)
```

On an integer input, or a numeric input with a step, the step buttons stop at them, and a typed number outside them moves to the nearest one when the user leaves the input. A callback returns a `*float64`, or `nil` for no limit.

<DynamicSetting language="go" methods="MinValue() MaxValue()" expressions="browser" />

### Phone number validation

When using a `Tel()` field, the value will be validated using `forms.DefaultTelRegex`, `^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`. This checks syntax, not whether the number exists.

If you wish to change that, then you can use the `TelRegex()` method, with [RE2 syntax](https://pkg.go.dev/regexp/syntax):

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("phone").
	Tel().
	TelRegex(`^\+[0-9]{8,15}$`)
```

<DynamicSetting language="go" methods="TelRegex()" expressions="none" />
