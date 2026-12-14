---
title: Actions
---

## Adding actions to a schema

Give each action a unique local key. Filament turns `viewProjects` into “View projects” unless you override `Label()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewAction("viewProjects").
	Link().
	URL("/admin/projects")
```

Choose `Button()` (the default), `Link()` or `IconButton()` independently of the operation. A URL renders a link even when styled as a button. A link-styled server action still renders a button. Use only trusted destinations. An action's `Schema()` belongs to its modal, not inside the button. Buttons don't accept slots.

`Icon()` adds an icon beside the label. Use a Heroicon constant such as `filament.HeroiconTrash` or `filament.HeroiconOutlinedTrash` for the outlined version. `IconButton()` requires an icon and uses the label as its accessible name.

Use `Color()` on a button, link or icon button to choose a semantic color such as `filament.ColorDanger`, a Tailwind palette such as `filament.ColorIndigo`, or a [custom stylesheet color](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces) such as `filament.Color("navy")`. Call `WithoutColor()` to restore the default for that action. Keep the label meaningful without relying on color alone.

Use `Size("sm")`, `Size("md")` or `Size("lg")` and `Outlined(true)` to style a button. Place the icon `"before"` or `"after"` the label with `IconPosition()`. `LabeledFrom("md")` hides the visible label below the breakpoint (`"sm"`, `"md"` or `"lg"`). Keep an informative label and recognizable icon. `Tooltip()` adds a hint and `Badge()` adds short status text.

`KeyBindings("alt+h")` assigns a keyboard shortcut. Avoid conflicts with browser and assistive technology shortcuts. Use `ExtraAttributes(map[string]string{"data-topic": "help"})` for additional attributes such as a test selector. The UI filters attributes; don't rely on inline event handlers.

Use `OpenURLInNewTab(true)` with `URL()` to open a new tab. `PostToURL(true)` submits a form to a trusted same-origin destination. Protect and authorize the destination independently, including CSRF validation. The UI includes `_token` when the root view provides a `csrf-token` meta tag.

<DynamicSetting language="go" methods="Label() Icon() Color() URL() Hidden() Disabled() Size() Outlined() IconPosition() LabeledFrom() Tooltip() Badge() OpenURLInNewTab() PostToURL()" expressions="browser" />

## Grouping actions

Give each group a local key. Its schema accepts only actions and other action groups. The following dropdown contains `tools.help` and `tools.home`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewActionGroup("tools").
	Label("Team tools").
	Schema([]filament.Component{
		schemas.NewAction("help").
			Icon(filament.HeroiconArrowRight).
			URL("/help"),
		schemas.NewAction("home").
			URL("/"),
	})
```

Set `ButtonGroup(true)` to show adjacent buttons instead. You can set the group's own `Icon()` and `Color()` or hide or disable the whole group.

<DynamicSetting language="go" methods="Label() ButtonGroup() Icon() Color() Hidden() Disabled()" expressions="browser" />

## Running a server action

Place this action inside a form with a `title` field. A writing method runs after pending field hooks and can change the draft without submitting or validating the surrounding form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("reset-title").
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		ctx.Set("title", "Untitled")

		return true, nil
	}))
```

Outside a form there is no owner draft or automatic rerender. Use `NewMethod()` for a read that doesn't flush pending changes or write state. The typed input is the untrusted method arguments unless you [require a form](#collecting-input-before-running-an-action). Authorize every operation in your handler or application service. Visibility and confirmation aren't permission checks. Results aren't automatically displayed or used for redirects.

`Action()`, `URL()`, `Submit()` and `Close()` replace the previous operation. `Action(filament.Method{})` clears it. Configure a modal before or after the operation.

`Arguments(map[string]any{"mode": "preview"})` supplies browser defaults, not trusted server values. A direct action receives the actual request arguments. A form action receives validated form data instead. In both cases, `ctx.MountArguments()` returns a copy of the untrusted arguments. Check permissions independently of these values.

