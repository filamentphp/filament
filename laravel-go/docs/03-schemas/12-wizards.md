---
title: Wizards
---

## Introduction

Use a `Wizard` to divide a [form](../forms/overview) into steps. **Next** validates the current step without saving it. **Previous** lets you go back without validating or clearing your changes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

forms.NewForm("order").
	Schema(filament.NewSchema(
		schemas.NewWizard([]*schemas.Step{
			schemas.NewStep("Order").
				Schema(filament.NewSchema(
					forms.NewTextInput("reference").
						Required(true),
				)),
			schemas.NewStep("Delivery").
				Schema(filament.NewSchema(
					forms.NewTextInput("address").
						Required(true),
				)),
			schemas.NewStep("Billing").
				Schema(filament.NewSchema(
					forms.NewTextInput("billing_email").
						Email().
						Required(true),
				)),
		}),
	))
```

Use a regular form, since [direct submission](../panels/pages#submitting-a-form-directly) disables the **Next** action. Pressing Enter in a text field activates **Next** or the last step's submit button.

Submitting validates all steps together. [Authorize the write](../security/authorizing-users) in your submit handler.

For an [action modal](#rendering-a-wizard-in-a-modal) or a [create or edit page](#using-a-wizard-to-create-a-record), use `Steps()` on the action instead.

## Rendering a submit button on the last step

Pass a [submit action](../actions/overview) to `SubmitAction()` to show it on the last step instead of below the form. Use `CancelAction()` to display an action on the first step:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewWizard([]*schemas.Step{
	schemas.NewStep("Order").
		Schema(filament.NewSchema(forms.NewTextInput("reference"))),
	schemas.NewStep("Delivery").
		Schema(filament.NewSchema(forms.NewTextInput("address"))),
}).
	CancelAction(actions.NewAction("cancel").
		URL("/admin/orders")).
	SubmitAction(actions.NewAction("placeOrder").
		Label("Place order").
		Submit())
```

By default, the form's submit button is available on every step. Both methods also accept text, `filament.HTMLString`, a slice of components or a schema. Text alone replaces the button without providing a way to submit. Use `WithoutSubmitAction()` or `WithoutCancelAction()` to remove the content.

## Setting a step icon

