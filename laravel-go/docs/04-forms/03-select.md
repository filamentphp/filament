---
title: Select
---

## Introduction

The select component allows you to select from a list of predefined options:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	})
```

<DynamicSetting language="go" methods="Options()" expressions="browser" />

Each pair is an option's value and label. For [option groups](#grouping-options) or [disabled options](#disabling-specific-options), pass a `[]forms.SelectOption` instead, made with `forms.NewSelectOption("draft", "Draft")`.

`forms.NewSelectOption()` accepts string, integer and boolean keys, including named types. The form submits the chosen option's [typed value](#using-typed-values), or `nil` when nothing is chosen. You can reuse the same options in a [resource filter](../resources/overview#filtering-and-sorting-a-list).

## Enabling the JavaScript select

By default, a single select uses the browser's native control. Use `Native(false)` to use the JavaScript select instead. Searching, pagination, multiple selection, HTML option labels and option descriptions enable it automatically.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([][2]string{{"draft", "Draft"}, {"review", "In review"}}).
	Native(false)
```

<DynamicSetting language="go" methods="Native()" expressions="browser" />

### Customizing the loading placeholder

Use `LoadingPlaceholder()` to show plain text in place of the chosen option or placeholder while the JavaScript select loads. Call `WithoutLoadingPlaceholder()` to show the chosen option again. To change the message while searching for options, use [`SearchingMessage()`](#setting-a-custom-searching-message).

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	Searchable(true).
	LoadingPlaceholder("Loading authors…")
```

<DynamicSetting language="go" methods="LoadingPlaceholder()" expressions="browser" />

## Searching options

You may enable a search input to allow easier access to many options, using the `Searchable()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	Label("Author").
	Options([][2]string{
		{"1", "Ada Lovelace"},
		{"2", "Alan Turing"},
	}).
	Searchable(true)
```

<DynamicSetting language="go" methods="Searchable()" expressions="browser" />

By default, search matches option labels, ignoring case and accents. Use `SearchValues(true)` to match option values too, or `SearchLabels(false)` to match only values:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("currency").
	Options([][2]string{
		{"usd", "US dollar"},
		{"eur", "Euro"},
	}).
	Searchable(true).
	SearchValues(true)
```

<DynamicSetting language="go" methods="SearchLabels() SearchValues()" expressions="browser" />

### Returning custom search results

To search a database instead of filtering options in the browser, use `Searchable(true)` and accept `search *string` in your `Options()` callback. Filament passes `nil` when rendering the initial options and the user's search text when searching.

You must also use `GetOptionLabelsUsing()` to label and validate the chosen options. It receives the chosen `values` as a slice of strings, for a single select as well as a multiple one:

```go
import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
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

forms.NewSelect("author_id").
	Searchable(true).
	Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
		if search == nil {
			return nil, nil
		}

		users, err := model.Query[models.User]().
			Where("name", "like", "%"+*search+"%").
			Limit(50).
			Get(ctx)

		return userOptions(users), err
	}).
	GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
		users, err := model.Query[models.User]().
			WhereIn("id", values).
			Get(ctx)

		return userOptions(users), err
	})
```

<DynamicSetting language="go" methods="Options() GetOptionLabelsUsing()" expressions="none" />

Filament rejects a submitted value whose option `GetOptionLabelsUsing()` doesn't return, so return only the options the user may choose. It may return options that are [disabled](#disabling-specific-options). Apply the same authorization to both queries. A select that searches the server accepts at most 100 values.

This example waits until the user searches before querying the database. To show a list before the user types, return options such as the newest records when `search` is `nil`.

### Paginating options

To load options on demand as users scroll or move through the list with the arrow keys, accept `page` and `perPage` in your `Options()` callback and return a `forms.SelectOptionPage`. Pages start at `1`, with [50 options per page](#limiting-the-number-of-options) by default.

Pagination works without `Searchable(true)`. To let users search as well, add `Searchable(true)`. The `search` argument is `nil` while users browse without searching:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"
	"go.laravel.com/pagination"

	"app/models"
)

func authorOptions(authors []models.User) []forms.SelectOption {
	options := make([]forms.SelectOption, 0, len(authors))
	for _, author := range authors {
		options = append(options, forms.NewSelectOption(author.ID, author.Name))
	}

	return options
}

forms.NewSelect("author_id").
	Searchable(true).
	OptionsLimit(25).
	Options(func(ctx *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error) {
		query := model.Query[models.User]().WhereEq("is_active", true)
		if search != nil {
			query = query.Where("name", "like", "%"+*search+"%")
		}

		authors, err := query.
			OrderBy("name").
			OrderBy("id").
			SimplePaginate(ctx, pagination.Page{Number: page, Size: perPage})
		if err != nil {
			return forms.SelectOptionPage{}, err
		}

		return forms.SelectOptionPage{Options: authorOptions(authors.Items()), HasMore: authors.HasMorePages()}, nil
	}).
	GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
		authors, err := model.Query[models.User]().
			WhereEq("is_active", true).
			WhereIn("id", values).
			Get(ctx)

		return authorOptions(authors), err
	})
