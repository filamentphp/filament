---
title: Overview
---

## Adding actions to a schema

Give each action a unique local key. Filament turns `viewProjects` into “View projects” unless you override `Label()`:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("viewProjects").
	Link().
	URL("/admin/projects")
```

An action draws its trigger as a button by default. `Button()`, `Link()`, `IconButton()` and `Badge()` switch it to another kind without changing the operation. A direct URL renders a link even when styled as a button. A server action or [confirmation](#asking-for-confirmation) renders a button even when styled as a link. Use only trusted destinations. An action's `Schema()` belongs to its modal, not inside the button. Buttons don't accept slots.

Settings that also present the action's modal, such as `Label()`, `Color()` and `Icon()`, belong to the action. Settings that only change how the trigger is drawn belong to the trigger: pass `schemas.NewButton()`, `NewLink()`, `NewIconButton()` or `NewBadge()` to `Trigger()`, or pass a callback that customizes the trigger the action ends up with. A callback typed for one kind, such as `func(link *schemas.Link) *schemas.Link`, fails the render if the action ends up with another kind. A `func(schemas.Trigger) schemas.Trigger` callback accepts any kind, and its `Shared()` sets what every kind has, such as a tooltip:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("delete").
	Icon(filament.HeroiconTrash).
	Color(filament.ColorDanger).
	Trigger(schemas.NewIconButton().Size(filament.SizeSmall).Tooltip("Delete this post"))

actions.NewAction("archive").
	Link().
	Trigger(func(link *schemas.Link) *schemas.Link {
		return link.Tooltip("Archive this post")
	})

actions.NewAction("share").
	Trigger(func(trigger schemas.Trigger) schemas.Trigger {
		return trigger.Shared().Tooltip("Share this post")
	})
```

An explicit trigger or shortcut wins over the default a slot, such as a field's hint, gives its actions, whatever order you call them in. `DefaultTrigger()` sets such a default on the action itself. Trigger callbacks run in order on whichever trigger wins, so they also customize that default, and passing a trigger value drops the callbacks added before it. Inside an action group's dropdown, every action is drawn as a `schemas.DropdownItem`, and its callbacks receive that item.

`Icon()` adds an icon beside the label. Use a Heroicon constant such as `filament.HeroiconTrash` or `filament.HeroiconOutlinedTrash` for the outlined version. `IconButton()` requires an icon and uses the label as its accessible name.

Use `Color()` on a button, link or icon button to choose a semantic color such as `filament.ColorDanger`, a Tailwind palette such as `filament.ColorIndigo`, or a [custom stylesheet color](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces) such as `filament.Color("navy")`. Call `WithoutColor()` to restore the default for that action. Keep the label meaningful without relying on color alone.

A `schemas.NewButton()` takes `Size()` with a `filament.Size` from `SizeExtraSmall` to `SizeExtraLarge`, and `Outlined(true)`. `IconSize()` takes `filament.IconSizeSmall`, `IconSizeMedium` or `IconSizeLarge`, and `IconPosition(filament.IconPositionAfter)` places the icon after the label. `LabeledFrom("md")` hides the visible label below a breakpoint, `"sm"` to `"2xl"`, and `HiddenLabel(true)` hides it at every width. Either way the label stays the button's accessible name, so keep it meaningful. `Tooltip()` adds a hint, `Badge()` adds short status text and `BadgeColor()` colors it. [Grouping actions](grouping-actions) lists which settings each kind of trigger takes.

`KeyBindings("alt+h")` assigns a keyboard shortcut. Avoid conflicts with browser and assistive technology shortcuts. Use `ExtraAttributes(map[string]string{"data-topic": "help"})` for additional attributes such as a test selector. The UI filters attributes; don't rely on inline event handlers.

Use `OpenURLInNewTab(true)` with `URL()` to open a new tab. `PostToURL(true)` submits a form to a trusted same-origin destination. Protect and authorize the destination independently, including CSRF validation. The UI includes `_token` when the root view provides a `csrf-token` meta tag.

<DynamicSetting language="go" methods="Label() Icon() Color() URL() Hidden() Disabled() Size() Outlined() HiddenLabel() IconSize() IconPosition() LabeledFrom() Tooltip() Badge() BadgeColor() OpenURLInNewTab() PostToURL()" expressions="browser" />

## Running a server action

Place this action inside a form with a `title` field. A writing method runs after pending field hooks and can change the draft without submitting or validating the surrounding form:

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

Outside a form there is no owner draft or automatic rerender. Use `NewMethod()` for a read that doesn't flush pending changes or write state. The typed input is the untrusted method arguments unless you [require a form](#collecting-input-before-running-an-action). Authorize every operation in your handler or application service. Visibility and confirmation aren't permission checks. Results aren't automatically displayed or used for redirects.

