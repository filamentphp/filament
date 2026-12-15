---
title: Modals
---

## Introduction

An action can open a modal to ask for confirmation, show content or edit a draft. Pass a modal to the action's `Modal()` to customize it:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("leaveEditor").
	URL("/admin/projects").
	Modal(schemas.NewModal().
		Heading("Leave the editor?").
		Description("Your unsaved changes will be lost."))
```

## Customizing a modal

Each `Modal()` callback runs once, immediately as you build the action. It receives a copy of the current modal or a default modal if you haven't configured one. Repeated calls run in order and preserve settings you don't change, without affecting other actions sharing the modal.

You can also use `func(modal *schemas.Modal) { modal.SlideOver(true) }` to edit in place. Returning `nil` keeps your edits. Returning a new modal or passing one directly replaces all previous modal settings.

`WithoutModal()` clears the modal settings. Neither clearing nor replacing the modal changes the action's `RequiresConfirmation()`, `Schema()`, `FillForm()` or operation. For example, if you keep `RequiresConfirmation(true)`, clearing the modal restores the default confirmation.

On the modal, set `Width()` to `"sm"`, `"md"`, `"lg"`, `"xl"`, `"2xl"`, `"4xl"` or `"full"`. Use `Alignment()` with `filament.AlignmentStart`, `filament.AlignmentCenter` or `filament.AlignmentEnd`. Add an `Icon()` or `Eyebrow()` to the header. `SlideOverPosition("start")` changes the edge of a [slideover](#presenting-a-slideover).

Use `StickyHeader(true)` and `StickyFooter(true)` for long content. `CloseButton()`, `CloseByClickingAway()` and `CloseByEscaping()` control dismissal. Keep a keyboard-accessible way to close the dialog, especially when customizing the footer. `Autofocus()` controls initial focus.

<DynamicSetting language="go" methods="Width() Alignment() SlideOverPosition() Icon() Eyebrow() StickyHeader() StickyFooter() CloseButton() CloseByClickingAway() CloseByEscaping() Autofocus()" expressions="browser" />

Set `OpenFromURL(true)` on the opening action to let `?action=tools.invite` open the dialog with that absolute key. This doesn't run a direct action. Never include form data in the URL.

<DynamicSetting language="go" methods="OpenFromURL()" expressions="browser" />

## Adding content to a confirmation

Use the modal's `Schema()` to add read-only content before running the action's operation. A modal with a body normally prepares it when opened. Use `Lazy(false)` to [preload the content](#preloading-modal-content) instead. A modal without a body opens without a preparation request unless you set `Lazy(true)`.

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
			actions.NewAction("keep-title").
				Close(),
			actions.NewAction("reset-title").
				Submit(),
		}))
```

In a form body, `Submit()` targets the enclosing form. In a modal footer, `Submit()` runs the opening operation for a confirmation or submits the primary form configured by the action's `Schema()` or the modal's `ApplyUsing()` for an editor. It never guesses which of several forms to submit.

## Editing an isolated draft in a modal

For dynamic layouts, independent submissions or persistence, put `Schema()` on the modal instead of the action. Wrap fields in `forms.NewForm()`. To pass a form's submission to the owner, use `ApplyUsing()` on the modal instead of setting an operation on the opening action.

The modal's `Schema()` callback reads a copy of the owner draft, without running pending owner hooks during preparation. Capture any owner values you need here:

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
					SubmitActionLabel(""),
			}, nil
		}).
		ApplyUsing("editor", func(ctx *filament.Context, data map[string]string, result any) (any, error) {
			ctx.Set("title", data["title"])

			return result, nil
		}))
