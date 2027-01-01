---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `forms.NewForm()`, passing its [key](../schemas/overview#setting-component-keys), and add it to a page's schema.

This example uses the `models.User` registered with Laravel Go's authentication guard. [Require authentication](../panels/overview#protecting-a-panel) before reading the signed-in user.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Profile struct {
	Name  string `json:"name"`
	Email string `json:"email"`
}

filament.NewPage("settings").
	Content([]filament.Component{
		forms.NewForm("settings").
			FillUsing(func(ctx *filament.Context) (Profile, error) {
				user := auth.User[models.User](ctx)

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
				user := auth.User[models.User](ctx)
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
- [Textarea](textarea)
- [Rich editor](rich-editor)
- [Checkbox](checkbox)
- [Checkbox list](checkbox-list)
- [Toggle](toggle)
- [Select](select)
- [Radio](radio)
- [Toggle buttons](toggle-buttons)
- [Date-time picker](date-time-picker)
- [Date range picker](date-range-picker)
- [Color picker](color-picker)
- [File upload](file-upload)
- [Repeater](repeater)
- [Builder](builder)
- [Key-value](key-value)
- [Tags input](tags-input)
- [Hidden](hidden)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#nesting-state) relative to the components around it, and its [key](../schemas/overview#setting-component-keys) unless you set another.

## Validating fields

You may require a value using the `Required()` method. A blank value fails:

<DynamicSetting language="go" methods="Required()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Required(true)
```

Each field also validates its own settings, such as a text input's `MaxLength()` or a select's options.

The [validation](validation) page lists every validation rule method, such as `In()`, `Unique()` and `RequiredIf()`.

## Disabling or hiding a form

You may disable every field inside a form using the `Disabled()` method, and hide the form using `Hidden()` or `Visible()`. A disabled form can't be submitted, and a hidden form's methods return `404`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("settings").
	Disabled(true)
```

<DynamicSetting language="go" methods="Disabled() Hidden() Visible()" expressions="server" />

### Adding extra HTML attributes to a form

You may pass extra HTML attributes to the form element using the `ExtraAttributes()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("settings").
	ExtraAttributes(map[string]string{"class": "max-w-xl"})
```

Calling `ExtraAttributes()` again replaces the previous attributes. Use `MergeExtraAttributes()` to add to them instead.

<DynamicSetting language="go" methods="ExtraAttributes()" expressions="none" />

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
	Schema(filament.NewSchema(
		forms.NewTextInput("site_name"),
		forms.NewTextInput("support_email").
			InlineLabel(false),
	).InlineLabel(true))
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

The tooltip appears when you hover over the icon or focus it with the keyboard. You may also add [actions](../actions/overview) or action groups to the hint using `HintAction()`. Each call adds another action, and `HintActions()` adds several:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("slug").
	HintAction(actions.NewAction("generate"))
```

<DynamicSetting language="go" methods="HintActions()" expressions="none" />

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

Text inputs and textareas take a `string`, [rich editors](rich-editor) take HTML or a TipTap document, [checkboxes](checkbox) and [toggles](toggle) take a `bool`, [radio groups](radio) take a `string` or `bool`, and selects take a `string` or `[]string`. A [repeater](repeater#setting-default-items) takes its starting items and a [key-value field](key-value#setting-default-values) its starting rows. Custom fields with items don't accept a default yet. To show an existing [file upload](file-upload), fill the form with an authorized application ID.

## Disabling a field

You may stop the user changing a field's value using the `Disabled()` method:

<DynamicSetting language="go" methods="Disabled()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("site_name").
	Disabled(true)
```

A disabled field keeps its initial value. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `SubmittedWhenDisabled()` method. The submit handler then receives the value the server has for it, not the browser's:

<DynamicSetting language="go" methods="SubmittedWhenDisabled()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("slug").
	Disabled(true).
	SubmittedWhenDisabled(true)
```

Don't disable a field based on its own value. Read another field or the request instead.

### Deriving a disabled field's value

Use `DeriveUsing()` with `Disabled(true)` and `SubmittedWhenDisabled(true)` to calculate a value on the server when the form opens and before validation. Make the source field `Live(true)` to update the preview as the user edits it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/str"
)

filament.NewSchema(
	forms.NewTextInput("title").
		Live(true),
	forms.NewTextInput("slug").
		Disabled(true).
		SubmittedWhenDisabled(true).
		DeriveUsing(func(ctx *filament.Context) (string, error) {
			return str.Slug(ctx.String("title")), nil
		}).
		Required(true),
)
```

Filament ignores changes to the disabled value from the browser or hooks. The calculation can run more than once, so keep it free of side effects. Use a separate state path for each derived field and derive individual fields inside a repeater, not the list itself. Use `WithoutDeriveUsing()` to remove the calculation.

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

A hidden field isn't validated or submitted, its hook doesn't run, and its methods can't be called. A field that an expression hides is still sent to the browser, so hide what the user mustn't see with a fixed value or a callback.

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

A field hidden by a fixed value or a callback submits the value the server has for it, and one that an expression hides submits the browser's value. A field that is both hidden and disabled needs both methods.

[Direct submission](../panels/pages#submitting-a-form-directly) omits controls that an expression hides. Use an ordinary form to keep the user's edits to those fields.

To vary a reusable schema between creating, editing and viewing, return its fields from a function that takes the operation, as [a resource does](../resources/overview#reusing-fields-when-creating-editing-and-viewing).

## Autofocusing a field when the page loads

You may focus a field when its page loads using the `Autofocus()` method. Typically, you should autofocus only the first significant field on a page:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Autofocus(true)
```

<DynamicSetting language="go" methods="Autofocus()" expressions="none" />

## Adding extra content to a field

To add a short explanation below a label, pass the text to `BelowLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("company").
	BelowLabel("Use the name on your tax records.")
```

You may use these slots alongside hints and helper text. Each accepts plain text, a [`filament.HTMLString`](../schemas/primes#rendering-html), a [list of text or components](../schemas/overview#adding-text-to-a-schema), a `*filament.Schema` or a callback returning any of these. Components may include [actions](../actions/overview) and action groups:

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

To empty a slot, use its remover, such as `WithoutAfterLabel()`.

The `AboveErrorMessage()` and `BelowErrorMessage()` slots show only while the field has a validation error. Avoid required inputs there, since validation runs even when the slot isn't shown.

The slot callback can read the field's state using `ctx.Get()` with the field's name. Give each field in the slot a distinct name. Its value lives alongside the owner's, but the owner still controls visibility and submission and receives bubbled updates.

Fields in a repeater's own slots store their values alongside the repeater. Place them in the item schema to store a value for each row instead.

### Aligning extra content

Use `filament.Start()`, `filament.Center()`, `filament.End()` or `filament.Between()` to align content. By default, `AfterLabel()` aligns to the end and other slots align to the start:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewTextInput("email").
	BelowContent(filament.Between([]filament.Component{
		schemas.NewText("Use your work address."),
		actions.NewAction("help").
			Modal(schemas.NewModal().Lazy(false)).
			Schema([]filament.Component{schemas.NewText("Your team uses this address for invoices.")}),
	}))
```

This help dialog opens without a request. To choose the content dynamically, return the aligned schema from the slot callback.

## Setting a component's HTML ID

Use `ID()` to name a field's control or the outer element of a layout or text component. Use `WithoutID()` to undo it. An ID does not change the component's key or the field's name.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewTextInput("email").
	ID("billing-email").
	BelowContent([]filament.Component{
		schemas.NewText("Use your work address.").
			ID("email-note"),
	}).
	ExtraInputAttributes(map[string]string{"aria-describedby": "email-note"})
```

<DynamicSetting language="go" methods="ID()" expressions="none" />

Choose unique IDs. `ID()` takes precedence over an ID in the same element's extra attributes. Within each repeater item, Filament scopes IDs and local references in `for`, `aria-describedby`, `aria-labelledby` and `aria-controls`.

Filament adds `aria-describedby` references to the helper text and validation errors. Hints and other slot content do not describe the field unless you reference them explicitly. For conditional instructions, include the reference only while the instructions are present.

## Adding extra HTML attributes to a field

Use `ExtraAttributes()` for the field's outer element. The component's own attributes take precedence and event handlers are ignored. Use the field's settings for its value, disabled state and required state. An empty value adds an attribute without a value:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	ExtraAttributes(map[string]string{"title": "Text input"})
```

Calling `ExtraAttributes()` again replaces the previous attributes. Use `MergeExtraAttributes()` to combine classes and keep the latest value for each other attribute.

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

For a repeater, the outer element and wrapper share a fieldset. Input attributes apply to the Add button, or to the fieldset when there is no Add button.

To change the markup, [register a custom field renderer or replace the wrapper](../../../ui/docs/04-custom-fields.md#replacing-the-field-wrapper).

## Field callbacks

Every callback, whether it works out a [setting](../schemas/expressions) or is a callback such as `FillUsing()` or a hook, receives one `*filament.Context` as `ctx`, followed only by its own input, such as a field's value:

- `ctx` is the request's `context.Context`, so pass it to the database, the cache and `auth`, such as `auth.User[models.User](ctx)` for the signed-in user. `ctx.Request()` is the current request.
- `ctx.SubjectType()`, `ctx.Subject[Post]()` and `ctx.ParentSubject[Post]()` are the nearest [subject](subjects).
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

Callbacks may run several times per request, so keep them free of side effects. Only [hooks](live-updates#running-a-hook-when-a-field-changes) and component methods change the form's state.
## Filling a form

You may load the form's initial values, such as a record's attributes, using the `FillUsing()` method. It runs each time the page renders and returns a value that encodes to a JSON object nested by state path, such as a map or a struct, or `nil`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("settings").
	FillUsing(func(ctx *filament.Context) (map[string]any, error) {
		return map[string]any{"site_name": "Acme Inc."}, nil
	})
```

Fields missing from the object use their [default](#setting-the-default-value-of-a-field). A `null` value, such as a `nil` pointer, replaces the default, so leave the key out with the `omitempty` tag option.

To clear a form or field's fill callback, use `FillUsing[any](nil)`. Go can't infer the return type from `nil` alone.

<DynamicSetting language="go" methods="FillUsing()" expressions="none" />

### Changing a field's filled value

You may transform a field's loaded value or default using its `FillUsing()` method, which receives the value:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("slug").
	FillUsing(func(ctx *filament.Context, value any) (string, error) {
		text, _ := value.(string)

		return strings.ToLower(strings.TrimSpace(text)), nil
	})
```

It doesn't run for values from the browser or hooks.

<DynamicSetting language="go" methods="FillUsing()" expressions="none" />

Fields fill in schema order, so a callback sees a sibling's transformed value only if the sibling comes first.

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

After the handler runs, the form shows the values that `FillUsing()` loads.

An empty text input, textarea, rich editor or single select submits `null`, and an empty [multiple select](select#multi-select) submits an empty list. In a struct, use a pointer for an optional field, and for a field that may be left out of the submission, such as a hidden one; a value that doesn't fit the type fails the request with a `500`.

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

### Saving a part of the form independently

Use `SaveFormComponentOnly()` on an [action](../actions/overview) to save a section, field or custom component. Pass its [key](../schemas/overview#setting-component-keys) relative to the form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Delivery").
	Key("delivery").
	Schema([]filament.Component{
		forms.NewTextInput("city").
			Required(true),
		forms.NewTextInput("postcode").
			Required(true),
	}).
	Footer([]filament.Component{
		actions.NewAction("save").
			Label("Save delivery").
			SaveFormComponentOnly("delivery").
			SuccessNotificationTitle("Delivery saved"),
	})
```

With [persistence](persistence), show the action only when editing an existing record by checking that `ctx.Subject[models.Order]()` returns a non-nil record in `Visible()`. With `SubmitUsing()`, you don't need a record, but you must use `FillUsing()` to reload any new uploads you store.

Filament submits only the selected fields and their owned relationships. To save items in a [repeater](repeater) or [builder](builder), target the whole field.

In `SubmitUsing()`, `SaveUsing()` and edit action callbacks, update only the keys present. Use a `map[string]any` to distinguish an omitted field from a field cleared to `null`.

Only the selected fields' rules run, but rules like `Same()` can compare them with unsaved values elsewhere in the form. Enforce rules that must hold after every save in the save handler, using stored values for fields outside the section.

### Adding a header and footer

Use `Header()` and `Footer()` to add text, fields, [actions](../actions/overview) or other schema components above and below the form's fields. The submit button follows the footer content unless you [align](#aligning-extra-content) a row of actions. In an action row, Save comes first at the start and last at the end:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("profile").
	Header("We send invoices to this address.").
	Schema([]filament.Component{forms.NewTextInput("email").Email()}).
	Footer(filament.End([]filament.Component{
		actions.NewAction("cancel").URL("/account"),
	}))
```

Each position accepts the same content as a [section footer](../schemas/sections#inserting-actions-and-other-components-in-the-footer-of-a-section), including a callback. Use `WithoutHeader()` or `WithoutFooter()` to remove it. A field named `note` in the header has the state path `header.note`.

### Changing the submit button's label

You may set the label of the submit button using the `SubmitActionLabel()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("settings").
	SubmitActionLabel("Save settings")
```

<DynamicSetting language="go" methods="SubmitActionLabel()" expressions="server" />

By default, a callback reads the form's initial state, such as to show "Create" or "Save" for a new or an existing record. Pass an empty string to remove the button when a [modal footer](../actions/modals#customizing-the-footer) submits the form instead.

To send field values only on submission, [submit the form directly](../panels/pages#submitting-a-form-directly).

### Customizing the submit action

Use `SubmitAction()` to customize the default [action](../actions/overview) without replacing the form's submission handler:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("project").
	SubmitActionLabel("Publish").
	SubmitAction(func(action *actions.Action) *actions.Action {
		return action.
			Icon(filament.HeroiconArrowRight).
			Color(filament.ColorSuccess).
			RequiresConfirmation(true)
	})
```

The action inherits `SubmitActionLabel()` unless you set its own `Label()`. On a customized action, label callbacks run on live updates and label expressions follow changes in the browser.

Each call replaces the previous customization. Pass `false` to remove the action or `true` to restore the default.

Filament reserves the `submitAction` key in the form's schema when you customize the action.

### Replacing the submit button

Remove the default button and add an [action](../actions/overview) with `Submit()` to the form's schema. Pressing Enter then uses the first action in schema order that submits this form. Hiding or disabling the default action prevents Enter from triggering another action.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("project").
	Schema(filament.NewSchema(
		forms.NewTextInput("name"),
		actions.NewAction("publish").
			Submit(),
	)).
	SubmitAction(false)
```

To move Publish to the header, use `Header([]filament.Component{actions.NewAction("publish").SubmitForm("project")})` instead of putting the action in `Schema()`. The form key keeps it targeting `project` even if you move the action outside the form.

### Customizing submission notifications

A form shows a "Saved" [notification](../notifications/overview) after a successful submission. Use `SuccessNotificationTitle()` to change its title and `FailureNotificationTitle()` to add a notification when validation fails or a failure has no reason. Field errors stay beside their fields:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewForm("profile").
	SuccessNotificationTitle("Profile saved").
	FailureNotificationTitle("Could not save your profile")
```

<DynamicSetting language="go" methods="SuccessNotificationTitle() FailureNotificationTitle()" expressions="server" />

To add a body or change its appearance, pass a notification to `SuccessNotification()` or `FailureNotification()` without calling `Send()`. The form supplies the success or danger status unless you set one. The last notification or title setting for each outcome wins:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewForm("profile").
	SuccessNotification(filament.NewNotification().
		Title("Profile saved").
		Body("Your changes are live."))
```

<DynamicSetting language="go" methods="SuccessNotification() FailureNotification()" expressions="none" />

Use `WithoutSuccessNotification()` to show no notification. A blank title from `SuccessNotificationTitle()` shows none either. Forms that submit directly have no success notification by default.

Callbacks and expressions read the initial form state. To describe the submitted data, [send a notification](../notifications/overview#sending-a-notification) from the submit handler and call `WithoutSuccessNotification()`.

A reason passed to [`ctx.Failure()`](../actions/overview#reporting-the-outcome-of-an-action) replaces `FailureNotification()`. In an [action's modal](../actions/modals), the action's [notifications](../actions/overview#sending-notifications-and-redirecting) report the outcome of a submission instead.

## Changing a field's submitted value

<DynamicSetting language="go" methods="SubmitUsing()" expressions="none" />

You may transform a field's value before the submit handler receives it using the `SubmitUsing()` method, such as to hash a password. It runs after validation, including when an action validates the form without saving it, so keep it free of side effects:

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

For fields that [strip characters or trim whitespace](text-input#stripping-characters), `value` holds the cleaned and converted value. Use `ctx.Get("password")` in the field's callback to read its value after request middleware and hooks, before Filament cleans it. The form's submit handler receives the result of the field's callback.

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
