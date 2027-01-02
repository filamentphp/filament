---
title: Select column
---

## Introduction

A select column saves the chosen option as soon as you change it. Filament refreshes just that row, keeping your page, sort order and filters:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"pending", "Pending"},
		{"closed", "Closed"},
	})
```

Resource tables check the resource's edit permission for each record. On a [standalone query](overview#displaying-records-from-a-query), use `Authorize()` to restrict changes. The column accepts only an option the user may currently choose, including when the browser sends another value.

The column takes the same options as a [select field](../forms/select): value and label pairs, `forms.SelectOption` values or groups of options. Filament loads the options of a callback once for the whole column, unless you turn [remembering options](#remembering-options) off.

<DynamicSetting language="go" methods="Options()" expressions="none" />

## Enabling the JavaScript select

The column uses the browser's native select. You may use the JavaScript select instead:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"pending", "Pending"},
		{"closed", "Closed"},
	}).
	Native(false)
```

<DynamicSetting language="go" methods="Native()" expressions="none" />

## Searching options

You may let users filter the options by typing, using `SearchableOptions()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("assignee_id").
	Label("Assignee").
	Options([][2]string{
		{"1", "Ada Lovelace"},
		{"2", "Alan Turing"},
	}).
	SearchableOptions(true)
```

Search matches option labels, ignoring case and accents. Use `SearchOptionValues(true)` to match option values too, or `SearchOptionLabels(false)` to match only values.

<DynamicSetting language="go" methods="SearchableOptions() SearchOptionLabels() SearchOptionValues()" expressions="none" />

### Returning custom search results

To search a database instead of filtering options in the browser, accept `search *string` in your `Options()` callback, and use `GetOptionLabelsUsing()` to look up the chosen options:

```go
import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"

	"app/models"
)

func userOptions(users []models.User) []forms.SelectOption {
	options := make([]forms.SelectOption, 0, len(users))

	for _, user := range users {
		options = append(options, forms.NewSelectOption(strconv.FormatInt(user.ID, 10), user.Name))
	}

	return options
}

tables.NewSelectColumn("assignee_id").
	SearchableOptions(true).
	Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
		query := model.Query[models.User]().OrderBy("name").Limit(50)
		if search != nil {
			query = query.Where("name", "like", "%"+*search+"%")
		}
		users, err := query.Get(ctx)

		return userOptions(users), err
	}).
	GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
		users, err := model.Query[models.User]().
			WhereIn("id", values).
			Get(ctx)

		return userOptions(users), err
	})
```