`Action()`, `URL()`, `Submit()` and `Close()` replace the previous operation. `Action(filament.Method{})` clears it. Configure a modal before or after the operation.

`Arguments(map[string]any{"mode": "preview"})` supplies browser defaults, not trusted server values. A direct action receives the actual request arguments. A form action receives validated form data instead. In both cases, `ctx.MountArguments()` returns a copy of the untrusted arguments. Check permissions independently of these values.

To show notifications, set `SuccessNotificationTitle()` or `FailureNotificationTitle()`. To redirect after success, pass a trusted URL to `SuccessRedirectURL()`. `FailureRedirectURL()` redirects after a failure, but not after invalid input, so the user can correct it. These settings don't turn a handler result of `false` into an error.

<DynamicSetting language="go" methods="SuccessNotificationTitle() FailureNotificationTitle() SuccessRedirectURL() FailureRedirectURL()" expressions="browser" />

### Authorizing and controlling execution

Use `AuthorizeUsing()` to check access on direct requests and each request to mount or use the action's modal. For example, allow only signed-in users to validate a draft without saving it:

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

Return a Laravel `*auth.Denial`, for example from `auth.Allow(false)` or a policy, to hide the trigger and modal content. Requests to a denied action return HTTP 404. A permitted action still respects `Lazy(false)`. Authorize URL destinations separately and check individual records selected by submitted data in the handler.

Use `ValidateParentForm(true)` only on a writing action (`filament.NewWriteMethod()`) inside a form. Filament runs pending field hooks and fills defaults for any fields they reveal. It then validates and transforms the submission without saving or calling the form's submit handler. Invalid input halts the action and returns field errors to the owning form. Successful validation clears those errors. `ctx.ParentData()` returns a copy of the validated, transformed data. `ctx.Get()` still reads the draft.

For nested actions, `ctx.AncestorDrafts()` returns copies of earlier surface owners' state, outermost first, excluding the current owner. These are **unvalidated drafts**, not submitted data. Use `ctx.Get()` for the immediate owner.

If the action opens a confirmation or another modal, Filament first sends pending changes and validates the owning form. Invalid input keeps the modal closed. This check doesn't run the action's `Before()`, handler or `After()`, or count toward its `RateLimit()`. Filament validates again at execution, so keep submission transformations free of side effects.

`RateLimit()` accepts Laravel rate limits and counts executions per page and action path for each signed-in user or guest IP. For example, `billing.send` and `reports.send` have separate limits, as do actions in different surfaces. All rows of a repeater share the limit for the same action. Call `RateLimit()` without arguments to clear the limits. Use a shared cache store in production. Throttled requests return HTTP 429.

`Before()` and `After()` require a server handler set with `Action()`. You can't attach these hooks to a URL, submit or close command, or an action that only opens a modal. Both hooks take `func(ctx *filament.Context) error` and share the handler's draft. The first runs after form validation; the second runs only if the handler succeeded. Return `filament.ErrHalt` from a hook or as the handler error to stop and leave the editor open, or `filament.ErrCancel` to dismiss it. Neither reports success.

`DatabaseTransaction(true)` wraps both hooks and the handler in one Laravel database transaction. Pass `ctx` to queries so they participate. Errors, including both interruptions, roll it back. This doesn't cover field hooks, explicit modal form persistence, later rendering or external effects such as sending mail.

## Asking for confirmation

Use `RequiresConfirmation(true)` to ask before running an operation:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("leaveEditor").
	URL("/admin/projects").
	RequiresConfirmation(true)
