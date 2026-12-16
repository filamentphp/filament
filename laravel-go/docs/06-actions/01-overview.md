---
title: Overview
---

## Adding actions to a schema

You may add an action to a schema to open a URL, run a server method or display a [modal](modals). Give each action a unique name within its container:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("viewProjects").
	Link().
	URL("/admin/projects")
```

Filament uses the name to generate a label, such as “View projects” for `viewProjects`. You may customize it using `Label()`.

## Choosing a trigger style

Actions appear as buttons by default. You may use `Button()`, `Link()`, `IconButton()` or `Badge()` to choose a different style.

Actions in field and entry content slots and hints default to small links. The same applies to section slots before and after the label and above and below the content. Action groups in these slots default to small icon buttons.

Pass a `schemas.Trigger` such as a `Button`, `Link`, `IconButton` or `Badge` to `Trigger()`. To customize the current trigger, pass a callback to `TriggerUsing()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("delete").
	Icon(filament.HeroiconTrash).
	Color(filament.ColorDanger).
	Trigger(schemas.NewIconButton().
		Size(filament.SizeSmall).
		Tooltip("Delete this post"))

actions.NewAction("archive").
	Link().
	TriggerUsing(func(link *schemas.Link) *schemas.Link {
		return link.Tooltip("Archive this post")
	})

actions.NewAction("share").
	TriggerUsing(func(trigger schemas.Trigger) schemas.Trigger {
		return trigger.Shared().Tooltip("Share this post")
	})
```

An explicit trigger or shortcut overrides the default set by `DefaultTrigger()`. Passing a new trigger to `Trigger()` clears earlier callbacks, while returning `nil` from a callback keeps the current trigger.

In a [dropdown](grouping-actions), the callback always receives a `DropdownItem`. Use `schemas.Trigger` and `Shared()` for settings common to all triggers.

### Setting an icon

Use `Icon()` to display an [icon](../../../ui/docs/icons) beside the label, such as `filament.HeroiconTrash`. An icon button requires an icon and uses the label as its accessible name.

### Setting a color

Use `Color()` on the action to set the color of its trigger and the default modal submit button. You may use a semantic color like `filament.ColorDanger`, a palette like `filament.ColorIndigo` or a [custom color](../../../ui/docs/colors#defining-stylesheet-values-and-surfaces).

Use `WithoutColor()` to restore the default.

### Registering keybindings

Use `KeyBindings("alt+h")` on the action to assign a keyboard shortcut. Avoid shortcuts used by browsers and assistive technology.

### Opening a URL

Use `OpenURLInNewTab(true)` with `URL()` to open a new tab. To send a POST request to a URL on the same origin, use `PostToURL(true)`.

Use trusted URLs and authorize the destination route. Include a `csrf-token` meta tag in your root view to send `_token` with the request.

<DynamicSetting language="go" methods="Label() Icon() Color() URL() Hidden() Disabled() Size() Outlined() HiddenLabel() IconSize() IconPosition() LabeledFrom() Tooltip() Badge() BadgeColor() OpenURLInNewTab() PostToURL()" expressions="browser" />

## Running a server action

Use `Action()` with `filament.NewWriteMethod()` to update a draft without submitting the surrounding form. For example, place this action inside a form with a `title` field:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewAction("reset-title").
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		ctx.Set("title", "Untitled")

		return true, nil
	}))
```

Filament runs pending field hooks before a writing action. Use `filament.NewMethod()` for a read-only operation instead.

`Action()`, `URL()`, `Submit()` and `Close()` replace one another. Use `WithoutAction()` to clear the operation.

### Passing arguments

Use `Arguments()` to set default arguments. Read them using `ctx.MountArguments()`.

The browser can change or omit any argument. Validate them separately from form data and check access to each requested record.

### Sending notifications and redirecting

Use `SuccessNotificationTitle()` or `FailureNotificationTitle()` to display a notification after the action runs.

