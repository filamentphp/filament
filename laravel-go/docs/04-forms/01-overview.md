---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `forms.NewForm()`, passing its [key](../schemas/overview#setting-component-keys), and add it to a page's schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}

func Settings() *filament.Page {
	return filament.NewPage("settings").
		Schema([]filament.Component{
			forms.NewForm("settings").
				FillUsing(func(ctx *filament.Context) (any, error) {
					return settings{SiteName: "Acme Inc."}, nil
				}).
				Schema([]filament.Component{
					forms.NewTextInput("site_name").
						Required(true),
					forms.NewTextInput("support_email").
						Email(),
				}).
				SubmitUsing(func(ctx *filament.Context, submitted settings) error {
					// Save `submitted`...
					return nil
				}),
		})
}
```

For native model writes, you may opt into [persistence](persistence) instead of `FillUsing()` and `SubmitUsing()`. Each form then creates or updates its own root and mapped owned relationships. [Subjects](subjects) alone remain passive.

## Adding fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [File upload](file-upload)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#nesting-state) relative to the components around it, and its [key](../schemas/overview#setting-component-keys) unless you set another.

## Filling a form

You may load the form's initial values each time the page renders, such as a record's attributes, using the `FillUsing()` method. The callback returns a value that encodes to a JSON object, such as a struct with a field for each form field, or `nil`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("settings").
	FillUsing(func(ctx *filament.Context) (any, error) {
		return map[string]any{"site_name": "Acme Inc."}, nil
	})
```

Fields without a value there use their default. A `null` in the fill, such as a `nil` pointer, counts as a value and replaces the default. To use the default, leave the key out, such as with `omitempty`.

<DynamicSetting language="go" methods="FillUsing()" expressions="none" />

Each field converts its filled value to the type its React component sends back, so a select's integer ID becomes text. Returning a value that isn't an object or `nil` fails the request with a `500`.

### Changing a field's filled value

You may transform a loaded or default value using the field's `FillUsing()` method. It runs before the field's built-in `BrowserState()` conversion, including when a new field or repeater item receives its default:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("slug").
	FillUsing(func(ctx *filament.Context, value any) (any, error) {
		text, _ := value.(string)

		return strings.ToLower(strings.TrimSpace(text)), nil
	})
```

Return the transformed value; changes to the callback's state do not affect other fields. The callback does not run on browser input, hook or method writes, or old-value normalization. On a repeater, it transforms loaded items before they receive keys and their child fields fill. Each `FillUsing()` call replaces the previous callback.

<DynamicSetting language="go" methods="FillUsing()" expressions="none" />

Fields fill in schema order. A callback reading a sibling sees its transformed value if that sibling has already filled, otherwise its raw loaded value or no value if it has no loaded value. Place dependencies earlier in the schema, or normalize shared source data in the form's `FillUsing()`.

## Submitting a form

<DynamicSetting language="go" methods="SubmitUsing()" expressions="none" />

You may handle a valid submission using the `SubmitUsing()` method. The handler receives the `*filament.Context` and the values of the form's enabled, visible fields, nested by state path and decoded into a type, such as a struct with a `json` tag for each field. `ctx.State` holds the same values undecoded:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type settings struct {
	SiteName     string  `json:"site_name"`
	SupportEmail *string `json:"support_email"`
}

forms.NewForm("settings").
	SubmitUsing(func(ctx *filament.Context, submitted settings) error {
		// Save `submitted`...
		return nil
	})
```

> [!WARNING]
> The submitted values come from the browser, so check what the user may change from the request, as [authorizing users](../security/authorizing-users) explains.

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler, in one request. The form then shows the values that `FillUsing()` loads.

If you submit a page or modal form with an [action](../actions/modals#customizing-the-footer), read the action's arguments with `ctx.MountArguments()` in `SubmitUsing()` or `SubmitResultUsing()`. These arguments override matching opening arguments for that submission. They aren't validated form data and don't change form state. Check their values and authorize the requested operation yourself.

If your handler succeeds but the form can't reload, Filament reports the error on the server and returns `savedWithoutReload: true` without form data. Reload the page before editing again. Retrying the submission could repeat the write.

An empty text input, single select or single [file upload](file-upload) submits `null`, so use a pointer for an optional scalar field. An empty [multiple select](select#choosing-several-options) or [multiple file upload](file-upload#uploading-multiple-files) submits an empty list.

Hidden and disabled fields are omitted by default. Use a pointer or the `omitempty` or `omitzero` tag option for a field that may be absent. If a field is missing or its value doesn't fit your type, the request fails with a `500` that names the field. Besides pointers, interfaces such as `any` and types with their own `UnmarshalJSON` other than `time.Time` can accept `null`.

Field names bind case-insensitively, and unknown members are ignored, as in `encoding/json`. If several member names match one field, each value must independently satisfy its required-field, `null` and shape rules, even when merging those values could produce a valid final object.

### Returning validation errors from the submit handler

Return a `*web.InputError` to show messages under fields by state path. Other errors fail the request:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

forms.NewForm("settings").
	SubmitUsing(func(ctx *filament.Context, submitted settings) error {
		if submitted.SiteName == "admin" {
			var validationErrors validation.Errors
			validationErrors.Add("site_name", "This name is reserved.")

			return &web.InputError{Fields: validationErrors}
		}

		return nil
	})
```

For a [repeater](repeater), use zero-based positions in the submitted list. For example, `members.0.email` targets the first submitted member's email, even after reordering. Use `teams.0.members.1.email` for a nested list or `invitations.0` for the first value of a simple repeater.

Filament maps these positions back to item keys. If a position is out of range or a repeater's `SubmitUsing()` changes the list, the message appears on the form instead of a potentially unrelated item. Field rules already use item keys and need no conversion.

### Changing the submit button's label

You may set the label of the submit button using the `SubmitActionLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("settings").
	SubmitActionLabel("Save settings")
```

<DynamicSetting language="go" methods="SubmitActionLabel()" expressions="server" />

The label reads the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record. Use `SubmitActionLabel("")` to omit the button when a [modal footer](../actions/modals#customizing-the-footer) submits the form instead.

## Setting a field's label

A field's label comes from its name until you set one, so `support_email` is labelled "Support email". You may set another using the `Label()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Label("Full name")
```

<DynamicSetting language="go" methods="Label()" expressions="browser" />

For example, change the label by account type:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("name").
	Label(filament.When(filament.State("type").Is("company"), "Company name", "Full name"))
```

## Adding helper text

You may set the text shown under a field using the `HelperText()` method. An empty text shows none:

<DynamicSetting language="go" methods="HelperText()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("support_email").
	HelperText("Customers reply to this address.")
```

## Setting the default value of a field

[Text inputs](text-input#setting-the-default-value) and [selects](select#setting-the-default-value) have a `Default()` method, which sets the value the field starts with when the form's fill has none. For an existing [file upload](file-upload#showing-existing-files), fill the field with an authorized reference instead.

## Validating fields

You may require a value using the `Required()` method. A blank value fails:

<DynamicSetting language="go" methods="Required()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Required(true)
```

Each field also validates its own value, such as a text input's `MaxLength()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

### Adding validation rules

You may add Laravel Go validation rules, from `go.laravel.com/validation/rule`, to a field using the `Rules()` method. They run on the server when the form submits, after the field's built-in checks pass:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("username").
	Required(true).
	MaxLength(20).
	Rules([]validation.Rule{
		rule.Message(rule.AlphaDash, "Use letters, numbers, dashes or underscores."),
	})
```

Validation stops at a field's first failing check, and each field shows one message. Rules skip a blank value unless they're presence rules such as `rule.Required`. A rule that returns an error other than a `*validation.Failure`, such as a failed query, fails the request. Calling `Rules()` again adds to the earlier rules, and `Rule()` adds one; the built-in checks remain.

Rules check the field's value after its built-in conversion, such as an empty text input's `nil`, and before its `SubmitUsing()` callback. They check it within its container, the repeater item or the component with a [state path](../schemas/overview#nesting-state) around it, or the form, so `field.Other()` reads a sibling by its name, as `ctx.Get()` does:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewTextInput("email"),
		forms.NewTextInput("confirm_email").
			Rules([]validation.Rule{
				rule.Func(func(ctx context.Context, field validation.Field) error {
					if field.Value != field.Other("email").Value {
						return field.Fail("The emails must match.")
					}

					return nil
				}),
			}),
	})
```

The container includes fields that aren't [submitted](#leaving-a-field-out-of-the-submission). A disabled field or one hidden by a fixed value or callback contributes its protected server value. A field hidden by an expression retains the browser's value.

The browser sends an ordered list of repeater keys and separate field values. Rules see each repeater as an object keyed by item key, so `field.Other("members.k1.email")` reads the email in item `k1`. `field.Other()` can't leave the container; read values outside it in a `Rules()` callback instead.

Rules that point at another field of a Go struct, such as `rule.Same(&form.Email)`, can't be used, since the form has no struct; compare with `field.Other()` in a `rule.Func` instead. Rules don't support wildcard paths, Laravel's exclusion rules or translated messages. Use [`Submitted()`](#leaving-a-field-out-of-the-submission) and [`Validated()`](#skipping-validation-of-a-field-that-isnt-submitted) instead of exclusion rules.

<DynamicSetting language="go" methods="Rules()" expressions="none" />

Use a callback for conditional rules, such as Laravel's `required_if`, with `rule.When()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("seats").
	Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
		return []validation.Rule{rule.When(ctx.Get("plan") == "team", rule.Required)}, nil
	})
```

The callback reads the form's state as the browser sent it. Read records and IDs that rules depend on from the request or the [bound record](subjects), never from the form's state, as [authorizing users](../security/authorizing-users#validating-with-the-database) explains.

### Changing how messages name a field

Validation messages name a field by its label, lowercased, such as "The site name field is required.". You may name it otherwise using the `ValidationAttribute()` method, which changes the built-in checks' messages and those of its rules, but not the label shown:

<DynamicSetting language="go" methods="ValidationAttribute()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	Required(true).
	ValidationAttribute("login name")
```

An empty username now shows "The login name field is required."

### Changing built-in validation messages

You may replace the messages of a field's built-in checks using the `ValidationMessages()` method. Each `:attribute` becomes the field's name in messages:

<DynamicSetting language="go" methods="ValidationMessages()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("nickname").
	Required(true).
	ValidationMessages(map[string]string{"required": "We need your :attribute."})
```

The keys are the checks, named after the Laravel rule each mirrors: `required`; a text input's `string`, `max_length`, `email`, `url` and `tel`; a [numeric or integer input](text-input#accepting-numbers)'s `numeric`, `integer`, `between`, `significant_digits`, `min_value`, `max_value` and `step`; a select's `in`, `min_items` and `max_items`; a [file upload](file-upload#file-upload-validation)'s `file`, `dimensions`, `min_files` and `max_files`; and `list` for a repeater whose value isn't a list. `max_length`, `max_items`, `max_files`, `significant_digits` and `max_value` replace `:max` with the limit, `min_items`, `min_files` and `min_value` replace `:min`, `between` replaces both, and `step` replaces `:step` and `:min`, the minimum the steps count from. A [custom field](custom-fields#validating-the-value) names its own. An empty message, or one of only whitespace, keeps the built-in message, so the check still fails. Calling `ValidationMessages()` again replaces the previous messages.

Rules carry their own messages, such as `rule.Message(rule.AlphaDash, "...")` or a rule's `.Message()` method, so `ValidationMessages()` doesn't change them.

### Skipping validation of a field that isn't submitted

A field that isn't [submitted](#leaving-a-field-out-of-the-submission) still validates, such as a password confirmation. You may skip all its validation, built-in checks and rules alike, by passing `false` to the `Validated()` method:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("token").
	Submitted(false).
	Validated(false).
	Rules([]validation.Rule{rule.Min(10)})
```

<DynamicSetting language="go" methods="Validated()" expressions="server" />

`Validated(false)` can't skip validation of a submitted browser value. [Disabled](#disabling-a-field) and [hidden](#hiding-a-field) fields skip validation by default. If you opt into submitting them, Filament validates browser values but normally skips protected server values. [File uploads](file-upload) also validate protected values because access can expire. A [repeater](repeater) that skips validation skips the fields inside its items too.

## Disabling a field

You may stop the user changing a field's value using the `Disabled()` method:

<DynamicSetting language="go" methods="Disabled()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Disabled(true)
```

A disabled field keeps its initial value, or its default when the fill has none. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `SubmittedWhenDisabled()` method. The submit handler then receives the value the server has for it, not the browser's:

<DynamicSetting language="go" methods="SubmittedWhenDisabled()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("slug").
	Disabled(true).
	SubmittedWhenDisabled(true)
```

When a field that isn't disabled shares its [state path](../schemas/overview#nesting-state), such as a variant shown in its place, the path holds the browser's value instead, which is validated.

Do not make a field's protection depend on its own editable value. For example, disabling a status only when it is `approved` can alternate between accepting browser input and restoring the server value. Use an independent controlling field or authorized server state. Browser input that does not settle within 32 passes fails with `422` on `state`; a cycle introduced by a hook or writing method is a server error.

## Hiding a field

You may hide a field using the `Hidden()` method, or show it using its opposite, the `Visible()` method:

<DynamicSetting language="go" methods="Hidden() Visible()" expressions="browser" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("company_name").
	Visible(filament.State("type").Is("company"))
```

A hidden field isn't validated or submitted, its hook doesn't run, and its methods can't be called. It keeps its place, so it shows there again. A field that an expression hides is still sent to the browser, so hide what the user mustn't see with a fixed value or a callback.

You may submit a hidden field anyway using the `SubmittedWhenHidden()` method:

<DynamicSetting language="go" methods="SubmittedWhenHidden()" expressions="server" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("company_name").
	Visible(filament.State("type").Is("company")).
	SubmittedWhenHidden(true)
```

A field hidden by a fixed value or a callback submits its initial value, as a disabled field does. Hooks and submit handlers read the restored values after protection settles. Only a field that an expression hides keeps the browser's value, since the user can show it again, so that value is validated.

> [!WARNING]
> While Filament resolves the schema and which fields are protected, callbacks such as `Schema()`, `Hidden()`, `Disabled()`, defaults and options may temporarily read browser-supplied values for hidden or disabled fields. Filament discards provisional output and restores protected values before running hooks and submit handlers. Keep these callbacks free of side effects, and never make access decisions from state alone. Use authorized subjects and request-based authorization checks instead.

An expression reads a field hidden by a fixed value or a callback as `nil`, in the browser and on the server, since the browser never gets its value; read its value in a callback instead.

A field that is both hidden and disabled needs both methods. A [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

<DynamicSetting language="go" methods="SubmitUsing()" expressions="none" />

You may transform a field's value before the submit handler receives it using the `SubmitUsing()` method, such as to hash a password. It runs after validation and the field's built-in `SubmittedState()` conversion, including when an action validates its parent form without saving. Keep it free of side effects. To store files only when saving, use [the file upload field's storage options](file-upload#preventing-files-from-being-stored-permanently). Calling `SubmitUsing()` again replaces the previous callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/hash"
)

forms.NewTextInput("password").
	Password().
	Submitted(filament.State("password").IsFilled()).
	SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
		return hash.Make(ctx, value.(string))
	})