```

<DynamicSetting language="go" methods="Options() GetOptionLabelsUsing()" expressions="none" />

Use a stable order, such as `name` followed by `id` when names can repeat. Use `SimplePaginate()` to avoid counting all matches.

Return at most `perPage` options. [Group headings](#grouping-options) don't count towards the limit, and a group may span pages.

`GetOptionLabelsUsing()` is still required. Look up all chosen values in one query with the same eligibility restrictions, regardless of the current search or page.

The last call to `Options()` replaces the previous options. When switching from remote options to local options, call `WithoutOptionLabelsUsing()` to remove the label callback.

### Setting a custom no search results message

You may change the message shown when no options match the search, using the `NoSearchResultsMessage()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	Searchable(true).
	NoSearchResultsMessage("No authors found.")
```

### Setting a custom no options message

Use `NoOptionsMessage()` to change the message shown when the JavaScript select has no options:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	Native(false).
	NoOptionsMessage("No authors available.")
```

### Setting a custom search prompt

You may change the message shown before the user types into a select that searches the server and has no initial options, using the `SearchPrompt()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	SearchPrompt("Search authors by their name")
```

### Setting a custom searching message

You may change the message shown while options load during browsing or searching, using the `SearchingMessage()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	SearchingMessage("Searching authors...")
```

<DynamicSetting language="go" methods="NoSearchResultsMessage() NoOptionsMessage() SearchPrompt() SearchingMessage()" expressions="browser" />

### Tweaking the search debounce

By default, Filament waits 1 second after the user stops typing before it searches the server. You can change this using the `SearchDebounce()` method, which takes a `time.Duration`:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("author_id").
	Searchable(true).
	Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
		return nil, nil
	}).
	GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
		return nil, nil
	}).
	SearchDebounce(500 * time.Millisecond)
```

<DynamicSetting language="go" methods="SearchDebounce()" expressions="none" />

## Multi-select

The `Multiple()` method on the `Select` component allows you to select multiple values from the list of options:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("technologies").
	Multiple(true).
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	})
```

<DynamicSetting language="go" methods="Multiple()" expressions="browser" />

The form submits the chosen options' values as a list, or an empty list when nothing is chosen.