Filament rejects a value whose option `GetOptionLabelsUsing()` doesn't return, so return only the options the user may choose. The callbacks can read the row's record with `ctx.Subject`. [Paginating options](../forms/select#paginating-options) works as it does for the select field.

### Customizing the search messages

Use `NoOptionsMessage()`, `NoOptionsSearchResultsMessage()`, `OptionsSearchPrompt()` and `OptionsSearchingMessage()` to change the messages the JavaScript select shows:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("assignee_id").
	NoOptionsSearchResultsMessage("No agents found.").
	OptionsSearchPrompt("Search agents by name").
	OptionsSearchingMessage("Searching agents…")
```

<DynamicSetting language="go" methods="NoOptionsMessage() NoOptionsSearchResultsMessage() OptionsSearchPrompt() OptionsSearchingMessage()" expressions="none" />

### Tweaking the search debounce

Filament waits one second after the user stops typing before it searches the server. You can change this using `OptionsSearchDebounce()`:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewSelectColumn("assignee_id").
	OptionsSearchDebounce(500 * time.Millisecond)
```

## Integrating with a model relationship

Use `OptionsRelationship()` to get options from a `belongs_to` relationship on each record. Pass the row and related model types, the relationship field name and the column to use as the option label:

```go
import (
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Agent struct {
	ID        int64
	Name      string
	Available bool
}

type Ticket struct {
	ID         int64
	AssigneeID *int64
	Assignee   *Agent `model:"belongs_to"`
}

tables.NewSelectColumn("assignee_id").
	OptionsRelationship[Ticket, Agent]("Assignee", "name").
	SearchableOptions(true)
```

Users may choose any record in the relationship query unless you [restrict the options](#restricting-which-records-users-may-choose). Filament loads the options a page at a time when the user opens the select, and looks up the chosen record again when saving.

### Restricting which records users may choose

Use `AuthorizeOptionUsing()` to decide which related records each user may choose. Return `nil` to allow the `record` or an `*auth.Denial` to exclude it. Filament leaves out other records when listing options and rejects them when saving:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Agent struct {
	ID        int64
	Name      string
	Available bool
}

type Ticket struct {
	ID         int64
	AssigneeID *int64
	Assignee   *Agent `model:"belongs_to"`
}

tables.NewSelectColumn("assignee_id").
	OptionsRelationship[Ticket, Agent]("Assignee", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *Agent) error {
		return auth.Allow(record.Available)
	})
```

Use `ctx.Subject[Ticket]()` to read the row's record in the callback. Use `WithoutAuthorizeOptionUsing()` to remove the restriction.

### Searching relationship options across multiple columns

Pass a slice of columns to `SearchableOptions()` to search them instead of the title column:

```go
import (
	"github.com/filamentphp/filament-laravel-go/tables"

	"app/models"
)

tables.NewSelectColumn("author_id").
	OptionsRelationship[models.Post, models.User]("Author", "name").
	SearchableOptions([]string{"name", "email"})
```

Search ignores case by default. Use `ForceOptionsSearchCaseInsensitive(false)` to compare text exactly as your database does.

### Preloading relationship options

A searchable relationship select waits for the user to type. Use `PreloadOptions(true)` to show the first page of options as soon as the user opens it:

```go
import (
	"github.com/filamentphp/filament-laravel-go/tables"

	"app/models"
)

tables.NewSelectColumn("author_id").
	OptionsRelationship[models.Post, models.User]("Author", "name").
	SearchableOptions(true).
	PreloadOptions(true)
```

### Customizing the relationship query

Use `OptionsRelationshipModifyQueryUsing()` to filter or order the options. It receives the scoped query and the search text, which is `nil` outside a search:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"

	"app/models"
)

tables.NewSelectColumn("author_id").
	OptionsRelationship[models.Post, models.User]("Author", "name").
	OptionsRelationshipModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.User], search *string) *model.Builder[models.User] {
		return query.WhereNotNull("email_verified_at")
	})
```

### Customizing the relationship option labels

Use `GetOptionLabelFromRecordUsing()` to build each option's label from its model. If you don't need a title column, use `OptionsRelationshipWithoutTitle()` with this callback:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"

	"app/models"
)

tables.NewSelectColumn("author_id").
	OptionsRelationshipWithoutTitle[models.Post, models.User]("Author").
	GetOptionLabelFromRecordUsing(func(ctx *filament.Context, record *models.User) (string, error) {
		return fmt.Sprintf("%s (%s)", record.Name, record.Email), nil
	}).
	SearchableOptions([]string{"name", "email"})
```

`WithoutGetOptionLabelFromRecordUsing()` restores the title column as the label.

## Remembering options

Filament runs an `Options()` callback once for the whole column and reuses its options for every row. If your callback reads the row's record or the cell's own value, use `RememberOptions(false)` to run it for each row:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Ticket struct {
	ID        int64
	Status    string
	Escalated bool
}

tables.NewSelectColumn("status").
	Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
		ticket, err := ctx.Subject[Ticket]()
		if err != nil || !ticket.Escalated {
			return []forms.SelectOption{forms.NewSelectOption("open", "Open")}, err
		}

		return []forms.SelectOption{forms.NewSelectOption("open", "Open"), forms.NewSelectOption("urgent", "Urgent")}, nil
	}).
	RememberOptions(false)
```

A callback that searches the server loads its starting options once and runs again for each search. The rows' chosen labels load together, with one `GetOptionLabelsUsing()` call or relationship query for the page. If the label callback, or a relationship's `AuthorizeOptionUsing()`, `GetOptionLabelFromRecordUsing()` or `OptionsRelationshipModifyQueryUsing()`, reads the row's record, use `RememberOptions(false)` so the labels load for each row.

## Disabling specific options

Use `DisableOptionWhen()` to disable options. The column rejects a disabled option on save:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type Ticket struct {
	ID           int64
	HasOpenTasks bool
}

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"pending", "Pending"},
		{"closed", "Closed"},
	}).
	DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		ticket, err := ctx.Subject[Ticket]()

		return err == nil && value == "closed" && ticket.HasOpenTasks, err
	})
```

## Disabling placeholder selection

You can prevent users from returning the select to nothing chosen using `SelectablePlaceholder(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"pending", "Pending"},
		{"closed", "Closed"},
	}).
	SelectablePlaceholder(false)
```

Use `Placeholder()` to change the text shown when nothing is chosen.

<DynamicSetting language="go" methods="SelectablePlaceholder() Placeholder()" expressions="none" />

## Wrap or truncate option labels

In the JavaScript select, long option labels wrap by default. You may truncate them instead:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("assignee_id").
	Native(false).
	WrapOptionLabels(false)
```