```

To change the heading, description or button labels, pass a modal to `Modal()`. The modal opens by default, so you don't need `RequiresConfirmation(true)` as well:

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

The default Confirm or Submit button inherits the opening action's color, including when the action collects form input. If you [replace the footer](modals#customizing-the-footer), set the color on each footer action separately.

To ask only in certain cases, pass a condition to `RequiresConfirmation()`. Here the action asks only when the surrounding form's `status` is `draft`. The `Modal()` callback changes just the heading of the current or default dialog:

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

A false condition runs the operation directly. `RequiresConfirmation(false)` skips a simple confirmation without removing its settings. Filament ignores the condition for read-only dialogs, action schemas and modals with a body or `ApplyUsing()`. It never bypasses required input. Confirmation isn't an authorization check.

<DynamicSetting language="go" methods="RequiresConfirmation() Heading() Description() SubmitActionLabel() CancelActionLabel()" expressions="browser" />

Unlike the `Modal()` callback, callbacks for the heading, description and labels read the owner's state when the server renders the schema. Expressions follow draft values in the browser. **Even a closed lazy modal exposes this text.** Never use a closed dialog to conceal protected information.

Opening a preloaded confirmation sends no request unless you use `ValidateParentForm(true)`. Cancelling sends no request. Confirmation runs the configured operation. The dialog contains keyboard focus, returns it on dismissal and blocks repeated confirmation while pending. A failed request leaves the dialog open.

## Collecting input before running an action

Put the fields in the action's `Schema()` and handle the submission with `filament.NewWriteMethod()`. Filament creates an isolated form and opens it in a modal. You don't need to create a form or modal yourself.

Place this action inside a form with a `title` field. `FillForm()` copies the current title from the browser draft when the editor opens:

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

The handler receives validated, transformed data, not the opening arguments. It cannot run as a direct method that skips validation. `ctx.Get()`, `ctx.Set()` and the subject address the immediate owner, not the editor.

To [preview fields](../infolists/overview#showing-entries-alongside-fields) alongside the inputs, pass a `filament.NewSchema()` with `FromState(true)` to `Schema()`. Its entries read the editor's draft and don't add anything to the submitted data.

You can still use `Modal()` to [customize the dialog](modals#customizing-a-modal) and its footer. Don't combine an action schema with a URL, read method, footer command or the modal's own `Schema()`, `Fill()` or `ApplyUsing()`. For dynamic layouts, multiple forms or persistence, [define explicit forms on the modal instead](modals#editing-an-isolated-draft-in-a-modal).

[Browser bindings](modals#initializing-from-the-current-owner-draft) use the destination field's browser representation and don't rerun field conversions. For server-side initialization, replace the map with a callback. It reads a copy of the opening owner's draft and can access `ctx.MountArguments()`. Its result goes through the normal form fill process, including field defaults and `FillUsing()` conversions. Preparation is lazy by default. Keep this callback read-only and authorize access before returning data:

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

`FillForm()` requires both an action schema and a writing method. Each call replaces the previous bindings or callback independently of `Schema()`.

Return a [validation error](../forms/overview#returning-validation-errors-from-the-submit-handler) to reject an edit, not `false`, which is a successful result. Rejection discards draft writes and subject replacements made by the handoff, but can't undo database writes, other side effects or in-place changes to objects.

If your handler adds repeater items to the owner, check the owner's item limit **before** writing to the database. Filament checks that limit after the action transaction ends. If the change exceeds the limit, the user can retry the edit and repeat the write. Alternatively, save in an explicit form's `SubmitUsing()` and use `ApplyUsing()` only to update the draft.

## Opening another action after success

Call `ctx.ReplaceAction()` with a sibling action's local key and its opening arguments. For example, collect an email address and replace the editor with a read-only preview:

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

Unlike `Hidden(true)`, `HiddenTrigger(true)` hides only the dialog's button. Use `HiddenTrigger(false)` to restore it. Keep the preview lazy so its content can read `ctx.MountArguments()`. These values pass through the browser, even when they came from a validated form. Authorize the target independently and check any record selectors before loading data.

You can request a replacement from an action handler or its `Before()` or `After()` hook. Pass `nil` for no arguments. The last request applies only to that invocation. It doesn't change the result, skip hooks or interrupt a transaction. Errors, `filament.ErrHalt` and `filament.ErrCancel` prevent replacement. A submit button with `ResetFormAfterSubmit()` resets the editor instead of opening the replacement.

## Customizing repeater buttons

Use `DeleteAction()` to customize the existing delete button. For example, ask for [confirmation](#asking-for-confirmation) before removing an item from the draft:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	DeleteAction(func(action *actions.Action) *actions.Action {
		return action.RequiresConfirmation(true)
	}).
	Schema([]filament.Component{forms.NewTextInput("name")})
```

Confirming removes the item from the draft. It doesn't submit the form or immediately delete a related record.

You can also customize the other buttons with `AddAction()`, `AddBetweenAction()`, `CloneAction()`, `MoveUpAction()`, `MoveDownAction()`, `ReorderAction()`, `CollapseAction()`, `ExpandAction()`, `CollapseAllAction()` and `ExpandAllAction()`. Collapsing and expanding happen in the browser, so those actions can't ask for confirmation or open a modal. Each callback receives a fresh [action](#adding-actions-to-a-schema) with its operation configured. Here the add button gets a new label and icon, and the delete button opens a custom confirmation naming the member:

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

The contextual callback reads the current item's fields, its schema's subject, `ctx.ItemKey()` and `ctx.ItemIndex()`. The add action runs in the repeater's scope instead. Keep customization callbacks read-only: they run while resolving the schema, not just on click. Return `nil` to keep the supplied action or return another component to replace it. Replacing the component or its `Action()` also replaces the default operation. Calling a customization method again replaces its callback; pass `true` to restore the default.

The repeater's capability settings still control which buttons appear. Default operations check those settings and limits again on the server. Adding a confirmation or a required action form only controls that interaction. Validate the final collection when submitting or persisting the surrounding form.