A multi-select is searchable by default. Use `Searchable(false)` to show the options without a search input. Selects with [remote options](#returning-custom-search-results) or [paginated options](#paginating-options) search only when you call `Searchable(true)`.

## Using typed values

The browser holds each option's value as text. After validation, the form submits the chosen option's own value. Validation rules, and callbacks and expressions that read the field before submission, see the text, such as `"2"`.

Pass a named type's constants to `forms.SelectOptions()` to use its [enum labels and descriptions](../resources/enums#using-an-enum-for-options):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type OrderStatus string

const (
	OrderStatusPending OrderStatus = "pending"
	OrderStatusShipped OrderStatus = "shipped"
)

var OrderStatuses = []OrderStatus{OrderStatusPending, OrderStatusShipped}

func (s OrderStatus) Label() string {
	switch s {
	case OrderStatusShipped:
		return "Shipped"
	default:
		return "Pending"
	}
}

var _ filament.HasLabel = OrderStatus("")

var statusSelect = forms.NewSelect("status").
	Options(forms.SelectOptions(OrderStatuses...))
```

The form submits an `OrderStatus`, which decodes into a field of that type in a [typed submit handler](overview#submitting-a-form). Options made with integer keys submit numbers:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("priority").
	Options([]forms.SelectOption{
		forms.NewSelectOption(1, "Low"),
		forms.NewSelectOption(2, "High"),
	})
```

A [multi-select](#multi-select) submits a list of the chosen options' values. A value that isn't one of the options fails validation. Options returned by [`GetOptionLabelsUsing()`](#returning-custom-search-results) submit their keys the same way.

### Setting boolean options

Use `Boolean()` for **Yes** and **No** options. The form submits `true`, `false` or `nil` if neither option is chosen. Use a `*bool` in a typed submit handler to distinguish `false` from `nil`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Visibility struct {
	Public *bool `json:"public"`
}

var visibilityForm = forms.NewForm("visibility").
	Schema([]filament.Component{
		forms.NewSelect("public").
			Boolean(),
	}).
	SubmitUsing(func(ctx *filament.Context, submitted Visibility) error {
		return nil
	})
```

When reading the field in a callback or expression before submission, use `"1"` for **Yes** and `"0"` for **No**. You may customize either label with `BooleanTrueLabel()` or `BooleanFalseLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("public").
	Boolean().
	BooleanTrueLabel("Public").
	BooleanFalseLabel("Private")
```

Calling `Options()` afterwards replaces the boolean options.

## Grouping options

You can group options together under a label, to organize them better. To do this, pass groups made with `forms.NewSelectOptionGroup()` to `Options()`. Its first argument is the group's label, and the rest are the options in that group:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Searchable(true).
	Options([]forms.SelectOption{
		forms.NewSelectOptionGroup("In Process",
			forms.NewSelectOption("draft", "Draft"),
			forms.NewSelectOption("reviewing", "Reviewing"),
		),
		forms.NewSelectOptionGroup("Reviewed",
			forms.NewSelectOption("published", "Published"),
			forms.NewSelectOption("rejected", "Rejected"),
		),
	})
```

Groups work the same way in an [expression](#changing-the-options-in-the-browser) and in [custom search results](#returning-custom-search-results). Groups cannot contain groups.

## Changing the options based on other fields

Use `ctx.String()` in an `Options()` callback to read another field, and make that field [live](live-updates) with `Live(true)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("city").
	Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
		switch ctx.String("country") {
		case "fr":
			return []forms.SelectOption{
				forms.NewSelectOption("paris", "Paris"),
				forms.NewSelectOption("lyon", "Lyon"),
			}, nil
		case "gb":
			return []forms.SelectOption{
				forms.NewSelectOption("london", "London"),
				forms.NewSelectOption("edinburgh", "Edinburgh"),
			}, nil
		default:
			return []forms.SelectOption{}, nil
		}
	})
```

When the options change, the select drops chosen values that aren't among them.

### Changing the options in the browser

An [expression](../schemas/expressions) changes the options without a request. Its branches are slices of `forms.SelectOption`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("city").
	Options(filament.When(
		filament.State("country").Is("fr"),
		[]forms.SelectOption{forms.NewSelectOption("paris", "Paris")},
		[]forms.SelectOption{forms.NewSelectOption("london", "London")},
	))
```

Every branch reaches the browser, so don't put options the user mustn't see in an expression.

## Integrating with a model relationship

Use `Relationship()` to get options from a `belongs_to` relationship on the form's [subject](subjects). Pass the parent and related model types, the relationship field name and the column to use as the option label:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewSelect("author_id").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.EmailVerifiedAt != nil)
	})
```

Declare `Author` as a `*User` with the `model:"belongs_to"` tag. To choose the title column dynamically, pass a `func(ctx *filament.Context) (string, error)` callback instead of `"name"`.

`AuthorizeOptionUsing()` is required: return `nil` to allow a record or an `*auth.Denial` to exclude it. Filament checks this when displaying options and looks up the selected records again when saving. Filament loads the options a page at a time as the user scrolls, using the JavaScript select. [`OptionsLimit()`](#limiting-the-number-of-options) sets the page size.

With [model persistence](persistence), Filament loads the current selection and saves the foreign key when creating or updating the parent. Use a nullable key such as `AuthorID *int64` to allow clearing the link without deleting the related record. Use `Submitted(false)` to leave the relationship unchanged.

If the linked author is outside the query or denied, the field appears empty and cannot clear or replace that link. [Custom fields](custom-fields#linking-existing-records) can use the same association.

A `belongs_to_many` relationship makes the select multiple:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

type Tag struct {
	ID int64
	Name string
	Active bool
}

type Post struct {
	ID int64
	Tags []Tag `model:"belongs_to_many"`
}

forms.NewSelect("tags").
	Relationship[Post, Tag]("Tags", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *Tag) error {
		return auth.Allow(record.Active)
	})
```

Filament only changes links within the query that the user may manage. To clear those links, submit `[]`. When editing an existing record, `null` leaves the links unchanged.

You can select up to 100 records, even when search is off. If the user can manage more than 100 existing links, Filament disables the select and explains why instead of sending the selected IDs to the browser. Saving other changes leaves all links and their pivot data untouched.

### Searching relationship options across multiple columns

`Searchable(true)` searches the title column. Pass a slice to search other columns instead:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewSelect("author_id").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.EmailVerifiedAt != nil)
	}).
	Searchable([]string{"name", "email"})
```

Multiple relationship selects are searchable by default. Use `Searchable(false)` to browse every option instead. Filament looks up selected labels together, including records outside the search results.

If `Searchable()` depends on another field, make that field [live](live-updates) so the server updates the search mode and options together.

<DynamicSetting language="go" methods="Searchable()" expressions="server" />

Searches ignore case by default. Use `ForceSearchCaseInsensitive(false)` to follow your database's `LIKE` behavior, or `ForceSearchCaseInsensitive(true)` to restore the default.

<DynamicSetting language="go" methods="ForceSearchCaseInsensitive()" expressions="none" />

### Preloading relationship options

A searchable relationship select starts without options. Use `Preload(true)` to list them before the user searches and when they clear the search:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewSelect("author_id").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.EmailVerifiedAt != nil)
	}).
	Searchable(true).
	Preload(true).
	OptionsLimit(20)
```

<DynamicSetting language="go" methods="Preload()" expressions="none" />

For [custom search results](#returning-custom-search-results), use `Options()` to provide the starting list directly.

### Excluding the current record

Use `RelationshipIgnoreRecord(true)` to exclude the record being edited from its own parent choices:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

type Category struct {
	ID int64
	Name string
	Active bool
	ParentID *int64
	Parent *Category `model:"belongs_to"`
}

forms.NewSelect("parent_id").
	Relationship[Category, Category]("Parent", "name").
	RelationshipIgnoreRecord(true).
	AuthorizeOptionUsing(func(ctx *filament.Context, record *Category) error {
		return auth.Allow(record.Active)
	})
```

### Customizing the relationship query

Use `RelationshipModifyQueryUsing()` to filter or order the options. It receives the scoped query and the search text, which is `nil` outside a search:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

forms.NewSelect("author_id").
	Relationship[models.Post, models.User]("Author", "name").
	RelationshipModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.User], search *string) *model.Builder[models.User] {
		return query.WhereNotNull("email_verified_at").OrderBy("email")
	}).
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.IsAdmin)
	})