## Limiting the number of options

The JavaScript select shows at most 50 matching options, or loads 50 per page. You can change this using `OptionsLimit()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("assignee_id").
	SearchableOptions(true).
	OptionsLimit(20)
```

## Authorizing updates

Use `Authorize()` to require additional permission. Filament disables the select when access is denied and checks again before saving:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Ticket struct {
	ID     int64
	Status string
	TeamID string
	Locked bool
}

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"closed", "Closed"},
	}).
	Authorize(func(ctx *filament.Context) error {
		ticket, err := ctx.Subject[Ticket]()
		if err != nil {
			return err
		}

		return auth.Allow(ticket.TeamID != "" && ticket.TeamID == auth.ID(ctx))
	}).
	Disabled(func(ctx *filament.Context) (bool, error) {
		ticket, err := ctx.Subject[Ticket]()
		return err == nil && ticket.Locked, err
	})
```

`Authorize()` also accepts a `bool` or a `func(*filament.Context) (bool, error)`. `WithoutAuthorize()` removes only the column's own check.

<DynamicSetting language="go" methods="Disabled()" expressions="server" />

## Building a column from an attribute

`NewSelectColumnFromAttribute()` keeps the [attribute's](../resources/attributes#building-components-from-attributes) view and update checks, label, sorting, options and validation rules. Filament disables the select for records the user may not update. Calling `Options()` on the column replaces the attribute's options:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
)

type Ticket struct {
	ID     int64
	Status string
	Locked bool
}

type TicketAttribute string

const TicketStatus TicketAttribute = "status"

func (attribute TicketAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(attribute)).
		Label("Ticket status").
		Options([][2]string{{"open", "Open"}, {"pending", "Pending"}, {"closed", "Closed"}}).
		AuthorizeUpdate(func(ctx *filament.Context) error {
			ticket, err := ctx.Subject[Ticket]()
			if err != nil {
				return err
			}

			return auth.Allow(ticket == nil || !ticket.Locked)
		})
}

tables.NewSelectColumnFromAttribute(TicketStatus)
```

When the attribute's options depend on other fields with `DependsOn()`, the column reads those fields from the record, and the options callback reads them with `ctx.Get()`. Options load once for each combination of those values.

## Validating changes

Use `Rules()` to add [form validation rules](../forms/validation). If validation fails, the select returns to its previous value and shows the error:

```go
import (
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"closed", "Closed"},
	}).
	Rules([]validation.Rule{rule.Required}).
	ValidationAttribute("ticket status")
```

<DynamicSetting language="go" methods="Rules()" expressions="none" />
<DynamicSetting language="go" methods="ValidationAttribute() ValidationMessages()" expressions="server" />

## Customizing how the value is saved

Use `UpdateStateUsing()` to replace the default write, for example for [custom records](overview#supplying-your-own-records). The state is the chosen option's value, the related record's key with a relationship, or `nil` when nothing is chosen:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"closed", "Closed"},
	}).
	UpdateStateUsing(func(ctx *filament.Context, state any) error {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return err
		}
		record.Attributes["status"] = state

		return nil
	})
```

Save the change in your data source so the refreshed row shows it, or return a `*web.InputError` to reject the change with a message.

## Running code before and after saving

`BeforeStateUpdated()` runs after validation, before the save. `AfterStateUpdated()` runs only after a successful save:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func StatusColumn(audit, notify func(*filament.Context, any) error) *tables.SelectColumn {
	return tables.NewSelectColumn("status").
		Options([][2]string{
			{"open", "Open"},
			{"closed", "Closed"},
		}).
		BeforeStateUpdated(audit).
		AfterStateUpdated(notify)
}
```

Use `WithoutBeforeStateUpdated()` or `WithoutAfterStateUpdated()` to remove a hook, or `WithoutUpdateStateUsing()` to restore the default save.

## Adding a tooltip and HTML attributes

Use `Tooltip()` for help text, `ExtraAttributes()` for the wrapper and `ExtraInputAttributes()` for the select:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewSelectColumn("status").
	Options([][2]string{
		{"open", "Open"},
		{"closed", "Closed"},
	}).
	Tooltip("Change the ticket status").
	ExtraInputAttributes(map[string]string{"data-test": "status"})
```

<DynamicSetting language="go" methods="Tooltip() ExtraAttributes() ExtraInputAttributes() MergeExtraAttributes() MergeExtraInputAttributes()" expressions="none" />
