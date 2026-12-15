---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `forms.NewForm()`, passing its [key](../schemas/overview#setting-component-keys), and add it to a page's schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

type User struct {
	ID    int64
	Name  string
	Email string
}

type Profile struct {
	Name  string `json:"name"`
	Email string `json:"email"`
}

filament.NewPage("settings").
	Content([]filament.Component{
		forms.NewForm("settings").
			FillUsing(func(ctx *filament.Context) (any, error) {
				user := auth.User[User](ctx)

				return Profile{Name: user.Name, Email: user.Email}, nil
			}).
			Schema([]filament.Component{
				forms.NewTextInput("name").
					Required(true),
				forms.NewTextInput("email").
					Email().
					Required(true),
			}).
			SubmitUsing(func(ctx *filament.Context, submitted Profile) error {
				user := auth.User[User](ctx)
				user.Name = submitted.Name
				user.Email = submitted.Email

				return model.Save(ctx, user)
			}),
	})
```

To load and save a Laravel Go model instead, use [persistence](persistence). To give callbacks a record without saving it, bind a [subject](subjects).

## Adding fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [File upload](file-upload)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#nesting-state) relative to the components around it, and its [key](../schemas/overview#setting-component-keys) unless you set another.

## Filling a form

You may load the form's initial values each time the page renders, such as a record's attributes, using the `FillUsing()` method. The callback returns a value that encodes to a JSON object nested by state path, such as a map or a struct, or `nil`:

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

Fields without a value there use their [default](#setting-the-default-value-of-a-field). A `null` in the fill, such as a `nil` pointer, counts as a value and replaces the default. To use the default, leave the key out, such as with the `omitempty` tag option.

<DynamicSetting language="go" methods="FillUsing()" expressions="none" />

Each field converts its filled value to the type its React component sends back, so a text input's integer becomes text. When a dynamic section adds a field, [persistence](persistence#mapping-allowed-attributes) checks the record for a stored value before using the default.

### Changing a field's filled value

You may transform a loaded value or default using the field's `FillUsing()` method. It receives the raw value, before the field normalizes it for the browser:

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

It also runs for defaults filled later, such as the fields of a new repeater item, but not for values from the browser or hooks. Return the transformed value instead of setting it.

<DynamicSetting language="go" methods="FillUsing()" expressions="none" />

Fields fill in schema order, so a callback that reads a sibling sees its transformed value only if the sibling comes first.

## Submitting a form

<DynamicSetting language="go" methods="SubmitUsing()" expressions="none" />

You may handle a valid submission using the `SubmitUsing()` method. The handler receives the values of the form's enabled, visible fields, nested by state path and decoded into the type its second argument declares, such as a map or a struct with a `json` tag for each field:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("settings").
	SubmitUsing(func(ctx *filament.Context, data map[string]any) error {
		// Save `data`...
		return nil
	})
```

> [!WARNING]
> The submitted values come from the browser, so check what the user may change from the request, as [authorizing users](../security/authorizing-users) explains.

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler. The form then shows the values that `FillUsing()` loads.

An empty text input or single select submits `null`, and an empty [multiple select](select#multi-select) submits an empty list. In a struct, use a pointer for an optional field, and for a field that may be left out of the submission, such as a hidden one; a value that doesn't fit the type fails the request with a `500`.

You may read the [submit action's arguments](../actions/modals#customizing-the-footer), which come from the browser, with `ctx.MountArguments()`.

### Returning validation errors from the submit handler

Return a `*web.InputError` to show messages under fields by state path. Other errors, such as `web.Errorf(409, ...)`, fail the request:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

forms.NewForm("settings").
	SubmitUsing(func(ctx *filament.Context, data map[string]any) error {
		if data["site_name"] == "admin" {
			var validationErrors validation.Errors
			validationErrors.Add("site_name", "This name is reserved.")

			return &web.InputError{Fields: validationErrors}
		}

		return nil
	})
```

For a [repeater](repeater), use positions in the list your handler receives, starting at `0`. For example, `teams.0.members.1.email` is the second member of the first team.

### Changing the submit button's label

You may set the label of the submit button using the `SubmitActionLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("settings").
	SubmitActionLabel("Save settings")
```

<DynamicSetting language="go" methods="SubmitActionLabel()" expressions="server" />

The label reads the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record. Pass an empty string to hide the button when a [modal footer](../actions/modals#customizing-the-footer) submits the form instead.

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

### Hiding a field's label

You may hide a field's label using the `HiddenLabel()` method. Screen readers still read it, so keep a meaningful label instead of setting an empty one:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	HiddenLabel(true)
```

<DynamicSetting language="go" methods="HiddenLabel()" expressions="browser" />

### Displaying a field's label inline

You may show a field's label beside its content instead of above it using the `InlineLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	InlineLabel(true)
```

<DynamicSetting language="go" methods="InlineLabel()" expressions="browser" />

To show every label in a schema inline, call `InlineLabel(true)` on the schema. A field can opt out with `InlineLabel(false)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("settings").
	Schema(filament.NewSchema([]filament.Component{
		forms.NewTextInput("site_name"),
		forms.NewTextInput("support_email").
			InlineLabel(false),
	}).InlineLabel(true))
```

## Adding a hint to a field

You may show a hint beside a field's label using the `Hint()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("password").
	Hint("At least 12 characters")
```

<DynamicSetting language="go" methods="Hint() HintIcon() HintIconTooltip() HintColor()" expressions="browser" />

You may add an icon with `HintIcon()`, give it a tooltip with `HintIconTooltip()`, and change the color of the hint and its icon with `HintColor()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("password").
	Hint("At least 12 characters").
	HintIcon(filament.HeroiconInformationCircle).
	HintIconTooltip("Use a passphrase you don't use anywhere else.").
	HintColor(filament.ColorWarning)
```

You may add [actions](../actions/overview) to the hint using the `HintAction()` method. Each call adds another action. `HintActions()` adds a slice of actions, or a callback that returns them:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("slug").
	HintAction(actions.NewAction("generate"))
```

## Adding helper text

You may set the text shown under a field using the `HelperText()` method. Pass an empty string to show none:

<DynamicSetting language="go" methods="HelperText()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("support_email").
	HelperText("Customers reply to this address.")
```

## Setting the default value of a field

You may set the value a field starts with when the form's fill has none using the `Default()` method:

<DynamicSetting language="go" methods="Default()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Default("Acme Inc.")
```

Text inputs and selects take a typed value, such as a `string`. Other fields take any value their state holds. A [repeater](repeater) takes its starting items, or the number of empty items to start with using its `DefaultItems()` method. Custom fields with items don't accept a default yet.

To show an existing [file upload](file-upload), fill the form with an authorized application ID.

## Validating fields

You may require a value using the `Required()` method. A blank value fails:

<DynamicSetting language="go" methods="Required()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Required(true)
```

Each field also validates its own value, such as a text input's `MaxLength()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

The [validation](validation) page lists every validation rule method, such as `In()`, `Unique()` and `RequiredIf()`.

### Marking a field as required

Required fields show an asterisk after their label. You may hide it, or show it on a field that isn't required, using the `MarkAsRequired()` method. It doesn't change validation:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Required(true).
	MarkAsRequired(false)
```

<DynamicSetting language="go" methods="MarkAsRequired()" expressions="browser" />

### Adding validation rules

You may add Laravel Go validation rules, from `go.laravel.com/validation/rule`, to a field using the `Rules()` method. Pass a slice of rules:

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
		rule.AlphaDash,
	})
```

Each field shows its first failure and stops checking further rules. Put inexpensive rules before database rules to avoid unnecessary queries. Calling `Rules()` again adds to the earlier rules, and `Rule()` adds one. Neither takes a condition; use `rule.When()` or a callback instead.

The `Rules()` method also takes a callback, which works out the rules when the form validates. Use one for rules that depend on other fields:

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

<DynamicSetting language="go" methods="Rules()" expressions="none" />

A `rule.Func` that reads another field with `field.Other("email")` reads it relative to the object holding the field, as `ctx.Get()` does. Inside a [repeater](repeater) item, `field.Other("email")` reads the item's `email`, not the form's. Rules can't reach a field outside that object, such as with `../`. Read it with `ctx.Get()` in a `Rules()` callback instead. Rules that point at a struct field, such as `rule.Same(&form.Email)`, can't be used, since the form has no struct.

Rules read values after each field's built-in conversion, such as an empty text input to `null`, and before any `SubmitUsing()` callback. They include fields left out of the submission with `Submitted(false)`. A disabled field or one hidden by a fixed value or callback contributes its protected server value. A field hidden by an expression retains the browser's value. A repeater inside the object holds its items as an object keyed by item key, not as a list.

> [!WARNING]
> Rules see values from the browser. Scope database rules such as `Exists()` and `Unique()` to the records the user may access, as [authorizing users](../security/authorizing-users#validating-with-the-database) explains.

Laravel Go has no exclusion rules, such as Laravel's `exclude_if`. Use [`Submitted()`](#leaving-a-field-out-of-the-submission) and [`Validated()`](#skipping-validation-of-a-field-that-isnt-submitted) instead.

### Changing how messages name a field

You may change how validation messages name the field, without changing its label, using the `ValidationAttribute()` method. It names the field in its built-in messages and its rules' messages:

<DynamicSetting language="go" methods="ValidationAttribute()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	Required(true).
	ValidationAttribute("login name")
```

An empty username now shows "The login name field is required." Pass an empty string to name the field by its label again.

### Changing built-in validation messages

You may replace the messages of a field's validation using the `ValidationMessages()` method. Key each message by the check that fails, named after the Laravel rule it mirrors, such as `required` or `max`. `:attribute` in a message names the field, and `:max` gives the limit:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("nickname").
	Required(true).
	MaxLength(30).
	ValidationMessages(map[string]string{
		"required": "We need your :attribute.",
		"max":      "Keep your :attribute to :max characters.",
	})
```

<DynamicSetting language="go" methods="ValidationMessages()" expressions="server" />

These messages also apply to the rules you add with `Rules()`, by rule name, unless a rule carries its own message, such as `rule.Message(rule.AlphaDash, "...")`. Calling `ValidationMessages()` again replaces the previous messages.

### Skipping validation of a field that isn't submitted

A field with `Submitted(false)` still validates. You may skip all its validation, built-in and `Rules()`, by passing `false` to the `Validated()` method:

<DynamicSetting language="go" methods="Validated()" expressions="server" />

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

`Validated(false)` can't skip validation of a submitted browser value. [Disabled](#disabling-a-field) and [hidden](#hiding-a-field) fields skip validation by default. If you opt into submitting them, Filament validates browser values but normally skips protected server values. [File uploads](file-upload) also validate submitted server values because access can change. A repeater that skips validation skips the fields inside its items too.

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

Don't disable a field based on its own value, since restoring its server value can reverse the decision. Read another field or the request instead.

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

A field hidden by a fixed value or a callback submits the value the server has for it, as a disabled field does. A field that an expression hides submits the browser's value, which is validated. A field that is both hidden and disabled needs both methods, and a [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

<DynamicSetting language="go" methods="SubmitUsing()" expressions="none" />

You may transform a field's value before the submit handler receives it using the `SubmitUsing()` method, such as to hash a password. It runs after validation and the field's built-in submitted-value conversion, including when an action validates the form without saving it, so keep it free of side effects. Calling it again replaces the previous callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/hash"
)

forms.NewTextInput("password").
	Password().
	Required(true).
	SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
		return hash.Make(ctx, value.(string))
	})
```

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

## Autofocusing a field when the page loads

You may focus a field when its page loads using the `Autofocus()` method. Typically, you should autofocus only the first significant field on a page:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Autofocus(true)
```

<DynamicSetting language="go" methods="Autofocus()" expressions="none" />

## Adding extra content to a field

Fields have slots where you may add text, [schema components](../schemas/overview) and [actions](../actions/overview):

- `AboveLabel()`
- `BeforeLabel()`
- `AfterLabel()`
- `BelowLabel()`
- `AboveContent()`
- `BeforeContent()`
- `AfterContent()`
- `BelowContent()`
- `AboveErrorMessage()`
- `BelowErrorMessage()`

Pass a string, a slice of components or a schema:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewTextInput("name").
	BelowContent([]filament.Component{
		schemas.NewText("This is the user's full name."),
		actions.NewAction("generate"),
	})
```

<DynamicSetting language="go" methods="AboveLabel() BelowContent()" expressions="none" />

Each slot has a remover named after it, such as `WithoutAfterLabel()`, which removes it.

The `AboveErrorMessage()` and `BelowErrorMessage()` slots show only while the field has a validation error. With an [inline label](#displaying-a-fields-label-inline), `BelowLabel()` sits under the label, and `AboveContent()` sits above the input.

## Adding extra HTML attributes to a field

You may pass extra HTML attributes to the field's outer element using the `ExtraAttributes()` method, such as a text input's wrapper around its input. A component's own attributes win, except `class`, which joins them, and event handler attributes are ignored. An empty value adds an attribute without a value:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	ExtraAttributes(map[string]string{"title": "Text input"})
```

Calling `ExtraAttributes()` again replaces the previous attributes. Use `MergeExtraAttributes()` to add to them instead.

<DynamicSetting language="go" methods="ExtraAttributes()" expressions="none" />

### Adding extra HTML attributes to the input element of a field

You may pass extra HTML attributes to the field's input element using the `ExtraInputAttributes()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("categories").
	ExtraInputAttributes(map[string]string{"width": "200"})
```

<DynamicSetting language="go" methods="ExtraInputAttributes()" expressions="none" />

### Adding extra HTML attributes to the field wrapper

You may pass extra HTML attributes to the wrapper around the field's label and content using the `ExtraFieldWrapperAttributes()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("categories").
	ExtraFieldWrapperAttributes(map[string]string{"class": "components-locked"})
```

<DynamicSetting language="go" methods="ExtraFieldWrapperAttributes()" expressions="none" />

Use `MergeExtraInputAttributes()` and `MergeExtraFieldWrapperAttributes()` to add to earlier attributes, as with `ExtraAttributes()`.

## Field callbacks

Every callback, whether it works out a [setting](../schemas/expressions) or is a callback such as `FillUsing()` or a hook, receives one `*filament.Context` as `ctx`, followed only by its own input, such as a field's value:

- `ctx` is the request's `context.Context`, so pass it to the database, the cache and `auth`, such as `auth.User[User](ctx)` for the signed-in user. `ctx.Request()` is the current request.
- `ctx.SubjectType()`, `ctx.Subject[Post]()` and `ctx.ParentSubject[Post]()` expose the nearest [subject](subjects) separately from unvalidated state.
- `ctx.Get()`, `ctx.String()` and `ctx.Set()` read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `ctx.State` is the whole form's state, read and written by absolute state path.
- A field's own value is the callback's input where the method takes one, such as `FillUsing()`, and `ctx.Old`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is its value before the change.

Callbacks don't receive the current component. Don't keep `ctx` after the callback returns.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("slug").
	HelperText(func(ctx *filament.Context) (string, error) {
		return "Address: /" + ctx.String("slug"), nil
	})
```

Callbacks may run several times per request, so keep them free of side effects. Only [hooks](live-updates#running-a-hook-when-a-field-changes) and component methods change the form's state; other callbacks get their own copy of it.
