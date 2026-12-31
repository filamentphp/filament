---
title: Modals
---

## Introduction

An action can open a modal to ask for confirmation, display content or edit a draft. Pass a `Modal` to `Modal()` to customize it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("leaveEditor").
	Color(filament.ColorDanger).
	URL("/admin/projects").
	Modal(schemas.NewModal().
		Heading("Leave the editor?").
		Description("Your unsaved changes will be lost.").
		SubmitActionLabel("Leave").
		CancelActionLabel("Keep editing"))
```

To edit data in a modal, give a [writing action](overview#collecting-input-before-running-an-action) a `Schema()`. For multiple forms or persistence, [define the forms on the modal](#editing-an-isolated-draft-in-a-modal) instead.

## Rendering a wizard in a modal

Use `Steps()` instead of `Schema()` to [split an action form into steps](../schemas/wizards#rendering-a-wizard-in-a-modal). The modal shows its submit action on the last step.

## Customizing a modal

Pass a callback to `Modal()` to change the current modal without replacing its other settings. The callback runs when you configure the action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("leaveEditor").
	URL("/admin/projects").
	RequiresConfirmation(filament.State("status").Is("draft")).
	Modal(func(modal *schemas.Modal) *schemas.Modal {
		return modal.Heading("Leave this draft?")
	})
```

Passing a new modal replaces the previous one. Use `WithoutModal()` to clear the customization without removing the action's confirmation condition or form.

The browser receives the heading, description and labels even when the modal is closed. Don't include sensitive information in them.

<DynamicSetting language="go" methods="RequiresConfirmation() Heading() Description() SubmitActionLabel() CancelActionLabel()" expressions="browser" />

### Changing the modal layout

Confirmations default to `md` and other modals to `4xl`. Confirmations and `xs` or `sm` modals center the heading and footer actions by default.

Use `Width()` and `Alignment()` to change the width and alignment. You may add an icon or text above the heading using `Icon()` or `Eyebrow()`.

For long content, use `StickyHeader(true)` and `StickyFooter(true)` to keep the header and footer visible while scrolling.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewModal().
	Width(filament.WidthFiveExtraLarge).
	Alignment(filament.AlignmentStart).
	StickyHeader(true).
	StickyFooter(true)
```

<DynamicSetting language="go" methods="Width() Alignment() Icon() Eyebrow() StickyHeader() StickyFooter()" expressions="browser" />

### Closing the modal

Use `CloseButton(false)`, `CloseByClickingAway(false)` or `CloseByEscaping(false)` to disable a dismissal method. Always provide a keyboard-accessible way to close the modal.

By default, the modal focuses the first input or the cancel action in a confirmation. Use `Autofocus(false)` to focus the dialog instead.

<DynamicSetting language="go" methods="CloseButton() CloseByClickingAway() CloseByEscaping() Autofocus()" expressions="browser" />

### Opening an action from a URL

Use `OpenFromURL(true)` on the action to open its modal by its name or full key, such as `?action=invite` or `?action=tools.invite`. To open a table row's action, pass its name and the record's key, such as `?tableAction=edit&tableActionRecord=42`. The link only opens the modal, and Filament checks access to the record and action first. Never put sensitive values in the URL.

The built-in create, edit and view actions open from a URL by default. Use `OpenFromURL(false)` to turn this off.

<DynamicSetting language="go" methods="OpenFromURL()" expressions="browser" />

## Adding content to a confirmation

Use `Schema()` on the modal to display read-only content before running the action. Filament loads the content when the modal opens unless you [preload it](#preloading-modal-content):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("reset-title").
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		ctx.Set("title", "Untitled")

		return true, nil
	})).
	Modal(schemas.NewModal().
		Heading("Reset the title?").
		Alignment(filament.AlignmentCenter).
		Lazy(false).
		Schema([]filament.Component{
			schemas.NewText("Your other unsaved fields will remain unchanged."),
		}).
		FooterActions([]filament.Component{
			actions.NewAction("reset-title").
				Submit(),
			actions.NewAction("keep-title").
				Close(),
		}))
```

In a confirmation footer, `Submit()` runs the original action. In an editor, it submits the primary form.

## Editing an isolated draft in a modal