Set `SuccessNotificationTitle()` or `FailureNotificationTitle()` for feedback. After success, `Dispatch("article-saved")` sends a browser event on `window` with the result in `detail`. `SuccessRedirectURL()` navigates to a trusted destination. These settings don't turn a handler result of `false` into an error.

<DynamicSetting language="go" methods="SuccessNotificationTitle() FailureNotificationTitle() Dispatch() SuccessRedirectURL()" expressions="browser" />

### Controlling execution

Use `AuthorizeUsing()` to check access on direct requests and each request to mount or use the action's modal. For example, allow only signed-in users to prepare a preview:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/rate"
)

schemas.NewAction("preview").
	AuthorizeUsing(func(ctx *filament.Context) error {
		return auth.Allow(auth.ID(ctx.Request()) != "")
	}).
	RateLimit(rate.PerMinute(10)).
	ValidateParentForm(true).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		return ctx.String("title"), nil
	})).
	Dispatch("preview-ready")
```

Return a Laravel `*auth.Denial`, for example from `auth.Allow(false)` or a policy, to hide the trigger and modal content. Requests to a denied action return HTTP 404. A permitted action still respects `Lazy(false)`. Authorize URL destinations separately and check individual records selected by submitted data in the handler.

Use `ValidateParentForm(true)` only on a writing action (`filament.NewWriteMethod()`) inside a form. Filament runs pending field hooks and fills defaults for any fields they reveal. It then validates and transforms the submission without saving or calling the form's submit handler. Invalid input halts the action and returns field errors to the owning form. Successful validation clears those errors. `ctx.ParentData()` returns a copy of the validated, transformed data. `ctx.Get()` still reads the draft.

If the action opens a confirmation or another modal, Filament first sends pending changes and validates the owning form. Invalid input keeps the modal closed. This check doesn't run the action's `Before()`, handler or `After()`, or count toward its `RateLimit()`. Filament validates again at execution, so keep submission transformations free of side effects.

`RateLimit()` accepts Laravel rate limits and counts executions per page path and local action key for each signed-in user or guest IP. Use a shared cache store in production. Throttled requests return HTTP 429.

`Before()` and `After()` take `func(ctx *filament.Context) error` and share the handler's draft. The first runs after form validation; the second runs only if the handler succeeded. Return `filament.ErrHalt` from a hook or as the handler error to stop and leave the editor open, or `filament.ErrCancel` to dismiss it. Neither reports success.

`DatabaseTransaction(true)` wraps both hooks and the handler in one Laravel database transaction. Pass `ctx` to queries so they participate. Errors, including both interruptions, roll it back. This doesn't cover field hooks, explicit modal form persistence, later rendering or external effects such as sending mail.

## Asking for confirmation

Use `RequiresConfirmation(true)` for a default confirmation. To ask only in certain cases, pass a condition. For example, ask before leaving an unpublished draft:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("leave-editor").
	Color(filament.ColorDanger).
	URL("/admin/projects").
	RequiresConfirmation(filament.State("status").Is("draft")).
	ModalHeading("Leave the editor?").
	ModalDescription("Your unsaved changes will be lost.").
	ModalSubmitActionLabel("Leave").
	ModalCancelActionLabel("Keep editing")
```

A configured modal opens by default. A false condition skips a simple confirmation without removing its settings. Filament ignores the condition for a read-only modal, an action schema or a modal with its own body or `ApplyUsing()`. Confirmation never bypasses required input.

`Modal()` replaces the modal settings you configured earlier. Call the individual methods after `Modal()` to override specific settings. `Modal(nil)` clears the presentation but keeps the confirmation condition, action schema and operation.

<DynamicSetting language="go" methods="RequiresConfirmation() ModalHeading() ModalDescription() ModalSubmitActionLabel() ModalCancelActionLabel() SlideOver()" expressions="browser" />

The default Confirm or Apply button inherits the opening action's color, including when the action collects form input. If you replace the footer, set the color on each footer action separately.

