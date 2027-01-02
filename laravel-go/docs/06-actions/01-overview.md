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

Actions in field and entry content slots and hints default to small links. The same applies to section slots before and after the label and above and below the content. Action groups in these slots default to small icon buttons. A trigger you choose in these slots, such as `Button()`, stays small unless you set its size.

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

An explicit trigger or shortcut overrides the default set by `DefaultTrigger()`, and uses the default's size unless it sets its own. Passing a new trigger to `Trigger()` clears earlier callbacks, while returning `nil` from a callback keeps the current trigger.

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

## Refreshing a form

Use `Refresh()` inside an edit form with [conflict protection](../forms/persistence#resolving-concurrent-edits) to load the latest values without submitting the form. Filament keeps the user's unsaved edits.

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("refresh").
	Refresh()
```

`Refresh()` uses the enclosing form or the [primary modal form](modals#editing-an-isolated-draft-in-a-modal) selected with `ApplyUsing()`. Otherwise, pass the form's full key on the current page or modal to `RefreshForm()`, including any layout prefix:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewAction("refreshContact").
	RefreshForm("details.editor", "email", "phone")
```

Pass state paths to `Refresh()` or after the key in `RefreshForm()` to select fields and their descendants relative to the form. Omitting paths or expanding a `nil` slice selects all untouched fields. A non-nil empty slice selects none.

The selection applies to editable fields. Filament still restores disabled and server-hidden fields from trusted values.

### Refreshing after a server action

Combine a refresh with a [server action](#running-a-server-action) to refresh only after the handler succeeds. This action normalizes the saved post title without replacing a title you've edited in the draft:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"app/models"
)

actions.NewAction("normalizeTitle").
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		post, err := ctx.Subject[models.Post]()
		if err != nil {
			return nil, err
		}
		if err := auth.Authorize(ctx, models.UpdatePost(post)); err != nil {
			return nil, err
		}

		return nil, model.Update(ctx, post, db.Values{"title": str.Squish(post.Title)})
	})).
	Refresh("title")
```

If the refresh fails, **Try again** retries only the refresh, not the action. You can't combine a refresh with `Submit()`, `SubmitForm()`, `Close()` or `URL()`.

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

`Action()`, `URL()`, `Submit()` and `Close()` replace one another. Use `WithoutAction()` to clear the operation and any form refresh.

Use `RequiresEnabledOwner(true)` to make all server methods, including opening a modal, return `404` when the action or a component around it is disabled. This also applies to read-only methods.

### Passing arguments

Use `Arguments()` to set default arguments. Read them using `ctx.MountArguments()`.

The browser can change or omit any argument. Validate them separately from form data and check access to each requested record.

### Sending notifications and redirecting

Use `SuccessNotificationTitle()` or `FailureNotificationTitle()` to display a notification after the action runs. To add a body or change its appearance, [pass a notification](../notifications/overview#customizing-action-feedback).

To redirect with or without a notification, pass a trusted URL to `SuccessRedirectURL()` or `FailureRedirectURL()`. Validation errors leave the form open for corrections.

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

Pass Laravel rate limits to `RateLimit()`. Each action has a separate limit per user or guest IP address, shared by all its repeater items. An IPv6 `/64` network counts as one address, as in Laravel's own rate limits.

### Running code before or after an action

`Before()` runs after validation and rate limiting. Use `After()` to extend an action without replacing its handler. It runs whenever the handler returns a `nil` error, even if it reports a failure. Both hooks require a server handler.

Return `filament.ErrHalt` to stop the action and keep the modal open, or `filament.ErrCancel` to dismiss it. Neither applies changes to the draft.

### Reporting the outcome of an action

Return a `nil` error for success. Use `ctx.Failure()` when nothing completed, `ctx.PartialSuccess()` when some work completed and the rest failed, or `ctx.Unknown()` when you can't confirm part or all of the work.

Pass the message you want the user to see. For example, pass a `placeOrder()` function that saves the order before sending the receipt. Both actions receive the same `OrderResult`, but choose different messages for the customer and the support agent:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type OrderResult int

const (
	NotSaved OrderResult = iota
	ReceiptSent
	ReceiptNotSent
	DeliveryUnknown
)

func OrderActions(placeOrder func(context.Context, string) (OrderResult, error)) []filament.Component {
	return []filament.Component{
		actions.NewAction("checkout").
			Schema([]filament.Component{
				forms.NewTextInput("email").
					Required(true),
			}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
				result, err := placeOrder(ctx, data["email"])
				if err != nil {
					return nil, err
				}
				switch result {
				case NotSaved:
					ctx.Failure("Order not saved.")
				case ReceiptSent:
					ctx.Success()
				case ReceiptNotSent:
					ctx.PartialSuccess("Order saved. Receipt not sent.")
				case DeliveryUnknown:
					ctx.Unknown("Order saved. Receipt delivery unknown.")
				}

				return nil, nil
			})),
		actions.NewAction("placeForCustomer").
			Schema([]filament.Component{
				forms.NewTextInput("customer_email").
					Required(true),
			}).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
				result, err := placeOrder(ctx, data["customer_email"])
				if err != nil {
					return nil, err
				}
				switch result {
				case NotSaved:
					ctx.Failure("No order was created for this customer.")
				case ReceiptSent:
					ctx.Success()
				case ReceiptNotSent:
					ctx.PartialSuccess("Order saved. Contact the customer about their receipt.")
				case DeliveryUnknown:
					ctx.Unknown("Order saved. Check the delivery log before contacting the customer.")
				}

				return nil, nil
			})),
	}
}
```