Use `Schema()` on the modal to add one or more independent forms. Give each form a unique key and place its fields inside it.

To copy a form's validated data back to the surrounding draft, use `ApplyUsing()` with the form's key instead of setting an operation on the opening action:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("edit-title").
	Modal(schemas.NewModal().
		Heading("Edit title").
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			title := ctx.String("title")

			return []filament.Component{
				forms.NewForm("editor").
					FillUsing(func(*filament.Context) (any, error) {
						return map[string]any{"title": title}, nil
					}).
					Schema([]filament.Component{
						forms.NewTextInput("title").
							Required(true),
					}).
					SubmitAction(false),
			}, nil
		}).
		ApplyUsing("editor", func(ctx *filament.Context, data map[string]string, result any) (any, error) {
			ctx.Set("title", data["title"])

			return result, nil
		}))
```

Place this action inside a form with a `title` field. The `editor` form has its own state and subject. Its callbacks can't read the surrounding form's fields directly.

Keep schema and fill callbacks read-only, since they may run again on later requests. Authorize access before loading records and validate opening arguments from the browser.

### Applying a form's data

Filament validates the selected form and runs its `SubmitUsing()` callback or [model persistence](../forms/persistence) before calling `ApplyUsing()`. The callback updates only the immediate parent draft, without submitting it.

Use `SubmitResultUsing()` to pass a result to `ApplyUsing()` alongside the validated data. Return only results that are safe to send to the browser.

To reject a draft with [field errors](../forms/overview#returning-validation-errors-from-the-submit-handler), return a validation error before saving it.

**Saving the form and applying its data are separate operations.** If applying the data fails after a successful save, reload the page instead of repeating the write.

### Keeping the modal open

Use `CloseAfterSubmit(false)` to keep the modal open after submission. If you select a primary form using `ApplyUsing()`, submitting another form always leaves the modal open.

With model persistence, Filament reloads the saved record and its relationships. Otherwise, it keeps the submitted draft without running `FillUsing()` again.

Closing the modal discards its draft, and changing the modal's `Key()` replaces open instances.

### Asking before discarding edits

Use `UnsavedChangesAlert(true)` to ask before closing the modal or leaving the page discards its edits:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("edit-title").
	Modal(schemas.NewModal().
		UnsavedChangesAlert(true))
```

