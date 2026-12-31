---
title: Checkbox list
---

## Introduction

A checkbox list lets the user choose several options from a list. Pass the values and their labels to `Options()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	})
```

<DynamicSetting language="go" methods="Options()" expressions="browser" />

The form submits a list of the checked options' values, or an empty list when nothing is checked. Option values must be nonempty strings once converted to text. You may also pass `[]forms.SelectOption`, including an [expression](select#changing-the-options-in-the-browser). Checkbox list options cannot be grouped.

## Using typed values

As with [select fields](select#using-typed-values), use `forms.NewSelectOption()` in a fixed list or callback to submit integers, booleans or values of named types. Before submission, validation rules, callbacks and expressions read each value as text.

String pairs and options from expressions submit strings.

Checking **Normal** and **High** submits `[]any{0, 1}`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("priorities").
	Options([]forms.SelectOption{
		forms.NewSelectOption(0, "Normal"),
		forms.NewSelectOption(1, "High"),
		forms.NewSelectOption(2, "Urgent"),
	})
```

## Setting option descriptions

Use `Descriptions()` to show supporting text below each label. Use the option values as keys:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Descriptions(map[string]string{
		"tailwind": "A utility-first CSS framework.",
		"alpine":   "A minimal framework for composing behavior in markup.",
		"laravel":  "A web application framework.",
		"livewire": "A full-stack framework for Laravel.",
	})
```

<DynamicSetting language="go" methods="Descriptions()" expressions="browser" />

Strings display as plain text. To format descriptions, pass a `map[string]filament.HTMLString`. Escape user input before including it in HTML.

Inside a callback, use `checkboxList.Description(ctx, "tailwind")` to read an option's description or `checkboxList.HasDescription(ctx, "tailwind")` to check for one, as for [radio groups](radio#setting-option-descriptions).

## Using an enum for the options

Pass a named type's constants to `forms.SelectOptions()` to submit the checked constants. Its [enum labels and descriptions](../resources/enums#using-an-enum-for-options) label the options:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

type Status string

const (
	StatusDraft     Status = "draft"
	StatusPublished Status = "published"
)

func (s Status) Label() string {
	if s == StatusPublished {
		return "Published"
	}

	return "Draft"
}

forms.NewCheckboxList("statuses").
	Options(forms.SelectOptions(StatusDraft, StatusPublished))
```

A nonempty `Descriptions()` map replaces the enum's descriptions.

When you build the field with `forms.NewCheckboxListFromAttribute()` [from an attribute](../resources/attributes#building-components-from-attributes), it uses the attribute's options or infers them from the bound subject's type. Settings on the component override them.

## Splitting options into columns

Use [`Columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint map to arrange options in a responsive grid:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Columns(2)
```

### Setting the grid direction

By default, the options run down each column. Use `GridDirection(filament.GridDirectionRow)` to list them across each row instead:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Columns(filament.Columns{"md": 2, "xl": 4}).
	GridDirection(filament.GridDirectionRow)
```

<DynamicSetting language="go" methods="GridDirection()" expressions="browser" />

Use `WithoutGridDirection()` to restore the default.

## Searching options

Use `Searchable(true)` to show a search input above the options. The browser filters the options by their label and description, ignoring case and accents:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Searchable(true)
```

<DynamicSetting language="go" methods="Searchable()" expressions="browser" />

Checked options stay checked when the search hides them.

### Setting a custom search prompt

Use `SearchPrompt()` to change the search input's placeholder, which also labels it for screen readers:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Searchable(true).
	SearchPrompt("Search for a technology")
```

<DynamicSetting language="go" methods="SearchPrompt()" expressions="browser" />

### Setting a custom no search results message

Use `NoSearchResultsMessage()` to change the text shown when no option matches the search:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Searchable(true).
	NoSearchResultsMessage("No technologies found.")
```

<DynamicSetting language="go" methods="NoSearchResultsMessage()" expressions="browser" />

An empty or blank message keeps the default.

## Bulk toggling checkboxes

Use `BulkToggleable(true)` to add **Select all** and **Deselect all** buttons:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	BulkToggleable(true)
```

<DynamicSetting language="go" methods="BulkToggleable()" expressions="browser" />

The buttons change only the enabled options that the search shows, and each button hides when it would change nothing. Select all stops at [`MaxItems()`](#number-of-checked-items-validation).

### Customizing the bulk toggle buttons

Use `SelectAllAction()` or `DeselectAllAction()` to customize a button. The callback receives the default `*filament.Action` and returns it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	BulkToggleable(true).
	SelectAllAction(func(action *filament.Action) *filament.Action {
		return action.Label("Select all technologies")
	})
```

As for [repeater buttons](repeater#customizing-the-repeater-item-actions), the callback may instead take `ctx` and return a replacement component. Calling a method again replaces its callback, and passing `true` restores the default button. The buttons check options in the browser without making a request, so they don't support confirmation modals.

## Disabling specific options

Use `DisableOptionWhen()` to disable an option based on its `value` or plain-text `label`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		return value == "livewire", nil
	})
```

<DynamicSetting language="go" methods="DisableOptionWhen() MergeDisableOptionWhen()" expressions="none" />

Use `MergeDisableOptionWhen()` to add another condition instead of replacing the previous one. Pass `true` to `DisableOptionWhen()` to disable all options or `false` to clear the conditions. You may also disable a `forms.SelectOption` by setting its `Disabled` field. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates each submitted value against the currently enabled options. Inside a callback, use `EnabledOptions(ctx)` to get their labels keyed by value:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

var technologies = forms.NewCheckboxList("technologies").
	Options([][2]string{{"laravel", "Laravel"}, {"livewire", "Laravel Livewire"}})

technologies.HelperText(func(ctx *filament.Context) (string, error) {
	options, err := technologies.EnabledOptions(ctx)
	if err != nil {
		return "", err
	}

	return fmt.Sprintf("%d technologies available.", len(options)), nil
})
```

## Using HTML in option labels

Strings display as plain text. Pass a `filament.HTMLString` label to `forms.NewSelectOption()` to format an option:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewCheckboxList("technologies").
	Options([]forms.SelectOption{
		forms.NewSelectOption("tailwind", filament.HTMLString(`<span class="text-blue-500">Tailwind CSS</span>`)),
		forms.NewSelectOption("laravel", filament.HTMLString("<strong>Laravel</strong>")),
	})
```

Filament keeps inline formatting and CSS classes but removes links. Escape user input before including it in HTML. Search, screen readers and `DisableOptionWhen()` use the text without markup.

## Integrating with a model relationship

Use `Relationship()` to load and save the options of a `belongs_to_many` relationship on the form's [subject](subjects). Pass the parent and related model types, the relationship field name and the column to use as the option label:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewCheckboxList("roles").
	Relationship[models.User, models.Role]("Roles", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.Role) error {
		return auth.Allow(record.Assignable)
	})
```

Declare `Roles` as a `[]Role` with the `model:"belongs_to_many"` tag. If you pass an empty name, Filament uses the field name. To choose the title column dynamically, pass a `func(ctx *filament.Context) (string, error)` callback instead of `"name"`.

`AuthorizeOptionUsing()` is required: return `nil` to allow a record or an `*auth.Denial` to exclude it. Filament lists only the records the user may choose and checks them again when saving.

With [model persistence](persistence), Filament loads the checked records and saves the links when creating or updating the parent. Filament only changes links within the query that the user may manage, so links the user can't see stay unchanged. Use `Submitted(false)` to leave the relationship unchanged.

The list shows up to 100 records. If the user may choose more, Filament disables the list and explains why. Saving other changes leaves all links and their pivot data untouched.

### Customizing the relationship query

Use `RelationshipModifyQueryUsing()` to filter or order the options:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

forms.NewCheckboxList("roles").
	Relationship[models.User, models.Role]("Roles", "name").
	RelationshipModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.Role]) *model.Builder[models.Role] {
		return query.WhereEq("active", true)
	}).
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.Role) error {
		return auth.Allow(record.Assignable)
	})
```

Filament then orders the options by the title column.

### Customizing the relationship option labels

Use `GetOptionLabelFromRecordUsing()` to build each label from the related record. If you don't need a title column, use `RelationshipWithoutTitle()` with this callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/str"

	"app/models"
)