```

If your query uses `Offset()` or `Limit()`, Filament pages and searches only within those rows, in the query's order. Use `OptionsLimit()` instead to set the page size without restricting which records you can select.

Calling `Relationship()` again replaces the relationship, including its title column, query modifier and `RelationshipIgnoreRecord()` setting.

### Customizing the relationship option labels

Use `GetOptionLabelFromRecordUsing()` to build each label from the related record. If you don't need a title column, use `RelationshipWithoutTitle()` with this callback:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

forms.NewSelect("author_id").
	RelationshipWithoutTitle[models.Post, models.User]("Author").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.IsAdmin)
	}).
	GetOptionLabelFromRecordUsing(func(ctx *filament.Context, record *models.User) (string, error) {
		return fmt.Sprintf("%s (%s)", record.Name, record.Email), nil
	}).
	Searchable([]string{"name", "email"})
```

Without a title column, Filament orders and searches by the related key by default. If you supplied a title column with `Relationship()`, use `WithoutGetOptionLabelFromRecordUsing()` to restore it as the label.

### Saving pivot data to the relationship

Use `PivotData()` to set extra columns on each selected link, including existing links:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"

	"app/models"
)

type Team struct {
	ID int64
	Members []models.User `model:"belongs_to_many"`
}

forms.NewSelect("members").
	Relationship[Team, models.User]("Members", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.EmailVerifiedAt != nil)
	}).
	PivotData(db.Values{"role": "editor"})