```

The field validates the value as text before the callback runs. `Submitted()` skips an empty password so it does not overwrite an existing hash.

### Leaving a field out of the submission

You may leave a field out of the values the submit handler receives by passing `false` to the `Submitted()` method. It still validates:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password_confirmation").
	Password().
	Submitted(false)
```

<DynamicSetting language="go" methods="Submitted()" expressions="server" />

For example, keep an empty password from replacing the current one:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("password").
	Password().
	Submitted(filament.State("password").IsFilled())
```

## Adding extra HTML attributes to the input element of a field

You may pass extra HTML attributes to the field's input element using the `ExtraInputAttributes()` method. The input's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("categories").
	ExtraInputAttributes(map[string]string{"width": "200"})
```

Calling `ExtraInputAttributes()` again replaces the previous attributes. Use `MergeExtraInputAttributes()` to add to them instead.

<DynamicSetting language="go" methods="ExtraInputAttributes()" expressions="none" />

## Field callbacks

Every callback, whether it works out a [setting](../schemas/expressions) or is a callback such as `FillUsing()` or a hook, receives one `*filament.Context`, followed only by its own input, such as a search or a method's arguments:

- It is the request's `context.Context`, as a handler's `*web.Request` is, so pass it to the database, the cache and auth.
- `ctx.Request()` exposes the HTTP request, and `ctx.SubjectType()` and `ctx.Subject[Post]()` expose the nearest [subject](subjects) separately from unvalidated state.
- `ctx.Get()`, `ctx.String()` and `ctx.Set()` read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `ctx.State.Get()`, `ctx.State.String()` and `ctx.State.Set()` read and write the whole form's state by absolute state path.
- `ctx.Old`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is the field's value before the change.

Don't keep a `Context` after the callback returns.

Callbacks run each time the form renders, validates or runs a method, so they see the values the user has now. Callbacks may run several times per request, so keep them free of side effects.

Each callback gets its own copy of the form's state, so what one sets doesn't reach another, except in [hooks](live-updates#running-a-hook-when-a-field-changes), whose changes reach the browser.

Read and write state through these methods rather than indexing a map. Reading an object or collection returns an independent value: after changing it, call `Set()` to write it back. Changing the original object or collection after passing it to `Set()` does not change the stored value either.

Use `ctx.State.All()` when you need an independent map of the whole form, such as to iterate over its values. Changes to that map do not update the form. Prefer `Get()` or `String()` when you only need one value, since `All()` copies the complete state. These values still come from the browser without validation; taking a snapshot does not authorize or validate them.

State values must encode to JSON. Ordinary scalars and collections keep their Go types when they can be copied independently. Objects with private reference fields are converted to JSON data instead, including inside collections: for example, `*big.Int` becomes `json.Number` and `time.Time` becomes an RFC 3339 string. Do not rely on preserving such objects' native types in state.