Opening a preloaded confirmation sends no request unless you use `ValidateParentForm(true)`. Cancelling sends no request. Confirmation runs the configured operation. The dialog contains keyboard focus, returns it on dismissal and blocks repeated confirmation while pending. A failed request leaves the dialog open.

Callbacks prepare presentation text in the owner's scope when the server renders the schema. Expressions follow draft values in the browser. **Even a closed lazy modal exposes this text.** Never use a closed dialog to conceal protected information.

## Showing read-only content

Pass a fixed component slice or `*Schema` to `Schema()` without an operation to display information with a Close button:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("publishingGuide").
	Schema([]filament.Component{
		schemas.NewText("Only published articles appear on the site."),
	})
```

## Collecting input before running an action

Combine `Schema()` with a writing action to require input. The handler receives the validated, transformed submission as its typed input. It cannot run as a direct method that skips validation. `ctx.Get()`, `ctx.Set()` and the subject address the immediate owner, not the editor:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("editTitle").
	FillForm(map[string]any{"title": filament.State("title")}).
	Schema([]filament.Component{
		forms.NewTextInput("title").
			Required(true).
			MaxLength(80),
	}).
	Modal(schemas.NewModal().
		Lazy(false).
		UnsavedChangesAlert(true)).
	SlideOver(true).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
		Title string `json:"title"`
	}) (bool, error) {
		ctx.Set("title", data.Title)

		return true, nil
	}))
```

This example copies the surrounding form's current title in the browser when the editor opens. [Browser bindings](#initializing-from-the-current-owner-draft) use the destination field's browser representation and don't rerun field conversions.

For server-side initialization, replace the map with a callback. It reads a copy of the opening owner's draft and can access `ctx.MountArguments()`. Its result goes through the normal form fill process, including field defaults and `FillUsing()` conversions. Preparation is lazy by default. Keep this callback read-only and authorize access before returning data:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("copyTitle").
	FillForm(func(ctx *filament.Context) (any, error) {
		return map[string]any{"title": "Copy of " + ctx.String("title")}, nil
	}).
	Schema([]filament.Component{forms.NewTextInput("title").Required(true)}).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (bool, error) {
		ctx.Set("title", data["title"])

		return true, nil
	}))
```

`FillForm()` requires both an action schema and a writing method. Each call replaces the previous bindings or callback independently of `Schema()`. Clear them separately with `FillForm(map[string]any(nil))` and `Schema([]filament.Component(nil))`. Don't combine an action schema with a URL, read method, footer command or a modal's own `Schema()`, `Fill()` or `ApplyUsing()`.

Return a [validation error](../forms/overview#returning-validation-errors-from-the-submit-handler) to reject an edit, not `false`, which is a successful result. Rejection discards draft writes and subject replacements made by the handoff, but can't undo database writes, other side effects or in-place changes to objects.

## Opening another action after success

Call `ctx.ReplaceAction()` with a sibling action's local key and its opening arguments. For example, collect an email address and replace the editor with a read-only preview:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewActionGroup("tools").
	Schema([]filament.Component{
		schemas.NewAction("invite").
			Schema([]filament.Component{
				forms.NewTextInput("email").
					Email().
					Required(true),
			}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
				ctx.ReplaceAction("review", map[string]any{"email": data["email"]})

				return nil, nil
			})),
		schemas.NewAction("review").
			Trigger(false).
			Modal(schemas.NewModal().
				Heading("Invitation preview").
				Icon(filament.HeroiconEnvelope)).
			Schema([]filament.Component{
				schemas.NewText("").
					Content(func(ctx *filament.Context) (string, error) {
						email, _ := ctx.MountArguments()["email"].(string)

						return "Prepared for " + email, nil
					}),
			}),
	})
```

`Trigger(false)` removes the dialog's button without hiding the action. `Trigger(true)` restores it. Keep the preview lazy so its content can read `ctx.MountArguments()`. These values pass through the browser, even when they came from a validated form. Authorize the target independently and check any record selectors before loading data.