```

<DynamicSetting language="go" methods="PivotData()" expressions="none" />

## Selecting records from a table in a modal

Use `NewModalTableSelect()` when you need more than a label to choose a record. Pass a [table](../09-tables/01-overview) to `TableConfiguration()`:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"

	"app/models"
)

func UsersTable() *filament.Table {
	return tables.NewTable().
		Columns(
			tables.NewTextColumn("name").
				Searchable(true).
				Sortable(true),
			tables.NewTextColumn("email").
				Searchable(true),
		).
		Paginated(10, 25)
}

forms.NewModalTableSelect("author_id").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.EmailVerifiedAt != nil)
	}).
	TableConfiguration(UsersTable()).
	GetOptionLabelFromRecordUsing(func(ctx *filament.Context, record *models.User) (string, error) {
		return fmt.Sprintf("%s (%s)", record.Name, record.Email), nil
	})
```

The table uses the related model's primary key. Table restrictions only affect browsing. On save, Filament checks every submitted value against the field's [relationship query](#customizing-the-relationship-query) (`RelationshipModifyQueryUsing()`) and `AuthorizeOptionUsing()`.

<DynamicSetting language="go" methods="TableConfiguration()" expressions="none" />

Numbered pages require checking every matching record to count the choices. For large tables, use [simple pagination](../09-tables/01-overview#using-simple-pagination) to skip the count.

### Passing arguments to the table

You may pass values to the table with `TableArguments(map[string]any{"department": "Support"})` and read them with `ctx.TableArguments()` in a table callback.

<DynamicSetting language="go" methods="TableArguments()" expressions="none" />

### Reusing a resource table

You may pass a registered resource's table directly. The modal keeps the resource's query restrictions and displays a read-only table without record or bulk actions:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

func AuthorField(users *filament.Resource[models.User]) *forms.ModalTableSelect {
	return forms.NewModalTableSelect("author_id").
		Relationship[models.Post, models.User]("Author", "name").
		AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
			return auth.Allow(record.EmailVerifiedAt != nil)
		}).
		TableConfiguration(users.GetTable())
}
```

### Selecting multiple records

A `belongs_to_many` relationship allows multiple choices. Users can review and remove choices across pages, searches and filters before confirming. Canceling leaves the field unchanged.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"

	"app/models"
)

type Team struct {
	ID int64
	Members []models.User `model:"belongs_to_many"`
}

func MembersField(users *filament.Table) *forms.ModalTableSelect {
	return forms.NewModalTableSelect("members").
		Relationship[Team, models.User]("Members", "name").
		AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
			return auth.Allow(record.EmailVerifiedAt != nil)
		}).
		TableConfiguration(users).
		MaxItems(5).
		BadgeColor(filament.ColorSuccess)
}
```

By default, the field displays multiple choices as badges and a single choice as text. Use `Badge(false)` for comma-separated labels or `Badge(true)` for a single badge. `WithoutBadge()` restores the default.