```

`ApplyUsing()` addresses one exact local form key. Filament runs that form's pending hooks, validation and optional submission or persistence before handing the validated data and result to the immediate owner. Use `SubmitResultUsing()` instead of `SubmitUsing()` to return a result alongside an error. An inner editor never writes through multiple owners: each level needs its own handoff. There is no transaction spanning persistence and the handoff. Authorize each operation and handle concurrent edits in your application.

To reject a draft and let the user try again, return [validation errors](../forms/overview#returning-validation-errors-from-the-submit-handler) from `ApplyUsing()` without saving the form first. You can also return `filament.ErrHalt` to keep the editor open or `filament.ErrCancel` to dismiss it. Neither applies the draft to the owner.

Once persistence, `SubmitUsing()` or `SubmitResultUsing()` succeeds, a rejected handoff returns `savedWithoutReload: true` on the submitted form instead of retryable errors. This also applies if the handoff halts, is cancelled or exceeds the owner's item limit. Reload the page rather than repeating the write.

Form callbacks use their own state and subject. `ctx.MountArguments()` returns a copy of the opening arguments separately from validated data. When applying the primary form, the browser merges the submitter's arguments into the opening arguments for that request, including the handoff. For independent forms, only the [submit handler](../forms/overview#submitting-a-form) receives the overrides. Treat them as untrusted selectors. Keep schema and fill callbacks read-only and authorize before exposing data: requests reconstruct the surface and can run these callbacks again.

Successful submission closes the surface unless you set `CloseAfterSubmit(false)`. If you configure `ApplyUsing()`, only the primary form can close the surface on submission. Submitting another form leaves the editor open.

A form without persistence keeps its normalized draft without rerunning `FillUsing()`. A form using [model persistence](../forms/persistence) reloads the saved record and related rows, including their new record selectors. To keep editing a newly created record, make sure the form's `Subject()` can resolve it on the next request.

If an action form's handler, `ApplyUsing()`, `SubmitUsing()` or persistence succeeds but a later step fails unexpectedly, Filament reports the save on the submitted form. Reload the page instead of repeating the write. For draft-only edits, an owner item limit rejects the change and leaves the editor open with a form error.

Dismissal discards the draft; `UnsavedChangesAlert(true)` prompts before discarding dirty edits. Ordinary owner rerenders preserve an open instance, but changing the modal's `Key()` invalidates it. Dismissal or navigation cannot roll back server effects.

### Customizing the footer

The default footer offers Cancel and Confirm for a confirmation, Cancel and Submit for an editor with a handoff, otherwise Close. Use `CancelAction()` and `SubmitAction()` to customize the default actions. `ExtraFooterActions()` places additional actions and action groups between them. For example, add these settings to the title editor's modal:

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

Each callback receives a fresh action. Modify it and return it, return `nil` to keep the modified action or return a replacement. Pass `false` to remove the action. Filament keeps the local keys `cancel` and `submit`. The default footer reserves `submit` even if you remove the primary action. Give extra actions distinct keys so pressing Enter never triggers an alternative submission.

An explicit `Label()` overrides the corresponding modal label; otherwise the label follows the opening action's state. The submit callback only runs if the modal has an operation or a primary form. Keep these callbacks free of side effects: they run when Filament checks or builds the schema, not on click.

To keep an editor open for another submission, call `ResetFormAfterSubmit()` on a submit action. After success the browser restores the form's opening state. Pass the state paths to retain, or none to reset every field. The submitter's arguments override matching opening arguments on apply, separately from validated form data:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("another").
	Label("Invite and add another").
	Submit().
	Arguments(map[string]any{"another": true}).
	ResetFormAfterSubmit("role")
```

`FooterActions()` replaces the entire footer with a component slice or `*Schema` whose actions own their labels. It takes precedence over the extra actions and skips both customization callbacks:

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

`RequiresConfirmation(true)` opens a second modal before submitting `editor`. Cancelling the confirmation returns to the untouched draft. Confirming submits the editor and, by default, success closes both modals.

Add this footer to the explicit editor above. `SubmitForm("editor")` targets that exact local key. `Close()` dismisses only the current surface and honors `UnsavedChangesAlert(true)`.

If the form hides its built-in Save button with `SubmitActionLabel("")`, give the submitting action directly in `FooterActions()` the key `submit` to make it the Enter key target for that form. Filament doesn't infer an Enter target from other action names.

### Working with the parent draft

Each action or action group you place directly in `ExtraFooterActions()` or `FooterActions()` inherits the modal's primary form, except `Submit()` and `Close()` commands. A footer action with its own handler can change that draft without submitting it or closing the editor. For example, add this action to the title editor to validate the title before asking for confirmation:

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