To redirect instead, pass a trusted URL to `SuccessRedirectURL()` or `FailureRedirectURL()`. Validation errors leave the form open for corrections.

<DynamicSetting language="go" methods="SuccessNotificationTitle() FailureNotificationTitle() SuccessRedirectURL() FailureRedirectURL()" expressions="browser" />

### Authorizing and controlling execution

Use `AuthorizeUsing()` to hide an action and prevent unauthorized requests. Return a Laravel `*auth.Denial` to deny access. Hiding a trigger alone doesn't authorize the operation.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/rate"
)

actions.NewAction("validateDraft").
	AuthorizeUsing(func(ctx *filament.Context) error {
		return auth.Allow(auth.ID(ctx.Request()) != "")
	}).
	RateLimit(rate.PerMinute(10)).
	ValidateParentForm(true).
	Action(filament.NewWriteMethod(func(_ *filament.Context, _ struct{}) (bool, error) {
		return true, nil
	})).
	SuccessNotificationTitle("Draft is valid")
```

### Rate limiting actions

Pass Laravel rate limits to `RateLimit()`. Each action has a separate limit per user or guest IP address, shared by all its repeater items.

### Running code before or after an action

`Before()` runs after validation and rate limiting. `After()` runs when the handler succeeds. Both hooks require a server handler set with `Action()`.

Return `filament.ErrHalt` to stop the action and keep the modal open, or `filament.ErrCancel` to dismiss it. Neither applies changes to the draft.

### Using a database transaction

Use `DatabaseTransaction(true)` to wrap the handler and both hooks in a transaction. Pass `ctx` to queries so they participate. Errors, halting and cancelling roll back the transaction.

The transaction doesn't cover parent field hooks, a modal form's own persistence or external effects like sending email.

### Validating the parent form

Use `ValidateParentForm(true)` on a writing action to validate the surrounding form without saving it. Filament validates before opening a modal and again when the action runs.

Read the validated, transformed values using `ctx.ParentData()`. For nested actions, `ctx.AncestorDrafts()` returns **unvalidated drafts** of earlier owners, outermost first.

## Asking for confirmation

Use `RequiresConfirmation(true)` to ask for confirmation before running an action:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("leaveEditor").
	URL("/admin/projects").
	RequiresConfirmation(true)
```

You may pass a condition to skip a simple confirmation. A modal with content or a form still opens. See [customizing a modal](modals#customizing-a-modal) to change the heading or buttons.

## Collecting input before running an action

Use `Schema()` on a writing action to collect input in a modal. Filament creates the form and passes the validated data to the handler.

For example, use `FillForm()` to copy the current title from the surrounding form when the modal opens:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

actions.NewAction("editTitle").
	FillForm(map[string]any{"title": filament.State("title")}).
	Schema([]filament.Component{
		forms.NewTextInput("title").
			Required(true),
	}).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
		Title string `json:"title"`
	}) (bool, error) {
		ctx.Set("title", data.Title)

		return true, nil
	}))
```

<DynamicSetting language="go" methods="Schema()" expressions="none" />

A `Schema()` callback reads the surrounding draft when the modal opens and again when it submits. `ctx.Get()` and `ctx.Set()` in the handler read and write that draft. To [preview fields](../infolists/overview#showing-entries-alongside-fields) in the editor, pass a schema with `FromState(true)` to `Schema()`.

### Filling the form on the server

Pass a callback to `FillForm()` to apply the form's normal fill transformations instead of [copying browser values](modals#initializing-from-the-current-owner-draft):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

actions.NewAction("copyTitle").
	FillForm(func(ctx *filament.Context) (any, error) {
		return map[string]any{"title": "Copy of " + ctx.String("title")}, nil
	}).
	Schema([]filament.Component{
		forms.NewTextInput("title").
			Required(true),
	}).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (bool, error) {
		ctx.Set("title", data["title"])

		return true, nil
	}))
```

Keep the callback read-only since it may run again on later requests. Authorize access before loading records.