<DynamicSetting language="go" methods="Badge()" expressions="browser" />
<DynamicSetting language="go" methods="BadgeColor()" expressions="none" />

### Customizing the selection action

Use `SelectAction()` to change the button label or customize the modal:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"

	"app/models"
)

func AuthorField(users *filament.Table) *forms.ModalTableSelect {
	return forms.NewModalTableSelect("author_id").
		Relationship[models.Post, models.User]("Author", "name").
		AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
			return auth.Allow(record.EmailVerifiedAt != nil)
		}).
		TableConfiguration(users).
		SelectAction(func(action *actions.Action) *actions.Action {
			return action.
				Label("Choose author").
				Modal(func(modal *schemas.Modal) {
					modal.
						Heading("Choose the author of this post").
						SlideOver(false)
				})
		})
}
```

## Creating a new option in a modal

Use `CreateOptionForm()` to add a button beside the select that opens a modal. With `Relationship()`, Filament creates the related record and selects it without submitting the parent form. Use `ManageOptionForm()` to also fill and save edits using the same fields:

[Authorize](../actions/overview#authorizing-and-controlling-execution) creation and updates on the actions separately from the parent form and the required `AuthorizeOptionUsing()` link check. Filament doesn't discover policies for these actions.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type Category struct {
	ID   int64
	Name string
}

type Product struct {
	ID         int64
	CategoryID int64
	Category   *Category `model:"belongs_to"`
}

func CategorySelect(authorizeLink func(*filament.Context, *Category) error, authorizeCreate func(*filament.Context) error, authorizeUpdate func(*filament.Context, string) error) *forms.Select {
	return forms.NewSelect("category_id").
		Relationship[Product, Category]("Category", "name").
		AuthorizeOptionUsing(authorizeLink).
		ManageOptionForm([]filament.Component{
			forms.NewTextInput("name").
				Required(true),
		}).
		CreateOptionAction(func(action *actions.Action) *actions.Action {
			return action.
				AuthorizeUsing(authorizeCreate)
		}).
		EditOptionAction(func(ctx *filament.Context, action *actions.Action, value string) (*actions.Action, error) {
			return action.
				AuthorizeUsing(func(ctx *filament.Context) error {
					return authorizeUpdate(ctx, value)
				}), nil
		})
}
```

Filament rolls back an automatic save if the record is no longer an eligible option in the scoped relationship or an edit changes its key.

### Customizing option creation

To override creation, or to create an option without `Relationship()`, return the new option's key from `CreateOptionUsing()` as a non-empty string or an integer:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"
)

type Category struct {
	ID   int64
	Name string
}

func CategorySelect(options func(*filament.Context) ([]forms.SelectOption, error), authorizeCreate func(*filament.Context) error) *forms.Select {
	return forms.NewSelect("category_id").
		Options(options).
		CreateOptionForm([]filament.Component{
			forms.NewTextInput("name").
				Required(true),
		}).
		CreateOptionAction(func(action *actions.Action) *actions.Action {
			return action.
				AuthorizeUsing(authorizeCreate).
				Label("Add category")
		}).
		CreateOptionUsing(func(ctx *filament.Context, data map[string]string) (int64, error) {
			category := Category{Name: data["name"]}
			err := model.Create(ctx, &category)

			return category.ID, err
		})
}
```

<DynamicSetting language="go" methods="CreateOptionForm() CreateOptionUsing()" expressions="none" />

Filament selects the new option or appends it to a multiple select. Return it from `Options()` or `GetOptionLabelsUsing()` so Filament can display and validate it.

On a multiple select, **Create & create another** resets the modal for the next option.

## Editing the selected option in a modal

Use `EditOptionForm()` on a single select. With `Relationship()`, Filament fills the fields from the selected record and saves the submitted attributes automatically.

### Customizing option editing

To override either step or edit an option without `Relationship()`, use `FillEditOptionActionFormUsing()` to fill the form for the selected `value`, and `UpdateOptionUsing()` to save that key's validated `data`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/model"
)

type Category struct {
	ID   int64
	Name string
}

type RenameCategory struct {
	Name string `json:"name"`
}

func AllowRenaming(field *forms.Select, authorizeUpdate func(*filament.Context, string) error) *forms.Select {
	return field.
		EditOptionForm([]filament.Component{
			forms.NewTextInput("name").
				Required(true),
		}).
		EditOptionAction(func(ctx *filament.Context, action *actions.Action, value string) (*actions.Action, error) {
			return action.
				AuthorizeUsing(func(ctx *filament.Context) error {
					return authorizeUpdate(ctx, value)
				}).
				Label("Rename category").
				Modal(func(modal *schemas.Modal) { modal.SubmitActionLabel("Rename") }), nil
		}).
		FillEditOptionActionFormUsing(func(ctx *filament.Context, value string) (RenameCategory, error) {
			category, err := model.Find[Category](ctx, value)

			return RenameCategory{Name: category.Name}, err
		}).
		UpdateOptionUsing(func(ctx *filament.Context, value string, data RenameCategory) error {
			category, err := model.Find[Category](ctx, value)
			if err != nil {
				return err
			}
			category.Name = data.Name

			return model.Save(ctx, &category)
		})
}
```

