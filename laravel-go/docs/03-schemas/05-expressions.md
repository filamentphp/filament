---
title: Expressions
---

## Introduction

A `filament.Expression` describes a rule over form state. Supported settings follow the rule in the browser as the user types, without a request. The server evaluates the same rule when needed:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Support").
	Schema([]filament.Component{
		forms.NewTextInput("email").
			Email(),
		forms.NewTextInput("phone").
			Tel().
			Required(true).
			Visible(filament.State("email").IsBlank()),
	})
```

Neither field needs `Live()`. The phone field appears when the email is blank, and the server validates it only while it is visible. Use an expression for settings that depend only on form values. Use a callback that reads [`ctx`](../forms/overview#field-callbacks) when a setting needs the request, permissions, database or time; make controlling fields [live](../forms/live-updates) when their changes need a server render.

> [!WARNING]
> The browser receives every value in an expression, including branches that aren't selected, and every component an expression hides, with everything inside it. Never put secrets in an expression or use one to authorize access, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

`filament.State("path")` reads a field's value relative to the component's container, like `ctx.Get()`. Each leading `../` leaves one level, and a leading `/` starts at the form. A field hidden by a fixed value or a callback reads as `null`. In a repeater item with record identity, such as a relationship repeater's, `filament.State("_record").IsFilled()` tells an existing record from a new item, but the browser can change it, so never use it to authorize access.

`filament.State()` and `filament.Value(value)`, which holds a literal value, are operands. Compare them to build an expression:

- `Is(value)` compares without converting types, so `"1"` differs from `1`. Pass another operand to compare fields: `filament.State("email").Is(filament.State("email_confirmation"))`.
- `IsNot(value)` is the opposite of `Is()`.
- `IsIn("email", "phone")` checks that the value is one of a list of literal values. `IsNotIn()` is its opposite.
- `IsGreaterThan(10)` and `IsLessThan(10)` compare numbers, including decimal text such as `"12.5"`.
- `IsFilled()` and `IsBlank()` check for `null`, whitespace-only text and empty lists. Zero and `false` count as filled.
- `IsTrue()` checks for `true`.
- `Not()` negates an expression.

Combine expressions with `And()` and `Or()`, or use `filament.All(expressions...)` and `filament.Any(expressions...)` for a group:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("vat_number").
	Visible(
		filament.State("billing_type").Is("company").
			And(filament.State("country").IsNotIn("fr", "gb")),
	)
```

Chains group from left to right: `first.Or(second).And(third)` means `(first OR second) AND third`. Write `first.Or(second.And(third))` to group the last two.

### Working out other values

`filament.When(condition, then, otherwise)` picks one of two literal values. `filament.Switch(subject, otherwise, cases...)` picks the result of the first matching `filament.Case(value, result)`, or the fallback, which comes before the cases. Results must be literal values of the type the setting expects, so a boolean setting needs a boolean in every branch:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("contact").
	Label(filament.When(
		filament.State("contact_by").Is("phone"),
		"Phone number",
		"Email address",
	)).
	InputType(filament.Switch(
		filament.State("contact_by"),
		forms.InputTypeEmail,
		filament.Case("phone", forms.InputTypeTel),
	))
```

## Following expressions in the browser

The note beside each method says whether the browser follows its expressions, only the server evaluates them, or it doesn't accept them. A server-only setting, such as a field's default, evaluates its expression when the server needs the value. A custom component sends an expression to the browser with a `filament.Prop`, as the [custom components documentation](custom-components#following-expressions) explains.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser, since its fields read only their own form's values. Disable it with a callback, or put the expression on the inner form's fields.