If the handler adds repeater items, check the parent's item limit **before writing to the database**. Filament checks the limit after the transaction ends, so retrying a rejected edit could repeat the write.

Without an operation, `Schema()` displays [read-only content](modals#showing-read-only-content). For multiple forms or persistence, [define the forms on the modal](modals#editing-an-isolated-draft-in-a-modal) instead of combining the two schemas.

## Reusing action input defaults

Use `InputDefaults()` to read the constraints of a fixed action schema without rendering a page or running the action. For example, an import may collect the project's `name` in a `display_name` column with a shorter limit:

```go
import (
	"errors"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

var rename = actions.NewAction("rename").
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true).
			MaxLength(80),
	})

func importInputs() (map[string]filament.ActionInput, error) {
	inputs, err := rename.InputDefaults()
	if err != nil {
		return nil, err
	}

	name, ok := inputs["name"]
	if !ok {
		return nil, errors.New("rename action is missing the name input")
	}
	name.MaxLength = 60

	return map[string]filament.ActionInput{"display_name": name}, nil
}
```

Changing the copy leaves the action's 80-character limit intact. Validate the import, map `display_name` to `name` and check permissions and business rules in the shared operation. Reading defaults neither validates input nor authorizes a write.

Filament infers `Type` (`"string"`), `Required`, `MinLength` and `MaxLength` from editable plain `TextInput` fields. `Length(6)` sets both bounds to 6. A zero length means no limit.

Use a flat schema containing only fields and `Text`. Filament skips `Text` and fields that never submit. Even skipped fields need unique names matching `^[a-zA-Z_][a-zA-Z0-9_-]*$` and cannot have content slots, prefix or suffix actions, or dynamic hint actions.

If a submitted field has dynamic constraints, extra validation rules, a relationship or a submission transformation, define the input directly. `InputDefaults()` returns an error for unsupported schemas.

## Opening another action after success

Use `ctx.ReplaceAction()` with a sibling action's key and opening arguments to open its modal without running its handler:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewActionGroup("tools").
	Actions([]filament.Component{
		actions.NewAction("invite").
			Schema([]filament.Component{
				forms.NewTextInput("email").
					Email().
					Required(true),
			}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
				ctx.ReplaceAction("review", map[string]any{"email": data["email"]})

				return nil, nil
			})),
		actions.NewAction("review").
			HiddenTrigger(true).
			Modal(schemas.NewModal().
				Heading("Invitation preview").
				Icon(filament.HeroiconEnvelope)).
			Schema([]filament.Component{
				schemas.NewText(func(ctx *filament.Context) (string, error) {
						email, _ := ctx.MountArguments()["email"].(string)

						return "Prepared for " + email, nil
					}),
			}),
	})
```

Unlike `Hidden(true)`, `HiddenTrigger(true)` hides only the trigger. Keep the preview lazy so it can read the opening arguments. These pass through the browser, so authorize the next action independently.

You may request a replacement in the handler or either hook. Failure, halting or cancelling prevents replacement. `ResetFormAfterSubmit()` takes precedence over a replacement.

## Customizing repeater buttons

The [repeater's action callbacks](../forms/repeater#customizing-the-repeater-item-actions) receive an action with its operation already configured:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewRepeater("members").
	AddAction(func(action *actions.Action) *actions.Action {
		return action.
			Label("Invite member").
			Icon(filament.HeroiconPlus)
	}).
	DeleteAction(func(ctx *filament.Context, action *actions.Action) (filament.Component, error) {
		return action.
			Label("Remove").
			Modal(schemas.NewModal().
				Heading("Remove " + ctx.String("name") + "?")), nil
	}).
	Schema([]filament.Component{forms.NewTextInput("name")})
```

Replacing the action or its handler also replaces the default operation. Pass `true` to restore the default.

Item callbacks run in the item's scope. The add action runs in the repeater's scope. Validate the final collection when submitting the form, since users can also change it without running the action.