<DynamicSetting language="go" methods="EditOptionForm() FillEditOptionActionFormUsing() UpdateOptionUsing()" expressions="none" />

Only enabled choices returned by `Options()` or `GetOptionLabelsUsing()` can be edited. Restrict those queries to records the user may see. Filament checks authorization for the selected record again when the user saves.

Use `ManageOptionForm()` to set both forms at once. An edit form, or a create form on a multiple select, makes the field [live](live-updates) even if you call `Live(false)`. Filament also sends pending changes to refresh the buttons when a browser expression switches between single and multiple selection, changes the item limit on a multiple select, or enables or disables the selected option on a single select.

Call `WithoutCreateOptionForm()` or `WithoutEditOptionForm()` to remove one button, or `WithoutManageOptionForm()` to remove both. To clear a fill or save callback, use `WithoutFillEditOptionActionFormUsing()`, `WithoutCreateOptionUsing()` or `WithoutUpdateOptionUsing()`.

### Customizing the select action objects

Customize each button and its modal in the same callback that authorizes the action, as shown above. Calling `CreateOptionAction()` or `EditOptionAction()` again replaces that method's previous callback.

On a select with option forms, `ManageOptionActions()` runs before each action's own callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func CustomizeCategorySelect(field *forms.Select) *forms.Select {
	return field.
		CreateOptionModalHeading("Add category").
		EditOptionModalHeading("Rename category").
		ManageOptionActions(func(action *actions.Action) *actions.Action {
			return action.Color(filament.ColorPrimary)
		})
}
```

<DynamicSetting language="go" methods="CreateOptionModalHeading() EditOptionModalHeading()" expressions="server" />
<DynamicSetting language="go" methods="ManageOptionForm() ManageOptionActions() CreateOptionAction() EditOptionAction()" expressions="none" />

Use `WithoutManageOptionActions()`, `WithoutCreateOptionAction()` or `WithoutEditOptionAction()` to clear the corresponding callback. Use `WithoutCreateOptionModalHeading()` or `WithoutEditOptionModalHeading()` to restore **Create** or **Edit**.

## Using HTML in option labels

Strings display as plain text. Pass a `filament.HTMLString` to `forms.NewSelectOption()` to format an option, including in custom search results and selected labels:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("author_id").
	Options([]forms.SelectOption{
		forms.NewSelectOption("1", filament.HTMLString("<strong>Ada</strong> · Owner")),
		forms.NewSelectOption("2", "Grace"),
	})
```

Filament keeps inline formatting and CSS classes but removes links. Escape user input with `html.EscapeString()` before including it in HTML. Local search, screen readers, `SelectOption.Label` and `DisableOptionWhen()` use the text without markup.

## Wrap or truncate option labels

