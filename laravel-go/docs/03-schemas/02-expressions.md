---
title: Expressions
---

## Introduction

Each configuration method documents which of these forms it accepts:

- A fixed value, such as `Label("Full name")` or `Required(true)`.
- A callback, `func(ctx *filament.Context) (T, error)`, which reads the request and form state through the [`Context`](../forms/overview#field-callbacks).
- An expression, a `filament.Expression[T]`, built from the form's state. The server evaluates it when needed; settings that send the rule to the browser also update without a request.

Here the contact field's label, input type and requirement follow the "Contact by" select in the browser, and the "Agency" section shows once the agency is filled in. The server applies the same rules when it needs these settings:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Contact").
	Schema([]filament.Component{
		forms.NewSelect("contact_by").
			Label("Contact by").
			Options([]forms.SelectOption{
				forms.NewSelectOption("email", "Email"),
				forms.NewSelectOption("phone", "Phone"),
			}).
			Default("email"),
		forms.NewTextInput("contact").
			Label(filament.When(filament.State("contact_by").Is("phone"), "Phone number", "Email address")).
			InputType(filament.Switch(filament.State("contact_by"), forms.InputTypeEmail,
				filament.Case("phone", forms.InputTypeTel))).
			Required(filament.State("contact_by").IsFilled()),
		forms.NewTextInput("agency").
			HelperText("Fill in to add its contact."),
		schemas.NewSection("Agency").
			Visible(filament.State("agency").IsFilled()).
			Schema([]filament.Component{
				forms.NewTextInput("agency_contact").
					Required(true),
			}),
	})
```

None of these fields needs to be [live](../forms/live-updates). The browser updates the label, the input type, the required marker and the section on its own. The server validates `agency_contact` only while the section is visible.

Use an expression when the setting depends only on the form's values. Use a callback when it needs anything else, such as the request, the user's permissions, the database or the time. Make the fields a callback reads [`Live()`](../forms/live-updates), so the form renders again when they change.

> [!WARNING]
> When a setting sends an expression to the browser, every `When()` branch, every `Switch()` case and every `Value()` operand reaches it. Never put secrets, or values only some users may see, in browser expressions. A component that an expression hides is still sent to the browser too, and the form's state an expression reads comes from the browser, so never protect a value with an expression, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

You may read a value from the form's state with `filament.State()`, passing a state path relative to the component's container. It reads the path as `ctx.Get()` does. Each leading `../` leaves one level, such as a [repeater](../forms/repeater) item, and a leading `/` starts from the form. A repeater's value reads as the list of its item keys.

`filament.State()` reads declared fields and the record selectors sent to the browser for rendered items. For example, inside a repeater with `RecordIdentity(true)`, `filament.State("_record").IsFilled()` tells you whether the item carries a selector. Never use this untrusted value to authorize access to a record.

Container paths and undeclared paths within field values read as `null` on both server and browser. A server-hidden field also reads as `null` unless a non-server-hidden field shares its path. Hiding a repeater on the server also withholds its selectors.

An expression reads only the form's state and the values written into it. You may write in a value the server worked out with `filament.Value()`, such as one that a [`Schema()`](overview#working-out-components-from-the-forms-state) callback read from the request. The value must encode to JSON.

Each of these compares a value and returns a `filament.Expression[bool]`:

- `Is(value)` holds when the value is the same JSON, without converting between types, so `"1"` doesn't equal `1`. Numbers compare by value, so `1` equals `1.0`. Pass another operand to compare its value, such as `State("password").Is(State("password_confirmation"))`, or pass a literal JSON value directly. Operand pointers work too; completed expressions are not comparison arguments and panic. `IsNot(value)` is its opposite and accepts the same arguments.
- `IsIn(values...)` holds when the value equals one of the literal values. For a list, such as a multiple select's, it holds when the list holds one of them. `IsNotIn(values...)` is its opposite.
- `IsGreaterThan(number)` and `IsLessThan(number)` hold when the value is a number greater or less than `number`, a `float64` such as `17`. Text written as a number counts too, such as a text input's `"12.5"`. Anything else is never greater or less.
- `IsFilled()` holds when the value isn't blank, and `IsBlank()` when it is. `null`, text of only whitespace, and an empty list or object are blank, as for a required field.
- `IsTrue()` holds when the value is `true`.

You may chain completed expressions with `And(expression)` and `Or(expression)`, and invert one with `Not()`. Only the boolean `true` counts as holding: text, numbers, lists and objects do not. Each chained call combines the result so far with its argument, so `a.Or(b).And(c)` means `(a OR b) AND c`. Pass a completed expression as the argument to group it differently, such as `a.Or(b.And(c))`.

Use `filament.All()` for an explicit group in which every expression must hold, and `filament.Any()` for one in which at least one must hold:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("vat_number").
	Visible(filament.State("billing_type").Is("company").
		And(filament.Any(
			filament.State("country").IsNotIn("fr", "gb"),
			filament.State("tax_exempt").IsTrue(),
		)))
```

### Working out other values

You may work out a value other than a `bool` with `filament.When()`, which returns its second argument while its first holds, and its third otherwise. You may also use `filament.Switch()`, which returns the value of the first `filament.Case()` whose value equals the subject, using the same JSON equality as `Is()`. When none does, it returns the default it takes after the subject. Result branches and case values are literal JSON values, not operands or nested expressions. Result branches must have the same type:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("contact").
	Placeholder(filament.Switch(filament.State("contact_by"), "",
		filament.Case("email", "you@example.com"),
		filament.Case("phone", "+44 20 7946 0000"),
	))
```

## Following expressions

The browser follows an expression only when the component sends the rule with its props, using `filament.Prop`, as the [custom component guide](custom-components#following-expressions) explains. A server callback sends its resolved result, not executable Go. Fields read by a callback need [live updates](../forms/live-updates) when their changes should trigger a new server result.

Some settings accept expressions but evaluate them only on the server, at the point the setting is needed. A field default, for example, supplies a value when filling; it does not keep overwriting the user's edits. Server-only evaluation still uses the same state paths: server-hidden fields read as `nil`. Use a callback when you need protected values or server services.

The note beside each method states where expressions run. Where supported, fixed values, callbacks and expressions share a setter; the last call replaces the previous setting.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser, since its fields only read its own values. The server still disables it and refuses its submit, so the user sees the change once the page renders again. Disable it with a callback, or put the expression on the inner form's fields.