Report outcomes in the action handler or its `Before()` or `After()` hook. Calling these methods outside an action, such as in `SubmitUsing()`, panics.

Reporting an outcome doesn't stop the action or roll back its transaction. Filament uses the last outcome reported across `Before()`, the handler and `After()`. Call `ctx.Success()` to clear an earlier report.

If a callback returns an error, Filament handles the error instead. Otherwise, a final failure, partial success or unknown outcome shows the message in a [notification](../notifications/overview) and skips draft changes, configured notifications, redirects and action replacements.

If an outer transaction is still open, Filament replaces partial or uncertain feedback with a warning that the transaction hasn't committed yet.

After a direct writing action succeeds, Filament reports an unknown outcome if a form hook or an after-commit callback fails, or if Filament can't build the response.

Users can correct a failure. After partial success, an unknown outcome or a lost response to a write, Filament blocks the action until the page reloads.

When the database rejects a write by a built-in action, such as create, edit or attach, Filament reports the error with `laravel.Report()` and shows the action's failure message. In debug mode, the request fails instead, so you see the error. A unique, foreign key or check constraint violation or an invalid value in the action's own write, without `Using()`, still shows the message, and a bulk action still marks the record as failed.

### Associating errors with inputs

Return a `*web.InputError` to let the user correct the action's modal form or, for a direct writing action, the surrounding form. In the action, map an application error to one or more field state paths:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

actions.NewAction("checkDelivery").
	ValidateParentForm(true).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		data := ctx.ParentData()
		startsAt, _ := data["starts_at"].(string)
		endsAt, _ := data["ends_at"].(string)
		if startsAt >= endsAt {
			var invalid validation.Errors
			invalid.Add("starts_at", "Check the delivery window.")
			invalid.Add("ends_at", "Check the delivery window.")

			return nil, &web.InputError{Fields: invalid}
		}

		return nil, nil
	}))
```

To mark a group, use the section's key relative to the form, such as `"delivery"` for `schemas.NewSection("Delivery").Key("delivery")`. Choose a key that isn't a field state path.

For a message in the form summary alone, use a key such as `"order"` that doesn't match any field or group. Filament shows the first message for each field and lists each distinct message once in the summary.

For a repeater, use the draft item key in a direct action (`"items.abc.email"`) and the submitted index in a modal form (`"items.0.email"`).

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

To require someone else's decision before an action runs, see [approvals](approvals). Approval never replaces confirmation.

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

### Comparing choices in a modal

Use [radio cards](../forms/radio#displaying-options-as-cards) to compare two options. This action changes only the project's visibility in the surrounding draft. Canceling leaves the draft untouched.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("chooseVisibility").
	Modal(schemas.NewModal().SubmitActionLabel("Apply")).
	Schema([]filament.Component{
		forms.NewRadio("visibility").
			Options([][2]string{{"team", "Team"}, {"company", "Company"}}).
			Descriptions(map[string]string{
				"team":    "Only project members can read the brief.",
				"company": "Everyone in your company can read the brief.",
			}).
			Cards(true).
			Required(true),
	}).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data struct {
		Visibility string `json:"visibility"`
	}) (bool, error) {
		ctx.Set("visibility", data.Visibility)

		return true, nil
	}))
```