In the JavaScript select, long option labels wrap by default. You may truncate them instead:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("truncate").
	Native(false).
	WrapOptionLabels(false)
```

<DynamicSetting language="go" methods="WrapOptionLabels()" expressions="browser" />

## Disable placeholder selection

You can prevent the user from clearing a single select back to nothing chosen using the `SelectablePlaceholder(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	}).
	Default("draft").
	SelectablePlaceholder(false)
```

<DynamicSetting language="go" methods="SelectablePlaceholder()" expressions="browser" />

## Setting a placeholder

By default, a select shows "Select an option" when nothing is chosen. You may change this text using the `Placeholder()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Placeholder("Choose a status")
```

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

## Disabling specific options

You can disable specific options using the `DisableOptionWhen()` method. It accepts a callback, in which you can check if the option with a specific `value` should be disabled:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	}).
	Default("draft").
	DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		return value == "published", nil
	})
```

<DynamicSetting language="go" methods="DisableOptionWhen()" expressions="none" />

The callback also receives the option's `label`. A disabled option shows but can't be chosen, and the form rejects it. You may also disable an option with `forms.SelectOption{Value: "published", Label: "Published", Disabled: true}`.

## Adding affix text aside the field

You may place text before and after the select using the `Prefix()` and `Suffix()` methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("domain").
	Options([][2]string{
		{"example", "example"},
		{"filamentphp", "filamentphp"},
	}).
	Prefix("https://").
	Suffix(".com")
```

<DynamicSetting language="go" methods="Prefix() Suffix()" expressions="browser" />

Use `InlinePrefix(true)` and `InlineSuffix(true)` to show an affix inside the select without a divider.

### Using icons as affixes

You may place an icon before and after the select using the `PrefixIcon()` and `SuffixIcon()` methods:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("domain").
	Options([][2]string{
		{"example.com", "example.com"},
		{"filamentphp.com", "filamentphp.com"},
	}).
	SuffixIcon(filament.HeroiconGlobeAlt)
```

<DynamicSetting language="go" methods="PrefixIcon() SuffixIcon()" expressions="browser" />

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `PrefixIconColor()` and `SuffixIconColor()` methods:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("domain").
	Options([][2]string{
		{"example.com", "example.com"},
		{"filamentphp.com", "filamentphp.com"},
	}).
	SuffixIcon(filament.HeroiconCheckCircle).
	SuffixIconColor(filament.ColorSuccess)
```

<DynamicSetting language="go" methods="PrefixIconColor() SuffixIconColor()" expressions="browser" />

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Use `PrefixAction()` or `SuffixAction()` to place an [action](../actions/overview) before or after the select. Each call adds another action. Use `PrefixActions()` or `SuffixActions()` to add several at once:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("category_id").
	SuffixAction(actions.NewAction("createCategory").
		Icon(filament.HeroiconPlus).
		URL("/admin/categories/create"))
```

<DynamicSetting language="go" methods="PrefixActions() SuffixActions()" expressions="none" />

## Limiting the number of options

You can limit the number of options that are displayed in a searchable select or multi-select using the `OptionsLimit()` method. The default is 50. For [paginated options](#paginating-options) and relationships, this limit applies to each page:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("author_id").
	Searchable(true).
	OptionsLimit(20)
```

<DynamicSetting language="go" methods="OptionsLimit()" expressions="browser" />

## Select validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to selects.

### Valid options validation

Filament always validates that the chosen value is one of the enabled options. For a select that [searches the server](#returning-custom-search-results), it asks `GetOptionLabelsUsing()` for the chosen values again on submission.

### Number of selected items validation

You can validate the minimum and maximum number of items that you can select in a [multi-select](#multi-select) by setting the `MinItems()` and `MaxItems()` methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("technologies").
	Multiple(true).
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

Once the user chooses `MaxItems()` options, the others can't be chosen, and the list shows "Only :count can be selected." You may change that text using `MaxItemsMessage()`, in which `:count` is the maximum.

<DynamicSetting language="go" methods="MaxItemsMessage()" expressions="browser" />
