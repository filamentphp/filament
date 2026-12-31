---
title: Text input
---

## Introduction

The text input allows you to interact with a string. It submits `null` when empty, so decode optional text into a pointer:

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

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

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

[Numeric and integer inputs](#accepting-numbers) hold a number instead of text unless you configure a [mask](#input-masking), [stripping or trimming](#stripping-characters).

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

## Setting the HTML input mode

You may set the [`inputmode` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#inputmode) of the input using the `InputMode()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("verification_code").
	InputMode("numeric")
```

<DynamicSetting language="go" methods="InputMode()" expressions="browser" />

## Accepting numbers

`Numeric()` accepts only numbers and `Integer()` only whole numbers:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("quantity").
	Integer()
```

A numeric input submits decimal text, such as `"19.99"`. An integer input submits an `int64`:

```go
type product struct {
	Quantity int64   `json:"quantity"`
	Price    string  `json:"price"`
	Weight   *string `json:"weight"`
}
```

Decode a numeric value into a `string`, or into a decimal type such as `decimal.Decimal` from `github.com/shopspring/decimal`. To store it as a float, convert it in [`SubmitUsing()`](overview#changing-a-fields-submitted-value).

A numeric value may have up to 15 significant digits and an integer may be up to ±9007199254740991. Trailing zeros are dropped, so `19.90` submits `"19.9"`.

[`ValidationMessages()`](validation#validation-messages) replaces these checks' messages by rule name, such as `numeric`, `multiple_of` or `significant_digits`.

## Setting the numeric step

You may set the step of a numeric or integer input using the `Step()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("price").
	Numeric().
	MinValue(0).
	Step(0.01)
```

Filament validates that the value lands on a step, counted from `MinValue()` or 0. A step that isn't positive removes it.

If stepping would require more than 15 digits, Filament hides the step buttons so you can edit the value without rounding it.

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

You may suggest values as the user types using the `Datalist()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("manufacturer").
	Datalist([]string{"BMW", "Ford", "Mercedes-Benz", "Porsche", "Toyota", "Volkswagen"})
```

The user may still type any value, so use a [select](select) if it must be one of a list. The whole list is sent to the browser, so only include values the user may see.

Some screen readers don't announce suggestions, so tell users what to type with a placeholder or helper text.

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

You may show text while the input is empty using the `Placeholder()` method:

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

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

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

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Suffix actions appear in the order you add them, before the built-in password reveal, copy and number step buttons.

Use `PrefixAction()` or `SuffixAction()` to place an [action](../actions/overview) before or after the input. Each call adds another action. Use `PrefixActions()` or `SuffixActions()` to add several at once:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("sku").
	SuffixAction(actions.NewAction("viewProducts").
		Icon(filament.HeroiconMagnifyingGlass).
		URL("/admin/products"))
```

<DynamicSetting language="go" methods="PrefixActions() SuffixActions()" expressions="none" />

## Revealable password inputs

When using `Password()`, you can also make the input `Revealable()`, so that the user can see a plain text version of the password they're typing by clicking a button:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Password().
	Revealable(true)
```

The browser receives the value even while it's masked, so don't fill existing passwords, and hash new ones in your submit handler or `SubmitUsing()`.

<DynamicSetting language="go" methods="Revealable()" expressions="browser" />

## Allowing the text to be copied to the clipboard

Use `Copyable()` to add a button next to the input that copies its text to the clipboard. You may customize the confirmation message using `CopyMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("api_key").
	Label("API key").
	Copyable(true).
	CopyMessage("Copied!")
```

The button copies the text in the input, without its affixes. A password must be revealed first.

<DynamicSetting language="go" methods="Copyable() CopyMessage()" expressions="browser" />

> [!WARNING]
> Copying only works in a secure context, such as HTTPS.

## Input masking

You may use the `Mask()` method to format the text as the user types:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("birthday").
	Mask("99/99/9999").
	Placeholder("MM/DD/YYYY")
```

In a pattern, `9` takes a digit, `a` takes a letter in any alphabet and `*` takes either. Other characters are added as the user reaches them, and characters that don't fit are dropped.

<DynamicSetting language="go" methods="Mask()" expressions="browser" />

A function returns a pattern or a `*Mask`, where an empty pattern or `nil` sends no mask, and an expression returns a pattern.

The input holds the formatted text, such as `(555) 123-4567`, which [`ctx.Get()`](overview#changing-a-fields-submitted-value) reads in the field's callbacks. Use [`StripCharacters()`](#stripping-characters) to remove the mask's characters, so validation and your submit handler receive `5551234567`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("phone").
	Tel().
	Mask("(999) 999-9999").
	StripCharacters([]string{"(", ")", " ", "-"}).
	Length(10)
```

The mask only guides typing, so the server validates whatever the browser submits with the field's rules. A value you fill shows formatted when formatting drops none of its characters, and is submitted unchanged until the user edits it.

### Using a dynamic mask

To change the pattern as the user types, [register a dynamic mask](../../../ui/docs/04-custom-fields.md#registering-dynamic-masks) in your frontend and pass its name to `forms.NewMask()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("card_number").
	Mask(forms.NewMask("cardNumber")).
	StripCharacters(" ")
```

You may pass JSON values to the registered mask using `Arguments()`, such as `forms.NewMask("cardNumber").Arguments(map[string]any{"issuer": "amex"})`.

### Masking amounts

`forms.NewMoneyMask()` groups thousands and limits the decimals as the user types. On a numeric input, strip the thousands separator so the server can read the number:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("amount").
	Numeric().
	Mask(forms.NewMoneyMask()).
	StripCharacters(",")
```

You may set the decimal separator (`.` by default) using `MoneyDecimalSeparator()`, the thousands separator (`,`, or `.` when the decimal separator is `,`) using `MoneyThousandsSeparator()` and the precision (2 decimals by default) using `MoneyPrecision()`.

A masked numeric input shows a text box instead of step buttons. Use a text input for a `,` decimal separator, because a numeric input can't read `1234,56`.

## Stripping characters

You may use `StripCharacters()` to remove a string or a slice of strings before validation. For example, `$1,200` submits as `"1200"`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("amount").
	Numeric().
	StripCharacters([]string{"$", ","}).
	Trim(true)
```

Filament removes each literal string in order. Use `WithoutStripCharacters()` to stop stripping characters.

<DynamicSetting language="go" methods="StripCharacters()" expressions="none" />

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the input value using the `Trim()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Trim(true)
```

Filament strips characters, then trims whitespace, then validates the result. Empty text becomes `null`. Neither setting changes what you type, and both are off by default, including on passwords. Pass `false` to turn trimming off.

Laravel's default middleware trims fields other than `password`, `password_confirmation` and `current_password` before Filament receives them. [Configure input middleware](../introduction/installation#preserving-form-input) to preserve spaces and empty strings. Exceptions match literal paths only, not generated repeater keys.

With either setting, numeric inputs use a text box instead of step buttons so you can enter formatted amounts. The server cleans the text before parsing the number and checking the step, range and precision.

<DynamicSetting language="go" methods="Trim()" expressions="none" />

## Making the field read-only

Not to be confused with [disabling the field](overview#disabling-a-field), you may make the field "read-only" using the `ReadOnly()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("reference").
	ReadOnly(true)
```

A read-only field is still focusable and submitted, so the browser can change its value. Use [`Submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="go" methods="ReadOnly()" expressions="browser" />

## Text input validation

As well as all rules listed in [validating fields](overview#validating-fields), there are additional rules that are specific to text inputs.

### Length validation

You may limit the length of the input by setting the `MinLength()` and `MaxLength()` methods:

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

Use a positive integer, or `0` to remove a limit. Text lengths count Unicode code points: `🙂` and `é` each count as one, while `e` followed by a combining accent counts as two. The browser limits typing and pasting unless you configure stripping or trimming, in which case the server checks the cleaned text.

On a numeric or integer input, the converted number must contain only digits, without a minus sign or decimal point. Use a text input for codes where leading zeros matter.

You can [customize the messages](validation#validation-messages) with `min`, `max` and `size` for text or `min_digits`, `max_digits` and `digits` for numbers.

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

A callback can return a `float64` for a limit that always applies, or a `*float64` to allow `nil` for no limit. For example, you may limit the quantity only for express delivery:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("quantity").
	Integer().
	MinValue(1).
	MaxValue(func(ctx *filament.Context) (*float64, error) {
		if ctx.String("delivery") == "express" {
			return new(10.0), nil
		}

		return nil, nil
	})
```

<DynamicSetting language="go" methods="MinValue() MaxValue()" expressions="browser" />

### Phone number validation

When using a `Tel()` field, the value will be validated using `forms.DefaultTelRegex`, `^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r ./0-9]*$`.

If you wish to change that, then you can use the `TelRegex()` method, with [RE2 syntax](https://pkg.go.dev/regexp/syntax):

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("phone").
	Tel().
	TelRegex(`^\+[0-9]{8,15}$`)
```

Pass an empty string to restore the default. An invalid pattern raises a configuration error at registration or when the callback runs. Use the `regex` key in `ValidationMessages()` to change the message for a number that doesn't match.

<DynamicSetting language="go" methods="TelRegex()" expressions="none" />
