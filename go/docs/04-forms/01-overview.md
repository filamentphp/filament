---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `NewForm()`, passing its [key](../schemas/overview#keys), and add it to a page's schema:

```go
import "github.com/filamentphp/filament-go"

type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}

func Settings() *filament.Page {
	return filament.NewPage("settings").WithSchema(
		filament.NewForm("settings").
			FillUsing(func(ctx *filament.Context) (any, error) {
				return settings{SiteName: "Acme Inc."}, nil
			}).
			Submit(func(ctx *filament.Context, submitted settings) error {
				// Save `submitted`...
				return nil
			}).
			WithSchema(
				filament.NewTextInput("site_name").Required(true),
				filament.NewTextInput("support_email").Email(),
			),
	)
}
```

## Form fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#state-paths) relative to the components around it, and its [key](../schemas/overview#keys) unless you set another.

## Filling a form

You may load the form's initial values each time the page renders, such as a record's attributes, using the `FillUsing()` method. The callback returns a value that encodes to a JSON object, such as a struct with a field for each form field, or `nil`:

```go
import "github.com/filamentphp/filament-go"

filament.NewForm("settings").
	FillUsing(func(ctx *filament.Context) (any, error) {
		return map[string]any{"site_name": "Acme Inc."}, nil
	})
```

Fields without a value there use their default. A `null` in the fill, such as a `nil` pointer, counts as a value and replaces the default, so leave the key out, such as with `omitempty`, to use the default. Each field converts its filled value to the type its React component sends back, so a select's integer ID becomes text, and `null` stays `null`. Returning a value that isn't an object or `nil` fails the request with a `500`.

## Submitting a form

You may handle a valid submission using the `Submit()` method. The handler receives the `*filament.Context` and the values of the form's enabled, visible fields, nested by state path and decoded into a type, such as a struct with a `json` tag for each field. `ctx.State` holds the same values undecoded:

```go
import "github.com/filamentphp/filament-go"

type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}

filament.NewForm("settings").
	Submit(func(ctx *filament.Context, submitted settings) error {
		// Save `submitted`...
		return nil
	})
```

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler, in one request. The form then shows the values that `FillUsing()` loads.

An empty text input and an empty single select submit `null`, which leaves their fields in the type at their zero value, or `nil` for a pointer. A disabled or hidden field isn't submitted, so its field in the type keeps its zero value too, and a handler that saves the whole type overwrites it. Values that don't decode into the type fail the request with a 500, since the type doesn't fit the form.

### Returning validation errors from the submit handler

An error the handler returns reaches `web.Fail` unchanged, so a `web.Errorf` error sets the response's status, except a `*web.InputError`, whose messages show under the fields whose state paths it names, as validation messages do:

```go
import (
	"github.com/filamentphp/filament-go"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

filament.NewForm("settings").
	Submit(func(ctx *filament.Context, submitted settings) error {
		if submitted.SiteName == "admin" {
			var invalid validation.Errors
			invalid.Add("site_name", "This name is reserved.")

			return &web.InputError{Fields: invalid}
		}

		return nil
	})
```

### Changing the submit button's label

You may set the label of the submit button using the `SubmitLabel()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewForm("settings").
	SubmitLabel("Save settings")
```

The `SubmitLabel()` method also takes a callback, which works out the label from the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record. A condition is evaluated on the server only, as the [schemas documentation](../schemas/overview#where-conditions-are-followed) explains.

## Setting a field's label

A field's label comes from its name until you set one, so `support_email` is labelled "Support email". You may set another using the `Label()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("name").
	Label("Full name")
```

Like every setting of a field, the `Label()` method also takes a callback, which works out the label each time the form renders, or a [condition](../schemas/overview#working-out-settings-from-the-forms-state), which the browser follows as the user types:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("name").
	Label(filament.When(filament.State("type").Eq("company"), "Company name", "Full name"))
```

## Adding helper text

You may set the text shown under a field using the `HelperText()` method, which also takes a callback or a condition. An empty text shows none:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("support_email").
	HelperText("Customers reply to this address.")
```

## Setting the default value of a field

Fields that hold one value, such as the [text input](text-input#setting-the-default-value) and the [select](select#setting-the-default-value), have a `Default()` method, which sets the value the field starts with when the form's fill has none.

## Validating fields

You may require a value using the `Required()` method, which also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state). A blank value fails:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("site_name").
	Required(true)
```

Each field also validates its own value, such as a text input's `MaxLength()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

## Disabling a field

You may stop the user changing a field's value using the `Disabled()` method, which also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("site_name").
	Disabled(true)
```

A disabled field keeps its initial value, or its default when the fill has none. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `SubmittedWhenDisabled()` method, which also takes a callback or a condition. The submit handler then receives the value the server has for it, not the browser's, so it isn't validated:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("slug").
	Disabled(true).
	SubmittedWhenDisabled(true)
```

When a field that isn't disabled shares its [state path](../schemas/overview#state-paths), such as a variant shown in its place, the path holds the browser's value instead, which is validated.

> [!WARNING]
> The form's state comes from the browser, so when a disabled field protects a value, decide from the request in a callback's `ctx`, such as the user's permissions, not from the form's state or a condition.

## Hiding a field

You may hide a field using the `Hidden()` method, or show it using its opposite, the `Visible()` method. Both take a fixed value, a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("company_name").
	Visible(filament.State("type").Eq("company"))
```

A hidden field isn't validated or submitted, and its methods can't be called. It keeps its place, so it shows there again.

> [!WARNING]
> A field that a condition hides is still sent to the browser, since the browser shows it again as the user types. Hide what the user mustn't see with a callback.

You may submit a hidden field anyway using the `SubmittedWhenHidden()` method, which also takes a callback or a condition. The submit handler receives the browser's value, so the field is still validated:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("company_name").
	Visible(filament.State("type").Eq("company")).
	SubmittedWhenHidden(true)
```

A field that is both hidden and disabled needs both methods. A [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

You may transform a field's value before the submit handler receives it using the `SubmittedStateUsing()` method, such as to hash a password. It runs only when the form saves, after validation:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("password").
	Password().
	SubmittedStateUsing(func(ctx *filament.Context, value any) (any, error) {
		// Hash `value`...
		return value, nil
	})
```

### Leaving a field out of the submission

You may leave a field out of the values the submit handler receives by passing `false` to the `Submitted()` method. It still validates:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("password_confirmation").
	Password().
	Submitted(false)
```

The `Submitted()` method also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state), such as to keep an empty password from replacing the current one:

```go
import "github.com/filamentphp/filament-go"

filament.NewTextInput("password").
	Password().
	Submitted(filament.State("password").Filled())
```

## Field callbacks

Every callback receives one `*filament.Context`, followed only by its own input, such as a search or a method's arguments:

- It is the request's `context.Context`, as a handler's `*web.Request` is, so pass it to the database, the cache and auth.
- `ctx.Get()`, `ctx.String()` and `ctx.Set()` read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `ctx.State` is the whole form's state, read and written by absolute state path.
- `ctx.Old`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is the field's value before the change.

Don't keep a `Context` after the callback returns.

Callbacks run each time the form renders, validates or runs a method, so they see the values the user has now. Within one request, the callbacks that work out a form's components and whether its fields are hidden or disabled run once for each set of values, and a form fills once, except after a successful submit, which fills it again.

Each callback gets its own copy of the form's state, so what one sets doesn't reach another, except in [hooks](live-updates#running-a-hook-when-a-field-changes), whose changes reach the browser.

### Authorizing users

The form's state comes from the browser unvalidated. Read the logged-in user with `ctx`, as you would with a request, to authorize or scope what a callback returns, and never decide what a user may see or change from the form's state alone.