forms.NewCheckboxList("roles").
	RelationshipWithoutTitle[models.User, models.Role]("Roles").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.Role) error {
		return auth.Allow(record.Assignable)
	}).
	GetOptionLabelFromRecordUsing(func(ctx *filament.Context, record *models.Role) (string, error) {
		return str.UpperFirst(record.Name), nil
	})
```

Without a title column, Filament orders the options by the related key. If you supplied a title column with `Relationship()`, use `WithoutGetOptionLabelFromRecordUsing()` to restore it as the label.

### Customizing the relationship option descriptions

Use `GetOptionDescriptionFromRecordUsing()` to show a description from each related record below its label. Return a `string` or a `filament.HTMLString`. An empty text shows none:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewCheckboxList("roles").
	Relationship[models.User, models.Role]("Roles", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.Role) error {
		return auth.Allow(record.Assignable)
	}).
	GetOptionDescriptionFromRecordUsing(func(ctx *filament.Context, record *models.Role) (string, error) {
		return record.Summary, nil
	})
```

`Descriptions()` overrides these descriptions. Use `WithoutGetOptionDescriptionFromRecordUsing()` to remove them.

### Saving pivot data to the relationship

Use `PivotData()` to set extra columns on each checked link, including existing links:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"

	"app/models"
)

forms.NewCheckboxList("roles").
	Relationship[models.User, models.Role]("Roles", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.Role) error {
		return auth.Allow(record.Assignable)
	}).
	PivotData(db.Values{"source": "admin"})
```

<DynamicSetting language="go" methods="PivotData()" expressions="none" />

To store the checked values in one column of a link instead, build the field with [`NewCheckboxListFromPivotAttribute()`](../actions/relationships#creating-with-pivot-attributes) in a related create or edit action. Declare that column on the relationship's join model as a `*db.JSON[[]string]`.

## Preventing duplicate choices in a repeater

Use [`DisableOptionsWhenSelectedInSiblingRepeaterItems()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options checked in other items. To uncheck the previous choice instead, use [`FixIndistinctState(true)`](repeater#automatically-fixing-indistinct-state). Both methods enable `Distinct()` and `Live(true)`.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("teams").
	Schema([]filament.Component{
		forms.NewCheckboxList("members").
			Options([][2]string{{"ada", "Ada"}, {"grace", "Grace"}, {"linus", "Linus"}}).
			DisableOptionsWhenSelectedInSiblingRepeaterItems(),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />

## Checkbox list validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to checkbox lists.

### Valid options validation

Filament always validates that each checked value is one of the enabled options, and rejects repeated values.

### Number of checked items validation

Use `MinItems()` and `MaxItems()` to validate how many options the user checks:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewCheckboxList("technologies").
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	MinItems(1).
	MaxItems(3)
```

<DynamicSetting language="go" methods="MinItems() MaxItems()" expressions="browser" />

Once the user checks `MaxItems()` options, the others can't be checked. Their messages are `"min"` and `"max"` in `ValidationMessages()`.
