---
title: Checkbox column
---

## Introduction

A checkbox column saves a boolean attribute as soon as you check or uncheck it. Filament refreshes just that row, keeping your page, sort order and filters:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewCheckboxColumn("approved")
```

Resource tables check the resource's edit permission for each record. On a [standalone query](overview#displaying-records-from-a-query), use `Authorize()` to restrict changes.

## Authorizing updates

Use `Authorize()` to require additional permission. Filament disables the checkbox when access is denied and checks again before saving:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Report struct {
	ID        int64
	ManagerID string
	Approved  bool
	Locked    bool
}

tables.NewCheckboxColumn("approved").
	Authorize(func(ctx *filament.Context) error {
		report, err := ctx.Subject[Report]()
		if err != nil {
			return err
		}

		return auth.Allow(report.ManagerID != "" && report.ManagerID == auth.ID(ctx))
	}).
	Disabled(func(ctx *filament.Context) (bool, error) {
		report, err := ctx.Subject[Report]()
		return err == nil && report.Locked, err
	})
```

`Authorize()` also accepts a `bool` or a `func(*filament.Context) (bool, error)`. `WithoutAuthorize()` removes only the column's own check.

<DynamicSetting language="go" methods="Disabled()" expressions="server" />

If the panel scopes the model to a tenant, a resource that shares its records across tenants still only allows edits within the current tenant.

## Building a column from an attribute

`NewCheckboxColumnFromAttribute()` keeps the [attribute's](../resources/attributes#building-components-from-attributes) view and update checks, label, sorting and validation rules. A column made with the name alone doesn't inherit the case's checks:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Report struct {
	ID     int64
	Locked bool
}

type ReportAttribute string

const ReportApproved ReportAttribute = "approved"

func (attribute ReportAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(attribute)).
		Label("Manager approval").
		AuthorizeUpdate(func(ctx *filament.Context) error {
			report, err := ctx.Subject[Report]()
			if err != nil {
				return err
			}

			return auth.Allow(report == nil || !report.Locked)
		})
}

tables.NewCheckboxColumnFromAttribute(ReportApproved)
```

## Validating changes

`Rules()` adds [form validation rules](../forms/validation) to the checkbox's boolean validation and any attribute rules. If validation fails, the checkbox returns to its previous value and shows the error:

```go
import (
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

tables.NewCheckboxColumn("approved").
	Rules([]validation.Rule{rule.Accepted}).
	ValidationAttribute("manager approval").
	ValidationMessages(map[string]string{"accepted": "You can't revoke :attribute."})
```

<DynamicSetting language="go" methods="Rules()" expressions="none" />
<DynamicSetting language="go" methods="ValidationAttribute() ValidationMessages()" expressions="server" />

`WithoutValidationAttribute()` restores the column label.

## Customizing how the value is saved

Use `UpdateStateUsing()` to replace the default write. For a calculated value, a relationship, [custom records](overview#supplying-your-own-records) or a query on an explicit connection, provide this callback to enable editing and authorize any related writes yourself:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type Report struct {
	ID       int64
	Approved bool
}

tables.NewCheckboxColumn("approved").
	UpdateStateUsing(func(ctx *filament.Context, state bool) error {
		report, err := ctx.Subject[Report]()
		if err != nil {
			return err
		}

		return model.Update(ctx, report, db.Values{"approved": state})
	})
```

`ctx.Subject[Report]()` returns the current model, or use `ctx.Subject[filament.Record]()` for custom records. Save the change in your data source so the refreshed row shows it, or return a `*web.InputError` to reject the change with a message.

## Running code before and after saving

`BeforeStateUpdated()` runs after validation, before the save. `AfterStateUpdated()` runs only after a successful save:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func ApprovalColumn(audit, notify func(*filament.Context, bool) error) *tables.CheckboxColumn {
	return tables.NewCheckboxColumn("approved").
		BeforeStateUpdated(audit).
		AfterStateUpdated(notify)
}
```

Each hook receives the new boolean value. Use `WithoutBeforeStateUpdated()` or `WithoutAfterStateUpdated()` to remove a hook, or `WithoutUpdateStateUsing()` to restore the default save.

## Adding a tooltip and HTML attributes

Use `Tooltip()` to show a hint, `ExtraAttributes()` for the outer element and `ExtraInputAttributes()` for the checkbox itself:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewCheckboxColumn("approved").
	Tooltip("Approve this report").
	ExtraAttributes(map[string]string{"class": "approval"}).
	ExtraInputAttributes(map[string]string{"data-test": "approve-report"})
```

<DynamicSetting language="go" methods="Tooltip() ExtraAttributes() ExtraInputAttributes() MergeExtraAttributes() MergeExtraInputAttributes()" expressions="none" />

In these callbacks, `ctx.ColumnState()` returns the checkbox's boolean value. `WithoutTooltip()` removes the hint. Use `MergeExtraAttributes()` or `MergeExtraInputAttributes()` to add to earlier attributes instead of replacing them.