Use `ParentForm("other")` to choose a form by its exact local key, including any keyed layout prefix. Set it on the group to select the form for all its children. `ParentForm(false)` keeps an action or group independent, and `ParentForm(true)` restores inheritance. Without a primary form, Filament doesn't infer one, even if the modal contains just one form. A body action outside a form doesn't inherit a sibling draft.

Reserve the `modalFooter` key in forms with footer actions. For example, the action above has the absolute key `editor.modalFooter.capitalize` in the explicit editor, but reads and writes `title` without a prefix.

### Cancelling parent actions

Use `CancelParentActions("edit-title")` on a nested action to close its parent actions after success, for example when deleting the record being edited. **This discards the affected ancestor drafts without asking for confirmation**, even with `UnsavedChangesAlert(true)`. It doesn't undo saved changes.

Put `CancelParentActions()` on the independent action that performs the work. You cannot combine it with `Submit()`, `Close()` or `URL()`. A submit button delegates to another operation, which may still fail validation.

Use `CancelParentActionsOnClose()` separately to cancel parents only when the user explicitly dismisses the nested action's modal, not when it closes after success.

Both methods accept `true` for all ancestors, `false` to clear that setting, or a nonempty local action key. A key cancels parents up to and including the nearest matching action. If no ancestor matches, all ancestors stay open.

### Showing read-only content

With no operation, pass a fixed component slice or `*filament.Schema` to the action's `Schema()` to open a read-only modal with a Close button:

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

A body schema or callback defaults to lazy preparation. Use `Lazy(false)` when you already know what to show, including the fields in an editor. You can set it directly on `schemas.NewModal()` or pass a callback to `Modal()` to keep the existing heading and other settings.

`Lazy(false)` includes the content in the owner's response, with no opening arguments, so opening skips the preparation request. It doesn't skip parent validation. Preloading increases the payload and exposes content even while closed. Use lazy preparation for argument-dependent schemas, fresh server reads or fill transformations.

### Initializing from the current owner draft

Use the modal's `Fill()` to copy selected current owner values into an isolated form when it opens. The first argument is the exact local form key, including any keyed layout prefix. The map works like the map passed to `FillForm()`: destination state paths map to expressions or literal JSON values, including `nil`. Expressions read a snapshot at opening relative to the owner's state container, including within repeater items.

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
				SubmitActionLabel("").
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

These bindings overlay browser values after normal preparation. They don't rerun server conversions, hooks or fill callbacks. Supply the destination's browser representation. Bind only existing editable leaf fields, not collections, item identities or protected fields. A binding that hides or disables a destination rejects opening. Bindings don't authorize or replace server validation.

### Presenting a slideover

Call `SlideOver(true)` on the modal to present it at the end edge of the screen: on the right in left-to-right layouts and on the left in right-to-left layouts.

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
		Heading("Delivery details")).
	Schema([]filament.Component{
		schemas.NewText("Delivery takes 3–5 working days."),
	})
```

A slideover works with the same confirmations, action forms and nested actions as a centered modal. Pass `false` to restore the centered presentation, or a callback or expression to select it dynamically.

<DynamicSetting language="go" methods="SlideOver()" expressions="browser" />

An open surface has its own lifetime and independent forms; a slot places content in a component. `Surface()` attaches a named modal to any keyed component, field or form, and you can present its content as a modal or slideover. An action's `Modal()` configures the surface named `modal` and provides a built-in trigger. For other owners, [open the surface from your React component](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("History").
	Key("history").
	Surface("details", schemas.NewModal().
		Heading("Revision details").
		Schema([]filament.Component{schemas.NewText("No changes recorded.")}))
```

Start a surface name with a letter and use ASCII letters, digits, underscores and hyphens. Passing `nil` removes it. The modal's key defaults to the surface name. If you set `Key()`, use a nonempty string. Reserve `footer` for the modal's footer slot, even when using the default controls.

Owners reserve `prepareSurface`, `readSurface`, `surface` and `applySurface` for transport.