You can request a replacement from an action handler or its `Before()` or `After()` hook. Pass `nil` for no arguments. The last request applies only to that invocation. It doesn't change the result, skip hooks or interrupt a transaction. Errors, `filament.ErrHalt` and `filament.ErrCancel` prevent replacement. A submit button with `CreateAnother()` resets the editor instead of opening the replacement.

## Editing an isolated draft in a modal

Use `Modal()` with explicit forms for dynamic layouts, independent submissions or persistence. Fields in `Modal.Schema()` must belong to a form. The schema callback reads a copy of the owner draft, without running pending owner hooks during preparation. Capture any owner values you need here:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("edit-title").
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

Form callbacks use their own state and subject. `ctx.MountArguments()` returns a copy of the opening arguments separately from validated data. Treat them as untrusted selectors. Keep schema and fill callbacks read-only and authorize before exposing data: requests reconstruct the surface and can run these callbacks again.

`ctx.AncestorDraft(1)` returns a copy of the draft that owns the current surface. Increase the level to read outer drafts. Missing levels return `nil`. In an action form's handler, `ctx.State` is already the immediate owner, so level one reads the next owner out. Treat all drafts as unvalidated input.

### Configuring the dialog

On `schemas.NewModal()`, set `Width()` to `"sm"`, `"md"`, `"lg"`, `"xl"`, `"2xl"`, `"4xl"` or `"full"`. Use `Alignment()` with `filament.AlignmentStart`, `filament.AlignmentCenter` or `filament.AlignmentEnd`. Add an `Icon()` or `Eyebrow()` to the header. `SlideOverPosition("start")` changes a slide-over from the end edge to the start edge.

Use `StickyHeader(true)` and `StickyFooter(true)` for long content. `CloseButton()`, `CloseByClickingAway()` and `CloseByEscaping()` control dismissal. Keep a keyboard-accessible way to close the dialog, especially when customizing the footer. `Autofocus()` controls initial focus.

<DynamicSetting language="go" methods="Heading() Description() SubmitActionLabel() CancelActionLabel() SlideOver() Width() Alignment() SlideOverPosition() Icon() Eyebrow() StickyHeader() StickyFooter() CloseButton() CloseByClickingAway() CloseByEscaping() Autofocus()" expressions="browser" />

### Customizing the footer

The default footer reserves the `submit` key for the primary action, even if you remove it. Give extra actions distinct keys so pressing Enter never triggers an alternative submission.

The default footer offers Cancel and Confirm for a confirmation, Cancel and Apply for an editor with a handoff, otherwise Close. Use `CancelActionUsing()` and `SubmitActionUsing()` to modify the supplied actions. `ExtraFooterActions()` places additional actions and action groups between them:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewModal().
	CancelActionUsing(func(action *schemas.Action) *schemas.Action {
		return action.Link()
	}).
	ExtraFooterActions(schemas.NewAction("preview").
		URL("/admin/preview")).
	SubmitActionUsing(func(action *schemas.Action) *schemas.Action {
		return action.Label("Save changes")
	})
```

On the opening action, the equivalent methods are `ModalCancelActionUsing()`, `ExtraModalFooterActions()` and `ModalSubmitActionUsing()`.

Return `nil` to remove a control. Filament keeps the local keys `cancel` and `submit`. An explicit `Label()` overrides the corresponding modal label; otherwise the label follows the opening action's state. The submit callback only runs if the modal has an operation or a primary form. Keep these callbacks free of side effects: they run when Filament checks or builds the schema, not on click.

To prepare another entry after success, add a submit action with `CreateAnother()`. The browser resets the form to its opening values except for the listed field paths. Pass `[]string{}` to retain nothing or `nil` to disable the reset. The submitter's arguments override matching opening arguments on apply, separately from validated form data:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewAction("another").
	Label("Invite and add another").
	Submit().
	Arguments(map[string]any{"another": true}).
	CreateAnother([]string{"role"})
```