Without it, an open modal asks only before the user leaves the page, and only when [the panel enables unsaved changes alerts](../panels/overview#warning-about-unsaved-changes). Use `UnsavedChangesAlert(false)` to never ask for this modal.

### Initializing from the current owner draft

Use `Fill()` on the modal to copy values from the surrounding draft when the modal opens. Specify the form's full local key and map its field paths to expressions or literal values:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("edit-title").
	Modal(schemas.NewModal().
		Heading("Edit title").
		Lazy(false).
		Fill("editor", map[string]any{"title": filament.State("title")}).
		Schema([]filament.Component{
			forms.NewForm("editor").
				SubmitAction(false).
				Schema([]filament.Component{
					forms.NewTextInput("title").
						Required(true),
				}),
		}).
		ApplyUsing("editor", func(ctx *filament.Context, data map[string]string, result any) (any, error) {
			ctx.Set("title", data["title"])

			return result, nil
		}))
```

Expressions read the surrounding draft once, relative to the action's container. Pass values in the format the fields use in the browser. Filament doesn't rerun server-side fill transformations.

Target existing, editable fields only. Bindings can't create repeater items, replace collections or change item keys. A binding that hides or disables a target prevents the modal from opening.

## Customizing the footer

The default footer shows Confirm and Cancel for a confirmation, Submit and Cancel for a primary form, or Close for read-only content. Use `SubmitActionLabel()` and `CancelActionLabel()` to change the labels.

Define the primary action first. Filament reverses the row when you align it to the end, so the primary action stays at the outer edge.

Use `CancelAction()` and `SubmitAction()` to customize the buttons, or pass `false` to remove one. `ExtraFooterActions()` inserts actions between them:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewModal().
	CancelAction(func(action *actions.Action) *actions.Action {
		return action.Link()
	}).
	ExtraFooterActions(actions.NewAction("preview").
		URL("/admin/preview")).
	SubmitAction(func(action *actions.Action) *actions.Action {
		return action.Label("Save changes")
	})
```

Each callback receives a fresh action. Setting `Label()` on the action overrides the modal's label. The default footer reserves the `submit` key, even if you remove the submit button.

### Resetting the form after submission

Use `ResetFormAfterSubmit()` on a submit action to restore the form's initial values after a successful submission. You may specify fields to retain, such as the selected role:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("another").
	Label("Invite and add another").
	Submit().
	Arguments(map[string]any{"another": true}).
	ResetFormAfterSubmit("role")
```

When the form opens for creation, resetting it lets you create another record. When it opens to edit an existing record with [conflict protection](../forms/persistence#resolving-concurrent-edits), Filament keeps the saved values instead of restoring the opening values.

The submit action's `Arguments()` override matching opening arguments for that submission. Treat them as untrusted input, separate from validated form data.

### Replacing the footer

Use `FooterActions()` to replace the entire footer, including any extra actions. The default action callbacks no longer run:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewModal().
	FooterActions([]filament.Component{
		actions.NewAction("submit").
			Label("Use title").
			RequiresConfirmation(true).
			SubmitForm("editor"),
		actions.NewAction("discard-changes").
			Close(),
	})
```

`SubmitForm("editor")` targets the form named `editor` in this modal. Cancelling the confirmation leaves the draft open. `Close()` dismisses only the current modal.

If you remove the form's Save button with `SubmitAction(false)`, give the replacement submit action the key `submit` so pressing Enter submits that form.

### Working with the parent draft

Actions and groups in the footer can edit the primary form's draft without submitting it. Use `ValidateParentForm(true)` if the action requires valid input:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewAction("capitalize").
	ValidateParentForm(true).
	RequiresConfirmation(true).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		title, _ := ctx.ParentData()["title"].(string)
		ctx.Set("title", strings.ToUpper(title))

		return true, nil
	}))
```

Use `ParentForm("details.editor")` to select another form by its full local key, including any layout prefix. Use `ParentForm(false)` to run independently or `ParentForm(true)` to restore the default.

For a group, select the form on the group itself. Without a primary form, footer actions are independent unless you select one. Reserve the `modalFooter` key in forms with footer actions.

### Cancelling parent actions

Use `CancelParentActions(true)` on a nested action to close all parent modals after it succeeds. **This discards their drafts without asking for confirmation**, even when unsaved changes alerts are enabled.

To stop at a particular parent, pass its local action key instead. Filament closes parents up to and including the nearest match. If the key doesn't match, all parents stay open.

Use `CancelParentActionsOnClose(true)` to cancel parents only when the user dismisses the nested modal. Set these options on the action that performs the work, rather than a submit, close or URL button.

## Showing read-only content

Use `Schema()` on an action without an operation to open a read-only modal with a Close button:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("publishingGuide").
	Modal(schemas.NewModal().
		Heading("Publishing guide").
		Lazy(false)).
	Schema([]filament.Component{
		schemas.NewText("Only published articles appear on the site."),
	})
```

### Preloading modal content

Use `Lazy(false)` to load the content with the page instead of requesting it when the modal opens. The browser can read preloaded content even while the modal is closed.

Keep lazy loading enabled if you need fresh data or opening arguments. Preloading doesn't skip parent validation, live updates or submission requests.

## Presenting a slideover

Use `SlideOver(true)` to slide the modal in from the right in left-to-right layouts or the left in right-to-left layouts. Its header and footer stay in view while the content scrolls, unless you pass `false` to `StickyHeader()` or `StickyFooter()`. Use `SlideOverPosition(filament.SlideOverPositionStart)` to open it from the opposite side:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("delivery-details").
	Label("View delivery details").
	Modal(schemas.NewModal().
		SlideOver(true).
		SlideOverPosition(filament.SlideOverPositionStart).
		Heading("Delivery details")).
	Schema([]filament.Component{
		schemas.NewText("Delivery takes 3–5 working days."),
	})
```

<DynamicSetting language="go" methods="SlideOver() SlideOverPosition()" expressions="browser" />

You may also [open a modal or slideover from a custom component](../schemas/custom-components#owning-separately-mounted-content).
