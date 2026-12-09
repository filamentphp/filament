---
title: Expressions
---

## Introduction

Each setting's method takes one of three forms:

- A fixed value, such as `Label("Full name")` or `Required(true)`.
- A callback, `func(ctx *filamentlaravel.Context) (T, error)`, which the server runs each time the form renders, validates and submits. It reads the request and the form's state through the [`Context`](../forms/overview#field-callbacks).
- An expression, a `filamentlaravel.Expression[T]`, built from the form's state, which both the server and the browser evaluate.

The browser follows an expression as the user types, without a request. The server applies the same rule each time it renders, validates and submits, so the two agree. Here the contact field's label, input type and requirement follow the "Contact by" select, and the "Agency" section shows once the agency is filled in:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSection("Contact").Schema([]filamentlaravel.Component{
	filamentlaravel.NewSelect("contact_by").
		Label("Contact by").
		Options([]filamentlaravel.SelectOption{
			filamentlaravel.NewSelectOption("email", "Email"),
			filamentlaravel.NewSelectOption("phone", "Phone"),
		}).
		Default("email"),
	filamentlaravel.NewTextInput("contact").
		Label(filamentlaravel.When(filamentlaravel.State("contact_by").Is("phone"), "Phone number", "Email address")).
		InputType(filamentlaravel.Switch(filamentlaravel.State("contact_by"), filamentlaravel.InputTypeEmail,
			filamentlaravel.Case("phone", filamentlaravel.InputTypeTel))).
		Required(filamentlaravel.State("contact_by").IsFilled()),
	filamentlaravel.NewTextInput("agency").
		HelperText("Fill in to add its contact."),
	filamentlaravel.NewSection("Agency").
		Visible(filamentlaravel.State("agency").IsFilled()).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("agency_contact").Required(true)}),
})
```

None of these fields needs to be [live](../forms/live-updates). The browser updates the label, the input type, the required marker and the section on its own. The server validates `agency_contact` only while the section is visible.

Use an expression when the setting depends only on the form's values. Use a callback when it needs anything else, such as the request, the user's permissions, the database or the time. Make the fields a callback reads [`Live()`](../forms/live-updates), so the form renders again when they change.

> [!WARNING]
> Everything written into an expression reaches the browser: every `When()` branch, every `Switch()` case and every `Value()` operand. Never put secrets, or values only some users may see, in one. A component that an expression hides is still sent to the browser too, and the form's state an expression reads comes from the browser, so never protect a value with an expression, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

You may read a value from the form's state with `filamentlaravel.State()`, passing a state path relative to the component's container. It reads the path as `ctx.Get()` does. Each leading `../` leaves one level, such as a [repeater](../forms/repeater) item, and a leading `/` starts from the form. A repeater's value reads as the list of its item keys.

Read fields' values with `filamentlaravel.State()`. Only declared field paths are readable: container paths and undeclared paths within field values read as `null` on both server and browser. A server-hidden field also reads as `null` unless a non-server-hidden field shares its path.

An expression reads only the form's state and the values written into it. You may write in a value the server worked out with `filamentlaravel.Value()`, such as one that a [`Schema()`](overview#working-out-components-from-the-forms-state) callback read from the request. The value must encode to JSON.

Each of these compares a value and returns a `filamentlaravel.Expression[bool]`:

- `Is(value)` holds when the value is the same JSON, without converting between types, so `"1"` doesn't equal `1`. Numbers compare by value, so `1` equals `1.0`. Pass another operand to compare its value, such as `State("password").Is(State("password_confirmation"))`, or pass a literal JSON value directly. Operand pointers work too; completed expressions are not comparison arguments and panic. `IsNot(value)` is its opposite and accepts the same arguments.
- `IsIn(values...)` holds when the value equals one of the literal values. For a list, such as a multiple select's, it holds when the list holds one of them. `IsNotIn(values...)` is its opposite.
- `IsGreaterThan(number)` and `IsLessThan(number)` hold when the value is a number greater or less than `number`, a `float64` such as `17`. Text written as a number counts too, such as a text input's `"12.5"`. Anything else is never greater or less.
- `IsFilled()` holds when the value isn't blank, and `IsBlank()` when it is. `null`, text of only whitespace, and an empty list or object are blank, as for a required field.
- `IsTrue()` holds when the value is `true`.

You may chain completed expressions with `And(expression)` and `Or(expression)`, and invert one with `Not()`. Only the boolean `true` counts as holding: text, numbers, lists and objects do not. Each chained call combines the result so far with its argument, so `a.Or(b).And(c)` means `(a OR b) AND c`. Pass a completed expression as the argument to group it differently, such as `a.Or(b.And(c))`.

Use `filamentlaravel.All()` for an explicit group in which every expression must hold, and `filamentlaravel.Any()` for one in which at least one must hold:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("vat_number").
	Visible(filamentlaravel.State("billing_type").Is("company").
		And(filamentlaravel.Any(
			filamentlaravel.State("country").IsNotIn("fr", "gb"),
			filamentlaravel.State("tax_exempt").IsTrue(),
		)))
```

### Working out other values

You may work out a value other than a `bool` with `filamentlaravel.When()`, which returns its second argument while its first holds, and its third otherwise. You may also use `filamentlaravel.Switch()`, which returns the value of the first `filamentlaravel.Case()` whose value equals the subject, using the same JSON equality as `Is()`. When none does, it returns the default it takes after the subject. Result branches and case values are literal JSON values, not operands or nested expressions. Result branches must have the same type:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewTextInput("contact").
	Placeholder(filamentlaravel.Switch(filamentlaravel.State("contact_by"), "",
		filamentlaravel.Case("email", "you@example.com"),
		filamentlaravel.Case("phone", "+44 20 7946 0000"),
	))
```

## Where expressions are followed

The browser follows expressions on the settings a component sends it, as the user types:

- A field's label, helper text, and whether it's required, disabled or hidden.
- A section's heading and description, and whether it's hidden or disabled.
- A text's content.
- A [text input](../forms/text-input)'s type, placeholder, prefix, suffix and maximum length.
- A [select](../forms/select)'s options, placeholder, and whether it's searchable or multiple.
- A [repeater](../forms/repeater)'s add button label.
- The props a [custom field](../forms/custom-fields#adding-settings) or [custom component](custom-components#following-expressions) sends as a `filamentlaravel.Prop`.

Other settings evaluate an expression on the server only, each time it needs them, from the state it has: a field's default value, whether a field is submitted, also while it's hidden or disabled, a layout's [relationship condition](../forms/persistence#conditioning-singular-relationship-writes) using `RelationshipCondition()`, a form's submit button label, and the keys a field [renders again](../forms/live-updates#rendering-only-some-components-again), including whether it renders only itself.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser, since its fields only read its own values. The server still disables it and refuses its submit, so the user sees the change once the page renders again. Disable it with a callback, or put the expression on the inner form's fields.