`Footer()` replaces the entire footer with a component slice or `*Schema` whose actions own their labels. It takes precedence over the extra actions and skips both customization callbacks:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewModal().
	Footer([]filament.Component{
		schemas.NewAction("use-title").
			RequiresConfirmation(true).
			Submit("editor"),
		schemas.NewAction("discard-changes").
			Close(),
	})
```

`RequiresConfirmation(true)` opens a second modal before submitting `editor`. Cancelling the confirmation returns to the untouched draft. Confirming submits the editor and, by default, success closes both modals.

Add this footer to the explicit editor above. `Submit("editor")` targets that exact local key. `Submit()` runs the opening operation or submits the primary form configured by the action's `Schema()` or the modal's `ApplyUsing()`. `Close()` dismisses only the current surface and honors `UnsavedChangesAlert(true)`.

### Using a modal draft in footer actions

Each action or action group you place directly in `ExtraFooterActions()` or `Footer()` inherits the modal's primary form, except `Submit()` and `Close()` commands. A footer action with its own handler can change that draft without submitting it or closing the editor. For example, add this action to the title editor to validate the title before asking for confirmation:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewAction("capitalize").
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

### Initializing from the current owner draft

`Modal.Fill()` takes bindings by exact local form key, including any keyed layout prefix. For example, use `Fill(map[string]map[string]any{"editor": {"title": filament.State("title")}})` with the explicit editor. The inner map works like the map passed to `FillForm()`: destination state paths map to expressions or literal JSON values, including `nil`. Expressions read a snapshot at opening relative to the owner's state container, including within repeater items.

These bindings overlay browser values after normal preparation. They don't rerun server conversions, hooks or fill callbacks. Supply the destination's browser representation. Bind only existing editable leaf fields, not collections, item identities or protected fields. A binding that hides or disables a destination rejects opening. Bindings don't authorize or replace server validation.

### Choosing when and where to open content

Set `OpenFromURL(true)` on the opening action to let `?action=tools.invite` open the dialog with that absolute key. This doesn't run a direct action. Never include form data in the URL.

<DynamicSetting language="go" methods="OpenFromURL()" expressions="browser" />

A body schema or callback defaults to lazy preparation. `Lazy(false)` includes the content in the owner's response, with no opening arguments, so opening skips the preparation request. It doesn't skip parent validation. Preloading increases the payload and exposes content even while closed. Use lazy preparation for argument-dependent schemas, fresh server reads or fill transformations. `Lazy(true)` also requests preparation for a confirmation without a body. For read-only content, use `Schema()` with `schemas.NewText()` and omit the form.

`SlideOver(true)` presents the same modal at the end edge of the screen. Successful submission closes the surface unless you set `CloseAfterSubmit(false)`. A form without persistence keeps its normalized draft without rerunning `FillUsing()`. A form using [model persistence](../forms/persistence) reloads the saved record and related rows, including their new record selectors. To keep editing a newly created record, make sure `RecordUsing()` can select it on the next request.

If an action form's handler, `ApplyUsing()`, `SubmitUsing()` or persistence succeeds but a later step fails unexpectedly, Filament reports the save on the submitted form. Reload the page instead of repeating the write. An owner item limit rejects the draft change and leaves the editor open with a form error. This cannot undo a completed save.

Dismissal discards the draft; `UnsavedChangesAlert(true)` prompts before discarding dirty edits. Ordinary owner rerenders preserve an open instance, but changing the modal's `Key()` invalidates it. Dismissal or navigation cannot roll back server effects.

## Owning separately mounted content

`Surface()` attaches a named modal to a keyed component, field or form. An action's `Modal()` is shorthand for `Surface("modal", ...)` with a built-in trigger. For other owners, [open the surface from your React component](../../../ui/docs/03-custom-components.md#opening-owned-surfaces):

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

Owners reserve `prepareSurface`, `readSurface`, `surface` and `applySurface` for transport. Unlike a slot, a surface has its own lifetime and independent forms.