### Filling the form on the server

Pass a callback to `FillForm()` to supply trusted initial values. Filament applies the form's normal fill transformations:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

actions.NewAction("suggestTitle").
	FillForm(func(ctx *filament.Context) (any, error) {
		return map[string]any{"title": "Annual report " + date.Now(ctx).Format("2006")}, nil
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

Don't return opening arguments or values from the surrounding draft in this callback. Use [a state expression](#collecting-input-before-running-an-action) to copy a draft value or [`FillFormFromArgument()`](#filling-a-form-from-an-argument) for browser input.

If the handler adds repeater items, check the parent's item limit **before writing to the database**. Filament checks the limit after the transaction ends, so retrying a rejected edit could repeat the write.

Without an operation, `Schema()` displays [read-only content](modals#showing-read-only-content). For multiple forms or persistence, [define the forms on the modal](modals#editing-an-isolated-draft-in-a-modal) instead of combining the two schemas.

### Filling a form from an argument

Use `FillFormFromArgument()` when the browser supplies an object of initial values, such as a [custom block's settings](../forms/rich-editor#using-custom-blocks). It requires an action with its own `Schema()` and a writing handler. You can't use it on create, edit or view record forms.

Pass the argument name, not its value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

actions.NewAction("editBanner").
	FillFormFromArgument("config").
	Schema([]filament.Component{
		forms.NewTextInput("heading").
			Required(true),
	}).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		return data, nil
	}))
```

Filament treats the values as edits, including nested repeater rows. Server-hidden and disabled fields keep their server values. The form validates the edits on submit.

`FillFormFromArgument()` and `FillForm()` replace each other. Use `WithoutFillForm()` to clear the prefill.

## Sharing an action across interfaces

To reuse a project rename in a modal and an import, attach the operation with `Handler()` and register the action on the [resource](../resources/overview). For a button that only opens a dialog, keep the action in the page schema.

```go
import (
	"context"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"app/models"
)

type Project struct {
	ID      int64
	OwnerID int64
	Name    string
	Locked  bool
}

type RenameInput struct {
	Name string `json:"name"`
}

func renameProject(ctx context.Context, project *Project, input RenameInput) (*Project, error) {
	user := auth.User[models.User](ctx)
	if err := auth.Allow(user.ID == project.OwnerID && !project.Locked); err != nil {
		return nil, err
	}

	name := strings.TrimSpace(input.Name)
	if name == "" || utf8.RuneCountInString(name) > 80 || strings.EqualFold(name, "admin") {
		var invalid validation.Errors
		invalid.Add("name", "Choose another name.")

		return nil, &web.InputError{Fields: invalid}
	}
	project.Name = name

	return project, model.Save(ctx, project)
}

var rename = actions.NewAction("rename").
	Schema([]filament.Component{
		forms.NewTextInput("name").
			Required(true).
			MaxLength(80),
	}).
	Handler(renameProject)

var projects = filament.NewResource[Project]().
	ModifyQueryUsing(func(ctx context.Context, query *model.Builder[Project]) *model.Builder[Project] {
		return query.WhereEq("owner_id", auth.User[models.User](ctx).ID)
	}).
	Actions(rename)
```

Filament requires an authenticated caller and loads a fresh model through the [resource query](../resources/overview#restricting-records) on every call. Authorize the write and enforce application rules in the handler: list filters, read permissions, readable attributes and the button's `AuthorizeUsing()` don't authorize the write.

### Placing a shared action in a schema

Use `actions.Lookup()` to customize a copy. The action takes its record key from the saved [subject](../forms/subjects), the signed-in user from the request and its input from the validated modal form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func renameLink(projects filament.ResourceReader, project *filament.Subject) (*actions.Action, error) {
	rename, err := actions.Lookup(projects, "rename")
	if err != nil {
		return nil, err
	}

	return rename.Subject(project).
		Link().
		Modal(schemas.NewModal().
			Heading("Rename project")), nil
}
```

Omit `Subject()` if the surrounding schema already resolves the project. Give sibling copies different keys using `Key("quickRename")`.

You may replace `Schema()` on the copy or use `WithoutFillForm()` to remove the inherited initial values. For this rename, keep the `name` field.

If the handler needs no input, use `WithoutSchema().WithoutFillForm()` to remove the form and its initial values. Without a schema, Filament decodes an empty object as input, never the browser arguments.

Filament keeps the shared handler's result on the server. To map different inputs or [report an outcome](#reporting-the-outcome-of-an-action) based on the result, replace the copy's operation with `Action(filament.NewWriteMethod(...))` and call `Run()` inside your callback.

The browser receives the callback's return value. Use the returned model on the server and return only what the browser should receive, such as `return nil, err` for no data.

### Running an action without a page

Call `Run()` on the original typed handler with the resource or panel you registered it on. Another handler with the same name won't match.

For example, after validating an import row, call `project, err := rename.Run(ctx, projects, id, RenameInput{Name: row["display_name"]})`.

`Run()` returns the handler's result without running the modal schema, UI hooks, rate limit or UI transaction. In a job, supply the same [verified scope](../resources/overview#reading-records-outside-a-request) and use `ctx = auth.WithUser(ctx, &user)` with a trusted user.

Set `RequiresReadIdentifier(true)` on the definition before `Handler()` or `RecordHandler()`, not on a copy from `actions.Lookup()`. The button sends the [read identifier](../resources/api#rejecting-stale-records) from its saved subject automatically.

For a direct call, pass the original record's identifier to `rename.RunWithReadIdentifier(ctx, projects, id, input, record.ReadIdentifier)`. This checks the locked record in a transaction and returns the handler's native result. If `errors.Is(err, filament.ErrStaleRecord)`, ask the caller to review the updated record. Unlike `ProtectAgainstConflicts()`, this check doesn't merge drafts.

Direct calls don't run panel middleware or check [`CanAccessPanel()`](../panels/authentication). Enforce permissions that apply to every caller in the handler.

For a handler that needs a record but no input, use `RecordHandler()` and call `Run(ctx, projects, id)` or `RunWithReadIdentifier(ctx, projects, id, record.ReadIdentifier)`.

From a form's `SubmitUsing()` callback, map the submitted data in the same way and [map validation errors](#associating-errors-with-inputs) back to the form fields. For ordinary model edits, use [model persistence](../forms/persistence) instead.

### Running an action on selected records

Use `SelectRecords()` to choose records by key across pages, or `SelectAllRecords(ctx)` to select every matching record. Both methods accept the same list name and filters as [resource pagination](../resources/overview). Pass `filament.Except()` to leave specific keys out of `SelectAllRecords()`.

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Project struct {
	ID      int64
	OwnerID int64
	Status  string
}

var archive = actions.NewAction("archive").
	RecordHandler(func(ctx context.Context, project *Project) (*Project, error) {
		if err := auth.Allow(auth.User[models.User](ctx).ID == project.OwnerID); err != nil {
			return nil, err
		}
		project.Status = "archived"

		return project, model.Save(ctx, project)
	})

var projects = filament.NewResource[Project]().
	Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
	List(filament.NewRecordList().
		Filters([]filament.ListFilter{filters.NewTextFilter("status")})).
	Actions(archive)

func ArchiveProjects(ctx context.Context) ([]filament.BulkActionResult, error) {
	options := filament.ListOptions{Filters: map[string]any{"status": "open"}}
	selection, err := projects.SelectRecords(ctx, []int{1, 8}, options)
	if err != nil {
		return nil, err
	}

	return archive.RunBulk(ctx, projects, selection)
}
```

To archive all open projects except 3 and 5, use `projects.SelectAllRecords(ctx, options, filament.Except([]int{3, 5}))` instead.

The selection holds the permitted keys in memory for the current caller, panel, tenant and resource instance. Filament doesn't persist it across requests. Never rebuild it on refresh, since that could include new matches.

Filament identifies the caller by `auth.ID(ctx)`. If different user types share a resource, namespace their `AuthIdentifier()` values, for example `staff:7` and `customer:7`.

If your interface applies new filters, clear the selection. Pass the current `ListOptions` to `RunBulk()` to reject a mismatch before writing.

Filament rechecks the list, record access and any required read identifier before calling your handler for each key. Enforce the permission to archive in the handler. For an action defined with `Handler()`, pass shared input after the selection: `archive.RunBulk(ctx, projects, selection, input)`.

#### Continuing after a failure

Each record runs in its own transaction in string key order. Call `RunBulk()` outside a transaction. By default, processing continues after a rejection and stops on a failure or uncertain outcome. To continue after a known failure too, pass this option after the selection and any shared input:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.ContinueUsing(func(result filament.BulkActionResult) bool {
	return result.Status != "unknown"
})
```

Each result contains a string `Key` and a `Status`:

| Status | Meaning |
| --- | --- |
| `completed` | The handler returned normally and the transaction committed. |
| `rejected` | The record left the scope or failed an access, validation or freshness check. |
| `failed` | The handler returned `filament.ErrActionFailed` to signal a known failure and the transaction rolled back. |
| `unknown` | Filament couldn't confirm the outcome, for example after losing a response from another service. |
| `unattempted` | Processing stopped before reaching this record. |

Outside `RunBulk()`, an unhandled `filament.ErrActionFailed` causes a server error on a page or in the API. Use `ctx.Failure()` for page feedback without rolling back.

Stopping leaves earlier commits intact. A database rollback can't undo external effects. Check an unknown outcome before retrying.

#### Running one handler for the whole selection

Use `BulkHandler()` on a custom resource action to process up to 250 selected records in one database transaction. Filament passes the locked models to the handler once, as a slice:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

type Order struct {
	ID        int64
	ManagerID int64
	Status    string
}

func settleOrders(ctx context.Context, records []*Order) error {
	for _, order := range records {
		if order.Status != "paid" {
			return filament.ErrActionFailed
		}
		order.Status = "settled"
		if err := model.Save(ctx, order); err != nil {
			return err
		}
	}

	return nil
}

var settle = actions.NewAction("settle").
	AuthorizeUsing(func(ctx *filament.Context) error {
		order, err := ctx.Subject[Order]()
		if err != nil {
			return err
		}

		return auth.Allow(auth.User[models.User](ctx).ID == order.ManagerID)
	}).
	BulkHandler(settleOrders)

var orders = filament.NewResource[Order]().
	Actions(settle)

func settleSelected(ctx context.Context) ([]filament.BulkActionResult, error) {
	selection, err := orders.SelectRecords(ctx, []int64{1, 8})
	if err != nil {
		return nil, err
	}

	return settle.RunBulk(ctx, orders, selection)
}
```

For every record, Filament checks the registered action's `AuthorizeUsing()` permission, record access, selection rules and any configured freshness or [approval](approvals#approving-an-action-on-selected-records) requirements. If one record fails a check, every key is `rejected` and the handler doesn't run.

Return `filament.ErrActionFailed` to roll back the whole selection and mark every key `failed`. An uncertain outcome is `unknown` for every key.

For shared input, use `BulkHandlerWithInput()` with a third parameter for the typed input and pass it after the selection to `RunBulk()`. To keep a single-record handler, call `RecordHandler()` or `Handler()` before `BulkHandler()`; with `Handler()`, both callbacks take the same input type.

Call `RunBulk()` outside a transaction, without `ContinueUsing()`. Use `WithoutBulkHandler()` before registration to restore per-record processing.

### Retrying an action safely

If you lose the response to a refund, you can check its original result without issuing another refund. Add `filament.ActionReceiptsMigration()` to your application's `[]db.Migration` and run your migrations before enabling retries.

Use `Retryable(true)` on a resource action. Registration requires `AuthorizeResultUsing()` to check permission to read the result without side effects. Filament separately rechecks any [approval requirement](approvals) on each attempt and result lookup:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

type Order struct {
	ID             int64
	RefundAgentID  string
	ApprovedAmount int64
	Refunded       int64
}

type RefundInput struct {
	Amount int64 `json:"amount"`
}

func canRefund(ctx context.Context, order *Order, input *RefundInput) error {
	return auth.Allow(order != nil && order.RefundAgentID == auth.ID(ctx) &&
		order.ApprovedAmount > 0 && (input == nil || input.Amount == order.ApprovedAmount))
}

func recordRefund(ctx context.Context, order *Order, input RefundInput) (*Order, error) {
	if err := canRefund(ctx, order, &input); err != nil {
		return nil, err
	}
	order.Refunded = input.Amount

	return order, model.Save(ctx, order)
}

var refund = actions.NewAction("refund").
	Retryable(true).
	Handler(recordRefund).
	AuthorizeResultUsing(func(ctx context.Context, order *Order, request filament.ActionRequest[RefundInput]) error {
		return canRefund(ctx, order, request.Input)
	}).
	ResultDataUsing(func(result *Order) map[string]any {
		return map[string]any{"refunded": result.Refunded}
	})

var orders = filament.NewResource[Order]().
	Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")}).
	Actions(refund)
```

Keep authorization and application rules in the handler too. The guard receives the scoped record, original key (`request.Key`) and request ID (`request.ID`). If the record disappears, the guard must explicitly allow a `nil` record to return even the status.

For page and direct attempts, check the typed `request.Input`. For [API attempts](../resources/api#retrying-an-action-safely), check the unvalidated `request.APIInput` using public field names. Both are `nil` on result reads.

Put correctable checks in the form or guard, before Filament claims the request ID. Once the handler starts, even validation and authorization errors leave the outcome `unknown`.

On page actions, Filament saves and replays `ErrHalt` and `ErrCancel` only from `Before()`. Returning either from the handler or `After()` leaves the outcome `unknown` because an external effect may already have occurred.

`ResultDataUsing()` selects the original values to save. For record actions, Filament returns only declared resource attributes the caller can still read. For actions without a record, the guard authorizes the entire projection. Omit `ResultDataUsing()` to save just the outcome.

### Checking the original result

Generate a unique request ID **before** sending the request. Call `refund.Attempt(ctx, orders, id, input, requestID)` outside a transaction with the same ID, target and input to retry, or `refund.Result(ctx, orders, requestID)` to check without starting a write.

To [reject stale records](../resources/api#rejecting-stale-records), call `refund.AttemptWithReadIdentifier(ctx, orders, id, input, requestID, record.ReadIdentifier)`. Keep the original identifier on every retry. Filament checks freshness only on the first attempt, so the write itself won't invalidate the retry.

Use the same signed-in user, panel context and [verified tenant](../resources/overview#reading-records-outside-a-request). Calls without a panel context have a separate scope, even if only one panel registers the resource. Use a new ID for a different action, target or input. `Run()` doesn't deduplicate requests.

Filament distinguishes users by the model table configured through `CanAccessPanel()` or `Login()` and tenants by their model table. Without a typed panel context, Laravel Go exposes only the user ID. Make `AuthIdentifier()` unique across user types in that scope and across types sharing a table.

To stop accepting retries while keeping existing receipts readable, set `Retryable(false)` and keep `AuthorizeResultUsing()`.

The browser checks the receipt after losing a response and never automatically repeats the write. Receipts don't expire. Deleting one allows the same request to run again.

Keep user and tenant table names, their identifiers and the panel ID stable across deployments. Changing them can make an old request look new. If you must change them, migrate the receipt identities and request keys before allowing retries.

### Preventing duplicate external effects

Only opt in if your external service also prevents duplicates. Inside the handler, save `filament.ActionReceiptID(ctx)` in trusted, durable storage **before** delivery and send it as the provider's idempotency key. This server-issued reference is separate from `ActionReceipt.ID`, which returns the caller's request ID.

An `unknown` outcome can mean the first request is still running or the provider didn't respond. After verifying the result, use the server-issued ID and confirmation reference from trusted server code:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

func confirmRefund(ctx context.Context, receiptID, reference string, amount int64) (bool, error) {
	return filament.ResolveActionReceipt(ctx, receiptID, "success", reference, map[string]any{"refunded": amount})
}
```

`ResolveActionReceipt()` accepts `success`, `failure` or `partialSuccess` and returns `false` if the receipt is no longer unknown.

### Registering an action without a record

Use `ContextHandler()` when the operation takes only the caller's context. You may register it on a panel or resource. For example, pass your application's `syncCatalogue` function, which authorizes the caller and returns the number of items it synced:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

func syncProducts(ctx context.Context, syncCatalogue func(context.Context) (int, error)) (int, error) {
	sync := actions.NewAction("sync").
		ContextHandler(syncCatalogue)
	panel := filament.NewPanel("staff").
		Actions(sync)

	return sync.Run(ctx, panel)
}
```

For an operation that accepts input but no record, use `InputHandler()` and call `Run(ctx, panel, input)`.

`Actions()` replaces the named actions. Use unique, nonblank names and register the original handler on each panel or resource, not a copy from `actions.Lookup()`. To [expose a record action over HTTP](../resources/api#exposing-a-record-action), call `API(true)` on both the resource and the action.

For a panel action, look up the button on the panel that serves the page. A button from another panel can't run the shared handler here.

To build the list separately, collect the actions in a `[]filament.RegisteredAction` slice and pass it to `panel.Actions(registered...)` or `projects.Actions(registered...)`.

## Starting background work

Use `filament.AcceptAction(ctx)` inside a registered resource handler to return a receipt while a Laravel Go job finishes the work. Run the [action receipt migration](#retrying-an-action-safely), register your job in `laravel.Options.Jobs`, configure an asynchronous queue connection and start a worker. Bulk actions can't accept work, so `RunBulk()` reports a record whose handler calls `AcceptAction()` as `unknown`.

```go
import (
	"context"

	"app/models"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/auth"
	"go.laravel.com/queue"
)

func startProjectSync(ctx context.Context, project *models.Project) (filament.ActionReceipt, error) {
	if err := auth.Allow(auth.User[models.User](ctx).IsAdmin); err != nil {
		return filament.ActionReceipt{}, err
	}

	receipt, err := filament.AcceptAction(ctx)
	if err != nil {
		return receipt, err
	}
	_, err = queue.Dispatch(ctx, SyncProject{ReceiptID: receipt.ID})

	return receipt, err
}

var syncProject = actions.NewAction("sync").
	RecordHandler(startProjectSync).
	AuthorizeResultUsing(func(ctx context.Context, project *models.Project, _ filament.ActionRequest[struct{}]) error {
		return auth.Allow(project != nil && auth.User[models.User](ctx).IsAdmin)
	})
```

A popup says the work was accepted, instead of running success notifications or redirects. **Check status** reads the receipt without submitting the action again and shows the outcome in a popup. `queue.Dispatch()` uses the handler's context to defer dispatch until the outer transaction commits. Accepting work doesn't enable retries.

### Reporting the result from a job

Call `AcceptedActionIdentity()` with the job's receipt ID. It returns `nil, nil` once the work is no longer accepted. Reload the requester and check their current access before processing records. This example serves the `staff` panel without tenancy. For a tenant-aware panel, verify membership and scope the project lookup to `TenantType` and `TenantID`.

```go
import (
	"context"

	"app/models"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"
)

type SyncProject struct{ ReceiptID string }

func (job SyncProject) Handle(ctx context.Context) error {
	identity, err := filament.AcceptedActionIdentity(ctx, job.ReceiptID)
	if err != nil || identity == nil {
		return err
	}
	if identity.Panel != "staff" || identity.TenantID != "" ||
		identity.RequesterType != "users" || identity.Target == "" {
		_, err = filament.FailActionReceipt(ctx, job.ReceiptID, nil)

		return err
	}
	user, err := model.Find[models.User](ctx, identity.RequesterID)
	if err != nil || !user.IsAdmin {
		_, err = filament.FailActionReceipt(ctx, job.ReceiptID, nil)

		return err
	}
	project, err := model.Find[models.Project](ctx, identity.Target)
	if err != nil {
		_, err = filament.FailActionReceipt(ctx, job.ReceiptID, nil)

		return err
	}

	// Synchronize the project here.

	_, err = filament.CompleteActionReceipt(ctx, job.ReceiptID, map[string]any{"name": project.Name})

	return err
}

func (job SyncProject) Failed(ctx context.Context, _ error) error {
	_, err := filament.MarkActionReceiptUnknown(ctx, job.ReceiptID)

	return err
}
```

Use `PartialSuccessActionReceipt()` when some work committed and some failed. Pass a map of result values, or `nil` for the outcome alone. For large imports, store counts and a reference to a private report instead of every row. Check access again before serving the file.

Only the first update to an accepted receipt returns `true`, which protects the result but not the job's side effects. Don't repeat uncertain work unless the operation itself is safe to retry. If you record history, identify the process separately from the person who requested the work.

To tell the requester when the work finishes, [send a database notification](../notifications/database-notifications#sending-notifications-from-a-background-job) after an update returns `true`.

### Checking background work

Page actions return `outcome: "accepted"`, `requestId` and `result: null`. The built-in **Check status** button calls `actionResult` with that `requestId` without resubmitting the action.

From Go, keep the ID returned by `syncProject.Run(ctx, projects, projectID)`. For a [retryable action](#retrying-an-action-safely), call `syncProject.Attempt(ctx, projects, projectID, requestID)` instead. Repeating the same request doesn't dispatch a second job. The caller keeps its original request ID, while the job receives the server-issued ID from `AcceptAction()`.

Call `syncProject.Result(ctx, projects, requestID)` in the original requester's scope. Each read checks `AuthorizeResultUsing()` and current attribute access. [API callers](../resources/api#checking-background-work) can check the same receipt over HTTP.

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