Use `Icon()` to replace the step number with an [icon](primes#showing-an-icon):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStep("Order").
	Icon(filament.HeroiconShoppingBag)
```

<DynamicSetting language="go" methods="Icon()" expressions="browser" />

## Customizing the icon for completed steps

Use `CompletedIcon()` to replace the check mark on a completed step:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStep("Order").
	CompletedIcon(filament.HeroiconHandThumbUp)
```

<DynamicSetting language="go" methods="CompletedIcon()" expressions="browser" />

## Adding descriptions to steps

Use `Description()` to display a short description below a step's label:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewStep("Order").
	Description("Review your basket")
```

You may change a step's label with `Label()` or hide it visually with `HiddenLabel(true)`.

<DynamicSetting language="go" methods="Description() Label() HiddenLabel()" expressions="browser" />

## Setting the default active step

Use `StartOnStep()` to choose the initial step, counting visible steps from 1:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewWizard([]*schemas.Step{
	schemas.NewStep("Order"),
	schemas.NewStep("Delivery"),
}).
	StartOnStep(2)
```

<DynamicSetting language="go" methods="StartOnStep()" expressions="browser" />

## Allowing steps to be skipped

Use `Skippable(true)` to allow users to jump to any step. **Next** also skips step validation and its hooks. Submitting still validates the entire form.

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewWizard([]*schemas.Step{
	schemas.NewStep("Order"),
	schemas.NewStep("Delivery"),
}).
	Skippable(true)
```

<DynamicSetting language="go" methods="Skippable()" expressions="browser" />

## Persisting the current step in the URL's query string

Use `PersistStepInQueryString()` to remember the current step in the `step` query parameter. Use `PersistStepInQueryStringKey()` to choose a different parameter for each wizard on a page:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewWizard([]*schemas.Step{
	schemas.NewStep("Order").
		Key("order"),
	schemas.NewStep("Delivery").
		Key("delivery"),
}).
	Key("checkout").
	PersistStepInQueryStringKey("stage")
```

Only the [absolute step key](overview#setting-component-keys) is stored, not the form values. Give steps explicit keys if their labels repeat or may change. Use `WithoutStepInQueryString()` to turn persistence off.

<DynamicSetting language="go" methods="PersistStepInQueryStringKey()" expressions="browser" />

## Step lifecycle hooks

Use `BeforeValidation()` to run code just before **Next** validates a step. `AfterValidation()` runs only when the step passes:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStep("Order").
	Schema(filament.NewSchema(
		forms.NewTextInput("reference").
			Required(true),
	)).
	BeforeValidation(func(ctx *filament.Context) error {
		ctx.Set("reference", strings.TrimSpace(ctx.String("reference")))

		return nil
	}).
	AfterValidation(func(ctx *filament.Context) error {
		ctx.Set("reference", strings.ToUpper(ctx.String("reference")))

		return nil
	})
```

Use `WithoutBeforeValidation()` and `WithoutAfterValidation()` to remove the hooks. Put rules that must also run on submission on the fields themselves.

Before validating the step, Filament converts values set by `BeforeValidation()`, restores protected values and fills defaults for new fields.

You may also [validate part of a form from a custom writing method](custom-components#validating-part-of-a-form).

### Preventing the next step from being loaded

Return `filament.ErrHalt` from either step hook to stay on the current step:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStep("Order").
	AfterValidation(func(ctx *filament.Context) error {
		if ctx.String("status") == "paused" {
			return filament.ErrHalt
		}

		return nil
	})
```

## Using grid columns within a step

Use `Columns()` to customize the [grid](layouts#grid-system) inside a step:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStep("Delivery").
	Columns(2).
	Schema(filament.NewSchema(
		forms.NewTextInput("city"),
		forms.NewTextInput("postcode"),
	))
```

## Customizing the wizard header

Use `Label()` to name the list of steps, `HiddenHeader(true)` to hide it or `Contained(false)` to remove the surrounding card:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewWizard([]*schemas.Step{
	schemas.NewStep("Order"),
	schemas.NewStep("Delivery"),
}).
	Label("Checkout").
	Contained(false)
```

<DynamicSetting language="go" methods="Label() HiddenHeader() Contained()" expressions="browser" />

## Customizing the wizard action objects

Use `NextAction()` and `PreviousAction()` to customize the [actions](../actions/overview) that move between steps:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewWizard([]*schemas.Step{
	schemas.NewStep("Order"),
	schemas.NewStep("Delivery"),
}).
	NextAction(func(action *actions.Action) *actions.Action {
		return action.Label("Continue to delivery")
	}).
	PreviousAction(func(action *actions.Action) *actions.Action {
		return action.Label("Back to order")
	})
```

To read the current draft, pass `func(ctx *filament.Context, action *actions.Action) (*actions.Action, error)`. Use `WithoutNextAction()` or `WithoutPreviousAction()` to restore the defaults.

## Changing the steps dynamically

`NewWizard()` and `Steps()` accept a callback that returns the steps for the current draft. Use `Visible()` on a step to [show it conditionally](overview#hiding-components) without rebuilding the list:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewWizard(func(ctx *filament.Context) ([]*schemas.Step, error) {
	steps := []*schemas.Step{
		schemas.NewStep("Order").
			Schema(filament.NewSchema(
				forms.NewToggle("delivery").
					Live(true),
			)),
	}

	if ctx.Get("delivery") == true {
		steps = append(steps, schemas.NewStep("Delivery").
			Schema(filament.NewSchema(
				forms.NewTextInput("address").
					Required(true),
			)))
	}

	steps = append(steps, schemas.NewStep("Billing").
		Schema(filament.NewSchema(forms.NewTextInput("billing_email"))))

	return steps, nil
})
```

## Lazy loading step content

Pass a [lazy-loaded schema](overview#lazy-loading-a-child-schema) to `Schema()` to delay rendering the step content until the user reaches it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewStep("Delivery").
	Key("delivery").
	Schema(filament.NewSchema(forms.NewTextInput("address")).
		LazyLoaded(true))
```

## Rendering a wizard in a modal

Use `Steps()` instead of `Schema()` on a [writing action](../actions/modals). The modal supplies the cancel and submit actions, and shows the submit action only on the last step:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewAction("invite").
	Steps([]*schemas.Step{
		schemas.NewStep("Contact").
			Schema(filament.NewSchema(
				forms.NewTextInput("email").
					Email().
					Required(true),
			)),
		schemas.NewStep("Access").
			Schema(filament.NewSchema(
				forms.NewTextInput("role").
					Required(true),
			)),
	}).
	ModifyWizardUsing(func(wizard *schemas.Wizard) {
		wizard.Label("Invitation")
	}).
	Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
		// Check permission to assign data["role"] before inviting data["email"].
		return nil, nil
	}))
```

Use `WithoutModifyWizardUsing()` to remove the customization. Calling `Schema()` after `Steps()` replaces the wizard.

<DynamicSetting language="go" methods="StartOnStep() SkippableSteps()" expressions="browser" />

Callbacks for `Steps()`, `StartOnStep()` and `SkippableSteps()` take `ctx *filament.Context` and read the action form's draft, not the form that opened the modal.

## Using a wizard to create a record

Set `Steps()` on the resource's [create action](../actions/create). Register a [create page](../resources/creating-records) to open the wizard on its own page instead of in a modal:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func Projects() *filament.Resource[models.Project] {
	create := actions.NewCreateAction().
		Steps([]*schemas.Step{
			schemas.NewStep("Project").
				Schema(filament.NewSchema(
					forms.NewTextInput("name").
						Required(true),
				)),
			schemas.NewStep("Publishing").
				Schema(filament.NewSchema(
					forms.NewTextInput("status").
						Default("draft"),
				)),
		})

	return filament.NewResource[models.Project]().
		Actions(create).
		Pages(map[string]*filament.Page{
			"create": filament.NewCreateRecord("/create"),
		})
}
```

To create only one record when the same submission arrives twice, make the create action [retryable](../resources/creating-records#retrying-a-submission-safely).

You may also use `Steps()` on an [edit action](../actions/edit). The modal and [full-page edit form](../actions/edit#displaying-the-form-on-a-page) both load the record into the wizard.
